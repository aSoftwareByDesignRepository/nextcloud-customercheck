<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * RO-FM-02/06/09 — rendered Money revenue sections (AC-2.5, AC-9.3).
 * Renders templates/common/money-revenue.php with stub l10n/url helpers
 * (pattern of CrmCompanyLinkPartialTest).
 */
final class MoneyRevenuePageContractTest extends TestCase
{
	private function renderRevenue(array $params): string
	{
		require_once __DIR__ . '/Support/template_stubs.php';

		$l = new class {
			/** @param list<mixed> $parameters */
			public function t(string $text, array $parameters = []): string
			{
				return $parameters === [] ? $text : vsprintf($text, array_values($parameters));
			}

			/** @param list<mixed> $parameters */
			public function n(string $singular, string $plural, int $count, array $parameters = []): string
			{
				$form = $count === 1 ? $singular : $plural;

				return $parameters === [] ? $form : vsprintf($form, array_values($parameters));
			}
		};
		$urlGenerator = new class {
			public function linkToRoute(string $route, array $params = []): string
			{
				$id = (int)($params['id'] ?? 0);

				return $id > 0
					? '/index.php/apps/customercheck/companies/' . $id
					: '/index.php/apps/customercheck/agreements';
			}
		};
		$labels = null;
		$_ = $params;

		ob_start();
		include dirname(__DIR__, 2) . '/templates/common/money-revenue.php';

		return (string)ob_get_clean();
	}

	/** @return array<string, mixed> */
	private function fullRevenue(): array
	{
		return [
			'totals' => [
				'arrCents' => 120000,
				'started12mCents' => 240000,
				'started12mRecurringCents' => 200000,
				'started12mOnetimeCents' => 40000,
				'renewals90dCents' => 30000,
				'expiredNotRenewed90dCents' => 5000,
				'expiredNotRenewed90dCount' => 1,
				'activeCustomers' => 4,
			],
			'products' => [[
				'productCode' => 'cp-std',
				'productLabel' => 'Standard package',
				'arrCents' => 120000,
				'sharePercent' => 100.0,
				'activeAgreements' => 4,
				'customers' => 4,
				'arpuCents' => 30000,
				'started12mCents' => 240000,
				'renewals90dCents' => 30000,
			]],
			'expiring90' => [[
				'companyId' => 9, 'companyName' => 'Acme',
				'productCode' => 'cp-std', 'productLabel' => 'Standard package',
				'amountCents' => 30000, 'validUntilYmd' => '2026-08-23', 'daysUntil' => 29,
			]],
			'expiredNotRenewed' => [[
				'companyId' => 9, 'companyName' => 'Acme',
				'productCode' => 'cp-std', 'productLabel' => 'Standard package',
				'amountCents' => 5000, 'validUntilYmd' => '2026-07-24', 'daysUntil' => -1,
			]],
			'meta' => [
				'activeAgreements' => 4,
				'renewals90Count' => 1,
				'expiring90Count' => 1,
				'agreementCount' => 5,
				'annualisationAssumedCount' => 2,
				'truncated' => true,
			],
		];
	}

	public function testRendersTilesTableDrilldownsFunnelAndPartner(): void
	{
		$html = $this->renderRevenue([
			'revenue' => $this->fullRevenue(),
			'funnel' => [
				'wonCount' => 3, 'lostCount' => 1, 'closedCount' => 4, 'openCount' => 2,
				'winRatePercent' => 75.0, 'wonCents' => 60000, 'lostCents' => 40000,
				'byLostReason' => ['price' => ['label' => 'Price', 'count' => 1, 'cents' => 40000]],
				'byLeadSource' => ['website' => ['label' => 'Website', 'won' => 2, 'lost' => 0]],
				'openByStage' => ['quoted' => ['count' => 1, 'cents' => 7000]],
			],
			'partnerRows' => [[
				'companyId' => 9, 'companyName' => 'Acme',
				'productCode' => 'partner', 'productLabel' => 'Partner',
				'percent' => 85.0, 'validUntilYmd' => '2027-01-01', 'state' => 'upgrade',
			]],
			'partnerTotal' => 1,
		]);

		// AC-2.5: teacher line, tiles, truncation + assumption honesty lines.
		$this->assertStringContainsString('Recurring revenue from active agreements', $html);
		$this->assertStringContainsString('Recurring revenue (ARR)', $html);
		$this->assertStringContainsString('1,200.00', $html);
		$this->assertStringContainsString('crm-stat-tile--warning', $html);
		$this->assertStringContainsString('Expired, not renewed (90 days)', $html);
		$this->assertStringContainsString('Figures based on first 5,000 agreements.', $html);
		$this->assertStringContainsString('annual amount as an assumption (2 agreements)', $html);
		// Per-product table + drilldowns with company links.
		$this->assertStringContainsString('Revenue by product', $html);
		$this->assertStringContainsString('Standard package', $html);
		$this->assertStringContainsString('Expires in the next 90 days', $html);
		$this->assertStringContainsString('Expired in the last 90 days, not renewed', $html);
		$this->assertStringContainsString('/index.php/apps/customercheck/companies/9', $html);
		// Funnel card.
		$this->assertStringContainsString('Pipeline', $html);
		$this->assertStringContainsString('75.0 %', $html);
		$this->assertStringContainsString('Lost reasons', $html);
		// Partner panel (AC-9.1 surface).
		$this->assertStringContainsString('Partner packages', $html);
		$this->assertStringContainsString('Upgrade conversation', $html);
	}

	public function testEmptyBookHidesWarningFunnelAndPartnerSections(): void
	{
		$html = $this->renderRevenue([
			'revenue' => [
				'totals' => [
					'arrCents' => 0, 'started12mCents' => 0,
					'started12mRecurringCents' => 0, 'started12mOnetimeCents' => 0,
					'renewals90dCents' => 0,
					'expiredNotRenewed90dCents' => 0, 'expiredNotRenewed90dCount' => 0,
					'activeCustomers' => 0,
				],
				'products' => [],
				'expiring90' => [],
				'expiredNotRenewed' => [],
				'meta' => [
					'activeAgreements' => 0, 'renewals90Count' => 0,
					'expiring90Count' => 0, 'agreementCount' => 0,
					'annualisationAssumedCount' => 0, 'truncated' => false,
				],
			],
			'funnel' => null,
			'partnerRows' => [],
			'partnerTotal' => 0,
		]);

		// Empty-book line + CTA (AC-2.5), warning tile only when > 0.
		$this->assertStringContainsString('No agreements yet', $html);
		$this->assertStringContainsString('Open agreements', $html);
		$this->assertStringNotContainsString('crm-stat-tile--warning', $html);
		$this->assertStringNotContainsString('Figures based on first 5,000', $html);
		// AC-9.3: no partners → partner section absent. Funnel null → absent.
		$this->assertStringNotContainsString('Partner packages', $html);
		$this->assertStringNotContainsString('Pipeline', $html);
	}

	public function testFunnelNullWinRateRendersDash(): void
	{
		$revenue = $this->fullRevenue();
		$html = $this->renderRevenue([
			'revenue' => $revenue,
			'funnel' => [
				'wonCount' => 0, 'lostCount' => 0, 'closedCount' => 0, 'openCount' => 1,
				'winRatePercent' => null, 'wonCents' => 0, 'lostCents' => 0,
				'byLostReason' => [], 'byLeadSource' => [],
				'openByStage' => ['lead' => ['count' => 1, 'cents' => 5000]],
			],
			'partnerRows' => [],
			'partnerTotal' => 0,
		]);

		// AC-6.2 UI half: never 0 %, render em dash.
		$this->assertStringContainsString('Win rate —', $html);
		$this->assertStringContainsString('Open pipeline by stage', $html);
	}

	public function testMoneyTemplateIncludesRevenueOnlyOnFullPage(): void
	{
		$money = (string)file_get_contents(dirname(__DIR__, 2) . '/templates/money.php');
		// AC-2.5: revenue sections stay out of the live-filter fragment.
		$this->assertStringContainsString("if (!\$crmListFragment)", $money);
		$this->assertStringContainsString('common/money-revenue.php', $money);
		// Existing invoice buckets unchanged (spot pins).
		$this->assertStringContainsString('crm-money-results', $money);
	}
}
