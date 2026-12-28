<?php
/**
 * SalesDesk — buyer accounts, "My SalesDesk" (0070, Sfiso 23 Dec 2026, docs/decisions/buyer-accounts.md).
 *
 * A buyer can open a free personal account. There's no password: they type their email, we send a 6-digit code
 * (15 minutes, 5 tries), and typing it signs them in. Sign-up and sign-in are the same step: a new email makes the
 * account. The browser then stays signed in for SD_BUYER_SESSION_DAYS (rolling) through its own cookie, SD_BUYER,
 * separate from the portal's 60-minute session. "Sign out on every device" ends them all.
 *
 * What an account holds: saved cars (follow the buyer to any device), alerts (car requests, up to SD_REQ_PER_EMAIL,
 * paused or started from My SalesDesk), and their enquiries (only the car, the dealership, the date and whether the
 * car is still for sale: never the dealership's notes or stages). Enquiring never needs an account; a signed-in
 * buyer's enquiry with their own email counts as confirmed at once (they proved the address with the code).
 *
 * Client lock at sign-up: a buyer who signs up on a broker's desk, or through a broker's link, becomes that broker's
 * client for 6 months (includes/client_locks.php), as if they'd confirmed an enquiry there. The first broker keeps
 * them; signing up straight on SalesDesk locks nobody; a broker's own email never locks to themselves. Only a new
 * account starts a lock (signing in again doesn't).
 *
 * POPIA: an account unused for SD_BUYER_UNUSED_MONTHS is deleted by the weekly clean-up (cron popia_scrub). Deleting
 * an account (the buyer or the clean-up) removes the account, its devices and saved cars at once, stops its alerts and
 * removes their email address; enquiries stay with the dealership as they would without an account.
 */

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/lead_confirm.php';   // sdLeadEmailKey(), sdLeadMaskEmail()
require_once __DIR__ . '/buyer_mail.php';

const SD_BUYER_COOKIE          = 'SD_BUYER';
const SD_BUYER_SESSION_DAYS    = 180;   // a device stays signed in this long after it was last used
const SD_BUYER_CODE_MINUTES    = 15;
const SD_BUYER_CODE_TRIES      = 5;
const SD_BUYER_CODE_SENDS      = 3;     // codes one address can be sent in SD_BUYER_CODE_MINUTES
const SD_BUYER_UNUSED_MONTHS   = 24;    // an account nobody signed in to for this long is deleted
const SD_BUYER_NAME_MAX        = 60;

/** True once 0070 has run (and the tables it builds on). */
function sdBuyerAccountsReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('buyer_accounts', 'buyer_login_codes', 'buyer_sessions', 'buyer_saved_cars')
                && sdSchemaHas('client_locks', 'started_via') && sdSchemaHas('leads', 'buyer_account_id')
                && sdSchemaHas('car_requests', 'buyer_account_id');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The hash an account is found by: the address as one inbox, hashed as client locks hash it. */
function sdBuyerEmailKey(string $email): string
{
    return hash('sha256', 'email:' . sdLeadEmailKey($email));
}

/** A first name as typed: trimmed, one line, at most SD_BUYER_NAME_MAX characters. */
function sdBuyerCleanName(?string $name): string
{
    $name = trim(preg_replace('/\s+/u', ' ', (string) $name));
    return mb_substr(strip_tags($name), 0, SD_BUYER_NAME_MAX);
}

// ── Signed-in state ──────────────────────────────────────────

/** Remember (or forget) the cookie for this browser. */
function sdBuyerSetCookie(string $value, int $expires): void
{
    if (headers_sent()) {
        return;
    }
    setcookie(SD_BUYER_COOKIE, $value, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if ($value === '') {
        unset($_COOKIE[SD_BUYER_COOKIE]);
    } else {
        $_COOKIE[SD_BUYER_COOKIE] = $value;
    }
}

/**
 * The signed-in buyer's account (id, email, first_name, phone, signup_desk_id, created_at, session_id), or null.
 * Read once per request. Pass $reset after signing in or out.
 */
function sdBuyerCurrent(bool $reset = false): ?array
{
    static $cache = false;
    if ($reset) {
        $cache = false;
        return null;
    }
    if ($cache !== false) {
        return $cache;
    }
    $cache = null;
    $raw = (string) ($_COOKIE[SD_BUYER_COOKIE] ?? '');
    if ($raw === '' || !preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $raw, $m) || !sdBuyerAccountsReady()) {
        return null;
    }
    try {
        $pdo = Database::getInstance();
        $st  = $pdo->prepare("SELECT s.id AS session_id, s.secret_hash, s.last_used_at, a.*
                              FROM buyer_sessions s JOIN buyer_accounts a ON a.id = s.account_id
                              WHERE s.selector = ? AND s.expires_at > NOW()");
        $st->execute([$m[1]]);
        $row = $st->fetch();
        if (!$row || !hash_equals((string) $row['secret_hash'], hash('sha256', $m[2]))) {
            sdBuyerSetCookie('', time() - 3600);
            return null;
        }
        // Once a day: roll the device's 180 days on and note the account was used (24-month clean-up).
        if (strtotime((string) $row['last_used_at']) < time() - 86400) {
            $pdo->prepare("UPDATE buyer_sessions SET last_used_at = NOW(), expires_at = NOW() + INTERVAL " . SD_BUYER_SESSION_DAYS . " DAY WHERE id = ?")
                ->execute([(int) $row['session_id']]);
            $pdo->prepare("UPDATE buyer_accounts SET last_seen_at = NOW() WHERE id = ?")->execute([(int) $row['id']]);
            sdBuyerSetCookie($raw, time() + SD_BUYER_SESSION_DAYS * 86400);
        }
        unset($row['secret_hash'], $row['last_used_at'], $row['email_key']);
        $cache = $row;
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer accounts] current: ' . $e->getMessage());
    }
    return $cache;
}

/** The signed-in buyer's account id, or null. */
function sdBuyerId(): ?int
{
    $b = sdBuyerCurrent();
    return $b ? (int) $b['id'] : null;
}

/** Sign this browser in to an account (a new device row and cookie). */
function sdBuyerSignInDevice(int $accountId): void
{
    $selector = bin2hex(random_bytes(12));
    $secret   = bin2hex(random_bytes(32));
    $pdo = Database::getInstance();
    $pdo->prepare("INSERT INTO buyer_sessions (account_id, selector, secret_hash, created_at, last_used_at, expires_at)
                   VALUES (?, ?, ?, NOW(), NOW(), NOW() + INTERVAL " . SD_BUYER_SESSION_DAYS . " DAY)")
        ->execute([$accountId, $selector, hash('sha256', $secret)]);
    $pdo->prepare("UPDATE buyer_accounts SET last_seen_at = NOW() WHERE id = ?")->execute([$accountId]);
    sdBuyerSetCookie($selector . ':' . $secret, time() + SD_BUYER_SESSION_DAYS * 86400);
    sdBuyerCurrent(true);
}

/** Sign out this browser, or (everywhere) every device of the account. */
function sdBuyerSignOut(bool $everywhere = false): void
{
    $me = sdBuyerCurrent();
    if ($me) {
        $pdo = Database::getInstance();
        if ($everywhere) {
            $pdo->prepare("DELETE FROM buyer_sessions WHERE account_id = ?")->execute([(int) $me['id']]);
            writeAuditLog('buyer.signed_out_everywhere', 'buyer_account', (int) $me['id'], null, null, null);
        } else {
            $pdo->prepare("DELETE FROM buyer_sessions WHERE id = ?")->execute([(int) $me['session_id']]);
        }
    }
    sdBuyerSetCookie('', time() - 3600);
    sdBuyerCurrent(true);
}

// ── Codes ────────────────────────────────────────────────────

/**
 * The broker's desk a sign-up would come through: the broker who brought this visitor to SalesDesk (0081,
 * includes/broker_memory.php), else the desk page being shown ($deskSlug), else the broker link in the address. ['id','name','slug','broker_id'] or null.
 */
function sdBuyerSignupDesk(?string $deskSlug = null, ?string $ref = null): ?array
{
    try {
        $pdo = Database::getInstance();
        require_once __DIR__ . '/broker_memory.php';
        $brought = sdMemClaim(sdVisitorPeek());
        if ($brought && $brought['live']) {
            return ['id' => (int) $brought['id'], 'name' => $brought['name'], 'slug' => $brought['slug'], 'broker_id' => (int) $brought['broker_id']];
        }
        $deskSlug = trim((string) $deskSlug);
        if ($deskSlug !== '') {
            $st = $pdo->prepare("SELECT sd.id, sd.display_name AS name, sd.slug, sd.user_id AS broker_id
                                 FROM salesdesks sd JOIN users u ON u.id = sd.user_id AND u.status = 'active' AND u.role = 'broker'
                                 WHERE sd.slug = ? AND sd.is_active = 1 LIMIT 1");
            $st->execute([$deskSlug]);
            if ($d = $st->fetch()) {
                return $d;
            }
        }
        $ref = trim((string) $ref);
        if ($ref === '') {
            require_once __DIR__ . '/visitor.php';
            $ref = (string) ($_GET['ref'] ?? '');
            if ($ref === '') {
                $v = sdVisitorPeek();
                $ref = $v ? (string) (getActiveTrackingCode($v) ?? '') : '';
            }
        }
        if ($ref !== '' && preg_match('/^[A-Za-z0-9_-]{4,32}$/', $ref)) {
            $st = $pdo->prepare("SELECT sd.id, sd.display_name AS name, sd.slug, sd.user_id AS broker_id
                                 FROM broker_inventory bi
                                 JOIN salesdesks sd ON sd.id = bi.salesdesk_id AND sd.is_active = 1
                                 JOIN users u ON u.id = sd.user_id AND u.status = 'active' AND u.role = 'broker'
                                 WHERE bi.tracking_code = ? LIMIT 1");
            $st->execute([$ref]);
            if ($d = $st->fetch()) {
                return $d;
            }
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer accounts] signup desk: ' . $e->getMessage());
    }
    return null;
}

/**
 * Send a sign-in code. $ctx: first_name, desk_id (the desk the sign-up came through), save_car_id, account_id (a
 * signed-in buyer changing their email to $email). Returns [ok, message, masked email].
 * The code is tied to this browser (the token stays in its session), so it can only be typed here.
 */
function sdBuyerCodeStart(string $email, array $ctx = []): array
{
    if (!sdBuyerAccountsReady()) {
        return [false, 'Accounts aren’t switched on yet. Please try again soon.', ''];
    }
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
        return [false, 'Please enter a valid email address.', ''];
    }
    $key = sdBuyerEmailKey($email);
    $pdo = Database::getInstance();
    $accountId = isset($ctx['account_id']) ? (int) $ctx['account_id'] : null;
    if ($accountId) {
        $st = $pdo->prepare("SELECT id FROM buyer_accounts WHERE email_key = ? AND id <> ?");
        $st->execute([$key, $accountId]);
        if ($st->fetchColumn()) {
            return [false, 'That email address already has a SalesDesk account.', ''];
        }
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM buyer_login_codes WHERE email_key = ? AND created_at > NOW() - INTERVAL " . SD_BUYER_CODE_MINUTES . " MINUTE");
    $st->execute([$key]);
    if ((int) $st->fetchColumn() >= SD_BUYER_CODE_SENDS) {
        return [false, 'We’ve sent a few codes already. Please use the latest one, or try again in ' . SD_BUYER_CODE_MINUTES . ' minutes.', ''];
    }
    if (!sdBuyerEmailAllowed('signin', 10)) {
        return [false, 'That’s a lot of codes from here. Please try again in an hour.', ''];
    }
    $deskId = isset($ctx['desk_id']) ? (int) $ctx['desk_id'] : null;
    $carId  = isset($ctx['save_car_id']) ? (int) $ctx['save_car_id'] : null;
    $code   = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $token  = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO buyer_login_codes (token, email, email_key, first_name, code_hash, salesdesk_id, save_car_id, account_id, tries, expires_at, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, NOW() + INTERVAL " . SD_BUYER_CODE_MINUTES . " MINUTE, NOW())")
        ->execute([$token, $email, $key, sdBuyerCleanName($ctx['first_name'] ?? '') ?: null, hash('sha256', $token . '|' . $code),
                   $deskId ?: null, $carId ?: null, $accountId ?: null]);

    if (!sdBuyerSendCode($email, $code, (bool) $accountId)) {
        $pdo->prepare("DELETE FROM buyer_login_codes WHERE token = ?")->execute([$token]);
        return [false, 'We couldn’t send the email right now. Please try again in a minute.', ''];
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['sd_buyer_code'] = $token;
    return [true, 'We sent a 6-digit code to ' . sdLeadMaskEmail($email) . '.', sdLeadMaskEmail($email)];
}

/** The email with the code. */
function sdBuyerSendCode(string $email, string $code, bool $changing): bool
{
    $mins = SD_BUYER_CODE_MINUTES;
    $what = $changing ? 'Use this code to change the email address on your SalesDesk account:'
                      : 'Use this code to sign in to SalesDesk:';
    $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">Your SalesDesk code</h1>'
          . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 12px;">' . $what . '</p>'
          . '<p style="font-size:30px;font-weight:800;letter-spacing:.3em;color:#0f172a;margin:0 0 16px;font-family:\'Courier New\',monospace;">' . $code . '</p>'
          . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0;">It works for ' . $mins . ' minutes, in the browser where you asked for it. '
          . 'Never share it: SalesDesk will never ask you for it.</p>';
    $footer = 'Someone asked to sign in to SalesDesk with this email address. If it wasn’t you, ignore this email: nothing happens without the code.';
    return sdBuyerMail($email, 'Your SalesDesk code: ' . $code, $body, $footer, null, 'Your code: ' . $code);
}

/**
 * Check the code typed in this browser. On success the browser is signed in. Returns [ok, message, result] where
 * result has: new (a new account), first_name, saved_car (the car's title when one was saved), changed (email change).
 */
function sdBuyerCodeVerify(string $code): array
{
    if (!sdBuyerAccountsReady()) {
        return [false, 'Accounts aren’t switched on yet.', []];
    }
    $token = (string) ($_SESSION['sd_buyer_code'] ?? '');
    $code  = preg_replace('/\D/', '', $code);
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return [false, 'Please ask for a new code.', []];
    }
    if (strlen($code) !== 6) {
        return [false, 'The code has 6 digits.', []];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT * FROM buyer_login_codes WHERE token = ?");
    $st->execute([$token]);
    $row = $st->fetch();
    if (!$row || strtotime((string) $row['expires_at']) < time()) {
        return [false, 'That code has run out. Please ask for a new one.', []];
    }
    if ((int) $row['tries'] >= SD_BUYER_CODE_TRIES) {
        return [false, 'Too many tries. Please ask for a new code.', []];
    }
    if (!hash_equals((string) $row['code_hash'], hash('sha256', $token . '|' . $code))) {
        $pdo->prepare("UPDATE buyer_login_codes SET tries = tries + 1 WHERE id = ?")->execute([(int) $row['id']]);
        $left = SD_BUYER_CODE_TRIES - (int) $row['tries'] - 1;
        return [false, $left > 0 ? 'That code isn’t right. Please check it and try again.' : 'Too many tries. Please ask for a new code.', []];
    }
    $pdo->prepare("DELETE FROM buyer_login_codes WHERE id = ?")->execute([(int) $row['id']]);
    unset($_SESSION['sd_buyer_code']);

    // A signed-in buyer changing their email address.
    if (!empty($row['account_id'])) {
        $me = sdBuyerCurrent();
        if (!$me || (int) $me['id'] !== (int) $row['account_id']) {
            return [false, 'Please sign in again to change your email address.', []];
        }
        try {
            $pdo->prepare("UPDATE buyer_accounts SET email = ?, email_key = ? WHERE id = ?")
                ->execute([$row['email'], $row['email_key'], (int) $me['id']]);
        } catch (PDOException) {
            return [false, 'That email address already has a SalesDesk account.', []];
        }
        writeAuditLog('buyer.email_changed', 'buyer_account', (int) $me['id'], null, null, null);
        sdBuyerClaim((int) $me['id'], (string) $row['email']);
        sdBuyerCurrent(true);
        return [true, 'Your email address is now ' . $row['email'] . '.', ['changed' => true]];
    }

    $st = $pdo->prepare("SELECT * FROM buyer_accounts WHERE email_key = ?");
    $st->execute([$row['email_key']]);
    $acct  = $st->fetch();
    $isNew = !$acct;
    if ($isNew) {
        $pdo->prepare("INSERT INTO buyer_accounts (email, email_key, first_name, signup_desk_id, created_at, last_seen_at)
                       VALUES (?, ?, ?, ?, NOW(), NOW())")
            ->execute([$row['email'], $row['email_key'], $row['first_name'], $row['salesdesk_id']]);
        $id = (int) $pdo->lastInsertId();
        writeAuditLog('buyer.account_created', 'buyer_account', $id, null, ['desk_id' => $row['salesdesk_id'] ? (int) $row['salesdesk_id'] : null], null);
        $acct = ['id' => $id, 'first_name' => $row['first_name']];
    } elseif (empty($acct['first_name']) && !empty($row['first_name'])) {
        $pdo->prepare("UPDATE buyer_accounts SET first_name = ? WHERE id = ?")->execute([$row['first_name'], (int) $acct['id']]);
        $acct['first_name'] = $row['first_name'];
    }
    $id = (int) $acct['id'];

    sdBuyerSignInDevice($id);
    sdBuyerMergeVisitorSaves($id);
    sdBuyerClaim($id, (string) $row['email']);
    if ($isNew && !empty($row['salesdesk_id'])) {
        sdBuyerLockAtSignup($id, (int) $row['salesdesk_id'], (string) $row['email']);
    }
    $saved = null;
    if (!empty($row['save_car_id'])) {
        $saved = sdBuyerSaveCar($id, (int) $row['save_car_id'], null);
    }
    return [true, $isNew ? 'Your account is ready.' : 'You’re signed in.', [
        'new'        => $isNew,
        'first_name' => (string) ($acct['first_name'] ?? ''),
        'saved_car'  => $saved,
    ]];
}

// ── After signing in ─────────────────────────────────────────

/** This browser's saved cars (as a guest) move into the account. */
function sdBuyerMergeVisitorSaves(int $accountId): void
{
    try {
        require_once __DIR__ . '/visitor.php';
        $v = sdVisitorPeek();
        if (!$v || empty($v['id'])) {
            return;
        }
        $pdo = Database::getInstance();
        $pdo->prepare("INSERT IGNORE INTO buyer_saved_cars (account_id, car_id, tracking_code, added_at)
                       SELECT ?, car_id, tracking_code, added_at FROM visitor_wishlist WHERE visitor_session_id = ?")
            ->execute([$accountId, (int) $v['id']]);
        $pdo->prepare("DELETE FROM visitor_wishlist WHERE visitor_session_id = ?")->execute([(int) $v['id']]);
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer accounts] merge saves: ' . $e->getMessage());
    }
}

/**
 * Enquiries the buyer confirmed and alerts made with this email address join the account (the code proved it's
 * theirs). Enquiries from the last 24 months only.
 */
function sdBuyerClaim(int $accountId, string $email): void
{
    try {
        $pdo = Database::getInstance();
        $key = sdLeadEmailKey($email);
        $pdo->prepare("UPDATE leads SET buyer_account_id = ?
                       WHERE buyer_account_id IS NULL AND buyer_confirmed_at IS NOT NULL AND buyer_email IS NOT NULL
                         AND created_at > NOW() - INTERVAL " . SD_BUYER_UNUSED_MONTHS . " MONTH
                         AND " . sdLeadEmailKeySql('buyer_email') . " = ?")
            ->execute([$accountId, $key]);
        $pdo->prepare("UPDATE car_requests SET buyer_account_id = ?
                       WHERE buyer_account_id IS NULL AND email IS NOT NULL AND status IN ('pending', 'active', 'paused')
                         AND " . sdLeadEmailKeySql('email') . " = ?")
            ->execute([$accountId, $key]);
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer accounts] claim: ' . $e->getMessage());
    }
}

/** A buyer confirmed an enquiry by code (includes/lead_confirm.php): it joins their account, if they have one. */
function sdBuyerLinkConfirmedLead(int $leadId): void
{
    if (!sdBuyerAccountsReady()) {
        return;
    }
    try {
        $pdo = Database::getInstance();
        $st  = $pdo->prepare("SELECT buyer_email FROM leads WHERE id = ? AND buyer_account_id IS NULL");
        $st->execute([$leadId]);
        $email = (string) $st->fetchColumn();
        if (!str_contains($email, '@')) {
            return;
        }
        $a = $pdo->prepare("SELECT id FROM buyer_accounts WHERE email_key = ?");
        $a->execute([sdBuyerEmailKey($email)]);
        if ($id = (int) $a->fetchColumn()) {
            $pdo->prepare("UPDATE leads SET buyer_account_id = ? WHERE id = ?")->execute([$id, $leadId]);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer accounts] link lead ' . $leadId . ': ' . $e->getMessage());
    }
}

/**
 * Lock at sign-up: the buyer signed up on this broker's desk (or through their link), so they're the broker's client
 * for 6 months. Not when they're already a client (the first broker keeps them; their own broker's lock is extended),
 * not the broker's own email, and only while the broker can take leads. Returns 'started', 'extended' or null.
 */
function sdBuyerLockAtSignup(int $accountId, int $deskId, string $email): ?string
{
    require_once __DIR__ . '/client_locks.php';
    if (!sdClientLocksReady()) {
        return null;
    }
    try {
        $pdo = Database::getInstance();
        $st  = $pdo->prepare("SELECT sd.user_id AS broker_id FROM salesdesks sd
                              JOIN users u ON u.id = sd.user_id AND u.status = 'active' AND u.role = 'broker'
                              WHERE sd.id = ? AND sd.is_active = 1");
        $st->execute([$deskId]);
        $brokerId = (int) $st->fetchColumn();
        if (!$brokerId || sdLeadOwnLink($brokerId, '', $email) !== null) {
            return null;   // no broker who can take leads, or the broker signing up on their own desk
        }
        [, $eh] = sdClientLockHashes(null, $email);
        if ($eh === null) {
            return null;
        }
        $lock = sdClientLockFind(null, $eh);
        if ($lock) {
            if ((int) $lock['broker_id'] !== $brokerId) {
                return null;   // another broker's client first
            }
            sdClientLockExtend($lock, null, $eh);
            return 'extended';
        }
        $pdo->prepare("INSERT INTO client_locks (broker_id, phone_hash, email_hash, started_lead_id, started_via, buyer_account_id,
                                                 started_at, last_enquiry_at, expires_at)
                       VALUES (?, NULL, ?, NULL, 'signup', ?, NOW(), NOW(), NOW() + INTERVAL " . SD_CLIENT_LOCK_MONTHS . " MONTH)")
            ->execute([$brokerId, $eh, $accountId]);
        writeAuditLog('client_lock.started', 'buyer_account', $accountId, null,
            ['lock_id' => (int) $pdo->lastInsertId(), 'broker_id' => $brokerId, 'via' => 'signup'], null);
        return 'started';
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer accounts] lock at sign-up: ' . $e->getMessage());
        return null;
    }
}

/** The buyer's broker (their active client lock): ['first_name','last_name','desk_name','desk_slug'] or null. */
function sdBuyerBroker(array $account): ?array
{
    require_once __DIR__ . '/client_locks.php';
    if (!sdClientLocksReady()) {
        return null;
    }
    try {
        [$ph, $eh] = sdClientLockHashes($account['phone'] ?? null, (string) $account['email']);
        $lock = sdClientLockFind($ph, $eh);
        if (!$lock) {
            return null;
        }
        $st = Database::getInstance()->prepare("SELECT p.first_name, p.last_name, sd.display_name AS desk_name, sd.slug AS desk_slug
                                                FROM users u LEFT JOIN profiles p ON p.user_id = u.id
                                                JOIN salesdesks sd ON sd.user_id = u.id AND sd.is_active = 1
                                                WHERE u.id = ? AND u.status = 'active' LIMIT 1");
        $st->execute([(int) $lock['broker_id']]);
        $b = $st->fetch();
        return $b ? $b + ['until' => (string) $lock['expires_at']] : null;
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer accounts] broker: ' . $e->getMessage());
        return null;
    }
}

// ── Saved cars ───────────────────────────────────────────────

/** Save a car to the account (an active, public car). Returns the car's title, or null. */
function sdBuyerSaveCar(int $accountId, int $carId, ?string $trackingCode): ?string
{
    try {
        $pdo = Database::getInstance();
        $st  = $pdo->prepare("SELECT year, make, model FROM cars WHERE id = ? AND status = 'active'");
        $st->execute([$carId]);
        $car = $st->fetch();
        if (!$car) {
            return null;
        }
        $pdo->prepare("INSERT IGNORE INTO buyer_saved_cars (account_id, car_id, tracking_code, added_at) VALUES (?, ?, ?, NOW())")
            ->execute([$accountId, $carId, $trackingCode]);
        return trim($car['year'] . ' ' . $car['make'] . ' ' . $car['model']);
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer accounts] save car: ' . $e->getMessage());
        return null;
    }
}

/**
 * Saved cars with what a card needs, newest save first: the account's ($accountId), or this browser's as a guest
 * ($visitorId, visitor_wishlist; works before 0070). Returns [available, unavailable]. Each available car links through
 * the broker link it was saved from (desk_slug + _ref), else the first desk to list it, else the platform page.
 */
function sdBuyerSavedCars(?int $accountId, int $visitorId): array
{
    require_once __DIR__ . '/listing-helpers.php';
    $pdo = Database::getInstance();
    [$table, $col, $id] = $accountId ? ['buyer_saved_cars', 'account_id', $accountId] : ['visitor_wishlist', 'visitor_session_id', $visitorId];
    if ($id <= 0) {
        return [[], []];
    }
    try {
        $st = $pdo->prepare("
            SELECT vw.tracking_code AS saved_ref, vw.added_at AS saved_at,
                   c.id, c.slug AS car_slug, c.make, c.model, c.variant, c.year, c.price,
                   c.mileage, c.condition_type, c.body_type, c.transmission, c.fuel_type,
                   c.image_urls, c.status,
                   d.company_name AS dealer_name, d.verification_status AS dealer_verified, d.is_active AS dealer_active,
                   a.city AS dealer_city, a.province AS dealer_province,
                   ref_sd.slug AS ref_desk_slug, ref_sd.display_name AS ref_desk_name
            FROM {$table} vw
            JOIN cars c                 ON c.id = vw.car_id
            JOIN dealers d              ON d.id = c.dealer_id
            LEFT JOIN addresses a       ON a.id = d.address_id
            LEFT JOIN broker_inventory ref_bi ON ref_bi.tracking_code = vw.tracking_code AND ref_bi.car_id = c.id
            LEFT JOIN salesdesks ref_sd ON ref_sd.id = ref_bi.salesdesk_id AND ref_sd.is_active = 1
            WHERE vw.{$col} = ?
            ORDER BY vw.added_at DESC, vw.id DESC
            LIMIT 200");
        $st->execute([$id]);
        $rows = $st->fetchAll();
    } catch (Throwable $ex) {
        error_log('[SalesDesk saved cars] ' . $ex->getMessage());
        return [[], []];
    }
    $available = $unavailable = [];
    foreach ($rows as $row) {
        if (($row['status'] ?? '') === 'active' && (int) ($row['dealer_active'] ?? 0) === 1) {
            $available[] = $row;
        } else {
            $unavailable[] = $row;
        }
    }
    if ($available) {
        $need  = array_values(array_filter($available, static fn($c) => empty($c['ref_desk_slug'])));
        $first = [];
        if ($need) {
            try {
                foreach (sdAttachFirstDesks($pdo, $need) as $c) {
                    $first[(int) $c['id']] = [$c['desk_slug'] ?? null, $c['desk_name'] ?? null];
                }
            } catch (Throwable) { /* platform route */ }
        }
        foreach ($available as &$car) {
            if (!empty($car['ref_desk_slug'])) {
                $car['desk_slug'] = $car['ref_desk_slug'];
                $car['desk_name'] = $car['ref_desk_name'];
                $car['_ref']      = (string) $car['saved_ref'];
            } else {
                [$car['desk_slug'], $car['desk_name']] = $first[(int) $car['id']] ?? [null, null];
                $car['_ref'] = '';
            }
        }
        unset($car);
    }
    return [$available, $unavailable];
}

// ── My details ───────────────────────────────────────────────

/** Change the first name and mobile number. Returns [ok, message]. */
function sdBuyerUpdateDetails(int $accountId, string $firstName, string $phone): array
{
    $firstName = sdBuyerCleanName($firstName);
    $phone     = trim($phone);
    if ($phone !== '') {
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) < 9 || strlen($digits) > 15 || !preg_match('/^[\d\s+()\-]+$/', $phone)) {
            return [false, 'Please enter a valid mobile number, or leave it empty.'];
        }
        $phone = mb_substr($phone, 0, 30);
    }
    Database::getInstance()->prepare("UPDATE buyer_accounts SET first_name = ?, phone = ? WHERE id = ?")
        ->execute([$firstName !== '' ? $firstName : null, $phone !== '' ? $phone : null, $accountId]);
    writeAuditLog('buyer.details_changed', 'buyer_account', $accountId, null, null, null);
    sdBuyerCurrent(true);
    return [true, 'Your details are saved.'];
}

/**
 * Delete an account: its devices and saved cars go at once, its alerts stop (their email address removed), and its
 * enquiries stay with the dealership, no longer linked. A client lock (hashes only) stays with the broker.
 */
function sdBuyerDeleteAccount(int $accountId, string $by = 'buyer'): void
{
    $pdo = Database::getInstance();
    // 0071: a private seller's open cars come off SalesDesk (buyers' details on their enquiries are cleared).
    require_once __DIR__ . '/private_sellers.php';
    sdPrivateOnAccountDelete($accountId);
    $pdo->prepare("UPDATE car_requests SET status = 'stopped', email = NULL, stopped_at = NOW(), buyer_account_id = NULL
                   WHERE buyer_account_id = ? AND status IN ('pending', 'active', 'paused')")->execute([$accountId]);
    $pdo->prepare("UPDATE car_requests SET buyer_account_id = NULL WHERE buyer_account_id = ?")->execute([$accountId]);
    $pdo->prepare("UPDATE leads SET buyer_account_id = NULL WHERE buyer_account_id = ?")->execute([$accountId]);
    $pdo->prepare("UPDATE client_locks SET buyer_account_id = NULL WHERE buyer_account_id = ?")->execute([$accountId]);
    $pdo->prepare("DELETE FROM buyer_login_codes WHERE account_id = ? OR email_key = (SELECT email_key FROM buyer_accounts WHERE id = ?)")
        ->execute([$accountId, $accountId]);
    $pdo->prepare("DELETE FROM buyer_accounts WHERE id = ?")->execute([$accountId]);   // devices and saved cars cascade
    writeAuditLog('buyer.account_deleted', 'buyer_account', $accountId, null, ['by' => $by], null);
}

// ── Alerts (car requests) ────────────────────────────────────

/** The account's alerts, newest first. */
function sdBuyerAlerts(int $accountId): array
{
    $st = Database::getInstance()->prepare("SELECT * FROM car_requests WHERE buyer_account_id = ? AND status IN ('pending', 'active', 'paused')
                                            ORDER BY created_at DESC, id DESC");
    $st->execute([$accountId]);
    return $st->fetchAll();
}

/** A new alert from My SalesDesk: on at once (the account's email is proven). Returns [ok, message]. */
function sdBuyerAlertCreate(array $account, array $in): array
{
    require_once __DIR__ . '/car_requests.php';
    if (!sdCarRequestsReady()) {
        return [false, 'Alerts aren’t switched on yet.'];
    }
    [$ok, $c] = sdCarRequestCriteria($in);
    if (!$ok) {
        return [false, $c];
    }
    if (count(sdBuyerAlerts((int) $account['id'])) >= SD_REQ_PER_EMAIL) {
        return [false, 'You have ' . SD_REQ_PER_EMAIL . ' alerts. Delete one to add another.'];
    }
    $deskId = !empty($account['signup_desk_id']) ? (int) $account['signup_desk_id'] : null;
    Database::getInstance()->prepare("
        INSERT INTO car_requests (token, email, status, make, model, body_type, condition_type, price_min, price_max, province,
                                  salesdesk_id, buyer_account_id, consent_at, confirmed_at, last_checked_at, expires_at, created_at)
        VALUES (?, ?, 'active', ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW(), NOW() + INTERVAL " . SD_REQ_TTL_DAYS . " DAY, NOW())
    ")->execute([bin2hex(random_bytes(16)), (string) $account['email'], $c['make'], $c['model'], $c['body_type'], $c['condition_type'],
                 $c['price_min'], $c['price_max'], $c['province'], $deskId, (int) $account['id']]);
    return [true, 'Alert on: we’ll email you when a matching car is listed.'];
}

/** Pause, start or delete one of the account's alerts. Returns [ok, message]. */
function sdBuyerAlertAction(int $accountId, int $requestId, string $action): array
{
    require_once __DIR__ . '/car_requests.php';
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT * FROM car_requests WHERE id = ? AND buyer_account_id = ?");
    $st->execute([$requestId, $accountId]);
    $r = $st->fetch();
    if (!$r) {
        return [false, 'That alert isn’t yours any more.'];
    }
    switch ($action) {
        case 'pause':
            $pdo->prepare("UPDATE car_requests SET status = 'paused' WHERE id = ? AND status = 'active'")->execute([$requestId]);
            return [true, 'Paused: no emails about it until you start it again.'];
        case 'start':
            // Started again: on for another 90 days, and only cars listed from now are new to it.
            $pdo->prepare("UPDATE car_requests SET status = 'active', confirmed_at = COALESCE(confirmed_at, NOW()), last_checked_at = NOW(),
                                  expires_at = NOW() + INTERVAL " . SD_REQ_TTL_DAYS . " DAY
                           WHERE id = ? AND status IN ('paused', 'pending')")->execute([$requestId]);
            return [true, 'Alert on: we’ll email you when a matching car is listed.'];
        case 'delete':
            $pdo->prepare("UPDATE car_requests SET status = 'stopped', email = NULL, stopped_at = NOW(), buyer_account_id = NULL WHERE id = ?")
                ->execute([$requestId]);
            return [true, 'Alert deleted.'];
    }
    return [false, 'Unknown action.'];
}

// ── Enquiries ────────────────────────────────────────────────

/**
 * The account's enquiries, newest first: only the car, the dealership, the date and whether the car is still for sale.
 * Never the dealership's notes, stages or who works the lead.
 */
function sdBuyerEnquiries(int $accountId, int $limit = 50): array
{
    $st = Database::getInstance()->prepare("
        SELECT l.id, l.created_at, c.year, c.make, c.model, c.variant, c.slug AS car_slug, c.status AS car_status,
               d.company_name AS dealer_name, sd.slug AS desk_slug
        FROM leads l
        JOIN cars c    ON c.id = l.car_id
        JOIN dealers d ON d.id = l.dealer_id
        LEFT JOIN salesdesks sd ON sd.id = l.salesdesk_id AND sd.is_active = 1
        WHERE l.buyer_account_id = ?
        ORDER BY l.created_at DESC, l.id DESC
        LIMIT " . (int) $limit);
    $st->execute([$accountId]);
    return $st->fetchAll();
}

// ── Clean-up (weekly POPIA job) ──────────────────────────────

/** Accounts unused for 24 months are deleted; used or expired codes and signed-out devices go. Returns log lines. */
function sdBuyerAccountsPrune(): array
{
    if (!sdBuyerAccountsReady()) {
        return [];
    }
    $pdo = Database::getInstance();
    $ids = $pdo->query("SELECT id FROM buyer_accounts WHERE last_seen_at < NOW() - INTERVAL " . SD_BUYER_UNUSED_MONTHS . " MONTH LIMIT 2000")
               ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        sdBuyerDeleteAccount((int) $id, 'unused');
    }
    $codes    = $pdo->exec("DELETE FROM buyer_login_codes WHERE expires_at < NOW() - INTERVAL 1 DAY");
    $sessions = $pdo->exec("DELETE FROM buyer_sessions WHERE expires_at < NOW()");
    require_once __DIR__ . '/private_sellers.php';   // 0071
    return array_merge(['Buyer accounts: deleted ' . count($ids) . ' unused for ' . SD_BUYER_UNUSED_MONTHS . ' months, '
            . (int) $codes . ' old sign-in code(s), ' . (int) $sessions . ' signed-out device(s).'], sdPrivatePrune());
}
