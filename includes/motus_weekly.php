<?php
/**
 * SalesDesk — the OLD weekly Motus stock refresh, from each dealership's showroom address. Since 0049 (6 Dec 2026) the
 * scheduled job "motus_nightly" reads Motus Select instead (includes/motus_select.php); it only falls back to this
 * (on Mondays) while 0049 hasn't run. Can be deleted once 0049 has run on the server.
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

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/importers/MotusApiImporter.php';

const SD_MOTUS_WEEKLY_PAUSE_S = 5;   // between dealerships, to stay gentle on the Motus site

/** dealer_importers (0029) is installed. */
function sdMotusWeeklySwitchTableReady(PDO $pdo): bool
{
    try {
        return sdSchemaHas('dealer_importers');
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

    $dealers = $pdo->query("
        SELECT d.id, d.company_name FROM dealers d
        WHERE d.is_active = 1 {$switch}
        ORDER BY d.id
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
 * The job. Returns log lines; throws only if nothing could run at all. One dealership failing never stops
 * the others. $budgetSeconds caps the whole run (enrichment is the slow part).
 */
function sdMotusWeeklyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    $pdo      = Database::getInstance();
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3000 : 1500);   // web: Run now carried on after answering the browser
    $deadline = microtime(true) + $budget;
    $lines    = [];
    $failed   = 0;

    $targets = sdMotusWeeklyTargets($pdo);
    if (!$targets) {
        return ['No dealership has Motus import switched on with a completed import yet. Nothing to do.'];
    }
    $lines[] = count($targets) . ' dealership(s) to refresh.';

    foreach ($targets as $i => $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if (microtime(true) >= $deadline) {
            $lines[] = "{$name}: skipped, this run is out of time. It is first in line next week.";
            continue;
        }
        if ($t['showroom_url'] === null || $t['branch_name'] === null || $t['commission_value'] === null) {
            $lines[] = "{$name}: skipped. It needs one successful Motus import from the Import page first "
                     . '(so the showroom page, branch name and commission are known).';
            continue;
        }
        if ($i > 0) {
            sleep(SD_MOTUS_WEEKLY_PAUSE_S);
        }

        try {
            $importer = new MotusApiImporter($pdo);
            $r = $importer->discover($t['dealer_id'], $t['showroom_url'], [
                'initiated_by'             => null,   // NULL = system / cron run
                'default_commission_type'  => $t['commission_type'] === 'percentage' ? 'percentage' : 'fixed',
                'default_commission_value' => $t['commission_value'],
                'time_budget_seconds'      => 25,
                'motus_dealer_name'        => $t['branch_name'],
            ]);
            $line = sprintf(
                '%s: %d new, %d updated, %d marked sold, %d failed.',
                $name, (int) $r['imported'], (int) $r['updated'], (int) ($r['marked_sold'] ?? 0), (int) $r['failed']
            );

            // Photos, features and specs for the cars that still need them.
            $remaining = (int) ($r['pending_enrichment'] ?? 0);
            $enriched  = 0;
            $guard     = 0;
            while ($remaining > 0 && microtime(true) < $deadline && $guard++ < 200) {
                $left  = $deadline - microtime(true);
                $batch = $importer->enrichNextBatch($t['dealer_id'], 15, max(5.0, min(25.0, $left)));
                $enriched += (int) $batch['succeeded'];
                if ((int) $batch['processed'] === 0) {
                    break;
                }
                $remaining = (int) $batch['remaining'];
            }
            $line .= " Full details added to {$enriched} car(s)"
                   . ($remaining > 0 ? ", {$remaining} still to do (carried over)." : '.');
            $lines[] = $line;

            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'motus',
                'source_url'      => $t['showroom_url'],
                'branch'          => $t['branch_name'],
                'imported'        => (int) $r['imported'],
                'updated'         => (int) $r['updated'],
                'marked_sold'     => (int) ($r['marked_sold'] ?? 0),
                'enriched'        => $enriched,
                'operator'        => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }

    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    return $lines;
}
