<?php
/**
 * SalesDesk — Broker Inventory Marketplace
 * T4 owns this file. Route: /app/broker/inventory.php
 *
 * Two tabs:
 *   "Marketplace" — browse all active dealer cars (b2, b3)
 *   "My Desk"     — cars already added by this broker (b5)
 *
 * Car limit enforced on "Add to Desk" (b10, D-10).
 * Share sheet rendered inline per car (b4).
 *
 * DESK-1 (Nov 2026): "Add to Desk" works in place (no reload, stays in
 * the Marketplace) — assets/js/broker-inventory.js. The page's inline
 * <style> / <script> moved to assets/css|js/broker-inventory.*.
 *
 * PLANS-1 (0019): the desk car limit comes from the broker's plan
 * (Free 150 · Pro unlimited) or a superadmin custom limit, via
 * brokerDeskCarLimit() in includes/entitlements.php. The desk org's
 * agent car limit still caps it until plans Phase 2. A null limit
 * means unlimited.
 *
 * PLANS-3b (0023): cars over the limit after a downgrade are paused
 * ("parked" in broker_inventory_parked), never deleted. My Desk lists
 * them with Bring back / Remove; adding a parked car from the
 * Marketplace brings the same row (views, link) back.
 *
 * PLANS-4a (0024): network-only cars show in the Marketplace only to
 * verified members of their business (badge "Network only"); cars of a
 * business whose network the broker is in show its network bonus. The
 * "Networks" filter narrows to those businesses' cars (net=mine | id).
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/org_membership.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/plan_grace.php';
require_once '../../includes/vip_network.php';   // 4a
require_once '../../includes/ui.php';            // UX phase 3: shared components

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

// ── Load broker salesdesk ─────────────────────────────────────
$deskStmt = $pdo->prepare("
    SELECT sd.id, sd.slug, sd.display_name, p.car_limit
    FROM salesdesks sd
    LEFT JOIN profiles p ON p.user_id = sd.user_id
    WHERE sd.user_id = ? AND sd.is_active = 1
    LIMIT 1
");
$deskStmt->execute([$userId]);
$desk = $deskStmt->fetch();

if (!$desk) {
    redirect('/auth/register');
}

$salesdeskId  = (int) $desk['id'];

// 0013: desk organisation catalogue rules.
//   independent → full marketplace
//   agent       → only the org's brands (empty list = legacy org, unrestricted)
//   pending / suspended → can browse the org's brands, can't add
// PLANS-1: car limit = plan / custom limit, capped by the org agent limit (null = unlimited).
$rules    = brokerCatalogueRules($userId);
$brands   = $rules['mode'] === 'independent' ? [] : $rules['brands'];
$carLimit = brokerDeskCarLimit($userId, $rules['car_limit']);
$myPlan   = sdAccountPlan('broker', $userId);
$csrf         = generateCSRFToken();

// ── Handle POST: Add to Desk / Remove from Desk ───────────────
// DESK-1 (Nov 2026): the Marketplace adds cars in place.
// assets/js/broker-inventory.js posts with X-Requested-With and gets JSON
// back, so the broker stays on the same page, filters and scroll position.
// Without JS the form posts normally and lands back on the same
// Marketplace page (not "My Desk") via the "back" field.

/** Marketplace query string to return to (allow-listed keys only). */
function invBackQs(string $raw): string
{
    parse_str($raw, $in);
    $keep = array_intersect_key($in, array_flip(['tab', 'q', 'make', 'province', 'comm_type', 'net', 'sort', 'page']));
    $keep = array_filter(array_map(static fn ($v) => is_string($v) ? mb_substr($v, 0, 80) : '', $keep), 'strlen');
    return http_build_query($keep);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action    = $_POST['action'] ?? '';
    $carId     = (int) ($_POST['car_id'] ?? 0);
    $wantsJson = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $backQs    = invBackQs((string) ($_POST['back'] ?? ''));

    $ok  = false;
    $msg = 'Nothing changed.';

    if ($action === 'add_to_desk' && $carId) {
        $currentCount = brokerDeskCarCount($salesdeskId);
        if (!$rules['can_add']) {
            $msg = $rules['message'];
        } elseif (!sdHasRoom($carLimit, $currentCount)) {
            // b10 / PLANS-1: enforce the desk car limit (null = unlimited).
            $onPlanLimit = $myPlan && $myPlan['source'] === 'default'
                && sdPlanLimit($myPlan, 'max_desk_cars') === $carLimit;
            $msg = $onPlanLimit
                ? "Your desk is full — the {$myPlan['name']} plan holds {$carLimit} cars. Remove a car, or see Pro on the Plan page for unlimited cars."
                : "Your desk is full ({$carLimit} cars). Remove a car to add another.";
        } else {
            // Car must be active. 0013: agents may only add their org's brands.
            [$brandSql, $brandParams] = brandFilterSql($brands);
            $carStmt = $pdo->prepare("SELECT c.id FROM cars c WHERE c.id = ? AND c.status = 'active'"
                . ($brandSql ? " AND {$brandSql}" : ''));
            $carStmt->execute(array_merge([$carId], $brandParams));
            $carFound = (bool) $carStmt->fetch();
            if ($carFound && !sdBrokerMayListCar($userId, $carId)) {
                $msg = 'That car is for its business’s network brokers only.';   // 4a
            } elseif (!$carFound) {
                $msg = $brands
                    ? 'As an agent at ' . $rules['org']['org_name'] . ' you can only add ' . implode(', ', $brands) . ' cars.'
                    : 'That car is no longer available.';
            } else {
                $checkStmt = $pdo->prepare("SELECT id FROM broker_inventory WHERE salesdesk_id = ? AND car_id = ? LIMIT 1");
                $checkStmt->execute([$salesdeskId, $carId]);
                if ($checkStmt->fetch()) {
                    $ok  = true;                       // already there = the outcome they wanted
                    $msg = 'Already on your desk.';
                } elseif (($parkedId = sdParkedIdForCar($userId, $carId)) && sdRestoreParkedRow($salesdeskId, $parkedId)) {
                    // 3b: a paused car comes back with its link and views.
                    $ok  = true;
                    $msg = 'Back on your desk — same link as before.';
                } else {
                    $pdo->prepare("
                        INSERT INTO broker_inventory (salesdesk_id, car_id, tracking_code, views, added_at)
                        VALUES (?, ?, ?, 0, NOW())
                    ")->execute([$salesdeskId, $carId, bin2hex(random_bytes(16))]);
                    $ok  = true;
                    $msg = 'Added to your desk.';
                }
            }
        }
    } elseif ($action === 'remove_from_desk' && $carId) {
        // Prevent removal if car is sold (b5).
        $soldCheck = $pdo->prepare("SELECT c.status FROM broker_inventory bi JOIN cars c ON c.id = bi.car_id WHERE bi.salesdesk_id = ? AND bi.car_id = ?");
        $soldCheck->execute([$salesdeskId, $carId]);
        $carStatus = $soldCheck->fetchColumn();
        if ($carStatus === 'sold') {
            $msg = 'Sold cars cannot be removed from your desk.';
        } else {
            $pdo->prepare("DELETE FROM broker_inventory WHERE salesdesk_id = ? AND car_id = ?")
                ->execute([$salesdeskId, $carId]);
            $ok  = true;
            $msg = 'Removed from your desk.';
            sdGraceCheckBroker($userId, false);   // 3b: back under the limit closes the window
        }
    } elseif ($action === 'resume_parked') {
        // 3b: bring a paused car back (needs a free slot, org cap included).
        $invId = (int) ($_POST['inv_id'] ?? 0);
        if (!sdHasRoom($carLimit, brokerDeskCarCount($salesdeskId))) {
            $msg = 'Your desk is full (' . sdLimitText($carLimit) . ' cars). Remove a car or upgrade to bring this one back.';
        } else {
            [$ok, $msg] = sdBrokerResumeCar($userId, $invId);
        }
        $action = 'remove_from_desk';   // land back on My Desk
    } elseif ($action === 'drop_parked') {
        [$ok, $msg] = sdBrokerDropParked($userId, (int) ($_POST['inv_id'] ?? 0));
        $action = 'remove_from_desk';
    }

    if ($wantsJson) {
        $count = brokerDeskCarCount($salesdeskId);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok'         => $ok,
            'message'    => $msg,
            'car_id'     => $carId,
            'desk_count' => $count,
            'limit'      => $carLimit,
            'limit_text' => sdLimitText($carLimit),
            'at_limit'   => !sdHasRoom($carLimit, $count),
        ]);
        exit;
    }

    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    // Removing happens on My Desk; adding stays in the Marketplace.
    redirect('/app/broker/inventory?' . ($action === 'remove_from_desk' ? 'tab=desk' : ($backQs !== '' ? $backQs : 'tab=market')));
}

// UX phase 3: messages show as the app's toast (done) or inline banner (problem), from layout-app.php.

$tab = $_GET['tab'] ?? 'market'; // 'market' | 'desk'

// ── Marketplace filters ───────────────────────────────────────
$q         = trim($_GET['q']         ?? '');
$make      = trim($_GET['make']      ?? '');
$province  = trim($_GET['province']  ?? '');
$commType  = trim($_GET['comm_type'] ?? '');
// 4a: 'mine' = every business whose network I'm in; an id = one of them
$myOrgs    = sdBrokerVerifiedOrgIds($userId);
$net       = (string) ($_GET['net'] ?? '');
$net       = $net === 'mine' || in_array((int) $net, $myOrgs, true) ? $net : '';
$sort      = trim($_GET['sort']      ?? 'commission_desc');
$page      = max(1, (int) ($_GET['page'] ?? 1));
$mktBackQs = http_build_query(array_filter([
    'tab' => 'market', 'q' => $q, 'make' => $make, 'province' => $province,
    'comm_type' => $commType, 'net' => $net, 'sort' => $sort, 'page' => $page > 1 ? $page : null,
], static fn ($v) => $v !== null && $v !== ''));
$perPage   = 12;
$offset    = ($page - 1) * $perPage;

// ── My Desk cars ──────────────────────────────────────────────
$deskCarsStmt = $pdo->prepare("
    SELECT
        bi.id AS bi_id,
        bi.tracking_code,
        bi.views,
        bi.added_at,
        c.id, c.make, c.model, c.year, c.price, c.image_urls,
        c.commission_type, c.commission_value, c.status AS car_status,
        c.slug AS car_slug,
        d.company_name AS dealer_name,
        d.verification_status AS dealer_verification,
        (SELECT COUNT(*) FROM leads l WHERE l.salesdesk_id = ? AND l.car_id = c.id) AS lead_count
    FROM broker_inventory bi
    JOIN cars c ON c.id = bi.car_id
    JOIN dealers d ON d.id = c.dealer_id
    WHERE bi.salesdesk_id = ? AND c.status <> 'sold'   -- sold cars are off SalesDesk (30 Nov 2026); the row stays for the records
    ORDER BY bi.added_at DESC
");
$deskCarsStmt->execute([$salesdeskId, $salesdeskId]);
$deskCars    = $deskCarsStmt->fetchAll();
$deskCount   = count($deskCars);

// 3b: paused (parked) cars and the downgrade window.
$graceState  = sdBrokerDeskState($userId);
$parkedCars  = $tab === 'desk' ? sdParkedCars($userId) : [];

// ── Marketplace cars ──────────────────────────────────────────
$mktWhere  = ["c.status = 'active'", "d.is_active = 1"];
$mktParams = [];

// 0013: org brand rule.
[$brandSql, $brandParams] = brandFilterSql($brands);
if ($brandSql) {
    $mktWhere[] = $brandSql;
    array_push($mktParams, ...$brandParams);
}

if ($q) {
    $mktWhere[]  = "(c.make LIKE ? OR c.model LIKE ? OR CONCAT(c.year,' ',c.make,' ',c.model) LIKE ?)";
    $mktParams[] = '%' . $q . '%';
    $mktParams[] = '%' . $q . '%';
    $mktParams[] = '%' . $q . '%';
}
if ($make)     {   // 0013: include alternative spellings (Volkswagen ↔ VW)
    $variants    = sdMakeVariants($make);
    $mktWhere[]  = 'c.make IN (' . implode(',', array_fill(0, count($variants), '?')) . ')';
    array_push($mktParams, ...$variants);
}
if ($province) { $mktWhere[] = "a.province = ?";            $mktParams[] = $province; }
if ($commType) { $mktWhere[] = "c.commission_type = ?";     $mktParams[] = $commType; }
// 4a: network-only cars for members of their business only
[$netSql, $netParams] = sdMarketplaceNetworkSql($userId);
$mktWhere[] = $netSql;
array_push($mktParams, ...$netParams);
if ($net !== '') {
    $netIds = $net === 'mine' ? ($myOrgs ?: [0]) : [(int) $net];
    $mktWhere[] = 'd.organization_id IN (' . implode(',', array_fill(0, count($netIds), '?')) . ')';
    array_push($mktParams, ...$netIds);
}

$whereClause = 'WHERE ' . implode(' AND ', $mktWhere);
$commExpr = "CASE c.commission_type WHEN 'fixed' THEN c.commission_value WHEN 'percentage' THEN c.price*(c.commission_value/100) ELSE 0 END";
$sortSql  = match($sort) {
    'newest'         => 'c.created_at DESC',
    'fewest_brokers' => 'broker_count ASC, c.created_at DESC',
    'price_asc'      => 'c.price ASC',
    'price_desc'     => 'c.price DESC',
    default          => "({$commExpr}) DESC, c.created_at DESC",
};

$countMkt = $pdo->prepare("
    SELECT COUNT(DISTINCT c.id)
    FROM cars c JOIN dealers d ON d.id=c.dealer_id
    LEFT JOIN addresses a ON a.id=d.address_id
    {$whereClause}
");
$countMkt->execute($mktParams);
$totalMkt = (int) $countMkt->fetchColumn();

// FIX: placeholders must be bound in SQL order. The SELECT list's
// on_desk subquery (?) comes BEFORE the WHERE placeholders, so the desk id
// goes first. It used to be appended after them, which shifted every value
// whenever a filter (search, make, brand rule) added WHERE parameters —
// cars went missing and "on your desk" flags were wrong.
$mktParams = array_merge([$salesdeskId], $mktParams, [$perPage, $offset]);
$mktStmt = $pdo->prepare("
    SELECT
        c.id, c.make, c.model, c.year, c.price, c.image_urls, c.slug AS car_slug,
        c.commission_type, c.commission_value, c.mileage, c.condition_type,
        ({$commExpr}) AS comm_rand,
        " . (sdVipReady() ? 'c.network_exclusive' : '0 AS network_exclusive') . ", d.organization_id AS org_id,
        d.id AS dealer_id, d.company_name AS dealer_name,
        d.verification_status AS dealer_verification,
        a.city AS dealer_city,
        (SELECT COUNT(*) FROM broker_inventory bi2 WHERE bi2.car_id=c.id) AS broker_count,
        CASE WHEN EXISTS(SELECT 1 FROM broker_inventory bi3 WHERE bi3.car_id=c.id AND bi3.salesdesk_id=?) THEN 1 ELSE 0 END AS on_desk
    FROM cars c JOIN dealers d ON d.id=c.dealer_id
    LEFT JOIN addresses a ON a.id=d.address_id
    {$whereClause}
    ORDER BY {$sortSql}
    LIMIT ? OFFSET ?
");
$mktStmt->execute($mktParams);
$mktCars = $mktStmt->fetchAll();

// 4a: network bonuses of the businesses whose network I'm in, and their names for the filter
$myBonuses = sdOrgBonuses($myOrgs);
$myNetworks = [];
if ($myOrgs) {
    $nn = $pdo->query('SELECT id, name FROM organizations WHERE id IN (' . implode(',', $myOrgs) . ') ORDER BY name');
    $myNetworks = $nn->fetchAll(PDO::FETCH_KEY_PAIR);
}

// Distinct makes for filter.
$makesStmt = $pdo->query("SELECT DISTINCT make FROM cars WHERE status='active' ORDER BY make");
$allMakes  = $makesStmt->fetchAll(PDO::FETCH_COLUMN);
if ($brands) {
    $allMakes = $brands; // 0013: agents only ever see their org's brands
}

$totalPages = max(1, (int)ceil($totalMkt / $perPage));

// ── Render ────────────────────────────────────────────────────
$pageTitle   = $tab === 'desk' ? 'My desk' : 'Marketplace';
$pageStyles  = ['/assets/css/plans.css', '/assets/css/today.css', '/assets/css/broker-market.css'];
$pageScripts = ['/assets/js/broker-inventory.js'];
$e        = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$rand     = static fn($v): string => 'R ' . number_format((float) $v, 0, '.', ' ');
$atLimit  = !sdHasRoom($carLimit, $deskCount);
$slots    = '<span class="mk-slots' . ($atLimit ? ' is-full' : '') . '" data-slot-count aria-live="polite"><span data-slot-used>' . $deskCount
          . '</span> of <span data-slot-limit>' . $e(sdLimitText($carLimit)) . '</span> desk slots used</span>';
$planText = $myPlan ? ' · <a class="mk-plan" href="/app/broker/plan">' . $e($myPlan['name']) . ' plan</a>' : '';
$siteUrl  = rtrim(defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za', '/');

ob_start();
?>
<?php if ($tab === 'desk'): ?>
<div class="ui-page-head">
  <div class="ui-page-head__row">
    <div class="ui-page-head__text">
      <h1 class="ui-title">My <em>desk</em></h1>
      <p class="ui-page-head__sub"><?= $slots . $planText ?></p>
    </div>
    <div class="ui-page-head__actions"><?= sdUiButton('Find cars', '/app/broker/inventory', 'primary', 'fa-solid fa-store') ?></div>
  </div>
</div>
<?php else: ?>
<div class="ui-page-head">
  <div class="ui-page-head__row">
    <div class="ui-page-head__text">
      <h1 class="ui-title">The <em>marketplace</em></h1>
      <p class="ui-page-head__sub">Cars you can share and earn on · <?= $slots . $planText ?></p>
    </div>
    <div class="ui-page-head__actions"><?= sdUiButton('My desk' . ($deskCount ? ' · ' . $deskCount : ''), '/app/broker/inventory?tab=desk', 'secondary', 'fa-solid fa-table-columns') ?></div>
  </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../../views/partials/grace-banner.php'; ?>

<?php if ($tab === 'desk'): ?>
<?php /* ══ MY DESK ══ */ ?>
<?php if (empty($deskCars)): ?>
<?= sdUiEmpty('Your desk is empty', 'Add cars from the Marketplace. They appear on your desk link, and you earn the commission when a buyer you sent buys.',
    [['Find cars', '/app/broker/inventory']], 'fa-solid fa-table-columns') ?>
<?php else: ?>
<div class="mk-grid">
  <?php foreach ($deskCars as $car):
    $imgs     = json_decode($car['image_urls'] ?? '[]', true) ?: [];
    $img      = $imgs[0] ?? null;
    $commRand = $car['commission_type'] === 'fixed'
      ? (float) $car['commission_value']
      : round((float) $car['price'] * ((float) $car['commission_value'] / 100), 2);
    $trackedCarUrl = $siteUrl . '/c/' . rawurlencode((string) $car['car_slug']) . '/?ref=' . urlencode((string) $car['tracking_code']);
    $carLabel = "{$car['year']} {$car['make']} {$car['model']}";
    $waText   = "Check out this {$carLabel} for " . $rand($car['price']) . ": {$trackedCarUrl}";
    $status   = (string) $car['car_status'];
    $live     = $status === 'active';
  ?>
  <article class="mk-card<?= $live ? '' : ' is-off' ?>">
    <div class="mk-card__media">
      <?php if ($img): ?><img src="<?= $e($img) ?>" alt="" loading="lazy"><?php else: ?><span class="mk-card__noimg"><i class="fa-solid fa-car-side" aria-hidden="true"></i></span><?php endif; ?>
      <span class="mk-card__badge"><?= sdUiPill($status) ?></span>
    </div>
    <div class="mk-card__body">
      <div class="mk-card__top">
        <h3 class="mk-card__title"><?= $e($carLabel) ?></h3>
        <?php if ($status !== 'sold'): ?>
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
      <p class="mk-card__dealer"><?= $e($car['dealer_name']) ?></p>
      <p class="mk-card__meta">
        <span><i class="fa-regular fa-eye" aria-hidden="true"></i> <?= (int) $car['views'] ?> view<?= (int) $car['views'] === 1 ? '' : 's' ?></span>
        <span><i class="fa-solid fa-user-plus" aria-hidden="true"></i> <?= (int) $car['lead_count'] ?> lead<?= (int) $car['lead_count'] === 1 ? '' : 's' ?></span>
      </p>
      <p class="mk-earn"><i class="fa-solid fa-sack-dollar" aria-hidden="true"></i> You earn <strong><?= $rand($commRand) ?></strong> if a buyer you send buys</p>
      <?php if ($live): ?>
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
      <?php else: ?>
      <p class="mk-card__off">Paused by the dealership, so its link is off for now.</p>
      <?php endif; ?>
    </div>
  </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($parkedCars): ?>
<section class="mk-parked" aria-labelledby="parkedTitle">
  <h2 class="ui-section-title" id="parkedTitle">Paused cars <?= sdUiPill('paused', (string) count($parkedCars)) ?></h2>
  <p class="mk-parked__sub">Hidden from your desk and links: over your plan’s limit, or made network-only by their business. Nothing was deleted;
    bring one back when you have a free slot.</p>
  <div class="ui-list">
    <?php foreach ($parkedCars as $pc):
      $pImgs = json_decode($pc['image_urls'] ?? '[]', true) ?: [];
      $pImg  = $pImgs[0] ?? null;
      $pGone = $pc['status'] !== 'active';
      $pName = $pc['year'] . ' ' . $pc['make'] . ' ' . $pc['model']; ?>
    <div class="mk-parked__row<?= $pGone ? ' is-gone' : '' ?>">
      <span class="mk-parked__thumb"><?php if ($pImg): ?><img src="<?= $e($pImg) ?>" alt="" loading="lazy"><?php else: ?><i class="fa-solid fa-car-side" aria-hidden="true"></i><?php endif; ?></span>
      <span class="mk-parked__info">
        <span class="mk-parked__name"><?= $e($pName) ?></span>
        <span class="mk-parked__meta"><?= $rand($pc['price']) ?> · <?= (int) $pc['views'] ?> views · <?= (int) $pc['leads'] ?> leads
          <?php if ($pGone): ?> · <strong><?= $e(ucfirst((string) $pc['status'])) ?> by the dealer</strong><?php endif; ?>
          <?php if (!$pc['may_list']): ?> · <strong>Network only: <?= $e((string) ($pc['org_name'] ?: 'its business')) ?></strong><?php endif; ?></span>
      </span>
      <span class="mk-parked__actions">
        <?php if (!$pGone && !$pc['may_list']): ?>
        <?= sdUiButton('Join network', '/app/broker/networks', 'secondary') ?>
        <?php elseif (!$pGone): ?>
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
          <input type="hidden" name="action" value="resume_parked">
          <input type="hidden" name="inv_id" value="<?= (int) $pc['inv_id'] ?>">
          <button class="ui-btn ui-btn--secondary" type="submit"<?= $atLimit ? ' disabled title="Your desk is full"' : '' ?>><i class="fa-solid fa-play" aria-hidden="true"></i><span>Bring back</span></button>
        </form>
        <?php endif; ?>
        <form method="POST" <?= sdUiConfirmAttrs('Remove the ' . $pName . ' for good?', 'Its link stops working. You can still add it again from the Marketplace if it’s there.', 'Remove for good') ?>>
          <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
          <input type="hidden" name="action" value="drop_parked">
          <input type="hidden" name="inv_id" value="<?= (int) $pc['inv_id'] ?>">
          <button class="ui-iconbtn" type="submit" aria-label="Remove the <?= $e($pName) ?> for good"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </form>
      </span>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php else: ?>
<?php /* ══ MARKETPLACE ══ */ ?>
<?php if ($rules['mode'] === 'agent' && $brands): ?>
<div class="alert alert-info today-alert">
  <i class="fa-solid fa-building alert-icon" aria-hidden="true"></i>
  <div>Showing <strong><?= $e($rules['org']['org_name']) ?></strong> stock: <?= $e(implode(', ', $brands)) ?>.</div>
</div>
<?php elseif (!$rules['can_add']): ?>
<div class="alert <?= $rules['mode'] === 'pending' ? 'alert-warn' : 'alert-error' ?> today-alert">
  <i class="fa-solid <?= $rules['mode'] === 'pending' ? 'fa-clock' : 'fa-pause' ?> alert-icon" aria-hidden="true"></i>
  <div><?= $e($rules['message']) ?> <a href="/app/broker/networks">Details</a></div>
</div>
<?php endif; ?>

<?php
$makeOpts = ['' => 'All makes'];
foreach ($allMakes as $m) { $makeOpts[$m] = $m; }
$fields = [
    ['name' => 'make', 'label' => 'Make', 'options' => $makeOpts],
    ['name' => 'comm_type', 'label' => 'Commission', 'options' => ['' => 'Any type', 'fixed' => 'Fixed amount', 'percentage' => 'Percentage']],
];
if ($myNetworks) {   // 4a
    $netOpts = ['' => 'All cars', 'mine' => 'My networks’ cars'];
    foreach ($myNetworks as $nid => $nname) { $netOpts[(string) $nid] = $nname; }
    $fields[] = ['name' => 'net', 'label' => 'Networks', 'options' => $netOpts];
}
$fields[] = ['name' => 'sort', 'label' => 'Sort by', 'options' => [
    '' => 'Highest commission', 'newest' => 'Newest first', 'fewest_brokers' => 'Fewest brokers sharing',
    'price_asc' => 'Price: low to high', 'price_desc' => 'Price: high to low']];
$filterParams = ['tab' => 'market', 'q' => $q, 'make' => $make, 'comm_type' => $commType, 'net' => $net, 'sort' => $sort === 'commission_desc' ? '' : $sort];
echo sdUiFilterBar([
    'action' => '/app/broker/inventory', 'params' => $filterParams,
    'search' => ['name' => 'q', 'placeholder' => 'Search make or model'],
    'fields' => $fields, 'keep' => ['tab'], 'count' => $totalMkt, 'noun' => ['car', 'cars'],
]);
$filtered = $q !== '' || $make !== '' || $commType !== '' || $net !== '';
?>

<?php if (empty($mktCars)): ?>
<?= $filtered
    ? sdUiEmpty('Nothing matches these filters', 'Try another make, or clear the filters to see every car.', [['Clear filters', '/app/broker/inventory', 'secondary']], 'fa-solid fa-magnifying-glass', 'no-results')
    : sdUiEmpty('No cars to share right now', 'Dealerships are adding cars all the time. Check back soon.', [], 'fa-solid fa-car-on') ?>
<?php else: ?>
<div class="mk-grid">
  <?php foreach ($mktCars as $car):
    $imgs     = json_decode($car['image_urls'] ?? '[]', true) ?: [];
    $img      = $imgs[0] ?? null;
    $commRand = $car['commission_type'] === 'fixed'
      ? (float) $car['commission_value']
      : round((float) $car['price'] * ((float) $car['commission_value'] / 100), 2);
    $onDesk   = (bool) ((int) $car['on_desk']);
    $carLabel = "{$car['year']} {$car['make']} {$car['model']}";
    $bonus    = $myBonuses[(int) $car['org_id']] ?? null;
  ?>
  <article class="mk-card<?= $onDesk ? ' is-added' : '' ?>">
    <div class="mk-card__media">
      <?php if ($img): ?><img src="<?= $e($img) ?>" alt="" loading="lazy"><?php else: ?><span class="mk-card__noimg"><i class="fa-solid fa-car-side" aria-hidden="true"></i></span><?php endif; ?>
      <?php if ($car['dealer_verification'] === 'verified'): ?>
      <span class="mk-card__badge"><?= sdUiPill('verified', 'Verified dealer') ?></span>
      <?php endif; ?>
      <?php if ((int) $car['network_exclusive']): /* 4a */ ?>
      <span class="mk-card__net" title="Only your network’s brokers can list this car"><i class="fa-solid fa-lock" aria-hidden="true"></i> Network only</span>
      <?php endif; ?>
    </div>
    <div class="mk-card__body">
      <h3 class="mk-card__title"><?= $e($carLabel) ?></h3>
      <p class="mk-card__price"><?= $rand($car['price']) ?></p>
      <p class="mk-card__dealer"><?= $e($car['dealer_name']) ?><?= $car['dealer_city'] ? ' · ' . $e($car['dealer_city']) : '' ?></p>
      <p class="mk-earn"><i class="fa-solid fa-sack-dollar" aria-hidden="true"></i> You earn <strong><?= $rand($commRand) ?></strong>
        <?php if ($car['commission_type'] !== 'fixed'): ?><span class="mk-earn__pct">(<?= $e(rtrim(rtrim(number_format((float) $car['commission_value'], 2, '.', ''), '0'), '.')) ?>%)</span><?php endif; ?></p>
      <?php if ($bonus): /* 4a */ ?>
      <p class="mk-bonus"><i class="fa-solid fa-gift" aria-hidden="true"></i> Network bonus <strong>+<?= $rand(sdBonusAmount($bonus['type'], $bonus['value'], $car['price'])) ?></strong></p>
      <?php endif; ?>
      <p class="mk-card__meta">
        <?php if ($car['mileage']): ?><span><?= number_format((int) $car['mileage'], 0, '.', ' ') ?> km</span><?php endif; ?>
        <span><?= $e(ucfirst((string) $car['condition_type'])) ?></span>
        <span><i class="fa-solid fa-users" aria-hidden="true"></i> <?= (int) $car['broker_count'] ?> broker<?= (int) $car['broker_count'] === 1 ? '' : 's' ?> sharing</span>
      </p>
      <div class="mk-card__action">
        <?php if ($onDesk): ?>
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
  <?php endforeach; ?>
</div>
<?= sdUiPager($page, $totalPages, static fn(int $p): string => '/app/broker/inventory?' . http_build_query(array_filter(
    ['q' => $q, 'make' => $make, 'comm_type' => $commType, 'net' => $net, 'sort' => $sort === 'commission_desc' ? '' : $sort, 'page' => $p > 1 ? $p : ''],
    static fn($v) => $v !== '' && $v !== null))) ?>
<?php endif; ?>
<?php endif; /* tab */ ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
