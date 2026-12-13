<?php
/**
 * SalesDesk — Announcements for brokers, dealer principals and sales execs (0065, includes/announcements.php).
 * Route: /app/announcements
 *
 * Every announcement for the signed-in person's role from the last 6 months, newest first, in full. The banner at
 * the top of the portal and the notification both link here. POST action=dismiss closes a banner (the banner's ×)
 * and goes back to the page it was on.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/csrf.php';
require_once '../includes/ui.php';
require_once '../includes/announcements.php';

applyCachePolicy('auth');
requireLogin();

$userId = (int) $_SESSION['user_id'];
$role   = (string) ($_SESSION['user_role'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    if (($_POST['action'] ?? '') === 'dismiss') {
        sdAnnDismiss($userId, (int) ($_POST['id'] ?? 0));
    }
    $back = (string) ($_POST['back'] ?? '');
    redirect(preg_match('#^/app/(?!/)[A-Za-z0-9/_\-.?=&%]*$#', $back) ? $back : '/app/announcements');
}

if ($role === 'admin') {
    redirect('/app/admin/comms-announcements');
}

$list = sdAnnForRole($role);
$e    = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

ob_start();
?>
<?= sdUiPageHeader('*Announcements*', 'News from the SalesDesk team.') ?>

<?php if (!$list): ?>
<?= sdUiEmpty('No announcements yet', 'When the SalesDesk team has news for you, it shows here and at the top of your portal.', [], 'fa-solid fa-bullhorn') ?>
<?php else: ?>
<div class="ann-list">
  <?php foreach ($list as $a): $imp = $a['tone'] === 'important'; ?>
  <article class="ui-card ann-item<?= $imp ? ' ann-item--important' : '' ?>" id="a<?= (int) $a['id'] ?>" aria-labelledby="a<?= (int) $a['id'] ?>T">
    <p class="ann-item__meta">
      <?= $imp ? sdUiPill('important', 'Important', 'amber') : '' ?>
      <span><?= $e(date('j M Y', strtotime((string) $a['published_at']))) ?></span>
    </p>
    <h2 class="ann-item__title" id="a<?= (int) $a['id'] ?>T"><?= $e($a['title']) ?></h2>
    <div class="ann-item__body">
      <?php foreach (preg_split("/\n\s*\n/", trim((string) $a['body'])) ?: [] as $p): if (trim($p) === '') { continue; } ?>
      <p><?= nl2br($e(trim($p)), false) ?></p>
      <?php endforeach; ?>
    </div>
    <?php if ($a['link_url'] && sdAnnLinkOk((string) $a['link_url'])): $ext = !str_starts_with((string) $a['link_url'], '/'); ?>
    <?= sdUiButton((string) $a['link_label'], (string) $a['link_url'], 'secondary', $ext ? 'fa-solid fa-arrow-up-right-from-square' : 'fa-solid fa-arrow-right', $ext ? ['target' => '_blank', 'rel' => 'noopener'] : []) ?>
    <?php endif; ?>
  </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Announcements';
require_once '../views/layout-app.php';
