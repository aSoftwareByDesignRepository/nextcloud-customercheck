<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Controller;

use OCA\CustomerCheck\Controller\PersonaApiController;
use OCA\CustomerCheck\Service\AccessControlService;
use OCA\CustomerCheck\Service\BriefService;
use OCA\CustomerCheck\Service\ChaseService;
use OCA\CustomerCheck\Service\CoachingService;
use OCA\CustomerCheck\Service\CoverageService;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\DirectoryOptionsService;
use OCA\CustomerCheck\Service\EscalationService;
use OCA\CustomerCheck\Service\FacadeProbeService;
use OCA\CustomerCheck\Service\MailboxService;
use OCA\CustomerCheck\Service\MailboxSyncService;
use OCA\CustomerCheck\Service\MailDraftService;
use OCA\CustomerCheck\Service\MailSendService;
use OCA\CustomerCheck\Service\OneOnOneService;
use OCA\CustomerCheck\Service\PersonalMailOAuthService;
use OCA\CustomerCheck\Service\PersonalMailService;
use OCA\CustomerCheck\Service\PromiseService;
use OCA\CustomerCheck\Service\PromisesRollCallService;
use OCA\CustomerCheck\Service\PulseService;
use OCA\CustomerCheck\Service\AccountPlanService;
use OCA\CustomerCheck\Service\RateLimitService;
use OCA\CustomerCheck\Service\SettingsService;
use OCA\CustomerCheck\Service\ReviewService;
use OCA\CustomerCheck\Service\WorkspaceAccessService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/** AC-5.3 stub: an IC-v3-shaped facade (version gate must reject it). */
final class StubIcV3Facade
{
	public const FACADE_VERSION = 3;
	public function summarizePaidByPeriod(\DateTimeInterface $from, \DateTimeInterface $to): array { return []; }
	public function summarizeOverdueAging(\DateTimeInterface $today): array { return []; }
}

/**
 * SU-FM-08 agent tools (AC-8.1/8.2/8.3) + SU-FM-05 AC-5.3 probe gate.
 * Runs against the live Docker stack (real \OC server + real IC v4 facade).
 */
final class PersonaCashUsageApiTest extends TestCase
{
	private function controller(): PersonaApiController
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willReturn('admin');

		return new PersonaApiController(
			'customercheck',
			$this->createMock(IRequest::class),
			$access,
			$this->createMock(WorkspaceAccessService::class),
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
			$this->dnsL10n(),
		);
	}

	private function dnsL10n(): IL10N
	{
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn ($s, $p = []) => is_string($s) ? $s : 'x');
		return $l;
	}

	/** AC-5.3: v3-shaped/absent facades fail the v4 probe gate. */
	public function testCashV4ProbeRejectsV3StubAndMissingClass(): void
	{
		$appManager = $this->createMock(\OCP\App\IAppManager::class);
		$probe = new FacadeProbeService($appManager, $this->createMock(\Psr\Log\LoggerInterface::class));
		self::assertFalse($probe->invoicecheckCashV4(StubIcV3Facade::class));
		self::assertFalse($probe->invoicecheckCashV4('OCA\\InvoiceCheck\\Facade\\DoesNotExist'));
	}

	/** AC-8.1: tool payload equals the IC facade direct call (single source). */
	public function testCashSummaryEqualsFacadeDirectCall(): void
	{
		$response = $this->controller()->cashSummary(1);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		// Unwrap ApiControllerTrait envelope if present.
		$payload = is_array($data['data'] ?? null) ? $data['data'] : $data;
		if (!($payload['available'] ?? false)) {
			self::markTestSkipped('InvoiceCheck v4 not available in this stack');
		}
		$facadeClass = \OCA\CustomerCheck\Integration\SiblingFacadeContracts::INVOICE_CHECK_FACADE;
		$facade = \OC::$server->get($facadeClass);
		$to = new \DateTimeImmutable('today');
		$direct = $facade->summarizePaidByPeriod($to->modify('-12 months'), $to);
		self::assertSame((int)($direct['paidCents'] ?? 0), (int)$payload['paid12mCents']);
		self::assertSame((int)($direct['partiallyPaidCents'] ?? 0), (int)$payload['partiallyPaidCents']);
	}

	/** AC-8.3: payload scan — aggregates only, no '@', no name-shaped keys. */
	public function testCashAndUsagePayloadsContainNoIdentifiers(): void
	{
		foreach (['cashSummary', 'usageSignals'] as $method) {
			$response = $this->controller()->{$method}(1);
			self::assertSame(Http::STATUS_OK, $response->getStatus(), $method);
			$encoded = json_encode($response->getData()) ?: '';
			self::assertStringNotContainsString('@', $encoded, $method . ' must not leak addresses');
			self::assertStringNotContainsString('companyName', $encoded, $method);
		}
		$usage = $this->controller()->usageSignals(1)->getData();
		$payload = is_array($usage['data'] ?? null) ? $usage['data'] : $usage;
		foreach ((array)($payload['signals'] ?? []) as $signal) {
			self::assertSame(['productCode', 'activeActors30d', 'entitiesCreated30d', 'seatsLicensed', 'seatsAssigned'], array_keys($signal));
		}
	}
}
