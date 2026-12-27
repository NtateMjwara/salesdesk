<?php
/**
 * Private cars in the dealership portal (0072, docs/decisions/private-sellers.md): app/dealer/private-cars.php and
 * app/exec/private-cars.php set $pd = [dealer_id, user_id, self, can_write, can_email] and include this.
 *
 * Views: Near you (cars taking offers, the dealership's province by default; ?id= opens one, with the offer form),
 * Offers sent (last 90 days), Accepted (?offer= opens one: the seller's first name, mobile and registration number,
 * then "We bought it" / "It fell through"). Never the seller's name or number before they accept.
 * 0073 (phase 3): trade-ins from the dealership's own leads (only this dealership sees them for 48 hours from
 * SalesDesk's check, whatever the province; with a link to the lead), and the seller's counter-offer (Accept R …, or a
 * new offer between the two).
 */
if (!isset($pd)) {
    http_response_code(404);
    exit;
}
$self     = (string) $pd['self'];
$dealerId = (int) $pd['dealer_id'];
$ready    = sdPrivateOffersReady() && $dealerId > 0;
$p3       = sdPrivatePhase3Ready();
if ($p3) {
    require_once __DIR__ . '/../../includes/private_tools.php';
}
$leadsUrl = str_replace('private-cars', 'leads', $self);
// 0073: this dealership's own trade-in (from one of its leads): "only you, 41 h left".
$tradeFlag = static function (array $c) use ($p3, $dealerId): ?string {
    if (!$p3 || (int) ($c['trade_in_dealer_id'] ?? 0) !== $dealerId) {
        return null;
    }
    $h = sdPrivateFirstLookHours($c, $dealerId);
    return $h > 0 ? 'Trade-in from your lead · only you, ' . $h . ' h left' : 'Trade-in from your lead';
};
$e        = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$num      = static fn($n): string => number_format((int) $n, 0, '.', ' ');
$carOf    = static fn(array $r): string => trim($r['year'] . ' ' . $r['make'] . ' ' . $r['model'] . ' ' . ($r['variant'] ?? ''));
$ago      = static function (?string $at): string {
    if (!$at) { return ''; }
    $d = (int) floor((strtotime(date('Y-m-d')) - strtotime(date('Y-m-d', strtotime($at)))) / 86400);
    return $d <= 0 ? 'today' : ($d === 1 ? 'yesterday' : $d . ' days ago');
};

$views  = ['near' => 'Near you', 'sent' => 'Offers sent', 'won' => 'Accepted'];
$view   = isset($views[$_GET['view'] ?? '']) ? (string) $_GET['view'] : 'near';
$myProv = $ready ? sdPrivateDealerProvince($dealerId) : null;

// Filters (Near you). No province in the URL = the dealership's own; "all" = every province.
$provIn   = (string) ($_GET['province'] ?? '');
$province = $provIn === 'all' ? null : (in_array($provIn, SD_TAX_PROVINCES, true) ? $provIn : $myProv);
$make     = (string) ($_GET['make'] ?? '');
$maxPrice = (int) ($_GET['max_price'] ?? 0);
$prices   = [100000, 150000, 200000, 300000, 400000, 500000, 750000];

$url = static function (array $set = []) use ($self, $view, $provIn, $make, $maxPrice): string {
    $p = array_merge(['view' => $view === 'near' ? null : $view, 'province' => $provIn, 'make' => $make, 'max_price' => $maxPrice ?: null], $set);
    $p = array_filter($p, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return $self . ($p ? '?' . http_build_query($p) : '');
};

$kept = $_SESSION['pd_offer'] ?? null;
unset($_SESSION['pd_offer']);

$cars = $open = $offers = [];
$openOffer = null;
if ($ready) {
    if ($view === 'near') {
        $cars = sdPrivateDealerCars($dealerId, ['province' => $province, 'make' => $make, 'max_price' => $maxPrice]);
        $id   = (int) ($_GET['id'] ?? 0);
        if ($id > 0 && ($open = sdPrivateDealerCar($dealerId, $id) ?? [])) {
            sdPrivateMarkSeen($id, $dealerId);
        }
    } else {
        $offers = sdPrivateDealerOffers($dealerId, $view);
        $oid    = (int) ($_GET['offer'] ?? 0);
        foreach ($offers as $o) {
            if ((int) $o['id'] === $oid) { $openOffer = $o; }
        }
    }
}
$counts = $ready ? sdPrivateDealerCounts($dealerId) : ['sent' => 0, 'won' => 0];
$hasDetail = $open || $openOffer;
?>
<div class="lead-screen pdc<?= $hasDetail ? ' has-detail' : '' ?>">

  <section class="lead-screen__list" aria-label="Private cars">
    <?= sdUiPageHeader('Private *cars*', $p3
        ? 'Cars private sellers want to sell, and trade-ins from buyers who enquired with you. Make an offer: if the seller accepts, you get their name, mobile and registration number. No fees.'
        : 'Cars private sellers want to sell, checked by SalesDesk. Make an offer: if the seller accepts, you get their name, mobile and registration number to book an inspection. No fees.') ?>

    <?php if (!$ready): ?>
    <?= sdUiEmpty('Private cars aren’t open yet', 'They open soon. Check back in a few days.', [], 'fa-solid fa-car-side') ?>
    <?php else: ?>
    <?php
      $seg = [];
      foreach ($views as $k => $label) {
          $seg[$k] = ['label' => $label, 'href' => $self . ($k === 'near' ? '' : '?view=' . $k),
                      'count' => $k === 'near' ? sdPrivateDealerCarCount($myProv, $dealerId) : $counts[$k]];
      }
      echo sdUiSegmented($seg, $view, 'Private cars');
    ?>

    <?php if ($view === 'near'): ?>
    <?php
      $provOpts = $myProv ? ['' => $myProv . ' (yours)', 'all' => 'All provinces'] : ['' => 'All provinces'];
      foreach (SD_TAX_PROVINCES as $p) {
          if ($p !== $myProv) { $provOpts[$p] = $p; }
      }
      $makeOpts  = ['' => 'Any make'] + array_combine(sdPrivateDealerMakes(), sdPrivateDealerMakes());
      $priceOpts = ['' => 'Any price'];
      foreach ($prices as $p) { $priceOpts[(string) $p] = 'Up to ' . sdRand($p); }
      echo sdUiFilterBar(['action' => $self, 'params' => $_GET, 'search' => null, 'keep' => [],
          'fields' => [['name' => 'province', 'label' => 'Province', 'options' => $provOpts],
                       ['name' => 'make', 'label' => 'Make', 'options' => $makeOpts],
                       ['name' => 'max_price', 'label' => 'Price', 'options' => $priceOpts]],
          'count' => count($cars), 'noun' => ['car', 'cars']]);
    ?>
    <?php if (!empty($pd['can_email'])): $mailOn = sdPrivateDealerEmailOn($dealerId); ?>
    <form method="post" action="<?= $e($self) ?>" class="pdc-mail">
      <?= csrf_hidden_field() ?><input type="hidden" name="do" value="email"><input type="hidden" name="on" value="<?= $mailOn ? '0' : '1' ?>">
      <span><i class="fa-regular fa-envelope" aria-hidden="true"></i> Daily email of new private cars<?= $myProv ? ' in ' . $e($myProv) : '' ?>: <strong><?= $mailOn ? 'on' : 'off' ?></strong></span>
      <button class="ui-btn ui-btn--ghost" type="submit"><?= $mailOn ? 'Switch off' : 'Switch on' ?></button>
    </form>
    <?php endif; ?>

    <?php if (!$cars): ?>
    <?= ($make !== '' || $maxPrice || $provIn !== '')
        ? sdUiEmpty('No private cars match', 'Try another province, make or price.', [['Clear the filters', $self]], 'fa-solid fa-magnifying-glass', 'no-results')
        : sdUiEmpty('No private cars near you yet', 'When a private seller' . ($myProv ? ' in ' . $myProv : '') . ' asks for dealership offers, the car shows here. See every province with the filter.', [['All provinces', $self . '?province=all']], 'fa-solid fa-car-side') ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach ($cars as $c):
          $trade = $tradeFlag($c);
          $flag = $c['my_offer'] !== null ? null : ($c['audience'] === 'offers' ? 'Offers only · not shown to buyers' : (!$c['seen'] ? 'New' : null));
          if ($trade !== null) {
              $flag = null;
          }
          echo sdUiRow([
              'href'   => $url(['id' => (int) $c['listing_id']]),
              'icon'   => 'fa-solid fa-car-side',
              'tone'   => $c['seen'] ? 'grey' : '',
              'title'  => $carOf($c),
              'sub'    => implode(' · ', array_filter([$c['mileage'] !== null ? $num($c['mileage']) . ' km' : '', sdRand($c['price']), (string) $c['town']])),
              'meta'   => array_values(array_filter([$flag, 'listed ' . $ago($c['live_at'] ?? $c['reviewed_at'])])),
              'pill'   => $c['my_offer'] !== null
                  ? (!empty($c['my_counter']) ? sdUiPill('mine', 'Counter-offer: ' . sdRand($c['my_counter']), 'amber') : sdUiPill('mine', 'Your offer: ' . sdRand($c['my_offer']), 'green'))
                  : ($trade !== null ? sdUiPill('trade', $trade, 'amber') : ''),
              'active' => $open && (int) $open['listing_id'] === (int) $c['listing_id'],
          ]);
      endforeach; ?>
    </div>
    <?php endif; ?>

    <?php else: /* sent, won */ ?>
    <?php if (!$offers): ?>
    <?= $view === 'sent'
        ? sdUiEmpty('No offers yet', 'Open a car in Near you and make an offer. The seller sees your dealership’s name, town, offer and note.', [['Near you', $self]], 'fa-solid fa-hand-holding-dollar')
        : sdUiEmpty('No accepted offers', 'When a seller accepts your offer, their details show here so you can book an inspection.', [], 'fa-solid fa-handshake') ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach ($offers as $o):
          [$label, $tone] = sdPrivateOfferState($o);
          $isWon = in_array($o['status'], ['accepted', 'bought', 'fell_through'], true);
          $when  = match ((string) $o['status']) {
              'open'     => strtotime((string) $o['expires_at']) > time() ? 'stands until ' . date('j M', strtotime((string) $o['expires_at'])) : 'ran out ' . date('j M', strtotime((string) $o['expires_at'])),
              'accepted' => 'accepted ' . date('j M', strtotime((string) $o['answered_at'])),
              'declined' => 'seller declined ' . date('j M', strtotime((string) ($o['answered_at'] ?? $o['updated_at']))),
              default    => date('j M', strtotime((string) ($o['outcome_at'] ?? $o['updated_at']))),
          };
          $live = $o['listing_status'] === 'live';
          echo sdUiRow([
              'href'   => $isWon ? $self . '?view=won&offer=' . (int) $o['id'] : ($live ? $self . '?id=' . (int) $o['listing_id'] : null),
              'icon'   => 'fa-solid fa-car-side',
              'tone'   => $o['status'] === 'accepted' ? 'green' : ($label === 'Waiting' ? '' : 'grey'),
              'title'  => $carOf($o),
              'sub'    => sdRand($o['amount']) . ' · ' . $when,
              'meta'   => [trim((string) $o['town'] . ', ' . (string) $o['province'], ', ')],
              'pill'   => sdUiPill('offer', $label, $tone),
              'active' => $openOffer && (int) $openOffer['id'] === (int) $o['id'],
          ]);
      endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
  </section>

  <?php if ($open):
    $photos = json_decode((string) $open['image_urls'], true) ?: [];
    $ctx    = sdPriceContext(['id' => (int) $open['car_id'], 'make' => $open['make'], 'model' => $open['model'], 'year' => $open['year'],
                              'price' => $open['price'], 'mileage' => $open['mileage'], 'condition_type' => 'used', 'body_type' => $open['body_type']]);
    $mine   = $open['my_offer'] !== null ? sdPrivateMyOffer($dealerId, (int) $open['listing_id']) : null;
    $k      = $kept && (int) $kept['id'] === (int) $open['listing_id'] ? $kept : null;
    $svc    = sdCarFieldOptions()['service_history'][$open['service_history']] ?? '—';
  ?>
  <section class="lead-screen__detail" aria-label="Private car">
    <article class="lead-detail pc-detail">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= $e($url(['id' => null])) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Private cars</a>
        <div class="lead-detail__title-row">
          <h2 class="lead-detail__name"><?= $e($carOf($open)) ?></h2>
          <a class="ui-iconbtn lead-detail__close" href="<?= $e($url(['id' => null])) ?>" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
        <p class="lead-detail__car"><?= $e(implode(' · ', array_filter([
            $open['mileage'] !== null ? $num($open['mileage']) . ' km' : '', (string) $open['transmission'],
            trim($open['town'] . ', ' . $open['province'], ', '), 'listed ' . $ago($open['live_at'] ?? $open['reviewed_at'])]))) ?></p>
        <?php $openTrade = $tradeFlag($open); ?>
        <?php if ($openTrade !== null): ?>
        <div class="lead-detail__pills"><?= sdUiPill('trade', $openTrade, 'amber') ?></div>
        <?php elseif ($open['audience'] === 'offers'): ?>
        <div class="lead-detail__pills"><?= sdUiPill('offers', 'Offers only · not shown to buyers', 'amber') ?></div>
        <?php endif; ?>
      </header>
      <div class="lead-detail__body">
        <?php if ($openTrade !== null && ($tl = sdPrivateTradeLeadInfo((int) $open['trade_in_lead_id'], $dealerId))): ?>
        <div class="pdc-trade" role="note">
          <i class="fa-solid fa-handshake" aria-hidden="true"></i>
          <p><strong>The buyer on your lead</strong> <a href="<?= $e($leadsUrl . '?id=' . (int) $tl['id']) ?>"><?= $e($tl['first']) ?> · <?= $e($tl['car']) ?></a>
            wants to trade this car in. <?= sdPrivateFirstLookHours($open, $dealerId) > 0
                ? 'Only your dealership sees it for ' . SD_PRIVATE_FIRST_LOOK_HOURS . ' hours; then other dealerships in ' . $e($open['province'] ?: 'the province') . ' can make offers too.'
                : 'Other dealerships can make offers on it now too.' ?></p>
        </div>
        <?php endif; ?>
        <?php if ($photos): ?>
        <div class="pc-photos">
          <?php foreach ($photos as $i => $p): ?>
          <a href="<?= $e($p) ?>" target="_blank" rel="noopener" class="pc-photo"><img src="<?= $e(sdCarThumbUrl((string) $p)) ?>" alt="Photo <?= $i + 1 ?> of the <?= $e($open['model']) ?>" width="200" height="150" loading="lazy"></a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <dl class="cl-facts">
          <div><dt>Seller’s asking price</dt><dd><strong><?= $e(sdRand($open['price'])) ?></strong></dd></div>
          <div><dt>Similar cars on SalesDesk</dt><dd><?= $ctx ? 'middle price ' . $e(sdRand($ctx['median'])) . ' (' . (int) $ctx['count'] . ' cars)' : 'Too few to compare' ?></dd></div>
          <div><dt>Service history</dt><dd><?= $e($svc) ?></dd></div>
          <div><dt>Finance</dt><dd><?= $open['finance_status'] === 'financed' ? 'Still being paid off' : 'Paid off' ?></dd></div>
          <?php if ($open['colour'] || $open['fuel_type']): ?>
          <div><dt>Colour and fuel</dt><dd><?= $e(implode(' · ', array_filter([(string) $open['colour'], (string) $open['fuel_type']]))) ?></dd></div>
          <?php endif; ?>
        </dl>
        <?php if ($open['description']): ?>
        <p class="pc-desc pdc-desc">“<?= nl2br($e($open['description'])) ?>”</p>
        <?php endif; ?>

        <section class="cl-section" aria-labelledby="pdcOffer">
          <h3 class="cl-section__title" id="pdcOffer"><?= $mine ? 'Your offer' : 'Make an offer' ?></h3>
          <?php $counter = $p3 && $mine && !empty($mine['counter_amount']) ? (int) round((float) $mine['counter_amount']) : 0; ?>
          <?php if ($counter > 0): ?>
          <div class="pdc-counter" role="status">
            <p><strong>The seller would take <?= $e(sdRand($counter)) ?>.</strong> You offered <?= $e(sdRand($mine['amount'])) ?>. Accept it, or make a new offer while yours stands (until <?= $e(date('j M, H:i', strtotime((string) $mine['expires_at']))) ?>). The seller can’t counter again.</p>
            <?php if (!empty($pd['can_write'])): ?>
            <form method="post" action="<?= $e($url(['id' => (int) $open['listing_id']])) ?>">
              <?= csrf_hidden_field() ?><input type="hidden" name="do" value="counter_accept"><input type="hidden" name="offer_id" value="<?= (int) $mine['id'] ?>"><input type="hidden" name="listing_id" value="<?= (int) $open['listing_id'] ?>">
              <?= sdUiButton('Accept ' . sdRand($counter), null, 'primary', 'fa-solid fa-handshake', ['type' => 'submit']) ?>
            </form>
            <?php endif; ?>
          </div>
          <?php elseif ($mine): ?>
          <p class="pdc-sent" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>
            <span><strong>Offer sent: <?= $e(sdRand($mine['amount'])) ?></strong>, standing until <?= $e(date('j M, H:i', strtotime((string) $mine['expires_at']))) ?>.
            We’ll tell you when the seller answers. You can raise it while it stands.</span></p>
          <?php endif; ?>
          <?php if (empty($pd['can_write'])): ?>
          <p class="pdc-note">You can look at these cars, but making offers is for the dealer principal and the dealership’s team.</p>
          <?php else: ?>
          <?php $amountHelp = $counter > 0 ? 'More than ' . sdRand($mine['amount']) . ', less than the seller’s ' . sdRand($counter) . '.'
                : ($mine ? 'More than ' . sdRand($mine['amount']) . ', up to the asking price.' : 'Up to the asking price of ' . sdRand($open['price']) . '.'); ?>
          <?php $fold = $mine && !$k; ?>
          <?= $fold ? '<details class="pdc-form-wrap"><summary class="ui-btn ui-btn--secondary pdc-raise">' . ($counter > 0 ? 'Or make a new offer' : 'Raise the offer') . '</summary>' : '<div class="pdc-form-wrap">' ?>
            <form method="post" action="<?= $e($url(['id' => (int) $open['listing_id']])) ?>" class="pdc-form">
              <?= csrf_hidden_field() ?><input type="hidden" name="do" value="offer"><input type="hidden" name="listing_id" value="<?= (int) $open['listing_id'] ?>">
              <?= sdUiField('Your offer (R)', '<input class="ui-input" id="pdcAmount" name="amount" inputmode="numeric" autocomplete="off" required placeholder="e.g. 300 000" value="' . $e($k['amount'] ?? '') . '">',
                  'pdcAmount', $amountHelp, (string) ($k['error'] ?? '')) ?>
              <fieldset class="pdc-days">
                <legend class="ui-field__label">It stands for</legend>
                <div class="pdc-days__opts">
                  <?php foreach (SD_PRIVATE_OFFER_DAYS as $d): ?>
                  <label class="pdc-day"><input type="radio" name="days" value="<?= $d ?>"<?= $d === SD_PRIVATE_OFFER_DEFAULT_DAYS ? ' checked' : '' ?>><span><?= $d ?> day<?= $d === 1 ? '' : 's' ?></span></label>
                  <?php endforeach; ?>
                </div>
              </fieldset>
              <?= sdUiField('A note to the seller (optional)', '<textarea class="ui-input" id="pdcNote" name="note" rows="3" maxlength="' . SD_PRIVATE_OFFER_NOTE_MAX . '" placeholder="e.g. We can inspect on Saturday and pay the same day.">' . $e($k['note'] ?? '') . '</textarea>',
                  'pdcNote', 'Every offer is subject to inspection. The seller sees your dealership’s name and town, your offer and your note.') ?>
              <?= sdUiButton($counter > 0 ? 'Send new offer' : ($mine ? 'Raise the offer' : 'Send offer'), null, $counter > 0 ? 'secondary' : 'primary', 'fa-solid fa-paper-plane', ['type' => 'submit']) ?>
            </form>
          <?= $fold ? '</details>' : '</div>' ?>
          <?php endif; ?>
        </section>
      </div>
    </article>
  </section>
  <?php endif; ?>

  <?php if ($openOffer):
    $o       = $openOffer;
    $cleared = !empty($o['details_cleared_at']);
    $first   = $cleared ? 'The seller' : (string) $o['seller_name'];
  ?>
  <section class="lead-screen__detail" aria-label="Accepted offer">
    <article class="lead-detail pc-detail">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= $e($self . '?view=won') ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Accepted</a>
        <div class="lead-detail__title-row">
          <h2 class="lead-detail__name"><?= $e($carOf($o)) ?></h2>
          <a class="ui-iconbtn lead-detail__close" href="<?= $e($self . '?view=won') ?>" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
        <p class="lead-detail__car"><?= $e(implode(' · ', array_filter([$o['mileage'] !== null ? $num($o['mileage']) . ' km' : '', 'asking ' . sdRand($o['price']), trim($o['town'] . ', ' . $o['province'], ', ')]))) ?></p>
        <div class="lead-detail__pills"><?php [$lab, $tone] = sdPrivateOfferState($o); echo sdUiPill('offer', $lab, $tone); ?></div>
      </header>
      <div class="lead-detail__body">
        <?php if ($o['status'] === 'accepted'): ?>
        <div class="pdc-won" role="status">
          <p class="pdc-won__title"><?= $e($first) ?> accepted your <?= $e(sdRand($o['amount'])) ?></p>
          <p class="pdc-won__text">Call <?= $e($first) ?> to book an inspection. The car is off SalesDesk while you look at it.</p>
        </div>
        <?php elseif ($o['status'] === 'bought'): ?>
        <p class="pdc-sent"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><span>You bought it for <?= $e(sdRand($o['amount'])) ?>, <?= $e(date('j M Y', strtotime((string) $o['outcome_at']))) ?>.</span></p>
        <?php else: ?>
        <p class="pdc-note">It fell through on <?= $e(date('j M Y', strtotime((string) $o['outcome_at']))) ?>. The car went back on SalesDesk.</p>
        <?php endif; ?>

        <?php if ($cleared): ?>
        <p class="pdc-note">The seller’s details were cleared <?= SD_PRIVATE_OFFER_KEEP_DAYS ?> days after the outcome.</p>
        <?php else: ?>
        <dl class="cl-facts">
          <div><dt>Seller</dt><dd><?= $e(trim($o['seller_name'] . ($o['town'] ? ', ' . $o['town'] : ''), ', ')) ?></dd></div>
          <div><dt>Mobile</dt><dd><?= $o['seller_phone'] ? '<a href="tel:' . $e(preg_replace('/[^\d+]/', '', (string) $o['seller_phone'])) . '">' . $e($o['seller_phone']) . '</a>' : '—' ?></dd></div>
          <div><dt>Registration number</dt><dd><?= $e($o['reg_number'] ?: '—') ?></dd></div>
          <div><dt>Finance</dt><dd><?= $o['finance_status'] === 'financed' ? 'Still being paid off: ask for the settlement letter' : 'Paid off' ?></dd></div>
        </dl>
        <?php endif; ?>

        <?php if ($o['status'] === 'accepted' && !empty($pd['can_write'])): ?>
        <section class="cl-section" aria-labelledby="pdcAfter">
          <h3 class="cl-section__title" id="pdcAfter">After the inspection</h3>
          <div class="pdc-outcome">
            <?= sdUiPostButton('We bought it', ['do' => 'outcome', 'offer_id' => (int) $o['id'], 'what' => 'bought', CSRF_TOKEN_NAME => generateCSRFToken()], 'primary', 'fa-solid fa-check',
                sdUiConfirmAttrs('Did you buy this car?', 'It comes off SalesDesk for good, and the seller is told.', 'We bought it', false), $self) ?>
            <?= sdUiPostButton('It fell through', ['do' => 'outcome', 'offer_id' => (int) $o['id'], 'what' => 'fell', CSRF_TOKEN_NAME => generateCSRFToken()], 'secondary', '',
                sdUiConfirmAttrs('Did the deal fall through?', 'The car goes back on SalesDesk and the seller is told.', 'It fell through'), $self) ?>
          </div>
        </section>
        <?php endif; ?>
        <p class="pdc-note">The seller’s details are for buying this car only. They’re cleared <?= SD_PRIVATE_OFFER_KEEP_DAYS ?> days after you mark the outcome.</p>
      </div>
    </article>
  </section>
  <?php endif; ?>

</div>
