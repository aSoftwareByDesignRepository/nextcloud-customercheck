<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Service\FilesAccessService;
use OCA\CustomerCheck\Service\MailboxService;
use OCA\CustomerCheck\Service\MailDraftService;
use OCA\CustomerCheck\Service\MailSendService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Staging lifecycle: when the draft row that still needs staged device-upload
 * copies goes away (user discard / TTL purge), the app-created copies in
 * CustomerCheck/Mail Outbound must be cleaned — otherwise every abandoned
 * draft permanently leaks a private file copy into the actor's Files tree.
 */
final class MailDraftStagedCleanupTest extends TestCase
{
	private function l10n(): IL10N
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		return $l10n;
	}

	/**
	 * Fluent QB double that serves one select result-set and counts deletes.
	 *
	 * @param list<array<string,mixed>> $selectRows
	 */
	private function qb(array $selectRows, int &$deletes): object
	{
		return new class ($selectRows, $deletes) {
			public function __construct(private array $rows, private int &$deletes) {}
			public function select(...$a) { return $this; }
			public function from(...$a) { return $this; }
			public function leftJoin(...$a) { return $this; }
			public function delete(...$a) { return $this; }
			public function update(...$a) { return $this; }
			public function set(...$a) { return $this; }
			public function where(...$a) { return $this; }
			public function andWhere(...$a) { return $this; }
			public function orderBy(...$a) { return $this; }
			public function setMaxResults(...$a) { return $this; }
			public function expr() {
				return new class {
					public function eq(...$a) { return 'eq'; }
					public function isNull(...$a) { return 'isnull'; }
					public function isNotNull(...$a) { return 'notnull'; }
					public function lt(...$a) { return 'lt'; }
				};
			}
			public function createNamedParameter($v) { return $v; }
			public function executeQuery() {
				return new class ($this->rows) {
					private int $n = 0;
					public function __construct(private array $rows) {}
					public function fetch() {
						return $this->rows[$this->n++] ?? false;
					}
					public function closeCursor(): void {}
				};
			}
			public function executeStatement(): int
			{
				$this->deletes++;
				return 1;
			}
		};
	}

	private function draftRow(array $overrides = []): array
	{
		return array_merge([
			'id' => 5,
			'mailbox_id' => 2,
			'company_id' => null,
			'to_addrs' => 'ada@example.com',
			'subject' => 'Hello',
			'created_by' => 'ae',
			'created_at' => '2026-07-01 10:00:00',
			'updated_at' => '2026-07-01 10:01:00',
			'mailbox_kind' => 'team',
			'mailbox_owner' => null,
			'attachment_file_ids' => '[55,56]',
		], $overrides);
	}

	public function testDeleteFailedCleansStagedAttachments(): void
	{
		$deletes = 0;
		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		$qb = $this->qb([$this->draftRow()], $deletes);
		$db->method('getQueryBuilder')->willReturn($qb);

		$files = $this->createMock(FilesAccessService::class);
		$files->expects($this->exactly(2))
			->method('deleteStagedOutboundAttachment')
			->withConsecutive(
				['ae', 55],
				['ae', 56],
			)
			->willReturn(true);

		$mailboxes = $this->createMock(MailboxService::class);
		$svc = new MailDraftService(
			$db,
			$this->createMock(MailSendService::class),
			$mailboxes,
			$this->createMock(ITimeFactory::class),
			$this->l10n(),
			null,
			$files,
		);

		$svc->deleteFailed(3, 5, 'ae');
		$this->assertSame(1, $deletes);
	}

	public function testPurgeStaleCleansStagedAttachmentsOfAgedDrafts(): void
	{
		$deletes = 0;
		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		// Both the aged-failed select and the hollow-claim select return the
		// same single row shape; created_by/attachment ids drive the cleanup.
		$qb = $this->qb([$this->draftRow()], $deletes);
		$db->method('getQueryBuilder')->willReturn($qb);

		$files = $this->createMock(FilesAccessService::class);
		$files->expects($this->atLeastOnce())
			->method('deleteStagedOutboundAttachment')
			->with('ae', $this->logicalOr($this->equalTo(55), $this->equalTo(56)))
			->willReturn(true);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-01 00:00:00'));

		$svc = new MailDraftService(
			$db,
			$this->createMock(MailSendService::class),
			$this->createMock(MailboxService::class),
			$time,
			$this->l10n(),
			null,
			$files,
		);

		$out = $svc->purgeStale(10);
		$this->assertGreaterThan(0, $out['failedDrafts'] + $out['hollowClaims']);
	}

	public function testDraftWithoutAttachmentIdsCleansNothing(): void
	{
		$deletes = 0;
		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		$qb = $this->qb([$this->draftRow(['attachment_file_ids' => null])], $deletes);
		$db->method('getQueryBuilder')->willReturn($qb);

		$files = $this->createMock(FilesAccessService::class);
		$files->expects($this->never())->method('deleteStagedOutboundAttachment');

		$svc = new MailDraftService(
			$db,
			$this->createMock(MailSendService::class),
			$this->createMock(MailboxService::class),
			$this->createMock(ITimeFactory::class),
			$this->l10n(),
			null,
			$files,
		);

		$svc->deleteFailed(3, 5, 'ae');
	}

	public function testMailSendServiceCleansStagedCopiesAfterDurableSmtpAck(): void
	{
		// Wiring contract: the cleanup must run only after the SMTP ACK is
		// durable (never before dispatch — a failed send must keep the bytes
		// for the draft retry path).
		$src = (string)file_get_contents(\dirname(__DIR__, 3) . '/lib/Service/MailSendService.php');
		$ack = strpos($src, 'markSmtpAcked($claimId)');
		$cleanup = strpos($src, 'cleanupStagedOutboundAttachments($actor, $attachments)');
		$this->assertNotFalse($ack, 'smtp ack marker missing');
		$this->assertNotFalse($cleanup, 'post-send staged cleanup missing');
		$this->assertGreaterThan($ack, $cleanup, 'staged cleanup must run after the durable SMTP ack');
		$this->assertStringContainsString('deleteStagedOutboundAttachment', $src);
	}
}
