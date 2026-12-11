<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Support\DateMath;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Money / dunning overview — PSD §8.5 / §9.8 / product §15.3.
 *
 * Groups: overdue, sent (unpaid), paid30d, unknown (invoice_status = none).
 * When the invoicing app is available, overdue/paid prefer IC facade summaries and
 * skip CRM-mirror rows that share the same invoiceRef (no double-count).
 *
 * Workspace scoping is mandatory for Pulse / Brief / Money (§20: never blend
 * cross-workspace € totals). Pass workspaceId from every persona surface.
 */
class MoneyService
{
	public function __construct(
		private readonly AgreementMapper $agreements,
		private readonly CompanyMapper $companies,
		private readonly FacadeProbeService $facades,
		private readonly ITimeFactory $timeFactory,
		private readonly ?ProductCodeRegistry $productCodes = null,
	) {
	}

	/**
	 * @return array{
	 *   items: list<array<string,mixed>>,
	 *   groups: array{overdue:list,sent:list,paid30d:list,unknown:list},
	 *   meta: array{total:int,facadeAvailable:bool,workspaceId:?int}
	 * }
	 */
	public function overview(int $limit = 200, ?string $stateFilter = null, ?int $workspaceId = null): array
	{
		// Fail closed: missing / invalid workspace must never mean “all books” (§20).
		if ($workspaceId === null || $workspaceId <= 0) {
			$empty = ['overdue' => [], 'sent' => [], 'paid30d' => [], 'unknown' => []];
			return [
				'items' => [],
				'groups' => $empty,
				'meta' => [
					'total' => 0,
					'facadeAvailable' => $this->facades->invoicecheckAvailable(),
					'workspaceId' => null,
				],
			];
		}

		$companyIds = $this->companyIdsForWorkspace($workspaceId);
		if ($companyIds === []) {
			$empty = ['overdue' => [], 'sent' => [], 'paid30d' => [], 'unknown' => []];
			return [
				'items' => [],
				'groups' => $empty,
				'meta' => [
					'total' => 0,
					'facadeAvailable' => $this->facades->invoicecheckAvailable(),
					'workspaceId' => $workspaceId,
				],
			];
		}

		$facadeAvailable = $this->facades->invoicecheckAvailable();
		$groups = [
			'overdue' => $this->buildOverdue($limit, $facadeAvailable, $companyIds, $workspaceId),
			'sent' => $this->mapRows(
				$this->agreements->search($this->withCompanyScope(['invoiceStatus' => 'sent'], $companyIds), $limit),
				'sent',
			),
			'paid30d' => $this->buildPaidRecent($limit, $facadeAvailable, $companyIds, $workspaceId),
			'unknown' => $this->mapRows(
				$this->agreements->search($this->withCompanyScope(['invoiceStatus' => 'none'], $companyIds), $limit),
				'unknown',
			),
		];

		if ($stateFilter !== null && $stateFilter !== '' && isset($groups[$stateFilter])) {
			$items = $groups[$stateFilter];
			$empty = array_fill_keys(array_keys($groups), []);
			$groups = $empty;
			$groups[$stateFilter] = $items;
		} else {
			$items = array_merge(
				$groups['overdue'],
				$groups['sent'],
				$groups['paid30d'],
				$groups['unknown'],
			);
		}

		return [
			'items' => $items,
			'groups' => $groups,
			'meta' => [
				'total' => count($items),
				'facadeAvailable' => $facadeAvailable,
				'workspaceId' => $workspaceId,
			],
		];
	}

	/**
	 * Revenue overview summary (RO-FM-02/03) — workspace-scoped, fail-closed.
	 *
	 * Definitions live in {@see RevenueLogic} (single writer, MH-01); this
	 * method owns only the reads: one company-scoped agreement fetch (cap
	 * 5,000, `meta.truncated` surfaced — never silent), product labels from
	 * the registry, and the capped drilldown lists. List totals/counts are
	 * always computed over the full eligible set; only rendered rows cap.
	 *
	 * @return array{
	 *   totals: array<string, int>,
	 *   products: list<array<string, mixed>>,
	 *   expiring90: list<array<string, mixed>>,
	 *   expiredNotRenewed: list<array<string, mixed>>,
	 *   meta: array<string, mixed>
	 * }
	 */
	public function revenueSummary(int $workspaceId, ?\DateTimeInterface $today = null): array
	{
		$today = $today ?? $this->timeFactory->getDateTime();
		$zero = RevenueLogic::summarize([], $today);
		$emptyMeta = [
			'annualisationAssumedCount' => 0,
			'cancelled12mCents' => 0,
			'truncated' => false,
			'workspaceId' => $workspaceId > 0 ? $workspaceId : null,
			'agreementCount' => 0,
			'activeAgreements' => 0,
			'renewals90Count' => 0,
			'expiring90Count' => 0,
			'expiredNotRenewedCount' => 0,
		];
		// Fail closed: missing / invalid workspace must never mean "all books".
		if ($workspaceId <= 0) {
			return [
				'totals' => $zero['totals'],
				'products' => [],
				'expiring90' => [],
				'expiredNotRenewed' => [],
				'meta' => $emptyMeta,
			];
		}

		$companyIds = $this->companyIdsForWorkspace($workspaceId);
		if ($companyIds === []) {
			return [
				'totals' => $zero['totals'],
				'products' => [],
				'expiring90' => [],
				'expiredNotRenewed' => [],
				'meta' => $emptyMeta,
			];
		}

		$agreements = $this->agreements->search($this->withCompanyScope([], $companyIds), 5000);
		$summary = RevenueLogic::summarize(array_map(
			static fn ($a): array => self::revenueRow($a),
			$agreements,
		), $today);

		$labels = $this->productLabels();
		$products = array_map(static function (array $p) use ($labels): array {
			$code = (string)$p['productCode'];

			return array_merge($p, ['productLabel' => $labels[$code] ?? $code]);
		}, $summary['products']);

		$todayYmd = $today->format('Y-m-d');
		$windowEnd = RevenueLogic::renewalWindowEndYmd($today, 90);
		$expiring = [];
		$expired = [];
		foreach ($agreements as $a) {
			$row = self::revenueRow($a);
			$validYmd = $row['validUntil'] instanceof \DateTimeInterface
				? $row['validUntil']->format('Y-m-d')
				: (is_string($row['validUntil']) ? $row['validUntil'] : '');
			if ($validYmd === '') {
				continue;
			}
			if (RevenueLogic::isRenewalEligible($row, $today)
				&& $validYmd > $todayYmd && $validYmd <= $windowEnd) {
				$expiring[] = $this->drilldownRow($a, $row, $todayYmd, $labels);
			} elseif (RevenueLogic::isExpiredNotRenewed($row, $today)) {
				$expired[] = $this->drilldownRow($a, $row, $todayYmd, $labels);
			}
		}
		usort($expiring, static fn (array $x, array $y): int
			=> [$x['validUntilYmd'], $x['companyId']] <=> [$y['validUntilYmd'], $y['companyId']]);
		usort($expired, static fn (array $x, array $y): int
			=> [$y['validUntilYmd'], $y['companyId']] <=> [$x['validUntilYmd'], $x['companyId']]);

		$activeAgreements = 0;
		foreach ($products as $p) {
			$activeAgreements += (int)$p['activeAgreements'];
		}

		return [
			'totals' => $summary['totals'],
			'products' => $products,
			'expiring90' => array_slice($expiring, 0, 15),
			'expiredNotRenewed' => array_slice($expired, 0, 15),
			'meta' => array_merge($summary['meta'], [
				// NN-04: either cap (companies scope fetch or agreements fetch)
				// hitting its 5,000 ceiling means figures may be partial — the
				// flag must fire, never silently understate a book.
				'truncated' => count($agreements) >= 5000 || count($companyIds) >= 5000,
				'workspaceId' => $workspaceId,
				'agreementCount' => count($agreements),
				'activeAgreements' => $activeAgreements,
				'renewals90Count' => count($expiring),
				'expiring90Count' => count($expiring),
				'expiredNotRenewedCount' => count($expired),
			]),
		];
	}

	/**
	 * @param \OCA\CustomerCheck\Db\Agreement $a
	 * @return array<string, mixed>
	 */
	private static function revenueRow(object $a): array
	{
		return [
			'kind' => (string)$a->getKind(),
			'status' => (string)$a->getStatus(),
			'productCode' => (string)$a->getProductCode(),
			'amountCents' => (int)$a->getAmountCents(),
			'startsAt' => $a->getStartsAt(),
			'validUntil' => $a->getValidUntil(),
			'companyId' => (int)$a->getCompanyId(),
			'supersededBy' => $a->getSupersededBy(),
			'label' => (string)$a->getLabel(),
			'notes' => $a->getNotes(),
			'createdAt' => $a->getCreatedAt(),
		];
	}

	/**
	 * @param \OCA\CustomerCheck\Db\Agreement $a
	 * @param array<string, mixed> $row
	 * @param array<string, string> $labels
	 * @return array<string, mixed>
	 */
	private function drilldownRow(object $a, array $row, string $todayYmd, array $labels): array
	{
		$code = trim((string)($row['productCode'] ?? ''));
		if ($code === '') {
			$code = 'custom';
		}
		$validYmd = $row['validUntil'] instanceof \DateTimeInterface
			? $row['validUntil']->format('Y-m-d')
			: '';
		$name = '';
		try {
			$name = (string)$this->companies->findById((int)$a->getCompanyId())->getName();
		} catch (\Throwable) {
			$name = '';
		}
		$daysUntil = 0;
		if ($validYmd !== '') {
			$from = \DateTimeImmutable::createFromFormat('!Y-m-d', $todayYmd);
			$to = \DateTimeImmutable::createFromFormat('!Y-m-d', $validYmd);
			if ($from !== false && $to !== false) {
				$daysUntil = (int)$from->diff($to)->format('%R%a');
			}
		}

		return [
			'agreementId' => (int)$a->getId(),
			'companyId' => (int)$a->getCompanyId(),
			'companyName' => $name,
			'productCode' => $code,
			'productLabel' => $labels[$code] ?? $code,
			'amountCents' => max(0, (int)$a->getAmountCents()),
			'validUntilYmd' => $validYmd,
			'daysUntil' => $daysUntil,
		];
	}

	/** @return array<string, string> code => label (built-in label = code today) */
	private function productLabels(): array
	{
		if ($this->productCodes === null) {
			return [];
		}
		$out = [];
		foreach ($this->productCodes->listAll() as $row) {
			$out[(string)$row['code']] = (string)$row['label'];
		}

		return $out;
	}

	/**
	 * @return list<int> empty = no companies in workspace (never “unscoped”)
	 */
	private function companyIdsForWorkspace(int $workspaceId): array
	{
		if ($workspaceId <= 0) {
			return [];
		}
		$ids = [];
		foreach ($this->companies->search(['workspaceId' => $workspaceId], 5000) as $c) {
			$ids[] = (int)$c->getId();
		}
		return $ids;
	}

	/**
	 * @param array<string, mixed> $filters
	 * @param list<int> $companyIds
	 * @return array<string, mixed>
	 */
	private function withCompanyScope(array $filters, array $companyIds): array
	{
		$filters['companyIds'] = $companyIds;
		return $filters;
	}

	/**
	 * @param list<int> $companyIds
	 * @return list<array<string,mixed>>
	 */
	private function buildOverdue(int $limit, bool $facadeAvailable, array $companyIds, ?int $workspaceId): array
	{
		$manual = $this->mapRows(
			$this->agreements->search($this->withCompanyScope(['invoiceStatus' => 'overdue'], $companyIds), $limit),
			'overdue',
		);
		if (!$facadeAvailable) {
			return $manual;
		}

		$icRows = $this->facades->listOverdueInvoices($limit);
		if ($icRows === []) {
			return $manual;
		}

		/** @var array<string, true> $icRefs */
		$icRefs = [];
		$fromIc = [];
		foreach ($icRows as $inv) {
			$ref = trim((string)($inv['invoiceRef'] ?? ''));
			if ($ref !== '') {
				$icRefs[$ref] = true;
			}
			$pcId = (int)($inv['pcCustomerId'] ?? 0);
			$company = $pcId > 0 ? $this->companies->findByPcCustomerId($pcId) : null;
			$matchedAgreementId = null;
			if ($ref !== '') {
				$match = $this->matchScopedInvoiceRef(
					$this->agreements->findByInvoiceRef($ref),
					$company,
					$companyIds,
				);
				if ($match !== null) {
					$matchedAgreementId = (int)$match->getId();
					if ($company === null) {
						try {
							$company = $this->companies->findById((int)$match->getCompanyId());
						} catch (\Throwable) {
							$company = null;
						}
					}
				}
			}
			if (!$this->companyInScope($company, $companyIds, $workspaceId)) {
				continue;
			}
			$fromIc[] = [
				'agreementId' => $matchedAgreementId,
				'companyId' => $company !== null ? (int)$company->getId() : 0,
				'companyName' => $company !== null ? (string)$company->getName() : '',
				'label' => $ref !== '' ? $ref : (string)($inv['icInvoiceId'] ?? 'invoice'),
				'amountCents' => array_key_exists('remainingCents', $inv)
					? (int)$inv['remainingCents']
					: ((int)($inv['grossTotalCents'] ?? 0) - (int)($inv['paidTotalCents'] ?? 0)),
				'invoiceStatus' => !empty($inv['writtenOff']) ? 'written_off' : 'overdue',
				'invoiceRef' => $ref !== '' ? $ref : null,
				'bucket' => 'overdue',
				'source' => 'invoicecheck',
				'icInvoiceId' => (int)($inv['icInvoiceId'] ?? 0),
				'dueDate' => $inv['dueDate'] ?? null,
				'updatedAt' => null,
				// Facade v3 fields — feature-detect; never invent amounts if keys missing.
				'agingBucket' => array_key_exists('agingBucket', $inv) ? $inv['agingBucket'] : null,
				'daysPastDue' => array_key_exists('daysPastDue', $inv) ? (int)$inv['daysPastDue'] : null,
				'writtenOff' => array_key_exists('writtenOff', $inv) ? (bool)$inv['writtenOff'] : false,
				'remainingCents' => array_key_exists('remainingCents', $inv) ? (int)$inv['remainingCents'] : null,
				'facadeVersion' => array_key_exists('facadeVersion', $inv) ? (int)$inv['facadeVersion'] : null,
			];
			if (count($fromIc) >= $limit) {
				break;
			}
		}

		$manualDeduped = [];
		foreach ($manual as $row) {
			$ref = trim((string)($row['invoiceRef'] ?? ''));
			if ($ref !== '' && isset($icRefs[$ref])) {
				continue;
			}
			$row['source'] = 'crm';
			$manualDeduped[] = $row;
		}

		return array_slice(array_merge($fromIc, $manualDeduped), 0, $limit);
	}

	/**
	 * @param list<\OCA\CustomerCheck\Db\Agreement> $rows
	 * @return list<array<string,mixed>>
	 */
	private function mapRows(array $rows, string $bucket): array
	{
		$items = [];
		foreach ($rows as $a) {
			$name = '';
			try {
				$name = (string)$this->companies->findById((int)$a->getCompanyId())->getName();
			} catch (\Throwable) {
				$name = '';
			}
			$items[] = [
				'agreementId' => (int)$a->getId(),
				'companyId' => (int)$a->getCompanyId(),
				'companyName' => $name,
				'label' => (string)$a->getLabel(),
				'amountCents' => (int)$a->getAmountCents(),
				'invoiceStatus' => (string)$a->getInvoiceStatus(),
				'invoiceRef' => $a->getInvoiceRef(),
				'bucket' => $bucket,
				'source' => 'crm',
				'updatedAt' => $a->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
			];
		}

		return $items;
	}

	/**
	 * @param list<int> $companyIds
	 * @return list<array<string,mixed>>
	 */
	private function buildPaidRecent(int $limit, bool $facadeAvailable, array $companyIds, ?int $workspaceId): array
	{
		$manual = $this->mapPaidRecentCrm($limit, $companyIds);
		if (!$facadeAvailable) {
			return $manual;
		}

		$icRows = $this->facades->listPaidInvoiceSignals($limit);
		if ($icRows === []) {
			return $manual;
		}

		/** @var array<string, true> $icRefs */
		$icRefs = [];
		$fromIc = [];
		foreach ($icRows as $inv) {
			$ref = trim((string)($inv['invoiceRef'] ?? ''));
			if ($ref !== '') {
				$icRefs[$ref] = true;
			}
			$pcId = (int)($inv['pcCustomerId'] ?? 0);
			$company = $pcId > 0 ? $this->companies->findByPcCustomerId($pcId) : null;
			$matchedAgreementId = null;
			if ($ref !== '') {
				$match = $this->matchScopedInvoiceRef(
					$this->agreements->findByInvoiceRef($ref),
					$company,
					$companyIds,
				);
				if ($match !== null) {
					$matchedAgreementId = (int)$match->getId();
					if ($company === null) {
						try {
							$company = $this->companies->findById((int)$match->getCompanyId());
						} catch (\Throwable) {
							$company = null;
						}
					}
				}
			}
			if (!$this->companyInScope($company, $companyIds, $workspaceId)) {
				continue;
			}
			$fromIc[] = [
				'agreementId' => $matchedAgreementId,
				'companyId' => $company !== null ? (int)$company->getId() : 0,
				'companyName' => $company !== null ? (string)$company->getName() : '',
				'label' => $ref !== '' ? $ref : (string)($inv['icInvoiceId'] ?? 'invoice'),
				'amountCents' => (int)($inv['paidTotalCents'] ?? 0),
				'invoiceStatus' => (string)($inv['status'] ?? 'paid'),
				'invoiceRef' => $ref !== '' ? $ref : null,
				'bucket' => 'paid30d',
				'source' => 'invoicecheck',
				'icInvoiceId' => (int)($inv['icInvoiceId'] ?? 0),
				'dueDate' => null,
				'updatedAt' => null,
			];
			if (count($fromIc) >= $limit) {
				break;
			}
		}

		$manualDeduped = [];
		foreach ($manual as $row) {
			$ref = trim((string)($row['invoiceRef'] ?? ''));
			if ($ref !== '' && isset($icRefs[$ref])) {
				continue;
			}
			$row['source'] = 'crm';
			$manualDeduped[] = $row;
		}

		return array_slice(array_merge($fromIc, $manualDeduped), 0, $limit);
	}

	/**
	 * @param list<int> $companyIds
	 * @return list<array<string,mixed>>
	 */
	private function mapPaidRecentCrm(int $limit, array $companyIds): array
	{
		$cutoff = DateMath::addDays($this->timeFactory->getDateTime(), -30);
		$rows = $this->agreements->search($this->withCompanyScope(['invoiceStatus' => 'paid'], $companyIds), $limit * 2);
		$recent = [];
		foreach ($rows as $a) {
			$updated = $a->getUpdatedAt();
			if ($updated === null || $updated < $cutoff) {
				continue;
			}
			$recent[] = $a;
			if (count($recent) >= $limit) {
				break;
			}
		}

		return $this->mapRows($recent, 'paid30d');
	}

	/**
	 * Pick at most one agreement for an IC invoice ref inside the active book.
	 * Never returns a foreign-workspace agreement when refs collide (§14.3 / §20).
	 *
	 * @param list<\OCA\CustomerCheck\Db\Agreement> $candidates
	 * @param list<int> $companyIds
	 */
	private function matchScopedInvoiceRef(
		array $candidates,
		?\OCA\CustomerCheck\Db\Company $pcCompany,
		array $companyIds,
	): ?\OCA\CustomerCheck\Db\Agreement {
		if ($candidates === [] || $companyIds === []) {
			return null;
		}

		$allowed = $companyIds;
		if ($pcCompany !== null) {
			$pcId = (int)$pcCompany->getId();
			if (!in_array($pcId, $companyIds, true)) {
				return null;
			}
			$allowed = [$pcId];
		}

		$scoped = array_values(array_filter(
			$candidates,
			static fn ($a): bool => in_array((int)$a->getCompanyId(), $allowed, true),
		));

		// Ambiguous within the pin — do not guess which contract the invoice belongs to.
		return count($scoped) === 1 ? $scoped[0] : null;
	}

	/**
	 * @param \OCA\CustomerCheck\Db\Company|null $company
	 * @param list<int> $companyIds
	 */
	private function companyInScope($company, array $companyIds, ?int $workspaceId): bool
	{
		if ($companyIds === [] || $company === null) {
			return false;
		}
		$id = (int)$company->getId();
		if (!in_array($id, $companyIds, true)) {
			return false;
		}
		if ($workspaceId !== null && $workspaceId > 0) {
			return (int)($company->getWorkspaceId() ?? 0) === $workspaceId;
		}
		return false;
	}
}
