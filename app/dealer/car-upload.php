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
        $wz['make']        = trim($_POST['make']      ?? '');
        $wz['model']       = trim($_POST['model']     ?? '');
        $wz['variant']     = trim($_POST['variant']   ?? '');
        $wz['year']        = (int) ($_POST['year']    ?? date('Y'));
        $wz['price']       = (float) str_replace([',', ' '], '', $_POST['price'] ?? '0');
        $wz['mileage']     = strlen(trim($_POST['mileage'] ?? '')) > 0
                             ? (int) str_replace([',', ' '], '', $_POST['mileage'])
                             : null;
        $wz['condition']   = in_array($_POST['condition'] ?? '', ['new','demo','used'], true)
                             ? $_POST['condition'] : 'used';
        $wz['body_type']    = trim($_POST['body_type']    ?? '');
        $wz['colour']       = trim($_POST['colour']       ?? '');
        $wz['transmission'] = trim($_POST['transmission'] ?? '');
        $wz['fuel_type']    = trim($_POST['fuel_type']    ?? '');
        $wz['drivetrain']   = trim($_POST['drivetrain']   ?? '');
        $wz['description']  = trim($_POST['description']  ?? '');

        // FEAT-2 / BUG-WZ-10: VIN uppercased and length-validated if
        // provided (optional field — only rejected when non-blank AND
        // the wrong length, never required outright).
        $vinInput    = strtoupper(trim($_POST['vin'] ?? ''));
        $mmCodeInput = trim($_POST['mm_code'] ?? '');

        if (!$wz['make'] || !$wz['model'] || !$wz['year'] || $wz['price'] <= 0) {
            $error = 'Please fill in make, model, year, and price.';
        } elseif ($vinInput !== '' && strlen($vinInput) !== 17) {
            $error = 'VIN must be exactly 17 characters if provided.';
        } else {
            $wz['vin']     = $vinInput;
            $wz['mm_code'] = $mmCodeInput;
            $wz['step'] = 2;
            redirect($wzPath);
        }
    }

    // ── Step 2: specs & condition (NEW — FEAT-2) ───────────────
    if ($action === 'step2') {
        $toIntOrNull   = static fn(string $k): ?int   => strlen(trim($_POST[$k] ?? '')) > 0 ? (int) $_POST[$k]   : null;
        $toFloatOrNull = static fn(string $k): ?float => strlen(trim($_POST[$k] ?? '')) > 0 ? (float) $_POST[$k] : null;

        $wz['engine_capacity_cc']      = $toIntOrNull('engine_capacity_cc');
        $wz['cylinders']               = $toIntOrNull('cylinders');
        $wz['induction']               = in_array($_POST['induction'] ?? '', ['na','turbo','twin_turbo','supercharged'], true)
                                          ? $_POST['induction'] : null;
        $wz['power_kw']                = $toIntOrNull('power_kw');
        $wz['torque_nm']                = $toIntOrNull('torque_nm');
        $wz['gears']                    = $toIntOrNull('gears');
        $wz['fuel_consumption_l100km']  = $toFloatOrNull('fuel_consumption_l100km');
        $wz['co2_emissions_gkm']        = $toIntOrNull('co2_emissions_gkm');
        $wz['doors']                    = $toIntOrNull('doors');
        $wz['seats']                    = $toIntOrNull('seats');
        $wz['interior_colour']          = trim($_POST['interior_colour'] ?? '');
        $wz['previous_owners']          = $toIntOrNull('previous_owners');
        $wz['service_history']          = in_array($_POST['service_history'] ?? '', ['full','partial','none','unknown'], true)
                                          ? $_POST['service_history'] : 'unknown';
        $wz['has_service_book']         = !empty($_POST['has_service_book']) ? 1 : 0;
        $wz['is_written_off']           = !empty($_POST['is_written_off']) ? 1 : 0;
        $wz['warranty_type']            = in_array($_POST['warranty_type'] ?? '', ['none','manufacturer','extended','dealer'], true)
                                          ? $_POST['warranty_type'] : 'none';
        $wz['warranty_expiry_date']      = trim($_POST['warranty_expiry_date'] ?? '');
        $wz['warranty_expiry_km']        = $toIntOrNull('warranty_expiry_km');
        $wz['service_plan_expiry_date']  = trim($_POST['service_plan_expiry_date'] ?? '');
        $wz['service_plan_expiry_km']    = $toIntOrNull('service_plan_expiry_km');
        $wz['vat_inclusive']             = !empty($_POST['vat_inclusive']) ? 1 : 0;

        $wz['step'] = 3;
        redirect($wzPath);
    }

    // ── Step 3: image upload (was step2) ───────────────────────
    if ($action === 'step3') {
        // BUG-WZ-09 fix: read the real platform_config value instead of an
        // undefined-by-default constant that silently always fell back to 10.
        $maxImages  = getPlatformConfigInt('max_images_per_car', 10);
        $maxBytes   = defined('MAX_IMAGE_SIZE_BYTES') ? MAX_IMAGE_SIZE_BYTES : 2097152;
        $uploadDir  = (defined('UPLOADS_PATH') ? UPLOADS_PATH : dirname(__DIR__, 2) . '/uploads') . '/cars/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

        $existingUrls = $wz['image_urls'] ?? [];
        $newUrls      = $existingUrls;
        $uploadError  = '';

        if (!empty($_FILES['images']['tmp_name'])) {
            $files = $_FILES['images'];
            if (!is_array($files['tmp_name'])) {
                $files['tmp_name'] = [$files['tmp_name']];
                $files['size']     = [$files['size']];
                $files['error']    = [$files['error']];
                $files['type']     = [$files['type']];
            }
            foreach ($files['tmp_name'] as $idx => $tmp) {
                if ($files['error'][$idx] !== UPLOAD_ERR_OK) continue;
                if (count($newUrls) >= $maxImages) {
                    $uploadError = "Max {$maxImages} images allowed.";
                    break;
                }
                if ($files['size'][$idx] > $maxBytes) {
                    $uploadError = 'Each image must be under 2MB.';
                    continue;
                }
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime  = finfo_file($finfo, $tmp);
                finfo_close($finfo);
                if (!in_array($mime, ['image/jpeg','image/png','image/webp'], true)) {
                    $uploadError = 'Only JPG, PNG, and WebP images are allowed.';
                    continue;
                }
                $ext      = match($mime) {
                    'image/png'  => '.png',
                    'image/webp' => '.webp',
                    default      => '.jpg',
                };
                $filename = generateUuidV4() . $ext;
                if (move_uploaded_file($tmp, $uploadDir . $filename)) {
                    $newUrls[] = '/uploads/cars/' . $filename;
                } else {
                    // UX phase 2: say so instead of dropping the photo silently (e.g. uploads folder not writable).
                    $uploadError = 'A photo couldn’t be saved. Please try again, or contact SalesDesk if it keeps happening.';
                }
            }
        }

        $wz['image_urls'] = $newUrls;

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
        $submittedIds = array_map('intval', (array) ($_POST['features'] ?? []));
        $submittedIds = array_values(array_unique(array_filter($submittedIds, static fn($id) => $id > 0)));

        // Never trust raw POST ids straight into car_feature_links —
        // validate against the real catalogue first. Also keeps the
        // review step (and eventual publish) honest if the catalogue
        // changed between page loads.
        if (!empty($submittedIds)) {
            $placeholders = implode(',', array_fill(0, count($submittedIds), '?'));
            $validStmt = $pdo->prepare("SELECT id FROM car_features WHERE id IN ({$placeholders})");
            $validStmt->execute($submittedIds);
            $wz['feature_ids'] = array_map('intval', $validStmt->fetchAll(PDO::FETCH_COLUMN));
        } else {
            $wz['feature_ids'] = [];
        }

        $wz['step'] = 5;
        redirect($wzPath);
    }

    // ── Step 5: commission (was step3) ─────────────────────────
    if ($action === 'step5') {
        $commType  = in_array($_POST['commission_type'] ?? '', ['fixed','percentage'], true)
                     ? $_POST['commission_type'] : 'fixed';
        $commValue = (float) str_replace([',', ' '], '', $_POST['commission_value'] ?? '0');

        if ($commValue <= 0) {
            $error = 'Please enter a commission value.';
        } elseif ($commType === 'percentage' && $commValue > 30) {
            $error = 'Percentage commission must be 30% or less.';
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

// ── Lists for dropdowns ────────────────────────────────────────
$makes         = ['Acura','Alfa Romeo','Aston Martin','Audi','BAIC','Bentley','BMW','BYD','Cadillac','Changan','Chery','Chevrolet','Chrysler','Citroën','Daihatsu','Datsun','Dodge','Ferrari','Fiat','Ford','Foton','Geely','Genesis','GWM','Haval','Honda','Hyundai','Infiniti','Isuzu','JAC','Jaecoo','Jaguar','Jeep','Jetour','Kia','Lamborghini','Land Rover','LDV','Lexus','Lincoln','Mahindra','Maserati','Mazda','McLaren','Mercedes-Benz','MG','Mini','Mitsubishi','NIO','Nissan','OMODA','Opel','Peugeot','Polestar','Porsche','RAM','Range Rover','Renault','Rivian','Rolls-Royce','SEAT','Skoda','Smart','Ssangyong','Subaru','Suzuki','Tata','Tesla','Toyota','Volkswagen','Volvo','Xpeng','Zeekr'];
$bodyTypes     = ['Sedan','Hatchback','SUV','Bakkie','Coupe','Convertible','Station Wagon','MPV','Minibus','Crossover','Van','Truck'];
$transmissions = ['Automatic','Manual','Semi-Automatic','CVT','DSG'];
$fuelTypes     = ['Petrol','Diesel','Electric','Hybrid','Plug-in Hybrid (PHEV)','Hydrogen','LPG (Autogas)','CNG (Natural Gas)','Flex Fuel (E85/Ethanol)'];
$drivetrains   = ['FWD','RWD','AWD','4WD'];

// FEAT-2: enum-backed dropdown options — kept as PHP arrays here (rather
// than querying the DB) since these mirror fixed ENUM columns, matching
// how condition_type/commission_type are already handled below.
$inductionOptions = [
    ''             => '— Select —',
    'na'           => 'Naturally Aspirated',
    'turbo'        => 'Turbocharged',
    'twin_turbo'   => 'Twin-Turbo',
    'supercharged' => 'Supercharged',
];
$serviceHistoryOptions = [
    'unknown' => 'Unknown',
    'full'    => 'Full service history',
    'partial' => 'Partial service history',
    'none'    => 'No service history',
];
$warrantyTypeOptions = [
    'none'         => 'No warranty',
    'manufacturer' => 'Manufacturer warranty',
    'extended'     => 'Extended warranty',
    'dealer'       => 'Dealer warranty',
];

// FEAT-1: features catalogue, grouped by category for the Step 4 UI.
$featureRows = $pdo->query("
    SELECT id, category, name, slug, is_popular
    FROM car_features
    ORDER BY category, sort_order
")->fetchAll();

$popularFeatures = [];
$featuresByCategory = [];
foreach ($featureRows as $f) {
    if ((int) $f['is_popular'] === 1) {
        $popularFeatures[] = $f;
    }
    $featuresByCategory[$f['category']][] = $f;
}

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
$selectOptions = static function (array $values, string $current, bool $assoc = false): string {
    $out = '';
    foreach ($values as $k => $v) {
        $val = $assoc ? (string) $k : (string) $v;
        $out .= '<option value="' . htmlspecialchars($val) . '"' . ($current === $val ? ' selected' : '') . '>' . htmlspecialchars((string) $v) . '</option>';
    }
    return $out;
};
$num = static fn($v): string => $v !== null && $v !== '' ? htmlspecialchars((string) $v) : '';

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

      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="make">Make <span class="wz-req">required</span></label>
          <select class="finput" id="make" name="make" required>
            <option value="">Choose a make</option>
            <?= $selectOptions($makes, (string) $wz['make']) ?>
            <option value="Other" <?= $wz['make'] === 'Other' ? 'selected' : '' ?>>Other</option>
          </select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="model">Model <span class="wz-req">required</span></label>
          <input class="finput" type="text" id="model" name="model" required maxlength="100" placeholder="e.g. Corolla Cross"
                 value="<?= htmlspecialchars($wz['model']) ?>">
        </div>
      </div>

      <div class="fgroup">
        <label class="flabel" for="variant">Variant or trim <span class="flabel-opt">(optional)</span></label>
        <input class="finput" type="text" id="variant" name="variant" maxlength="150" placeholder="e.g. 1.4T Comfortline DSG"
               value="<?= htmlspecialchars($wz['variant']) ?>">
      </div>

      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="year">Year <span class="wz-req">required</span></label>
          <select class="finput" id="year" name="year" required>
            <option value="">Choose a year</option>
            <?php for ($y = date('Y') + 1; $y >= 1990; $y--): ?>
            <option value="<?= $y ?>" <?= (int)$wz['year'] === $y ? 'selected' : '' ?>><?= $y ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="price">Asking price (R) <span class="wz-req">required</span></label>
          <input class="finput" type="number" id="price" name="price" required min="1000" step="1" inputmode="numeric" placeholder="350000"
                 value="<?= $wz['price'] > 0 ? (int)$wz['price'] : '' ?>">
        </div>
      </div>

      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="mileage">Mileage (km)</label>
          <input class="finput" type="number" id="mileage" name="mileage" min="0" step="1" inputmode="numeric" placeholder="28000"
                 value="<?= $num($wz['mileage']) ?>">
        </div>
        <fieldset class="fgroup wz-fieldset">
          <legend class="flabel">Condition</legend>
          <div class="wz-choices">
            <?php foreach (['used' => 'Used', 'demo' => 'Demo', 'new' => 'New'] as $cond => $condLabel): ?>
            <label class="wz-choice">
              <input class="sr-only" type="radio" name="condition" value="<?= $cond ?>" <?= $wz['condition'] === $cond ? 'checked' : '' ?>>
              <span><?= $condLabel ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </fieldset>
      </div>

      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="body_type">Body type</label>
          <select class="finput" id="body_type" name="body_type">
            <option value="">Choose…</option>
            <?= $selectOptions($bodyTypes, (string) $wz['body_type']) ?>
          </select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="colour">Colour</label>
          <input class="finput" type="text" id="colour" name="colour" maxlength="40" placeholder="e.g. Pearl White"
                 value="<?= htmlspecialchars($wz['colour']) ?>">
        </div>
      </div>

      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="transmission">Transmission</label>
          <select class="finput" id="transmission" name="transmission">
            <option value="">Choose…</option>
            <?= $selectOptions($transmissions, (string) $wz['transmission']) ?>
          </select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="fuel_type">Fuel type</label>
          <select class="finput" id="fuel_type" name="fuel_type">
            <option value="">Choose…</option>
            <?= $selectOptions($fuelTypes, (string) $wz['fuel_type']) ?>
          </select>
        </div>
      </div>

      <div class="fgroup">
        <label class="flabel" for="drivetrain">Drivetrain</label>
        <select class="finput" id="drivetrain" name="drivetrain">
          <option value="">Choose…</option>
          <?= $selectOptions($drivetrains, (string) $wz['drivetrain']) ?>
        </select>
      </div>

      <!-- FEAT-2: VIN + M&M code — identity fields from migration 0010 -->
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="vin">VIN <span class="flabel-opt">(optional, 17 characters)</span></label>
          <input class="finput wz-mono" type="text" id="vin" name="vin" maxlength="17" placeholder="e.g. 1HGCM82633A004352"
                 autocapitalize="characters" value="<?= htmlspecialchars($wz['vin']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="mm_code">M&amp;M code <span class="flabel-opt">(optional)</span></label>
          <input class="finput" type="text" id="mm_code" name="mm_code" maxlength="20" placeholder="TransUnion vehicle code"
                 value="<?= htmlspecialchars($wz['mm_code']) ?>">
        </div>
      </div>

      <div class="fgroup">
        <label class="flabel" for="description">Description <span class="flabel-opt">(optional)</span></label>
        <textarea class="finput" id="description" name="description" maxlength="2000" rows="4"
                  placeholder="Service history, features, condition notes…"><?= htmlspecialchars($wz['description']) ?></textarea>
      </div>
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

      <h2 class="wz-group">Engine and drivetrain</h2>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="engine_capacity_cc">Engine capacity (cc)</label>
          <input class="finput" type="number" id="engine_capacity_cc" name="engine_capacity_cc" min="0" step="1" inputmode="numeric" placeholder="e.g. 1998" value="<?= $num($wz['engine_capacity_cc']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="cylinders">Cylinders</label>
          <input class="finput" type="number" id="cylinders" name="cylinders" min="0" step="1" inputmode="numeric" placeholder="e.g. 4" value="<?= $num($wz['cylinders']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="induction">Induction</label>
          <select class="finput" id="induction" name="induction"><?= $selectOptions($inductionOptions, (string) $wz['induction'], true) ?></select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="power_kw">Power (kW)</label>
          <input class="finput" type="number" id="power_kw" name="power_kw" min="0" step="1" inputmode="numeric" placeholder="e.g. 110" value="<?= $num($wz['power_kw']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="torque_nm">Torque (Nm)</label>
          <input class="finput" type="number" id="torque_nm" name="torque_nm" min="0" step="1" inputmode="numeric" placeholder="e.g. 250" value="<?= $num($wz['torque_nm']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="gears">Gears</label>
          <input class="finput" type="number" id="gears" name="gears" min="0" step="1" inputmode="numeric" placeholder="e.g. 7" value="<?= $num($wz['gears']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="fuel_consumption_l100km">Fuel use (L/100 km)</label>
          <input class="finput" type="number" id="fuel_consumption_l100km" name="fuel_consumption_l100km" min="0" step="0.1" inputmode="decimal" placeholder="e.g. 6.5" value="<?= $num($wz['fuel_consumption_l100km']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="co2_emissions_gkm">CO₂ emissions (g/km)</label>
          <input class="finput" type="number" id="co2_emissions_gkm" name="co2_emissions_gkm" min="0" step="1" inputmode="numeric" placeholder="e.g. 145" value="<?= $num($wz['co2_emissions_gkm']) ?>">
        </div>
      </div>

      <h2 class="wz-group">Interior and ownership</h2>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="doors">Doors</label>
          <input class="finput" type="number" id="doors" name="doors" min="0" max="6" step="1" inputmode="numeric" placeholder="e.g. 5" value="<?= $num($wz['doors']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="seats">Seats</label>
          <input class="finput" type="number" id="seats" name="seats" min="0" max="17" step="1" inputmode="numeric" placeholder="e.g. 5" value="<?= $num($wz['seats']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="interior_colour">Interior colour</label>
          <input class="finput" type="text" id="interior_colour" name="interior_colour" maxlength="40" placeholder="e.g. Black" value="<?= htmlspecialchars($wz['interior_colour']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="previous_owners">Previous owners</label>
          <input class="finput" type="number" id="previous_owners" name="previous_owners" min="0" step="1" inputmode="numeric" placeholder="e.g. 1" value="<?= $num($wz['previous_owners']) ?>">
        </div>
      </div>
      <div class="fgroup">
        <label class="flabel" for="service_history">Service history</label>
        <select class="finput" id="service_history" name="service_history"><?= $selectOptions($serviceHistoryOptions, (string) $wz['service_history'], true) ?></select>
      </div>
      <div class="wz-checks">
        <label class="wz-check"><input type="checkbox" name="has_service_book" value="1" <?= $wz['has_service_book'] ? 'checked' : '' ?>> Full service book present</label>
        <label class="wz-check wz-check--warn"><input type="checkbox" name="is_written_off" value="1" <?= $wz['is_written_off'] ? 'checked' : '' ?>> Insurance write-off or accident-damaged</label>
      </div>

      <h2 class="wz-group">Warranty and service plan</h2>
      <div class="fgroup">
        <label class="flabel" for="warranty_type">Warranty</label>
        <select class="finput" id="warranty_type" name="warranty_type"><?= $selectOptions($warrantyTypeOptions, (string) $wz['warranty_type'], true) ?></select>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="warranty_expiry_date">Warranty ends (date)</label>
          <input class="finput" type="date" id="warranty_expiry_date" name="warranty_expiry_date" value="<?= htmlspecialchars($wz['warranty_expiry_date']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="warranty_expiry_km">Warranty ends (km)</label>
          <input class="finput" type="number" id="warranty_expiry_km" name="warranty_expiry_km" min="0" step="1" inputmode="numeric" placeholder="e.g. 100000" value="<?= $num($wz['warranty_expiry_km']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="service_plan_expiry_date">Service plan ends (date)</label>
          <input class="finput" type="date" id="service_plan_expiry_date" name="service_plan_expiry_date" value="<?= htmlspecialchars($wz['service_plan_expiry_date']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="service_plan_expiry_km">Service plan ends (km)</label>
          <input class="finput" type="number" id="service_plan_expiry_km" name="service_plan_expiry_km" min="0" step="1" inputmode="numeric" placeholder="e.g. 90000" value="<?= $num($wz['service_plan_expiry_km']) ?>">
        </div>
      </div>
      <label class="wz-check"><input type="checkbox" name="vat_inclusive" value="1" <?= $wz['vat_inclusive'] ? 'checked' : '' ?>>
        Price includes VAT (untick if sold under the second-hand margin scheme)</label>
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

      <?php if (!empty($popularFeatures)): ?>
      <h2 class="wz-group">Popular</h2>
      <div class="wz-chips">
        <?php foreach ($popularFeatures as $f): ?>
        <label class="wz-chip">
          <input class="sr-only" type="checkbox" name="features[]" value="<?= (int) $f['id'] ?>" <?= in_array((int) $f['id'], $selectedIds, true) ? 'checked' : '' ?>>
          <span><i class="fa-solid fa-check" aria-hidden="true"></i><?= htmlspecialchars($f['name']) ?></span>
        </label>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <h2 class="wz-group">All categories</h2>
      <?php foreach ($featuresByCategory as $category => $features):
        $catSelected = count(array_filter($features, static fn($f) => in_array((int) $f['id'], $selectedIds, true))); ?>
      <details class="wz-cat">
        <summary><span><?= htmlspecialchars($category) ?></span>
          <?php if ($catSelected > 0): ?><span class="ui-pill ui-pill--blue"><?= $catSelected ?> selected</span><?php endif; ?>
          <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
        <div class="wz-cat__list">
          <?php foreach ($features as $f): ?>
          <label class="wz-check"><input type="checkbox" name="features[]" value="<?= (int) $f['id'] ?>" <?= in_array((int) $f['id'], $selectedIds, true) ? 'checked' : '' ?>> <?= htmlspecialchars($f['name']) ?></label>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endforeach; ?>
    </form>
  </section>
  <?= sdUiActionBar($backForm() . $continue('featuresForm', 'Continue')) ?>

<?php elseif ($step === 5): ?>
  <section class="wz-card">
    <p class="wz-intro">How much a broker earns when they sell this car. A competitive commission gets more brokers sharing it.</p>
    <form method="POST" id="commForm" data-car-price="<?= (float) $wz['price'] ?>">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="step5">

      <fieldset class="wz-fieldset">
        <legend class="sr-only">Commission type</legend>
        <div class="wz-options">
          <label class="wz-option">
            <input class="sr-only" type="radio" name="commission_type" value="fixed" <?= $wz['commission_type'] === 'fixed' ? 'checked' : '' ?> data-comm-type>
            <span class="wz-option__icon" aria-hidden="true">R</span>
            <span class="wz-option__title">Fixed amount</span>
            <span class="wz-option__hint">e.g. R 8 000 per sale</span>
          </label>
          <label class="wz-option">
            <input class="sr-only" type="radio" name="commission_type" value="percentage" <?= $wz['commission_type'] === 'percentage' ? 'checked' : '' ?> data-comm-type>
            <span class="wz-option__icon" aria-hidden="true">%</span>
            <span class="wz-option__title">Percentage</span>
            <span class="wz-option__hint">e.g. 2.5% of the price</span>
          </label>
        </div>
      </fieldset>

      <div class="fgroup">
        <label class="flabel" for="commission_value" data-comm-label><?= $wz['commission_type'] === 'percentage' ? 'Commission percentage (%)' : 'Commission amount (R)' ?> <span class="wz-req">required</span></label>
        <input class="finput" type="number" id="commission_value" name="commission_value" required min="0.01" step="any" inputmode="decimal"
               placeholder="<?= $wz['commission_type'] === 'percentage' ? '2.5' : '8000' ?>"
               value="<?= (float)$wz['commission_value'] > 0 ? (float)$wz['commission_value'] : '' ?>" data-comm-value>
      </div>

      <div class="wz-earn" data-comm-preview<?= $commPreview === '' ? ' hidden' : '' ?>>
        <span class="wz-earn__label">A broker earns per sale</span>
        <span class="wz-earn__amount" data-comm-amount><?= htmlspecialchars(explode(' (', $commPreview)[0]) ?></span>
        <span class="wz-earn__note" data-comm-note><?= $wz['commission_type'] === 'percentage' && $commPreview !== '' ? htmlspecialchars((float) $wz['commission_value'] . '% of R ' . number_format((float) $wz['price'], 0, '.', ' ')) : ($commPreview !== '' ? 'Fixed amount per sale' : '') ?></span>
      </div>

      <?php if ($canNetOnly): /* 4a */ ?>
      <label class="cu-netonly wz-check">
        <input type="checkbox" name="network_only" value="1" <?= !empty($wz['network_only']) ? 'checked' : '' ?>>
        <span><strong>Network only</strong>
          <span class="cu-netonly__help">Only your network brokers can list and share this car. Change it any time under Network → VIP perks.</span></span>
      </label>
      <?php endif; ?>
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
