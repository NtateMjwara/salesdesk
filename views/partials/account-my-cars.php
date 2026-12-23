<?php
/**
 * My SalesDesk → My cars (0071, docs/decisions/private-sellers.md). Included by account/index.php, which sets
 * $me, $myId, $myCars (sdPrivateListings()), $myCarCount, $e, $carName.
 *
 * Each car: status (Live / Being checked / Not live / Sold), its enquiries (name, when, message, Call, Email), Edit,
 * Mark as sold (live only), Remove. Buyers' details are cleared when the car is sold or removed.
 */
if (!isset($myId, $myCars)) {
    http_response_code(404);
    exit;
}
$canList = $myCarCount < SD_PRIVATE_MAX_CARS;
$when = static function (string $at): string {
    $t = strtotime($at);
    if (date('Y-m-d', $t) === date('Y-m-d')) { return 'today, ' . date('H:i', $t); }
    if (date('Y-m-d', $t) === date('Y-m-d', strtotime('-1 day'))) { return 'yesterday'; }
    return date('j M', $t);
};
$statusTag = [
    'live'     => ['Live', 'msd-tag--on'],
    'pending'  => ['Being checked', 'msd-tag--wait'],
    'declined' => ['Not live', 'msd-tag--bad'],
    'sold'     => ['Sold', 'msd-tag--off'],
];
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

<?php if (!$myCars): ?>
<div class="pub-empty msd-empty">
  <span class="pub-empty__icon" aria-hidden="true"><i class="fa-solid fa-car-side"></i></span>
  <h3 class="pub-empty__title">No cars yet</h3>
  <p class="pub-empty__sub">Add the car’s details and at least <?= SD_PRIVATE_PHOTOS_MIN ?> photos. SalesDesk checks every car before buyers see it, usually within one working day.</p>
</div>
<?php else: ?>
<ul class="msd-sell-list">
  <?php foreach ($myCars as $c):
      $st     = $c['listing_status'];
      [$tagLabel, $tagClass] = $statusTag[$st] ?? ['', ''];
      $photos = json_decode((string) $c['image_urls'], true) ?: [];
      $thumb  = $photos ? sdCarThumbUrl((string) $photos[0]) : '';
      $enqs   = (int) $c['enquiry_count'] > 0 ? sdPrivateEnquiriesFor((int) $c['listing_id']) : [];
      $meta   = implode(' · ', array_filter([(string) $c['year'], $c['mileage'] !== null ? number_format((int) $c['mileage'], 0, '.', ' ') . ' km' : '',
                                              sdRand($c['price']), (string) $c['town']]));
      $open   = in_array($st, ['pending', 'live', 'declined'], true);
      $href   = '/cars-for-sale/car/' . rawurlencode((string) $c['car_slug']) . '/'; ?>
  <li class="msd-sell">
    <div class="msd-sell__row">
      <span class="msd-sell__photo" aria-hidden="true">
        <?php if ($thumb): ?><img src="<?= $e($thumb) ?>" alt="" width="200" height="130" decoding="async"><?php else: ?><i class="fa-solid fa-car-side"></i><?php endif; ?>
      </span>
      <div class="msd-sell__text">
        <span class="msd-tag <?= $tagClass ?>"><?= $e($tagLabel) ?></span>
        <h3 class="msd-sell__name"><?php if ($st === 'live'): ?><a href="<?= $e($href) ?>"><?= $e($carName($c, false)) ?></a><?php else: ?><?= $e($carName($c, false)) ?><?php endif; ?></h3>
        <p class="msd-sell__meta"><?= $e($meta) ?></p>
      </div>
      <div class="msd-sell__actions">
        <?php if ($open): ?>
        <a class="pub-btn pub-btn-ghost pub-btn-sm" href="/account/sell/?edit=<?= (int) $c['listing_id'] ?>">Edit</a>
        <?php endif; ?>
        <?php if ($st === 'live'): ?>
        <form method="post" action="/account/?tab=cars">
          <?= csrf_hidden_field() ?><input type="hidden" name="do" value="private"><input type="hidden" name="id" value="<?= (int) $c['listing_id'] ?>">
          <button class="pub-btn pub-btn-primary pub-btn-sm" type="submit" name="action" value="sold">Mark as sold</button>
        </form>
        <?php endif; ?>
        <?php if ($open): ?>
        <details class="msd-sell__more">
          <summary class="bx-link msd-danger">Remove</summary>
          <form method="post" action="/account/?tab=cars">
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="private"><input type="hidden" name="id" value="<?= (int) $c['listing_id'] ?>">
            <p class="msd-hint">It comes off SalesDesk, and buyers’ details on its enquiries are cleared.</p>
            <button class="pub-btn pub-btn-ghost pub-btn-sm msd-danger" type="submit" name="action" value="remove">Remove this car</button>
          </form>
        </details>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($st === 'pending'): ?>
    <p class="msd-sell__note">SalesDesk is checking this car, usually within one working day. We’ll email you when it’s live.</p>
    <?php elseif ($st === 'declined'): ?>
    <p class="msd-sell__note msd-sell__note--bad"><strong>Why it isn’t live:</strong> <?= $e($c['decline_reason']) ?> Change it with Edit, and it’s checked again.</p>
    <?php elseif ($st === 'sold'): ?>
    <p class="msd-sell__note">Sold. It’s off SalesDesk, and you can list another car.</p>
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
<p class="msd-note">Buyers’ details are for selling this car only. They’re cleared when the car is sold or removed.</p>
