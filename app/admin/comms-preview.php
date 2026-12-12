<?php
/**
 * SalesDesk — Admin → Communications: the invite email as people will see it (0064), with an example name and
 * source. Opens in its own tab.
 *
 * Emails keep inline styles, which the site's Content-Security-Policy blocks, so this response replaces the policy
 * with one that allows inline styles and nothing else: no scripts, no forms, no framing.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/comms.php';

applyCachePolicy('auth');
requireComms();

header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src https: data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
header('Content-Type: text/html; charset=utf-8');

[, $html] = sdCommsSampleInvite();
echo $html;
