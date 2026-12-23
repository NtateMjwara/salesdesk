<?php
/**
 * SalesDesk — listing and editing a car (dealer and exec portals).
 *
 * One place for the car form: the choice lists, reading and checking what was posted, saving
 * photos, and the rules for changing a car once it's listed. Used by the List a car step form
 * (app/dealer/car-upload.php) and the Edit car page (app/dealer/car-edit.php, also served to
 * execs through app/exec/car-edit.php). The form fields themselves are partials in
 * views/partials/cars/fields-*.php.
 *
 * Decisions (docs/decisions/car-editing.md, Sfiso, 30 Nov 2026):
 *   - Commission is locked on the lead (0032): a broker earns the commission that was showing
 *     when the buyer enquired. Editing a car only changes it for new enquiries.
 *   - Imported cars: the stock feed owns price, vehicle details, specs and photos (a refresh
 *     would overwrite them anyway), so the edit page shows those read-only. Commission,
 *     features and network-only stay editable, and refreshes never overwrite commission.
 *   - Who can edit: the dealership (principal, an admin with write access, the business owner
 *     in group mode) edits any of its cars; a sales exec edits the cars they listed. A sold car
 *     can't be edited. A SalesDesk hold stays in place after an edit.
 *   - The car's web address (slug) never changes on edit: brokers have shared it.
 */

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/vehicle_vocab.php';
require_once __DIR__ . '/vehicle_taxonomy.php';   // the car form's option lists
require_once __DIR__ . '/car_thumbs.php';         // card-size copies of uploaded photos

/** Percentage commissions above this are refused (same rule as the step form and the importers). */
const SD_CAR_MAX_COMMISSION_PERCENT = 30;

/** Columns the edit page may change on a car listed by hand (imported cars: commission only). */
const SD_CAR_DETAIL_COLUMNS = [
    'make', 'model', 'variant', 'year', 'price', 'mileage', 'condition_type', 'body_type', 'colour',
    'transmission', 'fuel_type', 'drivetrain', 'description', 'vin', 'mm_code',
];
const SD_CAR_SPEC_COLUMNS = [
    'engine_capacity_cc', 'cylinders', 'induction', 'power_kw', 'torque_nm', 'gears',
    'fuel_consumption_l100km', 'co2_emissions_gkm', 'doors', 'seats', 'interior_colour',
    'previous_owners', 'service_history', 'has_service_book', 'is_written_off', 'warranty_type',
    'warranty_expiry_date', 'warranty_expiry_km', 'service_plan_expiry_date', 'service_plan_expiry_km',
    'vat_inclusive',
];

/* ── Choice lists ─────────────────────────────────────────────────────────────────────────── */

/** The car form's choice lists (enum-backed ones keyed by their database value). */
function sdCarFieldOptions(): array
{
    return [
        'makes'         => sdVocabMakes(),
        // Lists from the vehicle taxonomy (includes/vehicle_taxonomy.php, Dec 2026), so the car form and
        // the public filters always offer the same choices.
        'body_types'    => sdTaxSortBodyTypes(sdVocabBodyTypes()),
        'transmissions' => sdTaxTransmissions(),
        'fuel_types'    => sdTaxFuelTypes(),
        'drivetrains'   => sdTaxDrivetrains(),
        'induction'     => [
            ''             => '— Select —',
            'na'           => 'Naturally Aspirated',
            'turbo'        => 'Turbocharged',
            'twin_turbo'   => 'Twin-Turbo',
            'supercharged' => 'Supercharged',
        ],
        'service_history' => [
            'unknown' => 'Unknown',
            'full'    => 'Full service history',
            'partial' => 'Partial service history',
            'none'    => 'No service history',
        ],
        'warranty_type' => [
            'none'         => 'No warranty',
            'manufacturer' => 'Manufacturer warranty',
            'extended'     => 'Extended warranty',
            'dealer'       => 'Dealer warranty',
        ],
    ];
}

/**
 * <option> tags for a select. $assoc: the array's keys are the values (enum lists).
 * A current value that isn't in the list (an imported or older car, e.g. make "VW" or body
 * "Hatch") is kept as the first option, so saving an edit never quietly blanks it.
 */
function sdCarSelectOptions(array $values, string $current, bool $assoc = false): string
{
    $out   = '';
    $known = $assoc ? array_map('strval', array_keys($values)) : array_map('strval', array_values($values));
    if ($current !== '' && !in_array($current, $known, true)) {
        $out .= '<option value="' . htmlspecialchars($current) . '" selected>' . htmlspecialchars($current) . '</option>';
    }
    foreach ($values as $k => $v) {
        $val = $assoc ? (string) $k : (string) $v;
        $out .= '<option value="' . htmlspecialchars($val) . '"' . ($current === $val ? ' selected' : '') . '>'
            . htmlspecialchars((string) $v) . '</option>';
    }
    return $out;
}

/** A number field's value: blank for NULL / ''. */
function sdCarNum(mixed $v): string
{
    return $v !== null && $v !== '' ? htmlspecialchars((string) $v) : '';
}

/** The features catalogue for the Features fields: [popular rows, rows grouped by category]. */
function sdCarFeatureCatalogue(): array
{
    $rows = Database::getInstance()->query("
        SELECT id, category, name, slug, is_popular FROM car_features ORDER BY category, sort_order
    ")->fetchAll();
    $popular = [];
    $byCat   = [];
    foreach ($rows as $f) {
        if ((int) $f['is_popular'] === 1) {
            $popular[] = $f;
        }
        $byCat[$f['category']][] = $f;
    }
    return [$popular, $byCat, $rows];
}

/* ── Reading what was posted ──────────────────────────────────────────────────────────────── */

/**
 * The Details fields (step 1 of the step form, the Details card on the edit page).
 * Returns [values keyed like the form, ?error]. Values come back even when there's an error, so
 * the form shows what was typed.
 */
function sdCarParseDetails(array $p): array
{
    $v = [
        'make'         => trim((string) ($p['make'] ?? '')),
        'model'        => trim((string) ($p['model'] ?? '')),
        'variant'      => trim((string) ($p['variant'] ?? '')),
        'year'         => (int) ($p['year'] ?? 0),
        'price'        => (float) str_replace([',', ' '], '', (string) ($p['price'] ?? '0')),
        'mileage'      => strlen(trim((string) ($p['mileage'] ?? ''))) > 0
                          ? (int) str_replace([',', ' '], '', (string) $p['mileage']) : null,
        'condition'    => in_array($p['condition'] ?? '', ['new', 'demo', 'used'], true) ? $p['condition'] : 'used',
        'body_type'    => trim((string) ($p['body_type'] ?? '')),
        'colour'       => trim((string) ($p['colour'] ?? '')),
        'transmission' => trim((string) ($p['transmission'] ?? '')),
        'fuel_type'    => trim((string) ($p['fuel_type'] ?? '')),
        'drivetrain'   => trim((string) ($p['drivetrain'] ?? '')),
        'description'  => trim((string) ($p['description'] ?? '')),
        // VIN uppercased; optional, only refused when filled in and not 17 characters.
        'vin'          => strtoupper(trim((string) ($p['vin'] ?? ''))),
        'mm_code'      => trim((string) ($p['mm_code'] ?? '')),
    ];
    // One vehicle vocabulary (0033): "VW" + "Polo Vivo 1.4" is saved as Volkswagen / Polo Vivo / 1.4.
    if ($v['make'] !== '' && $v['model'] !== '') {
        $n = sdVocabNormalise($v['make'], $v['model'], $v['variant']);
        [$v['make'], $v['model'], $v['variant']] = [$n['make'], $n['model'], $n['variant']];
    }
    if ($v['body_type'] !== '') {
        $v['body_type'] = sdVocabBodyType($v['body_type'])[0];
    }
    $error = null;
    if ($v['make'] === '' || $v['model'] === '' || !$v['year'] || $v['price'] <= 0) {
        $error = 'Please fill in make, model, year, and price.';
    } elseif ($v['vin'] !== '' && strlen($v['vin']) !== 17) {
        $error = 'VIN must be exactly 17 characters if provided.';
    } elseif ($v['mileage'] !== null && $v['mileage'] < 0) {
        $error = 'Mileage can’t be negative.';
    }
    return [$v, $error];
}

/** The Specs and condition fields. All optional. */
function sdCarParseSpecs(array $p): array
{
    $int   = static fn(string $k): ?int   => strlen(trim((string) ($p[$k] ?? ''))) > 0 ? (int) $p[$k] : null;
    $float = static fn(string $k): ?float => strlen(trim((string) ($p[$k] ?? ''))) > 0 ? (float) $p[$k] : null;
    $date  = static function (string $k) use ($p): string {
        $d = trim((string) ($p[$k] ?? ''));
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
    };
    return [
        'engine_capacity_cc'       => $int('engine_capacity_cc'),
        'cylinders'                => $int('cylinders'),
        'induction'                => in_array($p['induction'] ?? '', ['na', 'turbo', 'twin_turbo', 'supercharged'], true) ? $p['induction'] : null,
        'power_kw'                 => $int('power_kw'),
        'torque_nm'                => $int('torque_nm'),
        'gears'                    => $int('gears'),
        'fuel_consumption_l100km'  => $float('fuel_consumption_l100km'),
        'co2_emissions_gkm'        => $int('co2_emissions_gkm'),
        'doors'                    => $int('doors'),
        'seats'                    => $int('seats'),
        'interior_colour'          => trim((string) ($p['interior_colour'] ?? '')),
        'previous_owners'          => $int('previous_owners'),
        'service_history'          => in_array($p['service_history'] ?? '', ['full', 'partial', 'none', 'unknown'], true) ? $p['service_history'] : 'unknown',
        'has_service_book'         => !empty($p['has_service_book']) ? 1 : 0,
        'is_written_off'           => !empty($p['is_written_off']) ? 1 : 0,
        'warranty_type'            => in_array($p['warranty_type'] ?? '', ['none', 'manufacturer', 'extended', 'dealer'], true) ? $p['warranty_type'] : 'none',
        'warranty_expiry_date'     => $date('warranty_expiry_date'),
        'warranty_expiry_km'       => $int('warranty_expiry_km'),
        'service_plan_expiry_date' => $date('service_plan_expiry_date'),
        'service_plan_expiry_km'   => $int('service_plan_expiry_km'),
        'vat_inclusive'            => !empty($p['vat_inclusive']) ? 1 : 0,
    ];
}

/** The Commission fields. Returns [type, value, ?error]. */
function sdCarParseCommission(array $p): array
{
    $type  = in_array($p['commission_type'] ?? '', ['fixed', 'percentage'], true) ? $p['commission_type'] : 'fixed';
    $value = (float) str_replace([',', ' '], '', (string) ($p['commission_value'] ?? '0'));
    $error = null;
    if ($value <= 0) {
        $error = 'Please enter a commission value.';
    } elseif ($type === 'percentage' && $value > SD_CAR_MAX_COMMISSION_PERCENT) {
        $error = 'Percentage commission must be ' . SD_CAR_MAX_COMMISSION_PERCENT . '% or less.';
    }
    return [$type, round($value, 2), $error];
}

/** Ticked feature ids, checked against the real catalogue. */
function sdCarValidFeatureIds(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
    if (!$ids) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT id FROM car_features WHERE id IN ({$ph})");
    $s->execute($ids);
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Save the photos chosen in a file input ($_FILES['images']) into /uploads/cars/.
 * $already: photos the car keeps, which count towards the platform's photo limit.
 * Returns [new URLs, error message or ''].
 */
function sdCarSaveUploads(array $files, int $already, ?int $maxOverride = null): array
{
    $max      = $maxOverride ?? getPlatformConfigInt('max_images_per_car', 10);   // 0071: private sellers have their own limit
    $maxBytes = defined('MAX_IMAGE_SIZE_BYTES') ? MAX_IMAGE_SIZE_BYTES : 2097152;
    $dir      = (defined('UPLOADS_PATH') ? UPLOADS_PATH : dirname(__DIR__) . '/uploads') . '/cars/';
    $urls     = [];
    $error    = '';

    if (empty($files['tmp_name'])) {
        return [[], ''];
    }
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    if (!is_array($files['tmp_name'])) {
        foreach (['tmp_name', 'size', 'error', 'type'] as $k) {
            $files[$k] = [$files[$k]];
        }
    }
    foreach ($files['tmp_name'] as $i => $tmp) {
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($files['error'][$i] !== UPLOAD_ERR_OK) {
            $error = 'A photo didn’t upload. Each photo must be under 2 MB.';
            continue;
        }
        if ($already + count($urls) >= $max) {
            $error = "Max {$max} images allowed.";
            break;
        }
        if ($files['size'][$i] > $maxBytes) {
            $error = 'Each image must be under 2MB.';
            continue;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $tmp);
        finfo_close($finfo);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $error = 'Only JPG, PNG, and WebP images are allowed.';
            continue;
        }
        $ext  = match ($mime) { 'image/png' => '.png', 'image/webp' => '.webp', default => '.jpg' };
        $name = generateUuidV4() . $ext;
        if (move_uploaded_file($tmp, $dir . $name)) {
            $urls[] = '/uploads/cars/' . $name;
            sdMakeCarThumb($dir . $name);   // small WebP for cards; a failure just shows the full photo
        } else {
            $error = 'A photo couldn’t be saved. Please try again, or contact SalesDesk if it keeps happening.';
        }
    }
    return [$urls, $error];
}

/* ── Commission locked on the lead (0032) ─────────────────────────────────────────────────── */

/** True once 0032 has added leads.locked_commission_*. */
function sdLeadCommissionReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('leads', 'locked_price');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * SELECT columns for working out a lead's commission: comm_type, comm_value and comm_price.
 * The values locked on the lead win; a lead without them (before 0032, or closed/lost before
 * the backfill) falls back to the car as it is now, which is how closing always worked.
 */
function sdLeadCommissionSql(string $l = 'l', string $c = 'c'): string
{
    if (!sdLeadCommissionReady()) {
        return "{$c}.commission_type AS comm_type, {$c}.commission_value AS comm_value, {$c}.price AS comm_price";
    }
    return "COALESCE({$l}.locked_commission_type, {$c}.commission_type) AS comm_type,
            COALESCE({$l}.locked_commission_value, {$c}.commission_value) AS comm_value,
            COALESCE({$l}.locked_price, {$c}.price) AS comm_price";
}

/** The rand commission for a type, value and price (before any network bonus). */
function sdCommissionGross(?string $type, mixed $value, mixed $price): float
{
    return $type === 'fixed'
        ? round((float) $value, 2)
        : round((float) $price * (float) $value / 100, 2);
}

/** Lock a new lead to its car's commission and price as they are now. Called on submission. */
function sdLockLeadCommission(int $leadId): void
{
    if (!sdLeadCommissionReady()) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE leads l JOIN cars c ON c.id = l.car_id
        SET l.locked_commission_type = c.commission_type,
            l.locked_commission_value = c.commission_value,
            l.locked_price = c.price
        WHERE l.id = ? AND l.locked_commission_type IS NULL
    ")->execute([$leadId]);
}

/* ── Editing a listed car ─────────────────────────────────────────────────────────────────── */

/** True when the car came from an importer (its stock feed owns price, details and photos). */
function sdCarIsImported(array $car): bool
{
    $src = (string) ($car['source_platform'] ?? 'manual');
    return $src !== '' && $src !== 'manual';
}

/** Plain-language name of where an imported car's stock comes from. */
function sdCarSourceLabel(string $source): string
{
    return match (true) {
        $source === 'csv'                    => 'your CSV stock file',
        $source === 'website'                => 'your website',
        str_starts_with($source, 'motus')    => 'the Motus Select stock feed',
        str_starts_with($source, 'westvaal') => 'the Westvaal stock feed',
        str_starts_with($source, 'hatfield') => 'the Hatfield stock feed',
        str_starts_with($source, 'cfao')     => 'the CFAO stock feed',
        str_starts_with($source, 'ntt')      => 'the NTT stock feed',
        str_starts_with($source, 'cmh')      => 'the CMH stock feed',
        str_starts_with($source, 'nmi')      => 'the NMI stock feed',
        str_starts_with($source, 'alpine')   => 'the Alpine stock feed',
        str_starts_with($source, 'bb')       => 'the BB stock feed',
        str_starts_with($source, 'supergroup') => 'the Super Group stock feed',
        str_starts_with($source, 'smg')      => 'the SMG stock feed',
        str_starts_with($source, 'eastvaal') => 'the Eastvaal stock feed',
        str_starts_with($source, 'rola')     => 'the Rola stock feed',
        default                              => 'your stock feed',
    };
}

/**
 * A car the current user may edit, or null.
 * $ctx: ['dealer_id' => int, 'exec_id' => ?int]. An exec only gets the cars they listed.
 */
function sdCarForEdit(int $carId, array $ctx): ?array
{
    $pdo = Database::getInstance();
    $sql = "SELECT c.* FROM cars c WHERE c.id = ? AND c.dealer_id = ?";
    $params = [$carId, (int) $ctx['dealer_id']];
    if (!empty($ctx['exec_id'])) {
        $sql .= " AND c.uploaded_by_exec_id = ?";
        $params[] = (int) $ctx['exec_id'];
    }
    $s = $pdo->prepare($sql);
    $s->execute($params);
    $car = $s->fetch();
    if (!$car) {
        return null;
    }
    $f = $pdo->prepare("SELECT feature_id FROM car_feature_links WHERE car_id = ?");
    $f->execute([$carId]);
    $car['feature_ids'] = array_map('intval', $f->fetchAll(PDO::FETCH_COLUMN));
    $car['image_list']  = array_values(array_filter((array) (json_decode((string) ($car['image_urls'] ?? '[]'), true) ?: [])));
    return $car;
}

/** A car row as form values (the same keys the step form uses). */
function sdCarFormValues(array $car): array
{
    $v = [];
    foreach (array_merge(SD_CAR_DETAIL_COLUMNS, SD_CAR_SPEC_COLUMNS) as $col) {
        $v[$col] = $car[$col] ?? null;
    }
    $v['condition'] = $car['condition_type'] ?? 'used';
    foreach (['variant', 'body_type', 'colour', 'transmission', 'fuel_type', 'drivetrain', 'description', 'vin', 'mm_code',
              'interior_colour', 'warranty_expiry_date', 'service_plan_expiry_date'] as $col) {
        $v[$col] = (string) ($v[$col] ?? '');
    }
    $v['price']            = (float) $car['price'];
    $v['service_history']  = (string) ($car['service_history'] ?? 'unknown');
    $v['warranty_type']    = (string) ($car['warranty_type'] ?? 'none');
    $v['vat_inclusive']    = (int) ($car['vat_inclusive'] ?? 1);
    $v['has_service_book'] = (int) ($car['has_service_book'] ?? 0);
    $v['is_written_off']   = (int) ($car['is_written_off'] ?? 0);
    $v['commission_type']  = (string) $car['commission_type'];
    $v['commission_value'] = (float) $car['commission_value'];
    $v['network_only']     = (int) ($car['network_only'] ?? 0);
    $v['feature_ids']      = $car['feature_ids'] ?? [];
    $v['image_urls']       = $car['image_list'] ?? [];
    return $v;
}

/** Form values → the car's columns (details and specs only). */
function sdCarColumnsFromForm(array $v): array
{
    $cols = [];
    foreach (array_merge(SD_CAR_DETAIL_COLUMNS, SD_CAR_SPEC_COLUMNS) as $col) {
        $cols[$col] = $v[$col] ?? null;
    }
    $cols['condition_type'] = $v['condition'];
    // Blank optional text becomes NULL, as the step form stores it (VIN: NULL so the per-dealer
    // unique key doesn't treat two blank VINs as the same car).
    foreach (['variant', 'body_type', 'colour', 'transmission', 'fuel_type', 'drivetrain', 'description', 'vin', 'mm_code',
              'interior_colour', 'warranty_expiry_date', 'service_plan_expiry_date'] as $col) {
        $cols[$col] = ($cols[$col] ?? '') === '' ? null : $cols[$col];
    }
    $cols['year']  = (int) $cols['year'];
    $cols['price'] = round((float) $cols['price'], 2);
    return $cols;
}

/** Compare a stored value with a new one the way the database would store it. */
function sdCarSameValue(mixed $old, mixed $new): bool
{
    if ($old === null || $new === null) {
        return ($old === null || $old === '') && ($new === null || $new === '');
    }
    if (is_numeric($old) && is_numeric($new)) {
        return abs((float) $old - (float) $new) < 0.005;
    }
    return (string) $old === (string) $new;
}

/**
 * Save an edit. $car comes from sdCarForEdit(). $in:
 *   commission_type, commission_value      always
 *   feature_ids                             always
 *   details / specs (form values), images   only for cars listed by hand (ignored on imported cars)
 *   network_only (0|1)                      only when the editor may set it (null = leave as is)
 * Returns [ok, message].
 */
function sdCarSaveEdit(array $car, array $in, int $actorId): array
{
    $pdo      = Database::getInstance();
    $carId    = (int) $car['id'];
    $imported = sdCarIsImported($car);

    if ($car['status'] === 'sold') {
        return [false, 'This car is marked as sold, so it can’t be edited.'];
    }

    $new = [
        'commission_type'  => $in['commission_type'],
        'commission_value' => round((float) $in['commission_value'], 2),
    ];
    if (!$imported) {
        $new += sdCarColumnsFromForm(($in['details'] ?? []) + ($in['specs'] ?? []));
        $new['image_urls'] = json_encode(array_values($in['images'] ?? []), JSON_UNESCAPED_SLASHES);
    }

    $before = [];
    $after  = [];
    foreach ($new as $col => $val) {
        $old = $car[$col] ?? null;
        if ($col === 'image_urls') {
            $oldList = $car['image_list'] ?? [];
            if ($oldList !== array_values($in['images'] ?? [])) {
                $before['photos'] = count($oldList);
                $after['photos']  = count($in['images'] ?? []);
                $after['_image_urls'] = $val;
            }
            continue;
        }
        if (!sdCarSameValue($old, $val)) {
            $before[$col] = $old;
            $after[$col]  = $val;
        }
    }

    $oldFeatures = $car['feature_ids'] ?? [];
    $newFeatures = sdCarValidFeatureIds($in['feature_ids'] ?? []);
    sort($oldFeatures);
    sort($newFeatures);
    $featuresChanged = $oldFeatures !== $newFeatures;
    if ($featuresChanged) {
        $before['features'] = $oldFeatures;
        $after['features']  = $newFeatures;
    }

    $netChanged = isset($in['network_only']) && (int) $in['network_only'] !== (int) ($car['network_only'] ?? 0);

    if (!$before && !$featuresChanged && !$netChanged) {
        return [true, 'No changes to save.'];
    }

    // The car's columns that actually change (photos stored as image_urls).
    $set = [];
    foreach ($after as $col => $val) {
        if ($col === 'photos' || $col === 'features') {
            continue;
        }
        $set[$col === '_image_urls' ? 'image_urls' : $col] = $val;
    }
    unset($after['_image_urls']);

    try {
        $pdo->beginTransaction();
        if ($set) {
            $cols = implode(', ', array_map(static fn($c) => "`{$c}` = ?", array_keys($set)));
            $pdo->prepare("UPDATE cars SET {$cols}, updated_at = NOW() WHERE id = ? AND dealer_id = ?")
                ->execute(array_merge(array_values($set), [$carId, (int) $car['dealer_id']]));
        } else {
            $pdo->prepare("UPDATE cars SET updated_at = NOW() WHERE id = ?")->execute([$carId]);
        }
        if ($featuresChanged) {
            $pdo->prepare("DELETE FROM car_feature_links WHERE car_id = ?")->execute([$carId]);
            $link = $pdo->prepare("INSERT INTO car_feature_links (car_id, feature_id) VALUES (?, ?)");
            foreach ($newFeatures as $fid) {
                $link->execute([$carId, $fid]);
            }
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() === '23000') {
            return [false, 'Another car in your stock already has this VIN. Please check it and try again.'];
        }
        error_log('[SalesDesk car-edit] save failed for car ' . $carId . ': ' . $e->getMessage());
        return [false, 'Something went wrong saving this car. Please try again.'];
    }

    $netMsg = '';
    if ($netChanged) {
        require_once __DIR__ . '/vip_network.php';
        $onIds = (int) $in['network_only'] ? [$carId] : [];
        [$netOk, $netMsg] = sdSetCarsNetworkOnly((int) $car['dealer_id'], [$carId], $onIds, $actorId);
        $netMsg = $netOk ? '' : ' ' . $netMsg;
    }

    if ($before) {
        writeAuditLog('car.edited', 'car', $carId, $before, $after, $actorId);
    }

    // Brokers with the car on their desk hear about a commission change (the amount they'd earn
    // on a new enquiry). Open leads keep theirs (0032).
    $oldGross = sdCommissionGross($car['commission_type'], $car['commission_value'], $car['price']);
    $newPrice = $set['price'] ?? $car['price'];
    $newGross = sdCommissionGross($new['commission_type'], $new['commission_value'], $newPrice);
    if (abs($oldGross - $newGross) >= 0.5) {
        sdNotifyDeskCommissionChange($car, $oldGross, $newGross);
    }

    $title = trim(($set['year'] ?? $car['year']) . ' ' . ($set['make'] ?? $car['make']) . ' ' . ($set['model'] ?? $car['model']));
    return [true, "{$title} updated.{$netMsg}"];
}

/** In-app notice to every broker who has this car live on their desk. */
function sdNotifyDeskCommissionChange(array $car, float $oldGross, float $newGross): void
{
    $pdo = Database::getInstance();
    $s   = $pdo->prepare("
        SELECT DISTINCT sd.user_id FROM broker_inventory bi
        JOIN salesdesks sd ON sd.id = bi.salesdesk_id
        WHERE bi.car_id = ?
    ");
    $s->execute([(int) $car['id']]);
    $brokerIds = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    if (!$brokerIds) {
        return;
    }
    $rand  = static fn(float $v): string => 'R ' . number_format($v, 0, '.', ' ');
    $title = trim("{$car['year']} {$car['make']} {$car['model']}");
    $body  = "The commission on the {$title} on your desk is now {$rand($newGross)} per sale (was {$rand($oldGross)}).";
    if (sdLeadCommissionReady()) {
        $body .= ' Buyers who already enquired keep the commission from when they enquired.';
    }
    $ins = $pdo->prepare("
        INSERT INTO notifications (user_id, type, title, body, meta, created_at)
        VALUES (?, 'car_commission_changed', ?, ?, ?, NOW())
    ");
    $meta = json_encode(['car_id' => (int) $car['id'], 'link' => '/app/broker/inventory?tab=desk']);
    foreach ($brokerIds as $uid) {
        $ins->execute([$uid, ($newGross > $oldGross ? 'Commission up: ' : 'Commission changed: ') . $title, $body, $meta]);
    }
}
