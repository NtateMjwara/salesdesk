<?php
/**
 * SalesDesk — Notifications (the bell). Route: /app/notifications  (?view=unread, ?id=… opens one, ?page=…)
 *
 * Laid out like the Leads page (13 Dec 2026, Sfiso): the list on the left, the open notification beside it on desktop
 * and on its own screen on phones (Back returns to the list). A notification is read by opening it; opening the page
 * no longer marks everything read. The work is in includes/notifications.php.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/csrf.php';
require_once '../includes/ui.php';
require_once '../includes/notifications.php';

applyCachePolicy('auth');
requireLogin();

$userId = (int) $_SESSION['user_id'];
$self   = '/app/notifications';
$view   = isset(SD_NOTIF_VIEWS[$_GET['view'] ?? '']) ? (string) ($_GET['view'] ?? '') : '';
$page   = max(1, (int) ($_GET['page'] ?? 1));
$openId = max(0, (int) ($_GET['id'] ?? 0));

/** A link to this page that keeps the view and page unless told otherwise. */
$listUrl = static function (array $set = []) use ($self, $view, $page): string {
    $q = array_merge(['view' => $view, 'page' => $page > 1 ? $page : null], $set);
    $q = array_filter($q, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return $self . ($q ? '?' . http_build_query($q) : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $do = (string) ($_POST['do'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    if ($do === 'all_read') {
        $n = sdNotifMarkAllRead($userId);
        $_SESSION['flash_ok'] = $n ? 'All marked as read.' : 'Nothing unread.';
        redirect($listUrl(['id' => $openId ?: null]));
    }
    if ($do === 'unread' && $id > 0) {
        sdNotifSetRead($userId, $id, false);
        $_SESSION['flash_ok'] = 'Marked as unread.';
        redirect($listUrl(['id' => null]));
    }
    redirect($listUrl());
}

// Opening one marks it read (before the counts, so the list and the bell agree).
$open = $openId > 0 ? sdNotifGet($userId, $openId) : null;
if ($open && !(int) $open['is_read']) {
    sdNotifSetRead($userId, (int) $open['id'], true);
    $open['is_read'] = 1;
}

$counts = sdNotifCounts($userId);
$total  = $counts[$view];
$pages  = max(1, (int) ceil($total / SD_NOTIF_PER_PAGE));
$page   = min($page, $pages);
$rows   = sdNotifList($userId, $view, $page);
$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$seg = [];
foreach (SD_NOTIF_VIEWS as $k => $label) {
    $seg[$k] = ['label' => $label, 'href' => $listUrl(['view' => $k, 'page' => null, 'id' => null]), 'count' => $counts[$k], 'alert' => $k === 'unread' && $counts[$k] > 0];
}

ob_start();
?>
<div class="lead-screen<?= $open ? ' has-detail' : '' ?>">

  <section class="lead-screen__list" aria-label="Notifications">
    <?= sdUiPageHeader('*Notifications*',
        $counts['unread'] ? $counts['unread'] . ' unread. Open one to read it in full.' : ($counts[''] ? 'You’re all caught up. Open one to read it in full.' : 'Updates about your leads, cars, money and messages land here.'),
        $counts['unread'] ? sdUiPostButton('Mark all read', [CSRF_TOKEN_NAME => generateCSRFToken(), 'do' => 'all_read'], 'secondary', 'fa-solid fa-check', '', $listUrl(['id' => $openId ?: null])) : '') ?>
    <?php if ($counts['']): ?><?= sdUiSegmented($seg, $view, 'Notifications') ?><?php endif; ?>

    <?php if (!$rows): ?>
    <?= $view === 'unread'
        ? sdUiEmpty('Nothing unread', 'You’ve read every notification.', [['See all', $listUrl(['view' => null, 'page' => null])]], 'fa-solid fa-circle-check', 'done')
        : sdUiEmpty('No notifications yet', 'When something needs your attention, like a new lead, a payout or a message from SalesDesk, it shows up here.', [], 'fa-regular fa-bell') ?>
    <?php else: ?>
    <div class="ui-list notif-list">
      <?php foreach ($rows as $n):
        [$icon, $tone] = sdNotifLook((string) $n['type']);
        $unread = !(int) $n['is_read'];
        echo sdUiRow([
            'href'   => $listUrl(['id' => (int) $n['id']]),
            'icon'   => $icon,
            'tone'   => $unread ? $tone : 'grey',
            'title'  => (string) $n['title'],
            'sub'    => sdNotifExcerpt($n['body']),
            'meta'   => [sdNotifAge((string) $n['created_at'])],
            'pill'   => $unread ? sdUiPill('new', 'New', 'blue') : '',
            'muted'  => !$unread,
            'active' => $open && (int) $n['id'] === (int) $open['id'],
        ]);
      endforeach; ?>
    </div>
    <?= sdUiPager($page, $pages, static fn(int $p): string => $listUrl(['page' => $p > 1 ? $p : null, 'id' => null])) ?>
    <?php endif; ?>
    <?php if ($openId > 0 && !$open): ?>
    <p class="ui-field__help notif-missing">That notification wasn’t found. It may have been removed.</p>
    <?php endif; ?>
  </section>

  <?php if ($open):
    [$icon, $tone, $kind] = sdNotifLook((string) $open['type']);
    $link = sdNotifLink($open['meta']);
    $body = trim((string) $open['body']);
  ?>
  <section class="lead-screen__detail" aria-label="Notification">
    <article class="lead-detail notif-detail">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= $e($listUrl(['id' => null])) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Notifications</a>
        <div class="lead-detail__title-row">
          <span class="ui-row__lead<?= $tone !== '' ? ' ui-row__lead--' . $e($tone) : '' ?> notif-detail__ico"><i class="<?= $e($icon) ?>" aria-hidden="true"></i></span>
          <h2 class="lead-detail__name notif-detail__title"><?= $e($open['title']) ?></h2>
          <a class="ui-iconbtn lead-detail__close" href="<?= $e($listUrl(['id' => null])) ?>" aria-label="Close notification"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
        <p class="lead-detail__car notif-detail__when"><?= $e($kind) ?> · <?= $e(date('j M Y, H:i', strtotime((string) $open['created_at']) ?: time())) ?></p>
      </header>
      <div class="lead-detail__body notif-detail__body">
        <?php if ($body !== ''): ?>
          <?php foreach (preg_split('/\R{2,}/u', $body) as $para): ?>
          <p><?= nl2br($e(trim($para))) ?></p>
          <?php endforeach; ?>
        <?php else: ?>
          <p class="notif-detail__none">No more detail with this one.</p>
        <?php endif; ?>
        <div class="notif-detail__actions">
          <?php if ($link): ?><?= sdUiButton(sdNotifLinkLabel($link), $link, 'primary', 'fa-solid fa-arrow-right') ?><?php endif; ?>
          <?= sdUiPostButton('Mark as unread', [CSRF_TOKEN_NAME => generateCSRFToken(), 'do' => 'unread', 'id' => (int) $open['id']], 'ghost', 'fa-solid fa-envelope', '', $listUrl(['id' => null])) ?>
        </div>
      </div>
    </article>
  </section>
  <?php endif; ?>

</div>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Notifications';
$pageStyles  = ['/assets/css/crm.css', '/assets/css/notifications.css'];
require_once '../views/layout-app.php';
