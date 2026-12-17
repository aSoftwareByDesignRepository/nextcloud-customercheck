<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Service\IntakeDeadletterService;
use OCA\CustomerCheck\Service\RateLimitService;
use OCA\CustomerCheck\Service\SettingsService;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * I-07: deadletter→attention emit — token auth, rate limit, payload schema,
 * dedupe by producer hash, count=0 clears the persisted signal.
 */
final class IntakeDeadletterServiceTest extends TestCase
{
	/** @var array<string, string> */
	private array $store = [];

	private function service(?\Closure $rateAllow = null): IntakeDeadletterService
	{
		$this->store = [];

		$settings = $this->createMock(SettingsService::class);
		$settings->method('tokenMatches')->willReturnCallback(
			static fn (string $key, string $cand): bool => $key === Constants::CONFIG_DEADLETTER_TOKEN && $cand === 'good-token'
		);

		$rate = $this->createMock(RateLimitService::class);
		$rate->method('allow')->willReturnCallback(
			$rateAllow ?? static fn (string $bucket): bool => true
		);

		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $this->store[$key] ?? $default
		);
		$config->method('setAppValue')->willReturnCallback(
			function (string $app, string $key, string $value): void {
				$this->store[$key] = $value;
			}
		);
		$config->method('deleteAppValue')->willReturnCallback(
			function (string $app, string $key): void {
				unset($this->store[$key]);
			}
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);

		return new IntakeDeadletterService($settings, $rate, $config, $l10n);
	}

	private function validPayload(array $overrides = []): array
	{
		return array_merge(['count' => 3, 'oldestAgeDays' => 12, 'hash' => 'abc123'], $overrides);
	}

	public function testStoresSignalOnValidPayload(): void
	{
		$svc = $this->service();
		$res = $svc->handle('good-token', '1.2.3.4', $this->validPayload());
		self::assertTrue($res['stored']);
		self::assertFalse($res['cleared']);
		self::assertFalse($res['duplicate']);
		self::assertSame(3, $res['count']);

		$state = $svc->state();
		self::assertNotNull($state);
		self::assertSame(3, $state['count']);
		self::assertSame(12, $state['oldestAgeDays']);
		self::assertSame('abc123', $state['hash']);
		self::assertSame('intake-deadletter', $state['kind']);
		self::assertArrayNotHasKey('email', $state);
	}

	public function testBadTokenIsRejectedBeforeRateLimit(): void
	{
		$rateChecked = false;
		$svc = $this->service(static function () use (&$rateChecked): bool {
			$rateChecked = true;
			return true;
		});
		try {
			$svc->handle('wrong-token', '1.2.3.4', $this->validPayload());
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(Constants::ERR_HOOK_TOKEN_INVALID, $e->getErrorCode());
		}
		self::assertFalse($rateChecked);
		self::assertNull($svc->state());
	}

	public function testRateLimitExceeded(): void
	{
		$svc = $this->service(static fn (): bool => false);
		try {
			$svc->handle('good-token', '1.2.3.4', $this->validPayload());
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame(Constants::ERR_HOOK_RATE_LIMITED, $e->getErrorCode());
		}
	}

	public function testRejectsMalformedPayloads(): void
	{
		$svc = $this->service();
		foreach ([
			['count' => 'x', 'hash' => 'h'],
			['count' => -1, 'hash' => 'h'],
			['count' => 999999, 'hash' => 'h'],
			['count' => 1, 'oldestAgeDays' => 'bogus', 'hash' => 'h'],
			['count' => 1, 'hash' => ''],
			['count' => 1, 'hash' => str_repeat('a', 200)],
			['count' => 1, 'hash' => 'bad hash!'],
		] as $payload) {
			try {
				$svc->handle('good-token', '1.2.3.4', $payload);
				self::fail('expected ValidationException for ' . json_encode($payload));
			} catch (ValidationException) {
			}
		}
		self::assertNull($svc->state());
	}

	public function testUnchangedHashReportsDuplicateAndPreservesFirstSeen(): void
	{
		$svc = $this->service();
		$svc->handle('good-token', '1.2.3.4', $this->validPayload());
		$first = $svc->state();
		sleep(1);
		$res = $svc->handle('good-token', '1.2.3.4', $this->validPayload(['count' => 5]));
		self::assertTrue($res['stored']);
		self::assertTrue($res['duplicate']);
		$second = $svc->state();
		self::assertSame($first['firstSeenAt'], $second['firstSeenAt']);
		self::assertGreaterThanOrEqual($first['receivedAt'], $second['receivedAt']);
		self::assertSame(5, $second['count']);
	}

	public function testZeroCountClearsSignal(): void
	{
		$svc = $this->service();
		$svc->handle('good-token', '1.2.3.4', $this->validPayload());
		self::assertNotNull($svc->state());
		$res = $svc->handle('good-token', '1.2.3.4', $this->validPayload(['count' => 0]));
		self::assertTrue($res['cleared']);
		self::assertNull($svc->state());
	}

	public function testCorruptStoredStateYieldsNull(): void
	{
		$svc = $this->service();
		$this->store[Constants::CONFIG_INTAKE_DEADLETTER] = '{not-json';
		self::assertNull($svc->state());
		$this->store[Constants::CONFIG_INTAKE_DEADLETTER] = json_encode(['count' => 0]);
		self::assertNull($svc->state());
	}
}
