<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Constants;

/**
 * Pure revenue definitions — revenue-overview RO-FM-01.
 *
 * No I/O. Unit + mutation tested so ARR / renewal / leak figures cannot drift
 * between Money page, Pulse, agent tool and companion glance (single writer
 * of definitions; every surface consumes summarize()).
 *
 * Row shape (plain arrays built by MoneyService from Agreement entities):
 *   kind, status, productCode, amountCents:int, startsAt:?DateTimeInterface|string,
 *   validUntil:?DateTimeInterface|string, companyId:int, supersededBy:?int,
 *   label:string, notes:?string, createdAt:?DateTimeInterface|string
 *
 * Builder judgements where the spec left a seam (documented, test-locked):
 * - futureStartsCount excludes test rows (a demo must never read as booked ARR).
 * - Test rows create no per-product bucket at all (excluded from every € figure,
 *   including a demo-only product's 0 € row) and never increment the
 *   annualisation-assumed counter.
 * - annualisationAssumedCount counts only ARR-active rows — the rows whose
 *   figure actually used the amount-as-annual assumption (spec AS-02 compares
 *   it against ARR rows). One-time/expired/future rows never inflate it.
 * - renewals windows require the same eligibility as ARR-active except the
 *   validUntil window replaces "validUntil >= today" (startsAt still <= today).
 * - meta.cancelled12mCents sums cancelled rows whose validUntil (else createdAt)
 *   falls in [today-365d, today]; UI ignores the meta key in v1.
 * - Strings that do not parse as dates count as missing dates (never throw).
 */
final class RevenueLogic
{
	/** @var list<string> */
	private const RECURRING_KINDS = ['license', 'partner'];

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return array{
	 *   totals: array<string, int>,
	 *   products: list<array<string, mixed>>,
	 *   meta: array{annualisationAssumedCount: int, cancelled12mCents: int}
	 * }
	 */
	public static function summarize(array $rows, \DateTimeInterface $today): array
	{
		$todayYmd = $today->format('Y-m-d');
		$startedFrom = $todayYmd >= '0001-01-01' ? self::addDays($todayYmd, -365) : $todayYmd;

		$totals = [
			'arrCents' => 0,
			'started12mCents' => 0,
			'started12mRecurringCents' => 0,
			'started12mOnetimeCents' => 0,
			'renewals30dCents' => 0,
			'renewals90dCents' => 0,
			'renewals365dCents' => 0,
			'activeCustomers' => 0,
			'demoCount' => 0,
			'futureStartsCount' => 0,
			'expiredNotRenewed90dCents' => 0,
			'expiredNotRenewed90dCount' => 0,
		];
		$meta = [
			'annualisationAssumedCount' => 0,
			'cancelled12mCents' => 0,
		];

		/** @var array<string, array<string, mixed>> $byProduct */
		$byProduct = [];
		/** @var array<int, true> $activeCompanies */
		$activeCompanies = [];

		foreach ($rows as $row) {
			$amount = (int)($row['amountCents'] ?? 0);
			if ($amount < 0) {
				$amount = 0;
			}
			$kind = (string)($row['kind'] ?? '');
			$status = (string)($row['status'] ?? '');
			$code = trim((string)($row['productCode'] ?? ''));
			if ($code === '') {
				$code = 'custom';
			}
			$isTest = self::isTestRow($row);
			if ($isTest) {
				// Excluded from every figure and from the product table itself:
				// a demo-only product must not render as a 0 € revenue row.
				$totals['demoCount']++;
				continue;
			}
			$startsAt = self::toDate($row['startsAt'] ?? null);
			$validUntil = self::toDate($row['validUntil'] ?? null);
			$createdAt = self::toDate($row['createdAt'] ?? null);
			[$annualised, $assumed] = self::annualisedCents($amount, $startsAt, $validUntil);
			$arrActive = self::isArrActive($row, $today);
			if ($assumed && $arrActive) {
				$meta['annualisationAssumedCount']++;
			}

			if (!isset($byProduct[$code])) {
				$byProduct[$code] = [
					'productCode' => $code,
					'arrCents' => 0,
					'sharePercent' => 0.0,
					'activeAgreements' => 0,
					'customers' => 0,
					'arpuCents' => 0,
					'started12mCents' => 0,
					'started12mOnetimeCents' => 0,
					'renewals90dCents' => 0,
					'expiredNotRenewed90dCents' => 0,
					'expiredNotRenewed90dCount' => 0,
					'annualisationAssumedCount' => 0,
					'_companies' => [],
				];
			}
			if ($assumed && $arrActive) {
				$byProduct[$code]['annualisationAssumedCount']++;
			}

			// Started-in-12m: startDate = startsAt ?? createdAt; cancelled excluded,
			// superseded included (a superseded row did start).
			$startDate = $startsAt ?? $createdAt;
			if ($status !== 'cancelled' && $startDate !== null
				&& $startDate >= $startedFrom && $startDate <= $todayYmd) {
				$totals['started12mCents'] += $amount;
				if ($kind === 'onetime') {
					$totals['started12mOnetimeCents'] += $amount;
					$byProduct[$code]['started12mOnetimeCents'] += $amount;
				} else {
					$totals['started12mRecurringCents'] += $amount;
				}
				$byProduct[$code]['started12mCents'] += $amount;
			}

			if ($status === 'cancelled') {
				$cancelDate = $validUntil ?? $createdAt;
				if ($cancelDate !== null && $cancelDate >= $startedFrom && $cancelDate <= $todayYmd) {
					$meta['cancelled12mCents'] += $amount;
				}
			}

			$recurring = in_array($kind, self::RECURRING_KINDS, true);
			$terminal = in_array($status, Constants::AGREEMENT_TERMINAL_STATUSES, true);

			// Future starts: booked, not yet ARR.
			if ($recurring && !$terminal && $amount > 0 && $startsAt !== null && $startsAt > $todayYmd) {
				$totals['futureStartsCount']++;
			}

			// Renewals windows: recurring, non-terminal, non-draft, >0, started.
			$renewalEligible = self::isRenewalEligible($row, $today);
			if ($renewalEligible && $validUntil !== null && $validUntil > $todayYmd) {
				if ($validUntil <= self::addDays($todayYmd, 30)) {
					$totals['renewals30dCents'] += $amount;
				}
				if ($validUntil <= self::addDays($todayYmd, 90)) {
					$totals['renewals90dCents'] += $amount;
					$byProduct[$code]['renewals90dCents'] += $amount;
				}
				if ($validUntil <= self::addDays($todayYmd, 365)) {
					$totals['renewals365dCents'] += $amount;
				}
			}

			// Expired, not renewed: ended within 90d, not cancelled, no successor.
			if (self::isExpiredNotRenewed($row, $today)) {
				$totals['expiredNotRenewed90dCents'] += $amount;
				$totals['expiredNotRenewed90dCount']++;
				$byProduct[$code]['expiredNotRenewed90dCents'] += $amount;
				$byProduct[$code]['expiredNotRenewed90dCount']++;
			}

			// ARR-active (date-derived, not stored-status-derived).
			if ($arrActive) {
				$companyId = (int)($row['companyId'] ?? 0);
				$totals['arrCents'] += $annualised;
				$byProduct[$code]['arrCents'] += $annualised;
				$byProduct[$code]['activeAgreements']++;
				if ($companyId > 0) {
					$activeCompanies[$companyId] = true;
					$byProduct[$code]['_companies'][$companyId] = true;
				}
			}
		}

		$totals['activeCustomers'] = count($activeCompanies);
		$totalArr = $totals['arrCents'];

		$products = array_values($byProduct);
		foreach ($products as &$p) {
			$p['customers'] = count($p['_companies']);
			unset($p['_companies']);
			$p['arpuCents'] = $p['customers'] > 0 ? intdiv((int)$p['arrCents'], (int)$p['customers']) : 0;
			$p['sharePercent'] = $totalArr > 0
				? round(((int)$p['arrCents'] / $totalArr) * 100, 1)
				: 0.0;
		}
		unset($p);

		usort($products, static function (array $a, array $b): int {
			$byArr = ((int)$b['arrCents']) <=> ((int)$a['arrCents']);
			return $byArr !== 0 ? $byArr : strcmp((string)$a['productCode'], (string)$b['productCode']);
		});

		return ['totals' => $totals, 'products' => $products, 'meta' => $meta];
	}

	/**
	 * Test/demo row: notes marker line `test-license` OR label prefix `Demo · `.
	 * Single source of truth (OP-FM-03 writes the marker; label is display).
	 *
	 * @param array<string, mixed> $row
	 */
	public static function isTestRow(array $row): bool
	{
		$label = (string)($row['label'] ?? '');
		if (str_starts_with($label, 'Demo · ')) {
			return true;
		}
		$notes = (string)($row['notes'] ?? '');
		if ($notes === '') {
			return false;
		}
		foreach (preg_split('/\r\n|\r|\n/', $notes) ?: [] as $line) {
			if (trim($line) === 'test-license') {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array{0: int, 1: bool} [annualised cents, assumption was needed]
	 */
	public static function annualisedCents(int $amountCents, ?string $startsYmd, ?string $validYmd): array
	{
		if ($amountCents <= 0) {
			return [0, false];
		}
		if ($startsYmd === null || $validYmd === null || $validYmd < $startsYmd) {
			return [$amountCents, true];
		}
		$termDays = self::daysBetween($startsYmd, $validYmd);
		if ($termDays > 400) {
			return [(int)round($amountCents * 365 / $termDays), false];
		}
		if ($termDays < 30) {
			return [$amountCents, true];
		}
		return [$amountCents, false];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function isArrActive(array $row, \DateTimeInterface $today): bool
	{
		$kind = (string)($row['kind'] ?? '');
		if (!in_array($kind, self::RECURRING_KINDS, true)) {
			return false;
		}
		$amount = (int)($row['amountCents'] ?? 0);
		if ($amount <= 0) {
			return false;
		}
		if (self::isTestRow($row)) {
			return false;
		}
		$status = (string)($row['status'] ?? '');
		if ($status === 'draft' || in_array($status, Constants::AGREEMENT_TERMINAL_STATUSES, true)) {
			return false;
		}
		$todayYmd = $today->format('Y-m-d');
		$startsAt = self::toDate($row['startsAt'] ?? null);
		if ($startsAt !== null && $startsAt > $todayYmd) {
			return false;
		}
		$validUntil = self::toDate($row['validUntil'] ?? null);
		if ($validUntil !== null && $validUntil < $todayYmd) {
			return false;
		}
		return true;
	}

	/**
	 * Renewal-window eligibility (FM-01): recurring, non-terminal, non-draft,
	 * amount > 0, not a test row, already started. The validUntil window is
	 * checked separately by the caller (see {@see renewalWindowEndYmd()}).
	 *
	 * @param array<string, mixed> $row
	 */
	public static function isRenewalEligible(array $row, \DateTimeInterface $today): bool
	{
		$kind = (string)($row['kind'] ?? '');
		if (!in_array($kind, self::RECURRING_KINDS, true)) {
			return false;
		}
		if ((int)($row['amountCents'] ?? 0) <= 0) {
			return false;
		}
		if (self::isTestRow($row)) {
			return false;
		}
		$status = (string)($row['status'] ?? '');
		if ($status === 'draft' || in_array($status, Constants::AGREEMENT_TERMINAL_STATUSES, true)) {
			return false;
		}
		$todayYmd = $today->format('Y-m-d');
		$startsAt = self::toDate($row['startsAt'] ?? null);

		return $startsAt === null || $startsAt <= $todayYmd;
	}

	/**
	 * Expired-not-renewed (FM-01): recurring, > 0, not test, validUntil within
	 * the last 90 days, not cancelled, and no successor (supersededBy empty).
	 *
	 * @param array<string, mixed> $row
	 */
	public static function isExpiredNotRenewed(array $row, \DateTimeInterface $today): bool
	{
		$kind = (string)($row['kind'] ?? '');
		if (!in_array($kind, self::RECURRING_KINDS, true)) {
			return false;
		}
		if ((int)($row['amountCents'] ?? 0) <= 0) {
			return false;
		}
		if (self::isTestRow($row)) {
			return false;
		}
		if ((string)($row['status'] ?? '') === 'cancelled') {
			return false;
		}
		$supersededBy = $row['supersededBy'] ?? null;
		if ($supersededBy !== null && (int)$supersededBy > 0) {
			return false;
		}
		$todayYmd = $today->format('Y-m-d');
		$validUntil = self::toDate($row['validUntil'] ?? null);
		if ($validUntil === null) {
			return false;
		}

		return $validUntil >= self::addDays($todayYmd, -90) && $validUntil < $todayYmd;
	}

	/** Ymd date $days after $today (renewal-window end anchor). */
	public static function renewalWindowEndYmd(\DateTimeInterface $today, int $days): string
	{
		return self::addDays($today->format('Y-m-d'), $days);
	}

	private static function toDate(mixed $value): ?string
	{
		if ($value === null || $value === '') {
			return null;
		}
		if ($value instanceof \DateTimeInterface) {
			return $value->format('Y-m-d');
		}
		if (is_string($value)) {
			$dt = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
			return $dt === false ? null : $dt->format('Y-m-d');
		}
		return null;
	}

	private static function daysBetween(string $fromYmd, string $toYmd): int
	{
		$from = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromYmd);
		$to = \DateTimeImmutable::createFromFormat('!Y-m-d', $toYmd);
		if ($from === false || $to === false) {
			return 0;
		}
		return (int)$from->diff($to)->format('%a');
	}

	private static function addDays(string $ymd, int $days): string
	{
		$dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
		if ($dt === false) {
			return $ymd;
		}
		$modifier = ($days >= 0 ? '+' : '') . $days . ' days';
		return $dt->modify($modifier)->format('Y-m-d');
	}
}
