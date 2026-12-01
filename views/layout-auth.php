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
$needsDealerSearch = $needsDealerSearch ?? false;
$cardWidthClass   = (int) $cardMaxWidth <= 460 ? 'auth-card--narrow' : 'auth-card--wide';

// The site header (signed-in state, saved cars, the professional pages' links).
require __DIR__ . '/partials/public-nav-state.php';

// Fonts: the public site's (Sora, DM Sans, DM Mono) plus Fraunces for the auth headings.
$authFontsUrl = 'https://fonts.googleapis.com/css2?family=DM+Mono:wght@400;500'
              . '&family=DM+Sans:opsz,wght@9..40,300;9..40,400;9..40,500;9..40,600;9..40,700'
              . '&family=Fraunces:ital,opsz,wght@0,9..144,300;0,9..144,500;1,9..144,300'
              . '&family=Sora:wght@500;600;700;800&display=swap';
?>
<!DOCTYPE html>
<html lang="en-ZA">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="csrf-token" content="<?= htmlspecialchars(function_exists('generateCSRFToken') ? generateCSRFToken() : '') ?>">
  <meta name="theme-color" content="#ffffff">
  <title><?= htmlspecialchars($pageTitle) ?> | SalesDesk</title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="<?= htmlspecialchars($authFontsUrl) ?>">

  <link rel="stylesheet" href="<?= sdAsset('/assets/css/global.css') ?>">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/components.css') ?>">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/public-shell.css') ?>">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/public.css') ?>">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/icons.css') ?>">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/auth.css') ?>">

  <!-- Favicons, app icons, manifest (BRAND-1) -->
<?php require __DIR__ . '/partials/brand-head.php'; ?>

  <!--
    FIX-01: global.js loaded in <head> (synchronously, no defer/async).
    This guarantees initOTPWidget() is defined before any inline <script>
    in $cardContent executes.
  -->
  <script src="<?= sdAsset('/assets/js/global.js') ?>"></script>

  <?php if ($needsLocations): ?>
  <script src="<?= sdAsset('/assets/js/sa-locations.js') ?>"></script>
  <?php endif; ?>

  <?php if ($needsDealerSearch): ?>
  <script src="<?= sdAsset('/assets/js/dealer-search.js') ?>"></script>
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

</body>
</html>
