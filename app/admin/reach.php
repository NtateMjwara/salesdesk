<?php
/**
 * SalesDesk — Admin: Reach checks (paid distribution step 2, 0039; includes/reach.php). Superadmins only.
 *
 * Brokers' social accounts waiting for a check, oldest first: new ones, changed ones, and ones due for their 90-day
 * check. Open the profile, compare the follower count, then verify (with the count you saw) or say why it's not
 * accepted. Every decision is audited and the broker is notified.
 *
 * Phase 9 of the new pricing (0056): brokers can sign in to YouTube, TikTok, X, Facebook or Instagram instead, and the
 * count is read from the platform with no check here. "Sign-in apps" shows which platforms have a SalesDesk app
 * (includes/social.config.php) and the address to register with each.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/reach.php';
require_once '../../includes/social_signin.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/superadmin.php';
requireSuperadmin();   // platform-wide page

$actorId = (int) $_SESSION['user_id'];
$self    = '/app/admin/reach';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    [$ok, $msg] = sdReachReview((int) ($_POST['account_id'] ?? 0), (string) ($_POST['decision'] ?? ''),
        (string) ($_POST['followers'] ?? ''), (string) ($_POST['reason'] ?? ''), $actorId);
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self);
}

$ready   = sdReachReady();
$pending = $ready ? sdReachPendingAccounts() : [];
$total   = $ready ? sdReachPendingCount() : 0;
$badges  = $ready ? Database::getInstance()->query("SELECT level, COUNT(*) FROM broker_reach WHERE level <> 'none' GROUP BY level")->fetchAll(PDO::FETCH_KEY_PAIR) : [];
$csrf    = generateCSRFToken();
$fmt     = static fn(int $n): string => number_format($n, 0, '.', ' ');
$social  = $ready && sdSocialReady();

ob_start();
?>
<?= sdUiPageHeader('Reach *checks*', 'Open each profile, compare the follower count, then verify it or say why not. Only checked followers count towards a broker’s badge.') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Reach isn’t on yet', 'Run database update 0039 in Database updates first.', [['Database updates', '/app/admin/migrations']], 'fa-solid fa-bullhorn') ?>
<?php else: ?>

<div class="ui-stats">
  <?= sdUiStat((string) $total, 'Waiting for a check', 'Oldest first', null, 'amber') ?>
  <?php foreach (array_reverse(SD_REACH_LEVELS, true) as $k => $l): ?>
  <?= sdUiStat((string) (int) ($badges[$k] ?? 0), $l['label'] . ' brokers', $fmt($l['reach']) . ' reach · ' . $l['leads'] . ' leads') ?>
  <?php endforeach; ?>
</div>

<?php if (!$pending): ?>
<?= sdUiEmpty('Nothing to check', 'New and changed accounts, and accounts due for their ' . SD_REACH_RECHECK_DAYS . '-day check, show up here.', [], 'fa-solid fa-circle-check', 'no-results') ?>
<?php else: foreach ($pending as $a):
    $label = SD_REACH_PLATFORMS[$a['platform']]['label'] ?? $a['platform'];
    $who   = trim((string) $a['broker_name']) !== '' ? $a['broker_name'] : $a['email']; ?>
<section class="ui-card reach-check" aria-label="<?= htmlspecialchars($label . ': ' . $who) ?>">
  <h2 class="ui-card__title"><?= htmlspecialchars($label) ?> · <?= htmlspecialchars($who) ?></h2>
  <a class="reach-check__link" href="<?= htmlspecialchars((string) $a['profile_url']) ?>" target="_blank" rel="noopener noreferrer nofollow">
    <?= htmlspecialchars(preg_replace('#^https?://(www\.)?#', '', (string) $a['profile_url'])) ?> <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
  <div class="reach-check__facts">
    <span>Says <strong><?= $fmt((int) $a['followers_claimed']) ?></strong> followers</span>
    <?php if ($a['followers_verified'] !== null): ?><span>Last checked <strong><?= $fmt((int) $a['followers_verified']) ?></strong><?= $a['verified_at'] ? ' on ' . date('j M Y', strtotime((string) $a['verified_at'])) : '' ?></span><?php endif; ?>
    <span>Sent <?= htmlspecialchars(date('j M, H:i', strtotime((string) $a['submitted_at']))) ?></span>
    <?php if ($a['review_note']): ?><span><?= htmlspecialchars((string) $a['review_note']) ?></span><?php endif; ?>
    <?php if (($a['verify_method'] ?? 'admin') === 'signin'): ?><span>Signed in<?= $a['platform_handle'] ? ' as <strong>' . htmlspecialchars((string) $a['platform_handle']) . '</strong>' : '' ?>; the broker has been asked to sign in again</span><?php endif; ?>
    <?php if ($a['desk_slug']): ?><span>Desk: <a href="/<?= htmlspecialchars(rawurlencode((string) $a['desk_slug'])) ?>/" target="_blank" rel="noopener"><?= htmlspecialchars((string) ($a['desk_name'] ?: $a['desk_slug'])) ?></a></span><?php endif; ?>
  </div>
  <div class="reach-check__row">
    <form method="post" action="<?= $self ?>" class="reach-check__row">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
      <input type="hidden" name="account_id" value="<?= (int) $a['id'] ?>">
      <input type="hidden" name="decision" value="verify">
      <?= sdUiField('Followers you saw', '<input class="ui-input" id="rcF' . (int) $a['id'] . '" name="followers" inputmode="numeric" maxlength="12" value="' . (int) $a['followers_claimed'] . '">', 'rcF' . (int) $a['id']) ?>
      <?= sdUiButton('Verify', null, 'secondary', 'fa-solid fa-check', ['type' => 'submit']) ?>
    </form>
    <?= sdUiReasonSheet('Not accepted', ['csrf_token' => $csrf, 'account_id' => (string) (int) $a['id'], 'decision' => 'reject'], [
        'action' => $self, 'required' => true, 'title' => 'Not accept this ' . $label . ' account?', 'ok' => 'Not accepted',
        'detail' => 'Its followers stop counting. The broker sees your reason and can fix the account.',
        'placeholder' => 'e.g. The link doesn’t show this broker, or the count is much lower than stated.']) ?>
  </div>
</section>
<?php endforeach; endif; ?>
<?php if ($total > count($pending)): ?><p class="reach-levels__note">Showing the oldest <?= count($pending) ?> of <?= $total ?>.</p><?php endif; ?>

<?php if ($social):
    $signedIn = (int) Database::getInstance()->query("SELECT COUNT(*) FROM broker_social_accounts WHERE verify_method = 'signin' AND status = 'verified'")->fetchColumn();
    $rows = '';
    foreach (SD_SOCIAL_PROVIDERS as $pf => $p) {
        $on = sdSocialConfigured($pf);
        $rows .= '<li><span><strong>' . htmlspecialchars($p['label']) . '</strong><span class="ui-field__help">' . htmlspecialchars($p['console']) . '</span></span>'
            . sdUiPill($on ? 'on' : 'off', $on ? 'Brokers can sign in' : 'No app yet', $on ? 'green' : 'grey') . '</li>';
    }
    $rows .= '<li><span><strong>LinkedIn</strong><span class="ui-field__help">LinkedIn doesn’t share a person’s follower count with apps, so LinkedIn accounts are always checked here.</span></span>'
        . sdUiPill('admin', 'Checked here', 'grey') . '</li>'; ?>
<?= sdUiCard('Sign-in *apps*',
    '<ul class="social-apps">' . $rows . '</ul>'
    . '<p class="reach-levels__note">Register this address as the redirect (callback) address in every platform’s app:'
    . '<span class="social-apps__uri">' . htmlspecialchars(sdSocialRedirectUri()) . '</span></p>'
    . '<p class="reach-levels__note">Each app’s client id and secret go in includes/social.config.php on the server (copy includes/social.config.example.php). '
    . 'A platform without an app shows no sign-in button; brokers add a link for a check here, as before. '
    . $fmt($signedIn) . ' signed-in account' . ($signedIn === 1 ? '' : 's') . ' counting now.</p>',
    'Brokers who sign in are counted straight from the platform, with no check here.', 'reach-note') ?>
<?php endif; ?>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Reach checks';
$pageStyles  = ['/assets/css/reach.css'];
require_once '../../views/layout-app.php';
