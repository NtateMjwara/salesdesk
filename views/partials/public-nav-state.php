<?php
/**
 * SalesDesk — Public header state (Dec 2026)
 * views/partials/public-nav-state.php
 *
 * What the public header needs to know: the visitor, whether someone is signed in (name, role, dashboard
 * link), the saved-cars count and the audience strip. Shared by views/layout-public.php and
 * views/layout-auth.php, so sign-in and sign-up get the same header as the rest of the site.
 * Safe to require twice (it only fills what isn't set).
 */

$hideNavSearch = $hideNavSearch ?? false;
$navMode       = 'buyer';   // one header for the whole public site (Dec 2026)

$navPath = $navPath ?? parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// The audience strip on top of the header (Sfiso, 21 Dec 2026, docs/decisions/audience-homepages.md): one homepage
// for each. Buyers is the site itself, so every page that isn't the Brokers or Dealerships homepage marks Buyers.
// A page can set $navAudience itself. No sales exec tab: execs join through their dealership.
$navAudiences = [
    ['buyers',  '/',        'Buyers'],
    ['brokers', '/brokers', 'Brokers'],
    ['dealers', '/dealers', 'Dealerships'],
];
$navAudience = $navAudience ?? match (rtrim($navPath, '/')) {
    '/brokers' => 'brokers',
    '/dealers' => 'dealers',
    default    => 'buyers',
};

// ── Visitor session (read only if the caller hasn't loaded it: the header never creates one; Dec 2026 audit) ──
if (!isset($visitor) || empty($visitor['id'])) {
    if (!function_exists('sdVisitorPeek')) {
        require_once __DIR__ . '/../../includes/visitor.php';
    }
    $visitor = sdVisitorPeek();
}

// ── Auth-aware nav state ──────────────────────────────────────
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$navLoggedIn  = !empty($_SESSION['user_id']);
$navUserRole  = $_SESSION['user_role'] ?? '';
$navFirstName = '';
$navDashLink  = '/auth/login';

if ($navLoggedIn) {
    $navFirstName = $_SESSION['nav_first_name'] ?? '';
    if (!$navFirstName && !empty($_SESSION['user_id'])) {
        try {
            $pdo   = \Database::getInstance();
            $pstmt = $pdo->prepare("SELECT first_name FROM profiles WHERE user_id = ? LIMIT 1");
            $pstmt->execute([(int)$_SESSION['user_id']]);
            $prow         = $pstmt->fetch();
            $navFirstName = $prow['first_name'] ?? '';
            $_SESSION['nav_first_name'] = $navFirstName;
        } catch (Throwable) {}
    }
    $navDashLink = match($navUserRole) {
        'dealer'     => '/app/dealer/dashboard',
        'sales_exec' => '/app/exec/dashboard',
        'admin'      => '/app/admin/users',
        default      => '/app/broker/dashboard',
    };
}

// 0070: a buyer signed in to their personal account (My SalesDesk) gets the same signed-in header, with their own
// links. A portal sign-in on the same browser wins (trade pages, commission figures).
$navDashLabel = 'My dashboard';
$navLogoutUrl = '/auth/logout';
$navBuyer     = null;
if (!$navLoggedIn) {
    require_once __DIR__ . '/../../includes/buyer_accounts.php';
    $navBuyer = sdBuyerCurrent();
    if ($navBuyer) {
        require_once __DIR__ . '/../../includes/csrf.php';
        $navLoggedIn  = true;
        $navUserRole  = 'buyer';
        $navFirstName = (string) ($navBuyer['first_name'] ?? '');
        $navDashLink  = '/account/';
        $navDashLabel = 'My SalesDesk';
        $navLogoutUrl = '/account/sign-out?t=' . rawurlencode(substr(generateCSRFToken(), 0, 16));
    }
}
// Sign up: buyers open a personal account; the Brokers and Dealerships homepages open "Create a selling account" with
// their card chosen (0071).
$navSignupUrl = !sdSchemaHasTables('buyer_accounts') ? '/auth/register' : match ($navAudience) {
    'brokers' => '/auth/login?as=sell&new=1&pick=broker',
    'dealers' => '/auth/login?as=sell&new=1&pick=dealer',
    default   => '/auth/login?signup=1',
};

$navInitials = $navLoggedIn
    ? strtoupper(mb_substr($navFirstName ?: ($navBuyer['email'] ?? 'A'), 0, 1))
    : '';

// Saved-cars count for the nav heart (visitor-scoped, no login needed).
$navWishlistCount = 0;
if ((!empty($visitor['id']) || $navBuyer) && function_exists('getWishlistCarIds')) {
    try { $navWishlistCount = count(getWishlistCarIds((int) $visitor['id'])); } catch (Throwable) {}
}

// Commission figures are for the trade, not buyers (see car detail).
$navIsTrade = $navLoggedIn && in_array($navUserRole, ['broker', 'sales_exec', 'dealer', 'admin'], true);

