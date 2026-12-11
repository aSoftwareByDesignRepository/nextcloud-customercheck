<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Controller;

use OCA\CustomerCheck\Controller\PersonaApiController;
use OCA\CustomerCheck\Db\Deal;
use OCA\CustomerCheck\Exception\NotFoundException;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Service\AccessControlService;
use OCA\CustomerCheck\Service\AccountPlanService;
use OCA\CustomerCheck\Service\BriefService;
use OCA\CustomerCheck\Service\ChaseService;
use OCA\CustomerCheck\Service\CoachingService;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\CoverageService;
use OCA\CustomerCheck\Service\DealService;
use OCA\CustomerCheck\Service\DirectoryOptionsService;
use OCA\CustomerCheck\Service\EscalationService;
use OCA\CustomerCheck\Service\MailDraftService;
use OCA\CustomerCheck\Service\MailSendService;
use OCA\CustomerCheck\Service\MailboxService;
use OCA\CustomerCheck\Service\MailboxSyncService;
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
use OCA\CustomerCheck\Constants;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/**
 * FM-02 park endpoint: uniform-404 (AC-2.3) + spec-literal 422 (AC-2.2).
 * Note: requestBody() reads php://input, empty under CLI — the success
 * path is covered at service level (OperatorParkTest); here we pin the
 * error shapes the controller owns.
 */
final class PersonaParkDealTest extends TestCase
{
	private function controller(DealService $deals): PersonaApiController
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s, array $a = []) => $s);
		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willReturn('alice');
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
			null,
			$deals,
		);
	}

	public function testForeignDealReturnsUniform404(): void
	{
		// AC-2.3: payload identical to a nonexistent id (canonical shape).
		$deals = $this->createMock(DealService::class);
		$deals->method('parkFollowUp')->willThrowException(new NotFoundException('This deal no longer exists.'));

		$resp = $this->controller($deals)->parkDeal(7, 999);
		$this->assertSame(Http::STATUS_NOT_FOUND, $resp->getStatus());
		$this->assertSame(Constants::ERR_NOT_FOUND, $resp->getData()['error'] ?? null);
		$this->assertSame('Not found.', $resp->getData()['message'] ?? null);
	}

	public function testInvalidSkipReturns422WithField(): void
	{
		// AC-2.2: 422 ERR_VALIDATION, field skipUntil.
		$deals = $this->createMock(DealService::class);
		$deals->method('parkFollowUp')->willThrowException(
			ValidationException::field(Constants::ERR_VALIDATION, 'skipUntil', 'Skip date cannot be more than 7 days ahead.'),
		);

		$resp = $this->controller($deals)->parkDeal(7, 11);
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $resp->getStatus());
		$data = $resp->getData();
		$this->assertSame(Constants::ERR_VALIDATION, $data['error'] ?? null);
		$this->assertArrayHasKey('skipUntil', (array)($data['fields'] ?? []));
	}

	public function testParkSuccessReturnsSerializedDeal(): void
	{
		$deal = new Deal();
		$deal->setId(11);
		$deals = $this->createMock(DealService::class);
		$deals->method('parkFollowUp')->willReturn($deal);
		$deals->method('toArray')->willReturn(['id' => 11, 'nextActionSkipUntil' => '2026-07-24']);

		$resp = $this->controller($deals)->parkDeal(7, 11);
		$this->assertSame(Http::STATUS_OK, $resp->getStatus());
		$this->assertSame(11, $resp->getData()['data']['id'] ?? null);
	}
}
