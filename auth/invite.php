<?php
/**
 * SalesDesk — the "Create my free desk" link in a broker invite (0064, includes/comms.php).
 * Route: /auth/invite?t={token}
 *
 * Notes the first time the link is followed, then starts the sign-up wizard as a broker with their email address
 * filled in. A link that doesn't work any more still leads to sign-up, just without the email.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/comms.php';

applyCachePolicy('auth');

if (!empty($_SESSION['user_id'])) {
    redirect('/auth/register');   // signed in already: register.php sends them to their dashboard
}

$invite = sdCommsInviteByToken((string) ($_GET['t'] ?? ''));
if (!$invite) {
    redirect('/auth/register');
}
sdCommsMarkOpened($invite);

// After 7 days the invite keeps no address (0065): the link still starts sign-up as a broker, just without it.
$inviteEmail = (string) ($invite['email'] ?? '');
if ($inviteEmail !== '') {
    $st = Database::getInstance()->prepare("SELECT 1 FROM users WHERE email = ? AND status <> 'pending' LIMIT 1");
    $st->execute([$inviteEmail]);
    if ($st->fetchColumn()) {
        redirect('/auth/login');   // they joined since
    }
}

// A fresh wizard at step 1, as a broker, with the address the invite went to if we still have it (they can change it).
unset($_SESSION['wz']);
$_SESSION['wz'] = [
    'step' => 1, 'role' => 'broker', 'email' => $inviteEmail, 'user_id' => null,
    'first_name' => '', 'last_name' => '', 'phone' => '', 'bio' => '', 'province' => '', 'municipality' => '', 'city' => '',
    'suburb' => '', 'desk_display_name' => '', 'desk_slug' => '', 'company_name' => '', 'brand_focus' => '', 'cipc_doc_url' => null,
    'dealer_id' => null, 'dealer_name' => '', 'job_title' => '', 'org_ids' => [],
];
redirect('/auth/register');
