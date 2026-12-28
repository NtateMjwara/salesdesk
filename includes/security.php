<?php
/**
 * SalesDesk — Security headers.
 * T1 owns this file.
 *
 * Require this at the very top of every public-facing script,
 * BEFORE any output, session start, or other includes.
 *
 * ── CANONICAL REQUIRE ORDER ──────────────────────────────────
 * Every authenticated page must load includes in this exact order:
 *
 *   require_once '../includes/security.php';   ← always first (sets headers)
 *   require_once '../includes/session.php';    ← needs config.php (via security.php)
 *   require_once '../includes/database.php';   ← PDO singleton
 *   require_once '../includes/functions.php';  ← helpers, guards, applyCachePolicy()
 *   require_once '../includes/csrf.php';       ← needs session started
 *   require_once '../includes/mailer.php';     ← only on pages that send email
 *   require_once '../includes/response.php';   ← redirect() / jsonResponse()
 *   require_once '../includes/bank_accounts.php'; ← only on pages handling brokers' bank accounts
 *
 * Note: security.php itself requires config.php so that session.php
 * and all subsequent files can safely use defined constants.
 * Do NOT require config.php separately — security.php does it.
 *
 * ── applyCachePolicy() ────────────────────────────────────────
 * Call applyCachePolicy() (defined in functions.php) immediately
 * after the require block on every page:
 *
 *   applyCachePolicy('auth');    — authenticated app pages (no-store)
 *   applyCachePolicy('public');  — buyer-facing pages (max-age=300)
 *   applyCachePolicy('api');     — JSON API endpoints (no-store)
 *
 * Never set Cache-Control manually. The function is the single
 * source of truth for caching policy.
 *
 * ── Why this order matters ────────────────────────────────────
 * security.php sets headers — must run before ANY output.
 * session.php calls session_start() — must run before any read
 *   of $_SESSION or CSRF operations.
 * functions.php provides requireLogin() and applyCachePolicy() —
 *   must be loaded before guards are called.
 * csrf.php reads $_SESSION[CSRF_TOKEN_NAME] — needs session open.
 */

require_once __DIR__ . '/config.php';

// Prevent output before headers.
if (headers_sent()) {
    return;
}

// ── Security headers — applied on every page load ─────────────

// Prevent clickjacking.
header('X-Frame-Options: DENY');

// Prevent MIME-type sniffing.
header('X-Content-Type-Options: nosniff');

// Legacy XSS filter (belt-and-suspenders for older browsers).
header('X-XSS-Protection: 1; mode=block');

// HTTPS only from now on (Dec 2026 audit): once a browser has seen the site over HTTPS it won't try plain HTTP for a
// year, so nobody on the same Wi-Fi can downgrade a visit. Sent only on HTTPS responses; subdomains are left out on
// purpose (mail and cPanel hosts may not all have certificates).
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
    header('Strict-Transport-Security: max-age=31536000');
}

// Limit referrer information sent to third parties.
header('Referrer-Policy: strict-origin-when-cross-origin');

// Content Security Policy (strict since the Dec 2026 speed audit, P3).
// script-src: only our own files. No inline <script> blocks and no onclick="" anywhere a page renders;
//   page code lives in assets/js (JSON-LD <script type="application/ld+json"> is data, not code, so it's fine).
// style-src:  only our own files. No <style> blocks and no style="" attributes in pages or in HTML built by JS;
//   a value only known at run time (a bar's width) goes in a data- attribute that a script sets with
//   element.style (allowed). Emails keep their inline styles: the CSP only applies to pages.
// font-src:   own fonts only (self-hosted since Dec 2026) + data: URIs.
// img-src:    allow self + data URIs + blob: + ANY https image host.
//   Previously only 'self', data: and images.unsplash.com, so the
//   browser silently blocked every image hosted elsewhere: imported car
//   photos stored as source-CDN URLs (cdn.cmscloud.co.za,
//   s3-eu-west-1.amazonaws.com …) and logos admins set as external
//   URLs (adminCleanUrl() only accepts http(s) URLs). Dealer CDNs vary
//   and change, so a host allow-list would keep breaking; images can't
//   run code, so allowing any https source is low-risk.
// object-src 'none' and base-uri 'self' close two classic injection routes. form-action is left open on purpose:
//   PayFast checkout posts a form to payfast.co.za.
// report-uri: the browser reports anything the policy blocks to /api/csp-report.php, which writes one line to the
//   PHP error log, so a page we missed shows up there instead of failing silently.
//
// Escape hatch: define('SD_CSP_STRICT', false) in includes/config.php puts back the old policy (inline allowed)
// while a broken page is fixed. Leave it unset normally.
if (defined('SD_CSP_STRICT') && SD_CSP_STRICT === false) {
    header(
        "Content-Security-Policy: " .
        "default-src 'self'; " .
        "script-src 'self' 'unsafe-inline'; " .
        "style-src 'self' 'unsafe-inline'; " .
        "font-src 'self' data:; " .
        "img-src 'self' data: blob: https:; " .
        "connect-src 'self'; " .
        "frame-ancestors 'none';"
    );
} else {
    header(
        "Content-Security-Policy: " .
        "default-src 'self'; " .
        "script-src 'self'; " .
        "style-src 'self'; " .
        "font-src 'self' data:; " .
        "img-src 'self' data: blob: https:; " .
        "connect-src 'self'; " .
        "object-src 'none'; " .
        "base-uri 'self'; " .
        "frame-ancestors 'none'; " .
        "report-uri /api/csp-report.php"
    );
}
