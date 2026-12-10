<?php
/**
 * SalesDesk — add NMI's dealerships as SalesDesk dealerships (10 Dec 2026, 0051).
 * Page: app/admin/nmi-dealerships.php (superadmin, step-up).
 *
 * Sfiso, 10 Dec 2026: same as CMH and NTT: one SalesDesk dealership per NMI dealership, each with its own business
 * account, two commissions typed in per dealership (new cars; used and demo cars) with no default, offline by default
 * with a "Live straight away" choice.
 *
 * The list comes from the nightly stock copy (nmi_stock, nmi_dealers): every NMI dealership with at least one car read
 * so far, named as its car pages name it. Each new dealership is platform-managed (dealers.user_id NULL, verified, the
 * superadmin as operating manager), gets the address its car pages give, gets its own business account, has NMI import
 * switched on, and is linked to its NMI dealership.
 *
 * Mutators return [bool, string, …]. Needs 0029 (sdImportersReady) and 0051 (sdNmiReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/nmi.php';
require_once __DIR__ . '/imports.php';

/**
 * A dealership's address as SalesDesk stores it, from its car pages (nmi_dealers). Null when it has none.
 * @return array{street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string, lat:?float, lng:?float}|null
 */
function sdNmiAddressFor(array $branch): ?array
{
    if (empty($branch['street']) && empty($branch['city'])) {
        return null;
    }
    return [
        'street_line1' => !empty($branch['street']) ? mb_substr((string) $branch['street'], 0, 120) : null,
        'suburb'       => $branch['suburb'] ?? null,
        'city'         => !empty($branch['city']) ? (string) $branch['city'] : null,
        'province'     => $branch['province'] ?? null,
        'postal_code'  => $branch['postal_code'] ?? null,
        'lat'          => null,
        'lng'          => null,
    ];
}

/** One line for showing an address. */
function sdNmiAddressLine(array $a): string
{
    return implode(', ', array_filter([$a['street_line1'] ?? null, $a['suburb'] ?? null, $a['city'] ?? null, $a['province'] ?? null, $a['postal_code'] ?? null]));
}

/** Save an address (with its map position when known). @return ?int address id */
function sdNmiSaveAddress(array $addr): ?int
{
    require_once __DIR__ . '/admin_scope.php';
    $id = adminSaveAddress(null, $addr);
    if ($id && isset($addr['lat'], $addr['lng'])) {
        Database::getInstance()->prepare("UPDATE addresses SET latitude = ?, longitude = ? WHERE id = ?")
            ->execute([$addr['lat'], $addr['lng'], $id]);
    }
    return $id;
}

/**
 * Every NMI dealership in the copy and where it stands on SalesDesk: linked (a SalesDesk dealership lists it), match
 * (not linked, a dealership has the same name: not ticked) or new (ticked).
 * @return list<array{nmi_dealer_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, suggested:string,
 *              state:string, dealer:?array, address:?array}>
 */
function sdNmiDealershipPlan(): array
{
    $branches = sdNmiBranches();
    if (!$branches) {
        return [];
    }
    $byKey = [];
    foreach (Database::getInstance()->query("SELECT id, company_name FROM dealers ORDER BY id")->fetchAll() as $d) {
        $k = sdNmiNameKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = array_merge($b, [
            'suggested' => mb_substr(trim(preg_replace('/\s+/', ' ', $b['name']) ?? $b['name']), 0, 120),
            'state' => 'new', 'dealer' => null, 'address' => sdNmiAddressFor($b),
        ]);
        $claimed = sdNmiBranchClaimedBy($b['nmi_dealer_id'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif (($hit = $byKey[sdNmiNameKey($b['name'])] ?? null) !== null) {
            $row['state']  = 'match';
            $row['dealer'] = $hit;
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => [$a['province'] ?? 'zz', $a['name']] <=> [$b['province'] ?? 'zz', $b['name']]);
    return $out;
}

/**
 * Put the ticked NMI dealerships on SalesDesk. $picks: nmi_dealer_id => ['name' => string, 'new' => float, 'used' => float].
 * A 'match' row links to its existing dealership; a 'new' row becomes a new platform-managed dealership with its own
 * business account. The plan is worked out again here. Returns [ok, message, touched dealership ids].
 */
function sdNmiAddDealerships(array $picks, string $newType, string $usedType, bool $live, int $actorId): array
{
    if (!sdNmiReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0051 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add NMI dealerships. Nothing was created.', []];
    }
    $plan    = array_column(sdNmiDealershipPlan(), null, 'nmi_dealer_id');
    $pdo     = Database::getInstance();
    $touched = [];
    $created = 0;
    $linked  = 0;
    $skipped = [];
    foreach ($picks as $branchId => $pick) {
        $branchId = (int) $branchId;
        $row = $plan[$branchId] ?? null;
        if ($row === null) {
            continue;
        }
        $newVal  = (float) ($pick['new'] ?? 0);
        $usedVal = (float) ($pick['used'] ?? 0);
        if (($err = sdNmiCommissionError($usedType, $usedVal, $newType, $newVal)) !== '') {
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
                $on = $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'nmi', ?, NOW())");
                $on->execute([$dealerId, $actorId]);
                if ($on->rowCount() > 0) {
                    writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'nmi', 'on' => false],
                        ['importer' => 'nmi', 'on' => true, 'source' => 'nmi_dealerships'], $actorId);
                }
                $linked++;
            } else {
                $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($pick['name'] ?? '')) ?? ''), 0, 120);
                if (mb_strlen($name) < 2) {
                    $name = $row['suggested'];
                }
                $slug      = adminUniqueSlug('dealers', $name, 80);
                $addressId = $row['address'] !== null ? sdNmiSaveAddress($row['address']) : null;
                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                         created_by_admin_id, created_at, updated_at)
                    VALUES (?, NULL, ?, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
                ")->execute([generateUuidV4(), $name, $slug, $addressId, $live ? 1 : 0, $actorId]);
                $dealerId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at) VALUES (?, ?, 'operate', ?, NOW())")
                    ->execute([$dealerId, $actorId, $actorId]);
                $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'nmi', ?, NOW())")
                    ->execute([$dealerId, $actorId]);
                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified', 'is_active' => $live ? 1 : 0,
                    'source' => 'nmi_dealership', 'nmi_dealer_id' => $branchId, 'nmi_name' => $row['name'],
                    'address' => $row['address'] !== null ? sdNmiAddressLine($row['address']) : null,
                ], $actorId);
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'nmi', 'on' => false],
                    ['importer' => 'nmi', 'on' => true], $actorId);
                sdEnsureDealerOrganization($dealerId, $actorId);       // its own business account
                $created++;
            }
            sdNmiLinkBranch($dealerId, $branchId, $actorId);
            sdNmiSetDealerCommission($dealerId, $usedType, $usedVal, $newType, $newVal);
            writeAuditLog('dealer.nmi_commission', 'dealer', $dealerId, null, [
                'new' => ['type' => $newType, 'value' => $newVal], 'used_and_demo' => ['type' => $usedType, 'value' => $usedVal],
            ], $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk nmi dealerships] ' . $branchId . ': ' . $e->getMessage());
            $skipped[] = "{$row['name']} (couldn’t be added: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = $created ? "{$created} NMI dealership(s) added" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    if ($linked) {
        $msg .= ($msg !== '' ? ', and ' : '') . "{$linked} existing dealership(s) linked to NMI";
    }
    $msg .= '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/** Import each dealership's NMI cars with its own stored commissions. Returns log lines. */
function sdNmiImportDealerships(array $dealerIds, int $actorId): array
{
    require_once __DIR__ . '/importers/NmiImporter.php';
    $lines = [];
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $branchId = sdNmiDealerBranch($dealerId);
        $comm     = sdNmiDealerCommission($dealerId);
        if ($branchId === null || $comm['used'] === null || $comm['new'] === null) {
            continue;
        }
        try {
            $r = (new NmiImporter())->sync($dealerId, (string) $branchId, [
                'initiated_by'          => $actorId,
                'used_commission_type'  => $comm['used']['type'],
                'used_commission_value' => $comm['used']['value'],
                'new_commission_type'   => $comm['new']['type'],
                'new_commission_value'  => $comm['new']['value'],
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk nmi dealerships] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * NMI dealerships on SalesDesk (NMI import switched on), with their NMI dealership, commissions, cars and whether
 * they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string,
 *              branch_id:?int, nmi_name:?string, cars:int, commission:array}>
 */
function sdNmiDealerships(): array
{
    if (!sdImportersReady() || !sdNmiReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id, nb.nmi_dealer_id AS branch_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'nmi' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'nmi'
        LEFT JOIN nmi_dealer_branches nb ON nb.dealer_id = d.id
        ORDER BY d.company_name
    ")->fetchAll();
    $names = sdNmiBranchNames(array_filter(array_column($rows, 'branch_id')));
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
        'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
        'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
        'branch_id' => $r['branch_id'] !== null ? (int) $r['branch_id'] : null,
        'nmi_name' => $r['branch_id'] !== null ? ($names[(int) $r['branch_id']] ?? null) : null,
        'cars' => (int) $r['cars'], 'commission' => sdNmiDealerCommission((int) $r['id']),
    ], $rows);
}

/** Give every NMI dealership with no address yet the address its NMI dealership page shows. Never overwrites one already set. */
function sdNmiFillAddresses(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.', 0, []];
    }
    $branches = array_column(sdNmiBranches(), null, 'nmi_dealer_id');
    $pdo      = Database::getInstance();
    $filled   = 0;
    $missing  = [];
    foreach (sdNmiDealerships() as $d) {
        if ($d['address_id'] !== null) {
            continue;
        }
        $addr = $d['branch_id'] !== null && isset($branches[$d['branch_id']]) ? sdNmiAddressFor($branches[$d['branch_id']]) : null;
        if ($addr === null) {
            $missing[] = $d['company_name'];
            continue;
        }
        try {
            $pdo->beginTransaction();
            $id = sdNmiSaveAddress($addr);
            $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")->execute([$id, $d['id']]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $d['id'], ['address_id' => null],
                ['address_id' => $id, 'address' => sdNmiAddressLine($addr), 'source' => 'nmi_car_pages'], $actorId);
            $pdo->commit();
            $filled++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk nmi addresses] ' . $e->getMessage());
            $missing[] = $d['company_name'];
        }
    }
    $msg = $filled ? "Added addresses to {$filled} NMI dealership(s)." : 'No addresses were added.';
    if ($missing) {
        $msg .= ' No address on NMI’s car pages for: ' . implode(', ', $missing) . '. Add those on each dealership’s Details tab.';
    }
    return [$filled > 0 || !$missing, $msg, $filled, $missing];
}
