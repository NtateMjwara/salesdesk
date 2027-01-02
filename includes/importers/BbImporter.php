<?php
/**
 * SalesDesk — BB Motor Group importer (brand importer "bb", 0060).
 *
 * Imports one BB branch's used cars into a SalesDesk dealership, from the copy the nightly job keeps in bb_stock
 * (includes/bb.php): the cars its dealership sites show, each car once (owned by the branch whose sites show it most).
 * No network calls here.
 *
 * Same rules as the other brand importers (docs/decisions/brand-importers.md):
 *   - Commission is set once, when a car is first imported; re-imports never change it. One amount per dealership:
 *     every BB car is used (Sfiso, 10 Dec 2026).
 *   - Cars that leave the branch's sites are marked sold (never deleted), only when the copy is fresh. A car the
 *     dealership paused stays paused.
 *   - Photos are BB's own photo addresses on its sites (not copied to our server), up to 30. A car with no photos isn't
 *     listed, and one already listed without photos is deleted unless it has a lead or a paid listing (as for Motus).
 *   - Sentences that send the buyer straight to the dealership are dropped (CleansSourceText).
 *
 * A car is keyed by the end of its page address and its branch (cars.source_external_id = '<car key>:<branch code>').
 * $sourceRef is the BB branch code ('bb:<code>' in vehicle_imports).
 */

declare(strict_types=1);

require_once __DIR__ . '/InventoryImporterInterface.php';
require_once __DIR__ . '/NormalizesVehicleFields.php';
require_once __DIR__ . '/PersistsVehicleImports.php';
require_once __DIR__ . '/CleansSourceText.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../bb.php';

class BbImporter implements InventoryImporterInterface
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
        return 'bb';
    }

    /** The dealership's current cars in the copy (only cars whose page has been read). */
    public function crawlDealership(string $sourceRef): array
    {
        $branchId = (int) $sourceRef;
        if ($branchId <= 0) {
            throw new InvalidArgumentException('Pick your BB branch from the list.');
        }
        if (!sdBbReady()) {
            throw new RuntimeException('BB stock isn’t installed yet. A superadmin needs to run 0060 in Admin → Database updates.');
        }
        $s = $this->pdo->prepare("SELECT * FROM bb_stock WHERE branch_code = ? AND " . sdBbImportableSql() . " ORDER BY car_key");
        $s->execute([$branchId]);
        return $s->fetchAll();
    }

    public function parseVehicle(array $rawRow): array
    {
        $make  = trim((string) ($rawRow['make'] ?? ''));
        $model = trim((string) ($rawRow['model'] ?? ''));
        $year  = (int) ($rawRow['year'] ?? 0);
        if ($make === '' || $model === '') {
            throw new InvalidArgumentException('Missing make or model on the BB car page.');
        }
        $maxYear = (int) date('Y') + 1;
        if ($year < 1990 || $year > $maxYear) {
            throw new InvalidArgumentException("Year missing or out of range (1990-{$maxYear}): {$year}");
        }
        $price = isset($rawRow['price']) ? (float) $rawRow['price'] : 0.0;
        if ($price <= 0) {
            throw new InvalidArgumentException('No price on the BB car page.');
        }
        $condition = 'used';                                           // every BB car is used (Sfiso, 10 Dec 2026)
        // The page title holds model and variant together ("TEKTON 1.0T VISIA MT"). The vehicle names split it when they
        // know the model (on import, vocabNames()); when they don't, the first word is the model and the rest the variant.
        $variant = '';
        $words   = preg_split('/\s+/u', $model) ?: [$model];
        if (count($words) > 1 && function_exists('sdVocabNormalise') && sdVocabReady()
            && !sdVocabNormalise($make, $model, '')['model_known']) {
            $first   = array_shift($words);
            $model   = mb_strlen($first) > 3 && mb_strtoupper($first) === $first ? mb_convert_case(mb_strtolower($first), MB_CASE_TITLE) : $first;
            $variant = implode(' ', $words);
        }
        $images = json_decode((string) ($rawRow['image_urls'] ?? '[]'), true) ?: [];
        $images = array_slice(array_values(array_filter($images, static fn($u) => is_string($u) && str_starts_with($u, 'https://')
                && str_contains($u, '/wp-content/uploads/'))),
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
        if ($colour !== '' && mb_strtoupper($colour) === $colour) {
            $colour = mb_convert_case(mb_strtolower($colour), MB_CASE_TITLE);
        }
        $description = self::cleanText($rawRow['description'] ?? null);

        return [
            'make'               => $make,
            'model'              => $model,
            'variant'            => $variant !== '' ? mb_substr($variant, 0, 150) : null,
            'year'               => $year,
            'vin'                => ($rawRow['vin'] ?? '') !== '' && strlen((string) $rawRow['vin']) === 17 ? (string) $rawRow['vin'] : null,
            'dealer_stock_no'    => ($rawRow['stock_number'] ?? '') !== '' ? mb_substr((string) $rawRow['stock_number'], 0, 50) : null,
            'external_id'        => mb_substr((string) $rawRow['car_key'], 0, 80) . ':' . (int) $rawRow['branch_code'],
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
            'mm_code'            => preg_match('/^(?!0+$)\d{5,8}$/', (string) ($rawRow['mm_code'] ?? '')) ? (string) $rawRow['mm_code'] : null,
            'service_history'    => stripos((string) ($rawRow['service_history'] ?? ''), 'full') !== false ? 'full' : null,
            'image_urls'         => $images,
            'source_url'         => (string) ($rawRow['url'] ?? ''),
            'branch_id'          => (int) $rawRow['branch_code'],
            'branch_name'        => (string) (sdBbBranchNames([(int) $rawRow['branch_code']])[(int) $rawRow['branch_code']] ?? ''),
            'stock_key'          => (string) $rawRow['car_key'],
        ];
    }

    /**
     * Import (or refresh) a BB branch's cars into a SalesDesk dealership.
     * Options: initiated_by (user id, null = the nightly job), used_commission_type/value (> 0, for cars imported for
     * the first time; every BB car is used, so there's one commission); exec_id.
     */
    public function sync(int $dealerId, string $sourceRef, array $options = []): array
    {
        $initiatedBy = $options['initiated_by'] ?? null;
        $usedType  = ($options['used_commission_type'] ?? 'fixed') === 'percentage' ? 'percentage' : 'fixed';
        $usedValue = (float) ($options['used_commission_value'] ?? 0);
        $execId    = $options['exec_id'] ?? null;
        $err = sdBbCommissionError($usedType, $usedValue);
        if ($err !== '') {
            throw new InvalidArgumentException($err);
        }
        $branchId = (int) $sourceRef;
        if ($branchId <= 0) {
            throw new InvalidArgumentException('Pick your BB branch from the list.');
        }
        $claimed = sdBbBranchClaimedBy($branchId, $dealerId);
        if ($claimed !== null) {
            $name = sdBbBranchNames([$branchId])[$branchId] ?? 'That BB branch';
            throw new RuntimeException("{$name} is already listed by {$claimed['company_name']}. Each BB branch can go into "
                . 'one SalesDesk dealership. Ask SalesDesk if it should move.');
        }

        $rows     = $this->crawlDealership((string) $branchId);
        $importId = $this->createImportRun($dealerId, SD_BB_REF_PREFIX . $branchId, $initiatedBy);
        $counts   = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $found    = [];   // cars already on SalesDesk that are on the site now
        $removed  = 0;                                                // listed cars without photos, deleted
        $errors   = [];

        foreach ($rows as $i => $row) {
            try {
                $v = $this->parseVehicle($row);
                $existing = $this->findBbCar($dealerId, $v['external_id'], $v['vin']);
                if ($v['image_urls'] === []) {
                    // Sfiso, 10 Dec 2026 (as for Motus): a car with no photos isn't listed, and one already listed without
                    // photos is deleted. It's listed once its photos are up.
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
                    [$t, $val] = [$usedType, $usedValue];
                    $this->insertCar($dealerId, $v, $t, $val, $importId, $execId);
                    $counts['imported']++;
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                $label = trim(($row['year'] ?? '') . ' ' . ($row['make'] ?? '') . ' ' . ($row['model'] ?? '') . ' (' . ($row['stock_number'] ?: $row['car_key']) . ')');
                $msg   = $e instanceof PDOException && str_contains($e->getMessage(), 'uq_car_source')
                    ? 'This car is already listed by another SalesDesk dealership.'
                    : $e->getMessage();
                $errors[] = ['row' => $i + 1, 'message' => "{$label}: {$msg}"];
            }
        }

        sdBbLinkBranch($dealerId, $branchId, $initiatedBy);
        $relisted   = sdImportRelist($dealerId, $found, $this->getSourceName());   // 0086: marked sold by an import, and back on the site
        $markedSold = sdBbStatus()['fresh'] ? $this->markGoneAsSold($dealerId, $branchId) : 0;
        $this->completeImportRun($importId, count($rows), $counts, $errors);
        writeAuditLog('vehicle_import.completed', 'vehicle_import', $importId, null,
            ['source' => 'bb', 'dealer_id' => $dealerId, 'branch_code' => $branchId, 'total' => count($rows),
             'marked_sold' => $markedSold, 'relisted' => $relisted, ...$counts], $initiatedBy);

        return [
            'import_id'   => $importId,
            'total'       => count($rows),
            'imported'    => $counts['imported'],
            'updated'     => $counts['updated'],
            'skipped'     => $counts['skipped'],                         // cars with no photos
            'removed'     => $removed,
            'failed'      => $counts['failed'],
            'errors'      => $errors,
            'marked_sold' => $markedSold,
            'relisted'    => $relisted,
        ];
    }

    /**
     * The dealership's copy of a BB car: by its key; else, by VIN, a car the dealership listed some other way (by hand or
     * CSV), which BB's stock then takes over. Never another BB car by VIN.
     * @return array{id:int, vin:?string, stock_no:?string}|null
     */
    private function findBbCar(int $dealerId, string $externalId, ?string $vin): ?array
    {
        $s = $this->pdo->prepare("
            SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND source_platform = 'bb' AND source_external_id = ? LIMIT 1
        ");
        $s->execute([$dealerId, $externalId]);
        $r = $s->fetch();
        if (!$r && $vin !== null) {
            $s = $this->pdo->prepare("SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND vin = ? AND source_platform <> 'bb' LIMIT 1");
            $s->execute([$dealerId, $vin]);
            $r = $s->fetch();
        }
        return $r ? ['id' => (int) $r['id'], 'vin' => $r['vin'], 'stock_no' => $r['dealer_stock_no']] : null;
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
            WHERE c.id = ? AND c.dealer_id = ? AND c.source_platform = 'bb' AND COALESCE(JSON_LENGTH(c.image_urls), 0) = 0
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
            error_log('[SalesDesk bb] couldn’t delete car ' . $carId . ' without photos: ' . $e->getMessage());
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
     * The dealership's active BB cars that aren't at its BB branch any more (gone from BB's sites, or moved to another
     * branch) become sold. Paused cars are left alone. @return int how many
     */
    private function markGoneAsSold(int $dealerId, int $branchId): int
    {
        $s = $this->pdo->prepare("SELECT car_key FROM bb_stock WHERE branch_code = ? AND " . sdBbImportableSql());
        $s->execute([$branchId]);
        $current = [];
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $key) {
            $current[mb_substr((string) $key, 0, 80) . ':' . $branchId] = true;
        }
        $c = $this->pdo->prepare("SELECT id, source_external_id FROM cars WHERE dealer_id = ? AND source_platform = 'bb' AND status = 'active'");
        $c->execute([$dealerId]);
        $ids = [];
        foreach ($c->fetchAll() as $car) {
            if (!isset($current[(string) $car['source_external_id']])) {
                $ids[] = (int) $car['id'];
            }
        }
        if (!$ids) {
            return 0;
        }
        sdImportMarkSold($ids);
        writeAuditLog('vehicle_import.marked_sold', 'dealer', $dealerId, null,
            ['source' => 'bb', 'count' => count($ids), 'car_ids' => array_slice($ids, 0, 500)], null);
        return count($ids);
    }

    private function payload(array $v): string
    {
        return json_encode(['source_url' => $v['source_url'], 'branch_code' => $v['branch_id'], 'dealer_name' => $v['branch_name'],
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
