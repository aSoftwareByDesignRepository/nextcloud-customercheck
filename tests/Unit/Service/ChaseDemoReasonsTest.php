<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Service\ChaseLogic;
use PHPUnit\Framework\TestCase;

/**
 * FM-04 demo chase reasons (pure logic). Today anchor 2026-12-10.
 */
final class ChaseDemoReasonsTest extends TestCase
{
	private function today(): \DateTimeImmutable
	{
		return new \DateTimeImmutable('2026-12-10');
	}

	/** @param array<string,mixed> $overrides */
	private function deal(array $overrides = []): array
	{
		return array_merge([
			'stage' => 'evaluation',
			'ownerUserId' => 'sam',
			'healthy' => true,
			'staleDays' => 14,
			'stageChangedAt' => new \DateTimeImmutable('2026-12-09'),
			'testLicenseValidUntil' => new \DateTimeImmutable('2026-12-20'), // today+10
			'hasPaidAgreementForProduct' => false,
			'lastTouchAt' => null,
		], $overrides);
	}

	public function testExpiringWithoutTouchIsNotSilent(): void
	{
		// AC-4.1: validUntil +10d, no paid, healthy → demo_expiring, not demo_silent.
		$reasons = ChaseLogic::reasons($this->deal(), $this->today());
		$this->assertContains('demo_expiring', $reasons);
		$this->assertNotContains('demo_silent', $reasons);
		$this->assertSame('demo_expiring', $reasons[0]);
	}

	public function testBothReasonsWhenTouchAgedAndPrimaryIsExpiring(): void
	{
		// AC-4.2: +10d and touch 20d ago → both, primary demo_expiring.
		$reasons = ChaseLogic::reasons($this->deal([
			'lastTouchAt' => new \DateTimeImmutable('2026-11-20'),
		]), $this->today());
		$this->assertContains('demo_expiring', $reasons);
		$this->assertContains('demo_silent', $reasons);
		$this->assertSame('demo_expiring', ChaseLogic::primaryReason($this->deal([
			'lastTouchAt' => new \DateTimeImmutable('2026-11-20'),
		]), $this->today()));
	}

	public function testPaidAgreementSuppressesBothDemoReasons(): void
	{
		// AC-4.3
		$reasons = ChaseLogic::reasons($this->deal([
			'hasPaidAgreementForProduct' => true,
			'lastTouchAt' => new \DateTimeImmutable('2026-11-20'),
		]), $this->today());
		$this->assertNotContains('demo_expiring', $reasons);
		$this->assertNotContains('demo_silent', $reasons);
	}

	public function testNonTestAgreementHasNoDemoReasons(): void
	{
		// AC-4.4: no test licence (null ctx) → no demo reasons at same dates.
		$reasons = ChaseLogic::reasons($this->deal(['testLicenseValidUntil' => null]), $this->today());
		$this->assertNotContains('demo_expiring', $reasons);
		$this->assertNotContains('demo_silent', $reasons);
	}

	public function testWindowBoundariesAreMutationSensitive(): void
	{
		// AC-4.5: +14d still expiring, +15d not; removing the 14-day signal
		// (window 0) would flip AC-4.1 red. Touch boundary: 14d ago fresh, 15d silent.
		$at14 = ChaseLogic::reasons($this->deal([
			'testLicenseValidUntil' => new \DateTimeImmutable('2026-12-24'),
		]), $this->today());
		$this->assertContains('demo_expiring', $at14);

		$at15 = ChaseLogic::reasons($this->deal([
			'testLicenseValidUntil' => new \DateTimeImmutable('2026-12-25'),
		]), $this->today());
		$this->assertNotContains('demo_expiring', $at15);

		$freshTouch = ChaseLogic::reasons($this->deal([
			'lastTouchAt' => new \DateTimeImmutable('2026-11-26'), // 14d ago
		]), $this->today());
		$this->assertNotContains('demo_silent', $freshTouch);

		$agedTouch = ChaseLogic::reasons($this->deal([
			'lastTouchAt' => new \DateTimeImmutable('2026-11-25'), // 15d ago
		]), $this->today());
		$this->assertContains('demo_silent', $agedTouch);
	}

	public function testSeveritySitsAfterQuoteFollowupDue(): void
	{
		$order = array_flip(ChaseLogic::REASON_SEVERITY);
		$this->assertLessThan($order['demo_expiring'], $order['quote_followup_due']);
		$this->assertLessThan($order['demo_silent'], $order['demo_expiring']);
		$this->assertLessThan($order['close_this_week'], $order['demo_silent']);
	}

	public function testTerminalStageSuppressesDemoReasons(): void
	{
		$reasons = ChaseLogic::reasons($this->deal(['stage' => 'won']), $this->today());
		$this->assertSame([], $reasons);
	}
}
