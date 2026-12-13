<?php
/**
 * SalesDesk — Admin → Communications: an email as people will see it (0064, 0065). Opens in its own tab.
 *
 *   GET                              the broker invite in the saved wording, with an example name and source
 *   POST f[…] (Email wording)        the broker invite in the wording typed in the editor, before it's saved
 *   GET  ?kind=announcement&id=N     an announcement's email
 *   POST ?kind=announcement (form)   the announcement being written, before it's sent
 *
 * Emails keep inline styles, which the site's Content-Security-Policy blocks, so this response replaces the policy
 * with one that allows inline styles and nothing else: no scripts, no forms, no framing.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/announcements.php';

applyCachePolicy('auth');
requireComms();
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) {
    validateCSRF();
}

if (($_GET['kind'] ?? '') === 'announcement') {
    if ($isPost) {
        [$a] = sdAnnClean($_POST, true);
        if ($a['title'] === '') {
            $a['title'] = 'Your title';
        }
        if ($a['body'] === '') {
            $a['body'] = 'Your message.';
        }
        if ($a['link_url'] !== null && !sdAnnLinkOk($a['link_url'])) {
            $a['link_url'] = null;
        }
    } else {
        $a = sdAnnGet((int) ($_GET['id'] ?? 0));
        if (!$a) {
            http_response_code(404);
            exit('That announcement was not found.');
        }
    }
    [, $html] = sdAnnEmail($a, SITE_URL . '/auth/announcement-emails');
} else {
    $tpl = null;
    if ($isPost && sdComms2Ready()) {
        [$tpl] = sdCommsTemplateClean('broker_invite', (array) ($_POST['f'] ?? []));
    }
    [, $html] = sdCommsSampleInvite('Thandi Mokoena', 'referred by Lerato Dube, a SalesDesk broker', $tpl);
}

header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src https: data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
header('Content-Type: text/html; charset=utf-8');
echo $html;
