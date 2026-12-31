<?php
/**
 * SalesDesk — Admin → Private cars (0071, docs/decisions/private-sellers.md). Superadmins only.
 * Route: /app/admin/private-cars  (?view=pending|live|declined|closed, ?q=, ?id= opens one)
 *
 * Every private seller's car is checked here before buyers see it. Approve puts it live; Turn down (or Take down,
 * for a live car) needs a reason, which the seller is emailed. What to look at is listed for each car: the same
 * registration number listed before, a dealership car like it, the seller's other cars, words common in scams, a price far
 * below similar cars. Laid out like the Leads page (list, then the open car).
 * 0073 (phase 3): Reports (?view=reports, ?report= opens one): what a buyer or seller reported, the reported
 * conversation (only that one), "Close the conversation" and "Mark done" with a note. A trade-in shows which
 * dealership has the 48-hour first look, which starts when it's approved.
 * 0085 (phase 4): warning signs, flag only (the mobile number on other accounts, many cars sold in 90 days, a photo
 * matching another car on SalesDesk: includes/private_checks.php), "N warning signs" on cars to check, "Suggest a
 * dealership account" (an email, once per seller), and Did it sell? (?view=figures: sellers' answers, last 90 days).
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
require_once '../../includes/private_offers.php';   // 0072
require_once '../../includes/private_messages.php'; // 0073: reports
require_once '../../includes/private_tools.php';    // 0073: trade-ins
require_once '../../includes/private_checks.php';   // 0085: warning signs, suggest a dealership account, Did it sell?

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/private-cars';
$ready   = sdPrivateReady();
$views   = ['pending' => 'To check', 'live' => 'Live', 'declined' => 'Turned down', 'closed' => 'Sold or removed'];
$p3      = sdPrivatePhase3Ready();
if ($p3) {
    $views['reports'] = 'Reports';
}
$p4 = sdPrivatePhase4Ready();
if ($p4) {
    $views['figures'] = 'Did it sell?';
}
$view    = isset($views[$_GET['view'] ?? '']) ? (string) $_GET['view'] : 'pending';
$q       = trim((string) ($_GET['q'] ?? ''));
$openId  = in_array($view, ['reports', 'figures'], true) ? 0 : max(0, (int) ($_GET['id'] ?? 0));
$reportId = $view === 'reports' ? max(0, (int) ($_GET['report'] ?? 0)) : 0;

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
    } elseif ($do === 'report' && $p3) {
        $rid  = (int) ($_POST['report_id'] ?? 0);
        $res  = sdPrivateReportHandle($rid, $adminId, (string) ($_POST['outcome'] ?? ''), !empty($_POST['close_thread']));
        $back = $self . '?view=reports&report=' . $rid;
    } elseif ($do === 'suggest_dealer' && $p4) {
        $res = sdPrivateSuggestDealer($id, $adminId);
    } elseif ($do === 'decline') {
        $res = sdPrivateDecline($id, $adminId, (string) ($_POST['reason'] ?? ''));
        if (!$res[0]) {
            $_SESSION['pc_reason'] = ['id' => $id, 'reason' => (string) ($_POST['reason'] ?? ''), 'error' => $res[1]];
        } else {
            $back = $url(['id' => null]);
        }
    }
    $_SESSION[$res[0] ? 'flash_ok' : 'flash_error'] = $res[1];
    redirect($back);
}

$kept = isset($_SESSION['pc_reason']) && (int) ($_SESSION['pc_reason']['id'] ?? 0) === $openId ? $_SESSION['pc_reason'] : null;
unset($_SESSION['pc_reason']);

$counts = sdPrivateAdminCounts();
if ($p3) {
    $counts['reports'] = sdPrivateReportCount();
}
$counts['figures'] = null;
$rows    = $ready && !in_array($view, ['reports', 'figures'], true) ? sdPrivateAdminList($view, $q) : [];
$figures = $p4 && $view === 'figures' ? sdPrivateSoldFigures() : null;
$reports = $p3 && $view === 'reports' ? sdPrivateReports() : [];
$report  = $reportId ? sdPrivateReportRow($reportId) : null;
$reasonText = static fn(array $r): string => SD_PREPORT_REASONS[$r['by_role']][$r['reason']] ?? $r['reason'];
$open   = $ready && $openId > 0 ? sdPrivateListing($openId) : null;
$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$date   = static fn(?string $d, string $f = 'j M Y, H:i'): string => $d ? date($f, strtotime($d)) : '—';
$carOf  = static fn(array $r): string => trim(($r['make'] ?? '') . ' ' . ($r['model'] ?? '') . ' ' . ($r['variant'] ?? ''));
$statusPill = static fn(string $s): string => match ($s) {
    'pending'  => sdUiPill('pending', 'To check', 'amber'),
    'live'     => sdUiPill('active', 'Live', 'green'),
    'declined' => sdUiPill('declined', 'Turned down', 'red'),
    'sold'     => sdUiPill('sold', 'Sold', 'grey'),
    'hidden'   => sdUiPill('hidden', 'Hidden: no answer', 'amber'),          // 0072: still for sale? not answered
    'reserved' => sdUiPill('reserved', 'Offer accepted', 'blue'),            // 0072: a dealership is inspecting it
    default    => sdUiPill('removed', 'Removed', 'grey'),
};
// 0072: how the seller sells it, and the dealerships' offers.
$offersOn = function_exists('sdPrivateOffersReady') && sdPrivateOffersReady();
$audText  = static fn(?string $a): string => SD_PRIVATE_AUDIENCES[$a ?? 'buyers'] ?? '';

ob_start();
?>
<div class="lead-screen<?= $open || $report ? ' has-detail' : '' ?>">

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
    <?php if ($view === 'figures'):
        $fTotal = array_sum($figures);
        $fAnswered = $fTotal - $figures['none'];
        $pct = static fn(int $n, int $of): string => $of > 0 ? round($n * 100 / $of) . '% of answers' : ''; ?>
    <p class="adm-muted pc-figures__lead">Private cars taken off SalesDesk in the last <?= SD_PCHECK_FIGURE_DAYS ?> days, by what their sellers answered to “Did it sell?”. Only SalesDesk sees these answers.</p>
    <?php if ($fTotal === 0): ?>
    <?= sdUiEmpty('Nothing yet', 'When sellers take cars off SalesDesk, their answers show here.', [], 'fa-solid fa-chart-column') ?>
    <?php else: ?>
    <div class="ui-stats">
      <?= sdUiStat((string) ($figures['buyer'] + $figures['dealer']), 'Sold through SalesDesk', $pct($figures['buyer'] + $figures['dealer'], $fAnswered), null, 'green') ?>
      <?= sdUiStat((string) $figures['buyer'], 'To a buyer met on SalesDesk', $pct($figures['buyer'], $fAnswered)) ?>
      <?= sdUiStat((string) $figures['dealer'], 'To a dealership through SalesDesk', $pct($figures['dealer'], $fAnswered)) ?>
      <?= sdUiStat((string) $figures['elsewhere'], 'Sold somewhere else', $pct($figures['elsewhere'], $fAnswered)) ?>
      <?= sdUiStat((string) $figures['keep'], 'Not selling any more', $pct($figures['keep'], $fAnswered)) ?>
      <?= sdUiStat((string) $figures['none'], 'No answer', 'Taken off another way: the still-for-sale email, Admin, or before the question') ?>
    </div>
    <?php endif; ?>
    <?php elseif ($view === 'reports'): ?>
    <?php if (!$reports): ?>
    <?= sdUiEmpty('No reports', 'When a buyer reports a car, or a seller reports a buyer, it shows here.', [], 'fa-solid fa-flag', 'done') ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach ($reports as $r):
        echo sdUiRow([
            'href'   => $self . '?view=reports&report=' . (int) $r['id'],
            'icon'   => 'fa-solid fa-flag',
            'tone'   => $r['status'] === 'open' ? '' : 'grey',
            'title'  => trim($r['year'] . ' ' . $carOf($r)),
            'sub'    => ($r['by_role'] === 'buyer' ? 'A buyer reported the car: ' : 'The seller reported a buyer: ') . $reasonText($r),
            'meta'   => [$date($r['created_at'])],
            'pill'   => $r['status'] === 'open' ? sdUiPill('open', 'To look at', 'amber') : sdUiPill('done', 'Done', 'grey'),
            'active' => $report && (int) $report['id'] === (int) $r['id'],
        ]);
      endforeach; ?>
    </div>
    <?php endif; ?>
    <?php else: ?>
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
        // 0085: warning signs on cars to check (fingerprints already made; the car's own are made when it's opened).
        $signs = $p4 && $view === 'pending' ? sdPrivateWarningSigns($r, false)['count'] : 0;
        echo sdUiRow([
            'href'   => $url(['id' => (int) $r['id']]),
            'icon'   => 'fa-solid fa-user',
            'tone'   => in_array($r['status'], ['sold', 'removed'], true) ? 'grey' : '',
            'title'  => trim($r['year'] . ' ' . $carOf($r)),
            'sub'    => sdRand($r['price']) . ' · ' . ($r['town'] ?: '—') . ' · ' . ($r['first_name'] ?: ($r['email'] ?: 'account deleted')),
            'meta'   => [$r['status'] === 'pending' ? 'Sent ' . $date($r['submitted_at']) : ($r['closed_at'] ? $date($r['closed_at'], 'j M Y') : 'Sent ' . $date($r['submitted_at'], 'j M Y'))],
            'pill'   => ($signs > 0 ? sdUiPill('signs', $signs . ' warning sign' . ($signs === 1 ? '' : 's'), 'red') . ' ' : '') . $statusPill((string) $r['status']),
            'active' => $open && (int) $open['listing_id'] === (int) $r['id'],
        ]);
      endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; /* reports / cars */ ?>

    <?php endif; ?>
  </section>

  <?php if ($report):
    $thrRows = !empty($report['thread_id']) ? sdPrivateThreadMessages((int) $report['thread_id']) : [];
    $thrSt   = null;
    if (!empty($report['thread_id'])) {
        $s = Database::getInstance()->prepare("SELECT t.status, t.buyer_name, ba.first_name AS seller_name FROM private_threads t
                                               JOIN private_listings pl ON pl.id = t.listing_id LEFT JOIN buyer_accounts ba ON ba.id = pl.account_id WHERE t.id = ?");
        $s->execute([(int) $report['thread_id']]);
        $thrSt = $s->fetch() ?: null;
    }
  ?>
  <section class="lead-screen__detail" aria-label="Report">
    <article class="lead-detail pc-detail">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= $e($self . '?view=reports') ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Reports</a>
        <div class="lead-detail__title-row">
          <h2 class="lead-detail__name"><?= $e($report['by_role'] === 'buyer' ? 'Report on a car' : 'Report on a buyer') ?></h2>
          <a class="ui-iconbtn lead-detail__close" href="<?= $e($self . '?view=reports') ?>" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
        <p class="lead-detail__car"><?= $e(trim($report['year'] . ' ' . $carOf($report))) ?> · reported <?= $e($date($report['created_at'])) ?></p>
        <div class="lead-detail__pills"><?= $report['status'] === 'open' ? sdUiPill('open', 'To look at', 'amber') : sdUiPill('done', 'Done', 'grey') ?> <?= $statusPill((string) $report['listing_status']) ?></div>
      </header>
      <div class="lead-detail__body">
        <dl class="cl-facts">
          <div><dt>What’s wrong</dt><dd><strong><?= $e($reasonText($report)) ?></strong></dd></div>
          <div><dt>More detail</dt><dd><?= $report['detail'] !== null && $report['detail'] !== '' ? nl2br($e($report['detail'])) : '<span class="adm-muted">None</span>' ?></dd></div>
          <div><dt>Reported by</dt><dd><?= $e(($report['by_role'] === 'buyer' ? 'A buyer' : 'The seller') . ($report['reporter_name'] ? ', ' . $report['reporter_name'] : '')) ?><?= $report['reporter_email'] ? ' · ' . $e($report['reporter_email']) : '' ?></dd></div>
          <div><dt>The car</dt><dd><a href="<?= $e($self . '?view=' . (in_array($report['listing_status'], ['live', 'hidden', 'reserved'], true) ? 'live' : ($report['listing_status'] === 'pending' ? 'pending' : 'closed')) . '&id=' . (int) $report['listing_id']) ?>">Open it in Private cars</a> (to take it down, with a reason the seller is told)</dd></div>
          <?php if ($report['status'] === 'done'): ?>
          <div><dt>Handled</dt><dd><?= $e($date($report['handled_at'])) ?><?= $report['outcome'] ? ': ' . $e($report['outcome']) : '' ?></dd></div>
          <?php endif; ?>
        </dl>

        <?php if ($thrRows): ?>
        <section class="cl-section" aria-labelledby="pcThread">
          <h3 class="cl-section__title" id="pcThread">The conversation<?= $thrSt && $thrSt['status'] === 'closed' ? ' (closed)' : '' ?></h3>
          <ol class="pc-thread">
            <?php foreach ($thrRows as $m): ?>
            <li class="pc-thread__m pc-thread__m--<?= $e($m['sender']) ?>">
              <span class="pc-thread__who"><?= $e($m['sender'] === 'system' ? 'SalesDesk' : ($m['sender'] === 'buyer' ? 'Buyer' . ($thrSt && $thrSt['buyer_name'] ? ' (' . $thrSt['buyer_name'] . ')' : '') : 'Seller' . ($thrSt && $thrSt['seller_name'] ? ' (' . $thrSt['seller_name'] . ')' : ''))) ?> · <?= $e($date($m['created_at'])) ?><?= (int) $m['flagged'] === 1 ? ' · flagged' : '' ?></span>
              <span class="pc-thread__text"><?= nl2br($e($m['body'])) ?></span>
            </li>
            <?php endforeach; ?>
          </ol>
        </section>
        <?php elseif (!empty($report['thread_id'])): ?>
        <p class="adm-muted">The conversation has been deleted.</p>
        <?php endif; ?>

        <?php if ($report['status'] === 'open' || ($thrSt && $thrSt['status'] === 'open')): ?>
        <section class="cl-section" aria-labelledby="pcHandle">
          <h3 class="cl-section__title" id="pcHandle">What you did</h3>
          <form method="post" action="<?= $e($self . '?view=reports&report=' . (int) $report['id']) ?>" class="pc-report-form">
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="report"><input type="hidden" name="report_id" value="<?= (int) $report['id'] ?>">
            <?php if ($report['status'] === 'open'): ?>
            <?= sdUiField('A note for the record (optional)', '<textarea class="ui-input" id="pcOutcome" name="outcome" rows="2" maxlength="300" placeholder="e.g. Took the car down: the photos are from another listing."></textarea>', 'pcOutcome', 'Neither side is told who reported whom.') ?>
            <?php endif; ?>
            <?php if ($thrSt && $thrSt['status'] === 'open'): ?>
            <label class="pc-check"><input type="checkbox" name="close_thread" value="1"> Close the conversation (both sides see “SalesDesk closed this conversation”)</label>
            <?php endif; ?>
            <?= sdUiButton($report['status'] === 'open' ? 'Mark done' : 'Close the conversation', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) ?>
          </form>
        </section>
        <?php endif; ?>
      </div>
    </article>
  </section>
  <?php endif; ?>

  <?php if ($open):
    $flags  = sdPrivateAdminFlags($open);
    $photos = json_decode((string) $open['image_urls'], true) ?: [];
    $acc    = null;
    if (!empty($open['account_id'])) {
        $st = Database::getInstance()->prepare("SELECT first_name, email, phone, seller_since FROM buyer_accounts WHERE id = ?");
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

        <?php if ($p4):
            $signs = sdPrivateWarningSigns($open);
            $suggested = sdPrivateDealerSuggestedAt($open); ?>
        <section class="cl-section pc-signs" aria-labelledby="pcSigns">
          <h3 class="cl-section__title" id="pcSigns"><?= $signs['count'] ? $signs['count'] . ' warning sign' . ($signs['count'] === 1 ? '' : 's') : 'No warning signs' ?></h3>
          <p class="adm-muted">Signs that the seller may be a dealer or a scam. They flag only: you decide.</p>
          <ul class="pc-flags">
            <?php if ($signs['linked']): ?>
            <li class="pc-flag pc-flag--warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
              <span>The same mobile number is on <?= count($signs['linked']) ?> other account<?= count($signs['linked']) === 1 ? '' : 's' ?>:
              <?= $e(implode('; ', array_map(static fn($a) => trim(($a['first_name'] ?: 'no name') . ', ' . $a['email']) . ' (' . (int) $a['cars'] . ' car' . ((int) $a['cars'] === 1 ? '' : 's') . ')', $signs['linked']))) ?></span></li>
            <?php endif; ?>
            <?php if ($signs['sold']): ?>
            <li class="pc-flag pc-flag--warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
              <span><?= (int) $signs['sold'] ?> private cars sold in the last <?= SD_PCHECK_SOLD_DAYS ?> days<?= $signs['linked'] ? ', across these accounts' : '' ?>.</span></li>
            <?php endif; ?>
            <?php foreach ($signs['photos'] as $pm): ?>
            <li class="pc-flag pc-flag--warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
              <span>A photo matches <a href="<?= $e($pm['url']) ?>"<?= $pm['private'] ? '' : ' target="_blank" rel="noopener"' ?>><?= $e($pm['title']) ?></a>, from <?= $e($pm['who']) ?> (listed <?= $e($pm['listed']) ?><?= $pm['status'] === 'sold' ? ', sold' : '' ?>).</span></li>
            <?php endforeach; ?>
            <?php if (!$signs['count']): ?>
            <li class="pc-flag pc-flag--ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> No other account shares the mobile number, no run of sales, and no photo matches another car on SalesDesk.</li>
            <?php endif; ?>
          </ul>
          <?php if ($signs['count'] && !empty($open['account_id'])): ?>
          <?php if ($suggested): ?>
          <p class="adm-muted">A dealership account was suggested to this seller on <?= $e(sdLocalTime($suggested, 'j M Y')) ?>.</p>
          <?php else: ?>
          <form method="post" action="<?= $e($url(['id' => (int) $open['listing_id']])) ?>"
                <?= sdUiConfirmAttrs('Suggest a dealership account?', 'We email the seller once, saying private sellers can have ' . SD_PRIVATE_MAX_CARS . ' cars at a time and that dealerships list all their stock. Nothing changes on the car.', 'Send the email') ?>>
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="suggest_dealer"><input type="hidden" name="listing_id" value="<?= (int) $open['listing_id'] ?>">
            <?= sdUiButton('Suggest a dealership account', null, 'secondary', 'fa-solid fa-building-user', ['type' => 'submit']) ?>
          </form>
          <?php endif; ?>
          <?php endif; ?>
        </section>
        <?php endif; ?>

        <dl class="cl-facts">
          <div><dt>Seller</dt><dd><?= $acc ? $e(trim(($acc['first_name'] ?? '') . ' · ' . $acc['email'], ' ·')) . ($acc['seller_since'] ? ' · selling since ' . $e($date($acc['seller_since'], 'j M Y')) : '') : 'Account deleted' ?></dd></div>
          <div><dt>Mobile</dt><dd><?= $acc && $acc['phone'] ? '<a href="tel:' . $e(preg_replace('/\D/', '', (string) $acc['phone'])) . '">' . $e($acc['phone']) . '</a>' : '—' ?></dd></div>
          <div><dt>Registration number</dt><dd><?= $e($open['reg_number'] ?: '— (cleared)') ?></dd></div>
          <div><dt>Finance</dt><dd><?= $open['finance_status'] === 'financed' ? 'Still being paid off' : 'Paid off' ?></dd></div>
          <div><dt>Service history</dt><dd><?= $e(sdCarFieldOptions()['service_history'][$open['service_history']] ?? '—') ?></dd></div>
          <div><dt>Enquiries</dt><dd><?= $enqs ?></dd></div>
          <?php if ($p3 && !empty($open['trade_in_dealer_id'])):
              $tdn = Database::getInstance()->prepare("SELECT company_name FROM dealers WHERE id = ?");
              $tdn->execute([(int) $open['trade_in_dealer_id']]); ?>
          <div><dt>Trade-in</dt><dd>From an enquiry with <?= $e((string) $tdn->fetchColumn()) ?>. <?= empty($open['first_look_until'])
              ? 'They see it alone for ' . SD_PRIVATE_FIRST_LOOK_HOURS . ' hours from your approval, then other dealerships do.'
              : (strtotime((string) $open['first_look_until']) > time() ? 'Their first look ends ' . $e($date($open['first_look_until'])) . '.' : 'Their first look ended ' . $e($date($open['first_look_until'])) . '.') ?></dd></div>
          <?php endif; ?>
          <?php if ($offersOn): $pcOffers = sdPrivateSellerOffers((int) $open['listing_id']); ?>
          <div><dt>Selling to</dt><dd><?= $e($audText($open['audience'] ?? 'buyers')) ?></dd></div>
          <div><dt>Dealership offers</dt><dd><?= $pcOffers ? $e(implode('; ', array_map(static fn($o) => sdRand($o['amount']) . ' from ' . $o['company_name'] . ' (' . $o['label'] . ')', $pcOffers))) : 'None' ?></dd></div>
          <?php endif; ?>
          <?php if ($p4 && in_array($st, ['sold', 'removed'], true)): ?>
          <div><dt>Did it sell?</dt><dd><?= $e(isset($open['sold_via'], SD_PRIVATE_SOLD_VIA[$open['sold_via']]) ? SD_PRIVATE_SOLD_VIA[$open['sold_via']][0] : 'No answer') ?></dd></div>
          <?php endif; ?>
          <?php if ($open['decline_reason'] && $st === 'declined'): ?>
          <div><dt>Turned down because</dt><dd><?= $e($open['decline_reason']) ?></dd></div>
          <?php endif; ?>
        </dl>
        <section class="cl-section">
          <h3 class="cl-section__title">Description</h3>
          <p class="pc-desc"><?= $open['description'] ? nl2br($e($open['description'])) : '<span class="adm-muted">No description.</span>' ?></p>
          <?php if ($st === 'live' && ($open['audience'] ?? 'buyers') !== 'offers'): ?>
          <p><a href="/cars-for-sale/car/<?= $e(rawurlencode((string) $open['car_slug'])) ?>/" target="_blank" rel="noopener">See it on SalesDesk <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a></p>
          <?php endif; ?>
        </section>

        <?php if (in_array($st, ['pending', 'live', 'hidden'], true)): ?>
        <section class="cl-section" aria-labelledby="pcDecide">
          <h3 class="cl-section__title" id="pcDecide"><?= $st === 'pending' ? 'Your check' : 'Take it down' ?></h3>
          <?php if ($st === 'pending'): ?>
          <form method="post" action="<?= $e($url(['id' => (int) $open['listing_id']])) ?>" class="pc-approve">
            <?= csrf_hidden_field() ?><input type="hidden" name="do" value="approve"><input type="hidden" name="listing_id" value="<?= (int) $open['listing_id'] ?>">
            <?= sdUiButton($p3 && !empty($open['trade_in_dealer_id']) ? 'Approve: start the 48-hour first look' : 'Approve: put it live', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) ?>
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
