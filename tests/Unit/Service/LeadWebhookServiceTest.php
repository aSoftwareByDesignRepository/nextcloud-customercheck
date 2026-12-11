<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Db\Person;
use OCA\CustomerCheck\Db\PersonMapper;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\LeadWebhookService;
use OCA\CustomerCheck\Service\NotificationService;
use OCA\CustomerCheck\Service\PersonService;
use OCA\CustomerCheck\Service\RateLimitService;
use OCA\CustomerCheck\Service\SettingsService;
use OCA\CustomerCheck\Service\SlugService;
use OCA\CustomerCheck\Service\TimelineService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class LeadWebhookServiceTest extends TestCase
{
	/** @var list<Activity> */
	private array $insertedActivities = [];

	private function service(
		bool $tokenOk = true,
		bool $rateOk = true,
		?Company $created = null,
	): LeadWebhookService {
		$this->insertedActivities = [];
		$settings = $this->createMock(SettingsService::class);
		$settings->method('tokenMatches')->willReturn($tokenOk);
		$rate = $this->createMock(RateLimitService::class);
		$rate->method('allow')->willReturn($rateOk);
		$companies = $this->createMock(CompanyService::class);
		$slug = $this->createMock(SlugService::class);
		$slug->method('suggestUnique')->willReturn('lead-co');
		$persons = $this->createMock(PersonMapper::class);
		$persons->method('findByEmail')->willReturn([]);
		$personService = $this->createMock(PersonService::class);
		$personService->method('create')->willReturnCallback(static function (int $companyId, array $input) {
			$p = new Person();
			$p->setId(9);
			$p->setCompanyId($companyId);
			$p->setName((string)($input['name'] ?? ''));
			$p->setEmail($input['email'] ?? null);
			$p->setPhone($input['phone'] ?? null);
			$p->setIsPrimary(!empty($input['isPrimary']) ? 1 : 0);
			return $p;
		});
		$deals = $this->createMock(DealMapper::class);
		$deals->method('findOpenByCompany')->willReturn([]);
		$deals->method('insert')->willReturnCallback(static function ($d) {
			$d->setId(55);
			return $d;
		});
		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('insert')->willReturnCallback(function ($a) {
			$a->setId(77);
			$this->insertedActivities[] = $a;
			return $a;
		});
		$timeline = $this->createMock(TimelineService::class);
		$notifications = $this->createMock(NotificationService::class);
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getSettings')->willReturn([
			'wipLimit' => 5,
			'leadSlaHours' => 48,
			'stuckChaseDays' => 3,
			'mailRetentionDays' => 365,
			'digestEnabled' => true,
		]);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-07-20 12:00:00'));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn ($s) => $s);

		$company = $created ?? new Company();
		if ($created === null) {
			$company->setId(42);
			$company->setSlug('lead-co');
			$company->setName('Lead Co');
			$company->setWorkspaceId(7);
		}
		$companies->method('create')->willReturn($company);
		$companies->method('get')->willReturn($company);

		return new LeadWebhookService(
			$settings,
			$rate,
			$companies,
			$workspaces,
			$slug,
			$personService,
			$persons,
			$deals,
			$activities,
			$timeline,
			$notifications,
			$time,
			$l10n,
		);
	}

	public function testInvalidTokenRejected(): void
	{
		$s = $this->service(false, true);
		$this->expectException(ValidationException::class);
		try {
			$s->handle('bad', '1.2.3.4', ['companyName' => 'Acme', 'email' => 'a@b.co']);
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_HOOK_TOKEN_INVALID, $e->getErrorCode());
			throw $e;
		}
	}

	public function testRateLimitRejected(): void
	{
		$s = $this->service(true, false);
		$this->expectException(ValidationException::class);
		try {
			$s->handle('tok', '1.2.3.4', ['companyName' => 'Acme', 'email' => 'a@b.co']);
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_HOOK_RATE_LIMITED, $e->getErrorCode());
			throw $e;
		}
	}

	public function testRequiresEmailOrPhone(): void
	{
		$s = $this->service();
		$this->expectException(ValidationException::class);
		try {
			$s->handle('tok', '1.2.3.4', ['companyName' => 'Acme']);
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_HOOK_VALIDATION, $e->getErrorCode());
			throw $e;
		}
	}

	public function testRequiresCompanyNameMinLength(): void
	{
		$s = $this->service();
		$this->expectException(ValidationException::class);
		try {
			$s->handle('tok', '1.2.3.4', ['companyName' => 'A', 'email' => 'a@b.co']);
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_HOOK_VALIDATION, $e->getErrorCode());
			$this->assertArrayHasKey('companyName', $e->getFields());
			throw $e;
		}
	}

	public function testHappyPathCreatesCompanyDealActivity(): void
	{
		$inserted = null;
		$settings = $this->createMock(SettingsService::class);
		$settings->method('tokenMatches')->willReturn(true);
		$rate = $this->createMock(RateLimitService::class);
		$rate->method('allow')->willReturn(true);
		$companies = $this->createMock(CompanyService::class);
		$slug = $this->createMock(SlugService::class);
		$slug->method('suggestUnique')->willReturn('lead-co');
		$persons = $this->createMock(PersonMapper::class);
		$persons->method('findByEmail')->willReturn([]);
		$personService = $this->createMock(PersonService::class);
		$personService->method('create')->willReturn(new Person());
		$deals = $this->createMock(DealMapper::class);
		$deals->method('findOpenByCompany')->willReturn([]);
		$deals->method('insert')->willReturnCallback(static function ($d) use (&$inserted) {
			$d->setId(55);
			$inserted = $d;
			return $d;
		});
		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('insert')->willReturnCallback(function ($a) {
			$a->setId(77);
			$this->insertedActivities[] = $a;
			return $a;
		});
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->expects($this->once())->method('getSettings')->with(7)->willReturn([
			'wipLimit' => 5,
			'leadSlaHours' => 48,
			'stuckChaseDays' => 3,
			'mailRetentionDays' => 365,
			'digestEnabled' => true,
		]);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-07-20 12:00:00'));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn ($s) => $s);

		$company = new Company();
		$company->setId(42);
		$company->setSlug('lead-co');
		$company->setName('Lead Co');
		$company->setWorkspaceId(7);
		$companies->method('create')->willReturn($company);
		$companies->method('get')->willReturn($company);

		$s = new LeadWebhookService(
			$settings,
			$rate,
			$companies,
			$workspaces,
			$slug,
			$personService,
			$persons,
			$deals,
			$activities,
			$this->createMock(TimelineService::class),
			$this->createMock(NotificationService::class),
			$time,
			$l10n,
		);
		$result = $s->handle('tok', '1.2.3.4', [
			'companyName' => 'Lead Co',
			'email' => 'lead@example.com',
			'contactName' => 'Sam',
			'message' => 'Need a quote',
		]);
		$this->assertSame(42, $result['companyId']);
		$this->assertSame(55, $result['dealId']);
		$this->assertSame('lead-co', $result['slug']);
		$this->assertCount(1, $this->insertedActivities);
		$this->assertSame('email', (string)$this->insertedActivities[0]->getType());
		$this->assertNotNull($inserted);
		$this->assertNull($inserted->getOwnerUserId());
		$this->assertSame('2026-07-22 12:00:00', $inserted->getLeadSlaDueAt()->format('Y-m-d H:i:s'));
	}

	public function testPhoneOnlyCreatesCallActivity(): void
	{
		$s = $this->service();
		$s->handle('tok', '1.2.3.4', [
			'companyName' => 'Phone Co',
			'phone' => '+49123456789',
			'contactName' => 'Pat',
		]);
		$this->assertCount(1, $this->insertedActivities);
		$this->assertSame('call', (string)$this->insertedActivities[0]->getType());
	}

	public function testArchivedEmailMatchCreatesFreshCompany(): void
	{
		$settings = $this->createMock(SettingsService::class);
		$settings->method('tokenMatches')->willReturn(true);
		$rate = $this->createMock(RateLimitService::class);
		$rate->method('allow')->willReturn(true);

		$archived = new Company();
		$archived->setId(11);
		$archived->setSlug('old-co');
		$archived->setName('Old Co');
		$archived->setWorkspaceId(1);
		$archived->setArchivedAt(new \DateTime('2026-01-01'));

		$fresh = new Company();
		$fresh->setId(99);
		$fresh->setSlug('fresh-co');
		$fresh->setName('Fresh Co');
		$fresh->setWorkspaceId(1);

		$person = new Person();
		$person->setId(3);
		$person->setCompanyId(11);
		$person->setEmail('lead@example.com');

		$persons = $this->createMock(PersonMapper::class);
		$persons->method('findByEmail')->with('lead@example.com', 1)->willReturn([$person]);

		$companies = $this->createMock(CompanyService::class);
		$companies->expects($this->once())->method('get')->with(11)->willReturn($archived);
		$companies->expects($this->once())->method('create')->willReturn($fresh);

		$slug = $this->createMock(SlugService::class);
		$slug->method('suggestUnique')->willReturn('fresh-co');
		$personService = $this->createMock(PersonService::class);
		$personService->method('create')->willReturn(new Person());
		$deals = $this->createMock(DealMapper::class);
		$deals->method('findOpenByCompany')->willReturn([]);
		$deals->method('insert')->willReturnCallback(static function ($d) {
			$d->setId(1);
			return $d;
		});
		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('insert')->willReturnCallback(static function ($a) {
			$a->setId(2);
			return $a;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-07-20 12:00:00'));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn ($s) => $s);

		$defaultWs = new \OCA\CustomerCheck\Db\Workspace();
		$defaultWs->setId(1);
		$defaultWs->setSlug('default');
		$defaultWs->setName('Organisation');
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('findDefault')->willReturn($defaultWs);
		$workspaces->method('getSettings')->willReturn(['leadSlaHours' => 24]);

		$svc = new LeadWebhookService(
			$settings,
			$rate,
			$companies,
			$workspaces,
			$slug,
			$personService,
			$persons,
			$deals,
			$activities,
			$this->createMock(TimelineService::class),
			$this->createMock(NotificationService::class),
			$time,
			$l10n,
		);

		$result = $svc->handle('tok', '1.2.3.4', [
			'companyName' => 'Fresh Co',
			'email' => 'lead@example.com',
		]);
		$this->assertSame(99, $result['companyId']);
		$this->assertSame('fresh-co', $result['slug']);
	}

	// ── SU-FM-02: Structured intake fields ──────────────────────────────

	public function testSuFm02ValidV2PayloadStoredInTimeline(): void
	{
		$capturedTimeline = null;
		$svc = $this->serviceWithTimelineCapture($capturedTimeline);

		$svc->handle('tok', '1.2.3.4', [
			'companyName' => 'Acme GmbH',
			'email' => 'lead@example.com',
			'sourceDetail' => [
				'utmSource' => 'google',
				'utmMedium' => 'cpc',
				'utmCampaign' => 'spring2026',
			],
			'referrerHost' => 'https://www.example.com/path?query=1',
			'companySizeBand' => '10-49',
			'currentTool' => 'Excel',
			'consent' => [
				'given' => true,
				'at' => '2026-12-11T10:00:00Z',
				'textVersion' => 'v1.2',
			],
		]);

		$this->assertNotNull($capturedTimeline);
		$this->assertSame('google', $capturedTimeline['utmSource']);
		$this->assertSame('cpc', $capturedTimeline['utmMedium']);
		$this->assertSame('spring2026', $capturedTimeline['utmCampaign']);
		$this->assertSame('www.example.com', $capturedTimeline['referrerHost']);
		$this->assertSame('10-49', $capturedTimeline['companySizeBand']);
		$this->assertSame('Excel', $capturedTimeline['currentTool']);
		$this->assertSame('2026-12-11T10:00:00Z', $capturedTimeline['consentAt']);
		$this->assertSame('v1.2', $capturedTimeline['consentTextVersion']);
		$this->assertArrayNotHasKey('consentMissing', $capturedTimeline);

		// Activity details should contain intake line
		$this->assertNotEmpty($this->insertedActivities);
		$details = $this->insertedActivities[0]->getDetails() ?? '';
		$this->assertStringContainsString('[ intake: src=google/cpc/spring2026, via=www.example.com, size=10-49, uses=Excel ]', $details);
	}

	public function testSuFm02InvalidUtmDroppedButRequestSucceeds(): void
	{
		$capturedTimeline = null;
		$svc = $this->serviceWithTimelineCapture($capturedTimeline);

		$result = $svc->handle('tok', '1.2.3.4', [
			'companyName' => 'Acme GmbH',
			'email' => 'lead@example.com',
			'sourceDetail' => [
				'utmSource' => str_repeat('a', 200) . '<script>alert(1)</script>',
				'utmMedium' => 'valid-medium',
			],
		]);

		$this->assertNotNull($result);
		$this->assertArrayNotHasKey('utmSource', $capturedTimeline);
		$this->assertSame('valid-medium', $capturedTimeline['utmMedium']);
	}

	public function testSuFm02V1PayloadRecordsConsentMissing(): void
	{
		$capturedTimeline = null;
		$svc = $this->serviceWithTimelineCapture($capturedTimeline);

		$svc->handle('tok', '1.2.3.4', [
			'companyName' => 'Acme GmbH',
			'email' => 'lead@example.com',
			'message' => 'Hello',
		]);

		$this->assertTrue($capturedTimeline['consentMissing'] ?? false);
	}

	public function testSuFm02ConsentFalseIgnoresFields(): void
	{
		$capturedTimeline = null;
		$svc = $this->serviceWithTimelineCapture($capturedTimeline);

		$svc->handle('tok', '1.2.3.4', [
			'companyName' => 'Acme GmbH',
			'email' => 'lead@example.com',
			'sourceDetail' => ['utmSource' => 'google'],
			'consent' => ['given' => false],
		]);

		$this->assertTrue($capturedTimeline['consentMissing'] ?? false);
		$this->assertArrayNotHasKey('utmSource', $capturedTimeline);
	}

	public function testSuFm02ProducerBudgetBlocksIpRotation(): void
	{
		// Simulate producer budget exhaustion: second bucket check fails
		$settings = $this->createMock(SettingsService::class);
		$settings->method('tokenMatches')->willReturn(true);
		$rate = $this->createMock(RateLimitService::class);
		// First call (per-IP) passes, second call (producer) fails
		$rate->method('allow')
			->willReturnCallback(static function (string $bucket): bool {
				return !str_starts_with($bucket, 'lead-ws:');
			});
		$companies = $this->createMock(CompanyService::class);
		$slug = $this->createMock(SlugService::class);
		$persons = $this->createMock(PersonMapper::class);
		$personService = $this->createMock(PersonService::class);
		$deals = $this->createMock(DealMapper::class);
		$activities = $this->createMock(ActivityMapper::class);
		$timeline = $this->createMock(TimelineService::class);
		$notifications = $this->createMock(NotificationService::class);
		$workspaces = $this->createMock(WorkspaceService::class);
		$defaultWs = new \OCA\CustomerCheck\Db\Workspace();
		$defaultWs->setId(1);
		$workspaces->method('findDefault')->willReturn($defaultWs);
		$time = $this->createMock(ITimeFactory::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn ($s) => $s);

		$svc = new LeadWebhookService(
			$settings, $rate, $companies, $workspaces, $slug, $personService,
			$persons, $deals, $activities, $timeline, $notifications, $time, $l10n
		);

		$this->expectException(ValidationException::class);
		$svc->handle('tok', '1.2.3.4', [
			'companyName' => 'Acme GmbH',
			'email' => 'lead@example.com',
		]);
	}

	private function serviceWithTimelineCapture(&$capturedTimeline): LeadWebhookService
	{
		$this->insertedActivities = [];
		$settings = $this->createMock(SettingsService::class);
		$settings->method('tokenMatches')->willReturn(true);
		$rate = $this->createMock(RateLimitService::class);
		$rate->method('allow')->willReturn(true);
		$companies = $this->createMock(CompanyService::class);
		$created = new Company();
		$created->setId(99);
		$created->setName('Acme GmbH');
		$created->setSlug('acme-gmbh');
		$created->setWorkspaceId(1);
		$created->setArchivedAt(null);
		$companies->method('create')->willReturn($created);
		$companies->method('get')->willReturn($created);
		$slug = $this->createMock(SlugService::class);
		$slug->method('suggestUnique')->willReturn('acme-gmbh');
		$persons = $this->createMock(PersonMapper::class);
		$persons->method('findByEmail')->willReturn([]);
		$persons->method('findPrimary')->willReturn(null);
		$personService = $this->createMock(PersonService::class);
		$personService->method('create')->willReturnCallback(static function (int $companyId, array $input) {
			$p = new Person();
			$p->setId(9);
			return $p;
		});
		$deals = $this->createMock(DealMapper::class);
		$deals->method('findOpenByCompany')->willReturn([]);
		$deals->method('insert')->willReturnCallback(static function ($d) {
			$d->setId(55);
			return $d;
		});
		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('insert')->willReturnCallback(function ($a) {
			$a->setId(77);
			$this->insertedActivities[] = $a;
			return $a;
		});
		$timeline = $this->createMock(TimelineService::class);
		$timeline->method('append')->willReturnCallback(function ($companyId, $type, $actor, $payload) use (&$capturedTimeline) {
			$capturedTimeline = $payload;
			return new \OCA\CustomerCheck\Db\TimelineEvent();
		});
		$notifications = $this->createMock(NotificationService::class);
		$workspaces = $this->createMock(WorkspaceService::class);
		$defaultWs = new \OCA\CustomerCheck\Db\Workspace();
		$defaultWs->setId(1);
		$workspaces->method('findDefault')->willReturn($defaultWs);
		$workspaces->method('getSettings')->willReturn(['leadSlaHours' => 24]);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-11 12:00:00'));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn ($s) => $s);

		return new LeadWebhookService(
			$settings, $rate, $companies, $workspaces, $slug, $personService,
			$persons, $deals, $activities, $timeline, $notifications, $time, $l10n
		);
	}
}
