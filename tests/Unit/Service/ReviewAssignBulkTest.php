<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\PersonMapper;
use OCA\CustomerCheck\Exception\NotFoundException;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Service\CompanyService;
use OCA\CustomerCheck\Service\MailboxService;
use OCA\CustomerCheck\Service\ReviewService;
use OCA\CustomerCheck\Service\WorkspaceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Bulk Review assign (agent/API triage) — target validation up front,
 * per-item partial-success reporting, workspace-safe.
 */
final class ReviewAssignBulkTest extends TestCase
{
	public function testEmptyIdsRejected(): void
	{
		$svc = $this->serviceMockingAssign();
		$svc->expects($this->never())->method('assign');
		$this->expectException(ValidationException::class);
		$svc->assignBulk(1, [], 5, 'alex');
	}

	public function testTooManyIdsRejected(): void
	{
		$svc = $this->serviceMockingAssign();
		$svc->expects($this->never())->method('assign');
		$ids = range(1, Constants::REVIEW_ASSIGN_BULK_MAX + 1);
		$this->expectException(ValidationException::class);
		try {
			$svc->assignBulk(1, $ids, 5, 'alex');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_BULK_TOO_LARGE, $e->getErrorCode());
			throw $e;
		}
	}

	public function testUnknownCompanyFailsBeforeAnyAssign(): void
	{
		$svc = $this->serviceMockingAssign(companyWorkspaceId: null);
		$svc->expects($this->never())->method('assign');
		$this->expectException(NotFoundException::class);
		$svc->assignBulk(7, [1, 2], 5, 'alex');
	}

	public function testForeignWorkspaceCompanyFailsBeforeAnyAssign(): void
	{
		$svc = $this->serviceMockingAssign(companyWorkspaceId: 99);
		$svc->expects($this->never())->method('assign');
		$this->expectException(NotFoundException::class);
		$svc->assignBulk(7, [1, 2], 5, 'alex');
	}

	public function testBulkSkipsClosedOrMissingAndCountsSuccess(): void
	{
		$svc = $this->serviceMockingAssign();
		$svc->expects($this->exactly(3))->method('assign')
			->willReturnCallback(function (int $ws, int $id, int $companyId, ?int $dealId, string $actor): array {
				$this->assertSame(7, $ws);
				$this->assertSame(5, $companyId);
				$this->assertNull($dealId);
				$this->assertSame('alex', $actor);
				if ($id === 2) {
					throw new NotFoundException('missing');
				}
				if ($id === 3) {
					throw ValidationException::field(Constants::ERR_ALREADY_TERMINAL, 'status', 'closed');
				}

				return ['id' => $id, 'status' => 'assigned'];
			});

		$result = $svc->assignBulk(7, [1, 2, 3, 1], 5, 'alex');
		$this->assertSame(1, $result['assigned']);
		$this->assertSame(1, $result['skipped']);
		$this->assertSame(1, $result['failed']);
		$this->assertSame([1], $result['ids']);
		$this->assertCount(1, $result['errors']);
		$this->assertSame(3, $result['errors'][0]['id']);
	}

	public function testBulkAllFailuresSurfaceAsValidationError(): void
	{
		$svc = $this->serviceMockingAssign();
		$svc->expects($this->exactly(2))->method('assign')
			->willThrowException(ValidationException::field(Constants::ERR_VALIDATION, 'companyId', 'Pick a company in this workspace.'));

		$this->expectException(ValidationException::class);
		try {
			$svc->assignBulk(7, [10, 11], 5, 'alex');
		} catch (ValidationException $e) {
			$this->assertStringContainsString('Pick a company', $e->getMessage());
			throw $e;
		}
	}

	public function testExtractSenderDomainFromRefShapes(): void
	{
		$this->assertSame('example.de', ReviewService::extractSenderDomain(['from' => 'user@example.de']));
		$this->assertSame('example.de', ReviewService::extractSenderDomain(['from' => 'Jane Doe <Jane@Example.DE>']));
		$this->assertSame('mail.example.co.uk', ReviewService::extractSenderDomain(['fromAddr' => 'a@mail.example.co.uk']));
		$this->assertNull(ReviewService::extractSenderDomain(['from' => 'no address here']));
		$this->assertNull(ReviewService::extractSenderDomain(['from' => '']));
		$this->assertNull(ReviewService::extractSenderDomain([]));
		$this->assertNull(ReviewService::extractSenderDomain(['mailMsgId' => 42]));
	}

	/** @return ReviewService&\PHPUnit\Framework\MockObject\MockObject */
	private function serviceMockingAssign(?int $companyWorkspaceId = 7): ReviewService
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static function (string $msg, array $args = []): string {
			if ($args === []) {
				return $msg;
			}

			return str_replace('%s', (string)($args[0] ?? ''), $msg);
		});

		$companies = $this->createMock(CompanyService::class);
		if ($companyWorkspaceId === null) {
			$companies->method('get')->willThrowException(new \RuntimeException('missing'));
		} else {
			$company = new Company();
			$company->setWorkspaceId($companyWorkspaceId);
			$companies->method('get')->willReturn($company);
		}

		return $this->getMockBuilder(ReviewService::class)
			->setConstructorArgs([
				$this->createMock(IDBConnection::class),
				$this->createMock(ITimeFactory::class),
				$l10n,
				$this->createMock(MailboxService::class),
				$companies,
				$this->createMock(CompanyMapper::class),
				$this->createMock(PersonMapper::class),
				$this->createMock(WorkspaceService::class),
			])
			->onlyMethods(['assign'])
			->getMock();
	}
}
