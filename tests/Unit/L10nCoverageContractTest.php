<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileInfo;

/**
 * AC10: every literal passed to PHP $l->t() / ->n() and page JS t()/tr() must exist in all locale catalogs.
 * Maintained base catalogs: en, de, da, es, fr, it, nb, nl, pl, sv, pt, pt_BR,
 * tr, en_GB, zh_CN, zh_TW; generated variants de_DE/es_EC/es_MX.
 */
final class L10nCoverageContractTest extends TestCase
{
	/** @var list<string> Maintained base catalogs (en_GB ships real British forms). */
	private const LOCALES = ['en', 'de', 'da', 'es', 'fr', 'it', 'nb', 'nl', 'pl', 'sv', 'pt', 'pt_BR', 'tr', 'en_GB', 'zh_CN', 'zh_TW', 'ru'];

	/** @var list<string> Regional variants generated from base catalogs by scripts/sync-l10n-variants.php. */
	private const VARIANT_LOCALES = ['de_DE', 'es_EC', 'es_MX'];

	private const PLURAL_FORMS = [
		'en' => 'nplurals=2; plural=(n != 1);',
		'de' => 'nplurals=2; plural=(n != 1);',
		'da' => 'nplurals=2; plural=(n != 1);',
		'nb' => 'nplurals=2; plural=(n != 1);',
		'es' => 'nplurals=2; plural=(n != 1);',
		'it' => 'nplurals=2; plural=(n != 1);',
		'nl' => 'nplurals=2; plural=(n != 1);',
		'sv' => 'nplurals=2; plural=(n != 1);',
		'fr' => 'nplurals=2; plural=(n > 1);',
		'pt_BR' => 'nplurals=2; plural=(n > 1);',
		'pt' => 'nplurals=2; plural=(n != 1);',
		'pl' => 'nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
		'ru' => 'nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
		'zh_CN' => 'nplurals=1; plural=0;',
		'zh_TW' => 'nplurals=1; plural=0;',
		'tr' => 'nplurals=1; plural=0;',
	];

	/** Product/brand names that stay identical in German by convention. */
	private const IDENTITY_DE_ALLOW = [
		'Nextcloud Mail' => true,
		// Brand/product names — kept verbatim in every sibling app catalog.
		'CustomerCheck Mobile' => true,
		'Check Partner' => true,
		// Cognate: "Phase" is spelled identically in German.
		'Phase: %s' => true,
	];

	/** @return array{translations: array<string, string>, pluralForm?: string} */
	private function loadJson(string $lang): array
	{
		$path = dirname(__DIR__, 2) . '/l10n/' . $lang . '.json';
		$this->assertFileExists($path);
		$data = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		$this->assertIsArray($data);
		$this->assertArrayHasKey('translations', $data);
		$this->assertIsArray($data['translations']);

		return $data;
	}

	/** @return list<string> */
	private function extractPhpLiterals(): array
	{
		$root = dirname(__DIR__, 2);
		$found = [];
		$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
		/** @var RegexIterator<SplFileInfo> $files */
		$files = new RegexIterator($rii, '/\.php$/');
		foreach ($files as $file) {
			/** @var SplFileInfo $file */
			$path = $file->getPathname();
			if (str_contains($path, '/vendor/') || str_contains($path, '/tests/') || str_contains($path, '/node_modules/')) {
				continue;
			}
			$src = (string)file_get_contents($path);
			if (preg_match_all("/->t\\(\\s*'((?:\\\\'|[^'])*)'\\s*[,)]/", $src, $m)) {
				foreach ($m[1] as $lit) {
					$found[] = stripcslashes($lit);
				}
			}
			if (preg_match_all("/->t\\(\\s*\"((?:\\\\\"|[^\"])*)\"\\s*[,)]/", $src, $m)) {
				foreach ($m[1] as $lit) {
					$found[] = stripcslashes($lit);
				}
			}
			if (preg_match_all("/->n\\(\\s*'((?:\\\\'|[^'])*)'\\s*,\\s*'((?:\\\\'|[^'])*)'\\s*,/", $src, $m)) {
				foreach ($m[1] as $lit) {
					$found[] = stripcslashes($lit);
				}
				foreach ($m[2] as $lit) {
					$found[] = stripcslashes($lit);
				}
			}
			// Shared-pack JS-visible msgids are declared as 'key' => 'msgid'
			// inside $i18nMsgids — live literals, not wrapped in ->t().
			if (preg_match_all('/\$i18nMsgids\s*=\s*\[(.*?)\];/s', $src, $blocks)) {
				foreach ($blocks[1] as $block) {
					if (preg_match_all("/=>\\s*'((?:\\\\'|[^'])*)'\\s*,/", $block, $m)) {
						foreach ($m[1] as $lit) {
							$found[] = stripcslashes($lit);
						}
					}
					if (preg_match_all('/=>\\s*"((?:\\\\"|[^"])*)"\\s*,/', $block, $m)) {
						foreach ($m[1] as $lit) {
							$found[] = stripcslashes($lit);
						}
					}
				}
			}
		}

		return array_values(array_unique($found));
	}

	/** @return list<string> */
	private function extractJsLiterals(): array
	{
		$root = dirname(__DIR__, 2);
		// Must match scripts/sync-l10n-from-literals.php (top-level + pages + common + utils).
		$globs = array_merge(
			glob($root . '/js/*.js') ?: [],
			glob($root . '/js/pages/*.js') ?: [],
			glob($root . '/js/common/*.js') ?: [],
			glob($root . '/js/utils/*.js') ?: [],
		);
		$found = [];
		foreach ($globs as $path) {
			$src = (string)file_get_contents($path);
			// t('…') / tr('…') / fillOne('…') / t("…")
			// Local helpers are t()/tr()/fillOne(); exclude window.t('customercheck', …).
			if (preg_match_all("/(?<![\\w.])(?:t|tr|fillOne)\\(\\s*'((?:\\\\'|[^'])*)'\\s*[,)]/", $src, $m)) {
				foreach ($m[1] as $lit) {
					$found[] = stripcslashes($lit);
				}
			}
			if (preg_match_all("/(?<![\\w.])(?:t|tr|fillOne)\\(\\s*\"((?:\\\\\"|[^\"])*)\"\\s*[,)]/", $src, $m)) {
				foreach ($m[1] as $lit) {
					$found[] = stripcslashes($lit);
				}
			}
			if (preg_match_all("/(?<![\\w.])tr\\(\\s*[^,\\n]+,\\s*'((?:\\\\'|[^'])*)'\\s*,/", $src, $m)) {
				foreach ($m[1] as $lit) {
					$found[] = stripcslashes($lit);
				}
			}
			if (preg_match_all('/(?<![\\w.])tr\\(\\s*[^,\\n]+,\\s*"((?:\\\\"|[^"])*)"\\s*,/', $src, $m)) {
				foreach ($m[1] as $lit) {
					$found[] = stripcslashes($lit);
				}
			}
			// Bare n('singular', 'plural', count) — sync-l10n-from-literals.php
			// emits the combined _sg_::_pl_ catalog key for JS plural pairs.
			if (preg_match_all("/(?<![\\w.])n\\(\\s*'((?:\\\\'|[^'])*)'\\s*,\\s*'((?:\\\\'|[^'])*)'\\s*,/", $src, $m)) {
				foreach ($m[1] as $i => $sg) {
					$found[] = '_' . stripcslashes($sg) . '_::_' . stripcslashes($m[2][$i]) . '_';
				}
			}
			if (preg_match_all('/(?<![\\w.])n\\(\\s*"((?:\\\\"|[^"])*)"\\s*,\\s*"((?:\\\\"|[^"])*)"\\s*,/', $src, $m)) {
				foreach ($m[1] as $i => $sg) {
					$found[] = '_' . stripcslashes($sg) . '_::_' . stripcslashes($m[2][$i]) . '_';
				}
			}
			// Dynamic-map pass (sync-l10n-from-literals.php parity): bare-string
			// values inside lookup maps whose subscripted result is rendered
			// through t() — js/transfer.js `const phase = PHASES[job.phase]`
			// then `t(phase)` — runtime literals invisible to the call shapes.
			if (preg_match_all('/(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*\{([^{}]*)\}/s', $src, $mm, PREG_SET_ORDER)) {
				foreach ($mm as $block) {
					$ident = $block[1];
					$body = $block[2];
					$direct = preg_match('/t\(\s*' . preg_quote($ident, '/') . '\s*\[/', $src) === 1;
					$aliased = !$direct
						&& preg_match('/(\w+)\s*=\s*' . preg_quote($ident, '/') . '\s*\[[^]]*\][\s\S]{0,400}?t\(\s*\1\b/', $src) === 1;
					if (!$direct && !$aliased) {
						continue;
					}
					if (preg_match_all('/[\'"]((?:[^\'"\\\\]|\\\\.)*)[\'"]/', $body, $vm)) {
						foreach ($vm[1] as $lit) {
							$found[] = stripcslashes($lit);
						}
					}
				}
			}
		}

		return array_values(array_unique($found));
	}

	public function testEveryShippedCatalogIsRostered(): void
	{
		// gate_key_blindness guard: l10n/*.json shipped set must equal
		// LOCALES + VARIANT_LOCALES exactly — a new catalog that lands
		// unrostered fails here (zh_CN/zh_TW shipped unrostered), and a
		// rostered-but-missing catalog fails in the other direction.
		$shipped = array_map(
			static fn (string $p): string => basename($p, '.json'),
			glob(dirname(__DIR__, 2) . '/l10n/*.json') ?: []
		);
		sort($shipped);
		$rostered = array_merge(self::LOCALES, self::VARIANT_LOCALES);
		sort($rostered);
		$this->assertSame(
			$rostered,
			$shipped,
			'l10n/*.json must match LOCALES+VARIANT_LOCALES exactly (no unrostered ship, no phantom roster entry)'
		);
	}

	public function testEveryShippedCatalogHasCanonicalPluralFormMetadata(): void
	{
		foreach (array_merge(self::LOCALES, self::VARIANT_LOCALES) as $lang) {
			$base = preg_split('/[_@]/', $lang)[0];
			$expected = self::PLURAL_FORMS[$lang] ?? self::PLURAL_FORMS[$base] ?? null;
			$this->assertNotNull($expected, 'Missing plural-form roster entry for ' . $lang);
			$catalog = $this->loadJson($lang);
			$this->assertSame(
				$expected,
				$catalog['pluralForm'] ?? null,
				$lang . '.json must carry the locale-canonical CLDR pluralForm metadata'
			);
		}
	}

	public function testAllLocalesHaveIdenticalTranslationKeys(): void
	{
		$en = $this->loadJson('en');
		$enKeys = array_keys($en['translations']);
		$enKeysSorted = $enKeys;
		sort($enKeysSorted);
		foreach (self::LOCALES as $lang) {
			if ($lang === 'en') {
				continue;
			}
			$other = $this->loadJson($lang);
			$otherKeys = array_keys($other['translations']);
			$sorted = $otherKeys;
			sort($sorted);
			$this->assertSame(
				$enKeysSorted,
				$sorted,
				$lang . '.json must have identical translation keys to en.json'
			);
			$this->assertSame(
				$enKeys,
				$otherKeys,
				$lang . '.json must preserve en.json key order'
			);
		}
	}

	public function testPhpTemplateLiteralsExistInBothLocales(): void
	{
		$en = $this->loadJson('en')['translations'];
		$de = $this->loadJson('de')['translations'];
		$missingEn = [];
		$missingDe = [];
		$identityDe = [];
		foreach ($this->extractPhpLiterals() as $key) {
			if ($key === '') {
				continue;
			}
			if (!array_key_exists($key, $en)) {
				$missingEn[] = $key;
			}
			if (!array_key_exists($key, $de)) {
				$missingDe[] = $key;
			} elseif (!isset(self::IDENTITY_DE_ALLOW[$key]) && $de[$key] === $key && str_contains($key, ' ') && preg_match('/[A-Za-z]{4,}/', $key)) {
				// Brand/single tokens may stay identical; multi-word English prose must be translated.
				$identityDe[] = $key;
			}
		}
		$this->assertSame([], $missingEn, 'Missing en.json keys for PHP ->t()/->n() literals');
		$this->assertSame([], $missingDe, 'Missing de.json keys for PHP ->t()/->n() literals');
		$this->assertSame(
			[],
			$identityDe,
			'Untranslated German multi-word strings (identity with EN): ' . implode(' | ', array_slice($identityDe, 0, 20))
		);
	}

	public function testPageJsLiteralsExistInBothLocales(): void
	{
		$en = $this->loadJson('en')['translations'];
		$de = $this->loadJson('de')['translations'];
		$missingEn = [];
		$missingDe = [];
		foreach ($this->extractJsLiterals() as $key) {
			if ($key === '') {
				continue;
			}
			if (!array_key_exists($key, $en)) {
				$missingEn[] = $key;
			}
			if (!array_key_exists($key, $de)) {
				$missingDe[] = $key;
			}
		}
		$this->assertSame([], $missingEn, 'Missing en.json keys for JS t()/tr() literals');
		$this->assertSame([], $missingDe, 'Missing de.json keys for JS t()/tr() literals');
	}

	public function testL10nJsRegistersMatchJson(): void
	{
		foreach (array_merge(self::LOCALES, self::VARIANT_LOCALES) as $lang) {
			$json = $this->loadJson($lang)['translations'];
			$jsPath = dirname(__DIR__, 2) . '/l10n/' . $lang . '.js';
			$this->assertFileExists($jsPath);
			$js = (string)file_get_contents($jsPath);
			$this->assertStringContainsString('OC.L10N.register(', $js);
			$this->assertStringContainsString('"customercheck"', $js);
			foreach (array_slice(array_keys($json), 0, 25) as $key) {
				$this->assertStringContainsString(json_encode($key, JSON_UNESCAPED_UNICODE), $js);
			}
		}
	}

	public function testRegionalVariantsMatchBaseKeySets(): void
	{
		$bases = [
			'en_GB' => 'en',
			'de_DE' => 'de',
			'es_EC' => 'es',
			'es_MX' => 'es',
		];
		foreach ($bases as $variant => $base) {
			$baseKeys = array_keys($this->loadJson($base)['translations']);
			$variantKeys = array_keys($this->loadJson($variant)['translations']);
			$this->assertSame(
				$baseKeys,
				$variantKeys,
				$variant . '.json must mirror ' . $base . '.json keys and order'
			);
		}
	}

	public function testCatalogsContainOnlyLiveLiterals(): void
	{
		$live = array_fill_keys(
			array_filter(array_merge($this->extractPhpLiterals(), $this->extractJsLiterals())),
			true
		);
		$enKeys = array_keys($this->loadJson('en')['translations']);
		$orphans = array_values(array_filter($enKeys, static fn (string $k): bool => !isset($live[$k])));
		$this->assertSame(
			[],
			$orphans,
			'Orphan l10n keys (run php scripts/sync-l10n-from-literals.php): '
			. implode(' | ', array_slice($orphans, 0, 15))
		);

		$mapPath = dirname(__DIR__, 2) . '/tests/fixtures/l10n-de-map.json';
		$this->assertFileExists($mapPath);
		/** @var array<string, string> $map */
		$map = json_decode((string)file_get_contents($mapPath), true, 512, JSON_THROW_ON_ERROR);
		$mapOrphans = array_values(array_filter(array_keys($map), static fn (string $k): bool => !isset($live[$k])));
		$this->assertSame(
			[],
			$mapOrphans,
			'Orphan DE map keys: ' . implode(' | ', array_slice($mapOrphans, 0, 15))
		);
		$this->assertStringNotContainsString('"Job:', (string)file_get_contents($mapPath));
		$this->assertStringNotContainsString('"Job:', (string)file_get_contents(dirname(__DIR__, 2) . '/l10n/en.json'));
	}
}
