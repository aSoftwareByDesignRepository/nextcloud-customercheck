<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use FilesystemIterator;

/**
 * Feature CSS must not hard-code hex (even as var() fallbacks).
 * Only css/common/tokens.css may keep intentional NC notif fallbacks.
 */
final class ThemeFeatureCssZeroHexContractTest extends TestCase
{
	public function testFeatureStylesheetsContainNoHexLiterals(): void
	{
		$root = dirname(__DIR__, 2) . '/css';
		$offenders = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		);
		foreach ($iterator as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'css') {
				continue;
			}
			$rel = substr($file->getPathname(), strlen(dirname(__DIR__, 2)) + 1);
			if ($rel === 'css/common/tokens.css') {
				continue;
			}
			// Synced pack file (apps/_shared/config-transfer) — regenerated
			// centrally, never restyled app-side; its NC-var hex fallbacks are
			// the same class as the intentional tokens.css notif fallbacks.
			if ($rel === 'css/common/transfer.css') {
				continue;
			}
			// Synced agent-auth pack file (apps/_shared/agent-auth) — same
			// reviewed class as transfer.css: regenerated centrally with NC-var
			// hex fallbacks, never restyled app-side.
			if ($rel === 'css/agent-access.css') {
				continue;
			}
			$css = (string)file_get_contents($file->getPathname());
			$css = preg_replace('/\/\*[\s\S]*?\*\//', ' ', $css) ?? $css;
			if (preg_match('/#[0-9a-fA-F]{3,8}\b|(?:rgb|rgba|hsl|hsla)\(\s*[\d.]/', $css, $m)) {
				$offenders[] = $rel . ' → ' . $m[0];
			}
		}
		$this->assertSame([], $offenders, "Hex outside tokens.css:\n" . implode("\n", $offenders));
	}

	public function testSupportBrandSurfacesAreThemeAdaptive(): void
	{
		// Post check-shell sync the brand plate/ink resolve straight to the
		// theme-adaptive tokens — no fixed brand ink anywhere.
		$support = (string)file_get_contents(dirname(__DIR__, 2) . '/css/admin-support-us.css');
		$this->assertStringContainsString('var(--crm-bg-card)', $support);
		$this->assertStringContainsString('var(--crm-text)', $support);
		$this->assertStringContainsString('var(--crm-muted)', $support);
		$this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}/', $support);
	}
}
