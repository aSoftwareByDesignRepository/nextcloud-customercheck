<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Service\FacadeProbeService;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-07 / AC-7.1: usageSummaryFor never throws and returns null when the
 * sibling cannot answer (unknown product, disabled app, absent facade).
 */
final class FacadeUsageProbeTest extends TestCase
{
	public function testUnknownProductReturnsNullWithoutProbingApps(): void
	{
		$appManager = $this->createMock(IAppManager::class);
		$appManager->expects($this->never())->method('isEnabledForUser');
		$probe = new FacadeProbeService($appManager, $this->createMock(LoggerInterface::class));
		$this->assertNull($probe->usageSummaryFor('does-not-exist'));
		$this->assertNull($probe->usageSummaryFor(''));
	}

	public function testDisabledPilotAppReturnsNull(): void
	{
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(false);
		$probe = new FacadeProbeService($appManager, $this->createMock(LoggerInterface::class));
		$this->assertNull($probe->usageSummaryFor('azc'));
		$this->assertNull($probe->usageSummaryFor('deskcheck'));
	}

	/** AC-6.3: seat-limit label (50/50, validUntil +300d). */
	public function testSeatLimitFlag(): void
	{
		$today = new \DateTimeImmutable('2026-12-11');
		self::assertSame('seat_limit', FacadeProbeService::usageFlag(50, 50, 7, $today->modify('+300 days'), $today));
		self::assertSame('seat_limit', FacadeProbeService::usageFlag(51, 50, 7, $today->modify('+300 days'), $today));
	}

	/** AC-6.3: unused-before-renewal label (0 actors, +30d) and no flag at +300d. */
	public function testUnusedBeforeRenewalFlag(): void
	{
		$today = new \DateTimeImmutable('2026-12-11');
		self::assertSame('unused_before_renewal', FacadeProbeService::usageFlag(3, 50, 0, $today->modify('+30 days'), $today));
		self::assertSame('unused_before_renewal', FacadeProbeService::usageFlag(3, 50, 0, $today->modify('+60 days'), $today));
		self::assertNull(FacadeProbeService::usageFlag(3, 50, 0, $today->modify('+300 days'), $today));
		self::assertNull(FacadeProbeService::usageFlag(3, 50, 0, $today->modify('+61 days'), $today));
		self::assertNull(FacadeProbeService::usageFlag(3, 50, 2, $today->modify('+30 days'), $today));
		self::assertNull(FacadeProbeService::usageFlag(null, null, 0, null, $today));
		// Seat-limit wins when both rules fire.
		self::assertSame('seat_limit', FacadeProbeService::usageFlag(50, 50, 0, $today->modify('+30 days'), $today));
	}
}
