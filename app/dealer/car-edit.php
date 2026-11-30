<?php
/**
 * SalesDesk — Edit a car after it's listed (dealer and exec portals).
 *
 * One page with the same fields as List a car: Details, Photos, Specs and condition, Features and
 * Commission, saved together with "Save changes". Rules in includes/car_listing.php and
 * docs/decisions/car-editing.md:
 *   - The dealership (principal, an admin with write access, the business owner in group mode)
 *     edits any of its cars; a sales exec edits the cars they listed (app/exec/car-edit.php
 *     serves this file). Viewers can't save (requireDealerWorkspace() refuses the POST).
 *   - Imported cars: price, details, specs and photos come from the stock feed and are shown
 *     read-only; commission, features and network-only stay editable.
 *   - Open leads keep the commission from when the buyer enquired (0032), so a commission change
 *     only applies to new enquiries.
 *   - Sold cars can't be edited. Editing never lifts a SalesDesk hold or changes the web address.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/car_listing.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
requireLogin();

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];
$isExec = ($_SESSION['user_role'] ?? '') === 'sales_exec';
$base   = $isExec ? '/app/exec' : '/app/dealer';
$carsPath = $base . '/inventory';

$canNetOnly = false;
if ($isExec) {
    require_once '../../includes/exec_guard.php';
    $exec = requireExecVerified();
    $ctx  = ['dealer_id' => (int) $exec['dealer_id'], 'exec_id' => (int) $exec['id']];
} else {
    require_once '../../includes/dealer_context.php';
    $ws = requireDealerWorkspace();   // refuses a POST from a viewer
    $d  = $pdo->prepare("SELECT id, COALESCE(organization_id, 0) AS org_id FROM dealers WHERE id = ? AND is_active = 1");
    $d->execute([$ws['dealer_id']]);
    $dealerRow = $d->fetch();
    if (!$dealerRow) {
        redirect('/app/dealer/dashboard');
    }
    $ctx = ['dealer_id' => (int) $dealerRow['id'], 'exec_id' => null];
    if (!$ws['can_write']) {
        $_SESSION['flash_error'] = 'You can view this dealership’s cars, but not change them.';
        redirect($carsPath);
    }
    // 4a: the principal (or the business owner) on a Pro / Enterprise business sets network-only.
    require_once '../../includes/vip_network.php';
    require_once '../../includes/org_membership.php';
    if (sdVipReady() && (int) $dealerRow['org_id']) {
        $canNetOnly = sdOrgVipActive((int) $dealerRow['org_id']) && sdCanManageNetwork($ws, (int) $dealerRow['org_id']);
    }
}

$carId = (int) ($_GET['id'] ?? $_POST['car_id'] ?? 0);
$car   = $carId > 0 ? sdCarForEdit($carId, $ctx) : null;
if (!$car) {
    $_SESSION['flash_error'] = $isExec ? 'You can only edit cars you listed.' : 'That car isn’t in this dealership’s stock.';
    redirect($carsPath);
}

$imported = sdCarIsImported($car);
$sold     = $car['status'] === 'sold';
$hold     = !empty($car['hold_reason']) ? (string) $car['hold_reason'] : '';
$source   = sdCarSourceLabel((string) $car['source_platform']);
$v        = sdCarFormValues($car);
$csrf     = generateCSRFToken();
$error    = '';

// ── Save ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    if ($sold) {
        $_SESSION['flash_error'] = 'This car is marked as sold, so it can’t be edited.';
        redirect($carsPath);
    }

    [$commType, $commValue, $commError] = sdCarParseCommission($_POST);
    $v['commission_type']  = $commType;
    $v['commission_value'] = $commValue;
    $v['feature_ids']      = array_map('intval', (array) ($_POST['features'] ?? []));
    if ($canNetOnly) {
        $v['network_only'] = !empty($_POST['network_only']) ? 1 : 0;
    }
    $error = $commError ?? '';

    $in = [
        'commission_type'  => $commType,
        'commission_value' => $commValue,
        'feature_ids'      => $v['feature_ids'],
        'network_only'     => $canNetOnly ? $v['network_only'] : null,
    ];

    if (!$imported) {
        [$details, $detailsError] = sdCarParseDetails($_POST);
        $specs = sdCarParseSpecs($_POST);
        $v     = array_merge($v, $details, $specs);
        if ($error === '' && $detailsError) {
            $error = $detailsError;
        }

        // Photos: the ones kept (unticked "Remove"), the chosen cover first, then new uploads.
        $current = $car['image_list'];
        $remove  = array_map('intval', (array) ($_POST['remove_photo'] ?? []));
        $kept    = [];
        foreach ($current as $i => $url) {
            if (!in_array($i, $remove, true)) {
                $kept[$i] = $url;
            }
        }
        $cover = (int) ($_POST['cover'] ?? 0);
        if (isset($kept[$cover])) {
            $kept = [$cover => $kept[$cover]] + $kept;
        }
        $kept = array_values($kept);
        $v['image_urls'] = $kept;

        $newUrls = [];
        if ($error === '') {
            [$newUrls, $uploadError] = sdCarSaveUploads($_FILES['images'] ?? [], count($kept));
            if ($uploadError) {
                $error = $uploadError . ' Nothing was saved: please choose the photos again.';
            }
        }
        $in['details'] = $details;
        $in['specs']   = $specs;
        $in['images']  = array_merge($kept, $newUrls);
    }

    if ($error === '') {
        [$ok, $msg] = sdCarSaveEdit($car, $in, $userId);
        if ($ok) {
            $_SESSION['flash_ok'] = $msg;
            redirect($carsPath);
        }
        $error = $msg;
    }
}

// ── What the page needs ──────────────────────────────────────
$opts = sdCarFieldOptions();
[$popularFeatures, $featuresByCategory] = sdCarFeatureCatalogue();
$selectedIds = $v['feature_ids'];
$title       = trim("{$car['year']} {$car['make']} {$car['model']}");
$rand        = static fn($n): string => 'R ' . number_format((float) $n, 0, '.', ' ');
$gross       = sdCommissionGross($v['commission_type'], $v['commission_value'], $v['price']);
$commPreview = (float) $v['commission_value'] > 0
    ? $rand($gross) . ($v['commission_type'] === 'percentage' ? ' (' . (float) $v['commission_value'] . '% of ' . $rand($v['price']) . ')' : '')
    : '';

// Open broker leads keep their commission (0032): say so where the commission is changed.
$openLeads = $pdo->prepare("SELECT COUNT(*) FROM leads WHERE car_id = ? AND broker_id IS NOT NULL AND status NOT IN ('closed', 'lost')");
$openLeads->execute([$carId]);
$openLeads = (int) $openLeads->fetchColumn();
$onDesks = $pdo->prepare("SELECT COUNT(*) FROM broker_inventory WHERE car_id = ?");
$onDesks->execute([$carId]);
$onDesks = (int) $onDesks->fetchColumn();

$commNotes = [];
if ($openLeads > 0) {
    $commNotes[] = sdLeadCommissionReady()
        ? $openLeads . ' open lead' . ($openLeads === 1 ? '' : 's') . ' on this car keep' . ($openLeads === 1 ? 's' : '') . ' the commission from when the buyer enquired. A change here applies to new enquiries.'
        : 'This car has ' . $openLeads . ' open broker lead' . ($openLeads === 1 ? '' : 's') . '. Until SalesDesk finishes a database update, closing a lead pays the commission set on the car at the time.';
}
if ($onDesks > 0) {
    $commNotes[] = 'The ' . $onDesks . ' broker' . ($onDesks === 1 ? '' : 's') . ' with this car on their desk ' . ($onDesks === 1 ? 'is' : 'are') . ' told when the commission changes.';
}

$pageTitle   = 'Edit car';
$pageStyles  = ['/assets/css/car-upload.css', '/assets/css/car-edit.css'];
$pageScripts = ['/assets/js/car-upload.js'];

ob_start();
?>
<div class="wz ce">

<?= sdUiPageHeader('Edit *car*', $title . ' · ' . ucfirst((string) $car['status']), '', $carsPath, 'Cars') ?>

<?php if ($error !== ''): ?>
<div class="alert alert-error wz-alert" role="alert">
  <i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i>
  <?= htmlspecialchars($error) ?>
</div>
<?php endif; ?>

<?php if ($sold): ?>
<div class="alert alert-info wz-alert">
  <i class="fa-solid fa-circle-info alert-icon" aria-hidden="true"></i>
  <div>This car was marked as sold<?= !empty($car['sold_at']) ? ' on ' . htmlspecialchars(date('j M Y', strtotime($car['sold_at']))) : '' ?>, so it can’t be edited.</div>
</div>
<?= sdUiButton('Back to cars', $carsPath, 'secondary', 'fa-solid fa-arrow-left') ?>

<?php else: ?>

<?php if ($hold !== ''): ?>
<div class="alert alert-warn wz-alert">
  <i class="fa-solid fa-lock alert-icon" aria-hidden="true"></i>
  <div>SalesDesk has put this listing on hold: “<?= htmlspecialchars($hold) ?>”. You can still edit it; saving doesn’t release the hold.</div>
</div>
<?php endif; ?>

<?php if ($imported): ?>
<div class="alert alert-info wz-alert">
  <i class="fa-solid fa-arrows-rotate alert-icon" aria-hidden="true"></i>
  <div>This car comes from <?= htmlspecialchars($source) ?>. Its price, details and photos update from there at each refresh,
    so make those changes at the source. Here you can change the commission and features<?= $canNetOnly ? ', and make it network-only' : '' ?>.
    Refreshes never change the commission.</div>
</div>
<?php endif; ?>

<form method="POST" enctype="multipart/form-data" id="carEditForm" class="ce-form" data-car-price="<?= (float) $v['price'] ?>">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
  <input type="hidden" name="car_id" value="<?= (int) $carId ?>">

  <section class="wz-card ce-card" aria-labelledby="ce-details">
    <h2 class="ce-card__title" id="ce-details">Details</h2>
    <?php if ($imported): ?>
    <div class="ce-readonly">
      <?= sdUiReadonly('Vehicle', $title . ($v['variant'] !== '' ? ' ' . $v['variant'] : '')) ?>
      <?= sdUiReadonly('Asking price', $rand($v['price'])) ?>
      <?= sdUiReadonly('Mileage', $v['mileage'] !== null ? number_format((float) $v['mileage'], 0, '.', ' ') . ' km' : '—') ?>
      <?= sdUiReadonly('Condition', ucfirst((string) $v['condition'])) ?>
      <?= sdUiReadonly('Colour', $v['colour'] !== '' ? $v['colour'] : '—') ?>
      <?= sdUiReadonly('Transmission', $v['transmission'] !== '' ? $v['transmission'] : '—') ?>
    </div>
    <?php else: ?>
    <?php require __DIR__ . '/../../views/partials/cars/fields-details.php'; ?>
    <?php endif; ?>
  </section>

  <section class="wz-card ce-card" aria-labelledby="ce-commission">
    <h2 class="ce-card__title" id="ce-commission">Broker commission</h2>
    <?php foreach ($commNotes as $note): ?>
    <p class="ce-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> <?= htmlspecialchars($note) ?></p>
    <?php endforeach; ?>
    <?php require __DIR__ . '/../../views/partials/cars/fields-commission.php'; ?>
  </section>

  <section class="wz-card ce-card" aria-labelledby="ce-photos">
    <h2 class="ce-card__title" id="ce-photos">Photos</h2>
    <?php $maxImages = getPlatformConfigInt('max_images_per_car', 10); ?>
    <?php if ($v['image_urls']): ?>
    <?php if (!$imported): ?>
    <p class="ce-hint">Pick the cover photo, and tick any you want to remove. Changes happen when you save.</p>
    <?php endif; ?>
    <ul class="ce-photos">
      <?php foreach ($v['image_urls'] as $i => $url): ?>
      <li class="ce-photo">
        <img src="<?= htmlspecialchars($url) ?>" alt="Photo <?= $i + 1 ?>" loading="lazy">
        <?php if ($imported): ?>
          <?php if ($i === 0): ?><span class="wz-photo__cover">Cover</span><?php endif; ?>
        <?php else: ?>
        <div class="ce-photo__actions">
          <label class="ce-photo__opt">
            <input type="radio" name="cover" value="<?= $i ?>" <?= $i === 0 ? 'checked' : '' ?>> Cover
          </label>
          <label class="ce-photo__opt ce-photo__opt--remove">
            <input type="checkbox" name="remove_photo[]" value="<?= $i ?>"> Remove
          </label>
        </div>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php elseif ($imported): ?>
    <p class="ce-hint">No photos have come through from <?= htmlspecialchars($source) ?> yet.</p>
    <?php endif; ?>

    <?php if (!$imported): ?>
    <label class="wz-drop" for="images">
      <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
      <span class="wz-drop__title" data-file-label>Add photos</span>
      <span class="wz-drop__hint">Up to <?= (int) $maxImages ?> photos in all · JPG, PNG or WebP, up to 2 MB each</span>
      <input class="sr-only" type="file" id="images" name="images[]" accept="image/jpeg,image/png,image/webp" multiple data-file-input>
    </label>
    <?php endif; ?>
  </section>

  <?php if (!$imported): ?>
  <section class="wz-card ce-card" aria-labelledby="ce-specs">
    <details class="ce-more">
      <summary><h2 class="ce-card__title" id="ce-specs">Specs and condition</h2>
        <span class="ce-more__hint">Optional</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="ce-more__body">
        <?php require __DIR__ . '/../../views/partials/cars/fields-specs.php'; ?>
      </div>
    </details>
  </section>
  <?php endif; ?>

  <section class="wz-card ce-card" aria-labelledby="ce-features">
    <h2 class="ce-card__title" id="ce-features">Features</h2>
    <?php require __DIR__ . '/../../views/partials/cars/fields-features.php'; ?>
  </section>

</form>

<?= sdUiActionBar(
    sdUiButton('Cancel', $carsPath, 'secondary')
    . '<button class="ui-btn ui-btn--primary" type="submit" form="carEditForm"><i class="fa-solid fa-check" aria-hidden="true"></i><span>Save changes</span></button>'
) ?>

<?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
