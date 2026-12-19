<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Support;

/**
 * Pure IMAP mailbox-spec helpers — path building, credential cleanup, error triage.
 *
 * Keeps php-imap string quirks out of MailboxSyncService so unit/mutation tests
 * can prove host/enc/username edge cases without a live mail server.
 */
final class ImapConnection
{
	public const ENC_SSL = 'ssl';
	public const ENC_TLS = 'tls';
	public const ENC_NONE = 'none';

	/**
	 * Strip provider “account id” suffixes such as " (m06367b4)" that All-Inkl
	 * prints next to the real IMAP username (the full email address).
	 */
	public static function normalizeUsername(string $username): string
	{
		$user = trim($username);
		if ($user === '') {
			return '';
		}
		// "info@example.com (m06367b4)" or "info@example.com (w01d1cf3)"
		$stripped = preg_replace('/\s*\([mw]\d+[a-z0-9]*\)\s*$/i', '', $user);
		if (is_string($stripped) && $stripped !== '') {
			$user = trim($stripped);
		}
		return $user;
	}

	/**
	 * Trim and strip accidental scheme prefixes from host fields.
	 */
	public static function normalizeHost(string $host): string
	{
		$host = trim($host);
		if ($host === '') {
			return '';
		}
		$host = preg_replace('#^(imaps?|smtps?)://#i', '', $host) ?? $host;
		$host = rtrim($host, '/');
		// Drop accidental ":993" if the operator pasted host:port into the host field.
		if (preg_match('/^([a-z0-9.-]+):\d{2,5}$/i', $host, $m) === 1) {
			return strtolower($m[1]);
		}
		return strtolower($host);
	}

	/**
	 * Whether a host/IP must not be dialed from the app server (SSRF / metadata pivot).
	 * Resolves A + AAAA when possible; fails closed on empty host.
	 * Any resolved private/reserved address blocks the host (fail closed on mixed records).
	 */
	public static function isBlockedMailHost(string $host): bool
	{
		$checked = self::resolveCheckedIps($host);
		if ($checked === null) {
			return true;
		}
		// Unresolvable today — allow save (provider DNS may appear later).
		// Live dialers must re-check after connect-time resolve / refuse empty resolve.
		return false;
	}

	/**
	 * Single-resolution SSRF verdict: the IPs a dialer may connect to, or
	 * null when the host must not be dialed at all. The same resolution
	 * result carries both checks — resolving once and checking twice would
	 * open a mini-TOCTOU of its own.
	 *
	 * @return list<string>|null null = refused (blocked literal, bad host
	 *         shape, or any resolved private/reserved address); [] =
	 *         unresolvable; non-empty = every resolved IP verified unblocked.
	 */
	private static function resolveCheckedIps(string $host): ?array
	{
		$host = self::normalizeHost($host);
		if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
			return null;
		}
		// Bare IPv4 / IPv6 literals (incl. ::1, fc00::/7, link-local).
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return self::isBlockedIp($host) ? null : [$host];
		}
		// Hostname shape only (no spaces / path injection).
		if (preg_match('/^[a-z0-9.-]+$/i', $host) !== 1 || str_contains($host, '..')) {
			return null;
		}
		$ips = self::resolveHostIps($host);
		foreach ($ips as $ip) {
			if (self::isBlockedIp($ip)) {
				return null;
			}
		}

		return $ips;
	}

	/**
	 * Resolve A + AAAA records for SSRF checks. Empty = DNS miss (not an allow signal for dialers).
	 *
	 * @return list<string>
	 */
	public static function resolveHostIps(string $host): array
	{
		$host = self::normalizeHost($host);
		if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
			return $host !== '' && filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [];
		}
		$ips = [];
		$a = @gethostbynamel($host);
		if (is_array($a)) {
			foreach ($a as $ip) {
				$ip = trim((string)$ip);
				if ($ip !== '' && !in_array($ip, $ips, true)) {
					$ips[] = $ip;
				}
			}
		}
		if (\function_exists('dns_get_record')) {
			$aaaa = @dns_get_record($host, DNS_AAAA);
			if (is_array($aaaa)) {
				foreach ($aaaa as $rec) {
					$ip = trim((string)($rec['ipv6'] ?? ''));
					if ($ip !== '' && !in_array($ip, $ips, true)) {
						$ips[] = $ip;
					}
				}
			}
		}

		return $ips;
	}

	/**
	 * Concrete IP literals a dialer may connect to for $host — the
	 * DNS-rebinding TOCTOU closure for dialers that cannot post-check their
	 * peer (php-imap / c-client exposes no socket). A mailbox spec built on
	 * one of these literals cannot be re-resolved at connect time, so the
	 * dial always lands on a pre-checked address.
	 *
	 * Fail closed: [] when the host is blocked, unresolvable, or resolves to
	 * any private/reserved address. Unlike isBlockedMailHost() — which allows
	 * an empty resolution so a provider DNS can appear later — an empty
	 * result here means DO NOT DIAL. That also refuses names that only
	 * resolve inside c-client's NSS path, which would otherwise skip the IP
	 * check leg entirely.
	 *
	 * @return list<string>
	 */
	public static function verifiedDialIps(string $host): array
	{
		return self::resolveCheckedIps($host) ?? [];
	}

	/**
	 * Mailbox-spec host literal for a verified dial IP — brackets IPv6 so
	 * "{[2001:db8::1]:993/imap/ssl}" parses correctly (an unbracketed v6
	 * literal makes the spec's host:port split ambiguous).
	 */
	public static function specHostForIp(string $ip): string
	{
		$ip = trim($ip);

		return str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
	}

	/**
	 * Live IMAP UIDs are positive decimal integers (as stored after sync).
	 * CRM-first sends use synthetic `outbound:…` ids until Sent re-ingest; empty/garbage
	 * values also must never be dialed for delete/junk (Assign closes CRM only).
	 */
	public static function isLiveUid(string $uid): bool
	{
		$uid = trim($uid);

		return $uid !== '' && preg_match('/^\d+$/', $uid) === 1;
	}

	/**
	 * Reject folder paths that can break IMAP quoting, SELECT injection, or php-imap `{host}` framing.
	 * Accepts UTF-8 (umlauts) and Modified UTF-7 wire forms; validates the wire octet length.
	 */
	public static function isSafeImapFolder(string $folder): bool
	{
		$folder = trim($folder);
		if ($folder === '') {
			return false;
		}
		$utf8 = ImapUtf7::toUtf8($folder);
		if ($utf8 === '') {
			return false;
		}
		// Control chars, quotes, backslash, and braces (mailbox-spec breakout) — UTF-8 text.
		if (preg_match('/[\x00-\x1f\x7f"\\\\{}]/u', $utf8) === 1) {
			return false;
		}
		$wire = ImapUtf7::toWire($utf8);
		// IMAP mailbox names are bounded; refuse absurd / DoS paths.
		if ($wire === '' || strlen($wire) > 255) {
			return false;
		}

		return true;
	}

	/**
	 * Normalize LIST / stored folder path to UTF-8 for CRM storage + UI.
	 */
	public static function normalizeFolderPath(string $folder): string
	{
		return ImapUtf7::toUtf8(trim($folder));
	}

	/**
	 * Wire form for SELECT / imap_reopen / imap_open append.
	 */
	public static function folderToWire(string $folder): string
	{
		$folder = trim($folder);
		if ($folder === '') {
			return 'INBOX';
		}

		return ImapUtf7::toWire($folder);
	}

	/**
	 * Post-connect SSRF check (DNS-rebinding TOCTOU): the hostname pre-check
	 * resolves once, but stream_socket_client resolves again — verify the
	 * address actually dialed. Returns the peer IP, or null when it must be
	 * refused (caller closes the socket and reports a blocked reason).
	 *
	 * @param resource $fp
	 */
	public static function dialedPeerIpOrNull($fp): ?string
	{
		// true = the remote end; false would return this server's own (often private) address.
		$name = @stream_socket_get_name($fp, true);
		if (!is_string($name) || $name === '') {
			return null;
		}
		// Peer name is "ip:port" — IPv6 arrives bracketed ("[::1]:993"); an
		// unbracketed "2001:db8::1:993" splits on the LAST colon.
		$ip = '';
		if (str_starts_with($name, '[') && ($end = strpos($name, ']')) !== false) {
			$ip = substr($name, 1, $end - 1);
		} else {
			$pos = strrpos($name, ':');
			$ip = $pos === false ? $name : substr($name, 0, $pos);
		}
		$ip = trim($ip);
		if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP) || self::isBlockedIp($ip)) {
			return null;
		}

		return $ip;
	}

	/**
	 * Pure dial plan for a credential-bearing socket: dial pre-verified IP
	 * literals (DNS-rebinding TOCTOU closure) while keeping SNI and
	 * certificate validation bound to the original hostname.
	 *
	 * @return array{remotes: list<string>, contextOptions: array<string, mixed>}|null
	 *         null = refuse (blocked private/reserved address or unresolvable) — do not dial
	 */
	public static function dialPlan(string $host, int $port, bool $ssl): ?array
	{
		$host = self::normalizeHost($host);
		$ips = self::verifiedDialIps($host);
		if ($ips === []) {
			return null;
		}
		$remotes = [];
		foreach ($ips as $ip) {
			$remotes[] = ($ssl ? 'ssl://' : '') . self::specHostForIp($ip) . ':' . $port;
		}

		return [
			'remotes' => $remotes,
			'contextOptions' => [
				'ssl' => [
					'peer_name' => $host,
					'SNI_enabled' => true,
				],
			],
		];
	}

	/**
	 * Verified TLS dial (DNS-rebinding TOCTOU): stream_socket_client resolves
	 * the hostname a second time at connect, so the dialed address is verified
	 * here before the caller may write a single protocol byte. Every
	 * credential-bearing socket in this app must come from this helper — a
	 * bare stream_socket_client() can be rebound to a private/metadata address
	 * after isBlockedMailHost() already passed.
	 *
	 * @return array{fp: ?resource, detail: string} fp is null on refusal —
	 *         detail carries the sanitized connect error or the blocked-peer
	 *         reason. Fail closed.
	 */
	public static function openVerifiedTlsSocket(string $host, int $port, float $timeoutSeconds = 20.0): array
	{
		$host = self::normalizeHost($host);
		$plan = self::dialPlan($host, $port, true);
		if ($plan === null) {
			return ['fp' => null, 'detail' => 'Connection blocked — the dialed address is not allowed.']; // l10n-ok — machine-level admin diagnostic detail in connection-probe results (same class as server log lines, cf. ticketcheck ImapSyncClient); surrounding status copy is localized
		}
		$context = stream_context_create($plan['contextOptions']);
		$errno = 0;
		$errstr = '';
		$fp = false;
		foreach ($plan['remotes'] as $remote) {
			$fp = @stream_socket_client(
				$remote,
				$errno,
				$errstr,
				max(1.0, $timeoutSeconds),
				STREAM_CLIENT_CONNECT,
				$context,
			);
			if ($fp !== false) {
				break;
			}
		}
		if ($fp === false) {
			$detail = self::sanitizeError($errstr !== '' ? $errstr : ('connect errno ' . $errno));

			return ['fp' => null, 'detail' => $detail !== '' ? $detail : 'TLS connect failed'];
		}
		if (self::dialedPeerIpOrNull($fp) === null) {
			fclose($fp);

			return ['fp' => null, 'detail' => 'Connection blocked — the dialed address is not allowed.']; // l10n-ok — machine-level admin diagnostic detail in connection-probe results (same class as server log lines, cf. ticketcheck ImapSyncClient); surrounding status copy is localized
		}

		return ['fp' => $fp, 'detail' => ''];
	}

	public static function isBlockedIp(string $ip): bool
	{
		$ip = trim($ip);
		if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
			return true;
		}
		// IPv6 forms that embed an IPv4 address bypass the flags below: PHP
		// judges the v6 range, not the embedded v4, so ::ffff:127.0.0.1
		// (mapped), ::169.254.169.254 (compatible), 64:ff9b::10.0.0.1 (NAT64)
		// and 2002:7f00:1:: (6to4) all dial loopback/private/metadata.
		// Unwrap and judge the embedded address by this same rule.
		$embedded = self::embeddedIpv4($ip);
		if ($embedded !== null && self::isBlockedIp($embedded)) {
			return true;
		}
		// FILTER_FLAG_NO_PRIV_RANGE | NO_RES_RANGE covers RFC1918, loopback, link-local,
		// and reserved ranges including 169.254.0.0/16 (cloud metadata).
		$flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
		if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
			return true;
		}

		return false;
	}

	/**
	 * IPv4 literal embedded in a well-known IPv6 transition/translation
	 * form, or null. inet_pton normalises every textual spelling first
	 * (0:0:0:0:0:ffff:7f00:1 == ::ffff:127.0.0.1), so hex/compressed
	 * variants cannot slip through.
	 */
	private static function embeddedIpv4(string $ip): ?string
	{
		$bin = @inet_pton($ip);
		if (!is_string($bin) || strlen($bin) !== 16) {
			return null;
		}
		$tail = static fn (string $four): string => (string)@inet_ntop($four);
		$zeros = str_repeat("\0", 12);
		// ::ffff:a.b.c.d (mapped) and ::a.b.c.d (compatible, :: excluded).
		if (substr($bin, 0, 10) === str_repeat("\0", 10) && substr($bin, 10, 2) === "\xff\xff") {
			return $tail(substr($bin, 12, 4));
		}
		if (substr($bin, 0, 12) === $zeros && substr($bin, 12, 4) !== "\0\0\0\0") {
			return $tail(substr($bin, 12, 4));
		}
		// NAT64 well-known prefix 64:ff9b::/96.
		if (substr($bin, 0, 12) === (string)@inet_pton('64:ff9b::')) {
			return $tail(substr($bin, 12, 4));
		}
		// 6to4 2002:V4ADDR::/48.
		if (substr($bin, 0, 2) === "\x20\x02") {
			return $tail(substr($bin, 2, 4));
		}

		return null;
	}

	/**
	 * Resolve SMTP encryption for SharedMailboxSmtpClient.
	 * Port 465 → ssl (SMTPS), 587 → tls (STARTTLS).
	 *
	 * When an explicit enc conflicts with a well-known port (legacy mis-saves
	 * like 465+tls from older form defaults), the port wins.
	 */
	public static function resolveSmtpEnc(?string $enc, int $port): string
	{
		$enc = strtolower(trim((string)$enc));
		if ($enc === 'smtps') {
			$enc = self::ENC_SSL;
		} elseif ($enc === 'starttls') {
			$enc = self::ENC_TLS;
		}

		// Port/enc reconciliation for provider-standard ports.
		if ($port === 465) {
			return self::ENC_SSL;
		}
		if ($port === 587) {
			return self::ENC_TLS;
		}

		if (in_array($enc, [self::ENC_SSL, self::ENC_TLS, self::ENC_NONE], true)) {
			return $enc;
		}
		return $port <= 0 ? self::ENC_TLS : self::ENC_TLS;
	}

	/**
	 * Resolve IMAP encryption for php-imap mailbox specs.
	 * Port 993 → ssl (implicit), 143 → tls (STARTTLS).
	 * Provider-standard ports win over conflicting explicit values.
	 */
	public static function resolveImapEnc(?string $enc, int $port): string
	{
		$enc = strtolower(trim((string)$enc));
		if ($port === 993) {
			return self::ENC_SSL;
		}
		if ($port === 143) {
			return self::ENC_TLS;
		}
		if (in_array($enc, [self::ENC_SSL, self::ENC_TLS, self::ENC_NONE], true)) {
			return $enc;
		}
		if ($port <= 0) {
			return self::ENC_SSL;
		}
		return self::ENC_SSL;
	}

	/**
	 * Build a php-imap mailbox root like "{host:993/imap/ssl/novalidate-cert}".
	 * Caller appends folder path (e.g. "INBOX").
	 */
	public static function buildMailboxRoot(
		string $host,
		int $port,
		string $enc,
		bool $novalidateCert = false,
	): string {
		$host = self::normalizeHost($host);
		$port = $port > 0 ? $port : ($enc === self::ENC_TLS ? 143 : 993);
		$enc = self::resolveImapEnc($enc, $port);

		$flags = ['imap'];
		if ($enc === self::ENC_SSL) {
			$flags[] = 'ssl';
		} elseif ($enc === self::ENC_TLS) {
			$flags[] = 'tls';
		} else {
			$flags[] = 'notls';
		}
		if ($novalidateCert && ($enc === self::ENC_SSL || $enc === self::ENC_TLS)) {
			$flags[] = 'novalidate-cert';
		}

		return sprintf('{%s:%d/%s}', $host, $port, implode('/', $flags));
	}

	/**
	 * Whether an imap_last_error / imap_errors blob looks like TLS/cert mismatch.
	 */
	public static function isCertificateError(string $error): bool
	{
		$e = strtolower($error);
		foreach ([
			'certificate verify failed',
			'certificate problem',
			'self-signed certificate',
			'self signed certificate',
			'unable to get local issuer',
			'peer certificate',
			'ssl3_get_server_certificate',
			'cert verify',
			'verify error',
			'hostname mismatch',
			'name mismatch',
		] as $needle) {
			if (str_contains($e, $needle)) {
				return true;
			}
		}
		return (bool)preg_match('/\b(certificate|certificat).{0,40}(fail|error|invalid|untrust)/i', $error);
	}

	/**
	 * Whether the error looks like bad credentials (not network).
	 */
	public static function isAuthError(string $error): bool
	{
		$e = strtolower($error);
		foreach ([
			'authentication failed',
			'auth failed',
			'invalid credentials',
			'login failed',
			'authenticate failed',
			'can not authenticate',
			'cannot authenticate',
			'incorrect password',
			'wrong password',
			'authcancel',
			'[authenticationfailed]',
			'[auth]',
			'no matching login',
			'unknown user',
			'invalid login',
			'login denial',
			'authenticationfailed',
		] as $needle) {
			if (str_contains($e, $needle)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sanitize php-imap errors for the UI — never echo passwords; truncate noise.
	 */
	public static function sanitizeError(?string $raw): string
	{
		$raw = trim((string)$raw);
		if ($raw === '') {
			return '';
		}
		// Drop obvious secret material if a library ever echoes it.
		$raw = preg_replace('/password[=:\s]+\S+/i', 'password=***', $raw) ?? $raw;
		$raw = preg_replace('/pass[=:\s]+\S+/i', 'pass=***', $raw) ?? $raw;
		$raw = preg_replace('/\s+/', ' ', $raw) ?? $raw;
		if (strlen($raw) > 240) {
			$raw = substr($raw, 0, 237) . '…';
		}
		return $raw;
	}

	/**
	 * Collect and clear php-imap error buffers into one sanitized string.
	 *
	 * Both php-imap readers signal "no error" with false, not null:
	 * imap_errors() returns array|false and imap_last_error() returns
	 * string|false. Accept the raw shapes so call sites never have to
	 * coerce (a false passed to a ?string parameter is a TypeError).
	 *
	 * @param list<string>|false|null $errors imap_errors() shape
	 * @param string|false|null $last imap_last_error() shape (false = no error)
	 */
	public static function collectErrors(array|false|null $errors, string|false|null $last): string
	{
		$parts = [];
		if (is_array($errors)) {
			foreach ($errors as $e) {
				$e = self::sanitizeError((string)$e);
				if ($e !== '' && !in_array($e, $parts, true)) {
					$parts[] = $e;
				}
			}
		}
		$last = is_string($last) ? self::sanitizeError($last) : '';
		if ($last !== '' && !in_array($last, $parts, true)) {
			$parts[] = $last;
		}
		return implode(' · ', array_slice($parts, 0, 3));
	}

	/**
	 * Map low-level IMAP errors to a stable reason code for i18n.
	 *
	 * @return 'auth'|'cert'|'network'|'unknown'
	 */
	public static function classifyError(string $error): string
	{
		if ($error === '') {
			return 'unknown';
		}
		if (self::isAuthError($error)) {
			return 'auth';
		}
		if (self::isCertificateError($error)) {
			return 'cert';
		}
		$e = strtolower($error);
		foreach ([
			'connection refused',
			'connection timed out',
			'timed out',
			'no route to host',
			'network is unreachable',
			'name or service not known',
			'getaddrinfo',
			'could not connect',
			'unable to connect',
			"couldn't connect",
			'host not found',
		] as $needle) {
			if (str_contains($e, $needle)) {
				return 'network';
			}
		}
		return 'unknown';
	}

	/**
	 * Pick the mailbox’s Junk/Spam folder from LIST results (server-discovered only).
	 * Prefer SPECIAL-USE \Junk / \Spam, then common names. Never returns INBOX.
	 *
	 * @param list<string|array{name?:string,flags?:list<string>}> $folders
	 */
	public static function pickJunkFolder(array $folders): ?string
	{
		$entries = [];
		foreach ($folders as $raw) {
			if (is_string($raw)) {
				$name = trim($raw);
				if ($name === '') {
					continue;
				}
				$entries[] = ['name' => $name, 'flags' => []];
				continue;
			}
			if (!is_array($raw)) {
				continue;
			}
			$name = trim((string)($raw['name'] ?? ''));
			if ($name === '') {
				continue;
			}
			$flags = [];
			if (isset($raw['flags']) && is_array($raw['flags'])) {
				foreach ($raw['flags'] as $flag) {
					if (is_string($flag) || is_int($flag)) {
						$flags[] = (string)$flag;
					}
				}
			}
			$entries[] = ['name' => $name, 'flags' => $flags];
		}

		$usable = static function (string $name): bool {
			if (!self::isSafeImapFolder($name)) {
				return false;
			}
			return strcasecmp($name, 'INBOX') !== 0;
		};

		foreach ($entries as $entry) {
			foreach ($entry['flags'] as $flag) {
				$norm = ltrim(strtolower(trim($flag)), '\\');
				if ($norm === 'junk' || $norm === 'spam') {
					if ($usable($entry['name'])) {
						return $entry['name'];
					}
				}
			}
		}

		$preferred = [
			'Junk',
			'Spam',
			'INBOX.Junk',
			'INBOX.Spam',
			'Junk E-Mail',
			'Junk Email',
			'Bulk Mail',
			'[Gmail]/Spam',
		];
		foreach ($preferred as $want) {
			foreach ($entries as $entry) {
				if (strcasecmp($entry['name'], $want) === 0 && $usable($entry['name'])) {
					return $entry['name'];
				}
			}
		}

		foreach ($entries as $entry) {
			$base = $entry['name'];
			if (str_contains($base, '/') || str_contains($base, '.')) {
				$parts = preg_split('/[\/.]/', $base) ?: [];
				$base = (string)end($parts);
			}
			if (preg_match('/^(junk|spam)$/i', $base) === 1 && $usable($entry['name'])) {
				return $entry['name'];
			}
		}

		return null;
	}
}
