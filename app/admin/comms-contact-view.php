<?php
/**
 * SalesDesk — Admin → Communications → Contact form → one message (0068, includes/contact.php).
 * Route: /app/admin/comms-contact-view?id={message}
 *
 * Read the message (the first open is recorded), reply by email, then mark it replied, with a note of what was said
 * if useful; or close it without a reply (spam, a duplicate); or put it back in Needs a reply.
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
$id      = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$self    = '/app/admin/comms-contact-view';
$list    = '/app/admin/comms-contact';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    [$ok, $msg] = match ($action) {
        'replied' => sdContactSetStatus($id, $actorId, 'replied', (string) ($_POST['note'] ?? '')),
        'closed'  => sdContactSetStatus($id, $actorId, 'closed', (string) ($_POST['note'] ?? '')),
        'reopen'  => sdContactSetStatus($id, $actorId, 'new'),
        default   => [false, 'Something went wrong. Please try again.'],
    };
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($ok && $action !== 'reopen' ? $list : $self . '?id=' . $id);
}

$m = sdContactGet($id);
if (!$m) {
    $_SESSION['flash_error'] = sdContactReady()
        ? 'That message wasn’t found. Messages are deleted ' . SD_CONTACT_KEEP_MONTHS . ' months after they’re sent.'
        : 'Run database update 0068 first.';
    redirect($list);
}
sdContactMarkRead($m, $actorId);
if ($m['read_at'] === null) {
    $m = sdContactGet($id) ?? $m;
}

$csrf  = generateCSRFToken();
$e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$first = sdContactFirstName((string) $m['name']);
$role  = SD_CONTACT_ROLES[$m['role']] ?? $m['role'];
$isNew = $m['status'] === 'new';

// "Reply by email": the team's mail app, addressed and with their message quoted (kept short enough for a link).
$quote = implode("\n", array_map(static fn(string $l): string => '> ' . $l, explode("\n", mb_substr((string) $m['body'], 0, 1200))));
$mailto = 'mailto:' . rawurlencode((string) $m['email'])
    . '?subject=' . rawurlencode('Re: ' . $m['subject'])
    . '&body=' . rawurlencode('Hi ' . ($first !== '' ? $first : 'there') . ",\n\n\n\nThe SalesDesk team\n" . SD_CONTACT['whatsapp_display'] . ' · ' . SD_CONTACT['email']
        . "\n\nOn " . date('j M Y', strtotime((string) $m['created_at'])) . ' you wrote:' . "\n" . $quote);

// A South African mobile number as a WhatsApp link (071… → 2771…).
$waPhone = '';
if (!empty($m['phone'])) {
    $d = preg_replace('/\D/', '', (string) $m['phone']) ?? '';
    $d = str_starts_with($d, '0') && strlen($d) === 10 ? '27' . substr($d, 1) : $d;
    $waPhone = strlen($d) >= 11 ? 'https://wa.me/' . $d : '';
}

ob_start();
?>
<?= sdUiPageHeader($m['subject'], 'From ' . $m['name'] . ' · ' . $role, '', $list, 'Contact form') ?>

<div class="msg-layout">
  <div class="msg-layout__main">
    <section class="ui-card ct-admin-msg" aria-labelledby="ctMsgT">
      <h2 class="ui-card__title" id="ctMsgT">Their message</h2>
      <p class="msg-person__line msg-muted">Sent <?= $e(sdMsgWhen((string) $m['created_at'])) ?></p>
      <?php if (!empty($m['visit_when'])): ?>
      <p class="msg-note"><i class="fa-solid fa-calendar-check" aria-hidden="true"></i> <span>Wants to visit the office: <strong><?= $e($m['visit_when']) ?></strong>. Confirm a time by email.</span></p>
      <?php endif; ?>
      <div class="ct-admin-msg__body"><?= nl2br($e($m['body']), false) ?></div>
    </section>

    <?php if ($isNew): ?>
    <section class="ui-card msg-reply-card" aria-labelledby="ctReplyT">
      <h2 class="ui-card__title" id="ctReplyT">Reply</h2>
      <p class="msg-person__line">Answer <?= $e($first !== '' ? $first : $m['name']) ?> by email from your mail app (their message is quoted in it), then mark it replied here so the team knows.</p>
      <div class="msg-reply__go"><?= sdUiButton('Reply by email', $mailto, 'primary', 'fa-solid fa-envelope') ?></div>
      <form method="post" action="<?= $self ?>" class="msg-reply ct-admin-mark">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
        <?= sdUiField('Note for the team (optional)', '<textarea class="ui-input msg-reply__text" id="ctNote" name="note" rows="3" maxlength="1000" placeholder="e.g. Booked a visit for Tue 10:00; sent the broker sign-up link"></textarea>', 'ctNote',
            'Only the team sees this. Don’t copy their personal details into it.') ?>
        <div class="msg-reply__go">
          <?= sdUiButton('Mark as replied', null, 'secondary', 'fa-solid fa-circle-check', ['type' => 'submit', 'name' => 'action', 'value' => 'replied']) ?>
          <?= sdUiButton('Close without a reply', null, 'ghost', 'fa-solid fa-xmark', ['type' => 'submit', 'name' => 'action', 'value' => 'closed']) ?>
        </div>
      </form>
    </section>
    <?php else: ?>
    <section class="ui-card" aria-labelledby="ctDoneT">
      <h2 class="ui-card__title" id="ctDoneT"><?= $m['status'] === 'replied' ? 'Replied' : 'Closed without a reply' ?></h2>
      <p class="msg-person__line"><?= $e(($m['handled_first'] ?: 'Someone on the team') . ', ' . sdMsgWhen((string) $m['handled_at'])) ?></p>
      <?php if (!empty($m['team_note'])): ?><div class="ct-admin-msg__body ct-admin-msg__note"><?= nl2br($e($m['team_note']), false) ?></div><?php endif; ?>
      <div class="msg-reply__go">
        <?= sdUiButton('Email them again', $mailto, 'secondary', 'fa-solid fa-envelope') ?>
        <?= sdUiPostButton('Back to Needs a reply', ['csrf_token' => $csrf, 'action' => 'reopen', 'id' => (string) (int) $m['id']], 'ghost', 'fa-solid fa-rotate-left', '', $self) ?>
      </div>
    </section>
    <?php endif; ?>
  </div>

  <aside class="msg-layout__side">
    <section class="ui-card msg-person" aria-labelledby="ctFromT">
      <h2 class="ui-card__title" id="ctFromT"><?= $e($m['name']) ?></h2>
      <p class="msg-person__line"><?= $e($role) ?></p>
      <p class="msg-person__line"><a href="mailto:<?= $e($m['email']) ?>"><?= $e($m['email']) ?></a></p>
      <?php if (!empty($m['phone'])): ?>
      <p class="msg-person__line"><a href="tel:<?= $e(preg_replace('/[^0-9+]/', '', (string) $m['phone'])) ?>"><?= $e($m['phone']) ?></a>
        <?php if ($waPhone !== ''): ?> · <a href="<?= $e($waPhone) ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif; ?></p>
      <?php endif; ?>
      <?php if (!empty($m['user_id'])): ?>
      <p class="msg-person__line"><a href="/app/admin/users-view?id=<?= (int) $m['user_id'] ?>">Signed in when they wrote: open in Users <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></p>
      <?php endif; ?>
    </section>
    <section class="ui-card msg-status" aria-labelledby="ctStatusT">
      <h2 class="ui-card__title" id="ctStatusT">Status</h2>
      <p class="msg-person__line">
        <?= match ($m['status']) { 'replied' => sdUiPill('replied', 'Replied', 'green'), 'closed' => sdUiPill('closed', 'Closed', 'grey'), default => sdUiPill('new', 'Needs a reply', 'amber') } ?>
      </p>
      <?php if ($m['read_at']): ?><p class="msg-person__line msg-muted">First opened <?= $e(sdMsgWhen((string) $m['read_at'])) ?><?= !empty($m['read_first']) ? ' by ' . $e($m['read_first']) : '' ?></p><?php endif; ?>
      <p class="msg-person__line msg-muted">Deleted <?= $e(sdContactDeleteDate($m)) ?> (<?= SD_CONTACT_KEEP_MONTHS ?> months after it was sent)</p>
    </section>
  </aside>
</div>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Contact form';
$pageStyles  = ['/assets/css/comms.css', '/assets/css/messages.css'];
require_once '../../views/layout-app.php';
