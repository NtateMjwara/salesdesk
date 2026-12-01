<?php
/**
 * SalesDesk — Stitch: the connection (payments, 0043).
 * Spec: docs/decisions/payments-stitch.md.
 *
 * Stitch (stitch.money) replaces PayFast across the platform (Sfiso, 1 Dec 2026):
 *   - Monthly plans (broker Pro / Elite, Business Pro): Stitch Subscriptions (debit order or card, collected by
 *     Stitch every month)                                                     → includes/stitch_billing.php
 *   - Push credit top-ups, Enterprise invoices, commission invoices: paid online by Pay by Bank (or card, where the
 *     client has it), EFT still accepted                                      → includes/stitch_payments.php
 *   - Broker payouts (commission, push fees): Stitch disbursements, sent when a superadmin presses Pay (four-eyes,
 *     step-up and the bank-encryption gate unchanged); manual EFT stays as a backup → includes/stitch_payouts.php
 *   - Customers already on PayFast stay there until their subscription ends (includes/billing.php keeps handling them).
 *
 * This file: settings, client tokens (OAuth client credentials, cached), the GraphQL call, Svix webhook signatures,
 * and the schema check behind Admin → Stitch → "Check connection".
 *
 * API facts (docs.stitch.money, Dec 2026): token at https://secure.stitch.money/connect/token (form post,
 * grant_type=client_credentials, client_id, client_secret, scope, audience = the token URL); one GraphQL endpoint,
 * https://api.stitch.money/graphql, for test and live clients; webhooks are signed by Svix (svix-id, svix-timestamp,
 * svix-signature; HMAC-SHA256 over "id.timestamp.body" with the base64 key after "whsec_").
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_STITCH_TOKEN_URL = 'https://secure.stitch.money/connect/token';
const SD_STITCH_API_URL   = 'https://api.stitch.money/graphql';
const SD_STITCH_TIMEOUT   = 25;
const SD_STITCH_WEBHOOK_TOLERANCE = 600;   // seconds a webhook's timestamp may be off (replay guard)

/** The scopes SalesDesk asks for, by job. A token is fetched per job, so one missing product doesn't block the rest. */
const SD_STITCH_SCOPES = [
    'payments'      => 'client_paymentrequest',
    'payouts'       => 'client_disbursement',
    'webhooks'      => 'client_webhook_manage',
    'subscriptions' => 'subscription:plan subscription:collection',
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

/** Endpoints. Local testing can point them at a stand-in (test mode only; ignored live). */
function sdStitchTokenUrl(): string
{
    sdStitchLoadConfig();
    return sdStitchTestMode() && defined('STITCH_TEST_TOKEN_URL') ? (string) STITCH_TEST_TOKEN_URL : SD_STITCH_TOKEN_URL;
}

function sdStitchApiUrl(): string
{
    sdStitchLoadConfig();
    return sdStitchTestMode() && defined('STITCH_TEST_API_URL') ? (string) STITCH_TEST_API_URL : SD_STITCH_API_URL;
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

/** "R1 234.50" → the MoneyInput Stitch wants. */
function sdStitchMoney(int $cents): array
{
    return ['quantity' => round($cents / 100, 2), 'currency' => 'ZAR'];
}

/** Cents from a Stitch amount: a MoneyInput-like array ({quantity}) or a plain rand number. Null if unreadable. */
function sdStitchCents(mixed $amount): ?int
{
    if (is_array($amount) && isset($amount['quantity']) && is_numeric($amount['quantity'])) {
        return (int) round(((float) $amount['quantity']) * 100);
    }
    if (is_numeric($amount)) {
        return (int) round(((float) $amount) * 100);
    }
    return null;
}

// ── HTTP ─────────────────────────────────────────────────────

/**
 * $body null = GET. Response headers (lower-case names) come back as the 4th item.
 * @return array{0:int,1:string,2:string,3:array} [http code, body, curl error, headers]
 */
function sdStitchHttp(string $url, array $headers, ?string $body): array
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
    $res  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return [$code, $res === false ? '' : (string) $res, $err, $resp];
}

/**
 * What a refusal actually was: Stitch's own error, or a page from something in between (a firewall, Cloudflare,
 * the host's proxy). Never includes anything we sent.
 */
function sdStitchExplainRefusal(int $code, string $body, array $headers, bool $pointToNetworkCheck = true): string
{
    $data = json_decode($body, true);
    if (is_array($data) && (isset($data['error']) || isset($data['error_description']))) {
        $err = (string) ($data['error'] ?? '');
        $why = trim($err . ' ' . (string) ($data['error_description'] ?? ''));
        $hint = match ($err) {
            'invalid_client'      => ' (the client ID or secret is wrong, or the secret has expired)',
            'invalid_scope'       => ' (this product isn’t switched on for your client)',
            'unauthorized_client' => ' (your client isn’t allowed to sign in with a secret; ask Stitch to enable client-secret auth)',
            default               => '',
        };
        return 'HTTP ' . $code . ': ' . mb_substr($why, 0, 160) . $hint;
    }
    $server = (string) ($headers['server'] ?? '');
    $via    = isset($headers['cf-ray']) ? 'Cloudflare' : ($server !== '' ? $server : 'unknown');
    $text   = trim(preg_replace('/\s+/', ' ', strip_tags(str_replace("<", " <", $body))));
    return 'HTTP ' . $code . ' from ' . $via . ($text !== '' ? ': “' . mb_substr($text, 0, 140) . '”' : ' (empty reply)')
        . ($code === 403 ? '. Not Stitch’s usual sign-in error: something between this server and Stitch blocked the request' . ($pointToNetworkCheck ? ' (see “Reaching Stitch” above)' : '') : '');
}

/**
 * A client token for one job (SD_STITCH_SCOPES key), cached until a minute before it expires.
 *
 * @return array{0:bool,1:string} [ok, token or error]
 */
function sdStitchToken(string $job): array
{
    if (!sdStitchConfigured()) {
        return [false, 'Stitch isn’t set up (includes/stitch.config.php).'];
    }
    $scope = SD_STITCH_SCOPES[$job] ?? $job;
    $key   = substr(hash('sha256', sdStitchClientId() . '|' . $scope), 0, 64);
    $pdo   = Database::getInstance();
    if (sdStitchReady()) {
        $st = $pdo->prepare("SELECT access_token FROM stitch_tokens WHERE scope_key = ? AND expires_at > NOW() + INTERVAL 60 SECOND");
        $st->execute([$key]);
        if ($t = $st->fetchColumn()) {
            return [true, (string) $t];
        }
    }
    [$code, $body, $err, $hdrs] = sdStitchHttp(sdStitchTokenUrl(), ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query([
        'grant_type'    => 'client_credentials',
        'client_id'     => sdStitchClientId(),
        'client_secret' => sdStitchClientSecret(),
        'scope'         => $scope,
        'audience'      => SD_STITCH_TOKEN_URL,
    ]));
    if ($body === '') {
        return [false, 'Couldn’t reach Stitch (' . ($err ?: 'no response') . ').'];
    }
    $data = json_decode($body, true);
    if ($code !== 200 || !is_array($data) || empty($data['access_token'])) {
        $why = sdStitchExplainRefusal($code, $body, $hdrs);
        error_log('[SalesDesk Stitch] token for ' . $job . ' refused: ' . $why);
        return [false, 'Refused: ' . $why];
    }
    if (sdStitchReady()) {
        $ttl = max(120, (int) ($data['expires_in'] ?? 3600));
        $pdo->prepare("INSERT INTO stitch_tokens (scope_key, access_token, expires_at) VALUES (?, ?, NOW() + INTERVAL ? SECOND)
                       ON DUPLICATE KEY UPDATE access_token = VALUES(access_token), expires_at = VALUES(expires_at)")
            ->execute([$key, (string) $data['access_token'], $ttl]);
    }
    return [true, (string) $data['access_token']];
}

/**
 * Run a GraphQL operation with a token for $job.
 *
 * @return array{0:bool,1:array|string} [ok, data or a readable error]
 */
function sdStitchGql(string $job, string $query, array $variables = []): array
{
    [$ok, $token] = sdStitchToken($job);
    if (!$ok) {
        return [false, $token];
    }
    $payload = json_encode(['query' => $query, 'variables' => (object) $variables], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    [$code, $body, $err] = sdStitchHttp(sdStitchApiUrl(), ['Content-Type: application/json', 'Authorization: Bearer ' . $token], (string) $payload);
    if ($body === '') {
        return [false, 'Couldn’t reach Stitch (' . ($err ?: 'no response') . ').'];
    }
    $res = json_decode($body, true);
    if (!is_array($res)) {
        return [false, 'Stitch sent something unreadable (HTTP ' . $code . ').'];
    }
    if (!empty($res['errors'])) {
        $msgs = [];
        foreach ((array) $res['errors'] as $e) {
            $msgs[] = (string) ($e['message'] ?? 'error') . (isset($e['extensions']['code']) ? ' [' . $e['extensions']['code'] . ']' : '');
        }
        if ($code === 401) {
            Database::getInstance()->exec("DELETE FROM stitch_tokens");   // stale token: fetch a new one next time
        }
        error_log('[SalesDesk Stitch] ' . $job . ': ' . mb_substr(implode('; ', $msgs), 0, 400));
        return [false, 'Stitch said: ' . mb_substr(implode('; ', $msgs), 0, 300)];
    }
    return [true, (array) ($res['data'] ?? [])];
}

// ── Webhooks (Svix signatures) ───────────────────────────────

/** Every webhook signing secret we accept: the config one, then those saved by "Connect webhooks". */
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
 * True when the Svix headers prove Stitch sent $rawBody (any accepted secret, timestamp within tolerance).
 * $headers: lower-case header names.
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

/** Event types SalesDesk subscribes to. */
const SD_STITCH_WEBHOOK_TYPES = ['payment', 'disbursement', 'transaction', 'collection', 'payment-consent-request'];

/** Register our webhook URL with Stitch and keep the signing secret (superadmin, Admin → Stitch). */
function sdStitchConnectWebhooks(int $actorId): array
{
    if (!sdStitchOn()) {
        return [false, 'Set up Stitch and run database update 0043 first.'];
    }
    [$ok, $res] = sdStitchGql('webhooks', 'mutation AddWebhook($url: URL!, $filterTypes: [String!]) {
        clientWebhookAdd(input: { url: $url, filterTypes: $filterTypes }) { id url secret filterTypes }
    }', ['url' => sdStitchWebhookUrl(), 'filterTypes' => SD_STITCH_WEBHOOK_TYPES]);
    if (!$ok) {
        return [false, 'Stitch didn’t add the webhook. ' . $res];
    }
    $w = (array) ($res['clientWebhookAdd'] ?? []);
    $secret = (string) ($w['secret'] ?? '');
    Database::getInstance()->prepare("INSERT INTO stitch_webhooks (stitch_webhook_id, url, filter_types, secret, active, created_by, created_at)
                                      VALUES (?, ?, ?, ?, 1, ?, NOW())")
        ->execute([mb_substr((string) ($w['id'] ?? ''), 0, 120), sdStitchWebhookUrl(), implode(',', SD_STITCH_WEBHOOK_TYPES), $secret, $actorId]);
    writeAuditLog('stitch.webhook_added', 'platform', 0, null, ['url' => sdStitchWebhookUrl(), 'id' => $w['id'] ?? null, 'secret_saved' => $secret !== ''], $actorId);
    return $secret !== ''
        ? [true, 'Webhooks connected. Stitch will tell SalesDesk about every payment, collection and payout.']
        : [false, 'Stitch added the webhook but sent no signing secret. Copy it from Stitch’s webhook dashboard into includes/stitch.config.php as STITCH_WEBHOOK_SECRET.'];
}

// ── Connection check (Admin → Stitch) ────────────────────────

/**
 * Every Stitch operation SalesDesk calls, and the input type / enum names it relies on. The connection check looks
 * each one up in Stitch's live schema, so a renamed operation shows up before anyone pays.
 * Subscriptions: Stitch's public docs describe the fields but not the operation names; those three are best
 * guesses until the check confirms them (docs/decisions/payments-stitch.md, open item 1).
 */
const SD_STITCH_EXPECTED = [
    'payments' => [
        'mutations' => ['clientPaymentInitiationRequestCreate', 'clientPaymentInitiationRequestCancel'],
        'types'     => ['MoneyInput', 'PayerInformationInput', 'PaymentInitiationRequest'],
    ],
    'payouts' => [
        'mutations' => ['clientDisbursementCreate'],
        'types'     => ['DisbursementType', 'DisbursementBankBeneficiaryBankId', 'AccountType', 'DisbursementCreateRecipientAccountHolderDetailsInput'],
    ],
    'webhooks' => [
        'mutations' => ['clientWebhookAdd'],
        'types'     => [],
    ],
    'subscriptions' => [
        'mutations' => ['clientSubscriptionPlanCreate', 'clientSubscriptionCollectionCreate', 'clientSubscriptionCollectionCancel'],
        'types'     => ['SubscriptionPlanCreateInput', 'SubscriptionCollectionCreateInput', 'SubscriptionCollectionCancelInput'],
    ],
];

/**
 * Checks each job's token and the schema. Returns rows of [job, item, ok, detail].
 */
function sdStitchCheckConnection(): array
{
    $rows = [];
    if (!sdStitchConfigured()) {
        return [['setup', 'Settings', false, 'includes/stitch.config.php is missing or incomplete.']];
    }
    $rows[] = ['setup', 'Client', true, sdStitchClientId() . ' (' . (sdStitchTestMode() ? 'test' : 'live') . ')'];
    $rows[] = sdStitchNetworkCheck();
    $mutations = null;
    $schemaJob = null;
    foreach (array_keys(SD_STITCH_SCOPES) as $job) {
        [$ok, $msg] = sdStitchToken($job);
        $rows[] = [$job, 'Token (' . SD_STITCH_SCOPES[$job] . ')', $ok, $ok ? 'Granted' : $msg];
        if ($ok && $mutations === null) {
            [$sok, $schema] = sdStitchGql($job, '{ __schema { mutationType { fields { name args { name type { kind name ofType { kind name ofType { kind name } } } } } } } }');
            if ($sok) {
                $mutations = [];
                foreach ((array) ($schema['__schema']['mutationType']['fields'] ?? []) as $f) {
                    $mutations[(string) $f['name']] = $f;
                }
                $schemaJob = $job;
            }
        }
    }
    if ($mutations === null) {
        $rows[] = ['schema', 'Schema', false, 'Couldn’t read Stitch’s schema with any token, so the operation names can’t be checked.'];
        return $rows;
    }
    foreach (SD_STITCH_EXPECTED as $job => $exp) {
        foreach ($exp['mutations'] as $m) {
            if (isset($mutations[$m])) {
                $args = [];
                foreach ((array) $mutations[$m]['args'] as $a) {
                    $args[] = $a['name'] . ': ' . sdStitchTypeName((array) $a['type']);
                }
                $rows[] = [$job, $m, true, 'Found (' . implode(', ', $args) . ')' . sdStitchInputFields($schemaJob, $mutations[$m])];
            } else {
                $near = array_values(array_filter(array_keys($mutations), static function ($n) use ($m, $job): bool {
                    $needle = match ($job) { 'subscriptions' => 'ubscription', 'payouts' => 'isbursement', 'payments' => 'aymentInitiation', default => 'ebhook' };
                    return stripos($n, $needle) !== false;
                }));
                $rows[] = [$job, $m, false, 'Not in Stitch’s schema.' . ($near ? ' Similar: ' . implode(', ', array_slice($near, 0, 12)) : ' Nothing similar: this product may not be switched on for your client.')];
            }
        }
        foreach ($exp['types'] as $t) {
            [$tok, $tt] = sdStitchGql($schemaJob, 'query T($n: String!) { __type(name: $n) { name kind enumValues { name } inputFields { name type { kind name ofType { kind name } } } } }', ['n' => $t]);
            $type = $tok ? ($tt['__type'] ?? null) : null;
            if (!$type) {
                $rows[] = [$job, $t, false, 'Type not found.'];
                continue;
            }
            $detail = $type['enumValues'] ? 'Values: ' . implode(', ', array_column((array) $type['enumValues'], 'name'))
                : ($type['inputFields'] ? 'Fields: ' . implode(', ', array_map(static fn($f) => $f['name'] . ': ' . sdStitchTypeName((array) $f['type']), (array) $type['inputFields'])) : 'Found');
            if ($t === 'DisbursementBankBeneficiaryBankId') {
                $missing = array_diff(array_unique(array_values(SD_STITCH_BANK_IDS)), array_column((array) $type['enumValues'], 'name'));
                $detail .= $missing ? ' · NOT ACCEPTED by Stitch: ' . implode(', ', $missing) : ' · every bank SalesDesk offers matches';
                $rows[] = [$job, $t, !$missing, $detail];
                continue;
            }
            $rows[] = [$job, $t, true, $detail];
        }
    }
    return $rows;
}

/**
 * Can this server reach Stitch at all? Reads Stitch's public sign-in settings (no credentials sent). If this fails too,
 * the problem is the network (the host's outbound firewall, or Stitch's edge blocking this server), not the keys.
 */
function sdStitchNetworkCheck(): array
{
    $url = preg_replace('#/connect/token$#', '/.well-known/openid-configuration', sdStitchTokenUrl());
    [$code, $body, $err, $hdrs] = sdStitchHttp((string) $url, ['Accept: application/json'], null);
    $ip = '';
    [$c2, $b2] = sdStitchHttp('https://api.ipify.org', [], null);
    if ($c2 === 200 && filter_var(trim($b2), FILTER_VALIDATE_IP)) {
        $ip = ' This server’s internet address is ' . trim($b2) . ' (give it to Stitch if they need to allow it).';
    }
    if ($body === '' && $err !== '') {
        return ['network', 'Reaching Stitch', false, 'This server can’t connect to Stitch (' . $err . '). Ask your host to allow outgoing HTTPS to secure.stitch.money and api.stitch.money.' . $ip];
    }
    $data = json_decode($body, true);
    if ($code === 200 && is_array($data) && !empty($data['token_endpoint'])) {
        return ['network', 'Reaching Stitch', true, 'Stitch’s sign-in service answers from this server.' . $ip];
    }
    return ['network', 'Reaching Stitch', false, 'Stitch’s public sign-in page didn’t load: ' . sdStitchExplainRefusal($code, $body, $hdrs, false) . '.' . $ip];
}

function sdStitchTypeName(array $t): string
{
    if (($t['kind'] ?? '') === 'NON_NULL') {
        return sdStitchTypeName((array) ($t['ofType'] ?? [])) . '!';
    }
    if (($t['kind'] ?? '') === 'LIST') {
        return '[' . sdStitchTypeName((array) ($t['ofType'] ?? [])) . ']';
    }
    return (string) ($t['name'] ?? '?');
}

/** For a mutation whose single argument is an input object: " · input fields: …". */
function sdStitchInputFields(string $job, array $mutation): string
{
    $arg = $mutation['args'][0]['type'] ?? null;
    while (is_array($arg) && in_array($arg['kind'] ?? '', ['NON_NULL', 'LIST'], true)) {
        $arg = $arg['ofType'] ?? null;
    }
    if (!is_array($arg) || ($arg['kind'] ?? '') !== 'INPUT_OBJECT' || empty($arg['name'])) {
        return '';
    }
    [$ok, $tt] = sdStitchGql($job, 'query T($n: String!) { __type(name: $n) { inputFields { name type { kind name ofType { kind name ofType { kind name } } } } } }', ['n' => $arg['name']]);
    if (!$ok || empty($tt['__type']['inputFields'])) {
        return '';
    }
    return ' · ' . $arg['name'] . ' { ' . implode(', ', array_map(static fn($f) => $f['name'] . ': ' . sdStitchTypeName((array) $f['type']), (array) $tt['__type']['inputFields'])) . ' }';
}

// ── Banks ────────────────────────────────────────────────────

/**
 * The banks on the broker Earnings form → Stitch's bankId for disbursements. Confirmed by the connection check
 * (DisbursementBankBeneficiaryBankId); "Other" can't be paid by Stitch (pay by EFT instead).
 */
const SD_STITCH_BANK_IDS = [
    'ABSA'                      => 'absa',
    'Capitec Bank'              => 'capitec',
    'First National Bank (FNB)' => 'fnb',
    'Nedbank'                   => 'nedbank',
    'Standard Bank'             => 'standard_bank',
    'African Bank'              => 'african_bank',
    'Bidvest Bank'              => 'bidvest',
    'Discovery Bank'            => 'discovery_bank',
    'Grindrod Bank'             => 'grindrod_bank',
    'Investec'                  => 'investec',
    'Mercantile Bank'           => 'mercantile',
    'Old Mutual Finance'        => 'old_mutual',
    'SA Home Loans'             => 'sa_home_loans',
    'TymeBank'                  => 'tymebank',
    'Ubank'                     => 'ubank',
];

function sdStitchBankId(string $bankName): ?string
{
    return SD_STITCH_BANK_IDS[$bankName] ?? null;
}

/** Our account types → Stitch's (cheque and transmission accounts are "current" accounts). */
function sdStitchAccountType(string $type): string
{
    return $type === 'savings' ? 'savings' : 'current';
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

/** Every string value and key in a decoded payload, flattened (webhook shapes vary by product). */
function sdStitchFlatten(mixed $data, string $prefix = ''): array
{
    $out = [];
    if (is_array($data)) {
        foreach ($data as $k => $v) {
            $path = $prefix === '' ? (string) $k : $prefix . '.' . $k;
            if (is_array($v)) {
                $out += sdStitchFlatten($v, $path);
            } elseif (is_scalar($v) || $v === null) {
                $out[$path] = $v;
            }
        }
    }
    return $out;
}

/** First value in a flattened payload whose key ends with one of $names. */
function sdStitchPick(array $flat, array $names): ?string
{
    foreach ($names as $n) {
        foreach ($flat as $path => $v) {
            $leaf = substr((string) $path, (int) strrpos('.' . $path, '.'));
            if (strcasecmp($leaf, $n) === 0 && $v !== null && $v !== '') {
                return (string) $v;
            }
        }
    }
    return null;
}

/** Does any value (e.g. a __typename) in the payload equal one of $states? Returns the first match. */
function sdStitchState(array $flat, array $states): ?string
{
    foreach ($flat as $v) {
        if (is_string($v) && in_array($v, $states, true)) {
            return $v;
        }
    }
    return null;
}
