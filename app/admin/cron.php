<?php
/**
 * SalesDesk — Admin: Scheduled jobs (0028). Route: /app/admin/cron
 *
 * Superadmins only. Shows each scheduled job (CRM alerts, billing, nudges, POPIA clean-up),
 * the exact crontab lines to set up on the server, when each job last ran and what it did,
 * and a warning when the server's cron seems to have stopped. "Run now" runs a job straight
 * away through the same runner as the server's cron (includes/cron.php), after a fresh
 * step-up code; it's audited as cron.run_now. The two buttons at the top run every stock job, or
 * every other job, that's due today (includes/cron_groups.php).
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once __DIR__ . '/../../includes/ui.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/cron_groups.php';   // with cron.php

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$pdo     = Database::getInstance();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $job = (string) ($_POST['job'] ?? '');
    sdRequireStepUp('/app/admin/cron', 'Confirm it’s you, then press Run now again. Nothing was run.');
    if (($_POST['action'] ?? '') === 'run_group' && isset(SD_CRON_GROUPS[(string) ($_POST['group'] ?? '')])) {
        $group = (string) $_POST['group'];
        [$ok, $msg, $detach] = sdCronGroupStart($group, $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        if ($detach) {
            sdCronGroupDetached($group, $adminId, '/app/admin/cron');
        }
        redirect('/app/admin/cron');
    }
    if (($_POST['action'] ?? '') === 'run' && isset(SD_CRON_JOBS[$job])) {
        $back = '/app/admin/cron?ran=' . urlencode($job) . '#job-' . $job;
        if (!empty(SD_CRON_JOBS[$job]['long'])) {
            // Long jobs outlast a web request (the host cuts it off after about a minute): start in the background.
            [$ok, $msg, $detach] = sdCronStartBackground($job, $adminId);
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
            if ($detach) {
                sdCronRunDetached($job, $adminId, $back);
            }
            redirect($back);
        }
        [$ok, $msg] = sdCronRunNow($job, $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($back);
    }
    $_SESSION['flash_error'] = 'Unknown job. Nothing was run.';
    redirect('/app/admin/cron');
}

$ready = sdCronReady();
$runs  = sdCronRecentRuns(10);
$ran   = (string) ($_GET['ran'] ?? '');

// What to paste into the hosting control panel. Paths come from where this copy of SalesDesk lives.
$root   = realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2);
$logDir = sdCronLogDir();
$phpBin = sdCronPhpBinary();
$logDirOk = @is_dir($logDir) && @is_writable($logDir);
$cmd    = static fn(array $j): string => ($phpBin ?? 'php') . ' ' . $root . '/' . $j['script'] . ' >> ' . $logDir . '/' . $j['log'] . ' 2>&1';

// A run marked running whose lock is free was stopped part-way (the host ended the process).
$busy = [];
foreach (array_keys(SD_CRON_JOBS) as $k) {
    $busy[$k] = $ready && isset($runs[$k][0]) && $runs[$k][0]['status'] === 'running' && sdCronLockBusy($k);
}
$groups  = $ready ? array_combine(array_keys(SD_CRON_GROUPS), array_map('sdCronGroupState', array_keys(SD_CRON_GROUPS))) : [];
$anyBusy = in_array(true, $busy, true) || in_array(true, array_column($groups, 'busy'), true);
$jobNames = static fn(array $keys): string => implode(', ', array_map(static fn($k) => preg_replace('/ \(.*$/', '', SD_CRON_JOBS[$k]['label']), $keys));
// The newest run the server's own cron started, of any job.
$lastCronAt = $ready ? $pdo->query("SELECT MAX(started_at) FROM cron_runs WHERE trigger_type = 'cron'")->fetchColumn() : null;
$cronDead   = $ready && (!$lastCronAt || strtotime((string) $lastCronAt) < time() - 3 * 3600);

// Westvaal: how far the stock copy has got, shown while its job runs (and after a run that stopped early).
$wvStatus = null;
if (is_file(__DIR__ . '/../../includes/westvaal.php')) {
    require_once __DIR__ . '/../../includes/westvaal.php';
    $wvStatus = sdWestvaalStatus();
}

$fmtWhen = static function (?string $at): string {
    if (!$at) {
        return '—';
    }
    $mins = (int) floor((time() - strtotime($at)) / 60);
    $ago  = match (true) {
        $mins < 1    => 'just now',
        $mins < 60   => $mins . ' min ago',
        $mins < 1440 => intdiv($mins, 60) . ' h ago',
        default      => intdiv($mins, 1440) . ' d ago',
    };
    return date('D j M, H:i', strtotime($at)) . ' (' . $ago . ')';
};
$fmtTook = static fn($s): string => $s === null ? '—' : ((int) $s < 60 ? (int) $s . ' s' : intdiv((int) $s, 60) . ' min ' . ((int) $s % 60) . ' s');
$statusLabel = static function (array $r, bool $busyNow): array {
    if ($r['status'] === 'running' && (!$busyNow || strtotime((string) $r['started_at']) < time() - 3600)) {
        return ['Stopped before finishing', 'cj-status--failed'];
    }
    return match ($r['status']) {
        'ok'      => ['Done', 'cj-status--ok'],
        'failed'  => ['Failed', 'cj-status--failed'],
        'skipped' => ['Skipped (already running)', 'cj-status--muted'],
        default   => ['Running…', 'cj-status--running'],
    };
};
$healthText = [
    'ok'     => ['Running on schedule', 'cj-health--ok'],
    'manual' => ['Run by hand', 'cj-health--ok'],
    'late'   => ['Not running on schedule', 'cj-health--late'],
    'stopped' => ['Stopped before finishing', 'cj-health--failed'],
    'failed' => ['Last run failed', 'cj-health--failed'],
    'never'  => ['Never run', 'cj-health--late'],
];

$pageTitle  = 'Scheduled jobs | Admin';
$pageStyles = ['/assets/css/admin.css', '/assets/css/cron.css'];
$pageScripts = $anyBusy ? ['/assets/js/cron.js'] : [];
ob_start();
?>
<div class="adm-detail-head">
  <h1 class="ui-title">Scheduled jobs</h1>
</div>

<p class="adm-muted adm-gap">
  These jobs run by themselves on the server’s schedule (its cron). This page shows whether they’re running, what they
  did, and lets you run one straight away.
</p>

<?php if (!$ready): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Run <strong>0028 Scheduled jobs</strong> in <a href="/app/admin/migrations">Database updates</a> so this page can
  record each run. Until then the jobs still run; they just aren’t shown here.</div></div>
<?php endif; ?>

<?php if ($ready): ?>
<section class="card card-body adm-gap" id="today">
  <h2 class="ui-card__title">Run today’s jobs</h2>
  <?php if ($cronDead): ?>
  <p class="cj-warn">
    The server <?= $lastCronAt ? 'last started a job by itself on ' . htmlspecialchars(date('D j M, H:i', strtotime((string) $lastCronAt))) : 'has never started a job by itself' ?>.
    Until that’s fixed, press both buttons once a day, stock first.
  </p>
  <?php endif; ?>
  <div class="cj-groups">
  <?php $primaryUsed = false;
  foreach (SD_CRON_GROUPS as $gKey => $g): $gs = $groups[$gKey]; $gDue = count($gs['due']); $gAll = count($g['jobs']); ?>
    <div class="cj-group"<?= $gs['busy'] ? ' data-cj-running="1"' : '' ?>>
      <h3 class="cj-group__title"><?= htmlspecialchars($g['label']) ?></h3>
      <p class="cj-group__text"><?= htmlspecialchars($g['what']) ?> <?= htmlspecialchars($g['time']) ?></p>
      <p class="cj-group__state">
        <?php if ($gs['busy']): ?>
        <span class="cj-status cj-status--running"><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> <?= count($gs['done']) ?> of <?= $gAll ?> done</span>
        <?php if ($gs['running']): ?><span class="adm-sub">Now: <?= htmlspecialchars($jobNames($gs['running'])) ?></span><?php endif; ?>
        <?php elseif ($gDue === 0 && !$gs['running']): ?>
        <span class="cj-status cj-status--ok"><i class="fa-solid fa-check" aria-hidden="true"></i> Up to date</span>
        <?php else: ?>
        <span class="cj-status"><?= $gDue ?> of <?= $gAll ?> to run</span>
        <?php if ($gs['running']): ?><span class="adm-sub">Now: <?= htmlspecialchars($jobNames($gs['running'])) ?></span><?php endif; ?>
        <?php endif; ?>
        <?php if ($gs['last']): ?><span class="adm-sub">Last finished run <?= htmlspecialchars($fmtWhen(date('Y-m-d H:i:s', $gs['last']))) ?></span><?php endif; ?>
      </p>
      <?php if ($gs['failed']): ?>
      <p class="cj-group__failed">Didn’t finish last time: <?php foreach ($gs['failed'] as $i => $fj): ?><?= $i ? ', ' : '' ?><a href="#job-<?= htmlspecialchars($fj) ?>"><?= htmlspecialchars($jobNames([$fj])) ?></a><?php endforeach; ?>.</p>
      <?php endif; ?>
      <?php if (!$gs['busy']): $primary = $gDue > 0 && !$primaryUsed; $primaryUsed = $primaryUsed || $primary; ?>
      <form method="POST">
        <?= csrf_hidden_field() ?>
        <input type="hidden" name="action" value="run_group">
        <input type="hidden" name="group" value="<?= htmlspecialchars($gKey) ?>">
        <?= sdUiButton($gKey === 'stock' ? 'Run stock jobs' : 'Run everything else', null, $primary ? 'primary' : 'secondary', 'fa-solid fa-play',
              ['type' => 'submit'] + ($gDue === 0 ? ['disabled' => true] : [])) ?>
      </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php foreach (SD_CRON_JOBS as $key => $job):
  $jobRuns = $runs[$key];
  $health  = $ready ? sdCronHealth($key, $jobRuns) : null;
  $last    = $jobRuns[0] ?? null; ?>
<section class="card card-body cj-job adm-gap" id="job-<?= htmlspecialchars($key) ?>"<?= $busy[$key] ? ' data-cj-running="1"' : '' ?>>
  <div class="cj-job__head">
    <div>
      <h2 class="adm-h2 cj-job__title"><?= htmlspecialchars($job['label']) ?></h2>
      <p class="adm-muted cj-job__what"><?= htmlspecialchars($job['what']) ?></p>
      <p class="adm-sub"><i class="fa-regular fa-clock" aria-hidden="true"></i> <?= htmlspecialchars($job['when']) ?>
        <?php if ($last): ?> · last run <?= htmlspecialchars($fmtWhen($last['started_at'])) ?><?php endif; ?></p>
    </div>
    <div class="cj-job__side">
      <?php if ($health): [$hText, $hClass] = $healthText[$health]; ?>
      <span class="cj-health <?= $hClass ?>"><?= htmlspecialchars($hText) ?></span>
      <?php endif; ?>
      <?php if ($busy[$key]): ?>
      <span class="cj-status cj-status--running"><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Running now</span>
      <?php else: ?>
      <form method="POST">
        <?= csrf_hidden_field() ?>
        <input type="hidden" name="action" value="run">
        <input type="hidden" name="job" value="<?= htmlspecialchars($key) ?>">
        <button class="ui-btn ui-btn--ghost" type="submit"><i class="fa-solid fa-play" aria-hidden="true"></i> Run now</button>
      </form>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($busy[$key]): ?>
  <p class="cj-note">
    Running in the background since <?= htmlspecialchars(date('H:i', strtotime((string) $last['started_at']))) ?>.
    You can leave this page; it updates itself every 20 seconds while you’re here.
    <?php if ($key === 'westvaal_nightly' && $wvStatus && $wvStatus['ready'] && $wvStatus['cars'] > 0): ?>
    So far <?= (int) $wvStatus['placed'] ?> of <?= (int) $wvStatus['cars'] ?> Westvaal cars have been read.
    <?php endif; ?>
  </p>
  <?php elseif ($key === 'westvaal_nightly' && $wvStatus && $wvStatus['ready'] && $wvStatus['waiting'] > 0 && $last): ?>
  <p class="cj-note">
    <?= (int) $wvStatus['placed'] ?> of <?= (int) $wvStatus['cars'] ?> Westvaal cars have been read so far. The next run
    carries on with the other <?= (int) $wvStatus['waiting'] ?>.
  </p>
  <?php endif; ?>

  <?php if ($health === 'stopped'): ?>
  <p class="cj-warn">
    The last run started but never finished: the server ended it part-way. Press Run now and see whether it finishes. If
    it keeps happening, ask your host how long a background job may run and how much memory it may use.
  </p>
  <?php endif; ?>
  <?php if ($health === 'late' || $health === 'never'): ?>
  <p class="cj-warn">
    The server’s cron hasn’t started this job <?= $health === 'never' ? 'yet' : 'recently' ?>. Check that its line is set up
    in your hosting control panel (see “Server set-up” below).
  </p>
  <?php endif; ?>

  <?php if ($jobRuns): ?>
  <div class="ui-table-wrap">
    <table class="ui-table cj-runs">
      <thead><tr><th>Started</th><th>How</th><th>Result</th><th>Took</th><th>Log</th></tr></thead>
      <tbody>
      <?php foreach ($jobRuns as $i => $r): [$sText, $sClass] = $statusLabel($r, $i === 0 && $busy[$key]); ?>
      <tr>
        <td class="adm-sub"><?= htmlspecialchars($fmtWhen($r['started_at'])) ?></td>
        <td class="adm-sub"><?= $r['trigger_type'] === 'manual' ? 'Run now · ' . htmlspecialchars((string) ($r['by_email'] ?? 'superadmin')) : 'Server cron' ?></td>
        <td><span class="cj-status <?= $sClass ?>"><?= htmlspecialchars($sText) ?></span></td>
        <td class="adm-mono"><?= htmlspecialchars($fmtTook($r['finished_at'] ? $r['seconds'] : null)) ?></td>
        <td>
          <?php if ($r['output'] !== null && $r['output'] !== ''): ?>
          <details class="cj-log"<?= ($i === 0 && $ran === $key) ? ' open' : '' ?>>
            <summary>Show</summary>
            <pre><?= htmlspecialchars((string) $r['output']) ?></pre>
          </details>
          <?php else: ?><span class="adm-sub">—</span><?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php elseif ($ready): ?>
  <p class="adm-sub">No runs recorded yet.</p>
  <?php endif; ?>
</section>
<?php endforeach; ?>

<section class="card card-body cj-setup" id="setup">
  <h2 class="ui-card__title">Server set-up</h2>
  <p class="adm-muted">
    In your hosting control panel (on cPanel: <strong>Cron Jobs</strong>), add one cron job per line below: pick the
    schedule, then paste the command exactly as shown. The paths are where this copy of SalesDesk lives on the server.
  </p>
  <ul class="cj-checks">
    <li>
      <?php if ($phpBin): ?>
      <strong>PHP:</strong> the commands start with <code><?= htmlspecialchars($phpBin) ?></code>, the PHP
      <?= htmlspecialchars(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) ?> that runs this site. Keep that full path:
      a plain <code>php</code> in a cron job is often an older PHP that can’t run SalesDesk, and then the job never starts.
      <?php else: ?>
      <strong>PHP:</strong> this page couldn’t find the server’s command-line PHP. Replace <code>php</code> with the
      full path your host gives for PHP <?= htmlspecialchars(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) ?>
      (on cPanel often <code>/opt/cpanel/ea-php<?= PHP_MAJOR_VERSION . PHP_MINOR_VERSION ?>/root/usr/bin/php</code>).
      <?php endif; ?>
    </li>
    <li>
      <strong>Log folder:</strong> <code><?= htmlspecialchars($logDir) ?></code>
      <?php if ($logDirOk): ?>is there and writable.<?php else: ?><span class="cj-bad">doesn’t exist or can’t be written to.</span>
      Create it in File Manager (next to the site’s folder, not inside it). Without it the cron job can’t start at all.<?php endif; ?>
    </li>
    <li>
      <strong>Times</strong> are the server’s clock, which is <?= htmlspecialchars(date('H:i')) ?> now
      (<?= htmlspecialchars(date_default_timezone_get()) ?>). If that isn’t South African time, the jobs still run, just at
      a different hour.
    </li>
  </ul>
  <div class="ui-table-wrap">
    <table class="ui-table cj-setup__table">
      <thead><tr><th>Job</th><th>Schedule</th><th>Command</th></tr></thead>
      <tbody>
      <?php foreach (SD_CRON_JOBS as $job): ?>
      <tr>
        <td><?= htmlspecialchars($job['label']) ?><div class="adm-sub"><?= htmlspecialchars($job['when']) ?></div></td>
        <td class="adm-mono cj-nowrap"><?= htmlspecialchars($job['cron']) ?></td>
        <td><code class="cj-code"><?= htmlspecialchars($cmd($job)) ?></code></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="adm-muted">Or, as a whole crontab:</p>
  <pre class="cj-crontab"><?php foreach (SD_CRON_JOBS as $job): ?><?= htmlspecialchars($job['cron'] . ' ' . $cmd($job)) . "\n" ?><?php endforeach; ?></pre>
</section>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
