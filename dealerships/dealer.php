<?php
/**
 * SalesDesk — one dealership's page, /dealerships/{dealer-slug}/ (19 Dec 2026, docs/decisions/dealerships-directory.md).
 * Loaded by dealerships/index.php once it has found a listed dealership ($dirDealer); never opened on its own.
 *
 * Name, dealer group, verified tick, street address with Google Maps directions, what's in stock, the dealership's
 * cars (sort, condition, model, price up to) and more dealerships of the same group. No phone number or WhatsApp
 * (CLAUDE.md "What buyers see"): a buyer enquires on a car, and the dealership's sales team replies.
 */

declare(strict_types=1);

if (!defined('SD_DIR_DEALER_PAGE') || !isset($dirDealer)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../views/partials/vehicle-card.php';
require_once __DIR__ . '/../includes/structured-data.php';

$d    = $dirDealer;
$e    = 'sdDirE';
$num  = 'sdDirNum';
$self = '/dealerships/' . $d['slug'] . '/';

// ── The cars: sort, condition, model, price up to ─────────────────────────
$maxOpts = [250000 => 'Up to R250 000', 400000 => 'Up to R400 000', 600000 => 'Up to R600 000'];
$cf = [
    'sort'  => in_array($_GET['sort'] ?? '', ['lo', 'hi'], true) ? (string) $_GET['sort'] : 'new',
    'cond'  => isset(SD_DIR_STOCK[$_GET['condition'] ?? '']) ? (string) $_GET['condition'] : '',
    'model' => is_string($_GET['model'] ?? null) ? mb_substr(trim($_GET['model']), 0, 100) : '',
    'max'   => isset($maxOpts[(int) ($_GET['max'] ?? 0)]) ? (int) $_GET['max'] : 0,
];
try {
    [$cars, $matching, $models] = sdDirDealerCars((int) $d['id'], $cf, 12);
} catch (Throwable $ex) {
    error_log('[SalesDesk dealerships] ' . $ex->getMessage());
    [$cars, $matching, $models] = [[], 0, []];
}
if ($cf['model'] !== '' && !isset($models[$cf['model']])) {
    $cf['model'] = '';
}
$carsUrl = static function (array $set = []) use ($cf, $self): string {
    $q = array_replace($cf, $set);
    $q = array_filter(['sort' => $q['sort'] !== 'new' ? $q['sort'] : null, 'condition' => $q['cond'] ?: null,
                       'model' => $q['model'] ?: null, 'max' => $q['max'] ?: null]);
    return $self . ($q ? '?' . http_build_query($q) : '') . '#cars';
};
$seeAll = '/cars-for-sale/?' . http_build_query(array_filter(['dealer' => $d['slug'], 'condition' => $cf['cond'] ?: null,
                                                               'price_max' => $cf['max'] ?: null]));

// ── More of the group (or the province, for an independent dealership) ────
$all = sdDirAll();
if ($d['group'] !== SD_DIR_INDEPENDENT) {
    $moreTitle = 'More ' . sdDirGroupName($d['group']) . ' dealerships';
    $moreAll   = '/dealerships/group/' . sdDirGroupSlug($d['group']) . '/';
    $morePool  = array_filter($all, static fn($x) => $x['group'] === $d['group'] && $x['id'] !== $d['id']);
} else {
    $moreTitle = 'More dealerships' . ($d['province'] !== '' ? ' in ' . $d['province'] : '');
    $moreAll   = '/dealerships/' . ($d['province'] !== '' ? sdDirProvinceSlug($d['province']) . '/' : '');
    $morePool  = array_filter($all, static fn($x) => $x['province'] === $d['province'] && $x['id'] !== $d['id']);
}
// Nearest first when both have map points, else the biggest.
$morePool = array_values($morePool);
if ($d['lat'] !== null && $d['lng'] !== null) {
    usort($morePool, static function ($a, $b) use ($d): int {
        $ka = $a['lat'] !== null ? sdDirKm($d['lat'], $d['lng'], $a['lat'], $a['lng']) : INF;
        $kb = $b['lat'] !== null ? sdDirKm($d['lat'], $d['lng'], $b['lat'], $b['lng']) : INF;
        return $ka <=> $kb ?: $b['total'] <=> $a['total'];
    });
}
$more = array_slice($morePool, 0, 3);

// ── Words and meta ─────────────────────────────────────────────────────────
$groupName = sdDirGroupName($d['group']);
$address   = sdDirAddress($d);
$place     = sdDirPlace($d);
$siteUrl   = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za';
$crumbs    = [['Dealerships', '/dealerships/']];
if ($d['province'] !== '') {
    $crumbs[] = [$d['province'], '/dealerships/' . sdDirProvinceSlug($d['province']) . '/'];
}
$crumbs[] = [$d['name'], null];

$pageTitle     = $d['name'] . ($place !== '' ? ', ' . $place : '') . ': ' . $num($d['total']) . ' cars for sale | SalesDesk';
$ogTitle       = $d['name'];
$ogDescription = $d['name'] . ($place !== '' ? ' in ' . $place : '') . ' has ' . $num($d['total']) . ' cars for sale on SalesDesk ('
               . sdDirMix($d) . '). See the cars, get directions and enquire online.';
$canonicalUrl  = $siteUrl . $self;
$layoutVariant = 'wide';
$metaRobotsNoindex = $cf['sort'] !== 'new' || $cf['cond'] !== '' || $cf['model'] !== '' || $cf['max'] > 0;
$photoOg = $d['photos'][0] ?? '';
if ($photoOg !== '') {
    $ogImage = str_starts_with($photoOg, 'http') ? $photoOg : $siteUrl . $photoOg;
}

// A car dealer, for search engines (no telephone: buyers enquire on a car).
$ld = ['@context' => 'https://schema.org', '@type' => 'AutoDealer', '@id' => $siteUrl . $self . '#dealer',
       'name' => $d['name'], 'url' => $siteUrl . $self];
if ($address !== '' || $d['province'] !== '') {
    $ld['address'] = array_filter(['@type' => 'PostalAddress', 'streetAddress' => $d['street'] ?: null,
        'addressLocality' => $d['town'] ?: null, 'addressRegion' => $d['province'] ?: null,
        'postalCode' => $d['postal'] ?: null, 'addressCountry' => 'ZA']);
}
if ($d['lat'] !== null && $d['lng'] !== null) {
    $ld['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => $d['lat'], 'longitude' => $d['lng']];
}
if ($photoOg !== '') {
    $ld['image'] = $ogImage;
}
if ($d['group'] !== SD_DIR_INDEPENDENT) {
    $ld['parentOrganization'] = ['@type' => 'Organization', 'name' => $groupName];
}

$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
ob_start();
?>
<div class="dd" data-dd>
  <section class="dd-top">
    <div class="sd-container">
      <nav class="dd-crumbs" aria-label="Breadcrumb">
        <?php foreach ($crumbs as $i => [$label, $href]): ?>
        <?php if ($i): ?><span aria-hidden="true">›</span><?php endif; ?>
        <?php if ($href): ?><a href="<?= $e($href) ?>"><?= $e($label) ?></a><?php else: ?><span aria-current="page"><?= $e($label) ?></span><?php endif; ?>
        <?php endforeach; ?>
      </nav>

      <div class="dd-head">
        <div class="dd-id">
          <div class="dd-id__row">
            <span class="dl-badge dl-badge--lg<?= mb_strlen(sdDirInitials($d['name'])) > 2 ? ' dl-badge--sm' : '' ?>" aria-hidden="true"><?= $e(sdDirInitials($d['name'])) ?></span>
            <div>
              <h1 class="dd-title"><?= $e($d['name']) ?></h1>
              <p class="dd-sub">
                <?php if ($d['group'] !== SD_DIR_INDEPENDENT): ?>
                <a href="/dealerships/group/<?= $e(sdDirGroupSlug($d['group'])) ?>/"><?= $e($groupName) ?> dealer group</a>
                <?php else: ?>
                <span>Independent dealership</span>
                <?php endif; ?>
                <?php if ($d['verified']): ?>
                <span class="dd-verified"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Verified dealership</span>
                <?php endif; ?>
              </p>
            </div>
          </div>
          <?php if ($address !== '' || $d['province'] !== ''): ?>
          <p class="dd-address"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= $e(trim($address . ($d['province'] !== '' ? ' · ' . $d['province'] : ''), ' ·')) ?></p>
          <?php endif; ?>
          <dl class="dd-stats">
            <div><dt>cars for sale</dt><dd><?= $num($d['total']) ?></dd></div>
            <?php foreach (SD_DIR_STOCK as $k => $label): if (!$d[$k]) continue; ?>
            <div><dt><?= strtolower($label) ?></dt><dd><?= $num($d[$k]) ?></dd></div>
            <?php endforeach; ?>
          </dl>
        </div>

        <div class="dd-visit">
          <div class="dd-map" aria-hidden="true"><span class="dd-map__pin"><i class="fa-solid fa-location-dot"></i></span></div>
          <div class="dd-visit__body">
            <a class="pub-btn pub-btn-dark pub-btn-full" href="<?= $e(sdDirDirectionsUrl($d)) ?>" target="_blank" rel="noopener">
              Get directions <span class="sr-only">(opens Google Maps)</span>
            </a>
            <p class="dd-visit__note">To view a car or book a test drive, enquire on the car first. <?= $e($d['name']) ?>’s sales team replies and sets up a time.</p>
          </div>
        </div>
      </div>
    </div>
  </section>

  <section class="sd-container dd-cars" id="cars" aria-labelledby="dd-cars-t">
    <form class="dd-cars__form" method="get" action="<?= $e($self) ?>#cars" data-dd-form>
      <?php if ($cf['cond'] !== ''): ?><input type="hidden" name="condition" value="<?= $e($cf['cond']) ?>"><?php endif; ?>
      <div class="dd-cars__head">
        <h2 class="dd-cars__title" id="dd-cars-t">Cars at <?= $e($d['name']) ?></h2>
        <label class="dl-sort__label" for="dd-sort">Sort</label>
        <select class="pub-form-input dl-sort" id="dd-sort" name="sort" data-default="new" data-dl-auto>
          <option value="new"<?= $cf['sort'] === 'new' ? ' selected' : '' ?>>Newest listed</option>
          <option value="lo"<?= $cf['sort'] === 'lo' ? ' selected' : '' ?>>Lowest price</option>
          <option value="hi"<?= $cf['sort'] === 'hi' ? ' selected' : '' ?>>Highest price</option>
        </select>
      </div>

      <nav class="dl-provs dd-conds" aria-label="Condition">
        <a class="dl-prov<?= $cf['cond'] === '' ? ' is-on' : '' ?>" href="<?= $e($carsUrl(['cond' => ''])) ?>"<?= $cf['cond'] === '' ? ' aria-current="true"' : '' ?>>All cars · <?= $num($d['total']) ?></a>
        <?php foreach (SD_DIR_STOCK as $k => $label): if (!$d[$k]) continue; $on = $cf['cond'] === $k; ?>
        <a class="dl-prov<?= $on ? ' is-on' : '' ?>" href="<?= $e($carsUrl(['cond' => $k])) ?>"<?= $on ? ' aria-current="true"' : '' ?>><?= $label ?> · <?= $num($d[$k]) ?></a>
        <?php endforeach; ?>
      </nav>

      <div class="dd-cars__filters">
        <?php if (count($models) > 1): ?>
        <div>
          <label class="dd-cars__label" for="dd-model">Model</label>
          <select class="pub-form-input" id="dd-model" name="model" data-dl-auto>
            <option value="">All models</option>
            <?php foreach ($models as $m => $n): ?>
            <option value="<?= $e($m) ?>"<?= $cf['model'] === (string) $m ? ' selected' : '' ?>><?= $e($m) ?> (<?= (int) $n ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>
        <div>
          <label class="dd-cars__label" for="dd-max">Price up to</label>
          <select class="pub-form-input" id="dd-max" name="max" data-dl-auto>
            <option value="">Any price</option>
            <?php foreach ($maxOpts as $v => $label): ?>
            <option value="<?= $v ?>"<?= $cf['max'] === $v ? ' selected' : '' ?>><?= $e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <noscript><button class="pub-btn pub-btn-ghost" type="submit">Show cars</button></noscript>
      </div>
    </form>

    <?php if ($cars): ?>
    <div class="vc-grid dd-grid">
      <?php foreach ($cars as $i => $car) {
          $car['dealer_name'] = $d['name'];
          $car['dealer_verified'] = $d['verified'];
          $car['dealer_city'] = $d['town'];
          $car['dealer_province'] = $d['province'];
          echo sdVehicleCard($car, ['eager' => $i < 4]);
      } ?>
    </div>
    <?php if ($matching > count($cars)): ?>
    <p class="dd-cars__all">
      <a class="pub-btn pub-btn-accent pub-btn-lg" href="<?= $e($seeAll) ?>">See all <?= $num($matching) ?> cars at <?= $e($d['name']) ?></a>
    </p>
    <?php endif; ?>
    <?php else: ?>
    <div class="dl-empty">
      <p class="dl-empty__title">No cars match</p>
      <p class="dl-empty__text">Try another condition or price.</p>
      <a class="pub-btn pub-btn-ghost" href="<?= $e($self) ?>#cars">Show all <?= $num($d['total']) ?> cars</a>
    </div>
    <?php endif; ?>
  </section>

  <?php if ($more): ?>
  <section class="dd-more" aria-labelledby="dd-more-t">
    <div class="sd-container">
      <div class="pub-section__head">
        <h2 class="dd-more__title" id="dd-more-t"><?= $e($moreTitle) ?></h2>
        <a class="pub-btn pub-btn-ghost pub-section__link" href="<?= $e($moreAll) ?>">View all <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
      </div>
      <div class="dd-more__grid">
        <?php foreach ($more as $m): ?>
        <a class="dd-mini" href="/dealerships/<?= $e(rawurlencode($m['slug'])) ?>/">
          <span class="dl-badge<?= mb_strlen(sdDirInitials($m['name'])) > 2 ? ' dl-badge--sm' : '' ?>" aria-hidden="true"><?= $e(sdDirInitials($m['name'])) ?></span>
          <span class="dd-mini__text">
            <span class="dd-mini__name"><?= $e($m['name']) ?></span>
            <span class="dd-mini__meta"><?= $e(trim(sdDirPlace($m) . ' · ' . $num($m['total']) . ' cars', ' ·')) ?></span>
          </span>
        </a>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <script type="application/ld+json"><?= json_encode($ld, $jsonFlags) ?></script>
  <?= renderBreadcrumbSchema(array_map(static fn($c) => [$c[0], $c[1] ?? $self], $crumbs), $siteUrl) ?>
</div>
<?php
$pageContent = ob_get_clean();
$extraCss = ($extraCss ?? '') . '<link rel="stylesheet" href="' . $e(sdAsset('/assets/css/dealerships.css')) . '">' . "\n";
$extraJs  = ['/assets/js/dealerships.js'];
require_once __DIR__ . '/../views/layout-public.php';
