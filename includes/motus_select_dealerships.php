<?php
/**
 * SalesDesk — add Motus Select's dealerships as SalesDesk dealerships (6 Dec 2026, 0049).
 * Page: app/admin/motus-dealerships.php (superadmin, step-up).
 *
 * Sfiso, 6 Dec 2026: Motus is set up like the other brand importers, from Motus Select (all brands, used and demo).
 * One SalesDesk dealership per Motus Select dealership, each with its own business account; two commissions per
 * dealership (new cars; used and demo cars), typed in with no default for new ones; offline by default (with a live
 * option, like Hatfield and NTT). The Motus dealerships SalesDesk already had are linked automatically by name
 * (sdMotusSelectAutoLink, includes/motus_select.php) and start with today's commission for both.
 *
 * The list comes from the nightly copy (motus_stock): every Motus Select dealership with at least one car read so far.
 * Each new dealership is platform-managed (dealers.user_id NULL, verified, the superadmin as operating manager), gets
 * the address and map position Motus Select shows for it, gets its own business account, has Motus import switched
 * on, and is linked to its Motus Select dealership.
 *
 * Mutators return [bool, string, …]. Needs 0029 (sdImportersReady) and 0049 (sdMotusSelectReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/motus_select.php';
require_once __DIR__ . '/imports.php';

/**
 * A dealership's address as SalesDesk stores it, from the address Motus Select shows (motus_stock). Null when it has none.
 * @return array{street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string, lat:?float, lng:?float}|null
 */
function sdMotusSelectAddressFor(array $branch): ?array
{
    if (trim((string) ($branch['address'] ?? '')) === '') {
        return null;
    }
    $a = sdMotusSelectSplitAddress((string) $branch['address']);
    if ($a['street'] === null && $a['city'] === null) {
        return null;
    }
    return [
        'street_line1' => $a['street'],
        'suburb'       => $a['suburb'],
        'city'         => $a['city'],
        'province'     => $branch['province'] ?? null,
        'postal_code'  => $a['postal_code'],
        'lat'          => $branch['lat'] ?? null,
        'lng'          => $branch['lng'] ?? null,
    ];
}

/** One line for showing an address. */
function sdMotusSelectAddressLine(array $a): string
{
    return implode(', ', array_filter([$a['street_line1'] ?? null, $a['suburb'] ?? null, $a['city'] ?? null, $a['province'] ?? null, $a['postal_code'] ?? null]));
}

/** Save an address (with its map position when known). @return ?int address id */
function sdMotusSelectSaveAddress(array $addr): ?int
{
    require_once __DIR__ . '/admin_scope.php';
    $id = adminSaveAddress(null, $addr);
    if ($id && isset($addr['lat'], $addr['lng'])) {
        Database::getInstance()->prepare("UPDATE addresses SET latitude = ?, longitude = ? WHERE id = ?")
            ->execute([$addr['lat'], $addr['lng'], $id]);
    }
    return $id;
}

/** Name used to compare a Motus Select dealership with existing dealerships: lower case, letters and digits, no group words. */
function sdMotusSelectLooseKey(string $name): string
{
    $n = mb_strtolower(trim($name));
    $n = str_replace('volkswagen', 'vw', $n);
    $n = preg_replace('/\b(motus|select|motor|motors|group|dealership|pty|ltd|the)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^a-z0-9]+/', '', $n) ?? '';
}

/**
 * Every Motus Select dealership in the copy and where it stands on SalesDesk: linked (a SalesDesk dealership lists it), match
 * (not linked, a dealership has the same name: not ticked) or new (ticked).
 * @return list<array{dealership_id:int, name:string, cars:int, used:int, demo:int, province:?string, suggested:string,
 *              state:string, dealer:?array, address:?array}>
 */
function sdMotusSelectDealershipPlan(): array
{
    $branches = sdMotusSelectBranches();
    if (!$branches) {
        return [];
    }
    $byKey = [];
    foreach (Database::getInstance()->query("SELECT id, company_name FROM dealers ORDER BY id")->fetchAll() as $d) {
        $k = sdMotusSelectLooseKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = array_merge($b, [
            'suggested' => mb_substr(trim(preg_replace('/\s+/', ' ', $b['name']) ?? $b['name']), 0, 120),
            'state' => 'new', 'dealer' => null, 'address' => sdMotusSelectAddressFor($b),
        ]);
        $claimed = sdMotusSelectBranchClaimedBy($b['dealership_id'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif (($hit = $byKey[sdMotusSelectLooseKey($b['name'])] ?? null) !== null) {
            $row['state']  = 'match';
            $row['dealer'] = $hit;
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => [$a['province'] ?? 'zz', $a['name']] <=> [$b['province'] ?? 'zz', $b['name']]);
    return $out;
}

/**
 * Put the ticked Motus Select dealerships on SalesDesk. $picks: dealership_id => ['name' => string, 'new' => float, 'used' => float].
 * A 'match' row links to its existing dealership; a 'new' row becomes a new platform-managed dealership with its own
 * business account. The plan is worked out again here. Returns [ok, message, touched dealership ids].
 */
function sdMotusSelectAddDealerships(array $picks, string $newType, string $usedType, bool $live, int $actorId): array
{
    if (!sdMotusSelectReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0049 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add Motus dealerships. Nothing was created.', []];
    }
    $plan    = array_column(sdMotusSelectDealershipPlan(), null, 'dealership_id');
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
        if (($err = sdMotusSelectCommissionError($usedType, $usedVal, $newType, $newVal)) !== '') {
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
                $on = $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'motus', ?, NOW())");
                $on->execute([$dealerId, $actorId]);
                if ($on->rowCount() > 0) {
                    writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'motus', 'on' => false],
                        ['importer' => 'motus', 'on' => true, 'source' => 'motus_dealerships'], $actorId);
                }
                $linked++;
            } else {
                $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($pick['name'] ?? '')) ?? ''), 0, 120);
                if (mb_strlen($name) < 2) {
                    $name = $row['suggested'];
                }
                $slug      = adminUniqueSlug('dealers', $name, 80);
                $addressId = $row['address'] !== null ? sdMotusSelectSaveAddress($row['address']) : null;
                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                         created_by_admin_id, created_at, updated_at)
                    VALUES (?, NULL, ?, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
                ")->execute([generateUuidV4(), $name, $slug, $addressId, $live ? 1 : 0, $actorId]);
                $dealerId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at) VALUES (?, ?, 'operate', ?, NOW())")
                    ->execute([$dealerId, $actorId, $actorId]);
                $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'motus', ?, NOW())")
                    ->execute([$dealerId, $actorId]);
                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified', 'is_active' => $live ? 1 : 0,
                    'source' => 'motus_select_dealership', 'motus_select_dealership_id' => $branchId, 'motus_select_name' => $row['name'],
                    'address' => $row['address'] !== null ? sdMotusSelectAddressLine($row['address']) : null,
                ], $actorId);
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'motus', 'on' => false],
                    ['importer' => 'motus', 'on' => true], $actorId);
                sdEnsureDealerOrganization($dealerId, $actorId);       // its own business account
                $created++;
            }
            sdMotusSelectLinkBranch($dealerId, $branchId, $actorId);
            sdMotusSelectSetDealerCommission($dealerId, $usedType, $usedVal, $newType, $newVal);
            writeAuditLog('dealer.motus_commission', 'dealer', $dealerId, null, [
                'new' => ['type' => $newType, 'value' => $newVal], 'used_and_demo' => ['type' => $usedType, 'value' => $usedVal],
            ], $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk motus dealerships] ' . $branchId . ': ' . $e->getMessage());
            $skipped[] = "{$row['name']} (couldn’t be added: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = $created ? "{$created} Motus dealership(s) added" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    if ($linked) {
        $msg .= ($msg !== '' ? ', and ' : '') . "{$linked} existing dealership(s) linked to Motus Select";
    }
    $msg .= '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/** Import each dealership's Motus Select cars with its own stored commissions. Returns log lines. */
function sdMotusSelectImportDealerships(array $dealerIds, int $actorId): array
{
    require_once __DIR__ . '/importers/MotusSelectImporter.php';
    $lines = [];
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $branchId = sdMotusSelectDealerBranch($dealerId);
        $comm     = sdMotusSelectDealerCommission($dealerId);
        if ($branchId === null || $comm['used'] === null || $comm['new'] === null) {
            continue;
        }
        try {
            $r = (new MotusSelectImporter())->sync($dealerId, (string) $branchId, [
                'initiated_by'          => $actorId,
                'used_commission_type'  => $comm['used']['type'],
                'used_commission_value' => $comm['used']['value'],
                'new_commission_type'   => $comm['new']['type'],
                'new_commission_value'  => $comm['new']['value'],
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk motus dealerships] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * Motus dealerships on SalesDesk (Motus import switched on), with their Motus Select dealership, commissions, cars and whether
 * they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string,
 *              branch_id:?int, ms_name:?string, cars:int, commission:array}>
 */
function sdMotusSelectDealerships(): array
{
    if (!sdImportersReady() || !sdMotusSelectReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id, mb.dealership_id AS branch_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'motus' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'motus'
        LEFT JOIN motus_dealer_branches mb ON mb.dealer_id = d.id
        ORDER BY d.company_name
    ")->fetchAll();
    $names = sdMotusSelectBranchNames(array_filter(array_column($rows, 'branch_id')));
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
        'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
        'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
        'branch_id' => $r['branch_id'] !== null ? (int) $r['branch_id'] : null,
        'ms_name' => $r['branch_id'] !== null ? ($names[(int) $r['branch_id']] ?? null) : null,
        'cars' => (int) $r['cars'], 'commission' => sdMotusSelectDealerCommission((int) $r['id']),
    ], $rows);
}

/** Give every Motus dealership with no address yet the address Motus Select shows for it. Never overwrites one already set. */
function sdMotusSelectFillAddresses(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.', 0, []];
    }
    $branches = array_column(sdMotusSelectBranches(), null, 'dealership_id');
    $pdo      = Database::getInstance();
    $filled   = 0;
    $missing  = [];
    foreach (sdMotusSelectDealerships() as $d) {
        if ($d['address_id'] !== null) {
            continue;
        }
        $addr = $d['branch_id'] !== null && isset($branches[$d['branch_id']]) ? sdMotusSelectAddressFor($branches[$d['branch_id']]) : null;
        if ($addr === null) {
            $missing[] = $d['company_name'];
            continue;
        }
        try {
            $pdo->beginTransaction();
            $id = sdMotusSelectSaveAddress($addr);
            $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")->execute([$id, $d['id']]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $d['id'], ['address_id' => null],
                ['address_id' => $id, 'address' => sdMotusSelectAddressLine($addr), 'source' => 'motus_select'], $actorId);
            $pdo->commit();
            $filled++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk motus addresses] ' . $e->getMessage());
            $missing[] = $d['company_name'];
        }
    }
    $msg = $filled ? "Added addresses to {$filled} Motus dealership(s)." : 'No addresses were added.';
    if ($missing) {
        $msg .= ' No address on Motus Select for: ' . implode(', ', $missing) . '. Add those on each dealership’s Details tab.';
    }
    return [$filled > 0 || !$missing, $msg, $filled, $missing];
}
