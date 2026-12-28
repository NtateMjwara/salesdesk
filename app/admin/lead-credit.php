<?php
/**
 * SalesDesk — Admin → Lead credit (0081, docs/decisions/broker-memory.md). Superadmins only.
 * Route: /app/admin/lead-credit  (?basis=, ?q=, ?id= opens a lead, ?page=)
 *
 * How each lead was credited, and the proof: which broker brought the buyer, how and when, every arrival through a
 * broker before the enquiry, and the desk (or SalesDesk) they enquired on. For settling a dispute between brokers.
 * Read only: attribution is locked on the lead. Laid out like the Leads page.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/ui.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/dealer_context.php';  // sdWorkspaceLink()
require_once '../../includes/broker_memory.php';

applyCachePolicy('auth');
requireSuperadmin();

$self   = '/app/admin/lead-credit';
$ready  = sdMemReady();
$basis  = is_string($_GET['basis'] ?? null) && isset(SD_MEM_BASIS[$_GET['basis']]) ? $_GET['basis'] : '';
$q      = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$page   = max(1, (int) ($_GET['page'] ?? 1));
$openId = max(0, (int) ($_GET['id'] ?? 0));

$url = static function (array $set = []) use ($self, $basis, $q, $page): string {
    $p = array_merge(['basis' => $basis, 'q' => $q, 'page' => $page > 1 ? $page : null], $set);
    $p = array_filter($p, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return $self . ($p ? '?' . http_build_query($p) : '');
};

$list = $ready ? sdMemAdminList($basis, $q, $page) : ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
$open = $ready && $openId > 0 ? sdMemAdminGet($openId) : null;
$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$date   = static fn(?string $d, string $f = 'j M Y, H:i'): string => $d ? date($f, strtotime($d)) : '—';
$carOf  = static fn(array $r): string => trim($r['year'] . ' ' . $r['make'] . ' ' . $r['model']);
$broker = static fn(array $r): string => $r['broker_id'] ? (trim(($r['broker_first'] ?? '') . ' ' . ($r['broker_last'] ?? '')) ?: ($r['desk_name'] ?? 'A broker')) : 'SalesDesk';
$used   = static fn(array $r): string => $r['used_salesdesk_id'] ? ($r['used_desk'] ?? 'A desk that was removed') : 'SalesDesk’s own page';
$pill   = static fn(array $r): string => match ($r['basis']) {
    'memory' => sdUiPill('memory', 'Brought them', 'teal'),
    'ip'     => sdUiPill('ip', 'Same connection', 'teal'),
    'asked'  => sdUiPill('asked', 'Buyer said so', 'teal'),
    'client' => sdUiPill('client', 'Client', 'blue'),
    'paid'   => sdUiPill('paid', 'Paid listing', 'purple'),
    'page'   => sdUiPill('page', 'Their desk', 'grey'),
    default  => sdUiPill('none', 'SalesDesk', 'grey'),
};
$outcomes = [
    'first' => 'Remembered as the broker who brought them',
    'again' => 'Same broker again: their 30 days started over',
    'kept'  => 'Not counted: an earlier broker still kept them',
    'moved' => 'Took over: the earlier broker’s 30 days had passed, or their desk was off',
    'matched' => 'Matched to this broker, who brought someone on that connection',
    'no'    => 'The buyer was asked, and said no',
];

ob_start();
?>
<div class="lead-screen<?= $open ? ' has-detail' : '' ?>">

  <section class="lead-screen__list" aria-label="Lead credit">
    <?= sdUiPageHeader('Lead *credit*', 'Who each lead was credited to, and why. The first broker to bring a buyer keeps them for 30 days against other brokers and 90 days against SalesDesk.') ?>

    <?php if (!$ready): ?>
    <?= sdUiEmpty('Lead credit isn’t on yet', 'Run database update 0081 in Database updates first.', [['Database updates', '/app/admin/migrations']], 'fa-solid fa-user-check') ?>
    <?php else: ?>
    <?= sdUiFilterBar(['action' => $self, 'params' => $_GET, 'search' => ['name' => 'q', 'placeholder' => 'Lead number, buyer’s phone or email, broker, desk or car'],
        'fields' => [['name' => 'basis', 'label' => 'Credited because', 'options' => ['' => 'Any reason'] + SD_MEM_BASIS]],
        'count' => $list['total'], 'noun' => ['lead', 'leads']]) ?>

    <?php if (!$list['rows']): ?>
    <?= $q !== '' || $basis !== ''
        ? sdUiEmpty('No lead matches', 'Leads from before this was switched on aren’t here.', [['Clear the search', $self]], 'fa-solid fa-magnifying-glass', 'no-results')
        : sdUiEmpty('No leads yet', 'Every enquiry from now on shows here, with how it was credited.', [], 'fa-solid fa-user-check') ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach ($list['rows'] as $r):
        echo sdUiRow([
            'href'   => $url(['id' => (int) $r['lead_id']]),
            'icon'   => 'fa-solid fa-user-check',
            'tone'   => in_array($r['basis'], ['memory', 'ip', 'asked', 'client'], true) ? '' : 'grey',
            'title'  => sdBuyerFirstName($r['buyer_name']) . ' → ' . $broker($r),
            'sub'    => $carOf($r) . ' · ' . $r['dealer_name'],
            'meta'   => ['#' . (int) $r['lead_id'], $date($r['created_at']), 'Enquired on ' . $used($r)],
            'pill'   => $pill($r),
            'active' => $open && (int) $open['lead_id'] === (int) $r['lead_id'],
        ]);
      endforeach; ?>
    </div>
    <?= sdUiPager($list['page'], $list['pages'], static fn(int $p): string => $url(['page' => $p > 1 ? $p : null, 'id' => null])) ?>
    <?php endif; ?>
    <?php if ($openId > 0 && !$open): ?>
    <p class="ui-field__help cl-note">There’s no credit record for that lead. It may be from before this was switched on.</p>
    <?php endif; ?>
    <?php endif; ?>
  </section>

  <?php if ($open):
    $trail = json_decode((string) ($open['trail'] ?? ''), true) ?: [];
    $moved = (int) $open['used_salesdesk_id'] !== (int) $open['salesdesk_id'];
  ?>
  <section class="lead-screen__detail" aria-label="How this lead was credited">
    <article class="lead-detail">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= $e($url(['id' => null])) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Lead credit</a>
        <div class="lead-detail__title-row">
          <h2 class="lead-detail__name"><?= $e(sdBuyerFirstName($open['buyer_name'])) ?> <span class="cl-detail__to">credited to <?= $e($broker($open)) ?></span></h2>
          <a class="ui-iconbtn lead-detail__close" href="<?= $e($url(['id' => null])) ?>" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
        <p class="lead-detail__car"><?= $e($carOf($open)) ?> · <?= $e($open['dealer_name']) ?></p>
        <div class="lead-detail__pills"><?= $pill($open) ?> <?= sdUiPill((string) $open['status']) ?></div>
      </header>
      <div class="lead-detail__body">
        <dl class="cl-facts">
          <div><dt>Why</dt><dd><?= $e(SD_MEM_BASIS[$open['basis']] ?? $open['basis']) ?></dd></div>
          <?php if ($open['broker_id']): ?>
          <div><dt>Broker</dt><dd><a href="/app/admin/users-view?id=<?= (int) $open['broker_id'] ?>"><?= $e($broker($open)) ?></a></dd></div>
          <div><dt>Their desk</dt><dd><?= $e($open['desk_name'] ?? '—') ?></dd></div>
          <?php endif; ?>
          <?php if ($open['first_at']): ?>
          <div><dt><?= $open['entry'] === 'ip' ? 'Brought someone on their connection' : 'First brought them' ?></dt><dd><?= $date($open['first_at']) ?><?= !in_array($open['entry'], ['ip', 'asked'], true) ? ', through ' . $e(sdMemThrough($open['entry'], $open['source'], 'their')) : '' ?></dd></div>
          <div><dt><?= $open['entry'] === 'ip' ? 'Latest arrival there' : 'Last arrived through them' ?></dt><dd><?= $date($open['last_at']) ?></dd></div>
          <?php endif; ?>
          <div><dt>Enquired on</dt><dd><?= $e($used($open)) ?><?= $moved ? ' ' . sdUiPill('moved', 'Lead moved', 'amber') : '' ?></dd></div>
          <div><dt>Enquired</dt><dd><?= $date($open['created_at']) ?></dd></div>
          <div><dt>Buyer confirmed</dt><dd><?= $open['buyer_confirmed_at'] ? $date($open['buyer_confirmed_at']) : 'Not yet' ?></dd></div>
          <div><dt>Lead</dt><dd><a href="<?= $e(sdWorkspaceLink((int) $open['dealer_id'], '/app/dealer/leads?id=' . (int) $open['lead_id'])) ?>">#<?= (int) $open['lead_id'] ?> in the dealership’s workspace</a></dd></div>
        </dl>

        <section class="cl-section" aria-labelledby="lcTrail">
          <h3 class="cl-section__title" id="lcTrail">How they arrived</h3>
          <?php if (!$trail): ?>
          <p class="ui-field__help"><?= $open['basis'] === 'client'
              ? 'No broker brought them on this browser. They were recognised by their phone number or email address.'
              : 'No arrival through a broker on this browser in the 90 days before the enquiry, or the buyer switched that off.' ?></p>
          <?php else: ?>
          <ol class="lc-trail">
            <?php foreach ($trail as $t): ?>
            <li class="lc-trail__item">
              <span class="lc-trail__when"><?= $date($t['at'] ?? null) ?></span>
              <strong><?= $e($t['desk'] ?? 'A desk that was removed') ?></strong>
              <?= ($t['entry'] ?? '') === 'ip' ? 'Another browser on the same internet connection' : (($t['entry'] ?? '') === 'asked' ? 'The buyer was asked' : $e(ucfirst(sdMemThrough($t['entry'] ?? null, $t['source'] ?? null, 'their')))) ?>
              <span class="lc-trail__note"><?= $e(($t['entry'] ?? '') === 'asked' && ($t['outcome'] ?? '') === 'first' ? 'The buyer said this desk sent them' : ($outcomes[$t['outcome'] ?? ''] ?? '')) ?></span>
            </li>
            <?php endforeach; ?>
          </ol>
          <?php endif; ?>
        </section>
      </div>
    </article>
  </section>
  <?php endif; ?>

</div>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Lead credit | Admin';
$pageStyles  = ['/assets/css/admin.css', '/assets/css/crm.css', '/assets/css/client-locks.css'];
require_once '../../views/layout-app.php';
