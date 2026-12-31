<?php
/**
 * SalesDesk — runs a group of scheduled jobs that are due (docs/decisions/scheduled-jobs.md). Command line only.
 *
 *   php cron/run-group.php stock      every dealer group's stock job not done since 19:00 last night, up to 3 at a time
 *   php cron/run-group.php other      every other job that's due, one after another
 *
 * Started by the two buttons on Admin → Scheduled jobs (with --run-now=<user id>). The work is in
 * includes/cron_groups.php. A second start while the first is busy does nothing.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron_groups.php';

if (!sdCronIsCommandLine()) {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
error_reporting(E_ALL);

$group   = '';
$actorId = null;
foreach (array_slice((array) ($_SERVER['argv'] ?? []), 1) as $arg) {
    if (isset(SD_CRON_GROUPS[(string) $arg])) {
        $group = (string) $arg;
    } elseif (preg_match('/^--run-now=([1-9]\d{0,9})$/', (string) $arg, $m)) {
        $actorId = (int) $m[1];
        sdCronInBackground(true);
    }
}
foreach (sdCronGroupRun($group, $actorId) as $line) {
    echo $line, PHP_EOL;
}
