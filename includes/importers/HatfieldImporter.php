<?php
/**
 * SalesDesk — Hatfield Motor Group importer (brand importer "hatfield", 0046).
 *
 * Imports one Hatfield dealership's new, used and demo cars into a SalesDesk dealership, from the copy of the group's
 * stock that the nightly job keeps in hatfield_stock (includes/hatfield.php). No network calls here: photos, specs
 * and VINs were already read, so an import takes a few seconds.
 *
 * Same rules as the other brand importers (docs/decisions/brand-importers.md):
 *   - Commission is set once, when a car is first imported; re-imports never change it. Hatfield has two amounts per
 *     dealership: one for brand-new cars, one for used and demo cars (Sfiso, 4 Dec 2026).
 *   - Cars that leave the dealership on Hatfield's site are marked sold (never deleted), only when the copy is fresh.
 *     A car the dealership paused stays paused.
 *   - Photos are Hatfield's own photo addresses (not copied to our server).
 *   - Sentences that send the buyer straight to the dealership (phone numbers, email, "contact us", "call") are
 *     dropped, so enquiries come through the broker's desk.
 *
 * A car is keyed by its iX stock id AND its Hatfield dealership (cars.source_external_id = '<stock id>:<dealership
 * id>'): a car Hatfield moves to another of its dealerships leaves the first one's listings (marked sold) and is listed
 * afresh at the second, with the second's commission.
 *
 * $sourceRef is the iX dealership id. Runs are logged in vehicle_imports with source_ref 'hatfield:<id>'.
 */

declare(strict_types=1);

require_once __DIR__ . '/InventoryImporterInterface.php';
require_once __DIR__ . '/NormalizesVehicleFields.php';
require_once __DIR__ . '/PersistsVehicleImports.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../hatfield.php';

class HatfieldImporter implements InventoryImporterInterface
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
        return 'hatfield';
    }

    /** The dealership's current cars in the copy. */
    public function crawlDealership(string $sourceRef): array
    {
        $clientId = (int) $sourceRef;
        if ($clientId <= 0) {
            throw new InvalidArgumentException('Pick your Hatfield dealership from the list.');
        }
        if (!sdHatfieldReady()) {
            throw new RuntimeException('Hatfield stock isn’t installed yet. A superadmin needs to run 0046 in Admin → Database updates.');
        }
        $s = $this->pdo->prepare("SELECT * FROM hatfield_stock WHERE client_id = ? AND gone_at IS NULL ORDER BY stock_id");
        $s->execute([$clientId]);
        return $s->fetchAll();
    }

    /**
     * Text from Hatfield's site, without the sentences that send the buyer straight to the dealership. Works by
     * sentence, because Hatfield's comments are usually one long paragraph.
     */
    public static function cleanText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = html_entity_decode(strip_tags(str_replace(["\r\n", "\r", '<br>', '<br/>', '<br />'], "\n", $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Non-breaking and other odd spaces (common in Hatfield's text) count as spaces, so sentences split and phone
        // numbers are recognised.
        $text = (string) preg_replace('/[\x{00A0}\x{2007}\x{202F}\x{2009}\x{200A}\x{3000}\t]+/u', ' ', $text);
        $text = (string) preg_replace('/[\x{200B}\x{FEFF}]/u', '', $text);
        $out  = [];
        foreach (explode("\n", $text) as $line) {
            $keep = [];
            foreach (preg_split('/(?<=[.!?])\s+/u', trim($line)) ?: [] as $s) {
                $s = trim($s);
                if ($s === '' || preg_match('/(?:\+27|\b0)[\s\-]?\d{2}[\s\-]?\d{3}[\s\-]?\d{4}\b/', $s)
                    || preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $s)
                    || preg_match('~https?://|www\.~i', $s)
                    || preg_match('/\bcontact\b|\bget in touch\b|\bask for\b|^call\b|\bcall (?:us|me|now|the)\b|\bwhats ?app\b|\bsms\b/i', $s)) {
                    continue;
                }
                $keep[] = $s;
            }
            $out[] = implode(' ', $keep);
        }
        $clean = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $out)));
        return $clean !== '' ? $clean : null;
    }

    /** Lower-case letters and digits only, for comparing lines. */
    private static function plain(string $s): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($s));
    }

    /**
     * Hatfield's "extras" for a car, to go under its description: bullets as "• item" lines ("-AIR CON" →
     * "• Air con"), other text cleaned and kept as written. Left out (null) when the description already lists them,
     * as Hatfield's descriptions often do.
     */
    public static function extrasText(?string $extras, ?string $description = null): ?string
    {
        if ($extras === null || trim($extras) === '') {
            return null;
        }
        $lines = [];
        foreach (preg_split('/\R/u', $extras) ?: [] as $l) {
            $l = trim($l);
            $bullet = (bool) preg_match('/^[-•*·▪–]\s*/u', $l);
            $l = self::cleanText(trim((string) preg_replace('/^[-•*·▪–]\s*/u', '', $l)));
            if ($l === null) {
                continue;
            }
            if (mb_strtoupper($l) === $l && preg_match('/[A-Z]{3}/', $l)) {
                $l = mb_strtoupper(mb_substr($l, 0, 1)) . mb_strtolower(mb_substr($l, 1));   // "AIR CON" → "Air con"
            }
            $lines[] = ['text' => $l, 'bullet' => $bullet];
        }
        if (!$lines) {
            return null;
        }
        // Already in the description? (most of its lines appear there word for word)
        $desc = self::plain((string) $description);
        if ($desc !== '') {
            $inDesc = count(array_filter($lines, static fn($x) => ($p = self::plain($x['text'])) !== '' && str_contains($desc, $p)));
            if ($inDesc >= max(1, (int) ceil(count($lines) * 0.7))) {
                return null;
            }
        }
        // A list that starts straight with its bullets gets a heading; text with its own heading ("Features include:") doesn't.
        $out = $lines[0]['bullet'] && count($lines) >= 2 ? ['Extras:'] : [];
        foreach ($lines as $x) {
            $out[] = ($x['bullet'] ? '• ' : '') . $x['text'];
        }
        return implode("\n", $out);
    }

    /** The car's page on hatfieldgroup.co.za (the address Hatfield's own stock page links to). */
    public static function carUrl(array $row): string
    {
        $words = array_filter([(string) ($row['year'] ?? ''), (string) ($row['make'] ?? ''), (string) ($row['model'] ?? ''),
                               (string) ($row['variant'] ?? '')], static fn($w) => $w !== '');
        $slug = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', str_replace('.', '', implode(' ', $words))), '-');
        return SD_HATFIELD_SITE . '/result/VehicleStockSearch-Inventory/' . ($slug !== '' ? $slug . '-' : '') . (int) $row['stock_id'] . '_FCS';
    }

    public function parseVehicle(array $rawRow): array
    {
        $make  = trim((string) ($rawRow['make'] ?? ''));
        $model = trim((string) ($rawRow['model'] ?? ''));
        $year  = (int) ($rawRow['year'] ?? 0);
        if ($make === '' || $model === '') {
            throw new InvalidArgumentException('Missing make or model in Hatfield’s stock.');
        }
        $maxYear = (int) date('Y') + 1;
        if ($year < 1990 || $year > $maxYear) {
            throw new InvalidArgumentException("Year missing or out of range (1990-{$maxYear}): {$year}");
        }
        $price = isset($rawRow['price']) ? (float) $rawRow['price'] : 0.0;
        if ($price <= 0) {
            throw new InvalidArgumentException('No price in Hatfield’s stock (price on application).');
        }

        $comments    = self::cleanText($rawRow['description'] ?? null);
        $description = trim(implode("\n\n", array_filter([$comments, self::extrasText($rawRow['extras'] ?? null, $comments)])));
        $images = json_decode((string) ($rawRow['image_urls'] ?? '[]'), true) ?: [];
        $images = array_slice(array_values(array_filter($images, static fn($u) => is_string($u) && str_starts_with($u, SD_HATFIELD_PHOTO_HOST))),
            0, max(1, getPlatformConfigInt('max_images_per_car', 10)));

        $transRaw = strtolower((string) ($rawRow['transmission'] ?? ''));
        $trans = match (true) {
            $transRaw === ''                                                               => '',
            (bool) preg_match('/s ?tronic|dct|dsg|dual|pdk/', $transRaw)                   => 'DSG',
            (bool) preg_match('/tiptronic|steptronic|dht|e-?cvt|sportshift|geartronic/', $transRaw) => 'Automatic',
            default                                                                        => $this->normalizeTransmission($transRaw),
        };
        $driveRaw = strtolower(trim((string) ($rawRow['drive'] ?? '')));
        $drive = match ($driveRaw) {
            ''                       => '',
            'front', 'fwd'           => 'FWD',
            'rear', 'rwd'            => 'RWD',
            'all', 'awd'             => 'AWD',
            '4x4', '4wd', 'four'     => '4WD',
            default                  => $this->normalizeDrivetrain($driveRaw),
        };
        $fuel   = $this->normalizeFuelType((string) ($rawRow['fuel_type'] ?? ''));
        $body   = $this->normalizeBodyType((string) ($rawRow['body_type'] ?? ''));
        $colour = trim((string) ($rawRow['colour'] ?? ''));
        if ($colour !== '' && mb_strtoupper($colour) === $colour) {
            $colour = mb_convert_case(mb_strtolower($colour), MB_CASE_TITLE);
        }
        $condition = in_array($rawRow['department'] ?? '', ['new', 'used', 'demo'], true) ? (string) $rawRow['department'] : 'used';

        return [
            'make'               => $make,
            'model'              => $model,
            'variant'            => trim((string) ($rawRow['variant'] ?? '')) ?: null,
            'year'               => $year,
            'vin'                => ($rawRow['vin'] ?? '') !== '' ? (string) $rawRow['vin'] : null,
            'dealer_stock_no'    => ($rawRow['stock_code'] ?? '') !== '' ? mb_substr((string) $rawRow['stock_code'], 0, 40) : null,
            'external_id'        => (int) $rawRow['stock_id'] . ':' . (int) $rawRow['client_id'],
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
            'power_kw'           => isset($rawRow['power_kw']) ? (int) $rawRow['power_kw'] : null,
            'service_history'    => (int) ($rawRow['service_history'] ?? 0) === 1 ? 'full' : null,
            'image_urls'         => $images,
            'source_url'         => self::carUrl($rawRow),
            'client_id'          => (int) $rawRow['client_id'],
            'client_name'        => (string) ($rawRow['client_name'] ?? ''),
            'stock_id'           => (int) $rawRow['stock_id'],
        ];
    }

    /**
     * Import (or refresh) a Hatfield dealership's cars into a SalesDesk dealership.
     * Options: initiated_by (user id, null = the nightly job), used_commission_type/value (used and demo cars),
     * new_commission_type/value (brand-new cars) — both > 0, for cars imported for the first time —, exec_id.
     */
    public function sync(int $dealerId, string $sourceRef, array $options = []): array
    {
        $initiatedBy = $options['initiated_by'] ?? null;
        $usedType  = ($options['used_commission_type'] ?? 'fixed') === 'percentage' ? 'percentage' : 'fixed';
        $usedValue = (float) ($options['used_commission_value'] ?? 0);
        $newType   = ($options['new_commission_type'] ?? 'fixed') === 'percentage' ? 'percentage' : 'fixed';
        $newValue  = (float) ($options['new_commission_value'] ?? 0);
        $execId    = $options['exec_id'] ?? null;
        $err = sdHatfieldCommissionError($usedType, $usedValue, $newType, $newValue);
        if ($err !== '') {
            throw new InvalidArgumentException($err);
        }
        $clientId = (int) $sourceRef;
        if ($clientId <= 0) {
            throw new InvalidArgumentException('Pick your Hatfield dealership from the list.');
        }
        $claimed = sdHatfieldBranchClaimedBy($clientId, $dealerId);
        if ($claimed !== null) {
            $name = sdHatfieldBranchNames([$clientId])[$clientId] ?? 'That Hatfield dealership';
            throw new RuntimeException("{$name} is already listed by {$claimed['company_name']}. Each Hatfield dealership can go into "
                . 'one SalesDesk dealership. Ask SalesDesk if it should move.');
        }

        $rows     = $this->crawlDealership((string) $clientId);
        $importId = $this->createImportRun($dealerId, SD_HATFIELD_REF_PREFIX . $clientId, $initiatedBy);
        $counts   = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $errors   = [];

        foreach ($rows as $i => $row) {
            try {
                $v = $this->parseVehicle($row);
                $existing = $this->findHatfieldCar($dealerId, $v['external_id'], $v['vin']);
                if ($existing !== null) {
                    $this->updateCar($existing, $dealerId, $v, $importId);
                    $counts['updated']++;
                } else {
                    [$t, $val] = $v['condition_type'] === 'new' ? [$newType, $newValue] : [$usedType, $usedValue];
                    $this->insertCar($dealerId, $v, $t, $val, $importId, $execId);
                    $counts['imported']++;
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                $label = trim(($row['year'] ?? '') . ' ' . ($row['make'] ?? '') . ' ' . ($row['model'] ?? '') . ' (' . ($row['stock_code'] ?: $row['stock_id']) . ')');
                $msg   = $e instanceof PDOException && str_contains($e->getMessage(), 'uq_car_source')
                    ? 'This car is already listed by another SalesDesk dealership.'
                    : $e->getMessage();
                $errors[] = ['row' => $i + 1, 'message' => "{$label}: {$msg}"];
            }
        }

        sdHatfieldLinkBranch($dealerId, $clientId, $initiatedBy);
        $markedSold = sdHatfieldStatus()['fresh'] ? $this->markGoneAsSold($dealerId, $clientId) : 0;
        $this->completeImportRun($importId, count($rows), $counts, $errors);
        writeAuditLog('vehicle_import.completed', 'vehicle_import', $importId, null,
            ['source' => 'hatfield', 'dealer_id' => $dealerId, 'client_id' => $clientId, 'total' => count($rows),
             'marked_sold' => $markedSold, ...$counts], $initiatedBy);

        return [
            'import_id'   => $importId,
            'total'       => count($rows),
            'imported'    => $counts['imported'],
            'updated'     => $counts['updated'],
            'skipped'     => $counts['skipped'],
            'failed'      => $counts['failed'],
            'errors'      => $errors,
            'marked_sold' => $markedSold,
        ];
    }

    /**
     * The dealership's copy of a Hatfield car: by its Hatfield key; else, by VIN, a car the dealership listed some
     * other way (by hand or CSV), which Hatfield's stock then takes over. Never another Hatfield car by VIN: Hatfield
     * sometimes lists one vehicle twice (as new and as demo), and those stay two listings.
     * @return array{id:int, vin:?string, stock_no:?string}|null
     */
    private function findHatfieldCar(int $dealerId, string $externalId, ?string $vin): ?array
    {
        $s = $this->pdo->prepare("
            SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND source_platform = 'hatfield' AND source_external_id = ? LIMIT 1
        ");
        $s->execute([$dealerId, $externalId]);
        $r = $s->fetch();
        if (!$r && $vin !== null) {
            $s = $this->pdo->prepare("SELECT id, vin, dealer_stock_no FROM cars WHERE dealer_id = ? AND vin = ? AND source_platform <> 'hatfield' LIMIT 1");
            $s->execute([$dealerId, $vin]);
            $r = $s->fetch();
        }
        return $r ? ['id' => (int) $r['id'], 'vin' => $r['vin'], 'stock_no' => $r['dealer_stock_no']] : null;
    }

    /** True if another car at the dealership already has this value in $column (vin or dealer_stock_no: both unique per dealership). */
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
     * The dealership's active Hatfield cars that aren't at its Hatfield dealership any more (gone from the site, or
     * moved to another Hatfield dealership) become sold. Paused cars are left alone. @return int how many
     */
    private function markGoneAsSold(int $dealerId, int $clientId): int
    {
        $s = $this->pdo->prepare("SELECT stock_id FROM hatfield_stock WHERE client_id = ? AND gone_at IS NULL");
        $s->execute([$clientId]);
        $current = [];
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            $current[(int) $sid . ':' . $clientId] = true;
        }
        $c = $this->pdo->prepare("
            SELECT id, source_external_id FROM cars
            WHERE dealer_id = ? AND source_platform = 'hatfield' AND status = 'active'
        ");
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
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $this->pdo->prepare("UPDATE cars SET status = 'sold', sold_at = NOW(), updated_at = NOW() WHERE id IN ({$ph})")->execute($chunk);
        }
        writeAuditLog('vehicle_import.marked_sold', 'dealer', $dealerId, null,
            ['source' => 'hatfield', 'count' => count($ids), 'car_ids' => array_slice($ids, 0, 500)], null);
        return count($ids);
    }

    private function payload(array $v): string
    {
        return json_encode(['source_url' => $v['source_url'], 'client_id' => $v['client_id'], 'client_name' => $v['client_name'],
                            'stock_id' => $v['stock_id'], 'condition' => $v['condition_type']], JSON_UNESCAPED_SLASHES);
    }

    private function insertCar(int $dealerId, array $v, string $commType, float $commValue, int $importId, ?int $execId): void
    {
        $v = $this->vocabNames($v);   // the vehicle vocabulary (0033)
        require_once __DIR__ . '/../plan_grace.php';
        sdAssertDealerCanList($dealerId);

        // VIN and stock number are unique per dealership: leave one out rather than fail if another car has it.
        $vin     = $this->takenAtDealer($dealerId, 'vin', $v['vin']) ? null : $v['vin'];
        $stockNo = $this->takenAtDealer($dealerId, 'dealer_stock_no', $v['dealer_stock_no']) ? null : $v['dealer_stock_no'];
        $slug = $this->generateUniqueSlug($dealerId, $v['year'], $v['make'], $v['model'], $v['variant'], $v['colour'],
            $stockNo ?? (string) $v['stock_id']);
        $this->pdo->prepare("
            INSERT INTO cars
                (uuid, dealer_id, uploaded_by_exec_id, slug, make, model, variant, year, price, mileage, condition_type,
                 body_type, colour, transmission, fuel_type, drivetrain, description, vin, engine_capacity_cc, doors, power_kw,
                 service_history, commission_type, commission_value, image_urls, source_image_urls, status,
                 source_platform, source_external_id, dealer_stock_no, import_id, last_imported_at, import_raw_payload,
                 created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active',
                    ?, ?, ?, ?, NOW(), ?, NOW(), NOW())
        ")->execute([
            generateUuidV4(), $dealerId, $execId, $slug, $v['make'], $v['model'], $v['variant'], $v['year'], $v['price'],
            $v['mileage'], $v['condition_type'], $v['body_type'], $v['colour'], $v['transmission'], $v['fuel_type'],
            $v['drivetrain'], $v['description'], $vin, $v['engine_capacity_cc'], $v['doors'], $v['power_kw'],
            $v['service_history'] ?? 'unknown', $commType, $commValue, json_encode($v['image_urls'], JSON_UNESCAPED_SLASHES),
            json_encode($v['image_urls'], JSON_UNESCAPED_SLASHES),
            $this->getSourceName(), $v['external_id'], $stockNo, $importId, $this->payload($v),
        ]);
    }

    /**
     * Refresh a car from the copy. Commission and status are never touched (a sold or paused car stays so). Photos only
     * change when the copy has some. VIN and stock number are only filled in, never changed to one another car has.
     */
    private function updateCar(array $existing, int $dealerId, array $v, int $importId): void
    {
        $v = $this->vocabNames($v);   // the vehicle vocabulary (0033)
        $photos  = $v['image_urls'] !== [];
        $vin     = $existing['vin'] ?: ($this->takenAtDealer($dealerId, 'vin', $v['vin'], $existing['id']) ? null : $v['vin']);
        $stockNo = $this->takenAtDealer($dealerId, 'dealer_stock_no', $v['dealer_stock_no'], $existing['id'])
            ? $existing['stock_no'] : ($v['dealer_stock_no'] ?? $existing['stock_no']);
        $this->pdo->prepare("
            UPDATE cars SET
                make = ?, model = ?, variant = COALESCE(?, variant), year = ?, price = ?, mileage = ?, condition_type = ?,
                body_type = COALESCE(?, body_type), colour = COALESCE(?, colour),
                transmission = COALESCE(?, transmission), fuel_type = COALESCE(?, fuel_type),
                drivetrain = COALESCE(?, drivetrain), description = ?, vin = ?, dealer_stock_no = ?,
                engine_capacity_cc = COALESCE(?, engine_capacity_cc), doors = COALESCE(?, doors), power_kw = COALESCE(?, power_kw),
                " . ($v['service_history'] !== null ? "service_history = 'full'," : '') . "
                " . ($photos ? 'image_urls = ?, source_image_urls = ?,' : '') . "
                source_platform = ?, source_external_id = ?, import_id = ?, last_imported_at = NOW(),
                import_raw_payload = ?, updated_at = NOW()
            WHERE id = ? AND dealer_id = ?
        ")->execute(array_merge(
            [$v['make'], $v['model'], $v['variant'], $v['year'], $v['price'], $v['mileage'], $v['condition_type'],
             $v['body_type'], $v['colour'], $v['transmission'], $v['fuel_type'], $v['drivetrain'], $v['description'],
             $vin, $stockNo, $v['engine_capacity_cc'], $v['doors'], $v['power_kw']],
            $photos ? [json_encode($v['image_urls'], JSON_UNESCAPED_SLASHES), json_encode($v['image_urls'], JSON_UNESCAPED_SLASHES)] : [],
            [$this->getSourceName(), $v['external_id'], $importId, $this->payload($v), $existing['id'], $dealerId]
        ));
    }
}
