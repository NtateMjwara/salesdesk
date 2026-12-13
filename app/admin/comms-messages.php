<?php
/**
 * SalesDesk — Admin → Communications → Messages: the shared SalesDesk team inbox (0066, includes/messages.php).
 * Route: /app/admin/comms-messages  (?view=reply|waiting|closed|all &q= &page=)
 *
 * Every conversation with a broker, dealer principal or sales exec that this admin can see (superadmins: all; other
 * admins with Communications: people in their portfolio). Opens on "Needs a reply", oldest first, so nobody waits
 * longest. New message → /app/admin/comms-messages-new.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/messages.php';

applyCachePolicy('auth');
requireComms();

$actorId = (int) $_SESSION['user_id'];
$self    = '/app/admin/comms-messages';
$ready   = sdMsgReady();

$view  = array_key_exists((string) ($_GET['view'] ?? ''), SD_MSG_VIEWS) ? (string) $_GET['view'] : 'reply';
$q     = trim((string) ($_GET['q'] ?? ''));
$per   = 50;
$counts = $ready ? sdMsgInboxCounts($actorId, $q) : array_fill_keys(array_keys(SD_MSG_VIEWS), 0);
$pages = max(1, (int) ceil($counts[$view] / $per));
$page  = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$rows  = $ready ? sdMsgInbox($actorId, $view, $q, $per, ($page - 1) * $per) : [];
$href  = static fn(array $p): string => $self . (($p = array_filter($p, static fn($v) => $v !== '' && $v !== 'reply' && $v !== 1)) ? '?' . http_build_query($p) : '');
$super = isSuperadmin($actorId);

ob_start();
?>
<?= sdUiPageHeader('*Communications*', $super
    ? 'The SalesDesk team inbox: conversations with brokers, dealer principals and sales execs. Everyone with Communications sees the ones they’re allowed to.'
    : 'The SalesDesk team inbox: conversations with the brokers, dealer principals and sales execs in your portfolio.',
    $ready ? sdUiButton('New message', '/app/admin/comms-messages-new', 'primary', 'fa-solid fa-plus') : '') ?>
<?= sdUiSegmented(sdCommsTabs('messages', $actorId), 'messages', 'Communications') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Messages aren’t on yet', 'Run database update 0066 in Database updates first.', $super ? [['Database updates', '/app/admin/migrations']] : [], 'fa-solid fa-comments') ?>
<?php else: ?>
<?php
  $seg = [];
  foreach (SD_MSG_VIEWS as $k => [$label]) {
      $seg[$k] = ['label' => $label, 'href' => $href(['view' => $k, 'q' => $q]), 'count' => $counts[$k], 'alert' => $k === 'reply' && $counts[$k] > 0];
  }
?>
<?= sdUiSegmented($seg, $view, 'Conversations') ?>
<?= sdUiFilterBar(['action' => $self, 'params' => $_GET, 'search' => ['name' => 'q', 'placeholder' => 'Search subject, name or email'],
    'fields' => [], 'keep' => ['view'], 'count' => $counts[$view], 'noun' => ['conversation', 'conversations']]) ?>

<?php if (!$rows): ?>
<?= $q !== ''
    ? sdUiEmpty('No conversations match', 'Try another search or view.', [['Clear the search', $href(['view' => $view])]], 'fa-solid fa-comments', 'no-results')
    : ($view === 'reply'
        ? sdUiEmpty('Nobody is waiting for a reply', 'When a broker, dealer principal or sales exec writes to SalesDesk, it shows here.', [], 'fa-solid fa-circle-check', 'done')
        : sdUiEmpty('No conversations here', 'Start one with New message, or from a person’s page in Users.', [], 'fa-solid fa-comments')) ?>
<?php else: ?>
<div class="ui-list">
  <?php foreach ($rows as $t):
    $unread = sdMsgUnreadForTeam($t);
    if ($t['status'] === 'closed') {
        $pill = sdUiPill('closed', 'Closed', 'grey');
    } elseif ($t['last_from'] === 'user') {
        $pill = sdUiPill('reply', $unread ? 'New' : 'Needs a reply', 'amber');
    } else {
        $pill = sdUiPill('waiting', 'Waiting on them', 'blue');
    }
    $meta = [sdMsgWhen((string) $t['last_message_at'])];
    if ($t['last_from'] === 'team' && !empty($t['last_team_first'])) {
        $meta[] = 'Replied by ' . $t['last_team_first'];
    }
    if ($t['started_by'] === 'team') {
        $meta[] = 'Started by SalesDesk';
    }
  ?>
  <?= sdUiRow(['href' => '/app/admin/comms-messages-view?id=' . (int) $t['id'], 'icon' => $unread ? 'fa-solid fa-comment-dots' : 'fa-solid fa-comments',
      'tone' => $t['status'] === 'open' && $t['last_from'] === 'user' ? 'amber' : '',
      'title' => $t['subject'], 'sub' => sdMsgPersonName($t) . ' · ' . sdMsgPersonLabel($t),
      'meta' => array_merge([($t['last_from'] === 'team' ? 'SalesDesk: ' : '') . sdMsgExcerpt($t['last_body'], 90)], $meta), 'pill' => $pill]) ?>
  <?php endforeach; ?>
</div>
<?= sdUiPager($page, $pages, static fn(int $p): string => $href(['view' => $view, 'q' => $q, 'page' => $p])) ?>
<?php endif; ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Messages';
$pageStyles  = ['/assets/css/comms.css', '/assets/css/messages.css'];
require_once '../../views/layout-app.php';
