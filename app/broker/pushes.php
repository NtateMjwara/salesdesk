<?php
/**
 * SalesDesk — Broker: Pushed cars (paid distribution step 4, 0041; includes/pushes.php).
 * Elite: pushes waiting for an answer (accept, decline, accept all from a dealership) and the broker's own price.
 * Pro and Elite: cars pushed onto the desk, with the date each renews, and "Stop renewal". A pushed car stays for the
 * 30 days the dealer paid for; no commission on it (the broker earns the push fee).
 * New pricing, phase 5 (0055): once live, Silver = Pro's terms and Gold = Elite's (own price up to R5); the broker keeps
 * the full fee; a listing that won't renew because the broker moved down says so.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/pushes.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$userId = (int) $_SESSION['user_id'];
$self   = '/app/broker/pushes';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    $pushId = (int) ($_POST['push_id'] ?? 0);
    [$ok, $msg] = match ($action) {
        'accept'     => sdPushAccept($pushId, $userId),
        'decline'    => sdPushDecline($pushId, $userId),
        'accept_all' => sdPushAcceptAllFrom((int) ($_POST['dealer_id'] ?? 0), $userId),
        'renew_off'  => sdPushSetRenew($pushId, 'broker', false, $userId),
        'renew_on'   => sdPushSetRenew($pushId, 'broker', true, $userId),
        'price'      => sdPushSetPrice($userId, (string) ($_POST['price'] ?? '')),
        default      => [false, 'Something went wrong. Please try again.'],
    };
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    $back = in_array($action, ['accept', 'decline', 'accept_all'], true) ? '?view=pending' : (str_starts_with($action, 'renew') ? '?view=active' : '');
    redirect($self . $back);
}

$ready    = sdPushReady();
$launched = sdPushLaunched();
$receives = $ready && sdPushBrokerReceives($userId);
$chooses  = $receives && sdPushBrokerChooses($userId);
$counts   = $ready ? sdPushCounts('broker', $userId) : ['pending' => 0, 'active' => 0, 'ended' => 0];
$view     = in_array($_GET['view'] ?? '', ['pending', 'active', 'ended'], true) ? (string) $_GET['view'] : ($chooses && $counts['pending'] ? 'pending' : 'active');
$list     = $ready ? sdPushList('broker', $userId, $view) : [];
$price    = $receives ? sdPushBrokerPrice($userId) : SD_PUSH_FEE_CENTS;
$maxCars  = $receives ? entitlement('broker', $userId, 'max_pushed_cars') : 0;
$csrf     = generateCSRFToken();
$fmt      = static fn(int $c): string => sdCreditMoney($c);
$live     = sdPushTiersLive();
$feeNote  = sdPushFeePct() > 0 ? 'You earn the listing fee (less SalesDesk’s ' . sdPushFeePct() . '%)' : 'You keep the full listing fee';

ob_start();
?>
<?= sdUiPageHeader('Paid *listings*', 'Cars dealerships pay to put on your desk. ' . $feeNote . '; there’s no commission on these cars.') ?>

<?php if (!$ready || !$launched): ?>
<?= sdUiEmpty('Paid listings aren’t live yet', 'When it is, dealerships can pay to put their cars on your desk.', [], 'fa-solid fa-paper-plane') ?>
<?php elseif (!$receives && !$counts['active'] && !$counts['ended']): ?>
<?php if ($live): ?>
<?= sdUiEmpty('Paid listings come with Silver and Gold', 'On Silver, dealerships pay R0.50 per car per 30 days to put cars on your desk. On Gold you set your own price, up to ' . $fmt(sdPushMaxPrice()) . ', and choose what to accept. Your tier follows your desk’s unique visitors and leads.', [['See your tier', '/app/broker/reach']], 'fa-solid fa-paper-plane') ?>
<?php else: ?>
<?= sdUiEmpty('Paid listings come with Pro and Elite', 'On Pro, dealerships pay 50c per car per 30 days to put cars on your desk. On Elite you set your own price and choose what to accept.', [['See plans', '/app/broker/plan']], 'fa-solid fa-paper-plane') ?>
<?php endif; ?>
<?php else: ?>

<?php if ($live && !$receives): ?>
<p class="push-fine">Your desk is Bronze now, so dealerships can’t place new paid listings on it. Cars already on it stay until their 30 days end and don’t renew.</p>
<?php elseif ($live && !$chooses && $counts['pending']): ?>
<p class="push-fine">Your desk is Silver now, so you no longer choose what to accept: listings still waiting are cancelled within the hour and the dealers’ credit returned. Gold listings already on your desk stay until their 30 days end and don’t renew.</p>
<?php endif; ?>

<div class="ui-stats">
  <?= sdUiStat((string) $counts['active'], 'On your desk', !$receives ? 'No new ones on your plan' : ($maxCars === null ? 'No limit' : 'Up to ' . number_format((int) $maxCars, 0, '.', ' ')), null, 'blue') ?>
  <?php if ($receives): ?><?= sdUiStat($fmt($price), 'Your price', $chooses ? 'Per car per 30 days · you set it' : 'Per car per 30 days (' . sdPushDeskName(false) . ')', null, 'green') ?><?php endif; ?>
  <?php $earn = sdPushEarningsSummary($userId); if (sdPushEarningsReady()): ?><?= sdUiStat($fmt($earn['unpaid']), 'Earned, not paid yet', 'Paid monthly from R500 · see Earnings', '/app/broker/earnings#push') ?><?php endif; ?>
  <?php if ($chooses): ?><?= sdUiStat((string) $counts['pending'], 'Waiting for you', 'Answer within ' . SD_PUSH_ANSWER_DAYS . ' days', null, $counts['pending'] ? 'amber' : '') ?><?php endif; ?>
</div>

<?php if ($chooses): ?>
<?= sdUiCard('Your *listing price*',
    '<form method="post" action="' . $self . '"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '"><input type="hidden" name="action" value="price">'
    . sdUiField('Rand per car per 30 days', '<input class="ui-input" id="ppPrice" name="price" inputmode="decimal" required maxlength="6" value="' . htmlspecialchars(rtrim(rtrim(number_format($price / 100, 2, '.', ''), '0'), '.')) . '">', 'ppPrice',
        'Between ' . $fmt(SD_PUSH_MIN_PRICE) . ' and ' . $fmt(sdPushMaxPrice()) . '. New paid listings use it; cars already on your desk keep their price' . ($live ? ' (at most ' . $fmt(sdPushMaxPrice()) . ' when they renew)' : '') . '.')
    . sdUiButton('Save price', null, 'secondary', 'fa-solid fa-check', ['type' => 'submit']) . '</form>', '', 'push-price push-card') ?>
<?php endif; ?>

<?= sdUiSegmented(array_filter([
    'pending' => $chooses || $counts['pending'] ? ['label' => 'Waiting', 'href' => $self . '?view=pending', 'count' => $counts['pending'], 'alert' => $counts['pending'] > 0] : null,
    'active'  => ['label' => 'On your desk', 'href' => $self . '?view=active', 'count' => $counts['active']],
    'ended'   => ['label' => 'Ended', 'href' => $self . '?view=ended'],
]), $view, 'Paid listings') ?>

<?php if (!$list): ?>
<?= sdUiEmpty(['pending' => 'Nothing waiting', 'active' => 'No paid listings on your desk', 'ended' => 'Nothing ended yet'][$view],
    ['pending' => 'When a dealership places paid listings on your desk, accept or decline them here.', 'active' => 'Paid listings on your desk show here with the date they renew.', 'ended' => 'Declined, lapsed and ended paid listings show here.'][$view],
    [], 'fa-solid fa-paper-plane') ?>
<?php else: ?>

<?php if ($view === 'pending'):
    $byDealer = [];
    foreach ($list as $p) { $byDealer[(int) $p['dealer_id']][] = $p; }
    foreach ($byDealer as $dealerId => $rows): ?>
<section class="ui-card push-card" aria-label="<?= htmlspecialchars($rows[0]['company_name']) ?>">
  <h2 class="ui-card__title"><?= htmlspecialchars($rows[0]['company_name']) ?> · <?= count($rows) ?> car<?= count($rows) === 1 ? '' : 's' ?></h2>
  <p class="push-fine">You’d earn <?= $fmt(array_sum(array_map(static fn($r) => sdPushFeeSplit((int) $r['price_cents'])[1], $rows))) ?> for 30 days<?= sdPushFeePct() > 0 ? ' (after SalesDesk’s ' . sdPushFeePct() . '%)' : '' ?>, renewed every 30 days until either side stops it.</p>
  <?php if (count($rows) > 1): ?>
  <?= sdUiPostButton('Accept all ' . count($rows), ['csrf_token' => $csrf, 'action' => 'accept_all', 'dealer_id' => (string) $dealerId], 'secondary', 'fa-solid fa-check', '', $self) ?>
  <?php endif; ?>
  <div class="ui-list push-review">
    <?php foreach ($rows as $p): ?>
    <?= sdUiRow(['icon' => 'fa-solid fa-car-side', 'title' => $p['car_title'], 'sub' => $fmt((int) $p['price_cents']) . ' per 30 days',
        'meta' => ['Answer by ' . date('j M, H:i', strtotime($p['pushed_at'] . ' +' . SD_PUSH_ANSWER_DAYS . ' days'))]]) ?>
    <div class="push-row-action">
      <?= sdUiPostButton('Accept', ['csrf_token' => $csrf, 'action' => 'accept', 'push_id' => (string) (int) $p['id']], 'secondary', 'fa-solid fa-check', '', $self) ?>
      <?= sdUiPostButton('Decline', ['csrf_token' => $csrf, 'action' => 'decline', 'push_id' => (string) (int) $p['id']], 'ghost', 'fa-solid fa-xmark', '', $self) ?>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endforeach; else: ?>
<div class="ui-list">
  <?php foreach ($list as $p):
    if ($view === 'active') {
        $renews = (int) $p['renew'] && $p['renew_blocker'] === null;
        $meta = [$fmt((int) $p['price_cents']) . ' per 30 days', ($renews ? 'Renews ' : 'Ends ') . date('j M Y', strtotime((string) $p['period_end']))];
        if ($p['renew_blocker'] !== null) { $meta[] = str_replace('The broker moved', 'You moved', $p['renew_blocker']); }
        elseif ($renews && $p['renew_price'] !== (int) $p['price_cents']) { $meta[] = 'Renews at ' . $fmt($p['renew_price']); }
        $pill = $renews ? sdUiPill('renews', 'Renews', 'green') : sdUiPill('ends', $p['renew_stopped_by'] === 'dealer' ? 'Dealer stopped renewal' : 'Won’t renew', 'grey');
    } else {
        $meta = [str_replace(['The broker moved', 'The broker’s desk'], ['You moved', 'Your desk'], (string) $p['end_reason'])];
        $pill = sdUiPill((string) $p['status'], ['declined' => 'Declined', 'lapsed' => 'Lapsed', 'ended' => 'Ended'][$p['status']] ?? 'Ended', 'grey');
    } ?>
  <?= sdUiRow(['icon' => 'fa-solid fa-car-side', 'title' => $p['car_title'], 'sub' => $p['company_name'], 'meta' => $meta, 'pill' => $pill]) ?>
  <?php if ($view === 'active'): ?>
  <div class="push-row-action">
    <?php if ($renews): ?>
    <?= sdUiPostButton('Stop renewal', ['csrf_token' => $csrf, 'action' => 'renew_off', 'push_id' => (string) (int) $p['id']], 'ghost', 'fa-solid fa-xmark',
        sdUiConfirmAttrs('Stop this car renewing?', 'It stays on your desk until ' . date('j M Y', strtotime((string) $p['period_end'])) . ', then comes off.', 'Stop renewal', false), $self) ?>
    <?php elseif ($p['renew_stopped_by'] === 'broker'): ?>
    <?= sdUiPostButton('Renew again', ['csrf_token' => $csrf, 'action' => 'renew_on', 'push_id' => (string) (int) $p['id']], 'ghost', 'fa-solid fa-check', '', $self) ?>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php endif; ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Paid listings';
$pageStyles  = ['/assets/css/push.css'];
require_once '../../views/layout-app.php';
