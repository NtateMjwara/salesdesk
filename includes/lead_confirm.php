<?php
/**
 * SalesDesk — Verified leads (new pricing, phase 4, 0054). Spec: docs/decisions/pricing-model.md §Verification.
 *
 *   "A lead counts only if the buyer confirmed it with a one-time code by email and it isn't linked to the broker's
 *    own phone, email or device."
 *
 * The enquiry goes through exactly as before (api/leads/submit.php): the lead is saved and everyone is told. Then:
 *   - A buyer who gave an email gets the usual "enquiry received" email, now with a 6-digit code and a confirm button
 *     (sdLeadConfirmStart()). Email stays optional: a buyer without one is never asked.
 *   - The car page shows a box for the code (api/leads/confirm.php); the button opens /enquiry/?t= where the buyer
 *     presses Confirm (a POST, so a mail scanner opening the link confirms nothing).
 *   - Code and link last SD_LEAD_CONFIRM_DAYS days. Five wrong codes and the code stops working (the link still does).
 *     The email can be sent again up to SD_LEAD_CONFIRM_SENDS times in all.
 *   - At submission, a desk lead linked to the broker who gets it is marked leads.broker_own (sdLeadOwnLink()): the
 *     broker signed in, the browser the broker uses, the broker's phone number or email address. It stays a normal
 *     lead for the dealer; it just never counts towards a tier.
 *
 * Tier counting (includes/tiers.php, sdTierLeadCounts()) counts confirmed, not-own desk leads, one per buyer email
 * per broker (sdLeadEmailKeySql()), so one buyer confirming many enquiries counts once.
 *
 * POPIA: only hashes of the code and link are kept, deleted as soon as the buyer confirms and nightly once expired.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_LEAD_CONFIRM_DAYS  = 7;
const SD_LEAD_CONFIRM_TRIES = 5;
const SD_LEAD_CONFIRM_SENDS = 3;

/** Session key: the leads this browser just sent, so only it can type their code. */
const SD_LEAD_CONFIRM_SESSION = 'sd_lead_confirm';

function sdLeadConfirmReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('leads', 'buyer_confirmed_at') && sdSchemaHas('leads', 'broker_own')
                && sdSchemaHasTables('lead_confirmations');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The last 9 digits of a phone number (0821234567 and +27821234567 are the same number). */
function sdLeadPhoneKey(?string $phone): string
{
    $d = preg_replace('/\D/', '', (string) $phone);
    return strlen($d) >= 9 ? substr($d, -9) : $d;
}

/** An email address as one inbox: lower case, no +tag, and no dots before the @ for Gmail. */
function sdLeadEmailKey(?string $email): string
{
    $email = strtolower(trim((string) $email));
    if (!str_contains($email, '@')) {
        return $email;
    }
    [$local, $domain] = explode('@', $email, 2);
    $local = explode('+', $local, 2)[0];
    if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
        $local  = str_replace('.', '', $local);
        $domain = 'gmail.com';
    }
    return $local . '@' . $domain;
}

/** The same as sdLeadEmailKey(), in SQL, for counting one buyer once. $col is a trusted column name. */
function sdLeadEmailKeySql(string $col): string
{
    $lower  = "LOWER(TRIM({$col}))";
    $domain = "SUBSTRING_INDEX({$lower}, '@', -1)";
    $local  = "SUBSTRING_INDEX(SUBSTRING_INDEX({$lower}, '@', 1), '+', 1)";
    return "IF({$domain} IN ('gmail.com','googlemail.com'), CONCAT(REPLACE({$local}, '.', ''), '@gmail.com'), CONCAT({$local}, '@', {$domain}))";
}

/**
 * Is a new desk lead linked to the broker who gets it? Returns how (session | device | phone | email), or null.
 * Call during the enquiry request (it reads the session and the visitor cookie).
 */
function sdLeadOwnLink(?int $brokerId, string $buyerPhone, string $buyerEmail): ?string
{
    if (!$brokerId) {
        return null;
    }
    if (isset($_SESSION['user_id']) && (int) $_SESSION['user_id'] === $brokerId) {
        return 'session';
    }
    require_once __DIR__ . '/visitor.php';
    $visitor = sdVisitorPeek();
    if ((int) ($visitor['user_id'] ?? 0) === $brokerId) {
        return 'device';
    }
    $st = Database::getInstance()->prepare("SELECT u.email, p.phone FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?");
    $st->execute([$brokerId]);
    $b = $st->fetch();
    if (!$b) {
        return null;
    }
    $phone = sdLeadPhoneKey($buyerPhone);
    if ($phone !== '' && strlen($phone) >= 9 && $phone === sdLeadPhoneKey($b['phone'] ?? '')) {
        return 'phone';
    }
    if ($buyerEmail !== '' && sdLeadEmailKey($buyerEmail) === sdLeadEmailKey($b['email'] ?? '')) {
        return 'email';
    }
    return null;
}

function sdLeadConfirmCodeHash(int $leadId, string $code): string
{
    static $salt = null;
    if ($salt === null) {
        $salt = (string) getPlatformConfig('desk_visit_salt', '') ?: 'sd-lead-confirm';
    }
    return hash_hmac('sha256', $leadId . '|' . $code, $salt);
}

/** Make a new code and link for a lead (replacing any). @return array{code:string, token:string} */
function sdLeadConfirmIssue(int $leadId, bool $resend = false): array
{
    $code  = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $token = bin2hex(random_bytes(24));
    $sql   = $resend
        ? "UPDATE lead_confirmations SET code_hash = ?, token_hash = ?, attempts = 0, sends = sends + 1, last_sent_at = NOW(),
                  expires_at = NOW() + INTERVAL " . SD_LEAD_CONFIRM_DAYS . " DAY WHERE lead_id = ?"
        : "INSERT INTO lead_confirmations (code_hash, token_hash, lead_id, expires_at)
           VALUES (?, ?, ?, NOW() + INTERVAL " . SD_LEAD_CONFIRM_DAYS . " DAY)
           ON DUPLICATE KEY UPDATE code_hash = VALUES(code_hash), token_hash = VALUES(token_hash), attempts = 0,
               sends = 1, last_sent_at = NOW(), expires_at = VALUES(expires_at)";
    Database::getInstance()->prepare($sql)->execute([sdLeadConfirmCodeHash($leadId, $code), hash('sha256', $token), $leadId]);
    return ['code' => $code, 'token' => $token];
}

/** The lead with what the email and the confirm page need, or null. */
function sdLeadConfirmLead(int $leadId): ?array
{
    $st = Database::getInstance()->prepare("
        SELECT l.id, l.uuid, l.buyer_name, l.buyer_email, l.buyer_confirmed_at, l.salesdesk_id, l.broker_own,
               c.year, c.make, c.model, c.slug AS car_slug, sd.slug AS desk_slug, d.company_name AS dealer_name
        FROM leads l JOIN cars c ON c.id = l.car_id JOIN dealers d ON d.id = l.dealer_id
        LEFT JOIN salesdesks sd ON sd.id = l.salesdesk_id
        WHERE l.id = ?");
    $st->execute([$leadId]);
    return $st->fetch() ?: null;
}

/**
 * After a new lead is saved: email the buyer (if they gave an email) the "enquiry received" email with their code and
 * link, and remember the lead in this browser's session so the car page can take the code.
 * Returns true when a confirmation was started. Before 0054, the caller sends the old email instead.
 */
function sdLeadConfirmStart(int $leadId): bool
{
    if (!sdLeadConfirmReady()) {
        return false;
    }
    $lead = sdLeadConfirmLead($leadId);
    if (!$lead || !filter_var((string) $lead['buyer_email'], FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $issued = sdLeadConfirmIssue($leadId);
    sdLeadConfirmRemember($leadId);
    sdLeadConfirmSendEmail($lead, $issued['code'], $issued['token']);
    return true;
}

function sdLeadConfirmRemember(int $leadId): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $list = (array) ($_SESSION[SD_LEAD_CONFIRM_SESSION] ?? []);
    $list[$leadId] = time();
    arsort($list);
    $_SESSION[SD_LEAD_CONFIRM_SESSION] = array_slice($list, 0, 10, true);
}

function sdLeadConfirmInSession(int $leadId): bool
{
    return isset($_SESSION[SD_LEAD_CONFIRM_SESSION][$leadId]);
}

/** "s•••@gmail.com" */
function sdLeadMaskEmail(string $email): string
{
    if (!str_contains($email, '@')) {
        return '';
    }
    [$local, $domain] = explode('@', $email, 2);
    return mb_substr($local, 0, 1) . '•••@' . $domain;
}

/** The buyer's email: enquiry received, with the code and the confirm button. */
function sdLeadConfirmSendEmail(array $lead, string $code, string $token): bool
{
    require_once __DIR__ . '/buyer_mail.php';
    $e        = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $first    = $e(sdBuyerFirstName((string) $lead['buyer_name']) ?: 'there');
    $car      = $e(trim($lead['year'] . ' ' . $lead['make'] . ' ' . $lead['model']));
    $dealer   = $e($lead['dealer_name'] ?: 'The dealership');
    $url      = $e(sdSiteUrl('/enquiry/?t=' . rawurlencode($token)));
    $days     = SD_LEAD_CONFIRM_DAYS;
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">We received your enquiry</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">Hi {$first},</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  <strong>{$dealer}</strong> has your enquiry about the <strong>{$car}</strong> and will be in touch shortly.
</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">Please confirm it’s you. Type this code on the car’s page:</p>
<p style="font-size:30px;font-weight:800;letter-spacing:.3em;color:#0f172a;margin:0 0 16px;font-family:'Courier New',monospace;">{$code}</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 12px;">or press the button:</p>
<p style="margin:0 0 20px;"><a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#ffffff;font-weight:700;font-size:15px;text-decoration:none;padding:12px 22px;border-radius:8px;">Confirm my enquiry</a></p>
<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0 0 8px;">
  The code and button work for {$days} days. Your enquiry has been sent either way: confirming tells the seller your
  email address is really yours.
</p>
<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:0;">
  Your information isn’t shared with anyone else. Questions? Email
  <a href="mailto:support@salesdesk.co.za" style="color:#0f4c9e;">support@salesdesk.co.za</a>.
</p>
HTML;
    return sdBuyerMail((string) $lead['buyer_email'], 'Enquiry received: ' . trim($lead['year'] . ' ' . $lead['make'] . ' ' . $lead['model']),
        $body, 'You received this email because you enquired about a car on SalesDesk.<br>If that wasn’t you, ignore it: nothing more will be sent.',
        null, 'Your code: ' . $code . "\nConfirm: " . sdSiteUrl('/enquiry/?t=' . rawurlencode($token)));
}

/** Mark a lead confirmed (once) and forget its code. */
function sdLeadConfirmMark(int $leadId, string $via): void
{
    $pdo = Database::getInstance();
    $up  = $pdo->prepare("UPDATE leads SET buyer_confirmed_at = NOW() WHERE id = ? AND buyer_confirmed_at IS NULL");
    $up->execute([$leadId]);
    $pdo->prepare("DELETE FROM lead_confirmations WHERE lead_id = ?")->execute([$leadId]);
    if ($up->rowCount() > 0) {
        writeAuditLog('lead.buyer_confirmed', 'lead', $leadId, null, ['via' => $via], null);
        require_once __DIR__ . '/client_locks.php';
        sdClientLockOnConfirm($leadId);   // 0067: the buyer becomes this broker's client for 6 months
        require_once __DIR__ . '/buyer_accounts.php';
        sdBuyerLinkConfirmedLead($leadId);   // 0070: shown in their My SalesDesk, if they have an account
    }
}

/** The buyer typed their code on the car page. Only the browser that sent the enquiry may. */
function sdLeadConfirmByCode(int $leadId, string $code): array
{
    if (!sdLeadConfirmReady() || $leadId <= 0 || !sdLeadConfirmInSession($leadId)) {
        return [false, 'Please use the button in the email instead.'];
    }
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6) {
        return [false, 'The code is the 6 numbers in the email.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT l.buyer_confirmed_at, lc.code_hash, lc.attempts, lc.expires_at > NOW() AS live
                          FROM leads l LEFT JOIN lead_confirmations lc ON lc.lead_id = l.id WHERE l.id = ?");
    $st->execute([$leadId]);
    $r = $st->fetch();
    if (!$r) {
        return [false, 'Please use the button in the email instead.'];
    }
    if ($r['buyer_confirmed_at'] !== null) {
        return [true, 'Thanks, your enquiry is confirmed.'];
    }
    if ($r['code_hash'] === null || !(int) $r['live']) {
        return [false, 'That code has expired. Send a new one below.'];
    }
    if ((int) $r['attempts'] >= SD_LEAD_CONFIRM_TRIES) {
        return [false, 'Too many tries. Press the button in the email, or send a new code.'];
    }
    if (!hash_equals((string) $r['code_hash'], sdLeadConfirmCodeHash($leadId, $code))) {
        $pdo->prepare("UPDATE lead_confirmations SET attempts = attempts + 1 WHERE lead_id = ?")->execute([$leadId]);
        $left = SD_LEAD_CONFIRM_TRIES - (int) $r['attempts'] - 1;
        return [false, $left > 0 ? 'That code isn’t right. Check the email and try again.' : 'Too many tries. Press the button in the email, or send a new code.'];
    }
    sdLeadConfirmMark($leadId, 'code');
    return [true, 'Thanks, your enquiry is confirmed.'];
}

/** The lead behind a link token, or null (unknown or expired). */
function sdLeadConfirmByTokenLead(string $token): ?array
{
    if (!sdLeadConfirmReady() || !preg_match('/^[a-f0-9]{48}$/', $token)) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT lead_id FROM lead_confirmations WHERE token_hash = ? AND expires_at > NOW()");
    $st->execute([hash('sha256', $token)]);
    $id = $st->fetchColumn();
    return $id === false ? null : sdLeadConfirmLead((int) $id);
}

/** The car's page a lead came from (the desk's when it came through a desk). */
function sdLeadConfirmCarPath(array $lead): string
{
    return !empty($lead['desk_slug'])
        ? '/cars-for-sale/' . rawurlencode((string) $lead['desk_slug']) . '/' . rawurlencode((string) $lead['car_slug']) . '/'
        : '/cars-for-sale/car/' . rawurlencode((string) $lead['car_slug']) . '/';
}

/** The buyer pressed Confirm on /enquiry/?t=. @return array{0:bool,1:string,2:?array} the lead, when found */
function sdLeadConfirmByToken(string $token): array
{
    $lead = sdLeadConfirmByTokenLead($token);
    if (!$lead) {
        return [false, 'This link has expired or was already used.', null];
    }
    sdLeadConfirmMark((int) $lead['id'], 'link');
    return [true, 'Thanks, your enquiry is confirmed.', $lead];
}

/** Send the email again with a new code (the browser that sent the enquiry only). */
function sdLeadConfirmResend(int $leadId): array
{
    if (!sdLeadConfirmReady() || $leadId <= 0 || !sdLeadConfirmInSession($leadId)) {
        return [false, 'Something went wrong. Please try again.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT sends, last_sent_at > NOW() - INTERVAL 1 MINUTE AS recent FROM lead_confirmations WHERE lead_id = ?");
    $st->execute([$leadId]);
    $r = $st->fetch();
    $lead = sdLeadConfirmLead($leadId);
    if (!$lead || $lead['buyer_confirmed_at'] !== null) {
        return [true, 'Your enquiry is already confirmed.'];
    }
    if (!$r || (int) $r['sends'] >= SD_LEAD_CONFIRM_SENDS) {
        return [false, 'We can’t send more codes for this enquiry. It has still been sent to the seller.'];
    }
    if ((int) $r['recent']) {
        return [false, 'A code was sent a moment ago. Check your inbox and spam folder.'];
    }
    require_once __DIR__ . '/buyer_mail.php';
    if (!sdBuyerEmailAllowed('lead_confirm', 10)) {
        return [false, 'Too many emails from this connection. Please try again later.'];
    }
    $issued = sdLeadConfirmIssue($leadId, true);
    sdLeadConfirmSendEmail($lead, $issued['code'], $issued['token']);
    return [true, 'A new code is on its way to ' . sdLeadMaskEmail((string) $lead['buyer_email']) . '.'];
}

/** Nightly: forget codes that have expired. Returns rows deleted. */
function sdLeadConfirmPrune(): int
{
    if (!sdLeadConfirmReady()) {
        return 0;
    }
    return (int) Database::getInstance()->exec("DELETE FROM lead_confirmations WHERE expires_at < NOW()");
}

/**
 * One broker's desk leads over $days days: all of them, how many the buyer confirmed, how many are linked to the
 * broker, and how many count (confirmed, not linked, one per buyer). For Admin → Broker tiers.
 * @return array{total:int, confirmed:int, own:int, counted:int}
 */
function sdLeadConfirmBreakdown(int $brokerId, int $days = 90): array
{
    if (!sdLeadConfirmReady()) {
        return ['total' => 0, 'confirmed' => 0, 'own' => 0, 'counted' => 0];
    }
    $st = Database::getInstance()->prepare("
        SELECT COUNT(*) AS total,
               SUM(l.buyer_confirmed_at IS NOT NULL) AS confirmed,
               SUM(l.broker_own IS NOT NULL) AS own,
               COUNT(DISTINCT IF(l.buyer_confirmed_at IS NOT NULL AND l.broker_own IS NULL, " . sdLeadEmailKeySql('l.buyer_email') . ", NULL)) AS counted
        FROM leads l JOIN salesdesks sd ON sd.id = l.salesdesk_id
        WHERE sd.user_id = ? AND l.created_at >= NOW() - INTERVAL " . max(1, $days) . " DAY");
    $st->execute([$brokerId]);
    $r = $st->fetch() ?: [];
    return array_map('intval', ['total' => $r['total'] ?? 0, 'confirmed' => $r['confirmed'] ?? 0, 'own' => $r['own'] ?? 0, 'counted' => $r['counted'] ?? 0]);
}
