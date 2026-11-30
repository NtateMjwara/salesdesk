<?php
/**
 * SalesDesk — Admin: vehicle names (buyer experience phase 1, 0033).
 * Route: /app/admin/vehicle-names
 *
 * Superadmins only. Lists the makes, models and body types on live cars that the vehicle vocabulary doesn't
 * recognise (a new brand, a feed's own spelling, a model not on the list yet) and maps each one, once, to the
 * right name, or adds it as a new one. The mapping rewrites every car with that spelling and is applied to
 * future imports and listings too. "Check all cars again" re-applies the whole vocabulary.
 * Logic: includes/vehicle_vocab.php. Decision: docs/decisions/buyer-experience.md (phase 1).
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once __DIR__ . '/../../includes/ui.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/vehicle_vocab.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/vehicle-names';
$ready   = sdVocabReady();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    $anchor = '';

    if (!$ready) {
        $_SESSION['flash_error'] = 'Run database update 0033 first.';
    } elseif ($action === 'map' || $action === 'add') {
        $kind = (string) ($_POST['kind'] ?? '');
        $raw  = (string) ($_POST['raw'] ?? '');
        $to   = $action === 'add' ? $raw : (string) ($_POST['to'] ?? '');
        [$ok, $msg] = sdVocabAddMapping($kind, (string) ($_POST['make'] ?? ''), $raw, $to, $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        $anchor = ['make' => '#makes', 'model' => '#models', 'body_type' => '#bodies'][$kind] ?? '';
    } elseif ($action === 'recheck') {
        $st = sdVocabApplyToCars();
        writeAuditLog('vehicle.names_cleaned', 'car', 0, null, $st, $adminId);
        $_SESSION['flash_ok'] = "{$st['checked']} cars checked, {$st['changed']} tidied.";
    }
    redirect($self . $anchor);
}

$u      = $ready ? sdVocabUnrecognised() : ['makes' => [], 'models' => [], 'bodies' => []];
$makes  = sdVocabMakes();
$bodies = sdVocabBodyTypes();
$csrfIn = [CSRF_TOKEN_NAME => generateCSRFToken()];
$recent = [];
if ($ready) {
    $recent = Database::getInstance()->query("
        SELECT a.kind, a.make, a.raw_label, a.canonical, a.created_at, u.email AS who
        FROM vehicle_name_aliases a LEFT JOIN users u ON u.id = a.created_by
        ORDER BY a.id DESC LIMIT 30
    ")->fetchAll();
}
$kindLabel = ['make' => 'Make', 'model' => 'Model', 'body_type' => 'Body type'];

/** A <select> of choices with a placeholder. */
$selectHtml = static function (string $id, array $choices, string $placeholder): string {
    $h = '<select class="ui-input" id="' . sdUiE($id) . '" name="to" required><option value="">' . sdUiE($placeholder) . '</option>';
    foreach ($choices as $c) {
        $h .= '<option value="' . sdUiE($c) . '">' . sdUiE($c) . '</option>';
    }
    return $h . '</select>';
};

$pageTitle  = 'Vehicle names | Admin';
$pageStyles = ['/assets/css/admin.css', '/assets/css/vehicle-names.css'];
ob_start();
?>
<?= sdUiPageHeader('Vehicle names',
    'One list of makes, models and body types, so buyers find every car however a dealer or feed spelled it. Map a name once and every car with it, now and in future imports, follows.',
    $ready ? sdUiPostButton('Check all cars again', $csrfIn + ['action' => 'recheck'], 'secondary', 'fa-solid fa-rotate') : '') ?>

<?php if (!$ready): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Run <strong>0033 Vehicle names</strong> in
  <a href="/app/admin/migrations">Database updates</a> first. It tidies every existing car and turns this page on.</div></div>
<?php else: ?>

<div class="ui-stats">
  <?= sdUiStat((string) count($makes), 'Makes on the list') ?>
  <?= sdUiStat((string) count($u['makes']), 'Unrecognised makes', '', count($u['makes']) ? '#makes' : null, count($u['makes']) ? 'amber' : '') ?>
  <?= sdUiStat((string) count($u['models']), 'Unrecognised models', '', count($u['models']) ? '#models' : null, count($u['models']) ? 'amber' : '') ?>
  <?= sdUiStat((string) count($u['bodies']), 'Unrecognised body types', '', count($u['bodies']) ? '#bodies' : null, count($u['bodies']) ? 'amber' : '') ?>
</div>

<?php if (!$u['makes'] && !$u['models'] && !$u['bodies']): ?>
<?= sdUiEmpty('Every name is recognised', 'All live cars use a make, model and body type on the list. New spellings from imports or listings show up here.', [], 'fa-solid fa-circle-check', 'done') ?>
<?php endif; ?>

<?php if ($u['makes']): ?>
<section class="card card-body adm-gap" id="makes">
  <h2 class="ui-card__title">Makes not on the list</h2>
  <p class="adm-muted">Pick the make it means, or add it as a new make if it’s a brand SalesDesk doesn’t have yet. Map makes before their models.</p>
  <div class="ui-table-wrap">
    <table class="ui-table vn-table">
      <thead><tr><th>As written</th><th class="is-num">Cars</th><th>Means</th><th>Or</th></tr></thead>
      <tbody>
      <?php foreach ($u['makes'] as $i => $r): $fid = 'mk-' . $i; ?>
      <tr>
        <td class="is-primary"><?= htmlspecialchars($r['raw']) ?></td>
        <td class="is-num" data-label="Cars"><?= $r['cars'] ?></td>
        <td data-label="Means">
          <form method="post" class="vn-map">
            <?= csrf_hidden_field() ?>
            <input type="hidden" name="action" value="map"><input type="hidden" name="kind" value="make">
            <input type="hidden" name="raw" value="<?= htmlspecialchars($r['raw']) ?>">
            <label class="sr-only" for="<?= $fid ?>">Make that “<?= htmlspecialchars($r['raw']) ?>” means</label>
            <?= $selectHtml($fid, $makes, 'Choose a make') ?>
            <?= sdUiButton('Map', null, 'secondary', '', ['type' => 'submit']) ?>
          </form>
        </td>
        <td data-label="Or">
          <?= sdUiPostButton('Add as a new make', $csrfIn + ['action' => 'add', 'kind' => 'make', 'raw' => $r['raw']], 'ghost', 'fa-solid fa-plus',
              sdUiConfirmAttrs('Add “' . $r['raw'] . '” as a new make?', 'It joins the make list in List a car, the filters and the brand pickers.', 'Add make', false)) ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<?php if ($u['models']): ?>
<section class="card card-body adm-gap" id="models">
  <h2 class="ui-card__title">Models not on the list</h2>
  <p class="adm-muted">Type or pick the model it is (extra words such as an engine size move to the variant), or add it as a model of that make.</p>
  <?php foreach (array_unique(array_column($u['models'], 'make')) as $mk): ?>
  <datalist id="vn-models-<?= md5($mk) ?>">
    <?php foreach (sdVocabModels($mk) as $md): ?><option value="<?= htmlspecialchars($md) ?>"></option><?php endforeach; ?>
  </datalist>
  <?php endforeach; ?>
  <div class="ui-table-wrap">
    <table class="ui-table vn-table">
      <thead><tr><th>As written</th><th class="is-num">Cars</th><th>Means</th><th>Or</th></tr></thead>
      <tbody>
      <?php foreach ($u['models'] as $i => $r): $fid = 'md-' . $i; ?>
      <tr>
        <td class="is-primary"><?= htmlspecialchars($r['raw']) ?> <span class="adm-sub"><?= htmlspecialchars($r['make']) ?></span></td>
        <td class="is-num" data-label="Cars"><?= $r['cars'] ?></td>
        <td data-label="Means">
          <form method="post" class="vn-map">
            <?= csrf_hidden_field() ?>
            <input type="hidden" name="action" value="map"><input type="hidden" name="kind" value="model">
            <input type="hidden" name="make" value="<?= htmlspecialchars($r['make']) ?>">
            <input type="hidden" name="raw" value="<?= htmlspecialchars($r['raw']) ?>">
            <label class="sr-only" for="<?= $fid ?>"><?= htmlspecialchars($r['make']) ?> model that “<?= htmlspecialchars($r['raw']) ?>” means</label>
            <input class="ui-input" type="text" id="<?= $fid ?>" name="to" required maxlength="100" autocomplete="off"
                   list="vn-models-<?= md5($r['make']) ?>" placeholder="<?= htmlspecialchars($r['make']) ?> model">
            <?= sdUiButton('Map', null, 'secondary', '', ['type' => 'submit']) ?>
          </form>
        </td>
        <td data-label="Or">
          <?= sdUiPostButton('Add as a model', $csrfIn + ['action' => 'add', 'kind' => 'model', 'make' => $r['make'], 'raw' => $r['raw']], 'ghost', 'fa-solid fa-plus',
              sdUiConfirmAttrs('Add “' . $r['raw'] . '” as a ' . $r['make'] . ' model?', 'It’s suggested in List a car and used to group these cars.', 'Add model', false)) ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<?php if ($u['bodies']): ?>
<section class="card card-body adm-gap" id="bodies">
  <h2 class="ui-card__title">Body types not on the list</h2>
  <p class="adm-muted">Body types map to one of the <?= count($bodies) ?> that List a car offers, so the body filters find these cars.</p>
  <div class="ui-table-wrap">
    <table class="ui-table vn-table">
      <thead><tr><th>As written</th><th class="is-num">Cars</th><th>Means</th></tr></thead>
      <tbody>
      <?php foreach ($u['bodies'] as $i => $r): $fid = 'bt-' . $i; ?>
      <tr>
        <td class="is-primary"><?= htmlspecialchars($r['raw']) ?></td>
        <td class="is-num" data-label="Cars"><?= $r['cars'] ?></td>
        <td data-label="Means">
          <form method="post" class="vn-map">
            <?= csrf_hidden_field() ?>
            <input type="hidden" name="action" value="map"><input type="hidden" name="kind" value="body_type">
            <input type="hidden" name="raw" value="<?= htmlspecialchars($r['raw']) ?>">
            <label class="sr-only" for="<?= $fid ?>">Body type that “<?= htmlspecialchars($r['raw']) ?>” means</label>
            <?= $selectHtml($fid, $bodies, 'Choose a body type') ?>
            <?= sdUiButton('Map', null, 'secondary', '', ['type' => 'submit']) ?>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<section class="card card-body" id="mapped">
  <h2 class="ui-card__title">Names mapped here</h2>
  <?php if (!$recent): ?>
  <p class="adm-sub">None yet. The built-in list already knows the common spellings (VW, Merc, “Polo Vivo 1.4”, BMW “320i” and so on).</p>
  <?php else: ?>
  <div class="ui-table-wrap">
    <table class="ui-table">
      <thead><tr><th>As written</th><th>Becomes</th><th>Kind</th><th>By</th></tr></thead>
      <tbody>
      <?php foreach ($recent as $r): ?>
      <tr>
        <td class="is-primary"><?= htmlspecialchars($r['raw_label']) ?><?= $r['make'] !== '' ? ' <span class="adm-sub">' . htmlspecialchars($r['make']) . '</span>' : '' ?></td>
        <td data-label="Becomes"><?= sdVocabKey($r['raw_label']) === sdVocabKey($r['canonical']) ? '<span class="adm-sub">Added as new</span>' : htmlspecialchars($r['canonical']) ?></td>
        <td data-label="Kind"><?= $kindLabel[$r['kind']] ?? '' ?></td>
        <td data-label="By"><?= htmlspecialchars(trim((string) $r['who']) ?: '—') ?><div class="adm-sub"><?= htmlspecialchars(date('j M Y', strtotime($r['created_at']))) ?></div></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
