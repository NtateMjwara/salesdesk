<?php
/**
 * SalesDesk — Dealerships directory. Built 19 Dec 2026 from Sfiso's approved mockup
 * (docs/decisions/dealerships-directory.md; logic in includes/dealer_directory.php).
 *
 *   /dealerships/                   every listed dealership
 *   /dealerships/{province}/        one province (indexable)
 *   /dealerships/group/{group}/     one dealer group (indexable)
 *   /dealerships/{dealer-slug}/     one dealership (dealerships/dealer.php)
 *
 * Search (with suggestions), province chips, Near me (the browser's location, rounded, used for this page only and
 * never saved), town, dealer group, brands in stock, has new / used / demo, cars in my budget and four sorts. Every
 * filter is a plain GET form, so it works without JavaScript and each state has its own address; dealerships.js adds
 * suggestions, applies filters as they change, the phone filter sheet with a live count, Near me and "Show more".
 * Phones first: one column, the search bar stays in view, filters open as a bottom sheet.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/visitor.php';
require_once '../includes/functions.php';
require_once '../includes/session.php';
require_once '../includes/assets.php';
require_once '../includes/vehicle_taxonomy.php';
require_once '../includes/dealer_directory.php';

applyCachePolicy('public');
$visitor = sdVisitorPeek();   // read only: no row or cookie for a first visit

$e   = 'sdDirE';
$num = 'sdDirNum';
$all = sdDirAll();

$notFound = static function (): never {
    require __DIR__ . '/../broker/404.php';
    exit;
};

// ── Which page ─────────────────────────────────────────────────────────────
$seg = strtolower(trim((string) ($_GET['seg'] ?? '')));
$grp = strtolower(trim((string) ($_GET['grp'] ?? '')));
$lock = [];
if ($grp !== '') {
    $gKey = sdDirGroupFromSlug($grp);
    if ($gKey === null || !array_filter($all, static fn($d) => $d['group'] === $gKey)) {
        $notFound();
    }
    $lock['group'] = $gKey;
} elseif ($seg !== '') {
    $prov = sdDirProvinceFromSlug($seg);
    if ($prov !== null) {
        $lock['province'] = $prov;
    } else {
        $dirDealer = sdDirFind($seg);
        if (!$dirDealer) {
            $notFound();   // unknown, offline until there's an agreement, or no cars for sale
        }
        define('SD_DIR_DEALER_PAGE', true);
        require __DIR__ . '/dealer.php';
        exit;
    }
} elseif (!empty($_GET['province']) && is_string($_GET['province']) && ($p = sdDirProvinceFromSlug(sdDirProvinceSlug($_GET['province'])))) {
    // ?province= on the main directory: the province has its own address.
    header('Location: ' . sdDirUrl(sdDirParams($_GET), ['province' => $p]), true, 301);
    exit;
}

$groupKey  = $lock['group'] ?? '';
$groupPage = $groupKey !== '';
$f         = sdDirParams($_GET, $lock);
$url       = static fn(array $set = []): string => sdDirUrl($f, $set, $groupPage);

// The page's own dealerships (a group page only ever shows its group), then the filters.
$scope   = $groupPage ? array_values(array_filter($all, static fn($d) => $d['group'] === $groupKey)) : $all;
$results = sdDirFilter($scope, $f);
$perPage = SD_DIR_PER_PAGE;
$shown   = array_slice($results, 0, $f['page'] * $perPage);
$left    = count($results) - count($shown);

// Facet counts: each filter counted with every other filter applied (so a number is what you'd get by ticking it).
$without = static fn(array $set): array => sdDirFilter($scope, array_replace($f, $set, ['sort' => 'az', 'near' => null]));
$inProv  = $f['province'] !== '' ? array_values(array_filter($scope, static fn($d) => $d['province'] === $f['province'])) : $scope;

$towns = [];
foreach ($inProv as $d) {
    if ($d['town'] !== '') {
        $towns[$d['town']] = ($towns[$d['town']] ?? 0) + 1;
    }
}
ksort($towns, SORT_NATURAL | SORT_FLAG_CASE);
if ($f['town'] !== '' && !isset($towns[$f['town']])) {
    $f['town'] = '';   // a town from another province: dropped
    $results = sdDirFilter($scope, $f);
    $shown   = array_slice($results, 0, $f['page'] * $perPage);
    $left    = count($results) - count($shown);
}

$groupCounts = [];
foreach ($without(['groups' => []]) as $d) {
    $groupCounts[$d['group']] = ($groupCounts[$d['group']] ?? 0) + 1;
}
$groupOpts = [];
foreach (sdDirGroups($scope) as $g) {
    $groupOpts[$g['key']] = ['name' => $g['name'], 'n' => $groupCounts[$g['key']] ?? 0];
}
uasort($groupOpts, static fn($a, $b) => ($a['name'] === 'Independent') <=> ($b['name'] === 'Independent') ?: strcasecmp($a['name'], $b['name']));

$brandCounts = [];
foreach ($without(['brands' => []]) as $d) {
    foreach ($d['brands'] as $b) {
        $brandCounts[$b] = ($brandCounts[$b] ?? 0) + 1;
    }
}
arsort($brandCounts);
$brandOpts = array_slice(array_keys($brandCounts), 0, 14);
foreach ($f['brands'] as $b) {
    $match = array_values(array_filter(array_keys($brandCounts), static fn($x) => strcasecmp($x, $b) === 0))[0] ?? $b;
    if (!in_array($match, $brandOpts, true)) {
        $brandOpts[] = $match;
    }
}
natcasesort($brandOpts);
$brandOn = array_map('mb_strtolower', $f['brands']);

$stockCounts = array_fill_keys(array_keys(SD_DIR_STOCK), 0);
foreach ($without(['stock' => []]) as $d) {
    foreach (SD_DIR_STOCK as $k => $_) {
        if ($d[$k] > 0) {
            $stockCounts[$k]++;
        }
    }
}

$provCounts = [];
foreach ($scope as $d) {
    if ($d['province'] !== '') {
        $provCounts[$d['province']] = ($provCounts[$d['province']] ?? 0) + 1;
    }
}
$provinces = array_values(array_filter(SD_TAX_PROVINCES, static fn($p) => isset($provCounts[$p])));

// ── Active filters (chips you can remove) ──────────────────────────────────
$chips = [];
if ($f['q'] !== '')        $chips[] = ['“' . $f['q'] . '”', $url(['q' => ''])];
if (!$groupPage && $f['province'] !== '') $chips[] = [$f['province'], $url(['province' => '', 'town' => ''])];
if ($groupPage && $f['province'] !== '')  $chips[] = [$f['province'], $url(['province' => '', 'town' => ''])];
if ($f['town'] !== '')     $chips[] = [$f['town'], $url(['town' => ''])];
if (!$groupPage) {
    foreach ($f['groups'] as $g) $chips[] = [sdDirGroupName($g), $url(['groups' => array_values(array_diff($f['groups'], [$g]))])];
}
foreach ($f['brands'] as $b) $chips[] = [$b, $url(['brands' => array_values(array_diff($f['brands'], [$b]))])];
foreach ($f['stock'] as $k) $chips[] = ['Has ' . strtolower(SD_DIR_STOCK[$k]), $url(['stock' => array_values(array_diff($f['stock'], [$k]))])];
if ($f['budget'])          $chips[] = ['Cars ' . lcfirst(SD_DIR_BUDGETS[$f['budget']]), $url(['budget' => 0])];
if ($f['near'])            $chips[] = ['Near me', $url(['near' => null, 'sort' => 'most'])];
$clearUrl = $groupPage ? '/dealerships/group/' . sdDirGroupSlug($groupKey) . '/' : '/dealerships/';
$filterCount = count($f['groups']) * (int) !$groupPage + count($f['brands']) + count($f['stock']) + ($f['town'] !== '' ? 1 : 0) + ($f['budget'] ? 1 : 0);

// ── Words ──────────────────────────────────────────────────────────────────
$scopeCars = array_sum(array_column($f['province'] !== '' ? $inProv : $scope, 'total'));
$scopeN    = count($f['province'] !== '' ? $inProv : $scope);
$dealerWord = static fn(int $n): string => $n === 1 ? 'dealership' : 'dealerships';
if ($groupPage) {
    $gName  = sdDirGroupName($groupKey);
    $h1     = $groupKey === SD_DIR_INDEPENDENT ? 'Independent dealerships' : $gName . ' dealerships';
    $where  = $f['province'] !== '' ? 'in ' . $f['province'] : 'across South Africa';
    $lede   = $num($scopeN) . ' ' . ($groupKey === SD_DIR_INDEPENDENT ? 'independent ' : $gName . ' ') . $dealerWord($scopeN) . ' ' . $where
            . ', with ' . $num($scopeCars) . ' cars you can enquire on today.';
    $title  = $h1 . ($f['province'] !== '' ? ' in ' . $f['province'] : '') . ' | SalesDesk';
} elseif ($f['province'] !== '') {
    $h1    = 'Dealerships in ' . $f['province'];
    $lede  = $num($scopeN) . ' ' . $dealerWord($scopeN) . ' in ' . $f['province'] . ', with ' . $num($scopeCars) . ' cars you can enquire on today.';
    $title = 'Car dealerships in ' . $f['province'] . ' | SalesDesk';
} else {
    $h1    = 'Find a dealership near you';
    $lede  = $num($scopeN) . ' ' . $dealerWord($scopeN) . ' across South Africa, with ' . $num($scopeCars) . ' cars you can enquire on today.';
    $title = 'Dealerships | South Africa';   // Google sitelink (Sfiso, 19 Dec 2026)
}
$countLabel = $num(count($results)) . ' ' . $dealerWord(count($results));
$hasCoords  = sdDirHasCoordinates($scope);

// ── Search suggestions and the phone sheet's live count (data, not script) ──
$brandIdx = array_flip(sdDirBrands($scope));
$data = ['d' => [], 'b' => array_keys($brandIdx), 'groups' => [], 'towns' => [], 'f' => [
    'province' => $f['province'], 'town' => $f['town'], 'q' => $f['q'],
]];
foreach ($scope as $d) {
    $data['d'][] = [
        'n' => $d['name'], 'u' => '/dealerships/' . $d['slug'] . '/', 'g' => $d['group'], 'gs' => sdDirGroupSlug($d['group']), 'gn' => sdDirGroupName($d['group']),
        'p' => $d['province'], 't' => $d['town'], 's' => $d['suburb'],
        'b' => array_map(static fn($b) => $brandIdx[$b], $d['brands']),
        'k' => [$d['new'], $d['used'], $d['demo']], 'f' => $d['from'],
    ];
}
foreach (sdDirGroups($scope) as $g) {
    if (!$groupPage) {
        $data['groups'][] = ['n' => $g['name'] . ($g['key'] === SD_DIR_INDEPENDENT ? ' dealerships' : ''), 'c' => $g['dealers'],
                             'u' => '/dealerships/group/' . $g['slug'] . '/'];
    }
}
$townSeen = [];
foreach ($scope as $d) {
    if ($d['town'] === '' || isset($townSeen[$d['town'] . '|' . $d['province']])) continue;
    $townSeen[$d['town'] . '|' . $d['province']] = true;
    $data['towns'][] = ['n' => $d['town'], 'p' => $d['province'], 'c' => count(array_filter($scope, static fn($x) => $x['town'] === $d['town'] && $x['province'] === $d['province'])),
                        'u' => sdDirUrl($f, ['province' => $d['province'], 'town' => $d['town'], 'q' => '', 'near' => $f['near']], $groupPage)];
}

// ── Page meta ──────────────────────────────────────────────────────────────
$siteUrl = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za';
$path    = $groupPage ? '/dealerships/group/' . sdDirGroupSlug($groupKey) . '/' . ($f['province'] !== '' ? '?province=' . sdDirProvinceSlug($f['province']) : '')
                      : '/dealerships/' . ($f['province'] !== '' ? sdDirProvinceSlug($f['province']) . '/' : '');
$pageTitle     = $title;
$ogTitle       = $h1;
$ogDescription = ($groupPage || $f['province'] !== '')
    ? $lede . ' Search by town, dealer group or brand.'
    : 'Browse South Africa’s leading dealerships: search by town, dealer group or brand and see every car they have for sale.';
$canonicalUrl  = $siteUrl . $path;
$layoutVariant = 'wide';
$metaRobotsNoindex = $f['q'] !== '' || $f['town'] !== '' || (!$groupPage && $f['groups']) || $f['brands'] || $f['stock'] || $f['budget']
    || $f['near'] || $f['page'] > 1 || $f['sort'] !== 'most' || ($groupPage && $f['province'] !== '') || !$results;

$formAction = $groupPage ? '/dealerships/group/' . sdDirGroupSlug($groupKey) . '/' : '/dealerships/' . ($f['province'] !== '' ? sdDirProvinceSlug($f['province']) . '/' : '');

/** One dealership card. */
$card = static function (array $d, int $i) use ($e, $num): string {
    $page  = '/dealerships/' . rawurlencode($d['slug']) . '/';
    $place = trim(sdDirPlace($d) . ($d['province'] !== '' ? ' · ' . $d['province'] : ''), ' ·');
    $brands = sdDirListMore($d['brands'], 3);
    $bits  = array_filter([$brands, $d['from'] ? 'from ' . sdRand((float) $d['from']) : '']);
    ob_start(); ?>
<article class="dl-card" data-dl-card>
  <div class="dl-card__head">
    <span class="dl-badge<?= mb_strlen(sdDirInitials($d['name'])) > 2 ? ' dl-badge--sm' : '' ?>" aria-hidden="true"><?= $e(sdDirInitials($d['name'])) ?></span>
    <div class="dl-card__id">
      <h3 class="dl-card__name"><a href="<?= $e($page) ?>"><?= $e($d['name']) ?></a></h3>
      <?php if ($place !== ''): ?><p class="dl-card__place"><?= $e($place) ?></p><?php endif; ?>
      <?php if ($d['group'] === SD_DIR_INDEPENDENT): ?>
      <span class="dl-pill">Independent dealership</span>
      <?php else: ?>
      <a class="dl-pill" href="/dealerships/group/<?= $e(sdDirGroupSlug($d['group'])) ?>/"><?= $e(sdDirGroupName($d['group'])) ?> dealer group</a>
      <?php endif; ?>
    </div>
    <?php if (isset($d['km']) && $d['km'] !== null): ?><span class="dl-km"><?= $e(sdDirKmLabel((float) $d['km'])) ?></span><?php endif; ?>
  </div>
  <div class="dl-photos" aria-hidden="true">
    <?php for ($p = 0; $p < 3; $p++): $src = $d['photos'][$p] ?? null; ?>
    <span class="dl-photo dl-photo--<?= $p + 1 ?>"><?php if ($src): ?><img src="<?= $e($src) ?>" alt="" width="160" height="120" decoding="async"<?= $i < 4 ? ($i === 0 && $p === 0 ? ' fetchpriority="high"' : '') : ' loading="lazy"' ?>><?php else: ?><i class="fa-solid fa-car"></i><?php endif; ?></span>
    <?php endfor; ?>
  </div>
  <p class="dl-card__stock"><strong><?= $num($d['total']) ?> <?= $d['total'] === 1 ? 'car' : 'cars' ?></strong> <span><?= $e(sdDirMix($d)) ?></span></p>
  <?php if ($bits): ?><p class="dl-card__brands"><?= $e(implode(' · ', $bits)) ?></p><?php endif; ?>
  <div class="dl-card__actions">
    <a class="pub-btn pub-btn-accent dl-card__see" href="/cars-for-sale/?dealer=<?= $e(rawurlencode($d['slug'])) ?>">See <?= $num($d['total']) ?> <?= $d['total'] === 1 ? 'car' : 'cars' ?></a>
    <a class="pub-btn pub-btn-ghost" href="<?= $e($page) ?>" aria-label="Details: <?= $e($d['name']) ?>">Details</a>
  </div>
</article>
<?php
    return (string) ob_get_clean();
};

ob_start();
?>
<div class="dl" data-dl>

  <section class="dl-hero">
    <div class="sd-container">
      <?php if ($groupPage || $f['province'] !== ''): ?>
      <nav class="dl-crumbs" aria-label="Breadcrumb"><a href="/dealerships/">Dealerships</a> <span aria-hidden="true">›</span>
        <?php if ($groupPage && $f['province'] !== ''): ?><a href="<?= $e($clearUrl) ?>"><?= $e($h1) ?></a> <span aria-hidden="true">›</span> <span aria-current="page"><?= $e($f['province']) ?></span>
        <?php else: ?><span aria-current="page"><?= $e($groupPage ? $h1 : $f['province']) ?></span><?php endif; ?>
      </nav>
      <?php else: ?>
      <p class="dl-hero__eyebrow">Dealerships</p>
      <?php endif; ?>
      <h1 class="dl-hero__title"><?= $e($h1) ?></h1>
      <p class="dl-hero__lede"><?= $e($lede) ?></p>
      <?php if ($groupPage): ?>
      <p class="dl-hero__cta"><a class="pub-btn pub-btn-on-ink" href="/cars-for-sale/?group=<?= $e(sdDirGroupSlug($groupKey)) ?>">Browse all <?= $num($scopeCars) ?> <?= $e($groupKey === SD_DIR_INDEPENDENT ? 'independent' : $gName) ?> cars <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></p>
      <?php endif; ?>
    </div>
  </section>

  <form class="dl-form" id="dl-form" method="get" action="<?= $e($formAction) ?>" role="search" aria-label="Find a dealership" data-dl-form>
    <?php if ($f['near']): ?><input type="hidden" name="near" value="<?= $e($f['near'][0] . ',' . $f['near'][1]) ?>"><?php endif; ?>
    <?php if ($groupPage && $f['province'] !== ''): ?><input type="hidden" name="province" value="<?= $e(sdDirProvinceSlug($f['province'])) ?>"><?php endif; ?>

    <div class="dl-bar">
      <div class="sd-container dl-bar__row">
        <div class="dl-search">
          <label class="sr-only" for="dl-q">Search dealerships</label>
          <i class="fa-solid fa-magnifying-glass dl-search__icon" aria-hidden="true"></i>
          <input class="dl-search__input" id="dl-q" name="q" type="search" value="<?= $e($f['q']) ?>" placeholder="Search dealerships"
                 autocomplete="off" enterkeyhint="search" maxlength="80"
                 role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="dl-sugg" data-dl-q>
          <div class="dl-sugg" id="dl-sugg" role="listbox" aria-label="Suggestions" hidden data-dl-sugg></div>
        </div>
        <?php if ($hasCoords): ?>
        <button class="dl-near<?= $f['near'] ? ' is-on' : '' ?>" type="button" aria-pressed="<?= $f['near'] ? 'true' : 'false' ?>" hidden
                data-dl-near data-off="<?= $e($url(['near' => null, 'sort' => 'most'])) ?>">
          <i class="fa-solid fa-location-dot" aria-hidden="true"></i> Near me
        </button>
        <?php endif; ?>
      </div>
      <p class="sd-container dl-near-msg" role="status" hidden data-dl-near-msg></p>
    </div>
    <?php if (count($provinces) > 1 || $f['province'] !== ''): ?>
    <div class="dl-provbar">
      <div class="sd-container">
        <nav class="dl-provs" aria-label="Province">
          <a class="dl-prov<?= $f['province'] === '' ? ' is-on' : '' ?>" href="<?= $e($url(['province' => '', 'town' => ''])) ?>"<?= $f['province'] === '' ? ' aria-current="page"' : '' ?>>All provinces</a>
          <?php foreach ($provinces as $p): $on = $f['province'] === $p; ?>
          <a class="dl-prov<?= $on ? ' is-on' : '' ?>" href="<?= $e($url(['province' => $p, 'town' => ''])) ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= $e($p) ?></a>
          <?php endforeach; ?>
        </nav>
      </div>
    </div>
    <?php endif; ?>

    <div class="sd-container dl-main">
      <div class="dl-scrim" hidden data-dl-scrim></div>
      <aside class="dl-side" id="dl-filters" aria-labelledby="dl-filters-t" data-dl-sheet>
        <div class="dl-side__head">
          <h2 class="dl-side__title" id="dl-filters-t">Filters</h2>
          <a class="dl-side__clear" href="<?= $e($clearUrl) ?>" data-dl-clear>Clear all</a>
          <button class="dl-side__close" type="button" aria-label="Close filters" data-dl-close><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </div>
        <div class="dl-side__body">

          <?php if ($towns): ?>
          <div class="dl-fgroup">
            <label class="dl-fgroup__title" for="dl-town">Town</label>
            <select class="pub-form-input" id="dl-town" name="town" data-dl-auto>
              <option value="">All towns<?= $f['province'] !== '' ? ' in ' . $e($f['province']) : '' ?></option>
              <?php foreach ($towns as $t => $n): ?>
              <option value="<?= $e($t) ?>"<?= strcasecmp($f['town'], (string) $t) === 0 ? ' selected' : '' ?>><?= $e($t) ?> (<?= $n ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>

          <?php if (!$groupPage && count($groupOpts) > 1): ?>
          <fieldset class="dl-fgroup">
            <legend class="dl-fgroup__title">Dealer group</legend>
            <?php foreach ($groupOpts as $key => $g): ?>
            <label class="dl-check<?= $g['n'] === 0 && !in_array($key, $f['groups'], true) ? ' is-empty' : '' ?>">
              <input type="checkbox" name="group[]" value="<?= $e(sdDirGroupSlug($key)) ?>"<?= in_array($key, $f['groups'], true) ? ' checked' : '' ?> data-dl-auto>
              <span><?= $e($g['name']) ?></span><span class="dl-check__n"><?= $num($g['n']) ?></span>
            </label>
            <?php endforeach; ?>
          </fieldset>
          <?php endif; ?>

          <?php if ($brandOpts): ?>
          <fieldset class="dl-fgroup">
            <legend class="dl-fgroup__title">Brands in stock</legend>
            <div class="dl-toggles">
              <?php foreach ($brandOpts as $b): $on = in_array(mb_strtolower($b), $brandOn, true); ?>
              <label class="dl-toggle"><input type="checkbox" name="brand[]" value="<?= $e($b) ?>"<?= $on ? ' checked' : '' ?> data-dl-auto><span><?= $e($b) ?></span></label>
              <?php endforeach; ?>
            </div>
          </fieldset>
          <?php endif; ?>

          <fieldset class="dl-fgroup">
            <legend class="dl-fgroup__title">Has in stock</legend>
            <div class="dl-seg">
              <?php foreach (SD_DIR_STOCK as $k => $label): ?>
              <label class="dl-toggle dl-toggle--seg"><input type="checkbox" name="stock[]" value="<?= $k ?>"<?= in_array($k, $f['stock'], true) ? ' checked' : '' ?> data-dl-auto><span><?= $label ?></span></label>
              <?php endforeach; ?>
            </div>
          </fieldset>

          <div class="dl-fgroup">
            <label class="dl-fgroup__title" for="dl-budget">Cars in my budget</label>
            <select class="pub-form-input" id="dl-budget" name="budget" data-dl-auto>
              <option value="">Any price</option>
              <?php foreach (SD_DIR_BUDGETS as $v => $label): ?>
              <option value="<?= $v ?>"<?= $f['budget'] === $v ? ' selected' : '' ?>><?= $e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="dl-side__foot">
          <button class="pub-btn pub-btn-dark pub-btn-full" type="submit" data-dl-apply>Show <?= $countLabel ?></button>
        </div>
      </aside>

      <section class="dl-results" aria-labelledby="dl-count">
        <div class="dl-results__head">
          <h2 class="dl-results__count" id="dl-count"><?= $countLabel ?></h2>
          <button class="pub-btn pub-btn-ghost dl-filterbtn" type="button" aria-controls="dl-filters" aria-expanded="false" data-dl-open>
            <i class="fa-solid fa-sliders" aria-hidden="true"></i> Filters<?= $filterCount ? ' (' . $filterCount . ')' : '' ?>
          </button>
          <label class="dl-sort__label" for="dl-sort">Sort</label>
          <select class="pub-form-input dl-sort" id="dl-sort" name="sort" data-dl-sort>
            <?php foreach (SD_DIR_SORTS as $k => $label): if ($k === 'near' && !$hasCoords) continue; ?>
            <option value="<?= $k ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= $e($label) ?></option>
            <?php endforeach; ?>
          </select>
          <noscript><button class="pub-btn pub-btn-ghost pub-btn-sm" type="submit">Sort</button></noscript>
        </div>

        <?php if ($chips): ?>
        <div class="dl-chips">
          <?php foreach ($chips as [$label, $href]): ?>
          <a class="dl-chip" href="<?= $e($href) ?>" aria-label="Remove filter: <?= $e($label) ?>"><?= $e($label) ?> <i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
          <?php endforeach; ?>
          <a class="dl-chips__clear" href="<?= $e($clearUrl) ?>">Clear all</a>
        </div>
        <?php endif; ?>

        <?php if ($f['near']): ?>
        <p class="dl-note">Sorted by distance from you. Your location is only used on this page and never saved.</p>
        <?php endif; ?>

        <?php if ($shown): ?>
        <div class="dl-grid" data-dl-grid>
          <?php foreach ($shown as $i => $d) echo $card($d, $i); ?>
        </div>
        <?php if ($left > 0): ?>
        <p class="dl-more"><a class="pub-btn pub-btn-ghost" href="<?= $e($url(['page' => $f['page'] + 1])) ?>" rel="nofollow" data-dl-more>Show <?= $num(min($perPage, $left)) ?> more <?= $dealerWord(min($perPage, $left)) ?></a></p>
        <?php endif; ?>
        <?php elseif ($all): ?>
        <div class="dl-empty">
          <p class="dl-empty__title">No dealerships match all of that</p>
          <p class="dl-empty__text">Try fewer filters, or search for a nearby town.</p>
          <a class="pub-btn pub-btn-ghost" href="<?= $e($clearUrl) ?>">Clear all filters</a>
        </div>
        <?php else: ?>
        <div class="dl-empty">
          <p class="dl-empty__title">Dealerships will be listed here soon</p>
          <p class="dl-empty__text">In the meantime, every car for sale is on the cars page.</p>
          <a class="pub-btn pub-btn-ghost" href="/cars-for-sale/">Browse cars for sale</a>
        </div>
        <?php endif; ?>
      </section>
    </div>
  </form>

  <?php if ($provinces || (!$groupPage && count($groupOpts) > 1)): ?>
  <section class="dl-seo" aria-labelledby="dl-seo-t">
    <div class="sd-container">
      <h2 class="dl-seo__title" id="dl-seo-t"><?= $groupPage ? $e($h1) . ' by province' : 'Dealerships by province' ?></h2>
      <div class="dl-seo__grid">
        <?php foreach ($provinces as $p): ?>
        <a href="<?= $e($groupPage ? '/dealerships/group/' . sdDirGroupSlug($groupKey) . '/?province=' . sdDirProvinceSlug($p) : '/dealerships/' . sdDirProvinceSlug($p) . '/') ?>"><?= $e(($groupPage ? $h1 : 'Dealerships') . ' in ' . $p) ?></a>
        <?php endforeach; ?>
      </div>
      <?php if (!$groupPage && count($groupOpts) > 1): ?>
      <h2 class="dl-seo__title dl-seo__title--2">Dealer groups</h2>
      <div class="dl-seo__grid">
        <?php foreach ($groupOpts as $key => $g): ?>
        <a href="/dealerships/group/<?= $e(sdDirGroupSlug($key)) ?>/"><?= $e($key === SD_DIR_INDEPENDENT ? 'Independent dealerships' : $g['name'] . ' dealerships') ?></a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <script type="application/json" id="dl-data"><?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
</div>
<?php
$pageContent = ob_get_clean();
$extraCss = ($extraCss ?? '') . '<link rel="stylesheet" href="' . $e(sdAsset('/assets/css/dealerships.css')) . '">' . "\n";
$extraJs  = ['/assets/js/dealerships.js'];
require_once '../views/layout-public.php';
