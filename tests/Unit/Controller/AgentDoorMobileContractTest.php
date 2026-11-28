<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Controller;

use OCA\CustomerCheck\Agent\AgentContext;
use OCA\CustomerCheck\AppInfo\Application;
use OCA\CustomerCheck\Controller\MobileController;
use OCA\CustomerCheck\Controller\MobileMailController;
use OCA\CustomerCheck\Exception\AppAccessDeniedException;
use OCA\CustomerCheck\Service\AccessControlService;
use OCA\CustomerCheck\Service\ActivityService;
use OCA\CustomerCheck\Service\AgreementService;
use OCA\CustomerCheck\Service\CompanyDocumentsService;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\DealChecklistService;
use OCA\CustomerCheck\Service\DealService;
use OCA\CustomerCheck\Service\FilesAccessService;
use OCA\CustomerCheck\Service\MailboxSyncService;
use OCA\CustomerCheck\Service\MailSendService;
use OCA\CustomerCheck\Service\MobileApiService;
use OCA\CustomerCheck\Service\MobileGateService;
use OCA\CustomerCheck\Service\MobileIdempotencyService;
use OCA\CustomerCheck\Service\MobilePushService;
use OCA\CustomerCheck\Service\PersonService;
use OCA\CustomerCheck\Service\PersonalMailOAuthService;
use OCA\CustomerCheck\Service\PersonalMailService;
use OCA\CustomerCheck\Service\RateLimitService;
use OCA\CustomerCheck\Service\WorkspaceAccessService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * armed_principal_door_rerun — the middleware-armed agent principal has no
 * NC session, so the access door must be evaluated against the resolved
 * uid, never re-derived via IUserSession (over-block: every mobile#* tool
 * 401'd) and never skipped (under-enforcement: mobile_mail#* ignored the
 * door entirely for armed callers).
 */
class AgentDoorMobileContractTest extends TestCase
{
	private IRequest&MockObject $request;
	private IUserSession&MockObject $userSession;
	private AccessControlService&MockObject $accessControl;
	private WorkspaceAccessService&MockObject $workspaceAccess;
	private MobileGateService&MockObject $gate;

	protected function setUp(): void
	{
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getHeader')->willReturn('');
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $k, $d = null) => $d,
		);
		$this->request->method('passesCSRFCheck')->willReturn(true);
		$this->request->method('getUploadedFile')->willReturn(null);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->accessControl = $this->createMock(AccessControlService::class);
		$this->workspaceAccess = $this->createMock(WorkspaceAccessService::class);
		$this->gate = $this->createMock(MobileGateService::class);
	}

	private function armedContext(string $uid = 'agent_alice'): AgentContext
	{
		$ctx = new AgentContext();
		$ctx->arm($uid, 7, ['customercheck:workspaces:read']);

		return $ctx;
	}

	private function mobile(AgentContext $ctx): MobileController
	{
		return new MobileController(
			Application::APP_ID,
			$this->request,
			$this->userSession,
			$this->accessControl,
			$this->workspaceAccess,
			$this->gate,
			$this->createMock(MobileApiService::class),
			$this->createMock(CompanyService::class),
			$this->createMock(PersonService::class),
			$this->createMock(ActivityService::class),
			$this->createMock(DealService::class),
			$this->createMock(AgreementService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(MobilePushService::class),
			$this->createMock(CompanyDocumentsService::class),
			$this->createMock(WorkspaceService::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IAppManager::class),
			$this->createMock(IL10N::class),
			$ctx,
			$this->createMock(DealChecklistService::class),
		);
	}

	private function mobileMail(AgentContext $ctx): MobileMailController
	{
		$personalMail = $this->createMock(PersonalMailService::class);
		$personalMail->method('listInbox')->willReturn(['items' => []]);
		$rateLimit = $this->createMock(RateLimitService::class);
		$rateLimit->method('allow')->willReturn(true);

		return new MobileMailController(
			Application::APP_ID,
			$this->request,
			$this->userSession,
			$this->accessControl,
			$this->workspaceAccess,
			$this->gate,
			$personalMail,
			$this->createMock(PersonalMailOAuthService::class),
			$this->createMock(MailSendService::class),
			$this->createMock(MailboxSyncService::class),
			$this->createMock(WorkspaceService::class),
			$this->createMock(FilesAccessService::class),
			$rateLimit,
			$this->createMock(IL10N::class),
			$this->createMock(IUserManager::class),
			$ctx,
		);
	}

	public function testArmedAgentDoorOpenProceeds(): void
	{
		$this->accessControl->expects(self::once())
			->method('canUseApp')->with('agent_alice')->willReturn(true);
		$this->accessControl->expects(self::never())->method('requireCanUseApp');
		$this->userSession->expects(self::never())->method('getUser');
		$this->gate->expects(self::once())->method('assertGatePassed')->with('agent_alice');
		$this->workspaceAccess->expects(self::once())
			->method('listForMobile')->with('agent_alice')->willReturn([['id' => 1]]);

		$resp = $this->mobile($this->armedContext())->workspaces();
		self::assertSame(200, $resp->getStatus());
	}

	public function testArmedAgentDoorClosedForbidden(): void
	{
		$this->accessControl->expects(self::once())
			->method('canUseApp')->with('agent_alice')->willReturn(false);
		$this->userSession->expects(self::never())->method('getUser');
		$this->gate->expects(self::never())->method('assertGatePassed');
		$this->workspaceAccess->expects(self::never())->method('listForMobile');

		$resp = $this->mobile($this->armedContext())->workspaces();
		self::assertSame(403, $resp->getStatus());
		self::assertSame('ACCESS_DENIED', json_decode($resp->render(), true)['error'] ?? null);
	}

	public function testArmedMailDoorClosedForbidden(): void
	{
		$this->accessControl->expects(self::once())
			->method('canUseApp')->with('agent_alice')->willReturn(false);
		$this->userSession->expects(self::never())->method('getUser');
		$this->gate->expects(self::never())->method('assertGatePassed');

		$resp = $this->mobileMail($this->armedContext())->inbox(7);
		self::assertSame(403, $resp->getStatus());
		self::assertSame('ACCESS_DENIED', json_decode($resp->render(), true)['error'] ?? null);
	}

	public function testArmedMailDoorOpenProceeds(): void
	{
		$this->accessControl->expects(self::once())
			->method('canUseApp')->with('agent_alice')->willReturn(true);
		$this->gate->expects(self::once())->method('assertGatePassed')->with('agent_alice');
		$this->workspaceAccess->method('assertCapability');

		$resp = $this->mobileMail($this->armedContext())->inbox(7);
		self::assertSame(200, $resp->getStatus());
	}

	public function testSessionPathStillUsesSessionDoor(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);
		$this->accessControl->expects(self::once())
			->method('requireCanUseApp')->willReturn('alice');
		$this->accessControl->expects(self::never())->method('canUseApp');
		$this->gate->expects(self::once())->method('assertGatePassed')->with('alice');
		$this->workspaceAccess->method('listForMobile')->willReturn([]);

		$resp = $this->mobile(new AgentContext())->workspaces();
		self::assertSame(200, $resp->getStatus());
	}

	public function testSessionPathDoorClosedStillForbidden(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);
		$this->accessControl->method('requireCanUseApp')
			->willThrowException(new AppAccessDeniedException());
		$this->gate->expects(self::never())->method('assertGatePassed');

		$resp = $this->mobile(new AgentContext())->workspaces();
		self::assertSame(403, $resp->getStatus());
	}
}
