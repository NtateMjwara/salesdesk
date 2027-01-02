<?php
/**
 * SalesDesk — Motus importer from Motus Select (brand importer "motus", 0049).
 *
 * Imports one Motus Select dealership's used and demo cars into a SalesDesk dealership, from the copy the nightly job
 * keeps in motus_stock (includes/motus_select.php). No network calls here. Cars keep source_platform 'motus', as
 * before 0049.
 *
 * Same rules as the other brand importers (docs/decisions/brand-importers.md): commission set once on a car's first
 * import (two amounts: new; used and demo); cars that leave the dealership on Motus Select marked sold (never deleted)
 * when the copy is fresh, paused cars left alone; photos are Motus's own (signed) photo addresses, up to 30; sentences
 * that send the buyer straight to the dealership dropped (CleansSourceText).
 *
 * A car is keyed by its VIN (or address) and its dealership (cars.source_external_id = '<stock key>:<dealership id>').
 * Cars imported before 0049 from a Motus brand site's showroom (source_external_id without ':') are carried over: the
 * stock number at the end of their old address ("…/625-vwmvusc898208/1/") is the Motus Select stock number, so the
 * same car is updated (keeping its commission, status and leads) instead of being listed twice. Until every car page
 * has been read once, a pre-0049 car that hasn't been matched yet is never marked sold.
 */

declare(strict_types=1);

require_once __DIR__ . '/InventoryImporterInterface.php';
require_once __DIR__ . '/NormalizesVehicleFields.php';
require_once __DIR__ . '/PersistsVehicleImports.php';
require_once __DIR__ . '/CleansSourceText.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../motus_select.php';

class MotusSelectImporter implements InventoryImporterInterface
{
    use NormalizesVehicleFields;
    use PersistsVehicleImports;
    use CleansSourceText;

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance();
    }

    public function getSourceName(): string
    {
        return 'motus';
    }

    /** The dealership's current cars in the copy (only cars whose page has been read). */
    public function crawlDealership(string $sourceRef): array
    {
        $branchId = (int) $sourceRef;
        if ($branchId <= 0) {
            throw new InvalidArgumentException('Pick your Motus Select dealership from the list.');
        }
        if (!sdMotusSelectReady()) {
            throw new RuntimeException('Motus Select isn’t installed yet. A superadmin needs to run 0049 in Admin → Database updates.');
        }
        $s = $this->pdo->prepare("SELECT * FROM motus_stock WHERE dealership_id = ? AND " . sdMotusSelectImportableSql() . " ORDER BY stock_key");
        $s->execute([$branchId]);
        return $s->fetchAll();
    }

    public function parseVehicle(array $rawRow): array
    {
        $make  = trim((string) ($rawRow['make'] ?? ''));
        $model = trim((string) ($rawRow['model'] ?? ''));
        $year  = (int) ($rawRow['year'] ?? 0);
        if ($make === '' || $model === '') {
            throw new InvalidArgumentException('Missing make or model on the Motus Select car page.');
        }
        $maxYear = (int) date('Y') + 1;
        if ($year < 1990 || $year > $maxYear) {
            throw new InvalidArgumentException("Year missing or out of range (1990-{$maxYear}): {$year}");
        }
        $price = isset($rawRow['price']) ? (float) $rawRow['price'] : 0.0;
        if ($price <= 0) {
            throw new InvalidArgumentException('No price on the Motus Select car page.');
        }
        $condition = in_array($rawRow['condition_type'] ?? '', ['new', 'used', 'demo'], true) ? (string) $rawRow['condition_type']
            : (in_array($rawRow['listing'] ?? '', ['used', 'demo'], true) ? (string) $rawRow['listing'] : null);
        if ($condition === null) {
            throw new InvalidArgumentException('Motus Select doesn’t say whether the car is used or demo.');
        }
        $variant = trim((string) ($rawRow['variant'] ?? ''));
        $images = json_decode((string) ($rawRow['image_urls'] ?? '[]'), true) ?: [];
        $images = array_slice(array_values(array_filter($images, static fn($u) => is_string($u) && str_starts_with($u, SD_MS_PHOTO_HOST))),
            0, SD_IMPORT_MAX_PHOTOS);

        $driveRaw = strtolower((string) ($rawRow['drive'] ?? ''));
        $drive = match (true) {
            $driveRaw === ''                                         => '',
            str_contains($driveRaw, 'front')                         => 'FWD',
            str_contains($driveRaw, 'rear')                          => 'RWD',
            str_contains($driveRaw, 'four') || str_contains($driveRaw, '4x4') => '4WD',
            str_contains($driveRaw, 'all')                           => 'AWD',
            default                                                  => $this->normalizeDrivetrain($driveRaw),
        };
        $fuel   = $this->normalizeFuelType((string) ($rawRow['fuel_type'] ?? ''));
        $trans  = $this->normalizeTransmission((string) ($rawRow['transmission'] ?? ''));
        $body   = $this->normalizeBodyType((string) ($rawRow['body_type'] ?? ''));
        $colour = trim((string) ($rawRow['colour'] ?? ''));
        if ($colour !== '' && (mb_strtoupper($colour) === $colour || mb_strtolower($colour) === $colour)) {   // "reflex silver metallic"
            $colour = mb_convert_case(mb_strtolower($colour), MB_CASE_TITLE);
        }
        $description = self::cleanText($rawRow['description'] ?? null);
        $features    = json_decode((string) ($rawRow['features'] ?? '[]'), true) ?: [];
        if ($features) {
            $description = trim(($description ?? '') . "\n\nFeatures: " . implode(', ', $features) . '.');
        }

        return [
            'make'               => $make,
            'model'              => $model,
            'variant'            => $variant !== '' ? mb_substr($variant, 0, 150) : null,
            'year'               => $year,
            'vin'                => ($rawRow['vin'] ?? '') !== '' ? (string) $rawRow['vin'] : null,
            'dealer_stock_no'    => ($rawRow['stock_number'] ?? '') !== '' ? mb_substr((string) $rawRow['stock_number'], 0, 50) : null,
            'external_id'        => mb_substr((string) $rawRow['stock_key'], 0, 80) . ':' . (int) $rawRow['dealership_id'],
            'price'              => $price,
            'mileage'            => isset($rawRow['mileage']) ? (int) $rawRow['mileage'] : null,
            'condition_type'     => $condition,
            'body_type'          => $body !== '' ? $body : null,
            'colour'             => $colour !== '' ? $colour : null,
            'transmission'       => $trans !== '' ? $trans : null,
            'fuel_type'          => $fuel !== '' ? $fuel : null,
            'drivetrain'         => $drive !== '' ? $drive : null,
            'description'        => $description,
            'engine_capacity_cc' => isset($rawRow['engine_cc']) ? (int) $rawRow['engine_cc'] : null,
            'doors'              => isset($rawRow['doors']) ? (int) $rawRow['doors'] : null,
            'seats'              => isset($rawRow['seats']) ? (int) $rawRow['seats'] : null,
            'power_kw'           => isset($rawRow['power_kw']) ? (int) $rawRow['power_kw'] : null,
            'mm_code'            => ($rawRow['mm_code'] ?? '') !== '' ? (string) $rawRow['mm_code'] : null,
            'service_history'    => null,
            'image_urls'         => $images,
            'source_url'         => (string) ($rawRow['url'] ?? ''),
            'branch_id'          => (int) $rawRow['dealership_id'],
            'branch_name'        => (string) ($rawRow['dealership_name'] ?? ''),
            'stock_key'          => (string) $rawRow['stock_key'],
        ];
    }

    /**
     * Import (or refresh) a Motus Select dealership's cars into a SalesDesk dealership.
     * Options: initiated_by (user id, null = the nightly job), used_commission_type/value (used and demo cars),
     * new_commission_type/value (brand-new cars), both > 0, for cars imported for the first time; exec_id.
     */
    public function sync(int $dealerId, string $sourceRef, array $options = []): array
    {
        $initiatedBy = $options['initiated_by'] ?? null;
        $usedType  = ($options['used_commission_type'] ?? 'fixed') === 'percentage' ? 'percentage' : 'fixed';
        $usedValue = (float) ($options['used_commission_value'] ?? 0);
        $newType   = ($options['new_commission_type'] ?? 'fixed') === 'percentage' ? 'percentage' : 'fixed';
        $newValue  = (float) ($options['new_commission_value'] ?? 0);
        $execId    = $options['exec_id'] ?? null;
        $err = sdMotusSelectCommissionError($usedType, $usedValue, $newType, $newValue);
        if ($err !== '') {
            throw new InvalidArgumentException($err);
        }
        $branchId = (int) $sourceRef;
        if ($branchId <= 0) {
            throw new InvalidArgumentException('Pick your Motus Select dealership from the list.');
        }
        $claimed = sdMotusSelectBranchClaimedBy($branchId, $dealerId);
        if ($claimed !== null) {
            $name = sdMotusSelectBranchNames([$branchId])[$branchId] ?? 'That Motus Select dealership';
            throw new RuntimeException("{$name} is already listed by {$claimed['company_name']}. Each Motus Select dealership can go into "
                . 'one SalesDesk dealership. Ask SalesDesk if it should move.');
        }

        $rows     = $this->crawlDealership((string) $branchId);
        $importId = $this->createImportRun($dealerId, SD_MS_REF_PREFIX . $branchId, $initiatedBy);
        $counts   = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $found    = [];   // cars already on SalesDesk that are on the site now
        $errors   = [];
        $removed  = 0;                                                // listed cars without photos, deleted
        $legacy   = $this->legacyCars($dealerId);                     // cars imported before 0049, by stock number

        foreach ($rows as $i => $row) {
            try {
                $v = $this->parseVehicle($row);
                $existing = $this->findMotusCar($dealerId, $v['external_id'], $v['vin'], $v['dealer_stock_no'], $legacy);
                if ($v['image_urls'] === []) {
                    // Sfiso, 6 Dec 2026: a car with no photos on Motus Select isn't listed, and one already listed without
                    // photos is deleted. Its page is read again every few days like any car, so it's listed once photos come.
                    if ($existing !== null && $this->deletePhotolessCar($dealerId, $existing['id'], $v)) {
                        $removed++;
                    }
                    $counts['skipped']++;
                    continue;
                }
                if ($existing !== null) {
                    $this->updateCar($existing, $dealerId, $v, $importId);
                    $found[] = (int) $existing['id'];
                    $counts['updated']++;
                } else {
                    [$t, $val] = $v['condition_type'] === 'new' ? [$newType, $newValue] : [$usedType, $usedValue];
                    $this->insertCar($dealerId, $v, $t, $val, $importId, $execId);
                    $counts['imported']++;
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                $label = trim(($row['year'] ?? '') . ' ' . ($row['make'] ?? '') . ' ' . ($row['model'] ?? '') . ' (' . ($row['stock_number'] ?: $row['stock_key']) . ')');
                $msg   = $e instanceof PDOException && str_contains($e->getMessage(), 'uq_car_source')
                    ? 'This car is already listed by another SalesDesk dealership.'
                    : $e->getMessage();
                $errors[] = ['row' => $i + 1, 'message' => "{$label}: {$msg}"];
            }
        }

        sdMotusSelectLinkBranch($dealerId, $branchId, $initiatedBy);
        $status     = sdMotusSelectStatus();
        $relisted   = sdImportRelist($dealerId, $found, $this->getSourceName());   // 0086: marked sold by an import, and back on the site
        $markedSold = $status['fresh'] ? $this->markGoneAsSold($dealerId, $branchId, $status['waiting'] === 0) : 0;
        $this->completeImportRun($importId, count($rows), $counts, $errors);
        writeAuditLog('vehicle_import.completed', 'vehicle_import', $importId, null,
            ['source' => 'motus_select', 'dealer_id' => $dealerId, 'dealership_id' => $branchId, 'total' => count($rows),
             'marked_sold' => $markedSold, 'relisted' => $relisted, ...$counts], $initiatedBy);

        return [
            'import_id'   => $importId,
            'total'       => count($rows),
            'imported'    => $counts['imported'],
            'updated'     => $counts['updated'],
            'skipped'     => $counts['skipped'],                         // cars with no photos on Motus Select
            'removed'     => $removed,
            'failed'      => $counts['failed'],
            'errors'      => $errors,
            'marked_sold' => $markedSold,
            'relisted'    => $relisted,
        ];
    }

    /**
     * Cars imported before 0049 from a Motus brand site (source_external_id without ':'), by the stock number at the end
     * of their old address ("…/showroom/625-vwmvusc898208/1/" → "898208").
     * @return array<string, array{id:int, vin:?string, stock_no:?string}>
     */
    private function legacyCars(int $dealerId): array
    {
        $s = $this->pdo->prepare("
            SELECT id, vin, dealer_stock_no, JSON_UNQUOTE(JSON_EXTRACT(import_raw_payload, '$.source_url')) AS url FROM cars
            WHERE dealer_id = ? AND source_platform = 'motus' AND (source_external_id IS NULL OR source_external_id NOT LIKE '%:%')
        ");
        $s->execute([$dealerId]);
        $out = [];
        foreach ($s->fetchAll() as $r) {
            if (preg_match('~/\d+-[a-z]*?(\d{4,})/\d+/?$~i', (string) $r['url'], $m)) {
                $out[$m[1]] ??= ['id' => (int) $r['id'], 'vin' => $r['vin'], 'stock_no' => $r['dealer_stock_no']];
            }
        }
        return $out;
    }

    /**
     * The dealership's copy of a Motus Select car: by its key; else a car imported before 0049 with the same stock number
     * (carried over); else, by VIN, a car the dealership listed some other way (by hand or CSV).
     * @return array{id:int, vin:?string, stock_no:?string}|null
     */
    private function findMotusCar(int $dealerId, string $externalId, ?string $vin, ?string $stockNo, array &$legacy): ?array
    {
        $s = $this->pdo->prepare("
            SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND source_platform = 'motus' AND source_external_id = ? LIMIT 1
        ");
        $s->execute([$dealerId, $externalId]);
        if ($r = $s->fetch()) {
            return ['id' => (int) $r['id'], 'vin' => $r['vin'], 'stock_no' => $r['dealer_stock_no']];
        }
        if ($stockNo !== null && isset($legacy[$stockNo])) {
            $car = $legacy[$stockNo];
            unset($legacy[$stockNo]);                                  // one Motus Select car per old car
            return $car;
        }
        if ($vin !== null) {
            $s = $this->pdo->prepare("SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND vin = ? AND source_platform <> 'motus' LIMIT 1");
            $s->execute([$dealerId, $vin]);
            if ($r = $s->fetch()) {
                return ['id' => (int) $r['id'], 'vin' => $r['vin'], 'stock_no' => $r['dealer_stock_no']];
            }
        }
        return null;
    }

    /**
     * Delete a listed car that has no photos (Sfiso, 6 Dec 2026). Only when nothing depends on it: no leads (the database
     * refuses those anyway) and no paid listing; brokers' desk shares, saves and views go with it. A car with photos of
     * its own (from an earlier read) is kept. Audited. @return bool deleted
     */
    private function deletePhotolessCar(int $dealerId, int $carId, array $v): bool
    {
        $s = $this->pdo->prepare("
            SELECT c.id FROM cars c
            WHERE c.id = ? AND c.dealer_id = ? AND c.source_platform = 'motus' AND COALESCE(JSON_LENGTH(c.image_urls), 0) = 0
              AND NOT EXISTS (SELECT 1 FROM leads l WHERE l.car_id = c.id)
        ");
        $s->execute([$carId, $dealerId]);
        if ($s->fetchColumn() === false) {
            return false;
        }
        if (sdSchemaHasTables('car_pushes')) {
            $p = $this->pdo->prepare("SELECT 1 FROM car_pushes WHERE car_id = ? LIMIT 1");
            $p->execute([$carId]);
            if ($p->fetchColumn() !== false) {
                return false;
            }
        }
        $this->pdo->beginTransaction();
        try {
            if (sdSchemaHasTables('car_request_matches')) {
                $this->pdo->prepare("DELETE FROM car_request_matches WHERE car_id = ?")->execute([$carId]);
            }
            $this->pdo->prepare("DELETE FROM cars WHERE id = ? AND dealer_id = ?")->execute([$carId, $dealerId]);
            writeAuditLog('vehicle_import.deleted_no_photos', 'car', $carId,
                ['dealer_id' => $dealerId, 'external_id' => $v['external_id'], 'car' => trim("{$v['year']} {$v['make']} {$v['model']}")],
                null, null);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[SalesDesk motus-select] couldn’t delete car ' . $carId . ' without photos: ' . $e->getMessage());
            return false;
        }
    }

    /** True if another car at the dealership already has this value in $column (vin or dealer_stock_no: unique per dealership). */
    private function takenAtDealer(int $dealerId, string $column, ?string $value, int $exceptCarId = 0): bool
    {
        if ($value === null || $value === '' || !in_array($column, ['vin', 'dealer_stock_no'], true)) {
            return false;
        }
        $s = $this->pdo->prepare("SELECT 1 FROM cars WHERE dealer_id = ? AND `{$column}` = ? AND id <> ? LIMIT 1");
        $s->execute([$dealerId, $value, $exceptCarId]);
        return (bool) $s->fetchColumn();
    }

    /**
     * The dealership's active Motus cars that aren't at its Motus Select dealership any more become sold. Cars imported
     * before 0049 that haven't been matched yet are only marked sold once every car page has been read at least once
     * ($allRead): until then they may simply not have been read. Paused cars are left alone. @return int how many
     */
    private function markGoneAsSold(int $dealerId, int $branchId, bool $allRead): int
    {
        $s = $this->pdo->prepare("SELECT stock_key FROM motus_stock WHERE dealership_id = ? AND " . sdMotusSelectImportableSql());
        $s->execute([$branchId]);
        $current = [];
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $key) {
            $current[mb_substr((string) $key, 0, 80) . ':' . $branchId] = true;
        }
        $c = $this->pdo->prepare("SELECT id, source_external_id FROM cars WHERE dealer_id = ? AND source_platform = 'motus' AND status = 'active'");
        $c->execute([$dealerId]);
        $ids = [];
        foreach ($c->fetchAll() as $car) {
            $ext = (string) $car['source_external_id'];
            if ((str_contains($ext, ':') || $allRead) && !isset($current[$ext])) {
                $ids[] = (int) $car['id'];
            }
        }
        if (!$ids) {
            return 0;
        }
        sdImportMarkSold($ids);
        writeAuditLog('vehicle_import.marked_sold', 'dealer', $dealerId, null,
            ['source' => 'motus_select', 'count' => count($ids), 'car_ids' => array_slice($ids, 0, 500)], null);
        return count($ids);
    }

    private function payload(array $v): string
    {
        return json_encode(['source_url' => $v['source_url'], 'dealership_id' => $v['branch_id'], 'dealer_name' => $v['branch_name'],
                            'stock_key' => $v['stock_key'], 'condition' => $v['condition_type']], JSON_UNESCAPED_SLASHES);
    }

    private function insertCar(int $dealerId, array $v, string $commType, float $commValue, int $importId, ?int $execId): void
    {
        $v = $this->vocabNames($v);   // the vehicle vocabulary (0033)
        require_once __DIR__ . '/../plan_grace.php';
        sdAssertDealerCanList($dealerId);

        $vin     = $this->takenAtDealer($dealerId, 'vin', $v['vin']) ? null : $v['vin'];
        $stockNo = $this->takenAtDealer($dealerId, 'dealer_stock_no', $v['dealer_stock_no']) ? null : $v['dealer_stock_no'];
        $slug = $this->generateUniqueSlug($dealerId, $v['year'], $v['make'], $v['model'], $v['variant'], $v['colour'],
            $stockNo ?? $v['stock_key']);
        $photos = json_encode($v['image_urls'], JSON_UNESCAPED_SLASHES);
        $this->pdo->prepare("
            INSERT INTO cars
                (uuid, dealer_id, uploaded_by_exec_id, slug, make, model, variant, year, price, mileage, condition_type,
                 body_type, colour, transmission, fuel_type, drivetrain, description, vin, engine_capacity_cc, doors, seats, power_kw,
                 mm_code, service_history, commission_type, commission_value, image_urls, source_image_urls, status,
                 source_platform, source_external_id, dealer_stock_no, import_id, last_imported_at, import_raw_payload,
                 created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active',
                    ?, ?, ?, ?, NOW(), ?, NOW(), NOW())
        ")->execute([
            generateUuidV4(), $dealerId, $execId, $slug, $v['make'], $v['model'], $v['variant'], $v['year'], $v['price'],
            $v['mileage'], $v['condition_type'], $v['body_type'], $v['colour'], $v['transmission'], $v['fuel_type'],
            $v['drivetrain'], $v['description'], $vin, $v['engine_capacity_cc'], $v['doors'], $v['seats'], $v['power_kw'],
            $v['mm_code'], $v['service_history'] ?? 'unknown', $commType, $commValue, $photos, $photos,
            $this->getSourceName(), $v['external_id'], $stockNo, $importId, $this->payload($v),
        ]);
    }

    /** Refresh a car from the copy. Commission and status are never touched. Photos only change when the copy has some. */
    private function updateCar(array $existing, int $dealerId, array $v, int $importId): void
    {
        $v = $this->vocabNames($v);   // the vehicle vocabulary (0033)
        $photos  = $v['image_urls'] !== [];
        $vin     = $existing['vin'] ?: ($this->takenAtDealer($dealerId, 'vin', $v['vin'], $existing['id']) ? null : $v['vin']);
        $stockNo = $this->takenAtDealer($dealerId, 'dealer_stock_no', $v['dealer_stock_no'], $existing['id'])
            ? $existing['stock_no'] : ($v['dealer_stock_no'] ?? $existing['stock_no']);
        $json = json_encode($v['image_urls'], JSON_UNESCAPED_SLASHES);
        $this->pdo->prepare("
            UPDATE cars SET
                make = ?, model = ?, variant = COALESCE(?, variant), year = ?, price = ?, mileage = ?, condition_type = ?,
                body_type = COALESCE(?, body_type), colour = COALESCE(?, colour),
                transmission = COALESCE(?, transmission), fuel_type = COALESCE(?, fuel_type),
                drivetrain = COALESCE(?, drivetrain), description = ?, vin = ?, dealer_stock_no = ?,
                engine_capacity_cc = COALESCE(?, engine_capacity_cc), doors = COALESCE(?, doors), seats = COALESCE(?, seats), power_kw = COALESCE(?, power_kw),
                mm_code = COALESCE(?, mm_code),
                " . ($v['service_history'] !== null ? "service_history = 'full'," : '') . "
                " . ($photos ? 'image_urls = ?, source_image_urls = ?,' : '') . "
                source_platform = ?, source_external_id = ?, import_id = ?, last_imported_at = NOW(),
                import_raw_payload = ?, updated_at = NOW()
            WHERE id = ? AND dealer_id = ?
        ")->execute(array_merge(
            [$v['make'], $v['model'], $v['variant'], $v['year'], $v['price'], $v['mileage'], $v['condition_type'],
             $v['body_type'], $v['colour'], $v['transmission'], $v['fuel_type'], $v['drivetrain'], $v['description'],
             $vin, $stockNo, $v['engine_capacity_cc'], $v['doors'], $v['seats'], $v['power_kw'], $v['mm_code']],
            $photos ? [$json, $json] : [],
            [$this->getSourceName(), $v['external_id'], $importId, $this->payload($v), $existing['id'], $dealerId]
        ));
    }
}
