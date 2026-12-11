<?php
/**
 * SalesDesk — add Super Group Dealerships' dealerships as SalesDesk dealerships (11 Dec 2026, 0061). Built from the
 * Super Group version. Page: app/admin/supergroup-dealerships.php (superadmin, step-up).
 *
 * Sfiso, 11 Dec 2026: same as Super Group. Each Super Group dealership is its own SalesDesk dealership with its own business
 * account, run by the platform until a dealer principal joins, offline by default (with a "Live straight away"
 * choice), with two commissions typed in per dealership (new cars; used and demo cars), no default filled in.
 *
 * The list comes from the nightly stock copy (supergroup_stock, supergroup_dealers): every Super Group dealership with
 * at least one car. Each new dealership is platform-managed (dealers.user_id NULL, verified, the superadmin as
 * operating manager), gets the street address Super Group's stock list gives (and the postal code from a car page, and
 * the province from its towns), gets its own business account, has Super Group import switched on, and is linked to its
 * Super Group dealership.
 *
 * Mutators return [bool, string, …]. Needs 0029 (sdImportersReady) and 0061 (sdSupergroupReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/supergroup.php';
require_once __DIR__ . '/imports.php';

const SD_SUPERGROUP_ADD_READ_SECONDS = 600;   // reading new dealerships' car pages before their first import (in the background)

/**
 * Address for a Super Group dealership, from the stock list's street address ("Sefako Makgatho Drive and Avocet Ave,
 * Montana, Pretoria": the last part is the town, the one before it the suburb), the postal code from a car page and the
 * province from its towns. Null when the stock list gives no address.
 * @return array{how:string, site:?string, street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string, lat:?float, lng:?float}|null
 */
function sdSupergroupAddressFor(array $branch): ?array
{
    $raw = trim((string) ($branch['address'] ?? ''));
    if ($raw === '') {
        return null;
    }
    require_once __DIR__ . '/admin_scope.php';
    $parts = array_values(array_filter(array_map(static fn($p) => trim($p, " \t,&"), explode(',', $raw)), static fn($p) => $p !== ''));
    $n = count($parts);
    [$street, $suburb, $city] = match (true) {
        $n >= 3 => [implode(', ', array_slice($parts, 0, $n - 2)), $parts[$n - 2], $parts[$n - 1]],
        $n === 2 => [$parts[0], null, $parts[1]],
        default => [$parts[0] ?? null, null, null],
    };
    if ($city === null) {
        // No commas ("13 Bental Avenue Boksburg"): a known town at the end of the address, else in the dealership's name
        // ("Jetour Midrand"). Left empty when neither has one: add it on the dealership.
        $towns = ['Cape Town', 'Johannesburg', 'Pretoria', 'Rustenburg', 'Brits', 'Polokwane', 'Mbombela', 'Nelspruit', 'Boksburg',
                  'Benoni', 'Springs', 'Brakpan', 'Edenvale', 'Midrand', 'Randburg', 'Roodepoort', 'Alberton', 'Germiston',
                  'Paarl', 'Stellenbosch'];
        foreach ([$street, (string) ($branch['name'] ?? '')] as $k => $text) {
            foreach ($towns as $t) {
                if ($text !== null && preg_match('/\b' . preg_quote($t, '/') . '\b/i', $text)) {
                    $city = $t;
                    if ($k === 0) {
                        $street = trim((string) preg_replace('/[\s,]*\b' . preg_quote($t, '/') . '\b\s*$/i', '', (string) $street)) ?: $street;
                    }
                    break 2;
                }
            }
        }
    }
    $province = sdSupergroupProvince($raw, (string) ($branch['name'] ?? ''));
    return [
        'how' => 'stock', 'site' => null, 'street_line1' => $street !== null ? mb_substr($street, 0, 120) : null,
        'suburb' => $suburb, 'city' => $city, 'province' => in_array($province, SD_PROVINCES, true) ? $province : null,
        'postal_code' => $branch['postal_code'] ?? null, 'lat' => null, 'lng' => null,
    ];
}

/** One line for showing an address. */
function sdSupergroupAddressLine(array $a): string
{
    return implode(', ', array_filter([$a['street_line1'] ?? null, $a['suburb'] ?? null, $a['city'] ?? null,
        $a['province'] ?? null, $a['postal_code'] ?? null]));
}

/** Save an address (with its map position when known). @return int address id */
function sdSupergroupSaveAddress(array $addr): ?int
{
    require_once __DIR__ . '/admin_scope.php';
    $id = adminSaveAddress(null, $addr);
    if ($id && isset($addr['lat'], $addr['lng'])) {
        Database::getInstance()->prepare("UPDATE addresses SET latitude = ?, longitude = ? WHERE id = ?")
            ->execute([$addr['lat'], $addr['lng'], $id]);
    }
    return $id;
}

/** Name used to compare a Super Group dealership with existing dealerships: "Volkswagen Rustenburg" = "VW Rustenburg". */
function sdSupergroupNameKey(string $name): string
{
    $n = mb_strtolower(trim($name));
    $n = str_replace('volkswagen', 'vw', $n);
    $n = preg_replace('/\b(motor|motors|group|dealership|pty|ltd|the|centre|center)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^a-z0-9]+/', '', $n) ?? '';
}

/** Suggested SalesDesk name: Super Group's own name for it ("Montana Toyota"). */
function sdSupergroupSuggestedName(string $name): string
{
    return mb_substr(trim(preg_replace('/\s+/', ' ', $name) ?? $name), 0, 120);
}

/**
 * Every Super Group dealership in the copy and where it stands on SalesDesk:
 *   linked — a SalesDesk dealership already lists it (dealer = that one)
 *   match  — not linked, but a SalesDesk dealership has the same name (dealer = that one). Not ticked: ticking it links
 *            that dealership and switches Super Group import on for it.
 *   new    — nothing on SalesDesk yet. Ticked: becomes a new dealership with its own business account.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, address:?string,
 *              suggested:string, state:string, dealer:?array, address:?array}>
 */
function sdSupergroupDealershipPlan(): array
{
    $branches = sdSupergroupBranches();
    if (!$branches) {
        return [];
    }
    $byKey = [];
    foreach (Database::getInstance()->query("SELECT id, company_name FROM dealers ORDER BY id")->fetchAll() as $d) {
        $k = sdSupergroupNameKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = array_merge($b, [                                     // 'address' becomes the parsed address
            'suggested' => sdSupergroupSuggestedName($b['name']), 'state' => 'new', 'dealer' => null,
            'address'   => sdSupergroupAddressFor($b),
        ]);
        $claimed = sdSupergroupBranchClaimedBy($b['client_id'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif (($hit = $byKey[sdSupergroupNameKey($b['name'])] ?? null) !== null) {
            $row['state']  = 'match';
            $row['dealer'] = $hit;
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => [$a['province'] ?? 'zz', $a['name']] <=> [$b['province'] ?? 'zz', $b['name']]);
    return $out;
}

/**
 * Put the ticked Super Group dealerships on SalesDesk. $picks: client_id => ['name' => string, 'new' => float,
 * 'used' => float] (amounts already checked by the page; checked again here). A 'match' row links to its existing
 * dealership; a 'new' row becomes a new platform-managed dealership with its own business account. Commissions are
 * stored on each dealership for its cars. The plan is worked out again here, not taken from the page.
 * Returns [ok, message, touched dealership ids].
 */
function sdSupergroupAddDealerships(array $picks, string $newType, string $usedType, bool $live, int $actorId): array
{
    if (!sdSupergroupReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0061 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add Super Group dealerships. Nothing was created.', []];
    }
    $plan    = array_column(sdSupergroupDealershipPlan(), null, 'client_id');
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
        if (($err = sdSupergroupCommissionError($usedType, $usedVal, $newType, $newVal)) !== '') {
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
                $on = $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'supergroup', ?, NOW())");
                $on->execute([$dealerId, $actorId]);
                if ($on->rowCount() > 0) {
                    writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'supergroup', 'on' => false],
                        ['importer' => 'supergroup', 'on' => true, 'source' => 'supergroup_dealerships'], $actorId);
                }
                $linked++;
            } else {
                $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($pick['name'] ?? '')) ?? ''), 0, 120);
                if (mb_strlen($name) < 2) {
                    $name = $row['suggested'];
                }
                $slug      = adminUniqueSlug('dealers', $name, 80);
                $addressId = $row['address'] !== null ? sdSupergroupSaveAddress($row['address']) : null;
                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                         created_by_admin_id, created_at, updated_at)
                    VALUES (?, NULL, ?, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
                ")->execute([generateUuidV4(), $name, $slug, $addressId, $live ? 1 : 0, $actorId]);
                $dealerId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at) VALUES (?, ?, 'operate', ?, NOW())")
                    ->execute([$dealerId, $actorId, $actorId]);
                $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'supergroup', ?, NOW())")
                    ->execute([$dealerId, $actorId]);
                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified', 'is_active' => $live ? 1 : 0,
                    'source' => 'supergroup_dealership', 'supergroup_dealer_id' => $clientId, 'supergroup_name' => $row['name'],
                    'address' => $row['address'] !== null ? sdSupergroupAddressLine($row['address']) : null,
                ], $actorId);
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'supergroup', 'on' => false],
                    ['importer' => 'supergroup', 'on' => true], $actorId);
                sdEnsureDealerOrganization($dealerId, $actorId);       // its own business account
                $created++;
            }
            sdSupergroupLinkBranch($dealerId, $clientId, $actorId);
            sdSupergroupSetDealerCommission($dealerId, $usedType, $usedVal, $newType, $newVal);
            writeAuditLog('dealer.supergroup_commission', 'dealer', $dealerId, null, [
                'new' => ['type' => $newType, 'value' => $newVal], 'used_and_demo' => ['type' => $usedType, 'value' => $usedVal],
            ], $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk supergroup dealerships] ' . $clientId . ': ' . $e->getMessage());
            $skipped[] = "{$row['name']} (couldn’t be added: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = $created ? "{$created} Super Group dealership(s) added" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    if ($linked) {
        $msg .= ($msg !== '' ? ', and ' : '') . "{$linked} existing dealership(s) linked to Super Group";
    }
    $msg .= '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/** Import each dealership's Super Group cars with its own stored commissions. Returns log lines. */
function sdSupergroupImportDealerships(array $dealerIds, int $actorId): array
{
    require_once __DIR__ . '/importers/SupergroupImporter.php';
    $lines = [];
    // Read these dealerships' car pages that aren't read yet (or whose photo links are due) first, for up to
    // SD_SUPERGROUP_ADD_READ_SECONDS, so their cars start with all their photos, VIN and description rather than the
    // stock list's one photo (11 Dec 2026). Whatever is left is read first on the next nightly run.
    $clientIds = array_filter(array_map(static fn($id) => sdSupergroupDealerBranch((int) $id), array_unique(array_map('intval', $dealerIds))));
    if ($clientIds) {
        @set_time_limit(SD_SUPERGROUP_ADD_READ_SECONDS + 300);
        $pages   = sdSupergroupReadPages(microtime(true) + SD_SUPERGROUP_ADD_READ_SECONDS, $clientIds);
        $lines[] = "Read {$pages['read']} car page(s) first" . ($pages['left'] ? ", {$pages['left']} left for the nightly run" : '') . '.';
    }
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $clientId = sdSupergroupDealerBranch($dealerId);
        $comm     = sdSupergroupDealerCommission($dealerId);
        if ($clientId === null || $comm['used'] === null || $comm['new'] === null) {
            continue;
        }
        try {
            $r = (new SupergroupImporter())->sync($dealerId, (string) $clientId, [
                'initiated_by'          => $actorId,
                'used_commission_type'  => $comm['used']['type'],
                'used_commission_value' => $comm['used']['value'],
                'new_commission_type'   => $comm['new']['type'],
                'new_commission_value'  => $comm['new']['value'],
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk supergroup dealerships] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * Super Group dealerships on SalesDesk (Super Group import switched on), with their Super Group dealership, commissions, cars
 * and whether they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string,
 *              client_id:?int, supergroup_name:?string, cars:int, commission:array}>
 */
function sdSupergroupDealerships(): array
{
    if (!sdImportersReady() || !sdSupergroupReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id, hb.client_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'supergroup' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'supergroup'
        LEFT JOIN supergroup_dealer_branches hb ON hb.dealer_id = d.id
        ORDER BY d.company_name
    ")->fetchAll();
    $names = sdSupergroupBranchNames(array_filter(array_column($rows, 'client_id')));
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
        'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
        'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
        'client_id' => $r['client_id'] !== null ? (int) $r['client_id'] : null,
        'supergroup_name' => $r['client_id'] !== null ? ($names[(int) $r['client_id']] ?? null) : null,
        'cars' => (int) $r['cars'], 'commission' => sdSupergroupDealerCommission((int) $r['id']),
    ], $rows);
}

/**
 * Give every Super Group dealership with no address yet the street address from Super Group's stock list. Never
 * overwrites an address someone already set. Returns [ok, message, filled count, names still without one].
 */
function sdSupergroupFillAddresses(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.', 0, []];
    }
    $branches = array_column(sdSupergroupBranches(), null, 'client_id');
    $pdo      = Database::getInstance();
    $filled   = 0;
    $missing  = [];
    foreach (sdSupergroupDealerships() as $d) {
        if ($d['address_id'] !== null) {
            continue;
        }
        $b    = $d['client_id'] !== null ? ($branches[$d['client_id']] ?? null) : null;
        $addr = $b !== null ? sdSupergroupAddressFor($b) : null;
        if ($addr === null) {
            $missing[] = $d['company_name'];
            continue;
        }
        try {
            $pdo->beginTransaction();
            $id = sdSupergroupSaveAddress($addr);
            $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")->execute([$id, $d['id']]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $d['id'], ['address_id' => null],
                ['address_id' => $id, 'address' => sdSupergroupAddressLine($addr), 'source' => 'supergroup_stock_list'], $actorId);
            $pdo->commit();
            $filled++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk supergroup addresses] ' . $e->getMessage());
            $missing[] = $d['company_name'];
        }
    }
    $msg = $filled ? "Added addresses to {$filled} Super Group dealership(s)." : 'No addresses were added.';
    if ($missing) {
        $msg .= ' No address in Super Group’s stock list for: ' . implode(', ', $missing) . '. Add those on each dealership’s Details tab.';
    }
    return [$filled > 0 || !$missing, $msg, $filled, $missing];
}
