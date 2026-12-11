<?php
declare(strict_types=1);
namespace OCA\CustomerCheck\Tests\Unit\Service;
use OCA\CustomerCheck\Db\Agreement;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\HoursMapper;
use OCA\CustomerCheck\Db\ReminderLogMapper;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Service\NotificationService;
use OCA\CustomerCheck\Service\QuotaService;
use OCA\CustomerCheck\Service\TimelineService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class QuotaServiceTest extends TestCase
{
	private QuotaService $quota;

	protected function setUp(): void
	{
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn ($s) => $s);
		$this->quota = new QuotaService(
			$this->createMock(HoursMapper::class),
			$this->createMock(AgreementMapper::class),
			$this->createMock(\OCA\CustomerCheck\Db\CompanyMapper::class),
			$this->createMock(ReminderLogMapper::class),
			$this->createMock(NotificationService::class),
			$this->createMock(TimelineService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(ITimeFactory::class),
			$l,
		);
	}

	public function testQuarterHourRejects20(): void
	{
		$this->expectException(ValidationException::class);
		$this->quota->assertQuarterHour(20);
	}

	public function testQuarterHourAllows15AndNegative(): void
	{
		$this->quota->assertQuarterHour(15);
		$this->quota->assertQuarterHour(-30);
		$this->addToAssertionCount(1);
	}

	public function testAlertThresholdBoundaries(): void
	{
		// 10h = 600 min; 79.9% = 479.4 → 479 min should not alert; 480 = 80%
		$this->assertFalse($this->quota->hasReachedAlertThreshold(479, 600));
		$this->assertTrue($this->quota->hasReachedAlertThreshold(480, 600));
		$this->assertTrue($this->quota->hasReachedAlertThreshold(481, 600));
	}

	public function testWrongKindRejected(): void
	{
		$a = new Agreement();
		$a->setKind('license');
		$this->expectException(ValidationException::class);
		$this->quota->assertPartnerAgreement($a);
	}

	public function testUsedPercent(): void
	{
		$this->assertSame(0.0, $this->quota->usedPercent(10, 0));
		$this->assertEqualsWithDelta(80.0, $this->quota->usedPercent(480, 600), 0.01);
	}

	public function testHoursLockedAfterSevenDays(): void
	{
		$entry = new \OCA\CustomerCheck\Db\HoursEntry();
		$entry->setCreatedAt(new \DateTime('2026-07-01 12:00:00'));
		$this->expectException(ValidationException::class);
		try {
			$this->quota->assertEntryEditable($entry, new \DateTime('2026-07-10 12:00:00'));
		} catch (ValidationException $e) {
			$this->assertSame('HOURS_LOCKED', $e->getErrorCode());
			throw $e;
		}
	}

	// ── RO-FM-09 partner panel state mapping ────────────────────────────

	public function testPartnerPanelStateUpgradeAtEightyPercent(): void
	{
		$today = new \DateTimeImmutable('2026-07-25');
		// AC-9.1
		$this->assertSame('upgrade', $this->quota->partnerPanelState(85.0, new \DateTimeImmutable('2027-01-01'), $today));
		$this->assertSame('upgrade', $this->quota->partnerPanelState(80.0, new \DateTimeImmutable('2027-01-01'), $today));
	}

	public function testPartnerPanelStateRenewalRiskOnlyNearExpiry(): void
	{
		$today = new \DateTimeImmutable('2026-07-25');
		// AC-9.2: 30 % used but 120 days left → on track, not renewal risk.
		$this->assertSame('on_track', $this->quota->partnerPanelState(30.0, $today->modify('+120 days'), $today));
		$this->assertSame('renewal_risk', $this->quota->partnerPanelState(30.0, $today->modify('+90 days'), $today));
		$this->assertSame('on_track', $this->quota->partnerPanelState(30.0, null, $today));
		$this->assertSame('on_track', $this->quota->partnerPanelState(65.0, $today->modify('+10 days'), $today));
	}

	public function testHoursEditableWithinSevenDays(): void
	{
		$entry = new \OCA\CustomerCheck\Db\HoursEntry();
		$entry->setCreatedAt(new \DateTime('2026-07-08 12:00:00'));
		$this->quota->assertEntryEditable($entry, new \DateTime('2026-07-10 12:00:00'));
		$this->addToAssertionCount(1);
	}

	// ── SU-FM-09 capacity meter ──────────────────────────────────────────

	public function testCapacityMeter119hNoWarning(): void
	{
		$m = QuotaService::partnerCapacityMeter([
			['quotaMinutes' => 119 * 60, 'productCode' => 'CP-STD-Y1'],
		]);
		$this->assertSame(119.0, $m['soldHours']);
		$this->assertFalse($m['overCap']);
		$this->assertSame(0, $m['premiumCount']);
	}

	public function testCapacityMeter121hOverCap(): void
	{
		$m = QuotaService::partnerCapacityMeter([
			['quotaMinutes' => 121 * 60, 'productCode' => 'CP-STD-Y1'],
		]);
		$this->assertSame(121.0, $m['soldHours']);
		$this->assertTrue($m['overCap']);
	}

	public function testCapacityMeterPremiumCap(): void
	{
		$entries = [];
		for ($i = 0; $i < 4; $i++) {
			$entries[] = ['quotaMinutes' => 60, 'productCode' => 'CP-PREM-Y1'];
		}
		$m = QuotaService::partnerCapacityMeter($entries);
		$this->assertSame(4, $m['premiumCount']);
		$this->assertTrue($m['overCap']);
		// marker in notes also counts; unmarked does not
		$m2 = QuotaService::partnerCapacityMeter([
			['quotaMinutes' => 60, 'productCode' => 'custom', 'notes' => 'Deal marked CP-PREM at signing'],
			['quotaMinutes' => 60, 'productCode' => 'custom', 'label' => 'Partner Standard'],
		]);
		$this->assertSame(1, $m2['premiumCount']);
	}

	public function testCapacityMeterAnnualisesLongTerms(): void
	{
		// 80h over a 730-day term → ~40h/year (RO-FM-01 rule, term >400d).
		$m = QuotaService::partnerCapacityMeter([
			['quotaMinutes' => 80 * 60, 'productCode' => 'CP-STD-Y2', 'startsYmd' => '2026-01-01', 'validYmd' => '2027-12-31'],
		]);
		$this->assertEqualsWithDelta(40.1, $m['soldHours'], 0.2);
		$this->assertFalse($m['overCap']);
	}

	public function testCapacityMeterEmpty(): void
	{
		$m = QuotaService::partnerCapacityMeter([]);
		$this->assertSame(0.0, $m['soldHours']);
		$this->assertFalse($m['overCap']);
	}
}
