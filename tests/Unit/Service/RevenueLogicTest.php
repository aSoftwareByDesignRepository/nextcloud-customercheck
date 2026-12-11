<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Service\RevenueLogic;
use PHPUnit\Framework\TestCase;

/**
 * RO-FM-01 acceptance (revenue-overview SPEC §6 FM-01): AC-1.1–1.5 plus the
 * documented builder judgements in RevenueLogic (test exclusion from future
 * starts, invalid-date handling, negative-amount clamp).
 */
final class RevenueLogicTest extends TestCase
{
	private function today(): \DateTimeImmutable
	{
		return new \DateTimeImmutable('2026-12-10');
	}

	/** @param array<string, mixed> $overrides */
	private function row(array $overrides = []): array
	{
		return array_merge([
			'kind' => 'license',
			'status' => 'active',
			'productCode' => 'azc',
			'amountCents' => 120000,
			'startsAt' => '2026-01-01',
			'validUntil' => '2026-12-31',
			'companyId' => 1,
			'supersededBy' => null,
			'label' => 'Acme AZC',
			'notes' => null,
			'createdAt' => '2026-01-01',
		], $overrides);
	}

	public function testAc11TwelveMonthLicenceCountsFullArrAndShare(): void
	{
		$out = RevenueLogic::summarize([$this->row()], $this->today());
		self::assertSame(120000, $out['totals']['arrCents']);
		self::assertSame(1, $out['totals']['activeCustomers']);
		self::assertCount(1, $out['products']);
		self::assertSame('azc', $out['products'][0]['productCode']);
		self::assertSame(120000, $out['products'][0]['arrCents']);
		self::assertSame(100.0, $out['products'][0]['sharePercent']);
		self::assertSame(1, $out['products'][0]['activeAgreements']);
		self::assertSame(1, $out['products'][0]['customers']);
		self::assertSame(120000, $out['products'][0]['arpuCents']);
	}

	public function testAc12MultiYearAnnualisedAndDemoExcluded(): void
	{
		$rows = [
			// 730-day term, €2400 -> annualised €1200.
			$this->row(['amountCents' => 240000, 'startsAt' => '2026-01-01', 'validUntil' => '2028-01-01']),
			$this->row([
				'companyId' => 2, 'amountCents' => 0,
				'startsAt' => '2026-12-01', 'validUntil' => '2026-12-10',
				'label' => 'Demo · Acme AZC', 'notes' => "hello\ntest-license",
			]),
		];
		$out = RevenueLogic::summarize($rows, $this->today());
		self::assertSame(120000, $out['totals']['arrCents']);
		self::assertSame(1, $out['totals']['demoCount']);
		self::assertSame(1, $out['totals']['activeCustomers']);
	}

	public function testAc13ExpiredNotRenewedVsSuperseded(): void
	{
		$base = ['startsAt' => '2025-12-10', 'validUntil' => '2026-12-09', 'status' => 'expired'];
		$expired = $this->row($base);
		$renewed = $this->row(array_merge($base, ['companyId' => 2, 'supersededBy' => 7, 'status' => 'superseded']));

		$out = RevenueLogic::summarize([$expired, $renewed], $this->today());
		self::assertSame(120000, $out['totals']['expiredNotRenewed90dCents']);
		self::assertSame(1, $out['totals']['expiredNotRenewed90dCount']);
		self::assertSame(120000, $out['products'][0]['expiredNotRenewed90dCents']);
	}

	public function testAc14FutureStartAndTermBoundary(): void
	{
		$future = $this->row(['startsAt' => '2026-12-11', 'validUntil' => '2027-12-10']);
		$out = RevenueLogic::summarize([$future], $this->today());
		self::assertSame(0, $out['totals']['arrCents']);
		self::assertSame(1, $out['totals']['futureStartsCount']);

		// 400-day term: amount as-is (not annualised). 401-day term: annualised.
		[$a400, $assumed400] = RevenueLogic::annualisedCents(40100, '2026-01-01', '2027-02-05');
		self::assertFalse($assumed400);
		self::assertSame(40100, $a400);

		[$a401, $assumed401] = RevenueLogic::annualisedCents(40100, '2026-01-01', '2027-02-06');
		self::assertFalse($assumed401);
		self::assertSame((int)round(40100 * 365 / 401), $a401);
		self::assertLessThan(40100, $a401);
	}

	public function testAc15EmptyInputIsZeroShape(): void
	{
		$out = RevenueLogic::summarize([], $this->today());
		self::assertSame([], $out['products']);
		foreach (['arrCents', 'started12mCents', 'renewals90dCents', 'activeCustomers', 'demoCount'] as $key) {
			self::assertSame(0, $out['totals'][$key], $key);
		}
		self::assertSame(0, $out['meta']['annualisationAssumedCount']);
	}

	public function testStarted12mIncludesSupersededExcludesCancelled(): void
	{
		$rows = [
			$this->row(['companyId' => 1, 'status' => 'active']),
			$this->row(['companyId' => 2, 'status' => 'superseded', 'supersededBy' => 9]),
			$this->row(['companyId' => 3, 'status' => 'cancelled']),
			$this->row(['companyId' => 4, 'kind' => 'onetime', 'status' => 'completed', 'amountCents' => 50000]),
		];
		$out = RevenueLogic::summarize($rows, $this->today());
		// active + superseded + onetime = 120000 + 120000 + 50000; cancelled excluded.
		self::assertSame(290000, $out['totals']['started12mCents']);
		self::assertSame(240000, $out['totals']['started12mRecurringCents']);
		self::assertSame(50000, $out['totals']['started12mOnetimeCents']);
	}

	public function testRenewalWindowsAreCumulativeAndDateDerived(): void
	{
		$rows = [
			$this->row(['validUntil' => '2026-12-31']),                                    // 21d: all windows
			$this->row(['companyId' => 2, 'validUntil' => '2027-02-01']),                  // 53d: 90+365
			$this->row(['companyId' => 3, 'validUntil' => '2027-06-01']),                  // 365 window only
			$this->row(['companyId' => 4, 'validUntil' => '2028-01-01', 'startsAt' => '2027-01-01']), // future start: not renewal-eligible
		];
		$out = RevenueLogic::summarize($rows, $this->today());
		self::assertSame(120000, $out['totals']['renewals30dCents']);
		self::assertSame(240000, $out['totals']['renewals90dCents']);
		self::assertSame(360000, $out['totals']['renewals365dCents']);
	}

	public function testInvalidAndInvertedDatesFallBackToAmountWithAssumptionCounter(): void
	{
		$rows = [
			$this->row(['startsAt' => 'not-a-date', 'validUntil' => null]),
			$this->row(['companyId' => 2, 'startsAt' => '2026-12-01', 'validUntil' => '2026-01-01']),
			$this->row(['companyId' => 3, 'amountCents' => -500]),
		];
		$out = RevenueLogic::summarize($rows, $this->today());
		// Only the date-less row is ARR-active (dates count as missing → active);
		// the inverted-dates row ended before today, so its figure never used
		// the assumption and it must not inflate the counter (AS-02 denominator
		// is ARR rows).
		self::assertSame(1, $out['meta']['annualisationAssumedCount']);
		// Negative amount clamped to 0 and never ARR.
		self::assertSame(0, RevenueLogic::annualisedCents(-500, '2026-01-01', '2026-12-31')[0]);
	}

	public function testAssumedCountCountsOnlyArrActiveRowsAndDemoCreatesNoProduct(): void
	{
		$rows = [
			// Demo-only product, positive amount, missing dates: counted as demo,
			// creates no product row, never inflates the assumed counter.
			$this->row([
				'productCode' => 'demoonly', 'amountCents' => 50000,
				'startsAt' => null, 'validUntil' => null, 'createdAt' => null,
				'label' => 'Demo · Acme', 'notes' => "x\ntest-license",
			]),
			// One-time short term: contributes to "started", never to ARR,
			// so its short term must not count as an ARR annualisation assumption.
			$this->row([
				'productCode' => 'one', 'kind' => 'onetime', 'status' => 'completed',
				'amountCents' => 50000, 'startsAt' => '2026-12-01', 'validUntil' => '2026-12-10',
				'companyId' => 2,
			]),
			// ARR-active 19-day term: the one row whose ARR figure really used
			// the amount-as-annual assumption.
			$this->row([
				'amountCents' => 120000, 'startsAt' => '2026-12-01', 'validUntil' => '2026-12-20',
				'companyId' => 3,
			]),
		];

		$out = RevenueLogic::summarize($rows, $this->today());

		self::assertSame(1, $out['totals']['demoCount']);
		self::assertSame(120000, $out['totals']['arrCents']);
		self::assertSame(1, $out['meta']['annualisationAssumedCount']);
		$codes = array_column($out['products'], 'productCode');
		self::assertNotContains('demoonly', $codes);
		self::assertSame(['azc', 'one'], $codes);
		$byCode = array_column($out['products'], null, 'productCode');
		self::assertSame(1, $byCode['azc']['annualisationAssumedCount']);
		self::assertSame(0, $byCode['one']['annualisationAssumedCount']);
	}

	public function testTestRowMarkerAndLabelRules(): void
	{
		self::assertTrue(RevenueLogic::isTestRow(['label' => 'Demo · X', 'notes' => null]));
		self::assertTrue(RevenueLogic::isTestRow(['label' => 'X', 'notes' => "line\ntest-license\nmore"]));
		self::assertFalse(RevenueLogic::isTestRow(['label' => 'X', 'notes' => 'mentions test-license inline']));
		self::assertFalse(RevenueLogic::isTestRow(['label' => 'Demo X', 'notes' => null]));
	}

	public function testSortIsArrDescThenCodeAsc(): void
	{
		$rows = [
			$this->row(['productCode' => 'pc']),
			$this->row(['productCode' => 'azc', 'companyId' => 2]),
			$this->row(['productCode' => 'azc', 'companyId' => 3, 'amountCents' => 60000]),
		];
		$out = RevenueLogic::summarize($rows, $this->today());
		self::assertSame('azc', $out['products'][0]['productCode']);
		self::assertSame(180000, $out['products'][0]['arrCents']);
		self::assertSame(60.0, $out['products'][0]['sharePercent']);
	}
}
