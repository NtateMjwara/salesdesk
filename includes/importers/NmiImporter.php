<?php
/**
 * SalesDesk — NMI importer (brand importer "nmi", 0058).
 *
 * Imports one NMI dealership's cars into a SalesDesk dealership, from the copy the nightly job keeps in nmi_stock
 * (includes/nmi.php): its used cars on MyWheels and its new cars on NMI's brand sites. No network calls here.
 *
 * Same rules as the other brand importers (docs/decisions/brand-importers.md):
 *   - Commission is set once, when a car is first imported; re-imports never change it. Two amounts per dealership:
 *     brand-new cars, and used and demo cars. Every MyWheels car is used (Sfiso, 10 Dec 2026, as MyWheels labels them).
 *   - Cars that leave the dealership on NMI's sites are marked sold (never deleted), only when the copy is fresh. A car
 *     the dealership paused stays paused.
 *   - Photos are NMI's own photo addresses (content.nmi.co.za; not copied to our server), up to 30.
 *   - Sentences that send the buyer straight to the dealership are dropped (CleansSourceText).
 *
 * A car is keyed by its VIN and its NMI dealership (cars.source_external_id = '<vin>:<nmi dealer id>'; the site entry
 * when a page has no VIN), so the same car on two of NMI's sites (the Audi dealerships share their new stock) is listed
 * once. $sourceRef is the NMI dealer id ('nmi:<id>' in vehicle_imports).
 */

declare(strict_types=1);

require_once __DIR__ . '/InventoryImporterInterface.php';
require_once __DIR__ . '/NormalizesVehicleFields.php';
require_once __DIR__ . '/PersistsVehicleImports.php';
require_once __DIR__ . '/CleansSourceText.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../nmi.php';

class NmiImporter implements InventoryImporterInterface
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
        return 'nmi';
    }

    /** The dealership's current cars in the copy (only cars whose page has been read). */
    public function crawlDealership(string $sourceRef): array
    {
        $branchId = (int) $sourceRef;
        if ($branchId <= 0) {
            throw new InvalidArgumentException('Pick your NMI dealership from the list.');
        }
        if (!sdNmiReady()) {
            throw new RuntimeException('NMI stock isn’t installed yet. A superadmin needs to run 0058 in Admin → Database updates.');
        }
        // New-car entries first, so a car on both lists counts as new; one entry per VIN (the Audi sites share their new stock).
        $s = $this->pdo->prepare("SELECT * FROM nmi_stock WHERE nmi_dealer_id = ? AND " . sdNmiImportableSql() . " ORDER BY listing = 'new' DESC, stock_key");
        $s->execute([$branchId]);
        $out = $seen = [];
        foreach ($s->fetchAll() as $r) {
            $k = ($r['vin'] ?? '') !== '' ? strtolower((string) $r['vin']) : (string) $r['stock_key'];
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = $r;
            }
        }
        return $out;
    }

    public function parseVehicle(array $rawRow): array
    {
        $make  = trim((string) ($rawRow['make'] ?? ''));
        $model = trim((string) ($rawRow['model'] ?? ''));
        $year  = (int) ($rawRow['year'] ?? 0);
        if ($make === '' || $model === '') {
            throw new InvalidArgumentException('Missing make or model on the NMI car page.');
        }
        $maxYear = (int) date('Y') + 1;
        if ($year < 1990 || $year > $maxYear) {
            throw new InvalidArgumentException("Year missing or out of range (1990-{$maxYear}): {$year}");
        }
        $price = isset($rawRow['price']) ? (float) $rawRow['price'] : 0.0;
        if ($price <= 0) {
            throw new InvalidArgumentException('No price on the NMI car page.');
        }
        $condition = ($rawRow['listing'] ?? '') === 'new' ? 'new' : 'used';   // every MyWheels car is used (Sfiso, 10 Dec 2026)
        $variant   = trim((string) ($rawRow['variant'] ?? ''));
        $images = json_decode((string) ($rawRow['image_urls'] ?? '[]'), true) ?: [];
        $images = array_slice(array_values(array_filter($images, static fn($u) => is_string($u) && str_starts_with($u, SD_NMI_PHOTO_HOST))),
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
            'vin'                => ($rawRow['vin'] ?? '') !== '' ? (string) $rawRow['vin'] : null,
            'dealer_stock_no'    => ($rawRow['vehicle_id'] ?? '') !== '' ? mb_substr((string) $rawRow['vehicle_id'], 0, 50) : null,
            'external_id'        => self::externalId($rawRow),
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
            'mm_code'            => null,
            'service_history'    => stripos((string) ($rawRow['service_history'] ?? ''), 'full') !== false ? 'full' : null,
            'image_urls'         => $images,
            'source_url'         => (string) ($rawRow['url'] ?? ''),
            'branch_id'          => (int) $rawRow['nmi_dealer_id'],
            'branch_name'        => (string) (sdNmiBranchNames([(int) $rawRow['nmi_dealer_id']])[(int) $rawRow['nmi_dealer_id']] ?? ''),
            'stock_key'          => (string) $rawRow['stock_key'],
        ];
    }

    /**
     * Import (or refresh) an NMI dealership's cars into a SalesDesk dealership.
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
        $err = sdNmiCommissionError($usedType, $usedValue, $newType, $newValue);
        if ($err !== '') {
            throw new InvalidArgumentException($err);
        }
        $branchId = (int) $sourceRef;
        if ($branchId <= 0) {
            throw new InvalidArgumentException('Pick your NMI dealership from the list.');
        }
        $claimed = sdNmiBranchClaimedBy($branchId, $dealerId);
        if ($claimed !== null) {
            $name = sdNmiBranchNames([$branchId])[$branchId] ?? 'That NMI dealership';
            throw new RuntimeException("{$name} is already listed by {$claimed['company_name']}. Each NMI dealership can go into "
                . 'one SalesDesk dealership. Ask SalesDesk if it should move.');
        }

        $rows     = $this->crawlDealership((string) $branchId);
        $importId = $this->createImportRun($dealerId, SD_NMI_REF_PREFIX . $branchId, $initiatedBy);
        $counts   = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $found    = [];   // cars already on SalesDesk that are on the site now
        $errors   = [];

        foreach ($rows as $i => $row) {
            try {
                $v = $this->parseVehicle($row);
                $existing = $this->findNmiCar($dealerId, $v['external_id'], $v['vin']);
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
                $label = trim(($row['year'] ?? '') . ' ' . ($row['make'] ?? '') . ' ' . ($row['model'] ?? '') . ' (' . ($row['vin'] ?: $row['stock_key']) . ')');
                $msg   = $e instanceof PDOException && str_contains($e->getMessage(), 'uq_car_source')
                    ? 'This car is already listed by another SalesDesk dealership.'
                    : $e->getMessage();
                $errors[] = ['row' => $i + 1, 'message' => "{$label}: {$msg}"];
            }
        }

        sdNmiLinkBranch($dealerId, $branchId, $initiatedBy);
        $relisted   = sdImportRelist($dealerId, $found, $this->getSourceName());   // 0086: marked sold by an import, and back on the site
        $markedSold = sdNmiStatus()['fresh'] ? $this->markGoneAsSold($dealerId, $branchId) : 0;
        $this->completeImportRun($importId, count($rows), $counts, $errors);
        writeAuditLog('vehicle_import.completed', 'vehicle_import', $importId, null,
            ['source' => 'nmi', 'dealer_id' => $dealerId, 'nmi_dealer_id' => $branchId, 'total' => count($rows),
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

    /** cars.source_external_id for a copy row: '<vin>:<nmi dealer id>', or the site entry when the page has no VIN. */
    private static function externalId(array $row): string
    {
        $key = ($row['vin'] ?? '') !== '' ? strtolower((string) $row['vin']) : (string) $row['stock_key'];
        return mb_substr($key, 0, 60) . ':' . (int) $row['nmi_dealer_id'];
    }

    /**
     * The dealership's copy of an NMI car: by its key; else, by VIN, a car the dealership listed some other way (by hand
     * or CSV), which NMI's stock then takes over. Never another NMI car by VIN.
     * @return array{id:int, vin:?string, stock_no:?string}|null
     */
    private function findNmiCar(int $dealerId, string $externalId, ?string $vin): ?array
    {
        $s = $this->pdo->prepare("
            SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND source_platform = 'nmi' AND source_external_id = ? LIMIT 1
        ");
        $s->execute([$dealerId, $externalId]);
        $r = $s->fetch();
        if (!$r && $vin !== null) {
            $s = $this->pdo->prepare("SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND vin = ? AND source_platform <> 'nmi' LIMIT 1");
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
     * The dealership's active NMI cars that aren't at its NMI dealership any more (gone from the sites, or moved to
     * another NMI dealership) become sold. Paused cars are left alone. @return int how many
     */
    private function markGoneAsSold(int $dealerId, int $branchId): int
    {
        $current = [];
        foreach ($this->crawlDealership((string) $branchId) as $row) {
            $current[self::externalId($row)] = true;
        }
        $c = $this->pdo->prepare("SELECT id, source_external_id FROM cars WHERE dealer_id = ? AND source_platform = 'nmi' AND status = 'active'");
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
            ['source' => 'nmi', 'count' => count($ids), 'car_ids' => array_slice($ids, 0, 500)], null);
        return count($ids);
    }

    private function payload(array $v): string
    {
        return json_encode(['source_url' => $v['source_url'], 'nmi_dealer_id' => $v['branch_id'], 'dealer_name' => $v['branch_name'],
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
