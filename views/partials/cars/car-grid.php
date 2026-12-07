<?php
/**
 * UX phase 2: the car cards on the dealer and exec Cars screens.
 * Pause, Resume and Mark as sold live in each card's "⋯" menu (Mark as sold asks first), so the
 * card's loudest thing is the car, not an action. The menu items are buttons of one form for the whole grid
 * (car_action = "pause:123", read by sdInventoryPostAction() in includes/inventory_list.php; Dec 2026 speed audit:
 * a form per item made 200 forms on a page).
 * Needs: $cars, $csrf, $carActions (subset of ['edit', 'pause', 'resume', 'sold'] this user may do),
 *        $carShowExec (bool: show who listed it), $carHoldWho (who to contact about a SalesDesk hold),
 *        $carEditPath (edit-car: '/app/dealer/car-edit' or '/app/exec/car-edit', when 'edit' is allowed).
 * Optional: $carActionOwner (int: a sales exec's id; the actions only show on cars that exec listed. 0057 audit, B2:
 *           an exec sees the whole dealership's cars but changes only their own).
 */
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
require_once __DIR__ . '/../../../includes/car_thumbs.php';
?>
<form method="POST" id="carActionsForm" hidden>
  <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
</form>
<div class="car-grid">
  <?php foreach (array_values($cars) as $cardIdx => $car):
    $images = json_decode($car['image_urls'] ?? '[]', true) ?: [];
    $thumb  = sdCarThumbUrl($images[0] ?? null);   // card-size copy of an uploaded photo
    $title  = trim("{$car['year']} {$car['make']} {$car['model']}");
    $comm   = $car['commission_type'] === 'fixed'
        ? sdRand((float) $car['commission_value'])
        : rtrim(rtrim(number_format((float) $car['commission_value'], 2), '0'), '.') . '% (R ' . number_format((float) $car['price'] * (float) $car['commission_value'] / 100, 0, '.', ' ') . ')';
    $specs  = array_filter([$car['colour'] ?? null, $car['transmission'] ?? null, !empty($car['mileage']) ? number_format((float) $car['mileage'], 0, '.', ' ') . ' km' : null]);
    $held   = $car['status'] === 'paused' && !empty($car['hold_reason']);
    $menu   = [];
    $acts   = isset($carActionOwner) && (int) $car['uploaded_by_exec_id'] !== (int) $carActionOwner ? [] : $carActions;
    // edit-car: "Edit car" opens the edit page (a link, not a form). Sold cars can't be edited.
    $editHref = in_array('edit', $acts, true) && $car['status'] !== 'sold' && !empty($carEditPath)
        ? $carEditPath . '?id=' . (int) $car['id'] : null;
    if (in_array('pause', $acts, true) && $car['status'] === 'active') {
        $menu[] = ['pause', 'fa-solid fa-pause', 'Pause listing', ''];
    }
    if (in_array('resume', $acts, true) && $car['status'] === 'paused' && !$held) {
        $menu[] = ['resume', 'fa-solid fa-play', 'Resume listing', ''];
    }
    if (in_array('sold', $acts, true) && in_array($car['status'], ['active', 'paused'], true)) {
        $menu[] = ['sold', 'fa-solid fa-check', 'Mark as sold', sdUiConfirmAttrs('Mark the ' . $title . ' as sold?', 'It comes off SalesDesk: brokers’ desks, enquiries and your Cars list. This can’t be undone here.', 'Mark as sold', false)];
    }
  ?>
  <article class="car-card">
    <div class="car-card__media">
      <?php if ($thumb): ?>
      <img src="<?= $e($thumb) ?>" alt="" decoding="async"<?= $cardIdx < 4 ? ($cardIdx === 0 ? ' fetchpriority="high"' : '') : ' loading="lazy"' ?>>
      <?php else: ?>
      <span class="car-card__noimg"><i class="fa-solid fa-car-side" aria-hidden="true"></i><span>No photo yet</span></span>
      <?php endif; ?>
      <span class="car-card__status"><?= sdUiPill((string) $car['status']) ?></span>
      <?php if (!empty($car['network_only']) && !(function_exists('sdNetworksRetired') && sdNetworksRetired())): /* 4a; phase 6: no mark once networks are retired */ ?>
      <a class="car-card__net" href="/app/dealer/network?tab=perks"
         title="<?= (int) $car['network_exclusive'] ? 'Only your network brokers can list this car' : 'Marked network-only: switches on with a Pro or Enterprise plan' ?>">
        <i class="fa-solid fa-lock" aria-hidden="true"></i> Network only<?= (int) $car['network_exclusive'] ? '' : ' (off)' ?>
      </a>
      <?php endif; ?>
    </div>
    <div class="car-card__body">
      <div class="car-card__top">
        <h3 class="car-card__title"><?php if ($editHref): ?><a href="<?= $e($editHref) ?>"><?= $e($title) ?></a><?php else: ?><?= $e($title) ?><?php endif; ?></h3>
        <?php if ($menu || $editHref): ?>
        <details class="car-menu" data-ui-menu>
          <summary class="ui-iconbtn" aria-label="Actions for the <?= $e($title) ?>"><i class="fa-solid fa-ellipsis" aria-hidden="true"></i></summary>
          <div class="car-menu__list">
            <?php if ($editHref): ?>
            <a class="ui-menu__item" href="<?= $e($editHref) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit car</a>
            <?php endif; ?>
            <?php foreach ($menu as [$action, $icon, $label, $confirm]): ?>
            <button class="ui-menu__item" type="submit" form="carActionsForm" name="car_action" value="<?= $e($action) ?>:<?= (int) $car['id'] ?>" <?= $confirm ?>><i class="<?= $e($icon) ?>" aria-hidden="true"></i><?= $e($label) ?></button>
            <?php endforeach; ?>
          </div>
        </details>
        <?php endif; ?>
      </div>
      <p class="car-card__price">R <?= number_format((float) $car['price'], 0, '.', ' ') ?></p>
      <?php if ($specs): ?><p class="car-card__specs"><?= $e(implode(' · ', $specs)) ?></p><?php endif; ?>
      <p class="car-card__meta">
        <span><i class="fa-solid fa-user-plus" aria-hidden="true"></i> <?= (int) $car['lead_count'] ?> lead<?= (int) $car['lead_count'] === 1 ? '' : 's' ?></span>
        <span><i class="fa-solid fa-share-nodes" aria-hidden="true"></i> <?= (int) $car['broker_count'] ?> broker<?= (int) $car['broker_count'] === 1 ? '' : 's' ?> sharing</span>
        <?php if ($carShowExec && !empty($car['exec_name']) && trim($car['exec_name']) !== ''): ?>
        <span><i class="fa-solid fa-user-tie" aria-hidden="true"></i> <?= $e(trim($car['exec_name'])) ?></span>
        <?php endif; ?>
      </p>
      <p class="car-card__comm"><i class="fa-solid fa-money-bill-wave" aria-hidden="true"></i> <?= $e($comm) ?> commission</p>
      <?php if ($held): ?>
      <p class="car-card__hold"><i class="fa-solid fa-lock" aria-hidden="true"></i> On hold by SalesDesk: <?= $e($car['hold_reason']) ?>. <?= $e($carHoldWho) ?></p>
      <?php elseif ($car['status'] === 'sold' && !empty($car['sold_at'])): ?>
      <p class="car-card__sold">Sold <?= $e(date('j M Y', strtotime($car['sold_at']))) ?></p>
      <?php endif; ?>
    </div>
  </article>
  <?php endforeach; ?>
</div>
