<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Support\WinChance;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Lock\ILockingProvider;

/** Team Coaching Board — product §13. */
class CoachingService
{
	public function __construct(
		private readonly IDBConnection $db,
		private readonly WorkspaceService $workspaces,
		private readonly ChaseService $chase,
		private readonly PromiseService $promises,
		private readonly CoverageService $coverage,
		private readonly EscalationService $escalations,
		private readonly AccountPlanService $plans,
		private readonly OooCoverService $oooCover,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l10n,
		private readonly \OCP\IUserManager $userManager,
		private readonly ILockingProvider $locking,
		private readonly ?NotificationService $notifications = null,
	) {
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, selfOnly: bool, escalations: list<array<string, mixed>>, summary: array{people: int, stuck: int}}
	 */
	public function board(int $workspaceId, string $userId, string $role, bool $isAppAdmin): array
	{
		if (!WorkspaceCapability::canOpenTeamBoard($role, $isAppAdmin)) {
			throw ValidationException::field(Constants::ERR_WS_ROLE, 'team', $this->l10n->t('Viewers cannot open the Team board.'));
		}
		$seeAll = WorkspaceCapability::teamSeesAllRows($role, $isAppAdmin);
		$members = $this->ensureViewerIsMember($workspaceId, $userId, $isAppAdmin);
		$today = $this->timeFactory->getDateTime();
		$plans = $this->plans->listForWorkspace($workspaceId);
		// One workspace chase pass — never N× myChase (Today embeds this board).
		$chaseByOwner = $this->chase->chaseByOwnerForWorkspace($workspaceId, $today);
		$promisesDue = $this->promises->dueSoon($workspaceId, $today, 0);
		$oooActive = $this->oooCover->listActive($workspaceId, $today);
		$missedByOwner = $this->missedCommitmentsByOwner($workspaceId, $today);
		$checklistOverdueByOwner = $this->overdueChecklistCountsByOwner($workspaceId, $today);
		// Coverage gaps are display-only on Team (not StuckLogic). Compute once per
		// owned company — never N× myAccounts (each scans the whole workspace).
		$coverageGapsByOwner = $this->coverageGapCountsByOwner($workspaceId);
		$rows = [];
		$stuckCount = 0;
		foreach ($members as $m) {
			$uid = (string)$m->getUserId();
			if (!$seeAll && $uid !== $userId) {
				continue;
			}
			// Stuck truth must use direct ownership — never inflate via OOO cover (§13.4).
			$chase = $chaseByOwner[$uid] ?? [];
			$quoteOld = 0;
			$commitCents = 0;
			foreach ($chase as $d) {
				if (($d['quoteAgeDays'] ?? 0) >= 14) {
					$quoteOld++;
				}
				$bucket = $d['forecastBucket'] ?? null;
				if (WinChance::isHighConfidence(is_string($bucket) ? $bucket : null)) {
					$commitCents += max(0, (int)($d['valueCents'] ?? 0));
				}
			}
			$promiseOverdue = 0;
			foreach ($promisesDue as $p) {
				if (($p['ownerUserId'] ?? '') === $uid) {
					$promiseOverdue++;
				}
			}
			$coverageGaps = (int)($coverageGapsByOwner[$uid] ?? 0);
			$planStalled = false;
			foreach ($plans as $plan) {
				if (($plan['ownerUserId'] ?? '') === $uid && ($plan['health'] ?? '') === 'stalled') {
					$planStalled = true;
				}
			}
			$commitmentMissed = (int)($missedByOwner[$uid] ?? 0);
			$checklistOverdue = (int)($checklistOverdueByOwner[$uid] ?? 0);
			$signals = [
				'chaseCount' => count($chase),
				'promiseOverdue' => $promiseOverdue,
				'planStalled' => $planStalled,
				'commitmentMissed' => $commitmentMissed,
				'checklistOverdue' => $checklistOverdue,
			];
			$ooo = $this->oooRowForUser($oooActive, $uid);
			$stuck = StuckLogic::isStuck($signals);
			if ($stuck) {
				$stuckCount++;
			}
			$memberRole = (string)$m->getRole();
			$rows[] = [
				'userId' => $uid,
				'displayName' => $this->displayNameFor($uid),
				'role' => $memberRole,
				'roleLabel' => $this->roleLabel($memberRole),
				'stuck' => $stuck,
				'stuckScore' => StuckLogic::stuckScore($signals),
				'chase' => count($chase),
				'quote14' => $quoteOld,
				'coverageGaps' => $coverageGaps,
				'overdueWork' => $promiseOverdue + $checklistOverdue,
				'checklistOverdue' => $checklistOverdue,
				'commitCents' => $commitCents,
				'forecastDisclaimer' => $this->l10n->t('Planning labels — not expected cash.'),
				'ooo' => $ooo,
			];
		}
		return [
			'rows' => $rows,
			'selfOnly' => !$seeAll,
			'escalations' => $seeAll ? $this->escalations->listOpen($workspaceId) : [],
			'summary' => [
				'people' => count($rows),
				'stuck' => $stuckCount,
			],
		];
	}

	/**
	 * App admins can open Team without a membership row — then the board is empty forever.
	 * Heal only for app admins (idempotent addMember as manager). Never re-add a non-admin
	 * who was intentionally removed mid-request.
	 *
	 * @return list<\OCA\CustomerCheck\Db\WorkspaceMember>
	 */
	private function ensureViewerIsMember(int $workspaceId, string $userId, bool $isAppAdmin): array
	{
		$members = $this->workspaces->listMembers($workspaceId);
		foreach ($members as $m) {
			if ((string)$m->getUserId() === $userId) {
				return $members;
			}
		}
		if (!$isAppAdmin) {
			return $members;
		}
		$this->workspaces->addMember($workspaceId, $userId, 'manager', true, $userId);

		return $this->workspaces->listMembers($workspaceId);
	}

	private function displayNameFor(string $userId): string
	{
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return $userId;
		}
		$name = trim((string)$user->getDisplayName());

		return $name !== '' ? $name : $userId;
	}

	private function roleLabel(string $role): string
	{
		return match ($role) {
			'manager' => $this->l10n->t('Manager'),
			'member' => $this->l10n->t('Member'),
			'viewer' => $this->l10n->t('Viewer'),
			default => $role !== '' ? $role : $this->l10n->t('Member'),
		};
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public function setOoo(int $workspaceId, array $data, string $actor): array
	{
		$primary = trim((string)($data['primaryUserId'] ?? ''));
		$backup = trim((string)($data['backupUserId'] ?? ''));
		$starts = new \DateTimeImmutable((string)($data['startsOn'] ?? ''));
		$ends = new \DateTimeImmutable((string)($data['endsOn'] ?? ''));
		// Serialize validate+insert per primary so two managers cannot land overlapping
		// covers for the same person (TOCTOU on listAll → INSERT).
		$lockKey = 'crm_ooo/' . $workspaceId . '/' . $primary;
		$this->locking->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			// Cover targets are workspace members, never free-text uids
			// (§13.5 mass-assignment gate).
			$this->workspaces->assertOwnerCandidate($workspaceId, $primary, 'primaryUserId');
			$this->workspaces->assertOwnerCandidate($workspaceId, $backup, 'backupUserId');
			$existing = $this->oooCover->listAll($workspaceId);
			$err = OooLogic::validate($primary, $backup, $starts, $ends, $existing);
			if ($err !== null) {
				throw ValidationException::field($err, 'ooo', $this->l10n->t('OOO cover could not be saved.'));
			}
			$now = $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
			$ins = $this->db->getQueryBuilder();
			$ins->insert('crm_ooo')->values([
				'workspace_id' => $ins->createNamedParameter($workspaceId),
				'primary_user_id' => $ins->createNamedParameter($primary),
				'backup_user_id' => $ins->createNamedParameter($backup),
				'starts_on' => $ins->createNamedParameter($starts->format('Y-m-d')),
				'ends_on' => $ins->createNamedParameter($ends->format('Y-m-d')),
				'status' => $ins->createNamedParameter('scheduled'),
				'created_by' => $ins->createNamedParameter($actor),
				'created_at' => $ins->createNamedParameter($now),
				'updated_at' => $ins->createNamedParameter($now),
			])->executeStatement();
			return ['id' => (int)$this->db->lastInsertId('crm_ooo'), 'primaryUserId' => $primary, 'backupUserId' => $backup];
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Bulk reassign — atomic, ≤200, confirm by typing from-user name.
	 *
	 * Accepts either explicit id lists **or** `entityTypes` (deals/accounts/promises/commitments/checklist/activities)
	 * which resolves owned open work for `$from` inside the workspace.
	 *
	 * Activities have no `workspace_id` — scoped via company join (same ACL pattern as deals).
	 *
	 * @param array{
	 *   fromUserId?: string, toUserId?: string, confirmName?: string,
	 *   fromUser?: string, toUser?: string, confirmFromUserName?: string,
	 *   dealIds?: list<int>, companyIds?: list<int>, promiseIds?: list<int>, commitmentIds?: list<int>,
	 *   checklistItemIds?: list<int>, activityIds?: list<int>,
	 *   entityTypes?: list<string>
	 * } $data
	 */
	public function bulkReassign(int $workspaceId, array $data, string $actor): array
	{
		$from = trim((string)($data['fromUserId'] ?? $data['fromUser'] ?? ''));
		$to = trim((string)($data['toUserId'] ?? $data['toUser'] ?? ''));
		$confirm = trim((string)($data['confirmName'] ?? $data['confirmFromUserName'] ?? ''));
		if ($from === '' || $to === '' || !hash_equals($from, $confirm)) {
			throw ValidationException::field(Constants::ERR_VALIDATION, 'confirmName', $this->l10n->t('Confirm reassignment from the selected colleague before continuing.'));
		}
		if ($from === $to) {
			throw ValidationException::field(Constants::ERR_VALIDATION, 'toUserId', $this->l10n->t('Pick a different colleague to receive the work.'));
		}
		$this->assertWorkspaceMember($workspaceId, $to, 'toUserId');

		$dealIds = array_values(array_map('intval', $data['dealIds'] ?? []));
		$companyIds = array_values(array_map('intval', $data['companyIds'] ?? []));
		$promiseIds = array_values(array_map('intval', $data['promiseIds'] ?? []));
		$commitmentIds = array_values(array_map('intval', $data['commitmentIds'] ?? []));
		$checklistIds = array_values(array_map('intval', $data['checklistItemIds'] ?? $data['checklistIds'] ?? []));
		$activityIds = array_values(array_map('intval', $data['activityIds'] ?? []));
		$types = array_values(array_filter(array_map('strval', $data['entityTypes'] ?? [])));

		if ($types !== []) {
			if (in_array('deals', $types, true) || in_array('deal', $types, true)) {
				$dealIds = array_values(array_unique(array_merge($dealIds, $this->idsOwnedBy($workspaceId, 'crm_deal', 'owner_user_id', $from, true))));
			}
			if (in_array('accounts', $types, true) || in_array('account', $types, true) || in_array('companies', $types, true)) {
				$companyIds = array_values(array_unique(array_merge($companyIds, $this->idsOwnedBy($workspaceId, 'crm_company', 'account_owner_user_id', $from, false))));
			}
			if (in_array('promises', $types, true) || in_array('promise', $types, true)) {
				$promiseIds = array_values(array_unique(array_merge($promiseIds, $this->idsOwnedBy($workspaceId, 'crm_cust_prm', 'owner_user_id', $from, false, 'open'))));
			}
			if (in_array('commitments', $types, true) || in_array('commitment', $types, true)) {
				$commitmentIds = array_values(array_unique(array_merge($commitmentIds, $this->idsOwnedBy($workspaceId, 'crm_commit', 'owner_user_id', $from, false, null, ['suggested', 'committed', 'missed']))));
			}
			if (in_array('checklist_items', $types, true) || in_array('checklist', $types, true) || in_array('deal_checklist', $types, true)) {
				if ($this->db->tableExists('crm_deal_cl_item')) {
					$checklistIds = array_values(array_unique(array_merge($checklistIds, $this->idsOwnedBy($workspaceId, 'crm_deal_cl_item', 'assignee_user_id', $from, false, 'open'))));
				}
			}
			if (in_array('activities', $types, true) || in_array('activity', $types, true) || in_array('todos', $types, true)) {
				if ($this->db->tableExists('crm_activity')) {
					$activityIds = array_values(array_unique(array_merge($activityIds, $this->idsOwnedBy($workspaceId, 'crm_activity', 'assignee_user_id', $from, true))));
				}
			}
		}

		$scopedDealIds = $this->filterDealIdsInWorkspace($workspaceId, $dealIds, $from);
		$scopedCompanyIds = $this->filterOwnedRowsInWorkspace($workspaceId, 'crm_company', 'account_owner_user_id', $companyIds, $from);
		$scopedPromiseIds = $this->filterOwnedRowsInWorkspace($workspaceId, 'crm_cust_prm', 'owner_user_id', $promiseIds, $from);
		$scopedCommitmentIds = $this->filterOwnedRowsInWorkspace($workspaceId, 'crm_commit', 'owner_user_id', $commitmentIds, $from);
		$scopedChecklistIds = $this->db->tableExists('crm_deal_cl_item')
			? $this->filterOwnedRowsInWorkspace($workspaceId, 'crm_deal_cl_item', 'assignee_user_id', $checklistIds, $from)
			: [];
		$scopedActivityIds = $this->db->tableExists('crm_activity')
			? $this->filterActivityIdsInWorkspace($workspaceId, $activityIds, $from)
			: [];
		// Recompute total after ACL filter so cross-WS junk cannot pad the count.
		$total = count($scopedDealIds) + count($scopedCompanyIds) + count($scopedPromiseIds)
			+ count($scopedCommitmentIds) + count($scopedChecklistIds) + count($scopedActivityIds);
		if ($total === 0 || $total > Constants::BULK_REASSIGN_MAX) {
			throw ValidationException::field(Constants::ERR_BULK_TOO_LARGE, 'bulk', $this->l10n->t('Select 1–200 items to reassign.'));
		}

		$now = $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			$dealAffected = 0;
			$companyAffected = 0;
			$promiseAffected = 0;
			$commitmentAffected = 0;
			foreach ($scopedDealIds as $id) {
				$qb = $this->db->getQueryBuilder();
				$dealAffected += $qb->update('crm_deal')
					->set('owner_user_id', $qb->createNamedParameter($to))
					->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
					->andWhere($qb->expr()->eq('owner_user_id', $qb->createNamedParameter($from)))
					->executeStatement();
			}
			foreach ($scopedCompanyIds as $id) {
				$qb = $this->db->getQueryBuilder();
				$companyAffected += $qb->update('crm_company')
					->set('account_owner_user_id', $qb->createNamedParameter($to))
					->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
					->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId)))
					->andWhere($qb->expr()->eq('account_owner_user_id', $qb->createNamedParameter($from)))
					->executeStatement();
			}
			foreach ($scopedPromiseIds as $id) {
				$qb = $this->db->getQueryBuilder();
				$promiseAffected += $qb->update('crm_cust_prm')
					->set('owner_user_id', $qb->createNamedParameter($to))
					->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
					->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId)))
					->andWhere($qb->expr()->eq('owner_user_id', $qb->createNamedParameter($from)))
					->executeStatement();
			}
			foreach ($scopedCommitmentIds as $id) {
				$qb = $this->db->getQueryBuilder();
				$commitmentAffected += $qb->update('crm_commit')
					->set('owner_user_id', $qb->createNamedParameter($to))
					->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
					->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId)))
					->andWhere($qb->expr()->eq('owner_user_id', $qb->createNamedParameter($from)))
					->executeStatement();
			}
			$checklistAffected = 0;
			foreach ($scopedChecklistIds as $id) {
				$qb = $this->db->getQueryBuilder();
				$checklistAffected += $qb->update('crm_deal_cl_item')
					->set('assignee_user_id', $qb->createNamedParameter($to))
					->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
					->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId)))
					->andWhere($qb->expr()->eq('assignee_user_id', $qb->createNamedParameter($from)))
					->executeStatement();
			}
			$activityAffected = 0;
			foreach ($scopedActivityIds as $id) {
				$qb = $this->db->getQueryBuilder();
				$activityAffected += $qb->update('crm_activity')
					->set('assignee_user_id', $qb->createNamedParameter($to))
					->set('updated_at', $qb->createNamedParameter($now))
					->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
					->andWhere($qb->expr()->eq('assignee_user_id', $qb->createNamedParameter($from)))
					->andWhere($qb->expr()->isNull('done_at'))
					->executeStatement();
			}
			$affected = $dealAffected + $companyAffected + $promiseAffected + $commitmentAffected + $checklistAffected + $activityAffected;
			// Concurrent claim/edit between filter and UPDATE must not report fake success.
			if ($affected !== $total) {
				$this->db->rollBack();
				throw ValidationException::field(
					Constants::ERR_CONFLICT_STALE,
					'bulk',
					$this->l10n->t('Ownership changed while reassigning. Refresh and try again.'),
				);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		$this->notifyChecklistBulkReassign($workspaceId, $scopedChecklistIds, $to, $actor);
		$this->notifyActivityBulkReassign($workspaceId, $scopedActivityIds, $to, $actor);

		return [
			'reassigned' => $affected,
			'fromUserId' => $from,
			'toUserId' => $to,
			'actor' => $actor,
			'counts' => [
				'deals' => $dealAffected,
				'accounts' => $companyAffected,
				'promises' => $promiseAffected,
				'commitments' => $commitmentAffected,
				'checklistItems' => $checklistAffected,
				'activities' => $activityAffected,
			],
		];
	}

	/**
	 * Restrict explicit deal ids to this workspace + from-owner (ACL — no cross-WS injection).
	 *
	 * @param list<int> $dealIds
	 * @return list<int>
	 */
	private function filterDealIdsInWorkspace(int $workspaceId, array $dealIds, string $from): array
	{
		$dealIds = array_values(array_unique(array_filter(array_map('intval', $dealIds), static fn (int $id): bool => $id > 0)));
		if ($dealIds === [] || !$this->db->tableExists('crm_deal')) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('d.id')
			->from('crm_deal', 'd')
			->innerJoin('d', 'crm_company', 'c', $qb->expr()->eq('d.company_id', 'c.id'))
			->where($qb->expr()->eq('c.workspace_id', $qb->createNamedParameter($workspaceId)))
			->andWhere($qb->expr()->eq('d.owner_user_id', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->in(
				'd.id',
				$qb->createNamedParameter($dealIds, IQueryBuilder::PARAM_INT_ARRAY),
			));
		$r = $qb->executeQuery();
		$ids = [];
		while ($row = $r->fetch()) {
			$ids[] = (int)$row['id'];
		}
		$r->closeCursor();
		return $ids;
	}

	/**
	 * Restrict open activity ids to this workspace + from-assignee (company join — no workspace_id on crm_activity).
	 *
	 * @param list<int> $activityIds
	 * @return list<int>
	 */
	private function filterActivityIdsInWorkspace(int $workspaceId, array $activityIds, string $from): array
	{
		$activityIds = array_values(array_unique(array_filter(array_map('intval', $activityIds), static fn (int $id): bool => $id > 0)));
		if ($activityIds === [] || !$this->db->tableExists('crm_activity')) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('a.id')
			->from('crm_activity', 'a')
			->innerJoin('a', 'crm_company', 'c', $qb->expr()->eq('a.company_id', 'c.id'))
			->where($qb->expr()->eq('c.workspace_id', $qb->createNamedParameter($workspaceId)))
			->andWhere($qb->expr()->eq('a.assignee_user_id', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->isNull('a.done_at'))
			->andWhere($qb->expr()->in(
				'a.id',
				$qb->createNamedParameter($activityIds, IQueryBuilder::PARAM_INT_ARRAY),
			));
		$r = $qb->executeQuery();
		$ids = [];
		while ($row = $r->fetch()) {
			$ids[] = (int)$row['id'];
		}
		$r->closeCursor();

		return $ids;
	}

	private function assertWorkspaceMember(int $workspaceId, string $userId, string $field): void
	{
		// Stale member rows can outlive the account (listener failure or
		// legacy rows) — a membership row alone must never satisfy the check
		// for a uid that no longer exists.
		if ($userId !== '' && $this->userManager->userExists($userId)) {
			foreach ($this->workspaces->listMembers($workspaceId) as $m) {
				if ((string)$m->getUserId() === $userId) {
					return;
				}
			}
		}
		throw ValidationException::field(
			Constants::ERR_VALIDATION,
			$field,
			$this->l10n->t('Pick a colleague in this workspace.'),
		);
	}

	/**
	 * Restrict explicit row ids to this workspace + from-owner.
	 *
	 * @param list<int> $ids
	 * @return list<int>
	 */
	private function filterOwnedRowsInWorkspace(
		int $workspaceId,
		string $table,
		string $ownerCol,
		array $ids,
		string $from,
	): array {
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
		if ($ids === [] || !$this->db->tableExists($table)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($table)
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId)))
			->andWhere($qb->expr()->eq($ownerCol, $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->in(
				'id',
				$qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY),
			));
		$r = $qb->executeQuery();
		$out = [];
		while ($row = $r->fetch()) {
			$out[] = (int)$row['id'];
		}
		$r->closeCursor();

		return $out;
	}

	/** @return list<int>
	 */
	private function idsOwnedBy(
		int $workspaceId,
		string $table,
		string $ownerCol,
		string $from,
		bool $joinCompanyWorkspace,
		?string $statusEq = null,
		?array $statusIn = null,
	): array {
		if (!$this->db->tableExists($table)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		if ($joinCompanyWorkspace) {
			$qb->select('d.id')
				->from($table, 'd')
				->innerJoin('d', 'crm_company', 'c', $qb->expr()->eq('d.company_id', 'c.id'))
				->where($qb->expr()->eq('c.workspace_id', $qb->createNamedParameter($workspaceId)))
				->andWhere($qb->expr()->eq('d.' . $ownerCol, $qb->createNamedParameter($from)));
			if ($table === 'crm_deal') {
				$qb->andWhere($qb->expr()->neq('d.stage', $qb->createNamedParameter('won')))
					->andWhere($qb->expr()->neq('d.stage', $qb->createNamedParameter('lost')));
			}
			if ($table === 'crm_activity') {
				$qb->andWhere($qb->expr()->isNull('d.done_at'));
			}
		} else {
			$qb->select('id')->from($table)
				->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId)))
				->andWhere($qb->expr()->eq($ownerCol, $qb->createNamedParameter($from)));
			if ($statusEq !== null) {
				$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($statusEq)));
			}
			if ($statusIn !== null && $statusIn !== []) {
				$qb->andWhere($qb->expr()->in(
					'status',
					$qb->createNamedParameter($statusIn, IQueryBuilder::PARAM_STR_ARRAY),
				));
			}
		}
		$qb->setMaxResults(Constants::BULK_REASSIGN_MAX);
		$r = $qb->executeQuery();
		$ids = [];
		while ($row = $r->fetch()) {
			$ids[] = (int)$row['id'];
		}
		$r->closeCursor();
		return $ids;
	}

	/**
	 * @param list<array<string, mixed>> $oooActive
	 * @return array<string, mixed>|null
	 */
	private function oooRowForUser(array $oooActive, string $userId): ?array
	{
		foreach ($oooActive as $row) {
			if (($row['primaryUserId'] ?? '') === $userId) {
				return $row + ['covering' => false];
			}
			if (($row['backupUserId'] ?? '') === $userId) {
				return $row + ['covering' => true, 'coveringPrimary' => $row['primaryUserId']];
			}
		}

		return null;
	}

	/** @deprecated kept for callers; prefer {@see oooRowForUser} with a hoisted list */
	private function activeOoo(int $workspaceId, string $userId, \DateTimeInterface $today): ?array
	{
		return $this->oooRowForUser($this->oooCover->listActive($workspaceId, $today), $userId);
	}

	/**
	 * @return array<string, int> owner uid → gap count
	 */
	private function coverageGapCountsByOwner(int $workspaceId): array
	{
		$counts = [];
		foreach ($this->coverage->gapCountsByAccountOwner($workspaceId) as $uid => $n) {
			$counts[(string)$uid] = (int)$n;
		}

		return $counts;
	}

	/**
	 * @return array<string, int>
	 */
	private function missedCommitmentsByOwner(int $workspaceId, \DateTimeInterface $today): array
	{
		if (!$this->db->tableExists('crm_commit')) {
			return [];
		}
		$weekKey = BriefLogic::isoWeekKey((clone \DateTimeImmutable::createFromInterface($today))->modify('-7 days'));
		$qb = $this->db->getQueryBuilder();
		$qb->select('owner_user_id')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->from('crm_commit')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId)))
			->andWhere($qb->expr()->eq('week_key', $qb->createNamedParameter($weekKey)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('missed')))
			->groupBy('owner_user_id');
		$r = $qb->executeQuery();
		$out = [];
		while ($row = $r->fetch()) {
			$out[(string)$row['owner_user_id']] = (int)$row['cnt'];
		}
		$r->closeCursor();

		return $out;
	}

	/**
	 * Open deal-checklist items past due, counted by assignee (Team stuck — US-DC-03).
	 *
	 * @return array<string, int>
	 */
	private function overdueChecklistCountsByOwner(int $workspaceId, \DateTimeInterface $today): array
	{
		if (!$this->db->tableExists('crm_deal_cl_item')) {
			return [];
		}
		$todayYmd = $today->format('Y-m-d');
		$qb = $this->db->getQueryBuilder();
		$qb->select('assignee_user_id')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->from('crm_deal_cl_item')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('open')))
			->andWhere($qb->expr()->isNotNull('assignee_user_id'))
			->andWhere($qb->expr()->isNotNull('due_on'))
			->andWhere($qb->expr()->lt('due_on', $qb->createNamedParameter($todayYmd)))
			->groupBy('assignee_user_id');
		$r = $qb->executeQuery();
		$out = [];
		while ($row = $r->fetch()) {
			$uid = trim((string)($row['assignee_user_id'] ?? ''));
			if ($uid === '') {
				continue;
			}
			$out[$uid] = (int)$row['cnt'];
		}
		$r->closeCursor();

		return $out;
	}

	/**
	 * After bulk checklist reassign — wake the new assignee once per item (AC US-DC-03).
	 *
	 * @param list<int> $itemIds
	 */
	private function notifyChecklistBulkReassign(int $workspaceId, array $itemIds, string $toUserId, string $actor): void
	{
		if ($this->notifications === null || $itemIds === [] || $toUserId === '' || $toUserId === $actor) {
			return;
		}
		if (!$this->db->tableExists('crm_deal_cl_item')) {
			return;
		}
		foreach (array_chunk(array_values($itemIds), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('i.id')
				->selectAlias('i.title', 'item_title')
				->selectAlias('i.company_id', 'company_id')
				->selectAlias('i.deal_id', 'deal_id')
				->selectAlias('i.due_on', 'due_on')
				->selectAlias('d.title', 'deal_title')
				->selectAlias('c.name', 'company_name')
				->from('crm_deal_cl_item', 'i')
				->leftJoin('i', 'crm_deal', 'd', $qb->expr()->eq('i.deal_id', 'd.id'))
				->leftJoin('i', 'crm_company', 'c', $qb->expr()->eq('i.company_id', 'c.id'))
				->where($qb->expr()->eq('i.workspace_id', $qb->createNamedParameter($workspaceId)))
				->andWhere($qb->expr()->eq('i.assignee_user_id', $qb->createNamedParameter($toUserId)))
				->andWhere($qb->expr()->in('i.id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$r = $qb->executeQuery();
			while ($row = $r->fetch()) {
				$itemId = (int)$row['id'];
				$this->notifications->notifyUser(
					$toUserId,
					Constants::NOTIFY_DEAL_CHECKLIST,
					'deal_checklist_item',
					(string)$itemId,
					[
						'workspaceId' => $workspaceId,
						'companyId' => (int)$row['company_id'],
						'companyName' => (string)($row['company_name'] ?? ''),
						'dealId' => (int)$row['deal_id'],
						'dealTitle' => (string)($row['deal_title'] ?? ''),
						'checklistItemId' => $itemId,
						'title' => (string)($row['item_title'] ?? ''),
						'dueOn' => $row['due_on'] !== null ? (string)$row['due_on'] : null,
					],
				);
			}
			$r->closeCursor();
		}
	}

	/**
	 * After bulk activity assignee move — wake the new assignee once per open to-do.
	 *
	 * @param list<int> $activityIds
	 */
	private function notifyActivityBulkReassign(int $workspaceId, array $activityIds, string $toUserId, string $actor): void
	{
		if ($this->notifications === null || $activityIds === [] || $toUserId === '' || $toUserId === $actor) {
			return;
		}
		if (!$this->db->tableExists('crm_activity')) {
			return;
		}
		foreach (array_chunk(array_values($activityIds), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('a.id')
				->selectAlias('a.title', 'activity_title')
				->selectAlias('a.company_id', 'company_id')
				->selectAlias('a.due_date', 'due_date')
				->selectAlias('c.name', 'company_name')
				->from('crm_activity', 'a')
				->innerJoin('a', 'crm_company', 'c', $qb->expr()->eq('a.company_id', 'c.id'))
				->where($qb->expr()->eq('c.workspace_id', $qb->createNamedParameter($workspaceId)))
				->andWhere($qb->expr()->eq('a.assignee_user_id', $qb->createNamedParameter($toUserId)))
				->andWhere($qb->expr()->isNull('a.done_at'))
				->andWhere($qb->expr()->in('a.id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$r = $qb->executeQuery();
			while ($row = $r->fetch()) {
				$activityId = (int)$row['id'];
				$this->notifications->notifyUser(
					$toUserId,
					Constants::NOTIFY_ACTIVITY_ASSIGNED,
					'activity',
					(string)$activityId,
					[
						'workspaceId' => $workspaceId,
						'companyId' => (int)$row['company_id'],
						'companyName' => (string)($row['company_name'] ?? ''),
						'activityId' => $activityId,
						'title' => (string)($row['activity_title'] ?? ''),
						'dueOn' => $row['due_date'] !== null ? (string)$row['due_date'] : null,
					],
				);
			}
			$r->closeCursor();
		}
	}

	private function countMissedCommitments(int $workspaceId, string $userId, \DateTimeInterface $today): int
	{
		return (int)($this->missedCommitmentsByOwner($workspaceId, $today)[$userId] ?? 0);
	}
}
