<?php
/**
 * SalesDesk — Broker: back from signing in to a social platform (new pricing, phase 9, 0056; includes/social_signin.php).
 *
 * YouTube, TikTok, X, Facebook and Instagram send the broker here with a one-time code. The code is swapped for a token,
 * the account's follower count is read, the token is thrown away, and the broker goes back to their tier / reach page.
 * Register exactly this address (https://salesdesk.co.za/app/broker/social-callback) with every platform's app.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/social_signin.php';

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$userId = (int) $_SESSION['user_id'];
[$result, $msg] = sdSocialCallback($userId, $_GET);
$_SESSION[$result === 'error' ? 'flash_error' : 'flash_ok'] = $msg;
redirect('/app/broker/reach' . ($result === 'choose' ? '#socialChoose' : ''));
