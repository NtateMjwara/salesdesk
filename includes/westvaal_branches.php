<?php
/**
 * SalesDesk — add Westvaal Motor Group's branches as SalesDesk dealerships (30 Nov 2026).
 * Page: app/admin/westvaal-branches.php (superadmin, step-up).
 *
 * Sfiso: "prepopulate SalesDesk with Westvaal dealerships, aside from Westvaal Secunda, which is already in
 * SalesDesk. They will be managed by the platform for now until we get a dealer principal."
 *
 * The branch list comes from the nightly stock copy (westvaal_stock, 0030): every branch with at least one car.
 * Each new dealership is platform-managed (dealers.user_id NULL, like Admin → Dealerships → Add), gets its branch's
 * address from Westvaal's contact page where it can be matched (see "Addresses" below), gets its own
 * business account, has Westvaal import switched on, and is linked to its branch by a first Westvaal import (the
 * same link a dealership makes itself on its Import page). The superadmin picks whether they go live straight away
 * or are loaded but kept offline (is_active = 0) until there's an agreement; "Bring online" makes one live later.
 *
 * Mutators return [bool, string, …]. Needs 0030 (sdWestvaalReady) and 0029 (sdImportersReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/westvaal.php';
require_once __DIR__ . '/imports.php';

/** Name used to compare a branch with existing dealerships: lower case, letters and digits, no group words. */
function sdWestvaalNameKey(string $name): string
{
    $n = mb_strtolower($name);
    $n = preg_replace('/\b(westvaal|motor|motors|group|dealership|pty|ltd|the)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^a-z0-9]+/', '', $n) ?? '';
}

/** Suggested SalesDesk name for a branch: its Westvaal name, with "Westvaal" in front when it isn't there. */
function sdWestvaalSuggestedName(string $branchName): string
{
    $b = trim(preg_replace('/\s+/', ' ', $branchName) ?? $branchName);
    return mb_substr(stripos($b, 'westvaal') === false ? 'Westvaal ' . $b : $b, 0, 120);
}

/**
 * Every branch in the stock copy and where it stands on SalesDesk:
 *   linked  — a dealership already imports it (dealer = that dealership)
 *   match   — not linked, but a dealership's name looks like it (dealer = that one; e.g. Westvaal Secunda before
 *             its first Westvaal import). Not ticked by default.
 *   new     — nothing on SalesDesk yet. Ticked by default.
 * @return list<array{hash:string, name:string, cars:int, suggested:string, state:string, dealer:?array, address:?array}>
 */
function sdWestvaalBranchPlan(): array
{
    $branches = sdWestvaalBranches();
    if (!$branches) {
        return [];
    }
    $dealers = Database::getInstance()->query("SELECT id, company_name, is_active FROM dealers ORDER BY id")->fetchAll();
    $byKey = [];
    foreach ($dealers as $d) {
        $k = sdWestvaalNameKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = ['suggested' => sdWestvaalSuggestedName($b['name']), 'state' => 'new', 'dealer' => null,
                'address' => sdWestvaalAddressFor($b['name'], $b['address'] ?? null)] + $b;
        $claimed = sdWestvaalBranchClaimedBy($b['hash'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } else {
            $k = sdWestvaalNameKey($b['name']);
            $hit = $k !== '' ? ($byKey[$k] ?? null) : null;
            if ($hit === null && $k !== '') {
                foreach ($byKey as $dk => $d) {          // "Secunda" vs "Westvaal Secunda Toyota": one inside the other
                    if (strlen($dk) >= 4 && strlen($k) >= 4 && (str_contains($dk, $k) || str_contains($k, $dk))) {
                        $hit = $d;
                        break;
                    }
                }
            }
            if ($hit !== null) {
                $row['state']  = 'match';
                $row['dealer'] = $hit;
            }
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * Commission to suggest for the new dealerships: the one on the newest Westvaal car on SalesDesk (in practice
 * Westvaal Secunda's), or null if there's none yet.
 * @return array{type:string, value:float}|null
 */
function sdWestvaalSuggestedCommission(): ?array
{
    $r = Database::getInstance()->query("
        SELECT commission_type, commission_value FROM cars
        WHERE source_platform = 'westvaal' AND commission_value > 0
        ORDER BY created_at DESC, id DESC LIMIT 1
    ")->fetch();
    return $r ? ['type' => (string) $r['commission_type'], 'value' => (float) $r['commission_value']] : null;
}

/**
 * Create one platform-managed dealership per picked branch, with Westvaal switched on.
 * $picks: branch hash => SalesDesk name. Returns [ok, message, created] where created is dealer id => branch hash.
 * Branches already linked to a dealership are skipped (checked again here, not just on the page).
 */
function sdWestvaalAddBranchDealers(array $picks, bool $live, int $actorId): array
{
    if (!sdWestvaalReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0030 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add Westvaal dealerships. Nothing was created.', []];
    }
    $known = [];
    foreach (sdWestvaalBranches() as $b) {
        $known[$b['hash']] = $b;
    }
    $pdo     = Database::getInstance();
    $created = [];
    $skipped = [];
    foreach ($picks as $hash => $name) {
        $hash = (string) $hash;
        $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) $name) ?? ''), 0, 120);
        if (!isset($known[$hash])) {
            continue;
        }
        if (mb_strlen($name) < 2) {
            $name = sdWestvaalSuggestedName($known[$hash]['name']);
        }
        $claimed = sdWestvaalBranchClaimedBy($hash, 0);
        if ($claimed !== null) {
            $skipped[] = "{$known[$hash]['name']} (already at {$claimed['company_name']})";
            continue;
        }
        $pdo->beginTransaction();
        try {
            $slug = adminUniqueSlug('dealers', $name, 80);
            $addr = sdWestvaalAddressFor($known[$hash]['name'], $known[$hash]['address'] ?? null);
            $addressId = $addr !== null ? adminSaveAddress(null, $addr) : null;
            $pdo->prepare("
                INSERT INTO dealers
                    (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                     created_by_admin_id, created_at, updated_at)
                VALUES (?, NULL, ?, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
            ")->execute([generateUuidV4(), $name, $slug, $addressId, $live ? 1 : 0, $actorId]);
            $dealerId = (int) $pdo->lastInsertId();
            $pdo->prepare("
                INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at)
                VALUES (?, ?, 'operate', ?, NOW())
            ")->execute([$dealerId, $actorId, $actorId]);
            $pdo->prepare("
                INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at)
                VALUES (?, 'westvaal', ?, NOW())
            ")->execute([$dealerId, $actorId]);
            writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified',
                'is_active' => $live ? 1 : 0, 'source' => 'westvaal_branch', 'westvaal_branch' => $hash,
                'address' => $addr !== null ? sdWestvaalAddressLine($addr) : null,
            ], $actorId);
            writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'westvaal', 'on' => false],
                ['importer' => 'westvaal', 'on' => true], $actorId);
            sdEnsureDealerOrganization($dealerId, $actorId);
            $pdo->commit();
            $created[$dealerId] = $hash;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk westvaal branches] ' . $e->getMessage());
            $skipped[] = "{$known[$hash]['name']} (couldn’t be created: " . $e->getMessage() . ')';
        }
    }
    if (!$created) {
        return [false, 'No dealerships were created.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = count($created) . ' Westvaal dealership(s) added' . ($live ? ', live.' : ', offline until you bring them online.');
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $created];
}

/**
 * First Westvaal import for each new dealership (links it to its branch; the nightly job keeps it up to date from
 * then on). $created: dealer id => branch hash. Returns log lines.
 */
function sdWestvaalImportNewBranches(array $created, string $commType, float $commValue, int $actorId): array
{
    require_once __DIR__ . '/importers/WestvaalImporter.php';
    $lines = [];
    foreach ($created as $dealerId => $hash) {
        try {
            $r = (new WestvaalImporter())->sync((int) $dealerId, (string) $hash, [
                'initiated_by'             => $actorId,
                'default_commission_type'  => $commType === 'percentage' ? 'percentage' : 'fixed',
                'default_commission_value' => $commValue,
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk westvaal branches] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * Westvaal dealerships on SalesDesk (Westvaal import switched on), with their branch, cars and whether they're live,
 * for the page's second list.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string, branch:?string, cars:int}>
 */
function sdWestvaalDealerships(): array
{
    if (!sdImportersReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'westvaal' AND c.status = 'active') AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'westvaal'
        ORDER BY d.company_name
    ")->fetchAll();
    $names = [];
    $addrs = [];
    foreach (sdWestvaalBranches() as $b) {
        $names[$b['hash']] = $b['name'];
        $addrs[$b['hash']] = $b['address'] ?? null;
    }
    return array_map(static function ($r) use ($names, $addrs) {
        $hash = sdWestvaalDealerBranch((int) $r['id']);
        return [
            'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
            'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
            'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
            'branch' => $hash !== null ? ($names[$hash] ?? 'Branch ' . substr($hash, 0, 6)) : null, 'cars' => (int) $r['cars'],
            'branch_address' => $hash !== null ? ($addrs[$hash] ?? null) : null,
        ];
    }, $rows);
}

// ── Addresses (30 Nov 2026) ────────────────────────────────────────────────────────────────────────────────
// Best source: the branch's own used-car pages, which show its address (stored by the nightly job in
// westvaal_stock.branch_address). For branches with only demo cars, the address of the matching site on Westvaal's
// contact page (includes/data/westvaal-locations.php): the stock pages name a branch by brand and site ("Citroen
// Westvaal Nelspruit", "VW Westvaal Mashishing"), so the site whose name words (apart from "Westvaal") are all in
// the branch's name wins, the one with most words if several do. Branches that match neither are left for a person.

/** Westvaal's sites and addresses (includes/data/westvaal-locations.php), as read from their contact page. */
function sdWestvaalLocations(): array
{
    static $all = null;
    return $all ??= (array) require __DIR__ . '/data/westvaal-locations.php';
}

/**
 * Address for a branch. $fromCarPages: the address its used-car pages show, if any.
 * @return array{how:string, site:?string, street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string}|null
 *         how = 'car_pages' (the branch's own pages) or 'contact_page' (matched to Westvaal's contact page by name)
 */
function sdWestvaalAddressFor(string $branchName, ?array $fromCarPages = null): ?array
{
    if ($fromCarPages && (!empty($fromCarPages['street_line1']) || !empty($fromCarPages['city']))) {
        $a = ['how' => 'car_pages', 'site' => null];
        foreach (['street_line1', 'suburb', 'city', 'province', 'postal_code'] as $k) {
            $a[$k] = isset($fromCarPages[$k]) && $fromCarPages[$k] !== '' ? (string) $fromCarPages[$k] : null;
        }
        if ($a['province'] === null && $a['city'] !== null) {   // some car pages leave the province out
            foreach (sdWestvaalLocations() as $loc) {
                if (strcasecmp($loc['city'], $a['city']) === 0) {
                    $a['province'] = $loc['province'];
                    break;
                }
            }
        }
        return $a;
    }
    $words = static function (string $s): array {
        $w = preg_split('/[^a-z0-9]+/', mb_strtolower(str_replace(['’', "'"], '', $s)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_diff(array_unique($w), ['westvaal', 'volkswagen']));
    };
    $have = $words(str_ireplace('volkswagen', 'vw', $branchName));
    if (!$have) {
        return null;
    }
    $pick = null;
    $best = 0;
    $tie  = false;
    foreach (sdWestvaalLocations() as $loc) {
        $need = $words(str_ireplace('volkswagen', 'vw', $loc['name']));
        if (!$need || array_diff($need, $have)) {
            continue;
        }
        if (count($need) > $best) {
            [$pick, $best, $tie] = [$loc, count($need), false];
        } elseif (count($need) === $best && $pick !== null && $pick['street'] !== $loc['street']) {
            $tie = true;                                    // two different sites fit equally well: don't guess
        }
    }
    if ($pick === null || $tie) {
        return null;
    }
    return [
        'how' => 'contact_page', 'site' => $pick['name'], 'street_line1' => $pick['street'], 'suburb' => $pick['suburb'],
        'city' => $pick['city'], 'province' => $pick['province'], 'postal_code' => $pick['postal'],
    ];
}

/** One line for showing an address. */
function sdWestvaalAddressLine(array $a): string
{
    return implode(', ', array_filter([$a['street_line1'] ?? null, $a['suburb'] ?? null, $a['city'] ?? null,
        $a['province'] ?? null, $a['postal_code'] ?? null]));
}

/**
 * Give every Westvaal dealership that has no address yet the address of its branch. Never overwrites an address
 * someone already set. Returns [ok, message, filled count, list of dealership names still without one].
 */
function sdWestvaalFillAddresses(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.', 0, []];
    }
    $pdo     = Database::getInstance();
    $filled  = 0;
    $missing = [];
    foreach (sdWestvaalDealerships() as $d) {
        if ($d['address_id'] !== null) {
            continue;
        }
        $addr = $d['branch'] !== null ? sdWestvaalAddressFor($d['branch'], $d['branch_address']) : null;
        if ($addr === null) {
            $missing[] = $d['company_name'];
            continue;
        }
        try {
            $pdo->beginTransaction();
            $id = adminSaveAddress(null, $addr);
            $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")
                ->execute([$id, $d['id']]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $d['id'], ['address_id' => null],
                ['address_id' => $id, 'address' => sdWestvaalAddressLine($addr),
                 'source' => $addr['how'], 'matched_site' => $addr['site']], $actorId);
            $pdo->commit();
            $filled++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk westvaal addresses] ' . $e->getMessage());
            $missing[] = $d['company_name'];
        }
    }
    $msg = $filled ? "Added addresses to {$filled} Westvaal dealership(s)." : 'No addresses were added.';
    if ($missing) {
        $msg .= ' No match for: ' . implode(', ', $missing) . '. Add those on each dealership’s Details tab.';
    }
    return [$filled > 0 || !$missing, $msg, $filled, $missing];
}
