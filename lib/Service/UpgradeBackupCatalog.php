<?php

declare(strict_types=1);

/**
 * Tables and app-data paths included in pre-update upgrade backups.
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud DB-Standards (auto-generated)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Regenerate via:
 *     php scripts/sync-upgrade-backup.php --app=customercheck
 */
namespace OCA\CustomerCheck\Service;

final class UpgradeBackupCatalog
{
	public const APP_ID = 'customercheck';

	public const FORMAT_VERSION = 1;

	public const APPDATA_ROOT = 'upgrade-backups';

	/** @var list<string> App-data folder names (under appdata_<instance>/customercheck/) to include in snapshots. */
	public const APPDATA_FOLDERS = [

	];

	public const CONFIG_MAX_SNAPSHOTS = 'upgrade_backup_max_snapshots';

	public const CONFIG_LAST_SNAPSHOT_ID = 'upgrade_backup_last_snapshot_id';

	public const DEFAULT_MAX_SNAPSHOTS = 5;

	public const MAX_SNAPSHOTS_LIMIT = 20;

	/** @var list<string> */
	public const BACKUP_TABLES = [
		'crm_1on1',
		'crm_acct_plan',
		'crm_actdue',
		'crm_activity',
		'crm_agent_audit',
		'crm_agent_tokens',
		'crm_agent_webhooks',
		'crm_agreement',
		'crm_cl_tmpl',
		'crm_cl_tmpl_item',
		'crm_commit',
		'crm_company',
		'crm_cust_prm',
		'crm_deal',
		'crm_deal_cl_file',
		'crm_deal_cl_item',
		'crm_dealrot',
		'crm_digest_log',
		'crm_edit_conflict',
		'crm_email_touch',
		'crm_entity_rev',
		'crm_escal',
		'crm_event',
		'crm_hours',
		'crm_import_job',
		'crm_license_state',
		'crm_link_idem',
		'crm_mail_dft',
		'crm_mail_fld',
		'crm_mail_msg',
		'crm_mailbox',
		'crm_map_step',
		'crm_mob_idem',
		'crm_mobile_seat',
		'crm_ooo',
		'crm_pay_watch',
		'crm_person',
		'crm_plan_ms',
		'crm_push_tok',
		'crm_remlog',
		'crm_review_item',
		'crm_seq_log',
		'crm_value_map',
		'crm_workspace',
		'crm_ws_member',
		'crm_ws_set',
	];

	/** @var list<string> */
	public const RESTORE_TABLE_ORDER = [
		'crm_1on1',
		'crm_acct_plan',
		'crm_actdue',
		'crm_activity',
		'crm_agent_audit',
		'crm_agent_tokens',
		'crm_agent_webhooks',
		'crm_agreement',
		'crm_cl_tmpl',
		'crm_cl_tmpl_item',
		'crm_commit',
		'crm_company',
		'crm_cust_prm',
		'crm_deal',
		'crm_deal_cl_file',
		'crm_deal_cl_item',
		'crm_dealrot',
		'crm_digest_log',
		'crm_edit_conflict',
		'crm_email_touch',
		'crm_entity_rev',
		'crm_escal',
		'crm_event',
		'crm_hours',
		'crm_import_job',
		'crm_license_state',
		'crm_link_idem',
		'crm_mail_dft',
		'crm_mail_fld',
		'crm_mail_msg',
		'crm_mailbox',
		'crm_map_step',
		'crm_mob_idem',
		'crm_mobile_seat',
		'crm_ooo',
		'crm_pay_watch',
		'crm_person',
		'crm_plan_ms',
		'crm_push_tok',
		'crm_remlog',
		'crm_review_item',
		'crm_seq_log',
		'crm_value_map',
		'crm_workspace',
		'crm_ws_member',
		'crm_ws_set',
	];

	public static function isBackupTable(string $table): bool
	{
		return in_array($table, self::BACKUP_TABLES, true);
	}

	public static function clampMaxSnapshots(int $requested): int
	{
		return max(1, min(self::MAX_SNAPSHOTS_LIMIT, $requested));
	}

	/**
	 * @return list<string>
	 */
	public static function existingBackupTables(callable $tableExists): array
	{
		$existing = [];
		foreach (self::BACKUP_TABLES as $table) {
			if ($tableExists($table)) {
				$existing[] = $table;
			}
		}

		return $existing;
	}

	/**
	 * @param list<string> $presentTables
	 * @return list<string>
	 */
	public static function sortedRestoreTables(array $presentTables): array
	{
		$present = array_fill_keys($presentTables, true);
		$ordered = [];
		foreach (self::RESTORE_TABLE_ORDER as $table) {
			if (isset($present[$table])) {
				$ordered[] = $table;
			}
		}

		foreach ($presentTables as $table) {
			if (!in_array($table, $ordered, true)) {
				$ordered[] = $table;
			}
		}

		return $ordered;
	}
}
