<?php
/**
 * SalesDesk — Login page.
 * T2 owns this file.
 *
 * Renders the login form. POST handling is in authentication.php.
 * Uses layout-auth.php shell — no inline <style> blocks.
 *
 * CHANGES:
 *   LOADING-01: data-loading-label="Signing in…" added to <form>.
 *               layout-auth.php's initAuthLoadingStates() reads this
 *               attribute and shows "Signing in…" + spinner in the
 *               submit button as soon as the form is submitted.
 *               On server-side failure the page reloads with ?error=…
 *               which naturally resets the button state.
 */
require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/functions.php';

applyCachePolicy('auth');

// Already logged in — route to dashboard.
if (!empty($_SESSION['user_id'])) {
    redirect(match($_SESSION['user_role'] ?? '') {
        'dealer'     => '/app/dealer/dashboard.php',
        'sales_exec' => '/app/exec/dashboard.php',
        'admin'      => '/app/admin/users.php',
        default      => '/app/broker/dashboard.php',
    });
}

$csrf    = generateCSRFToken();
$error   = $_GET['error']   ?? '';
$info    = $_GET['info']    ?? '';
$timeout = !empty($_GET['timeout']);
$reset   = !empty($_GET['reset']);
$verified = !empty($_GET['verified']);

// Pre-fill redirect so authentication.php can bounce back after login.
$redirectAfterLogin = '';
$raw = $_GET['redirect'] ?? '';
if ($raw !== '' && str_starts_with($raw, '/')) {
    $redirectAfterLogin = $raw;
}

// 0070 (docs/decisions/buyer-accounts.md): two tabs. "Buying a car" signs a buyer in to My SalesDesk with an emailed
// code (the same code makes a new account); "Broker or dealership" is the portal sign-in as before. Buyers' tab first,
// except for anything about the portal (an error, a timeout, a portal page to go back to) or arriving from the
// Brokers or Dealerships homepage.
require_once '../includes/buyer_accounts.php';
$buyerReady = sdBuyerAccountsReady();
if ($buyerReady && sdBuyerCurrent()) {
    redirect('/account/');
}
$cameFrom = (string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH);
$asPro    = !$buyerReady || ($_GET['as'] ?? '') === 'pro'
         || (($_GET['as'] ?? '') !== 'buyer' && ($error !== '' || $info !== '' || $timeout || $reset || $verified
             || str_starts_with($redirectAfterLogin, '/app') || in_array(rtrim($cameFrom, '/'), ['/brokers', '/dealers'], true)));
$signup   = !$asPro && !empty($_GET['signup']);
$buyerAfter = str_starts_with($redirectAfterLogin, '/') && !str_starts_with($redirectAfterLogin, '/app') && !str_starts_with($redirectAfterLogin, '//')
            ? $redirectAfterLogin : '/account/';

$pageTitle    = $signup ? 'Create your free account' : 'Sign in';
$cardMaxWidth = '460px';

ob_start();
?>

<?php if ($buyerReady): ?>
<div class="login-heading">
  <h1><?= $signup ? 'Create your free account' : 'Sign in' ?></h1>
</div>
<nav class="bx-tabs" aria-label="Who’s signing in">
  <a class="bx-tabs__tab" href="/auth/login?as=buyer<?= $redirectAfterLogin ? '&amp;redirect=' . rawurlencode($redirectAfterLogin) : '' ?>"<?= !$asPro ? ' aria-current="page"' : '' ?>>Buying a car</a>
  <a class="bx-tabs__tab" href="/auth/login?as=pro<?= $redirectAfterLogin ? '&amp;redirect=' . rawurlencode($redirectAfterLogin) : '' ?>"<?= $asPro ? ' aria-current="page"' : '' ?>>Broker or dealership</a>
</nav>
<?php endif; ?>

<?php if (!$asPro): ?>
<div class="bx-signin" data-buyer-flow data-after="<?= htmlspecialchars($buyerAfter) ?>">
  <form class="bx-step" data-bx-step="email" novalidate>
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <p class="bx-sheet__lead">Enter your email and we’ll send you a 6-digit code. New here? The same code creates your account.</p>
    <?php if ($signup): ?>
    <label class="pub-form-label" for="bxName">First name <span class="bx-opt">(optional)</span></label>
    <input class="pub-form-input bx-input" type="text" id="bxName" name="first_name" autocomplete="given-name" maxlength="<?= SD_BUYER_NAME_MAX ?>">
    <?php endif; ?>
    <label class="pub-form-label" for="bxEmail">Email address</label>
    <input class="pub-form-input bx-input" type="email" id="bxEmail" name="email" autocomplete="email" inputmode="email" required autofocus>
    <p class="bx-error" data-bx-error role="alert" hidden></p>
    <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full bx-submit" type="submit">Email me a code</button>
    <p class="bx-small">Signing up here, straight on SalesDesk, doesn’t tie you to any broker. See our <a href="/privacy">Privacy Policy</a>.</p>
  </form>
  <form class="bx-step" data-bx-step="code" novalidate hidden>
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <p class="bx-sheet__lead">We sent a 6-digit code to <strong data-bx-masked></strong>. It works for <?= SD_BUYER_CODE_MINUTES ?> minutes.</p>
    <label class="pub-form-label" for="bxCode">Code</label>
    <input class="pub-form-input bx-input bx-code" type="text" id="bxCode" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
    <p class="bx-error" data-bx-error role="alert" hidden></p>
    <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full bx-submit" type="submit">Confirm</button>
    <div class="bx-links">
      <button class="bx-link" type="button" data-bx-back>Change email</button>
      <button class="bx-link" type="button" data-bx-resend>Send it again</button>
    </div>
  </form>
</div>
<?php else: ?>

<?php if (!$buyerReady): ?>
<div class="login-heading">
  <h1>Sign in to <em>SalesDesk</em></h1>
  <p>Welcome back. Enter your credentials to continue.</p>
</div>
<?php else: ?>
<p class="bx-sheet__lead">For brokers, dealerships and sales executives.</p>
<?php endif; ?>

<?php if ($timeout): ?>
<div class="alert alert-warn">
  <i class="fa-solid fa-clock alert-icon"></i>
  Your session expired. Please sign in again.
</div>
<?php endif; ?>

<?php if ($reset): ?>
<div class="alert alert-success">
  <i class="fa-solid fa-circle-check alert-icon"></i>
  Password updated successfully. You can now sign in with your new password.
</div>
<?php endif; ?>

<?php if ($verified): ?>
<div class="alert alert-success">
  <i class="fa-solid fa-circle-check alert-icon"></i>
  Email verified. Welcome to SalesDesk — please sign in to continue.
</div>
<?php endif; ?>

<?php if ($error): ?>
<div class="alert alert-error">
  <i class="fa-solid fa-circle-exclamation alert-icon"></i>
  <?= htmlspecialchars($error) ?>
</div>
<?php endif; ?>

<?php if ($info): ?>
<div class="alert alert-info">
  <i class="fa-solid fa-circle-info alert-icon"></i>
  <?= htmlspecialchars($info) ?>
</div>
<?php endif; ?>

<!--
  LOADING-01: data-loading-label tells initAuthLoadingStates() what
  message to display inside the submit button while authentication is
  in progress. The page reloads on any server-side failure (redirect
  with ?error=…), which naturally resets the button to its original state.
-->
<form method="POST" action="/auth/authentication.php?action=login" novalidate
      data-loading-label="Signing in…">
  <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
  <?php if ($redirectAfterLogin): ?>
  <input type="hidden" name="redirect_after_login" value="<?= htmlspecialchars($redirectAfterLogin) ?>">
  <?php endif; ?>

  <div class="fgroup">
    <label class="flabel" for="email">Email address</label>
    <input class="finput" type="email" id="email" name="email"
           required autocomplete="email" autofocus
           placeholder="you@example.com">
  </div>

  <div class="fgroup">
    <label class="flabel" for="password">Password</label>
    <div class="pw-wrap">
      <input class="finput" type="password" id="password" name="password"
             required autocomplete="current-password">
      <button type="button" class="pw-toggle" data-pw-toggle="password" aria-label="Show password">
        <i class="fa-regular fa-eye"></i>
      </button>
    </div>
  </div>

  <button class="btn-auth" type="submit">
    Sign in <i class="fa-solid fa-arrow-right"></i>
  </button>

  <div class="login-footer">
    <a href="/auth/reset_password.php">Forgot password?</a>
    <a href="/auth/register.php"><?= $buyerReady ? 'Register as a broker or dealership' : 'Create account' ?></a>
  </div>
</form>
<?php endif; ?>

<?php
$cardContent = ob_get_clean();
require_once '../views/layout-auth.php';
