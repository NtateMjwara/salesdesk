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

// 0070 / 0071 (docs/decisions/buyer-accounts.md, private-sellers.md): two tabs.
//   "Buying a car": a buyer signs in to My SalesDesk with an emailed code (the same code makes a new account).
//   "Selling a car": private sellers, brokers, sales executives and dealerships. Password sign-in for the portal, or
//   "Selling your own car? Email me a code instead" (?code=1). "Create a selling account" (?new=1) shows four cards:
//   Private seller (the code sign-up, then /account/sell/ asks their mobile number once), and Broker, Sales executive and
//   Dealership (today's registration wizard with that role chosen). ?pick= chooses a card (Brokers and Dealerships
//   homepages). Buyers' tab first, except for anything about the portal (an error, a timeout, a portal page to go
//   back to) or arriving from the Brokers or Dealerships homepage. ?as=pro (0070 links) is the selling tab.
require_once '../includes/buyer_accounts.php';
$buyerReady = sdBuyerAccountsReady();
require_once '../includes/private_sellers.php';
$sellReady  = sdPrivateReady();
if ($buyerReady && sdBuyerCurrent()) {
    redirect(!empty($_GET['code']) || ($_GET['role'] ?? '') === 'private' ? '/account/?tab=cars' : '/account/');
}
$as       = (string) ($_GET['as'] ?? '');
$cameFrom = (string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH);
$asPro    = !$buyerReady || in_array($as, ['pro', 'sell'], true)
         || ($as !== 'buyer' && ($error !== '' || $info !== '' || $timeout || $reset || $verified
             || str_starts_with($redirectAfterLogin, '/app') || in_array(rtrim($cameFrom, '/'), ['/brokers', '/dealers'], true)));
$signup   = !$asPro && !empty($_GET['signup']);
$buyerAfter = str_starts_with($redirectAfterLogin, '/') && !str_starts_with($redirectAfterLogin, '/app') && !str_starts_with($redirectAfterLogin, '//')
            ? $redirectAfterLogin : '/account/';

// The selling tab's screens.
$sellRoles = [
    'private'    => ['Private seller', 'Sell your own car. Up to ' . SD_PRIVATE_MAX_CARS . ' cars at a time.', 'fa-user'],
    'broker'     => ['Broker', 'Run your own online showroom and earn commission.', 'fa-id-card'],
    'sales_exec' => ['Sales executive', 'Join your dealership’s team.', 'fa-user-tie'],
    'dealer'     => ['Dealership', 'List your stock and work your leads.', 'fa-building'],
];
if (!$sellReady) {
    unset($sellRoles['private']);
}
$sellNew   = $asPro && $buyerReady && !empty($_GET['new']);
$sellRole  = $sellNew && isset($sellRoles[$_GET['role'] ?? '']) ? (string) $_GET['role'] : '';
$sellPick  = $sellRole ?: (isset($sellRoles[$_GET['pick'] ?? '']) ? (string) $_GET['pick'] : '');
$sellCode  = $asPro && $sellReady && ($sellRole === 'private' || (!$sellNew && !empty($_GET['code'])));
$codeFlow  = !$asPro || $sellCode;
$codeAfter = $sellRole === 'private' ? '/account/sell/' : ($sellCode ? '/account/?tab=cars' : $buyerAfter);
$back      = $sellRole !== '' ? '/auth/login?as=sell&new=1&pick=' . $sellRole : ($sellCode ? '/auth/login?as=sell' : '');

$pageTitle = $signup ? 'Create your free account' : ($sellNew ? 'Create a selling account' : 'Sign in');
$cardMaxWidth = '460px';

ob_start();
?>

<?php if ($buyerReady): ?>
<div class="login-heading">
  <h1><?= htmlspecialchars($pageTitle) ?></h1>
</div>
<nav class="bx-tabs" aria-label="Who’s signing in">
  <a class="bx-tabs__tab" href="/auth/login?as=buyer<?= $redirectAfterLogin ? '&amp;redirect=' . rawurlencode($redirectAfterLogin) : '' ?>"<?= !$asPro ? ' aria-current="page"' : '' ?>>Buying a car</a>
  <a class="bx-tabs__tab" href="/auth/login?as=sell<?= $redirectAfterLogin ? '&amp;redirect=' . rawurlencode($redirectAfterLogin) : '' ?>"<?= $asPro ? ' aria-current="page"' : '' ?>>Selling a car</a>
</nav>
<?php endif; ?>

<?php if ($back !== ''): ?>
<a class="sl-back" href="<?= htmlspecialchars($back) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back</a>
<?php endif; ?>

<?php if ($codeFlow): ?>
<div class="bx-signin" data-buyer-flow data-after="<?= htmlspecialchars($codeAfter) ?>">
  <form class="bx-step" data-bx-step="email" novalidate>
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <?php if ($sellRole === 'private'): ?>
    <p class="bx-sheet__lead">Your email, and we’ll send a 6-digit code. Already buying on SalesDesk? Use the same email: selling is added to your account.</p>
    <?php else: ?>
    <p class="bx-sheet__lead">Enter your email and we’ll send you a 6-digit code. New here? The same code creates your account.</p>
    <?php endif; ?>
    <?php if ($signup || $sellRole === 'private'): ?>
    <label class="pub-form-label" for="bxName">First name<?= $sellRole === 'private' ? '' : ' <span class="bx-opt">(optional)</span>' ?></label>
    <input class="pub-form-input bx-input" type="text" id="bxName" name="first_name" autocomplete="given-name" maxlength="<?= SD_BUYER_NAME_MAX ?>"<?= $sellRole === 'private' ? ' required' : '' ?>>
    <?php endif; ?>
    <label class="pub-form-label" for="bxEmail">Email address</label>
    <input class="pub-form-input bx-input" type="email" id="bxEmail" name="email" autocomplete="email" inputmode="email" required autofocus>
    <?php
    // 0081: the broker who brought this buyer becomes theirs at sign-up, here too; with nobody known, maybe a desk to ask about.
    $loginDesk = $loginGuess = null;
    if (!$asPro && $sellRole !== 'private') {
        require_once __DIR__ . '/../includes/broker_memory.php';
        $loginDesk  = sdMemDeskForPage(null);
        $loginGuess = $loginDesk ? null : sdMemGuess(sdVisitorPeek());
    }
    if ($loginGuess): $sentByDesk = $loginGuess; $sentById = 'lgSentBy'; $sentByWhat = 'signup'; include __DIR__ . '/../views/partials/sent-by.php'; endif; ?>
    <p class="bx-error" data-bx-error role="alert" hidden></p>
    <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full bx-submit" type="submit">Email me a code</button>
    <?php if ($sellRole === 'private'): ?>
    <p class="bx-small">Your car is checked by SalesDesk before it shows. Your email and mobile number are never on your car’s page. See our <a href="/privacy">Privacy Policy</a>.</p>
    <?php elseif (!$asPro): ?>
    <p class="bx-small"><?php if ($loginDesk): ?>New here? You came to SalesDesk through <?= htmlspecialchars($loginDesk['name']) ?>, so they become your broker: for 6 months, enquiries you make on SalesDesk go to them.<?php elseif (!$loginGuess): ?>Signing up here, straight on SalesDesk, doesn’t tie you to any broker.<?php endif; ?> See our <a href="/privacy">Privacy Policy</a>.</p>
    <?php endif; ?>
  </form>
  <form class="bx-step" data-bx-step="code" novalidate hidden>
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <p class="bx-sheet__lead">We sent a 6-digit code to <strong data-bx-masked></strong>. It works for <?= SD_BUYER_CODE_MINUTES ?> minutes.</p>
    <label class="pub-form-label" for="bxCode">Code</label>
    <input class="pub-form-input bx-input bx-code" type="text" id="bxCode" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
    <p class="bx-error" data-bx-error role="alert" hidden></p>
    <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full bx-submit" type="submit"><?= $sellRole === 'private' ? 'Continue' : 'Sign in' ?></button>
    <div class="bx-links">
      <button class="bx-link" type="button" data-bx-back>Change email</button>
      <button class="bx-link" type="button" data-bx-resend>Send it again</button>
    </div>
  </form>
</div>

<?php elseif ($sellNew && $sellRole === ''): ?>
<p class="bx-sheet__lead">How do you sell?</p>
<form method="GET" action="/auth/login" class="sl-roles-form">
  <input type="hidden" name="as" value="sell">
  <input type="hidden" name="new" value="1">
  <fieldset class="sl-roles">
    <legend class="sr-only">How do you sell?</legend>
    <?php foreach ($sellRoles as $id => [$label, $text, $icon]): ?>
    <label class="sl-role">
      <input type="radio" name="role" value="<?= $id ?>"<?= $sellPick === $id ? ' checked' : '' ?> required>
      <span class="sl-role__card">
        <i class="fa-solid <?= $icon ?> sl-role__icon" aria-hidden="true"></i>
        <span class="sl-role__label"><?= htmlspecialchars($label) ?></span>
        <span class="sl-role__text"><?= htmlspecialchars($text) ?></span>
      </span>
    </label>
    <?php endforeach; ?>
  </fieldset>
  <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full" type="submit">Continue</button>
</form>
<p class="sl-switch">Already selling on SalesDesk? <a href="/auth/login?as=sell">Sign in</a></p>

<?php elseif ($sellNew): ?>
<?php
  $proNext = match ($sellRole) { 'sales_exec' => 'the dealership you work for', 'dealer' => 'your dealership’s details', default => 'your desk’s name' };
?>
<p class="bx-sheet__lead">Next is the registration you know today, with <strong><?= htmlspecialchars($sellRoles[$sellRole][0]) ?></strong> already chosen: your details, then <?= $proNext ?>.</p>
<a class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full" href="/auth/register?role=<?= $sellRole ?>">Continue to registration</a>

<?php else: ?>

<?php if (!$buyerReady): ?>
<div class="login-heading">
  <h1>Sign in to <em>SalesDesk</em></h1>
  <p>Welcome back. Enter your credentials to continue.</p>
</div>
<?php else: ?>
<p class="bx-sheet__lead"><?= $sellReady ? 'For private sellers, brokers, sales executives and dealerships.' : 'For brokers, dealerships and sales executives.' ?></p>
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
    <?php if (!$buyerReady): ?><a href="/auth/register.php">Create account</a><?php endif; ?>
  </div>
</form>
<?php if ($buyerReady): ?>
<?php if ($sellReady): ?>
<a class="pub-btn pub-btn-ghost pub-btn-full sl-code-btn" href="/auth/login?as=sell&amp;code=1">Selling your own car? Email me a code instead</a>
<?php endif; ?>
<p class="sl-switch">New to SalesDesk? <a href="/auth/login?as=sell&amp;new=1">Create a selling account</a></p>
<?php endif; ?>
<?php endif; ?>

<?php
$cardContent = ob_get_clean();
require_once '../views/layout-auth.php';
