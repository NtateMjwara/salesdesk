<?php
/**
 * SalesDesk — brokers' bank accounts, encrypted (0083, 28 Dec 2026)
 * Spec: docs/decisions/broker-payouts.md. (SalesDesk's OWN account is includes/bank_details.php.)
 *
 *   - The full account number is stored only encrypted (AES-256-GCM, tied to the broker it belongs to, so a row can't be
 *     swapped or altered unnoticed). bank_accounts.account_number keeps "****" + the last 4 digits for display.
 *   - The key is in includes/bank-key.config.php ON THE SERVER ONLY: never in git, the database, an email or a page.
 *     Admin → Payouts → Turn on paying brokers makes it. An environment variable BANK_ENCRYPTION_KEY (32+ characters)
 *     works instead, when there's no file.
 *   - platform_config bank_key_check is a fingerprint of the key: a missing or swapped key is noticed before anything is
 *     read or written with it, and no account number is ever saved in plain text once encryption is on.
 *   - sdBankNumber() is the only way to a full number. It's for the Pay page (superadmin, step-up code, audited).
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/functions.php';

const SD_BANK_KEY_FILE = __DIR__ . '/bank-key.config.php';
const SD_BANK_V_OLD    = 1;   // 0006's format (AES-256-CBC under BANK_ENCRYPTION_KEY)
const SD_BANK_V        = 2;
const SD_BANK_V_LOST   = 9;

const SD_BROKER_BANKS = [
    'ABSA', 'Capitec Bank', 'First National Bank (FNB)', 'Nedbank',
    'Standard Bank', 'African Bank', 'Bidvest Bank', 'Discovery Bank',
    'Grindrod Bank', 'Investec', 'Mercantile Bank', 'Old Mutual Finance',
    'SA Home Loans', 'TymeBank', 'Ubank', 'Other',
];

/** Has database update 0083 run? */
function sdBankCryptReady(): bool
{
    return sdSchemaHas('bank_accounts', 'account_number_encrypted') && sdSchemaHas('bank_accounts', 'encryption_version');
}


// ============================================================
// THE KEY
// ============================================================

/** BANK_ENCRYPTION_KEY, wherever PHP shows it. */
function sdBankEnvKey(): string
{
    $v = getenv('BANK_ENCRYPTION_KEY') ?: ($_ENV['BANK_ENCRYPTION_KEY'] ?? $_SERVER['BANK_ENCRYPTION_KEY'] ?? '');
    return is_string($v) && strlen($v) >= 32 ? $v : '';
}

/** The key's 32 bytes, or null when there's none on this server. */
function sdBankKey(bool $again = false): ?string
{
    static $key = false;
    if ($key === false || $again) {
        $raw = '';
        if (is_file(SD_BANK_KEY_FILE)) {
            // Read as text, never include: PHP's code cache (opcache) can answer with the file that was there a moment
            // ago, and numbers would be encrypted with a key that's no longer on the server.
            $text = (string) @file_get_contents(SD_BANK_KEY_FILE);
            $raw  = preg_match('/(?:^|<\?php)\s*return\s*\[\s*[\'"]key[\'"]\s*=>\s*[\'"]([^\'"]{32,})[\'"]/m', $text, $m) ? $m[1] : '';
            if ($raw === '') {
                error_log('[SalesDesk bank key] there is a key file, but no usable key in it');
            }
        } else {
            $raw = sdBankEnvKey();
        }
        $key = strlen($raw) >= 32 ? hash_hkdf('sha256', $raw, 32, 'salesdesk bank accounts v2') : null;
    }
    return $key;
}

function sdBankKeyPrint(string $key): string
{
    return substr(hash_hmac('sha256', 'salesdesk bank key check', $key), 0, 40);
}

/** What a new key file holds. Random every time; nothing is saved by this. */
function sdBankKeyFileText(): string
{
    return "<?php\n/**\n * SalesDesk — the key to brokers' bank account numbers. Made " . date('j M Y') . ".\n"
        . " * Goes in includes/bank-key.config.php on the server ONLY. Never commit it, email it or paste it in a chat.\n"
        . " * Keep one copy in a password manager: without it the stored account numbers can't be read.\n */\n"
        . "return ['key' => '" . bin2hex(random_bytes(32)) . "'];\n";
}

/** Writes a new key file. Never replaces one that's there. */
function sdBankKeyCreate(): bool
{
    $fh = @fopen(SD_BANK_KEY_FILE, 'x');
    if (!$fh) {
        return false;
    }
    @chmod(SD_BANK_KEY_FILE, 0600);
    $text = sdBankKeyFileText();
    $ok   = fwrite($fh, $text) === strlen($text) && fclose($fh);
    clearstatcache(true, SD_BANK_KEY_FILE);
    if (!$ok || sdBankKey(true) === null) {
        @unlink(SD_BANK_KEY_FILE);   // ours, made a moment ago and not usable: nothing was encrypted with it
        sdBankKey(true);
        return false;
    }
    return true;
}


// ============================================================
// WHERE WE STAND
// ============================================================

/**
 * migrate  database update 0083 hasn't run
 * off      never turned on: numbers are still plain, brokers can't be paid
 * part     on, but some numbers still have to be encrypted
 * on       everything encrypted: brokers can be paid
 * no_key / wrong_key   the key file is missing, or isn't the one the numbers were encrypted with
 */
function sdBankCryptState(): string
{
    if (!sdBankCryptReady()) {
        return 'migrate';
    }
    $print = getPlatformConfig('bank_key_check', '');
    if ($print === '') {
        return 'off';
    }
    $key = sdBankKey();
    if ($key === null) {
        return 'no_key';
    }
    if (!hash_equals($print, sdBankKeyPrint($key))) {
        return 'wrong_key';
    }
    $left = (int) Database::getInstance()->query('SELECT COUNT(*) FROM bank_accounts WHERE encryption_version < ' . SD_BANK_V)->fetchColumn();
    return $left > 0 ? 'part' : 'on';
}

/** Null when brokers can be paid, else why not. */
function sdPayoutsOffReason(): ?string
{
    return match (sdBankCryptState()) {
        'on'        => null,
        'migrate'   => 'Run database update 0083 first, then turn on paying brokers.',
        'off'       => 'Paying brokers isn’t turned on yet.',
        'part'      => 'Some bank account numbers still have to be encrypted. Finish that first.',
        'no_key'    => 'The key to brokers’ bank account numbers is missing from the server.',
        default     => 'The key on the server isn’t the one the bank account numbers were encrypted with.',
    };
}

function sdBankMask(string $number): string
{
    return '****' . substr($number, -4);
}


// ============================================================
// ENCRYPT / READ
// ============================================================

/** @throws RuntimeException without a usable key */
function sdBankEncrypt(string $number, int $userId): string
{
    $key = sdBankKey() ?? throw new RuntimeException('No bank key on this server.');
    $iv  = random_bytes(12);
    $tag = '';
    $out = openssl_encrypt($number, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'bank_accounts:' . $userId, 16);
    if ($out === false) {
        throw new RuntimeException('Encrypting a bank account number failed.');
    }
    return base64_encode($iv . $tag . $out);
}

/** @throws RuntimeException when it can't be read (wrong key, altered, or another broker's) */
function sdBankDecrypt(string $stored, int $userId): string
{
    $key = sdBankKey() ?? throw new RuntimeException('No bank key on this server.');
    $raw = base64_decode($stored, true);
    if ($raw === false || strlen($raw) < 29) {
        throw new RuntimeException('Malformed bank account number.');
    }
    $out = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'bank_accounts:' . $userId);
    if ($out === false) {
        throw new RuntimeException('A bank account number can’t be read with this key.');
    }
    return $out;
}

/** 0006's format, only to carry it over to today's. */
function sdBankDecryptOld(string $stored): string
{
    $raw = base64_decode($stored, true);
    $env = sdBankEnvKey();
    $out = $raw !== false && strlen($raw) > 16 && $env !== ''
        ? openssl_decrypt(substr($raw, 16), 'AES-256-CBC', hash('sha256', $env, true), OPENSSL_RAW_DATA, substr($raw, 0, 16)) : false;
    if ($out === false || !preg_match('/^[\d ]{5,30}$/', $out)) {
        throw new RuntimeException('An old encrypted number can’t be read.');
    }
    return $out;
}

/**
 * The full account number of a bank_accounts row (SELECT *). Null when it can't be read. Only for paying.
 * An encrypted row is never answered from account_number, which holds the masked one.
 */
function sdBankNumber(array $row): ?string
{
    $v = (int) ($row['encryption_version'] ?? 0);
    try {
        return match ($v) {
            0             => (string) $row['account_number'] ?: null,
            SD_BANK_V_OLD => sdBankDecryptOld((string) $row['account_number_encrypted']),
            SD_BANK_V     => sdBankDecrypt((string) $row['account_number_encrypted'], (int) $row['user_id']),
            default       => null,
        };
    } catch (Throwable $e) {
        error_log('[SalesDesk bank accounts] #' . (int) ($row['id'] ?? 0) . ': ' . $e->getMessage());
        return null;
    }
}


// ============================================================
// TURNING IT ON (superadmin, step-up code on the page)
// ============================================================

/**
 * Makes the key if there's none, then encrypts every number that isn't yet. Each one is read back before the plain
 * number is replaced. Safe to press again.
 *
 * @return array{0:bool,1:string,2:string} [ok, message, '' | 'upload' = the server can't write the key file]
 */
function sdBankCryptTurnOn(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can turn this on.', ''];
    }
    $state = sdBankCryptState();
    if (!in_array($state, ['off', 'part', 'on'], true)) {
        return [false, (string) sdPayoutsOffReason(), ''];
    }
    if (!in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
        return [false, 'This server’s PHP can’t do the encryption we use (AES-256-GCM). Ask the host to update OpenSSL.', ''];
    }
    if ($state === 'off') {
        if (sdBankKey() === null && !sdBankKeyCreate()) {
            return [false, is_file(SD_BANK_KEY_FILE) ? 'There’s a key file on the server, but it can’t be used. Upload a new one: download it below.'
                : 'The server isn’t allowed to save the key file itself, so upload it by hand: the steps are below.', 'upload'];
        }
        sdBankSetConfig('bank_key_check', sdBankKeyPrint((string) sdBankKey()), $actorId);
        writeAuditLog('bank_encryption.on', 'platform', 0, null, ['key' => is_file(SD_BANK_KEY_FILE) ? 'file' : 'environment'], $actorId);
    }

    $pdo  = Database::getInstance();
    $done = 0;
    $lost = [];
    $up   = $pdo->prepare('UPDATE bank_accounts SET account_number_encrypted = ?, account_number = ?, encryption_version = ' . SD_BANK_V . '
                           WHERE id = ? AND encryption_version = ? AND account_number = ?');
    foreach ($pdo->query('SELECT * FROM bank_accounts WHERE encryption_version < ' . SD_BANK_V)->fetchAll() as $r) {
        $id     = (int) $r['id'];
        $userId = (int) $r['user_id'];
        $number = (string) preg_replace('/\D/', '', (string) $r['account_number']);
        if ((int) $r['encryption_version'] === SD_BANK_V_OLD) {
            $number = (string) preg_replace('/\D/', '', (string) sdBankNumber($r));
        }
        if ($number === '') {
            $lost[] = $r;
            continue;
        }
        try {
            $enc = sdBankEncrypt($number, $userId);
            if (sdBankDecrypt($enc, $userId) !== $number) {
                throw new RuntimeException('read back differently');
            }
            $up->execute([$enc, sdBankMask($number), $id, (int) $r['encryption_version'], $r['account_number']]);
            $done += $up->rowCount();
        } catch (Throwable $e) {
            error_log('[SalesDesk bank accounts] encrypting #' . $id . ': ' . $e->getMessage());
        }
    }
    sdBankMarkLost($lost, $actorId);
    if ($done) {
        writeAuditLog('bank_encryption.accounts', 'platform', 0, null, ['encrypted' => $done], $actorId);
    }
    if (sdBankCryptState() !== 'on') {
        return [false, 'Some bank account numbers couldn’t be encrypted. Nothing was lost: try again.', ''];
    }
    return [true, 'Brokers can be paid. ' . ($done ? $done . ' bank account' . ($done === 1 ? '' : 's') . ' encrypted. ' : '')
        . ($lost ? count($lost) . ' couldn’t be read, and the broker' . (count($lost) === 1 ? ' was' : 's were') . ' asked to add it again. ' : '')
        . 'Now save a copy of the key.', ''];
}

/** @return array{total:int,ok:int,bad:int} every number in use, actually read back with today's key */
function sdBankCryptCheck(): array
{
    $out = ['total' => 0, 'ok' => 0, 'bad' => 0];
    if (!sdBankCryptReady()) {
        return $out;
    }
    foreach (Database::getInstance()->query('SELECT * FROM bank_accounts WHERE encryption_version = ' . SD_BANK_V)->fetchAll() as $r) {
        $out['total']++;
        $n = sdBankNumber($r);
        $out[$n !== null && sdBankMask($n) === $r['account_number'] ? 'ok' : 'bad']++;
    }
    return $out;
}

/** The superadmin says the key is safely kept somewhere else too. */
function sdBankKeyBackedUp(int $actorId): array
{
    if (sdBankCryptState() !== 'on') {
        return [false, (string) sdPayoutsOffReason()];
    }
    sdBankSetConfig('bank_key_backup', date('Y-m-d'), $actorId);
    writeAuditLog('bank_encryption.key_backed_up', 'platform', 0, null, null, $actorId);
    return [true, 'Noted: a copy of the key is kept safely.'];
}

/**
 * The key is gone for good: start again with a new one. The old numbers can't be read any more, so every broker is asked
 * to add their bank account again. Nothing else is lost.
 *
 * @return array{0:bool,1:string}
 */
function sdBankKeyStartAgain(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do this.'];
    }
    $state = sdBankCryptState();
    if (!in_array($state, ['no_key', 'wrong_key'], true)) {
        return [false, 'The key on the server works, so there’s nothing to start again.'];
    }
    if ($state === 'no_key' && !sdBankKeyCreate()) {
        return [false, 'The server isn’t allowed to save the key file itself. Download a new key below and upload it, then press this again.'];
    }
    $rows = Database::getInstance()->query('SELECT * FROM bank_accounts WHERE encryption_version IN (' . SD_BANK_V_OLD . ', ' . SD_BANK_V . ')')->fetchAll();
    sdBankSetConfig('bank_key_check', sdBankKeyPrint((string) sdBankKey()), $actorId);
    sdBankSetConfig('bank_key_backup', '', $actorId);
    sdBankMarkLost($rows, $actorId);
    writeAuditLog('bank_encryption.new_key', 'platform', 0, null, ['accounts_to_add_again' => count($rows)], $actorId);
    return [true, 'A new key is in use. Brokers with a saved bank account were asked to add it again. Now save a copy of the key.'];
}

/** Numbers that can't be read any more: the account is no longer used and its broker is asked for it again. */
function sdBankMarkLost(array $rows, int $actorId): void
{
    $st = Database::getInstance()->prepare('UPDATE bank_accounts SET encryption_version = ' . SD_BANK_V_LOST . ', is_primary = 0 WHERE id = ?');
    foreach ($rows as $r) {
        $st->execute([(int) $r['id']]);
        if ((int) $r['is_primary'] === 1) {
            sdBankTell((int) $r['user_id'], 'Please add your bank account again',
                'For your safety your account number has to be entered again before we can pay you. It takes a minute on your Earnings page.', true);
        }
    }
    if ($rows) {
        writeAuditLog('bank_account.unreadable', 'platform', 0, null, ['accounts' => array_map(static fn($r) => (int) $r['id'], $rows)], $actorId);
    }
}

function sdBankSetConfig(string $key, string $value, int $actorId): void
{
    Database::getInstance()->prepare('INSERT INTO platform_config (config_key, config_value, updated_by) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_by = VALUES(updated_by)')->execute([$key, $value, $actorId]);
    sdPlatformConfigForget($key);
}


// ============================================================
// A BROKER SAVES THEIR ACCOUNT
// ============================================================

/**
 * Checks and saves a broker's account as the one they're paid into. Payouts already scheduled move to it, commissions
 * that were waiting for a bank account are scheduled, and the broker is told by email, in case it wasn't them.
 *
 * @return array{0:bool,1:string}
 */
function sdBankAccountSave(int $userId, array $in): array
{
    $clean  = static fn(string $k, int $max): string => mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) ($in[$k] ?? ''))), 0, $max);
    $holder = $clean('account_holder', 120);
    $bank   = $clean('bank_name', 80);
    $number = (string) preg_replace('/\s/', '', (string) ($in['account_number'] ?? ''));
    $branch = (string) preg_replace('/\s/', '', (string) ($in['branch_code'] ?? ''));
    $type   = in_array($in['account_type'] ?? '', ['cheque', 'savings', 'transmission'], true) ? (string) $in['account_type'] : 'cheque';
    $err    = [];
    if ($holder === '') {
        $err[] = 'Account holder name is required.';
    }
    if (!in_array($bank, SD_BROKER_BANKS, true)) {
        $err[] = 'Choose your bank.';
    }
    if (!preg_match('/^\d{6,20}$/', $number)) {
        $err[] = 'Please enter a valid account number (digits only).';
    }
    if (!preg_match('/^\d{5,6}$/', $branch)) {
        $err[] = 'Please enter a valid 5 or 6 digit branch code.';
    }
    if ($err) {
        return [false, implode(' ', $err)];
    }
    $state = sdBankCryptState();
    if (in_array($state, ['no_key', 'wrong_key'], true)) {   // never fall back to plain text
        error_log('[SalesDesk bank accounts] a broker could not save their account: ' . $state);
        return [false, 'We can’t save bank accounts right now. Please try again later today. Nothing was changed.'];
    }
    $crypt = in_array($state, ['on', 'part'], true);

    $pdo = Database::getInstance();
    $old = getBrokerBankAccount($userId) ?: null;
    if ($old && sdBankNumber($old) === $number && $old['account_holder'] === $holder && $old['bank_name'] === $bank
        && $old['branch_code'] === $branch && $old['account_type'] === $type) {
        return [true, 'That’s the account we already pay you into. Nothing changed.'];
    }
    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE bank_accounts SET is_primary = 0 WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('INSERT INTO bank_accounts (user_id, account_holder, bank_name, account_number, branch_code, account_type, is_primary, created_at'
                . ($crypt ? ', account_number_encrypted, encryption_version' : '') . ') VALUES (?, ?, ?, ?, ?, ?, 1, NOW()' . ($crypt ? ', ?, ' . SD_BANK_V : '') . ')')
            ->execute([$userId, $holder, $bank, $crypt ? sdBankMask($number) : $number, $branch, $type, ...($crypt ? [sdBankEncrypt($number, $userId)] : [])]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE payouts SET bank_account_id = ? WHERE broker_id = ? AND status = 'scheduled'")->execute([$id, $userId]);
        if (sdSchemaHasTables('push_payouts')) {
            $pdo->prepare("UPDATE push_payouts SET bank_account_id = ? WHERE broker_user_id = ? AND status = 'scheduled'")->execute([$id, $userId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SalesDesk bank accounts] save: ' . $e->getMessage());
        return [false, 'That didn’t save. Please try again.'];
    }
    $short = static fn(array $b): array => ['bank' => $b['bank_name'], 'holder' => $b['account_holder'], 'account' => '···' . substr((string) $b['account_number'], -4), 'branch' => $b['branch_code']];
    writeAuditLog($old ? 'bank_account.changed' : 'bank_account.added', 'user', $userId, $old ? $short($old) : null,
        $short(['bank_name' => $bank, 'account_holder' => $holder, 'account_number' => $number, 'branch_code' => $branch]), $userId);

    require_once __DIR__ . '/payouts.php';
    $n = sdCommissionsScheduleWaiting($userId, $userId);
    sdBankTell($userId, $old ? 'Your bank account was changed' : 'Your bank account was added',
        'SalesDesk now pays you into ' . $bank . ' account ···' . substr($number, -4) . ' (' . $holder . '). '
        . 'If this wasn’t you, email support@salesdesk.co.za straight away and change your password.', true);
    return [true, 'Bank account saved.' . ($n ? ' ' . $n . ' commission' . ($n === 1 ? ' that was' : 's that were') . ' waiting for it ' . ($n === 1 ? 'is' : 'are') . ' now scheduled.' : '')];
}

/** Portal notification, and an email. Never throws. */
function sdBankTell(int $userId, string $title, string $text, bool $email = false): void
{
    try {
        $pdo = Database::getInstance();
        $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'bank_account', ?, ?, ?, NOW())")
            ->execute([$userId, $title, $text, json_encode(['link' => '/app/broker/earnings#bank'])]);
        if ($email) {
            require_once __DIR__ . '/mailer.php';
            $st = $pdo->prepare("SELECT email FROM users WHERE id = ? AND status = 'active'");
            $st->execute([$userId]);
            $to = (string) $st->fetchColumn();
            if (filter_var($to, FILTER_VALIDATE_EMAIL)) {
                sendEmail($to, $title, '<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 12px;">' . htmlspecialchars($title) . '</h2>'
                    . '<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 18px;">' . htmlspecialchars($text) . '</p>'
                    . '<a href="' . htmlspecialchars(SITE_URL . '/app/broker/earnings#bank') . '" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">See your earnings</a>');
            }
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk bank accounts] notify: ' . $e->getMessage());
    }
}
