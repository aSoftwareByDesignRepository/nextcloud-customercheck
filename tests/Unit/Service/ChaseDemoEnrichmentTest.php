<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\Agreement;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\Deal;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Db\EmailTouchMapper;
use OCA\CustomerCheck\Service\ChaseService;
use OCA\CustomerCheck\Service\DealService;
use OCA\CustomerCheck\Service\FacadeProbeService;
use OCA\CustomerCheck\Service\OooCoverService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * FM-04 chase enrichment (marker-derived test licence) + FM-07 usage flags.
 * AC-7.1 absent probe, AC-7.2 counts → usageSilent, AC-7.3 throwing probe.
 */
final class ChaseDemoEnrichmentTest extends TestCase
{
	private \DateTime $today;

	protected function setUp(): void
	{
		$this->today = new \DateTime('2026-12-10');
	}

	private function agreement(string $label, ?string $notes, string $product, int $amount, string $until): Agreement
	{
		$a = new Agreement();
		$a->setLabel($label);
		$a->setNotes($notes);
		$a->setProductCode($product);
		$a->setAmountCents($amount);
		$a->setStatus('active');
		$a->setValidUntil(new \DateTime($until));
		return $a;
	}

	/**
	 * @param list<Agreement> $agreements
	 * @return array<string,mixed> the single chase row
	 */
	private function chaseRow(array $agreements, ?FacadeProbeService $facades, ?\Throwable $emailTouchFailure = null, ?\Throwable $activityFailure = null): array
	{
		$deal = new Deal();
		$deal->setId(21);
		$deal->setCompanyId(9);
		$deal->setTitle('Demo deal');
		$deal->setStage('evaluation');
		$deal->setOwnerUserId('sam');
		$deal->setStageChangedAt(new \DateTime('2026-12-09'));
		// close_overdue keeps the row in the queue even when demo reasons are suppressed.
		$deal->setExpectedClose(new \DateTime('2026-12-09'));

		$deals = $this->createMock(DealMapper::class);
		$deals->method('search')->willReturn([$deal]);

		$company = new Company();
		$company->setId(9);
		$company->setName('Acme');
		$company->setSlug('acme');
		$company->setWorkspaceId(7);
		$companies = $this->createMock(CompanyMapper::class);
		$companies->method('findById')->willReturn($company);

		$dated = new Activity();
		$dated->setId(5);
		$dated->setCompanyId(9);
		$dated->setDealId(21);
		$dated->setDueDate(new \DateTime('2026-12-11'));
		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('search')->willReturnCallback(
			static function (array $filters) use ($dated, $activityFailure): array {
				if ($activityFailure !== null && ($filters['doneOnly'] ?? false) === true) {
					throw $activityFailure;
				}
				return ($filters['dealId'] ?? null) === 21 ? [$dated] : [];
			},
		);

		$dealService = $this->createMock(DealService::class);
		$dealService->method('staleDealDays')->willReturn(14);
		$dealService->method('toArray')->willReturnCallback(
			static fn (Deal $d): array => ['id' => (int)$d->getId(), 'companyId' => 9, 'expectedClose' => null],
		);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getSettings')->willReturn(['stuckChaseDays' => 3]);

		$agreementMapper = $this->createMock(AgreementMapper::class);
		$agreementMapper->method('findByCompany')->willReturn($agreements);

		$emailTouches = $this->createMock(EmailTouchMapper::class);
		$emailTouches->method('findByCompany')->willReturnCallback(static function () use ($emailTouchFailure): array {
			if ($emailTouchFailure !== null) {
				throw $emailTouchFailure;
			}
			return [];
		});

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn($this->today);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);

		$svc = new ChaseService(
			$deals,
			$activities,
			$companies,
			$dealService,
			$workspaces,
			$this->createMock(OooCoverService::class),
			$time,
			$l10n,
			$agreementMapper,
			$facades,
			$emailTouches,
		);

		$rows = $svc->workspaceChase(7, $this->today);
		$this->assertCount(1, $rows);
		return $rows[0];
	}

	public function testDemoMarkerProducesExpiringReasonAndUsageKnownActive(): void
	{
		// AC-4.1 via service enrichment + AC-7.2 active counts → usageSilent:false.
		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('usageSummaryFor')->willReturn([
			'activeActors30d' => 2, 'entitiesCreated30d' => 5,
			'seatsLicensed' => null, 'seatsAssigned' => null,
		]);
		$row = $this->chaseRow([
			$this->agreement('Demo · Acme azc', 'test-license', 'azc', 0, '2026-12-20'),
		], $facades);

		$this->assertContains('demo_expiring', $row['chaseReasons']);
		$this->assertNotContains('demo_silent', $row['chaseReasons']);
		$this->assertTrue($row['usageKnown']);
		$this->assertFalse($row['usageSilent']);
	}

	public function testUsageSilentWhenBothCountsZero(): void
	{
		// AC-7.2 silent branch.
		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('usageSummaryFor')->willReturn([
			'activeActors30d' => 0, 'entitiesCreated30d' => 0,
			'seatsLicensed' => null, 'seatsAssigned' => null,
		]);
		$row = $this->chaseRow([
			$this->agreement('Demo · Acme azc', 'test-license', 'azc', 0, '2026-12-20'),
		], $facades);
		$this->assertTrue($row['usageKnown']);
		$this->assertTrue($row['usageSilent']);
	}

	public function testUsageUnknownWhenProbeAbsent(): void
	{
		// AC-7.1 shape: null summary → usageKnown:false, chase unaffected.
		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('usageSummaryFor')->willReturn(null);
		$row = $this->chaseRow([
			$this->agreement('Demo · Acme azc', 'test-license', 'azc', 0, '2026-12-20'),
		], $facades);
		$this->assertFalse($row['usageKnown']);
		$this->assertFalse($row['usageSilent']);
		$this->assertContains('demo_expiring', $row['chaseReasons']);
	}

	public function testUsageUnknownWhenProbeThrows(): void
	{
		// AC-7.3: a throwing probe must never break the chase queue.
		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('usageSummaryFor')->willThrowException(new \RuntimeException('facade boom'));
		$row = $this->chaseRow([
			$this->agreement('Demo · Acme azc', 'test-license', 'azc', 0, '2026-12-20'),
		], $facades);
		$this->assertFalse($row['usageKnown']);
		$this->assertContains('demo_expiring', $row['chaseReasons']);
	}

	public function testReadOnlyDemoEnrichmentFailuresDegradeWithoutBreakingChase(): void
	{
		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('usageSummaryFor')->willReturn(null);
		$row = $this->chaseRow(
			[$this->agreement('Demo · Acme azc', 'test-license', 'azc', 0, '2026-12-20')],
			$facades,
			new \RuntimeException('touch read failed'),
			new \RuntimeException('activity read failed'),
		);

		$this->assertContains('demo_expiring', $row['chaseReasons']);
		$this->assertFalse($row['usageKnown']);
		$this->assertSame(21, $row['id']);
	}

	public function testPaidAgreementSuppressesDemoReasonAtServiceLevel(): void
	{
		// AC-4.3 via enrichment: paid same-product agreement → no demo reason,
		// and no usage flags on a non-demo row.
		$facades = $this->createMock(FacadeProbeService::class);
		$facades->expects($this->never())->method('usageSummaryFor');
		$row = $this->chaseRow([
			$this->agreement('Demo · Acme azc', 'test-license', 'azc', 0, '2026-12-20'),
			$this->agreement('Acme azc', null, 'azc', 12000, '2027-06-01'),
		], $facades);
		$this->assertNotContains('demo_expiring', $row['chaseReasons']);
		$this->assertArrayNotHasKey('usageKnown', $row);
	}
}
