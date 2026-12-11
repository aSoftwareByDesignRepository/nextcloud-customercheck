<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\PersonMapper;

/**
 * Deterministic company match precedence — PSD §8.6.
 *
 *  1. Exact slug / customerId
 *  2. Case-insensitive company name
 *  3. Primary (or any) contact email
 *
 * Ambiguity (two distinct companies match different signals, or two name hits)
 * never auto-resolves: the row is flagged `needs_decision`.
 */
class ImportMatcher
{
	/** SU-FM-10: variant candidates are review hints only — never auto-link. */
	public const VARIANT_VIAS = ['email-domain', 'pc-customer-id', 'slug-variant'];
	public const MAX_VARIANT_CANDIDATES = 3;

	/** @var list<string> Domains too generic to signal one company (FM-10b). */
	private const FREEMAIL_DOMAINS = [
		'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com',
		'yahoo.com', 'yahoo.de', 'gmx.de', 'gmx.net', 'gmx.com', 'web.de',
		'freenet.de', 't-online.de', 'icloud.com', 'me.com', 'proton.me',
		'protonmail.com', 'aol.com', 'mail.com',
		// RFC 6761/2606 reserved domains can never be a real company domain,
		// so a shared @example.test (fixture/leftover rows) must not turn an
		// unrelated import into needs_decision.
		'example.com', 'example.net', 'example.org', 'localhost',
	];

	/** @var list<string> Reserved special-use TLD suffixes (RFC 6761). */
	private const RESERVED_DOMAIN_SUFFIXES = ['.test', '.invalid', '.localhost', '.example'];

	private static function isGenericDomain(string $domain): bool
	{
		if (in_array($domain, self::FREEMAIL_DOMAINS, true)) {
			return true;
		}
		foreach (self::RESERVED_DOMAIN_SUFFIXES as $suffix) {
			if (str_ends_with($domain, $suffix)) {
				return true;
			}
		}
		return false;
	}

	public function __construct(
		private readonly CompanyMapper $companyMapper,
		private readonly PersonMapper $personMapper,
		private readonly SlugService $slugService,
	) {
	}

	/**
	 * @param array{slug?:string,customerId?:string,companyName?:string,name?:string,email?:string} $row
	 * @return array{
	 *   action: 'create'|'link'|'skip'|'needs_decision',
	 *   companyId: int|null,
	 *   companyName: string|null,
	 *   companySlug: string|null,
	 *   candidates: list<array{id:int,slug:string,name:string,via:string}>,
	 *   suggestedSlug: string
	 * }
	 */
	public function match(array $row, int $workspaceId): array
	{
		$slug = mb_strtolower(trim((string)($row['slug'] ?? $row['customerId'] ?? '')));
		$name = trim((string)($row['companyName'] ?? $row['name'] ?? ''));
		$email = mb_strtolower(trim((string)($row['email'] ?? '')));
		// Fail closed — never match across books (§3.3 / §8.6).
		$ws = $workspaceId > 0 ? $workspaceId : 0;
		if ($ws <= 0) {
			return [
				'action' => 'needs_decision',
				'companyId' => null,
				'companyName' => null,
				'companySlug' => null,
				'candidates' => [],
				'suggestedSlug' => $slug !== '' && SlugService::isValid($slug)
					? $slug
					: $this->slugService->suggestUnique($name !== '' ? $name : 'company'),
				'slugVariantsTried' => [],
			];
		}

		$candidates = [];
		$seen = [];
		// Explicit slug exists but is not linkable (archived or other workspace).
		// Never suggest it for create — global slug uniqueness would throw SLUG_TAKEN.
		$slugBlockedForCreate = false;

		if ($slug !== '' && SlugService::isValid($slug)) {
			$bySlug = $this->companyMapper->findBySlug($slug);
			if ($bySlug !== null) {
				if ((int)($bySlug->getWorkspaceId() ?? 0) === $ws && !$bySlug->isArchived()) {
					$this->addCandidate($candidates, $seen, $bySlug, 'slug');
				} else {
					$slugBlockedForCreate = true;
				}
			}
		}

		if ($name !== '') {
			foreach ($this->companyMapper->search(['search' => $name, 'workspaceId' => $ws], 20, 0) as $company) {
				if (mb_strtolower((string)$company->getName()) === mb_strtolower($name)) {
					$this->addCandidate($candidates, $seen, $company, 'name');
				}
			}
		}

		if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
			foreach ($this->personMapper->findByEmail($email, $ws) as $person) {
				try {
					$company = $this->companyMapper->findById((int)$person->getCompanyId());
					if ((int)($company->getWorkspaceId() ?? 0) !== $ws) {
						continue;
					}
					$this->addCandidate($candidates, $seen, $company, 'email');
				} catch (\Throwable) {
				}
			}
		}

		$suggestedSlug = ($slug !== '' && SlugService::isValid($slug) && !$slugBlockedForCreate)
			? $slug
			: $this->slugService->suggestUnique($name !== '' ? $name : ($slug !== '' ? $slug : 'company'));

		if ($candidates === []) {
			// SU-FM-10: exact signals missed — deterministic review candidates
			// (email-domain > pc-customer-id > slug-variant, capped at 3).
			// Variant hits NEVER auto-link/auto-merge: needs_decision only.
			$slugVariantsTried = self::slugVariants($name);
			$variantCandidates = $this->variantCandidates($row, $ws, $email, $slugVariantsTried);
			if ($variantCandidates !== []) {
				return [
					'action' => 'needs_decision',
					'companyId' => null,
					'companyName' => null,
					'companySlug' => null,
					'candidates' => $variantCandidates,
					'suggestedSlug' => $suggestedSlug,
					'slugVariantsTried' => $slugVariantsTried,
				];
			}
			return [
				'action' => 'create',
				'companyId' => null,
				'companyName' => null,
				'companySlug' => null,
				'candidates' => [],
				'suggestedSlug' => $suggestedSlug,
				'slugVariantsTried' => $slugVariantsTried,
			];
		}

		if (count($candidates) === 1) {
			return [
				'action' => 'link',
				'companyId' => $candidates[0]['id'],
				'companyName' => $candidates[0]['name'],
				'companySlug' => $candidates[0]['slug'],
				'candidates' => $candidates,
				'suggestedSlug' => $suggestedSlug,
				'slugVariantsTried' => [],
			];
		}

		return [
			'action' => 'needs_decision',
			'companyId' => null,
			'companyName' => null,
			'companySlug' => null,
			'candidates' => $candidates,
			'suggestedSlug' => $suggestedSlug,
			'slugVariantsTried' => [],
		];
	}

	/**
	 * SU-FM-10a: slug spellings tried for a name — canonical ae-expanded
	 * form plus the plain-strip form (ä→a) other systems produce.
	 *
	 * @return list<string>
	 */
	public static function slugVariants(string $name): array
	{
		$name = trim($name);
		if ($name === '') {
			return [];
		}
		$plain = strtr($name, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'Ä' => 'a', 'Ö' => 'o', 'Ü' => 'u', 'ß' => 'ss', 'ẞ' => 'ss']);
		$variants = [];
		foreach ([SlugService::slugify($name), SlugService::slugify($plain)] as $variant) {
			if ($variant !== '' && !in_array($variant, $variants, true)) {
				$variants[] = $variant;
			}
		}
		return $variants;
	}

	/**
	 * SU-FM-10 variant pools in signal-strength order: email-domain,
	 * then pc-customer-id, then slug-variant. Read-only — a matcher call
	 * never creates companies, so concurrent scans cannot duplicate rows.
	 *
	 * @param list<string> $slugVariantsTried
	 * @return list<array{id:int,slug:string,name:string,via:string}>
	 */
	private function variantCandidates(array $row, int $ws, string $email, array $slugVariantsTried): array
	{
		$pools = [[], [], []];
		$seen = [];

		// (b) shared email domain with an existing non-freemail company.
		$domain = '';
		if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$at = strrpos($email, '@');
			$domain = $at !== false ? mb_strtolower(trim(substr($email, $at + 1))) : '';
		}
		if ($domain !== '' && !self::isGenericDomain($domain)) {
			$persons = $this->personMapper->search(['search' => '@' . $domain, 'workspaceId' => $ws], 20, 0) ?: [];
			foreach ($persons as $person) {
				$personEmail = mb_strtolower(trim((string)$person->getEmail()));
				$pAt = strrpos($personEmail, '@');
				if ($pAt === false || substr($personEmail, $pAt + 1) !== $domain) {
					continue;
				}
				try {
					$company = $this->companyMapper->findById((int)$person->getCompanyId());
				} catch (\Throwable) {
					continue;
				}
				if ((int)($company->getWorkspaceId() ?? 0) === $ws) {
					$this->addCandidate($pools[0], $seen, $company, 'email-domain');
				}
			}
		}

		// (c) same pc_customer_id where the row carries one.
		$pcId = (int)($row['pcCustomerId'] ?? $row['pc_customer_id'] ?? 0);
		if ($pcId > 0) {
			$company = $this->companyMapper->findByPcCustomerId($pcId);
			if ($company !== null && (int)($company->getWorkspaceId() ?? 0) === $ws) {
				$this->addCandidate($pools[1], $seen, $company, 'pc-customer-id');
			}
		}

		// (a) ae-expanded / plain-strip slug spellings of the incoming name.
		foreach ($slugVariantsTried as $variant) {
			$company = $this->companyMapper->findBySlug($variant);
			if ($company !== null && (int)($company->getWorkspaceId() ?? 0) === $ws) {
				$this->addCandidate($pools[2], $seen, $company, 'slug-variant');
			}
		}

		$merged = [];
		foreach ($pools as $pool) {
			foreach ($pool as $candidate) {
				$merged[] = $candidate;
				if (count($merged) >= self::MAX_VARIANT_CANDIDATES) {
					return $merged;
				}
			}
		}
		return $merged;
	}

	/**
	 * @param list<array{id:int,slug:string,name:string,via:string}> $candidates
	 * @param array<int, true> $seen
	 */
	private function addCandidate(array &$candidates, array &$seen, Company $company, string $via): void
	{
		if ($company->isArchived()) {
			return;
		}
		$id = (int)$company->getId();
		if (isset($seen[$id])) {
			return;
		}
		$seen[$id] = true;
		$candidates[] = [
			'id' => $id,
			'slug' => (string)$company->getSlug(),
			'name' => (string)$company->getName(),
			'via' => $via,
		];
	}
}
