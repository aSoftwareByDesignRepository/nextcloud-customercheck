<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Db\PersonMapper;
use OCA\CustomerCheck\Db\WorkspaceMemberMapper;
use OCA\CustomerCheck\Exception\ConflictException;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Service\AccessControlService;
use OCA\CustomerCheck\Service\ActivityService;
use OCA\CustomerCheck\Service\NotificationService;
use OCA\CustomerCheck\Service\TimelineService;
use OCA\CustomerCheck\Service\VTodoService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * FM-05 outcome completion (ActivityService::completeWithOutcome).
 */
final class ActivityOutcomeCompletionTest extends TestCase
{
	private Activity $activity;

	private function service(ActivityMapper $mapper): ActivityService
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-11T10:00:00+00:00'));

		return new ActivityService(
			$mapper,
			$this->createMock(AccessControlService::class),
			$this->createMock(TimelineService::class),
			$this->createMock(VTodoService::class),
			$time,
			$l10n,
			$this->createMock(IDBConnection::class),
			$this->createMock(DealMapper::class),
			$this->createMock(AgreementMapper::class),
			$this->createMock(PersonMapper::class),
			$this->createMock(CompanyMapper::class),
			$this->createMock(WorkspaceMemberMapper::class),
			$this->createMock(NotificationService::class),
		);
	}

	private function openActivity(): Activity
	{
		$a = new Activity();
		$a->setId(31);
		$a->setCompanyId(9);
		$a->setType('email');
		$a->setTitle('Follow up demo');
		$a->setDetails('left a message');
		$a->setUpdatedAt(new \DateTime('2026-12-11T09:00:00+00:00'));
		$this->activity = $a;
		return $a;
	}

	public function testCompleteWithOutcomeWritesFirstLineInOneCas(): void
	{
		// AC-5.1: doneAt set via CAS, first details line exactly outcome:no_reply.
		$activity = $this->openActivity();
		$mapper = $this->createMock(ActivityMapper::class);
		$mapper->method('findById')->willReturn($activity);
		$mapper->expects($this->once())->method('updateDoneWithDetailsCas')
			->with(
				31,
				$this->callback(static fn (\DateTimeInterface $d): bool => $d->format('Y-m-d H:i:s') === '2026-12-11 09:00:00'),
				$this->isInstanceOf(\DateTimeInterface::class),
				$this->isInstanceOf(\DateTimeInterface::class),
				"outcome:no_reply\nleft a message",
			)
			->willReturn(1);

		$result = $this->service($mapper)->completeWithOutcome(
			31,
			'no_reply',
			'sam',
			'2026-12-11T09:00:00+00:00',
		);
		$this->assertSame(31, (int)$result->getId());
	}

	public function testBogusOutcomeIs422AndNothingWritten(): void
	{
		// AC-5.2: 422 field outcome, activity still open, details unchanged.
		$activity = $this->openActivity();
		$mapper = $this->createMock(ActivityMapper::class);
		$mapper->method('findById')->willReturn($activity);
		$mapper->expects($this->never())->method('updateDoneWithDetailsCas');
		$mapper->expects($this->never())->method('updateDoneCas');

		try {
			$this->service($mapper)->completeWithOutcome(31, 'bogus', 'sam', '2026-12-11T09:00:00+00:00');
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_VALIDATION, $e->getErrorCode());
			$this->assertArrayHasKey('outcome', $e->getFields());
		}
		$this->assertNull($activity->getDoneAt());
		$this->assertSame('left a message', $activity->getDetails());
	}

	public function testRecompleteWithOutcomeIs409(): void
	{
		// AC-5.3 (+DEV-OP-3): already completed → 409, details unchanged.
		$activity = $this->openActivity();
		$activity->setDoneAt(new \DateTime('2026-12-11T09:30:00+00:00'));
		$activity->setDetails("outcome:no_reply\ndone earlier");
		$mapper = $this->createMock(ActivityMapper::class);
		$mapper->method('findById')->willReturn($activity);
		$mapper->expects($this->never())->method('updateDoneWithDetailsCas');

		$this->expectException(ConflictException::class);
		$this->service($mapper)->completeWithOutcome(31, 'price_objection', 'sam', '2026-12-11T09:00:00+00:00');
	}

	public function testCasLossIs409(): void
	{
		$activity = $this->openActivity();
		$mapper = $this->createMock(ActivityMapper::class);
		$mapper->method('findById')->willReturn($activity);
		$mapper->method('updateDoneWithDetailsCas')->willReturn(0);

		$this->expectException(ConflictException::class);
		$this->service($mapper)->completeWithOutcome(31, 'no_reply', 'sam', '2026-12-11T09:00:00+00:00');
	}
}
