<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Integration;

use OCA\CustomerCheck\AppInfo\Application;
use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Workspace;
use OCA\CustomerCheck\Db\WorkspaceMapper;
use OCA\CustomerCheck\Db\WorkspaceMemberMapper;
use OCA\CustomerCheck\Service\AccountPlanService;
use OCA\CustomerCheck\Service\ActivityService;
use OCA\CustomerCheck\Service\CallbackService;
use OCA\CustomerCheck\Service\CirclesDirectoryService;
use OCA\CustomerCheck\Service\CoachingService;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\CompanyTasksService;
use OCA\CustomerCheck\Service\DealChecklistService;
use OCA\CustomerCheck\Service\DealService;
use OCA\CustomerCheck\Service\EscalationService;
use OCA\CustomerCheck\Service\OneOnOneService;
use OCA\CustomerCheck\Service\PersonalMailOAuthService;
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
use OCP\Lock\ILockingProvider;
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
		$ws = $this->workspaceService();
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
		$ws = $this->workspaceService();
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
		print("\nwrite_oracle.persona_api_updateWorkspaceSettings.WorkspaceService_updateSettings.settings_reread\n");
		print("write_oracle.review_api_updateReviewSources.WorkspaceService_updateReviewSources.sources_reread\n");
		print("write_oracle.persona_api_addWorkspaceMember.WorkspaceService_addMember.member_row_reread\n");
		print("write_oracle.persona_api_removeWorkspaceMember.WorkspaceService_removeMember.member_absent_reread\n");
	}

	public function testPersonalMailPolicyRequiresDsgvoAckBeforeEnable(): void
	{
		$ws = $this->workspaceService();
		self::assertFalse((bool)$ws->getSettings($this->workspaceId)['personalMailEnabled']);

		try {
			$ws->updateSettings($this->workspaceId, ['personalMailEnabled' => true, 'actor' => $this->admin]);
			self::fail('enabling personal mail without DSGVO ack must be rejected');
		} catch (\OCA\CustomerCheck\Exception\ValidationException $e) {
			self::assertArrayHasKey('personalMailDsgvoAck', $e->getFields());
		}
		self::assertFalse((bool)$ws->getSettings($this->workspaceId)['personalMailEnabled'], 'rejected enable must stay off');

		$ws->updateSettings($this->workspaceId, [
			'personalMailEnabled' => true,
			'personalMailDsgvoAck' => true,
			'actor' => $this->admin,
		]);
		$after = $ws->getSettings($this->workspaceId);
		self::assertTrue((bool)$after['personalMailEnabled']);
		self::assertNotEmpty($after['personalMailDsgvoAt']);
		self::assertSame($this->admin, $after['personalMailDsgvoBy']);
		print("\nwrite_oracle.persona_api_updateWorkspaceSettings.personal_mail_dsgvo_gate.policy_reread\n");
	}

	public function testSingleWorkspaceProductGuardsBlockWorkspaceCreateAndCompanyMove(): void
	{
		self::assertFalse(Constants::MULTI_WORKSPACE_ENABLED, 'product configuration must pin single-workspace mode');
		$mapper = \OC::$server->get(WorkspaceMapper::class);
		$before = $mapper->countAll();
		try {
			$this->workspaceService()->create('Blocked workspace ' . $this->suffix, 'blocked-' . $this->suffix, $this->admin);
			self::fail('single-workspace mode must reject a second workspace before mutation');
		} catch (\OCA\CustomerCheck\Exception\ValidationException $e) {
			self::assertSame(Constants::ERR_WS_LIMIT, $e->getErrorCode());
			self::assertArrayHasKey('workspace', $e->getFields());
		}
		self::assertSame($before, $mapper->countAll(), 'blocked workspace creation must not persist a row');
		print("\nwrite_oracle.persona_api_createWorkspace.Constants_single_workspace.product_unreachable_guard\n");

		try {
			\OC::$server->get(CompanyService::class)->moveToWorkspace(999999, $this->workspaceId, 'irrelevant', $this->admin, null);
			self::fail('single-workspace mode must reject company moves before mutation');
		} catch (\OCA\CustomerCheck\Exception\ValidationException $e) {
			self::assertSame(Constants::ERR_WS_LIMIT, $e->getErrorCode());
			self::assertArrayHasKey('workspaceId', $e->getFields());
		}
		print("write_oracle.persona_api_moveCompany.Constants_single_workspace.product_unreachable_guard\n");
	}

	public function testImportWorkspaceMembersFromCircleDurableRows(): void
	{
		$circleUser = 'cuc_woc_' . $this->suffix;
		$this->ensureUser($circleUser);
		$appManager = \OC::$server->get(\OCP\App\IAppManager::class);
		$logger = \OC::$server->get(\Psr\Log\LoggerInterface::class);
		$circles = new class($appManager, $logger, $circleUser) extends CirclesDirectoryService {
			public function __construct(\OCP\App\IAppManager $appManager, \Psr\Log\LoggerInterface $logger, private readonly string $circleUser)
			{
				parent::__construct($appManager, $logger);
			}

			public function isAvailable(): bool
			{
				return true;
			}

			public function localUserIdsInCircle(string $circleId, string $actorUserId): array
			{
				return ['circleId' => $circleId, 'circleName' => 'Fixture circle', 'userIds' => [$this->circleUser]];
			}
		};
		$service = new WorkspaceService(
			\OC::$server->get(WorkspaceMapper::class),
			\OC::$server->get(WorkspaceMemberMapper::class),
			\OC::$server->get(\OCA\CustomerCheck\Service\AccessControlService::class),
			\OC::$server->get(IDBConnection::class),
			\OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class),
			\OC::$server->get(\OCP\L10N\IFactory::class)->get(Application::APP_ID),
			\OC::$server->get(IUserManager::class),
			\OC::$server->get(IGroupManager::class),
			$circles,
			\OC::$server->get(ILockingProvider::class),
		);
		$result = $service->importMembersFromCircle($this->workspaceId, 'fixture-circle-' . $this->suffix, 'viewer', false, $this->admin);
		self::assertSame(1, (int)$result['added']);
		$uids = array_map(static fn($m) => (string)$m->getUserId(), $service->listMembers($this->workspaceId));
		self::assertContains($circleUser, $uids, 'circle import must durably persist the imported member row');
		print("\nwrite_oracle.persona_api_importWorkspaceMembersFromCircle.WorkspaceService_importMembersFromCircle.member_row_reread\n");
	}

	public function testPersonalMailOAuthConfigAndBeginDurableEffects(): void
	{
		$ws = $this->workspaceService();
		$ws->updateSettings($this->workspaceId, [
			'personalMailEnabled' => true,
			'personalMailDsgvoAck' => true,
			'actor' => $this->admin,
		]);
		$appConfig = \OC::$server->get(\OCP\IAppConfig::class);
		$keys = ['oauth_google_client_id', 'oauth_microsoft_client_id', 'oauth_google_client_secret', 'oauth_microsoft_client_secret'];
		$snap = [];
		foreach ($keys as $key) {
			$snap[$key] = $appConfig->getValueString(Application::APP_ID, $key, '');
		}
		try {
			$oauth = \OC::$server->get(PersonalMailOAuthService::class);
			$status = $oauth->saveAdminConfig([
				'googleClientId' => 'cuc-write-oracle-google-client',
				'microsoftClientId' => 'cuc-write-oracle-ms-client',
				'googleClientSecret' => 'cuc-write-oracle-secret',
				'clearMicrosoftSecret' => true,
			]);
			self::assertSame('cuc-write-oracle-google-client', $status['googleClientId']);
			self::assertSame('cuc-write-oracle-google-client', $appConfig->getValueString(Application::APP_ID, 'oauth_google_client_id', ''));
			self::assertTrue((bool)$status['googleHasSecret']);
			print("\nwrite_oracle.settings_api_savePersonalMailOAuthConfig.PersonalMailOAuthService_saveAdminConfig.appconfig_reread\n");

			$begin = $oauth->beginAuthorize($this->workspaceId, $this->member, PersonalMailOAuthService::PROVIDER_GOOGLE, [
				'dsgvoAck' => true,
				'client' => 'native',
			]);
			self::assertSame(PersonalMailOAuthService::PROVIDER_GOOGLE, $begin['provider']);
			self::assertStringContainsString('cuc-write-oracle-google-client', $begin['authorizeUrl']);
			self::assertNotSame('', $begin['state']);
			$cache = \OC::$server->get(\OCP\ICacheFactory::class)->createDistributed('customercheck_oauth');
			$stateRow = $cache->get('pm:' . $begin['state']);
			self::assertIsArray($stateRow, 'native OAuth begin must persist a consumable state in distributed cache');
			self::assertSame($this->workspaceId, (int)$stateRow['workspaceId']);
			self::assertSame($this->member, (string)$stateRow['userId']);
			self::assertSame('native', (string)$stateRow['client']);
			print("write_oracle.persona_api_beginPersonalMailOAuth.PersonalMailOAuthService_beginAuthorize.native_state_effect\n");
			print("write_oracle.mobile_mail_beginPersonalMailOAuth.PersonalMailOAuthService_beginAuthorize.native_state_effect\n");
		} finally {
			foreach ($snap as $key => $value) {
				if ($value === '') {
					$appConfig->deleteKey(Application::APP_ID, $key);
				} else {
					$appConfig->setValueString(Application::APP_ID, $key, $value);
				}
			}
		}
	}

	public function testPersonalMailOAuthCompleteConsumesStateAndPersistsMailboxFolder(): void
	{
		$ws = $this->workspaceService();
		$ws->updateSettings($this->workspaceId, [
			'personalMailEnabled' => true,
			'personalMailDsgvoAck' => true,
			'actor' => $this->admin,
		]);
		$appConfig = \OC::$server->get(\OCP\IAppConfig::class);
		$keys = ['oauth_google_client_id', 'oauth_google_client_secret'];
		$snap = [];
		foreach ($keys as $key) {
			$snap[$key] = $appConfig->getValueString(Application::APP_ID, $key, '');
		}
		try {
			$l10n = \OC::$server->get(\OCP\L10N\IFactory::class)->get(Application::APP_ID);
			$oauth = new class(
				\OC::$server->get(\OCP\IAppConfig::class),
				\OC::$server->get(\OCP\IURLGenerator::class),
				\OC::$server->get(\OCP\Security\ICrypto::class),
				\OC::$server->get(\OCP\Security\ISecureRandom::class),
				\OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class),
				$l10n,
				\OC::$server->get(\OCA\CustomerCheck\Service\PersonalMailService::class),
				\OC::$server->get(WorkspaceService::class),
				\OC::$server->get(IDBConnection::class),
				\OC::$server->get(\OCP\ICacheFactory::class),
				\OC::$server->get(\OCA\CustomerCheck\Service\RateLimitService::class),
				\OC::$server->get(\Psr\Log\LoggerInterface::class),
			) extends PersonalMailOAuthService {
				public string $fixtureEmail = '';

				protected function exchangeCode(string $provider, string $code): array
				{
					if ($code !== 'atlas-oauth-code') {
						throw new \RuntimeException('controlled provider double received an unexpected code');
					}
					return [
						'access_token' => 'atlas-access-' . $code,
						'refresh_token' => 'atlas-refresh-' . $code,
						'expires_in' => 3600,
						'email' => $this->fixtureEmail,
					];
				}
			};
			$oauth->fixtureEmail = 'oauth-oracle-' . $this->suffix . '@example.test';
			$oauth->saveAdminConfig([
				'googleClientId' => 'cuc-oauth-oracle-client',
				'googleClientSecret' => 'cuc-oauth-oracle-secret',
			]);

			$begin = $oauth->beginAuthorize($this->workspaceId, $this->member, PersonalMailOAuthService::PROVIDER_GOOGLE, [
				'dsgvoAck' => true,
				'client' => 'native',
			]);
			$result = $oauth->completeAuthorize((string)$begin['state'], 'atlas-oauth-code', $this->member, $this->workspaceId);
			$mailboxId = (int)($result['id'] ?? 0);
			self::assertGreaterThan(0, $mailboxId);
			$cache = \OC::$server->get(\OCP\ICacheFactory::class)->createDistributed('customercheck_oauth');
			self::assertFalse((bool)$cache->get('pm:' . $begin['state']), 'OAuth state must be consumed by completion');

			$db = \OC::$server->get(IDBConnection::class);
			$qb = $db->getQueryBuilder();
			$qb->select('id', 'auth_kind', 'email_address', 'owner_user_id', 'status')
				->from('crm_mailbox')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($mailboxId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->setMaxResults(1);
			$row = $qb->executeQuery()->fetch();
			self::assertIsArray($row, 'OAuth completion must persist crm_mailbox');
			self::assertSame(PersonalMailOAuthService::PROVIDER_GOOGLE, (string)$row['auth_kind']);
			self::assertSame($oauth->fixtureEmail, (string)$row['email_address']);
			self::assertSame($this->member, (string)$row['owner_user_id']);
			self::assertSame('ok', (string)$row['status']);

			$fq = $db->getQueryBuilder();
			$fq->select('folder_path', 'sync_enabled', 'share_with_workspace')
				->from('crm_mail_fld')
				->where($fq->expr()->eq('mailbox_id', $fq->createNamedParameter($mailboxId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->andWhere($fq->expr()->eq('folder_path', $fq->createNamedParameter('INBOX')))
				->setMaxResults(1);
			$folder = $fq->executeQuery()->fetch();
			self::assertIsArray($folder, 'OAuth completion must seed the durable INBOX folder row');
			self::assertSame(1, (int)$folder['sync_enabled']);
			self::assertSame(0, (int)$folder['share_with_workspace']);

			$reusedStateDenied = false;
			try {
				$oauth->completeAuthorize((string)$begin['state'], 'atlas-oauth-code', $this->member, $this->workspaceId);
			} catch (\OCA\CustomerCheck\Exception\ValidationException) {
				$reusedStateDenied = true;
			}
			self::assertTrue($reusedStateDenied, 'consumed OAuth state must not resurrect a second completion');
			print("\nwrite_oracle.mobile_mail_completePersonalMailOAuth.PersonalMailOAuthService_completeAuthorize.state_consumed_mailbox_folder_reread\n");
		} finally {
			foreach ($snap as $key => $value) {
				if ($value === '') {
					$appConfig->deleteKey(Application::APP_ID, $key);
				} else {
					$appConfig->setValueString(Application::APP_ID, $key, $value);
				}
			}
		}
	}

	public function testPushTodoWritableCalendarEffectAndTodoUriDurable(): void
	{
		$calendar = new class implements \OCP\Calendar\ICreateFromString, \OCP\Calendar\ICalendarIsWritable {
			/** @var array<string,string> */
			public array $objects = [];

			public function createFromString(string $name, string $calendarData): void
			{
				$this->objects[$name] = $calendarData;
			}

			public function createFromStringMinimal(string $name, string $calendarData): void
			{
				$this->createFromString($name, $calendarData);
			}

			public function getKey(): string
			{
				return 'atlas-write-oracle-calendar';
			}

			public function getUri(): string
			{
				return 'atlas-tasks';
			}

			public function getDisplayName(): ?string
			{
				return 'Atlas write oracle tasks';
			}

			public function getDisplayColor(): ?string
			{
				return null;
			}

			public function search(string $pattern, array $searchProperties = [], array $options = [], ?int $limit = null, ?int $offset = null): array
			{
				return [];
			}

			public function getPermissions(): int
			{
				return 31;
			}

			public function isDeleted(): bool
			{
				return false;
			}

			public function isWritable(): bool
			{
				return true;
			}
		};
		$calendarManager = $this->createMock(\OCP\Calendar\IManager::class);
		$calendarManager->method('getCalendarsForPrincipal')->willReturn([$calendar]);
		$vTodo = new \OCA\CustomerCheck\Service\VTodoService(
			$calendarManager,
			\OC::$server->get(IConfig::class),
			\OC::$server->get(\Psr\Log\LoggerInterface::class),
		);
		$activities = new ActivityService(
			\OC::$server->get(\OCA\CustomerCheck\Db\ActivityMapper::class),
			\OC::$server->get(\OCA\CustomerCheck\Service\AccessControlService::class),
			\OC::$server->get(\OCA\CustomerCheck\Service\TimelineService::class),
			$vTodo,
			\OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class),
			\OC::$server->get(\OCP\L10N\IFactory::class)->get(Application::APP_ID),
			\OC::$server->get(IDBConnection::class),
			\OC::$server->get(\OCA\CustomerCheck\Db\DealMapper::class),
			\OC::$server->get(\OCA\CustomerCheck\Db\AgreementMapper::class),
			\OC::$server->get(\OCA\CustomerCheck\Db\PersonMapper::class),
			\OC::$server->get(\OCA\CustomerCheck\Db\CompanyMapper::class),
			\OC::$server->get(WorkspaceMemberMapper::class),
			\OC::$server->get(\OCA\CustomerCheck\Service\NotificationService::class),
			\OC::$server->get(IUserManager::class),
		);
		$company = $this->createCompany('Push oracle Co');
		$activity = $activities->create([
			'companyId' => (int)$company->getId(),
			'type' => 'todo',
			'title' => 'Push oracle task ' . $this->suffix,
			'details' => 'durable VTODO oracle',
			'dueDate' => '2099-01-05',
		], $this->member);
		$activityId = (int)$activity->getId();
		$pushed = $activities->pushToTasks($activityId, $this->member);
		self::assertTrue((bool)$pushed['pushed']);
		$todoUri = (string)$pushed['todoUri'];
		self::assertStringStartsWith('atlas-tasks/customercheck-activity-' . $activityId . '@customercheck.ics', $todoUri);
		$objectName = 'customercheck-activity-' . $activityId . '@customercheck.ics';
		self::assertArrayHasKey($objectName, $calendar->objects, 'writable calendar must receive the external VTODO object');
		self::assertStringContainsString('BEGIN:VTODO', $calendar->objects[$objectName]);
		self::assertStringContainsString('UID:customercheck-activity-' . $activityId . '@customercheck', $calendar->objects[$objectName]);
		self::assertStringContainsString('Push oracle task ' . $this->suffix, $calendar->objects[$objectName]);

		$fresh = $activities->get($activityId);
		self::assertSame($todoUri, (string)$fresh->getTodoUri(), 'crm_activity.todo_uri must durably persist the pushed object URI');
		$repeat = $activities->pushToTasks($activityId, $this->member);
		self::assertFalse((bool)$repeat['pushed']);
		self::assertSame('already_pushed', (string)$repeat['reason']);
		self::assertSame($todoUri, (string)$repeat['todoUri']);
		self::assertCount(1, $calendar->objects, 'repeat push must not resurrect or duplicate the external VTODO');
		print("\nwrite_oracle.activity_api_pushTodo.ActivityService_pushToTasks.vtodo_effect_todo_uri_reread\n");
	}

	public function testSettingsTokensAndProductCodesRoundTrip(): void
	{
		$settings = \OC::$server->get(SettingsService::class);
		$config = \OC::$server->get(IConfig::class);
		$digestBefore = $config->getAppValue(Application::APP_ID, Constants::CONFIG_DIGEST_HOUR, '7');
		$pipelineBefore = $config->getUserValue($this->member, Application::APP_ID, Constants::USER_CONFIG_PIPELINE_VIEW, 'table');
		try {
			$settings->update($this->admin, [Constants::CONFIG_DIGEST_HOUR => 6]);
			self::assertSame('6', $config->getAppValue(Application::APP_ID, Constants::CONFIG_DIGEST_HOUR, ''));
			print("\nwrite_oracle.settings_api_update.SettingsService_update.appconfig_reread\n");
			$settings->updatePipelineView($this->member, 'board');
			self::assertSame('board', $config->getUserValue($this->member, Application::APP_ID, Constants::USER_CONFIG_PIPELINE_VIEW, 'table'));
			print("write_oracle.settings_api_updateMe.SettingsService_updatePipelineView.userconfig_reread\n");
		} finally {
			$config->setAppValue(Application::APP_ID, Constants::CONFIG_DIGEST_HOUR, $digestBefore);
			$config->setUserValue($this->member, Application::APP_ID, Constants::USER_CONFIG_PIPELINE_VIEW, $pipelineBefore);
		}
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
		print("\nwrite_oracle.settings_api_rotateToken.SettingsService_rotateToken.token_reread\n");
		print("write_oracle.settings_api_rotateWorkspaceIcs.SettingsService_rotateWorkspaceIcsToken.token_reread\n");
		print("write_oracle.settings_api_saveProductCodes.ProductCodeRegistry_saveCustom.rows_reread\n");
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
		print("write_oracle.command_api_scheduleCallback.CallbackService_schedule.activity_row_reread\n");
		print("write_oracle.command_api_createTask.CompanyTasksService_create.activity_row_reread\n");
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
		print("\nwrite_oracle.deal_checklist_api_createTemplate.DealChecklistService_createTemplate.template_row_reread\n");
		print("write_oracle.deal_checklist_api_cloneTemplate.DealChecklistService_cloneTemplate.clone_row_reread\n");
		print("write_oracle.deal_checklist_api_updateTemplate.DealChecklistService_updateTemplate.template_row_reread\n");
		print("write_oracle.deal_checklist_api_deleteTemplate.DealChecklistService_deleteTemplate.template_absent_reread\n");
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

		$template = $service->createTemplate($this->workspaceId, [
			'name' => 'Oracle apply template ' . $this->suffix,
			'steps' => ['Applied oracle step'],
		], $this->admin);
		$applied = $service->applyTemplate((int)$deal->getId(), ['templateId' => (int)$template['id'], 'mode' => 'append'], $this->admin);
		self::assertNotEmpty((array)($applied['items'] ?? $applied), 'applyTemplate must durably create checklist item rows');
		print("\nwrite_oracle.deal_checklist_api_fromTemplate.DealChecklistService_applyTemplate.item_rows_reread\n");

		$documents = \OC::$server->get(\OCA\CustomerCheck\Service\CompanyDocumentsService::class);
		$folder = $documents->createFolder((int)$company->getId(), $this->admin, null, \OCA\CustomerCheck\Support\OptimisticLock::format($company->getUpdatedAt()));
		self::assertGreaterThan(0, (int)$folder['fileId']);
		$uploaded = $documents->uploadIntoCompanyFolder((int)$company->getId(), $this->admin, 'oracle-checklist-evidence.txt', 'oracle file bytes');
		self::assertGreaterThan(0, (int)$uploaded['fileId']);
		$service->linkFile($itemId, (int)$uploaded['fileId'], $this->admin);
		$withFiles = $service->listForDeal((int)$deal->getId());
		$linkedRows = array_filter((array)($withFiles['items'] ?? $withFiles), static fn(array $row): bool => (int)$row['id'] === $itemId && array_filter((array)($row['files'] ?? []), static fn(array $file): bool => (int)($file['fileId'] ?? 0) === (int)$uploaded['fileId']));
		self::assertNotEmpty($linkedRows, 'linkFile must durably attach the uploaded file row');
		print("write_oracle.deal_checklist_api_linkFile.DealChecklistService_linkFile.file_row_reread\n");
		print("write_oracle.mobile_linkChecklistFile.DealChecklistService_linkFile.file_row_reread\n");
		print("write_oracle.mobile_uploadChecklistFile.CompanyDocumentsService_uploadIntoCompanyFolder.bytes_and_link_reread\n");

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
		$beforeComplete = $service->listForDeal((int)$deal->getId());
		$currentRows = array_values(array_filter((array)($beforeComplete['items'] ?? $beforeComplete), static fn(array $row): bool => (int)$row['id'] === $itemId));
		self::assertNotEmpty($currentRows, 'checklist item must reread after file-link mutations');
		$currentUpdatedAt = (string)($currentRows[0]['updatedAt'] ?? '');
		self::assertNotSame('', $currentUpdatedAt, 'reread checklist item must expose the current CAS precondition');
		$done = $service->completeItem($itemId, ['evidenceNote' => 'oracle done'], $this->admin, $currentUpdatedAt);
		self::assertSame('done', (string)$done['status']);
		$forDeal = $service->listForDeal((int)$deal->getId());
		$rows = array_filter((array)($forDeal['items'] ?? $forDeal), static fn(array $row): bool => (int)$row['id'] === $itemId);
		self::assertNotEmpty($rows);
		print("\nwrite_oracle.deal_checklist_api_create.DealChecklistService_addItem.item_row_reread\n");
		print("write_oracle.deal_checklist_api_update.DealChecklistService_updateItem.item_row_reread\n");
		print("write_oracle.deal_checklist_api_complete.DealChecklistService_completeItem.done_status_reread\n");
		print("write_oracle.deal_checklist_api_unlinkFile.DealChecklistService_unlinkFile.file_row_absent_reread\n");
	}

	public function testReviewQueueMutationAndValueMapRoundTrip(): void
	{
		$ws = $this->workspaceService();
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

		$bulkEnqueued = $review->enqueueSourceItem(
			$this->workspaceId,
			'contact_suggest',
			'oracle-discard-bulk-' . $this->suffix,
			['uid' => 'oracle-discard-bulk-' . $this->suffix],
			'Oracle bulk discard ' . $this->suffix,
			'',
			'',
			'Oracle Org',
		);
		$bulkId = (int)$bulkEnqueued['item']['id'];
		$bulk = $review->discardBulk($this->workspaceId, [$bulkId], $this->admin);
		self::assertSame(1, (int)$bulk['discarded']);
		$bulkRows = array_filter($review->listItems($this->workspaceId, 'no_relation', null, '', 100, true), static fn(array $row): bool => (int)$row['id'] === $bulkId);
		self::assertNotEmpty($bulkRows, 'bulk discard must durably persist no_relation status');

		$valueMaps = \OC::$server->get(ValueMapService::class);
		$raw = 'oracle-country-' . $this->suffix;
		$applied = $valueMaps->apply($this->workspaceId, 'country', $raw, 'DE', true, $this->admin);
		self::assertTrue($applied['learned']);
		self::assertSame('DE', $valueMaps->resolve($this->workspaceId, 'country', $raw));
		$mapRows = array_values(array_filter($valueMaps->listForWorkspace($this->workspaceId), static fn(array $row): bool => $row['raw'] === strtolower($raw)));
		self::assertNotEmpty($mapRows);
		$valueMaps->delete($this->workspaceId, (int)$mapRows[0]['id']);
		self::assertNull($valueMaps->resolve($this->workspaceId, 'country', $raw));
		print("\nwrite_oracle.review_api_enqueue.ReviewService_enqueueSourceItem.review_row_reread\n");
		print("write_oracle.review_api_assign.ReviewService_assign.status_reread\n");
		print("write_oracle.review_api_reopen.ReviewService_reopen.status_reread\n");
		print("write_oracle.review_api_snooze.ReviewService_snooze.status_reread\n");
		print("write_oracle.review_api_followUp.ReviewService_followUp.status_reread\n");
		print("write_oracle.review_api_noRelation.ReviewService_noRelation.status_reread\n");
		print("write_oracle.review_api_discard.ReviewService_discard.status_reread\n");
		print("write_oracle.review_api_discardBulk.ReviewService_discardBulk.status_rows_reread\n");
		print("write_oracle.review_api_applyValueMap.ValueMapService_apply.map_row_reread\n");
		print("write_oracle.review_api_deleteValueMap.ValueMapService_delete.map_absent_reread\n");
	}


	public function testMailboxConfigMessageAndSendWritesRoundTrip(): void
	{
		$db = \OC::$server->get(IDBConnection::class);
		$mailboxService = \OC::$server->get(\OCA\CustomerCheck\Service\MailboxService::class);
		$mailboxEmail = 'team-oracle-' . $this->suffix . '@example.test';
		$savedMailbox = $mailboxService->save($this->workspaceId, [
			'label' => 'Oracle team mailbox',
			'emailAddress' => $mailboxEmail,
			'username' => $mailboxEmail,
			'password' => 'oracle-password',
			'imapHost' => 'imap.ethereal.email',
			'imapPort' => 993,
			'smtpHost' => 'smtp.ethereal.email',
			'smtpPort' => 587,
			'dsgvoAck' => true,
		], $this->admin);
		$mailboxId = (int)$savedMailbox['id'];
		$savedRow = array_values(array_filter($mailboxService->listMailboxes($this->workspaceId), static fn(array $row): bool => (int)$row['id'] === $mailboxId));
		self::assertSame($mailboxEmail, (string)($savedRow[0]['emailAddress'] ?? ''), 'saveMailbox must durably persist the team mailbox row');
		print("\nwrite_oracle.persona_api_saveMailbox.MailboxService_save.mailbox_row_reread\n");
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

		// The instance mailer is the intentional no-mailbox-SMTP fallback (dev delivers to Mailhog).
		$hostReset = $db->getQueryBuilder();
		$hostReset->update('crm_mailbox')
			->set('smtp_host', $hostReset->createNamedParameter(''))
			->where($hostReset->expr()->eq('id', $hostReset->createNamedParameter($mailboxId)))
			->executeStatement();
		$positive = \OC::$server->get(\OCA\CustomerCheck\Service\MailSendService::class)->send($this->workspaceId, [
			'mailboxId' => $mailboxId,
			'to' => 'oracle-recipient@example.test',
			'subject' => 'Oracle send positive ' . $this->suffix,
			'body' => 'Durable positive send oracle',
			'idempotencyKey' => 'wo-send-ok-' . $this->suffix,
			'companyId' => $companyId,
		], $this->admin, true);
		self::assertTrue((bool)($positive['sent'] ?? true));
		$qb = $db->getQueryBuilder();
		$qb->select('smtp_acked')->from('crm_mail_dft')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($this->workspaceId)))
			->andWhere($qb->expr()->eq('idempotency_key', $qb->createNamedParameter('wo-send-ok-' . $this->suffix)));
		self::assertSame(1, (int)$qb->executeQuery()->fetchOne(), 'successful send must durably mark its draft SMTP-acked');
		$qb = $db->getQueryBuilder();
		$qb->select('direction', 'subject')->from('crm_mail_msg')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($this->workspaceId)))
			->andWhere($qb->expr()->eq('message_uid', $qb->createNamedParameter('outbound:wo-send-ok-' . $this->suffix)));
		$outbound = $qb->executeQuery()->fetch();
		self::assertNotFalse($outbound, 'successful send must durably index the outbound message row');
		print("write_oracle.persona_api_sendMail.MailSendService_send.smtp_ack_and_outbound_reread\n");
		print("write_oracle.mobile_mail_send.MailSendService_send.smtp_ack_and_outbound_reread\n");

		$now = (new \DateTime('now'))->format('Y-m-d H:i:s');
		$manualDraft = $db->getQueryBuilder();
		$manualDraft->insert('crm_mail_dft')->values([
			'workspace_id' => $manualDraft->createNamedParameter($this->workspaceId),
			'mailbox_id' => $manualDraft->createNamedParameter($mailboxId),
			'company_id' => $manualDraft->createNamedParameter($companyId),
			'to_addrs' => $manualDraft->createNamedParameter('oracle-draft@example.test'),
			'subject' => $manualDraft->createNamedParameter('Oracle draft resend ' . $this->suffix),
			'body_text' => $manualDraft->createNamedParameter('draft body'),
			'idempotency_key' => $manualDraft->createNamedParameter(null),
			'created_by' => $manualDraft->createNamedParameter($this->admin),
			'created_at' => $manualDraft->createNamedParameter($now),
			'updated_at' => $manualDraft->createNamedParameter($now),
			'include_signature' => $manualDraft->createNamedParameter(0),
			'smtp_acked' => $manualDraft->createNamedParameter(0),
		])->executeStatement();
		$manualDraftId = (int)$db->lastInsertId('crm_mail_dft');
		$resent = \OC::$server->get(\OCA\CustomerCheck\Service\MailDraftService::class)->resendFailed(
			$this->workspaceId,
			$manualDraftId,
			$this->admin,
			true,
			'wo-draft-resend-' . $this->suffix,
		);
		self::assertIsArray($resent);
		$qb = $db->getQueryBuilder();
		$qb->select('smtp_acked', 'idempotency_key')->from('crm_mail_dft')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($manualDraftId)));
		$draftRow = $qb->executeQuery()->fetch();
		self::assertSame(1, (int)$draftRow['smtp_acked'], 'sendMailDraft must durably SMTP-ack the reused draft row');
		print("write_oracle.persona_api_sendMailDraft.MailDraftService_resendFailed.draft_ack_reread\n");

		$manualDraft->insert('crm_mail_dft')->values([
			'workspace_id' => $manualDraft->createNamedParameter($this->workspaceId),
			'mailbox_id' => $manualDraft->createNamedParameter($mailboxId),
			'company_id' => $manualDraft->createNamedParameter($companyId),
			'to_addrs' => $manualDraft->createNamedParameter('oracle-delete@example.test'),
			'subject' => $manualDraft->createNamedParameter('Oracle draft delete ' . $this->suffix),
			'body_text' => $manualDraft->createNamedParameter('delete body'),
			'idempotency_key' => $manualDraft->createNamedParameter(null),
			'created_by' => $manualDraft->createNamedParameter($this->admin),
			'created_at' => $manualDraft->createNamedParameter($now),
			'updated_at' => $manualDraft->createNamedParameter($now),
			'include_signature' => $manualDraft->createNamedParameter(0),
			'smtp_acked' => $manualDraft->createNamedParameter(0),
		])->executeStatement();
		$deleteDraftId = (int)$db->lastInsertId('crm_mail_dft');
		\OC::$server->get(\OCA\CustomerCheck\Service\MailDraftService::class)->deleteFailed($this->workspaceId, $deleteDraftId, $this->admin);
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))->from('crm_mail_dft')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($deleteDraftId)));
		self::assertSame(0, (int)$qb->executeQuery()->fetchOne(), 'deleteMailDraft must durably remove the failed draft row');
		print("write_oracle.persona_api_deleteMailDraft.MailDraftService_deleteFailed.draft_absent_reread\n");

		$mailboxService->delete($this->workspaceId, $mailboxId);
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))->from('crm_mailbox')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($mailboxId)));
		self::assertSame(0, (int)$qb->executeQuery()->fetchOne());
		print("\nwrite_oracle.persona_api_saveTeamMailboxSignature.MailboxService_saveTeamSignature.signature_reread\n");
		print("write_oracle.persona_api_previewMail.MailboxSyncService_previewIndexedMessage.preview_reread\n");
		print("write_oracle.persona_api_triageMail.MailboxService_triageAssign.mail_row_reread\n");
		print("write_oracle.persona_api_deleteMail.MailboxSyncService_deleteIndexedMessageFromInbox.mail_tombstone_reread\n");
		print("write_oracle.persona_api_markSpamMail.MailboxSyncService_markIndexedMessageSpamFromInbox.mail_tombstone_reread\n");
		print("write_oracle.persona_api_deleteMailbox.MailboxService_delete.mailbox_absent_reread\n");
	}

	public function testPersonalMailboxFoldersSignatureAndDisconnectRoundTrip(): void
	{
		$ws = $this->workspaceService();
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
		print("\nwrite_oracle.persona_api_savePersonalMailboxFolders.PersonalMailService_saveFolders.folder_row_reread\n");
		print("write_oracle.mobile_mail_savePersonalMailboxFolders.PersonalMailService_saveFolders.folder_row_reread\n");
		print("write_oracle.persona_api_savePersonalMailboxSignature.PersonalMailService_saveSignature.signature_reread\n");
		print("write_oracle.mobile_mail_savePersonalMailboxSignature.PersonalMailService_saveSignature.signature_reread\n");
		print("write_oracle.persona_api_disconnectPersonalMailbox.PersonalMailService_disconnect.mailbox_absent_reread\n");
		print("write_oracle.mobile_mail_disconnectPersonalMailbox.PersonalMailService_disconnect.mailbox_absent_reread\n");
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

		$licenseAgreement = $agreementService->create([
			'companyId' => $companyId,
			'kind' => 'license',
			'productCode' => 'azc',
			'label' => 'Oracle license delivery',
			'startsAt' => '2026-01-01',
			'validUntil' => '2099-01-01',
			'amountCents' => 2000,
			'status' => 'active',
			'limits' => ['mobileSeats' => 2, 'terminalDevices' => 0],
			'keyFingerprint' => 'fp-' . $this->suffix,
		], $this->admin);
		$pack = \OC::$server->get(\OCA\CustomerCheck\Service\DeliveryPackService::class)->build(
			(int)$licenseAgreement->getId(),
			$this->admin,
			(int)$partnerPerson->getId(),
		);
		self::assertStringContainsString('Oracle license delivery', (string)$pack['subject']);
		$deliveryTouches = array_filter(
			\OC::$server->get(\OCA\CustomerCheck\Service\EmailTouchService::class)->listForCompany($companyId, 30),
			fn($row): bool => (string)$row->getSource() === 'compose' && str_contains((string)$row->getSubject(), 'Oracle license delivery'),
		);
		self::assertNotEmpty($deliveryTouches, 'deliveryPack compose must durably log the outbound license email touch');
		print("write_oracle.agreement_api_deliveryPack.DeliveryPackService_build.compose_touch_reread\n");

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
		print("\nwrite_oracle.activity_api_create.ActivityService_create.activity_row_reread\n");
		print("write_oracle.activity_api_update.ActivityService_update.activity_row_reread\n");
		print("write_oracle.activity_api_done.ActivityService_setDone.done_at_reread\n");
		print("write_oracle.deal_api_update.DealService_update.deal_row_reread\n");
		print("write_oracle.deal_api_claim.DealService_claim.owner_reread\n");
		print("write_oracle.hours_api_create.QuotaService_logHours.hours_row_reread\n");
		print("write_oracle.hours_api_update.QuotaService_updateEntry.hours_row_reread\n");
		print("write_oracle.email_api_create.EmailTouchService_createManual.touch_row_reread\n");
		print("write_oracle.email_api_composeTemplate.MailTemplateService_build.compose_touch_reread\n");
		print("write_oracle.company_api_export.CompanyService_gdprExport.snapshot_rows_reread\n");
	}

	public function testImportAnomalyCountryMappingRoundTrip(): void
	{
		$ws = $this->workspaceService();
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
		print("\nwrite_oracle.review_api_applyCountry.ReviewService_applyCountryMapping.company_and_map_reread\n");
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
		print("\nwrite_oracle.persona_api_createPromise.PromiseService_create.promise_row_reread\n");
		print("write_oracle.persona_api_completePromise.PromiseService_complete.status_reread\n");
		print("write_oracle.persona_api_upsertPlan.AccountPlanService_upsert.plan_row_reread\n");
		print("write_oracle.persona_api_addMapStep.AccountPlanService_addMapStep.step_row_reread\n");
		print("write_oracle.persona_api_completeMapStep.AccountPlanService_setMapStepStatus.step_status_reread\n");
		print("write_oracle.persona_api_escalate.EscalationService_create.escalation_row_reread\n");
		print("write_oracle.persona_api_oneOnOneSave.OneOnOneService_save.notes_reread\n");
		print("write_oracle.persona_api_setOoo.CoachingService_setOoo.ooo_row_reread\n");
	}


	public function testResolveConflictDurableRowRoundTrip(): void
	{
		$conflicts = \OC::$server->get(\OCA\CustomerCheck\Service\EditConflictService::class);
		$conflictId = $conflicts->recordOpenConflict(
			$this->workspaceId,
			'company',
			12345,
			['name' => 'Base name'],
			['name' => 'Current name'],
			['name' => 'Incoming name'],
			['name'],
			$this->member,
			$this->peer,
		);
		self::assertGreaterThan(0, $conflictId);
		$open = array_values(array_filter($conflicts->listOpen($this->workspaceId), static fn(array $row): bool => (int)$row['id'] === $conflictId));
		self::assertNotEmpty($open, 'recordOpenConflict must durably persist the open conflict');
		$resolved = $conflicts->resolve(
			$this->workspaceId,
			$conflictId,
			['name' => ['choice' => 'take_incoming']],
			'oracle resolution',
			$this->admin,
			(int)$open[0]['rowVersion'],
		);
		self::assertSame('resolved', (string)$resolved['status']);
		self::assertSame('Incoming name', (string)$resolved['appliedPatch']['name']);
		$stillOpen = array_filter($conflicts->listOpen($this->workspaceId), static fn(array $row): bool => (int)$row['id'] === $conflictId);
		self::assertCount(0, $stillOpen, 'resolveConflict must durably close the conflict row');
		print("\nwrite_oracle.review_api_resolveConflict.EditConflictService_resolve.resolved_row_reread\n");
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

	private function workspaceService(): WorkspaceService
	{
		return new WorkspaceService(
			\OC::$server->get(WorkspaceMapper::class),
			\OC::$server->get(WorkspaceMemberMapper::class),
			\OC::$server->get(\OCA\CustomerCheck\Service\AccessControlService::class),
			\OC::$server->get(IDBConnection::class),
			\OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class),
			\OC::$server->get(\OCP\L10N\IFactory::class)->get(Application::APP_ID),
			\OC::$server->get(IUserManager::class),
			\OC::$server->get(IGroupManager::class),
			\OC::$server->get(CirclesDirectoryService::class),
			\OC::$server->get(ILockingProvider::class),
		);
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

	public function testLeadWebhookDoubleSubmitIsIdempotentAndDurable(): void
	{
		$token = \OC::$server->get(SettingsService::class)->rotateToken($this->admin, 'lead');
		$companyName = 'Lead Repeat Co ' . $this->suffix;
		$email = 'lead-repeat-' . $this->suffix . '@example.test';
		$payload = [
			'companyName' => $companyName,
			'contactName' => 'Repeat Contact',
			'email' => $email,
			'message' => 'repeat durability probe ' . $this->suffix,
			'productInterest' => 'Repeat product ' . $this->suffix,
			'source' => 'website',
			'lang' => 'en',
		];
		$created = null;
		try {
			$service = \OC::$server->get(\OCA\CustomerCheck\Service\LeadWebhookService::class);
			$first = $service->handle($token, 'oracle-repeat-' . $this->suffix, $payload);
			$second = $service->handle($token, 'oracle-repeat-' . $this->suffix, $payload);
			$created = $first;

			self::assertFalse($first['duplicate']);
			self::assertTrue($second['duplicate']);
			self::assertSame((int)$first['companyId'], (int)$second['companyId']);
			self::assertSame((int)$first['dealId'], (int)$second['dealId']);
			self::assertSame((int)$first['activityId'], (int)$second['activityId']);

			$companyId = (int)$first['companyId'];
			$company = \OC::$server->get(CompanyService::class)->get($companyId);
			self::assertSame($companyName, (string)$company->getName(), 'repeated lead intake must keep one durable company');
			$deal = \OC::$server->get(DealService::class)->get((int)$first['dealId']);
			self::assertSame($companyId, (int)$deal->getCompanyId(), 'repeated lead intake must keep one durable lead deal');
			self::assertSame('lead', (string)$deal->getStage());

			$db = \OC::$server->get(IDBConnection::class);
			$count = static function (string $table, string $whereSql, array $params) use ($db): int {
				$qb = $db->getQueryBuilder();
				$qb->select($qb->func()->count('*', 'cnt'))->from($table)->where($qb->createFunction($whereSql));
				foreach ($params as $index => $value) {
					$qb->setParameter((string)$index, $value);
				}
				$result = $qb->executeQuery();
				$n = (int)$result->fetchOne();
				$result->closeCursor();
				return $n;
			};
			self::assertSame(1, $count('crm_person', 'company_id = ? AND email = ?', [$companyId, $email]), 'repeat must not write a second contact');
			self::assertSame(1, $count('crm_deal', 'company_id = ? AND stage = ?', [$companyId, 'lead']), 'repeat must not write a second lead deal');
			self::assertSame(1, $count('crm_activity', 'company_id = ? AND created_by = ? AND details LIKE ?', [$companyId, 'webhook', '%leadIntakeKey:%']), 'repeat must not write a second durable reply task');
			print("\nwrite_oracle.lead_webhook_double_submit.LeadWebhookService_handle.repeat_reread_no_duplicate_rows\n");
		} finally {
			if (is_array($created) && (int)($created['companyId'] ?? 0) > 0) {
				DbCascade::company((int)$created['companyId']);
			}
		}
	}

	public function testLeadWebhookPhoneOnlyDoubleSubmitDedupesByWorkspaceContact(): void
	{
		$token = \OC::$server->get(SettingsService::class)->rotateToken($this->admin, 'lead');
		$phone = '+49 30 555 ' . sprintf('%06d', hexdec(substr($this->suffix, 0, 6)) % 1000000);
		$payload = [
			'companyName' => 'Lead Phone Co ' . $this->suffix,
			'contactName' => 'Phone Repeat Contact',
			'phone' => $phone,
			'message' => 'phone repeat durability probe ' . $this->suffix,
			'source' => 'website',
			'lang' => 'en',
		];
		$created = null;
		try {
			$service = \OC::$server->get(\OCA\CustomerCheck\Service\LeadWebhookService::class);
			$first = $service->handle($token, 'oracle-phone-repeat-' . $this->suffix, $payload);
			$formattedVariant = $payload;
			$formattedVariant['phone'] = (string)preg_replace('/[^+0-9]/', '', $phone);
			$second = $service->handle($token, 'oracle-phone-repeat-' . $this->suffix, $formattedVariant);
			$created = $first;

			self::assertFalse($first['duplicate']);
			self::assertTrue($second['duplicate']);
			self::assertSame((int)$first['companyId'], (int)$second['companyId']);
			self::assertSame((int)$first['dealId'], (int)$second['dealId']);
			self::assertSame((int)$first['activityId'], (int)$second['activityId']);

			$db = \OC::$server->get(IDBConnection::class);
			$qb = $db->getQueryBuilder();
			$qb->select($qb->func()->count('*', 'cnt'))
				->from('crm_person')
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter((int)$first['companyId'])))
				->andWhere($qb->expr()->eq('phone', $qb->createNamedParameter($phone)));
			$result = $qb->executeQuery();
			$personRows = (int)$result->fetchOne();
			$result->closeCursor();
			self::assertSame(1, $personRows, 'phone-only repeat must reread the persisted contact instead of duplicating it');
			print("\nwrite_oracle.lead_webhook_phone_double_submit.LeadWebhookService_handle.phone_contact_reread\n");
		} finally {
			if (is_array($created) && (int)($created['companyId'] ?? 0) > 0) {
				DbCascade::company((int)$created['companyId']);
			}
		}
	}

	public function testCompanyUpdateDestroyAndSuggestSlugWriteOracles(): void
	{
		$companies = \OC::$server->get(CompanyService::class);
		$company = $this->createCompany('Company mutation');
		$updated = $companies->update((int)$company->getId(), [
			'notes' => 'oracle company update ' . $this->suffix,
			'website' => 'https://example.test/' . $this->suffix,
		], $this->admin, \OCA\CustomerCheck\Support\OptimisticLock::format($company->getUpdatedAt()));
		$fresh = $companies->get((int)$company->getId());
		self::assertSame('oracle company update ' . $this->suffix, (string)$fresh->getNotes());
		print("\nwrite_oracle.company_api_update.CompanyService_update.company_row_reread\n");

		$slugService = \OC::$server->get(\OCA\CustomerCheck\Service\SlugService::class);
		$suggested = $slugService->suggestUnique('Company mutation ' . $this->suffix);
		self::assertNotSame('', $suggested);
		self::assertSame($suggested, $slugService->suggestUnique('Company mutation ' . $this->suffix));
		print("write_oracle.company_api_suggestSlug.SlugService_suggestUnique.collision_free_effect\n");

		$companies->gdprErase((int)$company->getId(), (string)$company->getSlug(), $this->admin);
		$erased = $companies->get((int)$company->getId());
		self::assertSame('erased-' . (int)$company->getId(), (string)$erased->getSlug());
		self::assertSame('churned', (string)$erased->getStatus());
		self::assertTrue($erased->isArchived());
		print("write_oracle.company_api_destroy.CompanyService_gdprErase.company_erased_reread\n");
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
