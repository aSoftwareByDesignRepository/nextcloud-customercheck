<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\Deal;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Service\AccountPlanService;
use OCA\CustomerCheck\Service\AgreementStatusService;
use OCA\CustomerCheck\Service\DisplayLabelService;
use OCA\CustomerCheck\Service\FacadeProbeService;
use OCA\CustomerCheck\Service\MoneyService;
use OCA\CustomerCheck\Service\PulseService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * RO-FM-04 (Pulse additive revenue keys) + RO-FM-06 (funnel snapshot).
 */
final class PulseRevenueFunnelTest extends TestCase
{
	private function deal(
		int $id,
		string $stage,
		int $valueCents,
		?string $bucket = null,
		?string $changedAt = null,
		?string $leadSource = null,
		?string $lostReasonCode = null,
	): Deal {
		$d = new Deal();
		$d->setId($id);
		$d->setStage($stage);
		$d->setValueCents($valueCents);
		$d->setForecastBucket($bucket);
		$d->setLeadSource($leadSource);
		$d->setLostReasonCode($lostReasonCode);
		$d->setStageChangedAt($changedAt !== null ? new \DateTime($changedAt) : null);
		$d->setUpdatedAt($changedAt !== null ? new \DateTime($changedAt) : null);

		return $d;
	}

	/**
	 * @param list<Deal> $deals
	 * @param array<string, mixed>|null $revenueTotals
	 */
	private function service(array $deals, ?array $revenueTotals = null, ?array &$capturedFilters = null, ?MoneyService $moneyOverride = null): PulseService
	{
		$mine = new Company();
		$mine->setId(10);
		$mine->setName('Mine');
		$mine->setWorkspaceId(7);
		$mine->setStatus('active');

		$companies = $this->createMock(CompanyMapper::class);
		$companies->method('search')->willReturn([$mine]);
		$agreements = $this->createMock(AgreementMapper::class);
		$agreements->method('findRenewalCandidates')->willReturn([]);
		$dealMapper = $this->createMock(DealMapper::class);
		$dealMapper->method('search')->willReturnCallback(
			static function (array $filters) use ($deals, &$capturedFilters): array {
				$capturedFilters = $filters;

				return $deals;
			}
		);
		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('projectcheckAvailable')->willReturn(false);
		$facades->method('ticketcheckAvailable')->willReturn(false);
		$facades->method('invoicecheckAvailable')->willReturn(false);
		$facades->method('capabilityMatrix')->willReturn([]);
		$money = $moneyOverride ?? $this->createMock(MoneyService::class);
		if ($moneyOverride === null) {
			$money->method('overview')->willReturn(['groups' => ['overdue' => [], 'sent' => [], 'paid30d' => []]]);
			$money->method('revenueSummary')->willReturn([
			'totals' => $revenueTotals ?? [
				'arrCents' => 120000,
				'renewals90dCents' => 30000,
				'expiredNotRenewed90dCents' => 5000,
				'expiredNotRenewed90dCount' => 1,
			],
			'products' => [],
			'expiring90' => [],
			'expiredNotRenewed' => [],
			'meta' => [],
			]);
		}
		$status = $this->createMock(AgreementStatusService::class);
		$plans = $this->createMock(AccountPlanService::class);
		$plans->method('listForWorkspace')->willReturn([]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s) => $s);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-07-25'));

		return new PulseService(
			$companies,
			$agreements,
			$dealMapper,
			$facades,
			$money,
			$status,
			$plans,
			new DisplayLabelService($l10n),
			$time,
			$l10n,
		);
	}

	public function testWeightedPipelineAndAdditiveRevenueKeys(): void
	{
		$svc = $this->service([
			$this->deal(1, 'quoted', 100000, 'commit'),
			$this->deal(2, 'negotiation', 100000, 'pipeline'),
			$this->deal(3, 'lead', 100000, null),
		]);
		$dto = $svc->build(7, new \DateTimeImmutable('2026-07-25'));

		// AC-4.1: 75000 + 25000 + 0 weighted; unweighted pipeline unchanged.
		$this->assertSame(300000, $dto['metrics']['pipelineCents']);
		$this->assertSame(100000, $dto['metrics']['weightedPipelineCents']);
		// RO-FM-04 additive revenue keys mirror MoneyService totals.
		$this->assertSame(120000, $dto['metrics']['arrCents']);
		$this->assertSame(30000, $dto['metrics']['renewals90dCents']);
		$this->assertSame(5000, $dto['metrics']['expiredNotRenewed90dCents']);
		$this->assertSame(1, $dto['metrics']['expiredNotRenewed90dCount']);
		// AC-4.2: every pre-FM-04 metric key still present.
		foreach ([
			'activeCustomers', 'overdueCents', 'openCents', 'paid30dCents', 'unbilled',
			'openProjects', 'waitingTickets', 'renewals30d', 'pipelineCents',
		] as $key) {
			$this->assertArrayHasKey($key, $dto['metrics'], $key);
		}
		$this->assertSame(1, $dto['metrics']['activeCustomers']);
	}

	public function testBuildPropagatesRevenueFailureNoFalseZero(): void
	{
		// NN-07: a throwing revenue fetch must surface, never become zeros.
		$money = $this->createMock(MoneyService::class);
		$money->method('overview')->willReturn(['groups' => ['overdue' => [], 'sent' => [], 'paid30d' => []]]);
		$money->method('revenueSummary')->willThrowException(new \RuntimeException('db gone'));
		$svc = $this->service([], null, $unused, $money);

		$this->expectException(\RuntimeException::class);
		$svc->build(7, new \DateTimeImmutable('2026-07-25'));
	}

	public function testFunnelWinRateAndLostReason(): void
	{
		$svc = $this->service([
			$this->deal(1, 'won', 10000, null, '2026-07-01', 'website'),
			$this->deal(2, 'won', 20000, null, '2026-07-02', 'website'),
			$this->deal(3, 'won', 30000, null, '2026-07-03', null),
			$this->deal(4, 'lost', 40000, null, '2026-07-04', 'referral', 'price'),
		], null, $filters);

		$out = $svc->funnel(7, new \DateTimeImmutable('2026-07-25'));

		// AC-6.1
		$this->assertSame(75.0, $out['winRatePercent']);
		$this->assertSame(3, $out['wonCount']);
		$this->assertSame(1, $out['lostCount']);
		$this->assertSame(60000, $out['wonCents']);
		$this->assertSame(40000, $out['lostCents']);
		$this->assertSame(1, $out['byLostReason']['price']['count']);
		$this->assertSame('Price', $out['byLostReason']['price']['label']);
		$this->assertSame(2, $out['byLeadSource']['website']['won']);
		$this->assertSame(1, $out['byLeadSource']['other']['won']);
		$this->assertSame(1, $out['byLeadSource']['referral']['lost']);
		// AC-6.3 (workspace half): fetch is workspace-scoped.
		$this->assertSame(7, $filters['workspaceId'] ?? null);
	}

	public function testFunnelNullWinRateWhenNothingClosed(): void
	{
		$svc = $this->service([$this->deal(1, 'lead', 5000)]);
		$out = $svc->funnel(7, new \DateTimeImmutable('2026-07-25'));

		// AC-6.2
		$this->assertNull($out['winRatePercent']);
		$this->assertSame([], $out['byLostReason']);
		$this->assertSame(0, $out['closedCount']);
	}

	public function testFunnelExcludesClosedOutsideWindowAndFailsClosed(): void
	{
		$svc = $this->service([
			$this->deal(1, 'won', 10000, null, '2025-07-24'), // 366d before 2026-07-25
		]);
		$out = $svc->funnel(7, new \DateTimeImmutable('2026-07-25'));
		// AC-6.3 (window half)
		$this->assertSame(0, $out['wonCount']);
		$this->assertNull($out['winRatePercent']);

		$empty = $svc->funnel(0, new \DateTimeImmutable('2026-07-25'));
		$this->assertSame(0, $empty['closedCount']);
		$this->assertNull($empty['winRatePercent']);
	}

	public function testFunnelOpenByStageSnapshotOnly(): void
	{
		$svc = $this->service([
			$this->deal(1, 'quoted', 7000, 'commit', '2026-07-20'),
			$this->deal(2, 'lead', 3000, null, '2026-07-21'),
		]);
		$out = $svc->funnel(7, new \DateTimeImmutable('2026-07-25'));

		// AC-6.4: current-stage snapshot, no conversion claim anywhere.
		$this->assertSame(1, $out['openByStage']['quoted']['count']);
		$this->assertSame(7000, $out['openByStage']['quoted']['cents']);
		$this->assertSame(2, $out['openCount']);
		$this->assertSame([
			'wonCount', 'lostCount', 'closedCount', 'openCount', 'winRatePercent',
			'wonCents', 'lostCents', 'byLostReason', 'byLeadSource', 'openByStage', 'truncated',
		], array_keys($out));
		$this->assertFalse($out['truncated']);
	}

	/**
	 * Funnel truncation honesty (known limitation closed 2026-12-11):
	 * at the 5,000-deal scan cap the payload must flag `truncated`
	 * instead of silently understating win/loss figures; below the cap
	 * it must not.
	 */
	public function testFunnelTruncatedFlagAtScanCap(): void
	{
		$make = function (int $n): array {
			$deals = [];
			for ($i = 1; $i <= $n; $i++) {
				$deals[] = $this->deal($i, 'won', 100, null, '2026-07-20');
			}
			return $deals;
		};

		$under = $this->service($make(4999))->funnel(7, new \DateTimeImmutable('2026-07-25'));
		$this->assertFalse($under['truncated']);
		$this->assertSame(4999, $under['wonCount']);

		$at = $this->service($make(5000))->funnel(7, new \DateTimeImmutable('2026-07-25'));
		$this->assertTrue($at['truncated']);
		$this->assertSame(5000, $at['wonCount']);

		$empty = $this->service([])->funnel(0, new \DateTimeImmutable('2026-07-25'));
		$this->assertFalse($empty['truncated']);
	}
}
