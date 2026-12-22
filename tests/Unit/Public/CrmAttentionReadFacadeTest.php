<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Public;

use OCA\CustomerCheck\Public\CrmAttentionReadFacade;
use OCA\CustomerCheck\Service\AccessControlService;
use OCA\CustomerCheck\Service\IntakeDeadletterService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * I-07: check.attention self-facade — admin-scoped, counts-only, degrades to
 * "item omitted" on internal failure (attention must never break a host page).
 */
final class CrmAttentionReadFacadeTest extends TestCase
{
	private function facade(bool $canManage, ?array $state, ?\Throwable $stateFailure = null): CrmAttentionReadFacade
	{
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('canManageAppConfiguration')->willReturn($canManage);

		$deadletters = $this->createMock(IntakeDeadletterService::class);
		if ($stateFailure !== null) {
			$deadletters->method('state')->willThrowException($stateFailure);
		} else {
			$deadletters->method('state')->willReturn($state);
		}

		return new CrmAttentionReadFacade($acl, $deadletters, new NullLogger());
	}

	public function testAdminSeesDeadletterItem(): void
	{
		$facade = $this->facade(true, [
			'kind' => 'intake-deadletter',
			'count' => 4,
			'oldestAgeDays' => 9,
			'hash' => 'h',
			'firstSeenAt' => 1,
			'receivedAt' => 2,
		]);
		$items = $facade->itemsForActor('admin');
		self::assertCount(1, $items);
		self::assertSame('intake_deadletter', $items[0]['kind']);
		self::assertSame(4, $items[0]['count']);
		self::assertSame('attention.intake_deadletter', $items[0]['labelKey']);
		self::assertSame('warning', $items[0]['severity']);
		self::assertSame('customercheck.page.appSettings', $items[0]['deepLink']);
		self::assertSame(0, $items[0]['viewCount']);
		self::assertArrayNotHasKey('hash', $items[0]);
	}

	public function testNonAdminSeesNothing(): void
	{
		$facade = $this->facade(false, ['count' => 4]);
		self::assertSame([], $facade->itemsForActor('member'));
	}

	public function testEmptyActorSeesNothing(): void
	{
		$facade = $this->facade(true, ['count' => 4]);
		self::assertSame([], $facade->itemsForActor(''));
	}

	public function testNoStateYieldsNoItems(): void
	{
		$facade = $this->facade(true, null);
		self::assertSame([], $facade->itemsForActor('admin'));
	}

	public function testZeroCountYieldsNoItems(): void
	{
		$facade = $this->facade(true, ['count' => 0]);
		self::assertSame([], $facade->itemsForActor('admin'));
	}

	public function testInternalFailureDegradesToEmpty(): void
	{
		$facade = $this->facade(true, null, new \RuntimeException('config backend down'));
		self::assertSame([], $facade->itemsForActor('admin'));
	}
}
