<?php
/**
 * SalesDesk — pieces shared by the payment pages (0079): the admin tabs, the statement of account and the "how to pay"
 * card, used by Admin → Payments and by the dealer's and exec's Payments page. Styles: assets/css/payments.css.
 */

declare(strict_types=1);

require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/account_payments.php';

/** Payments · Bank statement · Banking details. */
function sdPayTabs(string $active): string
{
    $new = (int) Database::getInstance()->query("SELECT COUNT(*) FROM bank_lines WHERE state = 'new'")->fetchColumn();
    return sdUiSegmented([
        'payments'  => ['label' => 'Payments', 'href' => '/app/admin/payments'],
        'statement' => ['label' => 'Bank statement', 'href' => '/app/admin/payments-statement'] + ($new ? ['count' => $new, 'alert' => true] : []),
        'banking'   => ['label' => 'Banking details', 'href' => '/app/admin/banking'],
    ], $active, 'Payments');
}

/** The account number, big, with a copy button. */
function sdPayNumberHtml(array $acct): string
{
    $n = sdAccountNumber($acct);
    return '<div class="pay-number"><span class="pay-number__no">' . sdUiE($n) . '</span>' . sdUiCopyButton($n, 'Copy') . '</div>';
}

/** Our banking details as a definition list, the payer's account number last. */
function sdPayBankHtml(string $reference): string
{
    $lines = sdBankLines($reference);
    if (!$lines) {
        return '<p>Email <a href="mailto:support@salesdesk.co.za">support@salesdesk.co.za</a> for our banking details.</p>';
    }
    $html = '<dl class="pay-bank">';
    foreach ($lines as $k => $v) {
        $html .= '<div' . ($k === 'Reference' ? ' class="is-ref"' : '') . '><dt>' . sdUiE($k) . '</dt><dd>' . sdUiE($v) . '</dd></div>';
    }
    return $html . '</dl>';
}

/** What's waiting for payment on an account: one row each, with the amount still to pay. $record: admin link to record it. */
function sdPayItemsHtml(array $items, bool $record = false, string $number = ''): string
{
    $html = '<div class="ui-list">';
    foreach ($items as $it) {
        $late = !$it['order'] && strtotime($it['due']) < time();
        $wait = $it['order'] && $it['owing'] === 0;   // paid, starts when a bigger plan ends
        $html .= sdUiRow([
            'icon'  => 'fa-solid fa-file-invoice',
            'title' => $it['label'],
            'sub'   => $it['number'],
            'meta'  => array_values(array_filter([
                $wait ? 'Starts when the current plan ends' : ($it['order'] ? 'Pay by ' . date('j M Y', strtotime($it['due'])) : 'Due ' . date('j M Y', strtotime($it['due']))),
                $it['received'] > 0 && !$wait ? sdPayMoney($it['received']) . ' of ' . sdPayMoney($it['total']) . ' received' : '',
            ])),
            'pill'  => $wait ? sdUiPill('paid') : ($it['order'] ? sdUiPill('order', $it['kind'] === 'topup' ? 'Added when paid' : 'Starts when paid', 'blue') : ($late ? sdUiPill('overdue') : sdUiPill('open', 'To pay', 'amber'))),
            'value' => sdPayMoney($it['owing']),
            'href'  => $record ? '/app/admin/payments-account?n=' . $number . '&target=' . urlencode($it['key']) . '#record' : $it['url'],
        ]);
    }
    return $html . '</div>';
}

/** Statement of account: periods, lines with a running balance, and a link to print it. $self: this page's address, ending in ? or &. */
function sdPayStatementHtml(array $acct, string $period, string $self, bool $print = true): string
{
    $period = isset(SD_STATEMENT_PERIODS[$period]) ? $period : '12m';
    $s      = sdAccountStatement($acct, sdStatementFrom($period));
    $tabs   = [];
    foreach (SD_STATEMENT_PERIODS as $k => [$label]) {
        $tabs[$k] = ['label' => $label, 'href' => $self . 'period=' . $k . '#statement'];
    }
    $html = '<section id="statement" aria-labelledby="payStatement"><div class="pay-head"><h2 class="ui-section-title" id="payStatement">Statement</h2>'
        . ($print ? sdUiButton('Print or save', '/app/billing/statement?n=' . sdAccountNumber($acct) . '&period=' . $period, 'ghost', 'fa-solid fa-file-invoice') : '') . '</div>'
        . sdUiSegmented($tabs, $period, 'Statement period');
    if (!$s['lines'] && $s['opening'] === 0) {
        return $html . sdUiEmpty('Nothing in this period', 'Invoices and payments show here.', [], 'fa-solid fa-file-invoice', 'no-results') . '</section>';
    }
    $bal  = static fn(int $c): string => $c === 0 ? 'R0' : ($c < 0 ? sdPayMoney(-$c) . ' owing' : sdPayMoney($c) . ' in credit');
    $html .= '<div class="ui-table-wrap"><table class="ui-table pay-table"><thead><tr><th scope="col">Date</th><th scope="col">What</th><th scope="col" class="is-num">Invoiced</th><th scope="col" class="is-num">Paid</th><th scope="col" class="is-num">Balance</th></tr></thead><tbody>';
    foreach (array_reverse($s['lines']) as $l) {   // newest first
        $ref   = $l['ref'] !== '' ? ($l['url'] ? '<a href="' . sdUiE($l['url']) . '">' . sdUiE($l['ref']) . '</a>' : sdUiE($l['ref'])) : '';
        $html .= '<tr><td data-label="Date">' . date('j M Y', strtotime($l['date'])) . '</td><td class="pay-what">' . sdUiE($l['text']) . ($ref !== '' ? '<span class="pay-sub">' . $ref . '</span>' : '') . '</td>'
            . '<td class="is-num" data-label="Invoiced">' . ($l['debit'] ? sdPayMoney($l['debit']) : '–') . '</td><td class="is-num" data-label="Paid">' . ($l['credit'] ? sdPayMoney($l['credit']) : '–') . '</td>'
            . '<td class="is-num" data-label="Balance">' . $bal($l['balance']) . '</td></tr>';
    }
    if (sdStatementFrom($period) !== null) {
        $html .= '<tr><td data-label="Date">' . date('j M Y', strtotime((string) sdStatementFrom($period))) . '</td><td class="pay-what">Balance before this period</td><td class="is-num" data-label="Invoiced">–</td><td class="is-num" data-label="Paid">–</td><td class="is-num" data-label="Balance">' . $bal($s['opening']) . '</td></tr>';
    }
    return $html . '</tbody></table></div></section>';
}
