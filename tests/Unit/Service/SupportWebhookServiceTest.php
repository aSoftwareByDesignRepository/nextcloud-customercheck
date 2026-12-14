<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\Person;
use OCA\CustomerCheck\Db\PersonMapper;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\PersonService;
use OCA\CustomerCheck\Service\RateLimitService;
use OCA\CustomerCheck\Service\SettingsService;
use OCA\CustomerCheck\Service\SlugService;
use OCA\CustomerCheck\Service\SupportWebhookService;
use OCA\CustomerCheck\Service\TimelineService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * SU-FM-03: support webhook (token, TC-create fallback, requestId dedupe).
 */
final class SupportWebhookServiceTest extends TestCase
{
	/** @var list<Activity> */
	private array $inserted = [];
	private ?array $timelinePayload = null;
	private ?object $fakeFacade = null;

	private function service(?\Closure $rateAllow = null, string $actor = '', ?\Throwable $companyUpdateFailure = null): SupportWebhookService
	{
		$this->inserted = [];
		$this->timelinePayload = null;

		$settings = $this->createMock(SettingsService::class);
		$settings->method('tokenMatches')->willReturnCallback(
			static fn (string $key, string $cand): bool => $key === Constants::CONFIG_SUPPORT_TOKEN && $cand === 'good-token'
		);
		$settings->method('supportTicketActor')->willReturn($actor);

		$rate = $this->createMock(RateLimitService::class);
		$rate->method('allow')->willReturnCallback(
			$rateAllow ?? static fn (string $bucket): bool => true
		);

		$company = new Company();
		$company->setId(31);
		$company->setName('Acme GmbH');
		$company->setSlug('acme-gmbh');
		$company->setWorkspaceId(1);
		$company->setArchivedAt(null);

		$companies = $this->createMock(CompanyService::class);
		$companies->method('create')->willReturn($company);
		$companies->method('get')->willReturn($company);
		$companies->method('update')->willReturnCallback(static function (int $id, array $patch) use ($company, $companyUpdateFailure) {
			if ($companyUpdateFailure !== null) {
				throw $companyUpdateFailure;
			}
			if (array_key_exists('tcCustomerId', $patch)) {
				$company->setTcCustomerId($patch['tcCustomerId'] === null ? null : (int)$patch['tcCustomerId']);
			}
			return $company;
		});

		$slug = $this->createMock(SlugService::class);
		$slug->method('suggestUnique')->willReturn('acme-gmbh');

		$personService = $this->createMock(PersonService::class);
		$personService->method('create')->willReturnCallback(static function () {
			$p = new Person();
			$p->setId(9);
			return $p;
		});

		$persons = $this->createMock(PersonMapper::class);
		$persons->method('findByEmail')->willReturn([]);

		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('insert')->willReturnCallback(function (Activity $a) {
			$a->setId(500 + count($this->inserted));
			$this->inserted[] = $a;
			return $a;
		});
		$activities->method('search')->willReturnCallback(function () {
			return $this->inserted;
		});

		$timeline = $this->createMock(TimelineService::class);
		$timeline->method('append')->willReturnCallback(function ($companyId, $type, $actor, $payload) {
			$this->timelinePayload = $payload;
			return new \OCA\CustomerCheck\Db\TimelineEvent();
		});

		$ws = new \OCA\CustomerCheck\Db\Workspace();
		$ws->setId(1);
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('findDefault')->willReturn($ws);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-11 12:00:00'));

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn ($s) => is_string($s) ? $s : 'x');

		$fakeFacade = $this->fakeFacade;
		return new class(
			$settings, $rate, $companies, $workspaces, $slug, $personService,
			$persons, $activities, $timeline, $time, $l10n, $fakeFacade
		) extends SupportWebhookService {
			public function __construct(
				SettingsService $s, RateLimitService $r, CompanyService $c, WorkspaceService $w,
				SlugService $sl, PersonService $ps, PersonMapper $pm, ActivityMapper $am,
				TimelineService $t, ITimeFactory $tf, IL10N $l, private readonly ?object $fake,
			) {
				parent::__construct($s, $r, $c, $w, $sl, $ps, $pm, $am, $t, $tf, $l);
			}

			protected function resolveTicketFacade(): ?object
			{
				return $this->fake;
			}
		};
	}

	private function payload(array $overrides = []): array
	{
		return array_merge([
			'contactName' => 'Jane Doe',
			'email' => 'jane@acme.example',
			'companyName' => 'Acme GmbH',
			'apps' => ['arbeitszeitcheck'],
			'problem' => 'Export fails since update',
			'requestId' => 'sup-123',
		], $overrides);
	}

	public function testInvalidTokenRejected(): void
	{
		$svc = $this->service();
		try {
			$svc->handle('bad-token', '1.2.3.4', $this->payload());
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(Constants::ERR_HOOK_TOKEN_INVALID, $e->getErrorCode());
		}
		self::assertSame([], $this->inserted);
	}

	public function testTcUnavailableFallsBackToActivity(): void
	{
		$svc = $this->service(actor: '');
		$result = $svc->handle('good-token', '1.2.3.4', $this->payload());

		self::assertTrue($result['ticketCreateUnavailable']);
		self::assertNull($result['ticketId']);
		self::assertFalse($result['duplicate']);
		self::assertCount(1, $this->inserted);
		self::assertTrue($this->timelinePayload['ticketCreateUnavailable'] ?? false);
		self::assertStringContainsString('supportRequestId:sup-123', $this->inserted[0]->getDetails() ?? '');
	}

	public function testTcAvailableCreatesTicketAndActivity(): void
	{
		$this->fakeFacade = new class {
			public function createTicket($req): object
			{
				$r = new \stdClass();
				$r->ok = true;
				$r->code = null;
				$r->data = ['ticketId' => 42, 'tcCustomerId' => 77];
				return $r;
			}
		};
		$svc = $this->service(actor: 'support-bot');
		$result = $svc->handle('good-token', '1.2.3.4', $this->payload());

		self::assertSame(42, $result['ticketId']);
		self::assertFalse($result['ticketCreateUnavailable']);
		self::assertSame(42, $this->timelinePayload['ticketId']);
		self::assertArrayNotHasKey('ticketCreateUnavailable', $this->timelinePayload);
		self::assertStringContainsString('TicketCheck ticket #42', $this->inserted[0]->getDetails() ?? '');
	}

	public function testTcCustomerLinkFailureIsDurablyReported(): void
	{
		$this->fakeFacade = new class {
			public function createTicket($req): object
			{
				$r = new \stdClass();
				$r->ok = true;
				$r->code = null;
				$r->data = ['ticketId' => 42, 'tcCustomerId' => 77];
				return $r;
			}
		};
		$svc = $this->service(actor: 'support-bot', companyUpdateFailure: new \RuntimeException('database write lost'));
		$result = $svc->handle('good-token', '1.2.3.4', $this->payload());

		self::assertSame(42, $result['ticketId']);
		self::assertFalse($result['ticketCreateUnavailable']);
		self::assertTrue($result['ticketCustomerLinkPending']);
		self::assertSame(77, $result['tcCustomerId']);
		self::assertTrue($this->timelinePayload['ticketCustomerLinkPending'] ?? false);
		self::assertSame(77, $this->timelinePayload['tcCustomerId'] ?? null);
		self::assertStringContainsString('TicketCheck customer link #77 pending', $this->inserted[0]->getDetails() ?? '');
		self::assertCount(1, $this->inserted);
	}

	public function testReplayedRequestIdIsDuplicate(): void
	{
		$svc = $this->service(actor: '');
		$first = $svc->handle('good-token', '1.2.3.4', $this->payload());
		$second = $svc->handle('good-token', '1.2.3.4', $this->payload());

		self::assertFalse($first['duplicate']);
		self::assertTrue($second['duplicate']);
		self::assertSame($first['activityId'], $second['activityId']);
		self::assertCount(1, $this->inserted);
	}

	public function testSuFm02IntakeFieldsStoredOnTimelineAndDetails(): void
	{
		$svc = $this->service(actor: '');
		$svc->handle('good-token', '1.2.3.4', $this->payload([
			'sourceDetail' => ['utmSource' => 'google', 'utmMedium' => 'cpc'],
			'referrerHost' => 'https://www.example.com/landing?x=1',
			'companySizeBand' => '10-49',
			'currentTool' => 'Excel',
			'consent' => ['given' => true, 'at' => '2026-12-11T10:00:00Z', 'textVersion' => '2026-12-v1'],
		]));

		self::assertSame('www.example.com', $this->timelinePayload['referrerHost']);
		self::assertSame('10-49', $this->timelinePayload['companySizeBand']);
		self::assertSame('Excel', $this->timelinePayload['currentTool']);
		self::assertSame('google', $this->timelinePayload['utmSource']);
		self::assertArrayNotHasKey('consentMissing', $this->timelinePayload);
		self::assertStringContainsString('[ intake: src=google/cpc, via=www.example.com, size=10-49, uses=Excel ]', $this->inserted[0]->getDetails() ?? '');
	}

	public function testSuFm02ConsentFalseIgnoresIntakeFields(): void
	{
		$svc = $this->service(actor: '');
		$svc->handle('good-token', '1.2.3.4', $this->payload([
			'companySizeBand' => '10-49',
			'consent' => ['given' => false],
		]));

		self::assertTrue($this->timelinePayload['consentMissing'] ?? false);
		self::assertArrayNotHasKey('companySizeBand', $this->timelinePayload);
		self::assertStringNotContainsString('[ intake:', $this->inserted[0]->getDetails() ?? '');
	}

	public function testProducerBudgetBlocks(): void
	{
		$svc = $this->service(rateAllow: static fn (string $b): bool => !str_starts_with($b, 'support-ws:'));
		$this->expectException(ValidationException::class);
		$svc->handle('good-token', '1.2.3.4', $this->payload());
	}
}
