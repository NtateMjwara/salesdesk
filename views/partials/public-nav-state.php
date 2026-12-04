<?php
/**
 * SalesDesk — Public header state (Dec 2026)
 * views/partials/public-nav-state.php
 *
 * What the public header needs to know: the visitor, whether someone is signed in (name, role, dashboard
 * link), the saved-cars count and the professional pages' links. Shared by views/layout-public.php and
 * views/layout-auth.php, so sign-in and sign-up get the same header as the rest of the site.
 * Safe to require twice (it only fills what isn't set).
 */

$hideNavSearch = $hideNavSearch ?? false;
$navMode       = 'buyer';   // one header for the whole public site (Dec 2026)

// The professional pages, for the pro navigation (also the buyer site's "For brokers & dealers" menu).
$proLinks = [
    ['/how-it-works/brokers',    'fa-solid fa-id-card',       'For brokers',      'Run an online showroom of dealer stock'],
    ['/how-it-works/dealers',    'fa-solid fa-store',         'For dealerships',  'Put your stock in front of brokers'],
    ['/how-it-works/sales-exec', 'fa-solid fa-user-tie',      'For sales executives', 'Bring your network to your dealership'],
    ['/pricing',                 'fa-solid fa-tags',          'Pricing',          'Free to start, plans for brokers and businesses'],
];
$navPath = $navPath ?? parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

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

$navInitials = $navLoggedIn
    ? strtoupper(substr($navFirstName ?: 'A', 0, 1))
    : '';

// Saved-cars count for the nav heart (visitor-scoped, no login needed).
$navWishlistCount = 0;
if (!empty($visitor['id']) && function_exists('getWishlistCarIds')) {
    try { $navWishlistCount = count(getWishlistCarIds((int) $visitor['id'])); } catch (Throwable) {}
}

// Commission figures are for the trade, not buyers (see car detail).
$navIsTrade = $navLoggedIn && in_array($navUserRole, ['broker', 'sales_exec', 'dealer', 'admin'], true);

