<?php
/**
 * SalesDesk — Public Layout Shell (v8)
 * T1 owns this file.
 *
 * RULE: this file contains no <style> blocks, no inline <script> logic
 * and no style="" / onclick="" attributes. Shell styles live in
 * assets/css/public-shell.css, shell behaviour in assets/js/public-nav.js.
 * The only inline <script> is JSON-LD
 * data, which is not executable code.
 *
 * v8 changes (lean MVP, Oct 2026):
 *   LEAN-1 "News & reviews" mega panel + mobile drawer group removed.
 *   LEAN-2 Footer "Company" column (Our story, Our outreach, Careers,
 *          News, Contact us, Help centre) removed.
 *   LEAN-3 Footer newsletter signup + footer-newsletter.js removed.
 *
 * VARIABLES consumed (all optional):
 *   string $pageTitle, $siteName, $ogTitle, $ogDescription, $ogImage
 *   string $canonicalUrl, bool $metaRobotsNoindex
 *   string $layoutVariant   'wide' (default) | 'narrow'
 *   bool   $showBreadcrumb, array $breadcrumbs [[label, href|null], …]
 *   bool   $breadcrumbBack  a "Back" link before "Home" (30 Nov 2026): goes back when the visitor came
 *                           from another SalesDesk page, otherwise up one breadcrumb (public.js §14)
 *   string $shareUrl, $shareTitle
 *   string $assetVersion    cache-buster for page $extraCss (default: today).
 *                           Shell CSS/JS use sdAsset() content hashes (CACHE-2).
 *   string $pageContent     page HTML (from ob_get_clean())
 *   string $extraCss        page <link> tags, rendered last in <head>
 *   array  $extraJs         page script paths, e.g. ['/assets/js/browse.js'],
 *                           rendered deferred after the shell scripts
 *                           (NEW in v6 — replaces inline page <script>s)
 *
 * NEW VARIABLES in v7 (all optional):
 *   bool   $hideNavSearch        hide the inline nav search (homepage —
 *                                the hero search already owns that job)
 *   bool   $includeBrowseCss     default false since Dec 2026; the pages with the car
 *                                search sidebar (Cars for sale, desk storefront) set true
 *   (bool $includeHowItWorksCss: gone in Dec 2026 with how-it-works.css, which no page used)
 *   string $bodyClass            extra class(es) on <body>
 *   int    $deskVisitId          a broker's desk this page belongs to (storefront, desk car page): the visit counts
 *                                towards the desk's unique visitors (broker tiers, 0053; assets/js/desk-visit.js)
 *   int    $carViewId, $carViewDesk   the car page's car, and the desk it's opened through (0 = none): Analytics (0074)
 *   string $navMode              ignored since Dec 2026: every public page uses the same header
 *                                (Sfiso: "the header of the homepage, cars for sale and car detail,
 *                                everywhere"). The professional pages are reached through the
 *                                "For brokers & dealers" menu. Pages may still set it; it does nothing.
 *
 * v7 changes (public UX/UI overhaul):
 *   UX-1   Nav rebuilt: max-width container, inline search with
 *          typeahead, saved-cars icon with live count, avatar account
 *          button, "Sell your car" CTA, scrolled-state shadow.
 *   UX-2   Mobile: search sheet + right-hand drawer with accordion
 *          groups and a pinned account footer.
 *   UX-3   Footer rebuilt on the ink surface; placeholder "#" social
 *          links (Instagram / Facebook / WhatsApp) removed until the
 *          real profiles exist.
 *   UX-4   Toast region (#pubToasts) for wishlist / copy feedback.
 *   URL-1  Every internal page link is extensionless (no .php), per the
 *          platform-wide URL decision. .htaccess maps them back.
 *   PERF-6 Fraunces dropped from the public font request (unused on
 *          public pages); browse.css / how-it-works.css are opt-out.
 *
 * v6 changes (UI consolidation, Phase 1):
 *   SHELL-1  Inline critical <style> in <head> removed. It was one of
 *            four conflicting copies of the nav rules. public-shell.css
 *            is preloaded and loaded synchronously instead.
 *   SHELL-2  Inline "FOOTER STYLES" <style> at the end of <body>
 *            removed — it forced .pub-nav__inner to 100% width / 64px
 *            padding at every screen size, which is what broke the
 *            mobile nav bar. Footer styles are in public-shell.css §11.
 *   SHELL-3  Inline mega-nav / hamburger script → assets/js/public-nav.js.
 *   SHELL-4  Inline footer newsletter script → assets/js/footer-newsletter.js.
 *   SHELL-5  browse-additions.css and mobile-hero-nav-fix.css no longer
 *            loaded (both deleted; merged into their owning files).
 *   SHELL-6  Share sheet buttons use data-share-* hooks (public.js)
 *            instead of onclick="".
 *   SHELL-7  $extraJs hook added.
 *   LINK-1   Footer links made root-relative (they 404'd below the root,
 *            e.g. /cars-for-sale/auth/login.php). "Sales Executives"
 *            pointed at the non-existent how-it-works/execs.php — now
 *            /how-it-works/sales-exec.php, matching the account panel.
 *   LINK-2   Mobile drawer "Buyer's guides" pointed at /compare/ — now
 *            /guides/buying/, matching the desktop News panel.
 *
 * Carried forward: PERF-1 preconnects, PERF-3 merged async Google Fonts,
 * PERF-4 async Font Awesome, PERF-5 deferred scripts, NL-1 footer
 * newsletter, ROUTE-1 /cars-for-sale/ links, CKC-1/CKC-2 cookie consent.
 */

// ── Defaults ──────────────────────────────────────────────────
require_once __DIR__ . '/../includes/structured-data.php';
require_once __DIR__ . '/../includes/assets.php';   // CACHE-2: sdAsset() content-hash URLs
require_once __DIR__ . '/../includes/vehicle_taxonomy.php';   // body type labels in the mobile menu

$pageTitle      = $pageTitle      ?? 'SalesDesk';
$siteName       = $siteName       ?? 'SalesDesk';
$pageContent    = $pageContent    ?? '';
$ogTitle        = $ogTitle        ?? $pageTitle;
$ogDescription  = $ogDescription  ?? 'New & Used Cars for Sale Across South Africa | SalesDesk';
$ogImage        = $ogImage        ?? '';
// Share previews need a full address (Dec 2026 audit): a site path like /uploads/cars/x.jpg becomes https://….
if (is_string($ogImage) && str_starts_with($ogImage, '/') && !str_starts_with($ogImage, '//')) {
    $ogImage = (defined('SITE_URL') ? rtrim(SITE_URL, '/') : '') . $ogImage;
}
$canonicalUrl   = $canonicalUrl   ?? ((!empty($_SERVER['HTTPS']) ? 'https' : 'http')
                  . '://' . ($_SERVER['HTTP_HOST'] ?? '')
                  . ($_SERVER['REQUEST_URI'] ?? ''));
$metaRobotsNoindex = $metaRobotsNoindex ?? false;
$layoutVariant  = $layoutVariant  ?? 'wide';
$showBreadcrumb = $showBreadcrumb ?? false;
$breadcrumbs    = $breadcrumbs    ?? [];
$breadcrumbBack = $breadcrumbBack ?? false;
$shareUrl       = $shareUrl       ?? $canonicalUrl;
$shareTitle     = $shareTitle     ?? $pageTitle;
$assetVersion   = $assetVersion   ?? date('Ymd');
$extraCss       = $extraCss       ?? '';
$extraJs        = $extraJs        ?? [];
$hideNavSearch  = $hideNavSearch  ?? false;
$navMode        = 'buyer';   // one header for the whole public site (Dec 2026); $navMode from pages is ignored
$includeBrowseCss     = $includeBrowseCss     ?? false;
// PERF (Dec 2026): browse.css only where the car search sidebar is (Cars for sale, desk storefront);
// those pages set $includeBrowseCss = true. It was opt-out and loaded unused on six pages.
$bodyClass      = trim('sd-public ' . ($bodyClass ?? ''));
$deskVisitId    = (int) ($deskVisitId ?? 0);
if ($deskVisitId > 0) {
    require_once __DIR__ . '/../includes/desk_visits.php';
    $deskVisitId = sdDeskVisitsReady() ? $deskVisitId : 0;   // nothing on the page until 0053 has run
}
// 0074: traffic and taps for Analytics (includes/analytics.php), on every public page once the database update has run.
// Before desk-visit.js, which also reports where the visitor came from.
$carViewId = (int) ($carViewId ?? 0);
require_once __DIR__ . '/../includes/schema.php';
if (sdSchemaHasTables('analytics_daily', 'analytics_visits', 'analytics_seen')) {
    $extraJs = array_merge((array) $extraJs, ['/assets/js/car-activity.js']);
}
// 0081: also on any page opened with a broker's ?ref=, so the broker who brought the buyer is remembered.
if ($deskVisitId > 0 || (is_string($_GET['ref'] ?? null) && preg_match('/^[a-f0-9]{32}$/i', $_GET['ref'])
        && sdSchemaHasTables('visitor_brokers', 'broker_arrivals', 'lead_credits'))) {
    $extraJs = array_merge((array) $extraJs, ['/assets/js/desk-visit.js']);
}

// Site root (scheme://host, no path) — used by the Organization and
// BreadcrumbList JSON-LD below.
// Site name in Google (Sfiso, 8 Dec 2026): Google showed "salesdesk.co.za" above the results; the name shown is "Salesdesk".
// Google only trusts the WebSite name when its url is exactly the homepage's canonical address, so the base is
// SITE_URL (https://salesdesk.co.za), never the request's own scheme and host (http behind a proxy, www., a local copy).
$siteBaseUrl = defined('SITE_URL') ? rtrim((string) SITE_URL, '/')
             : ((!empty($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'salesdesk.co.za'));

require __DIR__ . '/partials/public-nav-state.php';   // visitor, signed-in state, saved-cars count (shared with layout-auth.php)

// WhatsApp share link helper.
$waShareLink = 'https://wa.me/?text=' . urlencode($shareTitle . ' — ' . $shareUrl . (str_contains($shareUrl, '?') ? '&' : '?') . 'via=whatsapp');   // via: Analytics (0074); WhatsApp doesn't say where a visitor came from

// PERF (Dec 2026 audit, findings 6 and 7): the shared stylesheets go out as one bundle (sdCssBundle(), includes/assets.php),
// fonts included: self-hosted in assets/css/fonts.css instead of Google Fonts. Cascade order:
//   fonts.css (@font-face only) → icons.css → global.css (tokens, reset) → public-shell.css (nav, drawer, footer)
//   → public.css (shared components) → cookie-consent.css → browse.css (opt-in) ; then the page's $extraCss.
$publicCss = ['/assets/css/fonts.css', '/assets/css/icons.css', '/assets/css/global.css', '/assets/css/public-shell.css',
              '/assets/css/public.css', '/assets/css/cookie-consent.css', '/assets/css/buyer-account.css'];
if ($includeBrowseCss) {
    $publicCss[] = '/assets/css/browse.css';
}
?>
<!DOCTYPE html>
<html lang="en-ZA">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#ffffff">
  <title><?= htmlspecialchars($pageTitle) ?></title>

  <!-- SEO -->
  <meta name="description" content="<?= htmlspecialchars($ogDescription) ?>">
  <link rel="canonical" href="<?= htmlspecialchars($canonicalUrl) ?>">
  <?php if ($metaRobotsNoindex): ?>
  <meta name="robots" content="noindex,follow">
  <?php endif; ?>

  <!-- Favicons, app icons, manifest (BRAND-1) -->
<?php require __DIR__ . '/partials/brand-head.php'; ?>

  <!-- Open Graph -->
  <meta property="og:type"        content="website">
  <meta property="og:locale"      content="en_ZA">
  <meta property="og:site_name"   content="Salesdesk">
  <meta name="application-name"   content="Salesdesk">
  <meta name="apple-mobile-web-app-title" content="Salesdesk">
  <meta property="og:title"       content="<?= htmlspecialchars($ogTitle) ?>">
  <meta property="og:description" content="<?= htmlspecialchars($ogDescription) ?>">
  <meta property="og:url"         content="<?= htmlspecialchars($canonicalUrl) ?>">
  <?php if ($ogImage): ?>
  <meta property="og:image"        content="<?= htmlspecialchars($ogImage) ?>">
  <meta property="og:image:width"  content="1200">
  <meta property="og:image:height" content="630">
  <?php endif; ?>

  <!-- Twitter -->
  <meta name="twitter:card"        content="summary_large_image">
  <meta name="twitter:site"        content="@salesdesk_za">
  <meta name="twitter:title"       content="<?= htmlspecialchars($ogTitle) ?>">
  <meta name="twitter:description" content="<?= htmlspecialchars($ogDescription) ?>">
  <?php if ($ogImage): ?>
  <meta name="twitter:image"       content="<?= htmlspecialchars($ogImage) ?>">
  <?php endif; ?>

  <!-- Structured data (JSON-LD — data, not executable script) -->
  <script type="application/ld+json">
  {
      "@context": "https://schema.org",
      "@type": "WebSite",
      "@id": "<?= htmlspecialchars($siteBaseUrl) ?>/#website",
      "name": "Salesdesk",
      "alternateName": ["SalesDesk", "Sales Desk", "Salesdesk South Africa"],
      "url": "<?= htmlspecialchars($siteBaseUrl) ?>/",
      "potentialAction": {
          "@type": "SearchAction",
          "target": "<?= htmlspecialchars($siteBaseUrl) ?>/cars-for-sale/?q={search_term_string}",
          "query-input": "required name=search_term_string"
      }
  }
  </script>
  <?php
  // Organization schema. sameAs lists only the live social profiles.
  echo renderOrganizationSchema($siteBaseUrl, [
      'https://x.com/salesdesk_za',
      'https://www.linkedin.com/company/salesdesk-za/',
  ]);
  ?>

  <!-- PERF-1: open connections early (photo hosts only; fonts are self-hosted since Dec 2026) -->
<?php
// The hosts of the photos shown first (set by sdPreconnectFor()), at most three, not our own.
$ownHost = parse_url((string) ($canonicalUrl ?? ''), PHP_URL_HOST) ?: ($_SERVER['HTTP_HOST'] ?? '');
foreach (array_slice(array_keys($GLOBALS['sdPreconnectOrigins'] ?? []), 0, 3) as $origin):
    if (parse_url($origin, PHP_URL_HOST) === $ownHost) { continue; } ?>
  <link rel="preconnect" href="<?= htmlspecialchars($origin) ?>">
<?php endforeach; ?>

  <!-- The two fonts every public page paints first (body text and headings), fetched with the CSS -->
  <link rel="preload" as="font" type="font/woff2" crossorigin href="/assets/fonts/site/<?= SD_FONT_DM_SANS ?>">
  <link rel="preload" as="font" type="font/woff2" crossorigin href="/assets/fonts/site/<?= SD_FONT_SORA ?>">

  <!-- Shared CSS, one file (order above); then the page's own stylesheet(s) -->
  <?= sdCssBundle('public' . ($includeBrowseCss ? '-browse' : ''), $publicCss) ?>
  <?= $extraCss ?>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>"<?= !empty($visitor['id']) || !empty($navBuyer) ? ' data-visitor' : '' ?><?= $deskVisitId > 0 ? ' data-desk-visit="' . $deskVisitId . '"' : '' ?><?= $carViewId > 0 ? ' data-car-view="' . $carViewId . '" data-car-desk="' . (int) ($carViewDesk ?? 0) . '"' : '' ?>><?php /* data-visitor: this browser has a visitor session, so public.js checks its saved cars */ ?>

<?php require __DIR__ . '/partials/public-header.php';   // header, search sheet, phone menu (shared with layout-auth.php) ?>


<!-- ══════════════════════════════════════════════════════
     BREADCRUMB (optional)   (public-shell.css §11)
     ══════════════════════════════════════════════════════ -->
<?php if ($showBreadcrumb && !empty($breadcrumbs)): ?>
<nav class="pub-breadcrumb sd-container<?= $breadcrumbBack ? ' has-back' : '' ?>" aria-label="Breadcrumb">
  <?php if ($breadcrumbBack):
    // Without JavaScript (or arriving from outside SalesDesk) "Back" goes up one level: the nearest crumb with a link.
    $backHref = '/';
    foreach ($breadcrumbs as $crumb) { if (!empty($crumb[1])) { $backHref = $crumb[1]; } }
  ?>
  <a class="pub-breadcrumb__back" href="<?= htmlspecialchars($backHref) ?>" data-history-back>
    <i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Back
  </a>
  <span class="pub-breadcrumb__divider" aria-hidden="true"></span>
  <?php endif; ?>
  <ol class="pub-breadcrumb__list">
    <li><a href="/">Home</a></li>
    <?php foreach ($breadcrumbs as $crumb): ?>
    <li class="sep" aria-hidden="true"><i class="fa-solid fa-chevron-right"></i></li>
    <?php if ($crumb[1]): ?>
    <li><a href="<?= htmlspecialchars($crumb[1]) ?>"><?= htmlspecialchars($crumb[0]) ?></a></li>
    <?php else: ?>
    <li class="current" aria-current="page"><?= htmlspecialchars($crumb[0]) ?></li>
    <?php endif; ?>
    <?php endforeach; ?>
  </ol>
</nav>
<?php echo renderBreadcrumbSchema($breadcrumbs, $siteBaseUrl); ?>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════
     MAIN CONTENT   (public-shell.css §12)
     ══════════════════════════════════════════════════════ -->
<main class="<?= $layoutVariant === 'narrow' ? 'pub-page-narrow' : 'pub-page-wide' ?>"
      id="main-content">
  <?= $pageContent ?>
</main>

<!-- ══════════════════════════════════════════════════════
     FOOTER   (public-shell.css §13)
     ══════════════════════════════════════════════════════ -->
<footer class="sd-footer">
  <div class="sd-container">
    <div class="sd-footer__top">

      <div class="sd-footer__col sd-footer__col--brand">
        <a href="/" class="sd-footer__brand" aria-label="SalesDesk home">
          <img class="sd-footer__logo" src="/assets/img/brand/salesdesk-logo-white.svg?v=<?= SD_BRAND_V ?>"
               alt="SalesDesk" width="161" height="40" loading="lazy">
        </a>
        <p class="sd-footer__desc">
          Cars from verified South African dealerships and private sellers, with
          independent brokers to help you buy. Find the car, then talk to a real person.
        </p>
        <div class="sd-footer__socials">
          <a href="https://x.com/salesdesk_za" class="sd-footer__social" aria-label="SalesDesk on X" rel="noopener" target="_blank">
            <i class="fa-brands fa-x-twitter" aria-hidden="true"></i>
          </a>
          <a href="https://www.linkedin.com/company/salesdesk-za/" class="sd-footer__social" aria-label="SalesDesk on LinkedIn" rel="noopener" target="_blank">
            <i class="fa-brands fa-linkedin-in" aria-hidden="true"></i>
          </a>
        </div>
      </div>

      <div class="sd-footer__col">
        <div class="sd-footer__col-title">Buy a car</div>
        <div class="sd-footer__links">
          <a href="/cars-for-sale/"                class="sd-footer__link">All cars for sale</a>
          <a href="/cars-for-sale/?condition=new"  class="sd-footer__link">New cars</a>
          <a href="/cars-for-sale/?condition=used" class="sd-footer__link">Used cars</a>
          <a href="/cars-for-sale/?condition=demo" class="sd-footer__link">Demo cars</a>
          <a href="/dealerships/"                  class="sd-footer__link">Find a dealership</a>
          <a href="/desks/"                        class="sd-footer__link">Find a SalesDesk</a>
          <a href="/tools/finance-calculator/"     class="sd-footer__link">Finance calculator</a>
          <a href="/tools/compare/"                class="sd-footer__link">Compare cars</a>
        </div>
      </div>

      <div class="sd-footer__col">
        <div class="sd-footer__col-title">Sell a car</div>
        <div class="sd-footer__links">
          <a href="/sell-my-car"              class="sd-footer__link">Sell your car</a>
          <a href="/sell-my-car#estimate"     class="sd-footer__link">What’s my car worth?</a>
          <a href="/sell-my-car#dealerships"  class="sd-footer__link">Sell to a dealership</a>
          <a href="/brokers"                  class="sd-footer__link">For brokers</a>
          <a href="/dealers"                  class="sd-footer__link">For dealerships</a>
          <a href="/auth/register"            class="sd-footer__link">Create your desk</a>
        </div>
      </div>

      <div class="sd-footer__col">
        <div class="sd-footer__col-title">Help</div>
        <?php /* The same details as SD_CONTACT (includes/contact.php), written out so every page needn't load it. */ ?>
        <div class="sd-footer__links">
          <a href="/contact"                  class="sd-footer__link">Contact us</a>
          <a href="https://wa.me/27642063598" class="sd-footer__link" rel="noopener" target="_blank">WhatsApp 064 206 3598</a>
          <a href="mailto:support@salesdesk.co.za" class="sd-footer__link">support@salesdesk.co.za</a>
        </div>
      </div>

    </div><!-- /sd-footer__top -->

    <div class="sd-footer__trust">
      <span class="sd-footer__badge"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Verified dealerships</span>
      <span class="sd-footer__badge"><i class="fa-solid fa-user-check" aria-hidden="true"></i> Verified brokers</span>
      <span class="sd-footer__badge"><i class="fa-solid fa-lock" aria-hidden="true"></i> POPIA compliant</span>
    </div>

    <div class="sd-footer__bottom">
      <span>&copy; <?= date('Y') ?> SalesDesk (Pty) Ltd &middot; South Africa</span>
      <nav class="sd-footer__legal" aria-label="Legal">
        <a href="/privacy">Privacy</a>
        <a href="/terms">Terms</a>
        <a href="/privacy#popia">POPIA</a>
        <!-- CKC-2: cookie-consent-banner.php wires this id to reopen the preferences modal -->
        <a href="#" id="cookiePreferencesLink">Cookie preferences</a>
      </nav>
    </div>
  </div>
</footer>

<!-- Compare tray (phase 4): shown by public.js §Compare once a car is ticked for comparing -->
<div class="cmp-tray" id="compareTray" role="region" aria-label="Cars to compare" hidden>
  <span class="cmp-tray__text" data-compare-count></span>
  <a class="pub-btn pub-btn-accent pub-btn-sm" href="/tools/compare/" data-compare-go>Compare</a>
  <button class="cmp-tray__clear" type="button" data-compare-clear aria-label="Clear the comparison"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
</div>

<?php
// Feature scripts split out of public.js (Dec 2026 speed audit, finding 8): each loads only when the page's HTML has
// its markup. The share sheet itself is only rendered where something opens it.
$featureJs = [];
foreach (['data-share-open' => '/assets/js/share.js', 'data-finance' => '/assets/js/finance.js',
          'data-car-request-form' => '/assets/js/car-request.js'] as $marker => $featureSrc) {
    if (str_contains($pageContent, $marker)) {
        $featureJs[] = $featureSrc;
    }
}
if (in_array('/assets/js/share.js', $featureJs, true)): ?>
<!-- ══════════════════════════════════════════════════════
     SHARE SHEET OVERLAY   (public.css · share.js)
     ══════════════════════════════════════════════════════ -->
<div class="pub-share-overlay" id="shareOverlay" role="dialog"
     aria-modal="true" aria-labelledby="shareSheetTitle">
  <div class="pub-share-sheet">
    <div class="pub-share-sheet__handle" aria-hidden="true"></div>
    <div class="pub-share-sheet__title" id="shareSheetTitle">Share this listing</div>
    <p class="pub-share-sheet__sub"><?= htmlspecialchars($shareTitle) ?></p>

    <div class="pub-share-options">
      <a href="<?= htmlspecialchars($waShareLink) ?>" target="_blank" rel="noopener" class="pub-share-option wa">
        <i class="fa-brands fa-whatsapp" aria-hidden="true"></i>WhatsApp
      </a>
      <a href="https://www.facebook.com/sharer/sharer.php?u=<?= urlencode($shareUrl) ?>"
         target="_blank" rel="noopener" class="pub-share-option fb">
        <i class="fa-brands fa-facebook-f" aria-hidden="true"></i>Facebook
      </a>
      <a href="https://twitter.com/intent/tweet?url=<?= urlencode($shareUrl) ?>&amp;text=<?= urlencode($shareTitle) ?>"
         target="_blank" rel="noopener" class="pub-share-option tw">
        <i class="fa-brands fa-x-twitter" aria-hidden="true"></i>X
      </a>
      <a href="mailto:?subject=<?= rawurlencode($shareTitle) ?>&amp;body=<?= rawurlencode($shareUrl) ?>" class="pub-share-option em">
        <i class="fa-solid fa-envelope" aria-hidden="true"></i>Email
      </a>
    </div>

    <div class="pub-share-sheet__url">
      <input type="text" id="shareUrlInput" value="<?= htmlspecialchars($shareUrl) ?>" readonly aria-label="Share URL">
      <button class="pub-btn pub-btn-primary pub-btn-sm" type="button" data-share-copy>
        <i class="fa-solid fa-copy" aria-hidden="true"></i> Copy
      </button>
    </div>

    <button class="pub-btn pub-btn-ghost pub-btn-full" type="button" data-share-close>Close</button>
  </div>
</div>
<?php endif; ?>

<?php
// 0070: the buyer sign-up sheet, for guests (nobody signed in as a buyer or in the portal).
ob_start();
if (!$navLoggedIn) {
    require __DIR__ . '/partials/buyer-signup.php';
}
$buyerSheetHtml = (string) ob_get_clean();
echo $buyerSheetHtml;
$buyerAccountJs = $buyerSheetHtml !== '' || str_contains($pageContent, 'data-buyer-flow');
?>

<!-- Toasts (public.js §toast) -->
<div class="pub-toasts" id="pubToasts" role="status" aria-live="polite"></div>

<!-- ══════════════════════════════════════════════════════
     SCRIPTS — all deferred; execution order = source order
       1. global.js             CSRF fetch interceptor + helpers
       2. search-typeahead.js   shared typeahead (nav, sheet, browse)
       3. public.js             toasts, click guard, wishlist, compare, clamp, tabs, GET forms, reveal
       4. public-nav.js         mega panels, drawer, search sheet
       5. $featureJs            share.js / finance.js / car-request.js, only where the page has their markup
       6. $extraJs              page scripts
     ══════════════════════════════════════════════════════ -->
<script src="<?= sdAsset('/assets/js/photo-fallback.js') ?>" defer></script>
<script src="<?= sdAsset('/assets/js/global.js') ?>" defer></script>
<script src="<?= sdAsset('/assets/js/search-typeahead.js') ?>" defer></script>
<script src="<?= sdAsset('/assets/js/public.js') ?>" defer></script>
<script src="<?= sdAsset('/assets/js/public-nav.js') ?>" defer></script>
<?php foreach ($featureJs as $jsPath): ?>
<script src="<?= sdAsset($jsPath) ?>" defer></script>
<?php endforeach; ?>
<?php foreach ((array) $extraJs as $jsPath):
    if (!is_string($jsPath) || !str_starts_with($jsPath, '/assets/js/')) continue;
    if ($jsPath === '/assets/js/search-typeahead.js') continue;   // already loaded above ?>
<script src="<?= sdAsset($jsPath) ?>" defer></script>
<?php endforeach; ?>

<?php
// CKC-1: cookie consent banner. Visibility is decided by its script (assets/js/cookie-consent.js).
require_once __DIR__ . '/partials/cookie-consent-banner.php'; ?>
<script src="<?= sdAsset('/assets/js/cookie-consent.js') ?>" defer></script>
<?php if ($buyerAccountJs): ?>
<script src="<?= sdAsset('/assets/js/buyer-account.js') ?>" defer></script>
<?php endif; ?>

</body>
</html>
