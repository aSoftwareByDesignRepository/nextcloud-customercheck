<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Support;

use OCA\CustomerCheck\Support\OptimisticLock;
use PHPUnit\Framework\TestCase;

/**
 * Same-second CAS collision: updated_at is a second-resolution DATETIME, so a
 * mutation inside the base revision's second must still produce a new token.
 */
final class OptimisticLockStampTest extends TestCase
{
	public function testStampAdvancesWhenWriteLandsInTheSameSecond(): void
	{
		$stored = new \DateTimeImmutable('2026-12-23T10:00:00+00:00');
		$now = new \DateTimeImmutable('2026-12-23T10:00:00+00:00');

		$stamp = OptimisticLock::nextStamp($stored, $now);

		$this->assertGreaterThan($stored->getTimestamp(), $stamp->getTimestamp());
		$this->assertSame('2026-12-23T10:00:01+00:00', $stamp->format(\DateTimeInterface::ATOM));
	}

	public function testStampKeepsRealTimeWhenItAlreadyMoved(): void
	{
		$stored = new \DateTimeImmutable('2026-12-23T10:00:00+00:00');
		$now = new \DateTimeImmutable('2026-12-23T10:00:05+00:00');

		$this->assertSame($now, OptimisticLock::nextStamp($stored, $now));
	}

	public function testStampHandlesMissingStoredRevision(): void
	{
		$now = new \DateTimeImmutable('2026-12-23T10:00:00+00:00');

		$this->assertSame($now, OptimisticLock::nextStamp(null, $now));
	}

	public function testStampKeepsServerTimezone(): void
	{
		$stored = new \DateTimeImmutable('2026-12-23T10:00:00+01:00');
		$now = new \DateTimeImmutable('2026-12-23T10:00:00+01:00');

		$stamp = OptimisticLock::nextStamp($stored, $now);

		$this->assertSame('+01:00', $stamp->format('P'));
		$this->assertSame('2026-12-23T10:00:01+01:00', $stamp->format(\DateTimeInterface::ATOM));
	}
}
