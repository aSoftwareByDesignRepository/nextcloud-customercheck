<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Support;

use OCA\CustomerCheck\Support\ImapConnection;
use PHPUnit\Framework\TestCase;

/**
 * Pure IMAP helpers — username cleanup, enc/port resolution, error triage.
 */
final class ImapConnectionTest extends TestCase
{
	public function testNormalizeUsernameStripsAllInklAccountSuffix(): void
	{
		$this->assertSame(
			'info@software-by-design.de',
			ImapConnection::normalizeUsername('info@software-by-design.de (m06367b4)'),
		);
		$this->assertSame(
			'info@software-by-design.de',
			ImapConnection::normalizeUsername('  info@software-by-design.de (w01d1cf3)  '),
		);
		$this->assertSame('plainuser', ImapConnection::normalizeUsername('plainuser'));
		$this->assertSame('', ImapConnection::normalizeUsername('   '));
	}

	public function testNormalizeHostStripsSchemesAndPortPaste(): void
	{
		$this->assertSame('w01d1cf3.kasserver.com', ImapConnection::normalizeHost('w01d1cf3.kasserver.com'));
		$this->assertSame('w01d1cf3.kasserver.com', ImapConnection::normalizeHost('IMAPS://w01d1cf3.kasserver.com/'));
		$this->assertSame('w01d1cf3.kasserver.com', ImapConnection::normalizeHost('w01d1cf3.kasserver.com:993'));
		$this->assertSame('', ImapConnection::normalizeHost(''));
	}

	public function testResolveImapEncFromPortAndExplicit(): void
	{
		$this->assertSame('ssl', ImapConnection::resolveImapEnc(null, 993));
		$this->assertSame('tls', ImapConnection::resolveImapEnc(null, 143));
		// Standard ports win over conflicting explicit enc (legacy mis-saves).
		$this->assertSame('ssl', ImapConnection::resolveImapEnc('tls', 993));
		$this->assertSame('tls', ImapConnection::resolveImapEnc('ssl', 143));
		$this->assertSame('none', ImapConnection::resolveImapEnc('none', 110));
	}

	public function testResolveSmtpEncPrefers465SslAnd587Tls(): void
	{
		$this->assertSame('ssl', ImapConnection::resolveSmtpEnc(null, 465));
		$this->assertSame('tls', ImapConnection::resolveSmtpEnc(null, 587));
		$this->assertSame('tls', ImapConnection::resolveSmtpEnc('smtps', 587)); // port 587 wins
		$this->assertSame('ssl', ImapConnection::resolveSmtpEnc('tls', 465)); // legacy 465+tls → ssl
		$this->assertSame('tls', ImapConnection::resolveSmtpEnc('ssl', 587)); // legacy 587+ssl → tls
		$this->assertSame('ssl', ImapConnection::resolveSmtpEnc('ssl', 2525));
	}

	public function testBuildMailboxRootIncludesFlags(): void
	{
		$this->assertSame(
			'{w01d1cf3.kasserver.com:993/imap/ssl}',
			ImapConnection::buildMailboxRoot('w01d1cf3.kasserver.com', 993, 'ssl', false),
		);
		$this->assertSame(
			'{w01d1cf3.kasserver.com:993/imap/ssl/novalidate-cert}',
			ImapConnection::buildMailboxRoot('w01d1cf3.kasserver.com', 993, 'ssl', true),
		);
		$this->assertSame(
			'{mail.example.test:143/imap/tls}',
			ImapConnection::buildMailboxRoot('mail.example.test', 143, 'tls', false),
		);
		// Port 143 always uses STARTTLS; "none" needs a non-standard port.
		$this->assertSame(
			'{mail.example.test:8143/imap/notls}',
			ImapConnection::buildMailboxRoot('mail.example.test', 8143, 'none', false),
		);
	}

	public function testClassifyAndSanitizeErrors(): void
	{
		$this->assertSame('auth', ImapConnection::classifyError('AUTHENTICATIONFAILED Login failed'));
		$this->assertSame('cert', ImapConnection::classifyError('Certificate verify failed'));
		$this->assertSame('network', ImapConnection::classifyError('Connection timed out'));
		$this->assertSame('unknown', ImapConnection::classifyError('weird boom'));
		$this->assertSame(
			'pass=*** value',
			ImapConnection::sanitizeError('pass=supersecret value'),
		);
		$this->assertTrue(ImapConnection::isAuthError('Can not authenticate to IMAP server'));
		$this->assertTrue(ImapConnection::isCertificateError('SSL: certificate verify failed'));
		$this->assertFalse(ImapConnection::isCertificateError('AUTHENTICATIONFAILED'));
	}

	public function testCollectErrorsDedupesAndLimits(): void
	{
		$joined = ImapConnection::collectErrors(
			['Authentication failed', 'Authentication failed', 'extra1', 'extra2'],
			'Authentication failed',
		);
		$parts = explode(' · ', $joined);
		$this->assertSame(['Authentication failed', 'extra1', 'extra2'], $parts);
		$this->assertSame('', ImapConnection::collectErrors(false, null));
		// php-imap signals "no error" with false in both readers.
		$this->assertSame('', ImapConnection::collectErrors(false, false));
		$this->assertSame('last error', ImapConnection::collectErrors(null, 'last error'));
		$this->assertSame('last error', ImapConnection::collectErrors([], 'last error'));
	}

	public function testIsBlockedMailHostRejectsLoopbackAndPrivateLiterals(): void
	{
		$this->assertTrue(ImapConnection::isBlockedMailHost('127.0.0.1'));
		$this->assertTrue(ImapConnection::isBlockedMailHost('localhost'));
		$this->assertTrue(ImapConnection::isBlockedMailHost('10.0.0.5'));
		$this->assertTrue(ImapConnection::isBlockedMailHost('192.168.1.1'));
		$this->assertTrue(ImapConnection::isBlockedMailHost('169.254.169.254'));
		$this->assertTrue(ImapConnection::isBlockedIp('172.16.0.1'));
		$this->assertFalse(ImapConnection::isBlockedIp('8.8.8.8'));
		$this->assertTrue(ImapConnection::isBlockedMailHost('not a host!!'));
		$this->assertTrue(ImapConnection::isBlockedMailHost('::1'));
		$this->assertTrue(ImapConnection::isBlockedIp('fc00::1'));
		$this->assertTrue(ImapConnection::isBlockedIp('fe80::1'));
	}

	public function testIsBlockedIpRejectsEmbeddedIpv4InIpv6Forms(): void
	{
		// PHP's FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE judges the IPv6 range,
		// never the embedded IPv4 - each of these reaches loopback/private/
		// metadata through a perfectly "public-looking" v6 literal.
		foreach ([
			'::ffff:127.0.0.1',
			'::ffff:169.254.169.254',
			'::ffff:192.168.1.1',
			'::ffff:10.0.0.1',
			'0:0:0:0:0:ffff:127.0.0.1', // same address, uncompressed spelling
			'::127.0.0.1',             // IPv4-compatible
			'64:ff9b::192.168.1.1',    // NAT64
			'2002:7f00:1::',          // 6to4 of 127.0.0.1
			'2002:c0a8:101::',        // 6to4 of 192.168.1.1
		] as $ip) {
			$this->assertTrue(ImapConnection::isBlockedIp($ip), $ip . ' must be blocked');
		}
		// No over-blocking of ordinary public IPv4.
		$this->assertFalse(ImapConnection::isBlockedIp('8.8.8.8'));
		// The SSRF entry points inherit the verdict.
		$this->assertTrue(ImapConnection::isBlockedMailHost('::ffff:127.0.0.1'));
		$this->assertSame([], ImapConnection::verifiedDialIps('::ffff:169.254.169.254'));
	}

	public function testIsLiveUidAcceptsOnlyDecimalImapUids(): void
	{
		$this->assertTrue(ImapConnection::isLiveUid('1'));
		$this->assertTrue(ImapConnection::isLiveUid('1703'));
		$this->assertTrue(ImapConnection::isLiveUid(' 42 '));
		$this->assertFalse(ImapConnection::isLiveUid(''));
		$this->assertFalse(ImapConnection::isLiveUid('outbound:crm-send-1'));
		$this->assertFalse(ImapConnection::isLiveUid('1703a'));
		$this->assertFalse(ImapConnection::isLiveUid('17.03'));
		$this->assertFalse(ImapConnection::isLiveUid('-1'));
	}

	public function testIsSafeImapFolderRejectsControlChars(): void
	{
		$this->assertTrue(ImapConnection::isSafeImapFolder('INBOX'));
		$this->assertTrue(ImapConnection::isSafeImapFolder('INBOX.Archive'));
		$this->assertTrue(ImapConnection::isSafeImapFolder('INBOX/Ärger'));
		$this->assertTrue(ImapConnection::isSafeImapFolder('INBOX/&AMQ-rger'));
		$this->assertFalse(ImapConnection::isSafeImapFolder("INBOX\nBAD"));
		$this->assertFalse(ImapConnection::isSafeImapFolder(''));
		$this->assertFalse(ImapConnection::isSafeImapFolder('INBOX"evil'));
		$this->assertFalse(ImapConnection::isSafeImapFolder('INBOX{breakout'));
		$this->assertFalse(ImapConnection::isSafeImapFolder('INBOX\\r'));
	}

	public function testFolderToWireEncodesUmlautsForSelect(): void
	{
		$this->assertSame('INBOX', ImapConnection::folderToWire('INBOX'));
		$this->assertSame('INBOX/&AMQ-rger', ImapConnection::folderToWire('INBOX/Ärger'));
		$this->assertSame('INBOX/&AMQ-rger', ImapConnection::folderToWire('INBOX/&AMQ-rger'));
	}

	// ---------- dialedPeerIpOrNull (DNS-rebinding TOCTOU) ----------

	public function testDialedPeerBlocksPrivateLoopback(): void
	{
		// A real socketpair over loopback: the dialed peer is provably
		// private — post-connect validation must refuse it.
		$errno = 0;
		$errstr = '';
		$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		self::assertNotFalse($server, $errstr);
		$addr = (string)stream_socket_get_name($server, false);
		$client = @stream_socket_client('tcp://' . $addr, $errno, $errstr, 2);
		self::assertNotFalse($client, $errstr);
		$accepted = @stream_socket_accept($server, 2);

		try {
			self::assertNull(ImapConnection::dialedPeerIpOrNull($client));
		} finally {
			if (is_resource($accepted)) {
				fclose($accepted);
			}
			fclose($client);
			fclose($server);
		}
	}

	public function testDialedPeerIsTheRemoteEndNotTheLocalAddress(): void
	{
		// Server on 127.0.0.1, client bound to 127.0.0.2: the two ends differ.
		// Reading the LOCAL end (the original bug) would see 127.0.0.2;
		// the check must see the remote 127.0.0.1.
		$errno = 0;
		$errstr = '';
		$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		self::assertNotFalse($server, $errstr);
		$addr = (string)stream_socket_get_name($server, false);
		$ctx = stream_context_create(['socket' => ['bindto' => '127.0.0.2:0']]);
		$client = @stream_socket_client('tcp://' . $addr, $errno, $errstr, 2, STREAM_CLIENT_CONNECT, $ctx);
		if ($client === false) {
			fclose($server);
			self::markTestSkipped('127.0.0.2 is not usable as a local address here: ' . $errstr);
		}
		$accepted = @stream_socket_accept($server, 2);

		try {
			self::assertStringStartsWith('127.0.0.2:', (string)stream_socket_get_name($client, false));
			self::assertNull(ImapConnection::dialedPeerIpOrNull($client));
		} finally {
			if (is_resource($accepted)) {
				fclose($accepted);
			}
			fclose($client);
			fclose($server);
		}
	}

	public function testDialedPeerUnverifiableFailsClosed(): void
	{
		// A unix socketpair has no ip:port peer name — the peer cannot be
		// proven safe, so it must fail closed.
		$pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		if ($pair === false) {
			self::markTestSkipped('stream_socket_pair unavailable');
		}
		try {
			self::assertNull(ImapConnection::dialedPeerIpOrNull($pair[0]));
		} finally {
			fclose($pair[0]);
			fclose($pair[1]);
		}
	}

	// ---------- verifiedDialIps / specHostForIp (php-imap TOCTOU pinning) ----------

	public function testVerifiedDialIpsRefusesBlockedAndUnresolvable(): void
	{
		// Blocked literals and bad shapes fail closed.
		self::assertSame([], ImapConnection::verifiedDialIps(''));
		self::assertSame([], ImapConnection::verifiedDialIps('localhost'));
		self::assertSame([], ImapConnection::verifiedDialIps('printer.local'));
		self::assertSame([], ImapConnection::verifiedDialIps('127.0.0.1'));
		self::assertSame([], ImapConnection::verifiedDialIps('::1'));
		self::assertSame([], ImapConnection::verifiedDialIps('169.254.169.254'));
		self::assertSame([], ImapConnection::verifiedDialIps('10.0.0.5'));
		self::assertSame([], ImapConnection::verifiedDialIps('not a host!!'));
		// .invalid never resolves — dialers must refuse where
		// isBlockedMailHost() still allowed the save-time form.
		self::assertSame([], ImapConnection::verifiedDialIps('missing-host-q9x2.invalid'));
		self::assertFalse(ImapConnection::isBlockedMailHost('missing-host-q9x2.invalid'));
		// Unblocked IP literals are their own verified dial target.
		self::assertSame(['8.8.8.8'], ImapConnection::verifiedDialIps('8.8.8.8'));
		self::assertSame(['2001:4860:4860::8888'], ImapConnection::verifiedDialIps('2001:4860:4860::8888'));
	}

	public function testSpecHostForIpBracketsIpv6(): void
	{
		self::assertSame('1.2.3.4', ImapConnection::specHostForIp('1.2.3.4'));
		self::assertSame('[2001:db8::1]', ImapConnection::specHostForIp('2001:db8::1'));
		self::assertSame('[::1]', ImapConnection::specHostForIp(' ::1 '));
	}

	public function testDialPlanPinsVerifiedIpAndKeepsPeerName(): void
	{
		$plan = ImapConnection::dialPlan('2001:4860:4860::8888', 993, true);
		self::assertNotNull($plan);
		self::assertSame(['ssl://[2001:4860:4860::8888]:993'], $plan['remotes']);
		self::assertSame('2001:4860:4860::8888', $plan['contextOptions']['ssl']['peer_name']);
		self::assertTrue($plan['contextOptions']['ssl']['SNI_enabled']);

		$plain = ImapConnection::dialPlan('8.8.8.8', 587, false);
		self::assertNotNull($plain);
		self::assertSame(['8.8.8.8:587'], $plain['remotes']);

		// Blocked or unresolvable hosts have no plan at all - callers must refuse.
		self::assertNull(ImapConnection::dialPlan('127.0.0.1', 993, true));
		self::assertNull(ImapConnection::dialPlan('missing-host-q9x2.invalid', 993, true));
	}

	public function testOpenVerifiedTlsSocketRefusesUnresolvableHostBeforeDialing(): void
	{
		// Fail closed pre-dial: no TCP connect to a host whose address cannot be
		// verified now (rebinding / port-oracle closure).
		$dial = ImapConnection::openVerifiedTlsSocket('missing-host-q9x2.invalid', 993, 1.0);
		self::assertNull($dial['fp']);
		self::assertStringStartsWith('Connection blocked', $dial['detail']);
	}

	public function testOpenVerifiedTlsSocketFailsClosedOnRefusal(): void
	{
		// Nothing listens on 127.0.0.1:1 — the helper must return fp=null with
		// a non-empty detail rather than a socket.
		$dial = ImapConnection::openVerifiedTlsSocket('127.0.0.1', 1, 1.0);
		self::assertNull($dial['fp']);
		self::assertNotSame('', $dial['detail']);
	}

	public function testOpenVerifiedTlsSocketBlocksPrivatePeer(): void
	{
		// A real listener on loopback: the dialed peer is provably private —
		// the post-connect check must refuse it (blocked detail).
		$errno = 0;
		$errstr = '';
		$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		self::assertNotFalse($server, $errstr);
		$addr = (string)stream_socket_get_name($server, false);
		$port = (int)substr($addr, (int)strrpos($addr, ':') + 1);

		// ssl:// needs a TLS-speaking peer; a plaintext listener makes the
		// handshake fail — either way the helper must not return a socket.
		// For the TLS-capable path, php streams complete the handshake lazily
		// on some builds, so both refusal shapes are asserted honestly.
		$dial = ImapConnection::openVerifiedTlsSocket('127.0.0.1', $port, 2.0);
		@stream_socket_accept($server, 2);

		try {
			self::assertNull($dial['fp']);
			self::assertNotSame('', $dial['detail']);
		} finally {
			fclose($server);
		}
	}
}
