<?php
/**
 * SalesDesk — Car Upload Wizard.
 * T3 owns this file. Also used by exec portal (sets uploaded_by_exec_id).
 *
 * CHANGES (this pass — feature completion + sanity-check fixes):
 *   FEAT-1  Wired up car_features / car_feature_links (migration 0009) —
 *           these tables have existed since 0009 with ZERO UI touching
 *           them. New Step 4 ("Features") lets the dealer tick which
 *           features the car has; publish() now writes the corresponding
 *           car_feature_links rows inside the same transaction as the car.
 *   FEAT-2  Added every migration-0010 field that had no UI at all:
 *           variant, VIN, mm_code (Step 1); engine/drivetrain detail,
 *           doors/seats/interior colour, ownership/service history,
 *           warranty + service plan expiry, VAT treatment (new Step 2,
 *           "Specs & Condition"). None of these existed anywhere in the
 *           wizard before, despite the columns existing since 0010.
 *   BUG-WZ-08  Publish had NO error handling around the INSERT at all.
 *           A duplicate VIN (unique per dealer_id+vin since migration
 *           0011) would throw an uncaught PDOException and crash the
 *           page. Wrapped the whole publish in a transaction with
 *           try/catch — on a duplicate-key error the dealer sees a
 *           friendly message and lands back on the review step with
 *           everything they entered still intact, instead of a blank
 *           fatal-error page.
 *   BUG-WZ-09  Image cap read `defined('MAX_CAR_IMAGES') ? MAX_CAR_IMAGES
 *           : 10` — a constant that, as far as this file's own requires
 *           show, is never actually defined anywhere, so it silently fell
 *           back to a hardcoded 10 every time. Meanwhile CsvImporter
 *           (built separately) correctly reads the real admin-editable
 *           platform_config.max_images_per_car value. The two entry
 *           points could silently disagree if an admin ever changed that
 *           config. Now both read the same source of truth via
 *           getPlatformConfigInt('max_images_per_car', 10).
 *   BUG-WZ-10  VIN and mm_code now insert as NULL when left blank, not
 *           '' — multiple blank-string VINs across different cars for
 *           the same dealer would otherwise collide against the
 *           (dealer_id, vin) unique constraint added in migration 0011
 *           (MySQL does not exempt empty strings from a unique index the
 *           way it exempts true NULLs).
 *
 * Task d2: 6-step wizard (was 4 — Specs & Condition and Features are new)
 *   Step 1: Details — make/model/variant/year/price/mileage/condition/
 *           body/colour/transmission/fuel/drivetrain/vin/mm_code/description
 *   Step 2: Specs & Condition — engine detail, doors/seats/interior colour,
 *           ownership/service history, warranty + service plan, VAT treatment
 *   Step 3: Images (up to platform_config.max_images_per_car, max 2MB each, UUID filenames)
 *   Step 4: Features — ticks against the car_features catalogue (migration 0009)
 *   Step 5: Commission — Fixed (R) or Percentage with live preview
 *   Step 6: Review + publish
 *
 * Called by:
 *   app/dealer/car-upload.php   → uploaded_by_exec_id = NULL
 *   app/exec/car-upload.php     → requires exec guard, sets uploaded_by_exec_id = se.id
 *
 * Role detection: if $_SESSION['user_role'] === 'sales_exec', loads exec mode.
 *
 * ── PRIOR BUG FIXES (kept for audit trail — all still in effect) ──
 *
 * BUG FIXES (2025-05-11):
 *   BUG-WZ-01: Step 2 "Back" button was a nested <form> inside the file-upload
 *              <form> — invalid HTML; browsers discard the inner form entirely,
 *              so clicking Back submitted the outer upload form with no action
 *              field, nothing matched, and the page reloaded at step 2 with the
 *              session unchanged. Fixed by pulling the Back action out into a
 *              standalone form rendered before (not inside) the upload form, and
 *              using JS to submit it — or simply by restructuring the layout so
 *              Back is outside the enctype="multipart/form-data" form entirely.
 *              (Now Step 3 — the image step — but the fix and its reasoning
 *              carry forward unchanged; every new step below follows the same
 *              standalone-top-level-form rule from the outset.)
 *
 *   BUG-WZ-02: Same nested-form problem existed in the 10-image-cap branch of
 *              step 2 (the "Continue" form was also nested). Fixed same way.
 *
 *   BUG-WZ-03: After publish, the flash message was built from $wz references
 *              AFTER unset($_SESSION['car_wz']), leaving $wz as a dangling
 *              reference and producing an empty flash string. Fixed by
 *              capturing the display string before unsetting the session key.
 *
 *   BUG-WZ-04: array_push($params) with no second argument (near the car SELECT)
 *              was a no-op left in by mistake. Removed.
 *
 * BUG FIXES (2025-05-11 round 2):
 *   BUG-WZ-05: Step 3 "Back" button was again a nested <form> inside #commForm.
 *              When a browser's HTML parser encounters a <form> inside a <form>,
 *              it implicitly closes the outer form at that point. Fixed by
 *              closing #commForm before the action row and making the Continue
 *              button its own submit form, mirroring the pattern used to fix
 *              step 2 in BUG-WZ-01. (Now Step 5.)
 *
 *   BUG-WZ-07: $commPreview was always blank on the step 4 review page because
 *              the guard was `$wz['commission_value'] > 0` and commission_value
 *              is stored as a float after step 3 saves it, but on first render
 *              of step 4 it comes straight from the session which holds a float.
 *              The real failure mode: if commission_value was saved as the string
 *              '' (the session default), PHP evaluates '' > 0 as false. Fixed by
 *              casting to float explicitly before the comparison so both the empty
 *              string default and a genuine zero are handled consistently.
 *              (Now Step 6.)
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/car_listing.php';   // shared car form: lists, parsing, photos (edit-car)

applyCachePolicy('auth');
requireLogin();

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];
$role   = $_SESSION['user_role'] ?? '';

// ── Role branching ────────────────────────────────────────────
$isExec = ($role === 'sales_exec');
// UX phase 2: each role stays on its own address between steps (the exec nav highlights correctly).
$wzPath = $isExec ? '/app/exec/car-upload' : '/app/dealer/car-upload';

if ($isExec) {
    require_once '../../includes/exec_guard.php';
    $exec     = requireExecVerified();
    $dealerId = (int) $exec['dealer_id'];
    $execId   = (int) $exec['id'];
} else {
    // 0015: principal, or admin in a dealer workspace
    require_once '../../includes/dealer_context.php';
    $ws = requireDealerWorkspace();
    $dealerStmt = $pdo->prepare("
        SELECT id AS dealer_id, company_name FROM dealers WHERE id = ? AND is_active = 1
    ");
    $dealerStmt->execute([$ws['dealer_id']]);
    $dealerRow = $dealerStmt->fetch();
    if (!$dealerRow) redirect('/app/dealer/dashboard');
    $dealerId = (int) $dealerRow['dealer_id'];
    $execId   = null;
}

// ── Wizard session state ──────────────────────────────────────
// 0015: an admin can switch dealership mid-wizard — a half-finished car
// must never be saved to a different dealership than it was started for.
if (!empty($_SESSION['car_wz']) && ($_SESSION['car_wz']['_dealer_id'] ?? $dealerId) !== $dealerId) {
    unset($_SESSION['car_wz']);
}
if (empty($_SESSION['car_wz'])) {
    $_SESSION['car_wz'] = [
        'step'             => 1,

        // Step 1 — identity + details
        'make'             => '',
        'model'            => '',
        'variant'          => '',
        'vin'              => '',
        'mm_code'          => '',
        'year'             => '',
        'price'            => '',
        'mileage'          => '',
        'condition'        => 'used',
        'body_type'        => '',
        'colour'           => '',
        'transmission'     => '',
        'fuel_type'        => '',
        'drivetrain'       => '',
        'description'      => '',

        // Step 2 — specs & condition (FEAT-2)
        'engine_capacity_cc'       => null,
        'cylinders'                => null,
        'induction'                => null,
        'power_kw'                 => null,
        'torque_nm'                => null,
        'gears'                    => null,
        'fuel_consumption_l100km'  => null,
        'co2_emissions_gkm'        => null,
        'doors'                    => null,
        'seats'                    => null,
        'interior_colour'          => '',
        'previous_owners'          => null,
        'service_history'          => 'unknown',
        'has_service_book'         => 0,
        'is_written_off'           => 0,
        'warranty_type'            => 'none',
        'warranty_expiry_date'     => '',
        'warranty_expiry_km'       => null,
        'service_plan_expiry_date' => '',
        'service_plan_expiry_km'   => null,
        'vat_inclusive'            => 1,

        // Step 3 — images
        'image_urls'       => [],

        // Step 4 — features (FEAT-1)
        'feature_ids'      => [],

        // Step 5 — commission
        'commission_type'  => 'fixed',
        'commission_value' => '',
    ];
}
$_SESSION['car_wz']['_dealer_id'] = $dealerId;   // 0015
$wz   = &$_SESSION['car_wz'];
$step = (int) ($wz['step'] ?? 1);

// Plans 3b: a dealership over its business plan's dealership limit can't
// publish NEW cars until the business upgrades or detaches a dealership.
require_once __DIR__ . '/../../includes/plan_grace.php';
$listingsPaused = sdDealerListingsPaused($dealerId);

// Plans 4a: a principal (or the business owner) on a Pro / Enterprise
// business can publish a car straight away as network-only.
require_once __DIR__ . '/../../includes/vip_network.php';
require_once __DIR__ . '/../../includes/org_membership.php';
$canNetOnly = false;
if ($execId === null && sdVipReady() && isset($ws)) {
    $netOrgId   = (int) Database::getInstance()->query('SELECT COALESCE(organization_id, 0) FROM dealers WHERE id = ' . (int) $dealerId)->fetchColumn();
    $canNetOnly = $netOrgId && sdOrgVipActive($netOrgId) && sdCanManageNetwork($ws, $netOrgId);
}
$csrf = generateCSRFToken();

// ── Handle reset ──────────────────────────────────────────────
if (isset($_GET['reset'])) {
    unset($_SESSION['car_wz']);
    redirect($wzPath);
}

// ── Handle POST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';

    // ── Step 1: vehicle details ───────────────────────────────
    if ($action === 'step1') {
        // edit-car: parsing and checks shared with Edit car (includes/car_listing.php).
        [$details, $detailsError] = sdCarParseDetails($_POST);
        foreach ($details as $k => $val) {
            $wz[$k] = $val;
        }
        if ($detailsError) {
            $error = $detailsError;
        } else {
            $wz['step'] = 2;
            redirect($wzPath);
        }
    }

    // ── Step 2: specs & condition (NEW — FEAT-2) ───────────────
    if ($action === 'step2') {
        foreach (sdCarParseSpecs($_POST) as $k => $val) {
            $wz[$k] = $val;
        }
        $wz['step'] = 3;
        redirect($wzPath);
    }

    // ── Step 3: image upload (was step2) ───────────────────────
    if ($action === 'step3') {
        // edit-car: the same photo checks as Edit car (platform photo limit, 2 MB, JPG/PNG/WebP).
        [$newUrls, $uploadError] = sdCarSaveUploads($_FILES['images'] ?? [], count($wz['image_urls'] ?? []));
        $wz['image_urls'] = array_merge($wz['image_urls'] ?? [], $newUrls);

        // UX phase 2: "Upload" (stay=1) keeps the dealer on this step to check, remove or add photos.
        if (!$uploadError && !empty($_POST['stay'])) {
            redirect($wzPath);
        }
        if (!$uploadError) {
            $wz['step'] = 4;
            redirect($wzPath);
        }
        $error = $uploadError;
    }

    // ── Step 3: remove an image (was step2_remove) ─────────────
    if ($action === 'step3_remove') {
        $removeIdx = (int) ($_POST['remove_idx'] ?? -1);
        if (isset($wz['image_urls'][$removeIdx])) {
            array_splice($wz['image_urls'], $removeIdx, 1);
        }
        redirect($wzPath);
    }

    // ── Step 4: features (NEW — FEAT-1) ────────────────────────
    if ($action === 'step4') {
        // Never trust raw POST ids: checked against the real catalogue.
        $wz['feature_ids'] = sdCarValidFeatureIds((array) ($_POST['features'] ?? []));
        $wz['step'] = 5;
        redirect($wzPath);
    }

    // ── Step 5: commission (was step3) ─────────────────────────
    if ($action === 'step5') {
        [$commType, $commValue, $commError] = sdCarParseCommission($_POST);
        if ($commError) {
            $error = $commError;
        } else {
            $wz['commission_type']  = $commType;
            $wz['commission_value'] = $commValue;
            $wz['network_only']     = $canNetOnly && !empty($_POST['network_only']) ? 1 : 0;   // 4a
            $wz['step'] = 6;
            redirect($wzPath);
        }
    }

    // ── Publish ───────────────────────────────────────────────
    if ($action === 'publish' && $listingsPaused) {
        $error  = 'New listings are paused for this dealership: its business has more dealerships than its plan allows. Your draft is kept — publish it once the business upgrades or the dealership is detached.';
        $action = '';   // stay on the review step with the draft untouched
    }
    if ($action === 'publish') {
        // Cover photo selection — move chosen image to index 0 before INSERT.
        $coverIdx = (int) ($_POST['cover_idx'] ?? 0);
        if ($coverIdx > 0 && isset($wz['image_urls'][$coverIdx])) {
            $cover = array_splice($wz['image_urls'], $coverIdx, 1);
            array_unshift($wz['image_urls'], $cover[0]);
        }

        // BUG-WZ-03 FIX (carried forward): capture display values from $wz
        // BEFORE unsetting $_SESSION['car_wz'], since $wz becomes a
        // dangling reference afterward and reads back empty.
        $flashMake  = $wz['make'];
        $flashModel = $wz['model'];
        $flashYear  = $wz['year'];

        // UX phase 3 fix: lowercase BEFORE stripping, or every capital letter was dropped
        // ("2022 Toyota Corolla" became "2022-oyota-orolla"). Existing cars keep their slugs.
        $baseSlug = preg_replace(
            '/[^a-z0-9]+/', '-',
            strtolower("{$wz['year']}-{$wz['make']}-{$wz['model']}" .
            ($wz['colour'] ? "-{$wz['colour']}" : ''))
        );
        $baseSlug = trim(substr($baseSlug, 0, 90), '-');
        $slug     = $baseSlug;
        $suffix   = 2;
        while (true) {
            $check = $pdo->prepare("SELECT id FROM cars WHERE dealer_id = ? AND slug = ?");
            $check->execute([$dealerId, $slug]);
            if (!$check->fetch()) break;
            $slug = $baseSlug . '-' . $suffix++;
        }

        $uuid = generateUuidV4();

        /*
         * BUG-WZ-08 fix: everything from here down previously had no
         * error handling at all. A duplicate VIN (unique per
         * dealer_id+vin since migration 0011) — e.g. the dealer fat-
         * fingering the same VIN twice, or a data-entry mistake copying
         * an existing listing — would throw an uncaught PDOException and
         * crash with a raw fatal-error page, silently losing everything
         * the dealer had entered across all six steps.
         *
         * Now: the car insert and its feature links are one transaction.
         * On any failure we roll back, show a friendly message, and stay
         * on the review step (step 6) with the session state untouched
         * so the dealer can just fix the VIN and hit publish again.
         */
        try {
            $pdo->beginTransaction();

            $pdo->prepare("
                INSERT INTO cars
                    (uuid, dealer_id, uploaded_by_exec_id, slug, make, model, variant, year, price,
                     mileage, condition_type, body_type, colour, transmission, fuel_type,
                     drivetrain, description, vin, mm_code,
                     engine_capacity_cc, cylinders, induction, power_kw, torque_nm, gears,
                     fuel_consumption_l100km, co2_emissions_gkm,
                     previous_owners, service_history, has_service_book, is_written_off,
                     interior_colour, doors, seats,
                     warranty_type, warranty_expiry_date, warranty_expiry_km,
                     service_plan_expiry_date, service_plan_expiry_km, vat_inclusive,
                     commission_type, commission_value,
                     image_urls, status, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                        ?, ?, ?, ?, ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?,
                        ?, ?, ?, ?, ?, ?,
                        ?, ?,
                        ?, 'active', NOW(), NOW())
            ")->execute([
                $uuid, $dealerId, $execId, $slug,
                $wz['make'], $wz['model'], $wz['variant'] ?: null, (int)$wz['year'], (float)$wz['price'],
                $wz['mileage'], $wz['condition'], $wz['body_type'] ?: null,
                $wz['colour'] ?: null, $wz['transmission'] ?: null,
                $wz['fuel_type'] ?: null, $wz['drivetrain'] ?: null,
                $wz['description'] ?: null,
                // BUG-WZ-10 fix: VIN/mm_code become NULL when blank rather than ''.
                $wz['vin'] ?: null, $wz['mm_code'] ?: null,

                $wz['engine_capacity_cc'], $wz['cylinders'], $wz['induction'], $wz['power_kw'],
                $wz['torque_nm'], $wz['gears'], $wz['fuel_consumption_l100km'], $wz['co2_emissions_gkm'],

                $wz['previous_owners'], $wz['service_history'], $wz['has_service_book'], $wz['is_written_off'],
                $wz['interior_colour'] ?: null, $wz['doors'], $wz['seats'],

                $wz['warranty_type'], $wz['warranty_expiry_date'] ?: null, $wz['warranty_expiry_km'],
                $wz['service_plan_expiry_date'] ?: null, $wz['service_plan_expiry_km'], $wz['vat_inclusive'],

                $wz['commission_type'], (float)$wz['commission_value'],

                json_encode($wz['image_urls']),
            ]);

            $carId = (int) $pdo->lastInsertId();

            // FEAT-1: write the selected features into car_feature_links —
            // this table has existed since migration 0009 with no UI ever
            // populating it until now.
            if (!empty($wz['feature_ids'])) {
                $linkStmt = $pdo->prepare("
                    INSERT INTO car_feature_links (car_id, feature_id) VALUES (?, ?)
                ");
                foreach ($wz['feature_ids'] as $featureId) {
                    $linkStmt->execute([$carId, (int) $featureId]);
                }
            }

            $pdo->commit();

        } catch (PDOException $e) {
            $pdo->rollBack();
            // SQLSTATE 23000 = integrity constraint violation — covers both
            // the dealer_id+vin unique key and the dealer_id+slug one.
            if ($e->getCode() === '23000') {
                $error = 'A car with this VIN already exists in your inventory. Please check the VIN and try again.';
            } else {
                error_log('[SalesDesk car-upload] publish failed: ' . $e->getMessage());
                $error = 'Something went wrong publishing this listing. Please try again.';
            }
            $wz['step'] = 6;
            $step       = 6; // no redirect on this path, so update the local render variable directly
        }

        // Only clear the wizard and redirect away on genuine success —
        // on failure, $error is set above and execution falls through to
        // the normal render path below, landing back on step 6.
        if (!isset($error)) {
            if (!empty($wz['network_only']) && $canNetOnly) {   // 4a
                sdSetCarsNetworkOnly($dealerId, [$carId], [$carId], (int) $_SESSION['user_id']);
            }
            unset($_SESSION['car_wz']);
            $_SESSION['flash_ok'] = "{$flashYear} {$flashMake} {$flashModel} listed successfully.";
            redirect($isExec ? '/app/exec/inventory' : '/app/dealer/inventory');
        }
    }

    // ── Back navigation ───────────────────────────────────────
    if ($action === 'back') {
        $wz['step'] = max(1, $step - 1);
        redirect($wzPath);
    }
}

// ── Lists for dropdowns and the features catalogue (edit-car: shared with Edit car) ──
$opts                  = sdCarFieldOptions();
$serviceHistoryOptions = $opts['service_history'];
$warrantyTypeOptions   = $opts['warranty_type'];
[$popularFeatures, $featuresByCategory, $featureRows] = sdCarFeatureCatalogue();

require_once __DIR__ . '/../../includes/ui.php';   // UX phase 2: shared components

$stepLabels = ['Details', 'Specs', 'Photos', 'Features', 'Commission', 'Review'];
$stepTitles = ['Vehicle *details*', 'Specs and *condition*', 'Vehicle *photos*', 'Vehicle *features*', 'Broker *commission*', 'Review and *publish*'];
$pageTitle  = 'List a car';
$carsPath   = $isExec ? '/app/exec/inventory' : '/app/dealer/inventory';

// Commission preview calc (for step 5 / review)
// BUG-WZ-07 FIX (carried forward): cast both values to float before
// comparison — the session initialises commission_value as '' (empty
// string); PHP evaluates '' > 0 as false, so $commPreview stayed blank on
// the review page even after the user had entered a valid value.
$commPreview = '';
if ((float)$wz['price'] > 0 && (float)$wz['commission_value'] > 0) {
    if ($wz['commission_type'] === 'fixed') {
        $commPreview = 'R ' . number_format((float)$wz['commission_value'], 0, '.', ' ');
    } else {
        $commPreview = 'R ' . number_format((float)$wz['price'] * (float)$wz['commission_value'] / 100, 0, '.', ' ')
            . ' (' . (float)$wz['commission_value'] . '% of R ' . number_format((float)$wz['price'], 0, '.', ' ') . ')';
    }
}

// Selected feature names/categories for the review step.
$selectedFeatures = [];
if (!empty($wz['feature_ids'])) {
    $selectedFeatures = array_values(array_filter(
        $featureRows,
        static fn($f) => in_array((int) $f['id'], array_map('intval', $wz['feature_ids']), true)
    ));
}
$selectedIds = array_map('intval', $wz['feature_ids'] ?? []);

// Back: its own small form (never nested in a step's form — BUG-WZ-01/05). Continue buttons point at
// their step's form with the form="" attribute, so no script is needed to submit it.
$backForm = static fn(string $label = 'Back'): string =>
    '<form method="POST" class="wz-back"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '">'
    . '<input type="hidden" name="action" value="back">'
    . '<button class="ui-btn ui-btn--secondary" type="submit"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i><span>' . htmlspecialchars($label) . '</span></button></form>';
$continue = static fn(string $formId, string $label): string =>
    '<button class="ui-btn ui-btn--primary" type="submit" form="' . htmlspecialchars($formId) . '"><span>' . htmlspecialchars($label) . '</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>';
$v = $wz;   // the field partials read $v

$pageStyles  = ['/assets/css/car-upload.css'];
$pageScripts = ['/assets/js/car-upload.js'];

ob_start();
?>
<div class="wz">

  <header class="wz-head">
    <a class="ui-back" href="<?= $carsPath ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Cars</a>
    <p class="wz-head__step">Step <?= $step ?> of <?= count($stepLabels) ?> · <?= $stepLabels[$step - 1] ?></p>
    <h1 class="ui-title"><?= sdUiTitleText($stepTitles[$step - 1]) ?></h1>
    <ol class="wz-progress" aria-label="Progress">
      <?php foreach ($stepLabels as $i => $label): $n = $i + 1; ?>
      <li class="wz-progress__step<?= $n < $step ? ' is-done' : ($n === $step ? ' is-current' : '') ?>"<?= $n === $step ? ' aria-current="step"' : '' ?>>
        <span class="wz-progress__bar" aria-hidden="true"></span><span class="wz-progress__label"><?= $label ?></span>
      </li>
      <?php endforeach; ?>
    </ol>
  </header>

  <?php if (!empty($error)): ?>
  <div class="alert alert-error wz-alert" role="alert">
    <i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i>
    <?= htmlspecialchars($error) ?>
  </div>
  <?php endif; ?>

  <?php if ($listingsPaused && empty($error)): ?>
  <div class="alert alert-warn wz-alert">
    <i class="fa-solid fa-pause alert-icon" aria-hidden="true"></i>
    <div>New listings are paused for this dealership: its business is over its plan’s dealership limit. You can still prepare a car,
      but it can’t be published until the business upgrades. Existing cars stay live.</div>
  </div>
  <?php endif; ?>

<?php if ($step === 1): ?>
  <section class="wz-card">
    <form method="POST" id="step1Form">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="step1">

      <?php require __DIR__ . '/../../views/partials/cars/fields-details.php'; ?>
    </form>
  </section>
  <?= sdUiActionBar($continue('step1Form', 'Continue')) ?>

<?php elseif ($step === 2): ?>
  <section class="wz-card">
    <p class="wz-intro">Every field here is optional: fill in what you know. More detail means better search results and more
      buyer confidence, but nothing here blocks publishing.</p>
    <form method="POST" id="specsForm">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="step2">

      <?php require __DIR__ . '/../../views/partials/cars/fields-specs.php'; ?>
    </form>
  </section>
  <?= sdUiActionBar($backForm() . $continue('specsForm', 'Continue')) ?>

<?php elseif ($step === 3):
  $imageCount = count($wz['image_urls']);
  $maxImagesConfig = getPlatformConfigInt('max_images_per_car', 10); ?>
  <section class="wz-card">
    <p class="wz-intro">Add up to <?= (int) $maxImagesConfig ?> photos (JPG, PNG or WebP, up to 2 MB each). The first photo is the
      cover; you can change it on the last step. No photos yet? Continue and add them later.</p>

    <?php if ($imageCount): ?>
    <ul class="wz-photos">
      <?php foreach ($wz['image_urls'] as $idx => $url): ?>
      <li class="wz-photo">
        <img src="<?= htmlspecialchars($url) ?>" alt="Photo <?= $idx + 1 ?>">
        <?php if ($idx === 0): ?><span class="wz-photo__cover">Cover</span><?php endif; ?>
        <!-- Each remove button is its own top-level form — no nesting -->
        <form method="POST" class="wz-photo__remove">
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
          <input type="hidden" name="action" value="step3_remove">
          <input type="hidden" name="remove_idx" value="<?= $idx ?>">
          <button type="submit" aria-label="Remove photo <?= $idx + 1 ?>"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </form>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <?php if ($imageCount < $maxImagesConfig): ?>
    <!-- Upload form — standalone; Continue submits it with form="uploadForm" so the multipart enctype is kept.
         With no files chosen it still posts, and the handler moves on (photos can be added later). -->
    <form method="POST" enctype="multipart/form-data" id="uploadForm">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="step3">
      <label class="wz-drop" for="images">
        <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
        <span class="wz-drop__title" data-file-label>Choose photos</span>
        <span class="wz-drop__hint">Tap to pick from your phone or computer · several at once is fine</span>
        <input class="sr-only" type="file" id="images" name="images[]" accept="image/jpeg,image/png,image/webp" multiple data-file-input>
      </label>
      <button class="ui-btn ui-btn--secondary wz-upload" type="submit" name="stay" value="1" data-upload-btn>
        <i class="fa-solid fa-upload" aria-hidden="true"></i><span>Upload</span></button>
    </form>
  </section>
  <?= sdUiActionBar($backForm() . $continue('uploadForm', 'Continue')) ?>
    <?php else: ?>
    <div class="alert alert-info">
      <i class="fa-solid fa-circle-info alert-icon" aria-hidden="true"></i>
      That’s the maximum of <?= (int) $maxImagesConfig ?> photos. Remove one to add another.
    </div>
    <form method="POST" id="photosDoneForm">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="step3">
    </form>
  </section>
  <?= sdUiActionBar($backForm() . $continue('photosDoneForm', 'Continue')) ?>
    <?php endif; ?>

<?php elseif ($step === 4): ?>
  <section class="wz-card">
    <p class="wz-intro">Optional, but listings with features ticked get more buyer interest. Popular ones come first; open a
      category for the full list.</p>
    <form method="POST" id="featuresForm">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="step4">

      <?php require __DIR__ . '/../../views/partials/cars/fields-features.php'; ?>
    </form>
  </section>
  <?= sdUiActionBar($backForm() . $continue('featuresForm', 'Continue')) ?>

<?php elseif ($step === 5): ?>
  <section class="wz-card">
    <p class="wz-intro">How much a broker earns when they sell this car. A competitive commission gets more brokers sharing it.</p>
    <form method="POST" id="commForm" data-car-price="<?= (float) $wz['price'] ?>">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="step5">

      <?php require __DIR__ . '/../../views/partials/cars/fields-commission.php'; ?>
    </form>
  </section>
  <?= sdUiActionBar($backForm() . $continue('commForm', 'Continue')) ?>

<?php elseif ($step === 6):
  $reviewRows = [
      ['Vehicle',         "{$wz['year']} {$wz['make']} {$wz['model']}" . ($wz['variant'] ? " {$wz['variant']}" : '')],
      ['Price',           'R ' . number_format((float)$wz['price'], 0, '.', ' ') . ($wz['vat_inclusive'] ? ' (incl. VAT)' : ' (margin scheme, excl. VAT)')],
      ['Commission',      $commPreview ?: '—'],
      ['Condition',       ucfirst($wz['condition'])],
      ['Mileage',         $wz['mileage'] !== null ? number_format($wz['mileage'], 0, '.', ' ') . ' km' : '—'],
      ['Body type',       $wz['body_type'] ?: '—'],
      ['Colour',          $wz['colour'] ?: '—'],
      ['Transmission',    $wz['transmission'] ?: '—'],
      ['Fuel',            $wz['fuel_type'] ?: '—'],
      ['Drivetrain',      $wz['drivetrain'] ?: '—'],
      ['VIN',             $wz['vin'] ?: '—'],
      ['M&M code',        $wz['mm_code'] ?: '—'],
      ['Engine',          $wz['engine_capacity_cc'] !== null
                              ? number_format($wz['engine_capacity_cc'], 0, '.', ' ') . ' cc'
                                . ($wz['cylinders'] !== null ? ", {$wz['cylinders']}-cyl" : '')
                                . ($wz['power_kw'] !== null ? ", {$wz['power_kw']} kW" : '')
                                . ($wz['torque_nm'] !== null ? ", {$wz['torque_nm']} Nm" : '')
                              : '—'],
      ['Doors / seats',   ($wz['doors'] !== null || $wz['seats'] !== null) ? ($wz['doors'] ?? '—') . ' / ' . ($wz['seats'] ?? '—') : '—'],
      ['Service history', $serviceHistoryOptions[$wz['service_history']] ?? ucfirst($wz['service_history'])],
      ['Written off',     $wz['is_written_off'] ? 'Yes' : 'No'],
      ['Warranty',        $warrantyTypeOptions[$wz['warranty_type']] ?? ucfirst($wz['warranty_type'])],
      ['Features',        count($selectedFeatures) . ' selected'],
      ['Photos',          count($wz['image_urls']) . ' photo' . (count($wz['image_urls']) === 1 ? '' : 's')],
  ];
  // Only what was filled in: blank optional fields would just be a column of dashes to read past.
  $reviewRows = array_filter($reviewRows, static fn($r) => $r[1] !== '—'); ?>
  <section class="wz-card">
    <form method="POST" id="publishForm">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="publish">

      <?php if (!empty($wz['image_urls'])): ?>
      <div class="wz-cover">
        <img src="<?= htmlspecialchars($wz['image_urls'][0]) ?>" alt="Cover photo" data-cover-preview>
        <span class="wz-photo__cover">Cover</span>
      </div>
      <?php if (count($wz['image_urls']) > 1): ?>
      <fieldset class="wz-fieldset">
        <legend class="wz-hint">Tap a photo to make it the cover</legend>
        <div class="wz-thumbs">
          <?php foreach ($wz['image_urls'] as $tidx => $turl): ?>
          <label class="wz-thumb">
            <input class="sr-only" type="radio" name="cover_idx" value="<?= $tidx ?>" <?= $tidx === 0 ? 'checked' : '' ?> data-cover-choice data-src="<?= htmlspecialchars($turl) ?>">
            <img src="<?= htmlspecialchars($turl) ?>" alt="Photo <?= $tidx + 1 ?>">
            <i class="fa-solid fa-star" aria-hidden="true"></i>
          </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <?php else: ?>
      <input type="hidden" name="cover_idx" value="0">
      <?php endif; ?>
      <?php else: ?>
      <input type="hidden" name="cover_idx" value="0">
      <p class="wz-nophoto"><i class="fa-regular fa-image" aria-hidden="true"></i> No photos yet. Cars with photos get far more broker
        interest; you can go back and add some.</p>
      <?php endif; ?>
    </form>

    <dl class="wz-review">
      <?php foreach ($reviewRows as [$label, $val]): ?>
      <div class="wz-review__row"><dt><?= htmlspecialchars($label) ?></dt><dd><?= htmlspecialchars((string) $val) ?></dd></div>
      <?php endforeach; ?>
    </dl>

    <?php if (!empty($selectedFeatures)): ?>
    <h2 class="wz-group">Features</h2>
    <div class="wz-chips wz-chips--static">
      <?php foreach ($selectedFeatures as $f): ?><span class="ui-pill ui-pill--blue"><?= htmlspecialchars($f['name']) ?></span><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($wz['description']): ?>
    <h2 class="wz-group">Description</h2>
    <p class="wz-desc"><?= nl2br(htmlspecialchars($wz['description'])) ?></p>
    <?php endif; ?>
  </section>
  <?= sdUiActionBar($backForm('Edit') . '<button class="ui-btn ui-btn--primary" type="submit" form="publishForm"><i class="fa-solid fa-check" aria-hidden="true"></i><span>Publish listing</span></button>') ?>

<?php endif; ?>

</div>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
