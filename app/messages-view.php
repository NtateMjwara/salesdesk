<?php
/**
 * SalesDesk — one conversation with the SalesDesk team (0066, includes/messages.php).
 * Route: /app/messages-view?id={thread}
 *
 * The person reads the conversation (which marks it read and clears its bell) and replies. A reply to a closed
 * conversation opens it again.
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
$id     = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    [$ok, $msg, $errors] = sdMsgReply($id, $userId, false, (string) ($_POST['body'] ?? ''));
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    if (!$ok) {
        $_SESSION['msg_reply_form'] = ['id' => $id, 'body' => (string) ($_POST['body'] ?? ''), 'error' => $errors['body'] ?? ''];
    }
    redirect(sdMsgUserLink($id) . '#reply');
}

$t = sdMsgThreadForUser($id, $userId);
if (!$t) {
    $_SESSION['flash_error'] = 'That conversation wasn’t found.';
    redirect('/app/messages');
}
sdMsgMarkRead($t, false);
$messages = sdMsgMessages($id);
$kept     = isset($_SESSION['msg_reply_form']) && ($_SESSION['msg_reply_form']['id'] ?? 0) === $id ? $_SESSION['msg_reply_form'] : null;
unset($_SESSION['msg_reply_form']);
$closed   = $t['status'] === 'closed';

ob_start();
?>
<?= sdUiPageHeader($t['subject'], 'Your conversation with the SalesDesk team.', '', '/app/messages', 'Messages') ?>

<?= sdMsgThreadHtml($t, $messages, false) ?>

<?php if ($closed): ?>
<p class="msg-note"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> SalesDesk marked this conversation as done. Write again if there’s more, and it opens again.</p>
<?php elseif ($t['last_from'] === 'user'): ?>
<p class="msg-note"><i class="fa-solid fa-clock" aria-hidden="true"></i> Waiting for the SalesDesk team. We’ll email you when they reply.</p>
<?php endif; ?>

<section class="ui-card msg-reply-card" aria-label="Reply">
  <?= sdMsgReplyFormHtml('/app/messages-view', (int) $t['id'], $closed ? 'Write again' : 'Your reply', 'Please don’t send passwords or bank details.', (string) ($kept['body'] ?? ''), (string) ($kept['error'] ?? '')) ?>
</section>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Messages';
$pageStyles  = ['/assets/css/messages.css'];
require_once '../views/layout-app.php';
