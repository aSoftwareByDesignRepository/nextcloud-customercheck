<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\DealChecklistItem;
use OCA\CustomerCheck\Db\DealChecklistItemMapper;
use OCA\CustomerCheck\Db\DealMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * SU-FM-07 (Level A — prepare only, human sends):
 *
 * 1. Payment chase: per overdue customer (Money overview rows, IC v4 or
 *    manual fallback — AC-7.4 degraded-never-blocked), prepare a reminder
 *    draft activity. Steps are capped by owner policy: step 1 friendly,
 *    step 2 firm, step 3 final — after 3 completed (coded) reminders no
 *    new draft is auto-prepared (human/legal boundary, AC-7.1). Sending
 *    happens only when a human opens the Mail compose deep link stored in
 *    the draft details; this service never sends mail, never touches
 *    sibling invoice tools (cross-app fence, AC-7.3).
 *
 *    Deviation (documented): the closed activity-type vocabulary stays
 *    `email`; the draft kind rides as the `[payment-reminder-draft …]`
 *    marker in details — existing companion plumbing then delivers the
 *    draft as a normal task with zero new type handling.
 *
 * 2. Renewal fulfilment: prepareRenewal() creates the humanOnly
 *    invoice-draft checklist item (FM-04 pattern) on the agreement's deal
 *    when one exists, plus an activity carrying the LicenseOps renewal
 *    link (`?renew=<salesLogId>` — LicenseOps resolves the chain head)
 *    and the InvoiceCheck draft link. Key issue + invoice send stay
 *    human one-way doors (AC-7.2).
 */
class PaymentChaseService
{
	public const MARKER_PREFIX = '[payment-reminder-draft';
	public const MAX_STEPS = 3;
	public const ACTOR_PREP = 'system-payment-chase';

	public function __construct(
		private readonly MoneyService $money,
		private readonly ActivityMapper $activities,
		private readonly AgreementMapper $agreements,
		private readonly DealMapper $deals,
		private readonly DealChecklistItemMapper $checklistItems,
		private readonly CompanyService $companies,
		private readonly FacadeProbeService $facades,
		private readonly IURLGenerator $urlGenerator,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l10n,
		private readonly ?IDBConnection $db = null,
	) {
	}

	/** Pure step ladder: completed priors → next step (null = stop, AC-7.1). */
	public static function nextStep(int $completedPriors): ?int
	{
		if ($completedPriors < 0 || $completedPriors >= self::MAX_STEPS) {
			return null;
		}
		return $completedPriors + 1;
	}

	/**
	 * Prepare reminder drafts for every overdue customer in the workspace.
	 * Idempotent per company: an already-open draft skips re-preparation.
	 *
	 * @return array{prepared:int,skippedOpen:int,stoppedAtCap:int,drafts:list<array{id:int,companyId:int,step:int}>}
	 */
	public function prepareForWorkspace(int $workspaceId, string $actor): array
	{
		$out = ['prepared' => 0, 'skippedOpen' => 0, 'stoppedAtCap' => 0, 'drafts' => []];
		$overview = $this->money->overview(200, null, $workspaceId);
		$rows = $overview['groups']['overdue'] ?? [];

		$byCompany = [];
		foreach ($rows as $row) {
			$companyId = (int)($row['companyId'] ?? 0);
			if ($companyId <= 0) {
				continue;
			}
			$byCompany[$companyId]['cents'] = ($byCompany[$companyId]['cents'] ?? 0) + (int)($row['amountCents'] ?? 0);
			$byCompany[$companyId]['invoices'] = ($byCompany[$companyId]['invoices'] ?? 0) + 1;
		}

		foreach ($byCompany as $companyId => $agg) {
			if ($agg['cents'] <= 0) {
				continue;
			}
			if ($this->activities->countPaymentReminders($companyId, false) > 0) {
				$out['skippedOpen']++;
				continue;
			}
			$step = self::nextStep($this->activities->countPaymentReminders($companyId, true));
			if ($step === null) {
				$out['stoppedAtCap']++;
				continue;
			}
			$activity = $this->createDraft($companyId, $step, $agg['cents'], $agg['invoices'], $actor);
			$out['prepared']++;
			$out['drafts'][] = ['id' => (int)$activity->getId(), 'companyId' => $companyId, 'step' => $step];
		}
		return $out;
	}

	/**
	 * @return array{checklistItemId:?int,activityId:int,licenseOpsUrl:?string,invoiceUrl:?string}
	 */
	public function prepareRenewal(int $agreementId, string $actor): array
	{
		$agreement = $this->agreements->findById($agreementId);
		$companyId = (int)$agreement->getCompanyId();
		$company = $this->companies->get($companyId);
		$ws = (int)($company->getWorkspaceId() ?? 0);

		$licenseOpsUrl = $this->licenseRenewalUrl($agreement);
		$invoiceUrl = $this->invoiceDraftUrl($company);

		// FM-04 pattern: humanOnly invoice-draft item on the linked deal.
		$checklistItemId = null;
		$deal = $this->dealForAgreement($companyId, $agreementId);
		if ($deal !== null && ($this->db === null || $this->db->tableExists('crm_deal_cl_item'))) {
			$code = (string)$agreement->getProductCode();
			$amount = DealFulfilmentService::formatAmount((int)$agreement->getAmountCents());
			$title = $invoiceUrl !== null
				? $this->l10n->t('Create invoice draft — %1$s (%2$s) %3$s', [$code, $amount, $invoiceUrl])
				: $this->l10n->t('Create invoice draft — %1$s (%2$s) — InvoiceCheck unavailable on this instance', [$code, $amount]);
			$item = new DealChecklistItem();
			$item->setWorkspaceId($ws);
			$item->setDealId((int)$deal->getId());
			$item->setCompanyId($companyId);
			$item->setSortOrder($this->checklistItems->maxSortOrder((int)$deal->getId()) + 1);
			$item->setTitle(mb_substr($title, 0, 160));
			$item->setStatus(DealChecklistItem::STATUS_OPEN);
			$item->setHumanOnly(1);
			$item->setCreatedBy(self::ACTOR_PREP);
			$now = $this->timeFactory->getDateTime();
			$item->setCreatedAt($now instanceof \DateTime ? $now : \DateTime::createFromInterface($now));
			$item->setUpdatedAt($now instanceof \DateTime ? $now : \DateTime::createFromInterface($now));
			$this->checklistItems->insert($item);
			$checklistItemId = (int)$item->getId();
		}

		$now = $this->timeFactory->getDateTime();
		$activity = new Activity();
		$activity->setCompanyId($companyId);
		$activity->setAgreementId($agreementId);
		if ($deal !== null) {
			$activity->setDealId((int)$deal->getId());
		}
		$activity->setType('todo');
		$activity->setTitle($this->l10n->t('Prepare renewal'));
		$lines = [];
		if ($licenseOpsUrl !== null) {
			$lines[] = $this->l10n->t('Renew licence key: %1$s', [$licenseOpsUrl]);
		} else {
			$lines[] = $this->l10n->t('Renew licence key — LicenseOps unavailable on this instance');
		}
		if ($invoiceUrl !== null) {
			$lines[] = $this->l10n->t('Create invoice draft: %1$s', [$invoiceUrl]);
		}
		$activity->setDetails(implode("\n", $lines));
		$activity->setDueDate(new \DateTime($now->format('Y-m-d')));
		$activity->setOrigin('system');
		$activity->setCreatedBy($actor);
		$activity->setCreatedAt($now);
		$activity->setUpdatedAt($now);
		$stored = $this->activities->insert($activity);

		return [
			'checklistItemId' => $checklistItemId,
			'activityId' => (int)$stored->getId(),
			'licenseOpsUrl' => $licenseOpsUrl,
			'invoiceUrl' => $invoiceUrl,
		];
	}

	private function createDraft(int $companyId, int $step, int $cents, int $invoices, string $actor): Activity
	{
		$amount = DealFulfilmentService::formatAmount($cents);
		$body = $this->toneLine($step)
			. "\n" . $this->l10n->n(
				'Overdue: %1$s across %2$d invoice.',
				'Overdue: %1$s across %2$d invoices.',
				$invoices,
				[$amount, $invoices]
			);
		$composeUrl = $this->facades->mailComposeUrl('', $this->l10n->t('Payment reminder'), $body);

		$lines = [
			self::MARKER_PREFIX . ' step ' . $step . '/' . self::MAX_STEPS . ']',
			$body,
		];
		if ($composeUrl !== null) {
			$lines[] = $this->l10n->t('Prepare in Mail: %1$s', [$composeUrl]);
		}

		$now = $this->timeFactory->getDateTime();
		$activity = new Activity();
		$activity->setCompanyId($companyId);
		$activity->setType('email');
		$activity->setTitle($this->l10n->t('Payment reminder (step %1$d of 3)', [$step]));
		$activity->setDetails(implode("\n", $lines));
		$activity->setDueDate(new \DateTime($now->format('Y-m-d')));
		$activity->setOrigin('system');
		$activity->setAssigneeUserId($actor);
		$activity->setCreatedBy($actor);
		$activity->setCreatedAt($now);
		$activity->setUpdatedAt($now);
		return $this->activities->insert($activity);
	}

	private function toneLine(int $step): string
	{
		return match ($step) {
			1 => $this->l10n->t('Friendly reminder — please settle the open amount by its due date.'),
			2 => $this->l10n->t('Firm reminder — please settle the open amount now.'),
			default => $this->l10n->t('Final reminder — please settle the open amount immediately.'),
		};
	}

	private function dealForAgreement(int $companyId, int $agreementId): ?\OCA\CustomerCheck\Db\Deal
	{
		foreach ($this->deals->findByCompany($companyId) as $deal) {
			if ($deal->getAgreementId() !== null && (int)$deal->getAgreementId() === $agreementId) {
				return $deal;
			}
		}
		return null;
	}

	private function licenseRenewalUrl(\OCA\CustomerCheck\Db\Agreement $agreement): ?string
	{
		if (!$this->facades->sbdlicenseopsAvailable()) {
			return null;
		}
		try {
			// `renew=<salesLogId>` — LicenseOps resolves the chain head
			// server-side and refuses superseded ids (AC-7.2).
			$salesLogId = $agreement->getSalesLogId() !== null ? (int)$agreement->getSalesLogId() : 0;
			$params = $salesLogId > 0 ? ['renew' => $salesLogId] : [];
			return $this->urlGenerator->linkToRouteAbsolute('sbdlicenseops.generator#index', $params);
		} catch (\Throwable) {
			return null;
		}
	}

	private function invoiceDraftUrl(\OCA\CustomerCheck\Db\Company $company): ?string
	{
		if (!$this->facades->invoicecheckAvailable()) {
			return null;
		}
		try {
			$pcId = $company->getPcCustomerId() !== null ? (int)$company->getPcCustomerId() : 0;
			$params = $pcId > 0 ? ['pc_customer_id' => $pcId] : [];
			return $this->urlGenerator->linkToRouteAbsolute('invoicecheck.page#createForm', $params);
		} catch (\Throwable) {
			return null;
		}
	}
}
