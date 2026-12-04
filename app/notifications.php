<?php
/**
 * SalesDesk — Notifications inbox.
 * T1 owns this file.
 *
 * Displays all notifications for the current user, paginated.
 * Marks all as read on page load via the API endpoint.
 * The bell link in layout-app.php points here.
 */
require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';

applyCachePolicy('auth');
requireLogin();

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 30;
$offset  = ($page - 1) * $perPage;

// Total count for pagination.
$total = (int) $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ?")
    ->execute([$userId]) ? $pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$userId}")->fetchColumn() : 0;

// Proper parameterised count.
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ?");
$countStmt->execute([$userId]);
$total = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));

// Fetch this page.
$notifStmt = $pdo->prepare("
    SELECT id, type, title, body, meta, is_read, read_at, created_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT ? OFFSET ?
");
$notifStmt->execute([$userId, $perPage, $offset]);
$notifications = $notifStmt->fetchAll();

// Render. (Strict CSP, Dec 2026: no inline styles or scripts; notifications.css / notifications.js.)
$pageTitle   = 'Notifications';
$pageStyles  = ['/assets/css/notifications.css'];
$pageScripts = ['/assets/js/notifications.js'];
require_once '../includes/ui.php';   // sdUiPager()

// Icon and colour per notification type (the colour is a class: .notif-ico--green / --blue / --red / --amber / --grey).
$notifLook = static fn (string $type): array => match ($type) {
    'new_lead'             => ['fa-user-plus', 'green'],
    'payout_paid'          => ['fa-circle-check', 'green'],
    'payout_scheduled'     => ['fa-clock', 'blue'],
    'payout_failed'        => ['fa-triangle-exclamation', 'red'],
    'lead_nudge'           => ['fa-bell', 'amber'],
    'lead_stale_flag'      => ['fa-flag', 'red'],
    'plan_limit'           => ['fa-hourglass-half', 'amber'],
    'network_announcement' => ['fa-bullhorn', 'blue'],
    default                => ['fa-circle-info', 'grey'],
};

ob_start();
?>

<div class="section-head">
  <h1 class="section-title">Notifications</h1>
  <?php if ($total > 0): ?>
  <span class="section-count"><?= $total ?></span>
  <?php endif; ?>
  <span class="notif-spacer"></span>
  <button class="btn btn-ghost btn-sm" id="markAllReadBtn" type="button">
    Mark all read
  </button>
</div>

<?php if (empty($notifications)): ?>
<div class="empty">
  <span class="empty-icon"><i class="fa-regular fa-bell"></i></span>
  You have no notifications yet.
</div>
<?php else: ?>

<div class="roster-wrap" id="notifList"<?= $page === 1 ? ' data-mark-read-on-load' : '' ?>>
  <?php foreach ($notifications as $n): ?>
  <?php
    $isUnread = !(bool) $n['is_read'];
    $meta     = $n['meta'] ? json_decode($n['meta'], true) : [];
    $age      = strtotime($n['created_at']);
    $ageLabel = match(true) {
      (time() - $age) < 3600   => 'Just now',
      (time() - $age) < 86400  => round((time() - $age) / 3600) . 'h ago',
      (time() - $age) < 604800 => round((time() - $age) / 86400) . 'd ago',
      default                   => date('d M Y', $age),
    };
    [$nIcon, $nTone] = $notifLook((string) $n['type']);
  ?>
  <div class="notif-row<?= $isUnread ? ' notif-unread' : '' ?>" data-id="<?= (int) $n['id'] ?>">
    <div class="notif-ico notif-ico--<?= $nTone ?>"><i class="fa-solid <?= $nIcon ?>" aria-hidden="true"></i></div>

    <div class="notif-body">
      <div class="notif-title"><?= htmlspecialchars($n['title']) ?></div>
      <?php if ($n['body']): ?>
      <div class="notif-text"><?= htmlspecialchars($n['body']) ?></div>
      <?php endif; ?>
      <?php /* 3b: notifications can carry a link (meta.link, same-site paths only) */
        $nLink = is_string($meta['link'] ?? null) && preg_match('#^/(?!/)[A-Za-z0-9/_\-.?=&%\#]*$#', $meta['link']) ? $meta['link'] : null;
        if ($nLink): ?>
      <a class="notif-link" href="<?= htmlspecialchars($nLink) ?>">Open <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
      <?php endif; ?>
    </div>

    <div class="notif-side">
      <div class="notif-age"><?= $ageLabel ?></div>
      <?php if ($isUnread): ?><span class="notif-dot" aria-label="Unread"></span><?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<?= sdUiPager($page, $totalPages, static fn (int $p): string => '/app/notifications' . ($p > 1 ? '?page=' . $p : '')) ?>
<?php endif; ?>

<?php
$pageContent = ob_get_clean();
require_once '../views/layout-app.php';
