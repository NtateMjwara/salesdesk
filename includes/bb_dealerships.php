<?php
/**
 * SalesDesk — add BB Motor Group's branches as SalesDesk dealerships (10 Dec 2026, 0060).
 * Page: app/admin/bb-dealerships.php (superadmin, step-up).
 *
 * Sfiso, 10 Dec 2026: one SalesDesk dealership per BB branch (the dealership sites that share one used-car stock, e.g.
 * the four Hatfield sites are branch 6210), each with its own business account, one commission typed in per dealership
 * (every BB car is used) with no default, offline by default with a "Live straight away" choice.
 *
 * The list comes from the nightly stock copy (bb_stock, bb_sites): every BB branch with at least one car read so far.
 * Each new dealership is platform-managed (dealers.user_id NULL, verified, the superadmin as operating manager), gets
 * its own business account, has BB import switched on, and is linked to its BB branch. BB's sites carry no street
 * address that we read, so the address is added on each dealership afterwards.
 *
 * Mutators return [bool, string, …]. Needs 0029 (sdImportersReady) and 0060 (sdBbReady).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/bb.php';
require_once __DIR__ . '/imports.php';

/** A name reduced for matching against dealerships already on SalesDesk ("BB Hatfield" = "B.B. Hatfield Motors"). */
function sdBbNameKey(string $name): string
{
    $n = mb_strtolower(str_replace('&', ' and ', html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $n = preg_replace('/\b(motors?|group|and)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^a-z0-9]+/', '', $n) ?? '';
}

/**
 * Every BB branch in the copy and where it stands on SalesDesk: linked (a SalesDesk dealership lists it), match (not
 * linked, a dealership has the same name: not ticked) or new (ticked).
 * @return list<array{branch_code:int, name:string, sites:list<array>, cars:int, suggested:string, state:string, dealer:?array}>
 */
function sdBbDealershipPlan(): array
{
    $branches = sdBbBranches();
    if (!$branches) {
        return [];
    }
    $byKey = [];
    foreach (Database::getInstance()->query("SELECT id, company_name FROM dealers ORDER BY id")->fetchAll() as $d) {
        $k = sdBbNameKey((string) $d['company_name']);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = ['id' => (int) $d['id'], 'company_name' => (string) $d['company_name']];
        }
    }
    $out = [];
    foreach ($branches as $b) {
        $row = array_merge($b, [
            'suggested' => mb_substr(trim(preg_replace('/\s+/', ' ', $b['name']) ?? $b['name']), 0, 120),
            'state' => 'new', 'dealer' => null,
        ]);
        $claimed = sdBbBranchClaimedBy($b['branch_code'], 0);
        if ($claimed !== null) {
            $row['state']  = 'linked';
            $row['dealer'] = $claimed;
        } elseif (($hit = $byKey[sdBbNameKey($b['name'])] ?? null) !== null) {
            $row['state']  = 'match';
            $row['dealer'] = $hit;
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => strcmp($a['name'], $b['name']));
    return $out;
}

/**
 * Put the ticked BB branches on SalesDesk. $picks: branch_code => ['name' => string, 'value' => float].
 * A 'match' row links to its existing dealership; a 'new' row becomes a new platform-managed dealership with its own
 * business account. The plan is worked out again here. Returns [ok, message, touched dealership ids].
 */
function sdBbAddDealerships(array $picks, string $type, bool $live, int $actorId): array
{
    if (!sdBbReady() || !sdImportersReady()) {
        return [false, 'Run 0029 and 0060 in Admin → Database updates first. Nothing was created.', []];
    }
    require_once __DIR__ . '/superadmin.php';
    require_once __DIR__ . '/admin_scope.php';
    require_once __DIR__ . '/business.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can add BB dealerships. Nothing was created.', []];
    }
    $plan    = array_column(sdBbDealershipPlan(), null, 'branch_code');
    $pdo     = Database::getInstance();
    $touched = [];
    $created = 0;
    $linked  = 0;
    $skipped = [];
    foreach ($picks as $code => $pick) {
        $code = (int) $code;
        $row  = $plan[$code] ?? null;
        if ($row === null) {
            continue;
        }
        $value = (float) ($pick['value'] ?? 0);
        if (($err = sdBbCommissionError($type, $value)) !== '') {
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
                $on = $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'bb', ?, NOW())");
                $on->execute([$dealerId, $actorId]);
                if ($on->rowCount() > 0) {
                    writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'bb', 'on' => false],
                        ['importer' => 'bb', 'on' => true, 'source' => 'bb_dealerships'], $actorId);
                }
                $linked++;
            } else {
                $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($pick['name'] ?? '')) ?? ''), 0, 120);
                if (mb_strlen($name) < 2) {
                    $name = $row['suggested'];
                }
                $slug = adminUniqueSlug('dealers', $name, 80);
                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, address_id, brand_focus, verification_status, verified_at, is_active,
                         created_by_admin_id, created_at, updated_at)
                    VALUES (?, NULL, ?, ?, NULL, NULL, 'verified', NOW(), ?, ?, NOW(), NOW())
                ")->execute([generateUuidV4(), $name, $slug, $live ? 1 : 0, $actorId]);
                $dealerId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO dealer_managers (dealer_id, admin_user_id, access, added_by, created_at) VALUES (?, ?, 'operate', ?, NOW())")
                    ->execute([$dealerId, $actorId, $actorId]);
                $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, 'bb', ?, NOW())")
                    ->execute([$dealerId, $actorId]);
                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name' => $name, 'slug' => $slug, 'verification_status' => 'verified', 'is_active' => $live ? 1 : 0,
                    'source' => 'bb_dealership', 'bb_branch_code' => $code, 'bb_name' => $row['name'],
                    'bb_sites' => array_column($row['sites'], 'host'),
                ], $actorId);
                writeAuditLog('dealer.importer_enabled', 'dealer', $dealerId, ['importer' => 'bb', 'on' => false],
                    ['importer' => 'bb', 'on' => true], $actorId);
                sdEnsureDealerOrganization($dealerId, $actorId);       // its own business account
                $created++;
            }
            sdBbLinkBranch($dealerId, $code, $actorId);
            sdBbSetDealerCommission($dealerId, $type, $value);
            writeAuditLog('dealer.bb_commission', 'dealer', $dealerId, null, ['type' => $type, 'value' => $value], $actorId);
            $pdo->commit();
            $touched[] = $dealerId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SalesDesk bb dealerships] ' . $code . ': ' . $e->getMessage());
            $skipped[] = "{$row['name']} (couldn’t be added: " . $e->getMessage() . ')';
        }
    }
    if (!$touched) {
        return [false, 'Nothing was added.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''), []];
    }
    $msg = $created ? "{$created} BB dealership(s) added" . ($live ? ' (live)' : ' (offline until you bring them online)') : '';
    if ($linked) {
        $msg .= ($msg !== '' ? ', and ' : '') . "{$linked} existing dealership(s) linked to BB";
    }
    $msg .= '.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return [true, $msg, $touched];
}

/** Import each dealership's BB cars with its own stored commission. Returns log lines. */
function sdBbImportDealerships(array $dealerIds, int $actorId): array
{
    require_once __DIR__ . '/importers/BbImporter.php';
    $lines = [];
    foreach (array_unique(array_map('intval', $dealerIds)) as $dealerId) {
        $code = sdBbDealerBranch($dealerId);
        $comm = sdBbDealerCommission($dealerId);
        if ($code === null || $comm['used'] === null) {
            continue;
        }
        try {
            $r = (new BbImporter())->sync($dealerId, (string) $code, [
                'initiated_by'          => $actorId,
                'used_commission_type'  => $comm['used']['type'],
                'used_commission_value' => $comm['used']['value'],
            ]);
            $lines[] = "Dealership #{$dealerId}: {$r['imported']} car(s) imported, {$r['skipped']} without photos not listed, {$r['failed']} failed.";
        } catch (Throwable $e) {
            error_log('[SalesDesk bb dealerships] import for dealer ' . $dealerId . ': ' . $e->getMessage());
            $lines[] = "Dealership #{$dealerId}: import failed. " . $e->getMessage();
        }
    }
    return $lines;
}

/**
 * BB dealerships on SalesDesk (BB import switched on), with their BB branch, commission, cars and whether they're live.
 * @return list<array{id:int, company_name:string, is_active:int, user_id:?int, address_id:?int, address:?string,
 *              branch_code:?int, bb_name:?string, cars:int, commission:array}>
 */
function sdBbDealerships(): array
{
    if (!sdImportersReady() || !sdBbReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.company_name, d.is_active, d.user_id, d.address_id, bb.branch_code,
               (SELECT CONCAT_WS(', ', a.street_line1, a.suburb, a.city, a.province, a.postal_code) FROM addresses a WHERE a.id = d.address_id) AS address,
               (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.source_platform = 'bb' AND c.status IN ('active', 'paused')) AS cars
        FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'bb'
        LEFT JOIN bb_dealer_branches bb ON bb.dealer_id = d.id
        ORDER BY d.company_name
    ")->fetchAll();
    $names = sdBbBranchNames(array_filter(array_column($rows, 'branch_code')));
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'company_name' => (string) $r['company_name'], 'is_active' => (int) $r['is_active'],
        'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
        'address_id' => $r['address_id'] !== null ? (int) $r['address_id'] : null, 'address' => $r['address'] ?: null,
        'branch_code' => $r['branch_code'] !== null ? (int) $r['branch_code'] : null,
        'bb_name' => $r['branch_code'] !== null ? ($names[(int) $r['branch_code']] ?? null) : null,
        'cars' => (int) $r['cars'], 'commission' => sdBbDealerCommission((int) $r['id']),
    ], $rows);
}
