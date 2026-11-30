<?php
/**
 * SalesDesk — add Westvaal Motor Group's branches as SalesDesk dealerships (30 Nov 2026).
 * Page: app/admin/westvaal-branches.php (superadmin, step-up).
 *
 * Sfiso: "prepopulate SalesDesk with Westvaal dealerships, aside from Westvaal Secunda, which is already in
 * SalesDesk. They will be managed by the platform for now until we get a dealer principal."
 *
 * The branch list comes from the nightly stock copy (westvaal_stock, 0030): every branch with at least one car.
 * Each new dealership is platform-managed (dealers.user_id NULL, like Admin → Dealerships → Add), gets its own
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
 * @return list<array{hash:string, name:string, cars:int, suggested:string, state:string, dealer:?array}>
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
        $row = $b + ['suggested' => sdWestvaalSuggestedName($b['name']), 'state' => 'new', 'dealer' => null];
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
            $pdo->prepare("
                INSERT INTO dealers
                    (uuid, user_id, company_name, slug, brand_focus, verification_status, verified_at, is_active,
                     created_by_admin_id, created_at, updated_at)
                VALUES (?, NULL, ?, ?, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
            ")->execute([generateUuidV4(), $name, $slug, $live ? 1 : 0, $actorId]);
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
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, branch:?string, cars:int}>
 */
function sdWestvaalDealerships(): array
{
    if (!sdImportersReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'westvaal' AND c.status = 'active') AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'westvaal'
        ORDER BY d.company_name
    ")->fetchAll();
    $names = [];
    foreach (sdWestvaalBranches() as $b) {
        $names[$b['hash']] = $b['name'];
    }
    return array_map(static function ($r) use ($names) {
        $hash = sdWestvaalDealerBranch((int) $r['id']);
        return [
            'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
            'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
            'branch' => $hash !== null ? ($names[$hash] ?? 'Branch ' . substr($hash, 0, 6)) : null, 'cars' => (int) $r['cars'],
        ];
    }, $rows);
}
