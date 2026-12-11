<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Db\Agreement;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\Deal;
use OCA\CustomerCheck\Db\DealChecklistItem;
use OCA\CustomerCheck\Db\DealChecklistItemMapper;
use OCA\CustomerCheck\Exception\AccessDeniedException;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\DealChecklistService;
use OCA\CustomerCheck\Service\DealFulfilmentService;
use OCA\CustomerCheck\Service\FacadeProbeService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * SU-FM-04: won-deal fulfilment items (humanOnly, muted links, idempotent)
 * + the AC-4.5 agent fence helper.
 */
final class DealFulfilmentServiceTest extends TestCase
{
	/** @var list<DealChecklistItem> */
	private array $inserted = [];

	private function agreement(int $id, string $code, int $cents, string $status = 'draft'): Agreement
	{
		$a = new Agreement();
		$a->setId($id);
		$a->setCompanyId(31);
		$a->setProductCode($code);
		$a->setAmountCents($cents);
		$a->setStatus($status);
		return $a;
	}

	private function deal(?int $agreementId = null): Deal
	{
		$d = new Deal();
		$d->setId(77);
		$d->setCompanyId(31);
		$d->setAgreementId($agreementId);
		return $d;
	}

	private function service(array $companyAgreements, bool $licenseOps = true, bool $invoiceCheck = true, array $existingItems = []): DealFulfilmentService
	{
		$this->inserted = [];

		$items = $this->createMock(DealChecklistItemMapper::class);
		$items->method('findByDeal')->willReturn($existingItems);
		$items->method('maxSortOrder')->willReturn(3);
		$items->method('insert')->willReturnCallback(function (DealChecklistItem $i) {
			$i->setId(100 + count($this->inserted));
			$this->inserted[] = $i;
			return $i;
		});

		$agreements = $this->createMock(AgreementMapper::class);
		$agreements->method('findByCompany')->willReturn($companyAgreements);
		$linked = $companyAgreements[0] ?? null;
		$agreements->method('findById')->willReturnCallback(static function () use ($linked) {
			if ($linked === null) {
				throw new \OCP\AppFramework\Db\DoesNotExistException('nope');
			}
			return $linked;
		});

		$company = new Company();
		$company->setId(31);
		$company->setName('Acme GmbH');
		$company->setSlug('acme-gmbh');
		$company->setWorkspaceId(7);
		$companies = $this->createMock(CompanyService::class);
		$companies->method('get')->willReturn($company);

		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('sbdlicenseopsAvailable')->willReturn($licenseOps);
		$facades->method('invoicecheckAvailable')->willReturn($invoiceCheck);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params = []): string => 'https://nc.test/' . $route . ($params !== [] ? '?' . http_build_query($params) : '')
		);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-11 12:00:00'));

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static function ($s, $params = []) {
			if (!is_string($s)) {
				return 'x';
			}
			if (is_array($params) && $params !== []) {
				try {
					return vsprintf($s, $params);
				} catch (\Throwable) {
					return $s;
				}
			}
			return $s;
		});

		return new DealFulfilmentService($items, $agreements, $companies, $facades, $urls, $time, $l10n);
	}

	public function testTwoLinesCreateFiveHumanOnlyItemsWithCodeAndAmount(): void
	{
		$svc = $this->service([
			$this->agreement(1, 'AZC-20', 119000),
			$this->agreement(2, 'CP-STD', 52000),
		]);

		$created = $svc->createForWonDeal($this->deal());

		self::assertSame(5, $created);
		self::assertCount(5, $this->inserted);
		foreach ($this->inserted as $item) {
			self::assertSame(1, (int)$item->getHumanOnly(), 'fulfilment items are humanOnly');
			self::assertSame(DealFulfilmentService::ACTOR, $item->getCreatedBy());
			self::assertSame(7, (int)$item->getWorkspaceId());
		}
		$titles = array_map(static fn (DealChecklistItem $i): string => (string)$i->getTitle(), $this->inserted);
		self::assertStringContainsString('AZC-20', $titles[0]);
		self::assertStringContainsString('€1.190,00', $titles[0]);
		self::assertStringContainsString('AZC-20', $titles[1]);
		self::assertStringContainsString('CP-STD', $titles[2]);
		self::assertStringContainsString('€520,00', $titles[2]);
		self::assertStringContainsString('Send key + invoice to customer', $titles[4]);
	}

	public function testSiblingAbsentRendersMutedTextWithoutLinks(): void
	{
		$svc = $this->service([
			$this->agreement(1, 'AZC-20', 119000),
		], licenseOps: false, invoiceCheck: false);

		$created = $svc->createForWonDeal($this->deal());

		self::assertSame(3, $created);
		self::assertStringContainsString('LicenseOps unavailable on this instance', (string)$this->inserted[0]->getTitle());
		self::assertStringContainsString('InvoiceCheck unavailable on this instance', (string)$this->inserted[1]->getTitle());
		self::assertStringNotContainsString('https://', (string)$this->inserted[0]->getTitle());
	}

	public function testSecondCallIsIdempotentNoSecondSet(): void
	{
		$existing = new DealChecklistItem();
		$existing->setId(55);
		$existing->setCreatedBy(DealFulfilmentService::ACTOR);
		$svc = $this->service([
			$this->agreement(1, 'AZC-20', 119000),
		], existingItems: [$existing]);

		self::assertSame(0, $svc->createForWonDeal($this->deal()));
		self::assertSame([], $this->inserted);
	}

	public function testNoAgreementLinesCreatesNothing(): void
	{
		$svc = $this->service([]);
		self::assertSame(0, $svc->createForWonDeal($this->deal()));
		self::assertSame([], $this->inserted);
	}

	public function testActiveNonDraftCompanyAgreementsAreNotLines(): void
	{
		$svc = $this->service([
			$this->agreement(1, 'AZC-20', 119000, 'active'),
		]);
		self::assertSame(0, $svc->createForWonDeal($this->deal()));
	}

	public function testLinkedAgreementCountsEvenWhenNotDraft(): void
	{
		$linked = $this->agreement(9, 'AZC-5', 30000, 'active');
		$svc = $this->service([$linked]);

		self::assertSame(3, $svc->createForWonDeal($this->deal(agreementId: 9)));
		self::assertStringContainsString('AZC-5', (string)$this->inserted[0]->getTitle());
	}

	public function testAgentFenceRefusesHumanOnlyForAgentsOnly(): void
	{
		$item = new DealChecklistItem();
		$item->setHumanOnly(1);

		// Agent → refused (AC-4.5).
		try {
			DealChecklistService::assertAgentMayCompleteItem($item, true);
			self::fail('expected AccessDeniedException');
		} catch (AccessDeniedException) {
			self::assertTrue(true);
		}

		// Web session → allowed. Agent on a normal item → allowed.
		DealChecklistService::assertAgentMayCompleteItem($item, false);
		$normal = new DealChecklistItem();
		$normal->setHumanOnly(0);
		DealChecklistService::assertAgentMayCompleteItem($normal, true);
		self::assertTrue(true);
	}
}
