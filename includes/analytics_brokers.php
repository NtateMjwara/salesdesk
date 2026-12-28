<?php
/**
 * SalesDesk — brokers' analytics in the dealer and exec portal (0074; Sfiso, 27 Dec 2026: dealerships and execs see all
 * of any broker's analytics, so they can decide whose desk to place their cars on). Never earnings, never buyers.
 *
 *   sdAnBrokersPage()  the Brokers list: Carrying your cars / All brokers, best first, any period
 *   sdAnBrokerPage()   one broker: the whole desk, or your cars on it
 *
 * $who: ['role' => 'dealer'|'exec', 'dealer' => dealer id, 'exec' => sdAnExec() or null, 'base' => '/app/dealer', 'can_place' => bool]
 * Admins (includes/analytics_admin.php) see the same: role 'admin', 'list' and 'one' (the two addresses), 'head' (their page
 * header), 'mine' => sdAnScopePortfolio(), or null for a superadmin, who sees whole desks only.
 */

declare(strict_types=1);

require_once __DIR__ . '/analytics_ui.php';
require_once __DIR__ . '/tiers.php';
require_once __DIR__ . '/vehicle_taxonomy.php';
require_once __DIR__ . '/pushes.php';

const SD_AN_BROKERS_PER_PAGE = 48;

/** Sort choices of the All brokers list. */
const SD_AN_BROKER_SORTS = ['leads' => 'Most enquiries', 'visits' => 'Most visits', 'views' => 'Most car views', 'sold' => 'Most sold'];

/** The viewer's own cars, as a scope. */
function sdAnWhoseScope(array $who): array
{
    return $who['mine'] ?? ($who['exec'] ? sdAnScopeExec($who['exec']) : sdAnScopeDealer($who['dealer']));
}

/** "your cars", or "your dealerships' cars" for an admin. */
function sdAnYours(array $who): string
{
    return $who['role'] === 'admin' ? 'your dealerships’ cars' : 'your cars';
}

/** Desks carrying the viewer's live cars now: desk id => [cars, since]. */
function sdAnCarrying(array $who): array
{
    if ($who['role'] === 'admin' && !$who['mine']) {
        return [];   // a superadmin: every car, so none are "theirs"
    }
    $own   = $who['exec'] ? ' AND c.uploaded_by_exec_id = ' . (int) $who['exec']['id'] : '';
    $where = $who['role'] === 'admin' ? 'c.dealer_id IN (SELECT dm.dealer_id FROM dealer_managers dm WHERE dm.admin_user_id = ?)' : 'c.dealer_id = ?';
    $out  = [];
    foreach (sdAnRows("SELECT bi.salesdesk_id AS id, COUNT(*) AS cars, MIN(bi.added_at) AS since FROM broker_inventory bi
                       JOIN cars c ON c.id = bi.car_id AND {$where} AND c.status = 'active'{$own}
                       JOIN salesdesks sd ON sd.id = bi.salesdesk_id AND sd.is_active = 1 GROUP BY bi.salesdesk_id", [$who['role'] === 'admin' ? $who['mine']['t'][1][0] : $who['dealer']]) as $r) {
        $out[(int) $r['id']] = ['cars' => (int) $r['cars'], 'since' => (string) $r['since']];
    }
    return $out;
}

/** Tier per broker (user id => tier) once tiers are live; empty before. */
function sdAnTiers(array $userIds): array
{
    $ids = array_filter(array_map('intval', $userIds));
    if (!$ids || !sdNewPricingLive() || !sdTiersReady()) {
        return [];
    }
    return array_column(sdAnRows("SELECT user_id, tier FROM broker_tiers WHERE user_id IN (" . implode(',', $ids) . ")", []), 'tier', 'user_id');
}

function sdAnFollowers(array $userIds): array
{
    try {
        return $userIds ? sdTierFollowerCounts($userIds) : [];
    } catch (Throwable $e) {
        error_log('[SalesDesk analytics] followers: ' . $e->getMessage());
        return [];
    }
}

/** A broker's name cell: desk (linked to their analytics), tier, broker, place, followers. */
function sdAnBrokerCell(array $d, array $who, string $range, array $tiers, array $followers, array $extra = []): array
{
    $uid = (int) $d['user_id'];
    $fol = (int) ($followers[$uid] ?? 0);
    return sdAnName((string) $d['name'], implode(' · ', array_filter(array_merge([(string) $d['broker'], (string) ($d['province'] ?? '')], $extra,
            [$fol ? sdAnNum($fol) . ' verified social followers' : '']))),
        !empty($d['live']) ? ($who['one'] ?? $who['base'] . '/broker') . '?' . http_build_query(['desk' => (int) $d['id'], 'range' => $range]) : null,
        $tiers || sdNewPricingLive() ? sdTierBadgeHtml((string) ($tiers[$uid] ?? 'bronze')) : '');
}

/** The Brokers list. */
function sdAnBrokersPage(array $who, array $get): string
{
    $get   = sdAnQuery($get);
    $path  = $who['list'] ?? $who['base'] . '/brokers';
    $range = sdAnPeriodKey($get['range'] ?? null, $who['role'] === 'admin' ? '30' : '90');
    $super = $who['role'] === 'admin' && !$who['mine'];
    $view  = $super || ($get['view'] ?? '') === 'all' ? 'all' : 'mine';
    $cars  = sdAnCarrying($who);
    $views = ['mine' => ['label' => 'Carrying ' . sdAnYours($who), 'href' => sdAnUrl($path, ['range' => $range]), 'count' => count($cars)],
              'all'  => ['label' => 'All brokers', 'href' => sdAnUrl($path, ['view' => 'all', 'range' => $range])]];
    $html  = ($who['head'] ?? sdUiPageHeader('*Brokers*', 'See how each broker’s desk performs before you place cars on it'))
           . ($super ? '' : sdUiSegmented($views, $view, 'Which brokers'));

    if ($view === 'mine') {
        $html .= sdAnPeriodTabs($range, $path, []);
        $scope  = sdAnWhoseScope($who);
        $period = sdAnPeriod($range, $range === 'all' ? sdAnFirstDay($scope) : null);
        $rows   = sdAnBrokersOn($scope, $period);
        unset($rows[0]);
        foreach (sdAnDeskNames(array_keys(array_diff_key($cars, $rows))) as $id => $d) {   // carrying, nothing yet
            $rows[$id] = ['shown' => 0, 'views' => 0, 'taps' => 0, 'leads' => 0, 'sold' => 0] + $d;
        }
        $rows = array_filter($rows, static fn(array $r): bool => isset($r['user_id']));
        if (!$rows) {
            return $html . sdUiEmpty('No brokers carry ' . sdAnYours($who) . ' yet', $who['role'] === 'admin' ? 'Brokers add cars from the marketplace, and dealerships can place cars on their desks.' : 'Look at how brokers’ desks perform and place your cars on the ones that suit them. Brokers also add cars from the marketplace themselves.',
                [['See all brokers', $views['all']['href']]], 'fa-solid fa-handshake');
        }
        $uids  = array_column($rows, 'user_id');
        $tiers = sdAnTiers($uids);
        $fol   = sdAnFollowers($uids);
        $table = [];
        foreach ($rows as $id => $r) {
            $on      = $cars[$id] ?? null;
            $table[] = ['broker' => sdAnBrokerCell($r, $who, $range, $tiers, $fol, [$on ? 'Since ' . date('j M Y', strtotime($on['since'])) : 'None of ' . sdAnYours($who) . ' now']),
                        'cars' => $on['cars'] ?? 0] + $r;
        }
        return $html . sdAnTable(['broker' => ['Broker', false], 'cars' => [$who['role'] === 'admin' ? 'Dealerships’ cars' : 'Your cars', true]] + SD_AN_COLS, $table)
            . '<p class="ui-field__help an-how">Figures are for ' . sdAnYours($who) . ' only. Open a broker to see their whole desk.</p>';
    }

    // All brokers
    $q    = trim(mb_substr($get['q'] ?? '', 0, 60));
    $prov = in_array($get['province'] ?? '', SD_TAX_PROVINCES, true) ? (string) $get['province'] : '';
    $sort = isset(SD_AN_BROKER_SORTS[$get['sort'] ?? '']) ? (string) $get['sort'] : '';
    $live = sdNewPricingLive() && sdTiersReady();
    $tier = $live && isset(SD_TIERS[$get['tier'] ?? '']) ? (string) $get['tier'] : '';
    $w    = ['sd.is_active = 1', "u.status = 'active'"];
    $args = [];
    if ($q !== '') {
        $w[] = "(sd.display_name LIKE ? OR CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, '')) LIKE ?)";
        $like = '%' . addcslashes($q, '%_\\') . '%';
        array_push($args, $like, $like);
    }
    if ($prov !== '') {
        $w[]    = 'a.province = ?';
        $args[] = $prov;
    }
    $rows = sdAnRows("SELECT sd.id, sd.display_name AS name, sd.slug, sd.user_id, 1 AS live, a.province,
                             TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS broker
                      FROM salesdesks sd JOIN users u ON u.id = sd.user_id
                      LEFT JOIN profiles p ON p.user_id = sd.user_id LEFT JOIN addresses a ON a.id = p.address_id
                      WHERE " . implode(' AND ', $w), $args);
    $tiers = sdAnTiers(array_column($rows, 'user_id'));
    if ($tier !== '') {
        $rows = array_filter($rows, static fn(array $r): bool => ($tiers[(int) $r['user_id']] ?? 'bronze') === $tier);
    }
    $stats = sdAnAllDesks($range);
    $none  = ['visits' => 0, 'views' => 0, 'leads' => 0, 'sold' => 0];
    $rows  = array_map(static fn(array $r): array => $r + ($stats[(int) $r['id']] ?? []) + $none, $rows);
    $by    = array_values(array_unique([$sort ?: 'leads', 'leads', 'visits', 'views', 'sold']));
    usort($rows, static function (array $a, array $b) use ($by): int {
        foreach ($by as $k) {
            if ($a[$k] !== $b[$k]) {
                return $b[$k] <=> $a[$k];
            }
        }
        return strcasecmp((string) $a['name'], (string) $b['name']);
    });
    $total = count($rows);
    $pages = max(1, (int) ceil($total / SD_AN_BROKERS_PER_PAGE));
    $page  = min($pages, max(1, (int) ($get['page'] ?? 1)));
    $rows  = array_slice($rows, ($page - 1) * SD_AN_BROKERS_PER_PAGE, SD_AN_BROKERS_PER_PAGE);
    $keep  = ['view' => $super ? '' : 'all', 'q' => $q, 'province' => $prov, 'tier' => $tier, 'sort' => $sort];

    $html .= sdAnPeriodTabs($range, $path, $keep) . sdUiFilterBar([
        'action' => $path, 'params' => $keep + ['range' => $range], 'keep' => ['view', 'range'],
        'search' => ['name' => 'q', 'placeholder' => 'Search desks or brokers'],
        'fields' => array_merge([['name' => 'province', 'label' => 'Province', 'options' => ['' => 'Anywhere'] + array_combine(SD_TAX_PROVINCES, SD_TAX_PROVINCES)]],
            $live ? [['name' => 'tier', 'label' => 'Tier', 'options' => ['' => 'Any'] + array_map(static fn(array $t): string => $t['label'], SD_TIERS)]] : [],
            [['name' => 'sort', 'label' => 'Sort by', 'options' => ['' => SD_AN_BROKER_SORTS['leads']] + array_diff_key(SD_AN_BROKER_SORTS, ['leads' => 1])]]),
        'count' => $total, 'noun' => ['broker', 'brokers'],
    ]);
    if (!$rows) {
        return $html . sdUiEmpty('No brokers match', 'Try fewer filters or another name.', [], 'fa-solid fa-handshake', 'no-results');
    }
    $onDesk = array_column(sdAnRows("SELECT bi.salesdesk_id AS id, COUNT(*) AS n FROM broker_inventory bi JOIN cars c ON c.id = bi.car_id AND c.status = 'active'
                                     WHERE bi.salesdesk_id IN (" . implode(',', array_map(static fn(array $r): int => (int) $r['id'], $rows)) . ") GROUP BY bi.salesdesk_id", []), 'n', 'id');
    $fol   = sdAnFollowers(array_column($rows, 'user_id'));
    $table = [];
    foreach ($rows as $r) {
        $n       = $cars[(int) $r['id']]['cars'] ?? 0;
        $table[] = ['broker' => sdAnBrokerCell($r, $who, $range, $tiers, $fol, [$n ? 'Carries ' . sdAnCount($n, 'car', 'cars') . ($who['role'] === 'admin' ? ' of your dealerships’' : ' of yours') : '']), 'cars' => (int) ($onDesk[$r['id']] ?? 0)] + $r;
    }
    return $html . sdAnTable(['broker' => ['Broker', false], 'cars' => ['Cars on desk', true], 'visits' => ['Visits', true], 'views' => ['Car views', true],
                              'leads' => ['Enquiries', true], 'sold' => ['Sold', true]], $table)
        . sdUiPager($page, $pages, static fn(int $p): string => sdAnUrl($path, $keep, ['range' => $range, 'page' => $p]))
        . '<p class="ui-field__help an-how">Figures are for each broker’s whole desk, every dealership’s cars together.</p>';
}

/** One broker's analytics, for a dealership or an exec. Null when there's no such active desk. */
function sdAnBrokerPage(array $who, array $get): ?string
{
    $get  = sdAnQuery($get);
    $desk = sdAnDesk((int) ($get['desk'] ?? 0));
    if (!$desk) {
        return null;
    }
    $id    = (int) $desk['id'];
    $uid   = (int) $desk['user_id'];
    $path  = $who['one'] ?? $who['base'] . '/broker';
    $range = sdAnPeriodKey($get['range'] ?? null, $who['role'] === 'admin' ? '30' : '90');
    $super = $who['role'] === 'admin' && !$who['mine'];
    $mine  = !$super && ($get['cars'] ?? '') === 'mine';
    $n     = sdAnCarrying($who)[$id]['cars'] ?? 0;

    $place = $who['can_place'] && sdPushLaunched() && sdPushBrokerReceives($uid)
        ? sdUiButton('Place cars on this desk', $who['base'] . '/push?' . http_build_query(['step' => 'cars', 'desks' => [$id]]), 'primary', 'fa-solid fa-paper-plane') : '';
    $sub   = implode(' · ', array_filter([(string) $desk['broker'], implode(', ', array_filter([(string) $desk['city'], (string) $desk['province']]))]));
    $html  = sdUiPageHeader((string) $desk['name'], $sub, $place, sdAnUrl($who['list'] ?? $who['base'] . '/brokers', ['view' => $n ? '' : 'all', 'range' => $range]), 'Brokers');

    $facts = [];
    if (sdNewPricingLive() && sdTiersReady()) {
        $facts[] = sdTierBadgeHtml((string) (sdAnTiers([$uid])[$uid] ?? 'bronze'));
    }
    $facts[] = '<span>' . sdUiE(sdAnCount((int) $desk['cars'], 'car', 'cars')) . ' on the desk' . ($n ? ', ' . sdAnNum($n) . ($who['role'] === 'admin' ? ' of them your dealerships’' : ' of them yours') : '') . '</span>';
    if (sdDeskVisitsReady()) {
        $u       = sdDeskVisitorCounts([$uid])[$uid] ?? 0;
        $facts[] = '<span>' . sdUiE(sdAnCount($u, 'different person', 'different people')) . ' in the last ' . SD_DESK_VISIT_WINDOW_DAYS . ' days</span>';
    }
    if ($f = (int) (sdAnFollowers([$uid])[$uid] ?? 0)) {
        $facts[] = '<span>' . sdAnNum($f) . ' verified social followers</span>';
    }
    $html .= '<div class="an-broker">' . implode('', $facts) . '<a href="/' . rawurlencode((string) $desk['slug']) . '/" target="_blank" rel="noopener">Open the desk</a></div>';

    $keep  = ['desk' => (string) $id, 'cars' => $mine ? 'mine' : ''];
    $html .= $super ? '' : sdUiSegmented(['all' => ['label' => 'Whole desk', 'href' => sdAnUrl($path, ['desk' => $id, 'range' => $range])],
                            'mine' => ['label' => ucfirst(sdAnYours($who)) . ' on it', 'href' => sdAnUrl($path, ['desk' => $id, 'cars' => 'mine', 'range' => $range])]], $mine ? 'mine' : 'all', 'Which cars');
    $scope = $mine ? sdAnScopeDesk($id, null, null, sdAnWhoseScope($who)) : sdAnScopeDesk($id);
    $r     = sdAnReport($scope, $range);
    return $html . sdAnReportHtml($r, ['path' => $path, 'params' => $keep, 'measure' => $get['show'] ?? '', 'interest' => $mine ? [] : sdAnInterest($scope, $r['period']),
        'after' => $super ? sdAnDealersSection($scope, $r['period'], 'Dealerships on this desk') : '']);
}
