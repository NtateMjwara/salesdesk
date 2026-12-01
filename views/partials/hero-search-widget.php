<?php
/**
 * SalesDesk — Hero Search Card  (v5)
 * views/partials/hero-search-widget.php
 *
 * Included from index.php inside the hero.
 *
 * v5 (Dec 2026, Sfiso: "the filtering widget in the hero should match the filtering in cars for sale"):
 *   – Built from the same filter fields as /cars-for-sale/ and the desk storefront
 *     (views/partials/filter-fields.php): same labels, placeholders, option lists, controls and styles.
 *     The card keeps its own layout only (title, two-column Make / Province, "More filters", the button).
 *   – Lists come from includes/vehicle_taxonomy.php (conditions, provinces, body types, fuel, price steps).
 *
 * v5.1 (Dec 2026, Sfiso): no title (the whole hero fits on the first screen); the fields sit in
 *   .hs__scroll (all but the keyword, whose suggestions must not be clipped), which keeps the card's closed height when "More filters" opens and scrolls inside
 *   instead, so the hero never grows. The button and Clear stay put below it.
 *
 * v4: a real <form method="get" action="/cars-for-sale/"> (works without JavaScript, native selects),
 *   live makes with counts, the shared typeahead, live "Show N cars" (assets/js/home.js).
 *
 * Expects from index.php scope:
 *   int   $totalCars
 *   array $makeCounts   [make => count]
 *   array $bodyCounts   [body type as stored => count]
 *   int   $yearFloor, $yearCeiling
 */

require_once __DIR__ . '/filter-fields.php';

$hs = ['static' => true];   // the hero's fields are always open and don't submit on change
?>
<form class="hs" id="heroSearch" action="/cars-for-sale/" method="get" role="search"
      aria-label="Find your next car" data-total="<?= (int) $totalCars ?>">

  <?php /* Keyword stays above the scrolling part: its suggestions list must not be clipped by it. */ ?>
  <?= sdFfKeyword('', ['id' => 'hq']) ?>

  <div class="hs__scroll" data-hs-scroll>
  <?= sdFfCondition('', $hs) ?>
  <?= sdFfPrice(null, null, $hs) ?>

  <div class="hs__grid">
    <?= sdFfMake($makeCounts ?? [], '', $hs + ['id' => 'hMake']) ?>
    <?= sdFfProvince(null, '', $hs + ['id' => 'hProvince']) ?>
  </div>

  <details class="hs__more">
    <summary class="hs__more-toggle">
      <i class="fa-solid fa-sliders" aria-hidden="true"></i>
      More filters
      <span class="hs__more-count" data-hs-more-count hidden></span>
      <i class="fa-solid fa-chevron-down hs__more-chev" aria-hidden="true"></i>
    </summary>

    <div class="hs__more-body">
      <?= sdFfBodyTypes(array_keys($bodyCounts ?? []), [], $hs) ?>
      <?= sdFfYear(null, null, (int) ($yearFloor ?? 2000), (int) ($yearCeiling ?? date('Y')), $hs) ?>
      <?= sdFfMileage(null, null, $hs) ?>
      <?= sdFfFuel([], $hs) ?>
      <?= sdFfTransmission([], $hs) ?>
    </div>
  </details>
  </div>

  <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full hs__submit" type="submit">
    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
    <span data-hs-label><?= $totalCars > 0 ? 'Show ' . number_format($totalCars, 0, '.', ' ') . ' cars' : 'Search cars' ?></span>
  </button>

  <div class="hs__foot">
    <button class="hs__reset" type="reset"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Clear</button>
    <span class="hs__note"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Verified dealers only</span>
  </div>
</form>
