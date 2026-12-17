<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Service;

use OCA\CustomerCheck\Integration\SiblingFacadeContracts;
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Capability-gated sibling probes — PSD §5.3.
 * Never throws into a page render; degraded panels show availability notes.
 * Never reads sibling tables directly (§5.1) — facades only.
 */
class FacadeProbeService
{
	/** @var array<string, bool> */
	private array $warned = [];

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
		private readonly ?IURLGenerator $urlGenerator = null,
	) {
	}

	private function warnOnce(string $key, string $message, \Throwable $e): void
	{
		if (isset($this->warned[$key])) {
			return;
		}
		$this->warned[$key] = true;
		$this->logger->warning($message, ['exception' => $e]);
	}

	private function facadeUsable(string $class, int $minVersion): bool
	{
		if (!class_exists($class)) {
			return false;
		}
		$version = defined($class . '::FACADE_VERSION') ? (int)constant($class . '::FACADE_VERSION') : 0;
		return $version >= $minVersion;
	}

	/**
	 * @return array{available: bool, usable: bool, reason: ?string}
	 */
	private function probeApp(string $appId, string $facadeClass, int $minVersion): array
	{
		// FM-03-AC3 fault injection (2026-12-11): a throwing app-manager
		// probe must degrade to unavailable, never escape the matrix.
		try {
			$enabled = $this->appManager->isEnabledForUser($appId);
		} catch (\Throwable $e) {
			$this->warnOnce('probe_' . $appId, 'CustomerCheck sibling probe failed for ' . $appId, $e);
			return ['available' => false, 'usable' => false, 'reason' => 'probe_failed'];
		}
		if (!$enabled) {
			return ['available' => false, 'usable' => false, 'reason' => 'disabled'];
		}
		if (!class_exists($facadeClass)) {
			return ['available' => true, 'usable' => false, 'reason' => 'facade_missing'];
		}
		if (!$this->facadeUsable($facadeClass, $minVersion)) {
			return ['available' => true, 'usable' => false, 'reason' => 'too_old'];
		}
		return ['available' => true, 'usable' => true, 'reason' => null];
	}

	public function sbdlicenseopsAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::SBD_LICENSE_OPS_APP,
			SiblingFacadeContracts::SBD_LICENSE_OPS_FACADE,
			SiblingFacadeContracts::SBD_LICENSE_OPS_MIN_VERSION,
		)['usable'];
	}

	public function invoicecheckAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::INVOICE_CHECK_APP,
			SiblingFacadeContracts::INVOICE_CHECK_FACADE,
			SiblingFacadeContracts::INVOICE_CHECK_MIN_VERSION,
		)['usable'];
	}

	/**
	 * SU-FM-05: Check if InvoiceCheck v4 cash aggregates are available.
	 * Requires FACADE_VERSION ≥ 4 and summarizePaidByPeriod method.
	 */
	public function invoicecheckCashV4(?string $facadeClass = null): bool
	{
		$class = $facadeClass ?? SiblingFacadeContracts::INVOICE_CHECK_FACADE;
		if (!class_exists($class)) {
			return false;
		}
		if (!defined($class . '::FACADE_VERSION') || (int)constant($class . '::FACADE_VERSION') < 4) {
			return false;
		}
		return method_exists($class, 'summarizePaidByPeriod') && method_exists($class, 'summarizeOverdueAging');
	}

	public function projectcheckAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::PROJECT_CHECK_APP,
			SiblingFacadeContracts::PROJECT_CHECK_FACADE,
			SiblingFacadeContracts::PROJECT_CHECK_MIN_VERSION,
		)['usable'];
	}

	public function ticketcheckAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::TICKET_CHECK_APP,
			SiblingFacadeContracts::TICKET_CHECK_FACADE,
			SiblingFacadeContracts::TICKET_CHECK_MIN_VERSION,
		)['usable'];
	}

	public function projectcheckWriteAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::PROJECT_CHECK_APP,
			SiblingFacadeContracts::PROJECT_CHECK_WRITE_FACADE,
			SiblingFacadeContracts::PROJECT_CHECK_WRITE_MIN_VERSION,
		)['usable'];
	}

	public function ticketcheckWriteAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::TICKET_CHECK_APP,
			SiblingFacadeContracts::TICKET_CHECK_WRITE_FACADE,
			SiblingFacadeContracts::TICKET_CHECK_WRITE_MIN_VERSION,
		)['usable'];
	}

	public function mailAvailable(): bool
	{
		try {
			return $this->appManager->isEnabledForUser('mail');
		} catch (\Throwable $e) {
			$this->warnOnce('probe_mail', 'CustomerCheck mail probe failed', $e);
			return false;
		}
	}

	/**
	 * Truth table for Settings / 360 panels (§5.3).
	 * Boolean keys stay for template BC; `*_detail` carries reason codes.
	 *
	 * @return array<string, bool|array{available:bool,usable:bool,reason:?string}>
	 */
	public function capabilityMatrix(): array
	{
		$sbd = $this->probeApp(
			SiblingFacadeContracts::SBD_LICENSE_OPS_APP,
			SiblingFacadeContracts::SBD_LICENSE_OPS_FACADE,
			SiblingFacadeContracts::SBD_LICENSE_OPS_MIN_VERSION,
		);
		$inv = $this->probeApp(
			SiblingFacadeContracts::INVOICE_CHECK_APP,
			SiblingFacadeContracts::INVOICE_CHECK_FACADE,
			SiblingFacadeContracts::INVOICE_CHECK_MIN_VERSION,
		);
		$pc = $this->probeApp(
			SiblingFacadeContracts::PROJECT_CHECK_APP,
			SiblingFacadeContracts::PROJECT_CHECK_FACADE,
			SiblingFacadeContracts::PROJECT_CHECK_MIN_VERSION,
		);
		$tc = $this->probeApp(
			SiblingFacadeContracts::TICKET_CHECK_APP,
			SiblingFacadeContracts::TICKET_CHECK_FACADE,
			SiblingFacadeContracts::TICKET_CHECK_MIN_VERSION,
		);
		$pcWrite = $this->probeApp(
			SiblingFacadeContracts::PROJECT_CHECK_APP,
			SiblingFacadeContracts::PROJECT_CHECK_WRITE_FACADE,
			SiblingFacadeContracts::PROJECT_CHECK_WRITE_MIN_VERSION,
		);
		$tcWrite = $this->probeApp(
			SiblingFacadeContracts::TICKET_CHECK_APP,
			SiblingFacadeContracts::TICKET_CHECK_WRITE_FACADE,
			SiblingFacadeContracts::TICKET_CHECK_WRITE_MIN_VERSION,
		);
		$mailOn = $this->mailAvailable();
		$mn = $this->probeApp(
			SiblingFacadeContracts::MAINTENANCE_CHECK_APP,
			SiblingFacadeContracts::MAINTENANCE_CHECK_IDENTITY_FACADE,
			SiblingFacadeContracts::MAINTENANCE_CHECK_IDENTITY_MIN_VERSION,
		);
		$exp = $this->probeApp(
			SiblingFacadeContracts::EXPENSE_CHECK_APP,
			SiblingFacadeContracts::EXPENSE_CHECK_FACADE,
			SiblingFacadeContracts::EXPENSE_CHECK_MIN_VERSION,
		);

		return [
			'sbdlicenseops' => $sbd['usable'],
			'invoicecheck' => $inv['usable'],
			'projectcheck' => $pc['usable'],
			'ticketcheck' => $tc['usable'],
			'projectcheckWrite' => $pcWrite['usable'],
			'ticketcheckWrite' => $tcWrite['usable'],
			'maintenancecheck' => $mn['usable'],
			'expensecheck' => $exp['usable'],
			'mail' => $mailOn,
			'sbdlicenseops_detail' => $sbd,
			'invoicecheck_detail' => $inv,
			'projectcheck_detail' => $pc,
			'ticketcheck_detail' => $tc,
			'projectcheckWrite_detail' => $pcWrite,
			'ticketcheckWrite_detail' => $tcWrite,
			'maintenancecheck_detail' => $mn,
			'expensecheck_detail' => $exp,
			'mail_detail' => [
				'available' => $mailOn,
				'usable' => $mailOn,
				'reason' => $mailOn ? null : 'disabled',
			],
		];
	}

	/**
	 * @return list<array{id:int,subject:string,companyId:?int,customerId?:int,deepLink:?string}>
	 */
	public function listWaitingTickets(int $limit = 50): array
	{
		if (!$this->ticketcheckAvailable()) {
			return [];
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::TICKET_CHECK_FACADE);
			$result = $facade->listWaitingTickets($limit);
			return is_array($result) ? $result : [];
		} catch (\Throwable $e) {
			$this->warnOnce('ticket_waiting', 'CustomerCheck TicketCheck facade failed', $e);
			return [];
		}
	}

	/**
	 * Open / waiting tickets for one TicketCheck customer id (company 360 panel).
	 *
	 * @return list<array{id:int,subject:string,status?:string,deepLink:?string}>
	 */
	public function listOpenTicketsForCustomer(int $tcCustomerId, int $limit = 50): array
	{
		if ($tcCustomerId <= 0 || !$this->ticketcheckAvailable()) {
			return [];
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::TICKET_CHECK_FACADE);
			$result = $facade->listOpenTickets($tcCustomerId, $limit);
			return is_array($result) ? $result : [];
		} catch (\Throwable $e) {
			$this->warnOnce('ticket_open', 'CustomerCheck TicketCheck open-tickets facade failed', $e);
			return [];
		}
	}

	public function expensecheckAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::EXPENSE_CHECK_APP,
			SiblingFacadeContracts::EXPENSE_CHECK_FACADE,
			SiblingFacadeContracts::EXPENSE_CHECK_MIN_VERSION,
		)['usable'];
	}

	/**
	 * Per-customer claim counts for the 360 panel (FC-EXP-CUC).
	 * Counts only — the facade never exposes claim contents.
	 *
	 * @return array{claims:int,open:int,approved_or_settled:int}
	 */
	public function expenseClaimCountsFor(int $pcCustomerId): array
	{
		$empty = ['claims' => 0, 'open' => 0, 'approved_or_settled' => 0];
		if ($pcCustomerId <= 0 || !$this->expensecheckAvailable()) {
			return $empty;
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::EXPENSE_CHECK_FACADE);
			$result = $facade->countsFor($pcCustomerId);
			return is_array($result) ? $result + $empty : $empty;
		} catch (\Throwable $e) {
			$this->warnOnce('expense_claims', 'CustomerCheck ExpenseCheck claims facade failed', $e);
			return $empty;
		}
	}

	/** @return list<array<string,mixed>> */
	public function listSalesLogRows(int $limit = 500): array
	{
		if (!$this->sbdlicenseopsAvailable()) {
			return [];
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::SBD_LICENSE_OPS_FACADE);
			$result = $facade->listRecent($limit);
			return is_array($result) ? $result : [];
		} catch (\Throwable $e) {
			$this->warnOnce('sales_log', 'CustomerCheck sales-log facade failed', $e);
			return [];
		}
	}

	/** @return list<array<string,mixed>> */
	public function listProjectCheckCustomers(int $limit = 500): array
	{
		if (!$this->projectcheckAvailable()) {
			return [];
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::PROJECT_CHECK_FACADE);
			$result = $facade->listCustomers($limit);
			return is_array($result) ? $result : [];
		} catch (\Throwable $e) {
			$this->warnOnce('project_customers', 'CustomerCheck ProjectCheck facade failed', $e);
			return [];
		}
	}

	/**
	 * @return list<array{id:int,name:string,status:string,openHours:float}>
	 */
	public function listProjectsForCustomer(int $pcCustomerId, int $limit = 200): array
	{
		if ($pcCustomerId <= 0 || !$this->projectcheckAvailable()) {
			return [];
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::PROJECT_CHECK_FACADE);
			$result = $facade->listProjects($pcCustomerId, $limit);
			return is_array($result) ? $result : [];
		} catch (\Throwable $e) {
			$this->warnOnce('project_list', 'CustomerCheck ProjectCheck projects facade failed', $e);
			return [];
		}
	}

	/** @return list<array<string,mixed>> */
	public function listTicketCheckCustomers(int $limit = 500): array
	{
		if (!$this->ticketcheckAvailable()) {
			return [];
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::TICKET_CHECK_FACADE);
			$result = method_exists($facade, 'listCustomers') ? $facade->listCustomers($limit) : [];
			return is_array($result) ? $result : [];
		} catch (\Throwable $e) {
			$this->warnOnce('ticket_customers', 'CustomerCheck TicketCheck customer facade failed', $e);
			return [];
		}
	}

	/**
	 * @return list<array{icInvoiceId:?int,invoiceRef:?string,paidTotalCents:int,status:string,pcCustomerId?:int|null}>
	 */
	public function listPaidInvoiceSignals(int $limit = 500): array
	{
		if (!$this->invoicecheckAvailable()) {
			return [];
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::INVOICE_CHECK_FACADE);
			$result = $facade->listRecentlyPaid($limit);
			return is_array($result) ? $result : [];
		} catch (\Throwable $e) {
			$this->warnOnce('invoice_paid', 'CustomerCheck invoice facade failed', $e);
			return [];
		}
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function listInvoicesForPcCustomer(int $pcCustomerId, int $limit = 200): array
	{
		if ($pcCustomerId <= 0 || !$this->invoicecheckAvailable()) {
			return [];
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::INVOICE_CHECK_FACADE);
			$result = $facade->listByPcCustomer($pcCustomerId, $limit);
			return is_array($result) ? $result : [];
		} catch (\Throwable $e) {
			$this->warnOnce('invoice_list', 'CustomerCheck invoice list facade failed', $e);
			return [];
		}
	}

	/**
	 * Overdue receivables from the invoicing app (Money overdue bucket).
	 *
	 * @return list<array<string,mixed>>
	 */
	public function listOverdueInvoices(int $limit = 200): array
	{
		if (!$this->invoicecheckAvailable()) {
			return [];
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::INVOICE_CHECK_FACADE);
			if (!method_exists($facade, 'listOverdue')) {
				return [];
			}
			$result = $facade->listOverdue($limit);
			return is_array($result) ? $result : [];
		} catch (\Throwable $e) {
			$this->warnOnce('invoice_overdue', 'CustomerCheck invoice overdue facade failed', $e);
			return [];
		}
	}

	/**
	 * Preferred: probe Mail searchable API. Fallback returns [] so callers
	 * show deep-link buttons (§14.8). Never stores message bodies.
	 *
	 * @param list<string> $emails
	 * @return list<array{direction:string,fromAddr:string,toAddr:string,subject:string,occurredAt:?string,deepLink:?string}>
	 */
	public function searchMailMessages(array $emails, int $limit = 50): array
	{
		if ($emails === [] || !$this->mailAvailable()) {
			return [];
		}
		try {
			// Nextcloud Mail does not expose a stable cross-version search API for
			// arbitrary from:/to: filters. Return empty so MailRelatedService
			// degrades to deep-link buttons (still PSD-compliant §14.8 Fallback).
			if (interface_exists('OCA\\Mail\\Contracts\\IMailManager')
				|| class_exists('OCA\\Mail\\Service\\Search\\MailSearch')
			) {
				// Keep hook point for future Mail API; do not invent private calls.
				return [];
			}
			return [];
		} catch (\Throwable $e) {
			$this->warnOnce('mail_related', 'CustomerCheck Mail related search failed', $e);
			return [];
		}
	}

	/**
	 * Honest open billable minutes across linked PC customers.
	 *
	 * Requires CrmCustomerReadFacade FACADE_VERSION ≥ 2 (settlement openHours).
	 * Older stub facades (hardcoded openHours=0.0) → known=false / honesty_blocked.
	 *
	 * @param list<int> $pcCustomerIds Linked ProjectCheck customer ids for this workspace
	 * @return array{known: bool, minutes: int}|null null when ProjectCheck is not available
	 */
	public function honestOpenBillableMinutes(array $pcCustomerIds = []): ?array
	{
		if (!$this->projectcheckAvailable()) {
			return null;
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::PROJECT_CHECK_FACADE);
			if (!is_object($facade) || !method_exists($facade, 'sumOpenBillableMinutes')) {
				return ['known' => false, 'minutes' => 0];
			}

			$version = 1;
			$ref = new \ReflectionClass($facade);
			if ($ref->hasConstant('FACADE_VERSION')) {
				$version = (int)$ref->getConstant('FACADE_VERSION');
			}
			// v1 hardcoded openHours=0.0 — never treat as truth.
			if ($version < 2) {
				return ['known' => false, 'minutes' => 0];
			}

			$ids = [];
			foreach ($pcCustomerIds as $rawId) {
				$id = (int)$rawId;
				if ($id > 0) {
					$ids[$id] = $id;
				}
			}
			$ids = array_values($ids);

			// No linked PC customers → zero open billable is an honest empty book.
			if ($ids === []) {
				return ['known' => true, 'minutes' => 0];
			}

			$minutes = 0;
			foreach ($ids as $id) {
				$minutes += max(0, (int)$facade->sumOpenBillableMinutes($id));
			}
			return ['known' => true, 'minutes' => max(0, $minutes)];
		} catch (\Throwable $e) {
			$this->warnOnce('pc_billable', 'CustomerCheck ProjectCheck billable probe failed', $e);
			return ['known' => false, 'minutes' => 0];
		}
	}

	/**
	 * Compose URL for Mail app when available; otherwise null (caller uses mailto).
	 */
	public function mailComposeUrl(string $to, string $subject, string $body): ?string
	{
		if (!$this->mailAvailable() || $this->urlGenerator === null) {
			return null;
		}
		try {
			$base = $this->urlGenerator->linkToRouteAbsolute('mail.page.index');
			$query = http_build_query([
				'to' => $to,
				'subject' => $subject,
				'body' => $body,
			], '', '&', PHP_QUERY_RFC3986);
			return $base . '#compose?' . $query;
		} catch (\Throwable $e) {
			$this->warnOnce('mail_compose', 'CustomerCheck Mail compose URL failed', $e);
			return null;
		}
	}

	/** @return array<string, mixed>|null */
	public function getProjectCheckCustomer(int $pcCustomerId): ?array
	{
		if ($pcCustomerId <= 0 || !$this->projectcheckAvailable()) {
			return null;
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::PROJECT_CHECK_FACADE);
			if (!method_exists($facade, 'getCustomer')) {
				return null;
			}
			$result = $facade->getCustomer($pcCustomerId);

			return is_array($result) ? $result : null;
		} catch (\Throwable $e) {
			$this->warnOnce('pc_get', 'CustomerCheck ProjectCheck getCustomer failed', $e);

			return null;
		}
	}

	/** @return array<string, mixed>|null */
	public function getTicketCheckCustomer(int $tcCustomerId): ?array
	{
		if ($tcCustomerId <= 0 || !$this->ticketcheckAvailable()) {
			return null;
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::TICKET_CHECK_FACADE);
			if (!method_exists($facade, 'getCustomer')) {
				return null;
			}
			$result = $facade->getCustomer($tcCustomerId);

			return is_array($result) ? $result : null;
		} catch (\Throwable $e) {
			$this->warnOnce('tc_get', 'CustomerCheck TicketCheck getCustomer failed', $e);

			return null;
		}
	}

	/**
	 * @return array<int, true>
	 */
	public function projectCheckCustomerIdSet(int $limit = 5000): array
	{
		$set = [];
		foreach ($this->listProjectCheckCustomers($limit) as $row) {
			$id = (int)($row['id'] ?? $row['pcCustomerId'] ?? 0);
			if ($id > 0) {
				$set[$id] = true;
			}
		}

		return $set;
	}

	/**
	 * @return array<int, true>
	 */
	public function ticketCheckCustomerIdSet(int $limit = 5000): array
	{
		$set = [];
		foreach ($this->listTicketCheckCustomers($limit) as $row) {
			$id = (int)($row['id'] ?? $row['tcCustomerId'] ?? 0);
			if ($id > 0) {
				$set[$id] = true;
			}
		}

		return $set;
	}

	public function projectCheckCustomerDeepLink(int $pcCustomerId): ?string
	{
		if ($pcCustomerId <= 0 || $this->urlGenerator === null || !$this->projectcheckAvailable()) {
			return null;
		}
		try {
			return $this->urlGenerator->linkToRoute('projectcheck.customer.show', ['id' => $pcCustomerId]);
		} catch (\Throwable) {
			return null;
		}
	}

	public function ticketCheckCustomerDeepLink(int $tcCustomerId): ?string
	{
		if ($tcCustomerId <= 0 || $this->urlGenerator === null || !$this->ticketcheckAvailable()) {
			return null;
		}
		try {
			return $this->urlGenerator->linkToRoute('ticketcheck.customer.show', ['id' => $tcCustomerId]);
		} catch (\Throwable) {
			return null;
		}
	}

	public function maintenancecheckIdentityAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::MAINTENANCE_CHECK_APP,
			SiblingFacadeContracts::MAINTENANCE_CHECK_IDENTITY_FACADE,
			SiblingFacadeContracts::MAINTENANCE_CHECK_IDENTITY_MIN_VERSION,
		)['usable'];
	}

	/**
	 * @return array{mnLinkedPc:int,mnLinkedCrm:int,mnUnlinked:int}
	 */
	public function maintenanceIdentityCounts(): array
	{
		$empty = ['mnLinkedPc' => 0, 'mnLinkedCrm' => 0, 'mnUnlinked' => 0];
		if (!$this->maintenancecheckIdentityAvailable()) {
			return $empty;
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::MAINTENANCE_CHECK_IDENTITY_FACADE);
			if (!method_exists($facade, 'identityHealthCounts')) {
				return $empty;
			}
			$result = $facade->identityHealthCounts();

			return is_array($result) ? array_merge($empty, $result) : $empty;
		} catch (\Throwable $e) {
			$this->warnOnce('mn_health', 'CustomerCheck MaintenanceCheck identity counts failed', $e);

			return $empty;
		}
	}

	/**
	 * Create MN field customer from hub (name + soft links). Never inserts into mn_* from CRM SQL.
	 *
	 * @param array{actorUid:string,displayName:string,crmCompanyId:int,pcCustomerId:?int,street?:?string,postalCode?:?string,city?:?string,country?:?string,email?:?string,phone?:?string} $payload
	 * @return array{mnCustomerId:int,created:bool}|null
	 */
	public function createMaintenanceFieldCustomer(array $payload): ?array
	{
		if (!$this->maintenancecheckIdentityAvailable()) {
			return null;
		}
		try {
			$facade = \OC::$server->get(SiblingFacadeContracts::MAINTENANCE_CHECK_IDENTITY_FACADE);
			if (!method_exists($facade, 'createFromHub')) {
				return null;
			}
			$result = $facade->createFromHub($payload);

			return is_array($result) ? $result : null;
		} catch (\Throwable $e) {
			$this->warnOnce('mn_create', 'CustomerCheck MaintenanceCheck createFromHub failed', $e);
			throw $e;
		}
	}

	/**
	 * SU-FM-06 rule labels (AC-6.3), pure so the panel and tests share one
	 * definition. Seat-limit wins over unused-before-renewal.
	 *
	 * @return 'seat_limit'|'unused_before_renewal'|null
	 */
	public static function usageFlag(?int $seatsAssigned, ?int $seatsLicensed, int $activeActors30d, ?\DateTimeInterface $validUntil, \DateTimeInterface $today): ?string
	{
		if ($seatsAssigned !== null && $seatsLicensed !== null && $seatsLicensed > 0 && $seatsAssigned >= $seatsLicensed) {
			return 'seat_limit';
		}
		if ($activeActors30d === 0 && $validUntil !== null) {
			$due = \DateTimeImmutable::createFromInterface($today)->setTime(0, 0, 0)->modify('+60 days');
			if (\DateTimeImmutable::createFromInterface($validUntil) <= $due) {
				return 'unused_before_renewal';
			}
		}
		return null;
	}

	/**
	 * Suite FM-06 `check.usage` consumption (AI Revenue Operator FM-07):
	 * counts-only usage summary for one product code, or null when the
	 * sibling cannot answer (app disabled, facade absent/too old, throws,
	 * or shape mismatch). Never throws into the caller — the chase queue
	 * must survive a broken sibling probe (warnOnce pattern).
	 *
	 * Pilot products are AZC + DeskCheck (suite Q4, decided once). The
	 * per-app facade name follows the suite contract
	 * (`UsageSummaryReadFacade::summary(scopeRef, now)`); scopeRef is
	 * passed empty (instance-wide) until the SU lane confirms semantics
	 * (BQ-OP-3) — a null return there simply reads as "unknown" here.
	 *
	 * @return array{activeActors30d:int,entitiesCreated30d:int,seatsLicensed:?int,seatsAssigned:?int}|null
	 */
	public function usageSummaryFor(string $productCode): ?array
	{
		$map = [
			'azc' => ['arbeitszeitcheck', 'OCA\\ArbeitszeitCheck\\Public\\UsageSummaryReadFacade'],
			'deskcheck' => ['deskcheck', 'OCA\\DeskCheck\\Public\\UsageSummaryReadFacade'],
		];
		$productCode = mb_strtolower(trim($productCode));
		if (!isset($map[$productCode])) {
			return null;
		}
		[$appId, $facadeClass] = $map[$productCode];
		if (!$this->appManager->isEnabledForUser($appId) || !class_exists($facadeClass)) {
			return null;
		}
		try {
			if (defined($facadeClass . '::FACADE_VERSION') && (int)constant($facadeClass . '::FACADE_VERSION') < 1) {
				return null;
			}
			$facade = \OC::$server->get($facadeClass);
			if (!is_object($facade) || !method_exists($facade, 'summary')) {
				return null;
			}
			$result = $facade->summary('', new \DateTimeImmutable());
			if (!is_array($result)
				|| !isset($result['activeActors30d'], $result['entitiesCreated30d'])
				|| !is_numeric($result['activeActors30d'])
				|| !is_numeric($result['entitiesCreated30d'])
			) {
				return null;
			}
			$seat = static fn (mixed $v): ?int => is_numeric($v) ? max(0, (int)$v) : null;
			return [
				'activeActors30d' => max(0, (int)$result['activeActors30d']),
				'entitiesCreated30d' => max(0, (int)$result['entitiesCreated30d']),
				'seatsLicensed' => $seat($result['seatsLicensed'] ?? null),
				'seatsAssigned' => $seat($result['seatsAssigned'] ?? null),
			];
		} catch (\Throwable $e) {
			$this->warnOnce('usage_summary_' . $productCode, 'CustomerCheck usage summary probe failed for ' . $productCode, $e);
			return null;
		}
	}

	/**
	 * Suite conveyor FM-03: aggregate check.attention items from known siblings.
	 * Probe-driven, class-guarded, sequential; each sibling has a 150ms soft
	 * budget measured post-return. Failures/missing facades never break the page.
	 *
	 * @return array{chips:list<array{appId:string,label:string,total:int,items:list<array{kind:string,count:int,labelKey:string,severity:string,url:string}>}>,offline:list<string>,unavailable:list<string>}
	 */
	public function attentionFromSiblings(string $actorUid): array
	{
		$actorUid = trim($actorUid);
		if ($actorUid === '') {
			return ['chips' => [], 'offline' => [], 'unavailable' => []];
		}
		$probes = $this->attentionProbeMap();
		$chips = [];
		$offline = [];
		$unavailable = [];
		foreach ($probes as $appId => $meta) {
			$facadeClass = (string)$meta['facade'];
			$label = (string)$meta['label'];
			// FM-03-AC3: per-sibling try/catch covers the probe itself —
			// a throwing app-manager query lands the sibling on the
			// unavailable list instead of escaping the whole fan-out.
			try {
				$enabled = $this->appManager->isEnabledForUser($appId);
			} catch (\Throwable $e) {
				$this->warnOnce('attention_' . $appId, 'CustomerCheck attention probe failed for ' . $appId, $e);
				$unavailable[] = $label;
				continue;
			}
			$exists = class_exists($facadeClass);
			$version = $exists && defined($facadeClass . '::FACADE_VERSION') ? (int)constant($facadeClass . '::FACADE_VERSION') : 0;
			if (!$enabled || !$exists || $version < 1) {
				// FM-03: absent/missing/outdated => chip omitted; footer may name offline/unavailable.
				if ($enabled && (!$exists || $version < 1)) {
					$unavailable[] = $label;
				}
				continue;
			}
			$started = microtime(true);
			try {
				$facade = \OC::$server->get($facadeClass);
				$items = method_exists($facade, 'itemsForActor') ? $facade->itemsForActor($actorUid) : [];
			} catch (\Throwable $e) {
				$this->warnOnce('attention_' . $appId, 'CustomerCheck attention probe failed for ' . $appId, $e);
				$unavailable[] = $label;
				continue;
			}
			$elapsedMs = (microtime(true) - $started) * 1000;
			if ($elapsedMs > 150) {
				$this->logger->warning('CustomerCheck attention probe exceeded soft budget', ['app' => $appId, 'elapsedMs' => (int)$elapsedMs]);
				$unavailable[] = $label;
				continue;
			}
			if (!is_array($items) || $items === []) {
				continue;
			}
			$normalized = [];
			$total = 0;
			foreach ($items as $item) {
				if (!is_array($item)) {
					continue;
				}
				$count = max(0, (int)($item['count'] ?? 0));
				if ($count <= 0) {
					continue;
				}
				$url = $this->resolveAttentionDeepLink((string)($item['deepLink'] ?? ''));
				if ($url === null) {
					continue;
				}
				$normalized[] = [
					'kind' => (string)($item['kind'] ?? ''),
					'count' => $count,
					'labelKey' => (string)($item['labelKey'] ?? ''),
					'severity' => (string)($item['severity'] ?? 'info'),
					'url' => $url,
				];
				$total += $count;
			}
			if ($total > 0) {
				$chips[] = [
					'appId' => $appId,
					'label' => $label,
					'total' => $total,
					'items' => $normalized,
				];
			}
		}
		return ['chips' => $chips, 'offline' => $offline, 'unavailable' => $unavailable];
	}

	/**
	 * Known check.attention facades (class-guarded). Adding a new app requires
	 * one entry here until a capability-driven discovery is added (FM-07 follow-up).
	 *
	 * @return array<string, array{facade:string,label:string}>
	 */
	private function attentionProbeMap(): array
	{
		return [
			'arbeitszeitcheck' => ['facade' => 'OCA\\ArbeitszeitCheck\\Public\\AzcAttentionReadFacade', 'label' => 'ArbeitszeitCheck'],
			'mobilitycheck' => ['facade' => 'OCA\\MobilityCheck\\Public\\McAttentionReadFacade', 'label' => 'MobilityCheck'],
			'maintenancecheck' => ['facade' => 'OCA\\MaintenanceCheck\\Public\\MnAttentionReadFacade', 'label' => 'MaintenanceCheck'],
			'inventorycheck' => ['facade' => 'OCA\\InventoryCheck\\Public\\IvAttentionReadFacade', 'label' => 'InventoryCheck'],
			'expensecheck' => ['facade' => 'OCA\\ExpenseCheck\\Public\\ExpAttentionReadFacade', 'label' => 'ExpenseCheck'],
			'invoicecheck' => ['facade' => 'OCA\\InvoiceCheck\\Public\\IcAttentionReadFacade', 'label' => 'InvoiceCheck'],
			'tourcheck' => ['facade' => 'OCA\\TourCheck\\Public\\TcAttentionReadFacade', 'label' => 'TourCheck'],
			'privacycheck' => ['facade' => 'OCA\\PrivacyCheck\\Public\\PrcAttentionReadFacade', 'label' => 'PrivacyCheck'],
			'customercheck' => ['facade' => 'OCA\\CustomerCheck\\Public\\CrmAttentionReadFacade', 'label' => 'CustomerCheck'],
		];
	}

	/**
	 * Resolve logical deepLink (appid.routeName[#fragment]) to same-origin URL.
	 */
	private function resolveAttentionDeepLink(string $deepLink): ?string
	{
		if ($this->urlGenerator === null) {
			return null;
		}
		if (!preg_match('/^([a-z0-9_]+)\.([A-Za-z0-9_.-]+)(#[A-Za-z0-9_-]+)?$/', $deepLink, $m)) {
			return null;
		}
		try {
			return $this->urlGenerator->linkToRoute($m[1] . '.' . $m[2]) . ($m[3] ?? '');
		} catch (\Throwable) {
			return null;
		}
	}
}
