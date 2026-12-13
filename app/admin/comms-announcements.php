<?php
/**
 * SalesDesk — Admin → Communications → Announcements (0065, includes/announcements.php).
 * Route: /app/admin/comms-announcements
 *
 * Write an announcement for brokers, dealer principals and/or sales execs: a banner in their portal, a notification,
 * and optionally an email (sent by the hourly job, up to SD_COMMS_EMAILS_PER_HOUR an hour). Send now or schedule it;
 * email yourself a test or preview the email first. The list shows every announcement with its progress; scheduled
 * ones can be cancelled and live ones ended early.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/announcements.php';

applyCachePolicy('auth');
requireComms();

$actorId = (int) $_SESSION['user_id'];
$self    = '/app/admin/comms-announcements';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    $errors = [];
    if ($action === 'create') {
        [$ok, $msg, $errors] = sdAnnCreate($_POST, $actorId);
    } elseif ($action === 'test') {
        [$ok, $msg, $errors] = sdAnnSendTest($_POST, $actorId);
    } elseif ($action === 'withdraw') {
        [$ok, $msg] = sdAnnWithdraw((int) ($_POST['id'] ?? 0), $actorId);
    } else {
        [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
    }
    if (in_array($action, ['create', 'test'], true) && (!$ok || $action === 'test')) {
        $_SESSION['comms_ann_form'] = ['values' => array_intersect_key($_POST, array_flip(['title', 'body', 'link_label', 'link_url', 'tone', 'roles', 'send_email', 'starts_at', 'ends_on'])), 'errors' => $errors];
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self . (in_array($action, ['create', 'test'], true) && (!$ok || $action === 'test') ? '#caForm' : ''));
}

$ready = sdAnnReady();
if ($ready) {
    sdAnnPublishDue();   // the hourly job does this; here too so a due one never waits on this page
}
$kept   = $_SESSION['comms_ann_form'] ?? null;
unset($_SESSION['comms_ann_form']);
$v      = $kept['values'] ?? [];
$errors = $kept['errors'] ?? [];
$now    = $ready ? sdAnnNow() : date('Y-m-d H:i:s');
$counts = sdAnnAudienceCounts();
$list   = sdAnnList();
$csrf   = generateCSRFToken();
$e      = static fn($x): string => htmlspecialchars((string) $x, ENT_QUOTES, 'UTF-8');
$val    = static fn(string $k, string $d = ''): string => htmlspecialchars((string) ($v[$k] ?? $d), ENT_QUOTES, 'UTF-8');
$roles  = $kept ? (array) ($v['roles'] ?? []) : ['broker'];
$endDef = date('Y-m-d', strtotime($now . ' +14 days'));

ob_start();
?>
<?= sdUiPageHeader('*Communications*', 'Tell brokers, dealer principals and sales execs about something: a banner in their portal, a notification, and an email if you choose.') ?>
<?= sdUiSegmented(sdCommsTabs('announcements', $actorId), 'announcements', 'Communications') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Announcements aren’t on yet', 'Run database update 0065 in Database updates first.', isSuperadmin($actorId) ? [['Database updates', '/app/admin/migrations']] : [], 'fa-solid fa-bullhorn') ?>
<?php else: ?>

<section class="ui-card ca-card" id="caForm" aria-labelledby="caTitle">
  <h2 class="ui-card__title" id="caTitle">New <em>announcement</em></h2>
  <form method="post" action="<?= $self ?>" class="ca-form">
    <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">

    <?= sdUiField('Title', '<input class="ui-input" id="caT" name="title" required maxlength="120" value="' . $val('title') . '" placeholder="e.g. New: pay listing fees by card">', 'caT', 'Shown in bold on the banner and as the email’s subject.', $errors['title'] ?? '') ?>
    <?= sdUiField('Message', '<textarea class="ui-input" id="caB" name="body" required maxlength="2000" rows="6">' . $val('body') . '</textarea>', 'caB', 'Plain text. Leave a blank line between paragraphs. The banner shows the start; the rest is on their Announcements page and in the email.', $errors['body'] ?? '') ?>

    <fieldset class="ca-group<?= isset($errors['roles']) ? ' has-error' : '' ?>">
      <legend class="ui-field__label">Who gets it</legend>
      <?php foreach (SD_ANN_ROLES as $role => [, $label]): $c = $counts[$role]; ?>
      <label class="ca-check">
        <input type="checkbox" name="roles[]" value="<?= $e($role) ?>"<?= in_array($role, $roles, true) ? ' checked' : '' ?>>
        <span><strong><?= $e($label) ?></strong> <span class="ca-muted"><?= number_format($c['people'], 0, '.', ' ') ?> active · <?= number_format($c['email'], 0, '.', ' ') ?> get emails</span></span>
      </label>
      <?php endforeach; ?>
      <?php if (isset($errors['roles'])): ?><p class="ui-field__error"><?= $e($errors['roles']) ?></p><?php endif; ?>
    </fieldset>

    <fieldset class="ca-group">
      <legend class="ui-field__label">How important</legend>
      <label class="ca-check"><input type="radio" name="tone" value="info"<?= ($v['tone'] ?? 'info') !== 'important' ? ' checked' : '' ?>><span><strong>Normal</strong> <span class="ca-muted">a blue banner</span></span></label>
      <label class="ca-check"><input type="radio" name="tone" value="important"<?= ($v['tone'] ?? '') === 'important' ? ' checked' : '' ?>><span><strong>Important</strong> <span class="ca-muted">an amber banner, shown first; the email subject starts “Important:”</span></span></label>
    </fieldset>

    <div class="ca-row">
      <?= sdUiField('Button label (optional)', '<input class="ui-input" id="caLL" name="link_label" maxlength="40" value="' . $val('link_label') . '" placeholder="e.g. See your plan">', 'caLL') ?>
      <?= sdUiField('Button goes to (optional)', '<input class="ui-input" id="caLU" name="link_url" maxlength="300" value="' . $val('link_url') . '" placeholder="/app/broker/plan or https://…">', 'caLU', 'A SalesDesk page (starting with /) or an https:// address.', $errors['link_url'] ?? '') ?>
    </div>

    <div class="ca-row">
      <?= sdUiField('Send at (optional)', '<input class="ui-input" id="caS" name="starts_at" type="datetime-local" value="' . $val('starts_at') . '" min="' . $e(date('Y-m-d\TH:i', strtotime($now))) . '">', 'caS', 'Leave empty to send now. Scheduled ones go out within the hour after this time.', $errors['starts_at'] ?? '') ?>
      <?= sdUiField('Banner shows until (optional)', '<input class="ui-input" id="caE" name="ends_on" type="date" value="' . $val('ends_on', $kept ? '' : $endDef) . '">', 'caE', 'The end of that day. Empty: until each person closes it.', $errors['ends_on'] ?? '') ?>
    </div>

    <label class="ca-check ca-email">
      <input type="checkbox" name="send_email" value="1"<?= !empty($v['send_email']) ? ' checked' : '' ?>>
      <span><strong>Also email it</strong> <span class="ca-muted">to people who haven’t turned announcement emails off. They go out at up to <?= SD_COMMS_EMAILS_PER_HOUR ?> an hour, signed by <?= $e(sdCommsTemplate('signature')['name']) ?>, with replies to <?= $e(SD_COMMS_REPLY_TO) ?>.</span></span>
    </label>

    <div class="ca-actions">
      <?= sdUiButton('Send', null, 'primary', 'fa-solid fa-paper-plane', ['type' => 'submit', 'name' => 'action', 'value' => 'create',
          'data-ui-confirm' => 'Send this announcement?', 'data-ui-confirm-detail' => 'Everyone in the groups you ticked gets it at the time you chose. You can end it early, but notifications and emails already sent stay.', 'data-ui-confirm-ok' => 'Send']) ?>
      <?= sdUiButton('Email me a test', null, 'secondary', 'fa-solid fa-envelope', ['type' => 'submit', 'name' => 'action', 'value' => 'test', 'formnovalidate' => true]) ?>
      <?= sdUiButton('Preview the email', null, 'ghost', 'fa-solid fa-eye', ['type' => 'submit', 'formaction' => '/app/admin/comms-preview?kind=announcement', 'formtarget' => '_blank', 'formnovalidate' => true]) ?>
    </div>
  </form>
</section>

<section aria-labelledby="caList">
  <h2 class="ui-section-title" id="caList">Announcements</h2>
  <?php if (!$list): ?>
  <?= sdUiEmpty('No announcements yet', 'What you send shows here, with how many people it reached and how the emails are going.', [], 'fa-solid fa-bullhorn') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($list as $a):
      $status = sdAnnStatus($a, $now);
      [$plabel, $ptone] = match ($status) {
          'scheduled' => ['Scheduled', 'amber'], 'live' => ['Showing', 'green'], 'ended' => ['Ended', 'grey'],
          'cancelled' => ['Cancelled', 'grey'], default => ['Stopped', 'grey'],
      };
      $who  = implode(', ', array_map(static fn($r) => SD_ANN_ROLES[$r][1], sdAnnRoles($a)));
      $meta = [$status === 'scheduled' || $status === 'cancelled'
                 ? 'Sends ' . date('j M Y, H:i', strtotime((string) $a['starts_at']))
                 : 'Sent ' . date('j M Y, H:i', strtotime((string) $a['published_at'])) . ' to ' . number_format((int) $a['recipients'], 0, '.', ' ')];
      if ($a['ends_at'] && in_array($status, ['scheduled', 'live'], true)) { $meta[] = 'Banner until ' . date('j M', strtotime((string) $a['ends_at'])); }
      if ((int) $a['send_email'] === 1 && $a['published_at']) {
          $meta[] = 'Emails: ' . (int) $a['emails_sent'] . ' sent' . ((int) $a['emails_queued'] ? ', ' . (int) $a['emails_queued'] . ' waiting' : '') . ((int) $a['emails_failed'] ? ', ' . (int) $a['emails_failed'] . ' failed' : '');
      } elseif ((int) $a['send_email'] === 1) {
          $meta[] = 'With email';
      }
      if ($a['published_at']) { $meta[] = (int) $a['dismissed'] . ' closed the banner'; }
      $extra = '<span class="ca-rowtools">' . sdUiButton('Preview email', '/app/admin/comms-preview?kind=announcement&id=' . (int) $a['id'], 'ghost', 'fa-solid fa-eye', ['target' => '_blank', 'rel' => 'noopener']);
      if (in_array($status, ['scheduled', 'live'], true)) {
          $extra .= sdUiPostButton($status === 'scheduled' ? 'Cancel' : 'End now', ['csrf_token' => $csrf, 'action' => 'withdraw', 'id' => (string) (int) $a['id']], 'secondary', 'fa-solid fa-xmark',
              sdUiConfirmAttrs($status === 'scheduled' ? 'Cancel this announcement?' : 'End this announcement now?',
                  $status === 'scheduled' ? 'Nothing goes out.' : 'The banner goes and unsent emails won’t go. Notifications already delivered stay.',
                  $status === 'scheduled' ? 'Cancel it' : 'End it'), $self);
      }
      $extra .= '</span>';
    ?>
    <?= sdUiRow(['icon' => $a['tone'] === 'important' ? 'fa-solid fa-triangle-exclamation' : 'fa-solid fa-bullhorn', 'tone' => $a['tone'] === 'important' ? 'amber' : 'blue',
        'title' => $a['title'], 'sub' => 'To ' . $who . (trim((string) $a['author']) !== '' ? ' · by ' . trim((string) $a['author']) : ''),
        'meta' => $meta, 'pill' => sdUiPill($status, $plabel, $ptone), 'extra' => $extra]) ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Announcements';
$pageStyles  = ['/assets/css/comms.css'];
require_once '../../views/layout-app.php';
