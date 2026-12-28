-- ============================================================
-- SalesDesk — 0080: New dealer prices (decided by Sfiso, 28 Dec 2026)
--
-- SAFE TO RE-RUN. Run 0079 first. Spec: docs/decisions/pricing-model.md, "Prices from 28 December 2026".
--
--   Pro    R10 000 a month, includes 10 000 listing credits (R5 000 of credit; SalesDesk keeps R5 000)
--   Elite  R20 000 a month, includes 20 000 listing credits (R10 000 of credit; SalesDesk keeps R10 000)
-- 1 credit stays R0.50; sales exec seats and top-up fees stay as they are.
--
-- Only changes a plan that is still at its old price, so a price edited later in Admin -> Plans is never put back.
-- An invoice already issued keeps its price and its credits. Businesses on a paid plan are told by the PHP step that
-- follows this file: the new price applies from their next invoice.
-- ============================================================

UPDATE plan_limits l JOIN plans p ON p.id = l.plan_id
   SET l.limit_value = 10000
 WHERE p.code = 'business_pro' AND p.price_cents = 300000 AND l.limit_key = 'included_credits';

UPDATE plan_limits l JOIN plans p ON p.id = l.plan_id
   SET l.limit_value = 20000
 WHERE p.code = 'business_elite' AND p.price_cents = 450000 AND l.limit_key = 'included_credits';

UPDATE plans SET price_cents = 1000000, tagline = 'R10 000 a month, includes 10 000 listing credits.', updated_at = NOW()
 WHERE code = 'business_pro' AND price_cents = 300000;

UPDATE plans SET price_cents = 2000000, tagline = 'R20 000 a month, includes 20 000 listing credits.', updated_at = NOW()
 WHERE code = 'business_elite' AND price_cents = 450000;
