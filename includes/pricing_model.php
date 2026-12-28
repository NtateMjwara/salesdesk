<?php
/**
 * SalesDesk — the Dec 2026 pricing model (0051+)
 * Spec: docs/decisions/pricing-model.md (decided by Sfiso, 6–7 Dec 2026).
 *
 * Phase 1 (0051): the plan catalogue and its settings, the broker tier thresholds, and the go-live checklist.
 * Nothing here changes what brokers or dealers see: the new plans start "not offered" and can't be offered
 * until the new pricing goes live (the "New pricing live" switch in Admin → Plans, built in the go-live phase).
 *
 *   Brokers: Bronze, Silver, Gold — all free, earned by verified audience or results, never bought.
 *            Bronze replaces Free as the default at go-live; Pro (R99) and Elite (R199) are retired then.
 *   Dealers: Free, Pro (R10 000), Elite (R20 000) since 0080, 28 Dec 2026 (R3 000 and R4 500 before) — Enterprise is retired at go-live (its accounts move to Elite).
 */

declare(strict_types=1);

require_once __DIR__ . '/entitlements.php';

/** The broker tiers, lowest first. */
const SD_TIER_PLAN_CODES = ['broker_bronze', 'broker_silver', 'broker_gold'];

/** Plans that exist only in the new pricing: never offered before go-live. */
const SD_NEW_PRICING_ONLY_PLANS = ['broker_bronze', 'broker_silver', 'broker_gold', 'business_elite'];

/** Plans that carry over into the new pricing (same code, new settings once live). */
const SD_NEW_PRICING_KEPT_PLANS = ['business_free', 'business_pro'];

/**
 * Phase 7: the public tagline of a plan that carries over, once the new pricing is live. Today's taglines for these
 * plans describe broker networks, which retire at go-live (phase 6), so a tagline that still mentions a network is
 * shown as this instead. Once a tagline is edited in Admin → Plans to leave networks out, the edit is shown.
 */
const SD_NEW_PRICING_TAGLINES = [
    'business_free' => 'One dealership and unlimited cars on commission.',
    'business_pro'  => 'R10 000 a month, includes 10 000 listing credits.',
];

/** Phase 7: the tagline to show for a plan (the stored one, unless it describes networks that are now retired). */
function sdNewPricingTagline(array $plan): string
{
    $tagline = (string) ($plan['tagline'] ?? '');
    $code    = (string) ($plan['code'] ?? '');
    if (isset(SD_NEW_PRICING_TAGLINES[$code]) && stripos($tagline, 'network') !== false && sdNewPricingLive()) {
        return SD_NEW_PRICING_TAGLINES[$code];
    }
    return $tagline;
}

/** Plans retired at go-live: kept so past records still read correctly, never offered again. */
const SD_RETIRED_AT_GO_LIVE_PLANS = ['broker_free', 'broker_pro', 'broker_elite', 'business_enterprise'];

/**
 * Qualifying numbers for Silver and Gold. A broker qualifies by meeting ANY one route. Visitors and leads are
 * counted over the last 90 days (the counting window, not a route; Sfiso, 7 Dec 2026). Stored in platform_config
 * so Admin → Plans can change them without code.
 *
 * Followers are no longer a route (Sfiso, 9 Dec 2026): tiers follow unique desk visitors and confirmed leads only,
 * and verified followers are extra information for dealerships and sales execs. The followers numbers stay in
 * SD_TIER_THRESHOLD_DEFAULTS (and platform_config) only because the Brokers how-it-works page read them (that page
 * was replaced by the Brokers homepage on 21 Dec 2026, which shows no thresholds); nothing promotes on them and Admin → Plans no longer shows them.
 */
const SD_TIER_ROUTES = [
    'visitors'  => 'Unique desk visitors, last 90 days',
    'leads'     => 'Verified leads, last 90 days',
];
const SD_TIER_THRESHOLD_DEFAULTS = [
    'silver' => ['followers' => 50000,  'visitors' => 1000, 'leads' => 10],
    'gold'   => ['followers' => 100000, 'visitors' => 5000, 'leads' => 50],
];
const SD_TIER_THRESHOLD_MAX = 100000000;

/**
 * Is the new pricing live? Off until the go-live phase adds the switch to Admin → Plans
 * (platform_config new_pricing_live = 1).
 */
function sdNewPricingLive(): bool
{
    try {
        return getPlatformConfigInt('new_pricing_live', 0) === 1;
    } catch (Throwable) {
        return false;
    }
}

/**
 * When the new pricing went live (unix time), or 0 if it isn't recorded. The go-live switch stamps
 * platform_config.new_pricing_live_since; included credit counts only plan payments made from then on.
 */
function sdNewPricingLiveSince(): int
{
    try {
        $v = getPlatformConfig('new_pricing_live_since', '');
        return $v !== '' && strtotime($v) !== false ? (int) strtotime($v) : 0;
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Are business networks and VIP perks retired? (New pricing, phase 6: Sfiso, 7 Dec 2026.) They go when the new pricing
 * goes live: brokers no longer join networks, businesses no longer run them, network-only cars open to every broker,
 * and no new lead carries a network or a network bonus. The organisation stays as the business account; tables and
 * past records are kept, so ticking the switch off brings everything back.
 */
function sdNetworksRetired(): bool
{
    return sdNewPricingLive();
}

/** One credit is R0.50 of listing value (not one listing). */
const SD_CREDIT_UNIT_CENTS = 50;

/** "3 000 credits", "1 credit", "2.5 credits" for an amount in cents. */
function sdCreditsText(int $cents): string
{
    $units = round($cents / SD_CREDIT_UNIT_CENTS, 1);
    $whole = floor($units) === $units;
    $num   = number_format(abs($units), $whole ? 0 : 1, '.', ' ');
    return ($units < 0 ? '−' : '') . $num . (abs($units) == 1.0 ? ' credit' : ' credits');
}

/** Has 0051 run (the new plans are in the catalogue)? */
function sdNewPricingReady(): bool
{
    return sdPlansReady() && sdPlanByCode('broker_silver') !== null && sdPlanByCode('business_elite') !== null;
}

/**
 * Where a plan stands in the move to the new pricing.
 * @return 'new'|'kept'|'retiring'|null  null = not part of it
 */
function sdNewPricingPlanRole(string $code): ?string
{
    return match (true) {
        in_array($code, SD_NEW_PRICING_ONLY_PLANS, true)    => 'new',
        in_array($code, SD_NEW_PRICING_KEPT_PLANS, true)    => 'kept',
        in_array($code, SD_RETIRED_AT_GO_LIVE_PLANS, true)  => 'retiring',
        default                                             => null,
    };
}

/** Is this plan a broker tier (earned, always free)? */
function sdIsTierPlan(string $code): bool
{
    return in_array($code, SD_TIER_PLAN_CODES, true);
}


// ============================================================
// TIER THRESHOLDS
// ============================================================

/** @return array{silver: array<string,int>, gold: array<string,int>} */
function sdTierThresholds(): array
{
    $out = [];
    foreach (SD_TIER_THRESHOLD_DEFAULTS as $tier => $routes) {
        foreach ($routes as $route => $default) {
            $out[$tier][$route] = max(0, getPlatformConfigInt("tier_{$tier}_{$route}", $default));
        }
    }
    return $out;
}

/**
 * Save the Silver and Gold qualifying numbers (superadmins, Admin → Plans).
 * $in: threshold[silver|gold][visitors|leads] (whole numbers).
 *
 * @return array{0:bool,1:string}
 */
function sdSaveTierThresholds(array $in, int $actorId): array
{
    if ($err = sdEntGuard($actorId)) {
        return [false, $err];
    }
    $new = sdTierThresholds();   // keeps the stored followers numbers (no longer a route, not on the form)
    foreach (array_keys(SD_TIER_THRESHOLD_DEFAULTS) as $tier) {
        foreach (array_keys(SD_TIER_ROUTES) as $route) {
            $raw = str_replace([' ', ','], '', trim((string) ($in['threshold'][$tier][$route] ?? '')));
            if (!preg_match('/^\d{1,9}$/', $raw) || (int) $raw < 1 || (int) $raw > SD_TIER_THRESHOLD_MAX) {
                return [false, ucfirst($tier) . ', ' . lcfirst(SD_TIER_ROUTES[$route]) . ': enter a whole number from 1.'];
            }
            $new[$tier][$route] = (int) $raw;
        }
    }
    foreach (array_keys(SD_TIER_ROUTES) as $route) {
        if ($new['gold'][$route] <= $new['silver'][$route]) {
            return [false, 'Gold must ask for more than Silver on every route (' . lcfirst(SD_TIER_ROUTES[$route]) . ').'];
        }
    }

    $before = sdTierThresholds();
    if ($before === $new) {
        return [true, 'Nothing changed.'];
    }
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        INSERT INTO platform_config (config_key, config_value, updated_by) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_by = VALUES(updated_by)
    ");
    $pdo->beginTransaction();
    try {
        foreach ($new as $tier => $routes) {
            foreach ($routes as $route => $value) {
                $stmt->execute(["tier_{$tier}_{$route}", (string) $value, $actorId]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk pricing model] tier thresholds not saved: ' . $e->getMessage());
        return [false, 'The tier numbers couldn’t be saved. Nothing was changed.'];
    }
    writeAuditLog('tier.thresholds_updated', 'platform', 0, $before, $new, $actorId);
    return [true, 'Silver and Gold qualifying numbers saved.'];
}


// ============================================================
// GO-LIVE CHECKLIST (Admin → Plans)
// ============================================================

/**
 * What has to be sorted out, or will move, when the new pricing goes live.
 *
 * @return array{
 *   multi_dealership: list<array{org_id:int, name:string, dealerships:int, dealer_id:int}>,
 *   over_exec_seats:  list<array{dealer_id:int, name:string, execs:int, seats:?int, plan:string}>,
 *   moving: array{broker_paid:int, enterprise:int, invoiced:int},
 *   networks: array{network_only: list<array{dealer_id:int, name:string, cars:int}>, parked:int, members:int, waiting:int}
 * }
 */
function sdNewPricingChecklist(): array
{
    $out = ['multi_dealership' => [], 'over_exec_seats' => [], 'moving' => ['broker_paid' => 0, 'enterprise' => 0, 'invoiced' => 0],
            'networks' => ['network_only' => [], 'parked' => 0, 'members' => 0, 'waiting' => 0]];
    if (!sdNewPricingReady()) {
        return $out;
    }
    require_once __DIR__ . '/business.php';
    $pdo = Database::getInstance();

    if (sdBusinessReady()) {
        // Every account must hold one dealership: these have to be split (or a dealership moved) before go-live.
        foreach ($pdo->query("
            SELECT o.id, o.name, COUNT(d.id) AS n, MIN(d.id) AS first_dealer
            FROM organizations o
            JOIN dealers d ON d.organization_id = o.id
            WHERE o.is_active = 1
            GROUP BY o.id, o.name
            HAVING COUNT(d.id) > 1
            ORDER BY n DESC, o.name
        ")->fetchAll() as $r) {
            $out['multi_dealership'][] = ['org_id' => (int) $r['id'], 'name' => (string) $r['name'],
                                          'dealerships' => (int) $r['n'], 'dealer_id' => (int) $r['first_dealer']];
        }

        // Dealerships with more verified execs than their plan will allow (the newest would be suspended).
        $execs = $pdo->query("
            SELECT d.id, d.company_name, d.organization_id,
                   (SELECT COUNT(*) FROM sales_executives se
                     WHERE se.dealer_id = d.id AND se.verification_status = 'verified') AS n
            FROM dealers d
            WHERE d.organization_id IS NOT NULL
            HAVING n > 0
        ")->fetchAll();
        if ($execs) {
            sdPrimeAccounts('organization', array_map(static fn ($r) => (int) $r['organization_id'], $execs));
        }
        foreach ($execs as $r) {
            $plan = sdNewPricingPlanAfterGoLive('organization', (int) $r['organization_id']);
            $seats = $plan ? sdPlanLimit($plan, 'max_execs') : 1;
            if ($seats !== null && (int) $r['n'] > $seats) {
                $out['over_exec_seats'][] = ['dealer_id' => (int) $r['id'], 'name' => (string) $r['company_name'],
                                             'execs' => (int) $r['n'], 'seats' => $seats, 'plan' => $plan['name'] ?? 'Free'];
            }
        }
    }

    // Phase 6: business networks retire at go-live. Network-only cars open to every broker (tell these businesses
    // beforehand); desk cars paused for being network-only come back; memberships and applications stay as records.
    require_once __DIR__ . '/vip_network.php';
    require_once __DIR__ . '/org_membership.php';
    if (sdVipReady()) {
        foreach ($pdo->query("
            SELECT d.id, d.company_name, COUNT(*) AS n
            FROM cars c JOIN dealers d ON d.id = c.dealer_id
            WHERE c.network_only = 1 AND c.status <> 'sold'
            GROUP BY d.id, d.company_name
            ORDER BY n DESC, d.company_name
        ")->fetchAll() as $r) {
            $out['networks']['network_only'][] = ['dealer_id' => (int) $r['id'], 'name' => (string) $r['company_name'], 'cars' => (int) $r['n']];
        }
        $out['networks']['parked'] = (int) $pdo->query("SELECT COUNT(*) FROM broker_inventory_parked WHERE reason = 'network'")->fetchColumn();
    }
    if (sdNetworksReady()) {
        foreach ($pdo->query("SELECT status, COUNT(*) AS n FROM organization_members WHERE role = 'agent' GROUP BY status")->fetchAll() as $r) {
            if ($r['status'] === 'verified') {
                $out['networks']['members'] += (int) $r['n'];
            } elseif ($r['status'] === 'pending' || $r['status'] === 'invited') {
                $out['networks']['waiting'] += (int) $r['n'];
            }
        }
    }

    // Accounts whose plan changes at go-live.
    $st = $pdo->prepare("
        SELECT p.code, s.status, s.current_period_end, s.provider
        FROM subscriptions s JOIN plans p ON p.id = s.plan_id
        WHERE p.code IN ('broker_pro', 'broker_elite', 'business_enterprise')
    ");
    $st->execute();
    foreach ($st->fetchAll() as $s) {
        if (!sdSubscriptionGrants($s)) {
            continue;
        }
        if ($s['code'] === 'business_enterprise') {
            $out['moving']['enterprise']++;
            if ((string) $s['provider'] === 'invoice') {
                $out['moving']['invoiced']++;
            }
        } else {
            $out['moving']['broker_paid']++;
        }
    }
    return $out;
}

/**
 * The plan an account will be on once the new pricing is live (for the checklist): Enterprise becomes Elite,
 * every other business plan carries over. Brokers' tiers are earned, so they aren't predicted here.
 */
function sdNewPricingPlanAfterGoLive(string $type, int $accountId): ?array
{
    $plan = sdAccountPlan($type, $accountId);
    if ($type === 'organization' && $plan && $plan['code'] === 'business_enterprise') {
        return sdPlanByCode('business_elite');
    }
    return $plan;
}
