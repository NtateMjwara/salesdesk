<?php
/**
 * SalesDesk — Broker: Your reach (paid distribution step 2, 0039; includes/reach.php).
 *
 * The broker adds their social accounts (link + followers); SalesDesk checks each one. Shows their reach (verified
 * followers + desk car views, 90 days), leads (90 days), their badge and what the next level needs. Badges come with
 * plans that can receive pushes (Pro, Elite); anyone can add accounts.
 *
 * Phase 9 of the new pricing (0056): where SalesDesk has an app with the platform, the broker can sign in instead and
 * the follower count is read from the platform (includes/social_signin.php, back through /app/broker/social-callback).
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/reach.php';
require_once '../../includes/tiers.php';   // 0053: once the new pricing is live this page is "Your tier"
require_once '../../includes/social_signin.php';   // 0056: sign in to count followers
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
    } elseif ($action === 'signin') {
        [$ok, $msg] = sdSocialStart($userId, (string) ($_POST['platform'] ?? ''));
        if ($ok) {
            header('Location: ' . $msg, true, 303);   // the platform's own sign-in page
            exit;
        }
    } elseif ($action === 'choose') {
        [$ok, $msg] = sdSocialChoose($userId, (string) ($_POST['account'] ?? ''));
    } elseif ($action === 'choose_cancel') {
        sdSocialChoiceCancel();
        [$ok, $msg] = [true, 'Nothing was changed.'];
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
$tierView = $ready && sdNewPricingLive() && sdTiersReady();
$signins  = $ready ? sdSocialAvailable() : [];        // platforms with a SalesDesk app (0056)
$choice   = $signins ? sdSocialChoice($userId) : null; // Facebook: which of your Pages counts
if ($tierView) {
    $tRow  = sdTierRow($userId);
    $tier  = (string) ($tRow['tier'] ?? 'bronze');
    $tNum  = sdTierNumbers($userId);
    $thr   = sdTierThresholds();
    $date  = static fn(?string $d): string => $d ? date('j M Y', strtotime($d)) : '';
    $held  = !empty($tRow['hold_until']) && $tRow['hold_until'] >= date('Y-m-d');
    $tierSub = match (true) {
        $held                              => 'Set by SalesDesk',
        !empty($tRow['followers_audit_at']) => 'On followers until ' . $date($tRow['followers_audit_at']),
        $tier === 'bronze'                 => 'Every broker starts here',
        default                            => 'On ' . (SD_TIER_ROUTE_LABELS[$tRow['route'] ?? ''] ?? 'your numbers'),
    };
}

ob_start();
?>
<?= $tierView
    ? sdUiPageHeader('Your *tier*', 'Bronze, Silver and Gold are all free. Your verified followers, unique desk visitors or leads move you up.')
    : sdUiPageHeader('Your *reach*', 'Show dealerships how many people your desk reaches. Only accounts SalesDesk has checked count.') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Reach isn’t on yet', 'You’ll be able to add your social accounts here soon.', [], 'fa-solid fa-bullhorn') ?>
<?php else: ?>

<?php if ($tierView):
    // 0054: once verified leads are on, only leads the buyer confirmed count (once per buyer, not your own).
    $verified = sdLeadConfirmReady();
    $leadsLbl = $verified ? 'Confirmed leads' : 'Leads'; ?>

<div class="ui-stats">
  <?= sdUiStat(sdTierLabel($tier), 'Your tier', $tierSub, null, $tier === 'gold' ? 'amber' : ($tier === 'silver' ? 'blue' : '')) ?>
  <?= sdUiStat($fmt($tNum['visitors_90']), 'Unique desk visitors', 'Last ' . SD_TIER_WINDOW_DAYS . ' days, not counting you', null, 'green') ?>
  <?= sdUiStat($fmt($tNum['leads_90']), $leadsLbl, $verified ? 'Buyers who confirmed, last ' . SD_TIER_WINDOW_DAYS . ' days' : 'Last ' . SD_TIER_WINDOW_DAYS . ' days', '/app/broker/leads', 'green') ?>
  <?= sdUiStat($fmt($tNum['followers']), 'Verified followers', $signins ? 'Signed in, or checked by SalesDesk' : 'Accounts SalesDesk has checked', null, 'blue') ?>
</div>

<?php
// What the next tier needs (any one route), or what keeps Gold (visitors or leads).
$routeLine = static function (string $label, int $have, int $need) use ($fmt): string {
    $met = $have >= $need;
    return '<li class="' . ($met ? 'is-met' : '') . '"><span>' . htmlspecialchars($label) . '</span><strong>'
        . ($met ? 'Done (' . $fmt($have) . ')' : $fmt($have) . ' of ' . $fmt($need)) . '</strong></li>';
};
$next = $tier === 'bronze' ? 'silver' : ($tier === 'silver' ? 'gold' : null);
$notes = [];
if (!empty($tRow['followers_audit_at']) && !$held) {
    $notes[] = 'You reached ' . sdTierLabel($tier) . ' on followers. To keep it, your desk needs ' . $fmt($thr[$tier]['visitors'])
        . ' unique visitors or ' . $thr[$tier]['leads'] . ' leads by ' . $date($tRow['followers_audit_at']) . '.';
}
if ((int) ($tRow['missed_checks'] ?? 0) > 0 && !$held) {
    $notes[] = 'Your desk missed this month’s check for ' . sdTierLabel($tier) . '. If it misses next month’s too, your tier moves down.';
}
if ($held) {
    $notes[] = 'SalesDesk has set your tier until ' . $date($tRow['hold_until']) . '. After that it follows your numbers again.';
}
if ((int) ($tRow['followers_off'] ?? 0) === 1) {
    $notes[] = 'Followers no longer move you up, because a tier you reached on followers wasn’t backed by visitors or leads in time.';
}
$body = '';
if ($next) {
    $body .= '<p class="reach-levels__note reach-plan__text">Reach any one of these:</p><ul class="tier-routes">'
        . ((int) ($tRow['followers_off'] ?? 0) === 1 ? '' : $routeLine('Verified followers', $tNum['followers'], $thr[$next]['followers']))
        . $routeLine('Unique desk visitors, last ' . SD_TIER_WINDOW_DAYS . ' days', $tNum['visitors_90'], $thr[$next]['visitors'])
        . $routeLine($leadsLbl . ', last ' . SD_TIER_WINDOW_DAYS . ' days', $tNum['leads_90'], $thr[$next]['leads']) . '</ul>'
        . '<p class="reach-levels__note">You move up the night you reach one.</p>';
}
if ($tier !== 'bronze') {
    $body .= '<p class="reach-levels__note reach-plan__text">To keep ' . sdTierLabel($tier) . ' at the monthly check, either of these:</p><ul class="tier-routes">'
        . $routeLine('Unique desk visitors, last ' . SD_TIER_WINDOW_DAYS . ' days', $tNum['visitors_90'], $thr[$tier]['visitors'])
        . $routeLine($leadsLbl . ', last ' . SD_TIER_WINDOW_DAYS . ' days', $tNum['leads_90'], $thr[$tier]['leads']) . '</ul>';
}
foreach ($notes as $note) {
    $body .= '<p class="reach-levels__note">' . htmlspecialchars($note) . '</p>';
}
?>
<?= sdUiCard($next ? 'Next: *' . sdTierLabel($next) . '*' : 'You’re on *Gold*', $body, '', 'reach-note') ?>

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
<?php endif; /* tier view */ ?>

<?php if ($choice):
    $opts = '';
    foreach ($choice['accounts'] as $i => $acc) {
        $opts .= '<label class="social-choose__opt"><input type="radio" name="account" value="' . htmlspecialchars((string) $acc['id']) . '"' . ($i === 0 ? ' checked' : '') . ' required>'
            . '<span><strong>' . htmlspecialchars((string) $acc['handle']) . '</strong> · ' . $fmt((int) $acc['followers']) . ' followers</span></label>';
    } ?>
<?= sdUiCard('Which *' . SD_SOCIAL_PROVIDERS[$choice['platform']]['label'] . ' Page* is yours?',
    '<form method="post" action="' . $self . '" id="socialChoose">'
    . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '"><input type="hidden" name="action" value="choose">'
    . '<fieldset class="social-choose"><legend class="sr-only">Your Pages</legend>' . $opts . '</fieldset>'
    . '<div class="reach-form__actions">' . sdUiButton('Count this Page', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) . '</div></form>'
    . '<div class="reach-form__remove">' . sdUiPostButton('Cancel', ['csrf_token' => $csrf, 'action' => 'choose_cancel'], 'ghost', 'fa-solid fa-xmark', '', $self) . '</div>',
    'You manage more than one Page. One Page counts for one desk.', 'reach-note') ?>
<?php endif; ?>

<?php if ($signins):
    $btns = '';
    foreach ($signins as $pf) {
        $btns .= sdUiButton(SD_SOCIAL_PROVIDERS[$pf]['label'], null, 'secondary', '', ['type' => 'submit', 'name' => 'platform', 'value' => $pf]);
    } ?>
<?= sdUiCard('Sign in to *count your followers*',
    '<form method="post" action="' . $self . '" class="social-signin">'
    . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '"><input type="hidden" name="action" value="signin">'
    . '<div class="social-signin__btns">' . $btns . '</div></form>'
    . '<p class="reach-levels__note">The platform asks you to let SalesDesk read your public profile. SalesDesk reads your follower count once and keeps '
    . 'nothing else: it can’t post or see your messages. Your followers count the moment you’ve signed in, with no wait for a check. '
    . 'Every ' . SD_REACH_RECHECK_DAYS . ' days we ask you to sign in again to refresh the count.</p>',
    '', 'reach-note') ?>
<?php endif; ?>

<section aria-labelledby="reachAccounts">
  <h2 class="ui-section-title" id="reachAccounts">Your accounts</h2>
  <?php if (!$accounts): ?>
  <?= sdUiEmpty('No accounts yet', 'Add your YouTube, TikTok, X, Facebook, Instagram or LinkedIn. We check each one against the profile, usually within two working days.', [], 'fa-solid fa-share-nodes') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($accounts as $pf => $a):
      $signedIn = ($a['verify_method'] ?? 'admin') === 'signin';
      $pill = match (true) {
          $a['status'] === 'verified' && $signedIn => sdUiPill('signed_in', 'Signed in', 'green'),
          $a['status'] === 'verified'              => sdUiPill('verified', 'Checked', 'green'),
          $a['status'] === 'rejected'              => sdUiPill('rejected', 'Not accepted', 'red'),
          $signedIn && in_array($pf, $signins, true) => sdUiPill('pending', 'Sign in again', 'amber'),
          default => sdUiPill('pending', $a['followers_verified'] !== null ? 'Being rechecked' : 'Waiting for a check', 'amber'),
      };
      if ($signedIn) {
          $handle = (string) ($a['platform_handle'] ?? '');
          $meta = array_values(array_filter([$handle !== '' && stripos((string) $a['profile_url'], ltrim($handle, '@')) === false ? $handle : '',
              'Read from ' . SD_REACH_PLATFORMS[$pf]['label'] . ' on ' . date('j M Y', strtotime((string) $a['signed_in_at']))]));
      } else {
          $meta = ['You said ' . $fmt((int) $a['followers_claimed'])];
      }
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
    $signins ? 'Or add a link and SalesDesk checks it against the profile before its followers count. LinkedIn, and accounts '
        . 'a platform won’t share a count for, are checked this way.'
             : 'Each account is checked against the profile before its followers count.', 'reach-form') ?>

<?php if ($tierView):
$cell = static fn(int $n): string => number_format($n, 0, '.', ' ');
$verified = sdLeadConfirmReady();
$howHtml = '<div class="ui-table-wrap"><table class="tier-table"><thead><tr><th scope="col">Any one of</th><th scope="col">Silver</th><th scope="col">Gold</th></tr></thead><tbody>'
    . '<tr><td>Verified followers, all your accounts</td><td>' . $cell($thr['silver']['followers']) . '</td><td>' . $cell($thr['gold']['followers']) . '</td></tr>'
    . '<tr><td>Unique desk visitors, last ' . SD_TIER_WINDOW_DAYS . ' days</td><td>' . $cell($thr['silver']['visitors']) . '</td><td>' . $cell($thr['gold']['visitors']) . '</td></tr>'
    . '<tr><td>' . ($verified ? 'Confirmed leads' : 'Leads') . ', last ' . SD_TIER_WINDOW_DAYS . ' days</td><td>' . $cell($thr['silver']['leads']) . '</td><td>' . $cell($thr['gold']['leads']) . '</td></tr>'
    . '</tbody></table></div>'
    . '<p class="reach-levels__note">You move up the night you reach any one. Visitors and leads keep a tier: on the 1st of each month your '
    . 'desk needs that tier’s visitors or leads, and after two missed checks in a row your tier moves down. A tier reached on followers '
    . 'is yours for ' . SD_TIER_FOLLOWER_AUDIT_DAYS . ' days; after that it needs visitors or leads. Your own visits to your desk don’t count. '
    . ($verified ? 'A lead counts when the buyer confirms their email with the code we send them, once per buyer; enquiries from your own '
        . 'phone, email or browser don’t count. ' : '')
    . 'Accounts are checked again every ' . SD_REACH_RECHECK_DAYS . ' days.</p>';
?>
<?= sdUiCard('How *tiers* work', $howHtml, '', 'reach-how') ?>
<?php else: ?>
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
<?php endif; /* tier view */ ?>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = $tierView ? 'Your tier' : 'Your reach';
$pageStyles  = ['/assets/css/reach.css'];
require_once '../../views/layout-app.php';
