-- ============================================================
-- SalesDesk — 0037: Buyer demand plan setting
--
-- SAFE TO RE-RUN. Needs 0019 (plans). Spec: docs/decisions/buyer-experience.md §Buyer demand.
--
-- Anonymous buyer demand from car requests (0036) is shown to dealers and brokers.
-- Free plans see the top 3 groups; paid plans see the full report. Two plan settings
-- (Admin → Plans can change them per plan):
--   demand_detail       brokers     Free 0, Pro 1
--   biz_demand_detail   businesses  Free 0, Pro 1, Enterprise 1
-- INSERT IGNORE: a value a superadmin has since changed in Admin → Plans is kept.
-- ============================================================

INSERT IGNORE INTO plan_limits (plan_id, limit_key, limit_value)
SELECT p.id, v.k, v.val
FROM plans p
JOIN (
              SELECT 'broker_free' AS code, 'demand_detail' AS k, 0 AS val
    UNION ALL SELECT 'broker_pro',          'demand_detail',       1
    UNION ALL SELECT 'business_free',       'biz_demand_detail',   0
    UNION ALL SELECT 'business_pro',        'biz_demand_detail',   1
    UNION ALL SELECT 'business_enterprise', 'biz_demand_detail',   1
) v ON v.code = p.code;
