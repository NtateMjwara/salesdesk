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
 * v6 (Sfiso, 8 Dec 2026, compact hero after the Cars.co.za layout): no Condition control, no field titles above
 *   Keyword / Price / Make / Province (placeholders "Min Price", "Max Price", "Make", "Province" instead), no
 *   "Verified dealers only" note, Clear on the "More filters" row, and no inner scrolling: the card is as tall
 *   as its fields (it grows when "More filters" opens). The heading "New & used cars for sale" sits just above
 *   the card, in index.php. The fields are still the shared ones, so /cars-for-sale/ is unchanged.
 * v6.1 (Sfiso, 8 Dec 2026): Min Year / Max Year under Price; on phones "More filters" opens a full-screen dialog
 *   (.hs__sheet: "Filters" header with X, scrolling fields, the search button fixed at the bottom).
 * v6.2 (Sfiso, 8 Dec 2026): the Filters screen holds every filter (the card's own fields first, then the "More
 *   filters" ones) and opens on every screen: full screen on phones, a panel from the right on tablets and desktop.
 *
 * Expects from index.php scope:
 *   int   $totalCars
 *   array $makeCounts   [make => count]
 *   array $bodyCounts   [body type as stored => count]
 *   int   $yearFloor, $yearCeiling
 */

require_once __DIR__ . '/filter-fields.php';

$hs   = ['static' => true];                 // the hero's fields are always open and don't submit on change
$bare = $hs + ['bare' => true];             // v6: no titles above Keyword, Price, Make and Province
?>
<form class="hs" id="heroSearch" action="/cars-for-sale/" method="get" role="search"
      aria-label="Find your next car" data-total="<?= (int) $totalCars ?>">

  <div class="hs__fields" data-hs-fields>
    <?php /* Keyword first, above the other fields, so its suggestions list overlays them. */ ?>
    <?= sdFfKeyword('', $bare + ['id' => 'hq']) ?>
    <?= sdFfPrice(null, null, $bare + ['empty_min' => 'Min Price', 'empty_max' => 'Max Price']) ?>
    <?= sdFfYear(null, null, (int) ($yearFloor ?? 2000), (int) ($yearCeiling ?? date('Y')), $bare + ['empty_min' => 'Min Year', 'empty_max' => 'Max Year']) ?>

    <div class="hs__grid">
      <?= sdFfMake($makeCounts ?? [], '', $bare + ['id' => 'hMake', 'empty' => 'Make']) ?>
      <?= sdFfProvince(null, '', $bare + ['id' => 'hProvince', 'empty' => 'Province']) ?>
    </div>
  </div>

  <?php /* "More filters" on the left and Clear on the right share one row (hero-search.css: the two overlap in
          one grid cell, so the filters still open full width underneath). */ ?>
  <div class="hs__tools">
    <details class="hs__more">
      <summary class="hs__more-toggle">
        <i class="fa-solid fa-sliders" aria-hidden="true"></i>
        More filters
        <span class="hs__more-count" data-hs-more-count hidden></span>
        <i class="fa-solid fa-chevron-down hs__more-chev" aria-hidden="true"></i>
      </summary>

      <div class="hs__more-body" data-hs-more-body>
        <?= sdFfBodyTypes(array_keys($bodyCounts ?? []), [], $hs) ?>
        <?= sdFfMileage(null, null, $hs) ?>
        <?= sdFfFuel([], $hs) ?>
        <?= sdFfTransmission([], $hs) ?>
      </div>
    </details>

    <button class="hs__reset" type="reset"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Clear</button>
  </div>

  <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full hs__submit" type="submit">
    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
    <span data-hs-label><?= $totalCars > 0 ? 'Show ' . number_format($totalCars, 0, '.', ' ') . ' cars' : 'Search cars' ?></span>
  </button>

  <?php /* "More filters" opens this Filters screen (Sfiso, 8 Dec 2026): full screen on phones, a panel from the right
          on tablets and desktop. home.js moves the card's fields and the "More filters" fields in while it's open and
          back when it closes, so each field exists once and stays part of this form. Without JavaScript, "More
          filters" simply opens inside the card. */ ?>
  <dialog class="hs__sheet" id="hsSheet" aria-labelledby="hsSheetTitle">
    <div class="hs__sheet-head">
      <h2 class="hs__sheet-title" id="hsSheetTitle">Filters</h2>
      <button class="hs__sheet-close" type="button" data-hs-sheet-close aria-label="Close filters">
        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
      </button>
    </div>
    <div class="hs__sheet-body">
      <div class="hs__sheet-main" data-hs-sheet-main></div>
      <div class="hs__sheet-more" data-hs-sheet-more></div>
    </div>
    <div class="hs__sheet-foot">
      <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full hs__submit" type="submit">
        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <span data-hs-label><?= $totalCars > 0 ? 'Show ' . number_format($totalCars, 0, '.', ' ') . ' cars' : 'Search cars' ?></span>
      </button>
    </div>
  </dialog>
</form>
