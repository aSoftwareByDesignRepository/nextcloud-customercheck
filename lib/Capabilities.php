<?php

declare(strict_types=1);

namespace OCA\CustomerCheck;

use OCP\Capabilities\IPublicCapability;

/**
 * Suite conveyor FM-01: advertise `check.attention` (v1) so consumers can
 * capability-detect CustomerCheck's own attention facade (I-07 intake
 * deadletter summary). Versioned so the contract can evolve without silent
 * consumer breakage.
 */
class Capabilities implements IPublicCapability
{
	public function getCapabilities(): array
	{
		return [
			'check' => [
				'attention' => [
					'facadeVersion' => 1,
				],
			],
		];
	}
}
