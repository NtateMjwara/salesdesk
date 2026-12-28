<?php
/**
 * SalesDesk — Analytics in the admin portal (28 Dec 2026, docs/decisions/analytics.md, "Admin").
 *
 *   Overview       all of SalesDesk for a superadmin; the dealerships they manage, together, for any other admin
 *   Dealerships    every dealership's figures, and each one's own report
 *   Brokers        every broker's desk, and each one's report (includes/analytics_brokers.php, as dealerships see it)
 *   Sales execs    every exec's figures, and each one's own report
 *
 * An admin only ever reaches dealerships and execs they manage (dealer_managers); brokers' desks are open to all, as they
 * are to every dealership. New accounts, money and dealer groups are for superadmins. Never buyers' names or details.
 * All-of-SalesDesk figures are remembered for SD_AN_ADMIN_TTL seconds.
 */

declare(strict_types=1);

require_once __DIR__ . '/analytics_brokers.php';
require_once __DIR__ . '/admin_scope.php';
require_once __DIR__ . '/dealer_directory.php';   // SD_DIR_GROUPS: a dealer group is its importer
require_once __DIR__ . '/cache.php';

const SD_AN_ADMIN    = '/app/admin/analytics';
const SD_AN_ADMIN_TTL = 300;
const SD_AN_ADMIN_PER_PAGE = 48;
const SD_AN_DEALER_SORTS = ['leads' => 'Most enquiries', 'visits' => 'Most visits', 'views' => 'Most car views', 'sold' => 'Most sold', 'cars' => 'Most cars'];
const SD_AN_NO_FIGURES = ['visits' => 0, 'shown' => 0, 'views' => 0, 'taps' => 0, 'leads' => 0, 'sold' => 0];

/** The signed-in admin: id, superadmin?, their scope and period. */
function sdAnAdmin(): array
{
    $id    = (int) $_SESSION['user_id'];
    $super = isSuperadmin($id);
    return ['id' => $id, 'super' => $super, 'scope' => $super ? sdAnScopeAll() : sdAnScopePortfolio($id)];
}

/** Remember an all-of-SalesDesk answer; an admin's own dealerships are always worked out fresh. */
function sdAnAdminCache(array $a, string $key, callable $build): mixed
{
    return $a['super'] ? sdCache('an_admin_' . $key . '_' . sdAnToday(), SD_AN_ADMIN_TTL, $build) : $build();
}

/** Page title and Overview · Dealerships · Brokers · Sales execs. */
function sdAnAdminHead(array $a, string $tab, string $range): string
{
    $tabs = [];
    foreach (['overview' => ['Overview', ''], 'dealers' => ['Dealerships', '-dealers'], 'brokers' => ['Brokers', '-brokers'], 'execs' => ['Sales execs', '-execs']] as $k => [$label, $path]) {
        $tabs[$k] = ['label' => $label, 'href' => sdAnUrl(SD_AN_ADMIN . $path, ['range' => $range])];
    }
    return sdUiPageHeader('*Analytics*', $a['super'] ? 'All of SalesDesk: every dealership, broker and sales exec' : 'The dealerships you manage, and every broker’s desk')
        . sdUiSegmented($tabs, $tab, 'Analytics');
}

/** Sort rows by the chosen figure, then enquiries, visits, views and sold; then by name. */
function sdAnSortRows(array &$rows, string $sort): void
{
    $by = array_values(array_unique([$sort, 'leads', 'visits', 'views', 'sold', 'cars']));
    usort($rows, static function (array $x, array $y) use ($by): int {
        foreach ($by as $k) {
            if (($c = (int) $y[$k] <=> (int) $x[$k]) !== 0) {
                return $c;
            }
        }
        return strcasecmp((string) $x['name'], (string) $y['name']);
    });
}

// ── Dealerships ──────────────────────────────────────────────

/** [sql, args]: dealerships this admin may see, never a private seller's hidden one. */
function sdAnAdminDealerSql(array $a, string $alias = 'd'): array
{
    $w = sdNotPrivateDealerSql($alias);
    return $a['super'] ? [$w, []] : ["{$w} AND {$alias}.id IN (SELECT dm.dealer_id FROM dealer_managers dm WHERE dm.admin_user_id = ?)", [$a['id']]];
}

/** Every dealership this admin may see, with its figures for the period. */
function sdAnAdminDealers(array $a, array $period): array
{
    return sdAnAdminCache($a, 'dealers_' . $period['key'], static function () use ($a, $period): array {
        [$w, $args] = sdAnAdminDealerSql($a);
        $rows   = sdAnRows("SELECT d.id, d.company_name AS name, d.is_active AS live, a.city, a.province,
                                   (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id AND c.status = 'active') AS cars
                            FROM dealers d LEFT JOIN addresses a ON a.id = d.address_id WHERE {$w}", $args);
        $keys   = array_keys(SD_DIR_GROUPS);
        $groups = sdSchemaHasTables('dealer_importers') ? array_column(sdAnRows("SELECT dealer_id, MIN(importer_key) AS k FROM dealer_importers
            WHERE importer_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ") GROUP BY dealer_id", $keys), 'k', 'dealer_id') : [];
        $stats  = sdAnGrouped($a['scope'], $period, 'dealer_id', 'l.dealer_id');
        $visits = sdAnReady() ? array_column(sdAnRows("SELECT scope_id, SUM(visits) AS n FROM analytics_visits WHERE scope = 'dealer' AND day BETWEEN ? AND ? GROUP BY scope_id",
            [$period['from'], $period['to']]), 'n', 'scope_id') : [];
        foreach ($rows as &$r) {
            $id = (int) $r['id'];
            $r  = ['group' => (string) ($groups[$id] ?? SD_DIR_INDEPENDENT), 'visits' => (int) ($visits[$id] ?? 0)] + $r + ($stats[$id] ?? []) + SD_AN_NO_FIGURES;
        }
        return $rows;
    });
}

/** A dealership's name cell, linked to its report. */
function sdAnDealerCell(array $d, string $range, bool $group = true): array
{
    return sdAnName((string) $d['name'], implode(' · ', array_filter([$group && $d['group'] !== SD_DIR_INDEPENDENT ? sdDirGroupName((string) $d['group']) : '',
            implode(', ', array_filter([(string) $d['city'], (string) $d['province']]))])),
        SD_AN_ADMIN . '-dealer?' . http_build_query(['id' => (int) $d['id'], 'range' => $range]), (int) $d['live'] ? '' : sdUiPill('offline', 'Offline', 'grey'));
}

/** The dealerships with the most going on in a scope (superadmins: one broker's desk). */
function sdAnDealersSection(array $scope, array $period, string $title): string
{
    $rows = sdAnGrouped($scope, $period, 'dealer_id', 'l.dealer_id');
    sdAnRank($rows);
    $rows  = array_slice($rows, 0, 10, true);
    $names = $rows ? array_column(sdAnRows("SELECT d.id, d.company_name AS name, d.is_active AS live, a.city, a.province, ? AS `group` FROM dealers d LEFT JOIN addresses a ON a.id = d.address_id
        WHERE d.id IN (" . implode(',', array_keys($rows)) . ')', [SD_DIR_INDEPENDENT]), null, 'id') : [];
    $table = [];
    foreach ($rows as $id => $r) {
        if (isset($names[$id])) {
            $table[] = ['dealer' => sdAnDealerCell($names[$id], (string) $period['key'], false)] + $r;
        }
    }
    return '<section class="an-block"><h2 class="ui-section-title">' . sdUiE($title) . '</h2>'
        . ($table ? sdAnTable(['dealer' => ['Dealership', false]] + SD_AN_COLS, $table) : '<p class="an-none">No activity in this period yet.</p>') . '</section>';
}

/** Dealerships: search, group, province, online or offline, any order. */
function sdAnAdminDealersPage(array $a, array $get): string
{
    $get    = sdAnQuery($get);
    $path   = SD_AN_ADMIN . '-dealers';
    $range  = sdAnPeriodKey($get['range'] ?? null);
    $q      = trim(mb_substr($get['q'] ?? '', 0, 60));
    $group  = isset(SD_DIR_GROUPS[$get['group'] ?? '']) || ($get['group'] ?? '') === SD_DIR_INDEPENDENT ? (string) $get['group'] : '';
    $prov   = in_array($get['province'] ?? '', SD_TAX_PROVINCES, true) ? (string) $get['province'] : '';
    $state  = in_array($get['state'] ?? '', ['online', 'offline'], true) ? (string) $get['state'] : '';
    $sort   = isset(SD_AN_DEALER_SORTS[$get['sort'] ?? '']) ? (string) $get['sort'] : '';
    $period = sdAnPeriod($range, $range === 'all' ? sdAnFirstDay($a['scope']) : null);
    $rows   = array_filter(sdAnAdminDealers($a, $period), static fn(array $r): bool => ($q === '' || mb_stripos($r['name'] . ' ' . $r['city'], $q) !== false)
        && ($group === '' || $r['group'] === $group) && ($prov === '' || $r['province'] === $prov) && ($state === '' || (bool) $r['live'] === ($state === 'online')));
    sdAnSortRows($rows, $sort ?: 'leads');
    $total = count($rows);
    $pages = max(1, (int) ceil($total / SD_AN_ADMIN_PER_PAGE));
    $page  = min($pages, max(1, (int) ($get['page'] ?? 1)));
    $sum   = array_map(static fn(string $k): int => array_sum(array_map(static fn(array $r): int => (int) $r[$k], $rows)), ['cars' => 'cars', 'views' => 'views', 'leads' => 'leads', 'sold' => 'sold']);
    $keep  = ['q' => $q, 'group' => $group, 'province' => $prov, 'state' => $state, 'sort' => $sort];

    $groupNames = ['' => 'Any'] + array_map(static fn(array $g): string => $g[0], SD_DIR_GROUPS) + [SD_DIR_INDEPENDENT => 'Independent'];
    $html = sdAnAdminHead($a, 'dealers', $range) . sdAnPeriodTabs($range, $path, $keep) . sdUiFilterBar([
        'action' => $path, 'params' => $keep + ['range' => $range], 'keep' => ['range'],
        'search' => ['name' => 'q', 'placeholder' => 'Search dealerships or towns'],
        'fields' => [
            ['name' => 'group', 'label' => 'Dealer group', 'options' => $groupNames],
            ['name' => 'province', 'label' => 'Province', 'options' => ['' => 'Anywhere'] + array_combine(SD_TAX_PROVINCES, SD_TAX_PROVINCES)],
            ['name' => 'state', 'label' => 'On SalesDesk', 'options' => ['' => 'Online and offline', 'online' => 'Online', 'offline' => 'Offline']],
            ['name' => 'sort', 'label' => 'Sort by', 'options' => ['' => SD_AN_DEALER_SORTS['leads']] + array_diff_key(SD_AN_DEALER_SORTS, ['leads' => 1])],
        ],
        'count' => $total, 'noun' => ['dealership', 'dealerships'],
    ]);
    if (!$rows) {
        return $html . ($q . $group . $prov . $state !== '' ? sdUiEmpty('No dealerships match', 'Try fewer filters or another name.', [], 'fa-solid fa-building', 'no-results')
            : sdUiEmpty('No dealerships yet', $a['super'] ? 'Dealerships show here as soon as they join.' : 'A superadmin gives you the dealerships you look after.', [], 'fa-solid fa-building'));
    }
    $table = [];
    foreach (array_slice($rows, ($page - 1) * SD_AN_ADMIN_PER_PAGE, SD_AN_ADMIN_PER_PAGE) as $r) {
        $table[] = ['dealer' => sdAnDealerCell($r, $range)] + $r;
    }
    return $html . '<p class="an-sum">' . sdUiE(implode(' · ', ['Together: ' . sdAnCount($sum['cars'], 'car', 'cars') . ' for sale', sdAnCount($sum['views'], 'car view', 'car views'),
            sdAnCount($sum['leads'], 'enquiry', 'enquiries'), sdAnNum($sum['sold']) . ' sold'])) . '</p>'
        . sdAnTable(['dealer' => ['Dealership', false], 'cars' => ['Cars for sale', true], 'visits' => ['Visits', true], 'views' => ['Car views', true], 'leads' => ['Enquiries', true], 'sold' => ['Sold', true]], $table)
        . sdUiPager($page, $pages, static fn(int $p): string => sdAnUrl($path, $keep, ['range' => $range, 'page' => $p]));
}

/** One dealership: the report on its own Analytics page. Null when this admin may not see it. */
function sdAnAdminDealerPage(array $a, array $get): ?string
{
    $get = sdAnQuery($get);
    $id  = (int) ($get['id'] ?? 0);
    [$w, $args] = sdAnAdminDealerSql($a);
    $d = $id > 0 ? (sdAnRows("SELECT d.id, d.company_name AS name, d.is_active AS live, a.city, a.province FROM dealers d LEFT JOIN addresses a ON a.id = d.address_id WHERE d.id = ? AND {$w}", [$id, ...$args])[0] ?? null) : null;
    if (!$d) {
        return null;
    }
    $range = sdAnPeriodKey($get['range'] ?? null);
    $scope = sdAnScopeDealer($id);
    $r     = sdAnReport($scope, $range);
    $mins  = sdAnFirstContactMins($scope, $r['period']);
    return sdUiPageHeader((string) $d['name'], implode(' · ', array_filter([implode(', ', array_filter([(string) $d['city'], (string) $d['province']])), (int) $d['live'] ? '' : 'Offline'])),
            sdUiButton('Manage dealership', '/app/admin/dealerships-view?id=' . $id, 'secondary', 'fa-solid fa-building'), sdAnUrl(SD_AN_ADMIN . '-dealers', ['range' => $range]), 'Dealerships')
        . sdAnReportHtml($r, ['path' => SD_AN_ADMIN . '-dealer', 'params' => ['id' => (string) $id], 'measure' => $get['show'] ?? '', 'value' => true, 'interest' => sdAnInterest($scope, $r['period']),
            'after' => sdAnBrokersSection($scope, $r['period'], 'Where the enquiries come from', SD_AN_ADMIN . '-broker')
                . sdAnExecsSection($id, $scope, $r['period'], 'Sales execs', SD_AN_ADMIN . '-exec')
                . sdAnPipelineHtml($scope, $r['period'], $mins !== null ? 'First contact after ' . sdAnFirstContact($mins) . ' on average.' : '')]);
}

// ── Sales execs ──────────────────────────────────────────────

/** Every working (or suspended) exec this admin may see, with their figures: the cars they listed and the leads assigned to them. */
function sdAnAdminExecs(array $a, array $period): array
{
    return sdAnAdminCache($a, 'execs_' . $period['key'], static function () use ($a, $period): array {
        require_once __DIR__ . '/crm.php';
        [$w, $args] = sdAnAdminDealerSql($a);
        $end  = sdAnShift($period['to'], 1);
        $rows = sdAnRows("SELECT se.id, se.user_id, se.dealer_id, se.verification_status AS state, d.company_name AS dealer,
                                 TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS name,
                                 (SELECT COUNT(*) FROM cars c WHERE c.uploaded_by_exec_id = se.id AND c.dealer_id = se.dealer_id AND c.status = 'active') AS cars
                          FROM sales_executives se JOIN dealers d ON d.id = se.dealer_id LEFT JOIN profiles p ON p.user_id = se.user_id
                          WHERE se.verification_status IN ('verified', 'suspended') AND {$w}", $args);
        $traffic = $leads = $sold = [];
        if (sdAnReady()) {   // per exec and dealership: an exec who moved starts afresh, as on their own page
            foreach (sdAnRows("SELECT exec_id, dealer_id, SUM(views) AS views FROM analytics_daily WHERE exec_id > 0 AND {$a['scope']['t'][0]} AND day BETWEEN ? AND ? GROUP BY exec_id, dealer_id",
                [...$a['scope']['t'][1], $period['from'], $period['to']]) as $x) {
                $traffic[$x['exec_id'] . '|' . $x['dealer_id']] = (int) $x['views'];
            }
        }
        if (sdCrmReady()) {
            foreach (sdAnRows("SELECT l.assigned_user_id AS u, l.dealer_id, COUNT(*) AS n, AVG(TIMESTAMPDIFF(MINUTE, l.created_at, l.first_contact_at)) AS mins FROM leads l
                               WHERE {$a['scope']['l'][0]} AND l.assigned_user_id IS NOT NULL AND l.created_at >= ? AND l.created_at < ? GROUP BY l.assigned_user_id, l.dealer_id",
                [...$a['scope']['l'][1], $period['from'], $end]) as $x) {
                $leads[$x['u'] . '|' . $x['dealer_id']] = [(int) $x['n'], $x['mins']];
            }
            foreach (sdAnRows("SELECT l.assigned_user_id AS u, l.dealer_id, COUNT(*) AS n FROM leads l
                               WHERE {$a['scope']['l'][0]} AND l.assigned_user_id IS NOT NULL AND l.status = 'closed' AND l.status_updated_at >= ? AND l.status_updated_at < ? GROUP BY l.assigned_user_id, l.dealer_id",
                [...$a['scope']['l'][1], $period['from'], $end]) as $x) {
                $sold[$x['u'] . '|' . $x['dealer_id']] = (int) $x['n'];
            }
        }
        foreach ($rows as &$r) {
            $l  = $leads[$r['user_id'] . '|' . $r['dealer_id']] ?? [0, null];
            $r += ['visits' => 0, 'views' => $traffic[$r['id'] . '|' . $r['dealer_id']] ?? 0, 'leads' => $l[0], 'mins' => $l[1], 'sold' => $sold[$r['user_id'] . '|' . $r['dealer_id']] ?? 0];
        }
        return $rows;
    });
}

function sdAnAdminExecsPage(array $a, array $get): string
{
    $get    = sdAnQuery($get);
    $path   = SD_AN_ADMIN . '-execs';
    $range  = sdAnPeriodKey($get['range'] ?? null);
    $q      = trim(mb_substr($get['q'] ?? '', 0, 60));
    $sorts  = array_diff_key(SD_AN_DEALER_SORTS, ['visits' => 1]);
    $sort   = isset($sorts[$get['sort'] ?? '']) ? (string) $get['sort'] : '';
    $period = sdAnPeriod($range, $range === 'all' ? sdAnFirstDay($a['scope']) : null);
    $rows   = array_filter(sdAnAdminExecs($a, $period), static fn(array $r): bool => $q === '' || mb_stripos($r['name'] . ' ' . $r['dealer'], $q) !== false);
    sdAnSortRows($rows, $sort ?: 'leads');
    $total  = count($rows);
    $pages  = max(1, (int) ceil($total / SD_AN_ADMIN_PER_PAGE));
    $page   = min($pages, max(1, (int) ($get['page'] ?? 1)));
    $keep   = ['q' => $q, 'sort' => $sort];
    $html   = sdAnAdminHead($a, 'execs', $range) . sdAnPeriodTabs($range, $path, $keep) . sdUiFilterBar([
        'action' => $path, 'params' => $keep + ['range' => $range], 'keep' => ['range'],
        'search' => ['name' => 'q', 'placeholder' => 'Search execs or dealerships'],
        'fields' => [['name' => 'sort', 'label' => 'Sort by', 'options' => ['' => $sorts['leads']] + array_diff_key($sorts, ['leads' => 1])]],
        'count' => $total, 'noun' => ['sales exec', 'sales execs'],
    ]);
    if (!$rows) {
        return $html . ($q !== '' ? sdUiEmpty('No sales execs match', 'Try another name.', [], 'fa-solid fa-users', 'no-results')
            : sdUiEmpty('No sales execs yet', 'Sales execs show here once their dealership has approved them.', [], 'fa-solid fa-users'));
    }
    $table = [];
    foreach (array_slice($rows, ($page - 1) * SD_AN_ADMIN_PER_PAGE, SD_AN_ADMIN_PER_PAGE) as $r) {
        $table[] = ['exec' => sdAnName((string) $r['name'], (string) $r['dealer'], SD_AN_ADMIN . '-exec?' . http_build_query(['id' => (int) $r['id'], 'range' => $range]),
                        $r['state'] === 'verified' ? '' : sdUiPill('suspended')),
                    'time' => ['html' => sdUiE(sdAnFirstContact($r['mins']))]] + $r;
    }
    return $html . sdAnTable(['exec' => ['Sales exec', false], 'cars' => ['Live cars', true], 'views' => ['Car views', true], 'leads' => ['Enquiries', true], 'sold' => ['Sold', true], 'time' => ['First contact', true]], $table)
        . sdUiPager($page, $pages, static fn(int $p): string => sdAnUrl($path, $keep, ['range' => $range, 'page' => $p]))
        . '<p class="ui-field__help an-how">Car views are on the cars each exec listed. Enquiries and sales are the ones assigned to them.</p>';
}

/** One exec: the report on their own Analytics page. Null when this admin may not see them. */
function sdAnAdminExecPage(array $a, array $get): ?string
{
    $get = sdAnQuery($get);
    $id  = (int) ($get['id'] ?? 0);
    [$w, $args] = sdAnAdminDealerSql($a);
    $x = $id > 0 ? (sdAnRows("SELECT se.id, se.user_id, se.dealer_id, se.job_title, d.company_name AS dealer, TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS name
                              FROM sales_executives se JOIN dealers d ON d.id = se.dealer_id LEFT JOIN profiles p ON p.user_id = se.user_id
                              WHERE se.id = ? AND se.verification_status IN ('verified', 'suspended') AND {$w}", [$id, ...$args])[0] ?? null) : null;
    if (!$x) {
        return null;
    }
    $range = sdAnPeriodKey($get['range'] ?? null);
    $scope = sdAnScopeExec(sdAnExec($x, (int) $x['user_id']));
    $r     = sdAnReport($scope, $range);
    $mins  = sdAnFirstContactMins($scope, $r['period']);
    return sdUiPageHeader((string) $x['name'], implode(' · ', array_filter([(string) $x['job_title'], (string) $x['dealer']])),
            sdUiButton('Dealership’s analytics', SD_AN_ADMIN . '-dealer?' . http_build_query(['id' => (int) $x['dealer_id'], 'range' => $range]), 'secondary', 'fa-solid fa-chart-column'),
            sdAnUrl(SD_AN_ADMIN . '-execs', ['range' => $range]), 'Sales execs')
        . sdAnReportHtml($r, ['path' => SD_AN_ADMIN . '-exec', 'params' => ['id' => (string) $id], 'measure' => $get['show'] ?? '', 'value' => true,
            'after' => sdAnBrokersSection($scope, $r['period'], 'Where the enquiries come from', SD_AN_ADMIN . '-broker')
                . sdAnPipelineHtml($scope, $r['period'], $mins !== null ? 'First contact after ' . sdAnFirstContact($mins) . ' on average.' : '')]);
}

// ── Brokers ──────────────────────────────────────────────────

/** The viewer, for includes/analytics_brokers.php. */
function sdAnAdminWho(array $a, string $range): array
{
    return ['role' => 'admin', 'dealer' => 0, 'exec' => null, 'base' => SD_AN_ADMIN, 'list' => SD_AN_ADMIN . '-brokers', 'one' => SD_AN_ADMIN . '-broker',
            'head' => sdAnAdminHead($a, 'brokers', $range), 'mine' => $a['super'] ? null : $a['scope'], 'can_place' => false];
}

// ── Overview ─────────────────────────────────────────────────

/** Superadmins: who joined and what came in, in the period, in the period before, and since the start. */
function sdAnBusiness(array $period): array
{
    $count = [];
    $w     = sdNotPrivateDealerSql('d');
    $src   = [
        'brokers' => ['New brokers', "SELECT COUNT(*) FROM users WHERE role = 'broker' AND status <> 'pending'", 'created_at'],
        'dealers' => ['New dealerships', "SELECT COUNT(*) FROM dealers d WHERE {$w}", 'd.created_at'],
        'execs'   => ['New sales execs', "SELECT COUNT(*) FROM users WHERE role = 'sales_exec' AND status <> 'pending'", 'created_at'],
    ];
    if (sdSchemaHasTables('buyer_accounts')) {
        $src['buyers'] = ['New buyer accounts', 'SELECT COUNT(*) FROM buyer_accounts WHERE 1 = 1', 'created_at'];
    }
    if (sdSchemaHasTables('private_listings')) {
        $src['private'] = ['Private sellers’ cars', 'SELECT COUNT(*) FROM private_listings WHERE 1 = 1', 'created_at'];
    }
    $money = [
        'commission' => ['Commission on sales', "SELECT COALESCE(SUM(gross_amount), 0) FROM commissions WHERE status <> 'failed'", 'created_at'],
        'fee'        => ['SalesDesk’s fee on it', "SELECT COALESCE(SUM(platform_fee), 0) FROM commissions WHERE status <> 'failed'", 'created_at'],
    ];
    if (sdSchemaHas('billing_events')) {
        $money['plans'] = ['Monthly plans paid by card', "SELECT COALESCE(SUM(amount_gross_cents), 0) / 100 FROM billing_events WHERE payment_status = 'COMPLETE' AND outcome IN ('activated', 'renewed', 'first payment')", 'created_at'];
    }
    if (sdSchemaHasTables('business_invoices')) {
        $money['invoices'] = ['Plan invoices paid', "SELECT COALESCE(SUM(amount_cents), 0) / 100 FROM business_invoices WHERE status = 'paid'", 'paid_at'];
    }
    if (sdSchemaHasTables('credit_topups')) {
        $money['credit'] = ['Listing credit bought', "SELECT COALESCE(SUM(amount_cents), 0) / 100 FROM credit_topups WHERE status = 'paid'", 'paid_at'];
        if (sdSchemaHas('credit_topups', 'fee_cents')) {
            $money['topup_fee'] = ['Top-up fees on it', "SELECT COALESCE(SUM(fee_cents), 0) / 100 FROM credit_topups WHERE status = 'paid'", 'paid_at'];
        }
    }
    if (sdSchemaHas('push_periods', 'fee_cents')) {
        $money['listing_fee'] = ['SalesDesk’s fee on paid listings', 'SELECT COALESCE(SUM(fee_cents), 0) / 100 FROM push_periods WHERE 1 = 1', 'period_start'];
    }
    $one = static fn(string $sql, array $args = []): float => (float) (array_values(sdAnRows($sql, $args)[0])[0] ?? 0);
    $out = [];
    foreach (['people' => $src, 'money' => $money] as $part => $list) {
        foreach ($list as $k => [$label, $sql, $col]) {
            $in = static fn(string $from, string $to): float => $one("{$sql} AND {$col} >= ? AND {$col} < ?", [$from, sdAnShift($to, 1)]);
            $out[$part][$k] = ['label' => $label, 'now' => $in($period['from'], $period['to']), 'prev' => $period['prev'] ? $in(...$period['prev']) : null, 'all' => $one($sql)];
        }
    }
    if (($out['money']['listing_fee']['all'] ?? 1) == 0) {
        unset($out['money']['listing_fee']);   // none since the Dec 2026 prices: brokers keep the whole listing fee
    }
    return $out;
}

function sdAnBusinessHtml(array $period, array $biz): string
{
    $html = '';
    foreach (['people' => ['Who joined', 'What'], 'money' => ['Money', 'What']] as $part => [$title, $first]) {
        $fmt  = $part === 'money' ? static fn(float $n): string => formatZAR($n) : static fn(float $n): string => sdAnNum($n);
        $cols = ['what' => [$first, false], 'now' => [$period['key'] === 'all' ? 'All time' : 'This period', true]]
            + ($period['prev'] ? ['prev' => ['Period before', true], 'all' => ['All time', true]] : []);
        $rows = [];
        foreach ($biz[$part] as $r) {
            $rows[] = ['what' => $r['label'], 'now' => ['html' => '<strong>' . sdUiE($fmt((float) ($period['prev'] ? $r['now'] : $r['all']))) . '</strong>'],
                       'prev' => ['html' => sdUiE($fmt((float) $r['prev']))], 'all' => ['html' => sdUiE($fmt((float) $r['all']))]];
        }
        $html .= '<section class="an-block"><h2 class="ui-section-title">' . $title . '</h2>' . sdAnTable($cols, $rows)
            . ($part === 'money' ? '<p class="ui-field__help">Commission counts on the day the sale was recorded, plans and credit on the day they were paid. Listing credit goes to brokers when it’s used, including the credit in dealerships’ plans, so it isn’t SalesDesk’s income.</p>' : '')
            . '</section>';
    }
    return $html;
}

/** Superadmins: each dealer group's dealerships together, best first. */
function sdAnGroupsHtml(array $dealers, array $period): string
{
    $g = [];
    foreach ($dealers as $d) {
        $k = (string) $d['group'];
        $g[$k] ??= ['name' => sdDirGroupName($k), 'online' => 0, 'total' => 0, 'cars' => 0] + SD_AN_NO_FIGURES;
        $g[$k]['total']++;
        $g[$k]['online'] += (int) $d['live'];
        foreach (['cars', 'shown', 'views', 'taps', 'leads', 'sold'] as $c) {
            $g[$k][$c] += (int) $d[$c];
        }
    }
    if (count($g) < 2) {
        return '';
    }
    $rows = [];
    foreach ($g as $k => $r) {
        $rows[] = $r + ['key' => $k];
    }
    sdAnSortRows($rows, 'leads');
    foreach ($rows as &$r) {
        $r['group'] = sdAnName($r['name'], $r['online'] . ' of ' . sdAnCount($r['total'], 'dealership', 'dealerships') . ' online',
            SD_AN_ADMIN . '-dealers?' . http_build_query(['group' => $r['key'], 'range' => $period['key']]));
    }
    unset($r);
    return '<section class="an-block"><h2 class="ui-section-title">Dealer groups</h2>'
        . sdAnTable(['group' => ['Group', false], 'cars' => ['Cars for sale', true]] + SD_AN_COLS, $rows) . '</section>';
}

function sdAnAdminOverview(array $a, array $get): string
{
    $get   = sdAnQuery($get);
    $range = sdAnPeriodKey($get['range'] ?? null);
    $head  = sdAnAdminHead($a, 'overview', $range);
    if (!$a['super'] && !sdAnRows('SELECT 1 FROM dealer_managers WHERE admin_user_id = ? LIMIT 1', [$a['id']])) {
        return $head . sdUiEmpty('No dealerships yet', 'A superadmin gives you the dealerships you look after. Their figures show here together.',
            [['See all brokers', SD_AN_ADMIN . '-brokers?view=all']], 'fa-solid fa-chart-column');
    }
    $scope = $a['scope'];
    // Before 0078 the overview has no visits; the key changes with it, so the first visits show at once.
    $r     = sdAnAdminCache($a, 'report_' . $range . ($scope['v'] ? '_v' : ''), static fn(): array => sdAnReport($scope, $range));
    $p     = $r['period'];
    $deal  = sdAnAdminDealers($a, $p);
    $extra = sdAnAdminCache($a, 'extra_' . $range, static fn(): array => [
        'interest' => sdAnInterest($scope, $p),
        'brokers'  => sdAnBrokersSection($scope, $p, 'Brokers doing best', SD_AN_ADMIN . '-broker', sdUiButton('See all brokers', SD_AN_ADMIN . '-brokers?' . http_build_query(['view' => $a['super'] ? null : 'all', 'range' => $range]), 'secondary', 'fa-solid fa-handshake')),
        'pipeline' => sdAnPipelineHtml($scope, $p, ($m = sdAnFirstContactMins($scope, $p)) !== null ? 'First contact after ' . sdAnFirstContact($m) . ' on average.' : ''),
        'business' => $a['super'] ? sdAnBusiness($p) : [],
    ]);
    $top = $deal;
    sdAnSortRows($top, 'leads');
    $table = [];
    foreach (array_slice($top, 0, 10) as $d) {
        if ($d['shown'] + $d['views'] + $d['leads'] + $d['sold'] > 0) {
            $table[] = ['dealer' => sdAnDealerCell($d, $range)] + $d;
        }
    }
    $dealers = '<section class="an-block"><h2 class="ui-section-title">Dealerships doing best</h2>'
        . ($table ? sdAnTable(['dealer' => ['Dealership', false]] + SD_AN_COLS, $table) : '<p class="an-none">No activity in this period yet.</p>')
        . '<p class="an-block__foot">' . sdUiButton('See all dealerships', SD_AN_ADMIN . '-dealers?range=' . $range, 'secondary', 'fa-solid fa-building') . '</p></section>';

    return $head . sdAnReportHtml($r, ['path' => SD_AN_ADMIN, 'measure' => $get['show'] ?? '', 'value' => true, 'interest' => $extra['interest'],
        'visits' => $a['super'] ? 'Each person counts once a day' : 'Once a day for each dealership',
        'after'  => ($a['super'] ? sdAnBusinessHtml($p, $extra['business']) : '') . $dealers . ($a['super'] ? sdAnGroupsHtml($deal, $p) : '') . $extra['brokers'] . $extra['pipeline']])
        . ($a['super'] ? '<p class="ui-field__help">Figures are up to ' . intdiv(SD_AN_ADMIN_TTL, 60) . ' minutes old. Private sellers’ cars aren’t in the traffic or enquiries.</p>' : '');
}
