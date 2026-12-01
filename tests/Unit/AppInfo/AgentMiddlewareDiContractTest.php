<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * Pins the armed-principal door wiring for the synced agent-auth middleware.
 * The middleware constructor deliberately keeps AgentAccessGate nullable so
 * the pack can boot in isolation; production registrations must not rely on
 * that default or the canUseApp() rung silently disappears.
 */
final class AgentMiddlewareDiContractTest extends TestCase
{
	public function testAgentAuthMiddlewareFactoryWiresAccessGateAndL10nFactory(): void
	{
		$source = file_get_contents(dirname(__DIR__, 3) . '/lib/AppInfo/Application.php');
		self::assertIsString($source);

		$pos = strpos($source, 'registerService(\\OCA\\CustomerCheck\\Middleware\\AgentAuthMiddleware::class');
		self::assertNotFalse($pos, 'AgentAuthMiddleware registration missing');
		$block = substr($source, $pos, 1400);

		self::assertStringContainsString('$c->query(\\OCA\\CustomerCheck\\Agent\\AgentWebhookDispatcher::class),', $block);
		self::assertStringContainsString('$c->get(\\OCA\\CustomerCheck\\Agent\\AgentAccessGate::class),', $block);
		self::assertStringContainsString('$c->get(IFactory::class)', $block);
	}
}
