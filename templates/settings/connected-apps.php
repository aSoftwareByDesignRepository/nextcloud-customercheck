<?php
/**
 * FM-04 Connected apps — shows which Check apps are connected and live.
 * @var array $_
 * @var \OCP\IL10N $l
 */
$cap = is_array($_['capabilities'] ?? null) ? $_['capabilities'] : [];
$rows = [
	['id' => 'projectcheck', 'name' => $l->t('ProjectCheck (projects & time)'), 'detail' => $cap['projectcheck_detail'] ?? null, 'usable' => !empty($cap['projectcheck'])],
	['id' => 'invoicecheck', 'name' => $l->t('InvoiceCheck (invoices)'), 'detail' => $cap['invoicecheck_detail'] ?? null, 'usable' => !empty($cap['invoicecheck'])],
	['id' => 'ticketcheck', 'name' => $l->t('TicketCheck (support tickets)'), 'detail' => $cap['ticketcheck_detail'] ?? null, 'usable' => !empty($cap['ticketcheck'])],
	['id' => 'maintenancecheck', 'name' => $l->t('MaintenanceCheck (field service)'), 'detail' => $cap['maintenancecheck_detail'] ?? null, 'usable' => !empty($cap['maintenancecheck'])],
	['id' => 'expensecheck', 'name' => $l->t('ExpenseCheck (expenses)'), 'detail' => $cap['expensecheck_detail'] ?? null, 'usable' => !empty($cap['expensecheck'])],
	['id' => 'sbdlicenseops', 'name' => $l->t('License operations'), 'detail' => $cap['sbdlicenseops_detail'] ?? null, 'usable' => !empty($cap['sbdlicenseops'])],
];
$stateLabel = static function (array $row) use ($l): string {
	$d = is_array($row['detail'] ?? null) ? $row['detail'] : null;
	if ($d === null) {
		return !empty($row['usable']) ? $l->t('Live') : $l->t('Not installed');
	}
	$reason = (string)($d['reason'] ?? '');
	if (!empty($d['usable'])) return $l->t('Live');
	if ($reason === 'disabled') return $l->t('Muted (not installed or disabled)');
	if ($reason === 'facade_missing' || $reason === 'probe_failed') return $l->t('Muted (integration not available)');
	if ($reason === 'too_old') return $l->t('Outdated (needs upgrade)');
	return $l->t('Unknown');
};
$anyLive = false;
foreach ($rows as $r) { if (!empty($r['usable'])) { $anyLive = true; break; } }
?>
<section class="crm-card" id="section-connected-apps" aria-labelledby="crm-connected-apps-title">
	<header class="crm-card__header">
		<div class="crm-card__header-text">
			<h2 id="crm-connected-apps-title" class="crm-card__title"><?php p($l->t('Connected apps')); ?></h2>
			<p class="crm-card__lead"><?php p($l->t('CustomerCheck can show data from other Check apps when they are installed. Nothing here is required — CustomerCheck works on its own.')); ?></p>
		</div>
	</header>
	<div class="crm-card__body">
		<?php if (!$anyLive): ?>
			<p class="crm-muted"><?php p($l->t('No other Check apps installed. When you add more, they show up here automatically.')); ?></p>
		<?php endif; ?>
		<div class="table-container crm-table--responsive" role="region" tabindex="0" aria-label="<?php p($l->t('Connected apps')); ?>">
			<table class="table table--hover crm-table--responsive">
				<thead>
					<tr>
						<th scope="col"><?php p($l->t('App')); ?></th>
						<th scope="col"><?php p($l->t('Status')); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ($rows as $row): ?>
					<tr>
						<td data-label="<?php p($l->t('App')); ?>"><?php p((string)$row['name']); ?></td>
						<td data-label="<?php p($l->t('Status')); ?>"><?php p($stateLabel($row)); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>
</section>
