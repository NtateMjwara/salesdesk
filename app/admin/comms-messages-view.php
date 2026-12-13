<?php
/**
 * SalesDesk — Admin → Communications → Messages → one conversation (0066, includes/messages.php).
 * Route: /app/admin/comms-messages-view?id={thread}
 *
 * Read the conversation (marks it read for the whole team), reply, close it when it's done or open it again.
 * Only admins with Communications who can see the person (superadmins: everyone; others: their portfolio).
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
$id      = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$self    = '/app/admin/comms-messages-view';
$link    = $self . '?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'reply') {
        [$ok, $msg, $errors] = sdMsgReply($id, $actorId, true, (string) ($_POST['body'] ?? ''));
        if (!$ok) {
            $_SESSION['msg_reply_form'] = ['id' => $id, 'body' => (string) ($_POST['body'] ?? ''), 'error' => $errors['body'] ?? ''];
        } elseif (!empty($_POST['close_after'])) {
            sdMsgSetClosed($id, $actorId, true);
            $msg .= ' The conversation is closed.';
        }
    } elseif ($action === 'close' || $action === 'reopen') {
        [$ok, $msg] = sdMsgSetClosed($id, $actorId, $action === 'close');
    } else {
        [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($link . ($action === 'reply' ? '#reply' : ''));
}

$t = sdMsgThreadForTeam($id, $actorId);
if (!$t) {
    $_SESSION['flash_error'] = 'That conversation wasn’t found, or the person isn’t in your portfolio.';
    redirect('/app/admin/comms-messages');
}
sdMsgMarkRead($t, true);
$messages = sdMsgMessages($id);
$kept     = isset($_SESSION['msg_reply_form']) && ($_SESSION['msg_reply_form']['id'] ?? 0) === $id ? $_SESSION['msg_reply_form'] : null;
unset($_SESSION['msg_reply_form']);
$closed   = $t['status'] === 'closed';
$active   = $t['person_status'] === 'active';
$csrf     = generateCSRFToken();
$e        = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$name     = sdMsgPersonName($t);

ob_start();
?>
<?= sdUiPageHeader($t['subject'], 'With ' . $name . ' · ' . sdMsgPersonLabel($t), '', '/app/admin/comms-messages', 'Messages') ?>

<div class="msg-layout">
  <div class="msg-layout__main">
    <?= sdMsgThreadHtml($t, $messages, true) ?>

    <?php if (!$active): ?>
    <p class="msg-note msg-note--warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> This account isn’t active any more, so it can’t get messages.</p>
    <?php else: ?>
    <section class="ui-card msg-reply-card" aria-label="Reply">
      <form method="post" action="<?= $self ?>" class="msg-reply" id="reply">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="reply">
        <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
        <?= sdUiField('Reply to ' . $name, '<textarea class="ui-input msg-reply__text" id="msgBody" name="body" rows="6" required maxlength="' . SD_MSG_BODY_MAX . '">' . $e($kept['body'] ?? '') . '</textarea>', 'msgBody',
            'They see it as from you and the SalesDesk team, and get an email if they haven’t been told about this conversation already.', (string) ($kept['error'] ?? '')) ?>
        <label class="msg-check"><input type="checkbox" name="close_after" value="1"> <span>Close the conversation after sending <span class="msg-muted">(it opens again if they reply)</span></span></label>
        <div class="msg-reply__go"><?= sdUiButton('Send', null, 'primary', 'fa-solid fa-paper-plane', ['type' => 'submit']) ?></div>
      </form>
    </section>
    <?php endif; ?>
  </div>

  <aside class="msg-layout__side">
    <section class="ui-card msg-person" aria-labelledby="msgPersonT">
      <h2 class="ui-card__title" id="msgPersonT"><?= $e($name) ?></h2>
      <p class="msg-person__line"><?= $e(sdMsgPersonLabel($t)) ?></p>
      <p class="msg-person__line"><?= $e($t['person_email']) ?></p>
      <?php if (!$active): ?><p class="msg-person__line"><?= sdUiPill('suspended', ucfirst((string) $t['person_status']), 'red') ?></p><?php endif; ?>
      <p class="msg-person__line"><a href="/app/admin/users-view?id=<?= (int) $t['user_id'] ?>">Open in Users <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></p>
    </section>
    <section class="ui-card msg-status" aria-labelledby="msgStatusT">
      <h2 class="ui-card__title" id="msgStatusT">Status</h2>
      <p class="msg-person__line">
        <?= $closed ? sdUiPill('closed', 'Closed', 'grey') : ($t['last_from'] === 'user' ? sdUiPill('reply', 'Needs a reply', 'amber') : sdUiPill('waiting', 'Waiting on them', 'blue')) ?>
      </p>
      <p class="msg-person__line msg-muted">Started <?= $e(sdMsgWhen((string) $t['created_at'])) ?> by <?= $t['started_by'] === 'team' ? 'SalesDesk' : $e($name) ?></p>
      <?php if ($closed && $t['closed_at']): ?><p class="msg-person__line msg-muted">Closed <?= $e(sdMsgWhen((string) $t['closed_at'])) ?></p><?php endif; ?>
      <p class="msg-person__line msg-muted">Deleted <?= $e(date('j M Y', strtotime((string) $t['last_message_at'] . ' +' . SD_MSG_KEEP_YEARS . ' years'))) ?> unless someone writes again</p>
      <?= sdUiPostButton($closed ? 'Open again' : 'Close conversation', ['csrf_token' => $csrf, 'action' => $closed ? 'reopen' : 'close', 'id' => (string) (int) $t['id']],
          'secondary', $closed ? 'fa-solid fa-rotate-left' : 'fa-solid fa-circle-check', '', $self) ?>
    </section>
  </aside>
</div>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Messages';
$pageStyles  = ['/assets/css/comms.css', '/assets/css/messages.css'];
require_once '../../views/layout-app.php';
