<?php
/**
 * SalesDesk — add Eastvaal Motor Group's dealerships as SalesDesk dealerships (11 Dec 2026, 0063). Built from the Eastvaal
 * version (Alpine's line). Page: app/admin/eastvaal-dealerships.php (superadmin, step-up).
 *
 * Sfiso, 11 Dec 2026: same as Alpine. Each Eastvaal dealership is its own SalesDesk dealership with its own business
 * account, run by the platform until a dealer principal joins, offline by default (with a "Live straight away"
 * choice), with two commissions typed in per dealership (new cars; used and demo cars), no default filled in.
 *
 * The list comes from the nightly stock copy (eastvaal_stock, eastvaal_branches): every Eastvaal dealership with at
 * least one car read so far. Each new dealership is platform-managed (dealers.user_id NULL, verified, the superadmin as
 * operating manager), gets the street address and map position of one of its dealership pages, gets its own business
 * account, has Eastvaal import switched on, and is linked to its Eastvaal dealership.
 *
 * Mutators return [bool, string, …]. Needs 0029 (sdImportersReady) and 0063 (sdEastvaalReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/eastvaal.php';
require_once __DIR__ . '/imports.php';

const SD_EASTVAAL_ADD_READ_SECONDS = 600;   // reading new dealerships' car pages before their first import (in the background)

/**
 * Address for an Eastvaal dealership: the street address, town, postal code and map position of one of its dealership
 * pages, with the province from its town. Null when no page has given one yet.
 * @return array{how:string, site:?string, street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string, lat:?float, lng:?float}|null
 */
function sdEastvaalAddressFor(array $branch): ?array
{
    if (empty($branch['street']) && empty($branch['city'])) {
        return null;
    }
    require_once __DIR__ . '/admin_scope.php';
    $province = $branch['province'] ?? null;
    return [
        'how' => 'page', 'site' => null, 'street_line1' => $branch['street'] ?? null, 'suburb' => null, 'city' => $branch['city'] ?? null,
        'province' => in_array($province, SD_PROVINCES, true) ? $province : null, 'postal_code' => $branch['postal_code'] ?? null,
        'lat' => $branch['lat'] ?? null, 'lng' => $branch['lng'] ?? null,
    ];
}

/** One line for showing an address. */
function sdEastvaalAddressLine(array $a): string
{
    return implode(', ', array_filter([$a['street_line1'] ?? null, $a['suburb'] ?? null, $a['city'] ?? null,
        $a['province'] ?? null, $a['postal_code'] ?? null]));
}

/** Save an address (with its map position when known). @return int address id */
function sdEastvaalSaveAddress(array $addr): ?int
{
    require_once __DIR__ . '/admin_scope.php';
    $id = adminSaveAddress(null, $addr);
    if ($id && isset($addr['lat'], $addr['lng'])) {
        Database::getInstance()->prepare("UPDATE addresses SET latitude = ?, longitude = ? WHERE id = ?")
            ->execute([$addr['lat'], $addr['lng'], $id]);
    }
    return $id;
}

/** Name used to compare an Eastvaal dealership with existing dealerships: "Eastvaal Middelburg Ford" = "Middelburg Ford". */
function sdEastvaalNameKey(string $name): string
{
    $n = mb_strtolower(trim($name));
    $n = preg_replace('/\b(eastvaal|motor|motors|group|dealership|pty|ltd|the|centre|center)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^\p{L}0-9]+/u', '', $n) ?? '';
}

/** Suggested SalesDesk name: Eastvaal's own name for it ("Eastvaal Motor City", "Köhler Auto"). */
function sdEastvaalSuggestedName(string $name): string
{
    return mb_substr(trim(preg_replace('/\s+/', ' ', $name) ?? $name), 0, 120);
}

/**
 * Every Eastvaal dealership in the copy and where it stands on SalesDesk:
 *   linked — a SalesDesk dealership already lists it (dealer = that one)
 *   match  — not linked, but a SalesDesk dealership has the same name (dealer = that one). Not ticked: ticking it links
 *            that dealership and switches Eastvaal import on for it.
 *   new    — nothing on SalesDesk yet. Ticked: becomes a new dealership with its own business account.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, address:?string,
 *              suggested:string, state:string, dealer:?array, address:?array}>
 */
function sdEastvaalDealershipPlan(): array
{
    $branches = sdEastvaalBranches();
    if (!$branches) {
        return [];
    }
    $byKey = [];
    foreach (Database::getInstance()->query("SELECT id, company_name FROM dealers ORDER BY id")->fetchAll() as $d) {
        $k = sdEastvaalNameKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = array_merge($b, [                                     // 'address' becomes the parsed address
            'suggested' => sdEastvaalSuggestedName($b['name']), 'state' => 'new', 'dealer' => null,
            'address'   => sdEastvaalAddressFor($b),
        ]);
        $claimed = sdEastvaalBranchClaimedBy($b['client_id'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif (($hit = $byKey[sdEastvaalNameKey($b['name'])] ?? null) !== null) {
            $row['state']  = 'match';
            $row['dealer'] = $hit;
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => [$a['province'] ?? 'zz', $a['name']] <=> [$b['province'] ?? 'zz', $b['name']]);
    return $out;
}

/**
 * Put the ticked Eastvaal dealerships on SalesDesk. $picks: client_id => ['name' => string, 'new' => float,
 * 'used' => float] (amounts already checked by the page; checked again here). A 'match' row links to its existing
 * dealership; a 'new' row becomes a new platform-managed dealership with its own business account. Commissions are
 * stored on each dealership for its cars. The plan is worked out again here, not taken from the page.
 * Returns [ok, message, touched dealership ids].
 */
function sdEastvaalAddDealerships(array $picks, string $newType, string $usedType, bool $live, int $actorId): array
{
    if (!sdEastvaalReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0063 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add Eastvaal dealerships. Nothing was created.', []];
    }
    $plan    = array_column(sdEastvaalDealershipPlan(), null, 'client_id');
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
        if (($err = sdEastvaalCommissionError($usedType, $usedVal, $newType, $newVal)) !== '') {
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
                $on = $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'eastvaal', ?, NOW())");
                $on->execute([$dealerId, $actorId]);
                if ($on->rowCount() > 0) {
                    writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'eastvaal', 'on' => false],
                        ['importer' => 'eastvaal', 'on' => true, 'source' => 'eastvaal_dealerships'], $actorId);
                }
                $linked++;
            } else {
                $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($pick['name'] ?? '')) ?? ''), 0, 120);
                if (mb_strlen($name) < 2) {
                    $name = $row['suggested'];
                }
                $slug      = adminUniqueSlug('dealers', $name, 80);
                $addressId = $row['address'] !== null ? sdEastvaalSaveAddress($row['address']) : null;
                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                         created_by_admin_id, created_at, updated_at)
                    VALUES (?, NULL, ?, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
                ")->execute([generateUuidV4(), $name, $slug, $addressId, $live ? 1 : 0, $actorId]);
                $dealerId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at) VALUES (?, ?, 'operate', ?, NOW())")
                    ->execute([$dealerId, $actorId, $actorId]);
                $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'eastvaal', ?, NOW())")
                    ->execute([$dealerId, $actorId]);
                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified', 'is_active' => $live ? 1 : 0,
                    'source' => 'eastvaal_dealership', 'eastvaal_dealer_term_id' => $clientId, 'eastvaal_name' => $row['name'],
                    'address' => $row['address'] !== null ? sdEastvaalAddressLine($row['address']) : null,
                ], $actorId);
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'eastvaal', 'on' => false],
                    ['importer' => 'eastvaal', 'on' => true], $actorId);
                sdEnsureDealerOrganization($dealerId, $actorId);       // its own business account
                $created++;
            }
            sdEastvaalLinkBranch($dealerId, $clientId, $actorId);
            sdEastvaalSetDealerCommission($dealerId, $usedType, $usedVal, $newType, $newVal);
            writeAuditLog('dealer.eastvaal_commission', 'dealer', $dealerId, null, [
                'new' => ['type' => $newType, 'value' => $newVal], 'used_and_demo' => ['type' => $usedType, 'value' => $usedVal],
            ], $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk eastvaal dealerships] ' . $clientId . ': ' . $e->getMessage());
            $skipped[] = "{$row['name']} (couldn’t be added: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = $created ? "{$created} Eastvaal dealership(s) added" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    if ($linked) {
        $msg .= ($msg !== '' ? ', and ' : '') . "{$linked} existing dealership(s) linked to Eastvaal";
    }
    $msg .= '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/** Import each dealership's Eastvaal cars with its own stored commissions. Returns log lines. */
function sdEastvaalImportDealerships(array $dealerIds, int $actorId): array
{
    require_once __DIR__ . '/importers/EastvaalImporter.php';
    $lines = [];
    // Read these dealerships' car pages that aren't read yet first, for up to SD_EASTVAAL_ADD_READ_SECONDS, so their cars
    // come in now (a car is imported once its page is read). Whatever is left is read first on the next nightly run.
    $branchIds = array_filter(array_map(static fn($id) => sdEastvaalDealerBranch((int) $id), array_unique(array_map('intval', $dealerIds))));
    if ($branchIds) {
        @set_time_limit(SD_EASTVAAL_ADD_READ_SECONDS + 300);
        $pages   = sdEastvaalReadPages(microtime(true) + SD_EASTVAAL_ADD_READ_SECONDS, $branchIds);
        $lines[] = "Read {$pages['read']} car page(s) first" . ($pages['left'] ? ", {$pages['left']} left for the nightly run" : '') . '.';
    }
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $clientId = sdEastvaalDealerBranch($dealerId);
        $comm     = sdEastvaalDealerCommission($dealerId);
        if ($clientId === null || $comm['used'] === null || $comm['new'] === null) {
            continue;
        }
        try {
            $r = (new EastvaalImporter())->sync($dealerId, (string) $clientId, [
                'initiated_by'          => $actorId,
                'used_commission_type'  => $comm['used']['type'],
                'used_commission_value' => $comm['used']['value'],
                'new_commission_type'   => $comm['new']['type'],
                'new_commission_value'  => $comm['new']['value'],
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk eastvaal dealerships] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * Eastvaal dealerships on SalesDesk (Eastvaal import switched on), with their Eastvaal dealership, commissions, cars
 * and whether they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string,
 *              client_id:?int, eastvaal_name:?string, cars:int, commission:array}>
 */
function sdEastvaalDealerships(): array
{
    if (!sdImportersReady() || !sdEastvaalReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id, hb.branch_id AS client_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'eastvaal' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'eastvaal'
        LEFT JOIN eastvaal_dealer_branches hb ON hb.dealer_id = d.id
        ORDER BY d.company_name
    ")->fetchAll();
    $names = sdEastvaalBranchNames(array_filter(array_column($rows, 'client_id')));
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
        'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
        'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
        'client_id' => $r['client_id'] !== null ? (int) $r['client_id'] : null,
        'eastvaal_name' => $r['client_id'] !== null ? ($names[(int) $r['client_id']] ?? null) : null,
        'cars' => (int) $r['cars'], 'commission' => sdEastvaalDealerCommission((int) $r['id']),
    ], $rows);
}

/**
 * Give every Eastvaal dealership with no address yet the address of its Eastvaal dealership page. Never overwrites an
 * address someone already set. Returns [ok, message, filled count, names still without one].
 */
function sdEastvaalFillAddresses(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.', 0, []];
    }
    $branches = array_column(sdEastvaalBranches(), null, 'client_id');
    $pdo      = Database::getInstance();
    $filled   = 0;
    $missing  = [];
    foreach (sdEastvaalDealerships() as $d) {
        if ($d['address_id'] !== null) {
            continue;
        }
        $b    = $d['client_id'] !== null ? ($branches[$d['client_id']] ?? null) : null;
        $addr = $b !== null ? sdEastvaalAddressFor($b) : null;
        if ($addr === null) {
            $missing[] = $d['company_name'];
            continue;
        }
        try {
            $pdo->beginTransaction();
            $id = sdEastvaalSaveAddress($addr);
            $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")->execute([$id, $d['id']]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $d['id'], ['address_id' => null],
                ['address_id' => $id, 'address' => sdEastvaalAddressLine($addr), 'source' => 'eastvaal_dealership_page'], $actorId);
            $pdo->commit();
            $filled++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk eastvaal addresses] ' . $e->getMessage());
            $missing[] = $d['company_name'];
        }
    }
    $msg = $filled ? "Added addresses to {$filled} Eastvaal dealership(s)." : 'No addresses were added.';
    if ($missing) {
        $msg .= ' No address on Eastvaal’s dealership page for: ' . implode(', ', $missing) . '. Add those on each dealership’s Details tab.';
    }
    return [$filled > 0 || !$missing, $msg, $filled, $missing];
}
