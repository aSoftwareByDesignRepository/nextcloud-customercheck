<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\L10n;

/**
 * Boundary-translated message msgids.
 *
 * These strings are thrown raw inside exceptions (or returned as API error
 * message fields) and are localized at the response boundary — the
 * data-driven IL10N::t($message) lookup in ApiControllerTrait::apiText(),
 * AppAccessMiddleware, and the mobile controllers. Because the lookup is
 * dynamic, the literals never appear inside a static call-site literal;
 * this declaration anchors them as live catalog entries for the l10n
 * coverage contract (same role as the shared-pack $i18nMsgids blocks).
 */
final class BoundaryMessages
{
	/** @var array<string, string> */
	private static array $i18nMsgids = [
			'Software by Design — open website in a new tab' => 'Software by Design — open website in a new tab',
			'Agent rate limit exceeded.' => 'Agent rate limit exceeded.',
			'Agent tokens cannot manage agent tokens.' => 'Agent tokens cannot manage agent tokens.',
			'App admin required to create agent tokens.' => 'App admin required to create agent tokens.',
			'App admin required.' => 'App admin required.',
			'At least one event is required.' => 'At least one event is required.',
			'At least one scope is required.' => 'At least one scope is required.',
			'Authentication required.' => 'Authentication required.',
			'Cannot rotate a revoked token.' => 'Cannot rotate a revoked token.',
			'Each event must be a string.' => 'Each event must be a string.',
			'Each scope must be a string.' => 'Each scope must be a string.',
			'Invalid agent token.' => 'Invalid agent token.',
			'Invalid scope.' => 'Invalid scope.',
			'Label must be 1–190 characters.' => 'Label must be 1–190 characters.',
			'Label must be a string.' => 'Label must be a string.',
			'No app access.' => 'No app access.',
			'No declared agent tool for this route.' => 'No declared agent tool for this route.',
			'Request body is not valid JSON.' => 'Request body is not valid JSON.',
			'Scope selection exceeds the storage limit.' => 'Scope selection exceeds the storage limit.',
			'Subscription is disabled or revoked.' => 'Subscription is disabled or revoked.',
			'This action requires confirm=true.' => 'This action requires confirm=true.',
			'This tool does not support dry_run.' => 'This tool does not support dry_run.',
			'Token limit reached — revoke an existing token first.' => 'Token limit reached — revoke an existing token first.',
			'Token not found.' => 'Token not found.',
			'Token owner has no app access.' => 'Token owner has no app access.',
			'Undeclared scope.' => 'Undeclared scope.',
			'Unknown event.' => 'Unknown event.',
			'Unknown scope preset.' => 'Unknown scope preset.',
			'Webhook not found.' => 'Webhook not found.',
			'Webhook subscription limit reached.' => 'Webhook subscription limit reached.',
			'clientRequestId and client_request_id must not carry different values.' => 'clientRequestId and client_request_id must not carry different values.',
			'events must be a list.' => 'events must be a list.',
			'scopes must be a list.' => 'scopes must be a list.',
			'url must be a string.' => 'url must be a string.',
			'This agent token has no active entitlement.' => 'This agent token has no active entitlement.',
			'Turning off access restriction requires an explicit confirmation checkbox.' => 'Turning off access restriction requires an explicit confirmation checkbox.',
			'Confirmation required' => 'Confirmation required',
			'App administrators must be a list of users.' => 'App administrators must be a list of users.',
			'Invalid list' => 'Invalid list',
			'One or more app administrators do not exist. Search the directory and pick again.' => 'One or more app administrators do not exist. Search the directory and pick again.',
			'Unknown user' => 'Unknown user',
			'One or more app administrators are disabled accounts.' => 'One or more app administrators are disabled accounts.',
			'Disabled user' => 'Disabled user',
			'You cannot remove your own app administrator access without assigning another administrator first.' => 'You cannot remove your own app administrator access without assigning another administrator first.',
			'Cannot remove yourself' => 'Cannot remove yourself',
			'You cannot resolve this conflict.' => 'You cannot resolve this conflict.',
			'Checklist not available' => 'Checklist not available',
			'Checklist item not found' => 'Checklist item not found',
			'CSRF or app password required' => 'CSRF or app password required',
			'Person not found.' => 'Person not found.',
			'Company moved. Files folder ACL was not changed — review sharing manually.' => 'Company moved. Files folder ACL was not changed — review sharing manually.',
			'Link mode requires an existing sibling customer id.' => 'Link mode requires an existing sibling customer id.',
			'Could not read the uploaded file.' => 'Could not read the uploaded file.',
			'Personal mailbox not found' => 'Personal mailbox not found',
			'App administrator access required.' => 'App administrator access required.',
			'Authentication required' => 'Authentication required',
			'Conflict' => 'Conflict',
	];

	/**
	 * @return array<string, string>
	 */
	public static function all(): array
	{
		return self::$i18nMsgids;
	}
}
