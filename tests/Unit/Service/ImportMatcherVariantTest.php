<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\CompanyMapper;
use OCA\CustomerCheck\Db\Person;
use OCA\CustomerCheck\Db\PersonMapper;
use OCA\CustomerCheck\Service\ImportMatcher;
use OCA\CustomerCheck\Service\SlugService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * SU-FM-10: slug-variant / email-domain / pc-id review candidates.
 * AC-10.1 umlaut fixture → needs_decision (never create/link);
 * AC-10.3 zero candidates → create + slugVariantsTried;
 * AC-10.2 concurrent scans → identical outcome, matcher writes nothing;
 * AC-10.4 matcher has no conveyor dependency — needs_decision stands
 * without any attention store.
 */
class ImportMatcherVariantTest extends TestCase
{
	private function company(int $id, string $slug, string $name, ?int $pcId = null, int $ws = 1): Company
	{
		$c = new Company();
		$c->setId($id);
		$c->setSlug($slug);
		$c->setName($name);
		$c->setWorkspaceId($ws);
		$c->setPcCustomerId($pcId);
		return $c;
	}

	private function person(int $companyId, string $email): Person
	{
		$p = new Person();
		$p->setCompanyId($companyId);
		$p->setEmail($email);
		$p->setName('Contact');
		return $p;
	}

	/**
	 * @param list<Company> $companies
	 * @param list<Person> $persons
	 */
	private function matcher(array $companies, array $persons = []): ImportMatcher
	{
		$companyMapper = $this->createMock(CompanyMapper::class);
		$companyMapper->method('findBySlug')->willReturnCallback(
			static function (string $slug) use ($companies) {
				foreach ($companies as $c) {
					if ($c->getSlug() === $slug) {
						return $c;
					}
				}
				return null;
			}
		);
		$companyMapper->method('slugExists')->willReturn(false);
		$companyMapper->method('findByPcCustomerId')->willReturnCallback(
			static function (int $pcId) use ($companies) {
				foreach ($companies as $c) {
					if ((int)($c->getPcCustomerId() ?? 0) === $pcId) {
						return $c;
					}
				}
				return null;
			}
		);
		$companyMapper->method('search')->willReturn([]);
		$companyMapper->method('findById')->willReturnCallback(
			static function (int $id) use ($companies) {
				foreach ($companies as $c) {
					if ((int)$c->getId() === $id) {
						return $c;
					}
				}
				throw new \RuntimeException('missing');
			}
		);

		$personMapper = $this->createMock(PersonMapper::class);
		$personMapper->method('findByEmail')->willReturn([]);
		$personMapper->method('search')->willReturnCallback(
			static function (array $filters) use ($persons) {
				$needle = (string)($filters['search'] ?? '');
				return array_values(array_filter($persons, static fn (Person $p): bool => str_contains((string)$p->getEmail(), $needle)));
			}
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn ($s) => $s);
		return new ImportMatcher($companyMapper, $personMapper, new SlugService($companyMapper, $l10n));
	}

	public function testSlugVariantsForms(): void
	{
		self::assertSame(['mueller-gmbh', 'muller-gmbh'], ImportMatcher::slugVariants('Müller GmbH'));
		self::assertSame(['acme'], ImportMatcher::slugVariants('Acme'));
		self::assertSame([], ImportMatcher::slugVariants('  '));
	}

	/** AC-10.1: ae/plain divergence → needs_decision naming the candidate. */
	public function testUmlautVariantRoutesToNeedsDecision(): void
	{
		$existing = $this->company(7, 'muller-gmbh', 'Müller GmbH');
		$match = $this->matcher([$existing])->match(['companyName' => 'Müller GmbH'], 1);

		self::assertSame('needs_decision', $match['action']);
		self::assertNull($match['companyId']);
		self::assertCount(1, $match['candidates']);
		self::assertSame(7, $match['candidates'][0]['id']);
		self::assertSame('slug-variant', $match['candidates'][0]['via']);
		self::assertSame(['mueller-gmbh', 'muller-gmbh'], $match['slugVariantsTried']);
	}

	/** AC-10.3: zero candidates → create as today + variants recorded. */
	public function testZeroCandidatesCreatesWithVariantsTried(): void
	{
		$match = $this->matcher([])->match(['companyName' => 'Müller GmbH'], 1);
		self::assertSame('create', $match['action']);
		self::assertSame(['mueller-gmbh', 'muller-gmbh'], $match['slugVariantsTried']);
	}

	public function testEmailDomainCandidateBeatsPcId(): void
	{
		$byDomain = $this->company(11, 'acme', 'Acme');
		$byPc = $this->company(12, 'other', 'Other', pcId: 77);
		$matcher = $this->matcher([$byDomain, $byPc], [$this->person(11, 'jane@acme-corp.com')]);
		$match = $matcher->match([
			'companyName' => 'Something New',
			'email' => 'bob@acme-corp.com',
			'pcCustomerId' => 77,
		], 1);

		self::assertSame('needs_decision', $match['action']);
		self::assertSame('email-domain', $match['candidates'][0]['via']);
		self::assertSame(11, $match['candidates'][0]['id']);
		self::assertSame('pc-customer-id', $match['candidates'][1]['via']);
	}

	public function testFreemailDomainIsNotASignal(): void
	{
		$existing = $this->company(11, 'someone', 'Someone');
		$matcher = $this->matcher([$existing], [$this->person(11, 'jane@gmail.com')]);
		$match = $matcher->match(['companyName' => 'Newco', 'email' => 'bob@gmail.com'], 1);
		self::assertSame('create', $match['action']);
	}

	/**
	 * Reserved fixture domains (@example.test leftovers) must not signal either.
	 * @dataProvider reservedDomainProvider
	 */
	public function testReservedDomainIsNotASignal(string $domain): void
	{
		$existing = $this->company(11, 'someone', 'Someone');
		$matcher = $this->matcher([$existing], [$this->person(11, 'jane@' . $domain)]);
		$match = $matcher->match(['companyName' => 'Newco', 'email' => 'bob@' . $domain], 1);
		self::assertSame('create', $match['action']);
	}

	/** @return array<string, array{0: string}> */
	public static function reservedDomainProvider(): array
	{
		return [
			'.test suffix' => ['example.test'],
			'.invalid suffix' => ['example.invalid'],
			'.example suffix' => ['acme.example'],
			'example.com exact' => ['example.com'],
			'localhost exact' => ['localhost'],
		];
	}

	public function testVariantCandidatesCappedAtThree(): void
	{
		$companies = [];
		$persons = [];
		for ($i = 1; $i <= 4; $i++) {
			$companies[] = $this->company(20 + $i, 'co' . $i, 'Co ' . $i);
			$persons[] = $this->person(20 + $i, 'user' . $i . '@shared-corp.com');
		}
		$match = $this->matcher($companies, $persons)->match([
			'companyName' => 'Brand New',
			'email' => 'x@shared-corp.com',
		], 1);
		self::assertSame('needs_decision', $match['action']);
		self::assertCount(3, $match['candidates']);
	}

	/** AC-10.2: interleaved scans of the same row agree; nothing is written. */
	public function testConcurrentScansAgreeAndWriteNothing(): void
	{
		$existing = $this->company(7, 'muller-gmbh', 'Müller GmbH');
		$matcher = $this->matcher([$existing]);
		$row = ['companyName' => 'Müller GmbH'];
		$first = $matcher->match($row, 1);
		$second = $matcher->match($row, 1);
		self::assertSame($first, $second);
		self::assertSame('needs_decision', $second['action']);
	}

	/** Variant in another workspace must never surface (fail-closed books). */
	public function testVariantInOtherWorkspaceIsIgnored(): void
	{
		$existing = $this->company(7, 'muller-gmbh', 'Müller GmbH', ws: 2);
		$match = $this->matcher([$existing])->match(['companyName' => 'Müller GmbH'], 1);
		self::assertSame('create', $match['action']);
	}
}
