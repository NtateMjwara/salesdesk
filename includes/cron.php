<?php
/**
 * SalesDesk — scheduled jobs (0028). One runner for every job, used by the scripts in cron/
 * (started by the server's crontab) and by Admin → Scheduled jobs ("Run now"), so both paths
 * run the same code, refuse to overlap, and are recorded in cron_runs.
 *
 * Mutators return [bool, string]. Guard: sdCronReady() (the cron_runs table). Before 0028 the
 * jobs still run; they just aren't recorded.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

/**
 * The jobs. 'every' is the expected gap between runs in minutes (used to warn when cron has
 * stopped); 'cron' is the crontab schedule shown on the admin page; 'lock' is a MySQL lock name.
 */
const SD_CRON_JOBS = [
    'crm_alerts' => [
        'label'  => 'CRM alerts',
        'what'   => 'Untouched and gone-quiet lead alerts, follow-up reminders, and the 08:00 morning summary on business days.',
        'script' => 'cron/crm-alerts.php',
        'cron'   => '0,15,30,45 * * * *',
        'when'   => 'Every 15 minutes',
        'every'  => 15,
        'lock'   => 'sd_crm_alerts',
        'log'    => 'crm-alerts.log',
    ],
    'billing_daily' => [
        'label'  => 'Billing (daily)',
        'what'   => 'Issues Enterprise invoices, lapses ended subscriptions, closes plan-downgrade windows and keeps network-only cars in step.',
        'script' => 'cron/billing-daily.php',
        'cron'   => '15 2 * * *',
        'when'   => 'Daily at 02:15',
        'every'  => 1440,
        'lock'   => 'sd_cron_billing_daily',
        'log'    => 'billing.log',
    ],
    'nudge_check' => [
        'label'  => 'Lead nudges (daily)',
        'what'   => 'Flags leads with no progress for 10 days to admins. (Before the CRM is installed it also sends the 48-hour and 5-day dealer nudges.)',
        'script' => 'cron/nudge-check.php',
        'cron'   => '0 8 * * *',
        'when'   => 'Daily at 08:00',
        'every'  => 1440,
        'lock'   => 'sd_cron_nudge_check',
        'log'    => 'nudge.log',
    ],
    'popia_scrub' => [
        'label'  => 'POPIA clean-up (weekly)',
        'what'   => 'Clears buyer personal details from leads older than the retention period.',
        'script' => 'cron/popia-scrub.php',
        'cron'   => '0 2 * * 0',
        'when'   => 'Sundays at 02:00',
        'every'  => 10080,
        'lock'   => 'sd_cron_popia_scrub',
        'log'    => 'popia.log',
    ],
    'motus_weekly' => [
        'label'  => 'Motus stock refresh (weekly)',
        'what'   => 'Re-imports stock for every dealership with Motus import switched on, using its last import\'s settings: new cars added, prices updated, cars gone from the site marked sold, then photos and features filled in.',
        'script' => 'cron/motus-weekly.php',
        'cron'   => '0 4 * * 1',
        'when'   => 'Mondays at 04:00',
        'every'  => 10080,
        'lock'   => 'sd_cron_motus_weekly',
        'log'    => 'motus-weekly.log',
    ],
    'westvaal_nightly' => [
        'label'  => 'Westvaal stock (nightly)',
        'what'   => 'Reads Westvaal Motor Group\'s used and demo stock pages and the car pages it hasn\'t read yet (branch, photos, features), then refreshes every dealership with Westvaal import switched on: new cars added, prices updated, cars gone from the site marked sold.',
        'script' => 'cron/westvaal-nightly.php',
        'cron'   => '30 1 * * *',
        'when'   => 'Daily at 01:30',
        'every'  => 1440,
        'lock'   => 'sd_cron_westvaal_nightly',
        'log'    => 'westvaal-nightly.log',
    ],
];
const SD_CRON_KEEP_DAYS = 90;
const SD_CRON_OUTPUT_MAX = 60000;   // characters kept per run

/** The cron_runs table (0028) is there. */
function sdCronReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) Database::getInstance()->query("
                SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cron_runs'
            ")->fetchColumn();
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** Do one job's work. Returns its log lines; throws on failure. */
function sdCronJobWork(string $job, string $operator): array
{
    $inc = __DIR__;
    switch ($job) {
        case 'crm_alerts':
            require_once $inc . '/crm.php';
            return array_merge(sdCrmAlertsRun(), sdCrmDigestRun());
        case 'billing_daily':
            require_once $inc . '/billing.php';
            require_once $inc . '/plan_grace.php';
            require_once $inc . '/vip_network.php';
            require_once $inc . '/invoicing.php';
            // Order matters: issue invoices and flag overdue ones before the lapse.
            return array_merge(sdInvoiceDaily(), sdBillingLapse(), sdGraceDaily(), sdVipDaily());
        case 'nudge_check':
            require_once $inc . '/nudges.php';
            return sdNudgeCheckRun();
        case 'popia_scrub':
            require_once $inc . '/popia.php';
            return sdPopiaWeeklyJob($operator);
        case 'motus_weekly':
            require_once $inc . '/motus_weekly.php';
            return sdMotusWeeklyRun($operator);
        case 'westvaal_nightly':
            require_once $inc . '/westvaal.php';
            return sdWestvaalNightlyRun($operator);
    }
    throw new InvalidArgumentException("Unknown job: {$job}");
}

/**
 * Run a job: take its lock (skip if another run is busy), record the run, do the work, record the
 * outcome. $trigger is 'cron' or 'manual'. Returns [status, lines] where status is ok | failed | skipped.
 */
function sdCronRun(string $job, string $trigger = 'cron', ?int $actorId = null): array
{
    if (!isset(SD_CRON_JOBS[$job])) {
        return ['failed', ["Unknown job: {$job}"]];
    }
    $def   = SD_CRON_JOBS[$job];
    $pdo   = Database::getInstance();
    $stamp = static fn(string $m): string => '[' . date('Y-m-d H:i:s') . '] ' . $m;
    $lines = [$stamp($def['label'] . ': start' . ($trigger === 'manual' ? ' (Run now)' : ''))];
    $track = sdCronReady();
    $runId = null;

    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$def['lock']]);
    if (!(int) $lock->fetchColumn()) {
        $lines[] = $stamp('Another run of this job is still busy, so this one was skipped.');
        if ($track) {
            $pdo->prepare("
                INSERT INTO cron_runs (job, trigger_type, triggered_by_user_id, started_at, finished_at, status, output)
                VALUES (?, ?, ?, NOW(), NOW(), 'skipped', ?)
            ")->execute([$job, $trigger, $actorId, implode("\n", $lines)]);
        }
        return ['skipped', $lines];
    }

    if ($track) {
        $pdo->prepare("INSERT INTO cron_runs (job, trigger_type, triggered_by_user_id, started_at, status) VALUES (?, ?, ?, NOW(), 'running')")
            ->execute([$job, $trigger, $actorId]);
        $runId = (int) $pdo->lastInsertId();
    }

    $status = 'ok';
    try {
        $operator = $trigger === 'manual' && $actorId ? 'superadmin:' . $actorId : 'cron';
        foreach (sdCronJobWork($job, $operator) as $note) {
            $lines[] = $stamp('  ' . $note);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk cron ' . $job . '] ' . $e->getMessage());
        $lines[] = $stamp('  ERROR: ' . $e->getMessage());
        $status = 'failed';
    }
    $lines[] = $stamp($def['label'] . ': ' . ($status === 'ok' ? 'done' : 'failed'));

    try {
        if ($runId) {
            $out = implode("\n", $lines);
            if (mb_strlen($out) > SD_CRON_OUTPUT_MAX) {
                $out = mb_substr($out, 0, SD_CRON_OUTPUT_MAX) . "\n… (output cut short)";
            }
            $pdo->prepare("UPDATE cron_runs SET finished_at = NOW(), status = ?, output = ? WHERE id = ?")
                ->execute([$status, $out, $runId]);
            $pdo->prepare("DELETE FROM cron_runs WHERE job = ? AND started_at < NOW() - INTERVAL " . SD_CRON_KEEP_DAYS . " DAY")
                ->execute([$job]);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk cron ' . $job . '] could not record the run: ' . $e->getMessage());
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$def['lock']]);
    }
    return [$status, $lines];
}

/** Entry point for the scripts in cron/: CLI only, prints the log and exits 0 (ok/skipped) or 1 (failed). */
function sdCronCli(string $job): never
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    ini_set('display_errors', '0');
    error_reporting(E_ALL);
    [$status, $lines] = sdCronRun($job, 'cron');
    echo implode(PHP_EOL, $lines), PHP_EOL;
    exit($status === 'failed' ? 1 : 0);
}

/**
 * Superadmin "Run now" from the admin page. The page checks requireSuperadmin(), CSRF and step-up.
 * Audited as cron.run_now.
 */
function sdCronRunNow(string $job, int $actorId): array
{
    if (!isset(SD_CRON_JOBS[$job])) {
        return [false, 'Unknown job. Nothing was run.'];
    }
    @set_time_limit(600);
    ignore_user_abort(true);   // finish the job even if the browser gives up waiting
    [$status, $lines] = sdCronRun($job, 'manual', $actorId);
    writeAuditLog('cron.run_now', 'cron', 0, null, ['job' => $job, 'status' => $status], $actorId);
    $label = SD_CRON_JOBS[$job]['label'];
    return match ($status) {
        'ok'      => [true,  "{$label} ran. Its log is below."],
        'skipped' => [false, "{$label} is already running (probably started by the server's cron). Try again in a minute."],
        default   => [false, "{$label} failed. The error is in its log below."],
    };
}

/** Latest runs per job: ['crm_alerts' => [rows…], …], newest first. */
function sdCronRecentRuns(int $perJob = 10): array
{
    $out = array_fill_keys(array_keys(SD_CRON_JOBS), []);
    if (!sdCronReady()) {
        return $out;
    }
    $stmt = Database::getInstance()->prepare("
        SELECT r.id, r.trigger_type, r.started_at, r.finished_at, r.status, r.output,
               TIMESTAMPDIFF(SECOND, r.started_at, COALESCE(r.finished_at, NOW())) AS seconds,
               u.email AS by_email
        FROM cron_runs r LEFT JOIN users u ON u.id = r.triggered_by_user_id
        WHERE r.job = ? ORDER BY r.started_at DESC, r.id DESC LIMIT " . max(1, $perJob));
    foreach (array_keys(SD_CRON_JOBS) as $job) {
        $stmt->execute([$job]);
        $out[$job] = $stmt->fetchAll();
    }
    return $out;
}

/**
 * Health of a job from its runs: 'never' (no run recorded), 'failed' (last finished run failed),
 * 'late' (no run started by cron within 2.5× the expected gap: the server's cron has probably
 * stopped or was never set up), or 'ok'.
 */
function sdCronHealth(string $job, array $runs): string
{
    if (!$runs) {
        return 'never';
    }
    foreach ($runs as $r) {
        if (in_array($r['status'], ['ok', 'failed'], true)) {
            if ($r['status'] === 'failed') {
                return 'failed';
            }
            break;
        }
    }
    $lastCron = null;
    foreach ($runs as $r) {
        if ($r['trigger_type'] === 'cron') {
            $lastCron = strtotime((string) $r['started_at']);
            break;
        }
    }
    $limit = (int) round(SD_CRON_JOBS[$job]['every'] * 60 * 2.5);
    return ($lastCron === null || time() - $lastCron > $limit) ? 'late' : 'ok';
}
