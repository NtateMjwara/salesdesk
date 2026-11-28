<?php
/**
 * SalesDesk — Broker: My networks  (plans Phase 2b)
 * Route: /app/broker/networks
 *
 * A business network is a dealership's (or brand's) circle of brokers.
 * Brokers can join several, up to their plan's max_networks (pending
 * applications count). Joining never limits what they can list: any car
 * on SalesDesk can still go on their desk, and commission is always paid
 * to them in full. In a network, their leads on that business's cars
 * count towards it, and the business's name shows on their desk.
 *
 *   Your networks — status per membership: withdraw, leave, apply again;
 *                   2c: accept / decline invitations from businesses
 *   Find a network — businesses taking applications (optional province)
 *
 * Replaces /app/broker/desk-org (redirects here). Logic lives in
 * includes/org_membership.php; styles in assets/css/networks.css.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/org_membership.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/vip_network.php';   // 4a: VIP perks per network
require_once '../../includes/network_dashboard.php';   // 4b: announcements
require_once '../../includes/ui.php';   // UX phase 3: shared components

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$userId = (int) $_SESSION['user_id'];
$self   = '/app/broker/networks';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';
    $orgId  = (int) ($_POST['org_id'] ?? 0);
    if ($action === 'apply') {
        $user = getUserById($userId);
        [$ok, $msg] = applyToNetwork($userId, $orgId, $user ? (string) $user['email'] : '');
    } elseif ($action === 'accept_invite' || $action === 'decline_invite') {   // 2c
        [$ok, $msg] = brokerRespondInvite($userId, $orgId, $action === 'accept_invite');
    } elseif ($action === 'leave') {
        [$ok, $msg] = brokerLeaveNetwork($userId, $orgId);
    } else {
        [$ok, $msg] = [false, 'Unknown action.'];
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    $back = $self;
    if (isset($_POST['province']) && is_string($_POST['province']) && $_POST['province'] !== '') {
        $back .= '?province=' . rawurlencode($_POST['province']);
    }
    redirect($back);
}

$ready    = sdNetworksReady();
$province = is_string($_GET['province'] ?? null) ? trim($_GET['province']) : '';
$mine     = brokerNetworks($userId);
$allow    = brokerNetworkAllowance($userId);
$allOpen  = $ready ? listOpenNetworks($userId) : [];
$provinces = array_values(array_unique(array_filter(array_column($allOpen, 'province'))));
sort($provinces);
if ($province !== '' && !in_array($province, $provinces, true)) {
    $province = '';
}
$open     = $province === '' ? $allOpen : array_values(array_filter($allOpen, static fn ($n) => $n['province'] === $province));
$openById = array_column($allOpen, null, 'id');
$atLimit  = !$allow['room'];
$limitTxt = sdLimitText($allow['limit'], 'max_networks');

$statusLabel = [   // UX phase 3: [label, pill tone]
    'invited'   => ['Invitation', 'blue'],   // 2c
    'verified'  => ['In network', 'green'],
    'pending'   => ['Waiting for review', 'amber'],
    'suspended' => ['Paused', 'grey'],
    'rejected'  => ['Declined', 'red'],
];
$pill = static fn (string $st): string => sdUiPill($st, $statusLabel[$st][0] ?? ucfirst($st), $statusLabel[$st][1] ?? 'grey');

/** Initial for logo fallback. */
$initial = static fn (string $name): string => mb_strtoupper(mb_substr(trim($name), 0, 1));

// 4b: latest announcements of my networks
$annsBy = sdBrokerAnnouncements($userId);

// 4a: VIP perks per business (cached per page)
$perkCache = [];
$perkOf = static function (int $orgId) use (&$perkCache): array {
    return $perkCache[$orgId] ??= sdNetworkPerkSummary($orgId);
};

ob_start();
?>
<div class="ui-page-head">
  <div class="ui-page-head__row">
    <div class="ui-page-head__text">
      <h1 class="ui-title">My <em>networks</em></h1>
      <p class="ui-page-head__sub">Join dealership and brand networks. You can still share any car on SalesDesk, and your commission is always paid to you in full.</p>
    </div>
    <div class="net-meter" aria-label="Networks used: <?= (int) $allow['used'] ?> of <?= htmlspecialchars($limitTxt) ?>">
      <span class="net-meter-n"><?= (int) $allow['used'] ?><span> / <?= htmlspecialchars($limitTxt) ?></span></span>
      <span class="net-meter-l">networks on your plan</span>
      <?php if ($allow['limit'] !== null): ?>
        <progress class="net-meter-bar" max="<?= (int) $allow['limit'] ?>" value="<?= min((int) $allow['used'], (int) $allow['limit']) ?>"></progress>
        <a class="net-meter-link" href="/app/broker/plan">Need more? See Pro</a>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if (!$ready): ?>
  <?= sdUiEmpty('Networks aren’t switched on yet', 'Business networks are coming soon. Everything else works as usual.', [], 'fa-solid fa-people-group', 'none') ?>
<?php else: ?>

<!-- ── Your networks ─────────────────────────────────────────── -->
<section class="net-section" aria-labelledby="net-mine-h">
  <h2 class="net-h2" id="net-mine-h">Your networks</h2>
  <?php if (!$mine): ?>
    <p class="net-empty-line">You’re not in a network yet. Pick one below to apply.</p>
  <?php else: ?>
  <div class="net-list">
    <?php foreach ($mine as $m):
      $reopen = $m['status'] === 'rejected' && isset($openById[(int) $m['org_id']]) && !$openById[(int) $m['org_id']]['full']; ?>
    <article class="net-row net-row-<?= htmlspecialchars($m['status']) ?>" id="net-<?= (int) $m['org_id'] ?>">
      <?php if ($m['logo_url']): ?>
        <img class="net-logo" src="<?= htmlspecialchars($m['logo_url']) ?>" alt="" loading="lazy">
      <?php else: ?>
        <span class="net-logo net-logo-fallback" aria-hidden="true"><?= htmlspecialchars($initial($m['org_name'])) ?></span>
      <?php endif; ?>
      <div class="net-row-body">
        <div class="net-row-top">
          <h3 class="net-name"><?= htmlspecialchars($m['org_name']) ?></h3>
          <?= $pill($m['status']) ?>
        </div>
        <p class="net-meta">
          <?= htmlspecialchars(implode(', ', array_filter([$m['city'], $m['province']])) ?: 'South Africa') ?>
          <?php if ($m['status'] === 'verified' && $m['verified_at']): ?> · since <?= date('j M Y', strtotime($m['verified_at'])) ?><?php endif; ?>
          <?php if ($m['status'] === 'pending'): ?> · applied <?= date('j M Y', strtotime($m['joined_at'])) ?><?php endif; ?>
        </p>
        <?php if ($m['status'] === 'invited'): ?>
          <p class="net-note"><?= $m['inviter_name'] ? htmlspecialchars($m['inviter_name']) . ' invited you' : 'You’ve been invited' ?> to join this network.
            Accepting uses one of your <?= htmlspecialchars($limitTxt) ?> network places.</p>
        <?php elseif (in_array($m['status'], ['suspended', 'rejected'], true) && $m['rejection_reason']): ?>
          <p class="net-reason">“<?= htmlspecialchars($m['rejection_reason']) ?>”</p>
        <?php elseif ($m['status'] === 'pending'): ?>
          <p class="net-note">You’ll get an email once it’s reviewed.</p>
        <?php elseif ($m['status'] === 'suspended'): ?>
          <p class="net-note">You can still share any car except its network-only stock. You don’t count as part of this network until you’re reinstated.</p>
        <?php endif; ?>
        <?php $pk = $perkOf((int) $m['org_id']); if ($m['status'] === 'verified' && ($pk['bonus'] || $pk['in_force'])): /* 4a */ ?>
          <p class="net-perks">
            <?php if ($pk['bonus']): ?><span class="net-perk"><i class="fa-solid fa-gift" aria-hidden="true"></i> Network bonus <strong><?= htmlspecialchars(sdBonusText($pk['bonus']['type'], $pk['bonus']['value'])) ?></strong> per sale</span><?php endif; ?>
            <?php if ($pk['in_force']): ?><span class="net-perk"><i class="fa-solid fa-lock" aria-hidden="true"></i> <?= (int) $pk['in_force'] ?> network-only car<?= $pk['in_force'] === 1 ? '' : 's' ?></span><?php endif; ?>
            <a href="/app/broker/inventory?net=<?= (int) $m['org_id'] ?>">See their cars</a>
          </p>
        <?php endif; ?>
        <?php if ($m['status'] === 'verified' && !empty($annsBy[(int) $m['org_id']])): /* 4b */ ?>
          <div class="net-anns">
            <?php foreach ($annsBy[(int) $m['org_id']] as $i => $an): ?>
            <details class="net-ann"<?= $i === 0 && strtotime((string) $an['created_at']) > strtotime('-14 days') ? ' open' : '' ?>>
              <summary><i class="fa-solid fa-bullhorn" aria-hidden="true"></i> <strong><?= htmlspecialchars($an['title']) ?></strong>
                <span class="net-ann__date"><?= htmlspecialchars(date('j M', strtotime((string) $an['created_at']))) ?></span></summary>
              <p><?= nl2br(htmlspecialchars($an['body'])) ?></p>
            </details>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
      <div class="net-row-actions">
        <?php if ($m['status'] === 'invited'): ?>
        <form method="POST" action="<?= $self ?>">
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="accept_invite">
          <input type="hidden" name="org_id" value="<?= (int) $m['org_id'] ?>">
          <button class="ui-btn ui-btn--primary" type="submit" <?= $atLimit ? 'disabled title="You’re at your plan’s network limit"' : '' ?>>Accept</button>
        </form>
        <form method="POST" action="<?= $self ?>" <?= sdUiConfirmAttrs('Decline the invitation from ' . $m['org_name'] . '?', 'You can still apply to join later, if they’re taking brokers.', 'Decline') ?>>
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="decline_invite">
          <input type="hidden" name="org_id" value="<?= (int) $m['org_id'] ?>">
          <button class="ui-btn ui-btn--secondary" type="submit">Decline</button>
        </form>
        <?php endif; ?>
        <?php if ($m['status'] === 'verified'): ?>
          <a class="ui-btn ui-btn--secondary" href="/desks/<?= htmlspecialchars(rawurlencode($m['org_slug'])) ?>/" target="_blank" rel="noopener">Network page</a>
        <?php endif; ?>
        <?php if ($reopen): ?>
        <form method="POST" action="<?= $self ?>" <?= sdUiConfirmAttrs('Apply to ' . $m['org_name'] . ' again?', 'They review your application and you get an email either way.', 'Apply again', false) ?>>
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="apply">
          <input type="hidden" name="org_id" value="<?= (int) $m['org_id'] ?>">
          <button class="ui-btn ui-btn--primary" type="submit" <?= $atLimit ? 'disabled title="You’re at your plan’s network limit"' : '' ?>>Apply again</button>
        </form>
        <?php endif; ?>
        <?php if ($m['status'] !== 'invited'): ?>
        <form method="POST" action="<?= $self ?>" <?= match ($m['status']) {
                  'pending'  => sdUiConfirmAttrs('Withdraw your application to ' . $m['org_name'] . '?', 'It frees up one of your network places.', 'Withdraw'),
                  'rejected' => sdUiConfirmAttrs('Remove ' . $m['org_name'] . ' from your list?', 'You can apply again later if they’re taking brokers.', 'Remove'),
                  default    => sdUiConfirmAttrs('Leave ' . $m['org_name'] . '’s network?', 'Its network-only cars are paused on your desk; your other cars stay.', 'Leave network'),
              } ?>>
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="leave">
          <input type="hidden" name="org_id" value="<?= (int) $m['org_id'] ?>">
          <button class="ui-btn ui-btn--secondary" type="submit"><?= match ($m['status']) {
              'pending' => 'Withdraw', 'rejected' => 'Remove', default => 'Leave',
          } ?></button>
        </form>
        <?php endif; ?>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<!-- ── Find a network ─────────────────────────────────────────── -->
<section class="net-section" aria-labelledby="net-find-h">
  <div class="net-find-head">
    <h2 class="net-h2" id="net-find-h">Find a network</h2>
    <?php if (count($provinces) > 1): ?>
    <form method="GET" action="<?= $self ?>" class="net-filter" data-net-filter>
      <label class="sr-only" for="net-province">Province</label>
      <select class="ui-input" id="net-province" name="province">
        <option value="">All provinces</option>
        <?php foreach ($provinces as $p): ?>
        <option value="<?= htmlspecialchars($p) ?>" <?= $p === $province ? 'selected' : '' ?>><?= htmlspecialchars($p) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="ui-btn ui-btn--secondary net-filter-go" type="submit">Filter</button>
    </form>
    <?php endif; ?>
  </div>

  <?php if ($atLimit): ?>
  <div class="alert alert-warn net-gap">
    <i class="fa-solid fa-circle-info alert-icon" aria-hidden="true"></i>
    <div>You’re using all <?= htmlspecialchars($limitTxt) ?> networks on your plan, counting applications waiting for review.
      Withdraw or leave one to apply elsewhere. <a href="/app/broker/plan">See Pro</a></div>
  </div>
  <?php endif; ?>

  <?php if (!$open): ?>
    <?= $province !== ''
        ? sdUiEmpty('No networks in ' . $province . ' right now', 'None there are taking applications. Try all provinces.', [['All provinces', $self, 'secondary']], 'fa-solid fa-people-group', 'no-results')
        : sdUiEmpty('No networks are taking brokers right now', 'Check back soon: dealerships open their networks all the time.', [], 'fa-solid fa-people-group', 'none') ?>
  <?php else: ?>
  <div class="net-grid">
    <?php foreach ($open as $n):
      $myStatus = $n['my_status'];
      $limitN   = $n['broker_limit']; ?>
    <article class="net-card">
      <div class="net-card-head">
        <?php if ($n['logo_url']): ?>
          <img class="net-logo" src="<?= htmlspecialchars($n['logo_url']) ?>" alt="" loading="lazy">
        <?php else: ?>
          <span class="net-logo net-logo-fallback" aria-hidden="true"><?= htmlspecialchars($initial($n['name'])) ?></span>
        <?php endif; ?>
        <div class="net-card-title">
          <h3 class="net-name"><?= htmlspecialchars($n['name']) ?>
            <?php if ($n['verification_status'] === 'verified'): ?><i class="fa-solid fa-circle-check net-verified" title="Verified business" aria-label="Verified business"></i><?php endif; ?>
          </h3>
          <p class="net-meta"><?= htmlspecialchars(implode(', ', array_filter([$n['city'], $n['province']])) ?: 'South Africa') ?></p>
        </div>
      </div>
      <?php if ($n['brand_list']): ?>
      <div class="net-brands">
        <?php foreach (array_slice($n['brand_list'], 0, 4) as $b): ?><?= sdUiPill('brand', $b, 'grey') ?><?php endforeach; ?>
      </div>
      <?php endif; ?>
      <dl class="net-stats">
        <div><dt>Live cars</dt><dd><?= number_format((int) $n['live_cars'], 0, '.', ' ') ?></dd></div>
        <div><dt>Brokers</dt><dd><?= (int) $n['broker_count'] ?><?= $limitN !== null ? '<span> / ' . (int) $limitN . '</span>' : '' ?></dd></div>
        <?php if ((int) $n['dealer_count'] > 1): ?><div><dt>Dealerships</dt><dd><?= (int) $n['dealer_count'] ?></dd></div><?php endif; ?>
      </dl>
      <?php $pk = $perkOf((int) $n['id']); if ($pk['bonus'] || $pk['in_force']): /* 4a: reasons to join */ ?>
      <p class="net-perks net-perks--card">
        <?php if ($pk['bonus']): ?><span class="net-perk"><i class="fa-solid fa-gift" aria-hidden="true"></i> Bonus <strong><?= htmlspecialchars(sdBonusText($pk['bonus']['type'], $pk['bonus']['value'])) ?></strong></span><?php endif; ?>
        <?php if ($pk['in_force']): ?><span class="net-perk"><i class="fa-solid fa-lock" aria-hidden="true"></i> <?= (int) $pk['in_force'] ?> network-only</span><?php endif; ?>
      </p>
      <?php endif; ?>
      <div class="net-card-foot">
        <?php if ($myStatus && $myStatus !== 'rejected'): ?>
          <?= $pill($myStatus) ?>
        <?php elseif ($n['full']): ?>
          <button class="ui-btn ui-btn--secondary ui-btn--block" type="button" disabled>Network full</button>
        <?php else: ?>
        <form method="POST" action="<?= $self ?>" <?= sdUiConfirmAttrs('Apply to join ' . $n['name'] . '’s network?', 'They review your application and you get an email either way. It uses one of your network places while it’s waiting.', 'Apply', false) ?>>
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="apply">
          <input type="hidden" name="org_id" value="<?= (int) $n['id'] ?>">
          <?php if ($province !== ''): ?><input type="hidden" name="province" value="<?= htmlspecialchars($province) ?>"><?php endif; ?>
          <button class="ui-btn ui-btn--primary ui-btn--block" type="submit" <?= $atLimit ? 'disabled' : '' ?>>
            <?= $myStatus === 'rejected' ? 'Apply again' : 'Apply to join' ?>
          </button>
        </form>
        <?php endif; ?>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'My networks';
$pageStyles  = ['/assets/css/networks.css'];
$pageScripts = ['/assets/js/networks.js'];   // UX phase 3: confirmations use the app's confirm sheet (app.js)
require_once '../../views/layout-app.php';
