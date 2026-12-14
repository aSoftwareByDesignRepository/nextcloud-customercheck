<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Db\EmailTouch;
use OCA\CustomerCheck\Db\EmailTouchMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;

/**
 * My Chase queue — product §11 / §13.4 (OOO covering).
 */
class ChaseService
{
	public function __construct(
		private readonly DealMapper $dealMapper,
		private readonly ActivityMapper $activityMapper,
		private readonly CompanyMapper $companyMapper,
		private readonly DealService $dealService,
		private readonly WorkspaceService $workspaces,
		private readonly OooCoverService $oooCover,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l10n,
		// FM-04/FM-07 enrichment deps — optional so existing constructions
		// (unit tests) keep working; NC DI resolves them in production,
		// and a lazy server lookup covers DI gaps. Absent = no demo
		// enrichment (safe direction: silence, never false chase).
		private readonly ?AgreementMapper $agreements = null,
		private readonly ?FacadeProbeService $facades = null,
		private readonly ?EmailTouchMapper $emailTouches = null,
	) {
	}

	/**
	 * One-pass chase index for a workspace — keyed by deal owner uid.
	 * Unowned open chase deals land under '' (claimable).
	 *
	 * Used by Team Coaching so the board is O(deals) not O(members × deals).
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	public function chaseByOwnerForWorkspace(
		int $workspaceId,
		?\DateTimeInterface $today = null,
	): array {
		$today = $today ?? $this->timeFactory->getDateTime();
		$stuckChaseDays = max(1, (int)$this->workspaces->getSettings($workspaceId)['stuckChaseDays']);
		$deals = $this->dealMapper->search(['openOnly' => true, 'workspaceId' => $workspaceId], 500);
		$byOwner = [];
		foreach ($deals as $deal) {
			try {
				$company = $this->companyMapper->findById((int)$deal->getCompanyId());
			} catch (\Throwable) {
				continue;
			}
			// Defense in depth — mapper already scoped; keep filter if join drifts.
			if ((int)($company->getWorkspaceId() ?? 0) !== $workspaceId) {
				continue;
			}
			$owner = (string)($deal->getOwnerUserId() ?? '');
			$openDated = $this->hasOpenDatedActivity((int)$deal->getId());
			$healthy = ChaseLogic::isHealthy($openDated, $deal->getNextActionSkipUntil(), $today);
			$demo = $this->demoContext((int)$deal->getCompanyId());
			$payload = [
				'stage' => (string)$deal->getStage(),
				'ownerUserId' => $deal->getOwnerUserId(),
				'leadSlaDueAt' => $deal->getLeadSlaDueAt(),
				'leadFirstTouchAt' => $deal->getLeadFirstTouchAt(),
				'expectedClose' => $deal->getExpectedClose(),
				'quoteSentOn' => $deal->getQuoteSentOn(),
				'stageChangedAt' => $deal->getStageChangedAt(),
				'healthy' => $healthy,
				'staleDays' => $this->dealService->staleDealDays(),
				'stuckChaseDays' => $stuckChaseDays,
				'testLicenseValidUntil' => $demo['validUntil'],
				'hasPaidAgreementForProduct' => $demo['hasPaid'],
				'lastTouchAt' => $demo['lastTouchAt'],
			];
			$reasons = ChaseLogic::reasons($payload, $today);
			if ($reasons === []) {
				continue;
			}
			$row = $this->dealService->toArray($deal);
			$row['companyName'] = (string)$company->getName();
			$row['companySlug'] = (string)$company->getSlug();
			$row['chaseReasons'] = $reasons;
			$row['primaryReason'] = $reasons[0];
			$row['healthy'] = $healthy;
			// FM-07 usage flags on demo rows only (flags only, no UI, no
			// timestamps/person fields). Probe failure folds to unknown.
			if ($demo['validUntil'] !== null
				&& (in_array('demo_expiring', $reasons, true) || in_array('demo_silent', $reasons, true))
			) {
				$summary = null;
				try {
					$facades = $this->facades();
					$summary = $facades !== null ? $facades->usageSummaryFor($demo['productCode']) : null;
				} catch (\Throwable) {
					$summary = null;
				}
				$row['usageKnown'] = $summary !== null;
				$row['usageSilent'] = $summary !== null
					&& (int)$summary['activeActors30d'] === 0
					&& (int)$summary['entitiesCreated30d'] === 0;
			}
			$byOwner[$owner][] = $row;
		}

		return $byOwner;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function myChase(
		string $userId,
		int $workspaceId,
		?\DateTimeInterface $today = null,
		bool $includeOooCover = true,
	): array {
		$today = $today ?? $this->timeFactory->getDateTime();
		$mineOwners = $includeOooCover
			? $this->oooCover->mineOwnerIds($workspaceId, $userId, $today)
			: [trim($userId)];
		$byOwner = $this->chaseByOwnerForWorkspace($workspaceId, $today);
		$out = [];
		foreach ($mineOwners as $ownerUid) {
			foreach ($byOwner[$ownerUid] ?? [] as $row) {
				$owner = (string)($row['ownerUserId'] ?? '');
				$covering = $owner !== '' && $owner !== $userId;
				$row['covering'] = $covering;
				$row['coveringPrimary'] = $covering ? $owner : null;
				$row['coveringBadge'] = $covering
					? $this->l10n->t('Covering')
					: null;
				$out[] = $row;
			}
		}
		// Unowned claimable chase (owner '') — only on the personal queue when includeOooCover
		// semantics treat them as mine; match prior behaviour: empty owner always included.
		if ($includeOooCover || in_array(trim($userId), $mineOwners, true)) {
			foreach ($byOwner[''] ?? [] as $row) {
				$row['covering'] = false;
				$row['coveringPrimary'] = null;
				$row['coveringBadge'] = null;
				$out[] = $row;
			}
		}
		return $this->sortChaseRows($out);
	}

	/**
	 * Workspace-wide chase queue, flattened + severity-sorted (AI operator /
	 * manager view — every owner's follow-ups in one list, unowned included).
	 * Authorization (who may see all owners' rows) stays in the controller.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function workspaceChase(int $workspaceId, ?\DateTimeInterface $today = null): array
	{
		$out = [];
		foreach ($this->chaseByOwnerForWorkspace($workspaceId, $today) as $owner => $rows) {
			foreach ($rows as $row) {
				$row['ownerUserId'] = (string)($row['ownerUserId'] ?? $owner);
				$out[] = $row;
			}
		}

		return $this->sortChaseRows($out);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function sortChaseRows(array $rows): array
	{
		usort($rows, static function (array $a, array $b): int {
			$order = array_flip(ChaseLogic::REASON_SEVERITY);
			$pa = $order[$a['primaryReason']] ?? 99;
			$pb = $order[$b['primaryReason']] ?? 99;
			if ($pa !== $pb) {
				return $pa <=> $pb;
			}
			return strcmp((string)($a['expectedClose'] ?? '9999'), (string)($b['expectedClose'] ?? '9999'));
		});

		return $rows;
	}

	/**
	 * FM-04 demo context for one company: test-licence agreement (FM-03
	 * marker semantics via {@see RevenueLogic::isTestRow}), whether a paid
	 * agreement exists for the same product, and the latest touch
	 * (email touch or completed activity). Fail-soft: any mapper problem
	 * yields the empty context (no demo reasons — safe direction).
	 *
	 * @return array{validUntil: ?\DateTimeInterface, hasPaid: bool, lastTouchAt: ?\DateTimeInterface, productCode: string}
	 */
	private function demoContext(int $companyId): array
	{
		$empty = ['validUntil' => null, 'hasPaid' => false, 'lastTouchAt' => null, 'productCode' => ''];
		$agreements = $this->agreements();
		if ($agreements === null || $companyId <= 0) {
			return $empty;
		}
		try {
			$rows = $agreements->findByCompany($companyId);
		} catch (\Throwable) {
			return $empty;
		}
		$test = null;
		foreach ($rows as $a) {
			if (RevenueLogic::isTestRow(['label' => (string)$a->getLabel(), 'notes' => (string)($a->getNotes() ?? '')])) {
				$until = $a->getValidUntil();
				if ($test === null || ($until !== null && ($test->getValidUntil() === null || $until < $test->getValidUntil()))) {
					$test = $a;
				}
			}
		}
		if ($test === null) {
			return $empty;
		}
		$product = (string)$test->getProductCode();
		$hasPaid = false;
		foreach ($rows as $a) {
			if ((string)$a->getProductCode() !== $product) {
				continue;
			}
			if (RevenueLogic::isTestRow(['label' => (string)$a->getLabel(), 'notes' => (string)($a->getNotes() ?? '')])) {
				continue;
			}
			if (in_array((string)$a->getStatus(), Constants::AGREEMENT_TERMINAL_STATUSES, true)) {
				continue;
			}
			if ((int)$a->getAmountCents() > 0 || (string)$a->getInvoiceStatus() === 'paid') {
				$hasPaid = true;
				break;
			}
		}

		$lastTouch = null;
		foreach ($this->readEmailTouches($companyId) as $touch) {
			$at = $touch->getOccurredAt();
			if ($at instanceof \DateTimeInterface && ($lastTouch === null || $at > $lastTouch)) {
				$lastTouch = $at;
			}
		}
		foreach ($this->readDoneActivities($companyId) as $act) {
			$at = $act->getDoneAt();
			if ($at instanceof \DateTimeInterface && ($lastTouch === null || $at > $lastTouch)) {
				$lastTouch = $at;
			}
		}

		return [
			'validUntil' => $test->getValidUntil(),
			'hasPaid' => $hasPaid,
			'lastTouchAt' => $lastTouch,
			'productCode' => $product,
		];
	}

	/**
	 * Read-only enrichment fallback: demo-touch reads may be absent or fail,
	 * but no write is permitted inside this boundary.
	 *
	 * @return list<EmailTouch>
	 */
	private function readEmailTouches(int $companyId): array
	{
		try {
			$touches = $this->emailTouches();
			return $touches === null ? [] : $touches->findByCompany($companyId, 20);
		} catch (\Throwable) {
			return [];
		}
	}

	/**
	 * Read-only enrichment fallback: completed activities inform demo staleness;
	 * mutation attempts must never be added to this best-effort path.
	 *
	 * @return list<Activity>
	 */
	private function readDoneActivities(int $companyId): array
	{
		try {
			return $this->activityMapper->search(['companyId' => $companyId, 'doneOnly' => true], 50);
		} catch (\Throwable) {
			return [];
		}
	}

	private function agreements(): ?AgreementMapper
	{
		if ($this->agreements !== null) {
			return $this->agreements;
		}
		try {
			return class_exists(\OC::class) && isset(\OC::$server)
				? \OC::$server->get(AgreementMapper::class)
				: null;
		} catch (\Throwable) {
			return null;
		}
	}

	private function facades(): ?FacadeProbeService
	{
		if ($this->facades !== null) {
			return $this->facades;
		}
		try {
			return class_exists(\OC::class) && isset(\OC::$server)
				? \OC::$server->get(FacadeProbeService::class)
				: null;
		} catch (\Throwable) {
			return null;
		}
	}

	private function emailTouches(): ?EmailTouchMapper
	{
		if ($this->emailTouches !== null) {
			return $this->emailTouches;
		}
		try {
			return class_exists(\OC::class) && isset(\OC::$server)
				? \OC::$server->get(EmailTouchMapper::class)
				: null;
		} catch (\Throwable) {
			return null;
		}
	}

	private function hasOpenDatedActivity(int $dealId): bool
	{
		foreach ($this->activityMapper->search(['dealId' => $dealId, 'openOnly' => true], 50) as $a) {
			if ($a->getDueDate() !== null) {
				return true;
			}
		}
		return false;
	}
}
