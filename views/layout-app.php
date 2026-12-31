<?php
/**
 * SalesDesk — Authenticated Application Layout Shell
 * UX campaign phase 1 (docs/ux/brief.md): left sidebar on desktop; top bar + bottom tab bar +
 * "More" sheet on phones and tablets. Navigation per role: includes/app_nav.php. Shell styles:
 * assets/css/app-shell.css; components: assets/css/ui.css + includes/ui.php; behaviour: assets/js/app.js.
 *
 * USAGE (any authenticated page):
 *
 *   <?php
 *   require_once '../includes/security.php';
 *   require_once '../includes/session.php';
 *   require_once '../includes/functions.php';
 *   requireLogin();
 *   applyCachePolicy('auth');
 *
 *   $pageTitle = 'My Page Title';
 *   $flashOk   = '';
 *   $flashError = '';
 *
 *   ob_start();
 *   // ... page HTML content ...
 *   $pageContent = ob_get_clean();
 *
 *   require_once '../views/layout-app.php';
 *
 * VARIABLES consumed (all optional except $pageTitle):
 *   string $pageTitle      — <title> and page header
 *   string $pageContent    — main page HTML (from ob_get_clean())
 *   string $flashOk        — green flash message
 *   string $flashError     — red flash message
 *   string $assetVersion   — legacy; CSS/JS now use sdAsset() content hashes (CACHE-2)
 *   bool   $hideNav        — set true to hide all navigation (e.g. onboarding)
 *   array  $pageStyles     — extra stylesheet paths for this page (e.g. ['/assets/css/admin.css'])
 *   array  $pageScripts    — extra script paths, loaded after global.js
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/assets.php';   // CACHE-2: sdAsset() content-hash URLs
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/app_nav.php';
require_once __DIR__ . '/../includes/ui.php';
$pageTitle    = $pageTitle    ?? 'SalesDesk';
$pageContent  = $pageContent  ?? '';
$flashOk      = $flashOk      ?? ($_SESSION['flash_ok']    ?? '');
$flashError   = $flashError   ?? ($_SESSION['flash_error'] ?? '');
$hideNav      = $hideNav      ?? false;
$assetVersion = $assetVersion ?? date('Ymd');

// Clear session flash after reading.
unset($_SESSION['flash_ok'], $_SESSION['flash_error']);

// Current user context.
$currentUserId   = (int) ($_SESSION['user_id']   ?? 0);
$currentUserRole = $_SESSION['user_role'] ?? '';

// Unread notification count (shown in nav badge).
$unreadCount = 0;
if ($currentUserId) {
    try {
        $pdo     = Database::getInstance();
        $nStmt   = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $nStmt->execute([$currentUserId]);
        $unreadCount = (int) $nStmt->fetchColumn();
    } catch (Throwable) {
        $unreadCount = 0;
    }
}

// ── User display name + initials ──────────────────────────────
$currentUserFirstName = '';
$currentUserLastName  = '';
$currentUserEmail     = '';

if ($currentUserId) {
    try {
        $pdo ??= Database::getInstance();
        $profileStmt = $pdo->prepare("
            SELECT p.first_name, p.last_name, u.email
            FROM profiles p
            JOIN users u ON u.id = p.user_id
            WHERE p.user_id = ?
            LIMIT 1
        ");
        $profileStmt->execute([$currentUserId]);
        $profileRow = $profileStmt->fetch();
        if ($profileRow) {
            $currentUserFirstName = $profileRow['first_name'] ?? '';
            $currentUserLastName  = $profileRow['last_name']  ?? '';
            $currentUserEmail     = $profileRow['email']      ?? '';
        }
    } catch (Throwable) {
        // Silent fail — initials fall back to role abbreviation below.
    }
}

$userInitials = '';
if ($currentUserFirstName || $currentUserLastName) {
    $userInitials = strtoupper(
        substr($currentUserFirstName, 0, 1) .
        substr($currentUserLastName,  0, 1)
    );
}
if (!$userInitials) {
    $userInitials = strtoupper(substr($currentUserRole, 0, 2));
}

$currentUserDisplayName = trim("{$currentUserFirstName} {$currentUserLastName}") ?: '';

// 0015: an admin working inside a dealership gets the DEALER portal nav
// and styles, plus the workspace banner below. $sdWorkspace is set by
// requireDealerWorkspace() on /app/dealer/* pages only.
$sdWorkspace   = $GLOBALS['sdWorkspace'] ?? null;
$inStaffWs     = $sdWorkspace && !in_array($sdWorkspace['mode'] ?? 'principal', ['principal', 'group'], true);   // 2d: group = the business owner, not staff
// 2d: a business owner with several dealerships gets a switcher bar.
$sdGroupChoices = ($currentUserRole === 'dealer' && $sdWorkspace && function_exists('sdPrincipalDealerships'))
    ? sdPrincipalDealerships((int) ($_SESSION['user_id'] ?? 0)) : [];
$navRole       = $inStaffWs ? 'dealer' : $currentUserRole;

// Role navigation (includes/app_nav.php).
$isSuper = false;
if ($navRole === 'admin') {
    require_once __DIR__ . '/../includes/superadmin.php';
    $isSuper = isSuperadmin();
}
// 0029: a verified exec at a dealership with a brand importer switched on gets Import.
$navFlags = [];
if ($navRole === 'sales_exec') {
    require_once __DIR__ . '/../includes/imports.php';
    try {
        $execImport = sdExecImportAccess((int) ($_SESSION['user_id'] ?? 0));
        if ($execImport && $execImport['importers']) {
            $navFlags['exec_import'] = $execImport['importers'][0]['exec_page'];
        }
    } catch (Throwable) {}
}
// 0064: an admin a superadmin has given Communications gets it in their menu.
if ($navRole === 'admin' && !$isSuper) {
    require_once __DIR__ . '/../includes/comms.php';
    try {
        $navFlags['comms'] = sdCommsCanUse((int) ($_SESSION['user_id'] ?? 0));
    } catch (Throwable) {}
}
// 0066: Messages for brokers, principals and execs (not staff in a dealer workspace), with unread replies; for admins
// with Communications, how many conversations need a reply.
try {
    if (in_array($currentUserRole, ['broker', 'dealer', 'sales_exec'], true) && $navRole === $currentUserRole) {
        require_once __DIR__ . '/../includes/messages.php';
        if (sdMsgReady()) {
            $navFlags['messages']        = true;
            $navFlags['messages_unread'] = sdMsgUserUnreadCount($currentUserId);
        }
    } elseif ($navRole === 'admin' && ($isSuper || !empty($navFlags['comms']))) {
        require_once __DIR__ . '/../includes/messages.php';
        if (sdMsgReady()) {
            $navFlags['comms_messages'] = true;
            $navFlags['comms_waiting']  = sdMsgNeedsReplyCount($currentUserId);
        }
        // 0068: contact page messages waiting for a reply count too.
        require_once __DIR__ . '/../includes/contact.php';
        if (sdContactReady()) {
            $navFlags['comms_waiting'] = (int) ($navFlags['comms_waiting'] ?? 0) + sdContactNeedsReplyCount();
        }
    }
} catch (Throwable $sdErr) {
    error_log('[SalesDesk messages] nav: ' . $sdErr->getMessage());
}
// 0072: Private cars (offers on private sellers' cars) for dealerships and their execs, with how many cars in the
// dealership's province nobody there has opened yet.
try {
    if (in_array($navRole, ['dealer', 'sales_exec'], true)) {
        require_once __DIR__ . '/../includes/private_offers.php';
        if (sdPrivateOffersReady()) {
            $pcDealer = $navRole === 'dealer' ? (int) ($sdWorkspace['dealer_id'] ?? 0) : sdPrivateExecDealer($currentUserId);
            if ($pcDealer > 0) {
                $navFlags['private_cars'] = sdPrivateNewForDealer($pcDealer);
            }
        }
    }
} catch (Throwable $sdErr) {
    error_log('[SalesDesk private offers] nav: ' . $sdErr->getMessage());
}
$nav         = sdAppNav($navRole, $isSuper, $navFlags);
$currentPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$navItems    = array_merge(...array_map(static fn(array $g): array => $g['items'], $nav['groups'] ?: [['items' => []]]));
$navHref     = static fn(array $it): string => $it['href'] . ($it['query'] ? '?' . http_build_query($it['query']) : '');
$navActive   = static fn(array $it): bool => sdNavItemActive($it, $currentPath, $_GET, $navItems);
$tabItems    = array_slice(array_values(array_filter($navItems, static fn(array $it): bool => $it['tab'])), 0, 4);
$moreActive  = !array_filter($tabItems, $navActive) && array_filter($navItems, $navActive);
$moreBadge   = array_sum(array_map(static fn(array $it): int => $it['tab'] ? 0 : (int) ($it['badge'] ?? 0), $navItems));   // 0066

// Settings page path per role (kept in the account menu for every role).
$settingsPath = match ($currentUserRole) {
    'sales_exec' => '/app/exec/settings',
    'dealer'     => '/app/dealer/settings',
    default      => '/app/settings',
};
$roleLabel = match ($currentUserRole) {
    'broker'     => 'Broker',
    'dealer'     => 'Dealer principal',
    'sales_exec' => 'Sales executive',
    'admin'      => $isSuper ? 'Superadmin' : 'Admin',
    default      => ucfirst((string) $currentUserRole),
};
$unreadLabel = $unreadCount < 100 ? (string) $unreadCount : '99+';
$showNav     = !$hideNav && $navItems;
$bodyClass   = 'ui-app' . ($showNav ? ' has-nav' : '') . ($inStaffWs ? ' sd-ws sd-ws--' . $sdWorkspace['mode'] : '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="csrf-token" content="<?= htmlspecialchars(generateCSRFToken()) ?>">
  <meta name="theme-color" content="#ffffff">
  <title><?= htmlspecialchars($pageTitle) ?> | SalesDesk</title>

  <!-- Shared CSS as one file (sdCssBundle(), Dec 2026 audit): self-hosted fonts, global assets, the logged-in design
       system, icons, then the role's stylesheets (dealer.css for dealers and execs, to be folded into ui.css as each
       role's pages are redone; workspace.css in a staff workspace). Page-specific CSS follows. -->
<?php
$appCss = ['/assets/css/fonts-app.css', '/assets/css/global.css', '/assets/css/components.css', '/assets/css/tokens.css',
           '/assets/css/app-shell.css', '/assets/css/ui.css', '/assets/css/icons.css', '/assets/css/announcements.css'];   // 0065: banners
$appBundle = 'app';
if (in_array($navRole, ['dealer', 'sales_exec'], true)) {
    $appCss[] = '/assets/css/dealer.css';
    $appBundle .= '-dealer';
}
if ($inStaffWs) {
    $appCss[] = '/assets/css/workspace.css';
    $appBundle .= '-ws';
}
?>
  <?= sdCssBundle($appBundle, $appCss) ?>

  <!-- Favicons, app icons, manifest (BRAND-1) -->
<?php require __DIR__ . '/partials/brand-head.php'; ?>

  <!-- Page-specific CSS (several files go out as one, named after the list so each page keeps its own bundle) -->
<?php $pageStyles = array_values($pageStyles ?? []);
if (count($pageStyles) > 1): ?>
  <?= sdCssBundle('page-' . substr(md5(implode('|', $pageStyles)), 0, 6), $pageStyles) ?>
<?php elseif ($pageStyles): ?>
  <link rel="stylesheet" href="<?= sdAsset($pageStyles[0]) ?>">
<?php endif; ?>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>">
<a class="ui-skip" href="#main-content">Skip to content</a>

<?php if ($showNav): ?>
<!-- ── Desktop sidebar ──────────────────────────────────────── -->
<aside class="ui-sidebar">
  <a class="ui-sidebar__brand" href="<?= htmlspecialchars($nav['home']) ?>" aria-label="SalesDesk home">
    <img src="/assets/img/brand/salesdesk-logo.svg?v=<?= SD_BRAND_V ?>" alt="SalesDesk" width="113" height="28">
  </a>
  <nav class="ui-sidebar__nav" aria-label="Main navigation">
    <?php foreach ($nav['groups'] as $group): ?>
    <p class="ui-nav__group"><?= htmlspecialchars($group['label']) ?></p>
    <?php foreach ($group['items'] as $it): $on = $navActive($it); ?>
    <a class="ui-nav__link<?= $on ? ' is-active' : '' ?>" href="<?= htmlspecialchars($navHref($it)) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
      <i class="<?= htmlspecialchars($it['icon']) ?>" aria-hidden="true"></i><span><?= htmlspecialchars($it['label']) ?></span>
      <?php if (!empty($it['badge'])): ?><span class="ui-badge" aria-label="<?= (int) $it['badge'] ?> waiting"><?= (int) $it['badge'] < 100 ? (int) $it['badge'] : '99+' ?></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
    <?php endforeach; ?>
  </nav>
  <div class="ui-sidebar__foot">
    <a class="ui-nav__link<?= str_starts_with($currentPath, '/app/notifications') ? ' is-active' : '' ?>" href="/app/notifications">
      <i class="fa-regular fa-bell" aria-hidden="true"></i><span>Notifications</span>
      <?php if ($unreadCount > 0): ?><span class="ui-badge" aria-label="<?= $unreadCount ?> unread"><?= $unreadLabel ?></span><?php endif; ?>
    </a>
    <details class="ui-account">
      <summary class="ui-account__who" aria-label="Account menu">
        <span class="ui-avatar" aria-hidden="true"><?= htmlspecialchars($userInitials) ?></span>
        <span class="ui-account__text">
          <span class="ui-account__name"><?= htmlspecialchars($currentUserDisplayName ?: $roleLabel) ?></span>
          <span class="ui-account__role"><?= htmlspecialchars($roleLabel) ?></span>
        </span>
        <i class="fa-solid fa-chevron-up ui-account__chev" aria-hidden="true"></i>
      </summary>
      <div class="ui-account__menu">
        <?php if ($currentUserEmail): ?><div class="ui-account__head"><span class="ui-account__email"><?= htmlspecialchars($currentUserEmail) ?></span></div><?php endif; ?>
        <a class="ui-menu__item" href="<?= htmlspecialchars($settingsPath) ?>"><i class="fa-solid fa-gear" aria-hidden="true"></i>Account settings</a>
        <a class="ui-menu__item ui-menu__item--danger" href="/auth/logout"><i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i>Sign out</a>
      </div>
    </details>
  </div>
</aside>

<!-- ── Phone / tablet top bar ───────────────────────────────── -->
<header class="ui-topbar">
  <a class="ui-topbar__brand" href="<?= htmlspecialchars($nav['home']) ?>" aria-label="SalesDesk home">
    <img src="/assets/img/brand/salesdesk-logo.svg?v=<?= SD_BRAND_V ?>" alt="SalesDesk" width="113" height="28">
  </a>
  <a class="ui-iconbtn" href="/app/notifications" aria-label="<?= $unreadCount > 0 ? $unreadCount . ' unread notifications' : 'Notifications' ?>">
    <i class="fa-regular fa-bell" aria-hidden="true"></i>
    <?php if ($unreadCount > 0): ?><span class="ui-badge" aria-hidden="true"><?= $unreadLabel ?></span><?php endif; ?>
  </a>
  <details class="ui-account">
    <summary class="ui-iconbtn" aria-label="Account menu"><span class="ui-avatar" aria-hidden="true"><?= htmlspecialchars($userInitials) ?></span></summary>
    <div class="ui-account__menu">
      <div class="ui-account__head">
        <span class="ui-account__name"><?= htmlspecialchars($currentUserDisplayName ?: $roleLabel) ?></span>
        <span class="ui-account__role"><?= htmlspecialchars($roleLabel) ?></span>
        <?php if ($currentUserEmail): ?><span class="ui-account__email"><?= htmlspecialchars($currentUserEmail) ?></span><?php endif; ?>
      </div>
      <a class="ui-menu__item" href="<?= htmlspecialchars($settingsPath) ?>"><i class="fa-solid fa-gear" aria-hidden="true"></i>Account settings</a>
      <a class="ui-menu__item ui-menu__item--danger" href="/auth/logout"><i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i>Sign out</a>
    </div>
  </details>
</header>
<?php endif; ?>

<?php if (count($sdGroupChoices) > 1): ?>
<!-- ── 2d: business owner's dealership switcher ───────────── -->
<div class="grp-bar<?= $sdWorkspace['mode'] === 'group' ? ' grp-bar--sister' : '' ?>" role="region" aria-label="Dealership">
  <div class="grp-bar__inner">
    <span class="grp-bar__text">
      <i class="fa-solid fa-building" aria-hidden="true"></i>
      <?php if ($sdWorkspace['mode'] === 'group'): ?>
      Working in <strong><?= htmlspecialchars($sdWorkspace['company_name']) ?></strong>, part of your business.<?php if ($sdWorkspace['has_principal']): ?> <span class="grp-bar__note">Its company settings stay with its own principal.</span><?php endif; ?>
      <?php else: ?>
      Working in <strong><?= htmlspecialchars($sdWorkspace['company_name']) ?></strong>, your own dealership.
      <?php endif; ?>
    </span>
    <form method="POST" action="/app/dealer/switch" class="grp-bar__form">
      <input type="hidden" name="<?= htmlspecialchars(CSRF_TOKEN_NAME) ?>" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
      <input type="hidden" name="back" value="<?= htmlspecialchars(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '') ?>">
      <label class="grp-bar__label" for="grp-switch">Switch to</label>
      <select class="grp-bar__select" id="grp-switch" name="dealer_id" data-grp-switch>
        <?php foreach ($sdGroupChoices as $gc): ?>
        <option value="<?= (int) $gc['id'] ?>" <?= (int) $gc['id'] === (int) $sdWorkspace['dealer_id'] ? 'selected' : '' ?>>
          <?= htmlspecialchars($gc['company_name']) ?><?= (int) $gc['is_own'] ? ' (yours)' : '' ?><?= !(int) $gc['is_active'] ? ' · offline' : '' ?>
        </option>
        <?php endforeach; ?>
      </select>
      <button class="grp-bar__btn" type="submit">Go</button>
    </form>
  </div>
</div>
<?php endif; ?>

<?php if ($inStaffWs): ?>
<!-- ── 0015: dealer workspace banner ──────────────────────── -->
<div class="ws-banner ws-banner--<?= htmlspecialchars($sdWorkspace['mode']) ?>" role="status">
  <div class="ws-banner__inner">
    <span class="ws-banner__icon" aria-hidden="true">
      <i class="fa-solid <?= $sdWorkspace['mode'] === 'operator' ? 'fa-screwdriver-wrench' : ($sdWorkspace['mode'] === 'delegate' ? 'fa-handshake' : 'fa-eye') ?>"></i>
    </span>
    <span class="ws-banner__text">
      <?php if ($sdWorkspace['mode'] === 'operator'): ?>
      You’re running <strong><?= htmlspecialchars($sdWorkspace['company_name']) ?></strong> as SalesDesk staff.
      Changes are recorded against your name.
      <?php elseif ($sdWorkspace['mode'] === 'delegate'): ?>
      You’re helping run <strong><?= htmlspecialchars($sdWorkspace['company_name']) ?></strong> — the principal granted
      SalesDesk access until <?= htmlspecialchars(date('j M Y, H:i', strtotime($sdWorkspace['delegation_expires_at']))) ?>.
      They see every change, and deals you close need their confirmation.
      <?php if (!empty($sdWorkspace['delegation_note'])): ?>
      <span class="ws-banner__reason">Their request: “<?= htmlspecialchars($sdWorkspace['delegation_note']) ?>”</span>
      <?php endif; ?>
      <?php else: ?>
      You’re viewing <strong><?= htmlspecialchars($sdWorkspace['company_name']) ?></strong> — read-only.
      <span class="ws-banner__reason"><?= htmlspecialchars($sdWorkspace['reason']) ?></span>
      <?php endif; ?>
    </span>
    <span class="ws-banner__actions">
      <a class="ws-banner__btn" href="/app/admin/workspace">Switch</a>
      <form method="POST" action="/app/admin/workspace" class="ws-banner__form">
        <input type="hidden" name="<?= htmlspecialchars(CSRF_TOKEN_NAME) ?>" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
        <input type="hidden" name="action" value="exit">
        <button class="ws-banner__btn ws-banner__btn--exit" type="submit">Exit to admin</button>
      </form>
    </span>
  </div>
</div>
<?php endif; ?>

<!-- ── Messages: success as a toast, errors inline ─────────── -->
<?php if ($flashOk): ?>
<div class="ui-toasts">
  <div class="ui-toast" role="status" data-autohide="6000">
    <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
    <span class="ui-toast__text"><?= htmlspecialchars($flashOk) ?></span>
    <button class="ui-toast__close" type="button" aria-label="Dismiss"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
  </div>
</div>
<?php endif; ?>
<?php if ($flashError): ?>
<div class="ui-flash">
  <div class="alert alert-error flash flash-error" role="alert">
    <i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i>
    <?= htmlspecialchars($flashError) ?>
  </div>
</div>
<?php endif; ?>

<!-- ── Page content ─────────────────────────────────────────── -->
<main class="app-body" id="main-content">
<?php
// 0065: announcement banners for brokers, dealer principals and sales execs (not admins, also not inside a workspace).
$sdBanners = [];
if (in_array($currentUserRole, ['broker', 'dealer', 'sales_exec'], true) && !str_starts_with($currentPath, '/app/announcements')) {
    require_once __DIR__ . '/../includes/announcements.php';
    try {
        $sdBanners = sdAnnBannersFor((int) ($_SESSION['user_id'] ?? 0), $currentUserRole);
    } catch (Throwable $sdErr) {
        error_log('[SalesDesk announcements] banner: ' . $sdErr->getMessage());
    }
}
foreach ($sdBanners as $sdB):
    $sdImp  = $sdB['tone'] === 'important';
    $sdText = preg_replace('/\s+/u', ' ', (string) $sdB['body']);
    $sdText = mb_strlen($sdText) > 180 ? mb_substr($sdText, 0, 177) . '…' : $sdText;
?>
  <aside class="ann-banner<?= $sdImp ? ' ann-banner--important' : '' ?>" aria-label="Announcement">
    <i class="<?= $sdImp ? 'fa-solid fa-triangle-exclamation' : 'fa-solid fa-bullhorn' ?> ann-banner__icon" aria-hidden="true"></i>
    <div class="ann-banner__text">
      <p class="ann-banner__title"><?= htmlspecialchars((string) $sdB['title']) ?></p>
      <p class="ann-banner__body"><?= htmlspecialchars($sdText) ?>
        <a href="/app/announcements#a<?= (int) $sdB['id'] ?>">Read more</a></p>
    </div>
    <form method="post" action="/app/announcements" class="ann-banner__close">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="dismiss">
      <input type="hidden" name="id" value="<?= (int) $sdB['id'] ?>">
      <input type="hidden" name="back" value="<?= htmlspecialchars((string) ($_SERVER['REQUEST_URI'] ?? '/app/announcements')) ?>">
      <button class="ui-iconbtn" type="submit" aria-label="Close this announcement"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
    </form>
  </aside>
<?php endforeach; ?>
  <?= $pageContent ?>
</main>

<?php if ($showNav): ?>
<!-- ── Phone / tablet bottom tab bar ────────────────────────── -->
<nav class="ui-tabbar" aria-label="Main navigation">
  <?php foreach ($tabItems as $it): $on = $navActive($it); ?>
  <a class="ui-tab<?= $on ? ' is-active' : '' ?>" href="<?= htmlspecialchars($navHref($it)) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
    <i class="<?= htmlspecialchars($it['icon']) ?>" aria-hidden="true"></i><span><?= htmlspecialchars($it['label']) ?></span>
    <?php if (!empty($it['badge'])): ?><span class="ui-badge" aria-hidden="true"><?= (int) $it['badge'] < 100 ? (int) $it['badge'] : '99+' ?></span><?php endif; ?>
  </a>
  <?php endforeach; ?>
  <a class="ui-tab<?= $moreActive ? ' is-active' : '' ?>" href="#ui-more" data-ui-more-open aria-haspopup="dialog" aria-expanded="false" aria-controls="ui-more">
    <i class="fa-solid fa-bars" aria-hidden="true"></i><span>More</span>
    <?php if ($moreBadge > 0): ?><span class="ui-badge" aria-hidden="true"><?= $moreBadge < 100 ? $moreBadge : '99+' ?></span><?php endif; ?>
  </a>
</nav>

<!-- ── "More" sheet: every place, plus the account ──────────── -->
<div class="ui-more" id="ui-more" role="dialog" aria-modal="true" aria-label="More" aria-hidden="true">
  <a class="ui-more__backdrop" href="#" data-ui-more-close tabindex="-1" aria-hidden="true"></a>
  <div class="ui-more__sheet">
    <div class="ui-more__grip" aria-hidden="true"></div>
    <div class="ui-more__head">
      <strong>Menu</strong>
      <a class="ui-iconbtn" href="#" data-ui-more-close aria-label="Close menu"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
    </div>
    <?php foreach ($nav['groups'] as $group): ?>
    <p class="ui-nav__group"><?= htmlspecialchars($group['label']) ?></p>
    <?php foreach ($group['items'] as $it): $on = $navActive($it); ?>
    <a class="ui-nav__link<?= $on ? ' is-active' : '' ?>" href="<?= htmlspecialchars($navHref($it)) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
      <i class="<?= htmlspecialchars($it['icon']) ?>" aria-hidden="true"></i><span><?= htmlspecialchars($it['label']) ?></span>
      <?php if (!empty($it['badge'])): ?><span class="ui-badge" aria-label="<?= (int) $it['badge'] ?> waiting"><?= (int) $it['badge'] < 100 ? (int) $it['badge'] : '99+' ?></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
    <?php endforeach; ?>
    <p class="ui-nav__group">Account</p>
    <a class="ui-nav__link" href="/app/notifications"><i class="fa-regular fa-bell" aria-hidden="true"></i><span>Notifications</span>
      <?php if ($unreadCount > 0): ?><span class="ui-badge"><?= $unreadLabel ?></span><?php endif; ?></a>
    <a class="ui-nav__link" href="<?= htmlspecialchars($settingsPath) ?>"><i class="fa-solid fa-gear" aria-hidden="true"></i><span>Account settings</span></a>
    <a class="ui-nav__link ui-menu__item--danger" href="/auth/logout"><i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i><span>Sign out</span></a>
  </div>
</div>
<?php endif; ?>

<!-- ── Scripts ─────────────────────────────────────────────── -->
<script src="<?= sdAsset('/assets/js/global.js') ?>"></script>
<script src="<?= sdAsset('/assets/js/app.js') ?>" defer></script>
<script src="<?= sdAsset('/assets/js/photo-fallback.js') ?>" defer></script>
<?php foreach (($pageScripts ?? []) as $pageScriptSrc): ?>
<script src="<?= sdAsset($pageScriptSrc) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
