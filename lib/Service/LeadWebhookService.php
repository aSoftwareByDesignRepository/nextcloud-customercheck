<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\Deal;
use OCA\CustomerCheck\Db\DealMapper;
use OCA\CustomerCheck\Db\PersonMapper;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Support\DateMath;
use OCA\CustomerCheck\Support\LeadSource;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;

/**
 * Website lead intake — PSD §14.4.
 *
 * Person creation goes through PersonService so the primary-contact invariant
 * serialises under the company lock (same path as the UI). Phone-only leads
 * open a call activity; email leads open an email reply activity (§8.9 E3).
 */
class LeadWebhookService
{
	public function __construct(
		private readonly SettingsService $settings,
		private readonly RateLimitService $rateLimit,
		private readonly CompanyService $companyService,
		private readonly WorkspaceService $workspaces,
		private readonly SlugService $slugService,
		private readonly PersonService $personService,
		private readonly PersonMapper $personMapper,
		private readonly DealMapper $dealMapper,
		private readonly ActivityMapper $activityMapper,
		private readonly TimelineService $timelineService,
		private readonly NotificationService $notificationService,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l10n,
		private readonly ?\OCA\CustomerCheck\Db\CompanyMapper $companyMapper = null,
	) {
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{companyId:int,dealId:int,slug:string}
	 */
	public function handle(string $token, string $clientIp, array $payload): array
	{
		if (!$this->settings->tokenMatches(Constants::CONFIG_LEAD_TOKEN, $token)) {
			throw ValidationException::field(Constants::ERR_HOOK_TOKEN_INVALID, 'token', $this->l10n->t('Invalid or revoked lead token.'));
		}
		if (!$this->rateLimit->allow('lead:' . $clientIp, Constants::HOOK_RATE_LIMIT, Constants::HOOK_RATE_WINDOW_SECONDS)) {
			throw ValidationException::field(Constants::ERR_HOOK_RATE_LIMITED, 'rate', $this->l10n->t('Too many requests. Try again later.'));
		}
		// SU-FM-02 L-02: Producer budget per workspace (defeats IP rotation floods)
		$defaultWs = $this->workspaces->findDefault();
		$workspaceId = $defaultWs !== null ? (int)$defaultWs->getId() : 0;
		if ($workspaceId > 0 && !$this->rateLimit->allow('lead-ws:' . $workspaceId, Constants::LEAD_PRODUCER_BUDGET, Constants::HOOK_RATE_WINDOW_SECONDS)) {
			throw ValidationException::field(Constants::ERR_HOOK_RATE_LIMITED, 'rate', $this->l10n->t('Too many requests. Try again later.'));
		}

		$companyName = trim((string)($payload['companyName'] ?? ''));
		$email = trim((string)($payload['email'] ?? ''));
		$phone = trim((string)($payload['phone'] ?? ''));
		$contactName = trim((string)($payload['contactName'] ?? ''));
		$message = trim((string)($payload['message'] ?? ''));
		$productInterest = trim((string)($payload['productInterest'] ?? ''));
		$lang = (string)($payload['lang'] ?? 'de');
		if (!in_array($lang, Constants::LANGUAGES, true)) {
			$lang = 'de';
		}

		$fields = [];
		if (mb_strlen($companyName) < 2) {
			$fields['companyName'] = $this->l10n->t('Company name is required.');
		}
		$emailOk = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL);
		$phoneOk = mb_strlen($phone) >= 5;
		if (!$emailOk && !$phoneOk) {
			$fields['email'] = $this->l10n->t('Provide a valid email or a phone number (at least 5 characters).');
		}
		if ($fields !== []) {
			throw new ValidationException(Constants::ERR_HOOK_VALIDATION, $this->l10n->t('Please correct the highlighted fields.'), $fields);
		}

		$now = $this->timeFactory->getDateTime();
		$company = null;
		$createdNewCompany = false;
		if ($emailOk) {
			// Email match only inside the default intake workspace — never attach
			// a lead to another circle’s book (§3.3 / §18.1).
			$matches = $workspaceId > 0
				? $this->personMapper->findByEmail($email, $workspaceId)
				: [];
			foreach ($matches as $person) {
				$candidate = $this->companyService->get((int)$person->getCompanyId());
				if (!$candidate->isArchived()) {
					$company = $candidate;
					break;
				}
			}
		}
		if ($company === null) {
			$slug = $this->slugService->suggestUnique($companyName);
			$create = [
				'name' => $companyName,
				'slug' => $slug,
				'lang' => $lang,
				'status' => 'lead',
			];
			if ($workspaceId > 0) {
				$create['workspaceId'] = $workspaceId;
			}
			$company = $this->companyService->create($create, 'webhook');
			$createdNewCompany = true;
			if ($contactName !== '' || $emailOk || $phoneOk) {
				$this->personService->create((int)$company->getId(), [
					'name' => $contactName !== '' ? $contactName : $companyName,
					'email' => $emailOk ? $email : null,
					'phone' => $phoneOk ? $phone : null,
					'isPrimary' => true,
				], 'webhook');
			}
		}

		$deal = $this->findOrCreateLeadDeal(
			$company,
			$productInterest,
			$now,
			LeadSource::normalize((string)($payload['source'] ?? 'website'), false) ?? 'website',
		);

		// SU-FM-02: Parse v2 intake fields (sourceDetail, referrerHost, companySizeBand, currentTool, consent)
		$intakeFields = self::parseIntakeFields($payload);

		$activity = new Activity();
		$activity->setCompanyId((int)$company->getId());
		$activity->setDealId((int)$deal->getId());
		// Phone-only inquiries become call tasks; otherwise reply-by-email (§8.9 E3).
		$activity->setType($emailOk ? 'email' : 'call');
		$activity->setTitle($this->l10n->t('Reply to inquiry'));
		$details = $message !== '' ? mb_substr($message, 0, 4000) : null;
		// SU-FM-02: Append human-readable intake line when ≥1 field present
		$intakeLine = self::intakeHumanLine($intakeFields);
		if ($intakeLine !== '') {
			$details = ($details !== null && $details !== '' ? $details . "\n\n" : '') . $intakeLine;
			$details = mb_substr($details, 0, 4000);
		}
		$activity->setDetails($details);
		$activity->setDueDate(new \DateTime(DateMath::toUtcMidnight($now)->format('Y-m-d')));
		$activity->setOrigin('webhook');
		$activity->setCreatedBy('webhook');
		$activity->setCreatedAt($now);
		$activity->setUpdatedAt($now);
		$this->activityMapper->insert($activity);

		$timelinePayload = [
			'dealId' => (int)$deal->getId(),
			'source' => (string)($payload['source'] ?? 'website'),
		];
		// SU-FM-02: Merge normalized intake fields into timeline payload
		foreach ($intakeFields as $key => $value) {
			if ($value !== null && $value !== '') {
				$timelinePayload[$key] = $value;
			}
		}
		// SU-FM-10 (lead seam): a fresh company whose other slug spelling
		// already exists in this workspace is a review hint for a human —
		// recorded on the timeline, never auto-merged, intake never blocked.
		if ($createdNewCompany && $workspaceId > 0) {
			$variants = ImportMatcher::slugVariants($companyName);
			$timelinePayload['slugVariantsTried'] = $variants;
			if ($this->companyMapper !== null) {
				$candidateIds = [];
				foreach ($variants as $variant) {
					$existing = $this->companyMapper->findBySlug($variant);
					if ($existing !== null
						&& (int)$existing->getId() !== (int)$company->getId()
						&& (int)($existing->getWorkspaceId() ?? 0) === $workspaceId
						&& !$existing->isArchived()) {
						$candidateIds[] = (int)$existing->getId();
					}
				}
				if ($candidateIds !== []) {
					$timelinePayload['matchReviewCandidateCompanyIds'] = array_values(array_unique($candidateIds));
				}
			}
		}
		$this->timelineService->append((int)$company->getId(), 'lead.webhook', 'webhook', $timelinePayload);
		$notifyWs = (int)($company->getWorkspaceId() ?? 0);
		$leadParams = ['slug' => (string)$company->getSlug(), 'name' => (string)$company->getName()];
		if ($notifyWs > 0) {
			$this->notificationService->notifyWorkspaceUsers(
				$notifyWs,
				Constants::NOTIFY_LEAD,
				'company',
				(string)$company->getId(),
				$leadParams,
			);
		}

		return [
			'companyId' => (int)$company->getId(),
			'dealId' => (int)$deal->getId(),
			'slug' => (string)$company->getSlug(),
		];
	}

	private function findOrCreateLeadDeal(
		Company $company,
		string $productInterest,
		\DateTimeInterface $now,
		string $leadSource,
	): Deal {
		$openDeals = $this->dealMapper->findOpenByCompany((int)$company->getId());
		foreach ($openDeals as $candidate) {
			if ((string)$candidate->getStage() === 'lead') {
				return $candidate;
			}
		}

		$wsId = (int)($company->getWorkspaceId() ?? 0);
		$slaHours = Constants::LEAD_SLA_HOURS_DEFAULT;
		if ($wsId > 0) {
			$slaHours = max(1, (int)$this->workspaces->getSettings($wsId)['leadSlaHours']);
		}

		$primaryPersonId = $this->primaryPersonIdForCompany((int)$company->getId());

		$stamp = $now instanceof \DateTime ? clone $now : \DateTime::createFromInterface($now);
		$deal = new Deal();
		$deal->setCompanyId((int)$company->getId());
		$deal->setTitle($productInterest !== '' ? $productInterest : $this->l10n->t('Website inquiry'));
		$deal->setStage('lead');
		$deal->setValueCents(0);
		$deal->setLeadSource(LeadSource::isKnown($leadSource) ? $leadSource : 'website');
		if ($primaryPersonId !== null) {
			$deal->setPersonId($primaryPersonId);
		}
		// Unowned until claimed on Today (§18.7) — chase surfaces with Claim CTA.
		$deal->setOwnerUserId(null);
		$deal->setLeadSlaDueAt((clone $stamp)->modify('+' . $slaHours . ' hours'));
		$deal->setStageChangedAt($stamp);
		$deal->setCreatedBy('webhook');
		$deal->setCreatedAt($stamp);
		$deal->setUpdatedAt($stamp);

		return $this->dealMapper->insert($deal);
	}

	private function primaryPersonIdForCompany(int $companyId): ?int
	{
		if ($companyId <= 0) {
			return null;
		}
		$primary = $this->personMapper->findPrimary($companyId);

		return $primary !== null ? (int)$primary->getId() : null;
	}

	/**
	 * SU-FM-02: Parse and validate v2 intake fields.
	 * All fields optional; invalid fields dropped (never request-failed).
	 * Public/static so the support hook (SU-FM-03) stores intake fields
	 * under exactly the same rules — one parser, two hooks.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed> Normalized fields for timeline payload
	 */
	public static function parseIntakeFields(array $payload): array
	{
		$fields = [];

		// Consent handling (SU-Q1 default: record-if-present + consentMissing honesty)
		$consent = $payload['consent'] ?? null;
		$consentGiven = false;
		if (is_array($consent) && ($consent['given'] ?? false) === true) {
			$consentGiven = true;
			// Store consent record (at, textVersion)
			$at = trim((string)($consent['at'] ?? ''));
			$textVersion = trim((string)($consent['textVersion'] ?? ''));
			if ($at !== '' && mb_strlen($at) <= 32) {
				$fields['consentAt'] = $at;
			}
			if ($textVersion !== '' && mb_strlen($textVersion) <= 32) {
				$fields['consentTextVersion'] = $textVersion;
			}
		} else {
			// No valid consent → record honesty flag, ignore other fields per AC-2.4
			$fields['consentMissing'] = true;
			// Per AC-2.4: when consent.given=false, fields ignored except consentMissing
			// But for v1 back-compat (AC-2.3), we still process other fields when consent absent entirely.
			// Distinction: if consent key present but given=false → ignore fields.
			// If consent key absent (v1 payload) → process fields + consentMissing.
			if (is_array($consent) && array_key_exists('given', $consent)) {
				return $fields;
			}
		}

		// sourceDetail: {utmSource?, utmMedium?, utmCampaign?} each ≤80 chars [A-Za-z0-9._-]
		$sourceDetail = $payload['sourceDetail'] ?? null;
		if (is_array($sourceDetail)) {
			foreach (['utmSource', 'utmMedium', 'utmCampaign'] as $key) {
				$value = $sourceDetail[$key] ?? null;
				if (is_string($value)) {
					$value = trim($value);
					if ($value !== '' && mb_strlen($value) <= 80 && preg_match('/^[A-Za-z0-9._-]+$/', $value) === 1) {
						$fields[$key] = $value;
					}
				}
			}
		}

		// referrerHost: host-only (scheme+path stripped), ≤120 chars
		$referrerHost = $payload['referrerHost'] ?? null;
		if (is_string($referrerHost)) {
			$referrerHost = trim($referrerHost);
			if ($referrerHost !== '' && mb_strlen($referrerHost) <= 120) {
				// Strip scheme if present
				if (str_contains($referrerHost, '://')) {
					$parts = parse_url($referrerHost);
					$referrerHost = $parts['host'] ?? '';
				}
				// Strip path/query/fragment
				$referrerHost = explode('/', $referrerHost)[0];
				$referrerHost = explode('?', $referrerHost)[0];
				$referrerHost = explode('#', $referrerHost)[0];
				// Validate host shape (basic: no spaces, contains dot or localhost)
				if ($referrerHost !== '' && !str_contains($referrerHost, ' ') && (str_contains($referrerHost, '.') || $referrerHost === 'localhost')) {
					$fields['referrerHost'] = $referrerHost;
				}
			}
		}

		// companySizeBand: ∈ {1-9,10-49,50-249,250+}
		$companySizeBand = $payload['companySizeBand'] ?? null;
		if (is_string($companySizeBand)) {
			$companySizeBand = trim($companySizeBand);
			if (in_array($companySizeBand, ['1-9', '10-49', '50-249', '250+'], true)) {
				$fields['companySizeBand'] = $companySizeBand;
			}
		}

		// currentTool: free text ≤80, control-chars stripped
		$currentTool = $payload['currentTool'] ?? null;
		if (is_string($currentTool)) {
			$currentTool = trim($currentTool);
			// Strip control chars (except tab/newline which become spaces)
			$currentTool = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $currentTool) ?? '';
			$currentTool = trim($currentTool);
			if ($currentTool !== '' && mb_strlen($currentTool) <= 80) {
				$fields['currentTool'] = $currentTool;
			}
		}

		return $fields;
	}

	/**
	 * SU-FM-02: Build human-readable intake line for activity details.
	 * Format: [ intake: src=<utmSource/medium/campaign>, via=<host>, size=<band>, uses=<currentTool> ]
	 *
	 * @param array<string, mixed> $fields
	 */
	public static function intakeHumanLine(array $fields): string
	{
		$parts = [];

		// Source: utmSource/utmMedium/utmCampaign
		$srcParts = [];
		foreach (['utmSource', 'utmMedium', 'utmCampaign'] as $key) {
			if (!empty($fields[$key])) {
				$srcParts[] = (string)$fields[$key];
			}
		}
		if ($srcParts !== []) {
			$parts[] = 'src=' . implode('/', $srcParts);
		}

		if (!empty($fields['referrerHost'])) {
			$parts[] = 'via=' . (string)$fields['referrerHost'];
		}
		if (!empty($fields['companySizeBand'])) {
			$parts[] = 'size=' . (string)$fields['companySizeBand'];
		}
		if (!empty($fields['currentTool'])) {
			$parts[] = 'uses=' . (string)$fields['currentTool'];
		}

		if ($parts === []) {
			return '';
		}

		return '[ intake: ' . implode(', ', $parts) . ' ]';
	}
}
