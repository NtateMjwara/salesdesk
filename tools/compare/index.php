<?php
/**
 * SalesDesk — Compare cars (buyer experience phase 4, rebuilt 30 Nov 2026).
 * Route: /tools/compare/?ids=12,47-sipho-d,93
 *
 * Up to 3 cars side by side. The buyer adds cars with "Compare" on any car card or car page (kept in their browser,
 * assets/js/public.js §Compare); this page's address is the share link. An id may carry the desk the buyer saw the car
 * on ("47-sipho-d"), so the links go back through that desk. "Email this comparison" sends it to the buyer or someone
 * else (rate-limited, nothing about the recipient kept).
 *
 * Replaces the old client-side tool, which queried a column that doesn't exist (engine_size), only found cars that
 * were on a desk, estimated "running costs" and declared a "best value" winner. Logic: includes/compare.php.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/visitor.php';
require_once '../../includes/compare.php';
require_once '../../includes/assets.php';

applyCachePolicy('public');

// Links from the old tool (?slugs=a,b): look the cars up and send the buyer to the ?ids= address.
if (!isset($_GET['ids']) && !empty($_GET['slugs']) && is_string($_GET['slugs'])) {
    $slugs = array_slice(array_values(array_filter(array_map('trim', explode(',', $_GET['slugs'])))), 0, SD_COMPARE_MAX);
    $ids   = [];
    if ($slugs) {
        $st = Database::getInstance()->prepare('SELECT id, slug FROM cars WHERE slug IN (' . implode(',', array_fill(0, count($slugs), '?')) . ')');
        $st->execute($slugs);
        $bySlug = array_column($st->fetchAll(), 'id', 'slug');
        foreach ($slugs as $sl) { if (isset($bySlug[$sl])) { $ids[] = [(int) $bySlug[$sl], '']; } }
    }
    header('Location: /tools/compare/' . ($ids ? '?ids=' . sdCompareUrlIds($ids) : ''), true, 301);
    exit;
}

$items   = sdCompareParse((string) ($_GET['ids'] ?? ''));
$selfUrl = '/tools/compare/' . ($items ? '?ids=' . sdCompareUrlIds(($items)) : '');

// Email this comparison (POST/redirect/GET).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $postItems = sdCompareParse((string) ($_POST['ids'] ?? ''));
    if (trim((string) ($_POST['website'] ?? '')) !== '') {          // honeypot: a person never fills this in
        $_SESSION['compare_flash'] = ['ok', 'Sent.'];
    } elseif (!checkApiRateLimit($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 'compare_email', 3)) {
        $_SESSION['compare_flash'] = ['error', 'Please wait a minute before sending another.'];
    } else {
        [$ok, $msg] = sdCompareEmail($postItems, (string) ($_POST['to'] ?? ''), (string) ($_POST['from_name'] ?? ''));
        $_SESSION['compare_flash'] = [$ok ? 'ok' : 'error', $msg];
    }
    header('Location: /tools/compare/' . ($postItems ? '?ids=' . sdCompareUrlIds(($postItems)) : '') . '#email', true, 303);
    exit;
}
$flash = $_SESSION['compare_flash'] ?? null;
unset($_SESSION['compare_flash']);

$cars = sdCompareLoad($items);
$rows = sdCompareRows($cars);
$e    = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// "Remove" keeps the others (and their desks).
$without = static function (int $id) use ($cars): string {
    $left = [];
    foreach ($cars as $c) {
        if ((int) $c['id'] !== $id) $left[] = [(int) $c['id'], (string) ($c['desk_slug'] ?? '')];
    }
    return '/tools/compare/' . ($left ? '?ids=' . sdCompareUrlIds(($left)) : '');
};
$idsNow = sdCompareIds(array_map(static fn($c) => [(int) $c['id'], (string) ($c['desk_slug'] ?? '')], $cars));

$siteBaseUrl  = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za';
$titles       = array_map(static fn($c) => trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model']), $cars);
$pageTitle    = ($cars ? implode(' vs ', $titles) . ' | Compare' : 'Compare cars') . ' | SalesDesk';
$ogTitle      = $cars ? implode(' vs ', $titles) : 'Compare cars side by side';
$ogDescription = 'Compare up to 3 cars for sale on SalesDesk side by side: price, mileage, specs and dealer.';
$canonicalUrl = $siteBaseUrl . '/tools/compare/';
$metaRobotsNoindex = $items !== [];
$shareUrl     = $siteBaseUrl . '/tools/compare/' . ($idsNow !== '' ? '?ids=' . rawurlencode($idsNow) : '');
$shareTitle   = $ogTitle;
$showBreadcrumb = true;
$breadcrumbBack = true;
$breadcrumbs  = [['Cars for sale', '/cars-for-sale/'], ['Compare', null]];
$layoutVariant = 'wide';
$includeHowItWorksCss = false;
$extraCss     = '<link rel="stylesheet" href="' . sdAsset('/assets/css/compare.css') . '">';
$csrfField    = csrf_hidden_field();

require_once __DIR__ . '/../../views/partials/vehicle-card.php';   // sdRand()

ob_start();
?>
<div class="cmp sd-container" data-compare-page data-compare-ids="<?= $e($idsNow) ?>">

  <header class="cmp-head">
    <div>
      <h1 class="cmp-head__title">Compare cars</h1>
      <p class="cmp-head__sub"><?= $cars ? count($cars) . ' of ' . SD_COMPARE_MAX . ' cars, side by side. Differences are marked.' : 'Up to ' . SD_COMPARE_MAX . ' cars side by side.' ?></p>
    </div>
    <?php if (count($cars) >= 2): ?>
    <div class="cmp-head__actions">
      <button class="pub-btn pub-btn-ghost pub-btn-sm" type="button" data-share-open>
        <i class="fa-solid fa-arrow-up-from-bracket" aria-hidden="true"></i> Share
      </button>
      <a class="pub-btn pub-btn-ghost pub-btn-sm" href="#email"><i class="fa-regular fa-envelope" aria-hidden="true"></i> Email it</a>
    </div>
    <?php endif; ?>
  </header>

  <?php if (!$cars): ?>
  <div class="cmp-empty">
    <span class="cmp-empty__icon" aria-hidden="true"><i class="fa-solid fa-scale-balanced"></i></span>
    <h2 class="cmp-empty__title"><?= $items ? 'These cars are no longer for sale' : 'Nothing to compare yet' ?></h2>
    <p>Tap <strong>Compare</strong> on up to <?= SD_COMPARE_MAX ?> cars while you browse, then open them here side by side.</p>
    <a class="pub-btn pub-btn-primary" href="/cars-for-sale/">Browse cars</a>
  </div>
  <?php else: ?>

  <?php if (count($items) > count($cars)): ?>
  <p class="cmp-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> <?= count($items) - count($cars) === 1 ? 'One car' : 'Some cars' ?> in this comparison has since been sold, so it’s left out.</p>
  <?php endif; ?>

  <div class="cmp-tools">
    <label class="cmp-diff"><input type="checkbox" data-compare-diff> <span>Show only what’s different</span></label>
  </div>

  <div class="cmp-scroll">
    <table class="cmp-table cmp-table--<?= count($cars) ?>">
      <thead>
        <tr>
          <th scope="col" class="cmp-table__corner"><span class="sr-only">Detail</span></th>
          <?php foreach ($cars as $c):
            $imgs = json_decode((string) ($c['image_urls'] ?? '[]'), true) ?: [];
            $title = trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model']); ?>
          <th scope="col" class="cmp-car">
            <a class="cmp-car__media" href="<?= $e($c['url']) ?>">
              <?php if (!empty($imgs[0])): ?><img src="<?= $e($imgs[0]) ?>" alt="" width="320" height="240" loading="lazy" decoding="async">
              <?php else: ?><span class="cmp-car__ph"><i class="fa-solid fa-car-side" aria-hidden="true"></i></span><?php endif; ?>
            </a>
            <a class="cmp-car__title" href="<?= $e($c['url']) ?>"><?= $e($title) ?></a>
            <?php if ($c['variant']): ?><span class="cmp-car__variant"><?= $e($c['variant']) ?></span><?php endif; ?>
            <span class="cmp-car__price"><?= $e(sdRand((float) $c['price'])) ?></span>
            <?php if ($c['price_ctx'] && $c['price_ctx']['good']): ?><span class="cmp-car__good"><i class="fa-solid fa-tag" aria-hidden="true"></i> Good price</span><?php endif; ?>
            <span class="cmp-car__actions">
              <a class="pub-btn pub-btn-primary pub-btn-sm" href="<?= $e($c['url']) ?>#enquiry">View &amp; enquire</a>
              <a class="cmp-car__remove" href="<?= $e($without((int) $c['id'])) ?>" data-compare-remove="<?= (int) $c['id'] ?>" aria-label="Remove <?= $e($title) ?> from the comparison"><i class="fa-solid fa-xmark" aria-hidden="true"></i> Remove</a>
            </span>
          </th>
          <?php endforeach; ?>
          <?php if (count($cars) < SD_COMPARE_MAX): ?>
          <th scope="col" class="cmp-car cmp-car--add">
            <a class="cmp-add" href="/cars-for-sale/"><i class="fa-solid fa-plus" aria-hidden="true"></i><span>Add a car</span>
              <small>Tap Compare on any car</small></a>
          </th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $row): ?>
        <tr<?= $row['differs'] ? ' class="is-diff"' : ' data-compare-same' ?>>
          <th scope="row"><?= $e($row['label']) ?></th>
          <?php foreach ($row['values'] as $i => $v): ?>
          <td<?= in_array($i, $row['best'], true) ? ' class="is-best"' : '' ?>><?= $v !== '' ? $e($v) : '<span class="cmp-none" aria-label="Not given">–</span>' ?><?php if (in_array($i, $row['best'], true)): ?> <span class="cmp-best"><?= $row['label'] === 'Year' ? 'Newest' : 'Lowest' ?></span><?php endif; ?></td>
          <?php endforeach; ?>
          <?php if (count($cars) < SD_COMPARE_MAX): ?><td class="cmp-table__blank"></td><?php endif; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="cmp-foot">Only what the dealers listed. “–” means it wasn’t given. Prices exclude VAT where it applies.</p>

  <?php if (count($cars) >= 2): ?>
  <section class="cmp-email" id="email" aria-labelledby="cmpEmailTitle">
    <h2 class="cmp-email__title" id="cmpEmailTitle">Email this comparison</h2>
    <p class="cmp-email__sub">To yourself, or to someone who’s helping you choose. We don’t keep the address.</p>
    <?php if ($flash): ?>
    <div class="pub-alert pub-alert--<?= $flash[0] === 'ok' ? 'success' : 'error' ?>" role="status"><span><?= $e($flash[1]) ?></span></div>
    <?php endif; ?>
    <form method="post" action="/tools/compare/" class="cmp-email__form">
      <?= $csrfField ?>
      <input type="hidden" name="ids" value="<?= $e($idsNow) ?>">
      <div class="cmp-email__hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
      <div class="pub-field">
        <label class="pub-form-label" for="cmpTo">Send to</label>
        <input class="pub-form-input" type="email" id="cmpTo" name="to" required autocomplete="email" inputmode="email" placeholder="name@example.com">
      </div>
      <div class="pub-field">
        <label class="pub-form-label" for="cmpFrom">Your name <small>(optional, shown in the email)</small></label>
        <input class="pub-form-input" type="text" id="cmpFrom" name="from_name" maxlength="40" autocomplete="given-name">
      </div>
      <button class="pub-btn pub-btn-primary" type="submit"><i class="fa-regular fa-paper-plane" aria-hidden="true"></i> Send</button>
    </form>
  </section>
  <?php endif; ?>

  <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require_once __DIR__ . '/../../views/layout-public.php';
