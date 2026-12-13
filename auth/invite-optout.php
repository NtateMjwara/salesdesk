<?php
/**
 * SalesDesk — "Don't contact me again" from a broker invite (0064, includes/comms.php).
 * Route: /auth/invite-optout?t={token}
 *
 * Opening the link only shows a button (mail scanners that open links can't opt anyone out); pressing it posts back
 * here. Mail apps' own unsubscribe button uses api/email/invite-unsubscribe.php (one-click). The address goes on the
 * do-not-contact list at once, and is never invited again.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/csrf.php';
require_once '../includes/assets.php';
require_once '../includes/comms.php';

applyCachePolicy('auth');   // personal page: never cached

$token  = (string) ($_POST['t'] ?? $_GET['t'] ?? '');
$invite = sdCommsInviteByToken($token);
$done   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    if ($invite) {
        [, $done] = sdCommsOptOut($token, 'email_link');
        $invite = sdCommsInviteByToken($token);
    }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
// After 7 days the invite keeps no address (0065), so the page says "your address" instead.
$who = ($invite && !empty($invite['email'])) ? $e($invite['email']) : 'Your address';
$whoTo = ($invite && !empty($invite['email'])) ? $e($invite['email']) : 'you';
$pageTitle         = 'Invitation emails | SalesDesk';
$ogTitle           = 'Invitation emails';
$ogDescription     = 'Ask SalesDesk not to contact you again.';
$canonicalUrl      = SITE_URL . '/auth/invite-optout';
$metaRobotsNoindex = true;
$layoutVariant     = 'narrow';
$includeBrowseCss  = false;
$includeHowItWorksCss = false;
$extraCss          = '<link rel="stylesheet" href="' . sdAsset('/assets/css/email-preferences.css') . '">' . "\n";

ob_start();
?>
<section class="su-panel">
<?php if (!$invite): ?>
  <h1 class="su-title">This link doesn’t work any more</h1>
  <p class="su-text">If you’d like us not to contact you, email <a href="mailto:<?= $e(SD_COMMS_REPLY_TO) ?>"><?= $e(SD_COMMS_REPLY_TO) ?></a> and we’ll take you off our list.</p>
<?php elseif ($invite['unsubscribed_at'] !== null): ?>
  <?php if ($done !== ''): ?><p class="pub-alert pub-alert--info" role="status"><?= $e($done) ?></p><?php endif; ?>
  <h1 class="su-title">We won’t contact you again</h1>
  <p class="su-text"><?= $who ?> is on our do-not-contact list, so you won’t get any more emails from SalesDesk. If you change your mind, you can still <a href="/brokers">join as a broker</a> whenever you like.</p>
<?php else: ?>
  <h1 class="su-title">Don’t want to hear from us?</h1>
  <p class="su-text">We sent <?= $whoTo ?> a one-off invitation to join SalesDesk as a broker. We won’t send another, but if you’d rather we never contact you, press the button and we’ll add you to our do-not-contact list.</p>
  <form method="post" action="/auth/invite-optout">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="t" value="<?= $e($token) ?>">
    <button type="submit" class="pub-btn pub-btn-primary">Don’t contact me again</button>
  </form>
<?php endif; ?>
</section>
<?php
$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
