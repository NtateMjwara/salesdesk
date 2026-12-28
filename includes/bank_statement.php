<?php
/**
 * SalesDesk — Bank statement upload (0079, 28 Dec 2026). Spec: docs/decisions/manual-payments.md, "Bank statement".
 *
 * A superadmin uploads the CSV downloaded from internet banking. The file is read in memory and never kept. Only money-in
 * lines are saved (bank_lines), each once however often it's uploaded. Every line gets a suggestion from the account
 * number or invoice number in its description; nothing is recorded until a superadmin confirms it, and lines that aren't
 * customer payments are ignored, which clears their description (POPIA: they may name people who have nothing to do
 * with SalesDesk). Unmatched lines are cleared the same way after 90 days (daily billing job).
 *
 * Banks lay CSVs out differently, so columns are found by their headings: a date; a description or reference (all are
 * joined); and either one signed amount or separate money-in / money-out columns.
 */

declare(strict_types=1);

require_once __DIR__ . '/account_payments.php';

const SD_BANK_FILE_MAX   = 2097152;   // 2 MB
const SD_BANK_LINES_KEEP = 90;        // days a line nobody decided on keeps its description

/** An amount as banks write it: "10 000.00", "10,000.00", "10000,00", "(500.00)", "-500", "500.00 Cr", "500.00 Dr". Null when it isn't one. */
function sdBankAmount(string $v): ?int
{
    $v   = trim((string) preg_replace('/[\sR\x{00A0}\x{202F}"\']/u', '', $v));
    $neg = false;
    if (preg_match('/^\((.+)\)$/', $v, $m)) {
        $neg = true;
        $v   = $m[1];
    }
    if (preg_match('/^(.+?)(cr|dr)\.?$/i', $v, $m)) {
        $neg = $neg || strtolower($m[2]) === 'dr';
        $v   = $m[1];
    }
    if (preg_match('/^([+\-−])(.+)$/u', $v, $m) || preg_match('/^(.+)([\-−])$/u', $v, $m2)) {
        $sign = $m[1] ?? $m2[2];
        $v    = $m[2] ?? $m2[1];
        $neg  = $neg || $sign !== '+';
    }
    if (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $v)) {
        $v = str_replace(',', '', $v);
    } elseif (preg_match('/^\d{1,3}(\.\d{3})+,\d{1,2}$/', $v)) {
        $v = str_replace(['.', ','], ['', '.'], $v);
    } else {
        $v = str_replace(',', '.', $v);
    }
    if (!preg_match('/^\d{1,11}(\.\d{1,4})?$/', $v)) {
        return null;
    }
    $c = (int) round((float) $v * 100);
    return $neg ? -$c : $c;
}

/** 2026-12-28, 28/12/2026, 28-12-26, 28 Dec 2026, 20261228 → Y-m-d. Day comes before month (South African banks). */
function sdBankDate(string $v): ?string
{
    $v = trim($v, " \t\"'");
    $v = (string) preg_replace('/[T\s]+\d{1,2}:\d{2}(:\d{2})?.*$/', '', $v);
    $y = $m = $d = 0;
    if (preg_match('/^(\d{4})[\/\-. ](\d{1,2})[\/\-. ](\d{1,2})$/', $v, $x)) {
        [$y, $m, $d] = [(int) $x[1], (int) $x[2], (int) $x[3]];
    } elseif (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $x)) {
        [$y, $m, $d] = [(int) $x[1], (int) $x[2], (int) $x[3]];
    } elseif (preg_match('/^(\d{1,2})[\/\-. ](\d{1,2})[\/\-. ](\d{2}|\d{4})$/', $v, $x)) {
        [$d, $m, $y] = [(int) $x[1], (int) $x[2], (int) $x[3]];
    } elseif (preg_match('/^(\d{1,2})[\/\-. ]?([A-Za-z]{3,9})[\/\-. ,]*(\d{2}|\d{4})$/', $v, $x)) {
        $m = (int) date('n', strtotime('1 ' . substr($x[2], 0, 3) . ' 2000') ?: 0);
        $m = stripos('janfebmaraprmayjunjulaugsepoctnovdec', substr($x[2], 0, 3)) === false ? 0 : $m;
        [$d, $y] = [(int) $x[1], (int) $x[3]];
    }
    $y += $y > 0 && $y < 100 ? 2000 : 0;
    return $y > 2000 && checkdate($m, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $m, $d) : null;
}

/** What a column heading is: date | text | amount | in | out | skip. */
function sdBankColumn(string $h): string
{
    $h = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', ' ', $h)));
    return match (true) {
        $h === ''                                                                                       => 'skip',
        (bool) preg_match('/\bbalance\b|\bfees?\b|\bnumber\b|\bnr\b|\bcategory\b|\bcode\b|\btype\b|\btime\b|\bcurrency\b/', $h)
            && !preg_match('/reference|description/', $h)                                               => 'skip',
        (bool) preg_match('/\bdate\b/', $h)                                                             => 'date',
        (bool) preg_match('/^(money in|credits?|credit amount|deposits?|paid in|amount in|received)\b/', $h) => 'in',
        (bool) preg_match('/^(money out|debits?|debit amount|withdrawals?|payments?|paid out|amount out)\b/', $h) => 'out',
        (bool) preg_match('/\bamount\b|\bvalue\b/', $h)                                                 => 'amount',
        (bool) preg_match('/description|reference|narrative|details|particulars|memo|statement text/', $h) => 'text',
        default                                                                                         => 'skip',
    };
}

/**
 * Money-in lines of a statement CSV.
 * @return array{0:bool,1:string,2:list<array{date:string,cents:int,text:string}>}
 */
function sdBankParse(string $raw): array
{
    $bad = [false, 'We couldn’t read that file. Download the statement as CSV from internet banking (not PDF or Excel) and try again.', []];
    if (str_starts_with($raw, "\xFF\xFE")) {
        $raw = (string) mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
    } elseif (str_starts_with($raw, "\xFE\xFF")) {
        $raw = (string) mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
    }
    $raw = (string) preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }
    if (trim($raw) === '' || str_contains($raw, "\0") || str_starts_with($raw, '%PDF') || str_starts_with($raw, 'PK')) {
        return $bad;
    }
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, str_replace(["\r\n", "\r"], "\n", $raw));
    $rows = [];
    $cols = null;
    foreach ([',', ';', "\t", '|'] as $sep) {   // the separator whose heading row makes sense
        rewind($fh);
        $try = [];
        while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false && count($try) < 20000) {
            $try[] = array_map(static fn($c) => trim((string) $c), $r);
        }
        foreach (array_slice($try, 0, 40, true) as $i => $r) {
            $c = array_map('sdBankColumn', $r);
            if (in_array('date', $c, true) && (in_array('amount', $c, true) || in_array('in', $c, true))) {
                $cols = $c;
                $rows = array_slice($try, $i + 1);
                break 2;
            }
        }
    }
    fclose($fh);
    if (!$cols) {
        return [false, 'We couldn’t find the date and amount columns in that file. It needs a heading row with a date, a description and an amount (or money in / money out). Send us the file’s first lines if it’s a normal bank statement.', []];
    }
    $dateCol = array_search('date', $cols, true);
    foreach ($cols as $i => $c) {   // two date columns: the first is normally the posting date
        if ($c === 'date' && $i !== $dateCol) {
            $cols[$i] = 'skip';
        }
    }
    $useIn = in_array('in', $cols, true);
    $out   = [];
    $seen  = 0;
    foreach ($rows as $r) {
        $date = sdBankDate($r[$dateCol] ?? '');
        if (!$date) {
            continue;
        }
        $seen++;
        $cents = 0;
        $text  = [];
        foreach ($cols as $i => $c) {
            $v = $r[$i] ?? '';
            if ($v === '') {
                continue;
            }
            if ($c === ($useIn ? 'in' : 'amount')) {
                $cents = max($cents, (int) sdBankAmount($v));
            } elseif ($c === 'text' && !in_array($v, $text, true)) {
                $text[] = $v;
            }
        }
        if ($cents > 0 && $cents <= SD_PAYMENT_MAX_CENTS && $date <= date('Y-m-d')) {
            $out[] = ['date' => $date, 'cents' => $cents, 'text' => mb_substr(trim((string) preg_replace('/\s+/', ' ', implode(' · ', $text))), 0, 255)];
        }
    }
    return $seen ? [true, '', $out] : [false, 'That file has no dated lines we could read. Check that it’s a statement with transactions in it.', []];
}

/** Save a statement's money-in lines, skipping those already uploaded. */
function sdBankImport(string $raw, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!sdAccountsReady() || !isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can upload a bank statement.'];
    }
    [$ok, $msg, $lines] = sdBankParse($raw);
    if (!$ok) {
        return [false, $msg];
    }
    $pdo = Database::getInstance();
    $ins = $pdo->prepare('INSERT IGNORE INTO bank_lines (line_hash, paid_on, amount_cents, description, uploaded_by) VALUES (?, ?, ?, ?, ?)');
    $nth = [];
    $new = 0;
    foreach ($lines as $l) {
        $k = $l['date'] . '|' . $l['cents'] . '|' . mb_strtolower($l['text']);
        $nth[$k] = ($nth[$k] ?? 0) + 1;   // two identical payments on one day are two lines
        $ins->execute([hash('sha256', $k . '|' . $nth[$k]), $l['date'], $l['cents'], $l['text'], $actorId]);
        $new += $ins->rowCount();
    }
    $old = count($lines) - $new;
    writeAuditLog('bank.statement_uploaded', 'platform', 0, null, ['money_in' => count($lines), 'new' => $new], $actorId);
    if (!$lines) {
        return [true, 'That statement has no money coming in.'];
    }
    return [true, $new . ' new payment' . ($new === 1 ? '' : 's') . ' in' . ($old ? ', ' . $old . ' already uploaded before' : '') . '.' . ($new ? ' Check each one below.' : '')];
}

function sdBankLine(int $id): ?array
{
    $st = Database::getInstance()->prepare('SELECT * FROM bank_lines WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Whose payment a line looks like. sure = the account number with its letters, or an invoice number, is in the text.
 * twin = the same amount was already recorded on that account around that date (by hand): link it, don't record it again.
 *
 * @return array{acct:?array, sure:bool, why:string, twin:?array}
 */
function sdBankSuggest(array $line): array
{
    $pdo  = Database::getInstance();
    $text = (string) $line['description'];
    $acct = null;
    $sure = false;
    $why  = '';
    $find = $pdo->prepare('SELECT * FROM billing_accounts WHERE digits = ?');
    foreach (sdAccountNumbersIn($text) as $n) {
        $find->execute([$n['digits']]);
        $a = $find->fetch();
        if ($a && $a['owner_type'] !== 'broker') {
            [$acct, $sure, $why] = [$a, $n['letters'], $n['letters'] ? 'Account number in the reference' : 'Looks like this account number, without its letters'];
            if ($sure) {
                break;
            }
        }
    }
    if (!$sure && ($a = sdBankInvoiceAccount($text))) {
        [$acct, $sure, $why] = [$a, true, 'Invoice number in the reference'];
    }
    return ['acct' => $acct, 'sure' => $sure, 'why' => $why, 'twin' => $acct ? sdBankTwin((int) $acct['id'], $line) : null];
}

/** The account an invoice number in the text belongs to (people will keep typing the invoice number). */
function sdBankInvoiceAccount(string $text): ?array
{
    require_once __DIR__ . '/credit.php';
    require_once __DIR__ . '/stitch_payments.php';
    $pdo  = Database::getInstance();
    $find = static function (string $prefix) use ($text): ?array {
        return $prefix !== '' && preg_match('/(?<![A-Z])' . preg_quote($prefix, '/') . '[\s\-]*(20\d{2})[\s\-]*(\d{5,6})(?!\d)/i', $text, $m) ? [$m[1], $m[2]] : null;
    };
    foreach ([['business_invoices', "SELECT organization_id AS id, 'organization' AS t FROM business_invoices WHERE invoice_number = ?"],
              ['credit_topups', 'SELECT a.owner_id AS id, a.owner_type AS t FROM credit_topups c JOIN credit_accounts a ON a.id = c.account_id WHERE c.invoice_number = ?']] as [$table, $sql]) {
        if (!sdSchemaHasTables($table)) {
            continue;
        }
        foreach ($pdo->query("SELECT DISTINCT SUBSTRING_INDEX(invoice_number, '-', 1) FROM {$table}")->fetchAll(PDO::FETCH_COLUMN) as $prefix) {
            if (!($n = $find((string) $prefix))) {
                continue;
            }
            $st = $pdo->prepare($sql);
            $st->execute(["{$prefix}-{$n[0]}-{$n[1]}"]);
            $r = $st->fetch();
            if ($r && $r['id'] && ($a = sdAccountFor((string) $r['t'], (int) $r['id']))) {
                return $a;
            }
        }
    }
    if ($n = $find(getPlatformConfig('invoice_number_prefix', 'INV'))) {   // a commission invoice
        $st = $pdo->prepare('SELECT d.organization_id FROM commissions c JOIN dealers d ON d.id = c.dealer_id WHERE c.id = ?');
        $st->execute([(int) $n[1]]);
        if ($org = (int) $st->fetchColumn()) {
            return sdAccountFor('organization', $org);
        }
    }
    return null;
}

/** A payment recorded by hand that this line probably is (and that no other line has claimed). */
function sdBankTwin(int $accountId, array $line): ?array
{
    $st = Database::getInstance()->prepare("SELECT p.* FROM account_payments p WHERE p.account_id = ? AND p.amount_cents = ? AND p.undone_at IS NULL AND ABS(DATEDIFF(p.paid_on, ?)) <= 5
        AND NOT EXISTS (SELECT 1 FROM bank_lines b WHERE b.payment_id = p.id) ORDER BY ABS(DATEDIFF(p.paid_on, ?)) LIMIT 1");
    $st->execute([$accountId, (int) $line['amount_cents'], $line['paid_on'], $line['paid_on']]);
    return $st->fetch() ?: null;
}

function sdBankNewLines(int $limit = 200): array
{
    $rows = Database::getInstance()->query("SELECT * FROM bank_lines WHERE state = 'new' ORDER BY paid_on, id LIMIT " . max(1, min(500, $limit)))->fetchAll();
    foreach ($rows as &$r) {
        $r['suggest'] = sdBankSuggest($r);
    }
    return $rows;
}

/** Take a line to work on: only one person can decide it. */
function sdBankClaim(int $lineId, string $state, ?int $paymentId, int $actorId, bool $clear = false): bool
{
    $st = Database::getInstance()->prepare("UPDATE bank_lines SET state = ?, payment_id = ?, decided_by = ?, decided_at = NOW()" . ($clear ? ", description = ''" : '') . " WHERE id = ? AND state = 'new'");
    $st->execute([$state, $paymentId, $actorId, $lineId]);
    return $st->rowCount() === 1;
}

/** Record a line as a payment on an account (or link it to the payment already recorded by hand). */
function sdBankRecordLine(int $lineId, array $acct, int $actorId, bool $again = false): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can record payments.'];
    }
    $line = sdBankLine($lineId);
    if (!$line || $line['state'] !== 'new') {
        return [false, 'That line was already dealt with.'];
    }
    if (!$again && ($twin = sdBankTwin((int) $acct['id'], $line))) {
        return sdBankClaim($lineId, 'linked', (int) $twin['id'], $actorId)
            ? [true, 'That payment was already recorded for ' . sdAccountOwnerName($acct) . ' on ' . date('j M', strtotime((string) $twin['paid_on'])) . ', so the line is ticked off. Nothing was added twice.']
            : [false, 'That line was already dealt with.'];
    }
    if (!sdBankClaim($lineId, 'recorded', null, $actorId)) {
        return [false, 'That line was already dealt with.'];
    }
    // The line itself proves it's a separate payment, so the "same amount again?" question isn't asked.
    [$ok, $msg, $payId] = sdPaymentRecord($acct, (int) $line['amount_cents'], (string) $line['paid_on'], (string) $line['description'], $actorId,
        ['source' => 'statement', 'form_key' => substr((string) $line['line_hash'], 0, 32), 'again' => true]);
    Database::getInstance()->prepare($ok ? 'UPDATE bank_lines SET payment_id = ? WHERE id = ?' : "UPDATE bank_lines SET state = 'new', payment_id = ?, decided_by = NULL, decided_at = NULL WHERE id = ?")
        ->execute([$payId, $lineId]);
    return [$ok, $msg];
}

/** Not a customer payment: tick it off and forget what it said. */
function sdBankIgnore(int $lineId, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can do that.'];
    }
    if (!sdBankClaim($lineId, 'ignored', null, $actorId, true)) {
        return [false, 'That line was already dealt with.'];
    }
    writeAuditLog('bank.line_ignored', 'platform', $lineId, null, null, $actorId);
    return [true, 'Ignored. It won’t come back when you upload the statement again.'];
}

/** Record every line whose account is sure. */
function sdBankConfirmAll(array $lineIds, int $actorId): array
{
    $done = $twin = 0;
    $left = [];
    foreach (array_slice(array_unique(array_map('intval', $lineIds)), 0, 200) as $id) {
        $line = sdBankLine($id);
        $s    = $line && $line['state'] === 'new' ? sdBankSuggest($line) : null;
        if (!$s || !$s['acct'] || !$s['sure']) {
            continue;
        }
        [$ok, $msg] = sdBankRecordLine($id, $s['acct'], $actorId);
        $ok ? ($s['twin'] ? $twin++ : $done++) : $left[] = $msg;
    }
    return [$done + $twin > 0 || !$left, $done . ' payment' . ($done === 1 ? '' : 's') . ' recorded.' . ($twin ? ' ' . $twin . ' already recorded by hand, ticked off.' : '') . ($left ? ' Not recorded: ' . implode(' ', array_unique($left)) : '')];
}

/** POPIA: lines nobody dealt with lose their description after 90 days. */
function sdBankLinesTidy(): array
{
    if (!sdAccountsReady()) {
        return [];
    }
    $n = Database::getInstance()->exec("UPDATE bank_lines SET state = 'ignored', description = '', decided_at = NOW() WHERE state = 'new' AND uploaded_at < NOW() - INTERVAL " . SD_BANK_LINES_KEEP . ' DAY');
    return $n ? ["Bank statement: {$n} line(s) nobody dealt with cleared after " . SD_BANK_LINES_KEEP . ' days.'] : [];
}
