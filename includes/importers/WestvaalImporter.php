<?php
/**
 * SalesDesk — Westvaal Motor Group importer (brand importer "westvaal", 0030).
 *
 * Imports a dealership's Westvaal branches' used and demo cars into it (one branch, or several since 4 Dec 2026:
 * one dealership per town, its departments being separate branches on Westvaal's site), from the shared copy of the group's
 * stock that the nightly job keeps in westvaal_stock (see includes/westvaal.php for why it works that way). No
 * network calls here, so an import takes a second or two and needs no "filling in details" step: photos, features
 * and specs were already read by the nightly job.
 *
 * Same rules as the Motus importer:
 *   - A car is matched by its Westvaal stock id (cars.dealer_stock_no / source_external_id).
 *   - Commission is set once, when a car is first imported; re-imports never change it.
 *   - Cars that leave the branch are marked sold (never deleted), and only when the copy is fresh (a complete crawl
 *     in the last SD_WESTVAAL_FRESH_HOURS hours). A car the dealership paused stays paused.
 *   - Photos are the site's own photo addresses (not copied to our server), like Motus.
 *   - Description lines that send the buyer straight to the dealership (phone numbers, email, "ask for …") are
 *     dropped, so enquiries come through the broker's desk.
 *
 * $sourceRef everywhere is the branches' NetDirector location ids (40 hex characters each), comma-separated. The run
 * is logged in vehicle_imports with source_ref 'westvaal:<id>[,<id>…]' (audit only from 0045). sync() records the
 * dealership's branches in westvaal_dealer_branches (0045): the branches given are its whole set from then on, and
 * cars at a branch it lets go are marked sold. Before 0045 a dealership can hold one branch, as before.
 */

declare(strict_types=1);

require_once __DIR__ . '/InventoryImporterInterface.php';
require_once __DIR__ . '/NormalizesVehicleFields.php';
require_once __DIR__ . '/PersistsVehicleImports.php';
require_once __DIR__ . '/WestvaalPageParser.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../westvaal.php';

class WestvaalImporter implements InventoryImporterInterface
{
    use NormalizesVehicleFields;
    use PersistsVehicleImports;

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance();
    }

    public function getSourceName(): string
    {
        return 'westvaal';
    }

    /** The branches' current cars in the shared copy (only cars whose own page has been read). */
    public function crawlDealership(string $sourceRef): array
    {
        $hashes = sdWestvaalParseBranches($sourceRef);
        if (!$hashes) {
            throw new InvalidArgumentException('Pick your Westvaal branch from the list.');
        }
        if (!sdWestvaalReady()) {
            throw new RuntimeException('Westvaal stock isn’t installed yet. A superadmin needs to run 0030 in Admin → Database updates.');
        }
        $ph = implode(',', array_fill(0, count($hashes), '?'));
        $s = $this->pdo->prepare("
            SELECT * FROM westvaal_stock
            WHERE branch_hash IN ({$ph}) AND gone_at IS NULL
            ORDER BY stock_id
        ");
        $s->execute($hashes);
        return $s->fetchAll();
    }

    public function parseVehicle(array $rawRow): array
    {
        $make  = trim((string) ($rawRow['make'] ?? ''));
        $model = trim((string) ($rawRow['model'] ?? ''));
        $year  = (int) ($rawRow['year'] ?? 0);
        if ($make === '' || $model === '') {
            throw new InvalidArgumentException('Missing make or model on the Westvaal car page.');
        }
        $maxYear = (int) date('Y') + 1;
        if ($year < 1990 || $year > $maxYear) {
            throw new InvalidArgumentException("Year missing or out of range (1990-{$maxYear}): {$year}");
        }
        $price = isset($rawRow['price']) ? (float) $rawRow['price'] : 0.0;
        if ($price <= 0) {
            throw new InvalidArgumentException('No price on the Westvaal car page.');
        }

        $description = WestvaalPageParser::cleanDescription($rawRow['description'] ?? null);
        $features    = json_decode((string) ($rawRow['features'] ?? '[]'), true) ?: [];
        if ($features) {
            $description = trim(($description ?? '') . "\n\nFeatures: " . implode(', ', $features));
        }
        $images = json_decode((string) ($rawRow['image_urls'] ?? '[]'), true) ?: [];
        $images = array_slice(array_values(array_filter($images, static fn($u) => is_string($u) && str_starts_with($u, 'https://'))),
            0, SD_IMPORT_MAX_PHOTOS);   // up to 30 (Sfiso, 5 Dec 2026)

        $fuel  = $this->normalizeFuelType((string) ($rawRow['fuel_type'] ?? ''));
        $trans = $this->normalizeTransmission((string) ($rawRow['transmission'] ?? ''));
        $body  = $this->normalizeBodyType((string) ($rawRow['body_type'] ?? ''));

        return [
            'make'               => $make,
            'model'              => $model,
            'variant'            => trim((string) ($rawRow['variant'] ?? '')) ?: null,
            'year'               => $year,
            'vin'                => null,   // not on the public pages
            'dealer_stock_no'    => (string) $rawRow['stock_id'],
            'price'              => $price,
            'mileage'            => isset($rawRow['mileage']) ? (int) $rawRow['mileage'] : null,
            'condition_type'     => ($rawRow['listing'] ?? '') === 'demo' ? 'demo' : 'used',
            'body_type'          => $body !== '' ? $body : null,
            'colour'             => trim((string) ($rawRow['colour'] ?? '')) ?: null,
            'transmission'       => $trans !== '' ? $trans : null,
            'fuel_type'          => $fuel !== '' ? $fuel : null,
            'drivetrain'         => null,
            'description'        => $description,
            'engine_capacity_cc' => isset($rawRow['engine_cc']) ? (int) $rawRow['engine_cc'] : null,
            'doors'              => isset($rawRow['doors']) ? (int) $rawRow['doors'] : null,
            'image_urls'         => $images,
            'source_url'         => (string) ($rawRow['url'] ?? ''),
            'branch_hash'        => (string) ($rawRow['branch_hash'] ?? ''),
            'branch_name'        => (string) ($rawRow['branch_name'] ?? ''),
            'listing'            => (string) ($rawRow['listing'] ?? ''),
        ];
    }

    /**
     * Import (or refresh) the branch for the dealership.
     * Options: initiated_by (user id, null = the nightly job), default_commission_type (fixed|percentage),
     * default_commission_value (> 0; for new cars only), exec_id (when a sales exec imports).
     */
    public function sync(int $dealerId, string $sourceRef, array $options = []): array
    {
        $initiatedBy = $options['initiated_by'] ?? null;
        $commType    = ($options['default_commission_type'] ?? 'fixed') === 'percentage' ? 'percentage' : 'fixed';
        $commValue   = (float) ($options['default_commission_value'] ?? 0);
        $execId      = $options['exec_id'] ?? null;
        if ($commValue <= 0) {
            throw new InvalidArgumentException('Please set a default commission. Westvaal pages don’t carry commission.');
        }
        if ($commType === 'percentage' && $commValue > 30) {
            throw new InvalidArgumentException('Default percentage commission must be 30% or less.');
        }
        $hashes = sdWestvaalParseBranches($sourceRef);
        if (!$hashes) {
            throw new InvalidArgumentException('Pick your Westvaal branch from the list.');
        }
        if (count($hashes) > 1 && !sdWestvaalLinksReady()) {
            throw new RuntimeException('One dealership can hold several Westvaal branches once database update 0045 has run. '
                . 'Pick one branch for now.');
        }
        if (count($hashes) > SD_WESTVAAL_MAX_BRANCHES) {
            throw new InvalidArgumentException('One dealership can hold up to ' . SD_WESTVAAL_MAX_BRANCHES . ' Westvaal branches.');
        }
        foreach ($hashes as $h) {
            $claimed = sdWestvaalBranchClaimedBy($h, $dealerId);
            if ($claimed !== null) {
                $name = sdWestvaalBranchNames([$h])[$h] ?? 'That branch';
                throw new RuntimeException("{$name} is already imported by {$claimed['company_name']}. Each Westvaal branch "
                    . 'can go into one SalesDesk dealership. Ask SalesDesk if it should move.');
            }
        }
        $sourceRef = implode(',', $hashes);

        $rows     = $this->crawlDealership($sourceRef);
        $importId = $this->createImportRun($dealerId, mb_substr(SD_WESTVAAL_REF_PREFIX . $sourceRef, 0, 255), $initiatedBy);
        $counts   = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $found    = [];   // cars already on SalesDesk that are on the site now
        $errors   = [];

        foreach ($rows as $i => $row) {
            try {
                $v = $this->parseVehicle($row);
                $existing = $this->findExistingCar($dealerId, null, $v['dealer_stock_no']);
                if ($existing !== null) {
                    $this->updateCar($existing['id'], $dealerId, $v, $importId);
                    $found[] = (int) $existing['id'];
                    $counts['updated']++;
                } else {
                    $this->insertCar($dealerId, $v, $commType, $commValue, $importId, $execId);
                    $counts['imported']++;
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                $label = trim(($row['year'] ?? '') . ' ' . ($row['name'] ?? $row['stock_id']));
                $msg   = $e instanceof PDOException && str_contains($e->getMessage(), 'uq_car_source')
                    ? 'This car is already listed by another SalesDesk dealership.'
                    : $e->getMessage();
                $errors[] = ['row' => $i + 1, 'message' => "{$label}: {$msg}"];
            }
        }

        sdWestvaalLinkBranches($dealerId, $hashes, $initiatedBy, true);
        $relisted   = sdImportRelist($dealerId, $found, $this->getSourceName());   // 0086: marked sold by an import, and back on the site
        $markedSold = sdWestvaalStatus()['fresh'] ? $this->markGoneAsSold($dealerId, $hashes) : 0;
        $this->completeImportRun($importId, count($rows), $counts, $errors);
        writeAuditLog('vehicle_import.completed', 'vehicle_import', $importId, null,
            ['source' => 'westvaal', 'dealer_id' => $dealerId, 'branches' => $hashes, 'total' => count($rows),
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
     * The dealership's active Westvaal cars that are no longer at one of its branches (gone from the site, moved to a
     * branch it doesn't hold, or missing from the copy) become sold. Paused cars are left alone. @return int how many
     */
    private function markGoneAsSold(int $dealerId, array $branchHashes): int
    {
        $ph = implode(',', array_fill(0, count($branchHashes), '?'));
        $s = $this->pdo->prepare("
            SELECT c.id FROM cars c
            LEFT JOIN westvaal_stock w ON w.stock_id = c.dealer_stock_no
            WHERE c.dealer_id = ? AND c.source_platform = 'westvaal' AND c.status = 'active'
              AND c.dealer_stock_no IS NOT NULL
              AND (w.stock_id IS NULL OR w.gone_at IS NOT NULL OR (w.branch_hash IS NOT NULL AND w.branch_hash NOT IN ({$ph})))
        ");
        $s->execute(array_merge([$dealerId], $branchHashes));
        $ids = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids) {
            return 0;
        }
        sdImportMarkSold($ids);
        writeAuditLog('vehicle_import.marked_sold', 'dealer', $dealerId, null,
            ['source' => 'westvaal', 'count' => count($ids), 'car_ids' => $ids], null);
        return count($ids);
    }

    private function payload(array $v): string
    {
        return json_encode(['source_url' => $v['source_url'], 'branch_hash' => $v['branch_hash'],
                            'branch_name' => $v['branch_name'], 'listing' => $v['listing']]);
    }

    private function insertCar(int $dealerId, array $v, string $commType, float $commValue, int $importId, ?int $execId): void
    {
        $v = $this->vocabNames($v);   // the vehicle vocabulary (0033)
        // A dealership over its business plan's dealership limit adds no NEW cars (existing ones still update).
        require_once __DIR__ . '/../plan_grace.php';
        sdAssertDealerCanList($dealerId);

        $slug = $this->generateUniqueSlug($dealerId, $v['year'], $v['make'], $v['model'], $v['variant'], $v['colour'], $v['dealer_stock_no']);
        $this->pdo->prepare("
            INSERT INTO cars
                (uuid, dealer_id, uploaded_by_exec_id, slug, make, model, variant, year, price, mileage, condition_type,
                 body_type, colour, transmission, fuel_type, drivetrain, description, vin, engine_capacity_cc, doors,
                 commission_type, commission_value, image_urls, source_image_urls, status,
                 source_platform, source_external_id, dealer_stock_no, import_id, last_imported_at, import_raw_payload,
                 created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active',
                    ?, ?, ?, ?, NOW(), ?, NOW(), NOW())
        ")->execute([
            generateUuidV4(), $dealerId, $execId, $slug, $v['make'], $v['model'], $v['variant'], $v['year'], $v['price'],
            $v['mileage'], $v['condition_type'], $v['body_type'], $v['colour'], $v['transmission'], $v['fuel_type'],
            $v['drivetrain'], $v['description'], $v['vin'], $v['engine_capacity_cc'], $v['doors'],
            $commType, $commValue, json_encode($v['image_urls']), json_encode($v['image_urls']),
            $this->getSourceName(), $v['dealer_stock_no'], $v['dealer_stock_no'], $importId, $this->payload($v),
        ]);
    }

    /**
     * Refresh a car from the copy. Commission and status are never touched here (a paused car stays so; sold: sdImportRelist(); a car
     * an import marked sold goes back on sale in sdImportRelist()). Photos only change when the copy has some.
     */
    private function updateCar(int $carId, int $dealerId, array $v, int $importId): void
    {
        $v = $this->vocabNames($v);   // the vehicle vocabulary (0033)
        $photos = $v['image_urls'] !== [];
        $this->pdo->prepare("
            UPDATE cars SET
                make = ?, model = ?, variant = COALESCE(?, variant), year = ?, price = ?, mileage = ?, condition_type = ?,
                body_type = COALESCE(?, body_type), colour = COALESCE(?, colour),
                transmission = COALESCE(?, transmission), fuel_type = COALESCE(?, fuel_type),
                description = ?, engine_capacity_cc = COALESCE(?, engine_capacity_cc), doors = COALESCE(?, doors),
                " . ($photos ? 'image_urls = ?, source_image_urls = ?,' : '') . "
                source_platform = ?, source_external_id = ?, import_id = ?, last_imported_at = NOW(),
                import_raw_payload = ?, updated_at = NOW()
            WHERE id = ? AND dealer_id = ?
        ")->execute(array_merge(
            [$v['make'], $v['model'], $v['variant'], $v['year'], $v['price'], $v['mileage'], $v['condition_type'],
             $v['body_type'], $v['colour'], $v['transmission'], $v['fuel_type'], $v['description'],
             $v['engine_capacity_cc'], $v['doors']],
            $photos ? [json_encode($v['image_urls']), json_encode($v['image_urls'])] : [],
            [$this->getSourceName(), $v['dealer_stock_no'], $importId, $this->payload($v), $carId, $dealerId]
        ));
    }
}
