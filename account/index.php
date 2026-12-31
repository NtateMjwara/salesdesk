<?php
/**
 * SalesDesk — My SalesDesk, a buyer's personal account (0070, docs/decisions/buyer-accounts.md).
 * URL: /account/  (?tab=saved | alerts | enquiries | cars | details)
 *
 *   Saved cars  the account's saved cars (any device): Enquire, Remove. Sold ones stay with a "Sold" label until removed.
 *   Alerts      car requests on the account: Pause / Start, Delete, New alert (up to SD_REQ_PER_EMAIL).
 *   Enquiries   only the car, the dealership, the date and Still for sale / Sold: never the dealership's notes or stages.
 *   My cars     0071 (docs/decisions/private-sellers.md): the cars a private seller is selling (Live / Being checked /
 *               Not live / Sold), each with its enquiries (Call, Email), Edit, Mark as sold, Remove; List a car.
 *   Messages    0073 (phase 3): the buyer's conversations with private sellers (numbers shared only by choice; Report).
 *               Sellers answer in My cars, inside each car's card. My cars also gains Lower the price, Counter (a
 *               dealership's offer) and, on a sold car, the sold checklist. Enquiries gain "Trade in a car".
 *   My details  first name, email (changing it sends a code to the new address), optional mobile, Sign out on every
 *               device, Delete my account.
 *   Sidebar     "Your broker" (their active client lock) with a link to the broker's desk.
 *
 * Not signed in: to the Sign in page's "Buying a car" tab, and back here after. Before 0070: to Saved cars.
 * Forms post here (CSRF) and redirect back with a message (POST/redirect/GET).
 * Styles: account.css §5; behaviour: public.js (Remove), car-request.js (New alert), buyer-account.js (email change).
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/visitor.php';
require_once '../includes/listing-helpers.php';
require_once '../includes/car_thumbs.php';
require_once '../includes/car_requests.php';
require_once '../includes/buyer_accounts.php';
require_once '../includes/private_sellers.php';
require_once '../includes/private_offers.php';   // 0072: still for sale?, figures, dealership offers
require_once '../includes/private_messages.php'; // 0073: messages, reports
require_once '../includes/private_tools.php';    // 0073: lower the price, sold checklist, trade-ins
require_once '../includes/private_viewings.php'; // 0085: viewings in conversations
require_once '../includes/assets.php';

applyCachePolicy('auth');
header('X-Robots-Tag: noindex, nofollow', true);

$tabs = ['saved' => 'Saved cars', 'alerts' => 'Alerts', 'enquiries' => 'Enquiries', 'messages' => 'Messages', 'cars' => 'My cars', 'details' => 'My details'];
if (!sdPrivateReady()) {
    unset($tabs['cars']);
}
$talk = sdPrivatePhase3Ready();
if (!$talk) {
    unset($tabs['messages']);
}
$tab  = (string) ($_GET['tab'] ?? 'saved');
$tab  = isset($tabs[$tab]) ? $tab : 'saved';

if (!sdBuyerAccountsReady()) {
    redirect('/account/wishlist/');
}
$me = sdBuyerCurrent();
if (!$me) {
    redirect('/auth/login?as=buyer&redirect=' . rawurlencode('/account/?tab=' . $tab));
}
$myId = (int) $me['id'];

// ── Actions ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $do   = (string) ($_POST['do'] ?? '');
    $back = '/account/?tab=' . $tab;
    $res  = [false, 'Unknown action.'];
    try {
        switch ($do) {
            case 'details':
                $res = sdBuyerUpdateDetails($myId, (string) ($_POST['first_name'] ?? ''), (string) ($_POST['phone'] ?? ''));
                break;
            case 'private':
                // 0085: "Take it off SalesDesk" answers "Did it sell?" (sold_via); keep = not selling any more.
                $via = (string) ($_POST['sold_via'] ?? '');
                $via = array_key_exists($via, SD_PRIVATE_SOLD_VIA) ? $via : null;
                $act = (string) ($_POST['action'] ?? '');
                if ($act === 'off') {
                    $act = $via === null ? '' : ($via === 'keep' ? 'remove' : 'sold');
                    if ($act === '') {
                        $res = [false, 'Please choose whether it sold.'];
                        break;
                    }
                }
                $res = sdPrivateSellerAction($myId, (int) ($_POST['id'] ?? 0), $act, $via);
                if ($res[0] && $via !== null) {
                    $res[1] = $via === 'keep' ? 'It’s off SalesDesk. Its messages close and buyers can’t see it.'
                                              : 'Sold. Well done! Before you hand it over, tick through the sold checklist.';
                }
                $back .= '#car-' . (int) ($_POST['id'] ?? 0);
                break;
            case 'still':   // 0072: still for sale? yes / sold
                $l   = sdPrivateOffersReady() ? sdPrivateListingForSeller($myId, (int) ($_POST['id'] ?? 0)) : null;
                $res = $l ? sdPrivateStillAnswer($l, (string) ($_POST['action'] ?? '')) : [false, 'That car isn’t on SalesDesk any more.'];
                break;
            case 'offer':   // 0072: accept / decline a dealership's offer
                $act = (string) ($_POST['action'] ?? '');
                $res = !sdPrivateOffersReady() ? $res
                    : ($act === 'accept' ? sdPrivateAcceptOffer($myId, (int) ($_POST['id'] ?? 0))
                    : ($act === 'decline' ? sdPrivateDeclineOffer($myId, (int) ($_POST['id'] ?? 0)) : $res));
                break;
            case 'fell':    // 0072: the deal with the dealership fell through
                $l   = sdPrivateOffersReady() ? sdPrivateListingForSeller($myId, (int) ($_POST['id'] ?? 0)) : null;
                $res = $l ? sdPrivateOfferFellThrough((int) $l['listing_id'], 'seller') : [false, 'That car isn’t on SalesDesk any more.'];
                break;
            // ── 0073 (phase 3) ──
            case 'msg_start':   // from the car page
                $carId = (int) ($_POST['car_id'] ?? 0);
                [$ok, $msg, $tid] = sdPrivateMessageStart($me, $carId, (string) ($_POST['body'] ?? ''));
                $res  = [$ok, $msg];
                $back = $ok && $tid ? '/account/?tab=messages&t=' . $tid : sdPrivateCarPagePath($carId);
                break;
            case 'msg_send':
            case 'msg_share':
                $tid = (int) ($_POST['thread'] ?? 0);
                $thr = sdPrivateThreadFor($myId, $tid);
                $res = !$thr ? [false, 'That conversation isn’t there any more.']
                     : ($do === 'msg_send' ? sdPrivateMessageSend($myId, $tid, (string) ($_POST['body'] ?? ''))
                                           : sdPrivateShareNumber($myId, $tid, (string) ($_POST['phone'] ?? '')));
                if ($thr) {
                    $back = $thr['side'] === 'buyer' ? '/account/?tab=messages&t=' . $tid
                          : '/account/?tab=cars&thread=' . $tid . '#car-' . (int) $thr['listing_id'];
                }
                break;
            case 'report':      // Report this car (car page or conversation) / Report this buyer (conversation)
                $tid   = (int) ($_POST['thread'] ?? 0);
                $carId = (int) ($_POST['car_id'] ?? 0);
                $thr   = $tid ? sdPrivateThreadFor($myId, $tid) : null;
                $role  = $thr ? $thr['side'] : 'buyer';
                $res   = sdPrivateReport($myId, $role, $carId, $tid, (string) ($_POST['reason'] ?? ''), (string) ($_POST['detail'] ?? ''));
                if ($thr) {
                    $back = $role === 'buyer' ? '/account/?tab=messages&t=' . $tid : '/account/?tab=cars&thread=' . $tid . '#car-' . (int) $thr['listing_id'];
                } elseif ($res[0]) {
                    $back = sdPrivateCarPagePath($carId, 'reported=1') . '#report';
                    $res  = [true, ''];
                } else {
                    $back = sdPrivateCarPagePath($carId);
                }
                break;
            // ── 0085 (phase 4): viewings ──
            case 'view_propose':
            case 'view_pick':
            case 'view_cancel':
                $tid = (int) ($_POST['thread'] ?? 0);
                $thr = sdPrivateThreadFor($myId, $tid);
                if (!$thr) {
                    $res = [false, 'That conversation isn’t there any more.'];
                    break;
                }
                $vid = (int) ($_POST['viewing'] ?? 0);
                $res = match ($do) {
                    'view_propose' => sdPrivateViewingPropose($myId, $tid, array_values(array_filter((array) ($_POST['slot'] ?? []), 'is_array'))),
                    'view_pick'    => sdPrivateViewingPick($myId, $tid, $vid, (int) ($_POST['slot'] ?? 0)),
                    default        => sdPrivateViewingCancel($myId, $tid, $vid),
                };
                $back = ($thr['side'] === 'buyer' ? '/account/?tab=messages&t=' . $tid
                      : '/account/?tab=cars&thread=' . $tid . '#car-' . (int) $thr['listing_id']);
                break;
            case 'counter':     // the seller counters a dealership's offer once
                $res = sdPrivateCounterOffer($myId, (int) ($_POST['id'] ?? 0), (string) ($_POST['amount'] ?? ''));
                break;
            case 'lower_price':
                $res = sdPrivateLowerPrice($myId, (int) ($_POST['id'] ?? 0), (string) ($_POST['price'] ?? ''));
                $back .= '#car-' . (int) ($_POST['id'] ?? 0);
                break;
            case 'checklist':
                $res = sdPrivateChecklistSave($myId, (int) ($_POST['id'] ?? 0), (array) ($_POST['ticks'] ?? []));
                $back .= '#car-' . (int) ($_POST['id'] ?? 0);
                break;
            case 'alert':
                $res = sdBuyerAlertAction($myId, (int) ($_POST['id'] ?? 0), (string) ($_POST['action'] ?? ''));
                break;
            case 'signout_all':
                sdBuyerSignOut(true);
                redirect('/auth/login?as=buyer');
            case 'delete':
                if (empty($_POST['confirm'])) {
                    $res = [false, 'Tick the box to confirm you want to delete your account.'];
                    break;
                }
                sdBuyerSignOut(true);
                sdBuyerDeleteAccount($myId);
                redirect('/');
        }
    } catch (Throwable $ex) {
        error_log('[SalesDesk my salesdesk] ' . $ex->getMessage());
        $res = [false, 'Something went wrong. Please try again.'];
    }
    if ($res[1] !== '') {
        $_SESSION[$res[0] ? 'flash_ok' : 'flash_error'] = $res[1];
    }
    redirect($back);
}
$flashOk    = $_SESSION['flash_ok'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_ok'], $_SESSION['flash_error']);

$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$broker = sdBuyerBroker($me);
$first  = (string) ($me['first_name'] ?? '');

// ── This tab's data ───────────────────────────────────────────
$available = $unavailable = $alerts = $enquiries = $myCars = $threads = [];
$myCarCount = sdPrivateReady() ? sdPrivateOpenCount($myId) : 0;
$unread     = sdPrivateUnread($myId);   // 0073: messages waiting, as a buyer and as a seller
$tradeable  = [];
$openThread = null;
$threadMsgs = [];
if ($tab === 'saved') {
    [$available, $unavailable] = sdBuyerSavedCars($myId, 0);
} elseif ($tab === 'alerts') {
    $alerts = sdBuyerAlerts($myId);
} elseif ($tab === 'enquiries') {
    $enquiries = sdBuyerEnquiries($myId);
    // 0071: enquiries on private sellers' cars, in date order with the dealership ones.
    $enquiries = array_merge($enquiries, sdPrivateBuyerEnquiries($myId));
    usort($enquiries, static fn($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
    $tradeable = sdPrivateTradeableLeads($me);   // 0073: "Trade in a car" on recent dealership enquiries
} elseif ($tab === 'messages') {
    $threads = sdPrivateBuyerThreads($myId);
    $tid     = (int) ($_GET['t'] ?? 0);
    if ($tid > 0) {
        $openThread = sdPrivateThreadFor($myId, $tid);
        if ($openThread && $openThread['side'] !== 'buyer') {
            redirect('/account/?tab=cars&thread=' . $tid . '#car-' . (int) $openThread['listing_id']);
        }
    }
    if ($openThread) {
        $threadMsgs = sdPrivateThreadMessages((int) $openThread['id']);
        sdPrivateThreadRead($openThread);
        $unread['buyer'] = max(0, $unread['buyer'] - (int) $openThread['buyer_unread']);
    }
} elseif ($tab === 'cars') {
    $myCars  = sdPrivateListings($myId);
    $myStats = sdPrivateStats($myCars);   // 0072
}
$carName = static fn(array $c, bool $year = true): string => trim(($year ? ($c['year'] ?? '') . ' ' : '') . ($c['make'] ?? '') . ' ' . ($c['model'] ?? '') . ' ' . ($c['variant'] ?? ''));
$carMeta = static function (array $c): string {
    $bits = [(string) ($c['year'] ?? '')];
    if (!empty($c['body_type'])) { $bits[] = sdTaxBodyLabel((string) $c['body_type']); }
    if (($c['condition_type'] ?? '') === 'new') { $bits[] = 'New'; }
    elseif (isset($c['mileage']) && $c['mileage'] !== null) { $bits[] = number_format((int) $c['mileage'], 0, '.', ' ') . ' km'; }
    return implode(' · ', array_filter($bits, static fn($b) => $b !== ''));
};
$carHref = static function (array $c): string {
    $slug = rawurlencode((string) ($c['car_slug'] ?? ''));
    $ref  = (string) ($c['_ref'] ?? '');
    return (!empty($c['desk_slug']) ? '/cars-for-sale/' . rawurlencode((string) $c['desk_slug']) . '/' . $slug . '/' : '/cars-for-sale/car/' . $slug . '/')
         . ($ref !== '' ? '?ref=' . rawurlencode($ref) : '');
};

// ── Layout ────────────────────────────────────────────────────
$pageTitle         = 'My SalesDesk | SalesDesk';
$ogDescription     = 'Your saved cars, alerts and enquiries on SalesDesk.';
$metaRobotsNoindex = true;
$layoutVariant     = 'wide';
$bodyClass         = 'page-my-salesdesk';
$extraCss          = '<link rel="stylesheet" href="' . sdAsset('/assets/css/account.css') . '">' . "\n";
if ($talk && in_array($tab, ['messages', 'cars'], true)) {
    $extraJs = ['/assets/js/account-talk.js'];   // 0073: the sold checklist saves as you tick; a conversation opens at its latest message
}
$includeBrowseCss  = $tab === 'alerts';   // the New alert form's styles (.creq-form) live in browse.css

ob_start();
?>
<section class="msd-head">
  <div class="sd-container">
    <h1 class="msd-head__title">My SalesDesk</h1>
    <p class="msd-head__sub">Hi<?= $first !== '' ? ' ' . $e($first) : '' ?> · signed in as <?= $e($me['email']) ?></p>
    <nav class="msd-tabs" aria-label="My SalesDesk">
      <?php foreach ($tabs as $k => $label): ?>
      <a class="msd-tabs__tab" href="/account/?tab=<?= $e($k) ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>><?= $e($label) ?><?php if ($k === 'cars' && $myCarCount > 0): ?> <span class="msd-tabs__count"><?= $myCarCount ?></span><?php endif; ?><?php if ($k === 'messages' && $unread['buyer'] > 0): ?> <span class="msd-tabs__count msd-tabs__count--new" aria-label="<?= $unread['buyer'] ?> new"><?= $unread['buyer'] ?></span><?php endif; ?><?php if ($k === 'cars' && $unread['seller'] > 0): ?> <span class="msd-tabs__count msd-tabs__count--new"><?= $unread['seller'] ?> new</span><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
</section>

<div class="sd-container msd-body">
  <main class="msd-main" id="main-content">
    <?php if ($flashOk): ?><div class="pub-alert pub-alert--success msd-flash" role="status"><span><?= $e($flashOk) ?></span></div><?php endif; ?>
    <?php if ($flashError): ?><div class="pub-alert pub-alert--error msd-flash" role="alert"><span><?= $e($flashError) ?></span></div><?php endif; ?>

    <?php if ($tab === 'saved'): ?>
    <h2 class="sr-only">Saved cars</h2>
    <div data-wishlist-grid data-wishlist-fresh>
      <?php if ($available || $unavailable): ?>
      <div class="msd-cars" data-wishlist-group>
        <?php foreach (array_merge($available, $unavailable) as $i => $c):
            $gone  = !in_array($c, $available, true);
            $thumb = sdCarThumbUrl(sdCarThumb($c));
            $name  = $carName($c, false); ?>
        <article class="msd-car<?= $gone ? ' is-gone' : '' ?>" data-wish-item<?= $gone ? ' data-wish-noundo' : '' ?>>
          <a class="msd-car__photo" href="<?= $e($carHref($c)) ?>" tabindex="-1" aria-hidden="true">
            <?php if ($thumb): ?>
            <img src="<?= $e($thumb) ?>" alt="" width="320" height="200"<?= $i < 4 ? '' : ' loading="lazy"' ?> decoding="async">
            <?php else: ?>
            <i class="fa-solid fa-car-side"></i>
            <?php endif; ?>
          </a>
          <div class="msd-car__body">
            <p class="msd-car__meta"><?= $e($carMeta($c)) ?></p>
            <h3 class="msd-car__name"><?php if ($gone): ?><?= $e($name) ?><?php else: ?><a href="<?= $e($carHref($c)) ?>"><?= $e($name) ?></a><?php endif; ?></h3>
            <p class="msd-car__price"><?= $gone ? '<span class="msd-tag msd-tag--off">' . (($c['status'] ?? '') === 'sold' ? 'Sold' : 'No longer listed') . '</span>' : $e(sdRand($c['price'])) ?></p>
            <div class="msd-car__actions">
              <?php if (!$gone): ?>
              <a class="pub-btn pub-btn-accent pub-btn-sm" href="<?= $e($carHref($c)) ?>#enquiry">Enquire</a>
              <?php endif; ?>
              <button class="pub-btn pub-btn-ghost pub-btn-sm" type="button" data-wishlist="<?= (int) $c['id'] ?>" aria-pressed="true"
                      aria-label="Remove <?= $e($name) ?>">Remove</button>
            </div>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
      <p class="msd-note">Prices update live. A car that sells is marked Sold.</p>
      <?php endif; ?>
    </div>
    <div class="pub-empty msd-empty" data-wishlist-empty <?= $available || $unavailable ? 'hidden' : '' ?>>
      <span class="pub-empty__icon" aria-hidden="true"><i class="fa-regular fa-heart"></i></span>
      <h3 class="pub-empty__title">No saved cars yet</h3>
      <p class="pub-empty__sub">Tap the heart on any car to keep it here.</p>
      <div class="pub-empty__actions"><a href="<?= $broker ? '/' . $e($broker['desk_slug']) . '/' : '/cars-for-sale/' ?>" class="pub-btn pub-btn-primary">Browse cars</a></div>
    </div>

    <?php elseif ($tab === 'alerts'): ?>
    <h2 class="sr-only">Alerts</h2>
    <?php if ($alerts): ?>
    <ul class="msd-list">
      <?php foreach ($alerts as $a):
          $on = $a['status'] === 'active'; ?>
      <li class="msd-row">
        <div class="msd-row__text">
          <p class="msd-row__title"><?= $e(sdCarRequestLabel($a)) ?></p>
          <p class="msd-row__sub">
            <?php if ($on): ?><span class="msd-tag msd-tag--on">On</span> until <?= $e(date('j M Y', strtotime((string) $a['expires_at']))) ?>
            <?php elseif ($a['status'] === 'paused'): ?><span class="msd-tag">Paused</span> no emails until you start it
            <?php else: ?><span class="msd-tag">Not confirmed</span> start it to get emails<?php endif; ?>
          </p>
        </div>
        <div class="msd-row__actions">
          <a class="pub-btn pub-btn-ghost pub-btn-sm" href="<?= $e(sdCarRequestBrowsePath($a)) ?>">See cars</a>
          <form method="post" action="/account/?tab=alerts">
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="alert"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
            <button class="pub-btn pub-btn-ghost pub-btn-sm" type="submit" name="action" value="<?= $on ? 'pause' : 'start' ?>"><?= $on ? 'Pause' : 'Start' ?></button>
          </form>
          <form method="post" action="/account/?tab=alerts">
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="alert"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
            <button class="pub-btn pub-btn-ghost pub-btn-sm msd-danger" type="submit" name="action" value="delete" aria-label="Delete the alert <?= $e(sdCarRequestLabel($a)) ?>">Delete</button>
          </form>
        </div>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?>
    <p class="msd-lead">No alerts yet. Tell us the car and your budget, and we’ll email you when one is listed.</p>
    <?php endif; ?>
    <?php if (count($alerts) < SD_REQ_PER_EMAIL): ?>
    <details class="msd-new"<?= $alerts ? '' : ' open' ?>>
      <summary class="pub-btn pub-btn-ghost"<?= $alerts ? '' : ' hidden' ?>><i class="fa-solid fa-plus" aria-hidden="true"></i> New alert</summary>
      <?php $crInAccount = true; $crDeskId = !empty($me['signup_desk_id']) ? (int) $me['signup_desk_id'] : null;
            require __DIR__ . '/../views/partials/car-request-form.php'; ?>
    </details>
    <?php endif; ?>
    <p class="msd-note">You get one email a day at most, only when new cars match. Up to <?= SD_REQ_PER_EMAIL ?> alerts.</p>

    <?php elseif ($tab === 'enquiries'): ?>
    <h2 class="sr-only">Enquiries</h2>
    <?php if ($enquiries): ?>
    <ul class="msd-list">
      <?php foreach ($enquiries as $q):
          $forSale = ($q['car_status'] ?? '') === 'active';
          $href = $q['desk_slug'] ? '/cars-for-sale/' . rawurlencode((string) $q['desk_slug']) . '/' . rawurlencode((string) $q['car_slug']) . '/'
                                  : '/cars-for-sale/car/' . rawurlencode((string) $q['car_slug']) . '/'; ?>
      <li class="msd-row">
        <div class="msd-row__text">
          <p class="msd-row__title"><?php if ($forSale): ?><a href="<?= $e($href) ?>"><?= $e($carName($q)) ?></a><?php else: ?><?= $e($carName($q)) ?><?php endif; ?></p>
          <p class="msd-row__sub">Sent to <?= !empty($q['is_private']) ? 'a private seller' : $e($q['dealer_name']) ?> · <?= $e(date('j M Y', strtotime((string) $q['created_at']))) ?></p>
        </div>
        <span class="msd-tag <?= $forSale ? 'msd-tag--on' : 'msd-tag--off' ?>"><?= $forSale ? 'Still for sale' : (($q['car_status'] ?? '') === 'sold' ? 'Sold' : 'No longer listed') ?></span>
        <?php if (empty($q['is_private']) && isset($tradeable[(int) $q['id']])): ?>
        <a class="pub-btn pub-btn-ghost pub-btn-sm msd-row__trade" href="/account/sell/?trade=<?= (int) $q['id'] ?>"><i class="fa-solid fa-handshake" aria-hidden="true"></i> Trade in a car</a>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?>
    <div class="pub-empty msd-empty">
      <span class="pub-empty__icon" aria-hidden="true"><i class="fa-regular fa-envelope"></i></span>
      <h3 class="pub-empty__title">No enquiries yet</h3>
      <p class="pub-empty__sub">When you enquire about a car with <?= $e($me['email']) ?>, it shows here.</p>
    </div>
    <?php endif; ?>
    <p class="msd-note">The dealership (or private seller) contacts you by phone or email. Signed in, your next enquiry is filled in for you and needs no code.</p>

    <?php elseif ($tab === 'messages'): ?>
    <?php require __DIR__ . '/../views/partials/account-messages.php'; ?>

    <?php elseif ($tab === 'cars'): ?>
    <?php require __DIR__ . '/../views/partials/account-my-cars.php'; ?>

    <?php else: ?>
    <h2 class="sr-only">My details</h2>
    <form class="msd-details" method="post" action="/account/?tab=details">
      <?= csrf_hidden_field() ?><input type="hidden" name="do" value="details">
      <label class="pub-form-label" for="msdName">First name</label>
      <input class="pub-form-input bx-input" type="text" id="msdName" name="first_name" value="<?= $e($first) ?>" autocomplete="given-name" maxlength="<?= SD_BUYER_NAME_MAX ?>">
      <label class="pub-form-label" for="msdPhone">Mobile number <span class="bx-opt">(optional, fills in your enquiries)</span></label>
      <input class="pub-form-input bx-input" type="tel" id="msdPhone" name="phone" value="<?= $e($me['phone'] ?? '') ?>" autocomplete="tel" inputmode="tel" placeholder="e.g. 082 123 4567">
      <button class="pub-btn pub-btn-primary" type="submit">Save</button>
    </form>

    <div class="msd-details msd-email" data-buyer-flow data-change="1">
      <form class="bx-step" data-bx-step="email" novalidate>
        <?= csrf_hidden_field() ?>
        <label class="pub-form-label" for="msdEmail">Email address</label>
        <input class="pub-form-input bx-input" type="email" id="msdEmail" name="email" value="<?= $e($me['email']) ?>" autocomplete="email" inputmode="email" required>
        <p class="bx-error" data-bx-error role="alert" hidden></p>
        <p class="msd-hint">Changing it sends a code to the new address.</p>
        <button class="pub-btn pub-btn-ghost bx-submit" type="submit">Change email</button>
      </form>
      <form class="bx-step" data-bx-step="code" novalidate hidden>
        <?= csrf_hidden_field() ?>
        <p class="bx-sheet__lead">We sent a 6-digit code to <strong data-bx-masked></strong>. It works for <?= SD_BUYER_CODE_MINUTES ?> minutes.</p>
        <label class="pub-form-label" for="msdCode">Code</label>
        <input class="pub-form-input bx-input bx-code" type="text" id="msdCode" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
        <p class="bx-error" data-bx-error role="alert" hidden></p>
        <button class="pub-btn pub-btn-primary bx-submit" type="submit">Confirm new email</button>
        <div class="bx-links">
          <button class="bx-link" type="button" data-bx-back>Keep my email</button>
          <button class="bx-link" type="button" data-bx-resend>Send it again</button>
        </div>
      </form>
    </div>

    <div class="msd-danger-zone">
      <form method="post" action="/account/?tab=details">
        <?= csrf_hidden_field() ?><input type="hidden" name="do" value="signout_all">
        <button class="bx-link" type="submit">Sign out on every device</button>
      </form>
      <details class="msd-delete">
        <summary class="bx-link msd-danger">Delete my account</summary>
        <form method="post" action="/account/?tab=details">
          <?= csrf_hidden_field() ?><input type="hidden" name="do" value="delete">
          <label class="msd-check"><input type="checkbox" name="confirm" value="1" required> Yes, delete my account, saved cars and alerts</label>
          <button class="pub-btn pub-btn-ghost msd-danger" type="submit">Delete my account</button>
        </form>
      </details>
      <p class="msd-hint">Deleting removes your saved cars and alerts at once. Enquiries you sent stay with the dealership.
        An account unused for <?= SD_BUYER_UNUSED_MONTHS ?> months is deleted. <a href="/privacy">Privacy Policy</a></p>
    </div>
    <?php endif; ?>
  </main>

  <aside class="msd-side" aria-label="<?= $tab === 'cars' ? 'Selling safely' : ($tab === 'messages' ? 'Buying safely' : 'Your broker') ?>">
    <?php if ($tab === 'messages'): ?>
    <div class="msd-card">
      <p class="msd-card__label">Buying safely</p>
      <ul class="msd-safe">
        <li>See the car and its papers before you pay anything.</li>
        <li>Never pay a deposit to “hold” a car, a courier, or a “release fee”.</li>
        <li>Check that the registration papers match the seller’s ID.</li>
      </ul>
    </div>
    <?php elseif ($tab === 'cars'): ?>
    <div class="msd-card">
      <p class="msd-card__label">Selling safely</p>
      <ul class="msd-safe">
        <?php if ($talk): ?>
        <li>Talk in Messages until you’re ready to share your number.</li>
        <li>Nobody needs a courier, a “release fee” or a deposit to buy a car.</li>
        <?php else: ?>
        <li>Meet buyers in daylight, somewhere public.</li>
        <li>Never pay anyone a fee to “release” a payment.</li>
        <?php endif; ?>
        <li>Hand over the car and papers only once the money has cleared in your account.</li>
      </ul>
    </div>
    <?php if (!empty($me['phone'])): ?>
    <div class="msd-card msd-card--soft">
      Your mobile number (<?= $e(sdPrivateMaskPhone((string) $me['phone'])) ?>) is for SalesDesk only. Buyers never see it.
    </div>
    <?php endif; ?>
    <?php elseif ($broker):
        $bName = trim(($broker['first_name'] ?? '') . ' ' . ($broker['last_name'] ?? ''));
        $bInit = strtoupper(mb_substr((string) $broker['desk_name'], 0, 1) . mb_substr((string) (explode(' ', (string) $broker['desk_name'])[1] ?? ''), 0, 1)); ?>
    <div class="msd-card">
      <p class="msd-card__label">Your broker</p>
      <div class="msd-broker">
        <span class="msd-broker__avatar" aria-hidden="true"><?= $e($bInit) ?></span>
        <div>
          <p class="msd-broker__name"><?= $e($broker['desk_name']) ?></p>
          <?php if ($bName !== ''): ?><p class="msd-broker__sub"><?= $e($bName) ?></p><?php endif; ?>
        </div>
      </div>
      <p class="msd-hint">Your enquiries on SalesDesk go to them until <?= $e(date('j M Y', strtotime((string) $broker['until']))) ?>.</p>
      <a class="pub-btn pub-btn-ghost pub-btn-full" href="/<?= $e(rawurlencode((string) $broker['desk_slug'])) ?>/">Browse their desk</a>
    </div>
    <?php endif; ?>
    <?php if ($tab !== 'cars'): ?>
    <div class="msd-card msd-card--soft">Signed in, your saved cars, alerts and enquiries follow you to any phone or computer.</div>
    <?php endif; ?>
  </aside>
</div>
<?php
$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
