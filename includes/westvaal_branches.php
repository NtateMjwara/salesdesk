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
 * One dealership per town (4 Dec 2026, 0045): Westvaal's site lists each franchise department as its own branch, so
 * a town's departments are one SalesDesk dealership holding several branches. New branches join their town's
 * dealership or become one new dealership per town; "Consolidate by town" (below) merges the per-department
 * dealerships made before 0045.
 *
 * Mutators return [bool, string, …]. Needs 0030 (sdWestvaalReady), 0029 (sdImportersReady) and, for adding and
 * merging, 0045 (sdWestvaalLinksReady).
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

// ── Towns (4 Dec 2026) ─────────────────────────────────────────────────────────────────────────────────────
// Sfiso: "hyundai westvaal secunda, foton westvaal secunda, isuzu westvaal secunda … that is the same dealership, just
// different departments. We just need it to be Westvaal Secunda." One SalesDesk dealership per town, holding all of
// Westvaal's branches (departments) there. A branch's town is the city of its address (its car pages, or the matching
// site on Westvaal's contact page); a dealership's is the city of its address, else its branches' town, else a town
// named in its name. Places with two names are the same town (Nelspruit = Mbombela, Mashishing = Lydenburg).

const SD_WESTVAAL_TOWN_ALIASES = [
    'nelspruit' => 'mbombela', 'mashishing' => 'lydenburg', 'witbank' => 'emalahleni', 'mafikeng' => 'mahikeng',
    'mafeking' => 'mahikeng', 'menlyn' => 'pretoria', 'tshwane' => 'pretoria',
];

/** Words of the department names on Westvaal's site (brands and the like), left out when naming a town's dealership. */
const SD_WESTVAAL_DEPT_WORDS = [
    'vw', 'volkswagen', 'ford', 'foton', 'trucks', 'truck', 'suzuki', 'numbi', 'jaffe', 'jaffes', 'pre', 'owned',
    'preowned', 'hyundai', 'isuzu', 'toyota', 'nissan', 'mahindra', 'haval', 'gwm', 'chery', 'kia', 'renault',
    'citroen', 'peugeot', 'opel', 'mazda', 'honda', 'mitsubishi', 'jeep', 'bmw', 'mercedes', 'benz', 'audi', 'fiat',
    'datsun', 'proton', 'jac', 'baic', 'omoda', 'jaecoo', 'commercial', 'used', 'cars',
];

/** Town key: lower-case words of a city, with the town's other name folded in. '' if none. */
function sdWestvaalTownKey(?string $city): string
{
    $k = trim(preg_replace('/[^a-z]+/', ' ', mb_strtolower((string) $city)) ?? '');
    return SD_WESTVAAL_TOWN_ALIASES[$k] ?? $k;
}

/** Towns on Westvaal's contact page (key => city as written there). */
function sdWestvaalKnownTowns(): array
{
    static $towns = null;
    if ($towns === null) {
        $towns = [];
        foreach (sdWestvaalLocations() as $loc) {
            $towns[sdWestvaalTownKey($loc['city'])] ??= (string) $loc['city'];
        }
    }
    return $towns;
}

/** A town named in a dealership or branch name ("Hyundai Westvaal Secunda" → secunda), or ''. Longest match wins. */
function sdWestvaalTownInName(string $name): string
{
    $words = ' ' . trim(preg_replace('/[^a-z]+/', ' ', mb_strtolower($name)) ?? '') . ' ';
    $best  = '';
    $keys  = array_merge(array_keys(sdWestvaalKnownTowns()), array_keys(SD_WESTVAAL_TOWN_ALIASES));
    foreach ($keys as $k) {
        if (str_contains($words, ' ' . $k . ' ') && strlen($k) > strlen($best)) {
            $best = $k;
        }
    }
    return SD_WESTVAAL_TOWN_ALIASES[$best] ?? $best;
}

/** How a town is written: as on Westvaal's contact page, else in title case. */
function sdWestvaalTownLabel(string $townKey): string
{
    return sdWestvaalKnownTowns()[$townKey] ?? ucwords($townKey);
}

/**
 * Default SalesDesk name for a town's dealership: the town's plain site on Westvaal's contact page ("Westvaal
 * Nelspruit", "Westvaal Mashishing") when it has exactly one without a department word, else "Westvaal <Town>".
 */
function sdWestvaalTownDealerName(string $townKey): string
{
    $plain = [];
    foreach (sdWestvaalLocations() as $loc) {
        if (sdWestvaalTownKey($loc['city']) !== $townKey) {
            continue;
        }
        $w = preg_split('/[^a-z]+/', mb_strtolower(str_replace(['’', "'"], '', (string) $loc['name'])), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!array_intersect($w, SD_WESTVAAL_DEPT_WORDS)) {
            $plain[] = trim((string) $loc['name']);
        }
    }
    $plain = array_values(array_unique($plain));
    return count($plain) === 1 ? $plain[0] : 'Westvaal ' . sdWestvaalTownLabel($townKey);
}

/** A branch's town key from its address (car pages or contact page), else its name. '' if unknown. */
function sdWestvaalBranchTown(string $branchName, ?array $address): string
{
    $k = $address !== null ? sdWestvaalTownKey($address['city'] ?? null) : '';
    return $k !== '' ? $k : sdWestvaalTownInName($branchName);
}

/**
 * Every branch in the stock copy and where it stands on SalesDesk (4 Dec 2026: one dealership per town):
 *   linked  — a dealership already imports it (dealer = that dealership)
 *   joins   — not linked, and there's a Westvaal dealership in its town (dealer = that one): ticking it adds the
 *             branch to that dealership. Ticked by default.
 *   match   — not linked, no Westvaal dealership in its town, but a dealership's name looks like it (dealer = that
 *             one, e.g. Westvaal Secunda before its first Westvaal import): ticking it adds the branch there and
 *             switches Westvaal import on for it. Not ticked by default.
 *   new     — nothing on SalesDesk in its town. Ticked. New branches in the same town become ONE dealership.
 * Rows carry town (key, '' if unknown) and group: the town key, or 'b:<hash>' for a branch whose town isn't known
 * (its own dealership, as before).
 * @return list<array{hash:string, name:string, cars:int, suggested:string, state:string, dealer:?array, address:?array, town:string, group:string}>
 */
function sdWestvaalBranchPlan(): array
{
    $branches = sdWestvaalBranches();
    if (!$branches) {
        return [];
    }
    $byTown = [];
    foreach (sdWestvaalDealerships() as $d) {
        if ($d['town'] !== '' && (!isset($byTown[$d['town']]) || ($d['user_id'] !== null && $byTown[$d['town']]['user_id'] === null))) {
            $byTown[$d['town']] = $d;                        // a principal-run one first, else the first by name
        }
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
        $addr = sdWestvaalAddressFor($b['name'], $b['address'] ?? null);
        $town = sdWestvaalBranchTown($b['name'], $addr);
        $row  = ['suggested' => $town !== '' ? sdWestvaalTownDealerName($town) : sdWestvaalSuggestedName($b['name']),
                 'state' => 'new', 'dealer' => null, 'address' => $addr, 'town' => $town,
                 'group' => $town !== '' ? $town : 'b:' . $b['hash']] + $b;
        $claimed = sdWestvaalBranchClaimedBy($b['hash'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif ($town !== '' && isset($byTown[$town])) {
            $row['state']  = 'joins';
            $row['dealer'] = ['id' => $byTown[$town]['id'], 'company_name' => $byTown[$town]['company_name']];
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
    usort($out, static fn($a, $b) => [$a['town'] === '' ? 1 : 0, $a['town'], $a['name']] <=> [$b['town'] === '' ? 1 : 0, $b['town'], $b['name']]);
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
 * Put the ticked branches on SalesDesk, one dealership per town (needs 0045):
 *   - a branch whose town already has a Westvaal dealership ('joins'), or that matches one by name ('match'), is
 *     added to it (Westvaal import switched on for it if it wasn't);
 *   - the other ticked branches are grouped by town, and each town becomes one new platform-managed dealership
 *     with Westvaal switched on, named $names[town] (default "Westvaal <Town>").
 * The plan is worked out again here, not taken from the page. Returns [ok, message, touched] where touched is the
 * ids of the dealerships that got branches (for sdWestvaalImportNewBranches).
 */
function sdWestvaalAddBranchDealers(array $picks, array $names, bool $live, int $actorId): array
{
    if (!sdWestvaalReady() || !sdImportersReady() || !sdWestvaalLinksReady()) {
        return [false, 'Run 0029, 0030 and 0045 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add Westvaal dealerships. Nothing was created.', []];
    }
    $plan = array_column(sdWestvaalBranchPlan(), null, 'hash');
    $joins = [];
    $groups = [];
    $skipped = [];
    foreach (sdWestvaalParseBranches($picks) as $hash) {
        $row = $plan[$hash] ?? null;
        if ($row === null) {
            continue;
        }
        if ($row['state'] === 'linked') {
            $skipped[] = "{$row['name']} (already at {$row['dealer']['company_name']})";
        } elseif ($row['state'] === 'joins' || $row['state'] === 'match') {
            $joins[(int) $row['dealer']['id']][] = $hash;
        } else {
            $groups[$row['group']][] = $hash;
        }
    }

    $pdo     = Database::getInstance();
    $touched = [];
    $created = 0;
    $added   = 0;
    foreach ($joins as $dealerId => $hashes) {
        $pdo->beginTransaction();
        try {
            $on = $pdo->prepare("
                INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at)
                VALUES (?, 'westvaal', ?, NOW())
            ");
            $on->execute([$dealerId, $actorId]);
            if ($on->rowCount() > 0) {
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'westvaal', 'on' => false],
                    ['importer' => 'westvaal', 'on' => true, 'source' => 'westvaal_branches'], $actorId);
            }
            sdWestvaalLinkBranches($dealerId, $hashes, $actorId, false);
            $pdo->commit();
            $touched[] = $dealerId;
            $added += count($hashes);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk westvaal branches] join ' . $dealerId . ': ' . $e->getMessage());
            $skipped[] = count($hashes) . ' branch(es) for dealership #' . $dealerId . ' (' . $e->getMessage() . ')';
        }
    }
    foreach ($groups as $group => $hashes) {
        $first = $plan[$hashes[0]];
        $name  = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($names[$group] ?? '')) ?? ''), 0, 120);
        if (mb_strlen($name) < 2) {
            $name = $first['suggested'];
        }
        $addr = null;
        foreach ($hashes as $h) {
            $addr ??= $plan[$h]['address'];
        }
        $pdo->beginTransaction();
        try {
            $slug = adminUniqueSlug('dealers', $name, 80);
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
                'is_active' => $live ? 1 : 0, 'source' => 'westvaal_branch', 'westvaal_branches' => $hashes,
                'address' => $addr !== null ? sdWestvaalAddressLine($addr) : null,
            ], $actorId);
            writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'westvaal', 'on' => false],
                ['importer' => 'westvaal', 'on' => true], $actorId);
            sdWestvaalLinkBranches($dealerId, $hashes, $actorId, false);
            sdEnsureDealerOrganization($dealerId, $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
            $created++;
            $added += count($hashes);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk westvaal branches] ' . $e->getMessage());
            $skipped[] = "{$name} (couldn’t be created: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = "{$added} branch(es) added";
    $msg .= $created ? ", as {$created} new dealership(s)" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    $msg .= $created < count($touched) ? ($created ? ' and to ' : ' to ') . (count($touched) - $created) . ' existing one(s).' : '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/**
 * Import each dealership's Westvaal branches (all of them, so new departments come in alongside its existing cars).
 * New cars get the dealership's own Westvaal commission if it has one, else the one given (which then becomes its
 * own). Returns log lines.
 */
function sdWestvaalImportNewBranches(array $dealerIds, string $commType, float $commValue, int $actorId): array
{
    require_once __DIR__ . '/importers/WestvaalImporter.php';
    $lines = [];
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $branches = sdWestvaalDealerBranches($dealerId);
        if (!$branches) {
            continue;
        }
        $own = sdWestvaalDealerCommission($dealerId);
        if ($own === null && $commValue > 0) {        // a new dealership: the commission given becomes its own
            sdWestvaalSetDealerCommission($dealerId, $commType, $commValue);
        }
        try {
            $r = (new WestvaalImporter())->sync($dealerId, implode(',', $branches), [
                'initiated_by'             => $actorId,
                'default_commission_type'  => ($own['type'] ?? $commType) === 'percentage' ? 'percentage' : 'fixed',
                'default_commission_value' => $own['value'] ?? $commValue,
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
 * Westvaal dealerships on SalesDesk (Westvaal import switched on), with their branches, town, cars and whether
 * they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string, city:?string,
 *              branches:list<array{hash:string, name:string, address:?array}>, branch:?string, branch_address:?array, cars:int, town:string}>
 */
function sdWestvaalDealerships(): array
{
    if (!sdImportersReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT a.city FROM addresses a WHERE a.id = d.address_id) AS city,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'westvaal' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'westvaal'
        ORDER BY d.company_name
    ")->fetchAll();
    $live = [];
    foreach (sdWestvaalBranches() as $b) {
        $live[$b['hash']] = $b;
    }
    return array_map(static function ($r) use ($live) {
        $hashes = sdWestvaalDealerBranches((int) $r['id']);
        $names  = sdWestvaalBranchNames($hashes);
        $branches = array_map(static fn($h) => ['hash' => $h, 'name' => $live[$h]['name'] ?? $names[$h],
                                                'address' => $live[$h]['address'] ?? null], $hashes);
        $town = sdWestvaalTownKey($r['city'] ?? null);
        foreach ($branches as $b) {
            if ($town !== '') {
                break;
            }
            $town = sdWestvaalBranchTown($b['name'], sdWestvaalAddressFor($b['name'], $b['address']));
        }
        if ($town === '') {
            $town = sdWestvaalTownInName((string) $r['company_name']);
        }
        return [
            'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
            'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
            'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
            'city' => $r['city'] ?: null, 'branches' => $branches,
            'branch' => $branches ? implode(', ', array_column($branches, 'name')) : null,
            'branch_address' => $branches[0]['address'] ?? null, 'cars' => (int) $r['cars'], 'town' => $town,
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
        $addr = null;
        foreach ($d['branches'] as $b) {
            $addr ??= sdWestvaalAddressFor($b['name'], $b['address']);
        }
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

// ── Consolidate by town (4 Dec 2026) ───────────────────────────────────────────────────────────────────────
// The dealerships made from Westvaal's departments before 0045 are merged into one per town: their cars, import
// history, enquiries and branches move to the town's main dealership (the one with a dealer principal, e.g.
// Westvaal Secunda; else the one with most cars), and the emptied dealership is deleted with its business account.
// Only platform-run dealerships with nothing that belongs to a person or to money are merged; anything else is
// shown with its reason and left alone. A dealership that is offline stays offline; cars moved into a live one go
// live with it (Sfiso, 4 Dec 2026: "Yes, into his dealership").

/**
 * Why a dealership can't be merged into $targetId (empty = it can). Checked on the page and again in the merge.
 * @return list<string>
 */
function sdWestvaalMergeBlockers(int $dealerId, int $targetId): array
{
    $pdo = Database::getInstance();
    $d = $pdo->prepare("SELECT id, user_id, organization_id FROM dealers WHERE id = ?");
    $d->execute([$dealerId]);
    $d = $d->fetch();
    if (!$d) {
        return ['It no longer exists.'];
    }
    $why = [];
    if ($d['user_id'] !== null) {
        $why[] = 'It has its own dealer principal.';
    }
    $count = static function (string $sql, array $args) use ($pdo): int {
        $s = $pdo->prepare($sql);
        $s->execute($args);
        return (int) $s->fetchColumn();
    };
    $checks = [
        ['commissions', "SELECT COUNT(*) FROM commissions WHERE dealer_id = ?", 'It has commission records (closed deals).'],
        ['sales_executives', "SELECT COUNT(*) FROM sales_executives WHERE dealer_id = ?", 'It has sales execs.'],
        ['dealer_delegations', "SELECT COUNT(*) FROM dealer_delegations WHERE dealer_id = ?", 'It has delegates.'],
        ['car_pushes', "SELECT COUNT(*) FROM car_pushes WHERE dealer_id = ?", 'It has paid listings.'],
        ['exec_invitations', "SELECT COUNT(*) FROM exec_invitations WHERE dealer_id = ? AND status = 'pending'", 'It has open invitations to sales execs.'],
    ];
    foreach ($checks as [$table, $sql, $msg]) {
        if (sdSchemaHasTables($table) && $count($sql, [$dealerId]) > 0) {
            $why[] = $msg;
        }
    }
    if ($count("SELECT COUNT(*) FROM cars s JOIN cars t ON t.dealer_id = ? AND t.vin = s.vin WHERE s.dealer_id = ? AND s.vin IS NOT NULL AND s.vin <> ''", [$targetId, $dealerId]) > 0
        || $count("SELECT COUNT(*) FROM cars s JOIN cars t ON t.dealer_id = ? AND t.dealer_stock_no = s.dealer_stock_no WHERE s.dealer_id = ? AND s.dealer_stock_no IS NOT NULL AND s.dealer_stock_no <> ''", [$targetId, $dealerId]) > 0) {
        $why[] = 'Some of its cars have the same VIN or stock number as cars at the main dealership.';
    }
    $orgId = $d['organization_id'] !== null ? (int) $d['organization_id'] : null;
    if ($orgId !== null && sdOrgOnlyDealer($orgId, $dealerId)) {
        $orgChecks = [
            ['organization_members', "SELECT COUNT(*) FROM organization_members WHERE organization_id = ?", 'Its business account has brokers in its network.'],
            ['business_invoices', "SELECT COUNT(*) FROM business_invoices WHERE organization_id = ?", 'Its business account has invoices.'],
            ['bank_accounts', "SELECT COUNT(*) FROM bank_accounts WHERE organization_id = ?", 'Its business account has a bank account.'],
            ['payouts', "SELECT COUNT(*) FROM payouts WHERE organization_id = ?", 'Its business account has payouts.'],
            ['billing_checkouts', "SELECT COUNT(*) FROM billing_checkouts WHERE account_type = 'organization' AND account_id = ? AND status = 'paid'", 'Its business account has paid for a plan.'],
            ['credit_accounts', "SELECT COUNT(*) FROM credit_accounts ca WHERE ca.owner_type = 'organization' AND ca.owner_id = ?
                AND (ca.paid_cents + ca.promo_cents > 0 OR EXISTS (SELECT 1 FROM credit_ledger l WHERE l.account_id = ca.id))", 'Its business account has listing credit.'],
            ['subscriptions', "SELECT COUNT(*) FROM subscriptions s JOIN plans p ON p.id = s.plan_id
                WHERE s.account_type = 'organization' AND s.account_id = ? AND s.status IN ('active','comped','past_due') AND p.price_cents > 0", 'Its business account is on a paid plan.'],
        ];
        foreach ($orgChecks as [$table, $sql, $msg]) {
            if (sdSchemaHasTables($table) && $count($sql, [$orgId]) > 0) {
                $why[] = $msg;
            }
        }
    }
    return $why;
}

/** True if $dealerId is the only dealership in business $orgId (so the business account goes with it). */
function sdOrgOnlyDealer(int $orgId, int $dealerId): bool
{
    $s = Database::getInstance()->prepare("SELECT COUNT(*) FROM dealers WHERE organization_id = ? AND id <> ?");
    $s->execute([$orgId, $dealerId]);
    return (int) $s->fetchColumn() === 0;
}

/**
 * Towns with more than one Westvaal dealership, and how they'd be merged.
 * Main (target): the one with a dealer principal; else the one with most cars; else the oldest.
 * @return list<array{town:string, label:string, name:string, rename:bool, target:array, sources:list<array>}>
 *         sources carry 'blockers' (list<string>, empty = can be merged)
 */
function sdWestvaalConsolidatePlan(): array
{
    if (!sdWestvaalLinksReady()) {
        return [];
    }
    $byTown = [];
    foreach (sdWestvaalDealerships() as $d) {
        if ($d['town'] !== '') {
            $byTown[$d['town']][] = $d;
        }
    }
    $out = [];
    foreach ($byTown as $town => $list) {
        if (count($list) < 2) {
            continue;
        }
        usort($list, static fn($a, $b) => [$a['user_id'] === null ? 1 : 0, -$a['cars'], $a['id']]
                                       <=> [$b['user_id'] === null ? 1 : 0, -$b['cars'], $b['id']]);
        $target  = array_shift($list);
        $sources = array_map(static fn($d) => $d + ['blockers' => sdWestvaalMergeBlockers($d['id'], $target['id'])], $list);
        $rename  = $target['user_id'] === null;
        $out[] = [
            'town' => $town, 'label' => sdWestvaalTownLabel($town),
            'name' => $rename ? sdWestvaalTownDealerName($town) : $target['company_name'],
            'rename' => $rename, 'target' => $target, 'sources' => $sources,
        ];
    }
    usort($out, static fn($a, $b) => strcmp($a['label'], $b['label']));
    return $out;
}

/**
 * Merge $sourceIds into $targetId (superadmin). Each source that can be merged (sdWestvaalMergeBlockers) has its
 * cars, import history, enquiries (leads, their activity, tasks and nudges) and Westvaal branches moved to the
 * target; then it is deleted, and its business account too when it was the account's only dealership. $newName
 * renames the target (platform-run targets only; an offline one also gets a matching web address). One
 * transaction: either everything ticked is merged, or nothing is. Returns [ok, message].
 */
function sdWestvaalMergeDealers(int $targetId, array $sourceIds, ?string $newName, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!sdWestvaalLinksReady() || !sdImportersReady()) {
        return [false, 'Run 0045 in Admin → Database updates first. Nothing was merged.'];
    }
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can merge dealerships. Nothing was merged.'];
    }
    $pdo = Database::getInstance();
    $t = $pdo->prepare("SELECT id, company_name, user_id, organization_id, address_id, is_active FROM dealers WHERE id = ?");
    $t->execute([$targetId]);
    $target = $t->fetch();
    if (!$target) {
        return [false, 'That dealership wasn’t found. Nothing was merged.'];
    }
    $sourceIds = array_values(array_unique(array_filter(array_map('intval', $sourceIds), static fn($id) => $id > 0 && $id !== $targetId)));
    $newName   = $newName !== null ? mb_substr(trim(preg_replace('/\s+/', ' ', $newName) ?? ''), 0, 120) : null;
    $rename    = $target['user_id'] === null && $newName !== null && mb_strlen($newName) >= 2 && $newName !== $target['company_name'];
    if (!$sourceIds && !$rename) {
        return [false, 'Tick at least one dealership to merge.'];
    }
    // Only as the page offers it: the town's main dealership, and other Westvaal dealerships in the same town.
    $group = null;
    foreach (sdWestvaalConsolidatePlan() as $g) {
        if ($g['target']['id'] === $targetId) {
            $group = $g;
        }
    }
    $allowed = $group !== null ? array_column($group['sources'], 'id') : [];
    if ($group === null || array_diff($sourceIds, $allowed)) {
        return [false, 'Those dealerships aren’t Westvaal dealerships in the same town any more. Nothing was merged.'];
    }
    $srcNames = array_column($group['sources'], 'company_name', 'id');
    foreach ($sourceIds as $id) {
        $why = sdWestvaalMergeBlockers($id, $targetId);
        if ($why) {
            return [false, "{$srcNames[$id]} can’t be merged into {$target['company_name']}: " . implode(' ', $why)
                . " Nothing was merged into {$target['company_name']}."];
        }
    }
    $targetOrg = $target['organization_id'] !== null ? (int) $target['organization_id'] : null;
    // New cars keep getting the main dealership's own commission, not a merged department's (whose cars may be newer).
    $ownComm = sdWestvaalDealerCommission($targetId);
    if ($ownComm !== null) {
        sdWestvaalSetDealerCommission($targetId, $ownComm['type'], $ownComm['value']);
    }
    $merged = [];
    $carsMoved = 0;
    $pdo->beginTransaction();
    try {
        $get = $pdo->prepare("SELECT id, company_name, organization_id, address_id, is_active FROM dealers WHERE id = ? FOR UPDATE");
        foreach ($sourceIds as $id) {
            $get->execute([$id]);
            $src = $get->fetch();
            if (!$src) {
                continue;
            }
            $branches = sdWestvaalDealerBranches($id);
            $mv = $pdo->prepare("UPDATE cars SET dealer_id = ?, updated_at = NOW() WHERE dealer_id = ?");
            $mv->execute([$targetId, $id]);
            $cars = $mv->rowCount();
            $pdo->prepare("UPDATE vehicle_imports SET dealer_id = ? WHERE dealer_id = ?")->execute([$targetId, $id]);
            $leads = 0;
            if (sdSchemaHasTables('leads')) {
                $l = $pdo->prepare("UPDATE leads SET dealer_id = ?, updated_at = NOW() WHERE dealer_id = ?");
                $l->execute([$targetId, $id]);
                $leads = $l->rowCount();
            }
            foreach (['lead_activities', 'lead_tasks', 'nudges'] as $table) {
                if (sdSchemaHasTables($table)) {
                    $pdo->prepare("UPDATE `{$table}` SET dealer_id = ? WHERE dealer_id = ?")->execute([$targetId, $id]);
                }
            }
            $pdo->prepare("UPDATE westvaal_dealer_branches SET dealer_id = ? WHERE dealer_id = ?")->execute([$targetId, $id]);
            if ($target['address_id'] === null && $src['address_id'] !== null) {
                $pdo->prepare("UPDATE dealers SET address_id = ?, updated_at = NOW() WHERE id = ? AND address_id IS NULL")
                    ->execute([(int) $src['address_id'], $targetId]);
                $target['address_id'] = (int) $src['address_id'];
            }
            $srcOrg  = $src['organization_id'] !== null ? (int) $src['organization_id'] : null;
            $dropOrg = $srcOrg !== null && $srcOrg !== $targetOrg && sdOrgOnlyDealer($srcOrg, $id);
            if ($srcOrg !== null && $targetOrg !== null && $srcOrg !== $targetOrg) {
                $pdo->prepare("UPDATE leads SET organization_id = ? WHERE organization_id = ? AND dealer_id = ?")
                    ->execute([$targetOrg, $srcOrg, $targetId]);
            }
            $pdo->prepare("DELETE FROM dealers WHERE id = ?")->execute([$id]);
            if ($dropOrg) {
                foreach (['account_limit_overrides', 'subscriptions', 'plan_grace'] as $table) {
                    if (sdSchemaHasTables($table)) {
                        $pdo->prepare("DELETE FROM `{$table}` WHERE account_type = 'organization' AND account_id = ?")->execute([$srcOrg]);
                    }
                }
                if (sdSchemaHasTables('credit_accounts')) {
                    $pdo->prepare("DELETE FROM credit_accounts WHERE owner_type = 'organization' AND owner_id = ?")->execute([$srcOrg]);
                }
                $pdo->prepare("DELETE FROM organizations WHERE id = ?")->execute([$srcOrg]);
            }
            writeAuditLog('dealer.merged_away', 'dealer', $id, ['company_name' => $src['company_name'],
                'organization_id' => $srcOrg, 'is_active' => (int) $src['is_active']],
                ['merged_into' => $targetId, 'business_removed' => $dropOrg], $actorId);
            writeAuditLog('dealer.merged_in', 'dealer', $targetId, null, ['from_dealer_id' => $id,
                'from_name' => $src['company_name'], 'cars' => $cars, 'leads' => $leads, 'westvaal_branches' => $branches], $actorId);
            $merged[] = (string) $src['company_name'];
            $carsMoved += $cars;
        }
        if ($rename) {
            $slugSql = '';
            $args = [$newName];
            if (!(int) $target['is_active']) {           // not live yet: give it a web address that matches its name
                $slugSql = ', slug = ?';
                $args[] = adminUniqueSlug('dealers', $newName, 80, $targetId);
            }
            $args[] = $targetId;
            $pdo->prepare("UPDATE dealers SET company_name = ?{$slugSql}, updated_at = NOW() WHERE id = ?")->execute($args);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $targetId, ['company_name' => $target['company_name']],
                ['company_name' => $newName, 'source' => 'westvaal_consolidate'], $actorId);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SalesDesk westvaal merge] ' . $e->getMessage());
        return [false, 'The dealerships couldn’t be merged, so nothing was changed. ' . $e->getMessage()];
    }

    // Afterwards (each does its own work): the business account follows the dealership's name; network perks cover the cars.
    try {
        sdSyncOrgFromDealer($targetId);
        if ($targetOrg !== null && is_file(__DIR__ . '/vip_network.php')) {
            require_once __DIR__ . '/vip_network.php';
            sdVipSyncOrg($targetOrg);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk westvaal merge] after: ' . $e->getMessage());
    }
    $name = $rename ? $newName : (string) $target['company_name'];
    if ($merged && $target['user_id'] !== null) {
        $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'business_change', ?, ?, ?, NOW())")
            ->execute([(int) $target['user_id'], "{$carsMoved} Westvaal cars added to {$name}",
                'SalesDesk combined Westvaal’s departments in your town into your dealership: ' . implode(', ', $merged)
                . '. Their cars are now listed under ' . $name . ' and kept up to date every night.',
                json_encode(['dealer_id' => $targetId, 'link' => '/app/dealer/inventory'])]);
    }
    if (!$merged) {
        return [true, "Renamed to {$name}."];
    }
    return [true, count($merged) . ' dealership(s) merged into ' . $name . ': ' . implode(', ', $merged) . ". {$carsMoved} car(s) moved."
        . ((int) $target['is_active'] ? '' : ' It is still offline: bring it online when you’re ready.')];
}
