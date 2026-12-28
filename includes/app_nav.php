<?php
/**
 * SalesDesk — logged-in navigation (UX campaign phase 1, docs/ux/brief.md §3, §5).
 *
 * One definition per role, used by views/layout-app.php for the desktop sidebar (grouped
 * sections), the phone/tablet bottom tab bar (the first items flagged 'tab', at most 4) and
 * the "More" sheet (everything else). Links are extensionless because the site strips .php
 * from URLs; 'match' lists extra path prefixes that count as the same place (detail pages).
 */

declare(strict_types=1);

/**
 * @return array{home: string, groups: list<array{label: string, items: list<array>}>}
 *         Item: href, label, icon (Font Awesome class), tab (bool), match (list of path prefixes),
 *               query (optional ['key' => 'value'] the URL must carry to be active).
 */
function sdAppNav(string $navRole, bool $superadmin, array $flags = []): array
{
    // 0029: $flags['exec_import'] = the import page a verified exec may use (e.g. Motus), or absent.
    // 0064: $flags['comms'] = an admin (not a superadmin) a superadmin has given Communications.
    // 0066: $flags['messages'] = Messages for a broker, principal or exec ($flags['messages_unread'] = conversations with
    //       a reply they haven't read); $flags['comms_messages'] = Communications opens on the team inbox
    //       ($flags['comms_waiting'] = conversations that need a reply, plus contact form messages since 0068).
    $i = static fn(string $href, string $label, string $icon, bool $tab = false, array $match = [], array $query = []): array
        => compact('href', 'label', 'icon', 'tab', 'match', 'query');
    // 0040: Push credit is in the dealer and exec menus once paid distribution launches (Elite offered).
    require_once __DIR__ . '/entitlements.php';
    $pushLive = sdPushLaunched();
    // 0053: broker tiers. Brokers see "Your tier" once the new pricing is live; superadmins get Broker tiers (a
    // preview until then) as soon as the database update has run.
    require_once __DIR__ . '/pricing_model.php';
    $tiersLive  = sdNewPricingLive();
    $netsLive   = !sdNetworksRetired();   // phase 6: business networks go when the new pricing goes live
    $tiersAdmin = $superadmin && sdSchemaHasTables('broker_tiers');
    // 0079: Payments (account number, invoices, statement) for dealerships and execs, and the payments desk for superadmins.
    $accounts = sdSchemaHasTables('billing_accounts', 'account_payments');
    $badge  = static fn(array $item, int $n): array => $n > 0 ? $item + ['badge' => $n] : $item;
    $msgs   = !empty($flags['messages'])
        ? [$badge($i('/app/messages', 'Messages', 'fa-solid fa-comments'), (int) ($flags['messages_unread'] ?? 0))] : [];
    // 0072: Private cars for dealerships and execs ($flags['private_cars'] = cars in their province not opened yet).
    $buy = static fn(string $href): array => isset($flags['private_cars'])
        ? [['label' => 'Buy', 'items' => [$badge($i($href, 'Private cars', 'fa-solid fa-user-tag'), (int) $flags['private_cars'])]]] : [];
    // 0071: Private cars for superadmins once the database update has run, with the number waiting to be checked.
    $privCars = [];
    if ($superadmin && sdSchemaHasTables('private_listings')) {
        $waiting = 0;
        try {
            $waiting = (int) Database::getInstance()->query("SELECT COUNT(*) FROM private_listings WHERE status = 'pending'")->fetchColumn();
        } catch (Throwable) {
        }
        $privCars = [$badge($i('/app/admin/private-cars', 'Private cars', 'fa-solid fa-user'), $waiting)];
    }
    $linesNew = 0;   // 0079: bank statement lines waiting for a superadmin
    if ($superadmin && $accounts) {
        try {
            $linesNew = (int) Database::getInstance()->query("SELECT COUNT(*) FROM bank_lines WHERE state = 'new'")->fetchColumn();
        } catch (Throwable) {
        }
    }
    $comms  = $badge(!empty($flags['comms_messages'])
        ? $i('/app/admin/comms-messages', 'Communications', 'fa-solid fa-envelope', false, ['/app/admin/comms'])
        : $i('/app/admin/comms', 'Communications', 'fa-solid fa-envelope'), (int) ($flags['comms_waiting'] ?? 0));

    return match ($navRole) {
        'dealer' => [
            'home'   => '/app/dealer/dashboard',
            'groups' => [
                ['label' => 'Sell', 'items' => [
                    $i('/app/dealer/dashboard', 'Today', 'fa-solid fa-house', true),
                    $i('/app/dealer/leads', 'Leads', 'fa-solid fa-user-group', true),
                    $i('/app/dealer/inventory', 'Cars', 'fa-solid fa-car', true, ['/app/dealer/car-upload', '/app/dealer/car-edit']),
                    $i('/app/dealer/import', 'Import', 'fa-solid fa-file-import', false, ['/app/dealer/import-']),
                    ...($pushLive ? [$i('/app/dealer/push', 'Paid listings', 'fa-solid fa-paper-plane')] : []),
                ]],
                ...$buy('/app/dealer/private-cars'),
                ['label' => 'Dealership', 'items' => [
                    $i('/app/dealer/team', 'Team', 'fa-solid fa-users', true),
                    $i('/app/dealer/brokers', 'Brokers', 'fa-solid fa-handshake', false, ['/app/dealer/broker']),   // 0057 audit (E1): who carries your cars; 0074: every broker's analytics
                    ...($netsLive ? [$i('/app/dealer/network', 'Network', 'fa-solid fa-people-group')] : []),
                    $i('/app/dealer/analytics', 'Analytics', 'fa-solid fa-chart-column'),
                    $i('/app/dealer/demand', 'Buyer demand', 'fa-solid fa-chart-line'),
                    ...($pushLive ? [$i('/app/dealer/credit', 'Listing credit', 'fa-solid fa-wallet')] : []),
                    $i('/app/dealer/plan', 'Plan', 'fa-solid fa-gem'),
                    ...($accounts ? [$i('/app/dealer/account', 'Payments', 'fa-solid fa-file-invoice')] : []),
                    ...$msgs,   // 0066
                    $i('/app/dealer/settings', 'Settings', 'fa-solid fa-gear'),
                ]],
            ],
        ],
        'sales_exec' => [
            'home'   => '/app/exec/dashboard',
            'groups' => [
                ['label' => 'Sell', 'items' => [
                    $i('/app/exec/dashboard', 'Today', 'fa-solid fa-house', true),
                    $i('/app/exec/leads', 'Leads', 'fa-solid fa-user-group', true),
                    $i('/app/exec/inventory', 'Cars', 'fa-solid fa-car', true, ['/app/exec/car-upload', '/app/exec/car-edit']),
                    ...(!empty($flags['exec_import']) ? [$i((string) $flags['exec_import'], 'Import', 'fa-solid fa-file-import', false, ['/app/exec/import-'])] : []),
                    ...($pushLive ? [$i('/app/exec/push', 'Paid listings', 'fa-solid fa-paper-plane')] : []),
                ]],
                ...$buy('/app/exec/private-cars'),
                ['label' => 'You', 'items' => [
                    $i('/app/exec/brokers', 'Brokers', 'fa-solid fa-handshake', false, ['/app/exec/broker']),   // 0074
                    $i('/app/exec/analytics', 'Analytics', 'fa-solid fa-chart-column'),
                    ...($pushLive ? [$i('/app/exec/credit', 'Listing credit', 'fa-solid fa-wallet')] : []),
                    ...($pushLive && $accounts ? [$i('/app/exec/account', 'Payments', 'fa-solid fa-file-invoice')] : []),
                    ...$msgs,   // 0066
                    $i('/app/exec/settings', 'Settings', 'fa-solid fa-gear'),
                ]],
            ],
        ],
        'broker' => [
            'home'   => '/app/broker/dashboard',
            'groups' => [
                ['label' => 'Sell', 'items' => [
                    $i('/app/broker/dashboard', 'Today', 'fa-solid fa-house', true),
                    $i('/app/broker/inventory', 'Marketplace', 'fa-solid fa-store', true, ['/app/broker/keep-cars']),
                    $i('/app/broker/inventory', 'My desk', 'fa-solid fa-table-columns', true, [], ['tab' => 'desk']),
                    $i('/app/broker/leads', 'Leads', 'fa-solid fa-user-group', true),
                    ...($pushLive ? [$i('/app/broker/pushes', 'Paid listings', 'fa-solid fa-paper-plane')] : []),
                ]],
                ['label' => 'Business', 'items' => [
                    $i('/app/broker/analytics', 'Analytics', 'fa-solid fa-chart-column'),   // 0074
                    $i('/app/broker/earnings', 'Earnings', 'fa-solid fa-wallet'),
                    $i('/app/broker/demand', 'Buyer demand', 'fa-solid fa-chart-line'),
                    $tiersLive ? $i('/app/broker/reach', 'Your tier', 'fa-solid fa-trophy') : $i('/app/broker/reach', 'Reach', 'fa-solid fa-bullhorn'),
                    ...($netsLive ? [$i('/app/broker/networks', 'Networks', 'fa-solid fa-people-group')] : []),
                    $i('/app/broker/plan', 'Plan', 'fa-solid fa-gem'),
                    ...$msgs,   // 0066
                    $i('/app/settings', 'Settings', 'fa-solid fa-gear'),
                ]],
            ],
        ],
        'admin' => $superadmin ? [
            'home'   => '/app/admin/dashboard',
            'groups' => [
                ['label' => 'Overview', 'items' => [
                    $i('/app/admin/dashboard', 'Dashboard', 'fa-solid fa-gauge-high', true),
                    $i('/app/admin/analytics', 'Analytics', 'fa-solid fa-chart-column'),
                    $i('/app/admin/demand', 'Buyer demand', 'fa-solid fa-chart-line'),
                ]],
                ['label' => 'People', 'items' => [
                    $i('/app/admin/users', 'Users', 'fa-solid fa-users', true),
                    $i('/app/admin/admins', 'Admins', 'fa-solid fa-user-shield'),
                    $comms,   // 0064: broker invites, announcements; 0066: messages
                    $i('/app/admin/unplaced-execs', 'Unplaced execs', 'fa-solid fa-user-clock'),
                    $i('/app/admin/reach', 'Reach checks', 'fa-solid fa-bullhorn'),
                    ...($tiersAdmin ? [$i('/app/admin/tiers', 'Broker tiers', 'fa-solid fa-trophy')] : []),
                ]],
                ['label' => 'Dealerships', 'items' => [
                    $i('/app/admin/dealerships', 'Dealerships', 'fa-solid fa-building', true),
                    $i('/app/admin/workspace', 'Workspaces', 'fa-solid fa-briefcase'),
                    $i('/app/admin/leads', 'SalesDesk leads', 'fa-solid fa-inbox'),   // 0057 audit, D4: the Platform's leads
                    $i('/app/admin/client-locks', 'Client locks', 'fa-solid fa-lock'),   // 0067: superadmins only
                    $i('/app/admin/lead-credit', 'Lead credit', 'fa-solid fa-user-check'),   // 0081: superadmins only
                    ...$privCars,   // 0071
                    $i('/app/admin/approvals', 'Approvals', 'fa-solid fa-circle-check'),
                ]],
                ['label' => 'Money', 'items' => [
                    ...($accounts ? [$badge($i('/app/admin/payments', 'Payments', 'fa-solid fa-file-invoice', false, ['/app/admin/payments-', '/app/admin/banking']), $linesNew)]
                                  : [$i('/app/admin/banking', 'Banking details', 'fa-solid fa-building-columns')]),
                    $i('/app/admin/payouts', 'Payouts', 'fa-solid fa-money-bill-transfer', true, ['/app/admin/payout-']),
                    $i('/app/admin/plans', 'Plans', 'fa-solid fa-gem'),
                    $i('/app/admin/credit', 'Listing credit', 'fa-solid fa-wallet'),
                    $i('/app/admin/stitch', 'Stitch', 'fa-solid fa-credit-card'),   // 0043: payments set-up and log
                ]],
                ['label' => 'System', 'items' => [
                    $i('/app/admin/buyer-data', 'Buyer data', 'fa-solid fa-user-lock'),
                    $i('/app/admin/vehicle-names', 'Vehicle names', 'fa-solid fa-car-side'),
                    $i('/app/admin/cron', 'Jobs', 'fa-solid fa-clock-rotate-left'),
                    $i('/app/admin/audit', 'Audit', 'fa-solid fa-shield-halved'),
                    $i('/app/admin/migrations', 'Database updates', 'fa-solid fa-database'),
                    $i('/app/admin/ui-kit', 'UI kit', 'fa-solid fa-swatchbook'),
                    $i('/app/admin/public-ui-kit', 'Public UI kit', 'fa-solid fa-swatchbook'),
                ]],
            ],
        ] : [
            'home'   => '/app/admin/dealerships',
            'groups' => [
                ['label' => 'Dealerships', 'items' => [
                    $i('/app/admin/dealerships', 'Dealerships', 'fa-solid fa-building', true),
                    $i('/app/admin/workspace', 'Workspaces', 'fa-solid fa-briefcase', true),
                    $i('/app/admin/leads', 'SalesDesk leads', 'fa-solid fa-inbox'),   // 0057 audit, D4
                    $i('/app/admin/approvals', 'Approvals', 'fa-solid fa-circle-check', true),
                    $i('/app/admin/analytics', 'Analytics', 'fa-solid fa-chart-column'),
                ]],
                ['label' => 'People', 'items' => [
                    $i('/app/admin/users', 'Users', 'fa-solid fa-users', true),
                    $i('/app/admin/unplaced-execs', 'Unplaced execs', 'fa-solid fa-user-clock'),
                    ...(!empty($flags['comms']) ? [$comms] : []),   // 0064: given by a superadmin
                ]],
                ['label' => 'Money', 'items' => [
                    $i('/app/admin/payouts', 'Payouts', 'fa-solid fa-money-bill-transfer'),
                ]],
            ],
        ],
        default => ['home' => '/app/settings', 'groups' => []],
    };
}

/**
 * Is this nav item the current page? Matches the path exactly, a detail page that extends it
 * ("/app/admin/users" → "/app/admin/users-view"), or one of its 'match' prefixes. When the item
 * names a query (broker "My desk" = inventory?tab=desk), the URL must carry it; an item without
 * one doesn't claim URLs that another item with the same path claims by query.
 */
function sdNavItemActive(array $item, string $path, array $query, array $siblings): bool
{
    $path = preg_replace('/\.php$/', '', rtrim($path, '/')) ?: '/';
    $hit  = $path === $item['href']
        || str_starts_with($path, $item['href'] . '-')
        || str_starts_with($path, $item['href'] . '/');
    foreach ($item['match'] as $prefix) {
        $hit = $hit || str_starts_with($path, $prefix);
    }
    if (!$hit) {
        return false;
    }
    if ($item['query']) {
        foreach ($item['query'] as $k => $v) {
            if (($query[$k] ?? null) !== $v) {
                return false;
            }
        }
        return true;
    }
    foreach ($siblings as $s) {   // another item with the same path wins when its query matches
        if ($s !== $item && $s['href'] === $item['href'] && $s['query']) {
            $all = true;
            foreach ($s['query'] as $k => $v) {
                $all = $all && (($query[$k] ?? null) === $v);
            }
            if ($all) {
                return false;
            }
        }
    }
    return true;
}
