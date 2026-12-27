<?php
/**
 * One car card for the broker's Marketplace and My desk (app/broker/inventory.php), so both pages look and
 * read the same: photo with the same badges, title, price, dealer and city, what the broker earns (with the
 * % and any network bonus), a meta line, and one action at the bottom.
 *
 *   Marketplace: meta = mileage · condition · brokers sharing; action = Add to desk / On your desk.
 *   My desk:     meta = views · leads · mileage; action = Share (or "paused by the dealership");
 *                the ⋯ menu holds Remove from desk.
 *
 * Optional: $cardIdx (position in the grid): the first row (4) loads straight away, the first photo first (LCP).
 * Needs: $car, $cardMode ('market' | 'desk'), $e, $rand, $csrf, $myBonuses; market: $rules, $atLimit, $carLimit,
 * $mktBackQs; desk: $siteUrl, $deskSlug.
 */
$imgs     = json_decode((string) ($car['image_urls'] ?? '[]'), true) ?: [];
require_once __DIR__ . '/../../../includes/car_thumbs.php';
$img      = sdCarThumbUrl($imgs[0] ?? null);   // card-size copy of an uploaded photo
$commRand = $car['commission_type'] === 'fixed'
    ? (float) $car['commission_value']
    : round((float) $car['price'] * ((float) $car['commission_value'] / 100), 2);
$carLabel = "{$car['year']} {$car['make']} {$car['model']}";
$bonus    = $myBonuses[(int) ($car['org_id'] ?? 0)] ?? null;
$isDesk   = $cardMode === 'desk';
$status   = (string) ($car['car_status'] ?? 'active');
$live     = $status === 'active';
$onDesk   = !$isDesk && (int) ($car['on_desk'] ?? 0) === 1;
$pct      = rtrim(rtrim(number_format((float) $car['commission_value'], 2, '.', ''), '0'), '.');
if ($isDesk) {
    // The broker's own link to the car: their desk's address, with their tracking code.
    $trackedCarUrl = $siteUrl . '/cars-for-sale/' . rawurlencode((string) $deskSlug) . '/' . rawurlencode((string) $car['car_slug'])
        . '/?ref=' . urlencode((string) $car['tracking_code']);
    $waText = "Check out this {$carLabel} for " . $rand($car['price']) . ": {$trackedCarUrl}" . (str_contains($trackedCarUrl, '?') ? '&' : '?') . 'via=whatsapp';   // via: Analytics (0074)
}
?>
<article class="mk-card<?= $onDesk ? ' is-added' : '' ?><?= $live ? '' : ' is-off' ?>">
  <div class="mk-card__media">
    <?php if ($img): ?><img src="<?= $e($img) ?>" alt="" decoding="async"<?= ($cardIdx ?? 99) < 4 ? (($cardIdx ?? 99) === 0 ? ' fetchpriority="high"' : '') : ' loading="lazy"' ?>><?php else: ?><span class="mk-card__noimg"><i class="fa-solid fa-car-side" aria-hidden="true"></i></span><?php endif; ?>
    <?php if (!$live): ?>
    <span class="mk-card__badge"><?= sdUiPill($status) ?></span>
    <?php elseif (($car['dealer_verification'] ?? '') === 'verified'): ?>
    <span class="mk-card__badge"><?= sdUiPill('verified', 'Verified dealer') ?></span>
    <?php endif; ?>
    <?php if ((int) ($car['network_exclusive'] ?? 0)): /* 4a */ ?>
    <span class="mk-card__net" title="Only the business’s network brokers can list this car"><i class="fa-solid fa-lock" aria-hidden="true"></i> Network only</span>
    <?php endif; ?>
  </div>
  <div class="mk-card__body">
    <div class="mk-card__top">
      <h3 class="mk-card__title"><?= $e($carLabel) ?></h3>
      <?php if ($isDesk): ?>
      <details class="car-menu mk-menu" data-ui-menu>
        <summary class="ui-iconbtn" aria-label="More for the <?= $e($carLabel) ?>"><i class="fa-solid fa-ellipsis" aria-hidden="true"></i></summary>
        <div class="car-menu__list">
          <form method="POST" <?= sdUiConfirmAttrs('Take the ' . $carLabel . ' off your desk?', 'Its link stops working. You can add it again from the Marketplace.', 'Remove') ?>>
            <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
            <input type="hidden" name="action" value="remove_from_desk">
            <input type="hidden" name="car_id" value="<?= (int) $car['id'] ?>">
            <button class="ui-menu__item" type="submit"><i class="fa-solid fa-minus" aria-hidden="true"></i>Remove from desk</button>
          </form>
        </div>
      </details>
      <?php endif; ?>
    </div>
    <p class="mk-card__price"><?= $rand($car['price']) ?></p>
    <p class="mk-card__dealer"><?= $e($car['dealer_name']) ?><?= !empty($car['dealer_city']) ? ' · ' . $e($car['dealer_city']) : '' ?></p>
    <p class="mk-earn"><i class="fa-solid fa-sack-dollar" aria-hidden="true"></i> You earn <strong><?= $rand($commRand) ?></strong>
      <?php if ($car['commission_type'] !== 'fixed'): ?><span class="mk-earn__pct">(<?= $e($pct) ?>%)</span><?php endif; ?></p>
    <?php if ($bonus): /* 4a */ ?>
    <p class="mk-bonus"><i class="fa-solid fa-gift" aria-hidden="true"></i> Network bonus <strong>+<?= $rand(sdBonusAmount($bonus['type'], $bonus['value'], $car['price'])) ?></strong></p>
    <?php endif; ?>
    <p class="mk-card__meta">
      <?php if ($isDesk): ?>
      <span><i class="fa-regular fa-eye" aria-hidden="true"></i> <?= (int) $car['views'] ?> view<?= (int) $car['views'] === 1 ? '' : 's' ?></span>
      <span><i class="fa-solid fa-user-plus" aria-hidden="true"></i> <?= (int) $car['lead_count'] ?> lead<?= (int) $car['lead_count'] === 1 ? '' : 's' ?></span>
      <?php if (!empty($car['mileage'])): ?><span><?= number_format((int) $car['mileage'], 0, '.', ' ') ?> km</span><?php endif; ?>
      <?php else: ?>
      <?php if (!empty($car['mileage'])): ?><span><?= number_format((int) $car['mileage'], 0, '.', ' ') ?> km</span><?php endif; ?>
      <span><?= $e(ucfirst((string) $car['condition_type'])) ?></span>
      <span><i class="fa-solid fa-users" aria-hidden="true"></i> <?= (int) $car['broker_count'] ?> broker<?= (int) $car['broker_count'] === 1 ? '' : 's' ?> sharing</span>
      <?php endif; ?>
    </p>
    <div class="mk-card__action">
      <?php if ($isDesk && $live): ?>
      <details class="ui-filter__panel mk-share" data-ui-sheet>
        <summary class="ui-btn ui-btn--primary"><i class="fa-solid fa-share-nodes" aria-hidden="true"></i><span>Share</span></summary>
        <div class="ui-sheet" role="group" aria-label="Share the <?= $e($carLabel) ?>">
          <div class="ui-sheet__grip" aria-hidden="true"></div>
          <div class="ui-sheet__head"><strong>Share the <?= $e($carLabel) ?></strong></div>
          <div class="ui-sheet__body">
            <p class="mk-share__note">This link is yours: leads from it come to you.</p>
            <label class="sr-only" for="shareUrl-<?= (int) $car['id'] ?>">Your link</label>
            <input class="ui-input mk-share__url" id="shareUrl-<?= (int) $car['id'] ?>" value="<?= $e($trackedCarUrl) ?>" readonly>
            <div class="mk-share__actions">
              <a class="ui-btn ui-btn--primary" href="https://wa.me/?text=<?= rawurlencode($waText) ?>" target="_blank" rel="noopener">
                <i class="fa-brands fa-whatsapp" aria-hidden="true"></i><span>WhatsApp</span></a>
              <?= sdUiCopyButton($trackedCarUrl) ?>
              <a class="ui-btn ui-btn--ghost" href="<?= $e($trackedCarUrl) ?>" target="_blank" rel="noopener"><span>Preview</span>
                <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
            </div>
          </div>
        </div>
      </details>
      <?php elseif ($isDesk): ?>
      <p class="mk-card__off">Paused by the dealership, so its link is off for now.</p>
      <?php elseif ($onDesk): ?>
      <a class="ui-btn ui-btn--secondary mk-added" href="/app/broker/inventory?tab=desk"><i class="fa-solid fa-check" aria-hidden="true"></i><span>On your desk</span></a>
      <?php elseif (!$rules['can_add']): ?>
      <button class="ui-btn ui-btn--secondary" type="button" disabled><i class="fa-solid fa-lock" aria-hidden="true"></i><span><?= $rules['mode'] === 'pending' ? 'Waiting for approval' : 'Not available' ?></span></button>
      <?php else: ?>
      <form method="POST" data-add-to-desk>
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="add_to_desk">
        <input type="hidden" name="car_id" value="<?= (int) $car['id'] ?>">
        <input type="hidden" name="back" value="<?= $e($mktBackQs) ?>">
        <?php if ($atLimit): ?>
        <button class="ui-btn ui-btn--secondary" type="submit" disabled data-full title="Your desk is full (<?= $e(sdLimitText($carLimit)) ?> cars)"><i class="fa-solid fa-lock" aria-hidden="true"></i><span>Desk full</span></button>
        <?php else: ?>
        <button class="ui-btn ui-btn--primary" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i><span>Add to desk</span></button>
        <?php endif; ?>
      </form>
      <?php endif; ?>
    </div>
  </div>
</article>
