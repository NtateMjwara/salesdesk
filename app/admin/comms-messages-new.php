<?php
/**
 * SalesDesk — Admin → Communications → Messages → New message (0066, includes/messages.php).
 * Route: /app/admin/comms-messages-new  (?q= search people; ?to={user} write to one person)
 *
 * Messages always go to a named person (Sfiso, 12 Dec 2026): a broker, a dealership's principal or one of its sales
 * execs. Find them by name, email, desk or dealership; superadmins search everyone, other admins their portfolio.
 * Also opened from a person's page in Users ("Send a message").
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
$self    = '/app/admin/comms-messages-new';

if (!sdMsgReady()) {
    $_SESSION['flash_error'] = 'Run database update 0066 first.';
    redirect('/app/admin/comms-messages');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $to = (int) ($_POST['to'] ?? 0);
    [$ok, $msg, $tid, $errors] = sdMsgStartByTeam($actorId, $to, (string) ($_POST['subject'] ?? ''), (string) ($_POST['body'] ?? ''));
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    if ($ok) {
        redirect('/app/admin/comms-messages-view?id=' . $tid);
    }
    $_SESSION['msg_team_new'] = ['to' => $to, 'subject' => (string) ($_POST['subject'] ?? ''), 'body' => (string) ($_POST['body'] ?? ''), 'errors' => $errors];
    redirect($self . '?to=' . $to);
}

$to     = (int) ($_GET['to'] ?? 0);
$person = $to > 0 && sdMsgTeamCanSee($actorId, $to) ? sdMsgPerson($to) : null;
if ($to > 0 && (!$person || $person['person_status'] !== 'active')) {
    $_SESSION['flash_error'] = 'You can’t message that person. Admins write to active people in their own portfolio; superadmins to anyone.';
    redirect($self);
}
$kept   = isset($_SESSION['msg_team_new']) && ($_SESSION['msg_team_new']['to'] ?? 0) === $to ? $_SESSION['msg_team_new'] : null;
unset($_SESSION['msg_team_new']);
$errors = $kept['errors'] ?? [];
$q      = trim((string) ($_GET['q'] ?? ''));
$found  = !$person && $q !== '' ? sdMsgRecipients($actorId, $q) : [];
$super  = isSuperadmin($actorId);
$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

ob_start();
?>
<?= sdUiPageHeader('New *message*', 'Write to one person: a broker, a dealership’s principal or one of its sales execs. They read and reply in SalesDesk, and get an email.', '', '/app/admin/comms-messages', 'Messages') ?>

<?php if ($person): ?>
<section class="ui-card msg-new" aria-labelledby="msgNewT">
  <h2 class="ui-card__title" id="msgNewT">To <em><?= $e(sdMsgPersonName($person)) ?></em></h2>
  <p class="ui-card__sub"><?= $e(sdMsgPersonLabel($person)) ?> · <?= $e($person['person_email']) ?> · <a href="<?= $self ?>">Someone else</a></p>
  <form method="post" action="<?= $self ?>" class="msg-form">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="to" value="<?= (int) $person['person_id'] ?>">
    <?= sdUiField('Subject', '<input class="ui-input" id="msgSubject" name="subject" required maxlength="' . SD_MSG_SUBJECT_MAX . '" value="' . $e($kept['subject'] ?? '') . '" placeholder="e.g. Your desk’s photos">', 'msgSubject', 'They see it in their Messages and in the email’s subject.', $errors['subject'] ?? '') ?>
    <?= sdUiField('Message', '<textarea class="ui-input msg-reply__text" id="msgNewBody" name="body" rows="8" required maxlength="' . SD_MSG_BODY_MAX . '">' . $e($kept['body'] ?? '') . '</textarea>', 'msgNewBody',
        'Plain text. Leave a blank line between paragraphs. It’s signed with your first name and “SalesDesk team”.', $errors['body'] ?? '') ?>
    <div class="msg-reply__go"><?= sdUiButton('Send', null, 'primary', 'fa-solid fa-paper-plane', ['type' => 'submit']) ?></div>
  </form>
</section>
<?php else: ?>
<section class="ui-card msg-new" aria-labelledby="msgFindT">
  <h2 class="ui-card__title" id="msgFindT">Who is it <em>for?</em></h2>
  <p class="ui-card__sub"><?= $super ? 'Search every broker, dealer principal and sales exec.' : 'Search the brokers, dealer principals and sales execs in your portfolio.' ?></p>
  <form method="get" action="<?= $self ?>" class="msg-find" role="search">
    <?= sdUiField('Name, email, desk or dealership', '<input class="ui-input" id="msgFind" name="q" type="search" minlength="2" maxlength="80" required value="' . $e($q) . '" placeholder="e.g. Thabo, or ABC Motors">', 'msgFind') ?>
    <div class="msg-find__go"><?= sdUiButton('Search', null, 'secondary', 'fa-solid fa-magnifying-glass', ['type' => 'submit']) ?></div>
  </form>
</section>

<?php if ($q !== ''): ?>
<section aria-labelledby="msgFoundT">
  <h2 class="ui-section-title" id="msgFoundT"><?= $found ? count($found) . (count($found) === 20 ? '+' : '') . ' found' : 'Nobody found' ?></h2>
  <?php if (!$found): ?>
  <?= sdUiEmpty('Nobody matches “' . $q . '”', mb_strlen($q) < 2 ? 'Type at least 2 letters.' : ($super ? 'Try part of their name, email, desk or dealership. Only active accounts are shown.' : 'Only active people in your portfolio are shown. A superadmin can message anyone.'), [], 'fa-solid fa-magnifying-glass', 'no-results') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($found as $p): ?>
    <?= sdUiRow(['href' => $self . '?to=' . (int) $p['person_id'], 'initials' => mb_strtoupper(mb_substr((string) ($p['person_first'] ?? ''), 0, 1) . mb_substr((string) ($p['person_last'] ?? ''), 0, 1)) ?: '?',
        'title' => sdMsgPersonName($p), 'sub' => sdMsgPersonLabel($p), 'meta' => [(string) $p['person_email']]]) ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'New message';
$pageStyles  = ['/assets/css/comms.css', '/assets/css/messages.css'];
require_once '../../views/layout-app.php';
