<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Support\TicketCompanyLink;
use OCA\CustomerCheck\Support\WinChance;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;

/**
 * Business Pulse — product §9.
 */
class PulseService
{
	public function __construct(
		private readonly CompanyMapper $companyMapper,
		private readonly AgreementMapper $agreementMapper,
		private readonly DealMapper $dealMapper,
		private readonly FacadeProbeService $facades,
		private readonly MoneyService $money,
		private readonly AgreementStatusService $statusService,
		private readonly AccountPlanService $plans,
		private readonly DisplayLabelService $labels,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l10n,
		// FM-06 outcomes source — optional so existing constructions keep
		// working; NC DI resolves it in production.
		private readonly ?ActivityMapper $activities = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function build(int $workspaceId, ?\DateTimeInterface $today = null): array
	{
		$today = $today ?? $this->timeFactory->getDateTime();
		$companies = $this->companyMapper->search(['workspaceId' => $workspaceId, 'status' => 'active'], 500);
		$activeCount = count($companies);

		$moneyDto = $this->money->overview(200, null, $workspaceId);
		$overdueCents = 0;
		foreach ($moneyDto['groups']['overdue'] ?? [] as $row) {
			$overdueCents += max(0, (int)($row['amountCents'] ?? 0));
		}
		$openCents = 0;
		foreach ($moneyDto['groups']['sent'] ?? [] as $row) {
			$openCents += max(0, (int)($row['amountCents'] ?? 0));
		}
		$paid30d = 0;
		foreach ($moneyDto['groups']['paid30d'] ?? [] as $row) {
			$paid30d += max(0, (int)($row['amountCents'] ?? 0));
		}

		$unbilled = PulseLogic::unbilled([
			'pcAvailable' => $this->facades->projectcheckAvailable(),
			'billableKnown' => false,
			'stubOpenHours' => true,
			'openBillableMinutes' => 0,
		]);
		$linkedPcIds = [];
		foreach ($companies as $c) {
			$pcId = (int)($c->getPcCustomerId() ?? 0);
			if ($pcId > 0) {
				$linkedPcIds[$pcId] = $pcId;
			}
		}
		// Prefer real Settlement hours when facade exposes honest billable (v2+).
		if ($this->facades->projectcheckAvailable()) {
			$honest = $this->facades->honestOpenBillableMinutes(array_values($linkedPcIds));
			if (is_array($honest) && !empty($honest['known'])) {
				$unbilled = PulseLogic::unbilled([
					'pcAvailable' => true,
					'billableKnown' => true,
					'stubOpenHours' => false,
					'openBillableMinutes' => (int)($honest['minutes'] ?? 0),
				]);
			}
		}
		$unbilled['hint'] = $this->labels->unbilledHint((string)($unbilled['state'] ?? ''));
		$unbilled['displayValue'] = ($unbilled['state'] ?? '') === 'ok'
			? null
			: '—';

		$waiting = 0;
		if ($this->facades->ticketcheckAvailable()) {
			$tcIndex = TicketCompanyLink::tcIndexForWorkspace($companies);
			$companyIdsInWorkspace = [];
			foreach ($companies as $c) {
				$companyIdsInWorkspace[(int)$c->getId()] = true;
			}
			$inBook = [];
			foreach ($this->facades->listWaitingTickets(50) as $ticket) {
				if (!TicketCompanyLink::belongsToWorkspace($ticket, $tcIndex, $companyIdsInWorkspace)) {
					continue;
				}
				$inBook[] = [
					'waiting' => true,
					'status' => (string)($ticket['status'] ?? 'waiting'),
				];
			}
			$waiting = PulseLogic::countWaiting($inBook);
		}

		$renewals30 = 0;
		$attention = [];
		foreach ($this->agreementMapper->findRenewalCandidates(2000, 0, $workspaceId) as $a) {
			$co = null;
			try {
				$co = $this->companyMapper->findById((int)$a->getCompanyId());
			} catch (\Throwable) {
				continue;
			}
			if ((int)($co->getWorkspaceId() ?? 0) !== $workspaceId) {
				continue;
			}
			$days = $this->statusService->daysUntilExpiry($a->getValidUntil(), $today);
			if ($days !== null && $days <= 30) {
				$renewals30++;
			}
			if ($days !== null && $days <= 7 && count($attention) < 25) {
				$product = trim((string)($a->getProductCode() ?? ''));
				$companyName = (string)$co->getName();
				$attention[] = [
					'kind' => 'renewal_hot',
					'kindLabel' => $this->labels->pulseAttentionKind('renewal_hot'),
					'label' => $product !== ''
						? $companyName . ' · ' . $product
						: $companyName,
					'companyId' => (int)$co->getId(),
					'amountCents' => (int)$a->getAmountCents() ?: null,
					'daysUntil' => $days,
				];
			}
		}

		$pipelineCents = 0;
		$weightedPipelineCents = 0;
		foreach ($this->dealMapper->search(['openOnly' => true, 'workspaceId' => $workspaceId], 500) as $d) {
			$value = max(0, (int)$d->getValueCents());
			$pipelineCents += $value;
			// RO-FM-04: weighted by forecast bucket (25/50/75/100); unknown → 0.
			$percent = match (WinChance::normalize($d->getForecastBucket())) {
				'pipeline' => 25,
				'upside' => 50,
				'commit' => 75,
				'certain' => 100,
				default => 0,
			};
			$weightedPipelineCents += (int)round($value * $percent / 100);
		}

		// RO-FM-04 (NN-07): revenue keys come from the single RevenueLogic
		// definition via MoneyService. A fetch failure must throw into the
		// existing Pulse error path — never publish a false zero.
		$revenue = $this->money->revenueSummary($workspaceId, $today);
		$revenueTotals = $revenue['totals'] ?? [];

		$openProjects = 0;
		$linkDebt = [];
		$caps = $this->facades->capabilityMatrix();
		$pcCapable = !empty($caps['projectcheck']) && $this->facades->projectcheckAvailable();
		foreach ($companies as $c) {
			$pcId = (int)($c->getPcCustomerId() ?? 0);
			if ($pcCapable && $pcId > 0) {
				foreach ($this->facades->listProjectsForCustomer($pcId, 50) as $proj) {
					$status = mb_strtolower((string)($proj['status'] ?? 'active'));
					if (!in_array($status, ['done', 'closed', 'cancelled', 'archived'], true)) {
						$openProjects++;
					}
				}
			}
			$missing = PulseLogic::linkDebt([
				'pcCapable' => !empty($caps['projectcheck']),
				'tcCapable' => !empty($caps['ticketcheck']),
				'filesCapable' => true,
				'pcLinked' => $pcId > 0,
				'tcLinked' => (int)($c->getTcCustomerId() ?? 0) > 0,
				'filesLinked' => (int)($c->getFilesFolderId() ?? 0) > 0,
			]);
			if ($missing !== []) {
				$linkDebt[] = [
					'companyId' => (int)$c->getId(),
					'name' => (string)$c->getName(),
					'missing' => $missing,
				];
			}
		}

		foreach (($moneyDto['groups']['overdue'] ?? []) as $row) {
			if (count($attention) >= 25) {
				break;
			}
			$invoiceLabel = trim((string)($row['label'] ?? $row['companyName'] ?? ''));
			$item = [
				'kind' => 'overdue_invoice',
				'kindLabel' => $this->labels->pulseAttentionKind('overdue_invoice'),
				'label' => $invoiceLabel !== ''
					? $invoiceLabel
					: $this->l10n->t('Overdue invoice'),
				'companyId' => $row['companyId'] ?? null,
				'amountCents' => $row['amountCents'] ?? null,
			];
			// Facade v3 — feature-detect only; never invent aging when keys missing.
			if (array_key_exists('agingBucket', $row) && $row['agingBucket'] !== null && $row['agingBucket'] !== '') {
				$item['agingBucket'] = $row['agingBucket'];
				$item['agingBucketLabel'] = $this->labels->agingBucket(
					is_string($row['agingBucket']) ? $row['agingBucket'] : null
				);
			}
			if (array_key_exists('daysPastDue', $row) && $row['daysPastDue'] !== null) {
				$item['daysPastDue'] = (int)$row['daysPastDue'];
			}
			$attention[] = $item;
		}
		try {
			foreach ($this->plans->listForWorkspace($workspaceId) as $plan) {
				if (count($attention) >= 25) {
					break;
				}
				$health = (string)($plan['health'] ?? '');
				if ($health === 'stalled' || $health === 'at_risk') {
					$kind = 'plan_' . $health;
					$goal = trim((string)($plan['goal'] ?? ''));
					$companyName = trim((string)($plan['companyName'] ?? ''));
					$title = $goal !== '' ? $goal : ($companyName !== '' ? $companyName : $this->l10n->t('Account plan'));
					$attention[] = [
						'kind' => $kind,
						'kindLabel' => $this->labels->pulseAttentionKind($kind),
						'label' => $title . ' · ' . $this->labels->planHealth($health),
						'companyId' => $plan['companyId'] ?? null,
						'amountCents' => null,
					];
				}
			}
		} catch (\Throwable) {
			// Plans optional on warm installs mid-migration.
		}

		return [
			'workspaceId' => $workspaceId,
			// No tax/GoBD disclaimer chrome — Pulse is an ops glance; honesty lives in docs/Store ban-list.
			'updatedAt' => $today->format(DATE_ATOM),
			'metrics' => [
				'activeCustomers' => $activeCount,
				'overdueCents' => $overdueCents,
				'openCents' => $openCents,
				'paid30dCents' => $paid30d,
				'unbilled' => $unbilled,
				'openProjects' => $openProjects,
				'waitingTickets' => $waiting,
				'renewals30d' => $renewals30,
				'pipelineCents' => $pipelineCents,
				// RO-FM-04 additive keys (MH-05: pre-existing keys unchanged).
				'arrCents' => (int)($revenueTotals['arrCents'] ?? 0),
				'renewals90dCents' => (int)($revenueTotals['renewals90dCents'] ?? 0),
				'expiredNotRenewed90dCents' => (int)($revenueTotals['expiredNotRenewed90dCents'] ?? 0),
				'expiredNotRenewed90dCount' => (int)($revenueTotals['expiredNotRenewed90dCount'] ?? 0),
				'weightedPipelineCents' => $weightedPipelineCents,
			],
			'attention' => $attention,
			'linkDebt' => array_slice($linkDebt, 0, 50),
			'fedBy' => [
				'projectcheck' => $this->facades->projectcheckAvailable(),
				'invoicecheck' => $this->facades->invoicecheckAvailable(),
				'ticketcheck' => $this->facades->ticketcheckAvailable(),
			],
		];
	}

	/**
	 * Funnel & leakage snapshot (RO-FM-06) — closed-window win/loss over the
	 * last 365 days plus a current-stage open snapshot. No historical
	 * stage-conversion claim exists in this payload (Q4: stage history is
	 * not stored queryably; openByStage is current state only).
	 *
	 * Fail-closed: workspace ≤ 0 returns the zero shape without touching
	 * the deal mapper (never blend books).
	 *
	 * @return array{
	 *   wonCount: int, lostCount: int, closedCount: int, openCount: int,
	 *   winRatePercent: float|null, wonCents: int, lostCents: int,
	 *   byLostReason: array<string, array{label: string, count: int, cents: int}>,
	 *   byLeadSource: array<string, array{label: string, won: int, lost: int}>,
	 *   openByStage: array<string, array{count: int, cents: int}>,
	 *   truncated: bool (true when the 5,000-deal scan cap was reached —
	 *   figures then cover only the first 5,000 deals and the UI says so)
	 * }
	 */
	public function funnel(int $workspaceId, ?\DateTimeInterface $today = null): array
	{
		$empty = [
			'wonCount' => 0,
			'lostCount' => 0,
			'closedCount' => 0,
			'openCount' => 0,
			'winRatePercent' => null,
			'wonCents' => 0,
			'lostCents' => 0,
			'byLostReason' => [],
			'byLeadSource' => [],
			'openByStage' => [],
			'truncated' => false,
		];
		if ($workspaceId <= 0) {
			return $empty;
		}

		$today = $today ?? $this->timeFactory->getDateTime();
		$todayYmd = $today->format('Y-m-d');
		$fromYmd = \DateTimeImmutable::createFromFormat('!Y-m-d', $todayYmd)?->modify('-365 days')?->format('Y-m-d') ?? $todayYmd;

		$won = 0;
		$lost = 0;
		$wonCents = 0;
		$lostCents = 0;
		$byLostReason = [];
		$byLeadSource = [];
		$openByStage = [];
		$openCount = 0;

		$dealRows = $this->dealMapper->search(['workspaceId' => $workspaceId], 5000);
		// Mirror MoneyService::overview()'s cap signalling: hitting the
		// 5,000-row scan cap must surface as `truncated`, never silently
		// understate win/loss figures (revenue-overview matrix known
		// limitation, closed 2026-12-11).
		$truncated = count($dealRows) >= 5000;
		foreach ($dealRows as $d) {
			$stage = trim((string)$d->getStage());
			$value = max(0, (int)$d->getValueCents());
			$isWon = $stage === 'won';
			$isLost = $stage === 'lost';

			if (!$isWon && !$isLost) {
				$openCount++;
				$openByStage[$stage]['count'] = ($openByStage[$stage]['count'] ?? 0) + 1;
				$openByStage[$stage]['cents'] = ($openByStage[$stage]['cents'] ?? 0) + $value;
				continue;
			}

			$closeDate = $d->getStageChangedAt() ?? $d->getUpdatedAt();
			$closeYmd = $closeDate?->format('Y-m-d');
			if ($closeYmd === null || $closeYmd < $fromYmd || $closeYmd > $todayYmd) {
				continue;
			}

			$source = trim((string)($d->getLeadSource() ?? ''));
			if ($source === '') {
				$source = 'other';
			}
			$byLeadSource[$source] ??= ['label' => $this->labels->leadSource($source), 'won' => 0, 'lost' => 0];

			if ($isWon) {
				$won++;
				$wonCents += $value;
				$byLeadSource[$source]['won']++;
			} else {
				$lost++;
				$lostCents += $value;
				$byLeadSource[$source]['lost']++;
				$code = trim((string)($d->getLostReasonCode() ?? ''));
				if ($code === '') {
					$code = 'other';
				}
				$byLostReason[$code] ??= ['label' => $this->labels->lossReasonCode($code), 'count' => 0, 'cents' => 0];
				$byLostReason[$code]['count']++;
				$byLostReason[$code]['cents'] += $value;
			}
		}

		uasort($byLostReason, static fn (array $a, array $b): int
			=> [$b['count'], $a['label']] <=> [$a['count'], $b['label']]);
		uksort($byLeadSource, 'strcmp');
		uksort($openByStage, 'strcmp');

		$closed = $won + $lost;

		return [
			'wonCount' => $won,
			'lostCount' => $lost,
			'closedCount' => $closed,
			'openCount' => $openCount,
			// Null (never 0 %) when nothing closed — UI renders "—".
			'winRatePercent' => $closed > 0 ? round($won / $closed * 100, 1) : null,
			'wonCents' => $wonCents,
			'lostCents' => $lostCents,
			'byLostReason' => $byLostReason,
			'byLeadSource' => $byLeadSource,
			'openByStage' => $openByStage,
			'truncated' => $truncated,
		];
	}

	/**
	 * FM-06 follow-up outcome aggregates — counts only (NN-03/MH-06):
	 * by closed-set outcome code and by deal stage over completed
	 * activities in the workspace window. No company/person/email field
	 * ever enters this payload. Unknown codes bucket under `_other`;
	 * activities without a deal stage under `_none`.
	 *
	 * @return array{workspaceId:int,days:int,from:string,to:string,total:int,byOutcome:array<string,int>,byStage:array<string,int>}
	 */
	public function followupOutcomes(int $workspaceId, int $days = 28, ?\DateTimeInterface $today = null): array
	{
		$effectiveDays = FollowupOutcomeLogic::clampDays($days);
		$today = $today ?? $this->timeFactory->getDateTime();
		$toYmd = $today->format('Y-m-d');
		$from = \DateTimeImmutable::createFromInterface($today)->setTime(0, 0)
			->modify('-' . ($effectiveDays - 1) . ' days');
		$empty = [
			'workspaceId' => $workspaceId,
			'days' => $effectiveDays,
			'from' => $from->format('Y-m-d'),
			'to' => $toYmd,
			'total' => 0,
			'byOutcome' => [],
			'byStage' => [],
		];
		if ($workspaceId <= 0) {
			return $empty;
		}
		$mapper = $this->activityMapper();
		if ($mapper === null) {
			return $empty;
		}
		try {
			$activities = $mapper->findCompletedInWorkspace($from, $today, $workspaceId);
		} catch (\Throwable) {
			return $empty;
		}
		$rows = [];
		$stageByDeal = [];
		foreach ($activities as $activity) {
			$stage = null;
			$dealId = $activity->getDealId();
			if ($dealId !== null && (int)$dealId > 0) {
				$dealId = (int)$dealId;
				if (!array_key_exists($dealId, $stageByDeal)) {
					try {
						$stageByDeal[$dealId] = (string)$this->dealMapper->findById($dealId)->getStage();
					} catch (\Throwable) {
						$stageByDeal[$dealId] = null;
					}
				}
				$stage = $stageByDeal[$dealId];
			}
			$rows[] = ['details' => $activity->getDetails(), 'stage' => $stage];
		}
		$agg = FollowupOutcomeLogic::aggregate($rows);

		return [
			'workspaceId' => $workspaceId,
			'days' => $effectiveDays,
			'from' => $from->format('Y-m-d'),
			'to' => $toYmd,
			'total' => $agg['total'],
			'byOutcome' => $agg['byOutcome'],
			'byStage' => $agg['byStage'],
		];
	}

	private function activityMapper(): ?ActivityMapper
	{
		if ($this->activities !== null) {
			return $this->activities;
		}
		try {
			return class_exists(\OC::class) && isset(\OC::$server)
				? \OC::$server->get(ActivityMapper::class)
				: null;
		} catch (\Throwable) {
			return null;
		}
	}
}
