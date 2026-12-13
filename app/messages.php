<?php
/**
 * SalesDesk — Messages for brokers, dealer principals and sales execs (0066, includes/messages.php).
 * Route: /app/messages  (?new=1 opens "Write to SalesDesk")
 *
 * The person's conversations with the SalesDesk team, newest first, and a form to start a new one. A conversation
 * opens at /app/messages-view?id=…. Admins are sent to the team inbox.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/csrf.php';
require_once '../includes/ui.php';
require_once '../includes/messages.php';

applyCachePolicy('auth');
$userId = requireMessagesUser();
$self   = '/app/messages';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    [$ok, $msg, $tid, $errors] = sdMsgStartByUser($userId, (string) ($_POST['subject'] ?? ''), (string) ($_POST['body'] ?? ''));
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    if ($ok) {
        redirect(sdMsgUserLink($tid));
    }
    $_SESSION['msg_new_form'] = ['subject' => (string) ($_POST['subject'] ?? ''), 'body' => (string) ($_POST['body'] ?? ''), 'errors' => $errors];
    redirect($self . '?new=1#new');
}

$threads = sdMsgUserThreads($userId);
$kept    = $_SESSION['msg_new_form'] ?? null;
unset($_SESSION['msg_new_form']);
$showNew = !$threads || isset($_GET['new']) || $kept;
$errors  = $kept['errors'] ?? [];
$e       = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

ob_start();
?>
<?= sdUiPageHeader('*Messages*', 'Talk to the SalesDesk team: questions, problems, ideas. We reply here and email you when we do.',
    $threads && !$showNew ? sdUiButton('Write to SalesDesk', $self . '?new=1#new', 'primary', 'fa-solid fa-plus') : '') ?>

<?php if ($showNew): ?>
<section class="ui-card msg-new" id="new" aria-labelledby="msgNewT">
  <h2 class="ui-card__title" id="msgNewT">Write to <em>SalesDesk</em></h2>
  <p class="ui-card__sub">The whole SalesDesk team sees your message, and whoever picks it up replies here. Text only, no photos or documents. Conversations are deleted 2 years after the last message.</p>
  <form method="post" action="<?= $self ?>" class="msg-form">
    <?= csrf_hidden_field() ?>
    <?= sdUiField('Subject', '<input class="ui-input" id="msgSubject" name="subject" required maxlength="' . SD_MSG_SUBJECT_MAX . '" value="' . $e($kept['subject'] ?? '') . '" placeholder="e.g. A car on my desk shows the wrong price">', 'msgSubject', '', $errors['subject'] ?? '') ?>
    <?= sdUiField('Message', '<textarea class="ui-input msg-reply__text" id="msgNewBody" name="body" rows="7" required maxlength="' . SD_MSG_BODY_MAX . '">' . $e($kept['body'] ?? '') . '</textarea>', 'msgNewBody',
        'Tell us what happened and where (a car, a lead, a page). Please don’t send passwords or bank details.', $errors['body'] ?? '') ?>
    <div class="msg-reply__go">
      <?= sdUiButton('Send', null, 'primary', 'fa-solid fa-paper-plane', ['type' => 'submit']) ?>
      <?php if ($threads): ?><?= sdUiButton('Cancel', $self, 'ghost') ?><?php endif; ?>
    </div>
  </form>
</section>
<?php endif; ?>

<?php if ($threads): ?>
<section aria-labelledby="msgListT">
  <h2 class="ui-section-title" id="msgListT">Your conversations</h2>
  <div class="ui-list">
    <?php foreach ($threads as $t):
      $unread = sdMsgUnreadForUser($t);
      $pill = $unread ? sdUiPill('new', 'New reply', 'blue')
          : ($t['status'] === 'closed' ? sdUiPill('closed', 'Done', 'grey')
          : ($t['last_from'] === 'user' ? sdUiPill('waiting', 'Waiting for SalesDesk', 'amber') : ''));
    ?>
    <?= sdUiRow(['href' => sdMsgUserLink((int) $t['id']), 'icon' => $unread ? 'fa-solid fa-comment-dots' : 'fa-solid fa-comments', 'tone' => $unread ? 'blue' : '',
        'title' => $t['subject'], 'sub' => ($t['last_from'] === 'team' ? 'SalesDesk: ' : 'You: ') . sdMsgExcerpt($t['last_body']),
        'meta' => [sdMsgWhen((string) $t['last_message_at']), (int) $t['message_count'] . ((int) $t['message_count'] === 1 ? ' message' : ' messages')],
        'pill' => $pill]) ?>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Messages';
$pageStyles  = ['/assets/css/messages.css'];
require_once '../views/layout-app.php';
