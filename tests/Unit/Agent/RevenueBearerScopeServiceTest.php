<?php
/**
 * BQ-SU-6 (revenue-growth, 2026-12-11) — service-level Bearer proof.
 *
 * The full HTTP-Bearer leg (Authorization header through AgentAuthMiddleware
 * on the live stack) remains an env_gap owed at the release gate
 * (DEV-SU-8). This test discharges the service-level half with the REAL
 * shipped manifest: a token minted for `customercheck:revenue:read`
 * resolves via AgentTokenService, satisfies every revenue-read tool's
 * required scope through the exact predicates the middleware uses
 * (AgentScopeChecker::satisfied + AgentContext::hasScope), and admits the
 * persona revenue-summary read path for the token owner — while a
 * wrong-scope token resolves fine but is denied those tools.
 */

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Agent;

use OCA\CustomerCheck\Agent\AgentAuditMapper;
use OCA\CustomerCheck\Agent\AgentContext;
use OCA\CustomerCheck\Agent\AgentException;
use OCA\CustomerCheck\Agent\AgentManifest;
use OCA\CustomerCheck\Agent\AgentScopeChecker;
use OCA\CustomerCheck\Agent\AgentToken;
use OCA\CustomerCheck\Agent\AgentTokenMapper;
use OCA\CustomerCheck\Agent\AgentTokenService;
use OCA\CustomerCheck\Controller\PersonaApiController;
use OCA\CustomerCheck\Exception\NotAuthenticatedException;
use OCA\CustomerCheck\Service\AccessControlService;
use OCA\CustomerCheck\Service\AccountPlanService;
use OCA\CustomerCheck\Service\BriefService;
use OCA\CustomerCheck\Service\ChaseService;
use OCA\CustomerCheck\Service\CoachingService;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\CoverageService;
use OCA\CustomerCheck\Service\DirectoryOptionsService;
use OCA\CustomerCheck\Service\EscalationService;
use OCA\CustomerCheck\Service\MailDraftService;
use OCA\CustomerCheck\Service\MailSendService;
use OCA\CustomerCheck\Service\MailboxService;
use OCA\CustomerCheck\Service\MailboxSyncService;
use OCA\CustomerCheck\Service\MoneyService;
use OCA\CustomerCheck\Service\OneOnOneService;
use OCA\CustomerCheck\Service\PersonalMailOAuthService;
use OCA\CustomerCheck\Service\PersonalMailService;
use OCA\CustomerCheck\Service\PromiseService;
use OCA\CustomerCheck\Service\PromisesRollCallService;
use OCA\CustomerCheck\Service\PulseService;
use OCA\CustomerCheck\Service\RateLimitService;
use OCA\CustomerCheck\Service\ReviewService;
use OCA\CustomerCheck\Service\SettingsService;
use OCA\CustomerCheck\Service\WorkspaceAccessService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

final class RevenueBearerScopeServiceTest extends TestCase
{
	private const NOW = 1_800_000_000;
	private const UID = 'cucb2-probe';
	private const REVENUE_SCOPE = 'customercheck:revenue:read';

	/** @var array<string, AgentToken> in-memory hash → entity store */
	private array $store = [];
	private AgentTokenService $service;
	private AgentManifest $manifest;

	protected function setUp(): void
	{
		$this->store = [];
		$manifestPath = __DIR__ . '/../../../appinfo/agent-manifest.json';
		$this->assertFileExists($manifestPath);
		$this->manifest = new AgentManifest('customercheck', $manifestPath);

		$tokens = $this->createMock(AgentTokenMapper::class);
		$tokens->method('countActiveByUser')->willReturn(0);
		$tokens->method('insert')->willReturnCallback(function (AgentToken $t): AgentToken {
			$t->setId(count($this->store) + 1);
			$this->store[$t->getTokenHash()] = $t;
			return $t;
		});
		$tokens->method('findByHash')->willReturnCallback(
			fn (string $hash): ?AgentToken => $this->store[$hash] ?? null
		);
		$this->service = new AgentTokenService($tokens, $this->createMock(AgentAuditMapper::class), $this->manifest);
	}

	/** The middleware's own admission predicate for a resolved token. */
	private function admits(AgentToken $token, string $requiredScope): bool
	{
		$context = new AgentContext();
		$context->arm($token->getUserId(), (int)$token->getId(), $token->scopeList());
		return AgentScopeChecker::satisfied($token->scopeList(), $requiredScope)
			&& $context->hasScope($requiredScope);
	}

	public function testMintedRevenueTokenResolvesAndAdmitsRevenueReadTools(): void
	{
		[$raw, $minted] = $this->service->mint(self::UID, 'bq-su-6 probe', [self::REVENUE_SCOPE], self::NOW);
		$this->assertMatchesRegularExpression('/^ckst_customercheck_[A-Za-z0-9_-]{32}$/', $raw);
		$this->assertSame([self::REVENUE_SCOPE], $minted->scopeList());

		$resolved = $this->service->resolve($raw, self::NOW);
		$this->assertSame(self::UID, $resolved->getUserId());
		$this->assertSame([self::REVENUE_SCOPE], $resolved->scopeList());

		$revenuePaths = [
			'/api/v1/workspaces/7/revenue-summary',
			'/api/v1/workspaces/7/cash-summary',
			'/api/v1/workspaces/7/usage-signals',
			'/api/v1/workspaces/7/pulse',
			'/api/v1/workspaces/7/pulse/outcomes',
			'/api/v1/workspaces/7/chase',
		];
		foreach ($revenuePaths as $path) {
			$tool = $this->manifest->toolFor('GET', $path);
			$this->assertNotNull($tool, "no declared tool for {$path}");
			$this->assertSame(self::REVENUE_SCOPE, (string)$tool['scope'], "tool scope drift for {$path}");
			$this->assertTrue($this->admits($resolved, (string)$tool['scope']), "revenue token must admit {$path}");
		}
	}

	public function testWrongScopeTokenResolvesButIsDeniedRevenueRead(): void
	{
		[$raw] = $this->service->mint(self::UID, 'bq-su-6 wrong-scope', ['customercheck:companies:read'], self::NOW);
		$resolved = $this->service->resolve($raw, self::NOW);

		// Token itself is valid and admits its own scope…
		$this->assertTrue($this->admits($resolved, 'customercheck:companies:read'));
		// …but the revenue-read scope is denied (middleware would 403).
		$this->assertFalse($this->admits($resolved, self::REVENUE_SCOPE));
		$this->assertFalse(AgentScopeChecker::satisfied($resolved->scopeList(), self::REVENUE_SCOPE));
	}

	public function testUnknownRawTokenCollapsesTo401(): void
	{
		try {
			$this->service->resolve('ckst_customercheck_' . str_repeat('ab', 16), self::NOW);
			$this->fail('unknown token must not resolve');
		} catch (AgentException $e) {
			$this->assertSame(401, $e->getHttpStatus());
			$this->assertSame('agent_token_invalid', $e->getErrorCode());
		}
	}

	public function testPersonaRevenueReadPathAdmitsTokenOwner(): void
	{
		[$raw] = $this->service->mint(self::UID, 'bq-su-6 persona', [self::REVENUE_SCOPE], self::NOW);
		$resolved = $this->service->resolve($raw, self::NOW);
		$tool = $this->manifest->toolFor('GET', '/api/v1/workspaces/7/revenue-summary');
		$this->assertNotNull($tool);
		$this->assertTrue($this->admits($resolved, (string)$tool['scope']));

		$controller = $this->personaController($resolved->getUserId());
		$resp = $controller->revenueSummary(7);
		$this->assertSame(Http::STATUS_OK, $resp->getStatus());
		$data = $resp->getData()['data'] ?? [];
		$this->assertSame(120000, $data['arrCents']);
		$this->assertIsBool($data['meta']['truncated']);
		$this->assertStringNotContainsString('@', (string)json_encode($resp->getData()));
	}

	public function testPersonaRevenueReadPathAnonymousStill401(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willThrowException(new NotAuthenticatedException());
		$controller = $this->personaController('cucb2-probe', $access);
		$resp = $controller->revenueSummary(7);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $resp->getStatus());
		$this->assertSame('NOT_AUTHENTICATED', $resp->getData()['error'] ?? null);
	}

	private function personaController(string $uid, ?AccessControlService $access = null): PersonaApiController
	{
		$freshAccess = $access === null;
		$access ??= $this->createMock(AccessControlService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s, array $a = []) => $s);
		$workspaces = $this->createMock(WorkspaceAccessService::class);
		$workspaces->method('assertCapability');
		$money = $this->createMock(MoneyService::class);
		$money->method('revenueSummary')->willReturn([
			'totals' => ['arrCents' => 120000, 'activeCustomers' => 4],
			'products' => [[
				'productCode' => 'cp-std', 'productLabel' => 'Standard package',
				'arrCents' => 120000, 'sharePercent' => 100.0, 'activeAgreements' => 4,
				'customers' => 4, 'arpuCents' => 30000, 'started12mCents' => 240000,
				'started12mOnetimeCents' => 40000, 'renewals90dCents' => 30000,
				'expiredNotRenewed90dCents' => 5000, 'expiredNotRenewed90dCount' => 1,
			]],
			'meta' => ['truncated' => false, 'annualisationAssumedCount' => 0],
		]);

		$controller = new PersonaApiController(
			'customercheck',
			$this->createMock(IRequest::class),
			$access,
			$workspaces,
			$this->createMock(WorkspaceService::class),
			$this->createMock(PulseService::class),
			$this->createMock(BriefService::class),
			$this->createMock(ChaseService::class),
			$this->createMock(CoverageService::class),
			$this->createMock(CoachingService::class),
			$this->createMock(PromiseService::class),
			$this->createMock(MailboxService::class),
			$this->createMock(MailboxSyncService::class),
			$this->createMock(MailSendService::class),
			$this->createMock(MailDraftService::class),
			$this->createMock(AccountPlanService::class),
			$this->createMock(EscalationService::class),
			$this->createMock(PromisesRollCallService::class),
			$this->createMock(CompanyService::class),
			$this->createMock(OneOnOneService::class),
			$this->createMock(DirectoryOptionsService::class),
			$this->createMock(SettingsService::class),
			$this->createMock(ReviewService::class),
			$this->createMock(PersonalMailService::class),
			$this->createMock(PersonalMailOAuthService::class),
			$email007 = $this->createMock(RateLimitService::class),
			$l10n,
			$money,
		);
		// currentUserId must yield the token owner for the admitted case
		// (preconfigured throwing mocks for the anonymous case stay untouched).
		if ($freshAccess) {
			$access->method('currentUserId')->willReturn($uid);
		}
		return $controller;
	}
}
