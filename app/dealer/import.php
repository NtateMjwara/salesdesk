<?php
/**
 * SalesDesk — Import hub (dealer). UX phase 5, 0029.
 *
 * One simple page: the importers every dealership can use (CSV), then the brand importers switched on for
 * this dealership (e.g. Motus), then the recent imports. Each card opens that importer's own page. Which
 * importers exist and who may use them lives in includes/imports.php (SD_IMPORTERS).
 *
 * The CSV importer moved to app/dealer/import-csv.php. Old links to ?action=template still work (redirect).
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/imports.php';

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/dealer_context.php';
$ws = requireDealerWorkspace(['inventory_refresh' => true]);

if (($_GET['action'] ?? '') === 'template') {
    redirect('/app/dealer/import-csv?action=template');
}

$dealerId  = (int) $ws['dealer_id'];
$importers = sdDealerImporters($dealerId);
$general   = array_values(array_filter($importers, static fn($i) => $i['scope'] === 'general'));
$brand     = array_values(array_filter($importers, static fn($i) => $i['scope'] === 'brand'));
$history   = sdImportHistory($dealerId, 10);

/** One importer card (trusted HTML). */
function sdImportCard(array $imp): string
{
    return '<a class="imp-card" href="' . sdUiE($imp['page']) . '">'
        . '<span class="imp-card__icon"><i class="' . sdUiE($imp['icon']) . '" aria-hidden="true"></i></span>'
        . '<span class="imp-card__main"><span class="imp-card__title">' . sdUiE($imp['label']) . '</span>'
        . '<span class="imp-card__text">' . sdUiE($imp['short']) . '</span>'
        . '<span class="imp-card__source">' . sdUiE($imp['source']) . '</span></span>'
        . '<i class="fa-solid fa-chevron-right imp-card__go" aria-hidden="true"></i></a>';
}

$pageTitle  = 'Import cars';
$pageStyles = ['/assets/css/import.css'];

ob_start();
require __DIR__ . '/../../views/partials/dealer-listings-paused.php';
?>
<?= sdUiPageHeader('Import *cars*', 'Bring your stock in from a file or your brand’s platform. Cars you’ve already listed are updated, not added twice.') ?>

<h2 class="ui-section-title">For every dealership</h2>
<div class="imp-cards">
  <?php foreach ($general as $imp) { echo sdImportCard($imp); } ?>
  <a class="imp-card imp-card--plain" href="/app/dealer/car-upload">
    <span class="imp-card__icon"><i class="fa-solid fa-plus" aria-hidden="true"></i></span>
    <span class="imp-card__main"><span class="imp-card__title">One car at a time</span>
      <span class="imp-card__text">List a single car with photos, step by step.</span></span>
    <i class="fa-solid fa-chevron-right imp-card__go" aria-hidden="true"></i>
  </a>
</div>

<h2 class="ui-section-title">Your brand</h2>
<?php if ($brand): ?>
<div class="imp-cards">
  <?php foreach ($brand as $imp) { echo sdImportCard($imp); } ?>
</div>
<?php else: ?>
<p class="imp-note">
  <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
  Some brands run their own dealer websites, like Motus, Westvaal, Hatfield, CFAO and NTT. SalesDesk can switch on an importer for your brand’s platform,
  so your stock comes straight from there. Ask us if your dealership should have one.
</p>
<?php endif; ?>

<?php if ($history): ?>
<h2 class="ui-section-title">Recent imports</h2>
<div class="ui-list"><?= sdImportHistoryRows($history) ?></div>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
