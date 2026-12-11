<?php
/**
 * SalesDesk — add SMG's dealerships as SalesDesk dealerships (11 Dec 2026, 0062). Built from the SMG version
 * (itself built from Alpine's). Page: app/admin/smg-dealerships.php (superadmin, step-up).
 *
 * Sfiso, 11 Dec 2026: same as Alpine. Each SMG branch is its own SalesDesk dealership with its own business account,
 * run by the platform until a dealer principal joins, offline by default (with a "Live straight away" choice), with two
 * commissions typed in per dealership (new cars; used and demo cars), no default filled in.
 *
 * The list comes from the nightly stock copy (smg_stock, smg_branches): every SMG branch with at least one car read so
 * far. Each new dealership is platform-managed (dealers.user_id NULL, verified, the superadmin as operating manager),
 * gets its town and province from its name (SMG's site gives no street address: add it on the dealership), gets its own
 * business account, has SMG import switched on, and is linked to its SMG branch.
 *
 * Mutators return [bool, string, …]. Needs 0029 (sdImportersReady) and 0062 (sdSmgReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/smg.php';
require_once __DIR__ . '/imports.php';

/**
 * Address for an SMG branch: its town and province, from its name ("BMW Umhlanga" → Umhlanga, KwaZulu-Natal). SMG's
 * site gives no street address: add it on the dealership. Null when the name has no known town.
 * @return array{how:string, site:?string, street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string, lat:?float, lng:?float}|null
 */
function sdSmgAddressFor(array $branch): ?array
{
    $t = sdSmgTown((string) ($branch['name'] ?? ''));
    if ($t['town'] === null) {
        return null;
    }
    require_once __DIR__ . '/admin_scope.php';
    return [
        'how' => 'name', 'site' => null, 'street_line1' => null, 'suburb' => null, 'city' => $t['town'],
        'province' => in_array($t['province'], SD_PROVINCES, true) ? $t['province'] : null, 'postal_code' => null, 'lat' => null, 'lng' => null,
    ];
}

/** One line for showing an address. */
function sdSmgAddressLine(array $a): string
{
    return implode(', ', array_filter([$a['street_line1'] ?? null, $a['suburb'] ?? null, $a['city'] ?? null,
        $a['province'] ?? null, $a['postal_code'] ?? null]));
}

/** Save an address (with its map position when known). @return int address id */
function sdSmgSaveAddress(array $addr): ?int
{
    require_once __DIR__ . '/admin_scope.php';
    $id = adminSaveAddress(null, $addr);
    if ($id && isset($addr['lat'], $addr['lng'])) {
        Database::getInstance()->prepare("UPDATE addresses SET latitude = ?, longitude = ? WHERE id = ?")
            ->execute([$addr['lat'], $addr['lng'], $id]);
    }
    return $id;
}

/** Name used to compare an SMG branch with existing dealerships: "SMG BMW Umhlanga" = "BMW Umhlanga". */
function sdSmgNameKey(string $name): string
{
    $n = mb_strtolower(trim($name));
    $n = preg_replace('/^smg\s+|\s+smg$/u', '', $n) ?? $n;
    $n = preg_replace('/\b(motor|motors|group|dealership|pty|ltd|the|centre|center)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^a-z0-9]+/', '', $n) ?? '';
}

/** Suggested SalesDesk name: SMG's own name for it, with "SMG" in front when it isn't in it ("SMG BMW Umhlanga"). */
function sdSmgSuggestedName(string $name): string
{
    $n = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
    return mb_substr(stripos($n, 'smg') === false ? 'SMG ' . $n : $n, 0, 120);
}

/**
 * Every SMG dealership in the copy and where it stands on SalesDesk:
 *   linked — a SalesDesk dealership already lists it (dealer = that one)
 *   match  — not linked, but a SalesDesk dealership has the same name (dealer = that one). Not ticked: ticking it links
 *            that dealership and switches SMG import on for it.
 *   new    — nothing on SalesDesk yet. Ticked: becomes a new dealership with its own business account.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, address:?string,
 *              suggested:string, state:string, dealer:?array, address:?array}>
 */
function sdSmgDealershipPlan(): array
{
    $branches = sdSmgBranches();
    if (!$branches) {
        return [];
    }
    $byKey = [];
    foreach (Database::getInstance()->query("SELECT id, company_name FROM dealers ORDER BY id")->fetchAll() as $d) {
        $k = sdSmgNameKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = array_merge($b, [                                     // 'address' becomes the parsed address
            'suggested' => sdSmgSuggestedName($b['name']), 'state' => 'new', 'dealer' => null,
            'address'   => sdSmgAddressFor($b),
        ]);
        $claimed = sdSmgBranchClaimedBy($b['client_id'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif (($hit = $byKey[sdSmgNameKey($b['name'])] ?? null) !== null) {
            $row['state']  = 'match';
            $row['dealer'] = $hit;
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => [$a['province'] ?? 'zz', $a['name']] <=> [$b['province'] ?? 'zz', $b['name']]);
    return $out;
}

/**
 * Put the ticked SMG dealerships on SalesDesk. $picks: client_id => ['name' => string, 'new' => float,
 * 'used' => float] (amounts already checked by the page; checked again here). A 'match' row links to its existing
 * dealership; a 'new' row becomes a new platform-managed dealership with its own business account. Commissions are
 * stored on each dealership for its cars. The plan is worked out again here, not taken from the page.
 * Returns [ok, message, touched dealership ids].
 */
function sdSmgAddDealerships(array $picks, string $newType, string $usedType, bool $live, int $actorId): array
{
    if (!sdSmgReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0062 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add SMG dealerships. Nothing was created.', []];
    }
    $plan    = array_column(sdSmgDealershipPlan(), null, 'client_id');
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
        if (($err = sdSmgCommissionError($usedType, $usedVal, $newType, $newVal)) !== '') {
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
                $on = $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'smg', ?, NOW())");
                $on->execute([$dealerId, $actorId]);
                if ($on->rowCount() > 0) {
                    writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'smg', 'on' => false],
                        ['importer' => 'smg', 'on' => true, 'source' => 'smg_dealerships'], $actorId);
                }
                $linked++;
            } else {
                $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($pick['name'] ?? '')) ?? ''), 0, 120);
                if (mb_strlen($name) < 2) {
                    $name = $row['suggested'];
                }
                $slug      = adminUniqueSlug('dealers', $name, 80);
                $addressId = $row['address'] !== null ? sdSmgSaveAddress($row['address']) : null;
                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                         created_by_admin_id, created_at, updated_at)
                    VALUES (?, NULL, ?, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
                ")->execute([generateUuidV4(), $name, $slug, $addressId, $live ? 1 : 0, $actorId]);
                $dealerId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at) VALUES (?, ?, 'operate', ?, NOW())")
                    ->execute([$dealerId, $actorId, $actorId]);
                $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'smg', ?, NOW())")
                    ->execute([$dealerId, $actorId]);
                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified', 'is_active' => $live ? 1 : 0,
                    'source' => 'smg_dealership', 'smg_branch_id' => $clientId, 'smg_name' => $row['name'],
                    'address' => $row['address'] !== null ? sdSmgAddressLine($row['address']) : null,
                ], $actorId);
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'smg', 'on' => false],
                    ['importer' => 'smg', 'on' => true], $actorId);
                sdEnsureDealerOrganization($dealerId, $actorId);       // its own business account
                $created++;
            }
            sdSmgLinkBranch($dealerId, $clientId, $actorId);
            sdSmgSetDealerCommission($dealerId, $usedType, $usedVal, $newType, $newVal);
            writeAuditLog('dealer.smg_commission', 'dealer', $dealerId, null, [
                'new' => ['type' => $newType, 'value' => $newVal], 'used_and_demo' => ['type' => $usedType, 'value' => $usedVal],
            ], $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk smg dealerships] ' . $clientId . ': ' . $e->getMessage());
            $skipped[] = "{$row['name']} (couldn’t be added: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = $created ? "{$created} SMG dealership(s) added" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    if ($linked) {
        $msg .= ($msg !== '' ? ', and ' : '') . "{$linked} existing dealership(s) linked to SMG";
    }
    $msg .= '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/** Import each dealership's SMG cars with its own stored commissions. Returns log lines. */
function sdSmgImportDealerships(array $dealerIds, int $actorId): array
{
    require_once __DIR__ . '/importers/SmgImporter.php';
    $lines = [];
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $clientId = sdSmgDealerBranch($dealerId);
        $comm     = sdSmgDealerCommission($dealerId);
        if ($clientId === null || $comm['used'] === null || $comm['new'] === null) {
            continue;
        }
        try {
            $r = (new SmgImporter())->sync($dealerId, (string) $clientId, [
                'initiated_by'          => $actorId,
                'used_commission_type'  => $comm['used']['type'],
                'used_commission_value' => $comm['used']['value'],
                'new_commission_type'   => $comm['new']['type'],
                'new_commission_value'  => $comm['new']['value'],
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk smg dealerships] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * SMG dealerships on SalesDesk (SMG import switched on), with their SMG dealership, commissions, cars
 * and whether they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string,
 *              client_id:?int, smg_name:?string, cars:int, commission:array}>
 */
function sdSmgDealerships(): array
{
    if (!sdImportersReady() || !sdSmgReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id, hb.branch_id AS client_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'smg' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'smg'
        LEFT JOIN smg_dealer_branches hb ON hb.dealer_id = d.id
        ORDER BY d.company_name
    ")->fetchAll();
    $names = sdSmgBranchNames(array_filter(array_column($rows, 'client_id')));
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
        'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
        'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
        'client_id' => $r['client_id'] !== null ? (int) $r['client_id'] : null,
        'smg_name' => $r['client_id'] !== null ? ($names[(int) $r['client_id']] ?? null) : null,
        'cars' => (int) $r['cars'], 'commission' => sdSmgDealerCommission((int) $r['id']),
    ], $rows);
}

/**
 * Give every SMG dealership with no address yet its town and province (from its SMG branch's name). Never overwrites an
 * address someone already set. Returns [ok, message, filled count, names still without one].
 */
function sdSmgFillAddresses(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.', 0, []];
    }
    $branches = array_column(sdSmgBranches(), null, 'client_id');
    $pdo      = Database::getInstance();
    $filled   = 0;
    $missing  = [];
    foreach (sdSmgDealerships() as $d) {
        if ($d['address_id'] !== null) {
            continue;
        }
        $b    = $d['client_id'] !== null ? ($branches[$d['client_id']] ?? null) : null;
        $addr = $b !== null ? sdSmgAddressFor($b) : null;
        if ($addr === null) {
            $missing[] = $d['company_name'];
            continue;
        }
        try {
            $pdo->beginTransaction();
            $id = sdSmgSaveAddress($addr);
            $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")->execute([$id, $d['id']]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $d['id'], ['address_id' => null],
                ['address_id' => $id, 'address' => sdSmgAddressLine($addr), 'source' => 'smg_branch_name'], $actorId);
            $pdo->commit();
            $filled++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk smg addresses] ' . $e->getMessage());
            $missing[] = $d['company_name'];
        }
    }
    $msg = $filled ? "Added addresses to {$filled} SMG dealership(s)." : 'No addresses were added.';
    if ($missing) {
        $msg .= ' No town in the name of: ' . implode(', ', $missing) . '. Add those on each dealership’s Details tab.';
    }
    return [$filled > 0 || !$missing, $msg, $filled, $missing];
}
