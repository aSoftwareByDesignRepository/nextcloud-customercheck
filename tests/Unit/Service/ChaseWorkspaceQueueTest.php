<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\Deal;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Service\ChaseService;
use OCA\CustomerCheck\Service\DealService;
use OCA\CustomerCheck\Service\OooCoverService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * workspaceChase() — flattened, severity-sorted operator queue across all
 * owners (agent scope=all view). Foreign-workspace companies never leak in.
 */
final class ChaseWorkspaceQueueTest extends TestCase
{
	public function testWorkspaceChaseFlattensOwnersSeverityFirstAndSkipsForeign(): void
	{
		$today = new \DateTime('2026-12-10');

		// Deal 1 (owner sam): lead SLA breached, never touched → lead_sla primary.
		$lead = new Deal();
		$lead->setId(11);
		$lead->setCompanyId(9);
		$lead->setTitle('Lead deal');
		$lead->setStage('lead');
		$lead->setOwnerUserId('sam');
		$lead->setLeadSlaDueAt(new \DateTime('2026-12-09 08:00:00'));
		$lead->setStageChangedAt(new \DateTime('2026-12-08'));

		// Deal 2 (owner alex): quote sent 10d ago but has a dated next action
		// → quote_followup_due primary (healthy, so no no_next_action noise).
		$quoted = new Deal();
		$quoted->setId(12);
		$quoted->setCompanyId(9);
		$quoted->setTitle('Quoted deal');
		$quoted->setStage('quoted');
		$quoted->setOwnerUserId('alex');
		$quoted->setQuoteSentOn(new \DateTime('2026-11-30'));
		$quoted->setStageChangedAt(new \DateTime('2026-11-30'));

		// Deal 3: company lives in another workspace → must be skipped.
		$foreign = new Deal();
		$foreign->setId(13);
		$foreign->setCompanyId(99);
		$foreign->setTitle('Foreign deal');
		$foreign->setStage('lead');
		$foreign->setOwnerUserId('sam');
		$foreign->setLeadSlaDueAt(new \DateTime('2026-12-09 08:00:00'));
		$foreign->setStageChangedAt(new \DateTime('2026-12-08'));

		$deals = $this->createMock(DealMapper::class);
		$deals->method('search')->willReturn([$quoted, $foreign, $lead]);

		$ownCompany = new Company();
		$ownCompany->setId(9);
		$ownCompany->setName('Acme');
		$ownCompany->setSlug('acme');
		$ownCompany->setWorkspaceId(7);
		$foreignCompany = new Company();
		$foreignCompany->setId(99);
		$foreignCompany->setName('Other WS Co');
		$foreignCompany->setSlug('other-ws');
		$foreignCompany->setWorkspaceId(8);

		$companies = $this->createMock(CompanyMapper::class);
		$companies->method('findById')->willReturnCallback(
			static fn (int $id): Company => $id === 99 ? $foreignCompany : $ownCompany,
		);

		$datedActivity = new Activity();
		$datedActivity->setId(5);
		$datedActivity->setCompanyId(9);
		$datedActivity->setDealId(12);
		$datedActivity->setType('email');
		$datedActivity->setTitle('Chase quote');
		$datedActivity->setDueDate(new \DateTime('2026-12-11'));

		$activities = $this->createMock(ActivityMapper::class);
		$activities->method('search')->willReturnCallback(
			static fn (array $filters): array => ($filters['dealId'] ?? null) === 12 ? [$datedActivity] : [],
		);

		$dealService = $this->createMock(DealService::class);
		$dealService->method('staleDealDays')->willReturn(14);
		$dealService->method('toArray')->willReturnCallback(
			static fn (Deal $d): array => [
				'id' => (int)$d->getId(),
				'companyId' => (int)$d->getCompanyId(),
				'title' => (string)$d->getTitle(),
				'stage' => (string)$d->getStage(),
				'ownerUserId' => $d->getOwnerUserId(),
				'expectedClose' => null,
			],
		);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getSettings')->willReturn([
			'wipLimit' => 5,
			'leadSlaHours' => 24,
			'stuckChaseDays' => 3,
			'mailRetentionDays' => 365,
			'digestEnabled' => true,
		]);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn($today);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);

		$svc = new ChaseService(
			$deals,
			$activities,
			$companies,
			$dealService,
			$workspaces,
			$this->createMock(OooCoverService::class),
			$time,
			$l10n,
		);

		$rows = $svc->workspaceChase(7, $today);

		$this->assertCount(2, $rows, 'foreign-workspace deal must not leak into the queue');
		$this->assertSame(11, $rows[0]['id']);
		$this->assertSame('lead_sla', $rows[0]['primaryReason']);
		$this->assertSame('sam', $rows[0]['ownerUserId']);
		$this->assertSame('Acme', $rows[0]['companyName']);
		$this->assertSame(12, $rows[1]['id']);
		$this->assertSame('quote_followup_due', $rows[1]['primaryReason']);
		$this->assertSame('alex', $rows[1]['ownerUserId']);
		$this->assertTrue($rows[1]['healthy']);
	}
}
