<?php
/**
 * SalesDesk — add Hatfield Motor Group's dealerships as SalesDesk dealerships (4 Dec 2026, 0046).
 * Page: app/admin/hatfield-dealerships.php (superadmin, step-up).
 *
 * Sfiso, 4 Dec 2026: integrate Hatfield Motor Group, its dealerships and all their cars. Each Hatfield dealership is
 * its own SalesDesk dealership with its own business account ("Separate the dealerships then, each dealership should
 * have its own account"), run by the platform until a dealer principal joins, offline until there's an agreement,
 * with two commissions typed in per dealership (new cars; used and demo cars), no default filled in.
 *
 * The list comes from the nightly stock copy (hatfield_stock): every Hatfield dealership with at least one car. Each
 * new dealership is platform-managed (dealers.user_id NULL, verified, the superadmin as operating manager), gets its
 * address from Hatfield's contact page (includes/data/hatfield-locations.php) and its map position from the stock,
 * gets its own business account, has Hatfield import switched on, and is linked to its Hatfield dealership.
 *
 * Mutators return [bool, string, …]. Needs 0029 (sdImportersReady) and 0046 (sdHatfieldReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/hatfield.php';
require_once __DIR__ . '/imports.php';

/** Hatfield's dealership addresses (includes/data/hatfield-locations.php), keyed by iX dealership id. */
function sdHatfieldLocations(): array
{
    static $all = null;
    return $all ??= (array) require __DIR__ . '/data/hatfield-locations.php';
}

/**
 * Address for a Hatfield dealership: its contact page's (the data file), with the province and map position from the
 * stock. Null when the data file doesn't have it.
 * @return array{how:string, site:?string, street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string, lat:?float, lng:?float}|null
 */
function sdHatfieldAddressFor(int $clientId, ?string $province = null, ?float $lat = null, ?float $lng = null): ?array
{
    $loc = sdHatfieldLocations()[$clientId] ?? null;
    if ($loc === null) {
        return null;
    }
    require_once __DIR__ . '/admin_scope.php';
    return [
        'how' => 'contact_page', 'site' => (string) $loc['site'], 'street_line1' => $loc['street'], 'suburb' => $loc['suburb'],
        'city' => $loc['city'], 'province' => in_array($province, SD_PROVINCES, true) ? $province : null,
        'postal_code' => $loc['postal'], 'lat' => $lat, 'lng' => $lng,
    ];
}

/** One line for showing an address. */
function sdHatfieldAddressLine(array $a): string
{
    return implode(', ', array_filter([$a['street_line1'] ?? null, $a['suburb'] ?? null, $a['city'] ?? null,
        $a['province'] ?? null, $a['postal_code'] ?? null]));
}

/** Save an address (with its map position when known). @return int address id */
function sdHatfieldSaveAddress(array $addr): ?int
{
    require_once __DIR__ . '/admin_scope.php';
    $id = adminSaveAddress(null, $addr);
    if ($id && isset($addr['lat'], $addr['lng'])) {
        Database::getInstance()->prepare("UPDATE addresses SET latitude = ?, longitude = ? WHERE id = ?")
            ->execute([$addr['lat'], $addr['lng'], $id]);
    }
    return $id;
}

/** Name used to compare a Hatfield dealership with existing dealerships: "Hatfield VW Northcliff" = "VW Northcliff". */
function sdHatfieldNameKey(string $name): string
{
    $n = mb_strtolower(trim($name));
    $n = preg_replace('/^hatfield\s+/u', '', $n) ?? $n;
    $n = str_replace('volkswagen', 'vw', $n);
    $n = preg_replace('/\b(motor|motors|group|dealership|pty|ltd|the|centre|center)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^a-z0-9]+/', '', $n) ?? '';
}

/** Suggested SalesDesk name: Hatfield's own name for it, with "Hatfield" in front when it isn't in it. */
function sdHatfieldSuggestedName(string $name): string
{
    $n = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
    return mb_substr(stripos($n, 'hatfield') === false ? 'Hatfield ' . $n : $n, 0, 120);
}

/**
 * Every Hatfield dealership in the copy and where it stands on SalesDesk:
 *   linked — a SalesDesk dealership already lists it (dealer = that one)
 *   match  — not linked, but a SalesDesk dealership has the same name (dealer = that one). Not ticked: ticking it links
 *            that dealership and switches Hatfield import on for it.
 *   new    — nothing on SalesDesk yet. Ticked: becomes a new dealership with its own business account.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, lat:?float, lng:?float,
 *              suggested:string, state:string, dealer:?array, address:?array}>
 */
function sdHatfieldDealershipPlan(): array
{
    $branches = sdHatfieldBranches();
    if (!$branches) {
        return [];
    }
    $byKey = [];
    foreach (Database::getInstance()->query("SELECT id, company_name FROM dealers ORDER BY id")->fetchAll() as $d) {
        $k = sdHatfieldNameKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = $b + [
            'suggested' => sdHatfieldSuggestedName($b['name']), 'state' => 'new', 'dealer' => null,
            'address'   => sdHatfieldAddressFor($b['client_id'], $b['province'], $b['lat'], $b['lng']),
        ];
        $claimed = sdHatfieldBranchClaimedBy($b['client_id'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif (($hit = $byKey[sdHatfieldNameKey($b['name'])] ?? null) !== null) {
            $row['state']  = 'match';
            $row['dealer'] = $hit;
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => [$a['province'] ?? 'zz', $a['name']] <=> [$b['province'] ?? 'zz', $b['name']]);
    return $out;
}

/**
 * Put the ticked Hatfield dealerships on SalesDesk. $picks: client_id => ['name' => string, 'new' => float,
 * 'used' => float] (amounts already checked by the page; checked again here). A 'match' row links to its existing
 * dealership; a 'new' row becomes a new platform-managed dealership with its own business account. Commissions are
 * stored on each dealership for its cars. The plan is worked out again here, not taken from the page.
 * Returns [ok, message, touched dealership ids].
 */
function sdHatfieldAddDealerships(array $picks, string $newType, string $usedType, bool $live, int $actorId): array
{
    if (!sdHatfieldReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0046 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add Hatfield dealerships. Nothing was created.', []];
    }
    $plan    = array_column(sdHatfieldDealershipPlan(), null, 'client_id');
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
        if (($err = sdHatfieldCommissionError($usedType, $usedVal, $newType, $newVal)) !== '') {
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
                $on = $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'hatfield', ?, NOW())");
                $on->execute([$dealerId, $actorId]);
                if ($on->rowCount() > 0) {
                    writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'hatfield', 'on' => false],
                        ['importer' => 'hatfield', 'on' => true, 'source' => 'hatfield_dealerships'], $actorId);
                }
                $linked++;
            } else {
                $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($pick['name'] ?? '')) ?? ''), 0, 120);
                if (mb_strlen($name) < 2) {
                    $name = $row['suggested'];
                }
                $slug      = adminUniqueSlug('dealers', $name, 80);
                $addressId = $row['address'] !== null ? sdHatfieldSaveAddress($row['address']) : null;
                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                         created_by_admin_id, created_at, updated_at)
                    VALUES (?, NULL, ?, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
                ")->execute([generateUuidV4(), $name, $slug, $addressId, $live ? 1 : 0, $actorId]);
                $dealerId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at) VALUES (?, ?, 'operate', ?, NOW())")
                    ->execute([$dealerId, $actorId, $actorId]);
                $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'hatfield', ?, NOW())")
                    ->execute([$dealerId, $actorId]);
                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified', 'is_active' => $live ? 1 : 0,
                    'source' => 'hatfield_dealership', 'hatfield_client_id' => $clientId, 'hatfield_name' => $row['name'],
                    'address' => $row['address'] !== null ? sdHatfieldAddressLine($row['address']) : null,
                ], $actorId);
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'hatfield', 'on' => false],
                    ['importer' => 'hatfield', 'on' => true], $actorId);
                sdEnsureDealerOrganization($dealerId, $actorId);       // its own business account
                $created++;
            }
            sdHatfieldLinkBranch($dealerId, $clientId, $actorId);
            sdHatfieldSetDealerCommission($dealerId, $usedType, $usedVal, $newType, $newVal);
            writeAuditLog('dealer.hatfield_commission', 'dealer', $dealerId, null, [
                'new' => ['type' => $newType, 'value' => $newVal], 'used_and_demo' => ['type' => $usedType, 'value' => $usedVal],
            ], $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk hatfield dealerships] ' . $clientId . ': ' . $e->getMessage());
            $skipped[] = "{$row['name']} (couldn’t be added: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = $created ? "{$created} Hatfield dealership(s) added" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    if ($linked) {
        $msg .= ($msg !== '' ? ', and ' : '') . "{$linked} existing dealership(s) linked to Hatfield";
    }
    $msg .= '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/** Import each dealership's Hatfield cars with its own stored commissions. Returns log lines. */
function sdHatfieldImportDealerships(array $dealerIds, int $actorId): array
{
    require_once __DIR__ . '/importers/HatfieldImporter.php';
    $lines = [];
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $clientId = sdHatfieldDealerBranch($dealerId);
        $comm     = sdHatfieldDealerCommission($dealerId);
        if ($clientId === null || $comm['used'] === null || $comm['new'] === null) {
            continue;
        }
        try {
            $r = (new HatfieldImporter())->sync($dealerId, (string) $clientId, [
                'initiated_by'          => $actorId,
                'used_commission_type'  => $comm['used']['type'],
                'used_commission_value' => $comm['used']['value'],
                'new_commission_type'   => $comm['new']['type'],
                'new_commission_value'  => $comm['new']['value'],
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk hatfield dealerships] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * Hatfield dealerships on SalesDesk (Hatfield import switched on), with their Hatfield dealership, commissions, cars
 * and whether they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string,
 *              client_id:?int, hatfield_name:?string, cars:int, commission:array}>
 */
function sdHatfieldDealerships(): array
{
    if (!sdImportersReady() || !sdHatfieldReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id, hb.client_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'hatfield' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'hatfield'
        LEFT JOIN hatfield_dealer_branches hb ON hb.dealer_id = d.id
        ORDER BY d.company_name
    ")->fetchAll();
    $names = sdHatfieldBranchNames(array_filter(array_column($rows, 'client_id')));
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
        'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
        'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
        'client_id' => $r['client_id'] !== null ? (int) $r['client_id'] : null,
        'hatfield_name' => $r['client_id'] !== null ? ($names[(int) $r['client_id']] ?? null) : null,
        'cars' => (int) $r['cars'], 'commission' => sdHatfieldDealerCommission((int) $r['id']),
    ], $rows);
}

/**
 * Give every Hatfield dealership with no address yet its contact page's address. Never overwrites an address someone
 * already set. Returns [ok, message, filled count, names still without one].
 */
function sdHatfieldFillAddresses(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.', 0, []];
    }
    $branches = array_column(sdHatfieldBranches(), null, 'client_id');
    $pdo      = Database::getInstance();
    $filled   = 0;
    $missing  = [];
    foreach (sdHatfieldDealerships() as $d) {
        if ($d['address_id'] !== null) {
            continue;
        }
        $b    = $d['client_id'] !== null ? ($branches[$d['client_id']] ?? null) : null;
        $addr = $d['client_id'] !== null ? sdHatfieldAddressFor($d['client_id'], $b['province'] ?? null, $b['lat'] ?? null, $b['lng'] ?? null) : null;
        if ($addr === null) {
            $missing[] = $d['company_name'];
            continue;
        }
        try {
            $pdo->beginTransaction();
            $id = sdHatfieldSaveAddress($addr);
            $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")->execute([$id, $d['id']]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $d['id'], ['address_id' => null],
                ['address_id' => $id, 'address' => sdHatfieldAddressLine($addr), 'source' => 'hatfield_contact_page', 'site' => $addr['site']], $actorId);
            $pdo->commit();
            $filled++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk hatfield addresses] ' . $e->getMessage());
            $missing[] = $d['company_name'];
        }
    }
    $msg = $filled ? "Added addresses to {$filled} Hatfield dealership(s)." : 'No addresses were added.';
    if ($missing) {
        $msg .= ' No address on Hatfield’s contact page for: ' . implode(', ', $missing) . '. Add those on each dealership’s Details tab.';
    }
    return [$filled > 0 || !$missing, $msg, $filled, $missing];
}
