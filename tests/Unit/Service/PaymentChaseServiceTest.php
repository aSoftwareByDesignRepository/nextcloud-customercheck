<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\Agreement;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\Deal;
use OCA\CustomerCheck\Db\DealChecklistItem;
use OCA\CustomerCheck\Db\DealChecklistItemMapper;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\FacadeProbeService;
use OCA\CustomerCheck\Service\MoneyService;
use OCA\CustomerCheck\Service\PaymentChaseService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * SU-FM-07: AC-7.1 step ladder (2 priors → step 3; 3 priors → stop),
 * AC-7.2 renewal link carries `renew=<salesLogId>` (chain-head resolution
 * is LicenseOps-side), AC-7.3 cross-app send fence over CUC lib.
 */
final class PaymentChaseServiceTest extends TestCase
{
	/** @var list<Activity> */ private array $insertedActivities = [];
	/** @var list<DealChecklistItem> */ private array $insertedItems = [];

	/** @param array<int,array{done:int,open:int}> $counts */
	private function service(array $counts, array $overdueRows): PaymentChaseService
	{
		$this->insertedActivities = [];
		$this->insertedItems = [];

		$money = $this->createMock(MoneyService::class);
		$money->method('overview')->willReturn(['groups' => ['overdue' => $overdueRows]]);

		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('countPaymentReminders')->willReturnCallback(
			static fn (int $companyId, bool $doneOnly): int => $counts[$companyId][$doneOnly ? 'done' : 'open'] ?? 0
		);
		$activities->method('insert')->willReturnCallback(function (Activity $a) {
			$a->setId(900 + count($this->insertedActivities));
			$this->insertedActivities[] = $a;
			return $a;
		});

		$agreements = $this->createMock(AgreementMapper::class);
		$agreement = new Agreement();
		$agreement->setId(9);
		$agreement->setCompanyId(31);
		$agreement->setProductCode('AZC-20');
		$agreement->setAmountCents(119000);
		$agreement->setSalesLogId(4242);
		$agreements->method('findById')->willReturn($agreement);

		$deals = $this->createMock(DealMapper::class);
		$deal = new Deal();
		$deal->setId(77);
		$deal->setCompanyId(31);
		$deal->setAgreementId(9);
		$deals->method('findByCompany')->willReturn([$deal]);

		$items = $this->createMock(DealChecklistItemMapper::class);
		$items->method('maxSortOrder')->willReturn(0);
		$items->method('insert')->willReturnCallback(function (DealChecklistItem $i) {
			$i->setId(500 + count($this->insertedItems));
			$this->insertedItems[] = $i;
			return $i;
		});

		$company = new Company();
		$company->setId(31);
		$company->setName('Acme GmbH');
		$company->setWorkspaceId(7);
		$company->setPcCustomerId(55);
		$companies = $this->createMock(CompanyService::class);
		$companies->method('get')->willReturn($company);

		$facades = $this->createMock(FacadeProbeService::class);
		$facades->method('mailComposeUrl')->willReturn('https://nc.test/mail#compose?to=');
		$facades->method('sbdlicenseopsAvailable')->willReturn(true);
		$facades->method('invoicecheckAvailable')->willReturn(true);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params = []): string => 'https://nc.test/' . $route . ($params !== [] ? '?' . http_build_query($params) : '')
		);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-11 12:00:00'));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static function ($s, $params = []) {
			if (is_array($params) && $params !== []) {
				try { return vsprintf((string)$s, $params); } catch (\Throwable) { return (string)$s; }
			}
			return (string)$s;
		});
		$l10n->method('n')->willReturnCallback(static function ($singular, $plural, $count, $params = []) {
			$text = $count === 1 ? $singular : $plural;
			return is_array($params) && $params !== [] ? vsprintf((string)$text, $params) : (string)$text;
		});

		return new PaymentChaseService($money, $activities, $agreements, $deals, $items, $companies, $facades, $urls, $time, $l10n);
	}

	public function testStepLadderPure(): void
	{
		self::assertSame(1, PaymentChaseService::nextStep(0));
		self::assertSame(2, PaymentChaseService::nextStep(1));
		self::assertSame(3, PaymentChaseService::nextStep(2));
		self::assertNull(PaymentChaseService::nextStep(3));
	}

	public function testTwoPriorsPreparesStepThreeDraft(): void
	{
		$svc = $this->service([31 => ['done' => 2, 'open' => 0]], [
			['companyId' => 31, 'amountCents' => 50000],
			['companyId' => 31, 'amountCents' => 25000],
		]);
		$out = $svc->prepareForWorkspace(7, 'admin');

		self::assertSame(1, $out['prepared']);
		self::assertSame(3, $out['drafts'][0]['step']);
		self::assertCount(1, $this->insertedActivities);
		$draft = $this->insertedActivities[0];
		self::assertStringContainsString('[payment-reminder-draft step 3/3]', (string)$draft->getDetails());
		self::assertStringContainsString('Final reminder', (string)$draft->getDetails());
		self::assertStringContainsString('Overdue: €750,00 across 2 invoices.', (string)$draft->getDetails());
		self::assertStringNotContainsString('invoice(s)', (string)$draft->getDetails());
		self::assertStringContainsString('Prepare in Mail:', (string)$draft->getDetails());
		self::assertStringContainsString('step 3 of 3', (string)$draft->getTitle());
	}

	public function testThreePriorsStopsAutomation(): void
	{
		$svc = $this->service([31 => ['done' => 3, 'open' => 0]], [
			['companyId' => 31, 'amountCents' => 50000],
		]);
		$out = $svc->prepareForWorkspace(7, 'admin');
		self::assertSame(0, $out['prepared']);
		self::assertSame(1, $out['stoppedAtCap']);
		self::assertSame([], $this->insertedActivities);
	}

	public function testOpenDraftSkipsRepreparation(): void
	{
		$svc = $this->service([31 => ['done' => 0, 'open' => 1]], [
			['companyId' => 31, 'amountCents' => 50000],
		]);
		$out = $svc->prepareForWorkspace(7, 'admin');
		self::assertSame(1, $out['skippedOpen']);
		self::assertSame([], $this->insertedActivities);
	}

	public function testRenewalPrepCarriesSalesLogChainLinkAndHumanOnlyItem(): void
	{
		$svc = $this->service([], []);
		$out = $svc->prepareRenewal(9, 'admin');

		self::assertStringContainsString('renew=4242', (string)$out['licenseOpsUrl']);
		self::assertStringContainsString('sbdlicenseops.generator#index', (string)$out['licenseOpsUrl']);
		self::assertNotNull($out['checklistItemId']);
		self::assertCount(1, $this->insertedItems);
		self::assertSame(1, (int)$this->insertedItems[0]->getHumanOnly());
		self::assertStringContainsString('AZC-20', (string)$this->insertedItems[0]->getTitle());
		self::assertStringContainsString('Renew licence key: https://', (string)$this->insertedActivities[0]->getDetails());
	}

	/** AC-7.3: zero sibling send/finalize/create-invoice references in CUC lib. */
	public function testCucLibContainsZeroSiblingSendReferences(): void
	{
		$needles = ['ic_' . 'send_', 'ic_' . 'finalize_invoice', 'ic_' . 'create_invoice'];
		$lib = dirname(__DIR__, 3) . '/lib';
		$hits = [];
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($lib));
		foreach ($it as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}
			$code = (string)file_get_contents($file->getPathname());
			foreach ($needles as $needle) {
				if (str_contains($code, $needle)) {
					$hits[] = $file->getPathname() . ' :: ' . $needle;
				}
			}
		}
		self::assertSame([], $hits, 'CUC lib must never reference sibling send tools');
	}
}
