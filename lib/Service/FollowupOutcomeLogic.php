<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Constants;

/**
 * Pure follow-up outcome vocabulary rules (AI Revenue Operator FM-05/FM-06).
 *
 * No I/O. One writer (ActivityService prepends on agent completion), one
 * read-only parser shared by aggregation (FM-06) and the later column
 * migration backfill (FM-10). Mutation-testable pure functions.
 */
final class FollowupOutcomeLogic
{
	public const DAYS_MIN = 7;
	public const DAYS_MAX = 90;
	public const DAYS_DEFAULT = 28;

	/** Aggregation bucket for outcome lines whose code is not in the closed set. */
	public const OTHER_BUCKET = '_other';

	/** Aggregation stage bucket for activities without a linked deal. */
	public const NO_STAGE_BUCKET = '_none';

	public static function isValidCode(string $code): bool
	{
		return in_array($code, Constants::FOLLOWUP_OUTCOME_CODES, true);
	}

	/**
	 * First `outcome:<code>` *line* in the details wins; anything after it is
	 * untouched human text. Code is returned raw (validation decides whether
	 * it belongs to the closed set) so aggregation can bucket unknowns.
	 */
	public static function parse(?string $details): ?string
	{
		if ($details === null || trim($details) === '') {
			return null;
		}
		foreach (preg_split('/\r\n|\r|\n/', $details) ?: [] as $line) {
			$line = trim($line);
			if (str_starts_with($line, 'outcome:')) {
				$code = trim(substr($line, strlen('outcome:')));
				return $code !== '' ? $code : null;
			}
		}
		return null;
	}

	/**
	 * Prepend `outcome:<code>` as the first details line. An existing first
	 * outcome line is replaced (the agent-recorded code is the newest fact);
	 * any later `outcome:` lines in free text stay untouched (parser takes
	 * the first match, which is now this one).
	 */
	public static function prepend(string $code, ?string $details): string
	{
		$rest = trim((string)$details);
		if ($rest !== '') {
			$lines = preg_split('/\r\n|\r|\n/', $rest) ?: [];
			$first = trim((string)($lines[0] ?? ''));
			if (str_starts_with($first, 'outcome:')) {
				array_shift($lines);
				$rest = trim(implode("\n", $lines));
			}
		}
		$line = 'outcome:' . $code;
		return $rest === '' ? $line : $line . "\n" . $rest;
	}

	public static function clampDays(int $days): int
	{
		if ($days <= 0) {
			return self::DAYS_DEFAULT;
		}
		return max(self::DAYS_MIN, min(self::DAYS_MAX, $days));
	}

	/**
	 * Count coded outcomes over completed-activity rows.
	 *
	 * Rows without an outcome line are excluded (callers window-filter by
	 * done_at + workspace before this pure step). Unknown codes count under
	 * `_other`; activities without a deal stage count under `_none`.
	 *
	 * @param list<array{details?: ?string, stage?: ?string}> $rows
	 * @return array{total:int, byOutcome:array<string,int>, byStage:array<string,int>}
	 */
	public static function aggregate(array $rows): array
	{
		$byOutcome = [];
		$byStage = [];
		$total = 0;
		foreach ($rows as $row) {
			$code = self::parse($row['details'] ?? null);
			if ($code === null) {
				continue;
			}
			$bucket = self::isValidCode($code) ? $code : self::OTHER_BUCKET;
			$stage = trim((string)($row['stage'] ?? ''));
			if ($stage === '') {
				$stage = self::NO_STAGE_BUCKET;
			}
			$byOutcome[$bucket] = ($byOutcome[$bucket] ?? 0) + 1;
			$byStage[$stage] = ($byStage[$stage] ?? 0) + 1;
			$total++;
		}
		ksort($byOutcome);
		ksort($byStage);
		return ['total' => $total, 'byOutcome' => $byOutcome, 'byStage' => $byStage];
	}

	private function __construct()
	{
	}
}
