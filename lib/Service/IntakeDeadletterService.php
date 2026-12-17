<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\AppInfo\Application;
use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Exception\ValidationException;
use OCP\IConfig;
use OCP\IL10N;

/**
 * I-07 / conveyor: receives the website intake-spool deadletter summary
 * (counts only — `{count, oldestAgeDays, hash}`) and persists it under a
 * single unique key so `CrmAttentionReadFacade` can surface it as a
 * `check.attention` item on Today. No PII ever crosses this hook: the
 * payload schema rejects anything beyond the three counters. Deduping is
 * by the producer-supplied content hash — an unchanged deadletter set
 * refreshes `receivedAt` only and reports `duplicate`.
 */
class IntakeDeadletterService
{
	public const UNIQUE_KEY = 'intake-deadletter';

	private const MAX_COUNT = 100000;
	private const MAX_AGE_DAYS = 36500;
	private const HASH_PATTERN = '/^[0-9a-zA-Z._-]{1,128}$/';

	public function __construct(
		private readonly SettingsService $settings,
		private readonly RateLimitService $rateLimit,
		private readonly IConfig $config,
		private readonly IL10N $l10n,
	) {
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{stored:bool,cleared:bool,duplicate:bool,count:int}
	 */
	public function handle(string $token, string $clientIp, array $payload): array
	{
		if (!$this->settings->tokenMatches(Constants::CONFIG_DEADLETTER_TOKEN, $token)) {
			throw ValidationException::field(Constants::ERR_HOOK_TOKEN_INVALID, 'token', $this->l10n->t('Invalid or revoked deadletter token.'));
		}
		if (!$this->rateLimit->allow('deadletter:' . $clientIp, Constants::HOOK_RATE_LIMIT, Constants::HOOK_RATE_WINDOW_SECONDS)) {
			throw ValidationException::field(Constants::ERR_HOOK_RATE_LIMITED, 'rate', $this->l10n->t('Too many requests. Try again later.'));
		}

		$count = $payload['count'] ?? null;
		$oldestAgeDays = $payload['oldestAgeDays'] ?? 0;
		$hash = $payload['hash'] ?? '';
		if (!is_int($count) && !(is_string($count) && preg_match('/^\d+$/', $count) === 1)) {
			throw ValidationException::field(Constants::ERR_HOOK_VALIDATION, 'count', $this->l10n->t('Count must be a non-negative integer.'));
		}
		$count = (int)$count;
		$oldestAgeDays = is_numeric($oldestAgeDays) ? (int)$oldestAgeDays : -1;
		if ($count < 0 || $count > self::MAX_COUNT || $oldestAgeDays < 0 || $oldestAgeDays > self::MAX_AGE_DAYS) {
			throw ValidationException::field(Constants::ERR_HOOK_VALIDATION, 'count', $this->l10n->t('Deadletter counters out of range.'));
		}
		if (!is_string($hash) || preg_match(self::HASH_PATTERN, $hash) !== 1) {
			throw ValidationException::field(Constants::ERR_HOOK_VALIDATION, 'hash', $this->l10n->t('Hash must be 1-128 safe characters.'));
		}

		if ($count === 0) {
			$this->config->deleteAppValue(Application::APP_ID, Constants::CONFIG_INTAKE_DEADLETTER);
			return ['stored' => false, 'cleared' => true, 'duplicate' => false, 'count' => 0];
		}

		$previous = $this->state();
		$duplicate = is_array($previous) && ($previous['hash'] ?? '') === $hash;
		$now = time();
		$this->config->setAppValue(Application::APP_ID, Constants::CONFIG_INTAKE_DEADLETTER, json_encode([
			'kind' => self::UNIQUE_KEY,
			'count' => $count,
			'oldestAgeDays' => $oldestAgeDays,
			'hash' => $hash,
			'firstSeenAt' => $duplicate ? (int)($previous['firstSeenAt'] ?? $now) : $now,
			'receivedAt' => $now,
		], JSON_THROW_ON_ERROR));

		return ['stored' => true, 'cleared' => false, 'duplicate' => $duplicate, 'count' => $count];
	}

	/**
	 * @return array{kind:string,count:int,oldestAgeDays:int,hash:string,firstSeenAt:int,receivedAt:int}|null
	 */
	public function state(): ?array
	{
		$raw = $this->config->getAppValue(Application::APP_ID, Constants::CONFIG_INTAKE_DEADLETTER, '');
		if ($raw === '') {
			return null;
		}
		try {
			$state = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
		} catch (\Throwable) {
			return null;
		}
		if (!is_array($state) || (int)($state['count'] ?? 0) <= 0) {
			return null;
		}
		return $state;
	}
}
