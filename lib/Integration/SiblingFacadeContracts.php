<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Integration;

/**
 * Versioned sibling facade contracts — PSD §5.2.
 *
 * CRM never writes into sibling apps. Runtime probing lives in
 * {@see \OCA\CustomerCheck\Service\FacadeProbeService}; these constants are the
 * single source of truth for required facade versions.
 */
final class SiblingFacadeContracts
{
	public const SBD_LICENSE_OPS_APP = 'sbdlicenseops';
	public const SBD_LICENSE_OPS_FACADE = 'OCA\\SbdLicenseOps\\Facade\\SalesLogReadFacade';
	public const SBD_LICENSE_OPS_MIN_VERSION = 1;

	public const INVOICE_CHECK_APP = 'invoicecheck';
	public const INVOICE_CHECK_FACADE = 'OCA\\InvoiceCheck\\Facade\\CrmInvoiceReadFacade';
	public const INVOICE_CHECK_MIN_VERSION = 1;

	public const PROJECT_CHECK_APP = 'projectcheck';
	public const PROJECT_CHECK_FACADE = 'OCA\\ProjectCheck\\Facade\\CrmCustomerReadFacade';
	public const PROJECT_CHECK_MIN_VERSION = 1;

	/** TicketCheck PHP namespace is Ticketcheck (lowercase c). */
	public const TICKET_CHECK_APP = 'ticketcheck';
	public const TICKET_CHECK_FACADE = 'OCA\\Ticketcheck\\Facade\\CrmHelpdeskReadFacade';
	public const TICKET_CHECK_MIN_VERSION = 1;

	/** Write facades (CHECK-SUITE F4/F5) — consumers tolerate class absence. */
	public const PROJECT_CHECK_WRITE_FACADE = 'OCA\\ProjectCheck\\Public\\CrmCustomerWriteFacade';
	public const PROJECT_CHECK_WRITE_REQUEST = 'OCA\\ProjectCheck\\Public\\CrmCustomerWriteRequest';
	public const PROJECT_CHECK_WRITE_MIN_VERSION = 1;

	public const TICKET_CHECK_WRITE_FACADE = 'OCA\\Ticketcheck\\Public\\CrmHelpdeskWriteFacade';
	public const TICKET_CHECK_WRITE_REQUEST = 'OCA\\Ticketcheck\\Public\\CrmHelpdeskWriteRequest';
	public const TICKET_CHECK_WRITE_MIN_VERSION = 1;
	/** SU-FM-03: ticket-create request DTO (facade v2). */
	public const TICKET_CHECK_TICKET_REQUEST = 'OCA\\Ticketcheck\\Public\\CrmHelpdeskTicketCreateRequest';
	public const TICKET_CHECK_TICKET_MIN_VERSION = 2;

	/** MaintenanceCheck soft-link identity facade (W3). */
	public const MAINTENANCE_CHECK_APP = 'maintenancecheck';
	public const MAINTENANCE_CHECK_IDENTITY_FACADE = 'OCA\\MaintenanceCheck\\Public\\CrmFieldCustomerFacade';
	public const MAINTENANCE_CHECK_IDENTITY_MIN_VERSION = 1;

	/** ExpenseCheck per-customer claim counts (FC-EXP-CUC, suite F-cat). */
	public const EXPENSE_CHECK_APP = 'expensecheck';
	public const EXPENSE_CHECK_FACADE = 'OCA\\ExpenseCheck\\Public\\ExpCustomerClaimsReadFacade';
	public const EXPENSE_CHECK_MIN_VERSION = 1;

	private function __construct()
	{
	}
}
