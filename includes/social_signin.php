<?php
/**
 * SalesDesk — brokers sign in to their social accounts (new pricing, phase 9, 0056).
 * Spec: docs/decisions/pricing-model.md §"Phase 9 as built".
 *
 * On Your tier (/app/broker/reach) a broker presses "Sign in with YouTube" (or TikTok, X, Facebook, Instagram). The
 * platform asks them to allow SalesDesk to read their public profile; SalesDesk then reads the account's id, handle and
 * follower count straight from the platform and records the account as verified (verify_method 'signin'). No admin
 * check is needed, and one platform account can count for one broker only.
 *
 * Nothing else is kept: the access token is used once, in the same request, and thrown away. A signed-in account comes
 * up for its 90-day check like any other (includes/reach.php); the broker is asked to sign in again, which refreshes
 * the count at once. LinkedIn has no follower count for people in its API, so LinkedIn stays on admin checks.
 *
 * Each platform needs a SalesDesk app registered with it (client id and secret in includes/social.config.php, from
 * includes/social.config.example.php) and, for most, the platform's app review. A platform without an app shows no
 * sign-in button; brokers add a link for SalesDesk to check, as before.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/reach.php';

/** A sign-in started more than this long ago is refused (the broker starts again). */
const SD_SOCIAL_STATE_TTL = 900;
const SD_SOCIAL_SESSION   = 'sd_social_signin';
const SD_SOCIAL_CALLBACK  = '/app/broker/social-callback';

/**
 * The platforms brokers can sign in to. 'id_param': what the platform calls the client id. 'pkce': send a PKCE
 * challenge. 'basic': the token call authenticates with HTTP Basic (client id:secret) instead of form fields.
 */
const SD_SOCIAL_PROVIDERS = [
    'youtube' => [
        'label' => 'YouTube', 'unit' => 'subscribers',
        'auth'  => 'https://accounts.google.com/o/oauth2/v2/auth',
        'token' => 'https://oauth2.googleapis.com/token',
        'api'   => 'https://www.googleapis.com',
        'scope' => 'https://www.googleapis.com/auth/youtube.readonly',
        'id_param' => 'client_id', 'pkce' => true, 'basic' => false,
        'console' => 'Google Cloud console: a project with the YouTube Data API v3, an OAuth client of type “Web application”, and the consent screen verified by Google for the youtube.readonly scope.',
    ],
    'tiktok' => [
        'label' => 'TikTok', 'unit' => 'followers',
        'auth'  => 'https://www.tiktok.com/v2/auth/authorize/',
        'token' => 'https://open.tiktokapis.com/v2/oauth/token/',
        'api'   => 'https://open.tiktokapis.com',
        'scope' => 'user.info.basic,user.info.profile,user.info.stats',
        'id_param' => 'client_key', 'pkce' => false, 'basic' => false,
        'console' => 'TikTok for Developers: an app with Login Kit for web and the user.info.profile and user.info.stats scopes (approved in TikTok’s app review). The client key goes in the client id.',
    ],
    'x' => [
        'label' => 'X (Twitter)', 'unit' => 'followers',
        'auth'  => 'https://x.com/i/oauth2/authorize',
        'token' => 'https://api.x.com/2/oauth2/token',
        'api'   => 'https://api.x.com',
        'scope' => 'users.read tweet.read',
        'id_param' => 'client_id', 'pkce' => true, 'basic' => true,
        'console' => 'X developer portal: a project and app with OAuth 2.0 switched on, type “Web App” (confidential client), and API access that includes reading your own user (GET /2/users/me).',
    ],
    'facebook' => [
        'label' => 'Facebook', 'unit' => 'followers',
        'auth'  => 'https://www.facebook.com/v21.0/dialog/oauth',
        'token' => 'https://graph.facebook.com/v21.0/oauth/access_token',
        'api'   => 'https://graph.facebook.com',
        'scope' => 'pages_show_list,pages_read_engagement',
        'id_param' => 'client_id', 'pkce' => false, 'basic' => false,
        'console' => 'Meta for Developers: a Business app with Facebook Login for Business, and the pages_show_list and pages_read_engagement permissions approved in Meta’s app review (business verification needed). Reads a Facebook Page the broker manages; a personal profile has no follower count in Meta’s API.',
    ],
    'instagram' => [
        'label' => 'Instagram', 'unit' => 'followers',
        'auth'  => 'https://www.instagram.com/oauth/authorize',
        'token' => 'https://api.instagram.com/oauth/access_token',
        'api'   => 'https://graph.instagram.com',
        'scope' => 'instagram_business_basic',
        'id_param' => 'client_id', 'pkce' => false, 'basic' => false,
        'console' => 'Meta for Developers: the same Business app with “Instagram API with Instagram login” and the instagram_business_basic permission approved in app review. Works for professional (business or creator) accounts; a personal Instagram account has no follower count in the API.',
    ],
];


// ============================================================
// SET-UP
// ============================================================

/** Has 0056 run? */
function sdSocialReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdReachReady() && sdSchemaHas('broker_social_accounts', 'verify_method') && sdSchemaHas('broker_social_accounts', 'platform_user_id');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

function sdSocialLoadConfig(): void
{
    static $loaded = false;
    if (!$loaded) {
        $loaded = true;
        if (is_file(__DIR__ . '/social.config.php')) {
            require_once __DIR__ . '/social.config.php';
        }
    }
}

/** A platform app setting: constant SOCIAL_<PLATFORM>_<KEY>, or the environment variable of the same name. */
function sdSocialSetting(string $platform, string $key): string
{
    sdSocialLoadConfig();
    $name = 'SOCIAL_' . strtoupper($platform) . '_' . $key;
    if (defined($name)) {
        return trim((string) constant($name));
    }
    $env = getenv($name);
    return $env === false ? '' : trim((string) $env);
}

/** Has SalesDesk an app with this platform (client id and secret set)? */
function sdSocialConfigured(string $platform): bool
{
    return isset(SD_SOCIAL_PROVIDERS[$platform])
        && sdSocialSetting($platform, 'CLIENT_ID') !== '' && sdSocialSetting($platform, 'CLIENT_SECRET') !== '';
}

/** The platforms a broker can sign in to right now (0056 run and an app set up). @return string[] */
function sdSocialAvailable(): array
{
    if (!sdSocialReady()) {
        return [];
    }
    return array_values(array_filter(array_keys(SD_SOCIAL_PROVIDERS), 'sdSocialConfigured'));
}

/** Where each platform sends the broker back. Register exactly this address with every platform's app. */
function sdSocialRedirectUri(): string
{
    return rtrim((string) (defined('SITE_URL') ? SITE_URL : ''), '/') . SD_SOCIAL_CALLBACK;
}

/**
 * A platform address, normally from SD_SOCIAL_PROVIDERS. SOCIAL_TEST_ENDPOINTS in social.config.php can point a
 * platform at a stand-in server for a local test (['youtube' => ['auth' => …, 'token' => …, 'api' => …]]); never set it
 * on the live site.
 */
function sdSocialEndpoint(string $platform, string $which): string
{
    sdSocialLoadConfig();
    if (defined('SOCIAL_TEST_ENDPOINTS') && is_array(SOCIAL_TEST_ENDPOINTS) && !empty(SOCIAL_TEST_ENDPOINTS[$platform][$which])) {
        return (string) SOCIAL_TEST_ENDPOINTS[$platform][$which];
    }
    return SD_SOCIAL_PROVIDERS[$platform][$which];
}


// ============================================================
// SIGN-IN
// ============================================================

/**
 * Start a sign-in: remember a one-time state (and PKCE verifier) in the session, return the platform's sign-in page.
 *
 * @return array{0:bool,1:string}  [ok, url or message]
 */
function sdSocialStart(int $userId, string $platform): array
{
    if (!in_array($platform, sdSocialAvailable(), true)) {
        return [false, 'Signing in to that platform isn’t available yet. Add a link instead and SalesDesk will check it.'];
    }
    $p     = SD_SOCIAL_PROVIDERS[$platform];
    $state = bin2hex(random_bytes(24));
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $pending  = array_filter((array) ($_SESSION[SD_SOCIAL_SESSION] ?? []), static fn ($s) => (int) ($s['at'] ?? 0) > time() - SD_SOCIAL_STATE_TTL);
    $pending[$state] = ['platform' => $platform, 'user' => $userId, 'verifier' => $verifier, 'at' => time()];
    $_SESSION[SD_SOCIAL_SESSION] = array_slice($pending, -5, null, true);

    $q = [
        $p['id_param']   => sdSocialSetting($platform, 'CLIENT_ID'),
        'redirect_uri'   => sdSocialRedirectUri(),
        'response_type'  => 'code',
        'scope'          => $p['scope'],
        'state'          => $state,
    ];
    if ($p['pkce']) {
        $q['code_challenge']        = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $q['code_challenge_method'] = 'S256';
    }
    if ($platform === 'youtube') {
        $q['prompt'] = 'select_account';   // a broker with several Google accounts picks the one with the channel
    }
    return [true, sdSocialEndpoint($platform, 'auth') . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986)];
}

/**
 * The platform sent the broker back. Checks the one-time state, swaps the code for a token, reads the account and
 * records it. Facebook with several Pages returns 'choose' and keeps the Pages in the session for the broker to pick.
 *
 * @return array{0:string,1:string}  [ 'ok'|'error'|'choose', message ]
 */
function sdSocialCallback(int $userId, array $get): array
{
    $state = is_string($get['state'] ?? null) ? $get['state'] : '';
    $all   = (array) ($_SESSION[SD_SOCIAL_SESSION] ?? []);
    $s     = $state !== '' ? ($all[$state] ?? null) : null;
    if ($s) {
        unset($all[$state]);                       // one use only
        $_SESSION[SD_SOCIAL_SESSION] = $all;
    }
    if (!$s || (int) $s['user'] !== $userId || (int) $s['at'] < time() - SD_SOCIAL_STATE_TTL || !isset(SD_SOCIAL_PROVIDERS[$s['platform']])) {
        return ['error', 'That sign-in had expired or didn’t start here. Please press the sign-in button again.'];
    }
    $platform = (string) $s['platform'];
    $label    = SD_SOCIAL_PROVIDERS[$platform]['label'];
    if (!empty($get['error']) || !is_string($get['code'] ?? null) || $get['code'] === '') {
        $why = is_string($get['error'] ?? null) ? (string) $get['error'] : '';
        return ['error', in_array($why, ['access_denied', 'user_denied', 'user_cancelled'], true) || $why === ''
            ? "You didn’t finish signing in to {$label}, so nothing was changed."
            : "{$label} didn’t let SalesDesk read your account (" . mb_substr($why, 0, 60) . '). Nothing was changed.'];
    }
    if (!sdSocialConfigured($platform)) {
        return ['error', "Signing in to {$label} isn’t available right now. Nothing was changed."];
    }

    [$ok, $token] = sdSocialExchange($platform, (string) $get['code'], (string) $s['verifier']);
    if (!$ok) {
        return ['error', "{$label} didn’t complete the sign-in. Please try again in a few minutes. Nothing was changed."];
    }
    [$ok, $accounts] = sdSocialReadAccounts($platform, $token);
    if (!$ok) {
        return ['error', (string) $accounts];
    }
    if (count($accounts) > 1) {                    // Facebook: the broker picks which Page counts
        $_SESSION[SD_SOCIAL_SESSION . '_choose'] = ['platform' => $platform, 'user' => $userId, 'at' => time(), 'accounts' => $accounts];
        return ['choose', 'Choose the ' . $label . ' Page that’s yours.'];
    }
    [$ok, $msg] = sdSocialRecord($userId, $platform, $accounts[0]);
    return [$ok ? 'ok' : 'error', $msg];
}

/** Pages waiting for the broker to choose one (Facebook with several Pages), or null. */
function sdSocialChoice(int $userId): ?array
{
    $c = $_SESSION[SD_SOCIAL_SESSION . '_choose'] ?? null;
    if (!is_array($c) || (int) ($c['user'] ?? 0) !== $userId || (int) ($c['at'] ?? 0) < time() - SD_SOCIAL_STATE_TTL) {
        return null;
    }
    return $c;
}

/** The broker chose one of the Pages they manage. @return array{0:bool,1:string} */
function sdSocialChoose(int $userId, string $accountId): array
{
    $c = sdSocialChoice($userId);
    unset($_SESSION[SD_SOCIAL_SESSION . '_choose']);
    if (!$c) {
        return [false, 'That choice had expired. Please sign in again.'];
    }
    foreach ($c['accounts'] as $a) {
        if ((string) $a['id'] === $accountId) {
            return sdSocialRecord($userId, (string) $c['platform'], $a);
        }
    }
    return [false, 'Choose one of the Pages shown.'];
}

/** Drop a pending choice (the broker cancelled it). */
function sdSocialChoiceCancel(): void
{
    unset($_SESSION[SD_SOCIAL_SESSION . '_choose']);
}

/**
 * Record a signed-in account for a broker: verified at the platform's own count. One platform account counts for one
 * broker only.
 *
 * @param array{id:string, handle:string, url:string, followers:int} $acc
 * @return array{0:bool,1:string}
 */
function sdSocialRecord(int $userId, string $platform, array $acc): array
{
    if (!sdSocialReady() || !isset(SD_SOCIAL_PROVIDERS[$platform])) {
        return [false, 'Signing in isn’t available yet.'];
    }
    $label = SD_SOCIAL_PROVIDERS[$platform]['label'];
    $id    = mb_substr(trim((string) $acc['id']), 0, 128);
    $count = max(0, min((int) $acc['followers'], SD_REACH_MAX_FOLLOWERS));
    $url   = mb_substr((string) $acc['url'], 0, 255);
    $handle = mb_substr(trim((string) $acc['handle']), 0, 128);
    if ($id === '' || $url === '') {
        return [false, "{$label} didn’t tell SalesDesk which account you signed in to. Please try again."];
    }
    $pdo = Database::getInstance();
    $other = $pdo->prepare("SELECT user_id FROM broker_social_accounts WHERE platform = ? AND platform_user_id = ? AND user_id <> ? LIMIT 1");
    $other->execute([$platform, $id, $userId]);
    if ($other->fetchColumn()) {
        writeAuditLog('reach.signin_refused', 'user', $userId, null, ['platform' => $platform, 'platform_user_id' => $id, 'why' => 'linked to another broker'], $userId);
        return [false, "That {$label} account already counts for another SalesDesk desk, so it can’t count for yours. If it’s yours, contact SalesDesk."];
    }
    $cur = sdReachAccounts($userId)[$platform] ?? null;
    try {
        if ($cur) {
            $pdo->prepare("
                UPDATE broker_social_accounts
                SET profile_url = ?, followers_claimed = ?, followers_verified = ?, status = 'verified', verify_method = 'signin',
                    platform_user_id = ?, platform_handle = ?, signed_in_at = NOW(), verified_at = NOW(), submitted_at = NOW(),
                    review_note = NULL, reviewed_by = NULL
                WHERE id = ?
            ")->execute([$url, $count, $count, $id, $handle !== '' ? $handle : null, (int) $cur['id']]);
        } else {
            $pdo->prepare("
                INSERT INTO broker_social_accounts (user_id, platform, profile_url, followers_claimed, followers_verified, status, verify_method,
                                                    platform_user_id, platform_handle, signed_in_at, submitted_at, verified_at)
                VALUES (?, ?, ?, ?, ?, 'verified', 'signin', ?, ?, NOW(), NOW(), NOW())
            ")->execute([$userId, $platform, $url, $count, $count, $id, $handle !== '' ? $handle : null]);
        }
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '23000') {   // the same account was linked to another broker a moment ago
            return [false, "That {$label} account already counts for another SalesDesk desk, so it can’t count for yours. If it’s yours, contact SalesDesk."];
        }
        throw $e;
    }
    writeAuditLog('reach.account_signed_in', 'user', $userId,
        $cur ? ['platform' => $platform, 'url' => $cur['profile_url'], 'verified' => $cur['followers_verified'], 'method' => $cur['verify_method'] ?? 'admin'] : null,
        ['platform' => $platform, 'url' => $url, 'handle' => $handle, 'platform_user_id' => $id, 'verified' => $count], $userId);
    $unit = SD_SOCIAL_PROVIDERS[$platform]['unit'];
    return [true, "{$label} connected" . ($handle !== '' ? " ({$handle})" : '') . ': ' . number_format($count, 0, '.', ' ') . " {$unit} now count towards your "
        . (sdNewPricingLiveQuiet() ? 'tier. Your tier updates tonight.' : 'reach. Your badge updates tonight.')];
}


// ============================================================
// THE PLATFORMS
// ============================================================

/** Swap the code for an access token. @return array{0:bool,1:string} [ok, token or why] */
function sdSocialExchange(string $platform, string $code, string $verifier): array
{
    $p    = SD_SOCIAL_PROVIDERS[$platform];
    $id   = sdSocialSetting($platform, 'CLIENT_ID');
    $sec  = sdSocialSetting($platform, 'CLIENT_SECRET');
    $form = ['code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => sdSocialRedirectUri()];
    $headers = ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'];
    if ($p['basic']) {
        $headers[] = 'Authorization: Basic ' . base64_encode(rawurlencode($id) . ':' . rawurlencode($sec));
        $form['client_id'] = $id;
    } else {
        $form[$p['id_param']] = $id;
        $form['client_secret'] = $sec;
    }
    if ($p['pkce']) {
        $form['code_verifier'] = $verifier;
    }
    [$status, $body] = sdSocialHttp('POST', sdSocialEndpoint($platform, 'token'), $headers, http_build_query($form, '', '&'));
    $json  = json_decode($body, true);
    $token = is_array($json) ? (string) ($json['access_token'] ?? ($json['data']['access_token'] ?? '')) : '';
    if ($status !== 200 || $token === '') {
        error_log("[SalesDesk social] {$platform} token: HTTP {$status} " . mb_substr(preg_replace('/"access_token"\s*:\s*"[^"]*"/', '"access_token":"…"', $body), 0, 300));
        return [false, ''];
    }
    return [true, $token];
}

/**
 * Read the signed-in account(s). @return array{0:bool,1:array|string} [ok, list of {id, handle, url, followers} or why]
 */
function sdSocialReadAccounts(string $platform, string $token): array
{
    $api   = rtrim(sdSocialEndpoint($platform, 'api'), '/');
    $label = SD_SOCIAL_PROVIDERS[$platform]['label'];
    $sorry = "SalesDesk couldn’t read your {$label} account just now. Please try again in a few minutes. Nothing was changed.";
    $bearer = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
    switch ($platform) {
        case 'youtube':
            [$st, $b] = sdSocialHttp('GET', $api . '/youtube/v3/channels?part=snippet,statistics&mine=true', $bearer);
            $j = json_decode($b, true);
            if ($st !== 200 || !is_array($j)) {
                return [false, $sorry];
            }
            $c = $j['items'][0] ?? null;
            if (!$c) {
                return [false, 'That Google account has no YouTube channel. Sign in with the account that owns your channel.'];
            }
            if (!empty($c['statistics']['hiddenSubscriberCount'])) {
                return [false, 'Your subscriber count is hidden on YouTube. Show it in YouTube Studio (Settings, Channel, Advanced), then sign in again.'];
            }
            $handle = (string) ($c['snippet']['customUrl'] ?? '');
            return [true, [[
                'id' => (string) $c['id'], 'handle' => $handle !== '' ? $handle : (string) ($c['snippet']['title'] ?? ''),
                'url' => 'https://www.youtube.com/' . ($handle !== '' && $handle[0] === '@' ? $handle : 'channel/' . rawurlencode((string) $c['id'])),
                'followers' => (int) ($c['statistics']['subscriberCount'] ?? 0),
            ]]];

        case 'tiktok':
            [$st, $b] = sdSocialHttp('GET', $api . '/v2/user/info/?fields=open_id,username,display_name,follower_count', $bearer);
            $j = json_decode($b, true);
            $u = is_array($j) ? ($j['data']['user'] ?? null) : null;
            if ($st !== 200 || !$u || empty($u['open_id'])) {
                return [false, $sorry];
            }
            $name = (string) ($u['username'] ?? '');
            return [true, [[
                'id' => (string) $u['open_id'], 'handle' => $name !== '' ? '@' . $name : (string) ($u['display_name'] ?? ''),
                'url' => $name !== '' ? 'https://www.tiktok.com/@' . rawurlencode($name) : 'https://www.tiktok.com/',
                'followers' => (int) ($u['follower_count'] ?? 0),
            ]]];

        case 'x':
            [$st, $b] = sdSocialHttp('GET', $api . '/2/users/me?user.fields=public_metrics', $bearer);
            $j = json_decode($b, true);
            $u = is_array($j) ? ($j['data'] ?? null) : null;
            if ($st !== 200 || !$u || empty($u['id'])) {
                return [false, $sorry];
            }
            return [true, [[
                'id' => (string) $u['id'], 'handle' => '@' . (string) ($u['username'] ?? ''),
                'url' => 'https://x.com/' . rawurlencode((string) ($u['username'] ?? '')),
                'followers' => (int) ($u['public_metrics']['followers_count'] ?? 0),
            ]]];

        case 'facebook':
            [$st, $b] = sdSocialHttp('GET', $api . '/v21.0/me/accounts?fields=id,name,link,followers_count,fan_count&limit=50', $bearer);
            $j = json_decode($b, true);
            if ($st !== 200 || !is_array($j)) {
                return [false, $sorry];
            }
            $out = [];
            foreach ((array) ($j['data'] ?? []) as $pg) {
                if (empty($pg['id'])) {
                    continue;
                }
                $out[] = [
                    'id' => (string) $pg['id'], 'handle' => (string) ($pg['name'] ?? ''),
                    'url' => (string) (($pg['link'] ?? '') ?: 'https://www.facebook.com/' . rawurlencode((string) $pg['id'])),
                    'followers' => (int) ($pg['followers_count'] ?? ($pg['fan_count'] ?? 0)),
                ];
            }
            if (!$out) {
                return [false, 'SalesDesk reads the followers of a Facebook Page you manage, and none was shared. Sign in again and tick your Page, or add your profile’s link for SalesDesk to check.'];
            }
            return [true, $out];

        case 'instagram':
            [$st, $b] = sdSocialHttp('GET', $api . '/v21.0/me?fields=user_id,username,followers_count,account_type', $bearer);
            $j = json_decode($b, true);
            if ($st !== 200 || !is_array($j) || (empty($j['user_id']) && empty($j['id']))) {
                return [false, $sorry];
            }
            if (!isset($j['followers_count'])) {
                return [false, 'Instagram shares follower counts for professional (business or creator) accounts only. Switch to a professional account in Instagram’s settings, or add your profile’s link for SalesDesk to check.'];
            }
            $name = (string) ($j['username'] ?? '');
            return [true, [[
                'id' => (string) ($j['user_id'] ?? $j['id']), 'handle' => $name !== '' ? '@' . $name : '',
                'url' => 'https://www.instagram.com/' . rawurlencode($name) . '/',
                'followers' => (int) $j['followers_count'],
            ]]];
    }
    return [false, $sorry];
}

/** A small HTTPS call. @return array{0:int,1:string} [status, body] (status 0 = no answer) */
function sdSocialHttp(string $method, string $url, array $headers, ?string $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => array_merge($headers, ['User-Agent: SalesDesk']),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $res    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err    = curl_error($ch);
    curl_close($ch);
    if ($res === false) {
        error_log('[SalesDesk social] ' . parse_url($url, PHP_URL_HOST) . ': ' . $err);
        return [0, ''];
    }
    return [$status, (string) $res];
}
