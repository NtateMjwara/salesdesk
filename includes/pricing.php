<?php
/**
 * SalesDesk — Public pricing catalogue  (pricing page)
 *
 * One place that turns the live plan catalogue (plans + plan_limits, edited
 * in Admin → Plans) into what the public sees: /pricing, and the "what it
 * costs" copy on /how-it-works/brokers and /how-it-works/dealers.
 *
 * Nothing here is hard-coded per plan. Names, taglines, prices, limits and
 * "Offered" (is_active) all come from the database on every request, so an
 * edit in Admin → Plans shows on the public pages straight away:
 *
 *   • Plans with "Offered" unticked are left out.
 *   • Every limit key in SD_LIMIT_KEYS becomes a feature line and a row in
 *     the comparison table — a new key shows up without touching this page.
 *   • The platform fee comes from platform_config.platform_fee_percent.
 *   • Invoiced plans (SD_INVOICED_PLAN_CODES) say "Invoiced monthly · EFT"
 *     and get a "Talk to us" button instead of a sign-up.
 *
 * Before db/0019_plans.sql runs, sdPricingCatalogue()['ready'] is false and
 * callers fall back to "free to join" copy.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/entitlements.php';
require_once __DIR__ . '/billing.php';      // SD_INVOICED_PLAN_CODES, sdBillingAvailable()
require_once __DIR__ . '/plan_grace.php';   // SD_GRACE_DAYS
require_once __DIR__ . '/invoicing.php';    // SD_INVOICE_DUE_DAYS
require_once __DIR__ . '/push_earnings.php'; // SD_PUSH_FEE_PCT, SD_PUSH_PAYOUT_MIN_CENTS (launch copy)
require_once __DIR__ . '/pricing_model.php';  // phase 7: the new pricing's public copy once it's live

/** Where the public "Talk to us" buttons send people. */
const SD_PRICING_SALES_EMAIL_DEFAULT = 'sales@salesdesk.co.za';

/** Audiences in the order they appear on /pricing, with their public names. */
const SD_PRICING_AUDIENCES = [
    'broker'       => ['label' => 'Brokers',       'anchor' => 'brokers'],
    'organization' => ['label' => 'Dealerships',   'anchor' => 'dealerships'],
];

/**
 * The public catalogue.
 *
 * @return array{
 *   ready: bool, fee_percent: int, online_billing: bool, sales_email: string,
 *   grace_days: int, invoice_due_days: int, billing_grace_days: int, new_pricing: bool,
 *   audiences: array<string, array{plans: array<int, array>, free: ?array, from_paid: ?array}>
 * }
 */
function sdPricingCatalogue(): array
{
    $out = [
        'ready'              => false,
        'fee_percent'        => 10,
        'online_billing'     => false,
        'sales_email'        => SD_PRICING_SALES_EMAIL_DEFAULT,
        'grace_days'         => SD_GRACE_DAYS,
        'invoice_due_days'   => SD_INVOICE_DUE_DAYS,
        'billing_grace_days' => SD_BILLING_GRACE_DAYS,
        'new_pricing'        => false,   // phase 7: the new pricing is live (tiers for brokers, Free / Pro / Elite with credit)
        'audiences'          => [],
    ];
    try {
        $out['fee_percent'] = getPlatformConfigInt('platform_fee_percent', 10);
        $email = trim(getPlatformConfig('sales_contact_email', ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $out['sales_email'] = $email;
        }
        $out['online_billing'] = sdBillingAvailable();
    } catch (Throwable $e) {
        error_log('[SalesDesk] pricing: config read failed: ' . $e->getMessage());
    }

    if (!sdPlansReady()) {
        return $out;
    }
    // Phase 7: once the new pricing is live, plans retired at go-live are never shown, even if still ticked "Offered".
    $live = sdNewPricingLive();
    $out['new_pricing'] = $live;

    foreach (array_keys(SD_PRICING_AUDIENCES) as $audience) {
        $plans = array_values(array_filter(
            sdPlans($audience),
            static fn ($p) => $p['is_active'] && !($live && sdNewPricingPlanRole((string) $p['code']) === 'retiring')
        ));
        usort($plans, static fn ($a, $b) => [$a['sort_order'], $a['price_cents'], $a['id']] <=> [$b['sort_order'], $b['price_cents'], $b['id']]);

        $free     = null;
        $fromPaid = null;
        foreach ($plans as $p) {
            if ($p['price_cents'] <= 0 && $free === null) {
                $free = $p;
            }
            if ($p['price_cents'] > 0 && ($fromPaid === null || $p['price_cents'] < $fromPaid['price_cents'])) {
                $fromPaid = $p;
            }
        }
        // Highlight the cheapest plan you can buy online (Pro); invoiced
        // plans are "talk to us", so they are never the highlighted one.
        $featuredId    = null;
        $featuredCents = PHP_INT_MAX;
        foreach ($plans as $p) {
            if ($p['price_cents'] > 0 && !sdPlanIsInvoiced($p) && $p['price_cents'] < $featuredCents) {
                $featuredId    = $p['id'];
                $featuredCents = $p['price_cents'];
            }
        }

        $out['audiences'][$audience] = [
            'plans'     => array_map(static fn ($p) => sdPricingDecorate($p, $p['id'] === $featuredId), $plans),
            'free'      => $free,
            'from_paid' => $fromPaid,
        ];
    }
    $out['ready'] = true;
    return $out;
}

/** Adds the display fields /pricing needs to one plan row. */
function sdPricingDecorate(array $plan, bool $featured): array
{
    $cents = (int) $plan['price_cents'];
    $plan['is_free']      = $cents <= 0;
    $plan['is_invoiced']  = sdPlanIsInvoiced($plan);
    $plan['featured']     = $featured;
    $plan['price_text']   = $cents <= 0 ? 'R0' : sdPriceText($cents);
    $plan['per_text']     = $plan['billing_interval'] === 'year' ? '/year' : '/month';
    $plan['price_amount'] = number_format($cents / 100, 2, '.', '');
    $plan['features']     = [];
    $plan['cells']        = [];
    $plan['tagline']      = sdNewPricingTagline($plan);   // phase 7: no network taglines once networks are retired
    $live                 = sdNewPricingLive();
    // 0038: brokers who can't receive pushes get no push lines (Free shows "commission-based" once instead).
    $receives = $plan['audience'] !== 'broker' || (sdPlanLimit($plan, 'max_pushed_cars') ?? 1) !== 0;
    foreach (SD_LIMIT_KEYS as $key => $meta) {
        if ($meta['audience'] !== $plan['audience'] || !sdLimitKeyShown($key)) {
            continue;
        }
        $value = sdPlanLimit($plan, $key);
        $quiet = (!$receives && in_array($key, ['max_push_dealers', 'push_control'], true))
              || ($key === 'can_push' && $value === 0)
              // phase 7: a plan without included credit or a top-up fee (Free) can't place paid listings at all
              || ($live && in_array($key, ['included_credits', 'topup_fee_pct'], true) && $value === 0);
        if (!$quiet) {
            $plan['features'][] = sdPricingFeature($key, $value);
        }
        $plan['cells'][$key] = [
            'text' => sdLimitText($value, $key),
            'on'   => $value === null || $value > 0,
        ];
    }
    return $plan;
}

/**
 * 0038: the paid-distribution lines for one plan (empty until sdPushLaunched()), for the Plan pages' comparison cards:
 * the same wording as /pricing.
 *
 * @return list<array{text: string, on: bool, icon: string, key: string}>
 */
function sdPlanPushFeatures(array $plan): array
{
    if (!sdPushLaunched()) {
        return [];
    }
    $out = [];
    foreach (sdPricingDecorate($plan, false)['features'] as $f) {
        if (in_array($f['key'], ['max_pushed_cars', 'max_push_dealers', 'push_control', 'can_push'], true)) {
            $out[] = $f;
        }
    }
    return $out;
}

/**
 * One feature line for a limit value.
 *
 * @return array{text: string, on: bool, icon: string, key: string}
 */
function sdPricingFeature(string $key, ?int $value): array
{
    $on = $value === null || $value > 0;
    $n  = $value === null ? '' : number_format($value, 0, '.', ' ');
    if (sdNewPricingLive() && ($live = sdPricingFeatureNew($key, $value, $on, $n)) !== null) {
        return $live;   // phase 7: the new pricing's wording
    }
    [$text, $icon] = match ($key) {
        'max_desk_cars'       => [$value === null ? 'Unlimited cars on your desk' : 'Up to ' . $n . ' cars on your desk', 'fa-car'],
        'max_networks'        => [$value === null ? 'Join unlimited dealer networks'
                                  : ($value === 0 ? 'No dealer networks' : 'Join up to ' . $n . ' dealer network' . ($value === 1 ? '' : 's')), 'fa-people-group'],
        'max_dealerships'     => [$value === null ? 'Unlimited dealerships' : ($value === 1 ? '1 dealership' : 'Up to ' . $n . ' dealerships'), 'fa-store'],
        'max_network_brokers' => [$value === null ? 'Unlimited brokers in your network'
                                  : ($value === 0 ? 'No broker network' : 'Up to ' . $n . ' broker' . ($value === 1 ? '' : 's') . ' in your network'), 'fa-people-group'],
        'can_invite_brokers'  => [$on ? 'Invite brokers to your network' : 'Brokers apply to join your network', 'fa-envelope-open-text'],
        'vip_perks'           => [$on ? 'VIP network perks' : 'No VIP network perks', 'fa-crown'],
        'max_pushed_cars'     => [$value === null ? 'Dealers pay to list unlimited cars on your desk'
                                  : ($value === 0 ? 'Commission-based: earn when a car on your desk sells'
                                  : 'Dealers pay to list up to ' . $n . ' cars on your desk (50c a car per 30 days)'), 'fa-bullhorn'],
        'max_push_dealers'    => [$value === null ? 'Any number of dealerships can list on your desk'
                                  : 'Up to ' . $n . ' dealership' . ($value === 1 ? '' : 's') . ' can list on your desk', 'fa-store'],
        'push_control'        => [$on ? 'Set your own listing price, choose what you accept, listed first'
                                  : 'Fixed listing price, paid listings go straight on your desk', 'fa-sliders'],
        'can_push'            => [$on ? 'Place paid listings on brokers’ desks (paid per car)' : 'No paid listings', 'fa-paper-plane'],
        'demand_detail', 'biz_demand_detail'
                              => [$on ? 'Full buyer demand: by province, make and budget' : 'Buyer demand: the top 3 searches', 'fa-chart-line'],
        default               => [(SD_LIMIT_KEYS[$key]['label'] ?? $key) . ': ' . sdLimitText($value, $key), 'fa-check'],
    };
    // "Brokers apply to join" is how Free works, not a missing feature.
    // Commission-based (Free) and a fixed push price (Pro) are how those plans work, not missing features.
    if (($key === 'max_pushed_cars' || $key === 'push_control') && !$on) {
        $on = true;
    }
    // The top 3 is a free feature, not a missing one.
    if (($key === 'demand_detail' || $key === 'biz_demand_detail') && !$on) {
        $on = true;
    }
    if ($key === 'can_invite_brokers' && !$on) {
        $on = true;
        $icon = 'fa-user-check';
    }
    return ['text' => $text, 'on' => $on, 'icon' => $icon, 'key' => $key];
}

/**
 * Phase 7: a feature line in the new pricing's words (broker tiers; dealer plans with sales execs and listing credit),
 * or null to use today's wording.
 *
 * @return array{text: string, on: bool, icon: string, key: string}|null
 */
function sdPricingFeatureNew(string $key, ?int $value, bool $on, string $n): ?array
{
    require_once __DIR__ . '/pushes.php';   // SD_PUSH_MAX_PRICE_NEW (Gold's most, R5)
    $price = sdPriceText(SD_PUSH_FEE_CENTS);
    $max   = sdPriceText(SD_PUSH_MAX_PRICE_NEW);
    $line  = match ($key) {
        'max_desk_cars'   => [$value === null ? 'Commission on any number of cars you choose' : 'Commission on up to ' . $n . ' cars you choose', 'fa-car', true],
        'max_pushed_cars' => $value === 0
                             ? ['Commission-based: earn when a car on your desk sells', 'fa-bullhorn', true]
                             : [$value === null ? 'Dealers pay to list any number of cars on your desk' : 'Dealers pay to list up to ' . $n . ' cars on your desk', 'fa-bullhorn', true],
        'push_control'    => $on
                             ? ['Set your own price (' . $price . ' to ' . $max . '), accept each listing, listed first', 'fa-sliders', true]
                             : [$price . ' a car per 30 days: paid listings go straight on your desk', 'fa-sliders', true],
        'max_execs'       => [$value === null ? 'Unlimited sales execs' : ($value === 1 ? '1 sales exec' : 'Up to ' . $n . ' sales execs'), 'fa-user-tie', true],
        'included_credits'=> [$n . ' listing credits included every month', 'fa-wallet', true],
        'topup_fee_pct'   => ['Top up listing credit any time (' . $n . '% fee)', 'fa-coins', true],
        'can_push'        => [$on ? 'Place paid listings on the desks you choose' : 'No paid listings', 'fa-paper-plane', $on],
        default           => null,
    };
    if ($line === null) {
        return null;
    }
    return ['text' => $line[0], 'on' => $line[2], 'icon' => $line[1], 'key' => $key];
}

/**
 * Short public price line for one audience, for the how-it-works pages:
 * "Free plan, or Pro from R149/month". Falls back to "Free" before plans.
 */
function sdPricingSummaryLine(array $cat, string $audience): string
{
    $a = $cat['audiences'][$audience] ?? null;
    if (!$cat['ready'] || !$a) {
        return 'Free';
    }
    $paid = $a['from_paid'];
    if (!$paid) {
        return $a['free'] ? 'Free' : 'See pricing';
    }
    $price = sdPriceText((int) $paid['price_cents']) . ($paid['billing_interval'] === 'year' ? '/year' : '/month');
    return $a['free']
        ? 'Free plan, or ' . $paid['name'] . ' from ' . $price . ' (optional)'
        : $paid['name'] . ' from ' . $price;
}

/** The Free plan's value for a key in one audience (null = unlimited / no Free plan). */
function sdPricingFreeLimit(array $cat, string $audience, string $key): ?int
{
    $free = $cat['audiences'][$audience]['free'] ?? null;
    return $free ? sdPlanLimit($free, $key) : null;
}

/**
 * Where a plan's button goes for this visitor.
 *
 * @return array{href: string, label: string, note: string, mailto: bool}
 */
function sdPricingCta(array $plan, string $role, array $cat): array
{
    $audience = $plan['audience'];
    $page     = sdBillingPlanPage($audience);
    $mine     = ($audience === 'broker' && $role === 'broker')
             || ($audience === 'organization' && $role === 'dealer');

    // Phase 7: broker tiers are free and earned, never bought: everyone starts on Bronze and moves up on results.
    if (!empty($cat['new_pricing']) && sdIsTierPlan((string) $plan['code'])) {
        if ($mine) {
            return ['href' => '/app/broker/reach', 'label' => 'See your tier', 'note' => '', 'mailto' => false];
        }
        $first = $plan['code'] === 'broker_bronze';
        return ['href' => '/auth/register', 'label' => $role === '' ? 'Join free' : 'Get started',
                'note' => $first ? 'No card needed.' : 'Every desk starts on Bronze and moves up when it qualifies.', 'mailto' => false];
    }

    if ($plan['is_invoiced']) {
        if ($mine) {
            return ['href' => $page, 'label' => 'Talk to us about ' . $plan['name'], 'note' => 'Ask from your Plan page — we’ll set it up.', 'mailto' => false];
        }
        $subject = rawurlencode('SalesDesk ' . $plan['name'] . ' plan');
        return ['href' => 'mailto:' . $cat['sales_email'] . '?subject=' . $subject, 'label' => 'Talk to us', 'note' => 'We’ll set it up and invoice you monthly.', 'mailto' => true];
    }
    if ($mine) {
        return $plan['is_free']
            ? ['href' => $page, 'label' => 'See your plan', 'note' => '', 'mailto' => false]
            : ['href' => $page, 'label' => 'Upgrade to ' . $plan['name'], 'note' => $cat['online_billing'] ? 'Pay monthly by card · cancel any time.' : 'Request it from your Plan page.', 'mailto' => false];
    }
    if ($role !== '') {
        // Signed in as someone this plan isn't for (e.g. a buyer or exec).
        return ['href' => '/auth/register', 'label' => $plan['is_free'] ? 'Get started' : 'Get ' . $plan['name'], 'note' => '', 'mailto' => false];
    }
    return $plan['is_free']
        ? ['href' => '/auth/register', 'label' => 'Join free', 'note' => 'No card needed.', 'mailto' => false]
        : ['href' => '/auth/register', 'label' => 'Start free, then upgrade', 'note' => 'Create your free account, then upgrade from your Plan page.', 'mailto' => false];
}

/**
 * Paid distribution facts for the public pages' launch copy (/pricing, how-it-works).
 * 'live' is false until Elite is ticked "Offered" in Admin → Plans (sdPushLaunched()): until then the pages keep
 * their commission-only copy, so launching stays a single tick. Plan names come from the live catalogue.
 *
 * @return array{live: bool, price: string, net: string, fee: int, payout_min: string,
 *               receive_plans: string, push_plans: string, elite: string}
 */
function sdPricingPushFacts(array $cat): array
{
    // A business plan named like a broker plan ("Pro") reads as "Business Pro", so the two never get mixed up.
    $brokerNames = array_map(static fn ($p) => $p['name'], $cat['audiences']['broker']['plans'] ?? []);
    $names = static function (string $audience, string $key) use ($cat, $brokerNames): string {
        $out = [];
        foreach ($cat['audiences'][$audience]['plans'] ?? [] as $p) {
            if (!empty($p['cells'][$key]['on'])) {
                $out[] = ($audience === 'organization' && in_array($p['name'], $brokerNames, true) ? 'Business ' : '') . $p['name'];
            }
        }
        return implode(' and ', $out);
    };
    $live = false;
    try {
        $live = $cat['ready'] && sdPushLaunched();
    } catch (Throwable) {}

    [$fee, $net] = sdPushFeeSplit(SD_PUSH_FEE_CENTS);
    $receive = $live ? $names('broker', 'max_pushed_cars') : '';
    $push    = $live ? $names('organization', 'can_push') : '';
    $elite   = '';
    if ($live) {
        foreach ($cat['audiences']['broker']['plans'] ?? [] as $p) {
            if ($p['code'] === SD_ELITE_PLAN_CODE) {
                $elite = $p['name'];
            }
        }
    }
    return [
        'live'          => $live && $receive !== '' && $push !== '',
        'price'         => sdPricingCents(SD_PUSH_FEE_CENTS),
        'net'           => sdPricingCents($net),
        'fee'           => SD_PUSH_FEE_PCT,
        'payout_min'    => sdPriceText(SD_PUSH_PAYOUT_MIN_CENTS),
        'receive_plans' => $receive !== '' ? $receive : 'Pro and Elite',
        'push_plans'    => $push !== '' ? $push : 'Business Pro and Enterprise',
        'elite'         => $elite !== '' ? $elite : 'Elite',
    ];
}

/** "50c" under a rand, "R1.50" from a rand up. */
function sdPricingCents(int $cents): string
{
    return $cents < 100 ? $cents . 'c' : sdPriceText($cents);
}

/**
 * schema.org Offers for /pricing (one Service per audience).
 *
 * @return array<int, array>
 */
function sdPricingSchema(array $cat, string $baseUrl): array
{
    $services = [];
    foreach (SD_PRICING_AUDIENCES as $audience => $meta) {
        $plans = $cat['audiences'][$audience]['plans'] ?? [];
        if (!$plans) {
            continue;
        }
        $offers = [];
        foreach ($plans as $p) {
            $offers[] = [
                '@type'              => 'Offer',
                'name'               => $p['name'],
                'description'        => (string) ($p['tagline'] ?? ''),
                'price'              => $p['price_amount'],
                'priceCurrency'      => 'ZAR',
                'url'                => $baseUrl . '/pricing#' . $meta['anchor'],
                'priceSpecification' => [
                    '@type'                 => 'UnitPriceSpecification',
                    'price'                 => $p['price_amount'],
                    'priceCurrency'         => 'ZAR',
                    'unitCode'              => $p['billing_interval'] === 'year' ? 'ANN' : 'MON',
                    'valueAddedTaxIncluded' => false,
                ],
            ];
        }
        $services[] = [
            '@context'   => 'https://schema.org',
            '@type'      => 'Service',
            'name'       => 'SalesDesk for ' . strtolower($meta['label']),
            'serviceType'=> 'Car sales platform',
            'areaServed' => ['@type' => 'Country', 'name' => 'South Africa'],
            'provider'   => ['@type' => 'Organization', 'name' => 'SalesDesk', 'url' => $baseUrl . '/'],
            'offers'     => $offers,
        ];
    }
    return $services;
}

/**
 * Phase 7: the /pricing FAQ once the new pricing is live (plain text: the page escapes it, and the same answers go
 * into the FAQPage JSON-LD). Numbers come from the live settings: tier routes (Admin → Plans → New pricing), plan
 * prices, included credit and top-up fees (the dealer plans' limits), the platform fee and the payout minimum.
 *
 * @return list<array{0: string, 1: string}>
 */
function sdPricingNewFaqs(array $cat): array
{
    require_once __DIR__ . '/credit.php';    // SD_CREDIT_MIN_TOPUP_CENTS
    require_once __DIR__ . '/pushes.php';    // SD_PUSH_MAX_PRICE_NEW, SD_PUSH_ANSWER_DAYS
    $fee    = (int) $cat['fee_percent'];
    $nf     = static fn (int $n): string => number_format($n, 0, '.', ' ');
    $tiers  = sdTierThresholds();
    $price  = sdPriceText(SD_PUSH_FEE_CENTS);
    $max    = sdPriceText(SD_PUSH_MAX_PRICE_NEW);
    $payout = sdPriceText(SD_PUSH_PAYOUT_MIN_CENTS);
    $topup  = sdPriceText(SD_CREDIT_MIN_TOPUP_CENTS);
    $silver    = sdPlanByCode('broker_silver');
    $silverMax = $silver ? sdPlanLimit($silver, 'max_pushed_cars') : 25000;   // null = no cap

    // The paying dealer plans, as "Pro (R3 000 a month, 3 000 credits, 20% top-up fee)".
    $paid = [];
    foreach ($cat['audiences']['organization']['plans'] ?? [] as $p) {
        if ($p['is_free']) {
            continue;
        }
        $credits = sdPlanLimit($p, 'included_credits');
        $topFee  = sdPlanLimit($p, 'topup_fee_pct');
        $paid[]  = $p['name'] . ' (' . $p['price_text'] . ' a month, ' . $nf((int) $credits) . ' listing credits included, '
                 . (int) $topFee . '% fee on top-ups)';
    }
    $paidTxt  = $paid ? implode(' and ', $paid) : 'Pro and Elite';
    $paidName = implode(' and ', array_map(static fn ($p) => $p['name'],
        array_filter($cat['audiences']['organization']['plans'] ?? [], static fn ($p) => !$p['is_free']))) ?: 'Pro and Elite';

    $faqs = [];
    $faqs[] = ['Is SalesDesk free to use?',
        'For brokers, always: Bronze, Silver and Gold are all free. Dealerships list unlimited cars on commission on the Free plan, with no card and no contract. '
        . $paidName . ' are optional monthly plans that add sales execs and listing credit for paid listings.'];
    $faqs[] = ['How does SalesDesk make money?',
        'From three places: ' . $fee . '% of a broker’s commission when a sale pays out, the dealer plans, and a fee on extra listing credit. '
        . 'Brokers pay SalesDesk nothing and keep the full listing fee. Dealerships pay no fee on top of commission.'];
    $faqs[] = ['How do brokers move up to Silver and Gold?',
        'Every desk starts on Bronze. A broker reaches Silver with any one of: ' . $nf($tiers['silver']['visitors']) . '+ unique desk visitors or '
        . $nf($tiers['silver']['leads']) . '+ verified leads in the last 90 days, or ' . $nf($tiers['silver']['followers']) . '+ verified followers. Gold needs '
        . $nf($tiers['gold']['visitors']) . '+ visitors, ' . $nf($tiers['gold']['leads']) . '+ leads or ' . $nf($tiers['gold']['followers']) . '+ followers. '
        . 'A desk moves up the night it qualifies. Tiers are checked on the 1st of every month, and a desk moves down only after missing two checks in a row. '
        . 'Visitors and leads count most: a tier reached on followers needs the visitors or leads within 90 days to stay.'];
    $faqs[] = ['What counts as a visitor, a lead and a follower?',
        'Visitors are unique people on the desk over 90 days, not counting bots or the broker. A lead counts once the buyer confirms it with a code sent by email, '
        . 'and not if it’s linked to the broker’s own phone, email or device. Followers count from YouTube, TikTok, X, Facebook, Instagram and LinkedIn accounts SalesDesk has checked.'];
    $faqs[] = ['What are paid listings?',
        'Dealerships on ' . $paidName . ', and their sales executives, pay to put cars on brokers’ desks for 30 days at a time. '
        . 'On a Silver desk a paid listing is ' . $price . ' a car per 30 days and goes straight on' . ($silverMax !== null ? ', up to ' . $nf($silverMax) . ' cars' : '') . '. '
        . 'Gold brokers set their own price, from ' . $price . ' to ' . $max . ', accept each listing within ' . (int) SD_PUSH_ANSWER_DAYS . ' days, and are listed first. Bronze desks earn on commission. '
        . 'The broker keeps the full listing fee, paid monthly to their own bank account once ' . $payout . ' or more is due. A paid listing earns no commission on the desk it’s listed on.'];
    $faqs[] = ['What are listing credits?',
        'Paid listings are paid with listing credit. One credit is ' . $price . ' of listing value: a Silver listing takes 1 credit per car per 30 days, '
        . 'and a Gold broker charging R2 takes 4. ' . $paidTxt . '. Included credit lands each month the plan renews. '
        . 'Top up any time from ' . $topup . ' of credit, plus your plan’s fee, online or by EFT. Credit never expires and isn’t refunded.'];
    $faqs[] = ['Do prices include VAT?', 'No. All prices are shown excluding VAT.'];
    $faqs[] = ['How do I pay for a dealer plan?',
        'Choose the plan from the Plan page in your dealer portal. It’s paid monthly by auto-debit through Stitch, and you can cancel any time: the plan stays on until the end of the month you’ve paid for.'];
    $faqs[] = ['What happens if a dealership goes back to Free?',
        'Nothing is deleted. Leftover listing credit is frozen and works again if you upgrade. Paid listings already running finish their 30 days and don’t renew. '
        . 'Sales execs above the Free plan’s seats are paused, most recently added first, and their open leads move to the dealer principal; they come back if you upgrade.'];
    $faqs[] = ['Can a dealership run several branches on one account?',
        'Each account covers one dealership. A group runs each dealership as its own account, with its own plan.'];
    return $faqs;
}
