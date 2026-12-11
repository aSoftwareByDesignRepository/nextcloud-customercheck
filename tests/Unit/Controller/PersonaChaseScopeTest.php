<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Controller;

use OCA\CustomerCheck\Controller\PersonaApiController;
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
 * FM-01 chase scope gate (AC-1.2/NN-05): a non-manager asking scope=all
 * silently receives only their own queue — the payload must say so under
 * the spec-literal `effectiveScope` key (plus `requestedScope=all`).
 * Manager/app-admin tokens get the workspace-wide queue.
 */
final class PersonaChaseScopeTest extends TestCase
{
	private function controller(string $scopeParam, string $role, bool $isAppAdmin, ChaseService $chase): PersonaApiController
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s, array $a = []) => $s);
		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willReturn('alice');
		$workspaces = $this->createMock(WorkspaceAccessService::class);
		$workspaces->method('assertCapability');
		$workspaces->method('resolveForUser')->willReturn(['role' => $role, 'isAppAdmin' => $isAppAdmin]);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, mixed $default = null) => $name === 'scope' ? $scopeParam : $default,
		);

		return new PersonaApiController(
			'customercheck',
			$request,
			$access,
			$workspaces,
			$this->createMock(WorkspaceService::class),
			$this->createMock(PulseService::class),
			$this->createMock(BriefService::class),
			$chase,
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
			null,
		);
	}

	public function testViewerScopeAllDowngradesVisiblyToMine(): void
	{
		// AC-1.2: HTTP 200, own queue only, effectiveScope=mine (no error, no leak).
		$chase = $this->createMock(ChaseService::class);
		$chase->expects($this->once())->method('myChase')->willReturn([['id' => 1]]);
		$chase->expects($this->never())->method('workspaceChase');

		$resp = $this->controller('all', 'member', false, $chase)->chase(7);
		$this->assertSame(Http::STATUS_OK, $resp->getStatus());
		$data = $resp->getData()['data'] ?? [];
		$this->assertSame('mine', $data['effectiveScope'] ?? null);
		$this->assertSame('mine', $data['scope'] ?? null);
		$this->assertSame('all', $data['requestedScope'] ?? null);
		$this->assertSame([['id' => 1]], $data['items'] ?? null);
	}

	public function testManagerScopeAllGetsWorkspaceQueue(): void
	{
		$chase = $this->createMock(ChaseService::class);
		$chase->expects($this->never())->method('myChase');
		$chase->expects($this->once())->method('workspaceChase')->willReturn([['id' => 2]]);

		$resp = $this->controller('all', 'manager', false, $chase)->chase(7);
		$this->assertSame(Http::STATUS_OK, $resp->getStatus());
		$data = $resp->getData()['data'] ?? [];
		$this->assertSame('all', $data['effectiveScope'] ?? null);
		$this->assertSame('all', $data['requestedScope'] ?? null);
	}

	public function testDefaultScopeIsMine(): void
	{
		$chase = $this->createMock(ChaseService::class);
		$chase->method('myChase')->willReturn([]);

		$resp = $this->controller('', 'manager', false, $chase)->chase(7);
		$this->assertSame(Http::STATUS_OK, $resp->getStatus());
		$data = $resp->getData()['data'] ?? [];
		$this->assertSame('mine', $data['effectiveScope'] ?? null);
		$this->assertSame('mine', $data['requestedScope'] ?? null);
	}
}
