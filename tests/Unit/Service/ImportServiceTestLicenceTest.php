<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Agreement;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\ImportJobMapper;
use OCA\CustomerCheck\Db\PersonMapper;
use OCA\CustomerCheck\Service\AgreementService;
use OCA\CustomerCheck\Service\AgreementStatusService;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\FacadeProbeService;
use OCA\CustomerCheck\Service\ImportMatcher;
use OCA\CustomerCheck\Service\ImportService;
use OCA\CustomerCheck\Service\ProductCodeRegistry;
use OCA\CustomerCheck\Service\RevenueLogic;
use OCA\CustomerCheck\Service\TimelineService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * FM-03 test-licence marking + filter gate + backfill idempotency.
 */
class ImportServiceTestLicenceTest extends TestCase
{
	private function codes(): ProductCodeRegistry
	{
		$codes = $this->createMock(ProductCodeRegistry::class);
		$codes->method('isAllowed')->willReturnCallback(
			static fn (string $c): bool => in_array($c, Constants::PRODUCT_CODES, true),
		);
		$codes->method('kindFor')->willReturnCallback(
			static fn (string $c): string => Constants::PRODUCT_CODE_KINDS[$c] ?? 'onetime',
		);
		return $codes;
	}

	private function service(
		?FacadeProbeService $facades = null,
		?AgreementMapper $agreements = null,
		?ImportMatcher $matcher = null,
		?IConfig $config = null,
	): ImportService {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-01-01'));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn ($s) => $s);
		if ($matcher === null) {
			$matcher = $this->createMock(ImportMatcher::class);
			$matcher->method('match')->willReturn(['action' => 'create', 'companyId' => null, 'suggestedSlug' => 'demo-co']);
		}
		return new ImportService(
			$matcher,
			$this->createMock(CompanyService::class),
			$this->createMock(AgreementService::class),
			$agreements ?? $this->createMock(AgreementMapper::class),
			$this->createMock(PersonMapper::class),
			$this->createMock(AgreementStatusService::class),
			$this->createMock(TimelineService::class),
			$this->createMock(ImportJobMapper::class),
			$facades ?? $this->createMock(FacadeProbeService::class),
			$this->codes(),
			$this->createMock(IDBConnection::class),
			$time,
			$l10n,
			null,
			null,
			$config,
		);
	}

	/** @return array<string,mixed> */
	private function testRow(array $overrides = []): array
	{
		return array_merge([
			'salesLogId' => 77,
			'customerId' => 'demo-co',
			'companyName' => 'Demo Co',
			'contactEmail' => 'owner@demo-co.test',
			'product' => 'azc',
			'validUntil' => '2027-01-01',
			'amountEur' => 0,
			'isTest' => true,
		], $overrides);
	}

	public function testPlanAgreementsMarksTestLicence(): void
	{
		// AC-3.1: label prefixed, notes contain the marker line.
		$plan = $this->service()->planAgreements($this->testRow(), 'sales_log');
		$input = $plan[0]['input'];
		$this->assertStringStartsWith('Demo · ', (string)$input['label']);
		$this->assertSame('test-license', trim((string)$input['notes']));
		$this->assertSame(0, (int)$input['amountCents']);
	}

	public function testPlanAgreementsNonTestRowByteIdentical(): void
	{
		// AC-3.4: isTest=false → no prefix, no marker.
		$plan = $this->service()->planAgreements(
			$this->testRow(['isTest' => false, 'amountEur' => 99.5, 'notes' => 'hello']),
			'sales_log',
		);
		$input = $plan[0]['input'];
		$this->assertStringNotContainsString('Demo · ', (string)$input['label']);
		$this->assertSame('hello', (string)$input['notes']);
		$this->assertSame(9950, (int)$input['amountCents']);
	}

	public function testScanGatesTestRowWithoutContactEmail(): void
	{
		// AC-3.2: no contactEmail → needs_decision (existing anomaly flow on apply).
		$scan = $this->service()->scan([
			'source' => 'sales_log',
			'workspaceId' => 7,
			'rows' => [$this->testRow(['contactEmail' => '', 'email' => ''])],
		]);
		$this->assertSame('needs_decision', $scan['proposals'][0]['action']);
		$this->assertSame('test_license_no_contact_email', $scan['proposals'][0]['skipReason']);
		$this->assertSame(1, $scan['meta']['needsDecision']);
	}

	public function testScanAllowsTestRowWithContactEmailAndMarksPlan(): void
	{
		$scan = $this->service()->scan([
			'source' => 'sales_log',
			'workspaceId' => 7,
			'rows' => [$this->testRow()],
		]);
		$this->assertSame('create', $scan['proposals'][0]['action']);
		$this->assertStringStartsWith('Demo · ', (string)$scan['proposals'][0]['agreementPlan'][0]['input']['label']);
	}

	public function testScanGatesExcludedTestRow(): void
	{
		// OP-Q4 exclusion list: internal QA domain never auto-applies.
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('["qa.internal"]');
		$scan = $this->service(null, null, null, $config)->scan([
			'source' => 'sales_log',
			'workspaceId' => 7,
			'rows' => [$this->testRow(['contactEmail' => 'seed@qa.internal'])],
		]);
		$this->assertSame('needs_decision', $scan['proposals'][0]['action']);
		$this->assertSame('test_license_excluded', $scan['proposals'][0]['skipReason']);
	}

	public function testMarkTestLicencesIsIdempotentAndDryRunWritesNothing(): void
	{
		// AC-3.3: backfill twice → prefix/marker exactly once.
		$agreement = new Agreement();
		$agreement->setId(55);
		$agreement->setLabel('Demo Co azc');
		$agreement->setNotes(null);
		$agreement->setSalesLogId(77);

		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('listSalesLogRows')->willReturn([$this->testRow()]);

		$agreements = $this->createMock(AgreementMapper::class);
		$agreements->method('findBySalesLogId')->willReturn($agreement);
		$agreements->method('update')->willReturnCallback(static fn (Agreement $a): Agreement => $a);

		$svc = $this->service($facades, $agreements);

		$dry = $svc->markTestLicences(false);
		$this->assertSame(1, $dry['wouldMark']);
		$this->assertSame('Demo Co azc', (string)$agreement->getLabel(), 'dry-run must not write');

		$first = $svc->markTestLicences(true);
		$this->assertSame(1, $first['marked']);
		$this->assertStringStartsWith('Demo · ', (string)$agreement->getLabel());
		$this->assertSame('test-license', trim((string)$agreement->getNotes()));

		$second = $svc->markTestLicences(true);
		$this->assertSame(0, $second['marked']);
		$this->assertSame(1, $second['alreadyMarked']);
		$this->assertSame(1, substr_count((string)$agreement->getLabel(), 'Demo · '));
		$this->assertSame(1, substr_count((string)$agreement->getNotes(), 'test-license'));
	}

	public function testMarkTestLicencesAbortsOnEmptyFacade(): void
	{
		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('listSalesLogRows')->willReturn([]);
		$result = $this->service($facades)->markTestLicences(false);
		$this->assertTrue($result['aborted']);
		$this->assertSame(0, $result['facadeRows']);
	}

	public function testZeroTestAgreementContributesNothingToRenewals(): void
	{
		// AC-3.5: €0 test agreement is renewal-ineligible (existing RevenueLogic rule).
		$row = [
			'kind' => 'license',
			'amountCents' => 0,
			'label' => 'Demo · Demo Co azc',
			'notes' => 'test-license',
			'status' => 'active',
			'startsAt' => '2026-01-01',
			'validUntil' => '2027-01-01',
			'supersededBy' => null,
		];
		$this->assertFalse(RevenueLogic::isRenewalEligible($row, new \DateTime('2026-12-11')));
		// Even with a positive amount a marked test row stays out of renewals.
		$row['amountCents'] = 12000;
		$this->assertFalse(RevenueLogic::isRenewalEligible($row, new \DateTime('2026-12-11')));
	}
}
