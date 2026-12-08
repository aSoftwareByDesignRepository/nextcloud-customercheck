<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\PersonMapper;

/**
 * Narrow read-only contact lookup for BookingCheck (FM-03 / D4+D5).
 *
 * Returns only fields needed to prefill a booking buyer form. No writes.
 * User-scoped: only contacts in workspaces the current user can access.
 */
class BookingContactLookupService
{
	public function __construct(
		private readonly PersonMapper $persons,
		private readonly WorkspaceService $workspaces,
		private readonly CompanyMapper $companies,
	) {
	}

	/**
	 * @return list<array{name:string,email:string,companyName:string,phone:string,locale:string}>
	 */
	public function searchBookingContacts(string $query, int $limit, string $userId): array
	{
		$query = trim($query);
		$limit = max(1, min($limit, 10));
		if ($userId === '' || mb_strlen($query) < 2) {
			return [];
		}

		$workspaceIds = [];
		foreach ($this->workspaces->listForUser($userId) as $ws) {
			$id = (int)$ws->getId();
			if ($id > 0) {
				$workspaceIds[] = $id;
			}
		}
		if ($workspaceIds === []) {
			return [];
		}

		$rows = $this->persons->search([
			'search' => $query,
			'workspaceIds' => $workspaceIds,
		], max($limit * 5, 20), 0);

		$companyNames = [];
		$out = [];
		$seen = [];
		foreach ($rows as $person) {
			if ((string)$person->getStatus() !== 'active') {
				continue;
			}
			$email = mb_strtolower(trim((string)($person->getEmail() ?? '')));
			if ($email === '' || isset($seen[$email])) {
				continue;
			}
			$name = trim((string)$person->getName());
			if ($name === '') {
				continue;
			}
			$seen[$email] = true;
			$companyId = (int)$person->getCompanyId();
			$out[] = [
				'name' => $name,
				'email' => (string)($person->getEmail() ?? ''),
				'companyName' => $this->companyName($companyId, $companyNames),
				'phone' => trim((string)($person->getPhone() ?? '')),
				'locale' => '',
			];
			if (count($out) >= $limit) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Resolve a person's company name once per request; missing/archived
	 * companies map to '' (the form keeps whatever the user typed).
	 *
	 * @param array<int,string> $cache
	 */
	private function companyName(int $companyId, array &$cache): string
	{
		if ($companyId <= 0) {
			return '';
		}
		if (!array_key_exists($companyId, $cache)) {
			try {
				$cache[$companyId] = trim((string)$this->companies->findById($companyId)->getName());
			} catch (\Throwable) {
				$cache[$companyId] = '';
			}
		}
		return $cache[$companyId];
	}
}
