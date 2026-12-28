<?php
/**
 * SalesDesk — Cookie Consent (server-side helpers)
 * Include this from any file that needs to know what a visitor has
 * consented to before setting a non-essential cookie or rendering a
 * script tag. The broker who brought a buyer (0081) is different: it's
 * on unless they switch it off (includes/broker_memory.php).
 *
 * Nothing in here talks to the browser directly except reading
 * $_COOKIE — setting the cookie itself is done client-side in
 * assets/js/cookie-consent.js so the banner can react instantly
 * without a page reload. This file exists so *server-rendered* PHP
 * (which can't wait for JS) can still ask "am I allowed to do X?"
 * on the very same request the banner is shown on.
 */

declare(strict_types=1);

// Bump this whenever the categories, their purposes, or the wording
// shown to visitors changes materially. Changing it re-prompts every
// visitor, regardless of their stored cookie, and is what lets you
// prove in cookie_consents.policy_version exactly which version of
// the notice someone agreed to.
const COOKIE_CONSENT_POLICY_VERSION = '2026-12-28.2';   // 28 Dec 2026: the broker who brought you is remembered unless switched off (0081), by connection too (0082)

const COOKIE_CONSENT_COOKIE_NAME = 'sd_cookie_consent';

/**
 * The categories shown in the banner, in display order. This is the
 * single source of truth — the banner partial and the save endpoint
 * both read from this instead of hardcoding category names, so adding
 * a category only ever means editing this one array.
 *
 * 'locked' categories can't be turned off by the visitor (POPIA/GDPR
 * both exempt strictly-necessary cookies from requiring consent).
 */
function cookieConsentCategories(): array
{
    return [
        'necessary' => [
            'label'  => 'Strictly necessary',
            'locked' => true,
            'desc'   => 'Keep you signed in, protect forms against fraud, remember your cookie choice and '
                      . 'remember the cars you save and view on this device. The site can’t work without these.',
        ],
        'functional' => [
            'label'  => 'Functional',
            'locked' => false,
            'desc'   => 'Remembers the broker whose link or desk brought you here, for up to 90 days, so that if you '
                      . 'enquire about a car or sign up later, the broker who sent you is credited. If you change browser, your internet connection may tell us who that was. On unless you switch it off.',
            'default_on' => true,   // 0081, sdMemAllowed(): the buyer can object, here, at any time
        ],
        // Analytics and Marketing were offered until 13 Dec 2026, but nothing used them: SalesDesk runs no
        // analytics or advertising trackers. Removed (Sfiso); cookie_consents keeps its two columns (written as 0).
    ];
}

/**
 * Reads and validates the consent cookie. Returns null if there's no
 * cookie, it's malformed, or it was recorded under an older policy
 * version — all three of which mean "treat this visitor as not yet
 * having made a choice" and the banner should show again.
 */
function getCookieConsent(): ?array
{
    $raw = $_COOKIE[COOKIE_CONSENT_COOKIE_NAME] ?? null;
    if (!$raw) return null;

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) return null;
    if (($decoded['v'] ?? null) !== COOKIE_CONSENT_POLICY_VERSION) return null;

    foreach (array_keys(cookieConsentCategories()) as $cat) {
        if (!array_key_exists($cat, $decoded)) return null;
    }

    return $decoded;
}

/** Has the visitor made ANY choice yet under the current policy version? */
function hasCookieConsentDecision(): bool
{
    return getCookieConsent() !== null;
}

/**
 * Has the visitor consented to a specific category? 'necessary' is
 * always true. Categories with no recorded decision yet default to
 * false — never assume consent that wasn't explicitly given.
 */
// 0081: the broker memory doesn't use this. It's on unless switched off: sdMemAllowed() (includes/broker_memory.php).
function hasConsent(string $category): bool
{
    if ($category === 'necessary') return true;

    $consent = getCookieConsent();
    if ($consent === null) return false;

    return (bool) ($consent[$category] ?? false);
}

/**
 * Hashes an IP for the audit-log table — never store IPs in the
 * clear.
 */
function hashIpForAudit(string $ip): string
{
    // Pepper with policy version so hashes aren't stable across a
    // notice change — not a security requirement, just avoids being
    // able to correlate identical hashes across unrelated deployments.
    return hash('sha256', $ip . '|' . COOKIE_CONSENT_POLICY_VERSION);
}

/**
 * Inserts one row into cookie_consents. Called from
 * api/consent/save.php. Kept here (rather than only in the endpoint)
 * so any other place that ever needs to log a consent event
 * programmatically — e.g. a future account-settings "cookie
 * preferences" page — can reuse the exact same logic.
 */
function recordCookieConsent(
    PDO $pdo,
    int|string|null $visitorSessionId,   // visitor_sessions.id (an int from initVisitorSession(); was ?string, which strict_types refused, so nothing was logged until 13 Dec 2026)
    array $decision,
    string $action,
    ?string $ip,
    ?string $userAgent
): void {
    $stmt = $pdo->prepare("
        INSERT INTO cookie_consents
            (visitor_session_id, necessary, functional, analytics, marketing,
             policy_version, action, ip_hash, user_agent, created_at)
        VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    $stmt->execute([
        $visitorSessionId,
        !empty($decision['functional']) ? 1 : 0,
        !empty($decision['analytics'])  ? 1 : 0,
        !empty($decision['marketing'])  ? 1 : 0,
        COOKIE_CONSENT_POLICY_VERSION,
        $action,
        $ip ? hashIpForAudit($ip) : null,
        $userAgent ? substr($userAgent, 0, 255) : null,
    ]);
}
