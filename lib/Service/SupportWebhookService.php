<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Db\Activity;
use OCA\CustomerCheck\Db\ActivityMapper;
use OCA\CustomerCheck\Db\Company;
use OCA\CustomerCheck\Db\PersonMapper;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Integration\SiblingFacadeContracts;
use OCA\CustomerCheck\Support\DateMath;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * SU-FM-03: website support intake → CRM activity + TicketCheck ticket.
 *
 * Token class mirrors lead/order ({@see LeadWebhookService}); rate limits:
 * per-IP bucket + per-workspace producer budget (IP-rotation defence).
 *
 * Idempotency (AC-3.4, builder-documented mechanism): the website sends a
 * client-generated `requestId` (its supportId). The first handling stores
 * `supportRequestId:<id>` in the activity details; a replay within 24h
 * finds that activity (companyId + createdBy=webhook-support search,
 * PHP-side window filter) and returns it without creating a second
 * activity or ticket. The same requestId also rides into TC as the
 * ticket `source_ref`, so both sides stay auditable.
 *
 * Ticket creation is feature-detected twice over: the TC write facade must
 * be present at FACADE_VERSION ≥ 2 with createTicket(), AND an NC actor uid
 * must be configured (`support_ticket_actor`) — the facade binds that user
 * server-side. Either missing → activity-only fallback with
 * `ticketCreateUnavailable:true` (AC-3.2); the buyer never sees an error.
 */
class SupportWebhookService
{
	public const ACTOR = 'webhook-support';
	private const DEDUPE_WINDOW_HOURS = 24;

	public function __construct(
		private readonly SettingsService $settings,
		private readonly RateLimitService $rateLimit,
		private readonly CompanyService $companyService,
		private readonly WorkspaceService $workspaces,
		private readonly SlugService $slugService,
		private readonly PersonService $personService,
		private readonly PersonMapper $personMapper,
		private readonly ActivityMapper $activityMapper,
		private readonly TimelineService $timelineService,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l10n,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * @param array<string, mixed> $payload contactName, email, apps[], problem, partnerShortName,
	 *                                      companyName?, requestId (supportId)
	 * @return array{companyId:int, activityId:int, ticketId:int|null, ticketCreateUnavailable:bool, duplicate:bool}
	 */
	public function handle(string $token, string $clientIp, array $payload): array
	{
		if (!$this->settings->tokenMatches(Constants::CONFIG_SUPPORT_TOKEN, $token)) {
			throw ValidationException::field(Constants::ERR_HOOK_TOKEN_INVALID, 'token', $this->l10n->t('Invalid or revoked support token.'));
		}
		if (!$this->rateLimit->allow('support:' . $clientIp, Constants::HOOK_RATE_LIMIT, Constants::HOOK_RATE_WINDOW_SECONDS)) {
			throw ValidationException::field(Constants::ERR_HOOK_RATE_LIMITED, 'rate', $this->l10n->t('Too many requests. Try again later.'));
		}
		$defaultWs = $this->workspaces->findDefault();
		$workspaceId = $defaultWs !== null ? (int)$defaultWs->getId() : 0;
		if ($workspaceId > 0 && !$this->rateLimit->allow('support-ws:' . $workspaceId, Constants::SUPPORT_PRODUCER_BUDGET, Constants::HOOK_RATE_WINDOW_SECONDS)) {
			throw ValidationException::field(Constants::ERR_HOOK_RATE_LIMITED, 'rate', $this->l10n->t('Too many requests. Try again later.'));
		}

		$contactName = mb_substr(trim((string)($payload['contactName'] ?? '')), 0, 200);
		$email = mb_strtolower(trim((string)($payload['email'] ?? '')), 'UTF-8');
		$companyNameIn = mb_substr(trim((string)($payload['companyName'] ?? '')), 0, 200);
		$problem = mb_substr(trim((string)($payload['problem'] ?? '')), 0, 4000);
		$partnerShortName = mb_substr(trim((string)($payload['partnerShortName'] ?? '')), 0, 80);
		$requestId = mb_substr(trim((string)($payload['requestId'] ?? '')), 0, 80);
		$apps = [];
		foreach (is_array($payload['apps'] ?? null) ? $payload['apps'] : [] as $app) {
			$app = mb_substr(trim((string)$app), 0, 64);
			if ($app !== '') {
				$apps[] = $app;
			}
		}

		$fields = [];
		if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			$fields['email'] = $this->l10n->t('Provide a valid email address.');
		}
		if ($problem === '') {
			$fields['problem'] = $this->l10n->t('Describe the problem.');
		}
		if ($fields !== []) {
			throw new ValidationException(Constants::ERR_HOOK_VALIDATION, $this->l10n->t('Please correct the highlighted fields.'), $fields);
		}

		$now = $this->timeFactory->getDateTime();
		$company = $this->resolveCompany($email, $companyNameIn, $contactName, $workspaceId);

		// AC-3.4: replayed spool (same requestId within 24h) → no second
		// activity, no second ticket.
		if ($requestId !== '') {
			$existing = $this->findDuplicateActivity((int)$company->getId(), $requestId, $now);
			if ($existing !== null) {
				return [
					'companyId' => (int)$company->getId(),
					'activityId' => (int)$existing->getId(),
					'ticketId' => null,
					'ticketCreateUnavailable' => false,
					'duplicate' => true,
				];
			}
		}

		// Ticket first (when available) so the activity can carry the id.
		[$ticketId, $ticketUnavailable, $ticketCustomerLinkPending, $tcCustomerId] = $this->createTicketIfAvailable(
			$company, $contactName, $email, $problem, $apps, $requestId, $now,
		);

		$detailsLines = [
			$problem,
			'',
			'From: ' . ($contactName !== '' ? $contactName : $email) . ' <' . $email . '>',
		];
		if ($apps !== []) {
			$detailsLines[] = 'Apps: ' . implode(', ', $apps);
		}
		if ($partnerShortName !== '') {
			$detailsLines[] = 'Partner: ' . $partnerShortName;
		}
		if ($requestId !== '') {
			$detailsLines[] = 'supportRequestId:' . $requestId;
		}
		if ($ticketId !== null) {
			$detailsLines[] = 'TicketCheck ticket #' . $ticketId;
		}
		if ($ticketCustomerLinkPending && $tcCustomerId !== null) {
			$detailsLines[] = 'TicketCheck customer link #' . $tcCustomerId . ' pending (persist retry required)';
		}
		// SU-FM-02: structured intake fields (same parser as the lead hook).
		$intakeFields = LeadWebhookService::parseIntakeFields($payload);
		$intakeLine = LeadWebhookService::intakeHumanLine($intakeFields);
		if ($intakeLine !== '') {
			$detailsLines[] = '';
			$detailsLines[] = $intakeLine;
		}

		$activity = new Activity();
		$activity->setCompanyId((int)$company->getId());
		$activity->setType('email');
		$activity->setTitle($this->l10n->t('Support intake (website)'));
		$activity->setDetails(mb_substr(implode("\n", $detailsLines), 0, 4000));
		$activity->setDueDate(new \DateTime(DateMath::toUtcMidnight($now)->format('Y-m-d')));
		$activity->setOrigin('webhook');
		$activity->setCreatedBy(self::ACTOR);
		$activity->setCreatedAt($now);
		$activity->setUpdatedAt($now);
		$this->activityMapper->insert($activity);

		$timelinePayload = [
			'activityId' => (int)$activity->getId(),
			'requestId' => $requestId,
			'apps' => $apps,
			'partnerShortName' => $partnerShortName,
			'ticketId' => $ticketId,
		];
		if ($ticketUnavailable) {
			$timelinePayload['ticketCreateUnavailable'] = true;
		}
		if ($ticketCustomerLinkPending) {
			$timelinePayload['ticketCustomerLinkPending'] = true;
			$timelinePayload['tcCustomerId'] = $tcCustomerId;
		}
		// SU-FM-02: normalized intake fields ride the timeline (additive keys).
		foreach ($intakeFields as $key => $value) {
			if ($value !== null && $value !== '') {
				$timelinePayload[$key] = $value;
			}
		}
		$this->timelineService->append((int)$company->getId(), 'support.webhook', self::ACTOR, $timelinePayload);

		return [
			'companyId' => (int)$company->getId(),
			'activityId' => (int)$activity->getId(),
			'ticketId' => $ticketId,
			'ticketCreateUnavailable' => $ticketUnavailable,
			'ticketCustomerLinkPending' => $ticketCustomerLinkPending,
			'tcCustomerId' => $tcCustomerId,
			'duplicate' => false,
		];
	}

	/**
	 * Email-in-default-workspace resolution (lead-hook pattern): existing
	 * person → their non-archived company; otherwise create company+person.
	 */
	private function resolveCompany(string $email, string $companyNameIn, string $contactName, int $workspaceId): Company
	{
		if ($workspaceId > 0) {
			foreach ($this->personMapper->findByEmail($email, $workspaceId) as $person) {
				try {
					$candidate = $this->companyService->get((int)$person->getCompanyId());
				} catch (\Throwable) {
					continue;
				}
				if (!$candidate->isArchived()) {
					return $candidate;
				}
			}
		}

		$name = $companyNameIn !== '' ? $companyNameIn : ($contactName !== '' ? $contactName : $email);
		$create = [
			'name' => $name,
			'slug' => $this->slugService->suggestUnique($name),
			'status' => 'lead',
		];
		if ($workspaceId > 0) {
			$create['workspaceId'] = $workspaceId;
		}
		$company = $this->companyService->create($create, self::ACTOR);
		$this->personService->create((int)$company->getId(), [
			'name' => $contactName !== '' ? $contactName : $name,
			'email' => $email,
			'isPrimary' => true,
		], self::ACTOR);

		return $company;
	}

	private function findDuplicateActivity(int $companyId, string $requestId, \DateTimeInterface $now): ?Activity
	{
		$marker = 'supportRequestId:' . $requestId;
		$windowStart = (clone $now)->modify('-' . self::DEDUPE_WINDOW_HOURS . ' hours');
		try {
			$rows = $this->activityMapper->search([
				'companyId' => $companyId,
				'createdBy' => self::ACTOR,
			], 50);
		} catch (\Throwable $e) {
			$this->logger?->warning('Support intake dedupe search failed: ' . get_class($e));
			return null;
		}
		foreach ($rows as $row) {
			$createdAt = $row->getCreatedAt();
			if ($createdAt !== null && $createdAt < $windowStart) {
				continue;
			}
			if (str_contains((string)($row->getDetails() ?? ''), $marker)) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * @param list<string> $apps
	 * @return array{0:int|null, 1:bool} [ticketId, unavailable]
	 */
	protected function createTicketIfAvailable(
		Company $company,
		string $contactName,
		string $email,
		string $problem,
		array $apps,
		string $requestId,
		\DateTimeInterface $now,
	): array {
		$actorUid = $this->settings->supportTicketActor();
		if ($actorUid === '') {
			return [null, true, false, null];
		}
		$facade = $this->resolveTicketFacade();
		if ($facade === null) {
			return [null, true, false, null];
		}

		$headline = mb_substr(str_replace(["\r", "\n"], ' ', $problem), 0, 80);
		$requestClass = SiblingFacadeContracts::TICKET_CHECK_TICKET_REQUEST;
		$request = $requestClass::fromArray([
			'actorUid' => $actorUid,
			'displayName' => (string)$company->getName(),
			'crmCompanyId' => (int)$company->getId(),
			'crmCompanySlug' => (string)$company->getSlug(),
			'title' => 'Website support: ' . $headline,
			'description' => $problem,
			'email' => $email,
			'existingTcCustomerId' => $company->getTcCustomerId() !== null && (int)$company->getTcCustomerId() > 0
				? (int)$company->getTcCustomerId()
				: null,
			'sourceRef' => 'website-support' . ($requestId !== '' ? ':' . $requestId : ''),
			'idempotencyKey' => $requestId !== '' ? $requestId : null,
		]);

		try {
			$result = $facade->createTicket($request);
		} catch (\Throwable $e) {
			$this->logger?->error('Support ticket create threw: ' . get_class($e));
			return [null, true, false, null];
		}
		if (!$result->ok) {
			$this->logger?->warning('Support ticket create refused', ['code' => (string)($result->code ?? '')]);
			return [null, true, false, null];
		}

		$ticketId = (int)($result->data['ticketId'] ?? 0);
		$tcCustomerId = (int)($result->data['tcCustomerId'] ?? 0);
		$retry = false;
		if ($tcCustomerId > 0 && (int)($company->getTcCustomerId() ?? 0) !== $tcCustomerId) {
			try {
				$this->companyService->update((int)$company->getId(), [
					'tcCustomerId' => $tcCustomerId,
				], $actorUid, $company->getUpdatedAt());
				$persisted = $this->companyService->get((int)$company->getId());
				if ((int)($persisted->getTcCustomerId() ?? 0) !== $tcCustomerId) {
					throw new \RuntimeException('TicketCheck customer link was not durable on reread');
				}
			} catch (\Throwable $e) {
				// Do not pretend the write happened: the durable intake activity,
				// timeline event, and API result carry this pending-link state.
				$retry = true;
				$this->logger?->warning('Support ticket customer link persist failed: ' . get_class($e));
			}
		}

		return [
			$ticketId > 0 ? $ticketId : null,
			$ticketId <= 0,
			$retry,
			$tcCustomerId > 0 ? $tcCustomerId : null,
		];
	}

	/** Feature-detect the TC write facade v2 (class + version + method). */
	protected function resolveTicketFacade(): ?object
	{
		$class = SiblingFacadeContracts::TICKET_CHECK_WRITE_FACADE;
		if (!class_exists($class)
			|| !class_exists(SiblingFacadeContracts::TICKET_CHECK_TICKET_REQUEST)
			|| !defined($class . '::FACADE_VERSION')
			|| (int)constant($class . '::FACADE_VERSION') < SiblingFacadeContracts::TICKET_CHECK_TICKET_MIN_VERSION
			|| !method_exists($class, 'createTicket')) {
			return null;
		}
		try {
			$facade = \OC::$server->get($class);
		} catch (\Throwable $e) {
			$this->logger?->warning('Support ticket facade resolve failed: ' . get_class($e));
			return null;
		}
		return is_object($facade) ? $facade : null;
	}
}
