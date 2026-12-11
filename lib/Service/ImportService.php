<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Agreement;
use OCA\CustomerCheck\Db\AgreementMapper;
use OCA\CustomerCheck\Db\ImportJob;
use OCA\CustomerCheck\Db\ImportJobMapper;
use OCA\CustomerCheck\Db\Person;
use OCA\CustomerCheck\Db\PersonMapper;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Support\DateMath;
use OCA\CustomerCheck\Support\PostalAddressParser;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Two-phase import — PSD §8.6.
 *
 * scan() builds proposals only. apply() writes accepted rows transactionally
 * with lock order company → agreement → person → event, and skips rows already
 * linked by sales_log_id (idempotent re-run).
 */
class ImportService
{
	/** @var list<string> */
	public const CSV_COLUMNS = [
		'customerId', 'companyName', 'contactName', 'email', 'country',
		'productCode',
		'mobileSeats', 'terminalDevices', 'validUntil', 'invoiceId',
		'amountEur', 'paidAt', 'keyIssuedAt', 'renewalDue', 'notes',
	];

	/** Security cap — mail/ops exports stay well under this. */
	public const MAX_PAYLOAD_BYTES = 2097152;

	/** Soft row cap so scan/apply stay interactive. */
	public const MAX_ROWS = 5000;

	public function __construct(
		private readonly ImportMatcher $matcher,
		private readonly CompanyService $companies,
		private readonly AgreementService $agreements,
		private readonly AgreementMapper $agreementMapper,
		private readonly PersonMapper $personMapper,
		private readonly AgreementStatusService $statusService,
		private readonly TimelineService $timeline,
		private readonly ImportJobMapper $importJobs,
		private readonly FacadeProbeService $facades,
		private readonly ProductCodeRegistry $productCodes,
		private readonly IDBConnection $db,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l10n,
		private readonly ?ReviewService $review = null,
		private readonly ?ValueMapService $valueMaps = null,
		// FM-03 exclusion list (OP-Q4) lives in app config; optional so
		// existing constructions keep working (empty list = no exclusions).
		private readonly ?IConfig $config = null,
	) {
	}

	/**
	 * @param array{source?:string,csv?:string,rows?:list<array<string,mixed>>} $payload
	 * @return array{source:string,proposals:list<array<string,mixed>>,errors:list<array<string,mixed>>,meta:array<string,int>}
	 */
	public function scan(array $payload): array
	{
		$source = (string)($payload['source'] ?? 'csv');
		$workspaceId = (int)($payload['workspaceId'] ?? 0);
		if ($workspaceId <= 0) {
			throw ValidationException::field(
				Constants::ERR_VALIDATION,
				'workspaceId',
				$this->l10n->t('Choose a workspace before importing.'),
			);
		}
		$errors = [];
		$rows = [];

		if ($source === 'csv') {
			$parsed = $this->parseTextPayload((string)($payload['csv'] ?? ''));
			$rows = $parsed['rows'];
			$errors = $parsed['errors'];
		} elseif ($source === 'sales_log') {
			$rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : $this->facades->listSalesLogRows(2000);
			$rows = $this->buildSalesLogSupersedeProposals($rows);
		} elseif ($source === 'projectcheck') {
			$rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : $this->facades->listProjectCheckCustomers(2000);
		} elseif ($source === 'ticketcheck') {
			$rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : $this->facades->listTicketCheckCustomers(2000);
		} else {
			throw ValidationException::field(Constants::ERR_VALIDATION, 'source', $this->l10n->t('Unknown import source.'));
		}

		$proposals = [];
		foreach ($rows as $index => $row) {
			$match = $this->matcher->match($row, $workspaceId);
			$salesLogId = isset($row['salesLogId']) ? (int)$row['salesLogId'] : 0;
			$already = $salesLogId > 0 ? $this->agreementMapper->findBySalesLogId($salesLogId) : null;

			$action = $already !== null ? 'skip' : $match['action'];
			// FM-03 filter gate: test licences without a contact email, or
			// matching the operator exclusion list (OP-Q4), must never be
			// auto-applied — they route to the existing decision/anomaly
			// flow (NN-07/MH-04). An explicit human decision in apply()
			// (link/create with company) remains possible.
			$testGateReason = null;
			if ($already === null && self::isTestRow($row)) {
				$contactEmail = trim((string)($row['contactEmail'] ?? $row['email'] ?? ''));
				if ($contactEmail === '') {
					$testGateReason = 'test_license_no_contact_email';
				} elseif ($this->isExcludedTestRow($row)) {
					$testGateReason = 'test_license_excluded';
				}
				if ($testGateReason !== null) {
					$action = 'needs_decision';
				}
			}
			$companyHint = $match['companyId'] ?? null;
			$proposals[] = [
				'index' => $index,
				'action' => $action,
				'row' => $row,
				'match' => $match,
				'agreementPlan' => $this->planAgreements($row, $source, is_int($companyHint) ? $companyHint : null),
				'skipReason' => $already !== null ? 'already_linked_sales_log' : $testGateReason,
			];
		}

		return [
			'source' => $source,
			'workspaceId' => $workspaceId,
			'proposals' => $proposals,
			'errors' => $errors,
			'meta' => [
				'total' => count($proposals),
				'create' => count(array_filter($proposals, static fn ($p) => $p['action'] === 'create')),
				'link' => count(array_filter($proposals, static fn ($p) => $p['action'] === 'link')),
				'skip' => count(array_filter($proposals, static fn ($p) => $p['action'] === 'skip')),
				'needsDecision' => count(array_filter($proposals, static fn ($p) => $p['action'] === 'needs_decision')),
				'rowErrors' => count($errors),
			],
		];
	}

	/**
	 * @param array{source:string,decisions:list<array{index:int,action:string,companyId?:int|null}> ,proposals?:list<array<string,mixed>>,csv?:string,rows?:list<array<string,mixed>>} $payload
	 * @return array{created:int,updated:int,skipped:int,linked:int,agreements:int,errors:list<array<string,mixed>>}
	 */
	public function apply(array $payload, string $actor): array
	{
		$scan = $this->scan($payload);
		$workspaceId = (int)$scan['workspaceId'];
		$decisions = [];
		foreach ($payload['decisions'] ?? [] as $d) {
			$decisions[(int)($d['index'] ?? -1)] = $d;
		}

		$summary = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'linked' => 0, 'agreements' => 0, 'errors' => []];
		$now = $this->timeFactory->getDateTime();
		/** @var array<string, int> company identity → id created/linked earlier in this apply */
		$batchCompanyIds = [];

		foreach ($scan['proposals'] as $proposal) {
			$index = (int)$proposal['index'];
			$decision = $decisions[$index] ?? null;
			$action = is_array($decision) ? (string)($decision['action'] ?? $proposal['action']) : (string)$proposal['action'];

			// Ambiguous rows require an explicit companyId (or create) in the decision.
			if ($action === 'needs_decision') {
				$summary['skipped']++;
				$summary['errors'][] = ['index' => $index, 'reason' => Constants::ERR_IMPORT_AMBIGUOUS];
				$name = trim((string)($proposal['row']['companyName'] ?? ''));
				if ($name !== '' && $this->review !== null && $workspaceId > 0) {
					try {
						$ref = [
							'importIndex' => $index,
							'source' => (string)($scan['source'] ?? 'csv'),
						];
						// SU-FM-10: variant-only candidates ride the anomaly item
						// (the pre-conveyor attention mechanism — deduped by the
						// existing refKey + apply lock order, never auto-applied).
						$matchCandidates = $proposal['match']['candidates'] ?? [];
						$variantIds = [];
						$variantSignals = [];
						foreach ((array)$matchCandidates as $candidate) {
							if (in_array((string)($candidate['via'] ?? ''), ImportMatcher::VARIANT_VIAS, true)) {
								$variantIds[] = (int)$candidate['id'];
								$variantSignals[] = (string)$candidate['via'];
							}
						}
						if ($variantIds !== []) {
							$ref['candidateCompanyIds'] = $variantIds;
							$ref['signals'] = array_values(array_unique($variantSignals));
						}
						$this->review->enqueueImportAnomaly($workspaceId, 'company_name', $name, $ref);
					} catch (\Throwable) {
						// Never fail the import apply on Assign enqueue.
					}
				}
				continue;
			}
			if ($action === 'skip') {
				$summary['skipped']++;
				continue;
			}
			if ($proposal['action'] === 'needs_decision' && $action === 'link' && !isset($decision['companyId'])) {
				$summary['skipped']++;
				$summary['errors'][] = ['index' => $index, 'reason' => Constants::ERR_IMPORT_AMBIGUOUS];
				continue;
			}

			$row = $proposal['row'];
			try {
				$this->db->beginTransaction();
				$companyId = null;
				$countryAnomaly = null;
				// Counters merge into $summary only after commit — a rolled-back
				// row must not claim durable mutations it never committed.
				$rowDelta = ['created' => 0, 'linked' => 0, 'skipped' => 0, 'agreements' => 0];
				$identityKey = $this->batchIdentityKey($row);
				// Multi-agreement JSON (GDPR / website-order) expands to one row per product.
				// Reuse the company created earlier in this apply — never create a twin / SLUG_TAKEN.
				if ($action === 'create' && $identityKey !== '' && isset($batchCompanyIds[$identityKey])) {
					$companyId = $batchCompanyIds[$identityKey];
					// The row links into the batch-created company — count it,
					// or the proposal silently vanishes from the summary.
					$rowDelta['linked']++;
				} elseif ($action === 'create') {
					$createInput = [
						'name' => (string)($row['companyName'] ?? $row['name'] ?? 'Imported'),
						'slug' => (string)($proposal['match']['suggestedSlug'] ?? ''),
						'status' => 'active',
						'lang' => 'de',
						'notes' => isset($row['notes']) ? (string)$row['notes'] : null,
						'workspaceId' => $workspaceId,
					];
					foreach (['addrStreet', 'addrZip', 'addrCity'] as $addrKey) {
						$addrVal = trim((string)($row[$addrKey] ?? ''));
						if ($addrVal !== '') {
							$createInput[$addrKey] = $addrVal;
						}
					}
					// MH-15 / AC-C-17: ProjectCheck import defaults to linked CRM (not orphan twin).
					// Advanced disclosure may set decision.linkSibling=false to create unlinked.
					$importSource = (string)($scan['source'] ?? '');
					$linkOnImport = !is_array($decision) || ($decision['linkSibling'] ?? true) !== false;
					if ($importSource === 'projectcheck' && $linkOnImport) {
						$pcId = (int)($row['id'] ?? $row['pcCustomerId'] ?? 0);
						if ($pcId > 0) {
							$createInput['pcCustomerId'] = $pcId;
						}
					}
					if ($importSource === 'ticketcheck' && $linkOnImport) {
						$tcId = (int)($row['id'] ?? $row['tcCustomerId'] ?? 0);
						if ($tcId > 0) {
							$createInput['tcCustomerId'] = $tcId;
						}
					}
					$rawCountry = trim((string)($row['country'] ?? ''));
					if ($rawCountry !== '') {
						$mapped = $this->valueMaps !== null
							? $this->valueMaps->resolve($workspaceId, 'country', $rawCountry)
							: ValueMapLogic::builtinCountryCanonical($rawCountry);
						if ($mapped !== null && ValueMapLogic::isValidIsoCountry($mapped)) {
							$createInput['country'] = $mapped;
						} else {
							// Unmapped vocabulary → Assign import_anomaly (GNQ §7); still create the company.
							$countryAnomaly = $rawCountry;
						}
					}
					try {
						$company = $this->companies->create($createInput, $actor);
					} catch (\OCA\CustomerCheck\Exception\ConflictException $linkConflict) {
						// Unique pc/tc link already owned — report and skip twin creation.
						throw $linkConflict;
					}
					$companyId = (int)$company->getId();
					$rowDelta['created']++;
					$this->maybeCreatePerson($companyId, $row, $actor, $now);
					if ($identityKey !== '') {
						$batchCompanyIds[$identityKey] = $companyId;
					}
				} else {
					$companyId = (int)($decision['companyId'] ?? $proposal['match']['companyId'] ?? 0);
					$company = $this->companies->get($companyId);
					if ((int)($company->getWorkspaceId() ?? 0) !== $workspaceId) {
						throw ValidationException::field(
							Constants::ERR_NOT_FOUND,
							'companyId',
							$this->l10n->t('That company is not in the current workspace.'),
						);
					}
					$importSource = (string)($scan['source'] ?? '');
					$linkOnImport = !is_array($decision) || ($decision['linkSibling'] ?? true) !== false;
					if ($linkOnImport && $importSource === 'projectcheck'
						&& (int)($company->getPcCustomerId() ?? 0) <= 0) {
						$pcId = (int)($row['id'] ?? $row['pcCustomerId'] ?? 0);
						if ($pcId > 0) {
							$company = $this->companies->update($companyId, [
								'pcCustomerId' => $pcId,
							], $actor, null, false, true);
						}
					}
					if ($linkOnImport && $importSource === 'ticketcheck'
						&& (int)($company->getTcCustomerId() ?? 0) <= 0) {
						$tcId = (int)($row['id'] ?? $row['tcCustomerId'] ?? 0);
						if ($tcId > 0) {
							$company = $this->companies->update($companyId, [
								'tcCustomerId' => $tcId,
							], $actor, null, false, true);
						}
					}
					$rowDelta['linked']++;
					if ($identityKey !== '') {
						$batchCompanyIds[$identityKey] = $companyId;
					}
				}

				$plans = $this->planAgreements($row, $scan['source'], $companyId);
				foreach ($plans as $plan) {
					if (($plan['skip'] ?? false) === true) {
						$rowDelta['skipped']++;
						continue;
					}
					$input = $plan['input'];
					unset($input['_chainRole']);
					$agreement = $this->agreements->create(array_merge($input, [
						'companyId' => $companyId,
					]), $actor);
					if (($plan['chainRole'] ?? 'active') === 'superseded') {
						$agreement->setStatus('superseded');
						$agreement->setUpdatedAt($now);
						$this->agreementMapper->update($agreement);
					}
					if (!empty($plan['supersedePreviousId'])) {
						$prev = $this->agreementMapper->findById((int)$plan['supersedePreviousId']);
						$prev->setStatus('superseded');
						$prev->setSupersededBy((int)$agreement->getId());
						$prev->setUpdatedAt($now);
						$this->agreementMapper->update($prev);
					}
					$rowDelta['agreements']++;
				}

				$this->timeline->append($companyId, 'import.linked', $actor, [
					'source' => $scan['source'],
					'index' => $index,
					// SU-FM-10 AC-10.3: zero-candidate creates record tried spellings.
					'slugVariantsTried' => array_values((array)($proposal['match']['slugVariantsTried'] ?? [])),
				]);
				$this->db->commit();
				foreach ($rowDelta as $counter => $delta) {
					$summary[$counter] += $delta;
				}

				if ($countryAnomaly !== null && $this->review !== null && $workspaceId > 0) {
					try {
						$this->review->enqueueImportAnomaly($workspaceId, 'country', $countryAnomaly, [
							'importIndex' => $index,
							'source' => (string)($scan['source'] ?? 'csv'),
							'companyId' => $companyId,
						]);
					} catch (\Throwable) {
						// Never fail the import apply on Assign enqueue.
					}
				}
			} catch (\Throwable $e) {
				$this->db->rollBack();
				$summary['errors'][] = [
					'index' => $index,
					'reason' => $e instanceof ValidationException ? $e->getErrorCode() : 'IMPORT_FAILED',
					'message' => $e->getMessage(),
					'fields' => $e instanceof ValidationException ? $e->getFields() : [],
				];
			}
		}

		$job = new ImportJob();
		$job->setSource($scan['source']);
		$job->setCreatedBy($actor);
		$job->setCreatedAt($now);
		$job->setSummaryJson(json_encode($summary, JSON_THROW_ON_ERROR));
		$this->importJobs->insert($job);

		return $summary;
	}

	/**
	 * @return array{rows:list<array<string,mixed>>,errors:list<array{line:int,column:?string,reason:string}>}
	 */
	/**
	 * Auto-detect CSV or JSON (mail/ops exports). Source id stays `csv` for API BC.
	 *
	 * @return array{rows:list<array<string,mixed>>,errors:list<array<string,mixed>>,format:string}
	 */
	public function parseTextPayload(string $raw): array
	{
		$raw = $this->stripBom($raw);
		if (trim($raw) === '') {
			return ['rows' => [], 'errors' => [['line' => 0, 'column' => null, 'reason' => 'empty']], 'format' => 'empty'];
		}
		if (strlen($raw) > self::MAX_PAYLOAD_BYTES) {
			return [
				'rows' => [],
				'errors' => [['line' => 0, 'column' => null, 'reason' => 'too_large']],
				'format' => 'rejected',
			];
		}

		$trim = ltrim($raw);
		$first = $trim[0] ?? '';
		if ($first === '{' || $first === '[') {
			$parsed = $this->parseJson($raw);
			$parsed['format'] = 'json';
			return $this->capRows($parsed);
		}

		$parsed = $this->parseCsv($raw);
		$parsed['format'] = 'csv';
		return $this->capRows($parsed);
	}

	/**
	 * @param array{rows:list<array<string,mixed>>,errors:list<array<string,mixed>>} $parsed
	 * @return array{rows:list<array<string,mixed>>,errors:list<array<string,mixed>>,format?:string}
	 */
	private function capRows(array $parsed): array
	{
		if (count($parsed['rows']) <= self::MAX_ROWS) {
			return $parsed;
		}
		$parsed['rows'] = array_slice($parsed['rows'], 0, self::MAX_ROWS);
		$parsed['errors'][] = [
			'line' => self::MAX_ROWS + 1,
			'column' => null,
			'reason' => 'too_many_rows',
		];
		return $parsed;
	}

	private function stripBom(string $raw): string
	{
		if (str_starts_with($raw, "\xEF\xBB\xBF")) {
			return substr($raw, 3);
		}
		return $raw;
	}

	/**
	 * JSON from ops mail / GDPR company export / row arrays.
	 *
	 * @return array{rows:list<array<string,mixed>>,errors:list<array<string,mixed>>}
	 */
	public function parseJson(string $json): array
	{
		$data = json_decode($json, true, 32);
		if (!is_array($data)) {
			return ['rows' => [], 'errors' => [['line' => 0, 'column' => null, 'reason' => 'json_invalid']]];
		}

		$errors = [];
		$rowsIn = [];

		if (array_is_list($data)) {
			$rowsIn = $data;
		} elseif (isset($data['rows']) && is_array($data['rows'])) {
			$rowsIn = $data['rows'];
		} elseif (isset($data['companies']) && is_array($data['companies'])) {
			foreach ($data['companies'] as $item) {
				if (!is_array($item)) {
					continue;
				}
				foreach ($this->expandJsonCompany($item) as $row) {
					$rowsIn[] = $row;
				}
			}
		} elseif (isset($data['company']) && is_array($data['company'])) {
			$rowsIn = $this->expandJsonCompany($data);
		} elseif ($this->isExpandableAgreementPayload($data)) {
			// Website-order / top-level companyName+agreements (no company wrapper).
			$rowsIn = $this->expandJsonCompany($data);
		} else {
			// Single flat object (sales-log style).
			$rowsIn = [$data];
		}

		$rows = [];
		foreach ($rowsIn as $i => $item) {
			$lineNo = $i + 1;
			if (!is_array($item)) {
				$errors[] = ['line' => $lineNo, 'column' => null, 'reason' => 'json_row_invalid'];
				continue;
			}
			// Nested GDPR-ish / website-order company object inside a list.
			if (
				(isset($item['company']) && is_array($item['company']))
				|| $this->isExpandableAgreementPayload($item)
			) {
				foreach ($this->expandJsonCompany($item) as $expanded) {
					$mapped = $this->mapImportKeys($expanded);
					$rowError = $this->validateCsvRow($mapped, $lineNo);
					if ($rowError !== null) {
						$errors[] = $rowError;
						continue;
					}
					$rows[] = $this->normalizeCsvRow($mapped);
				}
				continue;
			}
			$mapped = $this->mapImportKeys($item);
			$rowError = $this->validateCsvRow($mapped, $lineNo);
			if ($rowError !== null) {
				$errors[] = $rowError;
				continue;
			}
			$rows[] = $this->normalizeCsvRow($mapped);
		}

		return ['rows' => $rows, 'errors' => $errors];
	}

	/**
	 * Detect GDPR / website-order shapes that carry nested agreements.
	 *
	 * @param array<string,mixed> $data
	 */
	private function isExpandableAgreementPayload(array $data): bool
	{
		if (isset($data['company']) && is_array($data['company'])) {
			return true;
		}
		$agreements = $data['agreements'] ?? null;
		if (!is_array($agreements) || $agreements === []) {
			return false;
		}
		$looksLikeAgreement = false;
		foreach ($agreements as $item) {
			if (!is_array($item)) {
				continue;
			}
			if (
				isset($item['productCode'])
				|| isset($item['product'])
				|| isset($item['limits'])
				|| isset($item['seats'])
				|| isset($item['devices'])
				|| isset($item['amountCents'])
				|| isset($item['amountEur'])
			) {
				$looksLikeAgreement = true;
				break;
			}
		}
		if (!$looksLikeAgreement) {
			return false;
		}
		if (trim((string)($data['companyName'] ?? $data['name'] ?? '')) !== '') {
			return true;
		}
		$source = mb_strtolower(trim((string)($data['source'] ?? '')));
		if ($source === 'website-order') {
			return true;
		}

		return trim((string)($data['orderId'] ?? '')) !== '';
	}

	/**
	 * Stable key so multi-agreement expand rows share one company within apply().
	 *
	 * @param array<string,mixed> $row
	 */
	private function batchIdentityKey(array $row): string
	{
		$slug = mb_strtolower(trim((string)($row['customerId'] ?? '')));
		if ($slug !== '') {
			return 's:' . $slug;
		}
		$name = mb_strtolower(trim((string)($row['companyName'] ?? $row['name'] ?? '')));
		if ($name !== '') {
			return 'n:' . $name;
		}

		return '';
	}

	/**
	 * Flatten a GDPR export, website-order, or {company, persons, agreements} into import rows.
	 *
	 * @param array<string,mixed> $payload
	 * @return list<array<string,mixed>>
	 */
	private function expandJsonCompany(array $payload): array
	{
		$company = isset($payload['company']) && is_array($payload['company'])
			? $payload['company']
			: $payload;
		$persons = isset($payload['persons']) && is_array($payload['persons']) ? $payload['persons'] : [];
		$agreements = isset($payload['agreements']) && is_array($payload['agreements']) ? $payload['agreements'] : [];

		$contactName = '';
		$email = '';
		foreach ($persons as $person) {
			if (!is_array($person)) {
				continue;
			}
			$isPrimary = !empty($person['isPrimary']);
			if ($contactName === '' || $isPrimary) {
				$contactName = trim((string)($person['name'] ?? ''));
				$email = trim((string)($person['email'] ?? ''));
				if ($isPrimary) {
					break;
				}
			}
		}
		// Website-order: contact lives on the payload, not in persons[].
		if ($contactName === '') {
			$contactName = trim((string)($payload['contactName'] ?? $company['contactName'] ?? ''));
		}
		if ($email === '') {
			$email = trim((string)($payload['email'] ?? $company['email'] ?? ''));
		}

		$notesBits = [];
		$baseNotes = trim((string)($company['notes'] ?? $payload['notes'] ?? ''));
		if ($baseNotes !== '') {
			$notesBits[] = $baseNotes;
		}
		$orderId = trim((string)($payload['orderId'] ?? $company['orderId'] ?? ''));
		if ($orderId !== '') {
			$notesBits[] = 'Website order ' . $orderId;
		}
		$addressParts = PostalAddressParser::fromImportPayload($payload, is_array($company) ? $company : []);
		$freeAddress = trim((string)($payload['address'] ?? $company['address'] ?? ''));
		// Only keep free-text address in notes when we could not map dedicated fields.
		if ($freeAddress !== '' && !$addressParts['parsed']) {
			$notesBits[] = $freeAddress;
		}
		$message = trim((string)($payload['message'] ?? ''));
		if ($message !== '') {
			$notesBits[] = $message;
		}

		$base = [
			'customerId' => (string)($company['slug'] ?? $company['customerId'] ?? ''),
			'companyName' => (string)($company['name'] ?? $company['companyName'] ?? ''),
			'contactName' => $contactName,
			'email' => $email,
			'addrStreet' => (string)($addressParts['addrStreet'] ?? ''),
			'addrZip' => (string)($addressParts['addrZip'] ?? ''),
			'addrCity' => (string)($addressParts['addrCity'] ?? ''),
			'country' => (string)($addressParts['country'] ?? $company['country'] ?? $payload['country'] ?? ''),
			'notes' => implode("\n", $notesBits),
		];

		if ($agreements === []) {
			return [$base];
		}

		$parentStarts = (string)($payload['startsAt'] ?? $company['startsAt'] ?? '');
		$parentUntil = (string)($payload['validUntil'] ?? $company['validUntil'] ?? '');

		$out = [];
		foreach ($agreements as $agreement) {
			if (!is_array($agreement)) {
				continue;
			}
			$limits = is_array($agreement['limits'] ?? null) ? $agreement['limits'] : [];
			$amountCents = $agreement['amountCents'] ?? $agreement['amountEurCents'] ?? null;
			$amountEur = null;
			if ($amountCents !== null && is_numeric($amountCents)) {
				$amountEur = ((int)$amountCents) / 100;
			} elseif (isset($agreement['amountEur']) && $agreement['amountEur'] !== '' && $agreement['amountEur'] !== null) {
				$amountEur = $agreement['amountEur'];
			}
			$bundle = !empty($limits['bundle']) || !empty($agreement['bundle']);
			$agreementNotes = isset($agreement['notes']) ? trim((string)$agreement['notes']) : '';
			$rowNotes = $base['notes'];
			if ($agreementNotes !== '') {
				$rowNotes = trim($rowNotes . ($rowNotes !== '' ? "\n" : '') . $agreementNotes);
			}
			$out[] = array_merge($base, [
				'productCode' => (string)($agreement['productCode'] ?? $agreement['product'] ?? ''),
				'label' => (string)($agreement['label'] ?? ''),
				'startsAt' => (string)($agreement['startsAt'] ?? $parentStarts),
				'validUntil' => (string)($agreement['validUntil'] ?? $parentUntil),
				'invoiceId' => (string)($agreement['invoiceRef'] ?? $agreement['invoiceId'] ?? ''),
				'amountEur' => $amountEur !== null ? (string)$amountEur : '0',
				'paidAt' => (string)($agreement['paidAt'] ?? ''),
				// Website-order uses seats/devices; GDPR uses limits.mobileSeats.
				'mobileSeats' => (int)($limits['mobileSeats'] ?? $agreement['mobileSeats'] ?? $agreement['seats'] ?? 0),
				'terminalDevices' => (int)($limits['terminalDevices'] ?? $agreement['terminalDevices'] ?? $agreement['devices'] ?? 0),
				'bundle' => $bundle ? '1' : '',
				'notes' => $rowNotes,
			]);
		}
		return $out !== [] ? $out : [$base];
	}

	/**
	 * Normalize mail/ops header aliases onto ImportService columns.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,string>
	 */
	public function mapImportKeys(array $row): array
	{
		$aliases = [
			'name' => 'companyName',
			'company' => 'companyName',
			'company_name' => 'companyName',
			'slug' => 'customerId',
			'customer_id' => 'customerId',
			'contactemail' => 'email',
			'contact_email' => 'email',
			'contactEmail' => 'email',
			'product' => 'productCode',
			'product_code' => 'productCode',
			'invoiceref' => 'invoiceId',
			'invoice_ref' => 'invoiceId',
			'invoiceRef' => 'invoiceId',
			'keyprefix' => 'keyFingerprint',
			'key_prefix' => 'keyFingerprint',
			'keyPrefix' => 'keyFingerprint',
			'licensekeyprefix' => 'keyFingerprint',
			'licenseKeyPrefix' => 'keyFingerprint',
			'street' => 'addrStreet',
			'addressStreet' => 'addrStreet',
			'zip' => 'addrZip',
			'postalCode' => 'addrZip',
			'postcode' => 'addrZip',
			'city' => 'addrCity',
		];

		$out = [];
		foreach ($row as $key => $value) {
			$k = (string)$key;
			$canon = $aliases[$k] ?? $aliases[mb_strtolower($k)] ?? $k;
			if (is_array($value) || is_object($value)) {
				continue;
			}
			$out[$canon] = trim((string)$value);
		}

		// Cents → euros when amountEur missing.
		if (($out['amountEur'] ?? '') === '' || ($out['amountEur'] ?? '0') === '0') {
			if (isset($row['amountEurCents']) && is_numeric($row['amountEurCents'])) {
				$out['amountEur'] = (string)(((int)$row['amountEurCents']) / 100);
			} elseif (isset($row['amountCents']) && is_numeric($row['amountCents'])) {
				$out['amountEur'] = (string)(((int)$row['amountCents']) / 100);
			}
		}

		return $out;
	}

	/**
	 * @return array{rows:list<array<string,mixed>>,errors:list<array<string,mixed>>}
	 */
	public function parseCsv(string $csv): array
	{
		$csv = $this->stripBom($csv);
		$csv = str_replace("\r\n", "\n", $csv);
		$csv = str_replace("\r", "\n", $csv);
		$lines = array_values(array_filter(explode("\n", trim($csv)), static fn ($l) => trim($l) !== ''));
		$errors = [];
		$rows = [];
		if ($lines === []) {
			return ['rows' => [], 'errors' => [['line' => 0, 'column' => null, 'reason' => 'empty']]];
		}

		$delimiter = $this->detectDelimiter($lines[0]);
		$known = array_map('strtolower', self::CSV_COLUMNS);
		foreach (['name', 'company', 'company_name', 'product', 'contactemail', 'contact_email', 'slug', 'invoice_ref', 'invoiceref'] as $alias) {
			$known[] = $alias;
		}

		$firstCells = array_map(
			static fn ($h) => mb_strtolower(trim((string)$h)),
			str_getcsv($lines[0], $delimiter)
		);
		$looksLikeHeader = false;
		foreach ($firstCells as $cell) {
			if ($cell !== '' && in_array($cell, $known, true)) {
				$looksLikeHeader = true;
				break;
			}
		}

		if (!$looksLikeHeader) {
			foreach ($lines as $i => $line) {
				$lineNo = $i + 1;
				$name = trim((string)(str_getcsv($line, $delimiter)[0] ?? ''));
				if ($name === '') {
					$errors[] = ['line' => $lineNo, 'column' => 'companyName', 'reason' => 'required'];
					continue;
				}
				$row = ['companyName' => $name, 'customerId' => ''];
				$rowError = $this->validateCsvRow($row, $lineNo);
				if ($rowError !== null) {
					$errors[] = $rowError;
					continue;
				}
				$rows[] = $this->normalizeCsvRow($row);
			}
			return ['rows' => $rows, 'errors' => $errors];
		}

		$headerRaw = str_getcsv(array_shift($lines), $delimiter);
		$header = [];
		foreach ($headerRaw as $h) {
			$header[] = $this->canonicalizeHeader((string)$h);
		}

		if (!in_array('companyName', $header, true)) {
			return [
				'rows' => [],
				'errors' => [['line' => 1, 'column' => 'companyName', 'reason' => 'missing_header']],
			];
		}

		foreach ($lines as $i => $line) {
			$lineNo = $i + 2;
			$cells = str_getcsv($line, $delimiter);
			// Excel / mail CSVs often pad or drop trailing empties — forgive length mismatch.
			if (count($cells) < count($header)) {
				$cells = array_pad($cells, count($header), '');
			} elseif (count($cells) > count($header)) {
				$cells = array_slice($cells, 0, count($header));
			}
			$row = [];
			foreach ($header as $idx => $col) {
				$row[$col] = trim((string)($cells[$idx] ?? ''));
			}
			$row = $this->mapImportKeys($row);
			$rowError = $this->validateCsvRow($row, $lineNo);
			if ($rowError !== null) {
				$errors[] = $rowError;
				continue;
			}
			$rows[] = $this->normalizeCsvRow($row);
		}

		return ['rows' => $rows, 'errors' => $errors];
	}

	private function detectDelimiter(string $headerLine): string
	{
		$commas = substr_count($headerLine, ',');
		$semis = substr_count($headerLine, ';');
		$tabs = substr_count($headerLine, "\t");
		if ($semis > $commas && $semis >= $tabs) {
			return ';';
		}
		if ($tabs > $commas && $tabs >= $semis) {
			return "\t";
		}
		return ',';
	}

	private function canonicalizeHeader(string $raw): string
	{
		$col = trim($raw);
		$lower = mb_strtolower($col);
		return match ($lower) {
			'name', 'company', 'company_name' => 'companyName',
			'slug', 'customer_id' => 'customerId',
			'product' => 'productCode',
			'contactemail', 'contact_email' => 'email',
			'invoiceref', 'invoice_ref' => 'invoiceId',
			'keyprefix', 'key_prefix', 'licensekeyprefix' => 'keyFingerprint',
			default => $col,
		};
	}

	/**
	 * Build agreement create plan for one import row — PSD §8.6 / S6.
	 *
	 * When an active agreement already exists for company+product and this row
	 * has a newer (or equal) validUntil, the proposal includes supersedePreviousId.
	 * Older-chain sales-log rows are created as superseded drafts when `_chainRole`
	 * is set by buildSalesLogSupersedeProposals().
	 *
	 * @param array<string,mixed> $row
	 * @return list<array{input:array<string,mixed>,supersedePreviousId:?int,skip:bool}>
	 */
	public function planAgreements(array $row, string $source, ?int $companyId = null): array
	{
		$salesLogId = isset($row['salesLogId']) ? (int)$row['salesLogId'] : 0;
		if ($salesLogId > 0 && $this->agreementMapper->findBySalesLogId($salesLogId) !== null) {
			return [['input' => [], 'supersedePreviousId' => null, 'skip' => true]];
		}

		// ProjectCheck / TicketCheck company-only imports may carry no license fields.
		if (in_array($source, ['projectcheck', 'ticketcheck'], true)
			&& trim((string)($row['validUntil'] ?? '')) === ''
			&& !isset($row['amountEurCents'])
			&& trim((string)($row['product'] ?? $row['productCode'] ?? '')) === ''
		) {
			return [['input' => [], 'supersedePreviousId' => null, 'skip' => true]];
		}

		$validUntil = DateMath::parseStrictDate((string)($row['validUntil'] ?? ''));
		$startsAt = DateMath::parseStrictDate((string)($row['startsAt'] ?? ''));
		if ($startsAt === null) {
			$startsAt = $validUntil !== null
				? DateMath::addDays($validUntil, -365)
				: DateMath::toUtcMidnight($this->timeFactory->getDateTime());
		}

		$product = mb_strtolower(trim((string)($row['product'] ?? $row['productCode'] ?? '')));
		if ($product === '') {
			$product = $this->inferProductCode($row);
		}
		if (!$this->productCodes->isAllowed($product)) {
			throw ValidationException::field(
				Constants::ERR_VALIDATION,
				'productCode',
				$this->l10n->t('The product code "%s" is not part of the agreement catalogue yet.', [$product]),
			);
		}
		$kind = $this->productCodes->kindFor($product);

		$limits = [];
		if ($kind === 'license') {
			$limits = [
				'mobileSeats' => max(0, (int)($row['mobileSeats'] ?? 0)),
				'terminalDevices' => max(0, (int)($row['terminalDevices'] ?? 0)),
				'bundle' => !empty($row['bundle']),
			];
			if ($limits['mobileSeats'] + $limits['terminalDevices'] <= 0) {
				$limits['mobileSeats'] = 1;
			}
		} elseif ($kind === 'partner') {
			$limits = ['hoursQuota' => Constants::PARTNER_DEFAULT_QUOTAS[$product] ?? 10];
		}

		$amountCents = isset($row['amountEurCents'])
			? (int)$row['amountEurCents']
			: (int)round(((float)($row['amountEur'] ?? 0)) * 100);

		$fingerprint = (string)($row['keyFingerprint'] ?? $row['licenseKeyPrefix'] ?? '');
		$invoiceRef = (string)($row['invoiceId'] ?? $row['invoice_ref'] ?? '');
		$paidAt = trim((string)($row['paidAt'] ?? ''));
		$invoiceStatus = $paidAt !== '' ? 'paid' : ($invoiceRef !== '' ? 'sent' : 'none');

		// Always create via the legal draft→active path; historical “older key”
		// rows are marked superseded after insert (draft→superseded is illegal).
		$chainRole = (string)($row['_chainRole'] ?? 'active');

		// Normalized rows always carry 'label' — often ''. Only a non-empty
		// explicit label wins over the "<company> <product>" default.
		$label = trim((string)($row['label'] ?? ''));
		if ($label === '') {
			$label = trim((string)($row['companyName'] ?? 'License')) . ' ' . $product;
		}
		// FM-03: test licences are marked at import — display prefix on the
		// label plus the `test-license` notes marker (the SSoT readers use).
		$rowNotes = isset($row['notes']) ? (string)$row['notes'] : null;
		if (self::isTestRow($row)) {
			$label = self::markTestLabel($label);
			$rowNotes = self::appendTestMarker($rowNotes);
		}

		$input = [
			'kind' => $kind,
			'productCode' => $product,
			'label' => $label,
			'limits' => $limits,
			'startsAt' => $startsAt->format('Y-m-d'),
			'validUntil' => $validUntil?->format('Y-m-d'),
			'amountCents' => max(0, $amountCents),
			'invoiceRef' => $invoiceRef !== '' ? $invoiceRef : null,
			'invoiceStatus' => $invoiceStatus,
			'salesLogId' => $salesLogId > 0 ? $salesLogId : null,
			'keyFingerprint' => $fingerprint !== '' ? mb_substr($fingerprint, 0, 64) : null,
			'status' => 'active',
			'notes' => $rowNotes,
			'_chainRole' => $chainRole,
		];

		$supersedePreviousId = null;
		if ($companyId !== null && $companyId > 0 && $chainRole === 'active') {
			$existing = $this->agreementMapper->findActiveByCompanyProduct($companyId, $product);
			if ($existing !== null) {
				$existingUntil = $existing->getValidUntil();
				$existingDate = $existingUntil instanceof \DateTimeInterface
					? $existingUntil->format('Y-m-d')
					: '';
				$newDate = $validUntil?->format('Y-m-d') ?? '';
				if ($newDate !== '' && ($existingDate === '' || strcmp($newDate, $existingDate) >= 0)) {
					$supersedePreviousId = (int)$existing->getId();
				}
			}
		}

		return [['input' => $input, 'supersedePreviousId' => $supersedePreviousId, 'skip' => false, 'chainRole' => $chainRole]];
	}

	/** FM-03: facade row carries the LicenseOps test flag. */
	public static function isTestRow(array $row): bool
	{
		return ($row['isTest'] ?? false) === true || ($row['isTest'] ?? null) === 1;
	}

	/** Idempotent display prefix for test licences (FM-03). */
	public static function markTestLabel(string $label): string
	{
		return str_starts_with($label, Constants::DEMO_LABEL_PREFIX)
			? $label
			: Constants::DEMO_LABEL_PREFIX . $label;
	}

	/** Idempotent `test-license` notes marker (FM-03 SSoT line). */
	public static function appendTestMarker(?string $notes): string
	{
		$marker = Constants::TEST_LICENSE_NOTE_MARKER;
		$notes = trim((string)$notes);
		if ($notes === '') {
			return $marker;
		}
		foreach (preg_split('/\r\n|\r|\n/', $notes) ?: [] as $line) {
			if (trim($line) === $marker) {
				return $notes;
			}
		}
		return $notes . "\n" . $marker;
	}

	/**
	 * Operator exclusion patterns for internal-QA test rows (OP-Q4):
	 * JSON list in app config `test_license_exclusions`. A row matches when
	 * an entry equals/prefix-matches customerId, appears in the company
	 * name, or appears in the contact email (case-insensitive).
	 *
	 * @param array<string,mixed> $row
	 */
	public function isExcludedTestRow(array $row): bool
	{
		foreach ($this->testLicenseExclusions() as $entry) {
			$customerId = mb_strtolower(trim((string)($row['customerId'] ?? '')));
			$company = mb_strtolower(trim((string)($row['companyName'] ?? $row['name'] ?? '')));
			$email = mb_strtolower(trim((string)($row['contactEmail'] ?? $row['email'] ?? '')));
			if ($customerId !== '' && ($customerId === $entry || str_starts_with($customerId, $entry))) {
				return true;
			}
			if ($company !== '' && str_contains($company, $entry)) {
				return true;
			}
			if ($email !== '' && str_contains($email, $entry)) {
				return true;
			}
		}
		return false;
	}

	/** @return list<string> */
	public function testLicenseExclusions(): array
	{
		$raw = '[]';
		if ($this->config !== null) {
			try {
				$raw = (string)$this->config->getAppValue('customercheck', Constants::CONFIG_TEST_LICENSE_EXCLUSIONS, '[]');
			} catch (\Throwable) {
				$raw = '[]';
			}
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return [];
		}
		$out = [];
		foreach ($decoded as $entry) {
			$entry = mb_strtolower(trim((string)$entry));
			if ($entry !== '') {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * FM-03 backfill: mark already-imported test licences (label prefix +
	 * notes marker), idempotently, keyed by sales-log id → facade isTest.
	 * Dry-run (default in the occ command) writes nothing. Aborts when the
	 * facade returns zero rows — a silent empty would mark nothing and
	 * look like success (spec failure mode). Rows failing the filter gate
	 * (no contact email / excluded) are skipped, never marked (NN-07).
	 *
	 * @return array{aborted:bool,reason:?string,facadeRows:int,testRows:int,matched:int,wouldMark:int,marked:int,alreadyMarked:int,skipped:int,errors:int}
	 */
	public function markTestLicences(bool $apply): array
	{
		$counts = [
			'aborted' => false, 'reason' => null, 'facadeRows' => 0, 'testRows' => 0,
			'matched' => 0, 'wouldMark' => 0, 'marked' => 0, 'alreadyMarked' => 0,
			'skipped' => 0, 'errors' => 0,
		];
		$rows = $this->facades->listSalesLogRows(2000);
		$counts['facadeRows'] = count($rows);
		if ($rows === []) {
			$counts['aborted'] = true;
			$counts['reason'] = 'sales_log_facade_returned_0_rows';
			return $counts;
		}
		foreach ($rows as $row) {
			if (!self::isTestRow($row)) {
				continue;
			}
			$counts['testRows']++;
			$contactEmail = trim((string)($row['contactEmail'] ?? $row['email'] ?? ''));
			if ($contactEmail === '' || $this->isExcludedTestRow($row)) {
				$counts['skipped']++;
				continue;
			}
			$salesLogId = isset($row['salesLogId']) ? (int)$row['salesLogId'] : 0;
			if ($salesLogId <= 0) {
				$counts['skipped']++;
				continue;
			}
			try {
				$agreement = $this->agreementMapper->findBySalesLogId($salesLogId);
			} catch (\Throwable) {
				$counts['errors']++;
				continue;
			}
			if ($agreement === null) {
				$counts['skipped']++;
				continue;
			}
			$counts['matched']++;
			$newLabel = self::markTestLabel((string)$agreement->getLabel());
			$newNotes = self::appendTestMarker($agreement->getNotes());
			$changed = $newLabel !== (string)$agreement->getLabel()
				|| $newNotes !== trim((string)($agreement->getNotes() ?? ''));
			if (!$changed) {
				// Normalise a stored trailing-whitespace-only difference as marked.
				if ($newNotes === trim((string)($agreement->getNotes() ?? ''))) {
					$counts['alreadyMarked']++;
					continue;
				}
			}
			if (!$apply) {
				$counts['wouldMark']++;
				continue;
			}
			try {
				$agreement->setLabel($newLabel);
				$agreement->setNotes($newNotes);
				$this->agreementMapper->update($agreement);
				$counts['marked']++;
			} catch (\Throwable) {
				$counts['errors']++;
			}
		}
		return $counts;
	}

	/**
	 * Build supersede chain for multiple sales-log rows of the same customer+product.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>> proposals ordered oldest→newest with chain hints
	 */
	public function buildSalesLogSupersedeProposals(array $rows): array
	{
		$groups = [];
		foreach ($rows as $row) {
			$key = mb_strtolower((string)($row['customerId'] ?? '')) . '|' . mb_strtolower((string)($row['product'] ?? 'azc'));
			$groups[$key][] = $row;
		}
		$out = [];
		foreach ($groups as $group) {
			usort($group, static function (array $a, array $b): int {
				return strcmp((string)($a['validUntil'] ?? ''), (string)($b['validUntil'] ?? ''));
			});
			$prevSalesLogId = null;
			foreach ($group as $i => $row) {
				$isNewest = $i === count($group) - 1;
				$row['_chainRole'] = $isNewest ? 'active' : 'superseded';
				$row['_supersedesSalesLogId'] = $prevSalesLogId;
				$out[] = $row;
				$prevSalesLogId = isset($row['salesLogId']) ? (int)$row['salesLogId'] : null;
			}
		}
		return $out;
	}

	/** @param array<string,string> $row */
	private function validateCsvRow(array $row, int $lineNo): ?array
	{
		if (trim($row['companyName'] ?? '') === '') {
			return ['line' => $lineNo, 'column' => 'companyName', 'reason' => 'required'];
		}
		$slug = trim($row['customerId'] ?? '');
		if ($slug !== '' && !SlugService::isValid(mb_strtolower($slug))) {
			return ['line' => $lineNo, 'column' => 'customerId', 'reason' => 'SLUG_INVALID'];
		}
		$email = trim($row['email'] ?? '');
		if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return ['line' => $lineNo, 'column' => 'email', 'reason' => 'EMAIL_INVALID'];
		}
		$until = trim($row['validUntil'] ?? '');
		if ($until !== '' && DateMath::parseStrictDate($until) === null) {
			return ['line' => $lineNo, 'column' => 'validUntil', 'reason' => 'bad_date'];
		}
		$starts = trim($row['startsAt'] ?? '');
		if ($starts !== '' && DateMath::parseStrictDate($starts) === null) {
			return ['line' => $lineNo, 'column' => 'startsAt', 'reason' => 'bad_date'];
		}
		$productCode = mb_strtolower(trim($row['productCode'] ?? $row['product'] ?? ''));
		if ($productCode !== '' && preg_match(ProductCodeRegistry::CUSTOM_PATTERN, $productCode) !== 1) {
			return ['line' => $lineNo, 'column' => 'productCode', 'reason' => 'PRODUCT_CODE_INVALID'];
		}
		return null;
	}

	/** @param array<string,string> $row @return array<string,mixed> */
	private function normalizeCsvRow(array $row): array
	{
		$name = trim($row['companyName'] ?? '');
		$customerId = mb_strtolower(trim($row['customerId'] ?? ''));
		if ($customerId === '' && $name !== '') {
			$customerId = SlugService::slugify($name);
		}
		$bundleRaw = trim((string)($row['bundle'] ?? ''));
		$bundle = $bundleRaw !== '' && $bundleRaw !== '0' && mb_strtolower($bundleRaw) !== 'false';
		return [
			'customerId' => $customerId,
			'companyName' => $name,
			'contactName' => trim($row['contactName'] ?? ''),
			'email' => mb_strtolower(trim($row['email'] ?? '')),
			'addrStreet' => trim($row['addrStreet'] ?? ''),
			'addrZip' => trim($row['addrZip'] ?? ''),
			'addrCity' => trim($row['addrCity'] ?? ''),
			'country' => trim($row['country'] ?? ''),
			'product' => mb_strtolower(trim($row['product'] ?? $row['productCode'] ?? '')),
			'productCode' => mb_strtolower(trim($row['productCode'] ?? $row['product'] ?? '')),
			'label' => trim($row['label'] ?? ''),
			'mobileSeats' => (int)($row['mobileSeats'] ?? 0),
			'terminalDevices' => (int)($row['terminalDevices'] ?? 0),
			'bundle' => $bundle,
			'startsAt' => trim($row['startsAt'] ?? ''),
			'validUntil' => trim($row['validUntil'] ?? ''),
			'invoiceId' => trim($row['invoiceId'] ?? ''),
			'amountEur' => trim($row['amountEur'] ?? '0'),
			'paidAt' => trim($row['paidAt'] ?? ''),
			'notes' => trim($row['notes'] ?? ''),
		];
	}

	/** @param array<string,mixed> $row */
	private function inferProductCode(array $row): string
	{
		$mobileSeats = max(0, (int)($row['mobileSeats'] ?? 0));
		$terminalDevices = max(0, (int)($row['terminalDevices'] ?? 0));
		if ($mobileSeats > 0 || $terminalDevices > 0) {
			return 'azc';
		}

		return 'custom';
	}

	/** @param array<string,mixed> $row */
	private function maybeCreatePerson(int $companyId, array $row, string $actor, \DateTimeInterface $now): void
	{
		$name = trim((string)($row['contactName'] ?? ''));
		$email = trim((string)($row['email'] ?? ''));
		if ($name === '' && $email === '') {
			return;
		}
		$person = new Person();
		$person->setCompanyId($companyId);
		$person->setName($name !== '' ? $name : $email);
		$person->setEmail($email !== '' ? mb_strtolower($email) : null);
		$person->setIsPrimary(1);
		$person->setCreatedBy($actor);
		$person->setCreatedAt($now instanceof \DateTime ? $now : new \DateTime($now->format('c')));
		$person->setUpdatedAt($person->getCreatedAt());
		$this->personMapper->insert($person);
	}
}
