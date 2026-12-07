<?php
/**
 * SalesDesk — Admin: Broker tiers (new pricing, phase 3, 0053; includes/tiers.php). Superadmins only.
 *
 * Every broker's tier (Bronze / Silver / Gold) and the numbers behind it: verified followers, unique desk visitors and
 * leads over 90 days. Worked out every night. Until the new pricing is live this is a preview: brokers don't see tiers
 * and their plan doesn't change. A superadmin can set a broker's tier by hand (with a reason, optionally held until a
 * date), end a hold, and let followers count again for a broker who failed a follower audit. Everything is audited.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/tiers.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/superadmin.php';
requireSuperadmin();   // platform-wide page

$actorId = (int) $_SESSION['user_id'];
$self    = '/app/admin/tiers';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $uid    = (int) ($_POST['user_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    [$ok, $msg] = match ($action) {
        'set'     => sdTierSetByAdmin($uid, (string) ($_POST['tier'] ?? ''), (string) ($_POST['reason'] ?? ''),
                         (string) ($_POST['hold_until'] ?? ''), !empty($_POST['followers_on']), $actorId),
        'release' => sdTierReleaseHold($uid, $actorId),
        default   => [false, 'Something went wrong. Please try again.'],
    };
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self . '?id=' . $uid . '#tierSet');
}

$ready   = sdTiersReady();
$live    = sdNewPricingLive();
$filters = ['tier' => isset(SD_TIERS[$_GET['tier'] ?? '']) ? (string) $_GET['tier'] : '', 'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80)];
$list    = $ready ? sdTierList($filters) : [];
$counts  = $ready ? sdTierCounts() : ['bronze' => 0, 'silver' => 0, 'gold' => 0];
$thr     = sdTierThresholds();
$openId  = (int) ($_GET['id'] ?? 0);
$open    = $ready && $openId > 0 ? (sdTierList(['id' => $openId], 1)[0] ?? null) : null;
$csrf = generateCSRFToken();
$fmt  = static fn(int $n): string => number_format($n, 0, '.', ' ');
$date = static fn(?string $d): string => $d ? date('j M Y', strtotime($d)) : '';
$who  = static fn(array $r): string => trim((string) $r['name']) !== '' ? (string) $r['name'] : (string) $r['email'];
$how  = static function (array $r) use ($date): string {
    if (!empty($r['hold_until']) && $r['hold_until'] >= date('Y-m-d')) {
        return 'Held until ' . $date($r['hold_until']);
    }
    if (!empty($r['followers_audit_at'])) {
        return 'On followers: needs visitors or leads by ' . $date($r['followers_audit_at']);
    }
    if ($r['tier'] === 'bronze') {
        return '';
    }
    return 'On ' . (SD_TIER_ROUTE_LABELS[$r['route'] ?? ''] ?? 'its numbers');
};

ob_start();
?>
<?= sdUiPageHeader('Broker *tiers*', $live
    ? 'Every broker’s tier and the numbers behind it, worked out every night.'
    : 'A preview: brokers don’t see tiers, and their plan doesn’t change, until the new pricing is live. Worked out every night.',
    sdUiButton('Qualifying numbers', '/app/admin/plans#new-pricing', 'secondary', 'fa-solid fa-gem')) ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Broker tiers aren’t on yet', 'Run database update 0053 in Database updates first.', [['Database updates', '/app/admin/migrations']], 'fa-solid fa-trophy') ?>
<?php else: ?>

<div class="ui-stats">
  <?php foreach (['gold', 'silver', 'bronze'] as $k): ?>
  <?= sdUiStat($fmt($counts[$k]), SD_TIERS[$k]['label'] . ($live ? '' : ' (preview)'),
      $k === 'bronze' ? 'Everyone else' : $fmt($thr[$k]['followers']) . ' followers, ' . $fmt($thr[$k]['visitors']) . ' visitors or ' . $thr[$k]['leads'] . ' leads',
      $self . '?tier=' . $k, $k === 'gold' ? 'amber' : ($k === 'silver' ? 'blue' : '')) ?>
  <?php endforeach; ?>
</div>

<?php if ($open):
    $held = !empty($open['hold_until']) && $open['hold_until'] >= date('Y-m-d'); ?>
<section class="ui-card tier-open" id="tierSet" aria-labelledby="tierOpenTitle">
  <h2 class="ui-card__title" id="tierOpenTitle"><?= htmlspecialchars($who($open)) ?> <?= sdTierBadgeHtml((string) $open['tier']) ?></h2>
  <div class="reach-check__facts">
    <span><strong><?= $fmt((int) $open['followers']) ?></strong> verified followers</span>
    <span><strong><?= $fmt((int) $open['visitors_90']) ?></strong> unique desk <?= (int) $open['visitors_90'] === 1 ? 'visitor' : 'visitors' ?> (90 days)</span>
    <span><strong><?= (int) $open['leads_90'] ?></strong> <?= sdLeadConfirmReady() ? 'confirmed ' : '' ?><?= (int) $open['leads_90'] === 1 ? 'lead' : 'leads' ?> (90 days)</span>
    <?php if ($open['desk_slug']): ?><span>Desk: <a href="/<?= htmlspecialchars(rawurlencode((string) $open['desk_slug'])) ?>/" target="_blank" rel="noopener"><?= htmlspecialchars((string) ($open['desk_name'] ?: $open['desk_slug'])) ?></a></span><?php endif; ?>
  </div>
  <p class="reach-levels__note tier-open__how"><?= htmlspecialchars(implode(' · ', array_filter([
      $how($open),
      $open['tier_since'] ? 'Since ' . $date($open['tier_since']) : '',
      (int) $open['missed_checks'] > 0 ? 'Missed ' . (int) $open['missed_checks'] . ' monthly check' . ((int) $open['missed_checks'] === 1 ? '' : 's') : '',
      (int) $open['followers_off'] === 1 ? 'Followers no longer promote (failed a follower audit)' : '',
      $held && $open['hold_reason'] ? 'Reason: ' . $open['hold_reason'] : '',
      $open['computed_at'] ? 'Worked out ' . date('j M, H:i', strtotime((string) $open['computed_at'])) : 'Not worked out yet (tonight)',
  ]))) ?></p>
  <?php if (sdLeadConfirmReady()):   // 0054: what's behind the lead number
      $lb = sdLeadConfirmBreakdown((int) $open['user_id'], SD_TIER_WINDOW_DAYS); ?>
  <p class="reach-levels__note tier-open__leads">Desk leads in <?= SD_TIER_WINDOW_DAYS ?> days: <?= $lb['total'] ?> in all, <?= $lb['confirmed'] ?> confirmed by the buyer,
    <?= $lb['own'] ?> linked to the broker’s own phone, email or browser (never count). <?= $lb['counted'] ?> count today (one per buyer).</p>
  <?php endif; ?>
  <?php
  $tierOpts = '';
  foreach (SD_TIERS as $k => $t) { $tierOpts .= '<option value="' . $k . '"' . ($k === $open['tier'] ? ' selected' : '') . '>' . $t['label'] . '</option>'; }
  ?>
  <form method="post" action="<?= $self ?>" class="tier-form-set">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
    <input type="hidden" name="action" value="set">
    <input type="hidden" name="user_id" value="<?= (int) $open['user_id'] ?>">
    <?= sdUiField('Tier', '<select class="ui-input" id="tsTier" name="tier">' . $tierOpts . '</select>', 'tsTier') ?>
    <?= sdUiField('Hold until (optional)', '<input class="ui-input" id="tsHold" name="hold_until" type="date" min="' . date('Y-m-d', strtotime('+1 day')) . '">', 'tsHold',
        'No automatic change until then. Empty: the nightly and monthly checks carry on as usual.') ?>
    <?= sdUiField('Reason', '<input class="ui-input" id="tsReason" name="reason" required maxlength="255" placeholder="e.g. Launch partner, agreed with Sfiso">', 'tsReason', 'Kept in the audit log.') ?>
    <?php if ((int) $open['followers_off'] === 1): ?>
    <label class="tier-form-set__check"><input type="checkbox" name="followers_on" value="1"> Let followers count again</label>
    <?php endif; ?>
    <div class="tier-form-set__go"><?= sdUiButton('Set tier', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) ?></div>
  </form>
  <?php if ($held): ?>
  <div class="reach-form__remove"><?= sdUiPostButton('End the hold', ['csrf_token' => $csrf, 'action' => 'release', 'user_id' => (string) (int) $open['user_id']], 'ghost', 'fa-solid fa-xmark',
      sdUiConfirmAttrs('End the hold?', 'The tier follows the broker’s numbers again from tonight.', 'End the hold'), $self) ?></div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?= sdUiFilterBar([
    'action' => $self, 'params' => $filters,
    'search' => ['name' => 'q', 'placeholder' => 'Search brokers, desks or emails'],
    'fields' => [['name' => 'tier', 'label' => 'Tier', 'options' => ['' => 'All tiers', 'gold' => 'Gold', 'silver' => 'Silver', 'bronze' => 'Bronze']]],
    'count' => count($list), 'noun' => ['broker', 'brokers'],
]) ?>

<?php if (!$list): ?>
<?= sdUiEmpty('No brokers match', 'Try another tier or search.', [], 'fa-solid fa-trophy', 'no-results') ?>
<?php else: ?>
<div class="ui-list">
  <?php foreach ($list as $r): ?>
  <?= sdUiRow(['initials' => mb_strtoupper(mb_substr($who($r), 0, 1)), 'title' => $who($r),
      'sub' => (string) ($r['desk_name'] ?: $r['desk_slug']),
      'meta' => array_values(array_filter([
          $fmt((int) $r['followers']) . ' followers', $fmt((int) $r['visitors_90']) . ' visitors', (int) $r['leads_90'] . ((int) $r['leads_90'] === 1 ? ' lead' : ' leads'),
          $how($r), (int) $r['missed_checks'] > 0 ? 'Missed ' . (int) $r['missed_checks'] . ' check' . ((int) $r['missed_checks'] === 1 ? '' : 's') : '',
      ])),
      'pill' => sdTierBadgeHtml((string) $r['tier']), 'href' => $self . '?' . http_build_query(array_filter($filters + ['id' => (int) $r['user_id']])) . '#tierSet',
      'active' => (int) $r['user_id'] === $openId]) ?>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<p class="reach-levels__note">Visitors and leads count over the last <?= SD_TIER_WINDOW_DAYS ?> days. A broker moves up the night they qualify on any one
  route. Followers alone keep a tier for <?= SD_TIER_FOLLOWER_AUDIT_DAYS ?> days; after that it needs visitors or leads. On the 1st of each month a
  broker whose visitors and leads don’t support their tier misses the check; two misses in a row and they move down.</p>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Broker tiers';
$pageStyles  = ['/assets/css/reach.css'];
require_once '../../views/layout-app.php';
