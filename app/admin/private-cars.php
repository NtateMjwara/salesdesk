<?php
/**
 * SalesDesk — Admin → Private cars (0071, docs/decisions/private-sellers.md). Superadmins only.
 * Route: /app/admin/private-cars  (?view=pending|live|declined|closed, ?q=, ?id= opens one)
 *
 * Every private seller's car is checked here before buyers see it. Approve puts it live; Turn down (or Take down,
 * for a live car) needs a reason, which the seller is emailed. What to look at is listed for each car: the same
 * registration number listed before, whether the mobile is confirmed by SMS, words common in scams, a price far
 * below similar cars. Laid out like the Leads page (list, then the open car).
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/car_thumbs.php';
require_once '../../includes/price_context.php';
require_once '../../includes/car_listing.php';      // sdCarFieldOptions()
require_once '../../includes/private_sellers.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/private-cars';
$ready   = sdPrivateReady();
$views   = ['pending' => 'To check', 'live' => 'Live', 'declined' => 'Turned down', 'closed' => 'Sold or removed'];
$view    = isset($views[$_GET['view'] ?? '']) ? (string) $_GET['view'] : 'pending';
$q       = trim((string) ($_GET['q'] ?? ''));
$openId  = max(0, (int) ($_GET['id'] ?? 0));

$url = static function (array $set = []) use ($self, $view, $q): string {
    $p = array_merge(['view' => $view === 'pending' ? null : $view, 'q' => $q], $set);
    $p = array_filter($p, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return $self . ($p ? '?' . http_build_query($p) : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    validateCSRF();
    $id   = (int) ($_POST['listing_id'] ?? 0);
    $do   = (string) ($_POST['do'] ?? '');
    $back = $url(['id' => $id ?: null]);
    $res  = [false, 'Unknown action.'];
    if ($do === 'approve') {
        $res = sdPrivateApprove($id, $adminId);
        if ($res[0]) {
            $back = $url(['id' => null]);   // on to the next car to check
        }
    } elseif ($do === 'decline') {
        $res = sdPrivateDecline($id, $adminId, (string) ($_POST['reason'] ?? ''));
        if (!$res[0]) {
            $_SESSION['pc_reason'] = ['id' => $id, 'reason' => (string) ($_POST['reason'] ?? ''), 'error' => $res[1]];
        } else {
            $back = $url(['id' => null]);
        }
    } elseif ($do === 'test_sms') {
        [$ok, $err] = sdSmsSend((string) ($_POST['phone'] ?? ''), 'SalesDesk test SMS: your SMS settings work.');
        $res = [$ok, $ok ? 'Test SMS sent.' : 'The test SMS wasn’t sent: ' . $err];
        $back = $url();
    }
    $_SESSION[$res[0] ? 'flash_ok' : 'flash_error'] = $res[1];
    redirect($back);
}

$kept = isset($_SESSION['pc_reason']) && (int) ($_SESSION['pc_reason']['id'] ?? 0) === $openId ? $_SESSION['pc_reason'] : null;
unset($_SESSION['pc_reason']);

$counts = sdPrivateAdminCounts();
$rows   = $ready ? sdPrivateAdminList($view, $q) : [];
$open   = $ready && $openId > 0 ? sdPrivateListing($openId) : null;
$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$date   = static fn(?string $d, string $f = 'j M Y, H:i'): string => $d ? date($f, strtotime($d)) : '—';
$carOf  = static fn(array $r): string => trim(($r['make'] ?? '') . ' ' . ($r['model'] ?? '') . ' ' . ($r['variant'] ?? ''));
$statusPill = static fn(string $s): string => match ($s) {
    'pending'  => sdUiPill('pending', 'To check', 'amber'),
    'live'     => sdUiPill('active', 'Live', 'green'),
    'declined' => sdUiPill('declined', 'Turned down', 'red'),
    'sold'     => sdUiPill('sold', 'Sold', 'grey'),
    default    => sdUiPill('removed', 'Removed', 'grey'),
};

ob_start();
?>
<div class="lead-screen<?= $open ? ' has-detail' : '' ?>">

  <section class="lead-screen__list" aria-label="Private cars">
    <?= sdUiPageHeader('Private *cars*', 'Every private seller’s car is checked here before buyers see it. Turning one down tells the seller why.') ?>

    <?php if (!$ready): ?>
    <?= sdUiEmpty('Private sellers aren’t on yet', 'Run database update 0071 in Database updates first.', [['Database updates', '/app/admin/migrations']], 'fa-solid fa-user') ?>
    <?php else: ?>
    <?php
      $seg = [];
      foreach ($views as $k => $label) {
          $seg[$k] = ['label' => $label, 'href' => $url(['view' => $k === 'pending' ? null : $k, 'id' => null]), 'count' => $counts[$k]];
      }
    ?>
    <?= sdUiSegmented($seg, $view, 'Private cars') ?>
    <?= sdUiFilterBar(['action' => $self, 'params' => $_GET, 'search' => ['name' => 'q', 'placeholder' => 'Car, town, seller’s name or email, registration number'],
        'fields' => [], 'keep' => ['view'], 'count' => count($rows), 'noun' => ['car', 'cars']]) ?>

    <?php if (!$rows): ?>
    <?= $q !== ''
        ? sdUiEmpty('No car matches “' . $q . '”', '', [['Clear the search', $url(['q' => null, 'id' => null])]], 'fa-solid fa-magnifying-glass', 'no-results')
        : ($view === 'pending'
            ? sdUiEmpty('Nothing to check', 'When a private seller sends a car, it shows here.', [], 'fa-solid fa-circle-check', 'done')
            : sdUiEmpty('No cars here', '', [], 'fa-solid fa-car-side')) ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach ($rows as $r):
        echo sdUiRow([
            'href'   => $url(['id' => (int) $r['id']]),
            'icon'   => 'fa-solid fa-user',
            'tone'   => in_array($r['status'], ['sold', 'removed'], true) ? 'grey' : '',
            'title'  => trim($r['year'] . ' ' . $carOf($r)),
            'sub'    => sdRand($r['price']) . ' · ' . ($r['town'] ?: '—') . ' · ' . ($r['first_name'] ?: ($r['email'] ?: 'account deleted')),
            'meta'   => [$r['status'] === 'pending' ? 'Sent ' . $date($r['submitted_at']) : ($r['closed_at'] ? $date($r['closed_at'], 'j M Y') : 'Sent ' . $date($r['submitted_at'], 'j M Y'))],
            'pill'   => $statusPill((string) $r['status']),
            'active' => $open && (int) $open['listing_id'] === (int) $r['id'],
        ]);
      endforeach; ?>
    </div>
    <?php endif; ?>

    <details class="pc-sms">
      <summary>SMS settings</summary>
      <p class="ui-field__help"><?= sdSmsReady()
          ? 'An SMS provider is set up (includes/sms.config.php): sellers confirm their mobile number by SMS.'
          : 'No SMS provider is set up yet (includes/sms.config.php). Sellers’ mobile numbers are saved as not confirmed: check them before approving.' ?></p>
      <?php if (sdSmsReady()): ?>
      <form method="post" action="<?= $e($url()) ?>" class="pc-sms__form">
        <?= csrf_hidden_field() ?><input type="hidden" name="do" value="test_sms">
        <?= sdUiField('Send a test SMS to', '<input class="ui-input" type="tel" id="pcTestSms" name="phone" required placeholder="082 555 1234">', 'pcTestSms') ?>
        <?= sdUiButton('Send test SMS', null, 'secondary', 'fa-solid fa-paper-plane', ['type' => 'submit']) ?>
      </form>
      <?php endif; ?>
    </details>
    <?php endif; ?>
  </section>

  <?php if ($open):
    $flags  = sdPrivateAdminFlags($open);
    $photos = json_decode((string) $open['image_urls'], true) ?: [];
    $acc    = null;
    if (!empty($open['account_id'])) {
        $st = Database::getInstance()->prepare("SELECT first_name, email, phone, phone_verified_at, seller_since FROM buyer_accounts WHERE id = ?");
        $st->execute([(int) $open['account_id']]);
        $acc = $st->fetch() ?: null;
    }
    // A price far below similar cars on SalesDesk is a common sign of a scam.
    $ctx = sdPriceContext(['id' => (int) $open['car_id'], 'make' => $open['make'], 'model' => $open['model'], 'year' => $open['year'],
                           'price' => $open['price'], 'mileage' => $open['mileage'], 'condition_type' => 'used', 'body_type' => $open['body_type']]);
    if ($ctx && (float) $open['price'] < 0.7 * (float) $ctx['median']) {
        $flags[] = ['warn', 'The price is far below the middle price of ' . (int) $ctx['count'] . ' similar cars on SalesDesk (' . sdRand($ctx['median']) . ').'];
    }
    $st      = (string) $open['listing_status'];
    $enqs    = (int) $open['enquiry_count'];
  ?>
  <section class="lead-screen__detail" aria-label="Private car">
    <article class="lead-detail pc-detail">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= $e($url(['id' => null])) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Private cars</a>
        <div class="lead-detail__title-row">
          <h2 class="lead-detail__name"><?= $e(trim($open['year'] . ' ' . $carOf($open))) ?></h2>
          <a class="ui-iconbtn lead-detail__close" href="<?= $e($url(['id' => null])) ?>" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
        <p class="lead-detail__car"><?= $e(implode(' · ', array_filter([
            $open['mileage'] !== null ? number_format((int) $open['mileage'], 0, '.', ' ') . ' km' : '', (string) $open['transmission'],
            sdRand($open['price']), trim(($open['town'] ?? '') . ', ' . ($open['province'] ?? ''), ', '), 'sent ' . $date($open['submitted_at'])]))) ?></p>
        <div class="lead-detail__pills"><?= $statusPill($st) ?></div>
      </header>

      <div class="lead-detail__body">
        <?php if ($photos): ?>
        <div class="pc-photos">
          <?php foreach ($photos as $i => $p): ?>
          <a href="<?= $e($p) ?>" target="_blank" rel="noopener" class="pc-photo"><img src="<?= $e(sdCarThumbUrl((string) $p)) ?>" alt="Photo <?= $i + 1 ?>" width="200" height="150" loading="lazy"></a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <ul class="pc-flags">
          <?php foreach ($flags as [$lvl, $text]): ?>
          <li class="pc-flag pc-flag--<?= $lvl === 'warn' ? 'warn' : 'ok' ?>"><i class="fa-solid <?= $lvl === 'warn' ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>" aria-hidden="true"></i> <?= $e($text) ?></li>
          <?php endforeach; ?>
        </ul>

        <dl class="cl-facts">
          <div><dt>Seller</dt><dd><?= $acc ? $e(trim(($acc['first_name'] ?? '') . ' · ' . $acc['email'], ' ·')) . ($acc['seller_since'] ? ' · selling since ' . $e($date($acc['seller_since'], 'j M Y')) : '') : 'Account deleted' ?></dd></div>
          <div><dt>Mobile</dt><dd><?= $acc && $acc['phone'] ? $e($acc['phone']) . ' · ' . ($acc['phone_verified_at'] ? 'confirmed by SMS' : '<strong>not confirmed</strong>') : '—' ?></dd></div>
          <div><dt>Registration number</dt><dd><?= $e($open['reg_number'] ?: '— (cleared)') ?></dd></div>
          <div><dt>Finance</dt><dd><?= $open['finance_status'] === 'financed' ? 'Still being paid off' : 'Paid off' ?></dd></div>
          <div><dt>Service history</dt><dd><?= $e(sdCarFieldOptions()['service_history'][$open['service_history']] ?? '—') ?></dd></div>
          <div><dt>Enquiries</dt><dd><?= $enqs ?></dd></div>
          <?php if ($open['decline_reason'] && $st === 'declined'): ?>
          <div><dt>Turned down because</dt><dd><?= $e($open['decline_reason']) ?></dd></div>
          <?php endif; ?>
        </dl>
        <section class="cl-section">
          <h3 class="cl-section__title">Description</h3>
          <p class="pc-desc"><?= $open['description'] ? nl2br($e($open['description'])) : '<span class="adm-muted">No description.</span>' ?></p>
          <?php if ($st === 'live'): ?>
          <p><a href="/cars-for-sale/car/<?= $e(rawurlencode((string) $open['car_slug'])) ?>/" target="_blank" rel="noopener">See it on SalesDesk <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a></p>
          <?php endif; ?>
        </section>

        <?php if (in_array($st, ['pending', 'live'], true)): ?>
        <section class="cl-section" aria-labelledby="pcDecide">
          <h3 class="cl-section__title" id="pcDecide"><?= $st === 'pending' ? 'Your check' : 'Take it down' ?></h3>
          <?php if ($st === 'pending'): ?>
          <form method="post" action="<?= $e($url(['id' => (int) $open['listing_id']])) ?>" class="pc-approve">
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="approve"><input type="hidden" name="listing_id" value="<?= (int) $open['listing_id'] ?>">
            <?= sdUiButton('Approve: put it live', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) ?>
          </form>
          <?php endif; ?>
          <form method="post" action="<?= $e($url(['id' => (int) $open['listing_id']])) ?>" class="cl-end"
                <?= sdUiConfirmAttrs($st === 'pending' ? 'Turn this car down?' : 'Take this car down?', 'It won’t show to buyers. The seller is emailed your reason, and can change the car and send it again.', $st === 'pending' ? 'Turn down' : 'Take down') ?>>
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="decline"><input type="hidden" name="listing_id" value="<?= (int) $open['listing_id'] ?>">
            <?= sdUiField('Reason, if you turn it down', '<textarea class="ui-input" id="pcReason" name="reason" rows="3" required minlength="5" maxlength="' . SD_PRIVATE_DECLINE_MAX . '" placeholder="e.g. Please add a photo of the dashboard showing the mileage.">' . $e($kept['reason'] ?? '') . '</textarea>',
                'pcReason', 'The seller is emailed this, word for word.', (string) ($kept['error'] ?? '')) ?>
            <?= sdUiButton($st === 'pending' ? 'Turn down' : 'Take down', null, 'danger', 'fa-solid fa-xmark', ['type' => 'submit']) ?>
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
$pageTitle   = 'Private cars | Admin';
$pageStyles  = ['/assets/css/admin.css', '/assets/css/crm.css', '/assets/css/client-locks.css', '/assets/css/private-cars.css'];
require_once '../../views/layout-app.php';
