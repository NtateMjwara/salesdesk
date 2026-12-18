<?php
/**
 * SalesDesk — Admin → Communications → Contact form: messages sent from the public contact page (0068,
 * includes/contact.php, docs/decisions/contact-page.md).
 * Route: /app/admin/comms-contact  (?view=new|replied|closed|all &q= &page=)
 *
 * Everyone with Communications sees them (senders have no account, so there is no portfolio). Opens on "Needs a
 * reply", oldest first. The team answers by email; the message page records who replied.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/contact.php';

applyCachePolicy('auth');
requireComms();

$actorId = (int) $_SESSION['user_id'];
$self    = '/app/admin/comms-contact';
$ready   = sdContactReady();
$super   = isSuperadmin($actorId);

$view   = array_key_exists((string) ($_GET['view'] ?? ''), SD_CONTACT_VIEWS) ? (string) $_GET['view'] : 'new';
$q      = trim((string) ($_GET['q'] ?? ''));
$per    = 50;
$counts = $ready ? sdContactInboxCounts($q) : array_fill_keys(array_keys(SD_CONTACT_VIEWS), 0);
$pages  = max(1, (int) ceil($counts[$view] / $per));
$page   = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$rows   = $ready ? sdContactInbox($view, $q, $per, ($page - 1) * $per) : [];
$href   = static fn(array $p): string => $self . (($p = array_filter($p, static fn($v) => $v !== '' && $v !== 'new' && $v !== 1)) ? '?' . http_build_query($p) : '');

ob_start();
?>
<?= sdUiPageHeader('*Communications*', 'Messages from the contact page on salesdesk.co.za. Reply by email, then mark them replied so the team knows. Each is deleted ' . SD_CONTACT_KEEP_MONTHS . ' months after it was sent.',
    sdUiButton('Open the contact page', '/contact', 'secondary', 'fa-solid fa-arrow-up-right-from-square', ['target' => '_blank', 'rel' => 'noopener'])) ?>
<?= sdUiSegmented(sdCommsTabs('contact', $actorId), 'contact', 'Communications') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('The contact form isn’t saving messages yet', 'Run database update 0068 in Database updates. Until then, messages are only emailed to ' . SD_CONTACT_TEAM_INBOX . '.', $super ? [['Database updates', '/app/admin/migrations']] : [], 'fa-solid fa-inbox') ?>
<?php else: ?>
<?php
  $seg = [];
  foreach (SD_CONTACT_VIEWS as $k => [$label]) {
      $seg[$k] = ['label' => $label, 'href' => $href(['view' => $k, 'q' => $q]), 'count' => $counts[$k], 'alert' => $k === 'new' && $counts[$k] > 0];
  }
?>
<?= sdUiSegmented($seg, $view, 'Contact form messages') ?>
<?= sdUiFilterBar(['action' => $self, 'params' => $_GET, 'search' => ['name' => 'q', 'placeholder' => 'Search subject, name, email or phone'],
    'fields' => [], 'keep' => ['view'], 'count' => $counts[$view], 'noun' => ['message', 'messages']]) ?>

<?php if (!$rows): ?>
<?= $q !== ''
    ? sdUiEmpty('No messages match', 'Try another search or view.', [['Clear the search', $href(['view' => $view])]], 'fa-solid fa-inbox', 'no-results')
    : ($view === 'new'
        ? sdUiEmpty('Nobody is waiting for a reply', 'When someone writes on the contact page, it shows here and is emailed to ' . SD_CONTACT_TEAM_INBOX . '.', [], 'fa-solid fa-circle-check', 'done')
        : sdUiEmpty('No messages here', 'Messages from the contact page show here.', [], 'fa-solid fa-inbox')) ?>
<?php else: ?>
<div class="ui-list">
  <?php foreach ($rows as $m):
    $pill = match ($m['status']) {
        'replied' => sdUiPill('replied', 'Replied', 'green'),
        'closed'  => sdUiPill('closed', 'Closed', 'grey'),
        default   => sdUiPill('new', $m['read_at'] === null ? 'New' : 'Needs a reply', 'amber'),
    };
    $meta = [sdMsgWhen((string) $m['created_at']), sdMsgExcerpt((string) $m['body'], 90)];
    if ($m['status'] !== 'new' && !empty($m['handled_first'])) {
        $meta[] = ($m['status'] === 'replied' ? 'Replied by ' : 'Closed by ') . $m['handled_first'];
    }
  ?>
  <?= sdUiRow(['href' => '/app/admin/comms-contact-view?id=' . (int) $m['id'],
      'icon' => $m['subject'] === SD_CONTACT_VISIT ? 'fa-solid fa-calendar-check' : ($m['read_at'] === null ? 'fa-solid fa-envelope' : 'fa-solid fa-envelope-open'),
      'tone' => $m['status'] === 'new' ? 'amber' : '',
      'title' => $m['subject'], 'sub' => $m['name'] . ' · ' . (SD_CONTACT_ROLES[$m['role']] ?? $m['role']),
      'meta' => $meta, 'pill' => $pill]) ?>
  <?php endforeach; ?>
</div>
<?= sdUiPager($page, $pages, static fn(int $p): string => $href(['view' => $view, 'q' => $q, 'page' => $p])) ?>
<?php endif; ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Contact form';
$pageStyles  = ['/assets/css/comms.css', '/assets/css/messages.css'];
require_once '../../views/layout-app.php';
