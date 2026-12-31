<?php
/**
 * My SalesDesk → My cars (0071, docs/decisions/private-sellers.md). Included by account/index.php, which sets
 * $me, $myId, $myCars (sdPrivateListings()), $myCarCount, $myStats (sdPrivateStats()), $e, $carName.
 *
 * Each car: status (Live / Being checked / Not live / Hidden / Offer accepted / Sold), its figures, its enquiries
 * (name, when, message, Call, Email), Edit, Mark as sold, Remove (0085: live cars have one "Take it off SalesDesk",
 * which asks "Did it sell?", for SalesDesk only). Buyers' details are cleared when the car is sold or
 * removed.
 * 0072 (phase 2): "Still for sale?" at the top (asked every 2 weeks; no answer in 7 days hides the car), each car's
 * figures (views and enquiries in 14 days, saves, offers, dealerships that looked), a hint when a car buyers see gets
 * views but no enquiries, and dealerships' offers with Accept (asks first) / Decline. An accepted offer shows the
 * dealership's name and address, with "Sold to them" and "It fell through".
 * 0073 (phase 3): Lower the price (only lower, no new check; buyers who saved it and matching alerts are told), Counter
 * on a dealership's offer (once), the car's Messages (thread list and the open conversation, ?thread=), and on a sold
 * car the sold checklist (5 ticks, a guide).
 */
if (!isset($myId, $myCars)) {
    http_response_code(404);
    exit;
}
$offersOn = sdPrivateOffersReady();
$p3       = sdPrivatePhase3Ready();
$openTid  = $p3 ? (int) ($_GET['thread'] ?? 0) : 0;
$openT    = $openTid ? sdPrivateThreadFor($myId, $openTid) : null;
if ($openT && $openT['side'] !== 'seller') {
    $openT = null;
}
$myStats  = $myStats ?? [];
$canList  = $myCarCount < SD_PRIVATE_MAX_CARS;
$when = static function (string $at): string {
    $t = strtotime($at);
    if (date('Y-m-d', $t) === date('Y-m-d')) { return 'today, ' . date('H:i', $t); }
    if (date('Y-m-d', $t) === date('Y-m-d', strtotime('-1 day'))) { return 'yesterday'; }
    return date('j M', $t);
};
$num = static fn($n): string => number_format((int) $n, 0, '.', ' ');
$statusTag = [
    'live'     => ['Live', 'msd-tag--on'],
    'pending'  => ['Being checked', 'msd-tag--wait'],
    'declined' => ['Not live', 'msd-tag--bad'],
    'hidden'   => ['Hidden', 'msd-tag--bad'],
    'reserved' => ['Offer accepted', 'msd-tag--info'],
    'sold'     => ['Sold', 'msd-tag--off'],
];
$audLabel = ['buyers' => 'Buyers only', 'both' => 'Buyers and dealership offers', 'offers' => 'Dealership offers only'];
$short = static fn(array $c): string => trim((string) $c['model']) !== '' ? (string) $c['model'] : 'car';
$post  = static function (int $id, string $do, string $action, string $label, string $class, string $aria = '') use ($e): string {
    return '<form method="post" action="/account/?tab=cars">' . csrf_hidden_field()
         . '<input type="hidden" name="do" value="' . $e($do) . '"><input type="hidden" name="id" value="' . $id . '">'
         . '<button class="' . $e($class) . '" type="submit" name="action" value="' . $e($action) . '"' . ($aria !== '' ? ' aria-label="' . $e($aria) . '"' : '') . '>' . $e($label) . '</button></form>';
};

// "Still for sale?" questions waiting, and hidden cars.
$asks = $offersOn ? array_values(array_filter($myCars, static fn($c) => $c['listing_status'] === 'hidden'
    || (in_array($c['listing_status'], ['live', 'reserved'], true) && !empty($c['still_due_at'])))) : [];
?>
<div class="msd-sell-head">
  <div>
    <h2 class="msd-sell-head__title">Cars you’re selling</h2>
    <p class="msd-sell-head__sub">
      <?php if ($myCarCount === 0): ?>Sell your own car on SalesDesk, free. Up to <?= SD_PRIVATE_MAX_CARS ?> cars at a time.
      <?php else: ?><?= $myCarCount ?> of <?= SD_PRIVATE_MAX_CARS ?> used.<?= $canList ? '' : ' Mark one sold or remove it to list another.' ?><?php endif; ?>
    </p>
  </div>
  <?php if ($canList): ?>
  <a class="pub-btn pub-btn-accent" href="/account/sell/"><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= $myCarCount === 0 ? 'List your car' : 'List a car' ?></a>
  <?php endif; ?>
</div>

<?php foreach ($asks as $c):
    $hidden = $c['listing_status'] === 'hidden';
    $resv   = $c['listing_status'] === 'reserved'; ?>
<section class="msd-still<?= $hidden ? ' msd-still--hidden' : '' ?>" aria-label="Is your <?= $e($short($c)) ?> still for sale?">
  <div class="msd-still__text">
    <p class="msd-still__q"><?= $hidden ? 'Your ' . $e($short($c)) . ' is hidden. Is it still for sale?' : ($resv ? 'Did your ' . $e($short($c)) . ' sell?' : 'Is your ' . $e($short($c)) . ' still for sale?') ?></p>
    <p class="msd-still__sub"><?php if ($hidden): ?>We didn’t hear back, so buyers and dealerships don’t see it. Say it’s still for sale and it’s back straight away. Hidden cars come off SalesDesk after <?= SD_PRIVATE_HIDDEN_DAYS ?> days.
    <?php elseif ($resv): ?>You accepted a dealership’s offer on <?= $e(date('j F', strtotime((string) $c['still_confirmed_at']))) ?>. If the deal fell through, your car goes back on SalesDesk.
    <?php else: ?>We ask every 2 weeks, so buyers and dealerships only see cars they can buy. No answer by <?= $e(date('j F', strtotime((string) $c['still_due_at']))) ?> and it’s hidden until you say it’s still for sale.<?php endif; ?></p>
  </div>
  <div class="msd-still__actions">
    <?= $post((int) $c['listing_id'], 'still', 'yes', $resv ? 'It fell through: put it back' : 'Yes, still for sale', 'pub-btn pub-btn-accent pub-btn-sm') ?>
    <?= $post((int) $c['listing_id'], 'still', 'sold', $resv ? 'Yes, it’s sold' : 'It’s sold', 'pub-btn pub-btn-ghost pub-btn-sm') ?>
  </div>
</section>
<?php endforeach; ?>

<?php if (!$myCars): ?>
<div class="pub-empty msd-empty">
  <span class="pub-empty__icon" aria-hidden="true"><i class="fa-solid fa-car-side"></i></span>
  <h3 class="pub-empty__title">No cars yet</h3>
  <p class="pub-empty__sub">Add the car’s details and at least <?= SD_PRIVATE_PHOTOS_MIN ?> photos. SalesDesk checks every car before buyers see it, usually within one working day.</p>
</div>
<?php else: ?>
<ul class="msd-sell-list">
  <?php foreach ($myCars as $c):
      $lid    = (int) $c['listing_id'];
      $st     = $c['listing_status'];
      $aud    = (string) ($c['audience'] ?? 'buyers');
      [$tagLabel, $tagClass] = $statusTag[$st] ?? ['', ''];
      $photos = json_decode((string) $c['image_urls'], true) ?: [];
      $thumb  = $photos ? sdCarThumbUrl((string) $photos[0]) : '';
      $enqs   = (int) $c['enquiry_count'] > 0 ? sdPrivateEnquiriesFor($lid) : [];
      $meta   = implode(' · ', array_filter([(string) $c['year'], $c['mileage'] !== null ? $num($c['mileage']) . ' km' : '',
                                              sdRand($c['price']), (string) $c['town'], $offersOn ? ($audLabel[$aud] ?? '') : '']));
      $open   = in_array($st, SD_PRIVATE_OPEN, true);
      $public = $st === 'live' && $aud !== 'offers';
      $href   = '/cars-for-sale/car/' . rawurlencode((string) $c['car_slug']) . '/';
      $s      = $myStats[$lid] ?? null;
      $showS  = $s && in_array($st, ['live', 'hidden', 'reserved'], true);
      $offers = $offersOn && $aud !== 'buyers' ? sdPrivateSellerOffers($lid) : [];
      $openOf = array_values(array_filter($offers, static fn($o) => $o['is_open']));
      $won    = $offersOn && $st === 'reserved' ? sdPrivateAcceptedOffer($lid) : null;
      $nudge  = $s && $offersOn ? sdPrivateNudge($c, $s) : null;
      // 0073
      $talks  = $p3 ? sdPrivateListingThreads($lid) : [];
      $talkNew = array_sum(array_map(static fn($t) => (int) $t['seller_unread'], $talks));
      $was    = $p3 ? sdPrivateWasPrice($c, (float) $c['price']) : null;
      $canLow = $p3 && $st === 'live';
      if ($was) {
          $meta = str_replace(sdRand($c['price']), sdRand($c['price']) . ' (was ' . sdRand($was) . ')', $meta);
      } ?>
  <li class="msd-sell" id="car-<?= $lid ?>">
    <div class="msd-sell__row">
      <span class="msd-sell__photo" aria-hidden="true">
        <?php if ($thumb): ?><img src="<?= $e($thumb) ?>" alt="" width="200" height="130" decoding="async"><?php else: ?><i class="fa-solid fa-car-side"></i><?php endif; ?>
      </span>
      <div class="msd-sell__text">
        <span class="msd-tag <?= $tagClass ?>"><?= $e($tagLabel) ?></span>
        <h3 class="msd-sell__name"><?php if ($public): ?><a href="<?= $e($href) ?>"><?= $e($carName($c, false)) ?></a><?php else: ?><?= $e($carName($c, false)) ?><?php endif; ?></h3>
        <p class="msd-sell__meta"><?= $e($meta) ?></p>
      </div>
      <div class="msd-sell__actions">
        <?php if ($open && $st !== 'reserved'): ?>
        <a class="pub-btn pub-btn-ghost pub-btn-sm" href="/account/sell/?edit=<?= $lid ?>">Edit</a>
        <?php endif; ?>
        <?php $offAsk = in_array($st, ['live', 'hidden'], true) && sdPrivatePhase4Ready(); ?>
        <?php if ($offAsk):   // 0085: one way off, which asks "Did it sell?" (for SalesDesk only) ?>
        <details class="msd-sell__more msd-off">
          <summary class="pub-btn pub-btn-ghost pub-btn-sm">Take it off SalesDesk</summary>
          <form class="msd-off__form" method="post" action="/account/?tab=cars">
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="private"><input type="hidden" name="id" value="<?= $lid ?>">
            <fieldset class="msd-off__answers">
              <legend class="pub-form-label">Did it sell?</legend>
              <?php foreach (SD_PRIVATE_SOLD_VIA as $vk => [$vt, $vs]): ?>
              <label class="msd-off__answer"><input type="radio" name="sold_via" value="<?= $e($vk) ?>" required>
                <span><strong><?= $e($vt) ?></strong><small><?= $e($vs) ?></small></span></label>
              <?php endforeach; ?>
            </fieldset>
            <button class="pub-btn pub-btn-primary pub-btn-sm" type="submit" name="action" value="off">Take it off</button>
            <p class="msd-hint">Your answer is for SalesDesk only. Buyers and dealerships don’t see it. Its messages close<?= $offersOn && $aud !== 'buyers' ? ', open offers end' : '' ?> and buyers’ details on its enquiries are cleared.</p>
          </form>
        </details>
        <?php elseif (in_array($st, ['live', 'hidden'], true)): ?>
        <?= $post($lid, 'private', 'sold', 'Mark as sold', 'pub-btn pub-btn-primary pub-btn-sm') ?>
        <?php endif; ?>
        <?php if ($open && $st !== 'reserved' && !$offAsk): ?>
        <details class="msd-sell__more">
          <summary class="bx-link msd-danger">Remove</summary>
          <form method="post" action="/account/?tab=cars">
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="private"><input type="hidden" name="id" value="<?= $lid ?>">
            <p class="msd-hint">It comes off SalesDesk, buyers’ details on its enquiries are cleared<?= $offersOn && $aud !== 'buyers' ? ', and open offers end' : '' ?>.</p>
            <button class="pub-btn pub-btn-ghost pub-btn-sm msd-danger" type="submit" name="action" value="remove">Remove this car</button>
          </form>
        </details>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($canLow):
        $reach = sdPrivatePriceReach($c);
        $mid   = sdPrivateSimilarMedian($c); ?>
    <details class="msd-lower" id="lower-<?= $lid ?>">
      <summary class="pub-btn pub-btn-ghost pub-btn-sm">Lower the price</summary>
      <form class="msd-lower__form" method="post" action="/account/?tab=cars">
        <?= csrf_hidden_field() ?><input type="hidden" name="do" value="lower_price"><input type="hidden" name="id" value="<?= $lid ?>">
        <label class="pub-form-label" for="low<?= $lid ?>">New price (R)</label>
        <div class="msd-lower__row">
          <input class="pub-form-input" type="number" id="low<?= $lid ?>" name="price" min="<?= (int) ceil((float) $c['price'] / 2) ?>" max="<?= (int) $c['price'] - 1 ?>" step="1" inputmode="numeric" required>
          <button class="pub-btn pub-btn-accent pub-btn-sm" type="submit">Lower it</button>
        </div>
        <p class="msd-hint">Lower than today’s <?= $e(sdRand($c['price'])) ?>.
          <?php if ($aud === 'offers'): ?>Dealerships see the new price straight away.
          <?php elseif ($reach['saved'] + $reach['alerts'] > 0): ?>We’ll tell the <strong><?= $num($reach['saved']) ?> <?= $reach['saved'] === 1 ? 'person' : 'people' ?> who saved it</strong> and <strong><?= $num($reach['alerts']) ?> buyer<?= $reach['alerts'] === 1 ? '' : 's' ?> whose alerts match</strong>.
          <?php else: ?>Buyers see it straight away, with “was <?= $e(sdRand($c['price'])) ?>”.<?php endif; ?>
          <?php if ($mid['median']): ?>Similar cars’ middle price: <?= $e(sdRand($mid['median'])) ?>.<?php endif; ?>
          To raise the price, use Edit: the car is checked again.</p>
      </form>
    </details>
    <?php endif; ?>

    <?php if ($showS): ?>
    <dl class="msd-stats">
      <?php if ($aud !== 'offers'): ?>
      <div class="msd-stat"><dt>views, last <?= SD_PRIVATE_STATS_DAYS ?> days</dt><dd><?= $num($s['views']) ?></dd></div>
      <div class="msd-stat"><dt>saved it</dt><dd><?= $num($s['saves']) ?></dd></div>
      <div class="msd-stat"><dt><?= $p3 ? 'buyers messaged' : 'enquiries' ?></dt><dd><?= $num($s['enquiries']) ?></dd></div>
      <?php else: ?>
      <div class="msd-stat"><dt>dealerships looked, last <?= SD_PRIVATE_STATS_DAYS ?> days</dt><dd><?= $num($s['dealers_seen']) ?></dd></div>
      <?php endif; ?>
      <?php if ($aud !== 'buyers'): ?>
      <div class="msd-stat"><dt>dealership offers</dt><dd><?= $num($s['offers']) ?></dd></div>
      <?php endif; ?>
    </dl>
    <?php if ($aud === 'offers' && $st === 'live'): ?>
    <p class="msd-sell__note">Not shown to buyers. Only dealerships see it, with your town but never your name or number.</p>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($nudge): ?>
    <p class="msd-sell__note msd-sell__note--tip"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
      <span><strong>Lots of views, no enquiries yet.</strong> Sellers in this spot often check the price or add clearer photos.<?php if ($nudge['median']): ?> The middle price of <?= (int) $nudge['count'] ?> similar cars on SalesDesk is <?= $e(sdRand($nudge['median'])) ?>.<?php endif; ?>
      <a href="/account/sell/?edit=<?= $lid ?>">Change the price or photos</a></span></p>
    <?php endif; ?>

    <?php if ($st === 'pending'): ?>
    <p class="msd-sell__note">SalesDesk is checking this car, usually within one working day. We’ll email you when it’s live.</p>
    <?php elseif ($st === 'declined'): ?>
    <p class="msd-sell__note msd-sell__note--bad"><strong>Why it isn’t live:</strong> <?= $e($c['decline_reason']) ?> Change it with Edit, and it’s checked again.</p>
    <?php elseif ($st === 'sold' && $p3):
        $ticks = (int) ($c['checklist'] ?? 0);
        $done  = 0;
        foreach (array_keys(SD_PRIVATE_CHECKLIST) as $b) { $done += ($ticks & $b) ? 1 : 0; } ?>
    <form class="msd-check-list" method="post" action="/account/?tab=cars" data-autosubmit>
      <?= csrf_hidden_field() ?><input type="hidden" name="do" value="checklist"><input type="hidden" name="id" value="<?= $lid ?>">
      <p class="msd-check-list__title">Before you hand over the car</p>
      <?php foreach (SD_PRIVATE_CHECKLIST as $bit => [$t, $txt]): ?>
      <label class="msd-check-list__item">
        <input type="checkbox" name="ticks[]" value="<?= $bit ?>"<?= ($ticks & $bit) ? ' checked' : '' ?>>
        <span><strong><?= $e($t) ?></strong> <?= $e($txt) ?></span>
      </label>
      <?php endforeach; ?>
      <div class="msd-check-list__foot">
        <p class="msd-hint"><?= $done ?> of <?= count(SD_PRIVATE_CHECKLIST) ?> done. This list is a guide, not legal advice.</p>
        <button class="pub-btn pub-btn-ghost pub-btn-sm" type="submit" data-autosubmit-button>Save</button>
      </div>
    </form>
    <?php elseif ($st === 'sold'): ?>
    <p class="msd-sell__note">Sold. It’s off SalesDesk, and you can list another car.</p>
    <?php endif; ?>

    <?php if ($won): ?>
    <div class="msd-won" role="status">
      <p class="msd-won__title">You accepted <?= $e(sdRand($won['amount'])) ?> from <?= $e($won['company_name']) ?></p>
      <p class="msd-won__text">They have your first name, mobile number and registration number, and will call you to book an inspection. Your car is off SalesDesk while they look at it. Nothing is final until you both sign.</p>
      <?php if (($addr = sdPrivateDealerAddress($won)) !== ''): ?>
      <p class="msd-won__text"><strong><?= $e($won['company_name']) ?></strong> · <?= $e($addr) ?></p>
      <?php endif; ?>
      <div class="msd-won__actions">
        <?= $post($lid, 'private', 'sold', 'Sold to them', 'pub-btn pub-btn-primary pub-btn-sm') ?>
        <?= $post($lid, 'fell', 'fell', 'It fell through: put my car back', 'pub-btn pub-btn-ghost pub-btn-sm') ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($offers && $st !== 'reserved'): ?>
    <details class="msd-enq msd-offers"<?= $openOf ? ' open' : '' ?>>
      <summary class="msd-enq__toggle"><?= count($openOf) ?> open offer<?= count($openOf) === 1 ? '' : 's' ?><?= count($offers) > count($openOf) ? ' · ' . (count($offers) - count($openOf)) . ' earlier' : '' ?></summary>
      <?php if ($openOf): ?>
      <p class="msd-hint">Every offer is subject to inspection. Dealerships usually offer less than a private buyer pays, but they buy quickly and handle the paperwork.</p>
      <?php endif; ?>
      <ul class="msd-enq__list">
        <?php foreach ($offers as $o): ?>
        <li class="msd-offer<?= $o['is_open'] ? '' : ' msd-offer--closed' ?>">
          <div class="msd-offer__main">
            <p class="msd-offer__amount"><?= $e(sdRand($o['amount'])) ?></p>
            <p class="msd-offer__who"><?= $e($o['company_name'] . ($o['city'] ? ', ' . $o['city'] : '')) ?><?php if ($o['is_open']): ?> · <?= $e(sdPrivateEndsText((string) $o['expires_at'])) ?><?php endif; ?></p>
            <?php if ($o['note']): ?><p class="msd-enq__msg">“<?= $e($o['note']) ?>”</p><?php endif; ?>
            <?php if ($p3 && $o['is_open'] && !empty($o['counter_amount'])): ?>
            <p class="msd-offer__counter">You said you’d take <strong><?= $e(sdRand($o['counter_amount'])) ?></strong>. Waiting for <?= $e($o['company_name']) ?>: they accept it or make a new offer while theirs stands.</p>
            <?php elseif ($p3 && $o['is_open'] && (int) $o['counter_used'] === 1): ?>
            <p class="msd-offer__counter">They answered your counter-offer with this new offer. Accept or decline it.</p>
            <?php endif; ?>
          </div>
          <?php $countered = $p3 && !empty($o['counter_amount']);
                $canCounter = $p3 && (int) ($o['counter_used'] ?? 0) === 0 && (float) $o['amount'] < (float) $c['price']; ?>
          <?php if ($o['is_open'] && $st === 'live' && $countered): ?>
          <div class="msd-offer__actions">
            <?= $post((int) $o['id'], 'offer', 'decline', 'Decline', 'pub-btn pub-btn-ghost pub-btn-sm', 'Decline ' . sdRand($o['amount']) . ' from ' . $o['company_name']) ?>
          </div>
          <?php elseif ($o['is_open'] && $st === 'live'): ?>
          <div class="msd-offer__actions">
            <?php if ($canCounter): ?>
            <details class="msd-offer__accept msd-offer__counter-box">
              <summary class="pub-btn pub-btn-ghost pub-btn-sm">Counter</summary>
              <form class="msd-offer__confirm" method="post" action="/account/?tab=cars">
                <?= csrf_hidden_field() ?><input type="hidden" name="do" value="counter"><input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
                <label class="pub-form-label" for="ctr<?= (int) $o['id'] ?>">I’d take (R)</label>
                <input class="pub-form-input" type="number" id="ctr<?= (int) $o['id'] ?>" name="amount" min="<?= (int) $o['amount'] + 1 ?>" max="<?= (int) $c['price'] ?>" step="1" inputmode="numeric" required>
                <p class="msd-hint">Between their <?= $e(sdRand($o['amount'])) ?> and your <?= $e(sdRand($c['price'])) ?>. You can counter once. They accept it, or make a new offer.</p>
                <button class="pub-btn pub-btn-accent pub-btn-sm" type="submit">Send counter</button>
              </form>
            </details>
            <?php endif; ?>
            <details class="msd-offer__accept">
              <summary class="pub-btn pub-btn-primary pub-btn-sm">Accept</summary>
              <div class="msd-offer__confirm">
                <p class="msd-offer__confirm-q">Accept <?= $e(sdRand($o['amount'])) ?> from <?= $e($o['company_name']) ?>?</p>
                <p class="msd-hint">We give them your first name, mobile number and registration number so they can book an inspection. Your car comes off SalesDesk while they inspect it, and the other offers end. Nothing is final until you both sign.</p>
                <?= $post((int) $o['id'], 'offer', 'accept', 'Accept offer', 'pub-btn pub-btn-accent pub-btn-sm') ?>
              </div>
            </details>
            <?= $post((int) $o['id'], 'offer', 'decline', 'Decline', 'pub-btn pub-btn-ghost pub-btn-sm', 'Decline ' . sdRand($o['amount']) . ' from ' . $o['company_name']) ?>
          </div>
          <?php elseif (!$o['is_open']): ?>
          <span class="msd-tag msd-tag--off"><?= $e($o['label']) ?></span>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
    </details>
    <?php endif; ?>

    <?php if ($talks):
        $openHere = $openT && (int) $openT['listing_id'] === $lid ? $openT : null; ?>
    <details class="msd-enq msd-talk"<?= $openHere || $talkNew > 0 ? ' open' : '' ?>>
      <summary class="msd-enq__toggle">Messages · <?= count($talks) ?> buyer<?= count($talks) === 1 ? '' : 's' ?><?= $talkNew > 0 ? ' · ' . $talkNew . ' new' : '' ?></summary>
      <div class="msd-chat msd-chat--car<?= $openHere ? ' has-open' : '' ?>">
        <ul class="msd-chat__list" aria-label="Buyers who messaged about your <?= $e($short($c)) ?>">
          <?php foreach ($talks as $t):
              $on = $openHere && (int) $openHere['id'] === (int) $t['id']; ?>
          <li>
            <a class="msd-chat__row<?= $on ? ' is-on' : '' ?>" href="/account/?tab=cars&amp;thread=<?= (int) $t['id'] ?>#car-<?= $lid ?>"<?= $on ? ' aria-current="true"' : '' ?>>
              <span class="msd-chat__name"><?= $e($t['buyer_name']) ?><?php if ((int) $t['seller_unread'] > 0 && !$on): ?> <span class="msd-tabs__count msd-tabs__count--new"><?= (int) $t['seller_unread'] ?> new</span><?php endif; ?></span>
              <span class="msd-chat__last"><?= (int) $t['flagged'] === 1 ? '<span class="pmsg__flag">check this</span> · ' : '' ?><?= $e($t['last_text']) ?></span>
            </a>
          </li>
          <?php endforeach; ?>
        </ul>
        <div class="msd-chat__open">
          <?php if ($openHere):
              $thr = $openHere; $thrMsgs = sdPrivateThreadMessages((int) $thr['id']);
              sdPrivateThreadRead($thr); ?>
          <a class="msd-chat__back" href="/account/?tab=cars#car-<?= $lid ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> All buyers</a>
          <header class="msd-chat__head"><p class="msd-chat__who"><?= $e($thr['buyer_name']) ?></p></header>
          <?php require __DIR__ . '/private-thread.php'; ?>
          <?php else: ?>
          <p class="msd-chat__pick">Choose a buyer to read and answer.</p>
          <?php endif; ?>
        </div>
      </div>
      <p class="msd-hint">Numbers stay hidden until one of you shares. We email you when there’s a new message.</p>
    </details>
    <?php endif; ?>

    <?php if ($enqs): ?>
    <details class="msd-enq"<?= $st === 'live' ? ' open' : '' ?>>
      <summary class="msd-enq__toggle"><?= count($enqs) ?> enquir<?= count($enqs) === 1 ? 'y' : 'ies' ?></summary>
      <ul class="msd-enq__list">
        <?php foreach ($enqs as $q): ?>
        <li class="msd-enq__item">
          <?php if ($q['cleared_at']): ?>
          <p class="msd-enq__who">A buyer · <?= $e($when((string) $q['created_at'])) ?></p>
          <p class="msd-hint">Their details were cleared when the car came off SalesDesk.</p>
          <?php else: ?>
          <p class="msd-enq__who"><?= $e($q['buyer_name']) ?> · <?= $e($when((string) $q['created_at'])) ?></p>
          <?php if ($q['buyer_message']): ?><p class="msd-enq__msg">“<?= $e($q['buyer_message']) ?>”</p><?php endif; ?>
          <div class="msd-enq__actions">
            <a class="pub-btn pub-btn-ghost pub-btn-sm" href="tel:<?= $e(preg_replace('/[^\d+]/', '', (string) $q['buyer_phone'])) ?>"><i class="fa-solid fa-phone" aria-hidden="true"></i> Call <?= $e($q['buyer_phone']) ?></a>
            <?php if ($q['buyer_email']): ?>
            <a class="pub-btn pub-btn-ghost pub-btn-sm" href="mailto:<?= $e($q['buyer_email']) ?>?subject=<?= rawurlencode('Your enquiry: ' . $carName($c)) ?>"><i class="fa-regular fa-envelope" aria-hidden="true"></i> Email</a>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
    </details>
    <?php endif; ?>
  </li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>
<p class="msd-note">Buyers’ details are for selling this car only. They’re cleared when the car is sold or removed.<?= $offersOn ? ' A dealership gets your name, mobile and registration number only if you accept its offer.' : '' ?></p>
