<?php
/**
 * SalesDesk — Broker: Your reach (paid distribution step 2, 0039; includes/reach.php).
 *
 * The broker adds their social accounts (link + followers); SalesDesk checks each one. Shows their reach (verified
 * followers + desk car views, 90 days), leads (90 days), their badge and what the next level needs. Badges come with
 * plans that can receive pushes (Pro, Elite); anyone can add accounts.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/reach.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$userId = (int) $_SESSION['user_id'];
$self   = '/app/broker/reach';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save') {
        [$ok, $msg] = sdReachSaveAccount($userId, (string) ($_POST['platform'] ?? ''), (string) ($_POST['profile_url'] ?? ''), (string) ($_POST['followers'] ?? ''));
    } elseif ($action === 'remove') {
        [$ok, $msg] = sdReachRemoveAccount($userId, (string) ($_POST['platform'] ?? ''));
    } else {
        [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self . (!$ok && $action === 'save' ? '?edit=' . rawurlencode((string) ($_POST['platform'] ?? '')) . '#reachForm' : ''));
}

$ready    = sdReachReady();
$accounts = $ready ? sdReachAccounts($userId) : [];
$num      = $ready ? sdReachNumbers($userId) : null;
$stored   = $ready ? sdReachStored($userId) : null;
$level    = (string) ($stored['level'] ?? 'none');
$edit     = isset(SD_REACH_PLATFORMS[$_GET['edit'] ?? '']) ? (string) $_GET['edit'] : '';
$editRow  = $edit !== '' ? ($accounts[$edit] ?? null) : null;
$csrf     = generateCSRFToken();
$fmt      = static fn(int $n): string => number_format($n, 0, '.', ' ');

ob_start();
?>
<?= sdUiPageHeader('Your *reach*', 'Show dealerships how many people your desk reaches. Only accounts SalesDesk has checked count.') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Reach isn’t on yet', 'You’ll be able to add your social accounts here soon.', [], 'fa-solid fa-bullhorn') ?>
<?php else: ?>

<?php if (!$num['eligible']): ?>
<?= sdUiCard('Badges come with *Pro and Elite*',
    '<p class="reach-levels__note reach-plan__text">Add your accounts now. Your badge starts as soon as you’re on Pro or Elite.</p>'
    . sdUiButton('See plans', '/app/broker/plan', 'secondary', 'fa-solid fa-gem'), '', 'reach-note') ?>
<?php endif; ?>

<div class="ui-stats">
  <?= sdUiStat($fmt($num['reach']), 'Reach', $fmt($num['verified_followers']) . ' followers + ' . $fmt($num['car_views_90']) . ' desk views', null, 'blue') ?>
  <?= sdUiStat($fmt($num['leads_90']), 'Leads', 'Last ' . SD_REACH_WINDOW_DAYS . ' days', '/app/broker/leads', 'green') ?>
  <?= sdUiStat($level !== 'none' ? SD_REACH_LEVELS[$level]['label'] : 'None yet', 'Badge',
      !empty($stored['grace_until']) ? 'Kept until ' . date('j M', strtotime((string) $stored['grace_until']))
      : ($num['eligible'] && $num['level'] !== $level ? 'Updates tonight' : 'Updated nightly'), null, 'amber') ?>
</div>

<?php
$next = $num['eligible'] ? sdReachNextLevel(sdReachLevelRank($num['level']) >= sdReachLevelRank($level) ? $num['level'] : $level) : 'silver';
if ($next !== null):
    $nl = SD_REACH_LEVELS[$next];
    $needReach = max(0, $nl['reach'] - $num['reach']);
    $needLeads = max(0, $nl['leads'] - $num['leads_90']); ?>
<div class="ui-list reach-note">
  <?= sdUiRow(['icon' => 'fa-solid fa-chart-line', 'title' => 'Next: ' . $nl['label'],
      'sub' => $fmt($nl['reach']) . ' reach and ' . $nl['leads'] . ' leads in ' . SD_REACH_WINDOW_DAYS . ' days',
      'meta' => array_values(array_filter([$needReach > 0 ? $fmt($needReach) . ' more reach' : 'Reach done',
                                           $needLeads > 0 ? $needLeads . ' more lead' . ($needLeads === 1 ? '' : 's') : 'Leads done']))]) ?>
</div>
<?php endif; ?>

<section aria-labelledby="reachAccounts">
  <h2 class="ui-section-title" id="reachAccounts">Your accounts</h2>
  <?php if (!$accounts): ?>
  <?= sdUiEmpty('No accounts yet', 'Add your YouTube, TikTok, X, Facebook, Instagram or LinkedIn. We check each one against the profile, usually within two working days.', [], 'fa-solid fa-share-nodes') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($accounts as $pf => $a):
      $pill = match ($a['status']) {
          'verified' => sdUiPill('verified', 'Checked', 'green'),
          'rejected' => sdUiPill('rejected', 'Not accepted', 'red'),
          default    => sdUiPill('pending', $a['followers_verified'] !== null ? 'Being rechecked' : 'Waiting for a check', 'amber'),
      };
      $meta = ['You said ' . $fmt((int) $a['followers_claimed'])];
      if ($a['followers_verified'] !== null) { $meta[] = $fmt((int) $a['followers_verified']) . ' counted'; }
      if ($a['status'] === 'rejected' && $a['review_note']) { $meta[] = (string) $a['review_note']; } ?>
    <?= sdUiRow(['icon' => 'fa-solid fa-share-nodes', 'title' => SD_REACH_PLATFORMS[$pf]['label'],
        'sub' => preg_replace('#^https?://(www\.)?#', '', (string) $a['profile_url']), 'meta' => $meta, 'pill' => $pill,
        'href' => $self . '?edit=' . $pf . '#reachForm', 'active' => $edit === $pf]) ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php
$pfOptions = '';
foreach (SD_REACH_PLATFORMS as $k => $p) {
    $pfOptions .= '<option value="' . $k . '"' . ($edit === $k ? ' selected' : '') . '>' . htmlspecialchars($p['label'])
                . (isset($accounts[$k]) && $edit !== $k ? ' (added)' : '') . '</option>';
}
?>
<?= sdUiCard($editRow ? 'Update *' . SD_REACH_PLATFORMS[$edit]['label'] . '*' : 'Add an *account*',
    '<form method="post" action="' . $self . '" id="reachForm">'
    . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '"><input type="hidden" name="action" value="save">'
    . sdUiField('Platform', '<select class="ui-input" id="rfPlatform" name="platform" required>' . $pfOptions . '</select>', 'rfPlatform')
    . sdUiField('Link to your profile', '<input class="ui-input" id="rfUrl" name="profile_url" type="text" inputmode="url" autocapitalize="off" spellcheck="false" required maxlength="255" placeholder="https://www.tiktok.com/@yourname" value="' . htmlspecialchars((string) ($editRow['profile_url'] ?? '')) . '">', 'rfUrl', 'Copy it from your profile page, so we can check it.')
    . sdUiField('Followers', '<input class="ui-input" id="rfFollowers" name="followers" inputmode="numeric" required maxlength="12" placeholder="12500" value="' . htmlspecialchars($editRow ? (string) $editRow['followers_claimed'] : '') . '">', 'rfFollowers', 'As your profile shows it today. A change is checked again.')
    . '<div class="reach-form__actions">' . sdUiButton($editRow ? 'Save changes' : 'Add account', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) . '</div>'
    . '</form>'
    . ($editRow ? '<div class="reach-form__remove">' . sdUiPostButton('Remove ' . SD_REACH_PLATFORMS[$edit]['label'], ['csrf_token' => $csrf, 'action' => 'remove', 'platform' => $edit], 'ghost', 'fa-solid fa-xmark',
        sdUiConfirmAttrs('Remove ' . SD_REACH_PLATFORMS[$edit]['label'] . '?', 'Its followers stop counting towards your reach tonight.', 'Remove'), $self) . '</div>' : ''),
    'Each account is checked against the profile before its followers count.', 'reach-form') ?>

<?php
$levelsHtml = '<ul class="reach-levels">';
foreach (array_reverse(SD_REACH_LEVELS, true) as $k => $l) {
    $levelsHtml .= '<li>' . sdReachBadgeHtml($k) . '<span>' . $fmt($l['reach']) . ' reach and ' . $l['leads'] . ' leads</span></li>';
}
$levelsHtml .= '</ul><p class="reach-levels__note">Reach = your checked followers on all your accounts added together, plus views of the cars on your desk. '
    . 'Both numbers count over the last ' . SD_REACH_WINDOW_DAYS . ' days. If they fall below your level, you keep the badge for '
    . SD_REACH_GRACE_DAYS . ' more days. Accounts are checked again every ' . SD_REACH_RECHECK_DAYS . ' days.</p>';
?>
<?= sdUiCard('How *badges* work', $levelsHtml, '', 'reach-how') ?>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Your reach';
$pageStyles  = ['/assets/css/reach.css'];
require_once '../../views/layout-app.php';
