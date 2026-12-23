<?php
/**
 * SalesDesk — a buyer signs out of My SalesDesk on this browser (0070). /account/sign-out?t=…
 * The header's Sign out link carries the start of this browser's CSRF token (views/partials/public-nav-state.php),
 * so another site can't sign a buyer out. Then back to the homepage.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/buyer_accounts.php';

applyCachePolicy('auth');

$t   = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$tok = substr((string) ($_SESSION[CSRF_TOKEN_NAME] ?? ''), 0, 16);
if ($tok !== '' && strlen($t) === 16 && hash_equals($tok, $t)) {
    sdBuyerSignOut(false);
    redirect('/');
}
redirect(sdBuyerId() ? '/account/' : '/');
