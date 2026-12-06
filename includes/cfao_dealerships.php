<?php
/**
 * SalesDesk — add CFAO Mobility's brand branches as SalesDesk dealerships (5 Dec 2026, 0047).
 * Page: app/admin/cfao-dealerships.php (superadmin, step-up).
 *
 * Sfiso, 5 Dec 2026: one SalesDesk dealership per CFAO brand branch, each with its own business account, two
 * commissions typed in per dealership (new cars; used and demo cars) with no default, and offline: "we will keep the
 * cars offline, and only go live after communicating with CFAO".
 *
 * The list comes from the nightly stock copy (cfao_stock): every branch with at least one car or bakkie read so far
 * (the first complete read takes several nights, so branches appear as their cars are read). Each new dealership is
 * platform-managed (dealers.user_id NULL, verified, the superadmin as operating manager), gets the address and map
 * position its car pages show, gets its own business account, has CFAO import switched on, and is linked to its branch.
 *
 * Mutators return [bool, string, …]. Needs 0029 (sdImportersReady) and 0047 (sdCfaoReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/cfao.php';
require_once __DIR__ . '/imports.php';

/**
 * A branch's address as SalesDesk stores it, from what its car pages show ("1 Voortrekker Rd, Bellville, Cape Town,
 * 7535" + city + province + map position). Null when the pages show none.
 * @return array{street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string, lat:?float, lng:?float}|null
 */
function sdCfaoAddressFor(array $branch): ?array
{
    $raw = trim((string) ($branch['address'] ?? ''));
    if ($raw === '' && empty($branch['city'])) {
        return null;
    }
    $postal = null;
    if (preg_match('/[,\s]+(\d{4})\s*(?:,?\s*south africa)?\s*$/i', $raw, $m)) {
        $postal = $m[1];
        $raw    = trim(substr($raw, 0, -strlen($m[0])), " ,");
    }
    // "1 Voortrekker Rd, Bellville, Cape Town" with city "Bellville" → street "1 Voortrekker Rd", suburb Bellville,
    // city Cape Town. "Cnr Boundary & Comaro St, Oakdene, Johannesburg" with city "Johannesburg" → suburb Oakdene.
    $parts  = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn($p) => $p !== '' && $p !== '&'));
    $city   = !empty($branch['city']) ? trim((string) $branch['city']) : null;
    $suburb = null;
    $at     = $city !== null ? array_search(mb_strtolower($city), array_map('mb_strtolower', $parts), true) : false;
    $n      = count($parts);
    if ($at !== false && $at > 0 && $at < $n - 1) {
        $suburb = $parts[$at];
        $city   = $parts[$n - 1];
        $parts  = array_slice($parts, 0, $at);
    } elseif ($at !== false && $at > 0 && $at === $n - 1) {
        $parts = array_slice($parts, 0, $at);
        if (count($parts) >= 2) {
            $suburb = array_pop($parts);
        }
    }
    $street = trim(preg_replace('/\s*&\s*$/', '', implode(', ', $parts)) ?? '');
    // "Cnr Witkoppen &, Cedar Rd": CFAO's own comma after "&"
    $street = (string) preg_replace('/&\s*,\s*/', '& ', $street);
    return [
        'street_line1' => $street !== '' ? mb_substr($street, 0, 120) : null,
        'suburb'       => $suburb !== null ? mb_substr($suburb, 0, 80) : null,
        'city'         => $city !== null && $city !== '' ? mb_substr($city, 0, 80) : null,
        'province'     => $branch['province'] ?? null,
        'postal_code'  => $postal,
        'lat'          => $branch['lat'] ?? null,
        'lng'          => $branch['lng'] ?? null,
    ];
}

/** One line for showing an address. */
function sdCfaoAddressLine(array $a): string
{
    return implode(', ', array_filter([$a['street_line1'] ?? null, $a['suburb'] ?? null, $a['city'] ?? null, $a['province'] ?? null, $a['postal_code'] ?? null]));
}

/** Save an address (with its map position when known). @return ?int address id */
function sdCfaoSaveAddress(array $addr): ?int
{
    require_once __DIR__ . '/admin_scope.php';
    $id = adminSaveAddress(null, $addr);
    if ($id && isset($addr['lat'], $addr['lng'])) {
        Database::getInstance()->prepare("UPDATE addresses SET latitude = ?, longitude = ? WHERE id = ?")
            ->execute([$addr['lat'], $addr['lng'], $id]);
    }
    return $id;
}

/** Name used to compare a CFAO branch with existing dealerships: lower case, letters and digits, no group words. */
function sdCfaoNameKey(string $name): string
{
    $n = mb_strtolower(trim($name));
    $n = str_replace('volkswagen', 'vw', $n);
    $n = preg_replace('/\b(cfao|mobility|motor|motors|group|dealership|pty|ltd|the)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^a-z0-9]+/', '', $n) ?? '';
}

/**
 * Every CFAO branch in the copy and where it stands on SalesDesk: linked (a SalesDesk dealership lists it), match (not
 * linked, a dealership has the same name: not ticked) or new (ticked).
 * @return list<array{branch_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, suggested:string,
 *              state:string, dealer:?array, address:?array}>
 */
function sdCfaoDealershipPlan(): array
{
    $branches = sdCfaoBranches();
    if (!$branches) {
        return [];
    }
    $byKey = [];
    foreach (Database::getInstance()->query("SELECT id, company_name FROM dealers ORDER BY id")->fetchAll() as $d) {
        $k = sdCfaoNameKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = array_merge($b, [                     // 'address' becomes the parsed address (it was the text its car pages show)
            'suggested' => mb_substr(trim(preg_replace('/\s+/', ' ', $b['name']) ?? $b['name']), 0, 120),
            'state' => 'new', 'dealer' => null, 'address' => sdCfaoAddressFor($b),
        ]);
        $claimed = sdCfaoBranchClaimedBy($b['branch_id'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif (($hit = $byKey[sdCfaoNameKey($b['name'])] ?? null) !== null) {
            $row['state']  = 'match';
            $row['dealer'] = $hit;
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => [$a['province'] ?? 'zz', $a['name']] <=> [$b['province'] ?? 'zz', $b['name']]);
    return $out;
}

/**
 * Put the ticked CFAO branches on SalesDesk. $picks: branch_id => ['name' => string, 'new' => float, 'used' => float].
 * A 'match' row links to its existing dealership; a 'new' row becomes a new platform-managed dealership with its own
 * business account. The plan is worked out again here. Returns [ok, message, touched dealership ids].
 */
function sdCfaoAddDealerships(array $picks, string $newType, string $usedType, bool $live, int $actorId): array
{
    if (!sdCfaoReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0047 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add CFAO dealerships. Nothing was created.', []];
    }
    $plan    = array_column(sdCfaoDealershipPlan(), null, 'branch_id');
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
        if (($err = sdCfaoCommissionError($usedType, $usedVal, $newType, $newVal)) !== '') {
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
                $on = $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'cfao', ?, NOW())");
                $on->execute([$dealerId, $actorId]);
                if ($on->rowCount() > 0) {
                    writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'cfao', 'on' => false],
                        ['importer' => 'cfao', 'on' => true, 'source' => 'cfao_dealerships'], $actorId);
                }
                $linked++;
            } else {
                $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($pick['name'] ?? '')) ?? ''), 0, 120);
                if (mb_strlen($name) < 2) {
                    $name = $row['suggested'];
                }
                $slug      = adminUniqueSlug('dealers', $name, 80);
                $addressId = $row['address'] !== null ? sdCfaoSaveAddress($row['address']) : null;
                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                         created_by_admin_id, created_at, updated_at)
                    VALUES (?, NULL, ?, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
                ")->execute([generateUuidV4(), $name, $slug, $addressId, $live ? 1 : 0, $actorId]);
                $dealerId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at) VALUES (?, ?, 'operate', ?, NOW())")
                    ->execute([$dealerId, $actorId, $actorId]);
                $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'cfao', ?, NOW())")
                    ->execute([$dealerId, $actorId]);
                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified', 'is_active' => $live ? 1 : 0,
                    'source' => 'cfao_dealership', 'cfao_branch_id' => $branchId, 'cfao_name' => $row['name'],
                    'address' => $row['address'] !== null ? sdCfaoAddressLine($row['address']) : null,
                ], $actorId);
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'cfao', 'on' => false],
                    ['importer' => 'cfao', 'on' => true], $actorId);
                sdEnsureDealerOrganization($dealerId, $actorId);       // its own business account
                $created++;
            }
            sdCfaoLinkBranch($dealerId, $branchId, $actorId);
            sdCfaoSetDealerCommission($dealerId, $usedType, $usedVal, $newType, $newVal);
            writeAuditLog('dealer.cfao_commission', 'dealer', $dealerId, null, [
                'new' => ['type' => $newType, 'value' => $newVal], 'used_and_demo' => ['type' => $usedType, 'value' => $usedVal],
            ], $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk cfao dealerships] ' . $branchId . ': ' . $e->getMessage());
            $skipped[] = "{$row['name']} (couldn’t be added: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = $created ? "{$created} CFAO dealership(s) added" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    if ($linked) {
        $msg .= ($msg !== '' ? ', and ' : '') . "{$linked} existing dealership(s) linked to CFAO";
    }
    $msg .= '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/** Import each dealership's CFAO cars with its own stored commissions. Returns log lines. */
function sdCfaoImportDealerships(array $dealerIds, int $actorId): array
{
    require_once __DIR__ . '/importers/CfaoImporter.php';
    $lines = [];
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $branchId = sdCfaoDealerBranch($dealerId);
        $comm     = sdCfaoDealerCommission($dealerId);
        if ($branchId === null || $comm['used'] === null || $comm['new'] === null) {
            continue;
        }
        try {
            $r = (new CfaoImporter())->sync($dealerId, (string) $branchId, [
                'initiated_by'          => $actorId,
                'used_commission_type'  => $comm['used']['type'],
                'used_commission_value' => $comm['used']['value'],
                'new_commission_type'   => $comm['new']['type'],
                'new_commission_value'  => $comm['new']['value'],
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk cfao dealerships] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * CFAO dealerships on SalesDesk (CFAO import switched on), with their branch, commissions, cars and whether they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string,
 *              branch_id:?int, cfao_name:?string, cars:int, commission:array}>
 */
function sdCfaoDealerships(): array
{
    if (!sdImportersReady() || !sdCfaoReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id, cb.branch_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'cfao' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'cfao'
        LEFT JOIN cfao_dealer_branches cb ON cb.dealer_id = d.id
        ORDER BY d.company_name
    ")->fetchAll();
    $names = sdCfaoBranchNames(array_filter(array_column($rows, 'branch_id')));
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
        'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
        'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
        'branch_id' => $r['branch_id'] !== null ? (int) $r['branch_id'] : null,
        'cfao_name' => $r['branch_id'] !== null ? ($names[(int) $r['branch_id']] ?? null) : null,
        'cars' => (int) $r['cars'], 'commission' => sdCfaoDealerCommission((int) $r['id']),
    ], $rows);
}

/** Give every CFAO dealership with no address yet the address its car pages show. Never overwrites one already set. */
function sdCfaoFillAddresses(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.', 0, []];
    }
    $branches = array_column(sdCfaoBranches(), null, 'branch_id');
    $pdo      = Database::getInstance();
    $filled   = 0;
    $missing  = [];
    foreach (sdCfaoDealerships() as $d) {
        if ($d['address_id'] !== null) {
            continue;
        }
        $addr = $d['branch_id'] !== null && isset($branches[$d['branch_id']]) ? sdCfaoAddressFor($branches[$d['branch_id']]) : null;
        if ($addr === null) {
            $missing[] = $d['company_name'];
            continue;
        }
        try {
            $pdo->beginTransaction();
            $id = sdCfaoSaveAddress($addr);
            $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")->execute([$id, $d['id']]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $d['id'], ['address_id' => null],
                ['address_id' => $id, 'address' => sdCfaoAddressLine($addr), 'source' => 'cfao_car_pages'], $actorId);
            $pdo->commit();
            $filled++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk cfao addresses] ' . $e->getMessage());
            $missing[] = $d['company_name'];
        }
    }
    $msg = $filled ? "Added addresses to {$filled} CFAO dealership(s)." : 'No addresses were added.';
    if ($missing) {
        $msg .= ' No address on CFAO’s car pages for: ' . implode(', ', $missing) . '. Add those on each dealership’s Details tab.';
    }
    return [$filled > 0 || !$missing, $msg, $filled, $missing];
}
