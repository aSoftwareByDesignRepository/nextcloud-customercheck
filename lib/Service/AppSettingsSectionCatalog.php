<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCP\IL10N;

/**
 * Single source of truth for App settings sub-pages (`/app-settings/{section}`).
 *
 * @see WorkspaceSettingsSectionCatalog for `/settings/{section}`
 */
final class AppSettingsSectionCatalog
{
	public const DEFAULT_SECTION = 'access';

	/** @var list<string> */
	public const SECTIONS = [
		'access',
		'jobs',
		'tokens',
		'license',
		'product-codes',
		'personal-mail',
		'transfer',
		'agent',
		'connected-apps',
	];

	public function isSection(string $section): bool
	{
		return in_array($section, self::SECTIONS, true);
	}

	public static function routeRequirement(): string
	{
		return implode('|', self::SECTIONS);
	}

	public function label(IL10N $l, string $section): string
	{
		return match ($section) {
			'access' => $l->t('Access control'),
			'jobs' => $l->t('Reminders & digest'),
			'tokens' => $l->t('Public feeds & intake'),
			'license' => $l->t('Mobile app license'),
			'product-codes' => $l->t('Agreement catalogue'),
			'personal-mail' => $l->t('Personal email OAuth'),
			'transfer' => $l->t('Transfer configuration'),
			'agent' => $l->t('AI access (MCP)'),
			'connected-apps' => $l->t('Connected apps'),
			default => $l->t('App settings'),
		};
	}

	public function navLabel(IL10N $l, string $section): string
	{
		return match ($section) {
			'access' => $l->t('Access'),
			'jobs' => $l->t('Reminders'),
			'tokens' => $l->t('Feeds'),
			'license' => $l->t('License'),
			'product-codes' => $l->t('Catalogue'),
			'personal-mail' => $l->t('Mail OAuth'),
			'transfer' => $l->t('Transfer'),
			'agent' => $l->t('AI access'),
			'connected-apps' => $l->t('Connected apps'),
			default => $l->t('App'),
		};
	}

	public function help(IL10N $l, string $section): string
	{
		return match ($section) {
			'access' => $l->t('Who may open CustomerCheck and who can administer it.'),
			'jobs' => $l->t('When reminders and the weekly digest run.'),
			'tokens' => $l->t('Calendar feed and website intake links for this Nextcloud.'),
			'license' => $l->t('Official mobile seats — the web app stays free either way.'),
			'product-codes' => $l->t('Labels and kinds for agreements across CustomerCheck.'),
			'personal-mail' => $l->t('Google and Microsoft OAuth apps so people can connect their email without a password.'),
			'transfer' => $l->t('Copy all settings, catalogues and data between a test and a production instance — one encrypted file, dry-run before anything is written.'),
			'agent' => $l->t('Issue and manage scoped tokens for AI agents (MCP). Each token is limited to the tools declared in the app manifest — read tools and small writes, never admin surfaces.'),
			'connected-apps' => $l->t('See which Check apps are connected and whether their integration is live.'),
			default => $l->t('Access control, reminders, tokens, mobile license, and the agreement catalogue.'),
		};
	}
}
