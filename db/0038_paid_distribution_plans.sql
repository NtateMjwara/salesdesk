-- ============================================================
-- SalesDesk — 0038: Paid distribution, step 1: the Elite plan and push settings
--
-- SAFE TO RE-RUN. Needs 0019 (plans). Spec: docs/decisions/paid-distribution.md.
--
-- 1. The Elite broker plan, R199/month. It starts NOT offered (is_active = 0): paid pushing
--    isn't built yet, so Elite and the push settings stay off /pricing and the Plan pages.
--    Launching paid distribution = ticking "Offered" on Elite in Admin → Plans.
-- 2. New plan settings (INSERT IGNORE: values a superadmin changes later are kept):
--      max_pushed_cars   brokers     Free 0, Pro 25 000, Elite unlimited
--      max_push_dealers  brokers     Free 0, Pro 50,     Elite unlimited
--      push_control      brokers     Free 0, Pro 0,      Elite 1 (sets own price, chooses pushes, listed first)
--      can_push          businesses  Free 0, Pro 1,      Enterprise 1
--    Elite also gets everything Pro has: unlimited desk cars and networks, full buyer demand.
-- 3. Enterprise R12 000 → R4 500 (Sfiso, 1 Dec 2026), only if it's still at the old R12 000
--    (a price already changed in Admin → Plans is left alone).
-- ============================================================

INSERT IGNORE INTO plans (code, audience, name, tagline, price_cents, is_default, is_active, sort_order) VALUES
    ('broker_elite', 'broker', 'Elite', 'Set your own push price and choose what goes on your desk.', 19900, 0, 0, 30);

INSERT IGNORE INTO plan_limits (plan_id, limit_key, limit_value)
SELECT p.id, v.k, v.val
FROM plans p
JOIN (
              SELECT 'broker_free' AS code, 'max_pushed_cars' AS k, 0 AS val
    UNION ALL SELECT 'broker_free',         'max_push_dealers',    0
    UNION ALL SELECT 'broker_free',         'push_control',        0
    UNION ALL SELECT 'broker_pro',          'max_pushed_cars',     25000
    UNION ALL SELECT 'broker_pro',          'max_push_dealers',    50
    UNION ALL SELECT 'broker_pro',          'push_control',        0
    UNION ALL SELECT 'broker_elite',        'max_pushed_cars',     NULL
    UNION ALL SELECT 'broker_elite',        'max_push_dealers',    NULL
    UNION ALL SELECT 'broker_elite',        'push_control',        1
    UNION ALL SELECT 'broker_elite',        'max_desk_cars',       NULL
    UNION ALL SELECT 'broker_elite',        'max_networks',        NULL
    UNION ALL SELECT 'broker_elite',        'demand_detail',       1
    UNION ALL SELECT 'business_free',       'can_push',            0
    UNION ALL SELECT 'business_pro',        'can_push',            1
    UNION ALL SELECT 'business_enterprise', 'can_push',            1
) v ON v.code = p.code;

UPDATE plans SET price_cents = 450000, updated_at = NOW()
WHERE code = 'business_enterprise' AND price_cents = 1200000;
