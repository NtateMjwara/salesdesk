<?php
/**
 * SalesDesk — CSV Inventory Import (dealer-facing). Moved here from import.php,
 * which is now the Import hub (UX phase 5); restyled with the design system.
 * T3 owns this file (mirrors app/dealer/car-upload.php's ownership/pattern).
 *
 * Lets a dealer principal upload a CSV export (from cars.co.za, AutoTrader,
 * their own DMS, or a hand-built spreadsheet) and bulk-import listings via
 * CsvImporter (includes/importers/CsvImporter.php).
 *
 * SCOPE / KNOWN LIMITATIONS (read before extending this file):
 *
 *   1. SYNCHRONOUS ONLY. sync() runs inline within this request — there is
 *      no job queue in this codebase yet. CsvImporter downloads every car's
 *      images over the network (via ImageRehostService) as part of the same
 *      call, so a large file can take a genuinely long time: a 100-row CSV
 *      averaging 5 images each is ~500 sequential HTTP downloads. This page
 *      mitigates that two ways — a hard row-count cap (MAX_IMPORT_ROWS
 *      below) so worst-case time stays bounded, and set_time_limit() raised
 *      well past PHP's typical 30s default. It does NOT make this scale to
 *      thousands of rows. A production-grade version of this page should
 *      hand the file off to a background worker/cron and have the dealer
 *      poll vehicle_imports.status instead of waiting on the request — that
 *      infrastructure doesn't exist yet in this codebase, so it isn't built
 *      here. Flagging it rather than quietly shipping something that will
 *      time out on a real dealer's real export.
 *
 *   2. DEALER-PRINCIPAL ONLY. Unlike car-upload.php, this does not branch
 *      for sales_exec — bulk-importing a dealer's entire stock in one shot
 *      felt like a decision that shouldn't be silently extended to execs
 *      without that being a deliberate product call. Easy to mirror the
 *      exec-guard pattern from car-upload.php later if that's wanted.
 *
 *   3. NO DRY-RUN / PREVIEW. CsvImporter's sync() always persists — there's
 *      no "show me what would happen first" mode. parseVehicle() is a pure
 *      function so a preview step is buildable later without touching the
 *      interface, just not included in this pass.
 *
 *   4. OTHER SOURCES: the Import hub (app/dealer/import.php) lists every
 *      importer this dealership may use (includes/imports.php). All of them
 *      write to the same vehicle_imports table and share dedup logic via
 *      includes/importers/PersistsVehicleImports.php. (Website import is
 *      retired and hidden, 29 Nov 2026.)
 *
 * File storage: uploaded CSVs are saved under storage/imports/{dealer_id}/,
 * NOT under uploads/ — uploads/ is served directly by .htaccess with no
 * access control (correct for public car photos, wrong for a dealer's raw
 * stock list, which can carry VINs, internal stock numbers, and commission
 * strategy). storage/ must be added to .htaccess's existing blocked-path
 * rule alongside includes/vendor/db/views — see the deployment note at the
 * bottom of this file's docblock.
 *
 * .HTACCESS CHANGE REQUIRED — add "storage" to the existing block rule:
 *   RewriteRule ^(includes|vendor|db|views)/      - [F,L]
 *   becomes:
 *   RewriteRule ^(includes|vendor|db|views|storage)/  - [F,L]
 * Without this, imported CSVs (potentially containing VINs, stock numbers,
 * pricing/commission data) would be directly downloadable by anyone who
 * finds or guesses the URL, the same way uploads/ files already are.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/importers/CsvImporter.php';
require_once '../../includes/ui.php';
require_once '../../includes/imports.php';

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/dealer_context.php';
require_once __DIR__ . '/../../includes/principal_controls.php';
// 0015: principal, or admin in a dealer workspace. inventory_refresh: a
// superadmin may also import here on a principal-owned dealership.
$ws = requireDealerWorkspace(['inventory_refresh' => true]);
sdRequireImporterForDealer($ws, 'csv');

const MAX_IMPORT_ROWS  = 300;                // keeps worst-case sync() time bounded — see docblock
const MAX_IMPORT_BYTES = 5 * 1024 * 1024;    // 5MB

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

$dealerStmt = $pdo->prepare("
    SELECT id AS dealer_id, company_name FROM dealers WHERE id = ? AND is_active = 1
");
$dealerStmt->execute([$ws['dealer_id']]);
$dealerRow = $dealerStmt->fetch();
if (!$dealerRow) redirect('/app/dealer/dashboard');
$dealerId = (int) $dealerRow['dealer_id'];

$csrf   = generateCSRFToken();
$error  = '';
$result = null;

// ── CSV template download ───────────────────────────────────────
// Not gated behind CSRF/POST — it's a static, read-only download.
if (($_GET['action'] ?? '') === 'template') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="salesdesk-import-template.csv"');

    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'make', 'model', 'variant', 'year', 'price', 'mileage', 'condition',
        'body_type', 'colour', 'transmission', 'fuel_type', 'drivetrain',
        'description', 'vin', 'stock_number', 'commission_type', 'commission_value',
        'image_urls', 'mm_code', 'engine_capacity', 'power_kw', 'previous_owners',
        'service_history', 'warranty_type',
    ]);
    fputcsv($out, [
        'Toyota', 'Corolla Cross', '1.8 XR CVT', '2023', '389000', '18500', 'used',
        'SUV', 'Pearl White', 'Automatic', 'Petrol', 'FWD',
        'One owner, full service history.', '', 'TC-2301', 'fixed', '8000',
        'https://example.com/photo1.jpg | https://example.com/photo2.jpg', '',
        '1798', '103', '1', 'full', 'manufacturer',
    ]);
    fclose($out);
    exit;
}

// ── Handle import ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import') {
    validateCSRF();

    $defaultCommissionType  = in_array($_POST['default_commission_type'] ?? '', ['fixed', 'percentage'], true)
        ? $_POST['default_commission_type'] : 'fixed';
    $defaultCommissionValue = (float) str_replace([',', ' '], '', $_POST['default_commission_value'] ?? '0');

    if (empty($_FILES['csv_file'])) {
        $error = 'Please choose a CSV file to upload.';
    } elseif ($_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        // Give a specific reason where we can — UPLOAD_ERR_INI_SIZE in
        // particular is a common real-world failure independent of this
        // page's own MAX_IMPORT_BYTES check: if php.ini's
        // upload_max_filesize or post_max_size is set lower than 5MB, PHP
        // rejects the file before this script ever sees it, and a generic
        // "please choose a file" message would be actively misleading here
        // since the dealer DID choose one.
        $error = match ((int) $_FILES['csv_file']['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE =>
                'That file is larger than this server currently allows for uploads. Please contact support if this keeps happening.',
            UPLOAD_ERR_PARTIAL =>
                'The upload was interrupted partway through. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION =>
                'A server error prevented this upload. Please try again or contact support.',
            default => 'Could not upload that file. Please try again.',
        };
    } elseif ($defaultCommissionValue <= 0) {
        $error = 'Please set a default commission value — used for any row that doesn\'t specify its own.';
    } elseif ($defaultCommissionType === 'percentage' && $defaultCommissionValue > 30) {
        $error = 'Default percentage commission must be 30% or less.';
    } else {
        $tmpPath  = $_FILES['csv_file']['tmp_name'];
        $origName = $_FILES['csv_file']['name'];
        $size     = (int) $_FILES['csv_file']['size'];
        $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        // MIME detection for CSV is notoriously inconsistent across
        // browsers/OS (text/csv, application/csv, application/vnd.ms-excel
        // from Excel-exported files, or plain text/plain) — check the
        // actual byte content is parseable text rather than trusting any
        // single MIME string.
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $tmpPath);
        finfo_close($finfo);
        $looksLikeText = in_array($mime, ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'], true);

        if ($ext !== 'csv' || !$looksLikeText) {
            $error = 'That doesn\'t look like a CSV file. Please export as .csv and try again.';
        } elseif ($size > MAX_IMPORT_BYTES) {
            $error = 'File is too large (max ' . number_format(MAX_IMPORT_BYTES / 1024 / 1024, 1) . 'MB).';
        } else {
            // Row-count pre-check — keeps worst-case sync() time bounded
            // given there's no background job queue (see file docblock).
            $rowCount = 0;
            if (($h = fopen($tmpPath, 'r')) !== false) {
                while (fgets($h) !== false) $rowCount++;
                fclose($h);
            }
            $rowCount = max(0, $rowCount - 1); // minus header row

            if ($rowCount > MAX_IMPORT_ROWS) {
                $error = "This file has {$rowCount} rows — the limit per upload is " . MAX_IMPORT_ROWS .
                         ' while imports run synchronously. Please split it into smaller files.';
            } else {
                $importDir = dirname(__DIR__, 2) . '/storage/imports/' . $dealerId . '/';
                if (!is_dir($importDir)) mkdir($importDir, 0755, true);
                $savedPath = $importDir . generateUuidV4() . '.csv';

                if (!move_uploaded_file($tmpPath, $savedPath)) {
                    $error = 'Could not save the uploaded file. Please try again.';
                } else {
                    // Large files with many images can genuinely take a
                    // while — see file docblock. This is a stopgap, not a
                    // scalability fix.
                    set_time_limit(300);

                    try {
                        $importer = new CsvImporter($pdo);
                        $result   = $importer->sync($dealerId, $savedPath, [
                            'initiated_by'             => $userId,
                            'default_commission_type'  => $defaultCommissionType,
                            'default_commission_value' => $defaultCommissionValue,
                        ]);

                        // Staff imports show in the principal's activity feed
                        // (the workspace stamp ties this to the dealership), and
                        // a superadmin stock refresh also notifies the principal.
                        // Best effort: the import itself already succeeded, so a
                        // logging hiccup must not be reported as a file error.
                        try {
                            writeAuditLog('vehicle_import.csv_completed', 'dealer', $dealerId, null, [
                                'imported' => (int) ($result['imported'] ?? 0),
                                'updated'  => (int) ($result['updated'] ?? 0),
                            ], $userId);
                            sdNotifyStockRefresh($ws, 'a CSV file', $result);
                        } catch (Throwable $logErr) {
                            error_log('[SalesDesk import] audit/notify: ' . $logErr->getMessage());
                        }
                    } catch (Throwable $e) {
                        // sync() re-throws when the source can't be read at
                        // all (empty file, no header row, etc.) — everything
                        // else (bad rows) is caught internally and reported
                        // per-row in $result['errors'] instead.
                        error_log('[SalesDesk import] ' . $e->getMessage());
                        $error = 'Could not read that file: ' . $e->getMessage();
                    }
                }
            }
        }
    }
}


$history = sdImportHistory($dealerId, 10, 'csv');

$pageTitle   = 'Import from a spreadsheet';
$pageStyles  = ['/assets/css/import.css'];
$pageScripts = ['/assets/js/import.js'];

ob_start();
require __DIR__ . '/../../views/partials/dealer-listings-paused.php';
?>
<?= sdUiPageHeader('Import from a *spreadsheet*', 'Upload a CSV from cars.co.za, AutoTrader, your DMS or your own spreadsheet. Rows that match a car you’ve listed (by VIN or stock number) update it instead of adding it twice.', '', '/app/dealer/import', 'Import') ?>

<?php if ($error): ?>
<div class="alert alert-error imp-gap" role="alert">
  <i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i>
  <div><?= htmlspecialchars($error) ?></div>
</div>
<?php endif; ?>

<?php if ($result !== null): ?>
<section class="ui-card imp-gap" aria-live="polite">
  <h2 class="ui-card__title"><i class="fa-solid fa-circle-check imp-ok" aria-hidden="true"></i> Import complete</h2>
  <div class="ui-stats imp-stats">
    <?= sdUiStat((string) (int) $result['imported'], 'New', '', null, 'green') ?>
    <?= sdUiStat((string) (int) $result['updated'], 'Updated', '', null, 'blue') ?>
    <?= sdUiStat((string) (int) $result['skipped'], 'Skipped') ?>
    <?= sdUiStat((string) (int) $result['failed'], 'Failed', '', null, $result['failed'] > 0 ? 'red' : '') ?>
  </div>
  <?php if (!empty($result['errors'])): ?>
  <h3 class="imp-subhead">Rows with problems<?= count($result['errors']) > 50 ? ' (first 50 of ' . count($result['errors']) . ')' : '' ?></h3>
  <ul class="imp-errors">
    <?php foreach (array_slice($result['errors'], 0, 50) as $err): ?>
    <li><span class="imp-errors__n">Row <?= (int) $err['row'] ?></span> <?= htmlspecialchars($err['message']) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <div class="ui-card__actions"><?= sdUiButton('View cars', '/app/dealer/inventory', 'secondary', 'fa-solid fa-car') ?></div>
</section>
<?php endif; ?>

<section class="ui-card imp-gap">
  <h2 class="ui-card__title">Upload your file</h2>
  <p class="ui-card__sub">
    Up to <?= number_format(MAX_IMPORT_BYTES / 1024 / 1024, 0) ?> MB and <?= number_format(MAX_IMPORT_ROWS) ?> cars per file.
    Not sure about the columns? <a href="/app/dealer/import-csv?action=template">Download the template</a>.
  </p>
  <form method="POST" enctype="multipart/form-data" class="imp-form" data-imp-overlay="impOverlay">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
    <input type="hidden" name="action" value="import">
    <?= sdUiField('CSV file', '<input class="ui-input imp-file" type="file" id="csv_file" name="csv_file" accept=".csv,text/csv" required>', 'csv_file') ?>
    <div class="imp-grid-2">
      <?= sdUiField('Default commission', '<select class="ui-input" id="default_commission_type" name="default_commission_type"><option value="fixed">Fixed amount (R)</option><option value="percentage">Percentage (%)</option></select>', 'default_commission_type') ?>
      <?= sdUiField('Amount', '<input class="ui-input" type="number" id="default_commission_value" name="default_commission_value" min="0.01" step="any" inputmode="decimal" placeholder="e.g. 8000" required>', 'default_commission_value', 'Used for any row that doesn’t set its own commission.') ?>
    </div>
    <div class="ui-actions"><?= sdUiButton('Import CSV', null, 'primary', 'fa-solid fa-file-import', ['type' => 'submit']) ?></div>
  </form>
</section>

<?php if ($history): ?>
<h2 class="ui-section-title">Recent spreadsheet imports</h2>
<div class="ui-list"><?= sdImportHistoryRows($history) ?></div>
<?php endif; ?>

<div class="imp-overlay" id="impOverlay" hidden>
  <div class="imp-overlay__box" role="status">
    <i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i>
    <p class="imp-overlay__title">Importing your cars…</p>
    <p class="imp-overlay__text">Big files with lots of photos can take a few minutes. Please keep this tab open.</p>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
