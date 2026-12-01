<?php
/**
 * SalesDesk — Stitch: the connection (payments, 0043; rebuilt for Stitch Express on 1 Dec 2026).
 * Spec: docs/decisions/payments-stitch.md.
 *
 * SalesDesk's Stitch account is a Stitch EXPRESS account (express.stitch.money), a REST API. (The first build talked to
 * Stitch's enterprise GraphQL API, which Express clients can't sign in to: that was the HTTP 403 on every token.)
 *
 * What Express gives SalesDesk:
 *   - Payment links: push credit top-ups, Enterprise invoices, commission invoices   → includes/stitch_payments.php
 *   - Card subscriptions: broker Pro / Elite and Business Pro, charged monthly        → includes/stitch_billing.php
 *     (needs the client_recurringpaymentconsentrequest scope, which Stitch switches on per account)
 *   - One webhook event, payment.paid, signed by Svix                                → api/billing/stitch-webhook.php
 * What it doesn't: paying third parties. Express withdrawals go only to SalesDesk's own verified bank account, so broker
 * payouts stay manual EFT (includes/stitch_payouts.php explains).
 *
 * This file: settings, tokens (POST /api/v1/token, 15 minutes, cached), the REST call, Svix webhook signatures, the
 * one-time set-up (webhook + return address) and the checks behind Admin → Stitch → "Check connection".
 *
 * API facts (express.stitch.money/api-docs, Dec 2026): base https://express.stitch.money; amounts in cents;
 * every response is {"success": bool, "data": …} or {"success": false, "generalErrors": [...], "fieldErrors": {...}};
 * 403 = expired token or a scope the account doesn't have.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_STITCH_API_BASE = 'https://express.stitch.money';
const SD_STITCH_TIMEOUT  = 25;
const SD_STITCH_WEBHOOK_TOLERANCE = 300;   // seconds a webhook's timestamp may be off (Svix's own replay window)
const SD_STITCH_TOKEN_TTL = 840;           // Express tokens last 15 minutes; refresh a minute early

/** The scope SalesDesk asks for, by job. A token is fetched per job, so a missing product doesn't block the rest. */
const SD_STITCH_SCOPES = [
    'payments'      => 'client_paymentrequest',                    // payment links, payments, webhook, redirect URLs, account
    'subscriptions' => 'client_recurringpaymentconsentrequest',    // card subscriptions (Stitch enables it per account)
];

// ── Settings ─────────────────────────────────────────────────

function sdStitchLoadConfig(): void
{
    static $loaded = false;
    if (!$loaded) {
        $loaded = true;
        if (is_file(__DIR__ . '/stitch.config.php')) {
            require_once __DIR__ . '/stitch.config.php';
        }
    }
}

function sdStitchClientId(): string
{
    sdStitchLoadConfig();
    $env = getenv('STITCH_CLIENT_ID');
    return trim((string) ($env !== false && $env !== '' ? $env : (defined('STITCH_CLIENT_ID') ? STITCH_CLIENT_ID : '')));
}

function sdStitchClientSecret(): string
{
    sdStitchLoadConfig();
    $env = getenv('STITCH_CLIENT_SECRET');
    return trim((string) ($env !== false && $env !== '' ? $env : (defined('STITCH_CLIENT_SECRET') ? STITCH_CLIENT_SECRET : '')));
}

function sdStitchConfigured(): bool
{
    return sdStitchClientId() !== '' && sdStitchClientSecret() !== '';
}

/** Test mode unless STITCH_MODE is 'live'. A "test-" client is always test. */
function sdStitchTestMode(): bool
{
    sdStitchLoadConfig();
    return !defined('STITCH_MODE') || STITCH_MODE !== 'live' || str_starts_with(sdStitchClientId(), 'test-');
}

/** Card subscriptions switched on (STITCH_SUBSCRIPTIONS true, once Stitch has enabled the scope for the account). */
function sdStitchSubscriptionsEnabled(): bool
{
    sdStitchLoadConfig();
    return defined('STITCH_SUBSCRIPTIONS') && STITCH_SUBSCRIPTIONS === true;
}

/** API base. Local testing can point it at a stand-in (test mode only; ignored live). */
function sdStitchApiBase(): string
{
    sdStitchLoadConfig();
    return rtrim(sdStitchTestMode() && defined('STITCH_TEST_API_BASE') ? (string) STITCH_TEST_API_BASE : SD_STITCH_API_BASE, '/');
}

/** 0043 tables there? */
function sdStitchReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (int) Database::getInstance()->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME IN ('stitch_tokens','stitch_payments','stitch_events','stitch_plans','stitch_webhooks')"
            )->fetchColumn() === 5;
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** Stitch can be used right now (tables + settings). */
function sdStitchOn(): bool
{
    return sdStitchReady() && sdStitchConfigured();
}

/** Where customers come back to after Stitch (registered with Stitch as a redirect URL; exact match, so no query string). */
function sdStitchReturnUrl(): string
{
    return rtrim(SITE_URL, '/') . '/app/billing/stitch-return';
}

/** Stitch's hosted page plus where to send the customer afterwards (Stitch's redirect_url parameter). */
function sdStitchWithReturn(string $url): string
{
    return $url . (str_contains($url, '?') ? '&' : '?') . 'redirect_url=' . rawurlencode(sdStitchReturnUrl());
}

/** A merchantReference Stitch accepts: letters, digits, spaces and hyphens, at most 50. */
function sdStitchReference(string $s): string
{
    return mb_substr(trim((string) preg_replace('/[^A-Za-z0-9 \-]+/', '-', $s), ' -'), 0, 50);
}

// ── HTTP ─────────────────────────────────────────────────────

/**
 * $body null = GET (unless $method says otherwise). Response headers (lower-case names) come back as the 4th item.
 * @return array{0:int,1:string,2:string,3:array} [http code, body, curl error, headers]
 */
function sdStitchHttp(string $url, array $headers, ?string $body, ?string $method = null): array
{
    $resp = [];
    $ch   = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => SD_STITCH_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 10,
        // Security front doors (Cloudflare and the like) often refuse requests that don't say what they are.
        CURLOPT_USERAGENT      => 'SalesDesk/1.0 (+' . (defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za') . ')',
        CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$resp): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $resp[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    if ($method !== null) {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    }
    $res  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return [$code, $res === false ? '' : (string) $res, $err, $resp];
}

/** Stitch's own error text from an Express error body, or a description of whatever answered instead. */
function sdStitchExplainRefusal(int $code, string $body, array $headers): string
{
    $data = json_decode($body, true);
    if (is_array($data) && (isset($data['generalErrors']) || isset($data['fieldErrors']) || isset($data['message']))) {
        $parts = array_map('strval', (array) ($data['generalErrors'] ?? []));
        foreach ((array) ($data['fieldErrors'] ?? []) as $field => $msgs) {
            $parts[] = $field . ': ' . implode(', ', array_map('strval', (array) $msgs));
        }
        if (!$parts && isset($data['message'])) {
            $parts[] = (string) $data['message'];
        }
        $hint = match ($code) {
            400     => '',
            401     => ' (not signed in)',
            403     => ' (this product isn’t switched on for your Stitch account, or the token expired)',
            409     => '',
            429     => ' (too many requests; try again in a minute)',
            default => '',
        };
        return 'HTTP ' . $code . ': ' . mb_substr(implode('; ', $parts) ?: 'no detail', 0, 200) . $hint;
    }
    $server = (string) ($headers['server'] ?? '');
    $via    = isset($headers['cf-ray']) ? 'Cloudflare' : ($server !== '' ? $server : 'unknown');
    $text   = trim((string) preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $body))));
    return 'HTTP ' . $code . ' from ' . $via . ($text !== '' ? ': “' . mb_substr($text, 0, 140) . '”' : ' (empty reply)');
}

/**
 * A token for one job (SD_STITCH_SCOPES key), cached until a minute before it expires.
 *
 * @return array{0:bool,1:string} [ok, token or error]
 */
function sdStitchToken(string $job, bool $fresh = false): array
{
    if (!sdStitchConfigured()) {
        return [false, 'Stitch isn’t set up (includes/stitch.config.php).'];
    }
    $scope = SD_STITCH_SCOPES[$job] ?? $job;
    $key   = substr(hash('sha256', sdStitchApiBase() . '|' . sdStitchClientId() . '|' . $scope), 0, 64);
    $pdo   = Database::getInstance();
    if (sdStitchReady() && !$fresh) {
        $st = $pdo->prepare("SELECT access_token FROM stitch_tokens WHERE scope_key = ? AND expires_at > NOW()");
        $st->execute([$key]);
        if ($t = $st->fetchColumn()) {
            return [true, (string) $t];
        }
    }
    [$code, $body, $err, $hdrs] = sdStitchHttp(sdStitchApiBase() . '/api/v1/token', ['Content-Type: application/json', 'Accept: application/json'],
        (string) json_encode(['clientId' => sdStitchClientId(), 'clientSecret' => sdStitchClientSecret(), 'scope' => $scope], JSON_UNESCAPED_SLASHES));
    if ($body === '') {
        return [false, 'Couldn’t reach Stitch (' . ($err ?: 'no response') . ').'];
    }
    $data  = json_decode($body, true);
    $token = is_array($data) ? (string) ($data['data']['accessToken'] ?? '') : '';
    if ($code !== 200 || $token === '') {
        $why = sdStitchExplainRefusal($code, $body, $hdrs);
        if ($code === 400) {
            $why .= ' (Stitch says the client ID or secret is wrong. A secret is shown once; generating a new one revokes the old one.)';
        }
        error_log('[SalesDesk Stitch] token for ' . $job . ' refused: ' . $why);
        return [false, 'Refused: ' . $why];
    }
    if (sdStitchReady()) {
        $pdo->prepare("INSERT INTO stitch_tokens (scope_key, access_token, expires_at) VALUES (?, ?, NOW() + INTERVAL ? SECOND)
                       ON DUPLICATE KEY UPDATE access_token = VALUES(access_token), expires_at = VALUES(expires_at)")
            ->execute([$key, $token, SD_STITCH_TOKEN_TTL]);
    }
    return [true, $token];
}

/**
 * One Express API call with a token for $job. $body null = no body. A 401/403 with a cached token is retried once with a
 * fresh token (the cached one may have expired early).
 *
 * @return array{0:bool,1:array|string,2:int} [ok, the response's "data" or a readable error, http code]
 */
function sdStitchApi(string $job, string $method, string $path, ?array $body = null): array
{
    $code = 0;
    foreach ([false, true] as $fresh) {
        [$ok, $token] = sdStitchToken($job, $fresh);
        if (!$ok) {
            return [false, $token, 0];
        }
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $token];
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload   = (string) json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        [$code, $raw, $err, $hdrs] = sdStitchHttp(sdStitchApiBase() . $path, $headers, $payload, $method);
        if ($raw === '' && $code === 0) {
            return [false, 'Couldn’t reach Stitch (' . ($err ?: 'no response') . ').', 0];
        }
        if (in_array($code, [401, 403], true) && !$fresh) {
            continue;
        }
        $res = json_decode($raw, true);
        if ($code >= 200 && $code < 300 && is_array($res) && ($res['success'] ?? true) !== false) {
            return [true, (array) ($res['data'] ?? []), $code];
        }
        $why = sdStitchExplainRefusal($code, $raw, $hdrs);
        error_log('[SalesDesk Stitch] ' . $method . ' ' . $path . ': ' . $why);
        return [false, $why, $code];
    }
    return [false, 'Refused (HTTP ' . $code . ')', $code];
}

// ── Webhooks (Svix signatures) ───────────────────────────────

/** Every webhook signing secret we accept: the config one, then the one saved by "Connect to Stitch". */
function sdStitchWebhookSecrets(): array
{
    sdStitchLoadConfig();
    $out = [];
    if (defined('STITCH_WEBHOOK_SECRET') && trim((string) STITCH_WEBHOOK_SECRET) !== '') {
        $out[] = trim((string) STITCH_WEBHOOK_SECRET);
    }
    if (sdStitchReady()) {
        foreach (Database::getInstance()->query("SELECT secret FROM stitch_webhooks WHERE active = 1 AND secret <> '' ORDER BY id DESC") as $r) {
            $out[] = (string) $r['secret'];
        }
    }
    return array_values(array_unique($out));
}

/**
 * True when the Svix headers prove Stitch sent $rawBody (any accepted secret, timestamp within 5 minutes).
 * Checked on the raw body, before it's decoded. $headers: lower-case header names.
 */
function sdStitchVerifyWebhook(string $rawBody, array $headers, ?array $secrets = null, ?int $now = null): bool
{
    $id  = (string) ($headers['svix-id'] ?? '');
    $ts  = (string) ($headers['svix-timestamp'] ?? '');
    $sig = (string) ($headers['svix-signature'] ?? '');
    if ($id === '' || $ts === '' || $sig === '' || !ctype_digit($ts)) {
        return false;
    }
    if (abs(($now ?? time()) - (int) $ts) > SD_STITCH_WEBHOOK_TOLERANCE) {
        return false;
    }
    $signed = $id . '.' . $ts . '.' . $rawBody;
    foreach ($secrets ?? sdStitchWebhookSecrets() as $secret) {
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        if ($key === false || $key === '') {
            continue;
        }
        $expected = base64_encode(hash_hmac('sha256', $signed, $key, true));
        foreach (preg_split('/\s+/', trim($sig)) as $part) {
            [$ver, $val] = array_pad(explode(',', $part, 2), 2, '');
            if ($ver === 'v1' && hash_equals($expected, $val)) {
                return true;
            }
        }
    }
    return false;
}

/** Signs a body the way Svix does (used by the local stand-in and the tests). */
function sdStitchSignWebhook(string $rawBody, string $secret, string $id, int $ts): string
{
    $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret);
    return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $ts . '.' . $rawBody, (string) $key, true));
}

/** The URL Stitch posts webhooks to. */
function sdStitchWebhookUrl(): string
{
    return rtrim(SITE_URL, '/') . '/api/billing/stitch-webhook';
}

/**
 * One-time set-up (superadmin, Admin → Stitch → "Connect to Stitch"): registers the webhook address (keeping the signing
 * secret Stitch returns) and the return address customers come back to. Safe to press again.
 *
 * @return array{0:bool,1:string}
 */
function sdStitchConnect(int $actorId): array
{
    if (!sdStitchOn()) {
        return [false, 'Set up Stitch and run database update 0043 first.'];
    }
    $notes = [];
    $ok    = true;
    $pdo   = Database::getInstance();

    // 1. Webhook. Stitch returns the signing secret once; 409 = this address is already registered.
    [$wok, $res, $code] = sdStitchApi('payments', 'POST', '/api/v1/webhook', ['url' => sdStitchWebhookUrl()]);
    if ($wok && !empty($res['secret'])) {
        $pdo->prepare("UPDATE stitch_webhooks SET active = 0 WHERE url = ?")->execute([sdStitchWebhookUrl()]);
        $pdo->prepare("INSERT INTO stitch_webhooks (stitch_webhook_id, url, filter_types, secret, active, created_by, created_at)
                       VALUES ('', ?, 'payment.paid', ?, 1, ?, NOW())")
            ->execute([sdStitchWebhookUrl(), (string) $res['secret'], $actorId]);
        $notes[] = 'Webhook registered and its signing secret saved.';
    } elseif ($code === 409) {
        if (sdStitchWebhookSecrets()) {
            $notes[] = 'Webhook was already registered.';
        } else {
            $ok = false;
            $notes[] = 'The webhook address is already registered at Stitch (perhaps from Stitch’s dashboard), so Stitch won’t show its signing secret again. '
                     . 'Copy the secret (starts with whsec_) from the Stitch dashboard into includes/stitch.config.php as STITCH_WEBHOOK_SECRET.';
        }
    } else {
        $ok = false;
        $notes[] = 'Webhook not registered: ' . $res;
    }

    // 2. Return address (max 5 per account; registered once).
    [$rok, $list] = sdStitchApi('payments', 'GET', '/api/v1/redirect-urls');
    $have = $rok ? array_map('strval', (array) ($list['redirectUrls'] ?? [])) : [];
    if ($rok && in_array(sdStitchReturnUrl(), $have, true)) {
        $notes[] = 'Return address was already registered.';
    } else {
        [$aok, $ares] = sdStitchApi('payments', 'POST', '/api/v1/redirect-urls', ['redirectUrl' => sdStitchReturnUrl()]);
        if ($aok) {
            $notes[] = 'Return address registered.';
        } else {
            $ok = false;
            $notes[] = 'Return address not registered: ' . $ares . (count($have) >= 5 ? ' (Stitch allows 5; remove an old one in the Stitch dashboard.)' : '');
        }
    }
    writeAuditLog('stitch.connected', 'platform', 0, null, ['webhook' => sdStitchWebhookUrl(), 'return' => sdStitchReturnUrl(), 'ok' => $ok], $actorId);
    return [$ok, implode(' ', $notes)];
}

// ── Connection check (Admin → Stitch) ────────────────────────

/**
 * Checks the network, each job's token and the read-only calls SalesDesk relies on. Rows of [job, item, ok, detail].
 * Nothing is created or charged.
 */
function sdStitchCheckConnection(): array
{
    $rows = [];
    if (!sdStitchConfigured()) {
        return [['setup', 'Settings', false, 'includes/stitch.config.php is missing or incomplete.']];
    }
    $rows[] = ['setup', 'Client', true, sdStitchClientId() . ' (' . (sdStitchTestMode() ? 'test' : 'live') . ', Stitch Express)'];
    $rows[] = sdStitchNetworkCheck();

    [$ok, $msg] = sdStitchToken('payments', true);
    $rows[] = ['payments', 'Sign in (client_paymentrequest)', $ok, $ok ? 'Granted' : $msg];
    if ($ok) {
        [$rok, $r] = sdStitchApi('payments', 'GET', '/api/v1/payment-links?limit=1');
        $rows[] = ['payments', 'Payment links', $rok, $rok ? 'Readable. Top-ups and invoices can be paid online.' : $r];
        [$uok, $u] = sdStitchApi('payments', 'GET', '/api/v1/redirect-urls');
        $urls = $uok ? array_map('strval', (array) ($u['redirectUrls'] ?? [])) : [];
        $has  = in_array(sdStitchReturnUrl(), $urls, true);
        $rows[] = ['payments', 'Return address', $uok && $has, !$uok ? $u
            : ($has ? sdStitchReturnUrl() . ' is registered.' : 'Not registered yet: press “Connect to Stitch”.' . ($urls ? ' Registered now: ' . implode(', ', $urls) : ''))];
        $secrets = sdStitchWebhookSecrets();
        $rows[] = ['payments', 'Webhook signing secret', (bool) $secrets, $secrets ? 'Saved. Payments are confirmed the moment they’re made.'
            : 'None yet: press “Connect to Stitch” (or paste the dashboard’s secret into stitch.config.php as STITCH_WEBHOOK_SECRET).'];
        [$bok, $b] = sdStitchApi('payments', 'GET', '/api/v1/account/bank-details');
        $bd = $bok ? (array) ($b['bankDetails'] ?? $b) : [];
        $acct = (string) ($bd['accountNumber'] ?? '');
        $rows[] = ['payments', 'Withdrawals go to', $bok, $bok
            ? trim((string) ($bd['name'] ?? '') . ' ' . (string) ($bd['bankId'] ?? '')) . ($acct !== '' ? ' · account ending ' . substr($acct, -4) : '') . ' (SalesDesk’s own account; Express can’t pay brokers)'
            : $b];
    }

    [$sok, $smsg] = sdStitchToken('subscriptions', true);
    $rows[] = ['subscriptions', 'Sign in (client_recurringpaymentconsentrequest)', $sok, $sok ? 'Granted' : $smsg . ' Ask Stitch to enable card subscriptions (recurring payments) for your account.'];
    if ($sok) {
        [$lok, $l] = sdStitchApi('subscriptions', 'GET', '/api/v1/subscriptions?limit=1');
        $rows[] = ['subscriptions', 'Card subscriptions', $lok, $lok ? 'Readable.' . (sdStitchSubscriptionsEnabled() ? ' New monthly sign-ups use Stitch.'
            : ' To move new monthly sign-ups to Stitch, add define(\'STITCH_SUBSCRIPTIONS\', true); to stitch.config.php.') : $l];
    }
    return $rows;
}

/**
 * Can this server reach Stitch at all? An unauthenticated call should get Stitch's own "not signed in" answer. If it
 * doesn't, the problem is the network (the host's outbound firewall, or something in between), not the keys.
 */
function sdStitchNetworkCheck(): array
{
    [$code, $body, $err, $hdrs] = sdStitchHttp(sdStitchApiBase() . '/api/v1/fees', ['Accept: application/json'], null);
    $ip = '';
    [$c2, $b2] = sdStitchHttp('https://api.ipify.org', [], null);
    if ($c2 === 200 && filter_var(trim($b2), FILTER_VALIDATE_IP)) {
        $ip = ' This server’s internet address is ' . trim($b2) . '.';
    }
    if ($body === '' && $err !== '') {
        return ['network', 'Reaching Stitch', false, 'This server can’t connect to Stitch (' . $err . '). Ask your host to allow outgoing HTTPS to express.stitch.money.' . $ip];
    }
    if (in_array($code, [200, 401, 403], true) && is_array(json_decode($body, true))) {
        return ['network', 'Reaching Stitch', true, 'Stitch Express answers from this server.' . $ip];
    }
    if ($code === 401 || $code === 403) {
        return ['network', 'Reaching Stitch', true, 'Stitch Express answers from this server (HTTP ' . $code . ' without signing in, as expected).' . $ip];
    }
    return ['network', 'Reaching Stitch', false, 'Unexpected answer: ' . sdStitchExplainRefusal($code, $body, $hdrs) . '.' . $ip];
}

// ── Events log ───────────────────────────────────────────────

/**
 * Logs a webhook. Returns the event row id, or null if this Svix message was already handled (Svix retries until it
 * gets a 2xx, so repeats are normal).
 */
function sdStitchLogEvent(string $svixId, string $type, string $resourceId, string $payload): ?int
{
    $pdo = Database::getInstance();
    if ($svixId !== '') {
        $st = $pdo->prepare("SELECT id, outcome FROM stitch_events WHERE svix_id = ?");
        $st->execute([$svixId]);
        if (($r = $st->fetch()) && $r['outcome'] !== null && !str_starts_with((string) $r['outcome'], 'error')) {
            return null;
        }
        if ($r) {
            return (int) $r['id'];
        }
    }
    $pdo->prepare("INSERT INTO stitch_events (svix_id, event_type, resource_id, payload, received_at) VALUES (?, ?, ?, ?, NOW())")
        ->execute([$svixId !== '' ? mb_substr($svixId, 0, 80) : null, mb_substr($type, 0, 60), mb_substr($resourceId, 0, 120), mb_substr($payload, 0, 60000)]);
    return (int) $pdo->lastInsertId();
}

function sdStitchEventOutcome(int $eventId, string $outcome): void
{
    Database::getInstance()->prepare("UPDATE stitch_events SET outcome = ?, processed_at = NOW() WHERE id = ?")
        ->execute([mb_substr($outcome, 0, 160), $eventId]);
}

/** Latest webhooks (Admin → Stitch). */
function sdStitchRecentEvents(int $limit = 30): array
{
    if (!sdStitchReady()) {
        return [];
    }
    return Database::getInstance()->query("SELECT id, event_type, resource_id, outcome, received_at FROM stitch_events ORDER BY id DESC LIMIT " . max(1, min(200, $limit)))->fetchAll();
}

/**
 * A request Stitch refused (a subscription or payment link that couldn't be started). Shown in Admin → Stitch with
 * Stitch's own reason, so a refusal can be fixed without digging in the server's error log. $sent: what was asked for,
 * without names or email addresses (POPIA).
 */
function sdStitchLogProblem(string $what, string $ref, string $why, array $sent = []): void
{
    if (!sdStitchReady()) {
        return;
    }
    try {
        Database::getInstance()->prepare("INSERT INTO stitch_events (svix_id, event_type, resource_id, payload, outcome, received_at, processed_at)
                                          VALUES (NULL, ?, ?, ?, ?, NOW(), NOW())")
            ->execute(['refused: ' . mb_substr($what, 0, 50), mb_substr($ref, 0, 120),
                       json_encode(['reason' => $why, 'sent' => $sent], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                       'error: ' . mb_substr($why, 0, 150)]);
    } catch (Throwable) {
    }
}

/** What a customer sees when Stitch refuses; a superadmin also sees Stitch's reason. */
function sdStitchRefusalMessage(string $sorry, string $why): string
{
    $su = function_exists('isSuperadmin') ? isSuperadmin() : false;
    return $su ? $sorry . ' (Superadmin only: Stitch said ' . $why . '. Also in Admin → Stitch.)' : $sorry;
}

function sdStitchNotifySuperadmins(string $title, string $body, string $link): void
{
    try {
        $pdo = Database::getInstance();
        $ids = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active' AND is_superadmin = 1")->fetchAll(PDO::FETCH_COLUMN);
        $ins = $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'stitch', ?, ?, ?, NOW())");
        foreach ($ids as $uid) {
            $ins->execute([(int) $uid, $title, $body, json_encode(['link' => $link])]);
        }
    } catch (Throwable) {
    }
}
