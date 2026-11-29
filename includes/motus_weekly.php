<?php
/**
 * SalesDesk — weekly Motus stock refresh (scheduled job "motus_weekly", cron/motus-weekly.php).
 *
 * For every active dealership with Motus import switched on, re-runs the same two steps as the Motus
 * import page: discover() (one listing-page fetch: new cars added, prices and details updated, cars gone
 * from the site marked sold) and then enrichNextBatch() until every new car has its photos, features and
 * specs (or this run's time is up; whatever is left carries on next run or at the next manual import).
 *
 * Settings come from the dealership's own last successful Motus import, so nothing new has to be stored:
 *   - showroom page: vehicle_imports.source_ref of the last completed Motus run
 *   - branch name:   dealer_name stored with its Motus cars (import_raw_payload)
 *   - commission for NEW cars: the commission on its most recently added Motus car. Existing cars keep their
 *     own commission (commission is sticky; re-imports never reset it).
 * A dealership that has never completed a Motus import is skipped, with a note in the log.
 *
 * "Switched on": with 0029 installed, a dealer_importers row for 'motus'. Before 0029, every dealership
 * that has completed a Motus import.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/importers/MotusApiImporter.php';

const SD_MOTUS_WEEKLY_PAUSE_S = 5;   // between dealerships (server cron only), to stay gentle on the Motus site
/**
 * "Run now" runs inside a web request, and the host's gateway gives up after about a minute (504), even though
 * PHP carries on. So a web run stays well under that: it refreshes the stock lists (about 2 seconds per
 * dealership) and spends only what's left on photos and features. Anything unfinished carries on at the next
 * run, the next manual import, or the dealer's own Import page. The server cron has no such limit.
 */
const SD_MOTUS_WEEKLY_WEB_BUDGET_S = 40;
const SD_MOTUS_WEEKLY_CLI_BUDGET_S = 3000;

/** dealer_importers (0029) is installed. */
function sdMotusWeeklySwitchTableReady(PDO $pdo): bool
{
    try {
        return (bool) $pdo->query("
            SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_importers'
        ")->fetchColumn();
    } catch (Throwable) {
        return false;
    }
}

/**
 * The dealerships to refresh, with the settings from their last Motus import.
 * @return array<int, array{dealer_id:int, company_name:string, showroom_url:?string, branch_name:?string,
 *                          commission_type:?string, commission_value:?float}>
 */
function sdMotusWeeklyTargets(PDO $pdo): array
{
    $switch = sdMotusWeeklySwitchTableReady($pdo)
        ? "AND EXISTS (SELECT 1 FROM dealer_importers di WHERE di.dealer_id = d.id AND di.importer_key = 'motus')"
        : "AND EXISTS (SELECT 1 FROM vehicle_imports vi WHERE vi.dealer_id = d.id AND vi.source_platform = 'motus'
                        AND vi.status = 'completed')";

    // Least recently refreshed first, so a run that runs out of time picks up where the last one stopped.
    $dealers = $pdo->query("
        SELECT d.id, d.company_name FROM dealers d
        WHERE d.is_active = 1 {$switch}
        ORDER BY (SELECT MAX(v2.completed_at) FROM vehicle_imports v2
                  WHERE v2.dealer_id = d.id AND v2.source_platform = 'motus' AND v2.status = 'completed') ASC,
                 d.id ASC
    ")->fetchAll();

    $urlStmt = $pdo->prepare("
        SELECT source_ref FROM vehicle_imports
        WHERE dealer_id = ? AND source_platform = 'motus' AND status = 'completed'
          AND source_ref LIKE 'http%'
        ORDER BY completed_at DESC, id DESC LIMIT 1
    ");
    $branchStmt = $pdo->prepare("
        SELECT JSON_UNQUOTE(JSON_EXTRACT(import_raw_payload, '$.dealer_name')) AS branch
        FROM cars
        WHERE dealer_id = ? AND source_platform = 'motus'
          AND JSON_EXTRACT(import_raw_payload, '$.dealer_name') IS NOT NULL
        ORDER BY last_imported_at DESC, id DESC LIMIT 1
    ");
    $commStmt = $pdo->prepare("
        SELECT commission_type, commission_value FROM cars
        WHERE dealer_id = ? AND source_platform = 'motus' AND commission_value > 0
        ORDER BY created_at DESC, id DESC LIMIT 1
    ");

    $out = [];
    foreach ($dealers as $d) {
        $id = (int) $d['id'];
        $urlStmt->execute([$id]);
        $url = $urlStmt->fetchColumn();
        $branchStmt->execute([$id]);
        $branch = $branchStmt->fetchColumn();
        $commStmt->execute([$id]);
        $comm = $commStmt->fetch() ?: null;

        $out[] = [
            'dealer_id'        => $id,
            'company_name'     => (string) $d['company_name'],
            'showroom_url'     => $url !== false && $url !== null ? (string) $url : null,
            'branch_name'      => $branch !== false && $branch !== null && $branch !== 'null' && trim((string) $branch) !== ''
                                    ? trim((string) $branch) : null,
            'commission_type'  => $comm ? (string) $comm['commission_type'] : null,
            'commission_value' => $comm ? (float) $comm['commission_value'] : null,
        ];
    }
    return $out;
}

/**
 * The job. Returns log lines; throws only if every dealership failed. One dealership failing never stops the
 * others. Two passes: first every dealership's stock list (fast), then photos and features with the time left.
 * $budgetSeconds caps the whole run.
 */
function sdMotusWeeklyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    $pdo      = Database::getInstance();
    $isCli    = PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($isCli ? SD_MOTUS_WEEKLY_CLI_BUDGET_S : SD_MOTUS_WEEKLY_WEB_BUDGET_S);
    $deadline = microtime(true) + $budget;
    $lines    = [];
    $failed   = 0;
    $done     = [];   // dealer_id => [name, line, pending]

    $targets = sdMotusWeeklyTargets($pdo);
    if (!$targets) {
        return ['No dealership has Motus import switched on with a completed import yet. Nothing to do.'];
    }
    $lines[] = count($targets) . ' dealership(s) to refresh' . ($isCli ? '.' : ' (Run now: quick mode, about '
             . $budget . ' seconds; photos and features not finished now carry on next time).');

    // Pass 1: stock lists.
    $first = true;
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if (microtime(true) >= $deadline - 3) {
            $lines[] = "{$name}: not reached, out of time. It goes first next run.";
            continue;
        }
        if ($t['showroom_url'] === null || $t['branch_name'] === null || $t['commission_value'] === null) {
            $lines[] = "{$name}: skipped. It needs one successful Motus import from the Import page first "
                     . '(so the showroom page, branch name and commission are known).';
            continue;
        }
        if (!$first && $isCli) {
            sleep(SD_MOTUS_WEEKLY_PAUSE_S);
        }
        $first = false;

        try {
            $importer = new MotusApiImporter($pdo);
            $r = $importer->discover($t['dealer_id'], $t['showroom_url'], [
                'initiated_by'             => null,   // NULL = system / scheduled run
                'default_commission_type'  => $t['commission_type'] === 'percentage' ? 'percentage' : 'fixed',
                'default_commission_value' => $t['commission_value'],
                'time_budget_seconds'      => 25,
                'motus_dealer_name'        => $t['branch_name'],
            ]);
            $done[$t['dealer_id']] = [
                'name'    => $name,
                'line'    => sprintf('%s: %d new, %d updated, %d marked sold, %d failed.', $name,
                    (int) $r['imported'], (int) $r['updated'], (int) ($r['marked_sold'] ?? 0), (int) $r['failed']),
                'pending' => (int) ($r['pending_enrichment'] ?? 0),
                'result'  => $r,
                'target'  => $t,
                'enriched'=> 0,
            ];
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }

    // Pass 2: photos, features and specs with the time left.
    foreach ($done as $dealerId => &$d) {
        $guard = 0;
        $importer = new MotusApiImporter($pdo);
        while ($d['pending'] > 0 && $guard++ < 200) {
            $left = $deadline - microtime(true);
            if ($left < 8) {
                break;
            }
            $batch = $importer->enrichNextBatch($dealerId, 15, min(25.0, $left - 3));
            $d['enriched'] += (int) $batch['succeeded'];
            $d['pending']   = (int) $batch['remaining'];
            if ((int) $batch['processed'] === 0) {
                break;
            }
        }
    }
    unset($d);

    foreach ($done as $dealerId => $d) {
        $lines[] = $d['line'] . " Full details added to {$d['enriched']} car(s)"
                 . ($d['pending'] > 0 ? ", {$d['pending']} still to do (carried over)." : '.');
        writeAuditLog('vehicle_import.scheduled', 'dealer', $dealerId, null, [
            'source_platform' => 'motus',
            'source_url'      => $d['target']['showroom_url'],
            'branch'          => $d['target']['branch_name'],
            'imported'        => (int) $d['result']['imported'],
            'updated'         => (int) $d['result']['updated'],
            'marked_sold'     => (int) ($d['result']['marked_sold'] ?? 0),
            'enriched'        => $d['enriched'],
            'operator'        => $operator,
        ], null);
    }

    if ($failed > 0 && !$done) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership that was tried failed.");
    }
    return $lines;
}
