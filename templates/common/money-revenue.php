<?php
/**
 * Money page revenue sections (RO-FM-02/03/06/09) — rendered above the
 * invoice buckets, full page only (never in the live-filter fragment).
 *
 * Variables (from templates/money.php scope):
 * - array|null $revenue   MoneyService::revenueSummary() payload
 * - array|null $funnel    PulseService::funnel() payload
 * - list<array> $partnerRows / int $partnerTotal  RO-FM-09 panel rows
 * - \OCP\IL10N $l, \OCP\IURLGenerator $urlGenerator,
 *   \OCA\CustomerCheck\Service\DisplayLabelService|null $labels
 */
$crmRevenue = is_array($_['revenue'] ?? null) ? $_['revenue'] : null;
$crmFunnel = is_array($_['funnel'] ?? null) ? $_['funnel'] : null;
$crmPartnerRows = is_array($_['partnerRows'] ?? null) ? $_['partnerRows'] : [];
$crmPartnerTotal = (int)($_['partnerTotal'] ?? count($crmPartnerRows));
$crmFmt = static fn (int $cents): string => number_format($cents / 100, 2);
if ($crmRevenue !== null):
	$crmTotals = $crmRevenue['totals'] ?? [];
	$crmProducts = $crmRevenue['products'] ?? [];
	$crmMeta = $crmRevenue['meta'] ?? [];
?>
	<section aria-label="<?php p($l->t('Revenue overview')); ?>">
		<p class="crm-muted"><?php p($l->t('Recurring revenue from active agreements, and what starts or renews soon. Invoice states below stay as they are.')); ?></p>
		<div class="crm-stat-strip" role="list">
			<article class="crm-stat-tile crm-stat-tile--primary" role="listitem">
				<span class="crm-stat-tile__label"><?php p($l->t('Recurring revenue (ARR)')); ?></span>
				<span class="crm-stat-tile__value"><?php p($crmFmt((int)($crmTotals['arrCents'] ?? 0))); ?> €</span>
				<span class="crm-stat-tile__meta"><?php p($l->t('%1$d active agreements · %2$d customers', [(int)($crmMeta['activeAgreements'] ?? 0), (int)($crmTotals['activeCustomers'] ?? 0)])); ?></span>
			</article>
			<article class="crm-stat-tile crm-stat-tile--success" role="listitem">
				<span class="crm-stat-tile__label"><?php p($l->t('Started last 12 months')); ?></span>
				<span class="crm-stat-tile__value"><?php p($crmFmt((int)($crmTotals['started12mCents'] ?? 0))); ?> €</span>
				<span class="crm-stat-tile__meta"><?php p($l->t('Recurring %1$s € · One-time %2$s €', [$crmFmt((int)($crmTotals['started12mRecurringCents'] ?? 0)), $crmFmt((int)($crmTotals['started12mOnetimeCents'] ?? 0))])); ?></span>
			</article>
			<article class="crm-stat-tile crm-stat-tile--neutral" role="listitem">
				<span class="crm-stat-tile__label"><?php p($l->t('Renewals next 90 days')); ?></span>
				<span class="crm-stat-tile__value"><?php p($crmFmt((int)($crmTotals['renewals90dCents'] ?? 0))); ?> €</span>
				<span class="crm-stat-tile__meta"><?php
					$crmRenewalCount = (int)($crmMeta['renewals90Count'] ?? 0);
					p($l->n('%d agreement renews in the next 90 days', '%d agreements renew in the next 90 days', $crmRenewalCount, [$crmRenewalCount]));
				?></span>
			</article>
			<?php if ((int)($crmTotals['expiredNotRenewed90dCount'] ?? 0) > 0): ?>
			<article class="crm-stat-tile crm-stat-tile--warning" role="listitem">
				<span class="crm-stat-tile__label"><?php p($l->t('Expired, not renewed (90 days)')); ?></span>
				<span class="crm-stat-tile__value"><?php p($crmFmt((int)($crmTotals['expiredNotRenewed90dCents'] ?? 0))); ?> €</span>
				<span class="crm-stat-tile__meta"><?php p($l->t('View the list below')); ?></span>
			</article>
			<?php endif; ?>
		</div>
		<?php if (!empty($crmMeta['truncated'])): ?>
			<p class="crm-muted" role="note"><?php p($l->t('Figures based on first 5,000 agreements.')); ?></p>
		<?php endif; ?>
		<?php if ((int)($crmMeta['annualisationAssumedCount'] ?? 0) > 0): ?>
			<p class="crm-muted" role="note"><?php p($l->t('Some figures use the annual amount as an assumption (%d agreements).', [(int)$crmMeta['annualisationAssumedCount']])); ?></p>
		<?php endif; ?>
		<?php if ((int)($crmMeta['agreementCount'] ?? 0) === 0): ?>
			<div class="crm-empty-state" role="status">
				<p class="crm-empty-state__text"><?php p($l->t('No agreements yet — revenue figures start once the first agreement is active.')); ?></p>
				<div class="crm-empty-state__actions">
					<a class="crm-btn crm-btn--secondary" href="<?php p($urlGenerator->linkToRoute('customercheck.page.agreements')); ?>"><?php p($l->t('Open agreements')); ?></a>
				</div>
			</div>
		<?php endif; ?>
	</section>

	<?php if ($crmProducts !== []): ?>
	<section class="crm-card">
		<header class="crm-card__header">
			<div class="crm-card__header-text">
				<h2 class="crm-card__title"><?php p($l->t('Revenue by product')); ?></h2>
			</div>
		</header>
		<div class="crm-card__body">
			<div class="table-container crm-table--responsive" role="region" tabindex="0" aria-label="<?php p($l->t('Revenue by product')); ?>">
				<table class="table table--hover crm-table--responsive">
					<thead><tr>
						<th scope="col"><?php p($l->t('Product')); ?></th>
						<th scope="col"><?php p($l->t('ARR')); ?></th>
						<th scope="col"><?php p($l->t('Share')); ?></th>
						<th scope="col"><?php p($l->t('Active')); ?></th>
						<th scope="col"><?php p($l->t('Customers')); ?></th>
						<th scope="col"><?php p($l->t('Per customer')); ?></th>
						<th scope="col"><?php p($l->t('Started 12 mo')); ?></th>
						<th scope="col"><?php p($l->t('Renewals 90 d')); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ($crmProducts as $crmProduct): ?>
						<tr>
							<td data-label="<?php p($l->t('Product')); ?>"><?php p((string)($crmProduct['productLabel'] ?? $crmProduct['productCode'] ?? '')); ?></td>
							<td data-label="<?php p($l->t('ARR')); ?>"><?php p($crmFmt((int)($crmProduct['arrCents'] ?? 0))); ?> €</td>
							<td data-label="<?php p($l->t('Share')); ?>"><?php p(number_format((float)($crmProduct['sharePercent'] ?? 0), 1)); ?> %</td>
							<td data-label="<?php p($l->t('Active')); ?>"><?php p((int)($crmProduct['activeAgreements'] ?? 0)); ?></td>
							<td data-label="<?php p($l->t('Customers')); ?>"><?php p((int)($crmProduct['customers'] ?? 0)); ?></td>
							<td data-label="<?php p($l->t('Per customer')); ?>"><?php p($crmFmt((int)($crmProduct['arpuCents'] ?? 0))); ?> €</td>
							<td data-label="<?php p($l->t('Started 12 mo')); ?>"><?php p($crmFmt((int)($crmProduct['started12mCents'] ?? 0))); ?> €</td>
							<td data-label="<?php p($l->t('Renewals 90 d')); ?>"><?php p($crmFmt((int)($crmProduct['renewals90dCents'] ?? 0))); ?> €</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
					<tfoot><tr>
						<th scope="row"><?php p($l->t('Total')); ?></th>
						<td><?php p($crmFmt((int)($crmTotals['arrCents'] ?? 0))); ?> €</td>
						<td><?php p(number_format((int)($crmTotals['arrCents'] ?? 0) > 0 ? 100.0 : 0.0, 1)); ?> %</td>
						<td><?php p((int)($crmMeta['activeAgreements'] ?? 0)); ?></td>
						<td><?php p((int)($crmTotals['activeCustomers'] ?? 0)); ?></td>
						<td>—</td>
						<td><?php p($crmFmt((int)($crmTotals['started12mCents'] ?? 0))); ?> €</td>
						<td><?php p($crmFmt((int)($crmTotals['renewals90dCents'] ?? 0))); ?> €</td>
					</tr></tfoot>
				</table>
			</div>
		</div>
	</section>
	<?php endif; ?>

	<?php foreach ([
		['list' => $crmRevenue['expiring90'] ?? [], 'title' => $l->t('Expires in the next 90 days'), 'count' => (int)($crmMeta['expiring90Count'] ?? 0), 'totalCents' => (int)($crmTotals['renewals90dCents'] ?? 0), 'expired' => false],
		['list' => $crmRevenue['expiredNotRenewed'] ?? [], 'title' => $l->t('Expired in the last 90 days, not renewed'), 'count' => (int)($crmTotals['expiredNotRenewed90dCount'] ?? 0), 'totalCents' => (int)($crmTotals['expiredNotRenewed90dCents'] ?? 0), 'expired' => true],
	] as $crmDrill): ?>
		<?php if ($crmDrill['list'] !== []): ?>
	<section class="crm-card">
		<header class="crm-card__header">
			<div class="crm-card__header-text">
				<h2 class="crm-card__title"><?php p($crmDrill['title']); ?></h2>
				<p class="crm-card__lead"><?php p($l->t('%1$d agreements · %2$s €', [$crmDrill['count'], $crmFmt($crmDrill['totalCents'])])); ?></p>
			</div>
		</header>
		<div class="crm-card__body">
			<div class="table-container crm-table--responsive" role="region" tabindex="0" aria-label="<?php p($crmDrill['title']); ?>">
				<table class="table table--hover crm-table--responsive">
					<thead><tr>
						<th scope="col"><?php p($l->t('Company')); ?></th>
						<th scope="col"><?php p($l->t('Product')); ?></th>
						<th scope="col"><?php p($l->t('Amount')); ?></th>
						<th scope="col"><?php p($l->t('Valid until')); ?></th>
						<th scope="col" class="crm-table-actions-col"><?php p($l->t('Actions')); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ($crmDrill['list'] as $crmRow): ?>
						<tr>
							<td data-label="<?php p($l->t('Company')); ?>"><?php
								$crmCompanyLinkId = (int)($crmRow['companyId'] ?? 0);
								$crmCompanyLinkLabel = (string)($crmRow['companyName'] ?? '');
								include __DIR__ . '/crm-company-link.php';
							?></td>
							<td data-label="<?php p($l->t('Product')); ?>"><?php p((string)($crmRow['productLabel'] ?? $crmRow['productCode'] ?? '')); ?></td>
							<td data-label="<?php p($l->t('Amount')); ?>"><?php p($crmFmt((int)($crmRow['amountCents'] ?? 0))); ?> €</td>
							<td data-label="<?php p($l->t('Valid until')); ?>"><?php
								p((string)($crmRow['validUntilYmd'] ?? ''));
								$crmDays = (int)($crmRow['daysUntil'] ?? 0);
								if (!$crmDrill['expired']) {
									p(' · ' . $l->n('in %d day', 'in %d days', $crmDays, [$crmDays]));
								} else {
									p(' · ' . $l->n('%d day ago', '%d days ago', abs($crmDays), [abs($crmDays)]));
								}
							?></td>
							<td data-label="<?php p($l->t('Actions')); ?>" class="actions-cell crm-table-actions-col">
								<div class="crm-table-actions">
									<?php
									$crmRowOpenHref = $urlGenerator->linkToRoute('customercheck.page.companyDetail', ['id' => (int)($crmRow['companyId'] ?? 0)]);
									$crmRowOpenLabel = $l->t('View');
									include __DIR__ . '/crm-row-open.php';
									?>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
	</section>
		<?php endif; ?>
	<?php endforeach; ?>
<?php endif; ?>

<?php if ($crmFunnel !== null && ((int)($crmFunnel['closedCount'] ?? 0) > 0 || (int)($crmFunnel['openCount'] ?? 0) > 0)): ?>
	<section class="crm-card">
		<header class="crm-card__header">
			<div class="crm-card__header-text">
				<h2 class="crm-card__title"><?php p($l->t('Pipeline & losses (12 months)')); ?></h2>
				<p class="crm-card__lead"><?php
					$crmWinRate = $crmFunnel['winRatePercent'] ?? null;
					p($l->t('Won %1$d · Lost %2$d · Win rate %3$s', [
						(int)($crmFunnel['wonCount'] ?? 0),
						(int)($crmFunnel['lostCount'] ?? 0),
						$crmWinRate === null ? '—' : number_format((float)$crmWinRate, 1) . ' %',
					]));
				?></p>
			</div>
		</header>
		<div class="crm-card__body">
			<?php if (($crmFunnel['byLostReason'] ?? []) !== []): ?>
			<h3><?php p($l->t('Lost reasons')); ?></h3>
			<div class="table-container crm-table--responsive" role="region" tabindex="0" aria-label="<?php p($l->t('Lost reasons')); ?>">
				<table class="table table--hover crm-table--responsive">
					<thead><tr>
						<th scope="col"><?php p($l->t('Reason')); ?></th>
						<th scope="col"><?php p($l->t('Deals')); ?></th>
						<th scope="col"><?php p($l->t('Value')); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ($crmFunnel['byLostReason'] as $crmReason): ?>
						<tr>
							<td data-label="<?php p($l->t('Reason')); ?>"><?php p((string)($crmReason['label'] ?? '')); ?></td>
							<td data-label="<?php p($l->t('Deals')); ?>"><?php p((int)($crmReason['count'] ?? 0)); ?></td>
							<td data-label="<?php p($l->t('Value')); ?>"><?php p($crmFmt((int)($crmReason['cents'] ?? 0))); ?> €</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
			<?php if (($crmFunnel['byLeadSource'] ?? []) !== []): ?>
			<h3><?php p($l->t('Where deals come from')); ?></h3>
			<div class="table-container crm-table--responsive" role="region" tabindex="0" aria-label="<?php p($l->t('Where deals come from')); ?>">
				<table class="table table--hover crm-table--responsive">
					<thead><tr>
						<th scope="col"><?php p($l->t('Source')); ?></th>
						<th scope="col"><?php p($l->t('Won')); ?></th>
						<th scope="col"><?php p($l->t('Lost')); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ($crmFunnel['byLeadSource'] as $crmSourceRow): ?>
						<tr>
							<td data-label="<?php p($l->t('Source')); ?>"><?php p((string)($crmSourceRow['label'] ?? '')); ?></td>
							<td data-label="<?php p($l->t('Won')); ?>"><?php p((int)($crmSourceRow['won'] ?? 0)); ?></td>
							<td data-label="<?php p($l->t('Lost')); ?>"><?php p((int)($crmSourceRow['lost'] ?? 0)); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
			<?php if (($crmFunnel['openByStage'] ?? []) !== []): ?>
			<h3><?php p($l->t('Open pipeline by stage')); ?></h3>
			<p class="crm-muted"><?php
				$crmOpenParts = [];
				foreach ($crmFunnel['openByStage'] as $crmStage => $crmStageRow) {
					$crmStageLabel = $labels instanceof \OCA\CustomerCheck\Service\DisplayLabelService
						? $labels->dealStage((string)$crmStage)
						: (string)$crmStage;
					$crmOpenParts[] = $crmStageLabel . ': ' . (int)($crmStageRow['count'] ?? 0) . ' · ' . $crmFmt((int)($crmStageRow['cents'] ?? 0)) . ' €';
				}
				p(implode(' · ', $crmOpenParts));
			?></p>
			<?php endif; ?>
			<?php if (!empty($crmFunnel['truncated'])): ?>
				<p class="crm-muted" role="note"><?php p($l->t('Win/loss figures based on the first 5,000 deals.')); ?></p>
			<?php endif; ?>
		</div>
	</section>
<?php endif; ?>

<?php if ($crmPartnerRows !== []): ?>
	<section class="crm-card">
		<header class="crm-card__header">
			<div class="crm-card__header-text">
				<h2 class="crm-card__title"><?php p($l->t('Partner packages')); ?></h2>
				<p class="crm-card__lead"><?php p($l->t('Quota used per partner agreement.')); ?></p>
				<?php
				// SU-FM-09: Capacity meter header
				$crmCapacity = is_array($_['partnerCapacity'] ?? null) ? $_['partnerCapacity'] : null;
				if ($crmCapacity !== null):
					$crmSoldHours = (float)($crmCapacity['soldHours'] ?? 0);
					$crmPremiumCount = (int)($crmCapacity['premiumCount'] ?? 0);
					$crmOverCap = !empty($crmCapacity['overCap']);
				?>
				<p class="crm-muted" role="note">
					<?php p($l->t('Capacity: %1$s / 120 hours sold · %2$d / 3 premium slots', [
						number_format($crmSoldHours, 1),
						$crmPremiumCount,
					])); ?>
					<?php if ($crmOverCap): ?>
						<strong><?php p($l->t('New partner quotes need capacity review.')); ?></strong>
					<?php endif; ?>
				</p>
				<?php endif; ?>
			</div>
		</header>
		<div class="crm-card__body">
			<div class="table-container crm-table--responsive" role="region" tabindex="0" aria-label="<?php p($l->t('Partner packages')); ?>">
				<table class="table table--hover crm-table--responsive">
					<thead><tr>
						<th scope="col"><?php p($l->t('Company')); ?></th>
						<th scope="col"><?php p($l->t('Partner product')); ?></th>
						<th scope="col"><?php p($l->t('Quota used')); ?></th>
						<th scope="col"><?php p($l->t('State')); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ($crmPartnerRows as $crmPartner): ?>
						<tr>
							<td data-label="<?php p($l->t('Company')); ?>"><?php
								$crmCompanyLinkId = (int)($crmPartner['companyId'] ?? 0);
								$crmCompanyLinkLabel = (string)($crmPartner['companyName'] ?? '');
								include __DIR__ . '/crm-company-link.php';
							?></td>
							<td data-label="<?php p($l->t('Partner product')); ?>"><?php p((string)($crmPartner['productLabel'] ?? $crmPartner['productCode'] ?? '')); ?></td>
							<td data-label="<?php p($l->t('Quota used')); ?>"><?php p(number_format((float)($crmPartner['percent'] ?? 0), 1)); ?> %</td>
							<td data-label="<?php p($l->t('State')); ?>"><?php
								p(match ((string)($crmPartner['state'] ?? 'on_track')) {
									'upgrade' => $l->t('Upgrade conversation'),
									'renewal_risk' => $l->t('Unused quota — renewal risk'),
									default => $l->t('On track'),
								});
							?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php if ($crmPartnerTotal > count($crmPartnerRows)): ?>
				<p class="crm-muted"><?php p($l->t('and %d more', [$crmPartnerTotal - count($crmPartnerRows)])); ?></p>
			<?php endif; ?>
		</div>
	</section>
<?php endif; ?>

<?php
// SU-FM-05: cash tile — InvoiceCheck v4 only; absent entirely otherwise.
$crmCash = is_array($_['cash'] ?? null) ? $_['cash'] : null;
if ($crmCash !== null):
	$crmBuckets = is_array($crmCash['aging'] ?? null) ? $crmCash['aging'] : [];
	$crmBucketLine = static function (string $label, string $key) use ($crmBuckets, $crmFmt): string {
		$b = is_array($crmBuckets[$key] ?? null) ? $crmBuckets[$key] : ['cents' => 0, 'count' => 0];
		return $label . ': ' . $crmFmt((int)($b['cents'] ?? 0)) . ' € (' . (int)($b['count'] ?? 0) . ')';
	};
?>
	<section class="crm-card">
		<header class="crm-card__header">
			<div class="crm-card__header-text">
				<h2 class="crm-card__title"><?php p($l->t('Cash collected (12 mo)')); ?></h2>
				<p class="crm-card__lead"><?php p($crmFmt((int)($crmCash['paid12mCents'] ?? 0))); ?> € · <?php p($l->t('Partially paid (12 mo): %1$s €', [$crmFmt((int)($crmCash['partiallyPaidCents'] ?? 0))])); ?></p>
			</div>
		</header>
		<div class="crm-card__body">
			<p class="crm-muted"><?php p($l->t('Overdue aging')); ?>: <?php p(implode(' · ', [
				$crmBucketLine($l->t('0–30 days'), '0-30'),
				$crmBucketLine($l->t('31–60 days'), '31-60'),
				$crmBucketLine($l->t('61–90 days'), '61-90'),
				$crmBucketLine($l->t('91+ days'), '91+'),
			])); ?></p>
			<p class="crm-muted"><?php p($l->t('%1$s € across %2$d overdue invoices', [$crmFmt((int)($crmCash['overdueTotalCents'] ?? 0)), (int)($crmCash['overdueTotalCount'] ?? 0)])); ?></p>
		</div>
	</section>
<?php endif; ?>

<?php
// SU-FM-06: usage & expansion — counts only (NN-03); provider-mute per product.
$crmUsagePanel = is_array($_['usagePanel'] ?? null) ? $_['usagePanel'] : null;
if ($crmUsagePanel !== null && (($crmUsagePanel['rows'] ?? []) !== [] || !empty($crmUsagePanel['muted']))):
	$crmUsageRows = is_array($crmUsagePanel['rows'] ?? null) ? $crmUsagePanel['rows'] : [];
?>
	<section class="crm-card">
		<header class="crm-card__header">
			<div class="crm-card__header-text">
				<h2 class="crm-card__title"><?php p($l->t('Usage & expansion')); ?></h2>
				<p class="crm-card__lead"><?php p($l->t('Counts only — no individual usage data.')); ?></p>
			</div>
		</header>
		<div class="crm-card__body">
			<?php if ($crmUsageRows !== []): ?>
			<div class="table-container crm-table--responsive" role="region" tabindex="0" aria-label="<?php p($l->t('Usage & expansion')); ?>">
				<table class="table table--hover crm-table--responsive">
					<thead><tr>
						<th scope="col"><?php p($l->t('Product')); ?></th>
						<th scope="col"><?php p($l->t('Licensed seats')); ?></th>
						<th scope="col"><?php p($l->t('Assigned seats')); ?></th>
						<th scope="col"><?php p($l->t('Active users (30 days)')); ?></th>
						<th scope="col"><?php p($l->t('Entities created (30 days)')); ?></th>
						<th scope="col"><?php p($l->t('State')); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ($crmUsageRows as $crmUsage): ?>
						<tr>
							<td data-label="<?php p($l->t('Product')); ?>"><?php p((string)($crmUsage['productLabel'] ?? $crmUsage['productCode'] ?? '')); ?></td>
							<td data-label="<?php p($l->t('Licensed seats')); ?>"><?php p(isset($crmUsage['seatsLicensed']) && $crmUsage['seatsLicensed'] !== null ? (string)(int)$crmUsage['seatsLicensed'] : '—'); ?></td>
							<td data-label="<?php p($l->t('Assigned seats')); ?>"><?php p(isset($crmUsage['seatsAssigned']) && $crmUsage['seatsAssigned'] !== null ? (string)(int)$crmUsage['seatsAssigned'] : '—'); ?></td>
							<td data-label="<?php p($l->t('Active users (30 days)')); ?>"><?php p((string)(int)($crmUsage['activeActors30d'] ?? 0)); ?></td>
							<td data-label="<?php p($l->t('Entities created (30 days)')); ?>"><?php p((string)(int)($crmUsage['entitiesCreated30d'] ?? 0)); ?></td>
							<td data-label="<?php p($l->t('State')); ?>"><?php
								p(match ((string)($crmUsage['flag'] ?? '')) {
									'seat_limit' => $l->t('Seat limit reached — expansion conversation'),
									'unused_before_renewal' => $l->t('Unused before renewal — check-in due'),
									default => '—',
								});
							?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<p class="crm-muted"><?php p($l->t('Usage data from %1$d of %2$d products.', [(int)($crmUsagePanel['withData'] ?? 0), (int)($crmUsagePanel['totalProducts'] ?? 0)])); ?></p>
			<?php else: ?>
			<p class="crm-muted" role="note"><?php p($l->t('Usage data unavailable for this product.')); ?></p>
			<?php endif; ?>
		</div>
	</section>
<?php endif; ?>
