<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Db;

use PHPUnit\Framework\TestCase;

/**
 * Contact emails must be trimmed + lowercased on write and lookup.
 */
final class PersonMapperEmailNormalizeTest extends TestCase
{
	public function testInsertAndUpdateNormalizeStoredEmail(): void
	{
		$src = (string)file_get_contents(dirname(__DIR__, 3) . '/lib/Db/PersonMapper.php');
		$this->assertStringContainsString('function normalizeStoredEmail', $src);
		$this->assertStringContainsString('$entity->setEmail(self::normalizeStoredEmail($entity->getEmail()));', $src);
		$this->assertGreaterThanOrEqual(2, substr_count($src, 'normalizeStoredEmail($entity->getEmail())'));
	}

	public function testFindByEmailComparesNormalizedLowerEmail(): void
	{
		$src = (string)file_get_contents(dirname(__DIR__, 3) . '/lib/Db/PersonMapper.php');
		$this->assertStringContainsString('$email = mb_strtolower(trim($email));', $src);
		$this->assertStringContainsString("\$qb->func()->lower('p.email')", $src);
		$this->assertStringNotContainsString("\$qb->func()->trim(", $src);
	}

	public function testFindByEmailFailsClosedWithoutWorkspaceOrEmail(): void
	{
		$db = $this->createMock(\OCP\IDBConnection::class);
		$db->expects($this->never())->method('getQueryBuilder');
		$mapper = new \OCA\CustomerCheck\Db\PersonMapper($db);

		$this->assertSame([], $mapper->findByEmail('ada@example.com', 0));
		$this->assertSame([], $mapper->findByEmail('   ', 7));
	}
}
