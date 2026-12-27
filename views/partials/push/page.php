<?php
/**
 * Push cars (paid distribution step 4): shared by app/dealer/push.php and app/exec/push.php.
 *
 * Expects $pp: self, ctx (sdPushContext or null), can_act, ready, launched, can_push, view (push|active|pending|ended),
 * step (desks|cars|review), filters, desks (directory), chosen (chosen desk rows), cars, car_q, review (sdPushPreview
 * result or null), review_desks, review_cars, list, counts, csrf, credit_path.
 * Flow: choose desks (GET) → choose cars (GET, desks kept) → review (POST, nothing changes) → push (POST).
 */
$e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$money = static fn(int $c): string => sdPushCost($c);       // listing prices and credit: credits once the new pricing is live
$rand  = static fn(int $c): string => sdCreditMoney($c);    // car prices: always Rand
$live  = sdPushTiersLive();                                  // 0055: Silver / Gold desks
$self  = $pp['self'];
$hiddenIds = static function (string $name, array $ids) use ($e): string {
    $h = '';
    foreach ($ids as $id) { $h .= '<input type="hidden" name="' . $name . '[]" value="' . (int) $id . '">'; }
    return $h;
};
?>
<?= sdUiPageHeader('Paid *listings*', 'Put your cars on brokers’ desks. You pay per car, per desk, per 30 days, from your listing credit. Prices exclude VAT.',
    sdUiButton('Listing credit', $pp['credit_path'], 'secondary', 'fa-solid fa-wallet')) ?>

<?php if (!$pp['ready']): ?>
<?= sdUiEmpty('Paid listings aren’t on yet', 'It arrives with paid listings. Check back soon.', [], 'fa-solid fa-paper-plane') ?>
<?php elseif (!$pp['launched']): ?>
<?= sdUiEmpty('Paid listings aren’t live yet', 'You’ll be able to place paid listings on brokers’ desks here soon.', [], 'fa-solid fa-paper-plane') ?>
<?php elseif (!$pp['can_push'] && !$pp['wind_down']): ?>
<?= sdUiEmpty('Paid listings come with ' . sdCreditPushPlansText(), 'Paying business plans can place paid listings on brokers’ desks.', [], 'fa-solid fa-paper-plane') ?>
<?php else: ?>

<?php if ($pp['wind_down']): ?>
<p class="push-fine">Your plan no longer includes paid listings. Cars already on brokers’ desks stay until their 30 days end and don’t renew; any still waiting for a broker are cancelled and the credit returned. Paid listings come with <?= $e(sdCreditPushPlansText()) ?>.</p>
<?php endif; ?>

<?= sdUiSegmented(array_filter([
    'push'    => $pp['wind_down'] ? null : ['label' => 'Paid listings', 'href' => $self],
    'active'  => ['label' => 'On desks', 'href' => $self . '?view=active', 'count' => $pp['counts']['active']],
    'pending' => ['label' => 'Waiting', 'href' => $self . '?view=pending', 'count' => $pp['counts']['pending']],
    'ended'   => ['label' => 'Ended', 'href' => $self . '?view=ended'],
]), $pp['view'], 'Paid listings') ?>

<?php if ($pp['view'] === 'push'): ?>

<?php if (!$pp['can_act']): ?>
<p class="push-fine">You can see this dealership’s paid listings, but only people who can make changes in its workspace can place them.</p>
<?php elseif (!$pp['ctx']['accounts']): ?>
<?= sdUiEmpty('No credit you can use', 'Top up your own credit, or ask your dealer principal to let you spend the business’s credit.', [['Listing credit', $pp['credit_path']]], 'fa-solid fa-wallet') ?>
<?php elseif ($pp['step'] === 'review' && $pp['review']): $rv = $pp['review']; ?>

<?= sdUiCard('Check and *place*', '', 'Nothing is charged until you press Place.', 'push-card') ?>
<div class="ui-list push-review">
  <?php foreach ($rv['desks'] as $l): ?>
  <?= sdUiRow(['icon' => $l['elite'] ? 'fa-solid fa-crown' : 'fa-solid fa-table-columns', 'title' => $l['name'],
      'sub' => $l['problem'] !== '' ? $l['problem'] : (count($l['cars']) . ' car' . (count($l['cars']) === 1 ? '' : 's') . ' × ' . $money($l['price_cents'])),
      'meta' => array_merge($l['problem'] !== '' ? [] : [$l['elite'] ? sdPushDeskName(true) . ': the broker accepts each car; credit is set aside until then' : sdPushDeskName(false) . ': on the desk straight away'],
          array_map(static fn($s) => 'Skipped ' . $s[0] . ': ' . $s[1], array_slice($l['skipped'], 0, 4)),
          count($l['skipped']) > 4 ? ['+' . (count($l['skipped']) - 4) . ' more skipped'] : []),
      'value' => $money(count($l['cars']) * $l['price_cents'])]) ?>
  <?php endforeach; ?>
</div>
<form method="post" action="<?= $e($self) ?>" class="push-confirm" data-ui-once>
  <input type="hidden" name="csrf_token" value="<?= $e($pp['csrf']) ?>">
  <input type="hidden" name="action" value="push">
  <?= $hiddenIds('desks', $pp['review_desks']) ?><?= $hiddenIds('cars', $pp['review_cars']) ?>
  <p class="push-total"><strong><?= (int) $rv['total_pushes'] ?> paid listing<?= $rv['total_pushes'] === 1 ? '' : 's' ?> · <?= $e($money($rv['total_cents'])) ?></strong> for the first 30 days, then renewed every 30 days until you stop it.</p>
  <?php $acctOpts = ''; foreach ($pp['ctx']['accounts'] as $a) { $acctOpts .= '<option value="' . (int) $a['id'] . '">' . $e($a['label'] . ' · ' . $money((int) $a['spendable']) . ' you can use') . '</option>'; } ?>
  <?= sdUiField('Pay from', '<select class="ui-input" id="pushAcct" name="account_id">' . $acctOpts . '</select>', 'pushAcct', 'If there isn’t enough for every car, as many as the credit covers are listed.') ?>
  <div class="push-confirm__go"><?= sdUiButton('Place ' . (int) $rv['total_pushes'] . ' car' . ($rv['total_pushes'] === 1 ? '' : 's'), null, 'primary', 'fa-solid fa-paper-plane', ['type' => 'submit']) ?>
    <?= sdUiButton('Back', $self . '?step=cars&' . http_build_query(['desks' => $pp['review_desks']]), 'ghost') ?></div>
</form>

<?php elseif ($pp['step'] === 'cars' && $pp['chosen']): ?>

<div class="ui-list push-chosen">
  <?php foreach ($pp['chosen'] as $d): ?>
  <?= sdUiRow(['icon' => $d['elite'] ? 'fa-solid fa-crown' : 'fa-solid fa-table-columns', 'title' => $d['display_name'],
      'sub' => $money((int) $d['price_cents']) . ' per car per 30 days' . ($d['elite'] ? ' · ' . sdPushDeskName(true) : ''),
      'pill' => isset($d['tier']) ? sdTierBadgeHtml((string) $d['tier']) : sdReachBadgeHtml((string) $d['level'])]) ?>
  <?php endforeach; ?>
</div>
<p class="push-fine"><a href="<?= $e($self . '?' . http_build_query(['desks' => array_column($pp['chosen'], 'desk_id')])) ?>">Change desks</a></p>

<form method="get" action="<?= $e($self) ?>" class="push-search">
  <input type="hidden" name="step" value="cars"><?= $hiddenIds('desks', array_column($pp['chosen'], 'desk_id')) ?>
  <?= sdUiField('Find cars', '<input class="ui-input" id="pushCarQ" name="car_q" type="search" maxlength="60" placeholder="Make or model" value="' . $e($pp['car_q']) . '">', 'pushCarQ') ?>
  <?= sdUiButton('Search', null, 'secondary', 'fa-solid fa-magnifying-glass', ['type' => 'submit']) ?>
</form>

<?php if (!$pp['cars']): ?>
<?= sdUiEmpty($pp['car_q'] !== '' ? 'No cars match' : 'No cars for sale', $pp['car_q'] !== '' ? 'Try another make or model.' : 'List a car first, then place it on desks.', [], 'fa-solid fa-car', 'no-results') ?>
<?php else: ?>
<form method="post" action="<?= $e($self) ?>" data-push-cars>
  <input type="hidden" name="csrf_token" value="<?= $e($pp['csrf']) ?>">
  <input type="hidden" name="action" value="review">
  <?= $hiddenIds('desks', array_column($pp['chosen'], 'desk_id')) ?>
  <label class="push-pick push-pick--all"><input type="checkbox" data-push-all> <span>Select all <?= count($pp['cars']) ?> shown</span></label>
  <div class="push-picks">
    <?php foreach ($pp['cars'] as $c): ?>
    <label class="push-pick"><input type="checkbox" name="cars[]" value="<?= (int) $c['id'] ?>" data-push-car>
      <span class="push-pick__main"><strong><?= $e(trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model'])) ?></strong>
        <span><?= $e(trim((string) $c['variant'])) ?><?= $c['variant'] ? ' · ' : '' ?><?= $e($rand((int) round((float) $c['price'] * 100))) ?></span></span></label>
    <?php endforeach; ?>
  </div>
  <?= sdUiActionBar(sdUiButton('Review the cost', null, 'primary', 'fa-solid fa-arrow-right', ['type' => 'submit', 'data-push-count' => ''])) ?>
</form>
<?php endif; ?>

<?php else: ?>

<?php
require_once __DIR__ . '/../../../includes/vehicle_taxonomy.php';
$provinces = SD_TAX_PROVINCES;   // same list and order as the public site
echo sdUiFilterBar([
    'action' => $self, 'params' => $pp['filters'],
    'search' => ['name' => 'q', 'placeholder' => 'Search desks or brokers'],
    'fields' => [
        ['name' => 'province', 'label' => 'Province', 'options' => ['' => 'Anywhere'] + array_combine($provinces, $provinces)],
        sdNewPricingLive()   // 0053: the tier replaces the reach badge once the new pricing is live
            ? ['name' => 'badge', 'label' => 'Tier', 'options' => ['' => 'Any', 'silver' => 'Silver or Gold', 'gold' => 'Gold']]
            : ['name' => 'badge', 'label' => 'Reach badge', 'options' => ['' => 'Any', 'silver' => 'Silver or higher', 'gold' => 'Gold or higher', 'platinum' => 'Platinum']],
    ] + ($live ? [] : [2 => ['name' => 'elite', 'label' => 'Plan', 'options' => ['' => 'Pro and Elite', '1' => 'Elite only']]]),
    'count' => count($pp['desks']), 'noun' => ['desk', 'desks'],
]);
?>
<?php if (!$pp['desks']): ?>
<?= sdUiEmpty('No desks match', 'Desks show here when their broker is ' . ($live ? 'Silver or Gold' : 'on Pro or Elite') . '. Try fewer filters.', [], 'fa-solid fa-table-columns', 'no-results') ?>
<?php else: ?>
<form method="get" action="<?= $e($self) ?>" data-push-desks>
  <input type="hidden" name="step" value="cars">
  <div class="push-picks">
    <?php foreach ($pp['desks'] as $d):
      $free = $d['max_cars'] === null ? null : max(0, (int) $d['max_cars'] - (int) $d['counts']['cars']); ?>
    <label class="push-pick<?= $d['full'] ? ' is-disabled' : '' ?>">
      <input type="checkbox" name="desks[]" value="<?= (int) $d['desk_id'] ?>" data-push-car<?= $d['full'] ? ' disabled' : '' ?><?= in_array((int) $d['desk_id'], $pp['preselect'], true) ? ' checked' : '' ?>>
      <span class="push-pick__main">
        <strong><?= $e($d['display_name']) ?></strong>
        <span><?= $e(trim((string) $d['broker_name'])) ?><?= $d['province'] ? ' · ' . $e($d['city'] ? $d['city'] . ', ' . $d['province'] : $d['province']) : '' ?></span>
        <span class="push-pick__facts">
          <?php if (isset($d['tier'])): /* new pricing (0053): the tier pill says the level; the facts are the tier's numbers */ ?>
          <?= $d['elite'] ? '<span class="push-pick__elite"><i class="fa-solid fa-crown" aria-hidden="true"></i> Chooses what to accept</span>' : '<span>Cars go straight on</span>' ?>
          <span><?= number_format((int) $d['visitors_90'], 0, '.', ' ') ?> unique <?= (int) $d['visitors_90'] === 1 ? 'visitor' : 'visitors' ?></span>
          <span><?= (int) $d['tier_leads_90'] ?> <?= (int) $d['tier_leads_90'] === 1 ? 'lead' : 'leads' ?> in 90 days</span>
          <?php if ((int) $d['followers'] > 0): /* 9 Dec 2026: information only, optional for the broker */ ?>
          <span><?= number_format((int) $d['followers'], 0, '.', ' ') ?> verified social <?= (int) $d['followers'] === 1 ? 'follower' : 'followers' ?></span>
          <?php endif; ?>
          <?php else: ?>
          <?= $d['elite'] ? '<span class="push-pick__elite"><i class="fa-solid fa-crown" aria-hidden="true"></i> Elite · chooses what to accept</span>' : '<span>Pro · cars go straight on</span>' ?>
          <span>Reach <?= number_format((int) $d['reach'], 0, '.', ' ') ?></span>
          <span><?= (int) $d['leads_90'] ?> leads in 90 days</span>
          <?php endif; ?>
          <a href="<?= $e(preg_replace('#/push$#', '/broker', $self) . '?desk=' . (int) $d['desk_id']) ?>" target="_blank" rel="noopener">See analytics</a>
          <?php if ($d['full']): ?><span>Full</span><?php elseif ($free !== null && $free < 1000): ?><span><?= number_format($free, 0, '.', ' ') ?> places left</span><?php endif; ?>
        </span>
      </span>
      <span class="push-pick__side"><?= isset($d['tier']) ? sdTierBadgeHtml((string) $d['tier']) : sdReachBadgeHtml((string) $d['level']) ?><strong><?= $e($money((int) $d['price_cents'])) ?></strong><span>per car / 30 days</span></span>
    </label>
    <?php endforeach; ?>
  </div>
  <?= sdUiActionBar(sdUiButton('Choose cars', null, 'primary', 'fa-solid fa-arrow-right', ['type' => 'submit', 'data-push-count' => ''])) ?>
</form>
<?php endif; ?>

<?php endif; ?>

<?php else: /* lists */ ?>

<?php if (!$pp['list']): ?>
<?= sdUiEmpty(['active' => 'No cars on brokers’ desks', 'pending' => 'Nothing waiting', 'ended' => 'Nothing ended yet'][$pp['view']],
    ['active' => 'Your paid listings show here with the date they renew.', 'pending' => 'Paid listings to ' . sdPushDeskName(true) . ' desks wait here until the broker accepts (credit set aside).', 'ended' => 'Declined, lapsed and ended paid listings show here.'][$pp['view']],
    $pp['view'] === 'active' && $pp['can_act'] ? [['Paid listings', $self]] : [], 'fa-solid fa-paper-plane') ?>
<?php else: ?>
<div class="ui-list">
  <?php foreach ($pp['list'] as $p):
    $meta = [$money((int) $p['price_cents']) . ' per 30 days', $p['pusher_name'] ? 'by ' . $p['pusher_name'] : ''];
    if ($pp['view'] === 'active') {
        $renews = (int) $p['renew'] && $p['renew_blocker'] === null;
        $meta[] = ($renews ? 'Renews ' : 'Ends ') . date('j M Y', strtotime((string) $p['period_end']));
        if ($p['renew_blocker'] !== null) { $meta[] = $p['renew_blocker']; }
        elseif ($renews && $p['renew_price'] !== (int) $p['price_cents']) { $meta[] = 'Renews at ' . $money($p['renew_price']); }
        $pill = $renews ? sdUiPill('renews', 'Renews', 'green') : sdUiPill('ends', $p['renew_stopped_by'] === 'broker' ? 'Broker stopped renewal' : 'Won’t renew', 'grey');
    } elseif ($pp['view'] === 'pending') {
        $meta[] = 'Lapses ' . date('j M, H:i', strtotime($p['pushed_at'] . ' +' . SD_PUSH_ANSWER_DAYS . ' days'));
        $pill = sdUiPill('waiting', 'Waiting for the broker', 'amber');
    } else {
        $meta[] = (string) $p['end_reason'];
        $pill = sdUiPill((string) $p['status'], ['declined' => 'Declined', 'lapsed' => 'Lapsed', 'ended' => 'Ended'][$p['status']] ?? 'Ended', 'grey');
    } ?>
  <?= sdUiRow(['icon' => 'fa-solid fa-car-side', 'title' => $p['car_title'], 'sub' => $p['desk_name'], 'meta' => array_values(array_filter($meta)), 'pill' => $pill]) ?>
  <?php if ($pp['view'] === 'active' && $pp['can_act']): ?>
  <div class="push-row-action">
    <?php if ((int) $p['renew'] && $p['renew_blocker'] === null): ?>
    <?= sdUiPostButton('Stop renewal', ['csrf_token' => $pp['csrf'], 'action' => 'renew_off', 'push_id' => (string) (int) $p['id']], 'ghost', 'fa-solid fa-xmark', '', $self . '?view=active') ?>
    <?php elseif ($p['renew_stopped_by'] === 'dealer'): ?>
    <?= sdUiPostButton('Renew again', ['csrf_token' => $pp['csrf'], 'action' => 'renew_on', 'push_id' => (string) (int) $p['id']], 'ghost', 'fa-solid fa-check', '', $self . '?view=active') ?>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php endif; ?>
<?php endif; ?>
