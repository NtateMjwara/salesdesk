<?php
/**
 * SalesDesk — private sellers, phase 3 (0073, Sfiso 27 Dec 2026, docs/decisions/private-sellers.md):
 * messages between a buyer and a private seller, and reports.
 *
 * Messages. A buyer signed in to My SalesDesk writes to the seller from the car page ("Message Thabo"); one
 * conversation per buyer per car (private_threads). The seller answers in My cars, the buyer in My SalesDesk → Messages.
 * Neither sees the other's number or email: each side can choose "Share my number" (Sfiso: "Only once shared"), which
 * shows their mobile in that conversation only. One email at a time each way: the other side is emailed when a message
 * arrives and nothing was waiting unread for them. Messages that mention deposits, couriers, payment links and the
 * like are flagged, and both sides see a warning. Text only.
 *
 * When the car comes off SalesDesk (sold, removed), its conversations close and shared numbers are cleared; the
 * conversations are deleted SD_PMSG_KEEP_DAYS later (daily job). A conversation with no message for 12 months is
 * deleted too.
 *
 * Reports. The buyer can report the car (Report this car: on the car page and in the conversation), the seller can
 * report a buyer (in the conversation). Reports go to Admin → Private cars → Reports, where a superadmin reads the
 * reported conversation, can close it and marks the report done. The other side is never told who reported them.
 */

require_once __DIR__ . '/private_offers.php';

const SD_PMSG_MAX_LEN        = 2000;
const SD_PMSG_PER_HOUR       = 30;     // messages one account can send in an hour
const SD_PMSG_NEW_PER_DAY    = 10;     // new conversations one buyer can start in a day
const SD_PMSG_KEEP_DAYS      = 30;     // after the car comes off SalesDesk
const SD_PMSG_IDLE_MONTHS    = 12;
const SD_PREPORT_DETAIL_MAX  = 1000;
const SD_PREPORT_KEEP_MONTHS = 12;
const SD_PREPORT_REASONS     = [
    'buyer'  => ['scam' => 'It looks like a scam', 'wrong' => 'The details or photos are wrong', 'sold' => 'It’s already sold', 'other' => 'Something else'],
    'seller' => ['scam' => 'It looks like a scam', 'rude' => 'Rude, abusive or spam messages', 'other' => 'Something else'],
];

/** Words that often come with car scams: the message is flagged and both sides see a warning. */
function sdPrivateMessageRisky(string $text): bool
{
    return (bool) preg_match('/\b(deposits?|courier|western\s*union|moneygram|release\s*fee|clearance\s*fee|payment\s*link|paypal|gift\s*cards?|'
        . 'overseas|shipping|hold\s+(it|the\s+car)|proof\s+of\s+payment|e-?wallet|cash\s*send|send\s+money|pay\s+first)\b/i', $text);
}

/** A thread with its car, the seller and the listing. */
function sdPrivateThreadSelect(): string
{
    return "SELECT t.*, pl.account_id AS seller_account_id, pl.status AS listing_status, pl.id AS listing_id,
                   c.year, c.make, c.model, c.variant, c.price, c.slug AS car_slug, c.image_urls, c.status AS car_status,
                   sa.first_name AS seller_name, a.city AS town
            FROM private_threads t
            JOIN private_listings pl ON pl.id = t.listing_id
            JOIN cars c ON c.id = t.car_id
            JOIN dealers d ON d.id = c.dealer_id
            LEFT JOIN addresses a ON a.id = d.address_id
            LEFT JOIN buyer_accounts sa ON sa.id = pl.account_id";
}

/** A thread the account takes part in, with 'side' (buyer / seller), or null. */
function sdPrivateThreadFor(int $accountId, int $threadId): ?array
{
    if (!sdPrivatePhase3Ready()) {
        return null;
    }
    $st = Database::getInstance()->prepare(sdPrivateThreadSelect() . " WHERE t.id = ? AND (t.buyer_account_id = ? OR pl.account_id = ?)");
    $st->execute([$threadId, $accountId, $accountId]);
    $t = $st->fetch();
    if (!$t) {
        return null;
    }
    $t['side'] = (int) $t['buyer_account_id'] === $accountId ? 'buyer' : 'seller';
    $t['seller_name'] = trim((string) $t['seller_name']) !== '' ? (string) $t['seller_name'] : 'The seller';
    $t['buyer_name']  = trim((string) $t['buyer_name']) !== '' ? (string) $t['buyer_name'] : 'A buyer';
    return $t;
}

/** The buyer's conversation about a car, or null. */
function sdPrivateThreadForBuyerCar(int $accountId, int $carId): ?array
{
    if (!sdPrivatePhase3Ready()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT id FROM private_threads WHERE buyer_account_id = ? AND car_id = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$accountId, $carId]);
    $id = (int) $st->fetchColumn();
    return $id ? sdPrivateThreadFor($accountId, $id) : null;
}

/** A private car's page (to send the buyer back to), with an optional query. */
function sdPrivateCarPagePath(int $carId, string $query = ''): string
{
    $st = Database::getInstance()->prepare("SELECT slug FROM cars WHERE id = ?");
    $st->execute([$carId]);
    $slug = (string) $st->fetchColumn();
    if ($slug === '') {
        return '/account/?tab=messages';
    }
    return '/cars-for-sale/car/' . rawurlencode($slug) . '/' . ($query !== '' ? '?' . $query : '');
}

/** The messages in a thread, oldest first. */
function sdPrivateThreadMessages(int $threadId): array
{
    $st = Database::getInstance()->prepare("SELECT * FROM private_messages WHERE thread_id = ? ORDER BY id ASC LIMIT 500");
    $st->execute([$threadId]);
    return $st->fetchAll();
}

/** The buyer's conversations (My SalesDesk → Messages), newest first. */
function sdPrivateBuyerThreads(int $accountId): array
{
    if (!sdPrivatePhase3Ready()) {
        return [];
    }
    $st = Database::getInstance()->prepare(sdPrivateThreadSelect() . "
        WHERE t.buyer_account_id = ? ORDER BY COALESCE(t.last_message_at, t.created_at) DESC LIMIT 100");
    $st->execute([$accountId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['seller_name'] = trim((string) $r['seller_name']) !== '' ? (string) $r['seller_name'] : 'The seller';
        $r['last_text']   = sdPrivateThreadLastText((int) $r['id']);
    }
    unset($r);
    return $rows;
}

/** The conversations on one of the seller's cars, newest first, each with its last message. */
function sdPrivateListingThreads(int $listingId): array
{
    if (!sdPrivatePhase3Ready()) {
        return [];
    }
    $st = Database::getInstance()->prepare("SELECT * FROM private_threads WHERE listing_id = ? ORDER BY COALESCE(last_message_at, created_at) DESC LIMIT 100");
    $st->execute([$listingId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['buyer_name'] = trim((string) $r['buyer_name']) !== '' ? (string) $r['buyer_name'] : 'A buyer';
        $r['last_text']  = sdPrivateThreadLastText((int) $r['id']);
    }
    unset($r);
    return $rows;
}

/** The last message's first words. */
function sdPrivateThreadLastText(int $threadId): string
{
    $st = Database::getInstance()->prepare("SELECT body FROM private_messages WHERE thread_id = ? AND sender <> 'system' ORDER BY id DESC LIMIT 1");
    $st->execute([$threadId]);
    $b = trim(preg_replace('/\s+/', ' ', (string) $st->fetchColumn()));
    return mb_strlen($b) > 60 ? mb_substr($b, 0, 58) . '…' : $b;
}

/** Unread messages: as a buyer (Messages tab) and as a seller (My cars). */
function sdPrivateUnread(int $accountId): array
{
    $out = ['buyer' => 0, 'seller' => 0];
    if (!sdPrivatePhase3Ready()) {
        return $out;
    }
    $st = Database::getInstance()->prepare("SELECT
        (SELECT COALESCE(SUM(buyer_unread), 0) FROM private_threads WHERE buyer_account_id = ?) AS b,
        (SELECT COALESCE(SUM(t.seller_unread), 0) FROM private_threads t JOIN private_listings pl ON pl.id = t.listing_id WHERE pl.account_id = ?) AS s");
    $st->execute([$accountId, $accountId]);
    $r = $st->fetch() ?: ['b' => 0, 's' => 0];
    return ['buyer' => (int) $r['b'], 'seller' => (int) $r['s']];
}

/** The account read the thread: its unread count goes to 0. */
function sdPrivateThreadRead(array $t): void
{
    $col = $t['side'] === 'buyer' ? 'buyer_unread' : 'seller_unread';
    if ((int) $t[$col] > 0) {
        Database::getInstance()->prepare("UPDATE private_threads SET $col = 0 WHERE id = ?")->execute([(int) $t['id']]);
    }
}

/** How many messages the account sent in the last hour. */
function sdPrivateSentLastHour(int $accountId): int
{
    $st = Database::getInstance()->prepare("
        SELECT COUNT(*) FROM private_messages m JOIN private_threads t ON t.id = m.thread_id JOIN private_listings pl ON pl.id = t.listing_id
        WHERE m.created_at > NOW() - INTERVAL 1 HOUR
          AND ((m.sender = 'buyer' AND t.buyer_account_id = ?) OR (m.sender = 'seller' AND pl.account_id = ?))");
    $st->execute([$accountId, $accountId]);
    return (int) $st->fetchColumn();
}

/** Clean a message: plain text, trimmed, at most SD_PMSG_MAX_LEN. */
function sdPrivateMessageClean(string $text): string
{
    $text = trim(strip_tags(str_replace("\r\n", "\n", $text)));
    $text = preg_replace("/\n{3,}/", "\n\n", $text);
    return mb_substr((string) $text, 0, SD_PMSG_MAX_LEN);
}

/**
 * A signed-in buyer writes to the seller of a private car: a new conversation, or the next message in theirs.
 * Returns [ok, message, threadId].
 */
function sdPrivateMessageStart(array $buyer, int $carId, string $text): array
{
    if (!sdPrivatePhase3Ready()) {
        return [false, 'Messages aren’t open yet. Please try again soon.', 0];
    }
    $buyerId = (int) $buyer['id'];
    $seller  = sdPrivateCarSeller($carId);
    if (!$seller || $seller['status'] !== 'live') {
        return [false, 'This car isn’t for sale any more.', 0];
    }
    $l = sdPrivateListing((int) $seller['listing_id']);
    if (!$l || ($l['audience'] ?? 'buyers') === 'offers') {
        return [false, 'This car isn’t for sale any more.', 0];
    }
    if ((int) $l['account_id'] === $buyerId) {
        return [false, 'This is your own car. Buyers’ messages to you are in My cars.', 0];
    }
    if ($existing = sdPrivateThreadForBuyerCar($buyerId, $carId)) {
        [$ok, $msg] = sdPrivateMessageSend($buyerId, (int) $existing['id'], $text);
        return [$ok, $msg, (int) $existing['id']];
    }
    $text = sdPrivateMessageClean($text);
    if ($text === '') {
        return [false, 'Please write your message.', 0];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT COUNT(*) FROM private_threads WHERE buyer_account_id = ? AND created_at > NOW() - INTERVAL 1 DAY");
    $st->execute([$buyerId]);
    if ((int) $st->fetchColumn() >= SD_PMSG_NEW_PER_DAY) {
        return [false, 'You’ve written to a lot of sellers today. Please try again tomorrow.', 0];
    }
    $pdo->prepare("INSERT INTO private_threads (listing_id, car_id, buyer_account_id, buyer_name, created_at) VALUES (?, ?, ?, ?, NOW())")
        ->execute([(int) $l['listing_id'], $carId, $buyerId, mb_substr(sdBuyerCleanName($buyer['first_name'] ?? ''), 0, 80) ?: null]);
    $threadId = (int) $pdo->lastInsertId();
    writeAuditLog('private_thread.started', 'private_thread', $threadId, null, ['listing_id' => (int) $l['listing_id']], null);
    [$ok, $msg] = sdPrivateMessageSend($buyerId, $threadId, $text);
    return [$ok, $ok ? 'Sent to ' . $seller['name'] . '. You’ll get an email when they answer.' : $msg, $threadId];
}

/** The next message in a conversation, from either side. Returns [ok, message]. */
function sdPrivateMessageSend(int $accountId, int $threadId, string $text): array
{
    $t = sdPrivateThreadFor($accountId, $threadId);
    if (!$t) {
        return [false, 'That conversation isn’t there any more.'];
    }
    if ($t['status'] !== 'open') {
        return [false, $t['closed_reason'] === 'admin' ? 'SalesDesk closed this conversation.' : 'This car isn’t on SalesDesk any more, so the conversation is closed.'];
    }
    $text = sdPrivateMessageClean($text);
    if ($text === '') {
        return [false, 'Please write your message.'];
    }
    if (sdPrivateSentLastHour($accountId) >= SD_PMSG_PER_HOUR) {
        return [false, 'That’s a lot of messages. Please wait a while and try again.'];
    }
    $side   = $t['side'];
    $other  = $side === 'buyer' ? 'seller' : 'buyer';
    $risky  = sdPrivateMessageRisky($text);
    $pdo    = Database::getInstance();
    $pdo->prepare("INSERT INTO private_messages (thread_id, sender, body, flagged, created_at) VALUES (?, ?, ?, ?, NOW())")
        ->execute([$threadId, $side, $text, $risky ? 1 : 0]);
    $wasUnread = (int) $t[$other . '_unread'];
    $pdo->prepare("UPDATE private_threads SET {$other}_unread = {$other}_unread + 1, {$side}_unread = 0, last_message_at = NOW()"
                  . ($risky ? ', flagged = 1' : '') . " WHERE id = ?")->execute([$threadId]);
    if ($wasUnread === 0) {
        sdPrivateMessageEmail($t, $other, $text);
    }
    return [true, $risky
        ? 'Sent. Your message mentions money or delivery: never pay before you’ve seen the car and its papers.'
        : 'Sent.'];
}

/** Email the other side about a new message (one email until they read it). */
function sdPrivateMessageEmail(array $t, string $to, string $text): void
{
    $accId = $to === 'buyer' ? (int) $t['buyer_account_id'] : (int) $t['seller_account_id'];
    if ($accId <= 0) {
        return;
    }
    $st = Database::getInstance()->prepare("SELECT email FROM buyer_accounts WHERE id = ?");
    $st->execute([$accId]);
    $email = (string) $st->fetchColumn();
    if ($email === '') {
        return;
    }
    $e    = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $car  = trim($t['year'] . ' ' . $t['make'] . ' ' . $t['model']);
    $from = $to === 'buyer' ? $t['seller_name'] : $t['buyer_name'];
    $url  = sdPrivateThreadUrl($t, $to);
    $show = mb_strlen($text) > 400 ? mb_substr($text, 0, 398) . '…' : $text;
    $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">' . $e($from) . ' sent you a message</h1>'
          . '<p style="font-size:14px;color:#64748b;margin:0 0 10px;">About ' . ($to === 'seller' ? 'your ' : 'the ') . $e($car) . '</p>'
          . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 16px;padding:12px 14px;background:#f1f5f9;border-radius:10px;">' . nl2br($e($show)) . '</p>'
          . sdPrivateMailButton($url, 'Answer in My SalesDesk')
          . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0;">Answer in My SalesDesk: replying to this email doesn’t reach them. '
          . 'Never pay a deposit, a courier or a “release fee” before you’ve seen the car and its papers.</p>';
    sdBuyerMail($email, 'New message from ' . $from . ': ' . $car, $body,
        $to === 'seller' ? 'You’re selling a car on SalesDesk. We email you once until you read your messages.'
                         : 'You wrote to a private seller on SalesDesk. We email you once until you read your messages.', null);
}

/** Where a side reads a conversation. */
function sdPrivateThreadUrl(array $t, string $side): string
{
    return sdSiteUrl($side === 'buyer'
        ? '/account/?tab=messages&t=' . (int) $t['id']
        : '/account/?tab=cars&thread=' . (int) $t['id'] . '#car-' . (int) $t['listing_id']);
}

/**
 * Share my number: the account's mobile shows in this conversation only. A buyer with no number on their account gives
 * one here (it's saved to My details). Returns [ok, message].
 */
function sdPrivateShareNumber(int $accountId, int $threadId, string $phone = ''): array
{
    $t = sdPrivateThreadFor($accountId, $threadId);
    if (!$t || $t['status'] !== 'open') {
        return [false, 'This conversation is closed.'];
    }
    $side = $t['side'];
    if (!empty($t[$side . '_phone'])) {
        return [true, 'Your number is already shared in this conversation.'];
    }
    $st = Database::getInstance()->prepare("SELECT phone FROM buyer_accounts WHERE id = ?");
    $st->execute([$accountId]);
    $num = sdPrivatePhoneNumber((string) $st->fetchColumn());
    if ($num === null) {
        $num = sdPrivatePhoneNumber($phone);
        if ($num === null) {
            return [false, 'Please enter your South African mobile number, e.g. 082 555 1234.'];
        }
        Database::getInstance()->prepare("UPDATE buyer_accounts SET phone = ? WHERE id = ?")->execute([$num, $accountId]);
    }
    $pdo   = Database::getInstance();
    $other = $side === 'buyer' ? 'seller' : 'buyer';
    $pdo->prepare("UPDATE private_threads SET {$side}_phone = ?, {$side}_shared_at = NOW(), {$other}_unread = {$other}_unread + 1, last_message_at = NOW() WHERE id = ?")
        ->execute([$num, $threadId]);
    $who = $side === 'buyer' ? $t['buyer_name'] : $t['seller_name'];
    $pdo->prepare("INSERT INTO private_messages (thread_id, sender, body, created_at) VALUES (?, 'system', ?, NOW())")
        ->execute([$threadId, $who . ' shared their number.']);   // the number itself is only on the thread (cleared when the car closes)
    writeAuditLog('private_thread.number_shared', 'private_thread', $threadId, null, ['side' => $side], null);
    if ((int) $t[$other . '_unread'] === 0) {
        sdPrivateMessageEmail($t, $other, $who . ' shared their number with you. Open the conversation to see it.');
    }
    return [true, 'Your number is shared with ' . ($side === 'buyer' ? $t['seller_name'] : $t['buyer_name']) . ' in this conversation only.'];
}

/** The car came off SalesDesk (sold, removed): its conversations close and shared numbers are cleared. */
function sdPrivateThreadsClose(int $listingId): void
{
    if (!sdPrivatePhase3Ready()) {
        return;
    }
    Database::getInstance()->prepare("UPDATE private_threads SET status = 'closed', closed_reason = COALESCE(closed_reason, 'car_closed'),
                                             buyer_phone = NULL, seller_phone = NULL WHERE listing_id = ?")->execute([$listingId]);
}

// ── Reports ──────────────────────────────────────────────────

/**
 * Report a car (buyer) or a buyer (seller). $threadId: the conversation it came from (0 for the car page).
 * Returns [ok, message].
 */
function sdPrivateReport(int $accountId, string $role, int $carId, int $threadId, string $reason, string $detail): array
{
    if (!sdPrivatePhase3Ready()) {
        return [false, 'Reports aren’t open yet. Please email support@salesdesk.co.za.'];
    }
    $role = $role === 'seller' ? 'seller' : 'buyer';
    if (!isset(SD_PREPORT_REASONS[$role][$reason])) {
        return [false, 'Please choose what’s wrong.'];
    }
    $listingId = 0;
    if ($threadId > 0) {
        $t = sdPrivateThreadFor($accountId, $threadId);
        if (!$t || $t['side'] !== $role) {
            return [false, 'That conversation isn’t there any more.'];
        }
        $listingId = (int) $t['listing_id'];
    } elseif ($role === 'buyer') {
        $st = Database::getInstance()->prepare("SELECT id, account_id FROM private_listings WHERE car_id = ?");
        $st->execute([$carId]);
        $l = $st->fetch();
        if (!$l || (int) $l['account_id'] === $accountId) {
            return [false, 'That car isn’t on SalesDesk any more.'];
        }
        $listingId = (int) $l['id'];
    }
    if ($listingId <= 0) {
        return [false, 'That conversation isn’t there any more.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT COUNT(*) FROM private_reports WHERE by_account_id = ? AND listing_id = ? AND status = 'open'");
    $st->execute([$accountId, $listingId]);
    if ((int) $st->fetchColumn() > 0) {
        return [true, 'Thanks. You’ve already reported this, and SalesDesk is looking at it.'];
    }
    $detail = mb_substr(trim(strip_tags($detail)), 0, SD_PREPORT_DETAIL_MAX);
    $pdo->prepare("INSERT INTO private_reports (listing_id, thread_id, by_role, by_account_id, reason, detail, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())")
        ->execute([$listingId, $threadId > 0 ? $threadId : null, $role, $accountId, $reason, $detail !== '' ? $detail : null]);
    $id = (int) $pdo->lastInsertId();
    writeAuditLog('private_report.made', 'private_report', $id, null, ['listing_id' => $listingId, 'by' => $role, 'reason' => $reason], null);
    sdPrivateReportTellAdmins($id);
    return [true, 'Thanks, we’ll look at it within one working day. ' . ($role === 'buyer' ? 'The seller isn’t told who reported it.' : 'The buyer isn’t told who reported them.')];
}

/** Tell the superadmins (Admin → Private cars → Reports). */
function sdPrivateReportTellAdmins(int $reportId): void
{
    try {
        require_once __DIR__ . '/principal_controls.php';
        $ids = Database::getInstance()->query("SELECT id FROM users WHERE is_superadmin = 1 AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $uid) {
            sdNotify((int) $uid, 'private_report', 'New report on a private car', 'A buyer or seller reported something. Check it in Private cars → Reports.',
                ['link' => '/app/admin/private-cars?view=reports&report=' . $reportId]);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk private reports] notify: ' . $e->getMessage());
    }
}

/** Open reports (Admin → Private cars). */
function sdPrivateReportCount(): int
{
    if (!sdPrivatePhase3Ready()) {
        return 0;
    }
    return (int) Database::getInstance()->query("SELECT COUNT(*) FROM private_reports WHERE status = 'open'")->fetchColumn();
}

/** The reports list: open ones first, then the last 90 days' handled ones. */
function sdPrivateReports(): array
{
    if (!sdPrivatePhase3Ready()) {
        return [];
    }
    return Database::getInstance()->query("
        SELECT r.*, c.year, c.make, c.model, c.variant, pl.status AS listing_status, pl.car_id, ba.first_name AS reporter_name
        FROM private_reports r JOIN private_listings pl ON pl.id = r.listing_id JOIN cars c ON c.id = pl.car_id
        LEFT JOIN buyer_accounts ba ON ba.id = r.by_account_id
        WHERE r.status = 'open' OR r.handled_at > NOW() - INTERVAL 90 DAY
        ORDER BY r.status = 'open' DESC, r.created_at DESC LIMIT 200")->fetchAll();
}

/** One report, or null. */
function sdPrivateReportRow(int $id): ?array
{
    $st = Database::getInstance()->prepare("
        SELECT r.*, c.year, c.make, c.model, c.variant, pl.status AS listing_status, pl.car_id, ba.first_name AS reporter_name, ba.email AS reporter_email
        FROM private_reports r JOIN private_listings pl ON pl.id = r.listing_id JOIN cars c ON c.id = pl.car_id
        LEFT JOIN buyer_accounts ba ON ba.id = r.by_account_id WHERE r.id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Admin handles a report: 'done' (with a note), and optionally closes the reported conversation. Returns [ok, message].
 */
function sdPrivateReportHandle(int $reportId, int $adminId, string $outcome, bool $closeThread): array
{
    $r = sdPrivateReportRow($reportId);
    if (!$r) {
        return [false, 'That report isn’t there any more.'];
    }
    $outcome = mb_substr(trim(strip_tags($outcome)), 0, 300);
    $pdo = Database::getInstance();
    if ($closeThread && !empty($r['thread_id'])) {
        $pdo->prepare("UPDATE private_threads SET status = 'closed', closed_reason = 'admin', buyer_phone = NULL, seller_phone = NULL WHERE id = ?")
            ->execute([(int) $r['thread_id']]);
        $pdo->prepare("INSERT INTO private_messages (thread_id, sender, body, created_at) VALUES (?, 'system', ?, NOW())")
            ->execute([(int) $r['thread_id'], 'SalesDesk closed this conversation.']);
        writeAuditLog('private_thread.closed', 'private_thread', (int) $r['thread_id'], null, ['report_id' => $reportId], $adminId);
    }
    if ($r['status'] === 'open') {
        $pdo->prepare("UPDATE private_reports SET status = 'done', outcome = ?, handled_by = ?, handled_at = NOW() WHERE id = ?")
            ->execute([$outcome !== '' ? $outcome : null, $adminId, $reportId]);
        writeAuditLog('private_report.done', 'private_report', $reportId, null, ['outcome' => $outcome, 'closed_thread' => $closeThread], $adminId);
    }
    return [true, $closeThread && !empty($r['thread_id']) ? 'Done, and the conversation is closed.' : 'Marked done.'];
}

/** Daily clean-up (sdPrivateDailyRun()): conversations of cars off SalesDesk, idle ones, old reports' details. */
function sdPrivateMessagesPrune(): array
{
    if (!sdPrivatePhase3Ready()) {
        return [];
    }
    $pdo = Database::getInstance();
    $a = $pdo->exec("DELETE t FROM private_threads t JOIN private_listings pl ON pl.id = t.listing_id
                     WHERE pl.status IN ('sold', 'removed') AND pl.closed_at < NOW() - INTERVAL " . SD_PMSG_KEEP_DAYS . " DAY");
    $b = $pdo->exec("DELETE FROM private_threads WHERE COALESCE(last_message_at, created_at) < NOW() - INTERVAL " . SD_PMSG_IDLE_MONTHS . " MONTH");
    $c = $pdo->exec("UPDATE private_reports SET detail = NULL WHERE detail IS NOT NULL AND status = 'done'
                     AND handled_at < NOW() - INTERVAL " . SD_PREPORT_KEEP_MONTHS . " MONTH");
    return ['Private messages: ' . ((int) $a + (int) $b) . ' conversation(s) deleted, ' . (int) $c . ' old report detail(s) cleared.'];
}
