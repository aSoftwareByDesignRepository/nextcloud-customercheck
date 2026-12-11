<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\Deal;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Exception\NotFoundException;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Service\ChaseLogic;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\DealService;
use OCA\CustomerCheck\Service\FilesAccessService;
use OCA\CustomerCheck\Service\StageSequenceService;
use OCA\CustomerCheck\Service\TimelineService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * FM-02 operator park (DealService::parkFollowUp). Today anchor 2026-07-21.
 * Park touches the deal row only — it never closes sequence activities
 * (AC-2.4 by construction: DealService has no activity write path here).
 */
final class OperatorParkTest extends TestCase
{
	private function deal(): Deal
	{
		$d = new Deal();
		$d->setId(11);
		$d->setCompanyId(4);
		$d->setTitle('Demo deal');
		$d->setStage('evaluation');
		$d->setOwnerUserId('sam');
		$d->setUpdatedAt(new \DateTime('2026-07-21T09:00:00+00:00'));
		return $d;
	}

	/** @param array<string,mixed> $opts */
	private function service(DealMapper $mapper, TimelineService $timeline, ?CompanyService $companies = null): DealService
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s, array $p = []): string => $p === [] ? $s : strtr($s, array_map(static fn ($v) => (string)$v, $p)));
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-07-21T12:00:00+00:00'));

		return new DealService(
			$mapper,
			$companies ?? $this->createMock(CompanyService::class),
			$this->createMock(WorkspaceService::class),
			$this->createMock(StageSequenceService::class),
			$timeline,
			$this->createMock(FilesAccessService::class),
			$this->createMock(IConfig::class),
			$time,
			$l10n,
			$this->createMock(IDBConnection::class),
			$this->createMock(\OCA\CustomerCheck\Db\AgreementMapper::class),
			$this->createMock(\OCA\CustomerCheck\Db\PersonMapper::class),
		);
	}

	public function testParkSetsSkipUntilAndDealBecomesHealthy(): void
	{
		// AC-2.1: park today+3 → nextActionSkipUntil set, healthy (absent from chase).
		$deal = $this->deal();
		$mapper = $this->createMock(DealMapper::class);
		$mapper->method('lockRow')->willReturn(true);
		$mapper->method('findById')->willReturn($deal);
		$mapper->expects($this->once())->method('update')
			->willReturnCallback(static fn (Deal $d): Deal => $d);

		$timeline = $this->createMock(TimelineService::class);
		$timeline->expects($this->once())->method('append')
			->with(4, 'deal.parked', 'sam', $this->callback(
				static fn (array $p): bool => ($p['skipUntil'] ?? '') === '2026-07-24',
			));

		$result = $this->service($mapper, $timeline)->parkFollowUp(11, '2026-07-24', 'sam');

		$this->assertSame('2026-07-24', $result->getNextActionSkipUntil()?->format('Y-m-d'));
		$this->assertTrue(ChaseLogic::isHealthy(false, $result->getNextActionSkipUntil(), new \DateTime('2026-07-21')));
	}

	public function testParkBeyondSevenDaysIs422OnSkipUntilField(): void
	{
		// AC-2.2: today+8 → 422 ERR_VALIDATION field skipUntil, deal unchanged.
		$deal = $this->deal();
		$mapper = $this->createMock(DealMapper::class);
		$mapper->expects($this->never())->method('update');
		$mapper->expects($this->never())->method('lockRow');

		try {
			$this->service($mapper, $this->createMock(TimelineService::class))
				->parkFollowUp(11, '2026-07-29', 'sam');
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_VALIDATION, $e->getErrorCode());
			$this->assertArrayHasKey('skipUntil', $e->getFields());
		}
		$this->assertNull($deal->getNextActionSkipUntil());
	}

	public function testParkInPastIs422OnSkipUntilField(): void
	{
		$mapper = $this->createMock(DealMapper::class);
		$mapper->expects($this->never())->method('update');

		$this->expectException(ValidationException::class);
		$this->service($mapper, $this->createMock(TimelineService::class))
			->parkFollowUp(11, '2026-07-20', 'sam');
	}

	public function testReparkSameDateIsNoopSuccess(): void
	{
		// Natural idempotency (FM-02): same date again writes nothing.
		$deal = $this->deal();
		$deal->setNextActionSkipUntil(new \DateTime('2026-07-24'));
		$mapper = $this->createMock(DealMapper::class);
		$mapper->method('lockRow')->willReturn(true);
		$mapper->method('findById')->willReturn($deal);
		$mapper->expects($this->never())->method('update');

		$timeline = $this->createMock(TimelineService::class);
		$timeline->expects($this->never())->method('append');

		$result = $this->service($mapper, $timeline)->parkFollowUp(11, '2026-07-24', 'sam');
		$this->assertSame('2026-07-24', $result->getNextActionSkipUntil()?->format('Y-m-d'));
	}

	public function testForeignWorkspaceDealIsUniformNotFound(): void
	{
		// AC-2.3: deal in another workspace → NotFound (controller renders the
		// canonical uniform-404 payload, identical to a nonexistent id).
		$deal = $this->deal();
		$company = new Company();
		$company->setId(4);
		$company->setWorkspaceId(99);
		$companies = $this->createMock(CompanyService::class);
		$companies->method('get')->willReturn($company);

		$mapper = $this->createMock(DealMapper::class);
		$mapper->method('lockRow')->willReturn(true);
		$mapper->method('findById')->willReturn($deal);
		$mapper->expects($this->never())->method('update');

		$this->expectException(NotFoundException::class);
		$this->service($mapper, $this->createMock(TimelineService::class), $companies)
			->parkFollowUp(11, '2026-07-24', 'sam', 7);
	}
}
