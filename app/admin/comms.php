<?php
/**
 * SalesDesk — Admin: Communications (0064, includes/comms.php, docs/decisions/communications.md).
 * Route: /app/admin/comms[?view=all|opened|joined|optout|failed&q=…&page=n]
 *
 * Part 1: invite prospective brokers. Type a name, an email address and where the address came from for each person
 * ("Add another" adds a row); at most SD_COMMS_INVITES_PER_DAY a day across all admins. Each address is invited
 * once. Preview the email, send yourself a test, follow each invite (opened the link, joined, opted out), try failed
 * ones again, and add someone to the do-not-contact list.
 *
 * Superadmins, and admins a superadmin has given Communications (Admins → an admin → Account).
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/comms.php';

applyCachePolicy('auth');
requireComms();

$actorId = (int) $_SESSION['user_id'];
$self    = '/app/admin/comms';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    if (!sdCommsReady()) {
        $_SESSION['flash_error'] = 'Run database update 0064 first.';
        redirect($self);
    }

    if ($action === 'invite') {
        $parsed = sdCommsParseRows((array) ($_POST['name'] ?? []), (array) ($_POST['email'] ?? []), (array) ($_POST['source'] ?? []));
        $left   = sdCommsRemainingToday();
        if ($parsed['problems']) {
            $_SESSION['comms_rows']  = sdCommsRowsForForm($_POST);
            $_SESSION['flash_error'] = 'Nothing was sent. ' . implode(' ', $parsed['problems']);
        } elseif (!$parsed['rows']) {
            $_SESSION['flash_error'] = 'Add at least one person: their name, email and where the address came from.';
        } elseif (count($parsed['rows']) > $left) {
            $_SESSION['comms_rows']  = sdCommsRowsForForm($_POST);
            $_SESSION['flash_error'] = $left > 0
                ? 'Nothing was sent. You can send ' . $left . ' more ' . ($left === 1 ? 'invite' : 'invites') . ' today; take some people off the list and add them tomorrow.'
                : 'Today’s ' . SD_COMMS_INVITES_PER_DAY . ' invites are sent. You can send more tomorrow.';
        } else {
            $res = sdCommsSendInvites($parsed['rows'], $actorId);
            $_SESSION['comms_results'] = $res['results'];
            $_SESSION[$res['sent'] ? 'flash_ok' : 'flash_error'] = $res['sent']
                ? 'Sent ' . $res['sent'] . ' ' . ($res['sent'] === 1 ? 'invite' : 'invites') . '.'
                : 'No invites were sent. See why below.';
        }
        redirect($self);
    }

    [$ok, $msg] = match ($action) {
        'test'     => sdCommsSendTest($actorId),
        'retry'    => sdCommsRetryInvite((int) ($_POST['invite_id'] ?? 0), $actorId),
        'suppress' => sdCommsSuppressManual((string) ($_POST['suppress_email'] ?? ''), $actorId),
        default    => [false, 'Something went wrong. Please try again.'],
    };
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self . (in_array($action, ['retry'], true) ? '?view=failed' : ''));
}

/** What was typed, to put back in the form after a problem. */
function sdCommsRowsForForm(array $post): array
{
    $rows = [];
    $names = (array) ($post['name'] ?? []);
    $emails = (array) ($post['email'] ?? []);
    $sources = (array) ($post['source'] ?? []);
    $n = min(SD_COMMS_INVITES_PER_DAY, max(count($names), count($emails), count($sources)));
    for ($i = 0; $i < $n; $i++) {
        $r = ['name' => mb_substr(trim((string) ($names[$i] ?? '')), 0, 120), 'email' => mb_substr(trim((string) ($emails[$i] ?? '')), 0, 190),
              'source' => mb_substr(trim((string) ($sources[$i] ?? '')), 0, 200)];
        if (implode('', $r) !== '') {
            $rows[] = $r;
        }
    }
    return $rows;
}

$ready   = sdCommsReady();
if (sdComms2Ready()) {
    sdCommsCleanupInvites();   // the hourly job does this too; here so the list never shows details past 7 days
}
$left    = $ready ? sdCommsRemainingToday() : 0;
$stats   = sdCommsInviteStats();
$views   = ['all' => 'All', 'opened' => 'Opened the link', 'joined' => 'Joined', 'optout' => 'Opted out', 'failed' => 'Not sent'];
$view    = array_key_exists($_GET['view'] ?? '', $views) ? (string) $_GET['view'] : 'all';
$q       = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$page    = max(1, (int) ($_GET['page'] ?? 1));
$list    = sdCommsInviteList($view, $q, $page);
$pages   = (int) ceil($list['total'] / 30);
$rows    = $_SESSION['comms_rows'] ?? [];
$results = $_SESSION['comms_results'] ?? [];
unset($_SESSION['comms_rows'], $_SESSION['comms_results']);
if (!$rows) {
    $rows = [['name' => '', 'email' => '', 'source' => '']];
}
$csrf = generateCSRFToken();
$e    = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$href = static fn(array $p): string => $self . (($p = array_filter($p, static fn($v) => $v !== '' && $v !== 'all' && $v !== 1)) ? '?' . http_build_query($p) : '');

/** One row of the invite form. */
$inviteRow = static function (int $i, array $r) use ($e): string {
    $n = $i + 1;
    return '<fieldset class="comms-row" data-comms-row>'
        . '<legend class="comms-row__legend">Person <span data-comms-num>' . $n . '</span></legend>'
        . '<div class="ui-field"><label class="ui-field__label" for="ciName' . $n . '">Name</label>'
        . '<input class="ui-input" id="ciName' . $n . '" name="name[]" maxlength="120" autocomplete="off" placeholder="e.g. Thabo Nkosi" value="' . $e($r['name']) . '"></div>'
        . '<div class="ui-field"><label class="ui-field__label" for="ciEmail' . $n . '">Email</label>'
        . '<input class="ui-input" id="ciEmail' . $n . '" name="email[]" type="email" maxlength="190" autocomplete="off" placeholder="thabo@example.co.za" value="' . $e($r['email']) . '"></div>'
        . '<div class="ui-field comms-row__source"><label class="ui-field__label" for="ciSource' . $n . '">Where the address came from</label>'
        . '<input class="ui-input" id="ciSource' . $n . '" name="source[]" maxlength="200" autocomplete="off" placeholder="e.g. referred by Lerato Dube" value="' . $e($r['source']) . '"></div>'
        . '<button class="ui-btn ui-btn--ghost comms-row__remove" type="button" data-comms-remove' . ($i === 0 ? ' hidden' : '') . '>'
        . '<i class="fa-solid fa-xmark" aria-hidden="true"></i><span>Remove</span></button>'
        . '</fieldset>';
};

ob_start();
?>
<?= sdUiPageHeader('*Communications*', 'Invite people to join SalesDesk as brokers. Each address is invited once, at most ' . SD_COMMS_INVITES_PER_DAY . ' invites go out a day, and their details are kept ' . SD_COMMS_INVITE_KEEP_DAYS . ' days.') ?>
<?= sdUiSegmented(sdCommsTabs('invites', $actorId), 'invites', 'Communications') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Communications isn’t on yet', 'Run database update 0064 in Database updates first.', isSuperadmin($actorId) ? [['Database updates', '/app/admin/migrations']] : [], 'fa-solid fa-envelope') ?>
<?php else: ?>

<div class="ui-stats">
  <?= sdUiStat($left . ' of ' . SD_COMMS_INVITES_PER_DAY, 'Invites left today', $left ? 'Starts again tomorrow' : 'More tomorrow', null, $left ? 'blue' : 'amber') ?>
  <?= sdUiStat((string) $stats['sent'], 'Invited', 'All time') ?>
  <?= sdUiStat((string) $stats['opened'], 'Opened the link', '', $stats['opened'] ? $href(['view' => 'opened']) : null) ?>
  <?= sdUiStat((string) $stats['joined'], 'Joined', $stats['sent'] ? round(100 * $stats['joined'] / max(1, $stats['sent'])) . '% of invites' : '', $stats['joined'] ? $href(['view' => 'joined']) : null, $stats['joined'] ? 'green' : '') ?>
</div>

<?php if ($results): ?>
<section class="ui-card comms-results" aria-labelledby="ciResults">
  <h2 class="ui-card__title" id="ciResults">What happened</h2>
  <ul class="comms-results__list">
    <?php foreach ($results as $r): ?>
    <li class="<?= $r['ok'] ? 'is-ok' : 'is-skip' ?>">
      <i class="<?= $r['ok'] ? 'fa-solid fa-circle-check' : 'fa-solid fa-circle-xmark' ?>" aria-hidden="true"></i>
      <span><strong><?= $e($r['email']) ?></strong>: <?= $e($r['note']) ?></span>
    </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<section class="ui-card comms-invite" aria-labelledby="ciTitle">
  <h2 class="ui-card__title" id="ciTitle">Invite <em>brokers</em></h2>
  <?php if ($left <= 0): ?>
  <?= sdUiEmpty('Today’s invites are sent', 'You can send ' . SD_COMMS_INVITES_PER_DAY . ' more tomorrow.', [], 'fa-solid fa-circle-check', 'done') ?>
  <?php else: ?>
  <p class="comms-invite__lead">For each person, type their name, their email address and where you got it. The email shows it to them as “Where we got your address: …”, so write it the way you’d say it to them.</p>
  <form method="post" action="<?= $self ?>" class="comms-invite__form" data-comms-form data-comms-max="<?= $left ?>">
    <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="action" value="invite">
    <div class="comms-rows" data-comms-rows>
      <?php foreach (array_slice($rows, 0, $left) as $i => $r): ?>
      <?= $inviteRow($i, $r) ?>
      <?php endforeach; ?>
    </div>
    <template data-comms-template><?= $inviteRow(1, ['name' => '', 'email' => '', 'source' => '']) ?></template>
    <div class="comms-invite__add">
      <?= sdUiButton('Add another', null, 'secondary', 'fa-solid fa-plus', ['data-comms-add' => true, 'hidden' => true]) ?>
      <span class="comms-invite__count" data-comms-count aria-live="polite"></span>
    </div>
    <p class="comms-invite__fine">People who already have an account, were invited before or asked not to be contacted are skipped. The email comes from <?= $e(SD_COMMS_FROM_NAME) ?>, signed by <?= $e(SD_COMMS_SIGNATURE_NAME) ?>, and replies go to <?= $e(SD_COMMS_REPLY_TO) ?>.</p>
    <div class="comms-invite__go">
      <?= sdUiButton('Send invites', null, 'primary', 'fa-solid fa-paper-plane', ['type' => 'submit', 'data-comms-submit' => true]) ?>
    </div>
  </form>
  <?php endif; ?>
  <div class="comms-invite__tools">
    <?= sdUiButton('Preview the email', '/app/admin/comms-preview', 'ghost', 'fa-solid fa-eye', ['target' => '_blank', 'rel' => 'noopener']) ?>
    <?= sdUiPostButton('Send me a test', ['csrf_token' => $csrf, 'action' => 'test'], 'ghost', 'fa-solid fa-envelope', '', $self) ?>
    <?php if (isSuperadmin($actorId) && sdComms2Ready()): ?><?= sdUiButton('Edit the wording', '/app/admin/comms-wording', 'ghost', 'fa-solid fa-pen') ?><?php endif; ?>
  </div>
</section>

<section aria-labelledby="ciList">
  <h2 class="ui-section-title" id="ciList">Invites</h2>
  <?php
    $seg = [];
    $counts = ['all' => null, 'opened' => null, 'joined' => $stats['joined'], 'optout' => $stats['optout'], 'failed' => $stats['failed']];
    foreach ($views as $k => $label) {
        if ($k === 'failed' && !$stats['failed'] && $view !== 'failed') {
            continue;
        }
        $seg[$k] = ['label' => $label, 'href' => $href(['view' => $k, 'q' => $q]), 'count' => $counts[$k], 'alert' => $k === 'failed' && $stats['failed'] > 0];
    }
  ?>
  <?= sdUiSegmented($seg, $view, 'Invites') ?>
  <?= sdUiFilterBar(['action' => $self, 'params' => $_GET, 'search' => ['name' => 'q', 'placeholder' => 'Search name, email or where it came from'],
      'fields' => [], 'keep' => ['view'], 'count' => $list['total'], 'noun' => ['invite', 'invites']]) ?>

  <?php if (!$list['rows']): ?>
  <?= $q !== '' || $view !== 'all'
      ? sdUiEmpty('No invites match', 'Try another search or view.', [['Show all', $self]], 'fa-solid fa-envelope', 'no-results')
      : sdUiEmpty('No invites yet', 'People you invite show here, with whether they opened the link and joined.', [], 'fa-solid fa-envelope') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($list['rows'] as $r):
      if ($r['status'] === 'failed') {
          $pill = sdUiPill('failed', 'Not sent'); $tone = 'red'; $icon = 'fa-solid fa-circle-xmark';
      } elseif ($r['joined_user_id']) {
          $pill = sdUiPill('joined', 'Joined', 'green'); $tone = 'green'; $icon = 'fa-solid fa-user-check';
      } elseif ($r['unsubscribed_at']) {
          $pill = sdUiPill('optout', 'Opted out', 'amber'); $tone = 'amber'; $icon = 'fa-solid fa-circle-xmark';
      } elseif ($r['opened_at']) {
          $pill = sdUiPill('opened', 'Opened the link', 'blue'); $tone = 'blue'; $icon = 'fa-solid fa-envelope-open';
      } else {
          $pill = sdUiPill('sent', 'Sent', 'grey'); $tone = ''; $icon = 'fa-solid fa-envelope';
      }
      $sender  = trim((string) $r['sender_name']) ?: (string) $r['sender_email'];
      $cleared = $r['details_removed_at'] !== null;
      $when   = $r['sent_at'] ?: $r['created_at'];
      $meta   = [($r['status'] === 'sent' ? 'Sent ' : 'Tried ') . date('j M Y', strtotime((string) $when)) . ($sender !== '' ? ' by ' . $sender : '')];
      if ($r['joined_user_id']) { $meta[] = 'Joined ' . date('j M', strtotime((string) $r['joined_at'])); }
      elseif ($r['opened_at'])  { $meta[] = 'Opened ' . date('j M', strtotime((string) $r['opened_at'])); }
      $extra = '';
      if ($r['status'] === 'failed' && !$cleared) {
          $extra = '<span class="comms-error">' . $e($r['error'] ?: 'The email server didn’t accept it.') . '</span>'
              . ($left > 0 ? sdUiPostButton('Try again', ['csrf_token' => $csrf, 'action' => 'retry', 'invite_id' => (string) (int) $r['id']], 'secondary', 'fa-solid fa-rotate-right', '', $self) : '');
      }
    ?>
    <?= sdUiRow(['icon' => $icon, 'tone' => $tone, 'title' => $cleared ? 'Invite ' . (int) $r['id'] : $r['name'], 'muted' => $cleared,
        'sub' => $cleared ? 'Name, address and source cleared after ' . SD_COMMS_INVITE_KEEP_DAYS . ' days' : $r['email'] . ' · from ' . $r['source'],
        'meta' => $meta, 'pill' => $pill, 'extra' => $extra]) ?>
    <?php endforeach; ?>
  </div>
  <?= sdUiPager($page, $pages, static fn(int $p): string => $href(['view' => $view, 'q' => $q, 'page' => $p])) ?>
  <?php endif; ?>
</section>

<?= sdUiCard('Do not *contact*',
    '<form method="post" action="' . $self . '" class="comms-suppress">'
    . '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '"><input type="hidden" name="action" value="suppress">'
    . sdUiField('Email address', '<input class="ui-input" id="csEmail" name="suppress_email" type="email" required maxlength="190" placeholder="name@example.co.za">', 'csEmail',
        'They’ll never be invited, whoever types them in later. Only a scrambled copy of the address is kept.')
    . '<div class="comms-suppress__go">' . sdUiButton('Add to the list', null, 'secondary', 'fa-solid fa-circle-xmark', ['type' => 'submit']) . '</div>'
    . '</form>',
    'People who use the link in the email are added automatically. Add anyone who asks by phone or email.', 'comms-suppress-card') ?>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Communications';
$pageStyles  = ['/assets/css/comms.css'];
$pageScripts = ['/assets/js/comms.js'];
require_once '../../views/layout-app.php';
