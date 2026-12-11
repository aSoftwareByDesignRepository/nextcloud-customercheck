<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Db\Agreement;
use OCA\CustomerCheck\Db\Deal;
use OCA\CustomerCheck\Db\DealChecklistItem;
use OCA\CustomerCheck\Db\DealChecklistItemMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * SU-FM-04: won-deal fulfilment checklist.
 *
 * When a deal reaches `won` with ≥1 agreement line, creates humanOnly
 * checklist items per line (licence key issue + invoice draft) plus one
 * "send to customer" item. Every irreversible step stays human: the tick
 * is the audit record, and the agent fence
 * ({@see DealChecklistService::assertAgentMayCompleteItem}) refuses agent
 * tokens. Deep links are feature-detected: LicenseOps/InvoiceCheck absent
 * → muted text in the title, manual completion still possible (AC-4.2).
 *
 * Line definition (builder judgement, agreements carry no deal_id):
 * the deal's linked agreement (`deal.agreementId`) plus the company's
 * draft agreements (order-hook lines awaiting fulfilment), deduped by id.
 * Idempotency: won is terminal (stage CAS), and a system-created item set
 * short-circuits replays — exactly one set per deal.
 */
class DealFulfilmentService
{
	public const ACTOR = 'system-fulfilment';
	private const MAX_LINES = 20;

	public function __construct(
		private readonly DealChecklistItemMapper $items,
		private readonly \OCA\CustomerCheck\Db\AgreementMapper $agreements,
		private readonly CompanyService $companies,
		private readonly FacadeProbeService $facades,
		private readonly IURLGenerator $urlGenerator,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l10n,
		private readonly ?IDBConnection $db = null,
	) {
	}

	/**
	 * Create fulfilment items for a just-won deal. Returns created count.
	 * No-op (0) when the checklist table is absent, no lines exist, or a
	 * fulfilment set was already created for this deal.
	 */
	public function createForWonDeal(Deal $deal): int
	{
		if ($this->db !== null && !$this->db->tableExists('crm_deal_cl_item')) {
			return 0;
		}
		$dealId = (int)$deal->getId();
		$companyId = (int)$deal->getCompanyId();
		if ($dealId <= 0 || $companyId <= 0) {
			return 0;
		}

		// Idempotency: never a second fulfilment set for the same deal.
		foreach ($this->items->findByDeal($dealId) as $existing) {
			if ((string)$existing->getCreatedBy() === self::ACTOR) {
				return 0;
			}
		}

		$lines = $this->fulfilmentLines($deal, $companyId);
		if ($lines === []) {
			return 0;
		}

		$company = $this->companies->get($companyId);
		$ws = (int)($company->getWorkspaceId() ?? 0);
		$licenseAvailable = $this->facades->sbdlicenseopsAvailable();
		$invoiceAvailable = $this->facades->invoicecheckAvailable();
		$licenseUrl = $licenseAvailable ? $this->licenseUrl($company) : null;
		$invoiceUrl = $invoiceAvailable ? $this->invoiceUrl($company) : null;

		$now = $this->timeFactory->getDateTime();
		$sort = $this->items->maxSortOrder($dealId);
		$created = 0;
		foreach ($lines as $line) {
			$amount = self::formatAmount((int)$line->getAmountCents());
			$code = (string)$line->getProductCode();

			$licenseTitle = $licenseUrl !== null
				? $this->l10n->t('Issue licence key — %1$s (%2$s) %3$s', [$code, $amount, $licenseUrl])
				: $this->l10n->t('Issue licence key — %1$s (%2$s) — LicenseOps unavailable on this instance', [$code, $amount]);
			$created += $this->insertItem($dealId, $companyId, $ws, ++$sort, $licenseTitle, $now);

			$invoiceTitle = $invoiceUrl !== null
				? $this->l10n->t('Create invoice draft — %1$s (%2$s) %3$s', [$code, $amount, $invoiceUrl])
				: $this->l10n->t('Create invoice draft — %1$s (%2$s) — InvoiceCheck unavailable on this instance', [$code, $amount]);
			$created += $this->insertItem($dealId, $companyId, $ws, ++$sort, $invoiceTitle, $now);
		}

		$sendTitle = $this->l10n->t('Send key + invoice to customer');
		$created += $this->insertItem($dealId, $companyId, $ws, ++$sort, $sendTitle, $now);

		return $created;
	}

	/**
	 * @return list<Agreement>
	 */
	private function fulfilmentLines(Deal $deal, int $companyId): array
	{
		$byId = [];
		$linkedId = $deal->getAgreementId() !== null ? (int)$deal->getAgreementId() : 0;
		if ($linkedId > 0) {
			try {
				$linked = $this->agreements->findById($linkedId);
				if ((int)$linked->getCompanyId() === $companyId) {
					$byId[$linkedId] = $linked;
				}
			} catch (DoesNotExistException) {
				// Linked agreement vanished — fall through to company drafts.
			}
		}
		foreach ($this->agreements->findByCompany($companyId) as $agreement) {
			if ((string)$agreement->getStatus() === 'draft') {
				$byId[(int)$agreement->getId()] = $agreement;
			}
		}
		$lines = array_values($byId);
		usort($lines, static fn (Agreement $a, Agreement $b): int => (int)$a->getId() <=> (int)$b->getId());

		return array_slice($lines, 0, self::MAX_LINES);
	}

	private function insertItem(int $dealId, int $companyId, int $workspaceId, int $sortOrder, string $title, \DateTimeInterface $now): int
	{
		$item = new DealChecklistItem();
		$item->setWorkspaceId($workspaceId);
		$item->setDealId($dealId);
		$item->setCompanyId($companyId);
		$item->setSortOrder($sortOrder);
		$item->setTitle(mb_substr($title, 0, 160));
		$item->setStatus(DealChecklistItem::STATUS_OPEN);
		$item->setHumanOnly(1);
		$item->setCreatedBy(self::ACTOR);
		$item->setCreatedAt($now instanceof \DateTime ? $now : \DateTime::createFromInterface($now));
		$item->setUpdatedAt($now instanceof \DateTime ? $now : \DateTime::createFromInterface($now));
		$this->items->insert($item);

		return 1;
	}

	private function licenseUrl(\OCA\CustomerCheck\Db\Company $company): ?string
	{
		try {
			// Generator prefill params are not a documented contract (SU-Q2
			// deep-link-only v1): link to the generator, slug rides along as a
			// hint parameter only — never fake-prefilled amounts.
			return $this->urlGenerator->linkToRouteAbsolute('sbdlicenseops.generator#index', [
				'customerId' => (string)$company->getSlug(),
			]);
		} catch (\Throwable) {
			return null;
		}
	}

	private function invoiceUrl(\OCA\CustomerCheck\Db\Company $company): ?string
	{
		try {
			$pcId = $company->getPcCustomerId() !== null ? (int)$company->getPcCustomerId() : 0;
			if ($pcId <= 0) {
				return $this->urlGenerator->linkToRouteAbsolute('invoicecheck.page#createForm');
			}
			return $this->urlGenerator->linkToRouteAbsolute('invoicecheck.page#createForm', [
				'pc_customer_id' => $pcId,
			]);
		} catch (\Throwable) {
			return null;
		}
	}

	/** Server-side cents → display string verbatim (NN-04: no client math). */
	public static function formatAmount(int $cents): string
	{
		return '€' . number_format($cents / 100, 2, ',', '.');
	}
}
