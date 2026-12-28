<?php
/**
 * SalesDesk — Account numbers and payments by EFT (0079, Sfiso 28 Dec 2026)
 * Spec: docs/decisions/manual-payments.md.
 *
 *   ACCOUNT   every business (DL), sales exec (SE) and broker (BR) has one number for good, like DL4827153: seven random
 *             digits, the last a check digit, so a mistyped number is noticed instead of paying someone else's invoice.
 *             It is the reference on every EFT to SalesDesk, whatever is being paid, and on our payouts to brokers.
 *   PAYMENT   a superadmin records money received (sdPaymentRecord), by hand or from an uploaded bank statement
 *             (includes/bank_statement.php). It pays, in this order: the invoice it names or matches to the cent; what is
 *             owed (monthly invoices, commission invoices), oldest first; then orders (a top-up, a plan that starts when
 *             it's paid), which are only paid in full. What's left stays on the account as its balance and is used for
 *             the next invoice by itself (sdAccountApply, also run daily).
 *   SETTLED   once an invoice has received all it asks for, the same functions as before finish it: sdMarkInvoicePaid(),
 *             sdCreditTopupMarkPaid(), sdCommissionDealerPaid().
 *   FOUR EYES money recorded by the person who closed a deal is never used for that deal's commission invoice.
 *
 * Paying online (Stitch, PayFast) is off unless a superadmin switches it on (sdOnlinePaymentsOn()): no payment company
 * has accepted SalesDesk yet. Nothing was removed.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/bank_details.php';

const SD_ACCOUNT_PREFIX = ['organization' => 'DL', 'exec' => 'SE', 'broker' => 'BR'];
const SD_PAYMENT_MAX_CENTS = 1000000000;   // R10 million in one payment: anything above is a typing mistake

/** Has 0079 run? */
function sdAccountsReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('billing_accounts', 'account_payments', 'account_allocations', 'bank_lines')
                && sdSchemaHas('business_invoices', 'starts_on_payment', 'included_credits')
                && sdSchemaHas('commissions', 'dealer_paid_at');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** May customers pay online? Before 0079 as it always was; from 0079 only when a superadmin has switched it on. */
function sdOnlinePaymentsOn(): bool
{
    try {
        return !sdAccountsReady() || getPlatformConfig('online_payments', '0') === '1';
    } catch (Throwable) {
        return false;
    }
}

/** Superadmin: switch online payment on or off. */
function sdSetOnlinePayments(bool $on, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can change this.'];
    }
    $was = sdOnlinePaymentsOn();
    if ($was === $on) {
        return [true, 'Nothing changed.'];
    }
    Database::getInstance()->prepare("INSERT INTO platform_config (config_key, config_value, updated_by) VALUES ('online_payments', ?, ?)
        ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_by = VALUES(updated_by)")->execute([$on ? '1' : '0', $actorId]);
    sdPlatformConfigForget('online_payments');
    writeAuditLog('payments.online_switched', 'platform', 0, ['on' => $was], ['on' => $on], $actorId);
    return [true, $on ? 'Online payment is on, wherever a payment company is set up. EFT stays possible.' : 'Online payment is off. Everyone pays by EFT with their account number.'];
}

/** "R10 000" or "R10 000.50". */
function sdPayMoney(int $cents): string
{
    $neg = $cents < 0;
    $cents = abs($cents);
    return ($neg ? '−' : '') . 'R' . number_format($cents / 100, $cents % 100 === 0 ? 0 : 2, '.', ' ');
}

/** "10 000", "R10,000.50", "10000,50" → cents; null when it isn't an amount. */
function sdPayParseRand(string $in): ?int
{
    $s = (string) preg_replace('/[\sR\x{00A0}\x{202F}]/iu', '', trim($in));
    if (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $s)) {
        $s = str_replace(',', '', $s);
    }
    $s = str_replace(',', '.', $s);
    return preg_match('/^\d{1,9}(\.\d{1,2})?$/', $s) ? (int) round((float) $s * 100) : null;
}


// ============================================================
// ACCOUNT NUMBERS
// ============================================================

/** Luhn check digit for six digits: catches any one wrong digit and most swapped ones. */
function sdAccountCheckDigit(string $six): int
{
    $sum = 0;
    foreach (array_reverse(str_split($six)) as $i => $d) {
        $n = (int) $d * ($i % 2 === 0 ? 2 : 1);
        $sum += $n > 9 ? $n - 9 : $n;
    }
    return (10 - $sum % 10) % 10;
}

function sdAccountDigitsOk(string $digits): bool
{
    return preg_match('/^\d{7}$/', $digits) === 1 && sdAccountCheckDigit(substr($digits, 0, 6)) === (int) $digits[6];
}

function sdAccountNumber(array $acct): string
{
    return $acct['prefix'] . $acct['digits'];
}

/** The account of a business, exec or broker. Made the first time it's needed. */
function sdAccountFor(string $type, int $ownerId): ?array
{
    static $seen = [];
    if ($ownerId <= 0 || !isset(SD_ACCOUNT_PREFIX[$type]) || !sdAccountsReady()) {
        return null;
    }
    if (isset($seen["{$type}:{$ownerId}"])) {
        return $seen["{$type}:{$ownerId}"];
    }
    $pdo = Database::getInstance();
    $get = $pdo->prepare('SELECT * FROM billing_accounts WHERE owner_type = ? AND owner_id = ?');
    $get->execute([$type, $ownerId]);
    $row = $get->fetch();
    for ($i = 0; !$row && $i < 20; $i++) {
        $six = (string) random_int(100000, 999999);
        $pdo->prepare('INSERT IGNORE INTO billing_accounts (owner_type, owner_id, prefix, digits) VALUES (?, ?, ?, ?)')
            ->execute([$type, $ownerId, SD_ACCOUNT_PREFIX[$type], $six . sdAccountCheckDigit($six)]);
        $get->execute([$type, $ownerId]);   // ours, or the one another request made at the same moment
        $row = $get->fetch();
    }
    return $row ? $seen["{$type}:{$ownerId}"] = $row : null;
}

function sdAccountById(int $id): ?array
{
    if (!sdAccountsReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare('SELECT * FROM billing_accounts WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** The account number a customer must use as their EFT reference; $fallback (the invoice number) before 0079. */
function sdPayReference(string $type, int $ownerId, string $fallback = ''): string
{
    $a = sdAccountFor($type, $ownerId);
    return $a ? sdAccountNumber($a) : $fallback;
}

/**
 * Account numbers in a text (a bank statement line, or what an admin typed), only those whose check digit is right.
 * @return list<array{digits:string, letters:bool}>  letters = written with DL, SE or BR in front
 */
function sdAccountNumbersIn(string $text): array
{
    $out = [];
    if (preg_match_all('/(?<![A-Z])(DL|SE|BR)[\s\-:.]*((?:\d[\s\-]?){6}\d)(?!\d)/i', $text, $m)) {
        foreach ($m[2] as $d) {
            $d = (string) preg_replace('/\D/', '', $d);
            if (sdAccountDigitsOk($d)) {
                $out[$d] = ['digits' => $d, 'letters' => true];
            }
        }
    }
    if (preg_match_all('/(?<!\d)(\d{7})(?!\d)/', $text, $m)) {
        foreach ($m[1] as $d) {
            if (sdAccountDigitsOk($d) && !isset($out[$d])) {
                $out[$d] = ['digits' => $d, 'letters' => false];
            }
        }
    }
    return array_values($out);
}

/** The account a typed number belongs to ("DL 4827153", "dl4827153", "4827153"), or null. */
function sdAccountByNumber(string $text): ?array
{
    if (!sdAccountsReady()) {
        return null;
    }
    foreach (sdAccountNumbersIn($text) as $n) {
        $st = Database::getInstance()->prepare('SELECT * FROM billing_accounts WHERE digits = ?');
        $st->execute([$n['digits']]);
        if ($a = $st->fetch()) {
            return $a;
        }
    }
    return null;
}

/** Whose account it is: "Kempton Motors", or the person's name (their email when they have none). */
function sdAccountOwnerName(array $acct): string
{
    $pdo = Database::getInstance();
    if ($acct['owner_type'] === 'organization') {
        $st = $pdo->prepare('SELECT name FROM organizations WHERE id = ?');
    } else {
        $st = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))), ''), u.email)
                             FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?");
    }
    $st->execute([(int) $acct['owner_id']]);
    return (string) ($st->fetchColumn() ?: 'Account removed');
}

function sdAccountTypeLabel(array $acct): string
{
    return ['organization' => 'Dealership', 'exec' => 'Sales exec', 'broker' => 'Broker'][$acct['owner_type']] ?? '';
}

/** Who hears about an account's money: the business's billing contacts, or the person. */
function sdAccountContacts(array $acct): array
{
    if ($acct['owner_type'] !== 'organization') {
        return [(int) $acct['owner_id']];
    }
    require_once __DIR__ . '/billing.php';
    return sdBillingOrgContacts((int) $acct['owner_id']);
}

/** The page where the owner sees their account; brokers don't pay us, so theirs is Earnings. */
function sdAccountPage(array $acct): string
{
    return ['organization' => '/app/dealer/account', 'exec' => '/app/exec/account'][$acct['owner_type']] ?? '/app/broker/earnings';
}

/** May this person see the account's printable statement? Its contacts and superadmins. */
function sdAccountViewable(array $acct, int $userId): bool
{
    require_once __DIR__ . '/superadmin.php';
    return isSuperadmin($userId) || in_array($userId, array_map('intval', sdAccountContacts($acct)), true);
}

/** After 0079: a number for every business, sales exec and broker who has none. */
function sdAccountsBackfill(?int $actorId = null): array
{
    sdSchemaForget();
    $pdo  = Database::getInstance();
    $used = array_flip($pdo->query('SELECT digits FROM billing_accounts')->fetchAll(PDO::FETCH_COLUMN));
    $sets = [
        'organization' => "SELECT o.id FROM organizations o LEFT JOIN billing_accounts b ON b.owner_type = 'organization' AND b.owner_id = o.id WHERE b.id IS NULL AND EXISTS (SELECT 1 FROM dealers d WHERE d.organization_id = o.id)",
        'exec'         => "SELECT u.id FROM users u LEFT JOIN billing_accounts b ON b.owner_type = 'exec' AND b.owner_id = u.id WHERE b.id IS NULL AND u.role = 'sales_exec'",
        'broker'       => "SELECT u.id FROM users u LEFT JOIN billing_accounts b ON b.owner_type = 'broker' AND b.owner_id = u.id WHERE b.id IS NULL AND u.role = 'broker'",
    ];
    $notes = [];
    foreach ($sets as $type => $sql) {
        $ids = $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_chunk($ids, 200) as $chunk) {
            $vals = [];
            foreach ($chunk as $id) {
                do {
                    $six = (string) random_int(100000, 999999);
                    $dig = $six . sdAccountCheckDigit($six);
                } while (isset($used[$dig]));
                $used[$dig] = true;
                array_push($vals, $type, (int) $id, SD_ACCOUNT_PREFIX[$type], $dig);
            }
            $pdo->prepare('INSERT IGNORE INTO billing_accounts (owner_type, owner_id, prefix, digits) VALUES '
                . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?)')))->execute($vals);
        }
        $notes[] = count($ids) . ' ' . ['organization' => 'business', 'exec' => 'sales exec', 'broker' => 'broker'][$type] . ' account number' . (count($ids) === 1 ? '' : 's') . ' made.';
    }
    return $notes;
}


// ============================================================
// WHAT AN ACCOUNT OWES
// ============================================================

/**
 * Everything waiting for this account's money. 'order' = nothing is owed unless they want it (a top-up, a plan that
 * starts when it's paid). Debts come first, oldest due date first, then orders.
 *
 * @return list<array{key:string,kind:string,id:int,number:string,label:string,total:int,received:int,owing:int,issued:string,due:string,order:bool,closer:int,url:string}>
 */
function sdAccountOpenItems(array $acct): array
{
    require_once __DIR__ . '/invoicing.php';
    require_once __DIR__ . '/credit.php';
    require_once __DIR__ . '/stitch_payments.php';   // sdCommissionInvoiceNumber()
    $pdo   = Database::getInstance();
    $owner = (int) $acct['owner_id'];
    $got   = [];
    $st = $pdo->prepare("SELECT a.kind, a.target_id, SUM(a.amount_cents) AS c FROM account_allocations a
                         JOIN account_payments p ON p.id = a.payment_id AND p.undone_at IS NULL WHERE a.account_id = ? GROUP BY a.kind, a.target_id");
    $st->execute([(int) $acct['id']]);
    foreach ($st->fetchAll() as $r) {
        $got[$r['kind'] . ':' . $r['target_id']] = (int) $r['c'];
    }
    $items = [];
    $add = static function (string $kind, int $id, string $number, string $label, int $total, string $issued, string $due, bool $order, int $closer, string $url) use (&$items, $got): void {
        $rec = $got["{$kind}:{$id}"] ?? 0;
        $items[] = ['key' => "{$kind}:{$id}", 'kind' => $kind, 'id' => $id, 'number' => $number, 'label' => $label, 'total' => $total, 'received' => $rec,
                    'owing' => max(0, $total - $rec), 'issued' => $issued, 'due' => $due, 'order' => $order, 'closer' => $closer, 'url' => $url];
    };
    if ($acct['owner_type'] === 'organization') {
        if (sdInvoicingReady()) {
            $st = $pdo->prepare("SELECT * FROM business_invoices WHERE organization_id = ? AND status = 'open'");
            $st->execute([$owner]);
            foreach ($st->fetchAll() as $i) {
                $starts = (int) $i['starts_on_payment'] === 1;
                $add('invoice', (int) $i['id'], (string) $i['invoice_number'], $i['plan_name'] . ' plan, ' . ($starts ? 'starts when it’s paid'
                        : date('j M', strtotime((string) $i['period_start'])) . ' to ' . date('j M Y', strtotime($i['period_end'] . ' -1 day'))),
                    (int) $i['amount_cents'], (string) $i['issued_at'], (string) $i['due_at'], $starts, 0, '/app/billing/invoice?id=' . (int) $i['id']);
            }
        }
        $closer = function_exists('sdMoneySchemaReady') && !sdMoneySchemaReady() ? '0' : 'COALESCE(c.closed_by_user_id, 0)';
        $conf   = sdSchemaHas('commissions', 'dealer_confirmation') ? "AND c.dealer_confirmation <> 'pending'" : '';
        $st = $pdo->prepare("SELECT c.id, c.gross_amount, c.created_at, {$closer} AS closer, cars.year, cars.make, cars.model
                             FROM commissions c JOIN dealers d ON d.id = c.dealer_id JOIN leads l ON l.id = c.lead_id JOIN cars ON cars.id = l.car_id
                             WHERE d.organization_id = ? AND c.dealer_paid_at IS NULL {$conf} AND NOT (c.broker_id IS NULL AND c.status = 'paid')");
        $st->execute([$owner]);
        foreach ($st->fetchAll() as $c) {
            $add('commission', (int) $c['id'], sdCommissionInvoiceNumber($c), 'Commission: ' . trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model']),
                (int) round((float) $c['gross_amount'] * 100), (string) $c['created_at'], date('Y-m-d H:i:s', strtotime($c['created_at'] . ' +7 days')),
                false, (int) $c['closer'], '/app/billing/commission?id=' . (int) $c['id']);
        }
    }
    if ($acct['owner_type'] !== 'broker' && sdCreditReady()) {
        $st = $pdo->prepare("SELECT t.* FROM credit_topups t JOIN credit_accounts a ON a.id = t.account_id WHERE a.owner_type = ? AND a.owner_id = ? AND t.status = 'awaiting'");
        $st->execute([$acct['owner_type'], $owner]);
        foreach ($st->fetchAll() as $t) {
            $add('topup', (int) $t['id'], (string) $t['invoice_number'], 'Listing credit top-up, ' . sdCreditAmount((int) $t['amount_cents']),
                sdCreditTopupTotal($t), (string) $t['requested_at'], (string) $t['due_at'], true, 0, '/app/billing/topup?id=' . (int) $t['id']);
        }
    }
    usort($items, static fn($a, $b) => [$a['order'] ? 1 : 0, $a['due'], $a['id']] <=> [$b['order'] ? 1 : 0, $b['due'], $b['id']]);
    return $items;
}

/** Money received that no invoice has used yet, in cents. */
function sdAccountBalance(int $accountId): int
{
    $st = Database::getInstance()->prepare("SELECT (SELECT COALESCE(SUM(amount_cents), 0) FROM account_payments WHERE account_id = ? AND undone_at IS NULL)
        - (SELECT COALESCE(SUM(a.amount_cents), 0) FROM account_allocations a JOIN account_payments p ON p.id = a.payment_id AND p.undone_at IS NULL WHERE a.account_id = ?)");
    $st->execute([$accountId, $accountId]);
    return (int) $st->fetchColumn();
}

/** What an invoice has received so far (EFTs recorded against it), in cents. */
function sdItemReceived(string $kind, int $id): int
{
    if (!sdAccountsReady()) {
        return 0;
    }
    $st = Database::getInstance()->prepare("SELECT COALESCE(SUM(a.amount_cents), 0) FROM account_allocations a
                                            JOIN account_payments p ON p.id = a.payment_id AND p.undone_at IS NULL WHERE a.kind = ? AND a.target_id = ?");
    $st->execute([$kind, $id]);
    return (int) $st->fetchColumn();
}

/** What an account owes now (orders aren't owed), in cents. */
function sdAccountOwed(array $items): int
{
    return array_sum(array_map(static fn($i) => $i['order'] ? 0 : $i['owing'], $items));
}

/** An invoice was cancelled: anything it had received goes back to the account's balance. */
function sdItemRelease(string $kind, int $id): int
{
    $got = sdItemReceived($kind, $id);
    if ($got > 0) {
        Database::getInstance()->prepare('DELETE FROM account_allocations WHERE kind = ? AND target_id = ?')->execute([$kind, $id]);
    }
    return $got;
}


// ============================================================
// MONEY IN
// ============================================================

/**
 * Use the money on an account for what's waiting (see the top of this file for the order).
 * $prefer: item key ("invoice:12") to pay first; $part: that one may be paid in part even if it's an order.
 *
 * @return list<array{item:array,cents:int}> what was paid now
 */
function sdAccountAllocate(array $acct, ?int $actorId, string $prefer = '', bool $part = false): array
{
    $pdo  = Database::getInstance();
    $own  = !$pdo->inTransaction();
    $used = [];
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        // One at a time per account, so the same rand can't pay two invoices.
        $pdo->prepare('SELECT id FROM billing_accounts WHERE id = ? FOR UPDATE')->execute([(int) $acct['id']]);
        $st = $pdo->prepare("SELECT p.id, p.recorded_by, p.amount_cents - COALESCE((SELECT SUM(a.amount_cents) FROM account_allocations a WHERE a.payment_id = p.id), 0) AS free
                             FROM account_payments p WHERE p.account_id = ? AND p.undone_at IS NULL HAVING free > 0 ORDER BY p.paid_on, p.id");
        $st->execute([(int) $acct['id']]);
        $pays  = $st->fetchAll();
        $items = $pays ? sdAccountOpenItems($acct) : [];
        if ($prefer !== '') {
            usort($items, static fn($a, $b) => ($b['key'] === $prefer) <=> ($a['key'] === $prefer));   // keeps the order of the rest
        }
        $ins = $pdo->prepare('INSERT INTO account_allocations (account_id, payment_id, kind, target_id, amount_cents, created_by) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($items as $it) {
            if ($it['owing'] <= 0) {
                continue;
            }
            $may   = static fn(array $p): bool => (int) $p['free'] > 0 && !($it['kind'] === 'commission' && $it['closer'] > 0 && $it['closer'] === (int) $p['recorded_by']);
            $avail = array_sum(array_map(static fn($p) => $may($p) ? (int) $p['free'] : 0, $pays));
            if ($avail <= 0 || ($it['order'] && $avail < $it['owing'] && !($part && $it['key'] === $prefer))) {
                continue;
            }
            $need = min($it['owing'], $avail);
            $used[] = ['item' => $it, 'cents' => $need];
            foreach ($pays as &$p) {
                if ($need <= 0) {
                    break;
                }
                if (!$may($p)) {
                    continue;
                }
                $take = min($need, (int) $p['free']);
                $ins->execute([(int) $acct['id'], (int) $p['id'], $it['kind'], $it['id'], $take, $actorId ?: null]);
                $p['free'] = (int) $p['free'] - $take;
                $need -= $take;
            }
            unset($p);
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $used;
}

/** Finish every invoice of this account that has received all it asks for. Safe to run any number of times. */
function sdAccountSettle(array $acct, ?int $actorId): void
{
    foreach (sdAccountOpenItems($acct) as $it) {
        if ($it['owing'] > 0 || $it['total'] <= 0 || $it['received'] <= 0) {
            continue;
        }
        if ($it['kind'] === 'invoice' && $it['order'] && sdOrderWaitsUntil((array) sdInvoice($it['id']))) {
            continue;   // paid, and starts when the bigger plan ends: the daily job does it then
        }
        $ref = sdAccountNumber($acct);
        [$ok, $msg] = match ($it['kind']) {
            'invoice'    => sdMarkInvoicePaid($it['id'], $ref, (int) $actorId, 'account'),
            'topup'      => sdCreditTopupMarkPaid($it['id'], $ref, (int) $actorId, 'account'),
            'commission' => sdCommissionDealerPaid($it['id'], $ref, $it['closer'] === (int) $actorId ? null : $actorId),
        };
        if (!$ok) {
            error_log("[SalesDesk payments] {$it['key']} is covered but not settled: {$msg}");   // the daily job tries again
        }
    }
}

/** Use the balance on an account for whatever is waiting (a new invoice, the daily job). Never throws. */
function sdAccountApply(string $type, int $ownerId, ?int $actorId = null): void
{
    try {
        $acct = sdAccountFor($type, $ownerId);
        if ($acct && sdAccountBalance((int) $acct['id']) > 0) {
            sdAccountAllocate($acct, $actorId);
            sdAccountSettle($acct, $actorId);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk payments] apply balance: ' . $e->getMessage());
    }
}

/** The same, for the business a dealership belongs to. */
function sdAccountApplyDealer(int $dealerId, ?int $actorId = null): void
{
    require_once __DIR__ . '/business.php';
    sdAccountApply('organization', (int) sdDealerOrgId($dealerId), $actorId);
}

/** The reference a dealership uses to pay us: its business's account number, or $fallback before 0079. */
function sdPayReferenceDealer(int $dealerId, string $fallback = ''): string
{
    require_once __DIR__ . '/business.php';
    return sdPayReference('organization', (int) sdDealerOrgId($dealerId), $fallback);
}

/** The dealership paid a commission invoice by EFT. A platform sale that's been approved is then settled. */
function sdCommissionDealerPaid(int $id, string $reference, ?int $actorId): array
{
    $pdo = Database::getInstance();
    $up  = $pdo->prepare("UPDATE commissions SET dealer_paid_at = NOW(), dealer_paid_reference = ?, dealer_paid_via = 'eft' WHERE id = ? AND dealer_paid_at IS NULL");
    $up->execute([mb_substr($reference, 0, 120), $id]);
    if ($up->rowCount() !== 1) {
        return [false, 'That commission invoice was already paid.'];
    }
    writeAuditLog('commission.dealer_paid', 'commission', $id, null, ['reference' => $reference, 'via' => 'eft'], $actorId);
    $st = $pdo->prepare('SELECT broker_id, status FROM commissions WHERE id = ?');
    $st->execute([$id]);
    $c = $st->fetch();
    if ($c && $c['broker_id'] === null && $c['status'] === 'approved' && $actorId) {
        transitionCommissionStatus($id, 'paid', $actorId, 'Dealer invoice settled: ' . $reference);
    }
    return [true, 'Commission invoice paid.'];
}

/** Has this account already had this amount around this date? Used to ask before recording it twice. */
function sdPaymentTwin(int $accountId, int $cents, string $paidOn, int $days = 5): ?array
{
    $st = Database::getInstance()->prepare("SELECT p.* FROM account_payments p WHERE p.account_id = ? AND p.amount_cents = ? AND p.undone_at IS NULL
        AND ABS(DATEDIFF(p.paid_on, ?)) <= ? ORDER BY ABS(DATEDIFF(p.paid_on, ?)) LIMIT 1");
    $st->execute([$accountId, $cents, $paidOn, $days, $paidOn]);
    return $st->fetch() ?: null;
}

/**
 * Record money received. $o: target (item key to pay first, '' = SalesDesk's order), form_key (one per form),
 * again (true = yes, it's a second payment of the same amount), source ('manual' | 'statement').
 *
 * @return array{0:bool,1:string,2:?int} [ok, message, payment id]
 */
function sdPaymentRecord(array $acct, int $cents, string $paidOn, string $reference, int $actorId, array $o = []): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!sdAccountsReady()) {
        return [false, 'Run database update 0079 first.', null];
    }
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can record payments.', null];
    }
    if ($acct['owner_type'] === 'broker') {
        return [false, 'That’s a broker’s number. Brokers don’t pay SalesDesk; it’s the reference on their payouts.', null];
    }
    if ($cents <= 0 || $cents > SD_PAYMENT_MAX_CENTS) {
        return [false, 'Enter the amount received, in rand.', null];
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
    if (!$d || $d->format('Y-m-d') !== $paidOn || $d->getTimestamp() > time() || $d->getTimestamp() < strtotime('-3 years')) {
        return [false, 'Enter the date the money arrived. It can’t be in the future.', null];
    }
    $items  = sdAccountOpenItems($acct);
    $target = (string) ($o['target'] ?? '');
    $byKey  = array_column($items, null, 'key');
    if ($target !== '' && !isset($byKey[$target])) {
        return [false, 'That invoice isn’t waiting for payment any more. Check the account and try again.', null];
    }
    if ($target !== '' && $byKey[$target]['closer'] === $actorId) {
        return [false, 'You closed that deal, so another superadmin has to record the payment of its commission invoice (four-eyes rule).', null];
    }
    if (empty($o['again']) && ($twin = sdPaymentTwin((int) $acct['id'], $cents, $paidOn))) {
        return [false, sdPayMoney($cents) . ' was already recorded for this account on ' . date('j M Y', strtotime((string) $twin['paid_on']))
            . '. If this is a second payment, tick “It’s a second payment” and record it again.', null];
    }
    $prefer = $target;
    if ($prefer === '') {   // the invoice named in the reference, else the one it matches to the cent
        foreach ($items as $it) {
            if ($it['number'] !== '' && $it['owing'] > 0 && stripos((string) preg_replace('/[^A-Z0-9]/i', '', $reference), (string) preg_replace('/[^A-Z0-9]/i', '', $it['number'])) !== false) {
                $prefer = $it['key'];
                break;
            }
        }
    }
    foreach ($prefer === '' ? $items : [] as $it) {
        if ($it['owing'] === $cents) {
            $prefer = $it['key'];
            break;
        }
    }
    $pdo = Database::getInstance();
    $key = preg_match('/^[a-f0-9]{32}$/', (string) ($o['form_key'] ?? '')) ? $o['form_key'] : null;
    try {
        $pdo->prepare('INSERT INTO account_payments (account_id, amount_cents, paid_on, reference, source, form_key, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int) $acct['id'], $cents, $paidOn, mb_substr(trim($reference), 0, 120), ($o['source'] ?? '') === 'statement' ? 'statement' : 'manual', $key, $actorId]);
    } catch (PDOException $e) {
        if ($key !== null && (string) $e->getCode() === '23000') {
            return [false, 'That payment was already recorded.', null];
        }
        throw $e;
    }
    $payId = (int) $pdo->lastInsertId();
    $name  = sdAccountOwnerName($acct);
    writeAuditLog('payment.recorded', $acct['owner_type'] === 'organization' ? 'organization' : 'user', (int) $acct['owner_id'], null,
        ['payment' => $payId, 'account' => sdAccountNumber($acct), 'amount_cents' => $cents, 'paid_on' => $paidOn, 'reference' => $reference], $actorId);
    $used = [];
    try {
        $used = sdAccountAllocate($acct, $actorId, $prefer, $target !== '');
        sdAccountSettle($acct, $actorId);
    } catch (Throwable $e) {
        error_log('[SalesDesk payments] allocate: ' . $e->getMessage());   // the money is on the account; the daily job uses it
    }
    $balance = sdAccountBalance((int) $acct['id']);
    sdPaymentReceipt($acct, $payId, $used, $balance);

    $parts = [];
    foreach ($used as $u) {
        $left    = $u['item']['owing'] - $u['cents'];
        $wait    = $left <= 0 && $u['item']['kind'] === 'invoice' ? sdOrderWaitsUntil((array) sdInvoice($u['item']['id'])) : null;
        $parts[] = $u['item']['number'] . ($left > 0 ? ' in part (' . sdPayMoney($left) . ' still to pay)' : ($wait ? ' (starts on ' . date('j M Y', strtotime($wait)) . ')' : ''));
    }
    $msg = sdPayMoney($cents) . ' recorded for ' . $name . ' (' . sdAccountNumber($acct) . '). '
         . ($parts ? 'It paid ' . implode(', ', $parts) . '. ' : '')
         . ($balance > 0 ? sdPayMoney($balance) . ' is on the account for the next invoice.' : '');
    foreach (sdAccountOpenItems($acct) as $it) {
        if ($balance > 0 && $it['kind'] === 'commission' && $it['closer'] === $actorId) {
            $msg .= ' You closed the deal on ' . $it['number'] . ', so this money can’t pay it: another superadmin has to undo this payment and record it (four-eyes rule).';
            break;
        }
    }
    return [true, trim($msg), $payId];
}

/** Tell the customer: an email receipt, and a portal notice for what no other notice covers. */
function sdPaymentReceipt(array $acct, int $payId, array $used, int $balance): void
{
    try {
        require_once __DIR__ . '/mailer.php';
        $pdo = Database::getInstance();
        $st  = $pdo->prepare('SELECT * FROM account_payments WHERE id = ?');
        $st->execute([$payId]);
        $p = $st->fetch();
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $rows = '';
        $line = [];
        foreach ($used as $u) {
            $left  = $u['item']['owing'] - $u['cents'];
            $rows .= '<tr><td style="padding:10px 16px;font-size:14px;color:#1e293b;border-top:1px solid #e2e8f0;">' . $e($u['item']['number']) . '<br><span style="font-size:13px;color:#64748b;">'
                . $e($u['item']['label']) . ($left > 0 ? ' · ' . $e(sdPayMoney($left)) . ' still to pay' : '') . '</span></td>'
                . '<td style="padding:10px 16px;font-size:14px;text-align:right;color:#1e293b;border-top:1px solid #e2e8f0;">' . $e(sdPayMoney($u['cents'])) . '</td></tr>';
            $line[] = $u['item']['number'] . ($left > 0 ? ' in part, ' . sdPayMoney($left) . ' still to pay' : '');
        }
        if ($balance > 0) {
            $rows .= '<tr><td style="padding:10px 16px;font-size:14px;color:#1e293b;border-top:1px solid #e2e8f0;">On your account for your next invoice</td>'
                . '<td style="padding:10px 16px;font-size:14px;text-align:right;color:#1e293b;border-top:1px solid #e2e8f0;">' . $e(sdPayMoney($balance)) . '</td></tr>';
        }
        $html = '<h2 style="font-size:20px;font-weight:700;color:#15803d;margin:0 0 8px;">We received your payment. Thank you.</h2>'
            . '<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 18px;"><strong>' . $e(sdPayMoney((int) $p['amount_cents'])) . '</strong> on ' . $e(date('j M Y', strtotime((string) $p['paid_on'])))
            . ', account number <strong>' . $e(sdAccountNumber($acct)) . '</strong>.</p>'
            . '<table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;background:#f8faff;border:1px solid #e2e8f0;border-radius:10px;margin:0 0 18px;">'
            . '<tr><td style="padding:10px 16px;font-size:13px;color:#64748b;">What it paid</td><td style="padding:10px 16px;font-size:13px;color:#64748b;text-align:right;">Amount</td></tr>' . $rows . '</table>'
            . '<a href="' . $e(SITE_URL . sdAccountPage($acct)) . '" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">See your account</a>';
        $ids = array_map('intval', sdAccountContacts($acct));
        if (!$ids) {
            return;
        }
        $n = $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'billing', ?, ?, ?, NOW())");
        foreach ($ids as $uid) {
            $n->execute([$uid, 'We received ' . sdPayMoney((int) $p['amount_cents']), ($line ? 'It paid ' . implode('; ', $line) . '. ' : '')
                . ($balance > 0 ? sdPayMoney($balance) . ' is on your account for your next invoice. ' : '') . 'Thank you.', json_encode(['link' => sdAccountPage($acct)])]);
        }
        foreach ($pdo->query("SELECT email FROM users WHERE status = 'active' AND id IN (" . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_COLUMN) as $email) {
            sendEmail((string) $email, 'SalesDesk received your payment of ' . sdPayMoney((int) $p['amount_cents']), $html);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk payments] receipt: ' . $e->getMessage());
    }
}

/**
 * Undo a payment recorded on the wrong account or for the wrong amount. Not once it has finished paying for a plan or
 * a top-up: the plan or the credit is in use by then. A commission invoice opens again unless the broker is being paid.
 */
function sdPaymentUndo(int $payId, string $reason, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can undo a payment.'];
    }
    $reason = mb_substr(trim($reason), 0, 255);
    if ($reason === '') {
        return [false, 'Say why the payment is being undone.'];
    }
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT p.*, b.owner_type, b.owner_id, b.prefix, b.digits FROM account_payments p JOIN billing_accounts b ON b.id = p.account_id WHERE p.id = ? FOR UPDATE');
        $st->execute([$payId]);
        $p = $st->fetch();
        if (!$p || $p['undone_at'] !== null) {
            $pdo->rollBack();
            return [false, 'That payment was already undone.'];
        }
        $st = $pdo->prepare('SELECT DISTINCT kind, target_id FROM account_allocations WHERE payment_id = ?');
        $st->execute([$payId]);
        $reopen = [];
        foreach ($st->fetchAll() as $a) {
            $id = (int) $a['target_id'];
            if ($a['kind'] === 'commission') {
                $c = $pdo->query("SELECT status, broker_id, dealer_paid_at, dealer_paid_via FROM commissions WHERE id = {$id}")->fetch();
                if ($c && $c['dealer_paid_at'] !== null) {
                    if (in_array($c['status'], ['processing', 'paid'], true)) {
                        $pdo->rollBack();
                        return [false, 'This payment can’t be undone: it paid a commission invoice, and that commission has been paid out since.'];
                    }
                    $reopen[] = $id;
                }
                continue;
            }
            $t    = $a['kind'] === 'invoice' ? 'business_invoices' : 'credit_topups';
            $paid = $pdo->query("SELECT invoice_number FROM {$t} WHERE id = {$id} AND status = 'paid'")->fetchColumn();
            if ($paid) {
                $pdo->rollBack();
                return [false, "This payment can’t be undone: it paid {$paid} and " . ($a['kind'] === 'invoice' ? 'the plan is already running on it.' : 'the credit has already been added.')];
            }
        }
        foreach ($reopen as $id) {
            $pdo->prepare('UPDATE commissions SET dealer_paid_at = NULL, dealer_paid_reference = NULL, dealer_paid_via = NULL WHERE id = ?')->execute([$id]);
        }
        $pdo->prepare('DELETE FROM account_allocations WHERE payment_id = ?')->execute([$payId]);
        $pdo->prepare('UPDATE account_payments SET undone_at = NOW(), undone_by = ?, undo_reason = ?, form_key = NULL WHERE id = ?')->execute([$actorId, $reason, $payId]);
        $pdo->prepare("UPDATE bank_lines SET state = 'new', payment_id = NULL, decided_by = NULL, decided_at = NULL WHERE payment_id = ?")->execute([$payId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SalesDesk payments] undo: ' . $e->getMessage());
        return [false, 'That didn’t save. Please try again.'];
    }
    writeAuditLog('payment.undone', $p['owner_type'] === 'organization' ? 'organization' : 'user', (int) $p['owner_id'],
        ['payment' => $payId, 'amount_cents' => (int) $p['amount_cents'], 'account' => $p['prefix'] . $p['digits']], ['reason' => $reason], $actorId);
    return [true, sdPayMoney((int) $p['amount_cents']) . ' taken off ' . $p['prefix'] . $p['digits'] . '. The customer has already had a receipt for it, so let them know.'];
}


// ============================================================
// STATEMENT OF ACCOUNT
// ============================================================

/**
 * Invoices and payments in date order with a running balance (below zero = they owe us). An order (a top-up or a plan
 * that starts when it's paid) shows once it's paid; cancelled invoices never show. Invoices settled some other way
 * (online, or recorded before 0079) carry their own payment line.
 *
 * @return array{lines:list<array{date:string,text:string,ref:string,debit:int,credit:int,balance:int,url:?string}>, opening:int, closing:int}
 */
function sdAccountStatement(array $acct, ?string $from = null): array
{
    require_once __DIR__ . '/invoicing.php';
    require_once __DIR__ . '/credit.php';
    require_once __DIR__ . '/stitch_payments.php';
    $pdo   = Database::getInstance();
    $owner = (int) $acct['owner_id'];
    $got   = [];
    $st = $pdo->prepare('SELECT a.kind, a.target_id, SUM(a.amount_cents) AS c FROM account_allocations a JOIN account_payments p ON p.id = a.payment_id AND p.undone_at IS NULL WHERE a.account_id = ? GROUP BY a.kind, a.target_id');
    $st->execute([(int) $acct['id']]);
    foreach ($st->fetchAll() as $r) {
        $got[$r['kind'] . ':' . $r['target_id']] = (int) $r['c'];
    }
    $l   = [];
    $put = static function (string $key, string $date, string $text, string $ref, int $cents, ?string $paidAt, string $paidRef, ?string $url) use (&$l, $got): void {
        $l[] = ['date' => $date, 'sort' => 0, 'text' => $text, 'ref' => $ref, 'debit' => $cents, 'credit' => 0, 'url' => $url];
        $other = $paidAt ? $cents - ($got[$key] ?? 0) : 0;
        if ($other > 0) {
            $l[] = ['date' => $paidAt, 'sort' => 1, 'text' => 'Payment for ' . $ref, 'ref' => $paidRef, 'debit' => 0, 'credit' => $other, 'url' => null];
        }
    };
    if ($acct['owner_type'] === 'organization') {
        if (sdInvoicingReady()) {
            $st = $pdo->prepare("SELECT * FROM business_invoices WHERE organization_id = ? AND status <> 'void' AND (starts_on_payment = 0 OR status = 'paid')");
            $st->execute([$owner]);
            foreach ($st->fetchAll() as $i) {
                $put('invoice:' . $i['id'], (string) $i['issued_at'], $i['plan_name'] . ' plan, ' . date('j M', strtotime((string) $i['period_start'])) . ' to ' . date('j M Y', strtotime($i['period_end'] . ' -1 day')),
                    (string) $i['invoice_number'], (int) $i['amount_cents'], $i['paid_at'], (string) $i['paid_reference'], '/app/billing/invoice?id=' . (int) $i['id']);
            }
        }
        $conf = sdSchemaHas('commissions', 'dealer_confirmation') ? "AND c.dealer_confirmation <> 'pending'" : '';
        $st = $pdo->prepare("SELECT c.id, c.gross_amount, c.created_at, c.broker_id, c.status, c.paid_at, c.dealer_paid_at, c.dealer_paid_reference, cars.year, cars.make, cars.model
                             FROM commissions c JOIN dealers d ON d.id = c.dealer_id JOIN leads l ON l.id = c.lead_id JOIN cars ON cars.id = l.car_id WHERE d.organization_id = ? {$conf}");
        $st->execute([$owner]);
        foreach ($st->fetchAll() as $c) {
            $paid = $c['dealer_paid_at'] ?? ($c['broker_id'] === null && $c['status'] === 'paid' ? $c['paid_at'] : null);
            $put('commission:' . $c['id'], (string) $c['created_at'], 'Commission: ' . trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model']), sdCommissionInvoiceNumber($c),
                (int) round((float) $c['gross_amount'] * 100), $paid, (string) $c['dealer_paid_reference'], '/app/billing/commission?id=' . (int) $c['id']);
        }
    }
    if ($acct['owner_type'] !== 'broker' && sdCreditReady()) {
        $st = $pdo->prepare("SELECT t.* FROM credit_topups t JOIN credit_accounts a ON a.id = t.account_id WHERE a.owner_type = ? AND a.owner_id = ? AND t.status = 'paid'");
        $st->execute([$acct['owner_type'], $owner]);
        foreach ($st->fetchAll() as $t) {
            $put('topup:' . $t['id'], (string) $t['requested_at'], 'Listing credit top-up, ' . sdCreditAmount((int) $t['amount_cents']), (string) $t['invoice_number'],
                sdCreditTopupTotal($t), $t['paid_at'], (string) $t['paid_reference'], '/app/billing/topup?id=' . (int) $t['id']);
        }
    }
    $st = $pdo->prepare('SELECT * FROM account_payments WHERE account_id = ? AND undone_at IS NULL');
    $st->execute([(int) $acct['id']]);
    foreach ($st->fetchAll() as $p) {
        $l[] = ['date' => (string) $p['paid_on'], 'sort' => 1, 'text' => 'Payment received, thank you', 'ref' => (string) $p['reference'], 'debit' => 0, 'credit' => (int) $p['amount_cents'], 'url' => null];
    }
    usort($l, static fn($a, $b) => [substr($a['date'], 0, 10), $a['sort'], $a['ref']] <=> [substr($b['date'], 0, 10), $b['sort'], $b['ref']]);
    $bal = $opening = 0;
    $out = [];
    foreach ($l as $r) {
        $bal += $r['credit'] - $r['debit'];
        unset($r['sort']);
        $r['balance'] = $bal;
        if ($from !== null && substr($r['date'], 0, 10) < $from) {
            $opening = $bal;
        } else {
            $out[] = $r;
        }
    }
    return ['lines' => $out, 'opening' => $opening, 'closing' => $bal];
}

/** The periods a statement can show. */
const SD_STATEMENT_PERIODS = ['3m' => ['Last 3 months', '-3 months'], '12m' => ['Last 12 months', '-12 months'], 'all' => ['Everything', null]];

function sdStatementFrom(string $period): ?string
{
    $back = SD_STATEMENT_PERIODS[$period][1] ?? null;
    return $back ? date('Y-m-d', strtotime($back)) : null;
}

/** "R2 000 to pay" / "R500 in credit" / "Nothing to pay". */
function sdAccountBalanceText(int $closing): string
{
    return $closing < 0 ? sdPayMoney(-$closing) . ' to pay' : ($closing > 0 ? sdPayMoney($closing) . ' in credit' : 'Nothing to pay');
}


// ============================================================
// ADMIN LISTS + DAILY
// ============================================================

/** Accounts for Admin → Payments → Accounts: by number, business name, person's name or email. */
function sdAccountsSearch(string $q, string $type = '', int $page = 1, int $per = 25): array
{
    $pdo   = Database::getInstance();
    $where = ["b.owner_type <> 'broker'"];
    $args  = [];
    if (isset(SD_ACCOUNT_PREFIX[$type])) {
        $where = ['b.owner_type = ?'];
        $args  = [$type];
    }
    if ($q !== '') {
        $nums = array_column(sdAccountNumbersIn($q), 'digits');
        if ($nums) {
            $where = ['b.digits IN (' . implode(',', array_fill(0, count($nums), '?')) . ')'];   // a number finds its account, whatever the type
            $args  = $nums;
        } else {
            $like    = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = "(o.name LIKE ? OR u.email LIKE ? OR CONCAT_WS(' ', p.first_name, p.last_name) LIKE ? OR CONCAT(b.prefix, b.digits) LIKE ?)";
            array_push($args, $like, $like, $like, $like);
        }
    }
    $from = "FROM billing_accounts b LEFT JOIN organizations o ON b.owner_type = 'organization' AND o.id = b.owner_id
             LEFT JOIN users u ON b.owner_type <> 'organization' AND u.id = b.owner_id LEFT JOIN profiles p ON p.user_id = u.id WHERE " . implode(' AND ', $where);
    $st = $pdo->prepare("SELECT COUNT(*) {$from}");
    $st->execute($args);
    $total = (int) $st->fetchColumn();
    $pages = max(1, (int) ceil($total / $per));
    $page  = min(max(1, $page), $pages);
    $st = $pdo->prepare("SELECT b.*, COALESCE(o.name, NULLIF(TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))), ''), u.email, 'Account removed') AS name, u.email
                         {$from} ORDER BY name, b.id LIMIT {$per} OFFSET " . (($page - 1) * $per));
    $st->execute($args);
    return ['rows' => $st->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/** Accounts with something waiting: open invoices, commission invoices and top-ups, oldest due date first. */
function sdAccountsWaiting(int $limit = 100): array
{
    $pdo = Database::getInstance();
    $own = [];
    foreach ($pdo->query("SELECT DISTINCT organization_id FROM business_invoices WHERE status = 'open' AND organization_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $own["organization:{$id}"] = ['organization', (int) $id];
    }
    foreach ($pdo->query("SELECT DISTINCT d.organization_id FROM commissions c JOIN dealers d ON d.id = c.dealer_id WHERE c.dealer_paid_at IS NULL AND d.organization_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $own["organization:{$id}"] = ['organization', (int) $id];
    }
    if (sdSchemaHasTables('credit_topups')) {
        foreach ($pdo->query("SELECT DISTINCT a.owner_type, a.owner_id FROM credit_topups t JOIN credit_accounts a ON a.id = t.account_id WHERE t.status = 'awaiting'")->fetchAll() as $r) {
            $own["{$r['owner_type']}:{$r['owner_id']}"] = [(string) $r['owner_type'], (int) $r['owner_id']];
        }
    }
    $out = [];
    foreach ($own as [$type, $id]) {
        $acct = sdAccountFor($type, $id);
        if (!$acct) {
            continue;
        }
        $name = sdAccountOwnerName($acct);
        foreach (sdAccountOpenItems($acct) as $it) {
            $out[] = $it + ['acct' => $acct, 'name' => $name];
        }
    }
    usort($out, static fn($a, $b) => [$a['order'] ? 1 : 0, $a['due']] <=> [$b['order'] ? 1 : 0, $b['due']]);
    return array_slice($out, 0, $limit);
}

/** Latest payments, newest first, with what each paid. */
function sdPaymentsRecent(int $limit = 30, ?int $accountId = null): array
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare('SELECT p.*, u.email AS by_email FROM account_payments p LEFT JOIN users u ON u.id = p.recorded_by '
        . ($accountId ? 'WHERE p.account_id = ' . (int) $accountId : '') . ' ORDER BY p.id DESC LIMIT ' . max(1, min(200, $limit)));
    $st->execute();
    $rows = $st->fetchAll();
    require_once __DIR__ . '/stitch_payments.php';
    $al = $pdo->prepare("SELECT a.kind, a.target_id, SUM(a.amount_cents) AS cents, i.invoice_number AS inv, t.invoice_number AS top, c.created_at AS comm_at
        FROM account_allocations a LEFT JOIN business_invoices i ON a.kind = 'invoice' AND i.id = a.target_id LEFT JOIN credit_topups t ON a.kind = 'topup' AND t.id = a.target_id
        LEFT JOIN commissions c ON a.kind = 'commission' AND c.id = a.target_id WHERE a.payment_id = ? GROUP BY a.kind, a.target_id, i.invoice_number, t.invoice_number, c.created_at");
    foreach ($rows as &$r) {
        $r['acct'] = sdAccountById((int) $r['account_id']);
        $r['name'] = $r['acct'] ? sdAccountOwnerName($r['acct']) : '';
        $al->execute([(int) $r['id']]);
        $r['paid'] = [];
        foreach ($al->fetchAll() as $a) {
            $r['paid'][] = $a['kind'] === 'commission' ? sdCommissionInvoiceNumber(['id' => $a['target_id'], 'created_at' => $a['comm_at']]) : (string) ($a['inv'] ?? $a['top']);
        }
    }
    return $rows;
}

/** Figures for the top of Admin → Payments. */
function sdPaymentsSummary(): array
{
    $pdo = Database::getInstance();
    return [
        'month_cents'   => (int) $pdo->query("SELECT COALESCE(SUM(amount_cents), 0) FROM account_payments WHERE undone_at IS NULL AND paid_on >= DATE_FORMAT(NOW(), '%Y-%m-01')")->fetchColumn(),
        'balance_cents' => (int) $pdo->query("SELECT (SELECT COALESCE(SUM(amount_cents), 0) FROM account_payments WHERE undone_at IS NULL)
            - (SELECT COALESCE(SUM(a.amount_cents), 0) FROM account_allocations a JOIN account_payments p ON p.id = a.payment_id AND p.undone_at IS NULL)")->fetchColumn(),
        'lines_new'     => (int) $pdo->query("SELECT COUNT(*) FROM bank_lines WHERE state = 'new'")->fetchColumn(),
    ];
}

/** Daily billing job: use balances for invoices issued since, and finish anything covered but not settled. */
function sdAccountsDaily(): array
{
    if (!sdAccountsReady()) {
        return ['Payments: not ready (run 0079).'];
    }
    $n = 0;
    $ids = Database::getInstance()->query("SELECT DISTINCT account_id FROM account_payments WHERE undone_at IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        try {
            $acct = sdAccountById((int) $id);
            if ($acct && sdAccountBalance((int) $id) > 0) {
                $n += count(sdAccountAllocate($acct, null));
            }
            if ($acct) {
                sdAccountSettle($acct, null);
            }
        } catch (Throwable $e) {
            error_log('[SalesDesk payments] daily: ' . $e->getMessage());
        }
    }
    return ["Payments: {$n} invoice" . ($n === 1 ? '' : 's') . ' paid from account balances.'];
}
