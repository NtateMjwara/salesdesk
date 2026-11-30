<?php
/**
 * SalesDesk — weekly stock email: turn it off (or back on) from the email's link. 0031.
 * Route: /auth/email-preferences?t={unsubscribe_token}  (auth/ is never a desk slug)
 *
 * No login needed: the token in the link identifies the broker. Opening the link only shows a
 * button (mail scanners that open links can't unsubscribe anyone); pressing it posts back here.
 * Mail apps' own unsubscribe button uses api/email/stock-unsubscribe.php instead (one-click).
 * POPIA: turning it off works at once, and the page says how to turn it back on.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/stock_digest.php';

applyCachePolicy('auth');   // personal page: never cached

$token  = (string) ($_POST['t'] ?? $_GET['t'] ?? '');
$broker = sdStockDigestByToken($token);
$done   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    if ($broker) {
        $off = ($_POST['choice'] ?? '') !== 'on';
        [$ok, $done] = sdStockDigestSetOptOut((int) $broker['user_id'], $off, 'email_link');
        $broker = sdStockDigestByToken($token);
    }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$pageTitle         = 'Weekly stock emails | SalesDesk';
$ogTitle           = 'Weekly stock emails';
$ogDescription     = 'Turn the weekly SalesDesk new-stock email for brokers off or on.';
$canonicalUrl      = SITE_URL . '/auth/email-preferences';
$metaRobotsNoindex = true;
$layoutVariant     = 'narrow';
$includeBrowseCss  = false;
$includeHowItWorksCss = false;
$extraCss          = '<link rel="stylesheet" href="/assets/css/email-preferences.css?v=' . date('Ymd') . '">' . "\n";

ob_start();
?>
<section class="su-panel">
<?php if (!$broker): ?>
  <h1 class="su-title">This link doesn’t work any more</h1>
  <p class="su-text">It may be from an old email. Log in and go to <strong>Settings → Emails</strong> to turn the weekly stock email off or on.</p>
  <a class="pub-btn pub-btn-primary" href="/auth/login?next=<?= $e(rawurlencode('/app/settings?section=emails')) ?>">Log in to SalesDesk</a>
<?php else: $off = (bool) $broker['opted_out']; ?>
  <?php if ($done !== ''): ?><p class="pub-alert pub-alert--info" role="status"><?= $e($done) ?></p><?php endif; ?>
  <h1 class="su-title"><?= $off ? 'Weekly stock emails are off' : 'Stop the weekly stock email?' ?></h1>
  <p class="su-text">
    <?= $off
        ? 'We won’t send ' . $e($broker['email']) . ' the Monday list of new cars for your desk. Other account emails (leads, payouts) still arrive.'
        : 'Every Monday we email ' . $e($broker['email']) . ' the new cars at the dealerships you work with. You can turn it off here, and back on any time.' ?>
  </p>
  <form method="post" action="/auth/email-preferences">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="t" value="<?= $e($token) ?>">
    <input type="hidden" name="choice" value="<?= $off ? 'on' : 'off' ?>">
    <button type="submit" class="pub-btn <?= $off ? 'pub-btn-ghost' : 'pub-btn-primary' ?>"><?= $off ? 'Turn them back on' : 'Stop these emails' ?></button>
  </form>
<?php endif; ?>
</section>
<?php
$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
