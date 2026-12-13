<?php
/**
 * SalesDesk — turn announcement emails off or back on (0065, includes/announcements.php).
 * Route: /auth/announcement-emails?t={token}  (the link at the foot of every announcement email)
 *
 * Opening the link only shows a button (mail scanners that open links can't change anything); pressing it posts back
 * here. Mail apps' own unsubscribe button uses api/email/announcement-unsubscribe.php (one-click). Announcements still
 * show in SalesDesk, and account emails (leads, payouts, sign-in codes) still arrive.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/csrf.php';
require_once '../includes/assets.php';
require_once '../includes/announcements.php';

applyCachePolicy('auth');   // personal page: never cached

$token = (string) ($_POST['t'] ?? $_GET['t'] ?? '');
$prefs = sdAnnPrefsByToken($token);
$done  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    if ($prefs) {
        [, $done] = sdAnnSetEmailsOff((int) $prefs['user_id'], ($_POST['emails'] ?? '') === 'off', 'email_link');
        $prefs = sdAnnPrefsByToken($token);
    }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$pageTitle         = 'Announcement emails | SalesDesk';
$ogTitle           = 'Announcement emails';
$ogDescription     = 'Choose whether SalesDesk emails you its announcements.';
$canonicalUrl      = SITE_URL . '/auth/announcement-emails';
$metaRobotsNoindex = true;
$layoutVariant     = 'narrow';
$includeBrowseCss  = false;
$includeHowItWorksCss = false;
$extraCss          = '<link rel="stylesheet" href="' . sdAsset('/assets/css/email-preferences.css') . '">' . "\n";

ob_start();
?>
<section class="su-panel">
<?php if (!$prefs): ?>
  <h1 class="su-title">This link doesn’t work any more</h1>
  <p class="su-text">Sign in to SalesDesk to see announcements, or email <a href="mailto:<?= $e(SD_COMMS_REPLY_TO) ?>"><?= $e(SD_COMMS_REPLY_TO) ?></a> and we’ll stop announcement emails for you.</p>
<?php else: ?>
  <?php if ($done !== ''): ?><p class="pub-alert pub-alert--info" role="status"><?= $e($done) ?></p><?php endif; ?>
  <?php if ((int) $prefs['announcements_off'] === 1): ?>
    <h1 class="su-title">Announcement emails are off</h1>
    <p class="su-text">We won’t email <?= $e($prefs['email']) ?> our announcements. You’ll still see them when you sign in to SalesDesk, and account emails (leads, payouts, sign-in codes) still arrive.</p>
    <form method="post" action="/auth/announcement-emails">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="t" value="<?= $e($token) ?>">
      <input type="hidden" name="emails" value="on">
      <button type="submit" class="pub-btn pub-btn-ghost">Turn them back on</button>
    </form>
  <?php else: ?>
    <h1 class="su-title">Stop announcement emails?</h1>
    <p class="su-text">We email <?= $e($prefs['email']) ?> when SalesDesk has news for everyone, such as a new feature or a change to how things work. If you turn these off, you’ll still see announcements when you sign in, and account emails (leads, payouts, sign-in codes) still arrive.</p>
    <form method="post" action="/auth/announcement-emails">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="t" value="<?= $e($token) ?>">
      <input type="hidden" name="emails" value="off">
      <button type="submit" class="pub-btn pub-btn-primary">Stop announcement emails</button>
    </form>
  <?php endif; ?>
<?php endif; ?>
</section>
<?php
$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
