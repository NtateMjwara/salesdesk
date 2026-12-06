<?php
/**
 * SalesDesk — the OLD Motus import page (a branch's showroom address on a Motus brand site), used only until 0049 has
 * run: views/partials/import/motus-page.php includes this file while sdMotusSelectReady() is false. From 0049 Motus
 * imports come from Motus Select instead (docs/decisions/brand-importers.md, "Motus Select"). Kept so nothing breaks
 * between uploading the files and running the migration; it can be deleted once 0049 has run on the server.
 *
 * The page sets $motusCtx before including this file (after its own guard):
 *   dealer_id    int     the dealership the stock goes into
 *   company_name string
 *   actor_id     int     the signed-in user
 *   who          string  'dealer' | 'exec'
 *   ws           ?array  dealer workspace (dealer side; drives the superadmin "refresh" notice)
 *   exec         ?array  sdExecImportAccess() row (exec side; the principal is told about each import)
 *   back         ?string where "Back" goes (the hub on the dealer side)
 *
 * HOW IT WORKS (unchanged from the previous page):
 *   1. Submitting the form calls MotusApiImporter::discover(): one listing-page fetch, basic fields for every
 *      car, and cars that have disappeared from the source are marked sold (never deleted).
 *   2. import.js then calls app/dealer/api/motus-enrich-batch.php in a loop (about 15 cars per call) until
 *      every car has full specs and photos. Closing the tab just means it carries on next time.
 *   Commission is set once on a car's first import; re-imports never reset it. A branch name is required,
 *   because a Motus listing page holds every branch's stock.
 */

require_once __DIR__ . '/../../../includes/importers/MotusApiImporter.php';
require_once __DIR__ . '/../../../includes/principal_controls.php';
require_once __DIR__ . '/../../../includes/ui.php';
require_once __DIR__ . '/../../../includes/imports.php';

// Discovery is one page fetch + JSON parsing — a generous backstop, not a real constraint.
const MOTUS_DISCOVER_TIME_BUDGET_SECONDS = 25;

$pdo      = Database::getInstance();
$dealerId = (int) $motusCtx['dealer_id'];
$userId   = (int) $motusCtx['actor_id'];
$isExec   = $motusCtx['who'] === 'exec';
$ws       = $motusCtx['ws'] ?? null;
$csrf     = generateCSRFToken();
$error    = '';
$result   = null;

/**
 * TEMPORARY DIAGNOSTIC — mirrors MotusApiImporter's own debugLog() so an exception caught here (outside that
 * class) still ends up in the same log file.
 */
function motusWriteDebugLog(string $message): void
{
    @file_put_contents(
        __DIR__ . '/../../../includes/importers/motus-debug.log',
        '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n",
        FILE_APPEND | LOCK_EX
    );
}

// ── Discovery (fast: basic fields only, no per-car fetches) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import') {
    validateCSRF();

    $showroomUrl            = trim($_POST['showroom_url'] ?? '');
    $branchName             = trim($_POST['branch_name'] ?? '');
    $confirmedOwnership     = !empty($_POST['confirm_ownership']);
    $defaultCommissionType  = in_array($_POST['default_commission_type'] ?? '', ['fixed', 'percentage'], true)
        ? $_POST['default_commission_type'] : 'fixed';
    $defaultCommissionValue = (float) str_replace([',', ' '], '', $_POST['default_commission_value'] ?? '0');

    if ($showroomUrl === '') {
        $error = 'Please enter your Motus showroom listing page address.';
    } elseif (!preg_match('#^https?://#i', $showroomUrl)) {
        $error = 'That doesn’t look like a web address. Try something like "https://www.motusvw.co.za/midrand/showroom/".';
    } elseif ($branchName === '') {
        $error = 'Please enter your dealership’s exact branch name as it appears on the Motus site (e.g. "Motus VW Midrand").';
    } elseif (!$confirmedOwnership) {
        $error = 'Please confirm this is your own dealership’s stock before importing from it.';
    } elseif ($defaultCommissionValue <= 0) {
        $error = 'Please set a default commission. Motus listing pages don’t carry commission of their own.';
    } elseif ($defaultCommissionType === 'percentage' && $defaultCommissionValue > 30) {
        $error = 'Default percentage commission must be 30% or less.';
    } else {
        set_time_limit(60);
        try {
            $importer = new MotusApiImporter($pdo);
            $result   = $importer->discover($dealerId, $showroomUrl, [
                'initiated_by'             => $userId,
                'default_commission_type'  => $defaultCommissionType,
                'default_commission_value' => $defaultCommissionValue,
                'time_budget_seconds'      => MOTUS_DISCOVER_TIME_BUDGET_SECONDS,
                'motus_dealer_name'        => $branchName,
            ]);

            // Logged and notified best effort: the import itself already succeeded.
            try {
                writeAuditLog('vehicle_import.ownership_confirmed', 'dealer', $dealerId, null, [
                    'source_url'      => $showroomUrl,
                    'source_platform' => 'motus',
                    'by'              => $isExec ? 'sales_exec' : 'dealer',
                    'imported'        => (int) ($result['imported'] ?? 0),
                    'updated'         => (int) ($result['updated'] ?? 0),
                    'marked_sold'     => (int) ($result['marked_sold'] ?? 0),
                ], $userId);
                if ($isExec) {
                    sdNotifyExecImport($motusCtx['exec'], 'motus', $result);
                } else {
                    sdNotifyStockRefresh($ws, SD_IMPORTERS['motus']['source_label'], $result);
                }
            } catch (Throwable $logErr) {
                error_log('[SalesDesk motus-import] audit/notify: ' . $logErr->getMessage());
            }
        } catch (InvalidArgumentException|RuntimeException $e) {
            error_log('[SalesDesk motus-import] ' . $e->getMessage());
            motusWriteDebugLog('[motus-page.php] ' . get_class($e) . ': ' . $e->getMessage());
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('[SalesDesk motus-import] ' . $e->getMessage());
            motusWriteDebugLog('[motus-page.php] UNCAUGHT ' . get_class($e) . ': ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
            $error = 'Something went wrong importing from that page. Please try again or contact support.';
        }
    }
}

$history = sdImportHistory($dealerId, 10, 'motus');
$pending = (int) ($result['pending_enrichment'] ?? 0);
$plural  = static fn(int $n, string $one, string $many): string => $n === 1 ? $one : $many;

$pageTitle   = 'Import from Motus';
$pageStyles  = ['/assets/css/import.css'];
$pageScripts = ['/assets/js/import.js'];

ob_start();
if (!$isExec) {
    require __DIR__ . '/../dealer-listings-paused.php';
}
?>
<?= sdUiPageHeader('Import from *Motus*',
    $isExec
        ? 'Bring in ' . $motusCtx['company_name'] . '’s stock from its Motus showroom page. Your dealership is told about every import.'
        : 'Bring in your stock from your Motus showroom page. Cars you’ve listed are updated, and cars that leave the page are marked sold.',
    '', $motusCtx['back'] ?? null, 'Import') ?>

<?php if ($error): ?>
<div class="alert alert-error imp-gap" role="alert">
  <i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i>
  <div><?= nl2br(htmlspecialchars($error)) ?></div>
</div>
<?php endif; ?>

<?php if ($result === null): ?>
<ol class="imp-steps imp-gap" aria-label="How it works">
  <li class="imp-step"><span class="imp-step__icon"><i class="fa-solid fa-list" aria-hidden="true"></i></span>
    <span class="imp-step__title">1. Find your cars</span><span class="imp-step__text">Reads your showroom page in a few seconds.</span></li>
  <li class="imp-step"><span class="imp-step__icon"><i class="fa-solid fa-gear" aria-hidden="true"></i></span>
    <span class="imp-step__title">2. Fill in details</span><span class="imp-step__text">Specs and photos, a few cars at a time.</span></li>
  <li class="imp-step"><span class="imp-step__icon imp-step__icon--done"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
    <span class="imp-step__title">3. Done</span><span class="imp-step__text">Nothing else to click.</span></li>
</ol>
<?php else: ?>
<section class="ui-card imp-gap">
  <h2 class="ui-card__title"><i class="fa-solid fa-circle-check imp-ok" aria-hidden="true"></i>
    Found <?= (int) $result['total'] ?> <?= $plural((int) $result['total'], 'car', 'cars') ?></h2>
  <div class="ui-stats imp-stats">
    <?= sdUiStat((string) (int) $result['imported'], 'New', '', null, 'green') ?>
    <?= sdUiStat((string) (int) $result['updated'], 'Updated', '', null, 'blue') ?>
    <?= sdUiStat((string) (int) $result['marked_sold'], 'Marked sold', '', null, $result['marked_sold'] > 0 ? 'amber' : '') ?>
    <?= sdUiStat((string) (int) $result['failed'], 'Failed', '', null, $result['failed'] > 0 ? 'red' : '') ?>
  </div>

  <?php if ((int) $result['marked_sold'] > 0): ?>
  <p class="imp-note imp-note--amber">
    <i class="fa-solid fa-tag" aria-hidden="true"></i>
    <?= (int) $result['marked_sold'] ?> <?= $plural((int) $result['marked_sold'], 'car is', 'cars are') ?> no longer on the Motus page,
    so <?= $plural((int) $result['marked_sold'], 'it was', 'they were') ?> marked <strong>sold</strong>. Nothing was deleted.
  </p>
  <?php endif; ?>

  <?php if (!empty($result['errors'])): ?>
  <h3 class="imp-subhead">Cars with problems<?= count($result['errors']) > 50 ? ' (first 50 of ' . count($result['errors']) . ')' : '' ?></h3>
  <ul class="imp-errors">
    <?php foreach (array_slice($result['errors'], 0, 50) as $err): ?>
    <li><span class="imp-errors__n">#<?= (int) $err['row'] ?></span> <?= htmlspecialchars($err['message']) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <div class="imp-enrich">
    <?php if ($pending === 0): ?>
    <p class="imp-enrich__done"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Every car already has full details. Nothing more to do.</p>
    <?php else: ?>
    <div class="imp-enrich__head">
      <span><i class="fa-solid fa-gear fa-spin" aria-hidden="true" data-imp-spinner></i> Filling in specs and photos…</span>
      <span class="imp-enrich__pct" data-imp-pct>0%</span>
    </div>
    <div class="imp-bar" role="progressbar" aria-label="Details filled in" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"
         data-imp-enrich="/app/dealer/api/motus-enrich-batch" data-imp-remaining="<?= $pending ?>">
      <span class="imp-bar__fill is-running" data-imp-fill></span>
    </div>
    <p class="imp-enrich__status" aria-live="polite" data-imp-status>Starting… <?= $pending ?> <?= $plural($pending, 'car', 'cars') ?> to go.</p>
    <p class="imp-enrich__help">This keeps going by itself. You can leave this tab open in the background; anything unfinished carries on next time you import.</p>
    <?php endif; ?>
  </div>

  <div class="ui-card__actions">
    <?= sdUiButton('View cars', $isExec ? '/app/exec/inventory' : '/app/dealer/inventory', 'secondary', 'fa-solid fa-car') ?>
  </div>
</section>
<?php endif; ?>

<section class="ui-card imp-gap">
  <h2 class="ui-card__title"><?= $result !== null ? 'Import again' : 'Your Motus showroom' ?></h2>
  <form method="POST" class="imp-form" data-imp-overlay="impOverlay">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
    <input type="hidden" name="action" value="import">
    <?= sdUiField('Showroom listing page',
        '<input class="ui-input" type="url" id="showroom_url" name="showroom_url" required inputmode="url" placeholder="https://www.motusvw.co.za/midrand/showroom/" value="' . htmlspecialchars($_POST['showroom_url'] ?? '') . '">',
        'showroom_url', 'The page that shows all your cars, not a single car’s page.') ?>
    <?= sdUiField('Branch name, exactly as on Motus',
        '<input class="ui-input" type="text" id="branch_name" name="branch_name" required placeholder="e.g. Motus VW Midrand" value="' . htmlspecialchars($_POST['branch_name'] ?? '') . '">',
        'branch_name', 'The listing page holds every Motus branch’s cars, so we only take yours. Copy the name from "Dealership" on one of your car pages. If it doesn’t match, we’ll show the names we found.') ?>
    <div class="imp-grid-2">
      <?= sdUiField('Default commission', '<select class="ui-input" id="default_commission_type" name="default_commission_type"><option value="fixed">Fixed amount (R)</option><option value="percentage">Percentage (%)</option></select>', 'default_commission_type') ?>
      <?= sdUiField('Amount', '<input class="ui-input" type="number" id="default_commission_value" name="default_commission_value" min="0.01" step="any" inputmode="decimal" placeholder="e.g. 5000" required>', 'default_commission_value', 'Set once, when a car is first imported. Changes you make to a car later stay.') ?>
    </div>
    <label class="imp-check">
      <input type="checkbox" name="confirm_ownership" value="1" required>
      <span><?php if (($ws['mode'] ?? '') === 'refresh'): ?>
        I confirm this is <?= htmlspecialchars($motusCtx['company_name']) ?>’s own stock listing and SalesDesk may refresh its listings from it.
      <?php elseif ($isExec): ?>
        I confirm this is <?= htmlspecialchars($motusCtx['company_name']) ?>’s own stock listing and I may import it for the dealership.
      <?php else: ?>
        I confirm this is my own dealership’s stock listing and I have the right to import it into SalesDesk.
      <?php endif; ?></span>
    </label>
    <div class="ui-actions"><?= sdUiButton($result !== null ? 'Check for updates' : 'Import from Motus', null, 'primary', 'fa-solid fa-car-side', ['type' => 'submit']) ?></div>
  </form>
</section>

<?php if ($history): ?>
<h2 class="ui-section-title">Recent Motus imports</h2>
<div class="ui-list"><?= sdImportHistoryRows($history) ?></div>
<?php endif; ?>

<div class="imp-overlay" id="impOverlay" hidden>
  <div class="imp-overlay__box" role="status">
    <i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i>
    <p class="imp-overlay__title">Reading your Motus page…</p>
    <p class="imp-overlay__text">This usually takes a few seconds. Specs and photos are filled in next, without holding up this page.</p>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
require __DIR__ . '/../../layout-app.php';
