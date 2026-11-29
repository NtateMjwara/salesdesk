<?php
/**
 * SalesDesk — the Westvaal import page, shared by the dealer side (app/dealer/import-westvaal.php) and verified
 * sales execs (app/exec/import-westvaal.php). 0030. Handles the POST, then renders in the app layout.
 *
 * The page sets $wvCtx before including this file (after its own guard), the same shape as the Motus page:
 *   dealer_id, company_name, actor_id, who ('dealer' | 'exec'), ws (dealer workspace or null), exec (or null), back.
 *
 * HOW IT WORKS: the nightly job keeps a copy of Westvaal's used and demo stock by branch (includes/westvaal.php).
 * Here the dealership picks its branch and imports from that copy: no waiting on the Westvaal site, photos and
 * features included. Commission is set once, on a car's first import. The same nightly job keeps the listings up
 * to date afterwards.
 */

require_once __DIR__ . '/../../../includes/importers/WestvaalImporter.php';
require_once __DIR__ . '/../../../includes/principal_controls.php';
require_once __DIR__ . '/../../../includes/ui.php';
require_once __DIR__ . '/../../../includes/imports.php';
require_once __DIR__ . '/../../../includes/westvaal.php';
require_once __DIR__ . '/../../../includes/superadmin.php';

$dealerId = (int) $wvCtx['dealer_id'];
$userId   = (int) $wvCtx['actor_id'];
$isExec   = $wvCtx['who'] === 'exec';
$ws       = $wvCtx['ws'] ?? null;
$csrf     = generateCSRFToken();
$error    = '';
$result   = null;
$status   = sdWestvaalStatus();
$branches = sdWestvaalBranches();
$byHash   = array_column($branches, null, 'hash');
$current  = $status['ready'] ? sdWestvaalDealerBranch($dealerId) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import') {
    validateCSRF();
    $branch    = strtolower(trim((string) ($_POST['branch'] ?? '')));
    $confirmed = !empty($_POST['confirm_ownership']);
    $commType  = ($_POST['default_commission_type'] ?? '') === 'percentage' ? 'percentage' : 'fixed';
    $commValue = (float) str_replace([',', ' '], '', (string) ($_POST['default_commission_value'] ?? '0'));

    if (!$status['ready']) {
        $error = 'Westvaal import isn’t set up yet.';
    } elseif (!isset($byHash[$branch])) {
        $error = 'Please pick your branch from the list.';
    } elseif (!$confirmed) {
        $error = 'Please confirm this is your own dealership’s stock before importing it.';
    } elseif ($commValue <= 0) {
        $error = 'Please set a default commission. Westvaal’s pages don’t carry commission of their own.';
    } elseif ($commType === 'percentage' && $commValue > 30) {
        $error = 'Default percentage commission must be 30% or less.';
    } else {
        try {
            $result = (new WestvaalImporter())->sync($dealerId, $branch, [
                'initiated_by'             => $userId,
                'default_commission_type'  => $commType,
                'default_commission_value' => $commValue,
                'exec_id'                  => $isExec ? (int) $wvCtx['exec']['exec_id'] : null,
            ]);
            $current = $branch;
            try {
                writeAuditLog('vehicle_import.ownership_confirmed', 'dealer', $dealerId, null, [
                    'source_platform' => 'westvaal',
                    'branch'          => $branch,
                    'branch_name'     => $byHash[$branch]['name'],
                    'by'              => $isExec ? 'sales_exec' : 'dealer',
                    'imported'        => $result['imported'],
                    'updated'         => $result['updated'],
                    'marked_sold'     => $result['marked_sold'],
                ], $userId);
                if ($isExec) {
                    sdNotifyExecImport($wvCtx['exec'], 'westvaal', $result);
                } else {
                    sdNotifyStockRefresh($ws, SD_IMPORTERS['westvaal']['source_label'], $result);
                }
            } catch (Throwable $logErr) {
                error_log('[SalesDesk westvaal-import] audit/notify: ' . $logErr->getMessage());
            }
        } catch (InvalidArgumentException|RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('[SalesDesk westvaal-import] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $error = 'Something went wrong with the import. Please try again or contact support.';
        }
    }
}

$history  = sdImportHistory($dealerId, 10, 'westvaal');
$plural   = static fn(int $n, string $one, string $many): string => $n === 1 ? $one : $many;
$picked   = strtolower(trim((string) ($_POST['branch'] ?? ($current ?? ''))));
$lastRun  = $status['last_run'] ?? null;
$when     = static fn(?string $dt): string => $dt ? date('j M Y \a\t H:i', strtotime($dt)) : '';

$pageTitle   = 'Import from Westvaal';
$pageStyles  = ['/assets/css/import.css'];
$pageScripts = ['/assets/js/import.js'];

ob_start();
if (!$isExec) {
    require __DIR__ . '/../dealer-listings-paused.php';
}
?>
<?= sdUiPageHeader('Import from *Westvaal*',
    $isExec
        ? 'Bring in ' . $wvCtx['company_name'] . '’s used and demo cars from westvaal.co.za. Your dealership is told about every import.'
        : 'Bring in your branch’s used and demo cars from westvaal.co.za. After that, SalesDesk keeps them up to date every night.',
    '', $wvCtx['back'] ?? null, 'Import') ?>

<?php if ($error): ?>
<div class="alert alert-error imp-gap" role="alert">
  <i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i>
  <div><?= nl2br(htmlspecialchars($error)) ?></div>
</div>
<?php endif; ?>

<?php if (!$status['ready']): ?>
<p class="imp-note imp-note--amber">
  <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
  <?php if (isSuperadmin($userId)): ?>
    Westvaal import needs its database update. Run <strong>0030 Westvaal import</strong> in Admin → Database updates,
    then add the nightly job shown in Admin → Scheduled jobs.
  <?php else: ?>
    Westvaal import is still being set up. Please check back tomorrow, or ask SalesDesk.
  <?php endif; ?>
</p>
<?php elseif (!$branches): ?>
<p class="imp-note">
  <i class="fa-solid fa-clock" aria-hidden="true"></i>
  <span>Westvaal stock is still loading. SalesDesk reads the Westvaal site overnight, so your branch will be here
  tomorrow morning.<?= isSuperadmin($userId) ? ' A superadmin can start it now from Admin → Scheduled jobs → Westvaal stock → Run now.' : '' ?></span>
</p>
<?php else: ?>

<?php if ($result !== null): ?>
<section class="ui-card imp-gap">
  <h2 class="ui-card__title"><i class="fa-solid fa-circle-check imp-ok" aria-hidden="true"></i>
    <?= (int) $result['total'] ?> <?= $plural((int) $result['total'], 'car', 'cars') ?> at <?= htmlspecialchars($byHash[$current]['name'] ?? 'your branch') ?></h2>
  <div class="ui-stats imp-stats">
    <?= sdUiStat((string) $result['imported'], 'New', '', null, 'green') ?>
    <?= sdUiStat((string) $result['updated'], 'Updated', '', null, 'blue') ?>
    <?= sdUiStat((string) $result['marked_sold'], 'Marked sold', '', null, $result['marked_sold'] > 0 ? 'amber' : '') ?>
    <?= sdUiStat((string) $result['failed'], 'Failed', '', null, $result['failed'] > 0 ? 'red' : '') ?>
  </div>
  <?php if ($result['marked_sold'] > 0): ?>
  <p class="imp-note imp-note--amber">
    <i class="fa-solid fa-tag" aria-hidden="true"></i>
    <?= (int) $result['marked_sold'] ?> <?= $plural((int) $result['marked_sold'], 'car is', 'cars are') ?> no longer at this branch on the Westvaal site,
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
  <div class="ui-card__actions">
    <?= sdUiButton('View cars', $isExec ? '/app/exec/inventory' : '/app/dealer/inventory', 'secondary', 'fa-solid fa-car') ?>
  </div>
</section>
<?php endif; ?>

<p class="imp-note">
  <i class="fa-solid fa-rotate" aria-hidden="true"></i>
  <span>Westvaal stock last read <?= htmlspecialchars($when($lastRun['finished_at'] ?? null)) ?>:
  <?= (int) $status['placed'] ?> used and demo cars across <?= count($branches) ?> branches.
  <?php if ($status['waiting'] > 0): ?>
    <?= (int) $status['waiting'] ?> newer <?= $plural((int) $status['waiting'], 'car is', 'cars are') ?> still being checked and will show up after the next nightly read.
  <?php endif; ?></span>
</p>

<section class="ui-card imp-gap">
  <h2 class="ui-card__title"><?= $current !== null ? 'Your Westvaal branch' : 'Pick your branch' ?></h2>
  <form method="POST" class="imp-form" data-imp-overlay="impOverlay">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
    <input type="hidden" name="action" value="import">
    <?php
    $opts = '<option value="">Choose your branch…</option>';
    foreach ($branches as $b) {
        $opts .= '<option value="' . htmlspecialchars($b['hash']) . '"' . ($b['hash'] === $picked ? ' selected' : '') . '>'
            . htmlspecialchars($b['name']) . ' (' . $b['cars'] . ' ' . $plural($b['cars'], 'car', 'cars') . ')</option>';
    }
    ?>
    <?= sdUiField('Branch', '<select class="ui-input" id="branch" name="branch" required>' . $opts . '</select>', 'branch',
        'The name shown on your cars’ pages on westvaal.co.za. Each branch can go into one SalesDesk dealership.') ?>
    <div class="imp-grid-2">
      <?= sdUiField('Default commission', '<select class="ui-input" id="default_commission_type" name="default_commission_type"><option value="fixed">Fixed amount (R)</option><option value="percentage"' . (($_POST['default_commission_type'] ?? '') === 'percentage' ? ' selected' : '') . '>Percentage (%)</option></select>', 'default_commission_type') ?>
      <?= sdUiField('Amount', '<input class="ui-input" type="number" id="default_commission_value" name="default_commission_value" min="0.01" step="any" inputmode="decimal" placeholder="e.g. 5000" required value="' . htmlspecialchars((string) ($_POST['default_commission_value'] ?? '')) . '">', 'default_commission_value', 'Set once, when a car is first imported. Changes you make to a car later stay.') ?>
    </div>
    <label class="imp-check">
      <input type="checkbox" name="confirm_ownership" value="1" required>
      <span><?php if (($ws['mode'] ?? '') === 'refresh'): ?>
        I confirm this is <?= htmlspecialchars($wvCtx['company_name']) ?>’s own branch and SalesDesk may list its stock from the Westvaal site.
      <?php elseif ($isExec): ?>
        I confirm this is <?= htmlspecialchars($wvCtx['company_name']) ?>’s own branch and I may import its stock for the dealership.
      <?php else: ?>
        I confirm this is my own dealership’s branch and I have the right to list its stock on SalesDesk.
      <?php endif; ?></span>
    </label>
    <div class="ui-actions"><?= sdUiButton($current !== null ? 'Check for updates' : 'Import from Westvaal', null, 'primary', 'fa-solid fa-car-side', ['type' => 'submit']) ?></div>
  </form>
</section>
<?php endif; ?>

<?php if ($history): ?>
<h2 class="ui-section-title">Recent Westvaal imports</h2>
<div class="ui-list"><?= sdImportHistoryRows($history) ?></div>
<?php endif; ?>

<div class="imp-overlay" id="impOverlay" hidden>
  <div class="imp-overlay__box" role="status">
    <i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i>
    <p class="imp-overlay__title">Importing your cars…</p>
    <p class="imp-overlay__text">This usually takes a few seconds.</p>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
require __DIR__ . '/../../layout-app.php';
