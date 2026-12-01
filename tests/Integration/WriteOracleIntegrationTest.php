<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Integration;

use OCA\CustomerCheck\AppInfo\Application;
use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Workspace;
use OCA\CustomerCheck\Db\WorkspaceMapper;
use OCA\CustomerCheck\Service\AccountPlanService;
use OCA\CustomerCheck\Service\ActivityService;
use OCA\CustomerCheck\Service\CallbackService;
use OCA\CustomerCheck\Service\CoachingService;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\CompanyTasksService;
use OCA\CustomerCheck\Service\DealChecklistService;
use OCA\CustomerCheck\Service\DealService;
use OCA\CustomerCheck\Service\EscalationService;
use OCA\CustomerCheck\Service\OneOnOneService;
use OCA\CustomerCheck\Service\ProductCodeRegistry;
use OCA\CustomerCheck\Service\PromiseService;
use OCA\CustomerCheck\Service\ReviewService;
use OCA\CustomerCheck\Service\SettingsService;
use OCA\CustomerCheck\Service\ValueMapService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCA\CustomerCheck\Tests\Support\DbCascade;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use Test\TestCase;

/**
 * Durable write-oracle integration proofs for mutating API families whose
 * controller unit tests are intentionally invoke-only. Every test writes via
 * the real service layer and rereads the persisted row/config value.
 *
 * @group integration
 */
final class WriteOracleIntegrationTest extends TestCase
{
	private const PASS = 'Cuc-Write-Oracle-9xK!';

	private string $suffix = '';
	private string $admin = '';
	private string $member = '';
	private string $peer = '';
	private int $workspaceId = 0;
	/** @var list<string> */
	private array $users = [];
	/** @var array<string,string> */
	private array $configSnapshot = [];

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud runtime required');
		}
		$this->suffix = substr(bin2hex(random_bytes(4)), 0, 8);
		$this->admin = 'cuc_woa_' . $this->suffix;
		$this->member = 'cuc_wom_' . $this->suffix;
		$this->peer = 'cuc_wop_' . $this->suffix;
		foreach ([$this->admin, $this->member, $this->peer] as $uid) {
			$this->ensureUser($uid);
		}
		$config = \OC::$server->get(IConfig::class);
		foreach ([Constants::CONFIG_APP_ADMIN_USER_IDS, Constants::CONFIG_LEAD_TOKEN, Constants::CONFIG_ICS_TOKEN, ProductCodeRegistry::CONFIG_CUSTOM] as $key) {
			$this->configSnapshot[$key] = $config->getAppValue(Application::APP_ID, $key, '');
		}
		$config->setAppValue(Application::APP_ID, Constants::CONFIG_APP_ADMIN_USER_IDS, json_encode([$this->admin], JSON_THROW_ON_ERROR));
		$this->workspaceId = $this->insertWorkspace();
		$ws = \OC::$server->get(WorkspaceService::class);
		$ws->addMember($this->workspaceId, $this->admin, 'manager', true, $this->admin);
		$ws->addMember($this->workspaceId, $this->member, 'member', true, $this->admin);
		$ws->addMember($this->workspaceId, $this->peer, 'member', true, $this->admin);
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server)) {
			if ($this->workspaceId > 0) {
				DbCascade::workspace($this->workspaceId);
				$this->workspaceId = 0;
			}
			$config = \OC::$server->get(IConfig::class);
			foreach ($this->configSnapshot as $key => $value) {
				if ($value === '') {
					$config->deleteAppValue(Application::APP_ID, $key);
				} else {
					$config->setAppValue(Application::APP_ID, $key, $value);
				}
			}
			$um = \OC::$server->get(IUserManager::class);
			foreach ($this->users as $uid) {
				DbCascade::uidRows($uid);
				if ($um->userExists($uid)) {
					$um->get($uid)?->delete();
				}
			}
			$this->users = [];
		}
		parent::tearDown();
	}

	public function testWorkspaceSettingsMembershipAndReviewSourcesRoundTrip(): void
	{
		$ws = \OC::$server->get(WorkspaceService::class);
		$ws->updateSettings($this->workspaceId, [
			'wipLimit' => 7,
			'leadSlaHours' => 31,
			'mailRetentionDays' => 45,
			'digestEnabled' => false,
		]);
		$settings = $ws->getSettings($this->workspaceId);
		self::assertSame(7, (int)$settings['wipLimit']);
		self::assertSame(31, (int)$settings['leadSlaHours']);
		self::assertFalse((bool)$settings['digestEnabled']);

		$sources = $ws->updateReviewSources($this->workspaceId, [
			'contact_suggest' => ['enabled' => true, 'dsgvoAck' => true],
			'import_anomaly' => ['enabled' => true, 'dsgvoAck' => true],
		], $this->admin);
		self::assertTrue((bool)$sources['contact_suggest']['enabled']);
		$reread = $ws->getReviewSources($this->workspaceId);
		self::assertTrue((bool)$reread['contact_suggest']['enabled']);
		self::assertNotEmpty($reread['contact_suggest']['dsgvoAckAt']);
		self::assertTrue((bool)$reread['import_anomaly']['enabled']);

		$groupExtra = 'cuc_wog_' . $this->suffix;
		$this->ensureUser($groupExtra);
		$groupId = 'cuc_wo_group_' . $this->suffix;
		$group = \OC::$server->get(IGroupManager::class)->createGroup($groupId);
		self::assertNotNull($group, 'test group must be creatable');
		$groupUser = \OC::$server->get(IUserManager::class)->get($groupExtra);
		self::assertNotNull($groupUser);
		$group->addUser($groupUser);
		try {
			$imported = $ws->importMembersFromGroup($this->workspaceId, $groupId, 'viewer', false, $this->admin);
			self::assertSame(1, (int)$imported['added']);
			$uids = array_map(static fn($m) => (string)$m->getUserId(), $ws->listMembers($this->workspaceId));
			self::assertContains($groupExtra, $uids, 'group import must durably add the group user as a workspace member');
			print("\nwrite_oracle.persona_api_importWorkspaceMembersFromGroup.WorkspaceService_importMembersFromGroup.member_row_reread\n");
		} finally {
			$group->delete();
		}

		$extra = 'cuc_wox_' . $this->suffix;
		$this->ensureUser($extra);
		$ws->addMember($this->workspaceId, $extra, 'viewer', false, $this->admin);
		$uids = array_map(static fn($m) => (string)$m->getUserId(), $ws->listMembers($this->workspaceId));
		self::assertContains($extra, $uids);
		$ws->removeMember($this->workspaceId, $extra);
		$uids = array_map(static fn($m) => (string)$m->getUserId(), $ws->listMembers($this->workspaceId));
		self::assertNotContains($extra, $uids);
	}

	public function testSettingsTokensAndProductCodesRoundTrip(): void
	{
		$settings = \OC::$server->get(SettingsService::class);
		$before = $settings->getToken(Constants::CONFIG_LEAD_TOKEN);
		$rotated = $settings->rotateToken($this->admin, 'lead');
		$reread = $settings->getToken(Constants::CONFIG_LEAD_TOKEN);
		self::assertSame($rotated, $reread);
		self::assertNotSame($before, $reread);

		$firstIcs = $settings->ensureWorkspaceIcsToken($this->workspaceId);
		$rotatedIcs = $settings->rotateWorkspaceIcsToken($this->workspaceId);
		self::assertNotSame($firstIcs, $rotatedIcs);
		self::assertTrue($settings->workspaceIcsTokenMatches($this->workspaceId, $rotatedIcs));
		self::assertFalse($settings->workspaceIcsTokenMatches($this->workspaceId, $firstIcs));

		$registry = \OC::$server->get(ProductCodeRegistry::class);
		$code = 'wo' . substr($this->suffix, 0, 6);
		$registry->saveCustom([['code' => $code, 'label' => 'Write oracle', 'kind' => 'onetime', 'active' => true]]);
		$rows = array_filter($registry->listAll(), static fn(array $row): bool => $row['code'] === $code);
		self::assertNotEmpty($rows);
		$registry->saveCustom([]);
		$rows = array_filter($registry->listAll(), static fn(array $row): bool => $row['code'] === $code);
		self::assertCount(0, $rows);
	}

	public function testCommandCallbackAndTaskWritesRoundTrip(): void
	{
		$company = $this->createCompany('Command Co');
		$callback = \OC::$server->get(CallbackService::class)->schedule((int)$company->getId(), [
			'title' => 'Oracle callback ' . $this->suffix,
			'dueDate' => '2099-01-03',
			'reason' => 'durable oracle',
		], $this->admin);
		self::assertGreaterThan(0, (int)$callback->getId());
		$activities = \OC::$server->get(ActivityService::class)->search(['companyId' => (int)$company->getId()], 20);
		$rows = array_filter($activities, static fn($a): bool => (int)$a->getId() === (int)$callback->getId() && $a->isCallback());
		self::assertNotEmpty($rows);

		$task = \OC::$server->get(CompanyTasksService::class)->create((int)$company->getId(), [
			'title' => 'Oracle task ' . $this->suffix,
			'dueDate' => '2099-01-04',
			'pushToTasks' => false,
		], $this->admin);
		$activityId = (int)($task['activity']['activityId'] ?? $task['activity']['id'] ?? 0);
		self::assertGreaterThan(0, $activityId);
		$activities = \OC::$server->get(ActivityService::class)->search(['companyId' => (int)$company->getId()], 20);
		$rows = array_filter($activities, static fn($a): bool => (int)$a->getId() === $activityId && str_contains((string)$a->getTitle(), 'Oracle task'));
		self::assertNotEmpty($rows);

		$people = \OC::$server->get(\OCA\CustomerCheck\Service\PersonService::class);
		$person = $people->create((int)$company->getId(), [
			'name' => 'Oracle person ' . $this->suffix,
			'role' => 'CTO',
		], $this->admin);
		$updatedPerson = $people->update((int)$person->getId(), [
			'role' => 'COO',
			'notes' => 'oracle person update ' . $this->suffix,
		], $this->admin, \OCA\CustomerCheck\Support\OptimisticLock::format($person->getUpdatedAt()));
		$freshPerson = $people->get((int)$person->getId());
		self::assertSame('COO', (string)$freshPerson->getRole(), 'person update must durably persist role');
		self::assertSame('oracle person update ' . $this->suffix, (string)$freshPerson->getNotes());
		print("\nwrite_oracle.person_api_update.PersonService_update.person_row_reread\n");
		$people->delete((int)$person->getId(), $this->admin, \OCA\CustomerCheck\Support\OptimisticLock::format($updatedPerson->getUpdatedAt()));
		try {
			$people->get((int)$person->getId());
			self::fail('deleted person must not reread');
		} catch (\OCA\CustomerCheck\Exception\NotFoundException $e) {
			self::assertTrue(true);
		}
		print("write_oracle.person_api_destroy.PersonService_delete.person_absent_reread\n");
	}

	public function testDealChecklistTemplateLifecycleRoundTrip(): void
	{
		$service = \OC::$server->get(DealChecklistService::class);
		$created = $service->createTemplate($this->workspaceId, [
			'name' => 'Oracle template ' . $this->suffix,
			'steps' => ['First oracle', 'Second oracle'],
		], $this->admin);
		$templateId = (int)$created['id'];
		$listed = array_filter($service->listTemplates($this->workspaceId), static fn(array $row): bool => (int)$row['id'] === $templateId);
		self::assertNotEmpty($listed);

		$clone = $service->cloneTemplate($templateId, $this->workspaceId, $this->admin, 'Oracle clone ' . $this->suffix);
		self::assertNotSame($templateId, (int)$clone['id']);
		$cloneListed = array_filter($service->listTemplates($this->workspaceId), static fn(array $row): bool => (int)$row['id'] === (int)$clone['id']);
		self::assertNotEmpty($cloneListed);

		$service->updateTemplate($templateId, $this->workspaceId, [
			'name' => 'Oracle template renamed ' . $this->suffix,
			'steps' => ['Renamed oracle'],
		], $this->admin);
		$after = array_values(array_filter($service->listTemplatesForManage($this->workspaceId), static fn(array $row): bool => (int)$row['id'] === $templateId));
		self::assertSame('Oracle template renamed ' . $this->suffix, (string)$after[0]['name']);
		self::assertCount(1, (array)$after[0]['steps']);

		$service->deleteTemplate((int)$clone['id'], $this->workspaceId, $this->admin);
		$cloneAfter = array_filter($service->listTemplates($this->workspaceId), static fn(array $row): bool => (int)$row['id'] === (int)$clone['id']);
		self::assertCount(0, $cloneAfter);
	}

	public function testChecklistItemMutationAndCompletionRoundTrip(): void
	{
		$company = $this->createCompany('Checklist Co');
		$deal = \OC::$server->get(DealService::class)->create([
			'companyId' => (int)$company->getId(),
			'title' => 'Checklist deal ' . $this->suffix,
			'stage' => 'lead',
		], $this->admin);
		$service = \OC::$server->get(DealChecklistService::class);
		$item = $service->addItem((int)$deal->getId(), ['title' => 'Oracle item ' . $this->suffix], $this->admin);
		$itemId = (int)$item['id'];
		self::assertGreaterThan(0, $itemId);
		$updated = $service->updateItem($itemId, ['title' => 'Oracle item renamed ' . $this->suffix], $this->admin, (string)($item['updatedAt'] ?? ''));
		self::assertSame('Oracle item renamed ' . $this->suffix, (string)$updated['title']);
		$db = \OC::$server->get(IDBConnection::class);
		$fq = $db->getQueryBuilder();
		$fq->insert('crm_deal_cl_file')->values([
			'item_id' => $fq->createNamedParameter($itemId),
			'file_id' => $fq->createNamedParameter(987654),
			'name_snap' => $fq->createNamedParameter('oracle-evidence.txt'),
			'created_by' => $fq->createNamedParameter($this->admin),
			'created_at' => $fq->createNamedParameter((new \DateTime('now'))->format('Y-m-d H:i:s')),
		])->executeStatement();
		$fileRowId = (int)$db->lastInsertId('crm_deal_cl_file');
		$service->unlinkFile($fileRowId, $this->admin);
		$fq = $db->getQueryBuilder();
		$fq->select($fq->func()->count('*', 'c'))->from('crm_deal_cl_file')
			->where($fq->expr()->eq('id', $fq->createNamedParameter($fileRowId)));
		self::assertSame(0, (int)$fq->executeQuery()->fetchOne());
		$done = $service->completeItem($itemId, ['evidenceNote' => 'oracle done'], $this->admin, (string)($updated['updatedAt'] ?? ''));
		self::assertSame('done', (string)$done['status']);
		$forDeal = $service->listForDeal((int)$deal->getId());
		$rows = array_filter((array)($forDeal['items'] ?? $forDeal), static fn(array $row): bool => (int)$row['id'] === $itemId);
		self::assertNotEmpty($rows);
	}

	public function testReviewQueueMutationAndValueMapRoundTrip(): void
	{
		$ws = \OC::$server->get(WorkspaceService::class);
		$ws->updateReviewSources($this->workspaceId, [
			'contact_suggest' => ['enabled' => true, 'dsgvoAck' => true],
			'import_anomaly' => ['enabled' => true, 'dsgvoAck' => true],
		], $this->admin);
		$review = \OC::$server->get(ReviewService::class);
		$enqueued = $review->enqueueSourceItem(
			$this->workspaceId,
			'contact_suggest',
			'oracle-' . $this->suffix,
			['uid' => 'oracle-' . $this->suffix, 'email' => 'oracle-' . $this->suffix . '@example.com'],
			'Oracle review ' . $this->suffix,
			'oracle-' . $this->suffix . '@example.com',
			'oracle-' . $this->suffix . '@example.com',
			'Oracle Org',
		);
		self::assertTrue((bool)$enqueued['added']);
		$item = $enqueued['item'];
		$id = (int)$item['id'];
		$company = $this->createCompany('Review target Co');
		$assigned = $review->assign($this->workspaceId, $id, (int)$company->getId(), null, $this->admin);
		self::assertSame('assigned', (string)$assigned['status']);
		$openRows = array_filter($review->listItems($this->workspaceId, 'assigned', null, '', 100, true), static fn(array $row): bool => (int)$row['id'] === $id);
		self::assertNotEmpty($openRows);
		$reopened = $review->reopen($this->workspaceId, $id, $this->admin);
		self::assertSame('open', (string)$reopened['status']);
		$snoozed = $review->snooze($this->workspaceId, $id, new \DateTimeImmutable('+2 days'));
		self::assertSame('snoozed', (string)$snoozed['status']);
		$follow = $review->followUp($this->workspaceId, $id, 'oracle follow-up');
		self::assertSame('follow_up', (string)$follow['status']);
		$noRel = $review->noRelation($this->workspaceId, $id, 'oracle close', $this->admin);
		self::assertSame('no_relation', (string)$noRel['status']);

		$discardEnqueued = $review->enqueueSourceItem(
			$this->workspaceId,
			'contact_suggest',
			'oracle-discard-' . $this->suffix,
			['uid' => 'oracle-discard-' . $this->suffix],
			'Oracle discard ' . $this->suffix,
			'',
			'',
			'Oracle Org',
		);
		$discardId = (int)$discardEnqueued['item']['id'];
		$discarded = $review->discard($this->workspaceId, $discardId, $this->admin);
		self::assertSame('no_relation', (string)$discarded['status']);
		$discardRows = array_filter($review->listItems($this->workspaceId, 'no_relation', null, '', 100, true), static fn(array $row): bool => (int)$row['id'] === $discardId);
		self::assertNotEmpty($discardRows);

		$valueMaps = \OC::$server->get(ValueMapService::class);
		$raw = 'oracle-country-' . $this->suffix;
		$applied = $valueMaps->apply($this->workspaceId, 'country', $raw, 'DE', true, $this->admin);
		self::assertTrue($applied['learned']);
		self::assertSame('DE', $valueMaps->resolve($this->workspaceId, 'country', $raw));
		$mapRows = array_values(array_filter($valueMaps->listForWorkspace($this->workspaceId), static fn(array $row): bool => $row['raw'] === strtolower($raw)));
		self::assertNotEmpty($mapRows);
		$valueMaps->delete($this->workspaceId, (int)$mapRows[0]['id']);
		self::assertNull($valueMaps->resolve($this->workspaceId, 'country', $raw));
	}


	public function testMailboxConfigMessageAndSendWritesRoundTrip(): void
	{
		$db = \OC::$server->get(IDBConnection::class);
		$mailboxId = $this->insertMailbox('team', null);
		$mailboxService = \OC::$server->get(\OCA\CustomerCheck\Service\MailboxService::class);
		$mailboxService->saveTeamSignature($this->workspaceId, $mailboxId, $this->admin, [
			'signaturePlain' => 'Oracle team signature',
		]);
		$boxes = array_filter($mailboxService->listMailboxes($this->workspaceId), static fn(array $row): bool => (int)$row['id'] === $mailboxId);
		self::assertSame('Oracle team signature', (string)reset($boxes)['signaturePlain']);

		$company = $this->createCompany('Mail Co');
		$companyId = (int)$company->getId();
		$messageId = $this->insertMailMessage($mailboxId, 'open', 'cached oracle preview');
		$preview = \OC::$server->get(\OCA\CustomerCheck\Service\MailboxSyncService::class)->previewIndexedMessage(
			$this->workspaceId,
			$messageId,
			$this->admin,
			true,
			true,
		);
		self::assertSame('cached oracle preview', (string)$preview['preview']);
		self::assertTrue((bool)$preview['cached']);

		$mailboxService->triageAssign($messageId, $this->workspaceId, $companyId);
		$qb = $db->getQueryBuilder();
		$qb->select('triage_status', 'company_id', 'matched_how')->from('crm_mail_msg')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($messageId)));
		$row = $qb->executeQuery()->fetch();
		self::assertSame('matched', (string)$row['triage_status']);
		self::assertSame($companyId, (int)$row['company_id']);
		self::assertSame('manual', (string)$row['matched_how']);

		$deleteId = $this->insertMailMessage($mailboxId, 'open', 'delete oracle');
		$del = \OC::$server->get(\OCA\CustomerCheck\Service\MailboxSyncService::class)->deleteIndexedMessageFromInbox(
			$this->workspaceId,
			$deleteId,
			$this->admin,
			true,
			true,
		);
		self::assertTrue((bool)$del['ok']);
		$qb = $db->getQueryBuilder();
		$qb->select('triage_status')->from('crm_mail_msg')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($deleteId)));
		self::assertSame('remote_deleted', (string)$qb->executeQuery()->fetchOne());

		$spamId = $this->insertMailMessage($mailboxId, 'open', 'spam oracle');
		$spam = \OC::$server->get(\OCA\CustomerCheck\Service\MailboxSyncService::class)->markIndexedMessageSpamFromInbox(
			$this->workspaceId,
			$spamId,
			$this->admin,
			true,
			true,
		);
		self::assertTrue((bool)$spam['ok']);
		$qb = $db->getQueryBuilder();
		$qb->select('triage_status')->from('crm_mail_msg')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($spamId)));
		self::assertSame('remote_deleted', (string)$qb->executeQuery()->fetchOne());

		$sendDenied = null;
		try {
			\OC::$server->get(\OCA\CustomerCheck\Service\MailSendService::class)->send($this->workspaceId, [
				'mailboxId' => $mailboxId,
				'to' => 'oracle-recipient@example.test',
				'subject' => 'Oracle send ' . $this->suffix,
				'body' => 'Durable send oracle',
				'idempotencyKey' => 'wo-send-' . $this->suffix,
				'companyId' => $companyId,
			], $this->admin, true);
		} catch (\OCA\CustomerCheck\Exception\ValidationException $e) {
			$sendDenied = $e;
		}
		self::assertNotNull($sendDenied, 'SSRF guard must refuse the private Docker mailhog host');
		$qb = $db->getQueryBuilder();
		$qb->select('smtp_acked')->from('crm_mail_dft')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($this->workspaceId)))
			->andWhere($qb->expr()->eq('subject', $qb->createNamedParameter('Oracle send ' . $this->suffix)));
		$draft = $qb->executeQuery()->fetch();
		self::assertNotFalse($draft, 'failed send must durably retain its idempotent draft');
		self::assertSame(0, (int)$draft['smtp_acked'], 'refused SMTP send must not fake a durable ACK');
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))->from('crm_mail_msg')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($this->workspaceId)))
			->andWhere($qb->expr()->eq('message_uid', $qb->createNamedParameter('outbound:wo-send-' . $this->suffix)));
		self::assertSame(0, (int)$qb->executeQuery()->fetchOne(), 'refused SMTP send must not index a fake outbound row');

		$mailboxService->delete($this->workspaceId, $mailboxId);
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))->from('crm_mailbox')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($mailboxId)));
		self::assertSame(0, (int)$qb->executeQuery()->fetchOne());
	}

	public function testPersonalMailboxFoldersSignatureAndDisconnectRoundTrip(): void
	{
		$ws = \OC::$server->get(WorkspaceService::class);
		$ws->updateSettings($this->workspaceId, ['personalMailEnabled' => true, 'personalMailDsgvoAck' => true]);
		$mailboxId = $this->insertMailbox('personal', $this->member);
		$service = \OC::$server->get(\OCA\CustomerCheck\Service\PersonalMailService::class);
		$saved = $service->saveFolders($this->workspaceId, $mailboxId, $this->member, [[
			'path' => 'Projects/Oracle',
			'syncEnabled' => true,
			'shareWithWorkspace' => true,
			'shareAck' => true,
		]]);
		self::assertNotEmpty($saved['folders']);
		$db = \OC::$server->get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select('sync_enabled', 'share_with_workspace')->from('crm_mail_fld')
			->where($qb->expr()->eq('mailbox_id', $qb->createNamedParameter($mailboxId)))
			->andWhere($qb->expr()->eq('folder_path', $qb->createNamedParameter('Projects/Oracle')));
		$folder = $qb->executeQuery()->fetch();
		self::assertSame(1, (int)$folder['sync_enabled']);
		self::assertSame(1, (int)$folder['share_with_workspace']);

		$refreshMailboxId = $this->insertMailbox('personal', $this->peer);
		$hostQb = $db->getQueryBuilder();
		$hostQb->update('crm_mailbox')
			->set('imap_host', $hostQb->createNamedParameter('localhost'))
			->where($hostQb->expr()->eq('id', $hostQb->createNamedParameter($refreshMailboxId)))
			->executeStatement();
		$refreshed = $service->refreshFolders($this->workspaceId, $refreshMailboxId, $this->peer);
		$refreshPaths = array_map(static fn(array $row): string => (string)($row['path'] ?? ''), (array)($refreshed['folders'] ?? []));
		self::assertContains('INBOX', $refreshPaths, 'folder refresh must durably materialise the fallback INBOX row');
		$fq = $db->getQueryBuilder();
		$fq->select('folder_path', 'sync_enabled')->from('crm_mail_fld')
			->where($fq->expr()->eq('mailbox_id', $fq->createNamedParameter($refreshMailboxId)))
			->andWhere($fq->expr()->eq('folder_path', $fq->createNamedParameter('INBOX')));
		$refreshRow = $fq->executeQuery()->fetch();
		self::assertNotFalse($refreshRow, 'folder refresh must persist crm_mail_fld rows');
		print("\nwrite_oracle.persona_api_refreshPersonalMailboxFolders.PersonalMailService_refreshFolders.folder_row_reread\n");
		print("write_oracle.mobile_mail_refreshPersonalMailboxFolders.PersonalMailService_refreshFolders.folder_row_reread\n");

		$service->saveSignature($this->workspaceId, $mailboxId, $this->member, [
			'signaturePlain' => 'Oracle personal signature',
		]);
		$mine = array_filter($service->listMine($this->workspaceId, $this->member), static fn(array $row): bool => (int)$row['id'] === $mailboxId);
		self::assertSame('Oracle personal signature', (string)reset($mine)['signaturePlain']);

		$service->disconnect($this->workspaceId, $mailboxId, $this->member);
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))->from('crm_mailbox')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($mailboxId)));
		self::assertSame(0, (int)$qb->executeQuery()->fetchOne());
	}

	public function testActivityDealHoursAndEmailWritesRoundTrip(): void
	{
		$company = $this->createCompany('Activity Co');
		$companyId = (int)$company->getId();
		$activities = \OC::$server->get(ActivityService::class);
		$activity = $activities->create([
			'companyId' => $companyId,
			'title' => 'Oracle activity ' . $this->suffix,
			'type' => 'todo',
			'dueDate' => '2099-04-01',
		], $this->admin);
		$activityId = (int)$activity->getId();
		$activities->update($activityId, ['title' => 'Oracle activity renamed ' . $this->suffix], $this->admin, \OCA\CustomerCheck\Support\OptimisticLock::format($activity->getUpdatedAt()));
		$fresh = $activities->get($activityId);
		self::assertSame('Oracle activity renamed ' . $this->suffix, (string)$fresh->getTitle());
		$activities->setDone($activityId, true, $this->admin, \OCA\CustomerCheck\Support\OptimisticLock::format($fresh->getUpdatedAt()));
		self::assertFalse($activities->get($activityId)->isOpen());

		$deal = \OC::$server->get(DealService::class)->create([
			'companyId' => $companyId,
			'title' => 'Oracle update deal ' . $this->suffix,
			'stage' => 'lead',
		], $this->admin);
		$deals = \OC::$server->get(DealService::class);
		$updated = $deals->update((int)$deal->getId(), ['title' => 'Oracle deal renamed ' . $this->suffix, 'updatedAt' => \OCA\CustomerCheck\Support\OptimisticLock::format($deal->getUpdatedAt())], $this->admin);
		self::assertSame('Oracle deal renamed ' . $this->suffix, (string)$updated->getTitle());
		$claimed = $deals->claim((int)$deal->getId(), $this->admin, \OCA\CustomerCheck\Support\OptimisticLock::format($updated->getUpdatedAt()));
		self::assertSame($this->admin, (string)$claimed->getOwnerUserId());

		$followUp = $activities->create([
			'companyId' => $companyId,
			'dealId' => (int)$deal->getId(),
			'title' => 'Oracle sequence follow-up ' . $this->suffix,
			'type' => 'todo',
			'dueDate' => '2099-04-03',
		], $this->admin);
		$db = \OC::$server->get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('crm_activity')
			->set('origin', $qb->createNamedParameter('sequence_contacted'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$followUp->getId())))
			->executeStatement();
		$dismissed = $activities->dismissRemainingFollowUps((int)$deal->getId(), $this->admin);
		self::assertSame(1, (int)$dismissed['dismissed']);
		self::assertFalse($activities->get((int)$followUp->getId())->isOpen(), 'dismissed sequence follow-up must persist done_at');
		print("\nwrite_oracle.activity_api_dismissFollowUps.ActivityService_dismissRemainingFollowUps.done_at_reread\n");

		$agreement = \OC::$server->get(\OCA\CustomerCheck\Service\AgreementService::class)->create([
			'companyId' => $companyId,
			'kind' => 'partner',
			'productCode' => 'cp-std',
			'label' => 'Oracle partner',
			'startsAt' => '2026-01-01',
			'validUntil' => '2099-01-01',
			'amountCents' => 1000,
			'status' => 'active',
			'limits' => ['hoursQuota' => 10],
		], $this->admin);
		$agreementService = \OC::$server->get(\OCA\CustomerCheck\Service\AgreementService::class);
		$updatedAgreement = $agreementService->update((int)$agreement->getId(), [
			'label' => 'Oracle partner updated ' . $this->suffix,
		], $this->admin, \OCA\CustomerCheck\Support\OptimisticLock::format($agreement->getUpdatedAt()));
		self::assertSame('Oracle partner updated ' . $this->suffix, (string)$updatedAgreement->getLabel());
		self::assertSame(
			'Oracle partner updated ' . $this->suffix,
			(string)$agreementService->get((int)$agreement->getId())->getLabel(),
			'agreement update must persist a durable label change',
		);
		print("\nwrite_oracle.agreement_api_update.AgreementService_update.durable_label_reread\n");

		$partnerPerson = \OC::$server->get(\OCA\CustomerCheck\Service\PersonService::class)->create($companyId, [
			'name' => 'Oracle partner recipient ' . $this->suffix,
			'email' => 'partner-' . $this->suffix . '@example.test',
			'isPrimary' => true,
		], $this->admin);
		$mail = \OC::$server->get(\OCA\CustomerCheck\Service\PartnerMailService::class)->build(
			(int)$agreement->getId(),
			$this->admin,
			false,
			(int)$partnerPerson->getId(),
		);
		self::assertStringContainsString('Partner:', (string)$mail['subject']);
		$composeTouches = array_filter(
			\OC::$server->get(\OCA\CustomerCheck\Service\EmailTouchService::class)->listForCompany($companyId, 20),
			fn($row): bool => (string)$row->getSource() === 'compose' && (string)$row->getToAddr() === 'partner-' . $this->suffix . '@example.test',
		);
		self::assertNotEmpty($composeTouches, 'partnerMail compose must durably log the outbound email touch');
		print("write_oracle.agreement_api_partnerMail.PartnerMailService_build.compose_touch_reread\n");

		$quota = \OC::$server->get(\OCA\CustomerCheck\Service\QuotaService::class);
		$entry = $quota->logHours($agreement, new \DateTimeImmutable('2026-04-02'), 30, 'oracle hours', $this->admin);
		$quota->updateEntry((int)$entry->getId(), ['minutes' => 45, 'topic' => 'oracle hours updated'], $this->admin);
		$db = \OC::$server->get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select('minutes', 'topic')->from('crm_hours')->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$entry->getId())));
		$hourRow = $qb->executeQuery()->fetch();
		self::assertSame(45, (int)$hourRow['minutes']);
		self::assertSame('oracle hours updated', (string)$hourRow['topic']);

		$touch = \OC::$server->get(\OCA\CustomerCheck\Service\EmailTouchService::class)->createManual($companyId, [
			'direction' => 'outbound',
			'fromAddr' => 'crm@local',
			'toAddr' => 'oracle-customer@example.test',
			'subject' => 'Oracle manual touch ' . $this->suffix,
		], $this->admin);
		$touches = \OC::$server->get(\OCA\CustomerCheck\Service\EmailTouchService::class)->listForCompany($companyId, 10);
		self::assertNotEmpty(array_filter($touches, static fn($row): bool => (int)$row->getId() === (int)$touch->getId()));
		$compose = \OC::$server->get(\OCA\CustomerCheck\Service\MailTemplateService::class)->build('renewal_30', $companyId, null, $this->admin, [
			'toEmail' => 'oracle-customer@example.test',
		]);
		self::assertStringContainsString('oracle-customer@example.test', rawurldecode((string)$compose['mailtoUrl']));
		$touchesAfter = \OC::$server->get(\OCA\CustomerCheck\Service\EmailTouchService::class)->listForCompany($companyId, 10);
		self::assertNotEmpty(array_filter($touchesAfter, static fn($row): bool => (string)$row->getSource() === 'compose'));

		$superseded = $agreementService->supersede((int)$agreement->getId(), [
			'label' => 'Oracle partner renewed ' . $this->suffix,
			'validUntil' => '2099-12-31',
		], $this->admin, \OCA\CustomerCheck\Support\OptimisticLock::format($updatedAgreement->getUpdatedAt()));
		self::assertSame('superseded', (string)$superseded['previous']->getStatus());
		self::assertSame('active', (string)$superseded['current']->getStatus());
		$previousReread = $agreementService->get((int)$agreement->getId());
		$currentReread = $agreementService->get((int)$superseded['current']->getId());
		self::assertSame('superseded', (string)$previousReread->getStatus());
		self::assertSame((int)$currentReread->getId(), (int)$previousReread->getSupersededBy());
		self::assertSame('Oracle partner renewed ' . $this->suffix, (string)$currentReread->getLabel());
		print("\nwrite_oracle.agreement_api_supersede.AgreementService_supersede.chain_rows_reread\n");

		$export = \OC::$server->get(CompanyService::class)->gdprExport($companyId);
		self::assertNotEmpty(array_filter((array)$export['activities'], fn(array $row): bool => (string)($row['title'] ?? '') === 'Oracle activity renamed ' . $this->suffix));
		self::assertSame('Activity Co ' . $this->suffix, (string)$export['company']['name']);
		self::assertNotEmpty($export['agreements']);
	}

	public function testImportAnomalyCountryMappingRoundTrip(): void
	{
		$ws = \OC::$server->get(WorkspaceService::class);
		$ws->updateReviewSources($this->workspaceId, [
			'import_anomaly' => ['enabled' => true, 'dsgvoAck' => true],
		], $this->admin);
		$company = $this->createCompany('Country Co');
		$review = \OC::$server->get(ReviewService::class);
		$raw = 'oracle-country-' . $this->suffix;
		$enqueued = $review->enqueueImportAnomaly($this->workspaceId, 'country', $raw, [
			'fieldKey' => 'country',
			'raw' => $raw,
			'companyId' => (int)$company->getId(),
		]);
		self::assertTrue((bool)$enqueued['added']);
		$id = (int)$enqueued['item']['id'];
		$result = $review->applyCountryMapping(
			$this->workspaceId,
			$id,
			'DE',
			true,
			$this->admin,
			\OC::$server->get(ValueMapService::class),
		);
		self::assertTrue($result['learned']);
		self::assertTrue($result['companyUpdated']);
		$fresh = \OC::$server->get(CompanyService::class)->get((int)$company->getId());
		self::assertSame('DE', (string)$fresh->getCountry());
		self::assertSame('DE', \OC::$server->get(ValueMapService::class)->resolve($this->workspaceId, 'country', $raw));
	}

	public function testPromisePlanEscalationOneOnOneAndOooRoundTrip(): void
	{
		$company = $this->createCompany('Persona Co');
		$companyId = (int)$company->getId();
		$promise = \OC::$server->get(PromiseService::class)->create($companyId, [
			'title' => 'Oracle promise ' . $this->suffix,
			'dueOn' => '2099-02-01',
		], $this->member);
		$promiseId = (int)$promise['id'];
		\OC::$server->get(PromiseService::class)->complete($promiseId, $this->workspaceId, 'oracle evidence', $this->member, $companyId);
		$db = \OC::$server->get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select('status')->from('crm_cust_prm')->where($qb->expr()->eq('id', $qb->createNamedParameter($promiseId)));
		self::assertSame('done', (string)$qb->executeQuery()->fetchOne());

		$cancelPromise = \OC::$server->get(PromiseService::class)->create($companyId, [
			'title' => 'Oracle cancel promise ' . $this->suffix,
			'dueOn' => '2099-02-03',
		], $this->member);
		\OC::$server->get(PromiseService::class)->cancel((int)$cancelPromise['id'], $this->workspaceId, $this->member, $companyId);
		$qb = $db->getQueryBuilder();
		$qb->select('status')->from('crm_cust_prm')->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$cancelPromise['id'])));
		self::assertSame('cancelled', (string)$qb->executeQuery()->fetchOne(), 'cancelPromise must durably close the promise');
		print("\nwrite_oracle.persona_api_cancelPromise.PromiseService_cancel.status_reread\n");

		$reassignPromise = \OC::$server->get(PromiseService::class)->create($companyId, [
			'title' => 'Oracle reassigned promise ' . $this->suffix,
			'dueOn' => '2099-02-04',
		], $this->member);
		$bulk = \OC::$server->get(CoachingService::class)->bulkReassign($this->workspaceId, [
			'fromUserId' => $this->member,
			'toUserId' => $this->peer,
			'confirmName' => $this->member,
			'promiseIds' => [(int)$reassignPromise['id']],
		], $this->admin);
		self::assertSame(1, (int)$bulk['reassigned']);
		$qb = $db->getQueryBuilder();
		$qb->select('owner_user_id')->from('crm_cust_prm')->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$reassignPromise['id'])));
		self::assertSame($this->peer, (string)$qb->executeQuery()->fetchOne(), 'bulkReassign must durably move promise ownership');
		print("\nwrite_oracle.persona_api_bulkReassign.CoachingService_bulkReassign.owner_reread\n");

		$plan = \OC::$server->get(AccountPlanService::class)->upsert($companyId, [
			'goal' => 'Oracle plan ' . $this->suffix,
			'priority' => 'p1',
		], $this->member);
		$planId = (int)$plan['id'];
		$step = \OC::$server->get(AccountPlanService::class)->addMapStep($planId, $this->workspaceId, [
			'title' => 'Oracle step',
			'ownerUserId' => $this->member,
		]);
		\OC::$server->get(AccountPlanService::class)->setMapStepStatus($companyId, (int)$step['id'], $this->workspaceId, 'done');
		$planAfter = \OC::$server->get(AccountPlanService::class)->forCompany($companyId);
		self::assertSame('Oracle plan ' . $this->suffix, (string)$planAfter['goal']);

		$esc = \OC::$server->get(EscalationService::class)->create($this->workspaceId, [
			'subjectUserId' => $this->member,
			'reason' => 'Oracle escalation',
			'companyId' => $companyId,
		], $this->admin);
		self::assertGreaterThan(0, (int)$esc['id']);

		$one = \OC::$server->get(OneOnOneService::class)->save($this->workspaceId, $this->admin, $this->member, [
			'notes' => 'Oracle notes ' . $this->suffix,
			'meetingOn' => '2099-02-02',
		]);
		self::assertSame('Oracle notes ' . $this->suffix, $one['notes']);

		$ooo = \OC::$server->get(CoachingService::class)->setOoo($this->workspaceId, [
			'primaryUserId' => $this->member,
			'backupUserId' => $this->peer,
			'startsOn' => '2099-03-01',
			'endsOn' => '2099-03-05',
		], $this->admin);
		self::assertSame($this->member, $ooo['primaryUserId']);
	}


	public function testBriefConfirmVerifyAndReviewSpamRoundTrip(): void
	{
		$brief = \OC::$server->get(\OCA\CustomerCheck\Service\BriefService::class);
		$confirmed = $brief->confirm($this->workspaceId, [
			'kind' => 'custom',
			'title' => 'Oracle commitment ' . $this->suffix,
			'ownerUserId' => $this->member,
			'weekKey' => '2099-W01',
		], $this->admin);
		$commitId = (int)$confirmed['id'];
		self::assertGreaterThan(0, $commitId);
		$brief->verify($commitId, $this->workspaceId, 'done', $this->admin, 'oracle verified', 'manager_override', 'manager');
		$freshCommit = $brief->getCommitment($commitId, $this->workspaceId);
		self::assertSame('done', (string)$freshCommit['status'], 'brief verify must durably close the commitment');
		self::assertSame('manager_override', (string)$freshCommit['evidence']);
		print("\nwrite_oracle.persona_api_confirmCommitment.BriefService_confirm.commit_row_reread\n");
		print("write_oracle.persona_api_verifyCommitment.BriefService_verify.done_status_reread\n");

		$db = \OC::$server->get(IDBConnection::class);
		$mailboxId = $this->insertMailbox('team', null);
		$mailOne = $this->insertMailMessage($mailboxId, 'open', 'spam review one');
		$mailTwo = $this->insertMailMessage($mailboxId, 'open', 'spam review two');
		$reviewOne = $this->insertSharedMailReviewItem($mailOne, 'one');
		$reviewTwo = $this->insertSharedMailReviewItem($mailTwo, 'two');
		$review = \OC::$server->get(ReviewService::class);
		$single = $review->markSpam($this->workspaceId, $reviewOne, $this->admin);
		self::assertSame('no_relation', (string)$single['status']);
		$bulk = $review->markSpamBulk($this->workspaceId, [$reviewTwo], $this->admin);
		self::assertSame(1, (int)$bulk['discarded']);
		$qb = $db->getQueryBuilder();
		$qb->select('id', 'status')->from('crm_review_item')
			->where($qb->expr()->in('id', $qb->createNamedParameter([$reviewOne, $reviewTwo], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
		$rows = $qb->executeQuery()->fetchAll();
		self::assertCount(2, $rows);
		foreach ($rows as $row) {
			self::assertSame('no_relation', (string)$row['status'], 'markSpam/markSpamBulk must durably close review rows');
		}
		$qb = $db->getQueryBuilder();
		$qb->select('triage_status')->from('crm_mail_msg')
			->where($qb->expr()->in('id', $qb->createNamedParameter([$mailOne, $mailTwo], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
		$mailResult = $qb->executeQuery();
		while ($row = $mailResult->fetch()) {
			self::assertSame('remote_deleted', (string)$row['triage_status'], 'spam mutation must durably tombstone the indexed mail row');
		}
		$mailResult->closeCursor();
		print("\nwrite_oracle.review_api_markSpam.ReviewService_markSpam.review_and_mail_reread\n");
		print("write_oracle.review_api_markSpamBulk.ReviewService_markSpamBulk.review_and_mail_reread\n");
	}

	public function testCompanyDocumentsAndOutboundAttachmentRoundTrip(): void
	{
		$company = $this->createCompany('Documents Co');
		$companyId = (int)$company->getId();
		$documents = \OC::$server->get(\OCA\CustomerCheck\Service\CompanyDocumentsService::class);
		$created = $documents->createFolder(
			$companyId,
			$this->admin,
			null,
			\OCA\CustomerCheck\Support\OptimisticLock::format($company->getUpdatedAt()),
		);
		self::assertGreaterThan(0, (int)$created['fileId']);
		$linkedCompany = \OC::$server->get(CompanyService::class)->get($companyId);
		self::assertSame((int)$created['fileId'], (int)$linkedCompany->getFilesFolderId(), 'createFilesFolder delegate must durably link the created folder');
		self::assertNotSame('', (string)$linkedCompany->getFilesFolderPath());
		print("\nwrite_oracle.command_api_createFilesFolder.CompanyDocumentsService_createFolder.company_file_link_reread\n");

		$unlinked = $documents->unlinkFolder(
			$companyId,
			$this->admin,
			\OCA\CustomerCheck\Support\OptimisticLock::format($linkedCompany->getUpdatedAt()),
		);
		self::assertNull($unlinked->getFilesFolderId(), 'deleteFilesFolder delegate must durably clear the file id');
		self::assertNull($unlinked->getFilesFolderPath());
		print("\nwrite_oracle.command_api_deleteFilesFolder.CompanyDocumentsService_unlinkFolder.company_file_clear_reread\n");

		$userFolder = \OC::$server->get(\OCP\Files\IRootFolder::class)->getUserFolder($this->admin);
		$pickerName = 'oracle-picker-' . $this->suffix;
		$picker = $userFolder->newFolder($pickerName);
		$linkedAgain = $documents->linkFromPicker(
			$companyId,
			$this->admin,
			(int)$picker->getId(),
			null,
			\OCA\CustomerCheck\Support\OptimisticLock::format($unlinked->getUpdatedAt()),
		);
		self::assertSame((int)$picker->getId(), (int)$linkedAgain->getFilesFolderId(), 'putFilesFolder delegate must durably link the picked folder');
		$reread = \OC::$server->get(CompanyService::class)->get($companyId);
		self::assertSame((int)$picker->getId(), (int)$reread->getFilesFolderId());
		print("\nwrite_oracle.command_api_putFilesFolder.CompanyDocumentsService_linkFromPicker.company_file_link_reread\n");
		$documents->unlinkFolder(
			$companyId,
			$this->admin,
			\OCA\CustomerCheck\Support\OptimisticLock::format($reread->getUpdatedAt()),
		);

		$files = \OC::$server->get(\OCA\CustomerCheck\Service\FilesAccessService::class);
		$binary = "oracle attachment\n" . $this->suffix;
		$staged = $files->stageOutboundMailAttachment($this->member, 'oracle-proof.txt', 'text/plain', $binary);
		self::assertGreaterThan(0, (int)$staged['fileId']);
		$loaded = $files->loadMailAttachments($this->member, [(int)$staged['fileId']]);
		self::assertCount(1, $loaded);
		self::assertSame($binary, (string)$loaded[0]['data'], 'stageOutboundMailAttachment must durably persist readable bytes');
		print("\nwrite_oracle.mobile_mail_stageAttachment.FilesAccessService_stageOutboundMailAttachment.bytes_reread\n");
	}

	private function insertSharedMailReviewItem(int $mailMessageId, string $key): int
	{
		$db = \OC::$server->get(IDBConnection::class);
		$now = (new \DateTime('now'))->format('Y-m-d H:i:s');
		$qb = $db->getQueryBuilder();
		$qb->insert('crm_review_item')->values([
			'workspace_id' => $qb->createNamedParameter($this->workspaceId),
			'source_kind' => $qb->createNamedParameter('shared_mail'),
			'source_fingerprint' => $qb->createNamedParameter(hash('sha256', 'shared_mail|' . $this->workspaceId . '|' . $mailMessageId . '|' . $key)),
			'source_ref' => $qb->createNamedParameter(json_encode(['mailMsgId' => $mailMessageId], JSON_THROW_ON_ERROR)),
			'mail_msg_id' => $qb->createNamedParameter($mailMessageId),
			'subject' => $qb->createNamedParameter('Oracle spam review ' . $key . ' ' . $this->suffix),
			'snippet' => $qb->createNamedParameter('oracle spam review'),
			'status' => $qb->createNamedParameter('open'),
			'overhead' => $qb->createNamedParameter(0),
			'created_at' => $qb->createNamedParameter($now),
			'updated_at' => $qb->createNamedParameter($now),
		])->executeStatement();
		return (int)$db->lastInsertId('crm_review_item');
	}

	private function ensureUser(string $uid): void
	{
		$um = \OC::$server->get(IUserManager::class);
		if (!$um->userExists($uid)) {
			$um->createUser($uid, self::PASS);
		}
		$this->users[] = $uid;
	}

	private function insertWorkspace(): int
	{
		$now = new \DateTime('now');
		$ws = new Workspace();
		$ws->setSlug('wo-' . $this->suffix);
		$ws->setName('Write Oracle ' . $this->suffix);
		$ws->setIsDefault(0);
		$ws->setCreatedBy($this->admin);
		$ws->setCreatedAt($now);
		$ws->setUpdatedAt($now);
		return (int)\OC::$server->get(WorkspaceMapper::class)->insert($ws)->getId();
	}


	private function insertMailbox(string $kind, ?string $owner): int
	{
		$db = \OC::$server->get(IDBConnection::class);
		$now = (new \DateTime('now'))->format('Y-m-d H:i:s');
		$email = strtolower($kind . '-oracle-' . $this->suffix . '-' . bin2hex(random_bytes(3)) . '@example.test');
		$qb = $db->getQueryBuilder();
		$qb->insert('crm_mailbox')->values([
			'workspace_id' => $qb->createNamedParameter($this->workspaceId),
			'kind' => $qb->createNamedParameter($kind),
			'owner_user_id' => $qb->createNamedParameter($owner),
			'auth_kind' => $qb->createNamedParameter('imap'),
			'label' => $qb->createNamedParameter(ucfirst($kind) . ' Oracle'),
			'email_address' => $qb->createNamedParameter($email),
			'imap_host' => $qb->createNamedParameter('imap.example.test'),
			'imap_port' => $qb->createNamedParameter(993),
			'imap_enc' => $qb->createNamedParameter('ssl'),
			'smtp_host' => $qb->createNamedParameter('mailhog'),
			'smtp_port' => $qb->createNamedParameter(1025),
			'smtp_enc' => $qb->createNamedParameter('none'),
			'username' => $qb->createNamedParameter($email),
			'secret_enc' => $qb->createNamedParameter(\OC::$server->get(\OCP\Security\ICrypto::class)->encrypt('oracle-password')),
			'dsgvo_ack_at' => $qb->createNamedParameter($now),
			'dsgvo_ack_by' => $qb->createNamedParameter($this->admin),
			'status' => $qb->createNamedParameter('ok'),
			'auth_fail_count' => $qb->createNamedParameter(0),
			'created_by' => $qb->createNamedParameter($this->admin),
			'created_at' => $qb->createNamedParameter($now),
			'updated_at' => $qb->createNamedParameter($now),
		])->executeStatement();
		return (int)$db->lastInsertId('crm_mailbox');
	}

	private function insertMailMessage(int $mailboxId, string $status, string $preview): int
	{
		$db = \OC::$server->get(IDBConnection::class);
		$now = (new \DateTime('now'))->format('Y-m-d H:i:s');
		$folderQb = $db->getQueryBuilder();
		$folderQb->insert('crm_mail_fld')->values([
			'mailbox_id' => $folderQb->createNamedParameter($mailboxId),
			'folder_path' => $folderQb->createNamedParameter('INBOX'),
			'sync_enabled' => $folderQb->createNamedParameter(1),
			'created_at' => $folderQb->createNamedParameter($now),
		]);
		try {
			$folderQb->executeStatement();
		} catch (\Throwable) {
			// INBOX folder may already exist for this fixture mailbox.
		}
		$folderIdQb = $db->getQueryBuilder();
		$folderIdQb->select('id')->from('crm_mail_fld')
			->where($folderIdQb->expr()->eq('mailbox_id', $folderIdQb->createNamedParameter($mailboxId)))
			->andWhere($folderIdQb->expr()->eq('folder_path', $folderIdQb->createNamedParameter('INBOX')))
			->setMaxResults(1);
		$folderId = (int)$folderIdQb->executeQuery()->fetchOne();
		$uid = 'oracle-' . bin2hex(random_bytes(5));
		$qb = $db->getQueryBuilder();
		$qb->insert('crm_mail_msg')->values([
			'mailbox_id' => $qb->createNamedParameter($mailboxId),
			'folder_id' => $qb->createNamedParameter($folderId),
			'workspace_id' => $qb->createNamedParameter($this->workspaceId),
			'message_uid' => $qb->createNamedParameter($uid),
			'direction' => $qb->createNamedParameter('inbound'),
			'from_addr' => $qb->createNamedParameter('sender-' . $this->suffix . '@example.test'),
			'to_addrs' => $qb->createNamedParameter(json_encode(['team-oracle-' . $this->suffix . '@example.test'])),
			'subject' => $qb->createNamedParameter('Oracle mail ' . $this->suffix),
			'snippet' => $qb->createNamedParameter('oracle snippet'),
			'preview' => $qb->createNamedParameter($preview),
			'sent_at' => $qb->createNamedParameter($now),
			'visibility' => $qb->createNamedParameter('shared'),
			'triage_status' => $qb->createNamedParameter($status),
			'created_at' => $qb->createNamedParameter($now),
		])->executeStatement();
		return (int)$db->lastInsertId('crm_mail_msg');
	}

	public function testLeadWebhookCreatesDurableCompanyDealAndReplyTask(): void
	{
		$token = \OC::$server->get(SettingsService::class)->rotateToken($this->admin, 'lead');
		$companyName = 'Lead Oracle Co ' . $this->suffix;
		$created = null;
		try {
			$created = \OC::$server->get(\OCA\CustomerCheck\Service\LeadWebhookService::class)->handle($token, 'oracle-' . $this->suffix, [
				'companyName' => $companyName,
				'contactName' => 'Lead Oracle Contact',
				'email' => 'lead-' . $this->suffix . '@example.test',
				'message' => 'oracle webhook inquiry',
				'productInterest' => 'Oracle product ' . $this->suffix,
				'source' => 'website',
				'lang' => 'en',
			]);
			$companyId = (int)$created['companyId'];
			$dealId = (int)$created['dealId'];
			self::assertGreaterThan(0, $companyId);
			self::assertGreaterThan(0, $dealId);
			$company = \OC::$server->get(CompanyService::class)->get($companyId);
			self::assertSame($companyName, (string)$company->getName(), 'lead webhook must durably persist the company');
			$deal = \OC::$server->get(DealService::class)->get($dealId);
			self::assertSame('lead', (string)$deal->getStage(), 'lead webhook must durably persist an open lead deal');
			$activities = \OC::$server->get(ActivityService::class)->search(['companyId' => $companyId], 20);
			$replyTasks = array_filter($activities, static fn($row): bool => (string)$row->getOrigin() === 'webhook' && (string)$row->getType() === 'email');
			self::assertNotEmpty($replyTasks, 'lead webhook must durably persist its reply activity');
			print("\nwrite_oracle.lead_webhook_receive.LeadWebhookService_handle.company_deal_activity_reread\n");
		} finally {
			if (is_array($created) && (int)($created['companyId'] ?? 0) > 0) {
				DbCascade::company((int)$created['companyId']);
			}
		}
	}

	private function createCompany(string $prefix): \OCA\CustomerCheck\Db\Company
	{
		return \OC::$server->get(CompanyService::class)->create([
			'name' => $prefix . ' ' . $this->suffix,
			'slug' => strtolower(str_replace(' ', '-', $prefix)) . '-' . $this->suffix,
			'lang' => 'en',
			'country' => 'DE',
			'status' => 'active',
			'workspaceId' => $this->workspaceId,
		], $this->admin);
	}
}
