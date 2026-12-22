<?php
declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit;

use OCA\CustomerCheck\Capabilities;
use PHPUnit\Framework\TestCase;

/**
 * Conveyor FM-01: CUC advertises its own `check.attention` capability (I-07).
 */
final class CapabilitiesTest extends TestCase
{
	public function testAdvertisesCheckAttentionVersion1(): void
	{
		$caps = (new Capabilities())->getCapabilities();
		self::assertSame(1, $caps['check']['attention']['facadeVersion']);
	}
}
