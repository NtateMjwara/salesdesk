<?php
/**
 * SalesDesk — Communications, part 2: announcements (0065, docs/decisions/communications.md; Sfiso, 13 Dec 2026).
 *
 * An admin with Communications writes an announcement for brokers, dealer principals and/or sales execs. When it goes
 * out (now, or at a time they pick; the hourly job publishes scheduled ones):
 *   - everyone in those roles with an active account gets a notification (the bell), linking to /app/announcements;
 *   - a banner shows at the top of their portal until they close it or it ends (ends_at);
 *   - optionally an email, queued and sent by the hourly job at up to SD_COMMS_EMAILS_PER_HOUR an hour (all of
 *     SalesDesk's email shares one mail account on shared hosting). Announcement emails carry an unsubscribe link
 *     (comms_email_prefs); account emails (leads, payouts, codes) can't be turned off.
 * Scheduled announcements can be cancelled; live ones can be ended early (the banner goes, unsent emails don't go).
 *
 * Mutating functions return [bool $ok, string $message] (create also returns errors by field).
 */

declare(strict_types=1);

require_once __DIR__ . '/comms.php';
require_once __DIR__ . '/cache.php';

/** Announcement emails sent per run of the hourly job. Override in includes/config.php if the host allows more. */
defined('SD_COMMS_EMAILS_PER_HOUR') || define('SD_COMMS_EMAILS_PER_HOUR', 80);

/** Who an announcement can go to: role => [column, label]. */
const SD_ANN_ROLES = [
    'broker'     => ['to_brokers', 'Brokers'],
    'dealer'     => ['to_dealers', 'Dealer principals'],
    'sales_exec' => ['to_execs', 'Sales execs'],
];

const SD_ANN_CACHE_KEY = 'comms_ann_active';

function sdAnnReady(): bool
{
    return sdComms2Ready();
}

/** The database's clock (dates typed in the form are compared with it, like the hourly job does). */
function sdAnnNow(): string
{
    return (string) Database::getInstance()->query("SELECT NOW()")->fetchColumn();
}


// ============================================================
// WRITING ONE
// ============================================================

/** Active accounts per role, and how many of them get announcement emails. */
function sdAnnAudienceCounts(): array
{
    $out = [];
    foreach (SD_ANN_ROLES as $role => $_) {
        $out[$role] = ['people' => 0, 'email' => 0];
    }
    if (!sdAnnReady()) {
        return $out;
    }
    $rows = Database::getInstance()->query("
        SELECT u.role, COUNT(*) AS people,
               SUM(u.email_verified = 1 AND COALESCE(pr.announcements_off, 0) = 0) AS email
        FROM users u LEFT JOIN comms_email_prefs pr ON pr.user_id = u.id
        WHERE u.status = 'active' AND u.role IN ('broker', 'dealer', 'sales_exec')
        GROUP BY u.role")->fetchAll();
    foreach ($rows as $r) {
        $out[$r['role']] = ['people' => (int) $r['people'], 'email' => (int) $r['email']];
    }
    return $out;
}

/** A link is a SalesDesk path ("/app/broker/plan") or an https:// address. */
function sdAnnLinkOk(string $url): bool
{
    return (bool) (preg_match('#^/(?!/)[A-Za-z0-9/_\-.?=&%\#]*$#', $url)
        || (str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL)));
}

/** The link as an absolute URL (for emails). */
function sdAnnAbsoluteLink(string $url): string
{
    return str_starts_with($url, '/') ? SITE_URL . $url : $url;
}

/**
 * Check the form. $forTest skips the time checks (a test email can be sent for any draft).
 *
 * @return array{0: array, 1: array<string,string>} [clean data, errors by field]
 */
function sdAnnClean(array $in, bool $forTest = false): array
{
    $err   = [];
    $title = trim(preg_replace('/\s+/u', ' ', (string) ($in['title'] ?? '')) ?? '');
    $body  = trim(preg_replace("/\n{3,}/", "\n\n", str_replace(["\r\n", "\r"], "\n", (string) ($in['body'] ?? ''))) ?? '');
    $label = trim(preg_replace('/\s+/u', ' ', (string) ($in['link_label'] ?? '')) ?? '');
    $url   = trim((string) ($in['link_url'] ?? ''));
    $tone  = ($in['tone'] ?? '') === 'important' ? 'important' : 'info';
    $roles = array_values(array_intersect(array_keys(SD_ANN_ROLES), (array) ($in['roles'] ?? [])));

    if ($title === '') {
        $err['title'] = 'Give it a title.';
    } elseif (mb_strlen($title) > 120) {
        $err['title'] = 'The title can be at most 120 characters.';
    }
    if ($body === '') {
        $err['body'] = 'Write the message.';
    } elseif (mb_strlen($body) > 2000) {
        $err['body'] = 'The message can be at most 2 000 characters.';
    }
    foreach (['title' => $title, 'body' => $body, 'link_label' => $label] as $f => $v) {
        if (!isset($err[$f]) && preg_match('/<[a-z\/!]/i', $v)) {
            $err[$f] = 'Type plain text: no HTML.';
        }
    }
    if (($label === '') !== ($url === '')) {
        $err['link_url'] = 'Give the link both a button label and an address, or leave both empty.';
    } elseif ($url !== '' && (!sdAnnLinkOk($url) || mb_strlen($url) > 300)) {
        $err['link_url'] = 'Use a SalesDesk page (starting with /, e.g. /app/broker/plan) or an https:// address.';
    } elseif (mb_strlen($label) > 40) {
        $err['link_url'] = 'The button label can be at most 40 characters.';
    }
    if (!$roles) {
        $err['roles'] = 'Choose who gets it.';
    }

    $now    = sdAnnNow();
    $starts = $now;
    $rawStart = trim((string) ($in['starts_at'] ?? ''));
    if ($rawStart !== '') {
        $d = DateTime::createFromFormat('Y-m-d\TH:i', $rawStart);
        if (!$d) {
            $err['starts_at'] = 'Pick a date and time, or leave it empty to send now.';
        } else {
            $starts = $d->format('Y-m-d H:i:00');
            if (!$forTest && $starts < $now) {
                $err['starts_at'] = 'That time has passed. Leave it empty to send now.';
            } elseif ($starts > date('Y-m-d H:i:s', strtotime($now . ' +90 days'))) {
                $err['starts_at'] = 'Schedule it at most 90 days ahead.';
            }
        }
    }
    $ends = null;
    $rawEnd = trim((string) ($in['ends_on'] ?? ''));
    if ($rawEnd !== '') {
        $d = DateTime::createFromFormat('Y-m-d', $rawEnd);
        if (!$d) {
            $err['ends_on'] = 'Pick a date, or leave it empty to show the banner until people close it.';
        } else {
            $ends = $d->format('Y-m-d 23:59:59');
            if (!$forTest && $ends <= $starts) {
                $err['ends_on'] = 'The banner has to end after it starts.';
            }
        }
    }
    return [[
        'title' => $title, 'body' => $body, 'link_label' => $label !== '' ? $label : null, 'link_url' => $url !== '' ? $url : null,
        'tone' => $tone, 'roles' => $roles, 'send_email' => !empty($in['send_email']), 'starts_at' => $starts, 'ends_at' => $ends,
        'now' => $rawStart === '',
    ], $err];
}

/** Save a new announcement; publish it straight away when it starts now. @return array{0:bool,1:string,2:array} */
function sdAnnCreate(array $in, int $actorId): array
{
    if (!sdAnnReady() || !sdCommsCanUse($actorId)) {
        return [false, 'Announcements aren’t available.', []];
    }
    [$a, $err] = sdAnnClean($in);
    if ($err) {
        return [false, 'Nothing was sent. Fix the fields marked below.', $err];
    }
    $pdo = Database::getInstance();
    $pdo->prepare("INSERT INTO comms_announcements (title, body, link_label, link_url, tone, to_brokers, to_dealers, to_execs, send_email, starts_at, ends_at, created_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$a['title'], $a['body'], $a['link_label'], $a['link_url'], $a['tone'],
                   in_array('broker', $a['roles'], true) ? 1 : 0, in_array('dealer', $a['roles'], true) ? 1 : 0, in_array('sales_exec', $a['roles'], true) ? 1 : 0,
                   $a['send_email'] ? 1 : 0, $a['starts_at'], $a['ends_at'], $actorId]);
    $id = (int) $pdo->lastInsertId();
    writeAuditLog('comms.announcement_created', 'comms_announcement', $id, null,
        ['title' => $a['title'], 'roles' => $a['roles'], 'email' => $a['send_email'], 'starts_at' => $a['starts_at'], 'ends_at' => $a['ends_at']], $actorId);

    if (!$a['now']) {
        return [true, 'Scheduled for ' . date('j M Y \a\t H:i', strtotime($a['starts_at'])) . '. It goes out within the hour after that.', []];
    }
    $n = sdAnnPublish($id);
    return [true, 'Sent to ' . $n . ' ' . ($n === 1 ? 'person' : 'people') . '.' . ($a['send_email'] ? ' Emails go out over the next hours, up to ' . SD_COMMS_EMAILS_PER_HOUR . ' an hour.' : ''), []];
}

/** Roles an announcement row goes to. */
function sdAnnRoles(array $a): array
{
    return array_keys(array_filter(SD_ANN_ROLES, static fn($r) => (int) ($a[$r[0]] ?? 0) === 1));
}

/** Send it out: notifications, banner (by being published), emails queued. Returns how many people it reached. */
function sdAnnPublish(int $id): int
{
    $pdo  = Database::getInstance();
    $lock = (int) $pdo->query("SELECT GET_LOCK('sd_comms_ann_publish', 30)")->fetchColumn();
    if (!$lock) {
        return 0;
    }
    try {
        $st = $pdo->prepare("SELECT * FROM comms_announcements WHERE id = ? AND published_at IS NULL AND withdrawn_at IS NULL LIMIT 1");
        $st->execute([$id]);
        $a = $st->fetch();
        if (!$a) {
            return 0;
        }
        $roles = sdAnnRoles($a);
        if (!$roles) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($roles), '?'));

        $pdo->beginTransaction();
        $excerpt = mb_strlen((string) $a['body']) > 280 ? mb_substr((string) $a['body'], 0, 277) . '…' : (string) $a['body'];
        $meta    = json_encode(['link' => '/app/announcements#a' . $id, 'announcement_id' => $id]);
        $ins = $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at)
                              SELECT u.id, 'announcement', ?, ?, ?, NOW() FROM users u WHERE u.status = 'active' AND u.role IN ({$in})");
        $ins->execute(array_merge([mb_substr((string) $a['title'], 0, 150), $excerpt, $meta], $roles));
        $count = $ins->rowCount();
        if ((int) $a['send_email'] === 1) {
            $pdo->prepare("INSERT IGNORE INTO comms_email_queue (announcement_id, user_id)
                           SELECT ?, u.id FROM users u LEFT JOIN comms_email_prefs pr ON pr.user_id = u.id
                           WHERE u.status = 'active' AND u.email_verified = 1 AND u.role IN ({$in}) AND COALESCE(pr.announcements_off, 0) = 0")
                ->execute(array_merge([$id], $roles));
        }
        $pdo->prepare("UPDATE comms_announcements SET published_at = NOW(), recipients = ? WHERE id = ?")->execute([$count, $id]);
        $pdo->commit();
        writeAuditLog('comms.announcement_published', 'comms_announcement', $id, null, ['recipients' => $count], null);
        sdCacheForget(SD_ANN_CACHE_KEY);
        return $count;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SalesDesk announcements] publish ' . $id . ': ' . $e->getMessage());
        return 0;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('sd_comms_ann_publish')");
    }
}

/** Cancel a scheduled one, or end a live one early. @return array{0:bool,1:string} */
function sdAnnWithdraw(int $id, int $actorId): array
{
    if (!sdAnnReady() || !sdCommsCanUse($actorId)) {
        return [false, 'Announcements aren’t available.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT * FROM comms_announcements WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    $a = $st->fetch();
    if (!$a || $a['withdrawn_at'] !== null) {
        return [false, 'That announcement has already been stopped.'];
    }
    $pdo->prepare("UPDATE comms_announcements SET withdrawn_at = NOW(), withdrawn_by = ? WHERE id = ?")->execute([$actorId, $id]);
    $skipped = $pdo->prepare("UPDATE comms_email_queue SET status = 'skipped', error = 'Announcement stopped' WHERE announcement_id = ? AND status = 'queued'");
    $skipped->execute([$id]);
    writeAuditLog('comms.announcement_withdrawn', 'comms_announcement', $id, null, ['was_published' => $a['published_at'] !== null, 'emails_stopped' => $skipped->rowCount()], $actorId);
    sdCacheForget(SD_ANN_CACHE_KEY);
    return [true, $a['published_at'] === null
        ? 'Cancelled. Nothing went out.'
        : 'Ended. The banner is gone' . ($skipped->rowCount() ? ' and ' . $skipped->rowCount() . ' unsent emails won’t go' : '') . '. Notifications already delivered stay.'];
}

/** scheduled | live | ended | cancelled | stopped */
function sdAnnStatus(array $a, ?string $now = null): string
{
    $now ??= date('Y-m-d H:i:s');
    if ($a['withdrawn_at'] !== null) {
        return $a['published_at'] === null ? 'cancelled' : 'stopped';
    }
    if ($a['published_at'] === null) {
        return 'scheduled';
    }
    return ($a['ends_at'] !== null && $a['ends_at'] < $now) ? 'ended' : 'live';
}

/** Every announcement, newest first, with email progress and how many closed the banner. */
function sdAnnList(int $limit = 100): array
{
    if (!sdAnnReady()) {
        return [];
    }
    return Database::getInstance()->query("
        SELECT a.*,
               TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS author,
               (SELECT COUNT(*) FROM comms_email_queue q WHERE q.announcement_id = a.id AND q.status = 'queued') AS emails_queued,
               (SELECT COUNT(*) FROM comms_email_queue q WHERE q.announcement_id = a.id AND q.status = 'sent')   AS emails_sent,
               (SELECT COUNT(*) FROM comms_email_queue q WHERE q.announcement_id = a.id AND q.status = 'failed') AS emails_failed,
               (SELECT COUNT(*) FROM comms_announcement_dismissals d WHERE d.announcement_id = a.id) AS dismissed
        FROM comms_announcements a LEFT JOIN profiles p ON p.user_id = a.created_by
        ORDER BY a.id DESC LIMIT " . max(1, $limit))->fetchAll();
}

function sdAnnGet(int $id): ?array
{
    if (!sdAnnReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM comms_announcements WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}


// ============================================================
// WHAT USERS SEE
// ============================================================

/** Announcements whose banner is showing now (all roles), cached 2 minutes. Not personal. */
function sdAnnActive(): array
{
    if (!sdAnnReady()) {
        return [];
    }
    return sdCache(SD_ANN_CACHE_KEY, 120, static fn(): array => Database::getInstance()->query("
        SELECT id, title, body, link_label, link_url, tone, to_brokers, to_dealers, to_execs, published_at, ends_at
        FROM comms_announcements
        WHERE published_at IS NOT NULL AND withdrawn_at IS NULL AND (ends_at IS NULL OR ends_at > NOW())
        ORDER BY (tone = 'important') DESC, published_at DESC LIMIT 20")->fetchAll());
}

/** The banners this person should see now (at most 2), newest important ones first. */
function sdAnnBannersFor(int $userId, string $role): array
{
    if ($userId <= 0 || !isset(SD_ANN_ROLES[$role])) {
        return [];
    }
    $col  = SD_ANN_ROLES[$role][0];
    $mine = array_values(array_filter(sdAnnActive(), static fn($a) => (int) $a[$col] === 1));
    if (!$mine) {
        return [];
    }
    $ids = array_map(static fn($a) => (int) $a['id'], $mine);
    $st  = Database::getInstance()->prepare("SELECT announcement_id FROM comms_announcement_dismissals WHERE user_id = ? AND announcement_id IN (" . implode(',', $ids) . ")");
    $st->execute([$userId]);
    $closed = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    return array_slice(array_values(array_filter($mine, static fn($a) => !isset($closed[(int) $a['id']]))), 0, 2);
}

/** They closed the banner. */
function sdAnnDismiss(int $userId, int $annId): void
{
    if ($userId > 0 && $annId > 0 && sdAnnReady()) {
        Database::getInstance()->prepare("INSERT IGNORE INTO comms_announcement_dismissals (announcement_id, user_id) VALUES (?, ?)")->execute([$annId, $userId]);
    }
}

/** Announcements for this role from the last 6 months, newest first (the /app/announcements page). */
function sdAnnForRole(string $role): array
{
    if (!sdAnnReady() || !isset(SD_ANN_ROLES[$role])) {
        return [];
    }
    $col = SD_ANN_ROLES[$role][0];
    return Database::getInstance()->query("
        SELECT id, title, body, link_label, link_url, tone, published_at, ends_at
        FROM comms_announcements
        WHERE {$col} = 1 AND published_at IS NOT NULL AND withdrawn_at IS NULL AND published_at > NOW() - INTERVAL 6 MONTH
        ORDER BY published_at DESC LIMIT 50")->fetchAll();
}


// ============================================================
// EMAILS
// ============================================================

/** Their unsubscribe token (made the first time). */
function sdAnnPrefsToken(int $userId): string
{
    $pdo = Database::getInstance();
    $pdo->prepare("INSERT IGNORE INTO comms_email_prefs (user_id, announcements_off, token) VALUES (?, 0, ?)")->execute([$userId, bin2hex(random_bytes(24))]);
    $st = $pdo->prepare("SELECT token FROM comms_email_prefs WHERE user_id = ?");
    $st->execute([$userId]);
    return (string) $st->fetchColumn();
}

/** The person an unsubscribe link belongs to, or null. */
function sdAnnPrefsByToken(string $token): ?array
{
    if (!sdAnnReady() || !preg_match('/^[a-f0-9]{48}$/', $token)) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT pr.user_id, pr.announcements_off, u.email FROM comms_email_prefs pr JOIN users u ON u.id = pr.user_id WHERE pr.token = ? LIMIT 1");
    $st->execute([$token]);
    return $st->fetch() ?: null;
}

/** Turn announcement emails off or on. @return array{0:bool,1:string} */
function sdAnnSetEmailsOff(int $userId, bool $off, string $via): array
{
    sdAnnPrefsToken($userId);
    Database::getInstance()->prepare("UPDATE comms_email_prefs SET announcements_off = ? WHERE user_id = ?")->execute([$off ? 1 : 0, $userId]);
    if ($off) {
        Database::getInstance()->prepare("UPDATE comms_email_queue SET status = 'skipped', error = 'Turned off announcement emails' WHERE user_id = ? AND status = 'queued'")->execute([$userId]);
    }
    writeAuditLog($off ? 'comms.announcements_email_off' : 'comms.announcements_email_on', 'user', $userId, null, ['via' => $via], $userId);
    return [true, $off ? 'Done. We won’t email you announcements. You’ll still see them in SalesDesk.' : 'Announcement emails are back on.'];
}

/** The announcement email. $a: title, body, link_label, link_url, tone. Returns [subject, html, text]. */
function sdAnnEmail(array $a, string $unsubscribeUrl): array
{
    $important = ($a['tone'] ?? '') === 'important';
    $subject   = ($important ? 'Important: ' : '') . $a['title'];
    $link      = !empty($a['link_url']) ? sdAnnAbsoluteLink((string) $a['link_url']) : null;
    $readUrl   = SITE_URL . '/app/announcements';

    $sections = sdCommsSection(sdCommsHeadingHtml($important ? 'Important' : 'Announcement', (string) $a['title'], $important ? 'red' : 'orange')
            . sdCommsParasHtml((string) $a['body']), '0 32px ' . ($link ? '8px' : '18px'))
        . ($link ? sdCommsSection(sdCommsButtonHtml((string) $a['link_label'], $link), '0 32px 24px') : '')
        . sdCommsSignatureSection('');
    $u = sdCommsE($unsubscribeUrl);
    $footer = sdCommsFooterLine('You’re getting this because you have a SalesDesk account. You can also read it in SalesDesk under <a href="' . sdCommsE($readUrl) . '" style="color:#475569;">Announcements</a>.')
        . sdCommsFooterLine('<a href="' . $u . '" style="color:#475569;text-decoration:underline;">Stop announcement emails</a> &middot; account emails (leads, payouts, sign-in codes) still arrive.');
    $excerpt = mb_substr(preg_replace('/\s+/u', ' ', (string) $a['body']) ?? '', 0, 110);
    $html = sdCommsEmailShell($subject, $excerpt, $sections, $footer);
    $text = $a['title'] . "\n\n" . trim((string) $a['body']) . "\n\n"
        . ($link ? $a['link_label'] . ': ' . $link . "\n\n" : '')
        . sdCommsSignatureText() . "\n\n--\nYou're getting this because you have a SalesDesk account.\nStop announcement emails: {$unsubscribeUrl}\n";
    return [$subject, $html, $text];
}

/** Send a draft to the admin's own address. @return array{0:bool,1:string,2:array} */
function sdAnnSendTest(array $in, int $actorId): array
{
    [$a, $err] = sdAnnClean($in, true);
    unset($err['roles'], $err['starts_at'], $err['ends_on']);
    if ($err) {
        return [false, 'No test was sent. Fix the fields marked below.', $err];
    }
    $me = sdCommsMe($actorId);
    if (!$me) {
        return [false, 'Your account was not found.', []];
    }
    [$subject, $html, $text] = sdAnnEmail($a, SITE_URL . '/auth/announcement-emails');
    [$ok, $e] = sdCommsMail((string) $me['email'], '[Test] ' . $subject, $html, $text);
    return $ok ? [true, 'A test is on its way to ' . $me['email'] . '. Nothing else was sent.', []] : [false, 'The test email could not be sent: ' . $e, []];
}

/** Publish scheduled announcements that are due. */
function sdAnnPublishDue(): array
{
    if (!sdAnnReady()) {
        return ['Announcements: waiting for database update 0065.'];
    }
    $ids = Database::getInstance()->query("SELECT id FROM comms_announcements WHERE published_at IS NULL AND withdrawn_at IS NULL AND starts_at <= NOW() ORDER BY starts_at")->fetchAll(PDO::FETCH_COLUMN);
    $lines = [];
    foreach ($ids as $id) {
        $lines[] = 'Announcement ' . (int) $id . ' went out to ' . sdAnnPublish((int) $id) . ' people.';
    }
    return $lines ?: ['Announcements: none due.'];
}

/** Send up to $max queued announcement emails (re-checking each person first). */
function sdAnnSendQueued(int $max = SD_COMMS_EMAILS_PER_HOUR): array
{
    if (!sdAnnReady()) {
        return [];
    }
    $pdo  = Database::getInstance();
    $rows = $pdo->query("
        SELECT q.id, q.user_id, u.email, u.status AS user_status, COALESCE(pr.announcements_off, 0) AS off,
               a.title, a.body, a.link_label, a.link_url, a.tone, a.withdrawn_at
        FROM comms_email_queue q
        JOIN comms_announcements a ON a.id = q.announcement_id
        JOIN users u ON u.id = q.user_id
        LEFT JOIN comms_email_prefs pr ON pr.user_id = q.user_id
        WHERE q.status = 'queued'
        ORDER BY q.id LIMIT " . max(1, $max))->fetchAll();
    $sent = $failed = $skipped = 0;
    $upd  = $pdo->prepare("UPDATE comms_email_queue SET status = ?, error = ?, sent_at = IF(? = 'sent', NOW(), sent_at) WHERE id = ?");
    foreach ($rows as $r) {
        if ($r['withdrawn_at'] !== null || $r['user_status'] !== 'active' || (int) $r['off'] === 1) {
            $upd->execute(['skipped', 'No longer due', 'skipped', (int) $r['id']]);
            $skipped++;
            continue;
        }
        [$subject, $html, $text] = sdAnnEmail($r, SITE_URL . '/auth/announcement-emails?t=' . sdAnnPrefsToken((int) $r['user_id']));
        $oneClick = SITE_URL . '/api/email/announcement-unsubscribe.php?t=' . sdAnnPrefsToken((int) $r['user_id']);
        [$ok, $err] = sdCommsMail((string) $r['email'], $subject, $html, $text, $oneClick);
        $upd->execute([$ok ? 'sent' : 'failed', $ok ? null : $err, $ok ? 'sent' : 'failed', (int) $r['id']]);
        $ok ? $sent++ : $failed++;
    }
    $left = (int) $pdo->query("SELECT COUNT(*) FROM comms_email_queue WHERE status = 'queued'")->fetchColumn();
    return ["Announcement emails: {$sent} sent, {$failed} failed, {$skipped} no longer due; {$left} waiting for the next run."];
}
