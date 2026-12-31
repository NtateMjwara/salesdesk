<?php
/**
 * SalesDesk — run the scheduled jobs by hand, all together (docs/decisions/scheduled-jobs.md).
 *
 * Two buttons on Admin → Scheduled jobs for when the server's cron isn't starting jobs: "Run stock jobs" and "Run
 * everything else". A press starts cron/run-group.php in the background, which runs the group's jobs that are due and
 * leaves the rest:
 *   • a daily job that finished since 19:00 last night is done for today (so a press after an interruption carries on);
 *   • a job due every hour or 15 minutes runs on each press, unless it ran within that time;
 *   • weekly and monthly jobs run only when they're due.
 *
 * Every job still goes through sdCronRun() in its own process, exactly like its own "Run now": same lock, same record in
 * cron_runs, so one job failing doesn't stop the others.
 */

declare(strict_types=1);

require_once __DIR__ . '/cron.php';

/** 'jobs' in the order they start; 'lanes' is how many run at the same time (each stock job waits on another group's website). */
const SD_CRON_GROUPS = [
    'stock' => [
        'label' => 'Stock jobs',
        'what'  => 'Every dealer group’s cars: new cars added, prices and photos updated, sold cars taken off.',
        'time'  => 'Up to three run at a time. Expect a few hours; you can close this page.',
        'lanes' => 3,
        // Groups whose photo links run out come first, then the longest, so the short ones fill the gaps.
        'jobs'  => ['rola_nightly', 'supergroup_nightly', 'motus_nightly', 'cfao_nightly', 'ntt_nightly', 'cmh_nightly', 'nmi_nightly',
                    'smg_nightly', 'bb_nightly', 'eastvaal_nightly', 'westvaal_nightly', 'hatfield_nightly', 'alpine_nightly'],
    ],
    'other' => [
        'label' => 'Everything else',
        'what'  => 'Lead alerts, billing, paid listings, announcements, buyer and seller emails, broker tiers and clean-ups.',
        'time'  => 'One after another, usually a few minutes. Best after 08:00, when the morning emails may go out.',
        'lanes' => 1,
        'jobs'  => ['crm_alerts', 'billing_daily', 'pushes_hourly', 'comms_hourly', 'nudge_check', 'reach_nightly', 'car_requests_daily',
                    'private_daily', 'push_payouts_monthly', 'broker_stock_weekly', 'popia_scrub', 'photo_thumbs'],
    ],
];

/** A job's newest successful start, or null. */
function sdCronLastOk(string $job): ?int
{
    $q = Database::getInstance()->prepare("SELECT started_at FROM cron_runs WHERE job = ? AND status = 'ok' ORDER BY started_at DESC LIMIT 1");
    $q->execute([$job]);
    $at = $q->fetchColumn();
    return $at ? (int) strtotime((string) $at) : null;
}

/** Whether a press of the button should run this job now. */
function sdCronJobDue(string $job, ?int $lastOk, ?int $now = null): bool
{
    $now ??= time();
    // The Monday email to brokers: Mondays from 07:00, again on each press an hour apart (it never emails anyone twice a
    // week, and it waits while stock is still being imported).
    if ($job === 'broker_stock_weekly') {
        return date('N', $now) === '1' && (int) date('G', $now) >= 7 && ($lastOk === null || $now - $lastOk >= 55 * 60);
    }
    if ($lastOk === null) {
        return true;
    }
    $every = SD_CRON_JOBS[$job]['every'];
    return match (true) {
        $job === 'push_payouts_monthly' => $lastOk < strtotime(date('Y-m-01 00:00:00', $now)),
        $every < 1440                   => $now - $lastOk >= (int) ($every * 60 * 0.9),
        $every === 1440                 => $lastOk < strtotime('yesterday 19:00', $now),
        default                         => $now - $lastOk >= $every * 60 - 12 * 3600,   // weekly: from half a day early
    };
}

function sdCronGroupLock(string $group): string
{
    return 'sd_cron_group_' . $group;
}

/** The group's runner is at work. */
function sdCronGroupBusy(string $group): bool
{
    try {
        $s = Database::getInstance()->prepare('SELECT IS_FREE_LOCK(?)');
        $s->execute([sdCronGroupLock($group)]);
        return (string) $s->fetchColumn() === '0';
    } catch (Throwable) {
        return false;
    }
}

/**
 * Where a group stands today. 'due' still to run (or to run again), 'running' at work now, 'failed' last run failed or was
 * stopped (they're also due), 'done' finished today or not due. @return array{busy:bool, due:list<string>, running:list<string>, failed:list<string>, done:list<string>, last:?int}
 */
function sdCronGroupState(string $group): array
{
    $out = ['busy' => sdCronGroupBusy($group), 'due' => [], 'running' => [], 'failed' => [], 'done' => [], 'last' => null];
    $latest = Database::getInstance()->prepare("SELECT status FROM cron_runs WHERE job = ? AND status <> 'skipped' ORDER BY started_at DESC, id DESC LIMIT 1");
    foreach (SD_CRON_GROUPS[$group]['jobs'] as $job) {
        if (sdCronLockBusy($job)) {
            $out['running'][] = $job;
            continue;
        }
        $ok = sdCronLastOk($job);
        $out['last'] = max($out['last'] ?? 0, $ok ?? 0) ?: null;
        if (!sdCronJobDue($job, $ok)) {
            $out['done'][] = $job;
            continue;
        }
        $out['due'][] = $job;
        $latest->execute([$job]);
        if (in_array($latest->fetchColumn(), ['failed', 'running'], true)) {   // 'running' with a free lock: stopped part-way
            $out['failed'][] = $job;
        }
    }
    return $out;
}

/**
 * Superadmin presses a group's button (the page checks requireSuperadmin(), CSRF and step-up). Returns [ok, message, detach]:
 * when the server can't start a process of its own, detach is true and the page carries on with the work itself
 * (sdCronGroupDetached()). Audited as cron.run_group.
 */
function sdCronGroupStart(string $group, int $actorId): array
{
    if (!isset(SD_CRON_GROUPS[$group])) {
        return [false, 'Unknown jobs. Nothing was run.', false];
    }
    if (!sdCronReady()) {
        return [false, 'Run 0028 Scheduled jobs in Database updates first. Nothing was run.', false];
    }
    $label = SD_CRON_GROUPS[$group]['label'];
    $state = sdCronGroupState($group);
    if ($state['busy']) {
        return [false, "{$label}: already running. The results show here as each job finishes.", false];
    }
    $n = count($state['due']);
    if ($n === 0) {
        return [true, $state['running'] ? "{$label}: the last ones are still running." : "{$label}: nothing to run, everything is up to date.", false];
    }
    $spawned = sdCronSpawnScript('cron/run-group.php', [$group, '--run-now=' . $actorId], 'run-group.log');
    // A slow server can start it without a job recorded yet: the runner's lock says so.
    $spawned = $spawned || sdCronGroupBusy($group);
    writeAuditLog('cron.run_group', 'cron', 0, null, ['group' => $group, 'jobs' => $state['due'], 'how' => $spawned ? 'process' : 'detached'], $actorId);
    return [true, "{$label}: {$n} job" . ($n === 1 ? '' : 's') . ' started in the background. You can leave this page.', !$spawned];
}

/** The button when the server can't start a process: answer the browser, then run the group here. */
function sdCronGroupDetached(string $group, int $actorId, string $location): never
{
    sdRespondThenContinue($location);
    sdCronInBackground(true);
    sdCronGroupRun($group, $actorId, false);
    exit;
}

/**
 * Run a group's due jobs. Each gets its own process, up to 'lanes' at once; where processes can't be started
 * ($processes false, or no proc_open) they run here one after another. $actorId is null when started by a crontab line.
 * @return list<string> log lines
 */
function sdCronGroupRun(string $group, ?int $actorId, bool $processes = true): array
{
    $def = SD_CRON_GROUPS[$group] ?? null;
    if (!$def || !sdCronReady()) {
        return ['Unknown group, or 0028 hasn’t run. Nothing was run.'];
    }
    @set_time_limit(0);
    $pdo  = Database::getInstance();
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([sdCronGroupLock($group)]);
    if (!(int) $lock->fetchColumn()) {
        return ["{$def['label']}: already running, so this start was skipped."];
    }
    $lock->closeCursor();
    $php   = sdCronPhpBinary();
    $root  = realpath(__DIR__ . '/..') ?: dirname(__DIR__);
    $own   = $processes && $php !== null && function_exists('proc_open') && function_exists('proc_get_status');
    $queue = sdCronGroupState($group)['due'];
    $live  = [];
    $stamp = static fn(string $m): string => '[' . date('Y-m-d H:i:s') . '] ' . $m;
    $lines = [$stamp("{$def['label']}: " . count($queue) . ' to run.')];
    try {
        while ($queue || $live) {
            foreach ($live as $job => $proc) {
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    proc_close($proc);
                    unset($live[$job]);
                    $lines[] = $stamp(SD_CRON_JOBS[$job]['label'] . ($st['exitcode'] === 0 ? ': done' : ': did not finish (see its log on Scheduled jobs)'));
                }
            }
            while ($queue && count($live) < $def['lanes']) {
                $job = array_shift($queue);
                if (sdCronLockBusy($job) || !sdCronJobDue($job, sdCronLastOk($job))) {
                    continue;                               // started or finished some other way meanwhile
                }
                $proc = false;
                if ($own) {
                    $log   = ['file', sdCronLogPath(SD_CRON_JOBS[$job]['log']), 'a'];
                    $pipes = [];
                    $proc  = @proc_open(array_merge([$php, $root . '/' . SD_CRON_JOBS[$job]['script']], $actorId ? ['--run-now=' . $actorId] : []),
                        [['file', '/dev/null', 'r'], $log, $log], $pipes, $root);
                }
                if (is_resource($proc)) {
                    $live[$job] = $proc;
                } else {
                    [$status] = sdCronRun($job, $actorId ? 'manual' : 'cron', $actorId);
                    $lines[] = $stamp(SD_CRON_JOBS[$job]['label'] . ': ' . $status);
                }
            }
            if ($live) {
                sleep(2);
                $pdo->query('SELECT 1')->closeCursor();     // keeps the connection, and with it the group's lock
            }
        }
    } finally {
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([sdCronGroupLock($group)]);
        } catch (Throwable) {
            // the database went away, and the lock with it
        }
    }
    return $lines;
}

/**
 * For the admin dashboard: what still has to be run by hand today, and jobs that failed or were stopped. Empty while the
 * server's cron does its work. @return array{waiting:array<string,int>, broken:list<array{job:string, label:string, why:string}>}
 */
function sdCronToday(): array
{
    $out = ['waiting' => [], 'broken' => []];
    if (!sdCronReady()) {
        return $out;
    }
    $runs = sdCronRecentRuns(10);
    foreach (SD_CRON_GROUPS as $group => $def) {
        foreach ($def['jobs'] as $job) {
            $health = sdCronHealth($job, $runs[$job]);
            if ($health === 'failed' || $health === 'stopped') {
                $out['broken'][] = ['job' => $job, 'label' => SD_CRON_JOBS[$job]['label'],
                                    'why' => $health === 'failed' ? 'failed on its last run' : 'was stopped before it finished'];
            } elseif ($health === 'late' && !sdCronLockBusy($job) && sdCronJobDue($job, sdCronLastOk($job))) {
                $out['waiting'][$group] = ($out['waiting'][$group] ?? 0) + 1;
            }
        }
    }
    return $out;
}
