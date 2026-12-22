<?php
/**
 * SalesDesk — add Rola Motors' dealerships as SalesDesk dealerships (22 Dec 2026, 0069). Built from the
 * Rola version. Page: app/admin/rola-dealerships.php (superadmin, step-up).
 *
 * Sfiso, 22 Dec 2026: same as Rola. Each Rola dealership is its own SalesDesk dealership with its own business
 * account, run by the platform until a dealer principal joins, offline by default (with a "Live straight away"
 * choice), with two commissions typed in per dealership (new cars; used and demo cars), no default filled in.
 *
 * The list comes from the nightly stock copy (rola_stock, rola_dealers): every Rola dealership with
 * at least one car. Each new dealership is platform-managed (dealers.user_id NULL, verified, the superadmin as
 * operating manager), gets the street address Rola's stock list gives (and the postal code from a car page, and
 * the province from its towns), gets its own business account, has Rola import switched on, and is linked to its
 * Rola dealership.
 *
 * Mutators return [bool, string, …]. Needs 0029 (sdImportersReady) and 0069 (sdRolaReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/rola.php';
require_once __DIR__ . '/imports.php';

const SD_ROLA_ADD_READ_SECONDS = 600;   // reading new dealerships' car pages before their first import (in the background)

/** Towns of Rola's dealerships (22 Dec 2026), longest first where one starts another. */
const SD_ROLA_TOWNS = ['Somerset West', 'Stellenbosch', 'Hermanus', 'Malmesbury', 'Vredenburg', 'Bredasdorp', 'Caledon',
                       'Robertson', 'Riversdale', 'Riversdal', 'Paarl', 'Strand', 'Cape Town'];

/**
 * Address for a Rola dealership, from the stock list's street address. Rola writes them freely ("Somerset Mall,
 * Activity, Spline Road, Somerset West, 7130", "Somerset Crossing, 20 Pacific Close", "Cnr of Long and All Saint
 * Street"), so: the town is a known Rola town among the address's parts (else the one in the dealership's name, "Rola
 * Toyota Bredasdorp"), a 4-digit part is the postal code, "Western Cape" is dropped, and everything else stays together,
 * in order, as the street line (shopping centres and corners included). Province: Western Cape. Null when the stock
 * list gives no address.
 * @return array{how:string, site:?string, street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string, lat:?float, lng:?float}|null
 */
function sdRolaAddressFor(array $branch): ?array
{
    $raw = trim((string) ($branch['address'] ?? ''));
    if ($raw === '') {
        return null;
    }
    $raw   = (string) preg_replace('/\s*&\s*,\s*/', ' & ', $raw);   // "Cnr Main &, Mimosa St" → "Cnr Main & Mimosa St"
    $parts = array_values(array_filter(array_map(static fn($p) => trim($p, " \t,"), preg_split('/[,\n]+/', $raw)),
        static fn($p) => $p !== ''));
    $isTown = static function (string $p): ?string {
        foreach (SD_ROLA_TOWNS as $t) {
            if (strcasecmp($p, $t) === 0) {
                return $t;
            }
        }
        return null;
    };
    $city = null;
    $postal = $branch['postal_code'] ?? null;
    $street = [];
    foreach ($parts as $p) {
        if (($t = $isTown($p)) !== null) {
            $city = $t;
        } elseif (preg_match('/^\d{4}$/', $p)) {
            $postal = $postal ?? $p;
        } elseif (strcasecmp($p, 'Western Cape') !== 0) {
            $street[] = $p;
        }
    }
    if ($city === null) {
        foreach (SD_ROLA_TOWNS as $t) {
            if (preg_match('/\b' . preg_quote($t, '/') . '\b/i', (string) ($branch['name'] ?? ''))) {
                $city = $t;
                break;
            }
        }
    }
    $line = trim(implode(', ', $street));
    return [
        'how' => 'stock', 'site' => null, 'street_line1' => $line !== '' ? mb_substr($line, 0, 120) : null,
        'suburb' => null, 'city' => $city, 'province' => sdRolaProvince($raw, (string) ($branch['name'] ?? '')),
        'postal_code' => $postal, 'lat' => null, 'lng' => null,
    ];
}

/** One line for showing an address. */
function sdRolaAddressLine(array $a): string
{
    return implode(', ', array_filter([$a['street_line1'] ?? null, $a['suburb'] ?? null, $a['city'] ?? null,
        $a['province'] ?? null, $a['postal_code'] ?? null]));
}

/** Save an address (with its map position when known). @return int address id */
function sdRolaSaveAddress(array $addr): ?int
{
    require_once __DIR__ . '/admin_scope.php';
    $id = adminSaveAddress(null, $addr);
    if ($id && isset($addr['lat'], $addr['lng'])) {
        Database::getInstance()->prepare("UPDATE addresses SET latitude = ?, longitude = ? WHERE id = ?")
            ->execute([$addr['lat'], $addr['lng'], $id]);
    }
    return $id;
}

/** Name used to compare a Rola dealership with existing dealerships: "Volkswagen Rustenburg" = "VW Rustenburg". */
function sdRolaNameKey(string $name): string
{
    $n = mb_strtolower(trim($name));
    $n = str_replace('volkswagen', 'vw', $n);
    $n = preg_replace('/\b(motor|motors|group|dealership|pty|ltd|the|centre|center)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^a-z0-9]+/', '', $n) ?? '';
}

/** Suggested SalesDesk name: Rola's own name for it ("Rola Ford Robertson"). */
function sdRolaSuggestedName(string $name): string
{
    return mb_substr(trim(preg_replace('/\s+/', ' ', $name) ?? $name), 0, 120);
}

/**
 * Every Rola dealership in the copy and where it stands on SalesDesk:
 *   linked — a SalesDesk dealership already lists it (dealer = that one)
 *   match  — not linked, but a SalesDesk dealership has the same name (dealer = that one). Not ticked: ticking it links
 *            that dealership and switches Rola import on for it.
 *   new    — nothing on SalesDesk yet. Ticked: becomes a new dealership with its own business account.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, address:?string,
 *              suggested:string, state:string, dealer:?array, address:?array}>
 */
function sdRolaDealershipPlan(): array
{
    $branches = sdRolaBranches();
    if (!$branches) {
        return [];
    }
    $byKey = [];
    foreach (Database::getInstance()->query("SELECT id, company_name FROM dealers ORDER BY id")->fetchAll() as $d) {
        $k = sdRolaNameKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = array_merge($b, [                                     // 'address' becomes the parsed address
            'suggested' => sdRolaSuggestedName($b['name']), 'state' => 'new', 'dealer' => null,
            'address'   => sdRolaAddressFor($b),
        ]);
        $claimed = sdRolaBranchClaimedBy($b['client_id'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif (($hit = $byKey[sdRolaNameKey($b['name'])] ?? null) !== null) {
            $row['state']  = 'match';
            $row['dealer'] = $hit;
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => [$a['province'] ?? 'zz', $a['name']] <=> [$b['province'] ?? 'zz', $b['name']]);
    return $out;
}

/**
 * Put the ticked Rola dealerships on SalesDesk. $picks: client_id => ['name' => string, 'new' => float,
 * 'used' => float] (amounts already checked by the page; checked again here). A 'match' row links to its existing
 * dealership; a 'new' row becomes a new platform-managed dealership with its own business account. Commissions are
 * stored on each dealership for its cars. The plan is worked out again here, not taken from the page.
 * Returns [ok, message, touched dealership ids].
 */
function sdRolaAddDealerships(array $picks, string $newType, string $usedType, bool $live, int $actorId): array
{
    if (!sdRolaReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0069 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add Rola dealerships. Nothing was created.', []];
    }
    $plan    = array_column(sdRolaDealershipPlan(), null, 'client_id');
    $pdo     = Database::getInstance();
    $touched = [];
    $created = 0;
    $linked  = 0;
    $skipped = [];
    foreach ($picks as $clientId => $pick) {
        $clientId = (int) $clientId;
        $row = $plan[$clientId] ?? null;
        if ($row === null) {
            continue;
        }
        $newVal  = (float) ($pick['new'] ?? 0);
        $usedVal = (float) ($pick['used'] ?? 0);
        if (($err = sdRolaCommissionError($usedType, $usedVal, $newType, $newVal)) !== '') {
            $skipped[] = "{$row['name']} ({$err})";
            continue;
        }
        if ($row['state'] === 'linked') {
            $skipped[] = "{$row['name']} (already at {$row['dealer']['company_name']})";
            continue;
        }
        $pdo->beginTransaction();
        try {
            if ($row['state'] === 'match') {
                $dealerId = (int) $row['dealer']['id'];
                $on = $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'rola', ?, NOW())");
                $on->execute([$dealerId, $actorId]);
                if ($on->rowCount() > 0) {
                    writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'rola', 'on' => false],
                        ['importer' => 'rola', 'on' => true, 'source' => 'rola_dealerships'], $actorId);
                }
                $linked++;
            } else {
                $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($pick['name'] ?? '')) ?? ''), 0, 120);
                if (mb_strlen($name) < 2) {
                    $name = $row['suggested'];
                }
                $slug      = adminUniqueSlug('dealers', $name, 80);
                $addressId = $row['address'] !== null ? sdRolaSaveAddress($row['address']) : null;
                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                         created_by_admin_id, created_at, updated_at)
                    VALUES (?, NULL, ?, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
                ")->execute([generateUuidV4(), $name, $slug, $addressId, $live ? 1 : 0, $actorId]);
                $dealerId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at) VALUES (?, ?, 'operate', ?, NOW())")
                    ->execute([$dealerId, $actorId, $actorId]);
                $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'rola', ?, NOW())")
                    ->execute([$dealerId, $actorId]);
                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified', 'is_active' => $live ? 1 : 0,
                    'source' => 'rola_dealership', 'rola_dealer_id' => $clientId, 'rola_name' => $row['name'],
                    'address' => $row['address'] !== null ? sdRolaAddressLine($row['address']) : null,
                ], $actorId);
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'rola', 'on' => false],
                    ['importer' => 'rola', 'on' => true], $actorId);
                sdEnsureDealerOrganization($dealerId, $actorId);       // its own business account
                $created++;
            }
            sdRolaLinkBranch($dealerId, $clientId, $actorId);
            sdRolaSetDealerCommission($dealerId, $usedType, $usedVal, $newType, $newVal);
            writeAuditLog('dealer.rola_commission', 'dealer', $dealerId, null, [
                'new' => ['type' => $newType, 'value' => $newVal], 'used_and_demo' => ['type' => $usedType, 'value' => $usedVal],
            ], $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk rola dealerships] ' . $clientId . ': ' . $e->getMessage());
            $skipped[] = "{$row['name']} (couldn’t be added: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = $created ? "{$created} Rola dealership(s) added" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    if ($linked) {
        $msg .= ($msg !== '' ? ', and ' : '') . "{$linked} existing dealership(s) linked to Rola";
    }
    $msg .= '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/** Import each dealership's Rola cars with its own stored commissions. Returns log lines. */
function sdRolaImportDealerships(array $dealerIds, int $actorId): array
{
    require_once __DIR__ . '/importers/RolaImporter.php';
    $lines = [];
    // Read these dealerships' car pages that aren't read yet (or whose photo links are due) first, for up to
    // SD_ROLA_ADD_READ_SECONDS, so their cars start with all their photos, VIN and description rather than the
    // stock list's one photo (22 Dec 2026). Whatever is left is read first on the next nightly run.
    $clientIds = array_filter(array_map(static fn($id) => sdRolaDealerBranch((int) $id), array_unique(array_map('intval', $dealerIds))));
    if ($clientIds) {
        @set_time_limit(SD_ROLA_ADD_READ_SECONDS + 300);
        $pages   = sdRolaReadPages(microtime(true) + SD_ROLA_ADD_READ_SECONDS, $clientIds);
        $lines[] = "Read {$pages['read']} car page(s) first" . ($pages['left'] ? ", {$pages['left']} left for the nightly run" : '') . '.';
    }
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $clientId = sdRolaDealerBranch($dealerId);
        $comm     = sdRolaDealerCommission($dealerId);
        if ($clientId === null || $comm['used'] === null || $comm['new'] === null) {
            continue;
        }
        try {
            $r = (new RolaImporter())->sync($dealerId, (string) $clientId, [
                'initiated_by'          => $actorId,
                'used_commission_type'  => $comm['used']['type'],
                'used_commission_value' => $comm['used']['value'],
                'new_commission_type'   => $comm['new']['type'],
                'new_commission_value'  => $comm['new']['value'],
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk rola dealerships] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * Rola dealerships on SalesDesk (Rola import switched on), with their Rola dealership, commissions, cars
 * and whether they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string,
 *              client_id:?int, rola_name:?string, cars:int, commission:array}>
 */
function sdRolaDealerships(): array
{
    if (!sdImportersReady() || !sdRolaReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id, hb.client_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'rola' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'rola'
        LEFT JOIN rola_dealer_branches hb ON hb.dealer_id = d.id
        ORDER BY d.company_name
    ")->fetchAll();
    $names = sdRolaBranchNames(array_filter(array_column($rows, 'client_id')));
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
        'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
        'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
        'client_id' => $r['client_id'] !== null ? (int) $r['client_id'] : null,
        'rola_name' => $r['client_id'] !== null ? ($names[(int) $r['client_id']] ?? null) : null,
        'cars' => (int) $r['cars'], 'commission' => sdRolaDealerCommission((int) $r['id']),
    ], $rows);
}

/**
 * Give every Rola dealership with no address yet the street address from Rola's stock list. Never
 * overwrites an address someone already set. Returns [ok, message, filled count, names still without one].
 */
function sdRolaFillAddresses(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.', 0, []];
    }
    $branches = array_column(sdRolaBranches(), null, 'client_id');
    $pdo      = Database::getInstance();
    $filled   = 0;
    $missing  = [];
    foreach (sdRolaDealerships() as $d) {
        if ($d['address_id'] !== null) {
            continue;
        }
        $b    = $d['client_id'] !== null ? ($branches[$d['client_id']] ?? null) : null;
        $addr = $b !== null ? sdRolaAddressFor($b) : null;
        if ($addr === null) {
            $missing[] = $d['company_name'];
            continue;
        }
        try {
            $pdo->beginTransaction();
            $id = sdRolaSaveAddress($addr);
            $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")->execute([$id, $d['id']]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $d['id'], ['address_id' => null],
                ['address_id' => $id, 'address' => sdRolaAddressLine($addr), 'source' => 'rola_stock_list'], $actorId);
            $pdo->commit();
            $filled++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk rola addresses] ' . $e->getMessage());
            $missing[] = $d['company_name'];
        }
    }
    $msg = $filled ? "Added addresses to {$filled} Rola dealership(s)." : 'No addresses were added.';
    if ($missing) {
        $msg .= ' No address in Rola’s stock list for: ' . implode(', ', $missing) . '. Add those on each dealership’s Details tab.';
    }
    return [$filled > 0 || !$missing, $msg, $filled, $missing];
}
