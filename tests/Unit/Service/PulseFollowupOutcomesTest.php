<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\AgreementMapper;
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
 * FM-06 outcomes aggregation service (counts-only, windowed, clamped).
 */
final class PulseFollowupOutcomesTest extends TestCase
{
	private function activity(int $id, string $details, ?int $dealId): Activity
	{
		$a = new Activity();
		$a->setId($id);
		$a->setCompanyId(9);
		$a->setDetails($details);
		$a->setDealId($dealId);
		$a->setDoneAt(new \DateTime('2026-12-10T10:00:00'));
		return $a;
	}

	private function service(ActivityMapper $activities, DealMapper $deals): PulseService
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-11'));

		return new PulseService(
			$this->createMock(CompanyMapper::class),
			$this->createMock(AgreementMapper::class),
			$deals,
			$this->createMock(FacadeProbeService::class),
			$this->createMock(MoneyService::class),
			$this->createMock(AgreementStatusService::class),
			$this->createMock(AccountPlanService::class),
			new DisplayLabelService($l10n),
			$time,
			$l10n,
			$activities,
		);
	}

	public function testAggregatesExactCountsAndNoAtSign(): void
	{
		// AC-6.1: 2× no_reply + 1× price_objection; AC-6.3: no '@'.
		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('findCompletedInWorkspace')->willReturn([
			$this->activity(1, 'outcome:no_reply', 21),
			$this->activity(2, "outcome:no_reply\nsecond try", 21),
			$this->activity(3, 'outcome:price_objection', null),
			$this->activity(4, 'uncoded completion', null),
		]);
		$quoted = new Deal();
		$quoted->setId(21);
		$quoted->setStage('quoted');
		$deals = $this->createMock(DealMapper::class);
		$deals->method('findById')->willReturn($quoted);

		$out = $this->service($activities, $deals)
			->followupOutcomes(7, 28, new \DateTimeImmutable('2026-12-11'));

		$this->assertSame(3, $out['total']);
		$this->assertSame(['no_reply' => 2, 'price_objection' => 1], $out['byOutcome']);
		$this->assertSame(['_none' => 1, 'quoted' => 2], $out['byStage']);
		$this->assertSame(28, $out['days']);
		$this->assertStringNotContainsString('@', (string)json_encode($out));
	}

	public function testDaysClampedAndEchoed(): void
	{
		// AC-6.4: days=999 → 90 echoed.
		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('findCompletedInWorkspace')->willReturn([]);
		$out = $this->service($activities, $this->createMock(DealMapper::class))
			->followupOutcomes(7, 999, new \DateTimeImmutable('2026-12-11'));
		$this->assertSame(90, $out['days']);
		$this->assertSame('2026-09-13', $out['from']);
		$this->assertSame('2026-12-11', $out['to']);
		$this->assertSame(0, $out['total']);
	}

	public function testWindowExcludesByMapperContract(): void
	{
		// AC-6.2: out-of-window/other-workspace rows never reach aggregation —
		// the mapper receives the workspace + [from,to] window.
		$activities = $this->createMock(ActivityMapper::class);
		$activities->expects($this->once())->method('findCompletedInWorkspace')
			->with(
				$this->callback(static fn (\DateTimeInterface $d): bool => $d->format('Y-m-d') === '2026-11-14'),
				$this->callback(static fn (\DateTimeInterface $d): bool => $d->format('Y-m-d') === '2026-12-11'),
				7,
			)
			->willReturn([]);
		$this->service($activities, $this->createMock(DealMapper::class))
			->followupOutcomes(7, 28, new \DateTimeImmutable('2026-12-11'));
	}
}
