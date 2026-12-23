<?php
/**
 * SalesDesk — Auth Layout Shell
 * T1 owns this file.
 *
 * Dec 2026 (Sfiso): sign-in and sign-up get the site header (views/partials/public-header.php, the same one
 *   as every public page), and the logo inside the card is gone (the header has it). The card's inline
 *   <style> moved to auth.css (§ "Auth page frame") and the loading-state <script> to assets/js/auth-loading.js.
 *
 * FIXES APPLIED:
 *   FIX-01: global.js moved from body footer to <head> (no defer).
 *           Inline scripts in $cardContent call initOTPWidget() which is
 *           defined in global.js. When global.js was at the bottom of <body>,
 *           the inline script ran first and threw "initOTPWidget is not defined",
 *           meaning the hidden OTP field was never populated → POST always had
 *           an empty otp value → "Please enter the 6-digit code" error on every
 *           valid OTP submission.
 *
 *   FIX-LOADING: initAuthLoadingStates() added before </body>.
 *           Attaches submit listeners to every auth form on the page so that
 *           .btn-auth and .btn-auth-ghost buttons enter a loading state
 *           immediately on submit and restore their original content if the
 *           server responds with an error (page reload with ?error=…).
 *           The implementation lives here rather than global.js because:
 *             - global.js signature is frozen.
 *             - The loading behaviour is auth-specific and shares the
 *               auth.css spinner classes defined in section 13.
 */

$pageTitle        = $pageTitle        ?? 'SalesDesk';
$cardContent      = $cardContent      ?? '';
$cardMaxWidth     = $cardMaxWidth     ?? '520px';
require_once __DIR__ . '/../includes/assets.php';
$needsOTP         = $needsOTP         ?? false;
$needsLocations   = $needsLocations   ?? false;
$cardWidthClass   = (int) $cardMaxWidth <= 460 ? 'auth-card--narrow' : 'auth-card--wide';

// The site header (signed-in state, saved cars, the professional pages' links).
require __DIR__ . '/partials/public-nav-state.php';

// Shared CSS as one file (sdCssBundle(), Dec 2026 audit). fonts.css: the public site's fonts (Sora, DM Sans, DM Mono)
// plus Fraunces for the auth headings, self-hosted.
$authCss = ['/assets/css/fonts.css', '/assets/css/global.css', '/assets/css/components.css', '/assets/css/public-shell.css',
            '/assets/css/public.css', '/assets/css/icons.css', '/assets/css/auth.css', '/assets/css/buyer-account.css'];
?>
<!DOCTYPE html>
<html lang="en-ZA">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="csrf-token" content="<?= htmlspecialchars(function_exists('generateCSRFToken') ? generateCSRFToken() : '') ?>">
  <meta name="theme-color" content="#ffffff">
  <title><?= htmlspecialchars($pageTitle) ?> | SalesDesk</title>
  <meta name="robots" content="noindex,follow"><?php /* sign-in and sign-up pages stay out of Google's results (19 Dec 2026) */ ?>

  <?= sdCssBundle('auth', $authCss) ?>

  <!-- Favicons, app icons, manifest (BRAND-1) -->
<?php require __DIR__ . '/partials/brand-head.php'; ?>

  <!--
    FIX-01: global.js loaded in <head> (synchronously, no defer/async), so initOTPWidget() exists early. Since the
    strict CSP (Dec 2026) pages have no inline scripts: OTP forms carry data-otp-hidden and global.js starts them;
    everything else is in assets/js/auth-pages.js.
  -->
  <script src="<?= sdAsset('/assets/js/global.js') ?>"></script>

  <?php if ($needsLocations): ?>
  <script src="<?= sdAsset('/assets/js/sa-locations.js') ?>"></script>
  <?php endif; ?>

</head>
<body class="sd-public sd-auth">

<?php require __DIR__ . '/partials/public-header.php'; ?>

<main class="auth-main" id="main-content">
  <div class="auth-card <?= $cardWidthClass ?>">
    <!-- Page content injected here -->
    <?= $cardContent ?>
  </div>
</main>

<script src="<?= sdAsset('/assets/js/search-typeahead.js') ?>" defer></script>
<script src="<?= sdAsset('/assets/js/public-nav.js') ?>" defer></script>
<script src="<?= sdAsset('/assets/js/auth-loading.js') ?>" defer></script>
<script src="<?= sdAsset('/assets/js/auth-pages.js') ?>" defer></script>
<?php if (str_contains((string) $cardContent, 'data-buyer-flow')): ?>
<script src="<?= sdAsset('/assets/js/buyer-account.js') ?>" defer></script>
<?php endif; ?>

</body>
</html>
