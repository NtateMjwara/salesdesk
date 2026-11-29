<?php
/**
 * SalesDesk — Admin: Audit Trail
 * T1 owns this file.
 *
 * Read-only paginated view of audit_logs.
 * Filters: entity_type, actor, date range.
 * Shows before → after JSON diff for dispute resolution.
 *
 * No write actions — audit_logs is append-only by architecture rule.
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

// ── Filters ───────────────────────────────────────────────────
$entityType = $_GET['entity'] ?? '';
$search     = trim($_GET['q'] ?? '');
$isDate     = static fn($v): bool => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1;
$dateFrom   = $isDate($_GET['from'] ?? null) ? $_GET['from'] : '';
$dateTo     = $isDate($_GET['to'] ?? null) ? $_GET['to'] : '';
// UX phase 4: a "When" choice in the filter panel; from / to in the URL still work.
$ranges     = ['' => 'Any time', 'today' => 'Today', '7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days'];
$range      = array_key_exists((string) ($_GET['range'] ?? ''), $ranges) ? (string) ($_GET['range'] ?? '') : '';
if ($range !== '' && $dateFrom === '') {
    $dateFrom = $range === 'today' ? date('Y-m-d') : date('Y-m-d', strtotime('-' . (int) $range . ' days'));
}
$entityType = is_string($entityType) ? $entityType : '';
$search     = mb_substr($search, 0, 120);
$page       = max(1, (int) ($_GET['page'] ?? 1));
$perPage    = 50;
$offset     = ($page - 1) * $perPage;

$where  = ['1=1'];
$params = [];

if ($entityType) {
    $where[]  = 'al.entity_type = ?';
    $params[] = $entityType;
}
if ($search) {
    // Search by actor email or action name.
    $where[]  = '(u.email LIKE ? OR al.action LIKE ?)';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
if ($dateFrom) {
    $where[]  = 'al.created_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
}
if ($dateTo) {
    $where[]  = 'al.created_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
}

$whereClause = implode(' AND ', $where);

// Total count for pagination.
$countParams = $params;
$countStmt   = $pdo->prepare("
    SELECT COUNT(*) FROM audit_logs al
    LEFT JOIN users u ON u.id = al.actor_id
    WHERE {$whereClause}
");
$countStmt->execute($countParams);
$totalRows  = (int) $countStmt->fetchColumn();
$totalPages = (int) ceil($totalRows / $perPage);

// Fetch page.
$rowParams   = array_merge($params, [$perPage, $offset]);
$rowsStmt    = $pdo->prepare("
    SELECT
        al.id,
        al.action,
        al.entity_type,
        al.entity_id,
        al.before_data,
        al.after_data,
        al.ip_address,
        al.created_at,
        u.email    AS actor_email,
        u.role     AS actor_role
    FROM audit_logs al
    LEFT JOIN users u ON u.id = al.actor_id
    WHERE {$whereClause}
    ORDER BY al.created_at DESC
    LIMIT ? OFFSET ?
");
$rowsStmt->execute($rowParams);
$logs = $rowsStmt->fetchAll();

// Distinct entity types for filter dropdown.
$entityTypes = $pdo->query("SELECT DISTINCT entity_type FROM audit_logs ORDER BY entity_type")->fetchAll(PDO::FETCH_COLUMN);

// ── Render ────────────────────────────────────────────────────
require_once __DIR__ . '/../../includes/ui.php';
$pretty = static fn(?string $json): string => $json
    ? (string) json_encode(json_decode($json), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    : '(none)';
$filterParams = ['q' => $search, 'entity' => $entityType, 'range' => $range, 'from' => $isDate($_GET['from'] ?? null) ? $_GET['from'] : '', 'to' => $dateTo];
ob_start();
?>
<?= sdUiPageHeader('Audit *trail*', 'Append-only: nothing here can be changed or deleted. The POPIA clean-up only replaces buyer notes in old lead entries with “[removed]”. This is the record for settling disputes.') ?>

<?= sdUiFilterBar([
    'action' => '/app/admin/audit',
    'params' => $filterParams,
    'search' => ['name' => 'q', 'placeholder' => 'Action or email, e.g. commission.approved'],
    'fields' => [
        ['name' => 'entity', 'label' => 'Type', 'options' => ['' => 'All types'] + array_combine($entityTypes, $entityTypes)],
        ['name' => 'range', 'label' => 'When', 'options' => $ranges],
    ],
    'keep'   => ['from', 'to'],
    'count'  => $totalRows,
    'noun'   => ['entry', 'entries'],
]) ?>

<?php if (empty($logs)): ?>
<?= ($search || $entityType || $dateFrom || $dateTo)
    ? sdUiEmpty('Nothing matches these filters.', '', [['Clear filters', '/app/admin/audit']], 'fa-solid fa-shield-halved', 'no-results')
    : sdUiEmpty('No activity yet.', 'Every change an admin or user makes is recorded here.', [], 'fa-solid fa-shield-halved') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table adm-audit">
    <thead>
      <tr><th>Action</th><th>When</th><th>Who</th><th>Record</th><th>IP</th><th>Change</th></tr>
    </thead>
    <tbody>
    <?php foreach ($logs as $log): $hasData = $log['before_data'] || $log['after_data']; ?>
    <tr>
      <td class="is-primary"><code class="adm-code"><?= htmlspecialchars($log['action']) ?></code></td>
      <td data-label="When"><?= date('j M Y, H:i:s', strtotime($log['created_at'])) ?></td>
      <td data-label="Who">
        <?php if ($log['actor_email']): ?>
        <span class="adm-stack"><span><?= htmlspecialchars($log['actor_email']) ?></span><span class="adm-sub"><?= htmlspecialchars($log['actor_role'] ?? '') ?></span></span>
        <?php else: ?><span class="adm-sub">System</span><?php endif; ?>
      </td>
      <td data-label="Record"><?= htmlspecialchars($log['entity_type']) ?> #<?= (int) $log['entity_id'] ?></td>
      <td data-label="IP"><?= htmlspecialchars($log['ip_address'] ?? '—') ?></td>
      <td data-label="Change">
        <?php if ($hasData): ?>
        <details class="adm-diff">
          <summary class="ui-btn ui-btn--ghost">View</summary>
          <div class="adm-diff__body">
            <div><p class="adm-diff__k">Before</p><pre><?= htmlspecialchars($pretty($log['before_data'])) ?></pre></div>
            <div><p class="adm-diff__k">After</p><pre><?= htmlspecialchars($pretty($log['after_data'])) ?></pre></div>
          </div>
        </details>
        <?php else: ?>—<?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?= sdUiPager($page, max(1, $totalPages), static fn(int $p): string => '/app/admin/audit?' . http_build_query(array_filter($filterParams + ['page' => $p > 1 ? $p : '']))) ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Audit trail | Admin';
$pageStyles  = ['/assets/css/admin.css'];
require_once '../../views/layout-app.php';
