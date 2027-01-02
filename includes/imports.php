<?php
/**
 * SalesDesk — the stock importers and who may use them  (0029, UX phase 5)
 *
 * Import in the dealer menu opens a hub (app/dealer/import.php). It lists:
 *   • general importers, open to every dealership (today: CSV);
 *   • brand importers, which only work for one brand's dealer platform (today: Motus, Westvaal, Hatfield, CFAO and NTT). A superadmin
 *     switches each one on per dealership in Admin → Dealership → Platform controls (table
 *     dealer_importers). Verified sales execs at that dealership get the brand importers too (decided by
 *     Sfiso, 29 Nov 2026: execs get Motus only, not CSV). The principal is told about every exec import,
 *     and every import is in the audit log.
 *
 * ADDING A BRAND IMPORTER LATER
 *   1. Write its class in includes/importers/ (implements InventoryImporterInterface).
 *   2. Add its page(s): app/dealer/import-<key>.php (and app/exec/import-<key>.php if execs use it),
 *      guarded with sdRequireImporterForDealer() / sdExecImportContext().
 *   3. Add one entry to SD_IMPORTERS below with 'scope' => 'brand'.
 *   It then shows as a switch in Platform controls and as a card on the hub of each dealership it's on
 *   for. No migration is needed.
 *
 * Website import (app/dealer/import-website.php) is retired: hidden from every page and marked for deletion
 * (decided by Sfiso, 29 Nov 2026; see docs/open-items.md). It is deliberately not in this list.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

/**
 * key => label (card title), short (one line on the card), icon, page (dealer side), exec_page (or null),
 * scope (general | brand), source (what it reads), source_label (for notifications), legacy_open (optional: a
 * brand importer that stays open on the dealer side before 0029 has run; Motus only).
 */
const SD_IMPORTERS = [
    'csv' => [
        'label'        => 'Spreadsheet (CSV)',
        'short'        => 'Upload a CSV from cars.co.za, AutoTrader, your DMS or your own spreadsheet.',
        'icon'         => 'fa-solid fa-file-csv',
        'page'         => '/app/dealer/import-csv',
        'exec_page'    => null,
        'scope'        => 'general',
        'source'       => 'A .csv file, up to 300 cars at a time',
        'source_label' => 'a CSV file',
    ],
    'motus' => [
        'label'        => 'Motus',
        'short'        => 'Bring in your dealership’s used and demo cars from Motus Select. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-motus',
        'exec_page'    => '/app/exec/import-motus',
        'scope'        => 'brand',
        'source'       => 'Your dealership on Motus Select (motusselect.co.za): Motus’s used and demo cars, all brands (0049; before it, your branch’s showroom page on a Motus brand site)',
        'source_label' => 'their Motus Select listing',
        'legacy_open'  => true,   // before 0029, Motus stays open on the dealer side as it was
    ],
    'westvaal' => [
        'label'        => 'Westvaal',
        'short'        => 'Bring in your branch’s used and demo cars from westvaal.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-westvaal',
        'exec_page'    => '/app/exec/import-westvaal',
        'scope'        => 'brand',
        'source'       => 'Your branch’s used and demo stock on westvaal.co.za (Westvaal Motor Group)',
        'source_label' => 'the Westvaal Motor Group website',
    ],
    'hatfield' => [
        'label'        => 'Hatfield',
        'short'        => 'Bring in your dealership’s new, used and demo cars from hatfieldgroup.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-hatfield',
        'exec_page'    => '/app/exec/import-hatfield',
        'scope'        => 'brand',
        'source'       => 'Your dealership’s stock on hatfieldgroup.co.za (Hatfield Motor Group)',
        'source_label' => 'the Hatfield Motor Group website',
    ],
    'cfao' => [
        'label'        => 'CFAO',
        'short'        => 'Bring in your branch’s new, used and demo cars from cfaomobility.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-cfao',
        'exec_page'    => '/app/exec/import-cfao',
        'scope'        => 'brand',
        'source'       => 'Your branch’s cars and bakkies on cfaomobility.co.za (CFAO Mobility)',
        'source_label' => 'the CFAO Mobility website',
    ],
    'ntt' => [
        'label'        => 'NTT',
        'short'        => 'Bring in your dealership’s new, used and demo cars from nttgroup.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-ntt',
        'exec_page'    => '/app/exec/import-ntt',
        'scope'        => 'brand',
        'source'       => 'Your dealership’s stock on nttgroup.co.za (NTT Motor Group)',
        'source_label' => 'the NTT Motor Group website',
    ],
    'cmh' => [
        'label'        => 'CMH',
        'short'        => 'Bring in your dealership’s used and demo cars from cmh.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-cmh',
        'exec_page'    => '/app/exec/import-cmh',
        'scope'        => 'brand',
        'source'       => 'Your dealership’s stock on cmh.co.za (CMH Group pre-owned cars)',
        'source_label' => 'the CMH Group website',
    ],
    'nmi' => [
        'label'        => 'NMI',
        'short'        => 'Bring in your dealership’s used cars from MyWheels and new cars from NMI’s brand sites. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-nmi',
        'exec_page'    => '/app/exec/import-nmi',
        'scope'        => 'brand',
        'source'       => 'Your dealership’s stock on MyWheels (mywheels.co.za) and NMI’s brand sites (NMI Durban South Motors)',
        'source_label' => 'NMI’s MyWheels and brand websites',
    ],
    'alpine' => [
        'label'        => 'Alpine',
        'short'        => 'Bring in your dealership’s new, used and demo cars from alpinemotors.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-alpine',
        'exec_page'    => '/app/exec/import-alpine',
        'scope'        => 'brand',
        'source'       => 'Your dealership’s stock on alpinemotors.co.za (Alpine Motor Group)',
        'source_label' => 'the Alpine Motor Group website',
    ],
    'bb' => [
        'label'        => 'BB',
        'short'        => 'Bring in your branch’s used cars from BB Motor Group’s dealership websites. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-bb',
        'exec_page'    => '/app/exec/import-bb',
        'scope'        => 'brand',
        'source'       => 'Your branch’s used cars on BB Motor Group’s dealership websites (bbgroup.co.za)',
        'source_label' => 'BB Motor Group’s dealership websites',
    ],
    'supergroup' => [
        'label'        => 'Super Group',
        'short'        => 'Bring in your dealership’s new, used and demo cars from supergroupdealerships.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-supergroup',
        'exec_page'    => '/app/exec/import-supergroup',
        'scope'        => 'brand',
        'source'       => 'Your dealership’s stock on supergroupdealerships.co.za (Super Group Dealerships)',
        'source_label' => 'the Super Group Dealerships website',
    ],
    'smg' => [
        'label'        => 'SMG',
        'short'        => 'Bring in your dealership’s new and used cars from smg.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-smg',
        'exec_page'    => '/app/exec/import-smg',
        'scope'        => 'brand',
        'source'       => 'Your dealership’s stock on smg.co.za (SMG)',
        'source_label' => 'the SMG website',
    ],
    'eastvaal' => [
        'label'        => 'Eastvaal',
        'short'        => 'Bring in your dealership’s new, used and demo cars from eastvaal.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-eastvaal',
        'exec_page'    => '/app/exec/import-eastvaal',
        'scope'        => 'brand',
        'source'       => 'Your dealership’s stock on eastvaal.co.za (Eastvaal Motor Group)',
        'source_label' => 'the Eastvaal Motor Group website',
    ],
    'rola' => [
        'label'        => 'Rola',
        'short'        => 'Bring in your dealership’s new, used and demo cars from rola.co.za. Kept up to date every night.',
        'icon'         => 'fa-solid fa-car-side',
        'page'         => '/app/dealer/import-rola',
        'exec_page'    => '/app/exec/import-rola',
        'scope'        => 'brand',
        'source'       => 'Your dealership’s stock on rola.co.za (Rola Motors)',
        'source_label' => 'the Rola Motors website',
    ],
];

/** Does dealer_importers exist (0029)? */
function sdImportersReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('dealer_importers');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

function sdImporter(string $key): ?array
{
    return isset(SD_IMPORTERS[$key]) ? ['key' => $key] + SD_IMPORTERS[$key] : null;
}

/** @return list<array> the brand importers (each with 'key'). */
function sdBrandImporters(): array
{
    $out = [];
    foreach (SD_IMPORTERS as $key => $imp) {
        if ($imp['scope'] === 'brand') {
            $out[] = ['key' => $key] + $imp;
        }
    }
    return $out;
}

/** Keys of the brand importers switched on for a dealership. */
function sdDealerBrandImporterKeys(int $dealerId): array
{
    if (!sdImportersReady()) {
        return [];
    }
    $s = Database::getInstance()->prepare("SELECT importer_key FROM dealer_importers WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    return array_values(array_filter($s->fetchAll(PDO::FETCH_COLUMN), static fn($k) => isset(SD_IMPORTERS[$k])));
}

/**
 * May this dealership's own side (principal, delegate, operating admin) use the importer?
 * General importers: always. Brand importers: when switched on. Before 0029 has run, Motus stays open on the
 * dealer side as it was ('legacy_open'), so uploading the files first changes nothing; newer brand importers
 * (Westvaal) need the switch, so they stay hidden until then.
 */
function sdDealerCanUseImporter(int $dealerId, string $key): bool
{
    $imp = SD_IMPORTERS[$key] ?? null;
    if ($imp === null) {
        return false;
    }
    if ($imp['scope'] === 'general') {
        return true;
    }
    if (!sdImportersReady()) {
        return !empty($imp['legacy_open']);
    }
    return in_array($key, sdDealerBrandImporterKeys($dealerId), true);
}

/** May a verified exec at this dealership use the importer? Brand importers with an exec page only, after 0029. */
function sdExecCanUseImporter(int $dealerId, string $key): bool
{
    $imp = SD_IMPORTERS[$key] ?? null;
    return $imp !== null && $imp['scope'] === 'brand' && $imp['exec_page'] !== null
        && sdImportersReady() && in_array($key, sdDealerBrandImporterKeys($dealerId), true);
}

/** Importers this dealership's own side sees on the hub, general first. @return list<array> */
function sdDealerImporters(int $dealerId): array
{
    $out = [];
    foreach (SD_IMPORTERS as $key => $imp) {
        if (sdDealerCanUseImporter($dealerId, $key)) {
            $out[] = ['key' => $key] + $imp;
        }
    }
    return $out;
}

/**
 * A verified exec's dealership and the importers they may use (for the menu and the exec pages).
 * @return array{exec_id:int, user_id:int, dealer_id:int, company_name:string, name:string, importers:list<array>}|null
 */
function sdExecImportAccess(int $userId): ?array
{
    if ($userId <= 0 || !sdImportersReady()) {
        return null;
    }
    static $cache = [];
    if (array_key_exists($userId, $cache)) {
        return $cache[$userId];
    }
    $s = Database::getInstance()->prepare("
        SELECT se.id AS exec_id, se.dealer_id, d.company_name,
               TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS name
        FROM sales_executives se
        JOIN dealers d ON d.id = se.dealer_id AND d.is_active = 1
        LEFT JOIN profiles p ON p.user_id = se.user_id
        WHERE se.user_id = ? AND se.verification_status = 'verified'
        LIMIT 1
    ");
    $s->execute([$userId]);
    $row = $s->fetch();
    if (!$row) {
        return $cache[$userId] = null;
    }
    $importers = [];
    foreach (SD_IMPORTERS as $key => $imp) {
        if (sdExecCanUseImporter((int) $row['dealer_id'], $key)) {
            $importers[] = ['key' => $key] + $imp;
        }
    }
    return $cache[$userId] = [
        'exec_id'      => (int) $row['exec_id'],
        'user_id'      => $userId,
        'dealer_id'    => (int) $row['dealer_id'],
        'company_name' => (string) $row['company_name'],
        'name'         => (string) $row['name'],
        'importers'    => $importers,
    ];
}

/**
 * Guard for a dealer-side importer page or API: the workspace must be allowed this importer.
 * Pages go back to the hub with a message; APIs get JSON 403.
 */
function sdRequireImporterForDealer(array $ws, string $key, bool $api = false): void
{
    if (sdDealerCanUseImporter((int) $ws['dealer_id'], $key)) {
        return;
    }
    $label = SD_IMPORTERS[$key]['label'] ?? 'That';
    $msg   = "{$label} import isn’t switched on for this dealership. SalesDesk turns it on for dealerships on the {$label} platform.";
    if ($api) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $msg]);
        exit;
    }
    $_SESSION['flash_error'] = $msg;
    redirect('/app/dealer/import');
}

/**
 * Guard for an exec importer page or API: a verified exec whose dealership has this importer on.
 * @return array the sdExecImportAccess() row
 */
function sdExecImportContext(string $key, bool $api = false): array
{
    requireLogin();
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $access = ($_SESSION['user_role'] ?? '') === 'sales_exec' ? sdExecImportAccess($userId) : null;
    if ($access !== null && sdExecCanUseImporter($access['dealer_id'], $key)) {
        return $access;
    }
    $msg = 'Importing isn’t available for your dealership.';
    if ($api) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $msg]);
        exit;
    }
    $_SESSION['flash_error'] = $msg;
    redirect('/app/exec/dashboard');
}

/**
 * Switch a brand importer on or off for a dealership (superadmin, re-checked here). Audited; the principal
 * is told when one is switched on. @return array{0: bool, 1: string}
 */
function sdSetDealerImporter(int $dealerId, string $key, bool $on, int $adminId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($adminId)) {
        return [false, 'Only a superadmin can switch importers on or off.'];
    }
    if (!sdImportersReady()) {
        return [false, 'Run 0029 Brand importers in Admin → Database updates first.'];
    }
    $imp = SD_IMPORTERS[$key] ?? null;
    if ($imp === null || $imp['scope'] !== 'brand') {
        return [false, 'Unknown importer.'];
    }
    $pdo = Database::getInstance();
    $d   = $pdo->prepare("SELECT id, company_name, user_id FROM dealers WHERE id = ?");
    $d->execute([$dealerId]);
    $dealer = $d->fetch();
    if (!$dealer) {
        return [false, 'Dealership not found.'];
    }
    $was = in_array($key, sdDealerBrandImporterKeys($dealerId), true);
    if ($was === $on) {
        return [true, "{$imp['label']} import was already " . ($on ? 'on' : 'off') . '.'];
    }

    if ($on) {
        $pdo->prepare("INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at) VALUES (?, ?, ?, NOW())")
            ->execute([$dealerId, $key, $adminId]);
    } else {
        $pdo->prepare("DELETE FROM dealer_importers WHERE dealer_id = ? AND importer_key = ?")->execute([$dealerId, $key]);
    }
    writeAuditLog($on ? 'dealer.importer_enabled' : 'dealer.importer_disabled', 'dealer', $dealerId,
        ['importer' => $key, 'on' => $was], ['importer' => $key, 'on' => $on], $adminId);

    if ($on && $dealer['user_id']) {
        require_once __DIR__ . '/principal_controls.php';
        sdNotify((int) $dealer['user_id'], 'importer_enabled', "{$imp['label']} import is on",
            "SalesDesk switched on {$imp['label']} import for {$dealer['company_name']}. Find it under Import. "
                . 'Your verified sales execs can use it too.',
            ['dealer_id' => $dealerId, 'importer' => $key, 'link' => '/app/dealer/import']);
    }
    return [true, "{$imp['label']} import is now " . ($on ? 'on' : 'off') . " for {$dealer['company_name']}."];
}

/**
 * After an exec import: tell the dealership (the principal, or its SalesDesk managers when SalesDesk runs it).
 * Best effort: never fails the import.
 */
function sdNotifyExecImport(array $exec, string $key, array $result): void
{
    try {
        require_once __DIR__ . '/principal_controls.php';
        $imp   = SD_IMPORTERS[$key];
        $parts = [];
        foreach (['imported' => 'new', 'updated' => 'updated', 'marked_sold' => 'marked sold', 'relisted' => 'back on sale'] as $k => $label) {
            $n = (int) ($result[$k] ?? 0);
            if ($n > 0) {
                $parts[] = "{$n} {$label}";
            }
        }
        $who        = $exec['name'] !== '' ? $exec['name'] : 'One of your sales execs';
        $principal  = sdDealerPrincipalId($exec['dealer_id']);
        $recipients = $principal ? [$principal] : sdDealerManagerIds($exec['dealer_id']);
        foreach ($recipients as $uid) {
            sdNotify($uid, 'stock_imported_by_exec', "{$who} imported stock",
                "{$who} refreshed {$exec['company_name']}’s listings from {$imp['source_label']}: "
                    . ($parts ? implode(', ', $parts) : 'no changes') . '.',
                ['dealer_id' => $exec['dealer_id'], 'importer' => $key, 'by_exec_id' => $exec['exec_id'],
                 'imported' => (int) ($result['imported'] ?? 0), 'updated' => (int) ($result['updated'] ?? 0),
                 'marked_sold' => (int) ($result['marked_sold'] ?? 0),
                 'link' => $principal ? '/app/dealer/inventory' : '/app/admin/dealerships-view?id=' . $exec['dealer_id']]);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk sdNotifyExecImport] ' . $e->getMessage());
    }
}

/** The dealership's last imports, newest first ($source limits to one importer). Empty when the table is missing. */
function sdImportHistory(int $dealerId, int $limit = 10, ?string $source = null): array
{
    try {
        $sql = "SELECT vi.uuid, vi.status, vi.source_platform, vi.total_rows, vi.imported_count, vi.updated_count,
                       vi.skipped_count, vi.failed_count, vi.started_at, vi.completed_at,
                       TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS by_name
                FROM vehicle_imports vi
                LEFT JOIN profiles p ON p.user_id = vi.initiated_by
                WHERE vi.dealer_id = ?" . ($source !== null ? ' AND vi.source_platform = ?' : '') . "
                ORDER BY vi.created_at DESC LIMIT " . max(1, min(50, $limit));
        $s = Database::getInstance()->prepare($sql);
        $s->execute($source !== null ? [$dealerId, $source] : [$dealerId]);
        return $s->fetchAll();
    } catch (Throwable) {
        return [];
    }
}

/** History as list rows (trusted HTML). */
function sdImportHistoryRows(array $history): string
{
    require_once __DIR__ . '/ui.php';
    $html = '';
    foreach ($history as $run) {
        $src  = (string) $run['source_platform'];
        $imp  = SD_IMPORTERS[$src] ?? null;
        $meta = [(int) $run['imported_count'] . ' new', (int) $run['updated_count'] . ' updated'];
        if ((int) $run['failed_count'] > 0) {
            $meta[] = (int) $run['failed_count'] . ' failed';
        }
        if ($run['by_name'] !== '') {
            $meta[] = 'by ' . $run['by_name'];
        }
        $html .= sdUiRow([
            'icon'  => $imp['icon'] ?? ($src === 'website' ? 'fa-solid fa-globe' : 'fa-solid fa-file-import'),
            'title' => ($imp['label'] ?? ucfirst($src)) . ' · ' . date('j M Y, H:i', strtotime((string) $run['started_at'])),
            'sub'   => (int) $run['total_rows'] . ' ' . ((int) $run['total_rows'] === 1 ? 'car' : 'cars') . ' in the source',
            'meta'  => $meta,
            'pill'  => match ($run['status']) {
                'completed' => sdUiPill('done', 'Done', 'green'),
                'failed'    => sdUiPill('failed'),
                default     => sdUiPill('running', 'Running', 'amber'),
            },
        ]);
    }
    return $html;
}

/**
 * 0029 PHP step: switch Motus on for every dealership that has already imported from Motus, so nobody
 * loses access when the switch goes live. Safe to re-run.
 */
function sdImportersBackfill(int $adminId): array
{
    $pdo = Database::getInstance();
    $has = sdSchemaHas('vehicle_imports');
    if (!$has) {
        return ['No import history yet, so no dealership was switched on for Motus.'];
    }
    $n = $pdo->exec("
        INSERT IGNORE INTO dealer_importers (dealer_id, importer_key, enabled_by_user_id, enabled_at)
        SELECT DISTINCT vi.dealer_id, 'motus', NULL, NOW()
        FROM vehicle_imports vi JOIN dealers d ON d.id = vi.dealer_id
        WHERE vi.source_platform = 'motus'
    ");
    if ($n > 0) {
        writeAuditLog('dealer.importer_backfill', 'database', 0, null, ['importer' => 'motus', 'dealerships' => (int) $n], $adminId);
    }
    return ["Motus import switched on for {$n} dealership" . ($n === 1 ? '' : 's') . ' that had already used it.'];
}
