<?php
/**
 * SalesDesk — Admin: Scheduled jobs (0028). Route: /app/admin/cron
 *
 * Superadmins only. Shows each scheduled job (CRM alerts, billing, nudges, POPIA clean-up),
 * the exact crontab lines to set up on the server, when each job last ran and what it did,
 * and a warning when the server's cron seems to have stopped. "Run now" runs a job straight
 * away through the same runner as the server's cron (includes/cron.php), after a fresh
 * step-up code; it's audited as cron.run_now.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once __DIR__ . '/../../includes/ui.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/cron.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $job = (string) ($_POST['job'] ?? '');
    sdRequireStepUp('/app/admin/cron', 'Confirm it’s you, then press Run now again. Nothing was run.');
    if (($_POST['action'] ?? '') === 'run' && isset(SD_CRON_JOBS[$job])) {
        [$ok, $msg] = sdCronRunNow($job, $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/admin/cron?ran=' . urlencode($job) . '#job-' . $job);
    }
    $_SESSION['flash_error'] = 'Unknown job. Nothing was run.';
    redirect('/app/admin/cron');
}

$ready = sdCronReady();
$runs  = sdCronRecentRuns(10);
$ran   = (string) ($_GET['ran'] ?? '');

// What to paste into the hosting control panel. Paths come from where this copy of SalesDesk lives.
$root   = realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2);
$logDir = dirname($root) . '/logs';
$cmd    = static fn(array $j): string => 'php ' . $root . '/' . $j['script'] . ' >> ' . $logDir . '/' . $j['log'] . ' 2>&1';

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
$statusLabel = static function (array $r): array {
    if ($r['status'] === 'running' && strtotime((string) $r['started_at']) < time() - 3600) {
        return ['Didn’t finish', 'cj-status--failed'];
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
    'late'   => ['Not running on schedule', 'cj-health--late'],
    'failed' => ['Last run failed', 'cj-health--failed'],
    'never'  => ['Never run', 'cj-health--late'],
];

$pageTitle  = 'Scheduled jobs | Admin';
$pageStyles = ['/assets/css/admin.css', '/assets/css/cron.css'];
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

<?php foreach (SD_CRON_JOBS as $key => $job):
  $jobRuns = $runs[$key];
  $health  = $ready ? sdCronHealth($key, $jobRuns) : null;
  $last    = $jobRuns[0] ?? null; ?>
<section class="card card-body cj-job adm-gap" id="job-<?= htmlspecialchars($key) ?>">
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
      <form method="POST">
        <?= csrf_hidden_field() ?>
        <input type="hidden" name="action" value="run">
        <input type="hidden" name="job" value="<?= htmlspecialchars($key) ?>">
        <button class="ui-btn ui-btn--ghost" type="submit"><i class="fa-solid fa-play" aria-hidden="true"></i> Run now</button>
      </form>
    </div>
  </div>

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
      <?php foreach ($jobRuns as $i => $r): [$sText, $sClass] = $statusLabel($r); ?>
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
    schedule, then paste the command. The paths are where this copy of SalesDesk lives on the server. If your host’s
    PHP isn’t found as <code>php</code>, use the full path it gives (often <code>/usr/local/bin/php</code>), and make
    sure the <code><?= htmlspecialchars($logDir) ?></code> folder exists, or change the log path.
  </p>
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
