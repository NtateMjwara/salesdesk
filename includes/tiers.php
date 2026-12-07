<?php
/**
 * SalesDesk — Broker tiers: Bronze, Silver, Gold (new pricing, phase 3, 0053).
 * Spec: docs/decisions/pricing-model.md §Qualifying for Silver and Gold, §Re-checks and demotion.
 *
 * A broker qualifies for Silver or Gold by meeting ANY one route (numbers in Admin → Plans → New pricing):
 *   - verified followers, all platforms combined (includes/reach.php: accounts a superadmin has checked);
 *   - unique desk visitors over the last 90 days (includes/desk_visits.php);
 *   - leads through their desk over the last 90 days (from phase 4: only leads the buyer confirmed by email).
 *
 * Rules (Sfiso, 7 Dec 2026):
 *   - Promotion: the night a broker qualifies (nightly job).
 *   - Visitors and leads take precedence over followers. A broker promoted on followers alone has 90 days
 *     (followers_audit_at) to show that tier's visitors or leads. If they don't, they move straight down to the tier
 *     their visitors and leads support, and followers no longer promote them (followers_off) unless a superadmin
 *     turns them back on.
 *   - Monthly check on the 1st: a broker whose visitors and leads don't support their tier misses the check; after two
 *     misses in a row they move down to the tier their numbers support (one month's grace). A broker inside their
 *     90 follower days passes.
 *   - A superadmin can set a broker's tier by hand, with a reason, and optionally hold it until a date (no automatic
 *     change until then).
 *
 * Until the new pricing is live the tiers are worked out the same way every night but only superadmins see them
 * (Admin → Broker tiers): brokers aren't told and their plan doesn't change. Once live, a tier change moves the broker
 * onto that tier's plan (broker_bronze / broker_silver / broker_gold, a free plan) and tells them.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/entitlements.php';
require_once __DIR__ . '/pricing_model.php';
require_once __DIR__ . '/desk_visits.php';
require_once __DIR__ . '/lead_confirm.php';   // 0054: verified leads

const SD_TIERS = [
    'bronze' => ['label' => 'Bronze', 'rank' => 0, 'tone' => 'grey',  'plan' => 'broker_bronze'],
    'silver' => ['label' => 'Silver', 'rank' => 1, 'tone' => 'blue',  'plan' => 'broker_silver'],
    'gold'   => ['label' => 'Gold',   'rank' => 2, 'tone' => 'amber', 'plan' => 'broker_gold'],
];
const SD_TIER_WINDOW_DAYS         = 90;   // visitors and leads are counted over this window
const SD_TIER_FOLLOWER_AUDIT_DAYS = 90;   // a follower promotion must be backed by visitors or leads within this
const SD_TIER_MISSES_TO_DEMOTE    = 2;    // monthly checks missed in a row
const SD_TIER_ROUTE_LABELS = [
    'followers' => 'verified followers',
    'visitors'  => 'unique desk visitors',
    'leads'     => 'leads',
    'admin'     => 'a SalesDesk decision',
];

function sdTiersReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdDeskVisitsReady() && sdNewPricingReady();
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

function sdTierRank(string $tier): int
{
    return SD_TIERS[$tier]['rank'] ?? 0;
}

function sdTierLabel(string $tier): string
{
    return SD_TIERS[$tier]['label'] ?? 'Bronze';
}

/** Tier pill (design system pill, no new badge style). */
function sdTierBadgeHtml(string $tier): string
{
    if (!isset(SD_TIERS[$tier])) {
        return '';
    }
    require_once __DIR__ . '/ui.php';
    return sdUiPill('tier_' . $tier, SD_TIERS[$tier]['label'], SD_TIERS[$tier]['tone']);
}

/**
 * The highest tier a broker's numbers reach, and the route. Visitors and leads are preferred as the route when they
 * reach the same tier as followers. $useFollowers false = visitors and leads only.
 *
 * @param array{followers:int, visitors_90:int, leads_90:int} $n
 * @return array{0:string, 1:?string}  [tier, route]
 */
function sdTierFor(array $n, bool $useFollowers = true, ?array $thresholds = null): array
{
    $t = $thresholds ?? sdTierThresholds();
    foreach (['gold', 'silver'] as $tier) {
        if ((int) $n['leads_90'] >= $t[$tier]['leads']) {
            return [$tier, 'leads'];
        }
        if ((int) $n['visitors_90'] >= $t[$tier]['visitors']) {
            return [$tier, 'visitors'];
        }
        if ($useFollowers && (int) $n['followers'] >= $t[$tier]['followers']) {
            return [$tier, 'followers'];
        }
    }
    return ['bronze', null];
}

// ── Numbers ──────────────────────────────────────────────────

/** Verified followers per broker (accounts a superadmin has checked). @return array<int,int> */
function sdTierFollowerCounts(?array $userIds = null): array
{
    require_once __DIR__ . '/reach.php';
    if (!sdReachReady()) {
        return [];
    }
    return sdTierGroupedCount("SELECT user_id, COALESCE(SUM(followers_verified), 0) FROM broker_social_accounts
                               WHERE followers_verified IS NOT NULL AND status <> 'rejected'", 'user_id', $userIds);
}

/**
 * Verified leads through each broker's desk over the last 90 days (0054, includes/lead_confirm.php): the buyer
 * confirmed their email, the lead isn't linked to the broker's own phone, email or device, and each buyer (email
 * inbox) counts once. Before 0054 has run: every desk lead. @return array<int,int>
 */
function sdTierLeadCounts(?array $userIds = null): array
{
    if (!sdLeadConfirmReady()) {
        return sdTierGroupedCount("SELECT sd.user_id, COUNT(*) FROM leads l JOIN salesdesks sd ON sd.id = l.salesdesk_id
                                   WHERE l.created_at >= NOW() - INTERVAL " . SD_TIER_WINDOW_DAYS . " DAY", 'sd.user_id', $userIds);
    }
    return sdTierGroupedCount("SELECT sd.user_id, COUNT(DISTINCT " . sdLeadEmailKeySql('l.buyer_email') . ")
                               FROM leads l JOIN salesdesks sd ON sd.id = l.salesdesk_id
                               WHERE l.created_at >= NOW() - INTERVAL " . SD_TIER_WINDOW_DAYS . " DAY
                                 AND l.buyer_confirmed_at IS NOT NULL AND l.broker_own IS NULL AND l.buyer_email IS NOT NULL",
                              'sd.user_id', $userIds);
}

/** Run "SELECT key, n ... WHERE ..." grouped by $col, optionally for some users only. @return array<int,int> */
function sdTierGroupedCount(string $sql, string $col, ?array $userIds): array
{
    $args = [];
    if ($userIds !== null) {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (!$userIds) {
            return [];
        }
        $sql .= " AND {$col} IN (" . implode(',', array_fill(0, count($userIds), '?')) . ')';
        $args = $userIds;
    }
    $st = Database::getInstance()->prepare($sql . " GROUP BY {$col}");
    $st->execute($args);
    return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** Live numbers for one broker (what tonight's run would see). @return array{followers:int, visitors_90:int, leads_90:int} */
function sdTierNumbers(int $userId): array
{
    if (!sdTiersReady()) {
        return ['followers' => 0, 'visitors_90' => 0, 'leads_90' => 0];
    }
    return [
        'followers'   => sdTierFollowerCounts([$userId])[$userId] ?? 0,
        'visitors_90' => sdDeskVisitorCounts([$userId])[$userId] ?? 0,
        'leads_90'    => sdTierLeadCounts([$userId])[$userId] ?? 0,
    ];
}

/** The stored row (null before the first nightly run). */
function sdTierRow(int $userId): ?array
{
    if (!sdTiersReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM broker_tiers WHERE user_id = ?");
    $st->execute([$userId]);
    return $st->fetch() ?: null;
}

/** A broker's tier ('bronze' until the first nightly run). */
function sdTierOf(int $userId): string
{
    return (string) (sdTierRow($userId)['tier'] ?? 'bronze');
}

/** A blank row for a broker seen for the first time. */
function sdTierBlankRow(int $userId, string $today): array
{
    return ['user_id' => $userId, 'tier' => 'bronze', 'route' => null, 'tier_since' => null, 'followers_audit_at' => null,
            'followers_off' => 0, 'missed_checks' => 0, 'last_monthly_check' => $today, 'hold_until' => null,
            'hold_reason' => null, 'held_by' => null];
}

// ── The rules ────────────────────────────────────────────────

/**
 * Apply the rules to one broker's row and numbers. Pure: no database, no side effects (tested on its own).
 *
 * @param array  $row  broker_tiers row (or sdTierBlankRow())
 * @param array  $n    ['followers', 'visitors_90', 'leads_90']
 * @param string $now  'Y-m-d H:i:s'
 * @return array{row: array, events: list<array{type:string, from:string, to:string, why:string}>}
 */
function sdTierEvaluate(array $row, array $n, string $now, ?array $thresholds = null): array
{
    $events = [];
    $today  = substr($now, 0, 10);
    $cur    = (string) $row['tier'];
    $row['followers']   = (int) $n['followers'];
    $row['visitors_90'] = (int) $n['visitors_90'];
    $row['leads_90']    = (int) $n['leads_90'];

    // Held by a superadmin: no automatic change until the hold ends.
    if (!empty($row['hold_until']) && $row['hold_until'] >= $today) {
        return ['row' => $row, 'events' => []];
    }
    if (!empty($row['hold_until'])) {   // the hold has ended: checks start again from here
        $row['hold_until'] = null;
        $row['missed_checks'] = 0;
        $row['last_monthly_check'] = $today;
        $events[] = ['type' => 'hold_ended', 'from' => $cur, 'to' => $cur, 'why' => 'hold'];
    }

    [$results, $resultsRoute] = sdTierFor($n, false, $thresholds);
    $setTier = static function (string $to, ?string $route) use (&$row, &$cur, $now): void {
        $row['tier'] = $to;
        $row['route'] = $to === 'bronze' ? null : $route;
        $row['tier_since'] = $now;
        $row['missed_checks'] = 0;
        $cur = $to;
    };

    // 1. Reached on followers: visitors or leads must back the tier within 90 days.
    if (!empty($row['followers_audit_at'])) {
        if (sdTierRank($results) >= sdTierRank($cur)) {
            $row['followers_audit_at'] = null;   // backed by results now
            $row['route'] = $resultsRoute;
        } elseif ($now >= (string) $row['followers_audit_at']) {
            $from = $cur;
            $row['followers_audit_at'] = null;
            $row['followers_off'] = 1;
            $setTier($results, $resultsRoute);
            $events[] = ['type' => 'demoted', 'from' => $from, 'to' => $results, 'why' => 'follower_audit'];
        }
    }

    // 2. Monthly check (on the 1st, or the first run after it): visitors and leads must support the tier.
    $firstOfMonth = substr($today, 0, 8) . '01';
    if (empty($row['last_monthly_check']) || (string) $row['last_monthly_check'] < $firstOfMonth) {
        $row['last_monthly_check'] = $today;
        if ($cur !== 'bronze' && empty($row['followers_audit_at'])) {
            if (sdTierRank($results) >= sdTierRank($cur)) {
                $row['missed_checks'] = 0;
            } else {
                $row['missed_checks'] = (int) $row['missed_checks'] + 1;
                if ($row['missed_checks'] >= SD_TIER_MISSES_TO_DEMOTE) {
                    $from = $cur;
                    $setTier($results, $resultsRoute);
                    $events[] = ['type' => 'demoted', 'from' => $from, 'to' => $results, 'why' => 'monthly'];
                } else {
                    $events[] = ['type' => 'missed', 'from' => $cur, 'to' => $cur, 'why' => 'monthly'];
                }
            }
        } else {
            $row['missed_checks'] = 0;
        }
    }

    // 3. Promotion, the night a broker qualifies. Followers count unless a follower audit was failed.
    [$earned, $route] = sdTierFor($n, empty($row['followers_off']), $thresholds);
    if (sdTierRank($earned) > sdTierRank($cur)) {
        $from = $cur;
        $setTier($earned, $route);
        $row['followers_audit_at'] = $route === 'followers'
            ? date('Y-m-d H:i:s', strtotime($now . ' +' . SD_TIER_FOLLOWER_AUDIT_DAYS . ' days'))
            : null;
        $events[] = ['type' => 'promoted', 'from' => $from, 'to' => $earned, 'why' => (string) $route];
    }
    return ['row' => $row, 'events' => $events];
}

// ── Nightly ──────────────────────────────────────────────────

/** Every broker with a desk, plus any with a stored tier. @return int[] */
function sdTierBrokerIds(): array
{
    return array_map('intval', Database::getInstance()->query("
        SELECT u.id FROM users u JOIN salesdesks sd ON sd.user_id = u.id WHERE u.role = 'broker'
        UNION SELECT user_id FROM broker_tiers
    ")->fetchAll(PDO::FETCH_COLUMN));
}

/** Save a row worked out by sdTierEvaluate(). */
function sdTierSave(array $row): void
{
    Database::getInstance()->prepare("
        INSERT INTO broker_tiers (user_id, tier, route, tier_since, followers_audit_at, followers_off, missed_checks,
                                  last_monthly_check, hold_until, hold_reason, held_by, followers, visitors_90, leads_90, computed_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE tier = VALUES(tier), route = VALUES(route), tier_since = VALUES(tier_since),
            followers_audit_at = VALUES(followers_audit_at), followers_off = VALUES(followers_off),
            missed_checks = VALUES(missed_checks), last_monthly_check = VALUES(last_monthly_check),
            hold_until = VALUES(hold_until), hold_reason = VALUES(hold_reason), held_by = VALUES(held_by),
            followers = VALUES(followers), visitors_90 = VALUES(visitors_90), leads_90 = VALUES(leads_90), computed_at = NOW()
    ")->execute([
        (int) $row['user_id'], $row['tier'], $row['route'], $row['tier_since'], $row['followers_audit_at'],
        (int) $row['followers_off'], (int) $row['missed_checks'], $row['last_monthly_check'], $row['hold_until'],
        $row['hold_reason'], $row['held_by'] ?: null, (int) $row['followers'], (int) $row['visitors_90'], (int) $row['leads_90'],
    ]);
}

/**
 * Nightly (cron/reach-nightly.php): work out every broker's numbers and tier; forget old desk visitors.
 * @return string[] log lines
 */
function sdTierRunNightly(?string $now = null): array
{
    if (!sdTiersReady()) {
        return ['Tiers: database update 0053 not run yet; nothing to do.'];
    }
    $now   = $now ?? date('Y-m-d H:i:s');
    $live  = sdNewPricingLive();
    $ids   = sdTierBrokerIds();
    $fol   = sdTierFollowerCounts();
    $vis   = sdDeskVisitorCounts();
    $lead  = sdTierLeadCounts();
    $thr   = sdTierThresholds();
    $rows  = [];
    foreach (Database::getInstance()->query("SELECT * FROM broker_tiers")->fetchAll() as $r) {
        $rows[(int) $r['user_id']] = $r;
    }
    $count = ['bronze' => 0, 'silver' => 0, 'gold' => 0];
    $moved = 0;
    foreach ($ids as $uid) {
        try {
            $n   = ['followers' => $fol[$uid] ?? 0, 'visitors_90' => $vis[$uid] ?? 0, 'leads_90' => $lead[$uid] ?? 0];
            $out = sdTierEvaluate($rows[$uid] ?? sdTierBlankRow($uid, substr($now, 0, 10)), $n, $now, $thr);
            sdTierSave($out['row']);
            foreach ($out['events'] as $ev) {
                if ($ev['from'] !== $ev['to']) {
                    $moved++;
                }
                sdTierAfterEvent($uid, $ev, $out['row'], $live, null);
            }
            $count[$out['row']['tier']]++;
        } catch (Throwable $e) {
            error_log('[SalesDesk tiers] broker ' . $uid . ': ' . $e->getMessage());
        }
    }
    $pruned = sdDeskVisitsPrune();
    $codes  = sdLeadConfirmPrune();
    return [
        'Tiers' . ($live ? '' : ' (not live: superadmins only)') . ': ' . count($ids) . ' brokers worked out, ' . $moved
            . ' changed tier. Gold ' . $count['gold'] . ', Silver ' . $count['silver'] . ', Bronze ' . $count['bronze'] . '.',
        'Desk visitors: ' . $pruned . ' not seen for ' . SD_DESK_VISIT_KEEP_DAYS . ' days forgotten.',
        'Lead confirmations: ' . $codes . ' expired codes forgotten.',
    ];
}

/**
 * What follows a tier event. Before go-live: nothing (the row is the record). Once live: the broker's plan follows the
 * tier, the change is audited and the broker is told.
 */
function sdTierAfterEvent(int $userId, array $ev, array $row, bool $live, ?int $actorId): void
{
    if (!$live) {
        return;
    }
    $t = sdTierThresholds();
    $to = $ev['to'];
    if ($ev['from'] !== $to) {
        sdTierApplyPlan($userId, $to);
        writeAuditLog('tier.changed', 'user', $userId, ['tier' => $ev['from']],
            ['tier' => $to, 'why' => $ev['why'], 'followers' => (int) $row['followers'], 'visitors_90' => (int) $row['visitors_90'],
             'leads_90' => (int) $row['leads_90']], $actorId);
    }
    $label = sdTierLabel($to);
    $need  = static fn(string $tier): string => number_format($t[$tier]['visitors'], 0, '.', ' ') . ' unique desk visitors or '
        . $t[$tier]['leads'] . ' leads';
    [$title, $body] = match (true) {
        $ev['type'] === 'promoted' && $ev['why'] === 'followers' => ["You’re now {$label}",
            "Your verified followers took your desk to {$label}. To keep it, your desk needs " . $need($to) . ' in the next '
            . SD_TIER_FOLLOWER_AUDIT_DAYS . ' days: followers alone keep a tier for ' . SD_TIER_FOLLOWER_AUDIT_DAYS . ' days.'],
        $ev['type'] === 'promoted' => ["You’re now {$label}",
            'Your desk reached ' . $label . ' on ' . SD_TIER_ROUTE_LABELS[$ev['why']] . '. Tiers are checked on the 1st of every month.'],
        $ev['type'] === 'missed' => ["Your {$label} tier needs attention",
            'At this month’s check your desk didn’t have ' . $need($to) . ' over the last ' . SD_TIER_WINDOW_DAYS
            . ' days. If it misses again next month, your tier moves down.'],
        $ev['type'] === 'demoted' && $ev['why'] === 'follower_audit' => ["Your desk is now {$label}",
            'Followers keep a tier for ' . SD_TIER_FOLLOWER_AUDIT_DAYS . ' days; after that it needs unique desk visitors or leads. '
            . 'Your tier now follows your visitors and leads.'],
        $ev['type'] === 'demoted' => ["Your desk is now {$label}",
            'Your desk missed two monthly checks in a row, so your tier now follows your visitors and leads over the last '
            . SD_TIER_WINDOW_DAYS . ' days.'],
        default => ['', ''],
    };
    if ($title !== '') {
        sdTierNotify($userId, $title, $body);
    }
}

function sdTierNotify(int $userId, string $title, string $body): void
{
    try {
        Database::getInstance()->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'tier', ?, ?, ?, NOW())")
            ->execute([$userId, $title, $body, json_encode(['link' => '/app/broker/reach'])]);
    } catch (Throwable $e) {
        error_log('[SalesDesk tiers] notify: ' . $e->getMessage());
    }
}

/**
 * Put a broker on their tier's plan (free, provider 'tier'). A broker still paying for a plan online (Pro or Elite)
 * is left alone until that subscription is cancelled: going live cancels them first (includes/pricing_golive.php).
 */
function sdTierApplyPlan(int $userId, string $tier): bool
{
    $plan = sdPlanByCode(SD_TIERS[$tier]['plan'] ?? '');
    if (!$plan) {
        return false;
    }
    $pdo = Database::getInstance();
    $sub = sdSubscription('broker', $userId);
    if ($sub && !sdIsTierPlan((string) (sdPlans()[(int) $sub['plan_id']]['code'] ?? ''))
        && in_array((string) $sub['provider'], ['stitch', 'payfast'], true) && in_array((string) $sub['status'], ['active', 'past_due'], true)
        && !(int) ($sub['cancel_at_period_end'] ?? 0)) {   // phase 8: once cancelled (at go-live), the tier takes over
        return false;
    }
    $pdo->prepare("
        INSERT INTO subscriptions (account_type, account_id, plan_id, status, started_at, current_period_end, provider, note, updated_at)
        VALUES ('broker', ?, ?, 'comped', NOW(), NULL, 'tier', ?, NOW())
        ON DUPLICATE KEY UPDATE plan_id = VALUES(plan_id), status = 'comped', started_at = NOW(), current_period_end = NULL,
            provider = 'tier', provider_ref = NULL, cancel_at_period_end = 0, note = VALUES(note), updated_at = NOW()
    ")->execute([$userId, (int) $plan['id'], 'Broker tier: ' . sdTierLabel($tier)]);
    sdPlanChangedRecheck('broker', $userId);
    return true;
}

// ── Admin ────────────────────────────────────────────────────

/**
 * A superadmin sets a broker's tier by hand. $holdUntil 'Y-m-d' (or ''): no automatic change until then.
 * $followersOn: followers count again for a broker who failed a follower audit.
 *
 * @return array{0:bool,1:string}
 */
function sdTierSetByAdmin(int $userId, string $tier, string $reason, string $holdUntil, bool $followersOn, int $actorId): array
{
    if ($err = sdEntGuard($actorId)) {
        return [false, $err];
    }
    if (!sdTiersReady()) {
        return [false, 'Broker tiers aren’t switched on yet (database update 0053).'];
    }
    if (!isset(SD_TIERS[$tier])) {
        return [false, 'Choose Bronze, Silver or Gold.'];
    }
    $reason = mb_substr(trim($reason), 0, 255);
    if ($reason === '') {
        return [false, 'Add a short reason. It’s kept with the change.'];
    }
    $hold = null;
    if (trim($holdUntil) !== '') {
        $ts = strtotime($holdUntil);
        if ($ts === false || date('Y-m-d', $ts) <= date('Y-m-d')) {
            return [false, 'Hold until must be a date after today, or left empty.'];
        }
        $hold = date('Y-m-d', $ts);
    }
    $st = Database::getInstance()->prepare("SELECT id FROM users WHERE id = ? AND role = 'broker'");
    $st->execute([$userId]);
    if (!$st->fetchColumn()) {
        return [false, 'That broker wasn’t found.'];
    }
    $now    = date('Y-m-d H:i:s');
    $before = sdTierRow($userId) ?? sdTierBlankRow($userId, substr($now, 0, 10));
    $row    = array_merge($before, sdTierNumbers($userId));
    $row['tier']               = $tier;
    $row['route']              = $tier === 'bronze' ? null : 'admin';
    $row['tier_since']         = $before['tier'] === $tier ? $before['tier_since'] : $now;
    $row['missed_checks']      = 0;
    $row['followers_audit_at'] = null;
    $row['hold_until']         = $hold;
    $row['hold_reason']        = $reason;
    $row['held_by']            = $actorId;
    if ($followersOn) {
        $row['followers_off'] = 0;
    }
    sdTierSave($row);
    writeAuditLog('tier.set_by_admin', 'user', $userId,
        ['tier' => $before['tier'], 'hold_until' => $before['hold_until'], 'followers_off' => (int) $before['followers_off']],
        ['tier' => $tier, 'hold_until' => $hold, 'followers_off' => (int) $row['followers_off'], 'reason' => $reason], $actorId);
    $live = sdNewPricingLive();
    if ($live && $before['tier'] !== $tier) {
        sdTierApplyPlan($userId, $tier);
        sdTierNotify($userId, 'Your desk is now ' . sdTierLabel($tier), 'SalesDesk has set your tier to ' . sdTierLabel($tier)
            . ($hold ? ', until at least ' . date('j M Y', strtotime($hold)) : '') . '.');
    }
    return [true, sdTierLabel($tier) . ' set' . ($hold ? ', held until ' . date('j M Y', strtotime($hold)) : '')
        . ($live ? '.' : ' (brokers see tiers once the new pricing is live).')];
}

/** A superadmin ends a hold early: the normal checks start again tonight. */
function sdTierReleaseHold(int $userId, int $actorId): array
{
    if ($err = sdEntGuard($actorId)) {
        return [false, $err];
    }
    $row = sdTierRow($userId);
    if (!$row || empty($row['hold_until'])) {
        return [false, 'That broker’s tier isn’t held.'];
    }
    Database::getInstance()->prepare("UPDATE broker_tiers SET hold_until = NULL, missed_checks = 0, last_monthly_check = CURDATE() WHERE user_id = ?")
        ->execute([$userId]);
    writeAuditLog('tier.hold_released', 'user', $userId, ['hold_until' => $row['hold_until']], ['hold_until' => null], $actorId);
    return [true, 'Hold ended. The tier follows the broker’s numbers again from tonight.'];
}

/**
 * Brokers for Admin → Broker tiers, highest tier first.
 * @param array{tier?:string, q?:string, id?:int} $f
 */
function sdTierList(array $f = [], int $limit = 200): array
{
    if (!sdTiersReady()) {
        return [];
    }
    $w = ["u.role = 'broker'"];
    $v = [];
    if (isset(SD_TIERS[$f['tier'] ?? ''])) {
        $w[] = $f['tier'] === 'bronze' ? "(t.tier IS NULL OR t.tier = 'bronze')" : 't.tier = ?';
        if ($f['tier'] !== 'bronze') {
            $v[] = $f['tier'];
        }
    }
    if ((int) ($f['id'] ?? 0) > 0) {
        $w[] = 'u.id = ?';
        $v[] = (int) $f['id'];
    }
    if (($f['q'] ?? '') !== '') {
        $w[] = '(u.email LIKE ? OR sd.display_name LIKE ? OR sd.slug LIKE ? OR CONCAT_WS(\' \', p.first_name, p.last_name) LIKE ?)';
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], (string) $f['q']) . '%';
        array_push($v, $like, $like, $like, $like);
    }
    $st = Database::getInstance()->prepare("
        SELECT u.id AS user_id, u.email, TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS name,
               sd.display_name AS desk_name, sd.slug AS desk_slug,
               COALESCE(t.tier, 'bronze') AS tier, t.route, t.tier_since, t.followers_audit_at, t.followers_off,
               t.missed_checks, t.hold_until, t.hold_reason, COALESCE(t.followers, 0) AS followers,
               COALESCE(t.visitors_90, 0) AS visitors_90, COALESCE(t.leads_90, 0) AS leads_90, t.computed_at
        FROM users u
        JOIN salesdesks sd ON sd.user_id = u.id
        LEFT JOIN profiles p ON p.user_id = u.id
        LEFT JOIN broker_tiers t ON t.user_id = u.id
        WHERE " . implode(' AND ', $w) . "
        ORDER BY FIELD(COALESCE(t.tier, 'bronze'), 'gold', 'silver', 'bronze'), COALESCE(t.visitors_90, 0) + 100 * COALESCE(t.leads_90, 0) DESC, u.id
        LIMIT " . max(1, min(1000, $limit))
    );
    $st->execute($v);
    return $st->fetchAll();
}

/** How many brokers are on each tier. @return array{bronze:int, silver:int, gold:int} */
function sdTierCounts(): array
{
    $out = ['bronze' => 0, 'silver' => 0, 'gold' => 0];
    if (!sdTiersReady()) {
        return $out;
    }
    foreach (Database::getInstance()->query("
        SELECT COALESCE(t.tier, 'bronze') AS tier, COUNT(*) AS n
        FROM users u JOIN salesdesks sd ON sd.user_id = u.id LEFT JOIN broker_tiers t ON t.user_id = u.id
        WHERE u.role = 'broker' GROUP BY COALESCE(t.tier, 'bronze')
    ")->fetchAll() as $r) {
        $out[$r['tier']] = (int) $r['n'];
    }
    return $out;
}
