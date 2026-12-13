<?php
/**
 * SalesDesk — Communications, part 3: two-way messages (0066, docs/decisions/communications.md).
 *
 * Decided by Sfiso (12–13 Dec 2026):
 *   - One Messages feature for brokers, dealer principals and sales execs: a conversation with "SalesDesk" in the
 *     portal, an email when a new message arrives, replies in the portal (not by email).
 *   - Users can start conversations too (a support line), not only reply.
 *   - On the admin side, one shared SalesDesk team inbox (like Admin → SalesDesk leads), not one admin's.
 *   - A message to a dealership goes to a named person (its principal or one of its sales execs).
 *   - Admins who aren't superadmins only message people in their own portfolio (adminUserScopeSql(), the same rule
 *     as the Users page). Superadmins see every conversation.
 *
 * A conversation (comms_threads) is one subject with one person. "Needs a reply" = open and the person wrote last.
 * The team closes a conversation when it's done; a new message from the person opens it again.
 *
 * Emails (one at a time, never a flood):
 *   - to the person when the team writes, unless we already emailed them about this conversation and they haven't
 *     opened it since (user_emailed_at); with a bell notification on the same rule;
 *   - to the team mailbox (SD_MSG_TEAM_INBOX, support@ by default) when the person writes, on the same rule
 *     (team_emailed_at / team_read_at).
 *
 * Text only: no photos or documents (Sfiso, 13 Dec 2026).
 * Kept 2 years after the last message, then deleted with its messages and bell notifications (sdMsgCleanupOld(), run
 * by the hourly Communications job).
 *
 * Mutating functions return [bool $ok, string $message, ...].
 */

declare(strict_types=1);

require_once __DIR__ . '/comms.php';

/** Who can message SalesDesk, and be messaged. */
const SD_MSG_ROLES = ['broker', 'dealer', 'sales_exec'];

/** Longest message and subject. */
const SD_MSG_BODY_MAX    = 4000;
const SD_MSG_SUBJECT_MAX = 150;

/** What one person can send in 24 hours (stops abuse; the team has no limit). */
const SD_MSG_USER_NEW_PER_DAY  = 3;
const SD_MSG_USER_MSGS_PER_DAY = 40;

/** How long a conversation is kept after its last message (Sfiso, 13 Dec 2026; POPIA). Then it is deleted. */
const SD_MSG_KEEP_YEARS = 2;

/** Where "someone wrote to SalesDesk" emails go. Override in includes/config.php. */
defined('SD_MSG_TEAM_INBOX') || define('SD_MSG_TEAM_INBOX', SD_COMMS_REPLY_TO);


// ============================================================
// READINESS, ACCESS, PEOPLE
// ============================================================

/** True once 0066 has run (and 0064/0065 before it). */
function sdMsgReady(): bool
{
    try {
        return sdComms2Ready() && sdSchemaHasTables('comms_threads', 'comms_messages');
    } catch (Throwable) {
        return false;
    }
}

/** Can this person use Messages (an active broker, dealer principal or sales exec)? */
function sdMsgUserCanUse(int $userId, ?string $role = null): bool
{
    if ($userId <= 0 || !sdMsgReady()) {
        return false;
    }
    if ($role !== null && !in_array($role, SD_MSG_ROLES, true)) {
        return false;
    }
    $st = Database::getInstance()->prepare("SELECT role FROM users WHERE id = ? AND status = 'active' LIMIT 1");
    $st->execute([$userId]);
    return in_array((string) $st->fetchColumn(), SD_MSG_ROLES, true);
}

/** Page guard for the person's Messages pages. */
function requireMessagesUser(): int
{
    requireLogin();
    $uid  = (int) ($_SESSION['user_id'] ?? 0);
    $role = (string) ($_SESSION['user_role'] ?? '');
    if ($role === 'admin') {
        redirect(sdCommsCanUse($uid) ? '/app/admin/comms-messages' : adminHomePath());
    }
    if (!sdMsgUserCanUse($uid, $role)) {
        $_SESSION['flash_error'] = 'Messages aren’t available on your account yet.';
        redirect(match ($role) {
            'dealer'     => '/app/dealer/dashboard',
            'sales_exec' => '/app/exec/dashboard',
            'broker'     => '/app/broker/dashboard',
            default      => '/',
        });
    }
    return $uid;
}

/** WHERE fragment: the people this admin may message (role + status + portfolio). @return array{0:string,1:array} */
function sdMsgPeopleScopeSql(int $adminId, string $alias = 'u'): array
{
    [$scope, $params] = adminUserScopeSql($adminId, $alias);
    $in = "'" . implode("','", SD_MSG_ROLES) . "'";
    return ["{$alias}.role IN ({$in}) AND ({$scope})", $params];
}

/** Can this admin see (and write to) this person? */
function sdMsgTeamCanSee(int $adminId, int $userId): bool
{
    if ($userId <= 0 || !sdCommsCanUse($adminId)) {
        return false;
    }
    [$scope, $params] = sdMsgPeopleScopeSql($adminId, 'u');
    $st = Database::getInstance()->prepare("SELECT 1 FROM users u WHERE u.id = ? AND {$scope} LIMIT 1");
    $st->execute(array_merge([$userId], $params));
    return (bool) $st->fetchColumn();
}

/** SELECT columns describing a person (alias u, profiles p): name, role, where they work. */
function sdMsgPersonCols(string $u = 'u', string $p = 'p'): string
{
    return "{$u}.id AS person_id, {$u}.email AS person_email, {$u}.role AS person_role, {$u}.status AS person_status,
            {$p}.first_name AS person_first, {$p}.last_name AS person_last,
            (SELECT d.company_name FROM dealers d WHERE d.user_id = {$u}.id ORDER BY d.id LIMIT 1) AS person_dealer,
            (SELECT d2.company_name FROM sales_executives se JOIN dealers d2 ON d2.id = se.dealer_id
              WHERE se.user_id = {$u}.id AND se.left_at IS NULL ORDER BY se.id DESC LIMIT 1) AS person_exec_dealer,
            (SELECT s.display_name FROM salesdesks s WHERE s.user_id = {$u}.id ORDER BY s.id LIMIT 1) AS person_desk";
}

/** "Thabo Nkosi" (or the email address if there's no name yet). */
function sdMsgPersonName(array $r): string
{
    $n = trim(($r['person_first'] ?? '') . ' ' . ($r['person_last'] ?? ''));
    return $n !== '' ? $n : (string) ($r['person_email'] ?? 'Someone');
}

/** "Broker · Thabo's Desk", "Dealer principal · ABC Motors", "Sales exec · ABC Motors". */
function sdMsgPersonLabel(array $r): string
{
    return match ($r['person_role'] ?? '') {
        'broker'     => 'Broker' . (!empty($r['person_desk']) ? ' · ' . $r['person_desk'] : ''),
        'dealer'     => 'Dealer principal' . (!empty($r['person_dealer']) ? ' · ' . $r['person_dealer'] : ''),
        'sales_exec' => 'Sales exec' . (!empty($r['person_exec_dealer']) ? ' · ' . $r['person_exec_dealer'] : ''),
        default      => ucfirst((string) ($r['person_role'] ?? '')),
    };
}

/** One person, with the columns above. */
function sdMsgPerson(int $userId): ?array
{
    $st = Database::getInstance()->prepare("SELECT " . sdMsgPersonCols() . " FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ? LIMIT 1");
    $st->execute([$userId]);
    return $st->fetch() ?: null;
}

/** People this admin can write to, matching a search (name, email, desk, dealership). At most $limit. */
function sdMsgRecipients(int $adminId, string $q, int $limit = 20): array
{
    $q = trim(mb_substr($q, 0, 80));
    if (mb_strlen($q) < 2) {
        return [];
    }
    [$scope, $params] = sdMsgPeopleScopeSql($adminId, 'u');
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $st = Database::getInstance()->prepare("
        SELECT " . sdMsgPersonCols() . "
        FROM users u LEFT JOIN profiles p ON p.user_id = u.id
        WHERE u.status = 'active' AND {$scope}
          AND (u.email LIKE ? OR CONCAT_WS(' ', p.first_name, p.last_name) LIKE ?
               OR EXISTS (SELECT 1 FROM salesdesks s WHERE s.user_id = u.id AND s.display_name LIKE ?)
               OR EXISTS (SELECT 1 FROM dealers d WHERE d.user_id = u.id AND d.company_name LIKE ?)
               OR EXISTS (SELECT 1 FROM sales_executives se JOIN dealers d2 ON d2.id = se.dealer_id
                          WHERE se.user_id = u.id AND se.left_at IS NULL AND d2.company_name LIKE ?))
        ORDER BY p.first_name, p.last_name, u.id
        LIMIT " . max(1, min(50, $limit)));
    $st->execute(array_merge($params, [$like, $like, $like, $like, $like]));
    return $st->fetchAll();
}


// ============================================================
// CHECKING WHAT WAS TYPED
// ============================================================

/** Tidy a message: normal line breaks, at most one blank line in a row, no trailing space. */
function sdMsgCleanBody(string $body): string
{
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $body = preg_replace('/[ \t]+\n/', "\n", $body) ?? $body;
    $body = preg_replace("/\n{3,}/", "\n\n", $body) ?? $body;
    return trim($body);
}

/** @return array{0:string,1:string,2:array<string,string>} [subject, body, errors] */
function sdMsgClean(?string $subject, string $body): array
{
    $err  = [];
    $body = sdMsgCleanBody($body);
    if ($body === '') {
        $err['body'] = 'Write your message.';
    } elseif (mb_strlen($body) > SD_MSG_BODY_MAX) {
        $err['body'] = 'A message can be at most ' . number_format(SD_MSG_BODY_MAX, 0, '.', ' ') . ' characters.';
    }
    $subj = '';
    if ($subject !== null) {
        $subj = trim(preg_replace('/\s+/u', ' ', $subject) ?? '');
        if ($subj === '') {
            $err['subject'] = 'Give it a subject.';
        } elseif (mb_strlen($subj) > SD_MSG_SUBJECT_MAX) {
            $err['subject'] = 'The subject can be at most ' . SD_MSG_SUBJECT_MAX . ' characters.';
        }
    }
    return [$subj, $body, $err];
}

/** Has this person reached today's limit? Returns the reason, or null. */
function sdMsgUserLimit(int $userId, bool $newConversation): ?string
{
    $pdo = Database::getInstance();
    if ($newConversation) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM comms_threads WHERE created_by = ? AND started_by = 'user' AND created_at >= NOW() - INTERVAL 1 DAY");
        $st->execute([$userId]);
        if ((int) $st->fetchColumn() >= SD_MSG_USER_NEW_PER_DAY) {
            return 'You’ve started ' . SD_MSG_USER_NEW_PER_DAY . ' conversations in the last 24 hours. Please add to one of them, or try again tomorrow.';
        }
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM comms_messages WHERE sender_id = ? AND from_team = 0 AND created_at >= NOW() - INTERVAL 1 DAY");
    $st->execute([$userId]);
    if ((int) $st->fetchColumn() >= SD_MSG_USER_MSGS_PER_DAY) {
        return 'You’ve sent ' . SD_MSG_USER_MSGS_PER_DAY . ' messages in the last 24 hours. Please try again tomorrow.';
    }
    return null;
}


// ============================================================
// STARTING, REPLYING, CLOSING
// ============================================================

/**
 * Insert a conversation and its first message. Returns the conversation's id.
 */
function sdMsgInsertThread(int $personId, string $subject, string $body, string $startedBy, int $senderId): int
{
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $fromTeam = $startedBy === 'team';
        $pdo->prepare("INSERT INTO comms_threads (user_id, subject, status, started_by, created_by, last_message_at, last_from, user_read_at, team_read_at, created_at)
                       VALUES (?, ?, 'open', ?, ?, NOW(), ?, ?, ?, NOW())")
            ->execute([$personId, $subject, $startedBy, $senderId, $startedBy, $fromTeam ? null : date('Y-m-d H:i:s'), $fromTeam ? date('Y-m-d H:i:s') : null]);
        $tid = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO comms_messages (thread_id, sender_id, from_team, body, created_at) VALUES (?, ?, ?, ?, NOW())")
            ->execute([$tid, $senderId, $fromTeam ? 1 : 0, $body]);
        $pdo->commit();
        return $tid;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * The team writes to a named person: a new conversation.
 *
 * @return array{0:bool,1:string,2:int,3:array<string,string>} [ok, message, thread id, errors by field]
 */
function sdMsgStartByTeam(int $adminId, int $personId, string $subject, string $body): array
{
    if (!sdMsgReady()) {
        return [false, 'Run database update 0066 first (Admin → Database updates).', 0, []];
    }
    if (!sdMsgTeamCanSee($adminId, $personId)) {
        return [false, 'You can’t message that person. Admins write to people in their own portfolio; superadmins to anyone.', 0, []];
    }
    $person = sdMsgPerson($personId);
    if (!$person || $person['person_status'] !== 'active') {
        return [false, 'That account isn’t active, so it can’t get messages.', 0, []];
    }
    [$subject, $body, $err] = sdMsgClean($subject, $body);
    if ($err) {
        return [false, 'Nothing was sent. Fix the fields marked below.', 0, $err];
    }
    $tid = sdMsgInsertThread($personId, $subject, $body, 'team', $adminId);
    writeAuditLog('comms.thread_started', 'comms_thread', $tid, null, ['by' => 'team', 'user_id' => $personId], $adminId);
    $emailed = sdMsgTellPerson($tid, $adminId, $body);
    return [true, 'Sent to ' . sdMsgPersonName($person) . '.' . ($emailed ? ' They’ll get an email too.' : ''), $tid, []];
}

/**
 * A broker, principal or exec writes to SalesDesk: a new conversation.
 *
 * @return array{0:bool,1:string,2:int,3:array<string,string>}
 */
function sdMsgStartByUser(int $userId, string $subject, string $body): array
{
    if (!sdMsgUserCanUse($userId)) {
        return [false, 'Messages aren’t available on your account yet.', 0, []];
    }
    [$subject, $body, $err] = sdMsgClean($subject, $body);
    if ($err) {
        return [false, 'Nothing was sent. Fix the fields marked below.', 0, $err];
    }
    if ($why = sdMsgUserLimit($userId, true)) {
        return [false, $why, 0, []];
    }
    $tid = sdMsgInsertThread($userId, $subject, $body, 'user', $userId);
    writeAuditLog('comms.thread_started', 'comms_thread', $tid, null, ['by' => 'user'], $userId);
    sdMsgTellTeam($tid, $body);
    return [true, 'Sent. The SalesDesk team will reply here, and we’ll email you when they do.', $tid, []];
}

/**
 * Add a message to a conversation. $fromTeam: an admin writing (scope-checked); otherwise the person themself.
 *
 * @return array{0:bool,1:string,2:array<string,string>}
 */
function sdMsgReply(int $threadId, int $senderId, bool $fromTeam, string $body): array
{
    if (!sdMsgReady()) {
        return [false, 'Messages aren’t switched on yet.', []];
    }
    $t = $fromTeam ? sdMsgThreadForTeam($threadId, $senderId) : sdMsgThreadForUser($threadId, $senderId);
    if (!$t) {
        return [false, 'That conversation wasn’t found.', []];
    }
    [, $body, $err] = sdMsgClean(null, $body);
    if ($err) {
        return [false, 'Nothing was sent. ' . $err['body'], $err];
    }
    if ($fromTeam && $t['person_status'] !== 'active') {
        return [false, 'This account isn’t active any more, so it can’t get messages.', []];
    }
    if (!$fromTeam && ($why = sdMsgUserLimit($senderId, false))) {
        return [false, $why, []];
    }
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO comms_messages (thread_id, sender_id, from_team, body, created_at) VALUES (?, ?, ?, ?, NOW())")
            ->execute([$threadId, $senderId, $fromTeam ? 1 : 0, $body]);
        // The writer has read everything so far. A message from the person opens a closed conversation again.
        $pdo->prepare("UPDATE comms_threads SET last_message_at = NOW(), last_from = ?, "
                . ($fromTeam ? "team_read_at = NOW()" : "user_read_at = NOW(), status = 'open', closed_at = NULL, closed_by = NULL")
                . " WHERE id = ?")
            ->execute([$fromTeam ? 'team' : 'user', $threadId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk messages] reply failed: ' . $e->getMessage());
        return [false, 'Your message couldn’t be sent. Please try again.', []];
    }
    writeAuditLog('comms.message_sent', 'comms_thread', $threadId, null, ['by' => $fromTeam ? 'team' : 'user'], $senderId);
    if ($fromTeam) {
        $emailed = sdMsgTellPerson($threadId, $senderId, $body);
        return [true, 'Sent.' . ($emailed ? ' ' . sdMsgPersonName($t) . ' will get an email too.' : ''), []];
    }
    sdMsgTellTeam($threadId, $body);
    return [true, 'Sent. We’ll email you when the team replies.', []];
}

/** The team marks a conversation done, or opens it again. @return array{0:bool,1:string} */
function sdMsgSetClosed(int $threadId, int $adminId, bool $close): array
{
    $t = sdMsgThreadForTeam($threadId, $adminId);
    if (!$t) {
        return [false, 'That conversation wasn’t found.'];
    }
    if (($t['status'] === 'closed') === $close) {
        return [true, $close ? 'It’s already closed.' : 'It’s already open.'];
    }
    if ($close) {
        Database::getInstance()->prepare("UPDATE comms_threads SET status = 'closed', closed_at = NOW(), closed_by = ? WHERE id = ?")
            ->execute([$adminId, $threadId]);
    } else {
        Database::getInstance()->prepare("UPDATE comms_threads SET status = 'open', closed_at = NULL, closed_by = NULL WHERE id = ?")
            ->execute([$threadId]);
    }
    writeAuditLog($close ? 'comms.thread_closed' : 'comms.thread_reopened', 'comms_thread', $threadId, null, null, $adminId);
    return [true, $close ? 'Closed. If they write again, it opens again.' : 'Open again.'];
}


// ============================================================
// READING
// ============================================================

/** A conversation the person may see (their own), with person columns. */
function sdMsgThreadForUser(int $threadId, int $userId): ?array
{
    if (!sdMsgReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT t.*, " . sdMsgPersonCols() . " FROM comms_threads t JOIN users u ON u.id = t.user_id
                                            LEFT JOIN profiles p ON p.user_id = u.id WHERE t.id = ? AND t.user_id = ? LIMIT 1");
    $st->execute([$threadId, $userId]);
    return $st->fetch() ?: null;
}

/** A conversation this admin may see (Communications + the person is in their scope). */
function sdMsgThreadForTeam(int $threadId, int $adminId): ?array
{
    if (!sdMsgReady() || !sdCommsCanUse($adminId)) {
        return null;
    }
    [$scope, $params] = sdMsgPeopleScopeSql($adminId, 'u');
    $st = Database::getInstance()->prepare("SELECT t.*, " . sdMsgPersonCols() . " FROM comms_threads t JOIN users u ON u.id = t.user_id
                                            LEFT JOIN profiles p ON p.user_id = u.id WHERE t.id = ? AND {$scope} LIMIT 1");
    $st->execute(array_merge([$threadId], $params));
    return $st->fetch() ?: null;
}

/** The messages in a conversation, oldest first, with the sender's first name. */
function sdMsgMessages(int $threadId): array
{
    $st = Database::getInstance()->prepare("SELECT m.id, m.sender_id, m.from_team, m.body, m.created_at, sp.first_name AS sender_first, sp.last_name AS sender_last
                                            FROM comms_messages m LEFT JOIN profiles sp ON sp.user_id = m.sender_id
                                            WHERE m.thread_id = ? ORDER BY m.id");
    $st->execute([$threadId]);
    return $st->fetchAll();
}

/** Opened: note it, and (for the person) clear the bell for this conversation. */
function sdMsgMarkRead(array $t, bool $byTeam): void
{
    $pdo = Database::getInstance();
    $pdo->prepare($byTeam ? "UPDATE comms_threads SET team_read_at = NOW() WHERE id = ?" : "UPDATE comms_threads SET user_read_at = NOW() WHERE id = ?")
        ->execute([(int) $t['id']]);
    if (!$byTeam) {
        try {
            $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW()
                           WHERE user_id = ? AND type = 'message' AND is_read = 0 AND JSON_UNQUOTE(JSON_EXTRACT(meta, '$.link')) = ?")
                ->execute([(int) $t['user_id'], sdMsgUserLink((int) $t['id'])]);
        } catch (Throwable) {
            // meta that isn't JSON: the bell clears when they open Notifications.
        }
    }
}

/** Is there something in this conversation the person hasn't read? */
function sdMsgUnreadForUser(array $t): bool
{
    return $t['last_from'] === 'team' && ($t['user_read_at'] === null || $t['user_read_at'] < $t['last_message_at']);
}

/** Is there something the team hasn't read? */
function sdMsgUnreadForTeam(array $t): bool
{
    return $t['last_from'] === 'user' && ($t['team_read_at'] === null || $t['team_read_at'] < $t['last_message_at']);
}

/** The person's conversations, newest first, with the start of the last message. */
function sdMsgUserThreads(int $userId): array
{
    if (!sdMsgReady()) {
        return [];
    }
    $st = Database::getInstance()->prepare("
        SELECT t.*, (SELECT m.body FROM comms_messages m WHERE m.thread_id = t.id ORDER BY m.id DESC LIMIT 1) AS last_body,
               (SELECT COUNT(*) FROM comms_messages m2 WHERE m2.thread_id = t.id) AS message_count
        FROM comms_threads t WHERE t.user_id = ? ORDER BY t.last_message_at DESC, t.id DESC LIMIT 200");
    $st->execute([$userId]);
    return $st->fetchAll();
}

/** How many of the person's conversations have a reply they haven't read (the menu badge). */
function sdMsgUserUnreadCount(int $userId): int
{
    if (!sdMsgReady()) {
        return 0;
    }
    $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM comms_threads
                                            WHERE user_id = ? AND last_from = 'team' AND (user_read_at IS NULL OR user_read_at < last_message_at)");
    $st->execute([$userId]);
    return (int) $st->fetchColumn();
}

/** The inbox views: key => [label, WHERE]. */
const SD_MSG_VIEWS = [
    'reply'   => ['Needs a reply', "t.status = 'open' AND t.last_from = 'user'"],
    'waiting' => ['Waiting on them', "t.status = 'open' AND t.last_from = 'team'"],
    'closed'  => ['Closed', "t.status = 'closed'"],
    'all'     => ['All', '1 = 1'],
];

/** WHERE for the inbox: scope, view, search. @return array{0:string,1:array} */
function sdMsgInboxWhere(int $adminId, string $view, string $q): array
{
    [$scope, $params] = sdMsgPeopleScopeSql($adminId, 'u');
    $where = [$scope, (SD_MSG_VIEWS[$view] ?? SD_MSG_VIEWS['reply'])[1]];
    $q = trim(mb_substr($q, 0, 80));
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where[] = "(t.subject LIKE ? OR u.email LIKE ? OR CONCAT_WS(' ', p.first_name, p.last_name) LIKE ?)";
        array_push($params, $like, $like, $like);
    }
    return [implode(' AND ', $where), $params];
}

/** The shared team inbox for this admin. */
function sdMsgInbox(int $adminId, string $view, string $q, int $limit = 50, int $offset = 0): array
{
    if (!sdMsgReady()) {
        return [];
    }
    [$where, $params] = sdMsgInboxWhere($adminId, $view, $q);
    $st = Database::getInstance()->prepare("
        SELECT t.*, " . sdMsgPersonCols() . ",
               (SELECT m.body FROM comms_messages m WHERE m.thread_id = t.id ORDER BY m.id DESC LIMIT 1) AS last_body,
               (SELECT lp.first_name FROM comms_messages lm LEFT JOIN profiles lp ON lp.user_id = lm.sender_id
                 WHERE lm.thread_id = t.id AND lm.from_team = 1 ORDER BY lm.id DESC LIMIT 1) AS last_team_first
        FROM comms_threads t JOIN users u ON u.id = t.user_id LEFT JOIN profiles p ON p.user_id = u.id
        WHERE {$where}
        ORDER BY " . ($view === 'reply' ? 't.last_message_at ASC' : 't.last_message_at DESC') . ", t.id DESC
        LIMIT " . max(1, $limit) . " OFFSET " . max(0, $offset));
    $st->execute($params);
    return $st->fetchAll();
}

/** How many conversations in each view (with the search). */
function sdMsgInboxCounts(int $adminId, string $q = ''): array
{
    $out = array_fill_keys(array_keys(SD_MSG_VIEWS), 0);
    if (!sdMsgReady()) {
        return $out;
    }
    foreach (array_keys(SD_MSG_VIEWS) as $v) {
        [$where, $params] = sdMsgInboxWhere($adminId, $v, $q);
        $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM comms_threads t JOIN users u ON u.id = t.user_id LEFT JOIN profiles p ON p.user_id = u.id WHERE {$where}");
        $st->execute($params);
        $out[$v] = (int) $st->fetchColumn();
    }
    return $out;
}

/** Conversations waiting for the team's reply that this admin can see (the menu badge). */
function sdMsgNeedsReplyCount(int $adminId): int
{
    if (!sdMsgReady() || !sdCommsCanUse($adminId)) {
        return 0;
    }
    [$where, $params] = sdMsgInboxWhere($adminId, 'reply', '');
    $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM comms_threads t JOIN users u ON u.id = t.user_id WHERE {$where}");
    $st->execute($params);
    return (int) $st->fetchColumn();
}

/** The person's link to a conversation. */
function sdMsgUserLink(int $threadId): string
{
    return '/app/messages-view?id=' . $threadId;
}

/** "Sfiso · SalesDesk team" for a team message; the person's name for theirs. */
function sdMsgSenderLabel(array $m, array $t): string
{
    if ((int) $m['from_team'] === 1) {
        $first = trim((string) ($m['sender_first'] ?? ''));
        return ($first !== '' ? $first . ' · ' : '') . 'SalesDesk team';
    }
    return sdMsgPersonName($t);
}


// ============================================================
// KEEPING (POPIA)
// ============================================================

/**
 * Delete conversations whose last message is more than SD_MSG_KEEP_YEARS old: the messages, the conversation and the
 * person's bell notifications about it. The audit log keeps only that a conversation existed (never its text).
 * Run by the hourly Communications job; returns log lines.
 */
function sdMsgCleanupOld(int $batch = 500): array
{
    if (!sdMsgReady()) {
        return ['Message clean-up: waiting for database update 0066.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT id FROM comms_threads WHERE last_message_at < NOW() - INTERVAL " . SD_MSG_KEEP_YEARS . " YEAR ORDER BY id LIMIT " . max(1, $batch));
    $st->execute();
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) {
        return ['Message clean-up: no conversations older than ' . SD_MSG_KEEP_YEARS . ' years.'];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM comms_messages WHERE thread_id IN ($in)")->execute($ids);
        $pdo->prepare("DELETE FROM comms_threads WHERE id IN ($in)")->execute($ids);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $links = array_map('sdMsgUserLink', $ids);
    try {
        $pdo->prepare("DELETE FROM notifications WHERE type = 'message' AND JSON_UNQUOTE(JSON_EXTRACT(meta, '$.link')) IN ($in)")->execute($links);
    } catch (Throwable $e) {
        error_log('[SalesDesk messages] clean-up of notifications failed: ' . $e->getMessage());
    }
    $n = count($ids);
    writeAuditLog('comms.threads_deleted', 'comms_thread', 0, null, ['count' => $n, 'older_than_years' => SD_MSG_KEEP_YEARS], null);
    return ['Message clean-up: deleted ' . $n . ' conversation' . ($n === 1 ? '' : 's') . ' with no message in ' . SD_MSG_KEEP_YEARS . ' years'
        . ($n === $batch ? ' (more next run).' : '.')];
}


// ============================================================
// TELLING THE OTHER SIDE
// ============================================================

/**
 * The team wrote: bell + email to the person, unless we already told them about this conversation and they haven't
 * opened it since. Returns true if an email went.
 */
function sdMsgTellPerson(int $threadId, int $adminId, string $body): bool
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT t.*, " . sdMsgPersonCols() . " FROM comms_threads t JOIN users u ON u.id = t.user_id LEFT JOIN profiles p ON p.user_id = u.id WHERE t.id = ?");
    $st->execute([$threadId]);
    $t = $st->fetch();
    if (!$t || $t['person_status'] !== 'active') {
        return false;
    }
    if ($t['user_emailed_at'] !== null && ($t['user_read_at'] === null || $t['user_read_at'] < $t['user_emailed_at'])) {
        return false;   // told already; they'll see this one when they open it
    }
    $pdo->prepare("UPDATE comms_threads SET user_emailed_at = NOW() WHERE id = ?")->execute([$threadId]);

    $link = sdMsgUserLink($threadId);
    try {
        $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'message', ?, ?, ?, NOW())")
            ->execute([(int) $t['user_id'], 'New message from SalesDesk', mb_substr((string) $t['subject'], 0, 150), json_encode(['link' => $link, 'thread_id' => $threadId])]);
    } catch (Throwable $e) {
        error_log('[SalesDesk messages] notification failed: ' . $e->getMessage());
    }

    $writer = sdCommsMe($adminId);
    $first  = trim((string) ($writer['first_name'] ?? ''));
    [$subject, $html, $text] = sdMsgEmailToPerson($t, $first, $body, SITE_URL . $link);
    [$ok, $err] = sdCommsMail((string) $t['person_email'], $subject, $html, $text);
    if (!$ok) {
        error_log('[SalesDesk messages] email to user ' . (int) $t['user_id'] . ' failed: ' . $err);
    }
    return $ok;
}

/** The person wrote: one email to the team mailbox until someone on the team opens the conversation. */
function sdMsgTellTeam(int $threadId, string $body): void
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT t.*, " . sdMsgPersonCols() . " FROM comms_threads t JOIN users u ON u.id = t.user_id LEFT JOIN profiles p ON p.user_id = u.id WHERE t.id = ?");
    $st->execute([$threadId]);
    $t = $st->fetch();
    if (!$t || !filter_var(SD_MSG_TEAM_INBOX, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    if ($t['team_emailed_at'] !== null && ($t['team_read_at'] === null || $t['team_read_at'] < $t['team_emailed_at'])) {
        return;
    }
    $pdo->prepare("UPDATE comms_threads SET team_emailed_at = NOW() WHERE id = ?")->execute([$threadId]);
    [$subject, $html, $text] = sdMsgEmailToTeam($t, $body, SITE_URL . '/app/admin/comms-messages-view?id=' . $threadId);
    [$ok, $err] = sdCommsMail(SD_MSG_TEAM_INBOX, $subject, $html, $text);
    if (!$ok) {
        error_log('[SalesDesk messages] team email failed: ' . $err);
    }
}

/** A quoted message in an email: a grey box with the text. */
function sdMsgQuoteHtml(string $body): string
{
    return '<div style="margin:4px 0 8px;padding:16px 18px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;">'
        . sdCommsParasHtml($body, '#0f1b2d', '15px') . '</div>';
}

/** The "new message from SalesDesk" email. Returns [subject, html, text]. */
function sdMsgEmailToPerson(array $t, string $writerFirst, string $body, string $url): array
{
    $first   = trim((string) ($t['person_first'] ?? ''));
    $who     = $writerFirst !== '' ? $writerFirst . ' from the SalesDesk team' : 'The SalesDesk team';
    $subject = 'New message from SalesDesk: ' . $t['subject'];
    $sections = sdCommsSection(sdCommsHeadingHtml('New message', (string) $t['subject'])
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.6;color:#334155;">' . ($first !== '' ? 'Hi ' . sdCommsE($first) . ', ' : '')
            . sdCommsE($who) . ' wrote to you:</p>' . sdMsgQuoteHtml($body), '0 32px 8px')
        . sdCommsSection(sdCommsButtonHtml('Read and reply', $url,
            '<p style="margin:0;font-size:13px;line-height:1.6;color:#64748b;">Please reply in SalesDesk, so everyone on the team can see your answer.</p>'), '0 32px 24px');
    $footer = sdCommsFooterLine('You’re getting this because the SalesDesk team sent you a message about your account.');
    $html = sdCommsEmailShell($subject, mb_substr(preg_replace('/\s+/u', ' ', $body) ?? '', 0, 110), $sections, $footer);
    $text = ($first !== '' ? "Hi {$first},\n\n" : '') . $who . " wrote to you about \"{$t['subject']}\":\n\n" . $body
        . "\n\nRead and reply: {$url}\n(Please reply in SalesDesk, so everyone on the team can see your answer.)\n\n--\nYou're getting this because the SalesDesk team sent you a message about your account.\n";
    return [$subject, $html, $text];
}

/** The "someone wrote to SalesDesk" email to the team mailbox. Returns [subject, html, text]. */
function sdMsgEmailToTeam(array $t, string $body, string $url): array
{
    $name    = sdMsgPersonName($t);
    $label   = sdMsgPersonLabel($t);
    $subject = 'Message from ' . $name . ': ' . $t['subject'];
    $sections = sdCommsSection(sdCommsHeadingHtml('Needs a reply', (string) $t['subject'])
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.6;color:#334155;"><strong>' . sdCommsE($name) . '</strong> (' . sdCommsE($label) . ') wrote:</p>'
            . sdMsgQuoteHtml($body), '0 32px 8px')
        . sdCommsSection(sdCommsButtonHtml('Reply in SalesDesk', $url,
            '<p style="margin:0;font-size:13px;line-height:1.6;color:#64748b;">Admin → Communications → Messages. Don’t reply to this email: they won’t see it.</p>'), '0 32px 24px');
    $footer = sdCommsFooterLine('Sent to the SalesDesk team mailbox. Until someone opens this conversation, more messages in it don’t send another email.');
    $html = sdCommsEmailShell($subject, mb_substr(preg_replace('/\s+/u', ' ', $body) ?? '', 0, 110), $sections, $footer);
    $text = "{$name} ({$label}) wrote about \"{$t['subject']}\":\n\n{$body}\n\nReply in SalesDesk: {$url}\n(Don't reply to this email: they won't see it.)\n";
    return [$subject, $html, $text];
}


// ============================================================
// SHOWING A CONVERSATION (both sides; assets/css/messages.css)
// ============================================================

/** "Today, 14:05", "Yesterday, 09:12", "3 Dec, 10:40" or "3 Dec 2025". */
function sdMsgWhen(string $dt): string
{
    $ts = strtotime($dt);
    $d  = date('Y-m-d', $ts);
    return match (true) {
        $d === date('Y-m-d')                    => 'Today, ' . date('H:i', $ts),
        $d === date('Y-m-d', strtotime('-1 day')) => 'Yesterday, ' . date('H:i', $ts),
        date('Y', $ts) === date('Y')            => date('j M, H:i', $ts),
        default                                 => date('j M Y', $ts),
    };
}

/** The start of a message, on one line, for lists. */
function sdMsgExcerpt(?string $body, int $len = 120): string
{
    $one = trim(preg_replace('/\s+/u', ' ', (string) $body) ?? '');
    return mb_strlen($one) > $len ? rtrim(mb_substr($one, 0, $len - 1)) . '…' : $one;
}

/** The messages as a list. $teamView: the team's messages are "mine" (on the right); otherwise the person's. */
function sdMsgThreadHtml(array $t, array $messages, bool $teamView): string
{
    $e    = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $html = '<ol class="msg-thread" aria-label="Messages">';
    foreach ($messages as $m) {
        $mine = ((int) $m['from_team'] === 1) === $teamView;
        $body = '';
        foreach (preg_split("/\n\s*\n/", (string) $m['body']) ?: [] as $p) {
            if (trim($p) !== '') {
                $body .= '<p>' . nl2br($e(trim($p)), false) . '</p>';
            }
        }
        $html .= '<li class="msg ' . ($mine ? 'msg--mine' : 'msg--theirs') . ((int) $m['from_team'] === 1 ? ' msg--team' : '') . '" id="m' . (int) $m['id'] . '">'
            . '<p class="msg__who"><strong>' . $e($mine && !$teamView ? 'You' : sdMsgSenderLabel($m, $t)) . '</strong>'
            . ' <time datetime="' . $e(date('c', strtotime((string) $m['created_at']))) . '">' . $e(sdMsgWhen((string) $m['created_at'])) . '</time></p>'
            . '<div class="msg__body">' . $body . '</div></li>';
    }
    return $html . '</ol>';
}

/** The reply box (a POST to $action with action=reply). */
function sdMsgReplyFormHtml(string $action, int $threadId, string $label, string $help, string $kept = '', string $error = ''): string
{
    $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    return '<form method="post" action="' . $e($action) . '" class="msg-reply" id="reply">'
        . csrf_hidden_field() . '<input type="hidden" name="action" value="reply"><input type="hidden" name="id" value="' . $threadId . '">'
        . sdUiField($label, '<textarea class="ui-input msg-reply__text" id="msgBody" name="body" rows="5" required maxlength="' . SD_MSG_BODY_MAX . '">' . $e($kept) . '</textarea>', 'msgBody', $help, $error)
        . '<div class="msg-reply__go">' . sdUiButton('Send', null, 'primary', 'fa-solid fa-paper-plane', ['type' => 'submit']) . '</div>'
        . '</form>';
}
