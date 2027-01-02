<?php
/**
 * SalesDesk — CFAO Mobility importer (brand importer "cfao", 0047).
 *
 * Imports one CFAO brand branch's cars and bakkies (new, used and demo) into a SalesDesk dealership, from the copy the
 * nightly job keeps in cfao_stock (includes/cfao.php). No network calls here.
 *
 * Same rules as the other brand importers (docs/decisions/brand-importers.md):
 *   - Commission is set once, when a car is first imported; re-imports never change it. Two amounts per dealership:
 *     brand-new cars, and used and demo cars.
 *   - Cars that leave the branch on CFAO's site are marked sold (never deleted), only when the copy is fresh. A car the
 *     dealership paused stays paused.
 *   - Photos are the original photo addresses (CFAO’s CloudFront or the brand’s stock server; not copied to our
 *     server; not CFAO’s AI-edited versions), up to 30.
 *   - Sentences that send the buyer straight to the dealership are dropped (CleansSourceText).
 *
 * A car is keyed by its CFAO stock number and its branch (cars.source_external_id = '<stock key>:<branch id>'), so a
 * car CFAO moves to another branch leaves the first one's listings (marked sold) and is listed afresh at the second.
 * $sourceRef is the CFAO branch id. Runs are logged in vehicle_imports with source_ref 'cfao:<id>'.
 */

declare(strict_types=1);

require_once __DIR__ . '/InventoryImporterInterface.php';
require_once __DIR__ . '/NormalizesVehicleFields.php';
require_once __DIR__ . '/PersistsVehicleImports.php';
require_once __DIR__ . '/CleansSourceText.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../cfao.php';

class CfaoImporter implements InventoryImporterInterface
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
        return 'cfao';
    }

    /** The branch's current cars and bakkies in the copy (only cars whose page has been read). */
    public function crawlDealership(string $sourceRef): array
    {
        $branchId = (int) $sourceRef;
        if ($branchId <= 0) {
            throw new InvalidArgumentException('Pick your CFAO branch from the list.');
        }
        if (!sdCfaoReady()) {
            throw new RuntimeException('CFAO stock isn’t installed yet. A superadmin needs to run 0047 in Admin → Database updates.');
        }
        $s = $this->pdo->prepare("SELECT * FROM cfao_stock WHERE branch_id = ? AND " . sdCfaoImportableSql() . " ORDER BY stock_key");
        $s->execute([$branchId]);
        return $s->fetchAll();
    }

    public function parseVehicle(array $rawRow): array
    {
        $make  = trim((string) ($rawRow['make'] ?? ''));
        $model = trim((string) ($rawRow['model'] ?? ''));
        $year  = (int) ($rawRow['year'] ?? 0);
        if ($make === '' || $model === '') {
            throw new InvalidArgumentException('Missing make or model on the CFAO car page.');
        }
        $maxYear = (int) date('Y') + 1;
        if ($year < 1990 || $year > $maxYear) {
            throw new InvalidArgumentException("Year missing or out of range (1990-{$maxYear}): {$year}");
        }
        $price = isset($rawRow['price']) ? (float) $rawRow['price'] : 0.0;
        if ($price <= 0) {
            throw new InvalidArgumentException('No price on the CFAO car page (price on application).');
        }
        $condition = in_array($rawRow['condition_type'] ?? '', ['new', 'used', 'demo'], true) ? (string) $rawRow['condition_type'] : null;
        if ($condition === null) {
            throw new InvalidArgumentException('The CFAO car page doesn’t say whether the car is new, used or demo.');
        }

        $description = self::cleanText($rawRow['description'] ?? null);
        $features    = json_decode((string) ($rawRow['features'] ?? '[]'), true) ?: [];
        if ($features) {
            $description = trim(($description ?? '') . "\n\nFeatures: " . implode(', ', $features) . '.');
        }
        $images = json_decode((string) ($rawRow['image_urls'] ?? '[]'), true) ?: [];
        $images = array_slice(array_values(array_filter($images, static fn($u) => sdCfaoPhotoUrl($u) !== null)),
            0, SD_IMPORT_MAX_PHOTOS);

        $fuel   = $this->normalizeFuelType((string) ($rawRow['fuel_type'] ?? ''));
        $trans  = $this->normalizeTransmission((string) ($rawRow['transmission'] ?? ''));
        $drive  = $this->normalizeDrivetrain((string) ($rawRow['drive'] ?? ''));
        $body   = $this->normalizeBodyType((string) ($rawRow['body_type'] ?? ''));
        $colour = trim((string) ($rawRow['colour'] ?? ''));
        if ($colour !== '' && mb_strtoupper($colour) === $colour) {
            $colour = mb_convert_case(mb_strtolower($colour), MB_CASE_TITLE);
        }
        $variant = trim((string) ($rawRow['variant'] ?? ''));

        return [
            'make'               => $make,
            'model'              => $model,
            'variant'            => $variant !== '' ? $variant : null,
            'year'               => $year,
            'vin'                => ($rawRow['vin'] ?? '') !== '' ? (string) $rawRow['vin'] : null,
            'dealer_stock_no'    => ($rawRow['stock_number'] ?? '') !== '' ? mb_substr((string) $rawRow['stock_number'], 0, 50) : null,
            'external_id'        => mb_substr((string) $rawRow['stock_key'], 0, 80) . ':' . (int) $rawRow['branch_id'],
            'price'              => $price,
            'mileage'            => isset($rawRow['mileage']) ? (int) $rawRow['mileage'] : null,
            'condition_type'     => $condition,
            'body_type'          => $body !== '' ? $body : null,
            'colour'             => $colour !== '' ? $colour : null,
            'transmission'       => $trans !== '' ? $trans : null,
            'fuel_type'          => $fuel !== '' ? $fuel : null,
            'drivetrain'         => $drive !== '' ? $drive : null,
            'description'        => $description !== '' ? $description : null,
            'engine_capacity_cc' => isset($rawRow['engine_cc']) ? (int) $rawRow['engine_cc'] : null,
            'doors'              => isset($rawRow['doors']) ? (int) $rawRow['doors'] : null,
            'seats'              => isset($rawRow['seats']) ? (int) $rawRow['seats'] : null,
            'mm_code'            => ($rawRow['mm_code'] ?? '') !== '' ? (string) $rawRow['mm_code'] : null,
            'service_history'    => (int) ($rawRow['service_history'] ?? 0) === 1 ? 'full' : null,
            'image_urls'         => $images,
            'source_url'         => (string) ($rawRow['url'] ?? ''),
            'branch_id'          => (int) $rawRow['branch_id'],
            'branch_name'        => (string) ($rawRow['branch_name'] ?? ''),
            'stock_key'          => (string) $rawRow['stock_key'],
        ];
    }

    /**
     * Import (or refresh) a CFAO branch's cars into a SalesDesk dealership.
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
        $err = sdCfaoCommissionError($usedType, $usedValue, $newType, $newValue);
        if ($err !== '') {
            throw new InvalidArgumentException($err);
        }
        $branchId = (int) $sourceRef;
        if ($branchId <= 0) {
            throw new InvalidArgumentException('Pick your CFAO branch from the list.');
        }
        $claimed = sdCfaoBranchClaimedBy($branchId, $dealerId);
        if ($claimed !== null) {
            $name = sdCfaoBranchNames([$branchId])[$branchId] ?? 'That CFAO branch';
            throw new RuntimeException("{$name} is already listed by {$claimed['company_name']}. Each CFAO branch can go into "
                . 'one SalesDesk dealership. Ask SalesDesk if it should move.');
        }

        $rows     = $this->crawlDealership((string) $branchId);
        $importId = $this->createImportRun($dealerId, SD_CFAO_REF_PREFIX . $branchId, $initiatedBy);
        $counts   = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $found    = [];   // cars already on SalesDesk that are on the site now
        $errors   = [];

        foreach ($rows as $i => $row) {
            try {
                $v = $this->parseVehicle($row);
                $existing = $this->findCfaoCar($dealerId, $v['external_id'], $v['vin']);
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

        sdCfaoLinkBranch($dealerId, $branchId, $initiatedBy);
        $relisted   = sdImportRelist($dealerId, $found, $this->getSourceName());   // 0086: marked sold by an import, and back on the site
        $markedSold = sdCfaoStatus()['fresh'] ? $this->markGoneAsSold($dealerId, $branchId) : 0;
        $this->completeImportRun($importId, count($rows), $counts, $errors);
        writeAuditLog('vehicle_import.completed', 'vehicle_import', $importId, null,
            ['source' => 'cfao', 'dealer_id' => $dealerId, 'branch_id' => $branchId, 'total' => count($rows),
             'marked_sold' => $markedSold, 'relisted' => $relisted, ...$counts], $initiatedBy);

        return [
            'import_id'   => $importId,
            'total'       => count($rows),
            'imported'    => $counts['imported'],
            'updated'     => $counts['updated'],
            'skipped'     => $counts['skipped'],
            'failed'      => $counts['failed'],
            'errors'      => $errors,
            'marked_sold' => $markedSold,
            'relisted'    => $relisted,
        ];
    }

    /**
     * The dealership's copy of a CFAO car: by its CFAO key; else, by VIN, a car the dealership listed some other way
     * (by hand or CSV), which CFAO's stock then takes over. Never another CFAO car by VIN.
     * @return array{id:int, vin:?string, stock_no:?string}|null
     */
    private function findCfaoCar(int $dealerId, string $externalId, ?string $vin): ?array
    {
        $s = $this->pdo->prepare("
            SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND source_platform = 'cfao' AND source_external_id = ? LIMIT 1
        ");
        $s->execute([$dealerId, $externalId]);
        $r = $s->fetch();
        if (!$r && $vin !== null) {
            $s = $this->pdo->prepare("SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND vin = ? AND source_platform <> 'cfao' LIMIT 1");
            $s->execute([$dealerId, $vin]);
            $r = $s->fetch();
        }
        return $r ? ['id' => (int) $r['id'], 'vin' => $r['vin'], 'stock_no' => $r['dealer_stock_no']] : null;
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
     * The dealership's active CFAO cars that aren't at its CFAO branch any more (gone from the site, moved branch, or
     * no longer a car or bakkie) become sold. Paused cars are left alone. @return int how many
     */
    private function markGoneAsSold(int $dealerId, int $branchId): int
    {
        $s = $this->pdo->prepare("SELECT stock_key FROM cfao_stock WHERE branch_id = ? AND " . sdCfaoImportableSql());
        $s->execute([$branchId]);
        $current = [];
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $key) {
            $current[mb_substr((string) $key, 0, 80) . ':' . $branchId] = true;
        }
        $c = $this->pdo->prepare("SELECT id, source_external_id FROM cars WHERE dealer_id = ? AND source_platform = 'cfao' AND status = 'active'");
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
            ['source' => 'cfao', 'count' => count($ids), 'car_ids' => array_slice($ids, 0, 500)], null);
        return count($ids);
    }

    private function payload(array $v): string
    {
        return json_encode(['source_url' => $v['source_url'], 'branch_id' => $v['branch_id'], 'branch_name' => $v['branch_name'],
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
                 body_type, colour, transmission, fuel_type, drivetrain, description, vin, engine_capacity_cc, doors, seats,
                 mm_code, service_history, commission_type, commission_value, image_urls, source_image_urls, status,
                 source_platform, source_external_id, dealer_stock_no, import_id, last_imported_at, import_raw_payload,
                 created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active',
                    ?, ?, ?, ?, NOW(), ?, NOW(), NOW())
        ")->execute([
            generateUuidV4(), $dealerId, $execId, $slug, $v['make'], $v['model'], $v['variant'], $v['year'], $v['price'],
            $v['mileage'], $v['condition_type'], $v['body_type'], $v['colour'], $v['transmission'], $v['fuel_type'],
            $v['drivetrain'], $v['description'], $vin, $v['engine_capacity_cc'], $v['doors'], $v['seats'],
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
                engine_capacity_cc = COALESCE(?, engine_capacity_cc), doors = COALESCE(?, doors), seats = COALESCE(?, seats),
                mm_code = COALESCE(?, mm_code),
                " . ($v['service_history'] !== null ? "service_history = 'full'," : '') . "
                " . ($photos ? 'image_urls = ?, source_image_urls = ?,' : '') . "
                source_platform = ?, source_external_id = ?, import_id = ?, last_imported_at = NOW(),
                import_raw_payload = ?, updated_at = NOW()
            WHERE id = ? AND dealer_id = ?
        ")->execute(array_merge(
            [$v['make'], $v['model'], $v['variant'], $v['year'], $v['price'], $v['mileage'], $v['condition_type'],
             $v['body_type'], $v['colour'], $v['transmission'], $v['fuel_type'], $v['drivetrain'], $v['description'],
             $vin, $stockNo, $v['engine_capacity_cc'], $v['doors'], $v['seats'], $v['mm_code']],
            $photos ? [$json, $json] : [],
            [$this->getSourceName(), $v['external_id'], $importId, $this->payload($v), $existing['id'], $dealerId]
        ));
    }
}
