<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Service\EntityRevisionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class EntityRevisionPurgeTest extends TestCase
{
	public function testPurgeNoopsWhenTableMissing(): void
	{
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('tableExists')->with('crm_entity_rev')->willReturn(false);
		$db->expects($this->never())->method('getQueryBuilder');
		$svc = new EntityRevisionService($db, $this->createMock(ITimeFactory::class));
		$this->assertSame(0, $svc->purgeOlderThanDays(90));
	}

	public function testPurgeDeletesSelectedIdsAsOneArrayParameter(): void
	{
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('lt')->willReturn('lt');
		$expr->method('in')->willReturn('in');

		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnOnConsecutiveCalls(['id' => 7], ['id' => 8], false);
		$result->method('closeCursor');

		$select = $this->createMock(IQueryBuilder::class);
		$select->method('expr')->willReturn($expr);
		$select->method('createNamedParameter')->willReturnArgument(0);
		$select->method('select')->willReturnSelf();
		$select->method('from')->willReturnSelf();
		$select->method('where')->willReturnSelf();
		$select->method('orderBy')->willReturnSelf();
		$select->method('setMaxResults')->willReturnSelf();
		$select->method('executeQuery')->willReturn($result);

		$delete = $this->createMock(IQueryBuilder::class);
		$delete->method('expr')->willReturn($expr);
		// The whole id list is one PARAM_INT_ARRAY parameter. Per-id named
		// parameters (the old ':rid0' loop) are bound without a leading
		// colon and end up as bare identifiers in WHERE.
		$delete->expects($this->once())
			->method('createNamedParameter')
			->with([7, 8], IQueryBuilder::PARAM_INT_ARRAY)
			->willReturnArgument(0);
		$delete->expects($this->once())->method('delete')->with('crm_entity_rev')->willReturnSelf();
		$delete->method('where')->willReturnSelf();
		$delete->expects($this->once())->method('executeStatement')->willReturn(2);

		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		$db->method('getQueryBuilder')->willReturnOnConsecutiveCalls($select, $delete);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-08-02T00:00:00+00:00'));

		$svc = new EntityRevisionService($db, $time);
		$this->assertSame(2, $svc->purgeOlderThanDays(90, 500));
	}

	public function testPurgeChunksBeyondTheParameterLimit(): void
	{
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('lt')->willReturn('lt');
		$expr->method('in')->willReturn('in');

		$rows = [];
		for ($i = 1; $i <= 1001; $i++) {
			$rows[] = ['id' => $i];
		}
		$rows[] = false;
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnCallback(static function () use (&$rows) {
			return array_shift($rows);
		});
		$result->method('closeCursor');

		$select = $this->createMock(IQueryBuilder::class);
		$select->method('expr')->willReturn($expr);
		$select->method('createNamedParameter')->willReturnArgument(0);
		$select->method('select')->willReturnSelf();
		$select->method('from')->willReturnSelf();
		$select->method('where')->willReturnSelf();
		$select->method('orderBy')->willReturnSelf();
		$select->method('setMaxResults')->willReturnSelf();
		$select->method('executeQuery')->willReturn($result);

		$sizes = [];
		$deletes = [];
		for ($chunk = 0; $chunk < 2; $chunk++) {
			$delete = $this->createMock(IQueryBuilder::class);
			$delete->method('expr')->willReturn($expr);
			$delete->method('createNamedParameter')->willReturnCallback(static function (array $ids, int $type) use (&$sizes): array {
				$sizes[] = [count($ids), $type];
				return $ids;
			});
			$delete->method('delete')->willReturnSelf();
			$delete->method('where')->willReturnSelf();
			$delete->method('executeStatement')->willReturnCallback(static function () use (&$sizes): int {
				return $sizes[count($sizes) - 1][0];
			});
			$deletes[] = $delete;
		}

		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		$db->method('getQueryBuilder')->willReturnOnConsecutiveCalls($select, ...$deletes);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-08-02T00:00:00+00:00'));

		$svc = new EntityRevisionService($db, $time);
		$this->assertSame(1001, $svc->purgeOlderThanDays(90, 2000));
		$this->assertSame([[1000, IQueryBuilder::PARAM_INT_ARRAY], [1, IQueryBuilder::PARAM_INT_ARRAY]], $sizes);
	}
}
