<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Controller;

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

/**
 * RO-FM-05 — agent revenue-summary tool (aggregates-only, NN-02).
 */
final class PersonaRevenueSummaryTest extends TestCase
{
	private function controller(AccessControlService $access, ?MoneyService $money): PersonaApiController
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s, array $a = []) => $s);
		$workspaces = $this->createMock(WorkspaceAccessService::class);
		$workspaces->method('assertCapability');

		return new PersonaApiController(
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
			$this->createMock(RateLimitService::class),
			$l10n,
			$money,
		);
	}

	private function moneyStub(): MoneyService
	{
		$money = $this->createMock(MoneyService::class);
		$money->method('revenueSummary')->willReturn([
			'totals' => [
				'arrCents' => 120000, 'started12mCents' => 240000,
				'started12mRecurringCents' => 200000, 'started12mOnetimeCents' => 40000,
				'renewals30dCents' => 10000, 'renewals90dCents' => 30000,
				'renewals365dCents' => 90000, 'expiredNotRenewed90dCents' => 5000,
				'expiredNotRenewed90dCount' => 1, 'activeCustomers' => 4,
				'demoCount' => 2, 'futureStartsCount' => 1,
			],
			'products' => [[
				'productCode' => 'cp-std', 'productLabel' => 'Standard package',
				'arrCents' => 120000, 'sharePercent' => 100.0, 'activeAgreements' => 4,
				'customers' => 4, 'arpuCents' => 30000, 'started12mCents' => 240000,
				'started12mOnetimeCents' => 40000, 'renewals90dCents' => 30000,
				'expiredNotRenewed90dCents' => 5000, 'expiredNotRenewed90dCount' => 1,
				// Poison keys: even if a future summary adds them, the tool
				// whitelist must never forward names into the agent payload.
				'companyName' => 'Acme Secret GmbH',
				'companyEmail' => 'boss@acme.example',
			]],
			'expiring90' => [['companyName' => 'Acme Secret GmbH', 'amountCents' => 1]],
			'expiredNotRenewed' => [['companyName' => 'Acme Secret GmbH']],
			'meta' => ['truncated' => false, 'annualisationAssumedCount' => 0],
		]);

		return $money;
	}

	public function testRevenueSummaryReturnsAggregatesForReader(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willReturn('alice');
		$ctrl = $this->controller($access, $this->moneyStub());

		$resp = $ctrl->revenueSummary(7);
		$this->assertSame(Http::STATUS_OK, $resp->getStatus());
		$data = $resp->getData()['data'] ?? [];
		// AC-5.1: totals match the FM-02 summary for the same fixture.
		$this->assertSame(120000, $data['arrCents']);
		$this->assertSame(30000, $data['renewals90dCents']);
		$this->assertSame('cp-std', $data['products'][0]['productCode']);
		$this->assertSame(100.0, $data['products'][0]['sharePercent']);
		// AC-5.3 / NN-02: no company names, emails, or drilldown rows.
		$json = (string)json_encode($resp->getData());
		$this->assertStringNotContainsString('Acme', $json);
		$this->assertStringNotContainsString('@', $json);
		$this->assertStringNotContainsString('expiring90', $json);
		$this->assertArrayNotHasKey('expiring90', $data);
		$this->assertArrayNotHasKey('expiredNotRenewed', $data);
	}

	public function testRevenueSummaryAnonymousIs401(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willThrowException(new NotAuthenticatedException());
		$ctrl = $this->controller($access, $this->moneyStub());

		// AC-5.2
		$resp = $ctrl->revenueSummary(7);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $resp->getStatus());
		$this->assertSame('NOT_AUTHENTICATED', $resp->getData()['error'] ?? null);
	}
}
