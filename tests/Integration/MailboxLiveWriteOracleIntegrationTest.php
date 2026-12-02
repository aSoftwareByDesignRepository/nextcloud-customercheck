<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Integration;

use OCA\CustomerCheck\Db\Workspace;
use OCA\CustomerCheck\Db\WorkspaceMapper;
use OCA\CustomerCheck\Service\MailboxSyncService;
use OCA\CustomerCheck\Service\PersonalMailService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCA\CustomerCheck\Support\SharedMailboxSmtpClient;
use OCA\CustomerCheck\Tests\Support\DbCascade;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Live public-provider mailbox write oracle. Ethereal is a disposable public
 * test mailbox service; no production credentials or customer data are used.
 * The test skips when outbound network access is unavailable.
 *
 * @group integration
 */
final class MailboxLiveWriteOracleIntegrationTest extends TestCase
{
	private string $suffix = '';
	private int $workspaceId = 0;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud runtime required');
		}
		\OC_App::loadApp('customercheck');
		$this->suffix = substr(bin2hex(random_bytes(4)), 0, 8);
		$this->workspaceId = $this->insertWorkspace();
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server) && $this->workspaceId > 0) {
			try {
				DbCascade::workspace($this->workspaceId);
			} catch (\Throwable) {
			}
		}
		parent::tearDown();
	}

	public function testLiveConnectTestSyncAndWorkspaceSyncDurableRows(): void
	{
		$account = $this->createEtherealAccount();
		if ($account === null) {
			$this->markTestSkipped('public Ethereal test-mailbox service unreachable');
		}
		$user = (string)$account['user'];
		$pass = (string)$account['pass'];
		$subject = 'CUC live oracle ' . $this->suffix;

		try {
			SharedMailboxSmtpClient::send([
				'host' => 'smtp.ethereal.email',
				'port' => 587,
				'enc' => 'tls',
				'username' => $user,
				'password' => $pass,
				'from' => $user,
				'fromName' => 'CUC Oracle',
				'to' => $user,
				'subject' => $subject,
				'body' => 'live mailbox sync oracle body ' . $this->suffix,
			]);
		} catch (\Throwable) {
			$this->markTestSkipped('public Ethereal SMTP send unavailable');
		}

		$ws = \OC::$server->get(WorkspaceService::class);
		$ws->updateSettings($this->workspaceId, ['personalMailEnabled' => true, 'personalMailDsgvoAck' => true]);
		$personal = \OC::$server->get(PersonalMailService::class);
		$connected = $personal->connectImap($this->workspaceId, 'admin', [
			'emailAddress' => $user,
			'username' => $user,
			'password' => $pass,
			'imapHost' => 'imap.ethereal.email',
			'imapPort' => 993,
			'imapEnc' => 'ssl',
			'smtpHost' => 'smtp.ethereal.email',
			'smtpPort' => 587,
			'smtpEnc' => 'tls',
			'label' => 'Live oracle',
			'dsgvoAck' => true,
		]);
		$mailboxId = (int)($connected['id'] ?? 0);
		self::assertGreaterThan(0, $mailboxId);
		$mine = array_values(array_filter(
			$personal->listMine($this->workspaceId, 'admin'),
			static fn(array $row): bool => (int)$row['id'] === $mailboxId,
		));
		self::assertSame($user, (string)($mine[0]['emailAddress'] ?? ''), 'connectPersonalMailbox must durably persist the mailbox row');
		print("\nwrite_oracle.persona_api_connectPersonalMailbox.PersonalMailService_connectImap.mailbox_row_reread\n");
		print("write_oracle.mobile_mail_connectPersonalMailbox.PersonalMailService_connectImap.mailbox_row_reread\n");

		$sync = \OC::$server->get(MailboxSyncService::class);
		$probe = $sync->testConnection([
			'imapHost' => 'imap.ethereal.email',
			'imapPort' => 993,
			'imapEnc' => 'ssl',
			'username' => $user,
			'password' => $pass,
			'workspaceId' => $this->workspaceId,
		]);
		self::assertTrue((bool)$probe['ok'], 'live IMAP testConnection must succeed: ' . (string)($probe['message'] ?? ''));
		self::assertContains('INBOX', (array)($probe['folders'] ?? []));
		print("write_oracle.persona_api_testMailbox.MailboxSyncService_testConnection.live_login_effect\n");

		$db = \OC::$server->get(IDBConnection::class);
		$ingestOk = false;
		$one = ['status' => 'error', 'ingested' => 0];
		for ($attempt = 0; $attempt < 5 && !$ingestOk; $attempt++) {
			if ($attempt > 0) {
				sleep(2);
			}
			$one = $sync->syncOne($mailboxId, $this->workspaceId);
			$qb = $db->getQueryBuilder();
			$qb->select('id', 'subject', 'direction')->from('crm_mail_msg')
				->where($qb->expr()->eq('mailbox_id', $qb->createNamedParameter($mailboxId)))
				->andWhere($qb->expr()->eq('subject', $qb->createNamedParameter($subject)))
				->setMaxResults(1);
			$ingestOk = $qb->executeQuery()->fetch() !== false;
		}
		self::assertSame('ok', (string)$one['status'], 'live syncOne must complete');
		self::assertTrue($ingestOk, 'live syncOne must durably ingest the sent message row');
		$qb = $db->getQueryBuilder();
		$qb->select('status', 'last_sync_at')->from('crm_mailbox')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($mailboxId)));
		$box = $qb->executeQuery()->fetch();
		self::assertSame('ok', (string)$box['status']);
		self::assertNotEmpty($box['last_sync_at'], 'syncMailbox must durably write last_sync_at');
		print("write_oracle.persona_api_syncMailbox.MailboxSyncService_syncOne.ingested_row_and_last_sync_reread\n");
		print("write_oracle.persona_api_syncPersonalMailbox.MailboxSyncService_syncOne.ingested_row_and_last_sync_reread\n");
		print("write_oracle.mobile_mail_syncPersonalMailbox.MailboxSyncService_syncOne.ingested_row_and_last_sync_reread\n");

		$all = $sync->syncWorkspace($this->workspaceId);
		self::assertGreaterThanOrEqual(1, (int)($all['attempted'] ?? 0));
		$qb = $db->getQueryBuilder();
		$qb->select('status', 'last_sync_at')->from('crm_mailbox')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($mailboxId)));
		$boxAfterAll = $qb->executeQuery()->fetch();
		self::assertSame('ok', (string)$boxAfterAll['status']);
		self::assertNotEmpty($boxAfterAll['last_sync_at'], 'syncAllMailboxes must durably aggregate mailbox sync state');
		print("write_oracle.persona_api_syncAllMailboxes.MailboxSyncService_syncWorkspace.last_sync_reread\n");
	}

	/** @return array{user:string,pass:string}|null */
	private function createEtherealAccount(): ?array
	{
		$payload = json_encode(['requestor' => 'customercheck-atlas', 'version' => 'integration'], JSON_THROW_ON_ERROR);
		$ctx = stream_context_create(['http' => [
			'method' => 'POST',
			'header' => "Content-Type: application/json\r\n",
			'content' => $payload,
			'timeout' => 15,
		]]);
		$raw = @file_get_contents('https://api.nodemailer.com/user', false, $ctx);
		if (!is_string($raw) || $raw === '') {
			return null;
		}
		try {
			$data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		} catch (\Throwable) {
			return null;
		}
		return isset($data['user'], $data['pass']) ? ['user' => (string)$data['user'], 'pass' => (string)$data['pass']] : null;
	}

	private function insertWorkspace(): int
	{
		$now = new \DateTime('now');
		$ws = new Workspace();
		$ws->setSlug('live-mail-' . $this->suffix);
		$ws->setName('Live Mail Oracle ' . $this->suffix);
		$ws->setIsDefault(0);
		$ws->setCreatedBy('admin');
		$ws->setCreatedAt($now);
		$ws->setUpdatedAt($now);
		return (int)\OC::$server->get(WorkspaceMapper::class)->insert($ws)->getId();
	}
}
