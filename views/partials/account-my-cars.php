<?php
/**
 * My SalesDesk → My cars (0071, docs/decisions/private-sellers.md). Included by account/index.php, which sets
 * $me, $myId, $myCars (sdPrivateListings()), $myCarCount, $myStats (sdPrivateStats()), $e, $carName.
 *
 * Each car: status (Live / Being checked / Not live / Hidden / Offer accepted / Sold), its figures, its enquiries
 * (name, when, message, Call, Email), Edit, Mark as sold, Remove. Buyers' details are cleared when the car is sold or
 * removed.
 * 0072 (phase 2): "Still for sale?" at the top (asked every 2 weeks; no answer in 7 days hides the car), each car's
 * figures (views and enquiries in 14 days, saves, offers, dealerships that looked), a hint when a car buyers see gets
 * views but no enquiries, and dealerships' offers with Accept (asks first) / Decline. An accepted offer shows the
 * dealership's name and address, with "Sold to them" and "It fell through".
 */
if (!isset($myId, $myCars)) {
    http_response_code(404);
    exit;
}
$offersOn = sdPrivateOffersReady();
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
      $nudge  = $s && $offersOn ? sdPrivateNudge($c, $s) : null; ?>
  <li class="msd-sell">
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
        <?php if (in_array($st, ['live', 'hidden'], true)): ?>
        <?= $post($lid, 'private', 'sold', 'Mark as sold', 'pub-btn pub-btn-primary pub-btn-sm') ?>
        <?php endif; ?>
        <?php if ($open && $st !== 'reserved'): ?>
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

    <?php if ($showS): ?>
    <dl class="msd-stats">
      <?php if ($aud !== 'offers'): ?>
      <div class="msd-stat"><dt>views, last <?= SD_PRIVATE_STATS_DAYS ?> days</dt><dd><?= $num($s['views']) ?></dd></div>
      <div class="msd-stat"><dt>saved it</dt><dd><?= $num($s['saves']) ?></dd></div>
      <div class="msd-stat"><dt>enquiries</dt><dd><?= $num($s['enquiries']) ?></dd></div>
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
          </div>
          <?php if ($o['is_open'] && $st === 'live'): ?>
          <div class="msd-offer__actions">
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
