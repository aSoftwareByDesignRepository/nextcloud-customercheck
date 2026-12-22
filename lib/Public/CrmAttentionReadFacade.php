<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Public;

use OCA\CustomerCheck\Service\AccessControlService;
use OCA\CustomerCheck\Service\IntakeDeadletterService;
use Psr\Log\LoggerInterface;

/**
 * Suite conveyor — `check.attention` read facade for CustomerCheck itself
 * (I-07). The hub aggregates siblings via FacadeProbeService; this facade
 * exposes CUC's own attention items — currently the website intake-spool
 * deadletter summary (counts only, posted through the deadletter hook).
 *
 * Read-only, actor-scoped: only actors who can administer the app see
 * operational intake failures. Every internal failure degrades to "item
 * omitted" — attention must never break a host page.
 */
class CrmAttentionReadFacade
{
	public const FACADE_VERSION = 1;
	public const APP_ID = 'customercheck';

	public function __construct(
		private readonly AccessControlService $accessControl,
		private readonly IntakeDeadletterService $deadletters,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @return list<array{kind:string,count:int,labelKey:string,severity:string,deepLink:string,viewCount:int}>
	 */
	public function itemsForActor(string $actorUid): array
	{
		if ($actorUid === '') {
			return [];
		}
		try {
			if (!$this->accessControl->canManageAppConfiguration($actorUid)) {
				return [];
			}
			$state = $this->deadletters->state();
		} catch (\Throwable $e) {
			$this->logger->warning('check.attention: CUC counter failed', ['exception' => $e]);
			return [];
		}
		$count = is_array($state) ? (int)($state['count'] ?? 0) : 0;
		if ($count <= 0) {
			return [];
		}
		return [[
			'kind' => 'intake_deadletter',
			'count' => $count,
			'labelKey' => 'attention.intake_deadletter',
			'severity' => 'warning',
			'deepLink' => 'customercheck.page.appSettings',
			// Reserved for NH-01 (view-only badge); v1 is act-only.
			'viewCount' => 0,
		]];
	}
}
