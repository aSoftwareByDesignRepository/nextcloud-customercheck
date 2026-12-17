<?php
include __DIR__ . '/common/page-start.php';
$companyCount = (int)($_['companyCount'] ?? 0);
$board = $_['commandBoard'] ?? null;
$queueItems = $_['queue']['items'] ?? [];
$sections = is_array($board) ? ($board['sections'] ?? []) : [];
$canWrite = !empty($_['canWrite']);
$roleSlug = (string)($_['roleSlug'] ?? 'member');
$roleLabel = (string)($_['roleLabel'] ?? '');
$urls = $_['urls'] ?? [];
/** @var \OCA\CustomerCheck\Service\DisplayLabelService|null $labels */
$labels = $_['labels'] ?? null;

$totalItems = 0;
foreach ($sections as $sec) {
	$totalItems += count($sec['items'] ?? []);
}
if ($sections === [] && $queueItems !== []) {
	$totalItems = count($queueItems);
}

$roleHelp = match ($roleSlug) {
	'viewer', 'crm-user' => $l->t('Read-only view. Open a company to inspect — editing is locked for viewers.'),
	'manager', 'app-admin' => $l->t('Your queues plus teammates who need help. Jump to a section, then take the one action in the row.'),
	default => $l->t('Your follow-ups, contacts, and tasks. Open a row or mark Done — nothing else required.'),
};

$ctaLabel = static function (string $cta) use ($l): string {
	return match ($cta) {
		'done' => $l->t('Done'),
		'claim' => $l->t('I\'ll take it'),
		'triage' => $l->t('Assign mail'),
		'coach' => $l->t('Help teammate'),
		default => $l->t('View'),
	};
};

$resolveOpenHref = static function (array $item) use ($urlGenerator, $urls): string {
	$companyId = (int)($item['companyId'] ?? 0);
	if ($companyId > 0) {
		return $urlGenerator->linkToRoute('customercheck.page.companyDetail', ['id' => $companyId]);
	}
	$cta = (string)($item['cta'] ?? 'open');
	if ($cta === 'triage') {
		return (string)($urls['mailTriage'] ?? '#');
	}
	if ($cta === 'coach') {
		return (string)($urls['team'] ?? '#');
	}
	$deep = trim((string)($item['deepLink'] ?? ''));
	return $deep !== '' ? $deep : '';
};

$renderTodayTable = static function (array $items, bool $allowDone) use ($l, $urlGenerator, $ctaLabel, $resolveOpenHref, $labels): void {
	?>
	<div class="table-container crm-table--responsive" role="region" tabindex="0" aria-label="<?php p($l->t('Attention queue')); ?>">
		<table class="table table--hover crm-table--responsive">
			<thead>
				<tr>
					<th scope="col"><?php p($l->t('What')); ?></th>
					<th scope="col"><?php p($l->t('Company')); ?></th>
					<th scope="col"><?php p($l->t('Due')); ?></th>
					<th scope="col" class="crm-table-actions-col"><?php p($l->t('Action')); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ($items as $item):
				$activityId = (int)($item['activityId'] ?? 0);
				$checklistItemId = (int)($item['checklistItemId'] ?? 0);
				$cta = (string)($item['cta'] ?? ($activityId > 0 || $checklistItemId > 0 ? 'done' : 'open'));
				$why = trim((string)($item['why'] ?? $item['label'] ?? ''));
				$companyName = trim((string)($item['companyName'] ?? ''));
				$companyId = (int)($item['companyId'] ?? 0);
				$dueRaw = trim((string)($item['dueDate'] ?? ''));
				$due = $dueRaw;
				if ($dueRaw !== '' && $labels instanceof \OCA\CustomerCheck\Service\DisplayLabelService) {
					// Prefer date-only when value is Y-m-d; otherwise datetime.
					$due = str_contains($dueRaw, 'T') || preg_match('/\d{1,2}:\d{2}/', $dueRaw)
						? $labels->formatDateTime($dueRaw)
						: $labels->formatDate($dueRaw);
				}
				$openHref = $resolveOpenHref($item);
				$kind = trim((string)($item['kind'] ?? ''));
				$kindLabel = trim((string)($item['kindLabel'] ?? ''));
				?>
				<tr class="crm-today-row">
					<td data-label="<?php p($l->t('What')); ?>">
						<?php if ($kindLabel !== ''): ?>
							<span class="crm-badge crm-badge--neutral"><?php p($kindLabel); ?></span>
						<?php endif; ?>
						<span class="crm-today-what"><?php p($why !== '' ? $why : $l->t('Open item')); ?></span>
						<?php
						$reasonLabel = trim((string)($item['reasonLabel'] ?? ''));
						if ($reasonLabel !== ''): ?>
							<span class="crm-badge crm-badge--warning"><?php p($reasonLabel); ?></span>
						<?php endif; ?>
						<?php if (!empty($item['covering'])): ?>
							<span class="crm-badge crm-badge--info" role="status"><?php
								p($item['coveringBadge'] ?? $l->t('Covering'));
								if (!empty($item['coveringPrimary'])) {
									print_unescaped(' ');
									p((string)$item['coveringPrimary']);
								}
							?></span>
						<?php endif; ?>
					</td>
					<td data-label="<?php p($l->t('Company')); ?>"><?php
						$crmCompanyLinkId = $companyId;
						$crmCompanyLinkLabel = $companyName !== '' ? $companyName : ($companyId > 0 ? $l->t('Company') : '—');
						include __DIR__ . '/common/crm-company-link.php';
					?></td>
					<td data-label="<?php p($l->t('Due')); ?>" class="crm-today-due"><?php
						if ($due !== '' && $dueRaw !== '') {
							?><time datetime="<?php p($dueRaw); ?>"><?php p($due); ?></time><?php
						} else {
							p('—');
						}
					?></td>
					<td data-label="<?php p($l->t('Action')); ?>" class="crm-table-actions-col">
						<div class="crm-table-actions">
							<?php if ($activityId > 0 && $allowDone): ?>
								<button type="button"
									class="crm-btn crm-btn--sm crm-btn--primary"
									data-crm-complete-activity="<?php p($activityId); ?>"
									data-updated-at="<?php p($item['updatedAt'] ?? ''); ?>"
									aria-label="<?php p($l->t('Mark done: %1$s (%2$s)', [$item['label'] ?? '', $companyName !== '' ? $companyName : $l->t('Company')])); ?>">
									<?php p($l->t('Done')); ?>
								</button>
							<?php elseif ($checklistItemId > 0 && $allowDone): ?>
								<button type="button"
									class="crm-btn crm-btn--sm crm-btn--primary"
									data-crm-complete-checklist="<?php p($checklistItemId); ?>"
									data-updated-at="<?php p($item['updatedAt'] ?? ''); ?>"
									aria-label="<?php p($l->t('Mark done: %1$s (%2$s)', [$item['label'] ?? '', $companyName !== '' ? $companyName : $l->t('Company')])); ?>">
									<?php p($l->t('Done')); ?>
								</button>
							<?php elseif ($cta === 'claim' && $allowDone && (int)($item['dealId'] ?? 0) > 0): ?>
								<button type="button"
									class="crm-btn crm-btn--sm crm-btn--primary"
									data-crm-claim-deal="<?php p((int)$item['dealId']); ?>"
									data-updated-at="<?php p($item['updatedAt'] ?? ''); ?>"
									aria-label="<?php p($l->t('Claim: %1$s (%2$s)', [$item['label'] ?? '', $companyName !== '' ? $companyName : $l->t('Company')])); ?>"
									<?php if ($openHref !== ''): ?>data-open-href="<?php p($openHref); ?>"<?php endif; ?>>
									<?php p($ctaLabel('claim')); ?>
								</button>
							<?php elseif ($openHref !== ''): ?>
								<a class="crm-btn crm-btn--sm crm-btn--primary" href="<?php p($openHref); ?>">
									<?php
									// Never label a navigate-only control "Done" when write is locked.
									$navCta = ($cta === 'done' && !$allowDone) ? 'open' : $cta;
									p($ctaLabel($navCta));
									?>
								</a>
							<?php else: ?>
								<span class="crm-muted">—</span>
							<?php endif; ?>
						</div>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
};
?>
<div class="crm-page-stack">
	<?php
	$attention = is_array($_['attention'] ?? null) ? $_['attention'] : ['chips' => [], 'offline' => [], 'unavailable' => []];
	$attentionChips = is_array($attention['chips'] ?? null) ? $attention['chips'] : [];
	$attentionUnavailable = is_array($attention['unavailable'] ?? null) ? $attention['unavailable'] : [];
	$attentionTotal = 0;
	foreach ($attentionChips as $ac) { $attentionTotal += max(0, (int)($ac['total'] ?? 0)); }
	$attentionLabels = [
		'attention.stamp_suggestions' => $l->t('Suggested stamps to confirm'),
		'attention.own_corrections' => $l->t('Time entries awaiting review'),
		'attention.team_approvals' => $l->t('Team approvals waiting'),
		'attention.trip_suggestions' => $l->t('Trip suggestions to review'),
		'attention.import_errors' => $l->t('Import errors to review'),
		'attention.work_orders_triage' => $l->t('Work orders to triage'),
		'attention.intake_deadletter' => $l->t('Website intake failures to review'),
	];
	?>
	<?php if ($attentionChips !== [] || $attentionUnavailable !== []): ?>
		<section class="crm-card" id="crm-attention" aria-labelledby="crm-attention-title">
			<div class="crm-card__header">
				<div class="crm-card__header-text">
					<h2 id="crm-attention-title" class="crm-card__title"><?php p($l->t('Needs attention')); ?></h2>
					<p class="crm-muted"><?php p($l->t('Items from connected apps that need your decision.')); ?></p>
				</div>
			</div>
			<div class="crm-card__body">
				<?php if ($attentionChips !== []): ?>
					<div class="crm-attention-chips">
						<?php foreach ($attentionChips as $chip): ?>
							<?php
							$chipLabel = (string)($chip['label'] ?? $chip['appId'] ?? '');
							$chipTotal = max(0, (int)($chip['total'] ?? 0));
							$chipItems = is_array($chip['items'] ?? null) ? $chip['items'] : [];
							?>
							<details class="crm-attention-chip">
								<summary class="crm-attention-chip__summary">
									<span class="crm-attention-chip__name"><?php p($chipLabel); ?></span>
									<span class="crm-badge crm-badge--warning"><?php p((string)$chipTotal); ?></span>
								</summary>
								<ul class="crm-attention-chip__items">
									<?php foreach ($chipItems as $ait): ?>
										<?php
										$aLabelKey = (string)($ait['labelKey'] ?? '');
										$aLabel = $attentionLabels[$aLabelKey] ?? $l->t('Review items');
										$aCount = max(0, (int)($ait['count'] ?? 0));
										$aUrl = (string)($ait['url'] ?? '');
										?>
										<li class="crm-attention-chip__item">
											<a class="crm-attention-chip__link" href="<?php p($aUrl); ?>">
												<strong><?php p((string)$aCount); ?></strong>
												<span><?php p($aLabel); ?></span>
											</a>
										</li>
									<?php endforeach; ?>
								</ul>
							</details>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<?php if ($attentionUnavailable !== []): ?>
					<p class="crm-muted crm-attention__offline">
						<?php p($l->t('Unavailable right now: %s', [implode(', ', $attentionUnavailable)])); ?>
					</p>
				<?php endif; ?>
			</div>
		</section>
	<?php endif; ?>

	<?php if ($sections !== [] || $queueItems !== []): ?>
		<p class="crm-muted crm-today-focus-line" id="crm-today-role-title">
			<?php if ($roleLabel !== ''): ?><span class="crm-badge crm-badge--info"><?php p($roleLabel); ?></span> <?php endif; ?>
			<?php p($roleHelp); ?>
			<span class="crm-today-focus-line__count"> · <?php p($l->t('%s need you', [(string)$totalItems])); ?></span>
		</p>

		<?php if ($sections !== []): ?>
			<nav class="crm-quick-filters" aria-label="<?php p($l->t('Jump to queue')); ?>">
				<?php foreach ($sections as $section):
					$sid = (string)($section['id'] ?? '');
					$count = count($section['items'] ?? []);
					if ($sid === '' || $count === 0) {
						continue;
					}
					?>
					<a class="crm-quick-filter" href="#crm-cmd-<?php p($sid); ?>">
						<?php p($section['title'] ?? $sid); ?>
						<span class="crm-quick-filter__count" aria-hidden="true"><?php p((string)$count); ?></span>
						<span class="crm-sr-only"><?php p($l->n('%n item', '%n items', $count)); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ($sections === [] && $queueItems === [] && $companyCount === 0): ?>
		<section class="crm-card" aria-labelledby="crm-today-empty-title">
			<div class="crm-card__body">
				<div class="crm-empty-state" role="status">
					<h2 id="crm-today-empty-title" class="crm-empty-state__title"><?php p($l->t('Start with your first customer')); ?></h2>
					<p class="crm-empty-state__text"><?php p($l->t('Import a list or add a company. Today then shows renewals and follow-ups.')); ?></p>
					<div class="crm-empty-state__actions">
						<?php if ($canWrite): ?>
						<a class="crm-btn crm-btn--primary crm-btn--lg" href="<?php p($urls['companyNew'] ?? '#'); ?>"><?php p($l->t('Add company')); ?></a>
						<a class="crm-btn crm-btn--secondary" href="<?php p($urls['import'] ?? '#'); ?>"><?php p($l->t('Import')); ?></a>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</section>
	<?php elseif ($sections === [] && $queueItems === []): ?>
		<section class="crm-card" aria-labelledby="crm-today-clear-title">
			<div class="crm-card__body">
				<div class="crm-callout crm-callout--success" role="status">
					<h2 id="crm-today-clear-title" class="crm-sr-only"><?php p($l->t('All clear')); ?></h2>
					<p><?php p($l->t('You’re clear — nice.')); ?></p>
					<p><a class="crm-btn crm-btn--secondary crm-btn--sm" href="<?php p($urls['companies'] ?? '#'); ?>"><?php p($l->t('Browse companies')); ?></a></p>
				</div>
			</div>
		</section>
	<?php elseif ($sections !== []): ?>
		<?php foreach ($sections as $section):
			$sid = (string)($section['id'] ?? '');
			$items = $section['items'] ?? [];
			if ($sid === '' || $items === []) {
				continue;
			}
			?>
			<section class="crm-card crm-command-section" id="crm-cmd-<?php p($sid); ?>" aria-labelledby="crm-cmd-title-<?php p($sid); ?>">
				<header class="crm-card__header">
					<h2 id="crm-cmd-title-<?php p($sid); ?>" class="crm-card__title">
						<?php p($section['title'] ?? ''); ?>
						<span class="crm-badge crm-badge--neutral"><?php p((string)count($items)); ?></span>
					</h2>
				</header>
				<div class="crm-card__body">
					<?php $renderTodayTable($items, $canWrite); ?>
				</div>
			</section>
		<?php endforeach; ?>
	<?php else: ?>
		<section class="crm-card" aria-labelledby="crm-today-queue-title">
			<header class="crm-card__header">
				<h2 id="crm-today-queue-title" class="crm-card__title"><?php p($l->t('Due soon')); ?></h2>
			</header>
			<div class="crm-card__body">
				<?php $renderTodayTable($queueItems, $canWrite); ?>
			</div>
		</section>
	<?php endif; ?>
</div>
<?php include __DIR__ . '/common/page-end.php'; ?>
