<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Controller;

use OCA\CustomerCheck\AppInfo\Application;
use OCA\CustomerCheck\Controller\MobileController;
use OCA\CustomerCheck\Db\Agreement;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\Workspace;
use OCA\CustomerCheck\Exception\NotAuthenticatedException;
use OCA\CustomerCheck\Service\AccessControlService;
use OCA\CustomerCheck\Service\FacadeProbeService;
use OCA\CustomerCheck\Service\RevenueLogic;
use OCA\CustomerCheck\Service\ActivityService;
use OCA\CustomerCheck\Service\AgreementService;
use OCA\CustomerCheck\Service\CompanyDocumentsService;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\DealService;
use OCA\CustomerCheck\Service\MobileApiService;
use OCA\CustomerCheck\Service\MobileGateService;
use OCA\CustomerCheck\Service\MobileIdempotencyService;
use OCA\CustomerCheck\Service\MobilePushService;
use OCA\CustomerCheck\Service\MoneyService;
use OCA\CustomerCheck\Service\PersonService;
use OCA\CustomerCheck\Service\WorkspaceAccessService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * RO-FM-07 server half — companion revenue-glance endpoint.
 */
final class MobileRevenueGlanceTest extends TestCase
{
	private function controller(?MoneyService $money, bool $authenticated = true): MobileController
	{
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		if ($authenticated) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('alice');
			$userSession->method('getUser')->willReturn($user);
		} else {
			$userSession->method('getUser')->willReturn(null);
		}
		$access = $this->createMock(AccessControlService::class);
		$access->method('requireCanUseApp')->willReturn('alice');
		$gate = $this->createMock(MobileGateService::class);
		$gate->method('assertGatePassed');
		$ws = new Workspace();
		$ws->setId(7);
		$workspaceAccess = $this->createMock(WorkspaceAccessService::class);
		$workspaceAccess->method('assertCapability');
		$workspaceAccess->method('resolveForUser')->willReturn([
			'workspace' => $ws, 'role' => 'viewer', 'isAppAdmin' => false,
			'member' => null, 'needsPicker' => false,
		]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s, array $a = []): string => $s);

		return new MobileController(
			Application::APP_ID,
			$request,
			$userSession,
			$access,
			$workspaceAccess,
			$gate,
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
			$l10n,
			new \OCA\CustomerCheck\Agent\AgentContext(),
			null,
			$money,
		);
	}

	private function revAgreement(
		int $id,
		int $amountCents,
		string $startsAt,
		string $validUntil,
		string $status,
		string $invoiceStatus,
	): Agreement {
		$a = new Agreement();
		$a->setId($id);
		$a->setCompanyId(9);
		$a->setKind('license');
		$a->setProductCode('cp-std');
		$a->setLabel('Package ' . $id);
		$a->setAmountCents($amountCents);
		$a->setStatus($status);
		$a->setInvoiceStatus($invoiceStatus);
		$a->setStartsAt(new \DateTime($startsAt));
		$a->setValidUntil(new \DateTime($validUntil));
		$a->setCreatedAt(new \DateTime($startsAt));

		return $a;
	}

	/**
	 * Real MoneyService over mock mappers (AC-7.1: glance totals must equal
	 * the FM-02 summary for the same rows, not a hand-stubbed MoneyService).
	 */
	private function realMoneyService(): MoneyService
	{
		$rows = [
			// ARR active, 12m term as-is.
			$this->revAgreement(1, 120000, '2026-06-25', '2027-06-24', 'active', 'sent'),
			// ARR active; renews within 30d of 2026-07-25.
			$this->revAgreement(2, 10000, '2025-08-24', '2026-08-23', 'active', 'sent'),
			// Expired yesterday, no successor → expired-not-renewed.
			$this->revAgreement(3, 5000, '2025-07-26', '2026-07-24', 'expired', 'none'),
		];
		$agreements = $this->createMock(AgreementMapper::class);
		$agreements->method('search')->willReturnCallback(
			static function (array $filters) use ($rows): array {
				$status = $filters['invoiceStatus'] ?? null;
				if ($status === null) {
					return $rows;
				}

				return array_values(array_filter(
					$rows,
					static fn (Agreement $a): bool => $a->getInvoiceStatus() === $status,
				));
			}
		);
		$company = new Company();
		$company->setId(9);
		$company->setName('Acme');
		$company->setWorkspaceId(7);
		$companies = $this->createMock(CompanyMapper::class);
		$companies->method('search')->willReturn([$company]);
		$companies->method('findById')->willReturn($company);
		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('invoicecheckAvailable')->willReturn(false);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-07-25'));

		return new MoneyService($agreements, $companies, $facades, $time);
	}

	/** @return list<array<string, mixed>> same rows as realMoneyService, plain-array shape */
	private function plainRows(): array
	{
		$mk = static fn (int $amount, string $starts, string $valid, string $status): array => [
			'kind' => 'license', 'status' => $status, 'productCode' => 'cp-std',
			'amountCents' => $amount, 'startsAt' => new \DateTime($starts),
			'validUntil' => new \DateTime($valid), 'companyId' => 9,
			'supersededBy' => null, 'label' => 'Package', 'notes' => null,
			'createdAt' => new \DateTime($starts),
		];

		return [
			$mk(120000, '2026-06-25', '2027-06-24', 'active'),
			$mk(10000, '2025-08-24', '2026-08-23', 'active'),
			$mk(5000, '2025-07-26', '2026-07-24', 'expired'),
		];
	}

	private function moneyStub(): MoneyService
	{
		return $this->realMoneyService();
	}

	public function testRevenueGlanceReturnsFm02TotalsForMember(): void
	{
		$ctrl = $this->controller($this->moneyStub());
		$resp = $ctrl->revenueGlance(7);

		// AC-7.1: viewer-role member (read gate) gets FM-02 totals verbatim —
		// equality against RevenueLogic over the same rows (MH-01 chain).
		$expected = RevenueLogic::summarize($this->plainRows(), new \DateTimeImmutable('2026-07-25'))['totals'];
		$this->assertSame(Http::STATUS_OK, $resp->getStatus());
		$data = $resp->getData()['data'] ?? [];
		$this->assertSame($expected['arrCents'], $data['arrCents']);
		$this->assertSame(130000, $data['arrCents']);
		$this->assertSame($expected['renewals30dCents'], $data['renewals30dCents']);
		$this->assertSame(10000, $data['renewals30dCents']);
		$this->assertSame($expected['expiredNotRenewed90dCents'], $data['expiredNotRenewed90dCents']);
		$this->assertSame(5000, $data['expiredNotRenewed90dCents']);
		// overdue/open reuse overview(200) groups: facade off → manual overdue
		// rows none; sent rows = the two sent agreements.
		$this->assertSame(0, $data['overdueCents']);
		$this->assertSame(130000, $data['openCents']);
		$this->assertNotEmpty($data['asOf']);
	}

	public function testRevenueGlanceWithoutAuthIs401(): void
	{
		$ctrl = $this->controller($this->moneyStub(), false);
		$resp = $ctrl->revenueGlance(7);

		// AC-7.2 (existing mobile gate pattern).
		$this->assertInstanceOf(JSONResponse::class, $resp);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $resp->getStatus());
	}
}
