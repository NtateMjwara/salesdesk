<?php
/**
 * SalesDesk — Admin: Dashboard
 *
 * Landing page for the admin role. Read-only overview that surfaces
 * everything else in the admin area needs attention on:
 *   - Platform-wide user / dealer / listing / lead counts
 *   - CIPC verifications awaiting review        → users.php?tab=verifications
 *   - Commissions awaiting approval + failed EFTs → payouts.php
 *   - Latest audit trail entries                 → audit.php
 *   - Most recent leads across the platform
 *
 * No write actions live here — every number links through to the
 * page that owns the underlying action, same pattern as the rest
 * of /app/admin/*.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/response.php';

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/superadmin.php';
requireSuperadmin();   // 0014: platform-wide page — superadmins only

$pdo = Database::getInstance();

// ── Users ─────────────────────────────────────────────────────
$userStats = $pdo->query("
    SELECT
        COUNT(*)                    AS total,
        SUM(role = 'broker')        AS brokers,
        SUM(role = 'dealer')        AS dealers,
        SUM(role = 'sales_exec')    AS sales_execs,
        SUM(status = 'pending')     AS pending,
        SUM(status = 'suspended')   AS suspended
    FROM users
")->fetch();

// ── CIPC verifications ──────────────────────────────────────────
$pendingDealerVerifications = (int) $pdo->query(
    "SELECT COUNT(*) FROM dealers WHERE verification_status = 'pending'"
)->fetchColumn();
$pendingOrgVerifications = (int) $pdo->query(   // 0020: business orgs verify through their dealership
    "SELECT COUNT(*) FROM organizations o WHERE o.verification_status = 'pending'" . sdLegacyOrgSql('o')
)->fetchColumn();
$pendingVerificationsTotal = $pendingDealerVerifications + $pendingOrgVerifications;

// ── Listings ──────────────────────────────────────────────────
$carStats = $pdo->query("
    SELECT
        COUNT(*)                 AS total,
        SUM(status = 'active')   AS active,
        SUM(status = 'paused')   AS paused,
        SUM(status = 'sold')     AS sold
    FROM cars
")->fetch();

// ── Leads ─────────────────────────────────────────────────────
$leadStats = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY))  AS last_7d,
        SUM(status = 'new')                                 AS new_count,
        SUM(status = 'closed')                               AS closed_count
    FROM leads
")->fetch();

// ── Commissions & payouts ────────────────────────────────────
$commTotals = $pdo->query("
    SELECT
        SUM(CASE WHEN status = 'pending'   THEN net_amount ELSE 0 END) AS pending_value,
        COUNT(CASE WHEN status = 'pending' THEN 1 END)                 AS pending_count,
        SUM(CASE WHEN status = 'paid' AND paid_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                 THEN net_amount ELSE 0 END)                            AS paid_30d_value
    FROM commissions
")->fetch();

$failedPayouts = (int) $pdo->query(
    "SELECT COUNT(*) FROM payouts WHERE status = 'failed'"
)->fetchColumn();

// ── Recent audit trail (last 8) ────────────────────────────────
$recentAudit = $pdo->query("
    SELECT al.action, al.entity_type, al.entity_id, al.created_at, u.email AS actor_email
    FROM audit_logs al
    LEFT JOIN users u ON u.id = al.actor_id
    ORDER BY al.created_at DESC
    LIMIT 8
")->fetchAll();

// ── Recent leads (last 6) ───────────────────────────────────────
$recentLeads = $pdo->query("
    SELECT
        l.uuid, l.buyer_name, l.status, l.created_at,
        cars.make, cars.model, cars.year,
        d.company_name AS dealer_name
    FROM leads l
    JOIN cars cars ON cars.id = l.car_id
    JOIN dealers d ON d.id   = l.dealer_id
    ORDER BY l.created_at DESC
    LIMIT 6
")->fetchAll();

// ── Render ────────────────────────────────────────────────────
require_once __DIR__ . '/../../includes/ui.php';
$pendingCount = (int) ($commTotals['pending_count'] ?? 0);
// Scheduled jobs: what still has to be run by hand today (when the server's cron isn't starting them), and any that failed.
$jobsToday = ['waiting' => [], 'broken' => []];
if (isSuperadmin()) {
    require_once __DIR__ . '/../../includes/cron_groups.php';
    try { $jobsToday = sdCronToday(); } catch (Throwable $e) { error_log('[SalesDesk dashboard jobs] ' . $e->getMessage()); }
}
ob_start();
?>
<?= sdUiPageHeader('Dashboard', date('l, j F Y')) ?>

<?php if ($pendingVerificationsTotal > 0 || $failedPayouts > 0 || $jobsToday['waiting'] || $jobsToday['broken']): ?>
<h2 class="ui-section-title">Needs you</h2>
<div class="adm-list adm-gap">
  <?php if ($pendingVerificationsTotal > 0): ?>
  <?= sdUiRow(['href' => '/app/admin/users?tab=verifications', 'icon' => 'fa-solid fa-file-shield', 'tone' => 'amber',
        'title' => $pendingVerificationsTotal . ' CIPC verification' . ($pendingVerificationsTotal !== 1 ? 's' : '') . ' to review',
        'sub' => $pendingDealerVerifications . ' dealership' . ($pendingDealerVerifications === 1 ? '' : 's') . ' · ' . $pendingOrgVerifications . ' organisation' . ($pendingOrgVerifications === 1 ? '' : 's')]) ?>
  <?php endif; ?>
  <?php if ($failedPayouts > 0): ?>
  <?= sdUiRow(['href' => '/app/admin/payouts', 'icon' => 'fa-solid fa-triangle-exclamation', 'tone' => 'red',
        'title' => $failedPayouts . ' payout' . ($failedPayouts !== 1 ? 's' : '') . ' failed', 'sub' => 'Check the bank details and retry']) ?>
  <?php endif; ?>
  <?php if ($jobsToday['waiting']): ?>
  <?= sdUiRow(['href' => '/app/admin/cron#today', 'icon' => 'fa-solid fa-play', 'tone' => 'amber', 'title' => 'Run today’s jobs',
        'sub' => implode(' · ', array_map(static fn($g, $n) => SD_CRON_GROUPS[$g]['label'] . ': ' . $n . ' to run', array_keys($jobsToday['waiting']), $jobsToday['waiting']))]) ?>
  <?php endif; ?>
  <?php if ($jobsToday['broken']): $jobN = count($jobsToday['broken']); $jobB = $jobsToday['broken'][0]; ?>
  <?= sdUiRow(['href' => '/app/admin/cron#job-' . $jobB['job'], 'icon' => 'fa-solid fa-triangle-exclamation', 'tone' => 'red',
        'title' => $jobN . ' scheduled job' . ($jobN !== 1 ? 's' : '') . ' didn’t finish',
        'sub' => $jobB['label'] . ' ' . $jobB['why'] . ($jobN > 1 ? ', and ' . ($jobN - 1) . ' more' : '')]) ?>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="ui-stats">
  <?= sdUiStat(number_format((int) $userStats['total']), 'Users', (int) $userStats['brokers'] . ' brokers · ' . (int) $userStats['dealers'] . ' dealers', '/app/admin/users') ?>
  <?= sdUiStat(number_format((int) $carStats['active']), 'Active listings', number_format((int) $carStats['total']) . ' in total') ?>
  <?= sdUiStat(number_format((int) $leadStats['total']), 'Leads', (int) $leadStats['last_7d'] . ' this week') ?>
  <?= sdUiStat(formatZAR((float) ($commTotals['pending_value'] ?? 0)), 'Commission pending', $pendingCount . ' to approve', '/app/admin/payouts') ?>
</div>

<div class="adm-grid-cards">
  <?= sdUiCard('People', '<dl class="adm-facts">'
      . '<div><dt>Dealerships to verify</dt><dd>' . $pendingDealerVerifications . '</dd></div>'
      . '<div><dt>Organisations to verify</dt><dd>' . $pendingOrgVerifications . '</dd></div>'
      . '<div><dt>Suspended users</dt><dd>' . (int) $userStats['suspended'] . '</dd></div></dl>'
      . '<div class="adm-card-foot">' . sdUiButton('Manage users', '/app/admin/users', 'secondary') . '</div>') ?>
  <?= sdUiCard('Money', '<dl class="adm-facts">'
      . '<div><dt>Waiting for approval</dt><dd>' . $pendingCount . '</dd></div>'
      . '<div><dt>Paid in the last 30 days</dt><dd>' . sdUiE(formatZAR((float) ($commTotals['paid_30d_value'] ?? 0))) . '</dd></div>'
      . '<div><dt>Failed EFTs</dt><dd>' . $failedPayouts . '</dd></div></dl>'
      . '<div class="adm-card-foot">' . sdUiButton('Open payouts', '/app/admin/payouts', 'secondary') . '</div>') ?>
</div>

<div class="adm-grid-cards">
  <section>
    <h2 class="ui-section-title">Recent activity <a class="adm-more" href="/app/admin/audit">Full audit trail</a></h2>
    <?php if (empty($recentAudit)): ?>
    <?= sdUiEmpty('No activity yet.', 'Every change an admin or user makes shows up here.', [], 'fa-solid fa-clock-rotate-left') ?>
    <?php else: ?>
    <div class="adm-list">
      <?php foreach ($recentAudit as $log): ?>
      <?= sdUiRow(['icon' => 'fa-solid fa-shield-halved', 'title' => $log['action'],
            'sub' => $log['entity_type'] . ' #' . (int) $log['entity_id'],
            'meta' => [$log['actor_email'] ?: 'System', date('j M, H:i', strtotime($log['created_at']))]]) ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>
  <section>
    <h2 class="ui-section-title">Recent leads</h2>
    <?php if (empty($recentLeads)): ?>
    <?= sdUiEmpty('No leads yet.', 'Leads show up here as soon as a buyer enquires.', [], 'fa-regular fa-comments') ?>
    <?php else: ?>
    <div class="adm-list">
      <?php foreach ($recentLeads as $lead): ?>
      <?= sdUiRow(['initials' => strtoupper(mb_substr((string) $lead['buyer_name'], 0, 1)) ?: '?', 'title' => $lead['buyer_name'],
            'sub' => "{$lead['year']} {$lead['make']} {$lead['model']}", 'meta' => [$lead['dealer_name'], date('j M', strtotime($lead['created_at']))],
            'pill' => sdUiPill((string) $lead['status'])]) ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>
</div>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Dashboard | Admin';
$pageStyles  = ['/assets/css/admin.css'];
require_once '../../views/layout-app.php';
