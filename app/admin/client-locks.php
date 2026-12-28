<?php
/**
 * SalesDesk — Admin → Client locks (0067, docs/decisions/client-locks.md). Superadmins only (Sfiso, 13 Dec 2026).
 * Route: /app/admin/client-locks  (?view=active|ended, ?q=, ?id= opens one, ?page=)
 *
 * Which buyers are locked to which broker, and until when. Look a buyer up by phone number or email address (locks
 * keep only hashes, so that's the way to find one), or by broker, desk, buyer first name or car. A superadmin can end
 * a lock early with a reason; the broker is told, with the reason. Laid out like the Leads page.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/crm.php';             // sdLeadStatusPill()
require_once '../../includes/dealer_context.php';  // sdWorkspaceLink()
require_once '../../includes/client_locks.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/client-locks';
$ready   = sdClientLocksReady();
$view    = isset(SD_CLIENT_LOCK_VIEWS[$_GET['view'] ?? '']) ? (string) $_GET['view'] : 'active';
$q       = trim((string) ($_GET['q'] ?? ''));
$page    = max(1, (int) ($_GET['page'] ?? 1));
$openId  = max(0, (int) ($_GET['id'] ?? 0));

$url = static function (array $set = []) use ($self, $view, $q, $page): string {
    $p = array_merge(['view' => $view === 'active' ? null : $view, 'q' => $q, 'page' => $page > 1 ? $page : null], $set);
    $p = array_filter($p, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return $self . ($p ? '?' . http_build_query($p) : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $lockId = (int) ($_POST['lock_id'] ?? 0);
    $reason = (string) ($_POST['reason'] ?? '');
    $back   = $url(['id' => $lockId ?: null]);
    if (($_POST['do'] ?? '') === 'release' && $lockId > 0) {
        $_SESSION['cl_release_form'] = ['id' => $lockId, 'reason' => $reason];   // kept through the step-up and errors
        sdRequireStepUp($back, 'Confirm it’s you, then press End lock early again. Nothing was changed.');
        [$ok, $msg] = sdClientLockRelease($lockId, $adminId, $reason);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        if ($ok) {
            unset($_SESSION['cl_release_form']);
        } else {
            $_SESSION['cl_release_form']['error'] = $msg;
        }
    }
    redirect($back);
}

$kept = isset($_SESSION['cl_release_form']) && (int) ($_SESSION['cl_release_form']['id'] ?? 0) === $openId ? $_SESSION['cl_release_form'] : null;
unset($_SESSION['cl_release_form']);

$counts = $ready ? sdClientLocksAdminCounts() : ['active' => 0, 'ended' => 0];
$list   = $ready ? sdClientLocksAdminList($view, $q, $page) : ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
$open   = $ready && $openId > 0 ? sdClientLockAdminGet($openId) : null;
$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$date   = static fn(?string $d, string $f = 'j M Y'): string => $d ? date($f, strtotime($d)) : '—';
$person = static fn(array $r): string => trim(($r['broker_first'] ?? '') . ' ' . ($r['broker_last'] ?? '')) ?: (string) $r['broker_email'];
$carOf  = static fn(array $r): string => trim(($r['year'] ?? '') . ' ' . ($r['make'] ?? '') . ' ' . ($r['model'] ?? ''));
$statePill = static fn(array $r): string => match (sdClientLockState($r)) {
    'active'   => sdUiPill('active', 'Locked', 'teal'),
    'released' => sdUiPill('released', 'Ended early', 'amber'),
    default    => sdUiPill('expired', 'Ran out', 'grey'),
};

ob_start();
?>
<div class="lead-screen<?= $open ? ' has-detail' : '' ?>">

  <section class="lead-screen__list" aria-label="Client locks">
    <?= sdUiPageHeader('Client *locks*', 'Buyers who are a broker’s client: their commission enquiries through any other desk, or straight on SalesDesk, go to that broker for 6 months from their latest enquiry.') ?>

    <?php if (!$ready): ?>
    <?= sdUiEmpty('Client locks aren’t on yet', 'Run database update 0067 in Database updates first.', [['Database updates', '/app/admin/migrations']], 'fa-solid fa-lock') ?>
    <?php else: ?>
    <?php
      $seg = [];
      foreach (SD_CLIENT_LOCK_VIEWS as $k => $label) {
          $seg[$k] = ['label' => $label, 'href' => $url(['view' => $k === 'active' ? null : $k, 'page' => null, 'id' => null]), 'count' => $counts[$k]];
      }
    ?>
    <?= sdUiSegmented($seg, $view, 'Client locks') ?>
    <?= sdUiFilterBar(['action' => $self, 'params' => $_GET, 'search' => ['name' => 'q', 'placeholder' => 'Buyer’s phone or email, broker, desk or car'],
        'fields' => [], 'keep' => ['view'], 'count' => $list['total'], 'noun' => ['lock', 'locks']]) ?>
    <?php if ($view === 'ended'): ?>
    <p class="adm-muted cl-note">Locks that ran out or were ended early. They’re removed every Sunday by the POPIA clean-up; the audit log keeps the record.</p>
    <?php endif; ?>

    <?php if (!$list['rows']): ?>
    <?= $q !== ''
        ? sdUiEmpty('No lock matches “' . $q . '”', 'A phone number or email finds a buyer only if they’re locked to a broker. Try the broker’s name or desk.', [['Clear the search', $url(['q' => null, 'page' => null, 'id' => null])]], 'fa-solid fa-magnifying-glass', 'no-results')
        : ($view === 'active'
            ? sdUiEmpty('No buyer is locked yet', 'When a buyer confirms an enquiry made through a broker’s desk or link, they show here.', [], 'fa-solid fa-lock')
            : sdUiEmpty('Nothing ended', 'Locks that run out or are ended early show here until Sunday’s clean-up.', [], 'fa-solid fa-circle-check', 'done')) ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach ($list['rows'] as $r):
        $car  = $carOf($r);
        $meta = [sdClientLockState($r) === 'active' ? 'Until ' . $date($r['expires_at']) : ($r['released_at'] ? 'Ended ' . $date($r['released_at']) : 'Ran out ' . $date($r['expires_at']))];
        if ((int) $r['came_back'] > 0) {
            $meta[] = 'Came back ' . (int) $r['came_back'] . ((int) $r['came_back'] === 1 ? ' time' : ' times');
        }
        echo sdUiRow([
            'href'   => $url(['id' => (int) $r['id']]),
            'icon'   => 'fa-solid fa-lock',
            'tone'   => sdClientLockState($r) === 'active' ? '' : 'grey',
            'title'  => sdClientLockBuyerFirst($r) . ' → ' . $person($r),
            'sub'    => ($r['desk_name'] ?? '') !== '' ? $r['desk_name'] . ($car !== '' ? ' · first enquiry: ' . $car : '') : $car,
            'meta'   => $meta,
            'pill'   => $statePill($r),
            'active' => $open && (int) $open['id'] === (int) $r['id'],
        ]);
      endforeach; ?>
    </div>
    <?= sdUiPager($list['page'], $list['pages'], static fn(int $p): string => $url(['page' => $p > 1 ? $p : null, 'id' => null])) ?>
    <?php endif; ?>
    <?php if ($openId > 0 && !$open): ?>
    <p class="ui-field__help cl-note">That lock wasn’t found. It may have been removed after it ended.</p>
    <?php endif; ?>
    <?php endif; ?>
  </section>

  <?php if ($open):
    $state  = sdClientLockState($open);
    $leads  = sdClientLockAdminLeads($open);
    $buyer  = sdClientLockBuyerFirst($open);
    $broker = $person($open);
    $by     = array_filter([$open['phone_hash'] ? 'phone number' : null, $open['email_hash'] ? 'email address' : null]);
    $reason = $state === 'released' ? sdClientLockReleaseReason((int) $open['id']) : '';
  ?>
  <section class="lead-screen__detail" aria-label="Client lock">
    <article class="lead-detail cl-detail">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= $e($url(['id' => null])) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Client locks</a>
        <div class="lead-detail__title-row">
          <h2 class="lead-detail__name"><?= $e($buyer) ?> <span class="cl-detail__to">is <?= $state === 'active' ? '' : 'no longer ' ?><?= $e($broker) ?>’s client</span></h2>
          <a class="ui-iconbtn lead-detail__close" href="<?= $e($url(['id' => null])) ?>" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
        <p class="lead-detail__car"><?= ($open['started_via'] ?? 'lead') === 'signup' ? 'Started when they signed up for a SalesDesk account, after this broker’s link or desk brought them, or on the desk itself.'
            : ($carOf($open) !== '' ? $e('First enquiry: ' . $carOf($open) . ' · ' . ($open['dealer_name'] ?? '')) : 'The first lead was removed.') ?></p>
        <div class="lead-detail__pills"><?= $statePill($open) ?></div>
      </header>

      <div class="lead-detail__body">
        <dl class="cl-facts">
          <div><dt>Broker</dt><dd><a href="/app/admin/users-view?id=<?= (int) $open['broker_id'] ?>"><?= $e($broker) ?></a><?= $open['broker_status'] !== 'active' ? ' ' . sdUiPill('off', ucfirst((string) $open['broker_status']), 'red') : '' ?></dd></div>
          <div><dt>Desk</dt><dd><?= $e($open['desk_name'] ?? '—') ?></dd></div>
          <div><dt>Locked since</dt><dd><?= $date($open['started_at'], 'j M Y, H:i') ?></dd></div>
          <div><dt>Latest enquiry</dt><dd><?= $date($open['last_enquiry_at'], 'j M Y, H:i') ?></dd></div>
          <?php if ($state === 'active'): ?>
          <div><dt>Locked until</dt><dd><?= $date($open['expires_at']) ?></dd></div>
          <?php elseif ($state === 'released'): ?>
          <div><dt>Ended early</dt><dd><?= $date($open['released_at'], 'j M Y, H:i') ?><?= $open['released_by_first'] ? ' by ' . $e($open['released_by_first']) : '' ?></dd></div>
          <?php else: ?>
          <div><dt>Ran out</dt><dd><?= $date($open['expires_at']) ?></dd></div>
          <?php endif; ?>
          <div><dt>Came back</dt><dd><?= (int) $open['came_back'] ?> <?= (int) $open['came_back'] === 1 ? 'enquiry' : 'enquiries' ?> through another desk or SalesDesk</dd></div>
          <div><dt>Recognised by</dt><dd><?= $e(ucfirst(implode(' or ', $by)) ?: '—') ?></dd></div>
        </dl>
        <?php if ($reason !== ''): ?>
        <p class="cl-reason"><strong>Reason given:</strong> <?= $e($reason) ?></p>
        <?php endif; ?>

        <section class="cl-section" aria-labelledby="clLeads">
          <h3 class="cl-section__title" id="clLeads">Leads</h3>
          <?php if (!$leads): ?>
          <p class="ui-field__help"><?= ($open['started_via'] ?? 'lead') === 'signup' ? 'No enquiries yet.' : 'No leads left: they may have been removed.' ?></p>
          <?php else: ?>
          <div class="ui-list">
            <?php foreach ($leads as $l):
              echo sdUiRow([
                  'href'  => sdWorkspaceLink((int) $l['dealer_id'], '/app/dealer/leads?id=' . (int) $l['id']),
                  'title' => trim("{$l['year']} {$l['make']} {$l['model']}"),
                  'sub'   => (string) $l['dealer_name'],
                  'meta'  => [$date($l['created_at']), (int) $l['id'] === (int) $open['started_lead_id'] ? 'Started the lock' : 'Came back through the lock'],
                  'pill'  => sdLeadStatusPill((string) $l['status']),
              ]);
            endforeach; ?>
          </div>
          <?php endif; ?>
        </section>

        <?php if ($state === 'active'): ?>
        <section class="cl-section" aria-labelledby="clEnd">
          <h3 class="cl-section__title" id="clEnd">End this lock early</h3>
          <form method="post" action="<?= $e($url(['id' => (int) $open['id']])) ?>" class="cl-end"
                <?= sdUiConfirmAttrs('End this client lock?', $buyer . ' stops being ' . $broker . '’s client now. ' . $broker . ' is told, with your reason.', 'End lock') ?>>
            <?= csrf_hidden_field() ?>
            <input type="hidden" name="do" value="release">
            <input type="hidden" name="lock_id" value="<?= (int) $open['id'] ?>">
            <?= sdUiField('Reason', '<textarea class="ui-input" id="clReason" name="reason" rows="3" required minlength="5" maxlength="' . SD_CLIENT_LOCK_REASON_MAX . '">' . $e($kept['reason'] ?? '') . '</textarea>',
                'clReason', 'The broker is told, with this reason. Their leads with this buyer stay theirs; the buyer’s next enquiries go to the desk or link they use.', (string) ($kept['error'] ?? '')) ?>
            <?= sdUiButton('End lock early', null, 'danger', 'fa-solid fa-xmark', ['type' => 'submit']) ?>
          </form>
        </section>
        <?php endif; ?>
      </div>
    </article>
  </section>
  <?php endif; ?>

</div>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Client locks | Admin';
$pageStyles  = ['/assets/css/admin.css', '/assets/css/crm.css', '/assets/css/client-locks.css'];
require_once '../../views/layout-app.php';
