-- ============================================================
-- SalesDesk — 0051: New pricing, phase 1: the plan catalogue and its settings
--
-- SAFE TO RE-RUN. Needs 0019 (plans) and 0038 (paid listing settings).
-- Spec: docs/decisions/pricing-model.md (decided by Sfiso, 6–7 Dec 2026). Code: includes/pricing_model.php.
--
-- Nothing changes for brokers or dealers when this runs: the new plans start NOT offered (is_active = 0) and
-- can't be offered until the new pricing goes live (a later phase adds the switch). The new settings are
-- hidden on /pricing and the Plan pages, and nothing enforces them yet.
--
-- 1. New plans:
--      broker_bronze   Bronze   R0      becomes the default (replacing Free) at go-live
--      broker_silver   Silver   R0      earned by audience or results, never bought
--      broker_gold     Gold     R0      earned by audience or results, never bought
--      business_elite  Elite    R4 500  Enterprise accounts move to it at go-live
--    Retired at go-live (left as they are now): broker Free, broker Pro (R99), broker Elite (R199),
--    business Enterprise.
-- 2. New business settings (INSERT IGNORE: values a superadmin changes later are kept):
--      max_execs          Free 1, Pro 15, Elite 30           (Enterprise unlimited, as today)
--      included_credits   Free 0, Pro 3 000, Elite 5 000     (1 credit = R0.50 of listing value)
--      topup_fee_pct      Free 0, Pro 20,  Elite 10          (% added to a credit top-up)
-- 3. The broker tiers' settings: 150 commission cars each; paid listings Bronze 0, Silver 25 000,
--    Gold 100 000; no limit on dealerships per desk (Silver's old limit of 50 is dropped); Gold chooses and
--    prices its paid listings. Full buyer demand: Silver and Gold, as on today's paid plans.
-- 4. Elite (business): one dealership, places paid listings, full buyer demand, no network features
--    (networks and VIP perks are retired in a later phase).
-- 5. Silver and Gold qualifying numbers, editable in Admin → Plans (a broker meets any one):
--      Silver: 50 000 followers, or 1 000 unique desk visitors, or 10 verified leads (last 90 days)
--      Gold:  100 000 followers, or 5 000 unique desk visitors, or 50 verified leads (last 90 days)
-- ============================================================

INSERT IGNORE INTO plans (code, audience, name, tagline, price_cents, is_default, is_active, sort_order) VALUES
    ('broker_bronze',  'broker',       'Bronze', 'Earn commission on up to 150 cars you choose.',                     0,      0, 0, 40),
    ('broker_silver',  'broker',       'Silver', 'Earned by your audience: dealers pay R0.50 a car to list on your desk.', 0,      0, 0, 50),
    ('broker_gold',    'broker',       'Gold',   'Earned by your results: set your own price and be listed first.',  0,      0, 0, 60),
    ('business_elite', 'organization', 'Elite',  'R4 500 a month, includes 5 000 listing credits.',                  450000, 0, 0, 40);

INSERT IGNORE INTO plan_limits (plan_id, limit_key, limit_value)
SELECT p.id, v.k, v.val
FROM plans p
JOIN (
              SELECT 'broker_bronze' AS code, 'max_desk_cars' AS k, 150 AS val
    UNION ALL SELECT 'broker_bronze',       'max_networks',        NULL
    UNION ALL SELECT 'broker_bronze',       'demand_detail',       0
    UNION ALL SELECT 'broker_bronze',       'max_pushed_cars',     0
    UNION ALL SELECT 'broker_bronze',       'max_push_dealers',    0
    UNION ALL SELECT 'broker_bronze',       'push_control',        0
    UNION ALL SELECT 'broker_silver',       'max_desk_cars',       150
    UNION ALL SELECT 'broker_silver',       'max_networks',        NULL
    UNION ALL SELECT 'broker_silver',       'demand_detail',       1
    UNION ALL SELECT 'broker_silver',       'max_pushed_cars',     25000
    UNION ALL SELECT 'broker_silver',       'max_push_dealers',    NULL
    UNION ALL SELECT 'broker_silver',       'push_control',        0
    UNION ALL SELECT 'broker_gold',         'max_desk_cars',       150
    UNION ALL SELECT 'broker_gold',         'max_networks',        NULL
    UNION ALL SELECT 'broker_gold',         'demand_detail',       1
    UNION ALL SELECT 'broker_gold',         'max_pushed_cars',     100000
    UNION ALL SELECT 'broker_gold',         'max_push_dealers',    NULL
    UNION ALL SELECT 'broker_gold',         'push_control',        1
    UNION ALL SELECT 'business_elite',      'max_dealerships',     1
    UNION ALL SELECT 'business_elite',      'max_network_brokers', NULL
    UNION ALL SELECT 'business_elite',      'can_invite_brokers',  0
    UNION ALL SELECT 'business_elite',      'vip_perks',           0
    UNION ALL SELECT 'business_elite',      'biz_demand_detail',   1
    UNION ALL SELECT 'business_elite',      'can_push',            1
    UNION ALL SELECT 'business_elite',      'max_execs',           30
    UNION ALL SELECT 'business_elite',      'included_credits',    5000
    UNION ALL SELECT 'business_elite',      'topup_fee_pct',       10
    UNION ALL SELECT 'business_pro',        'max_execs',           15
    UNION ALL SELECT 'business_pro',        'included_credits',    3000
    UNION ALL SELECT 'business_pro',        'topup_fee_pct',       20
    UNION ALL SELECT 'business_free',       'max_execs',           1
    UNION ALL SELECT 'business_free',       'included_credits',    0
    UNION ALL SELECT 'business_free',       'topup_fee_pct',       0
    UNION ALL SELECT 'business_enterprise', 'max_execs',           NULL
    UNION ALL SELECT 'business_enterprise', 'included_credits',    0
    UNION ALL SELECT 'business_enterprise', 'topup_fee_pct',       0
) v ON v.code = p.code;

INSERT IGNORE INTO platform_config (config_key, config_value) VALUES
    ('tier_silver_followers', '50000'),
    ('tier_silver_visitors',  '1000'),
    ('tier_silver_leads',     '10'),
    ('tier_gold_followers',   '100000'),
    ('tier_gold_visitors',    '5000'),
    ('tier_gold_leads',       '50');
