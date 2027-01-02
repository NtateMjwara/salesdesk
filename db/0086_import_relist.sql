-- ============================================================
-- SalesDesk — 0086: Cars that come back to a dealer group's site go back on sale (2 Jan 2027)
--
-- SAFE TO RE-RUN. Code: includes/import_sold.php. Spec: docs/decisions/brand-importers.md, "Cars that come back".
--
-- 1. cars.import_sold_at: an importer (not a person) marked the car sold, because it had left the dealer group's site.
--    Set together with sold_at, to the same time. If the car is on the site again, the import puts it back on sale.
--    A sale by a person sets sold_at on its own, so the two differ and the car stays sold.
-- 2. After this, sdImportSoldBackfill() fills it in for cars importers marked sold earlier, from the audit log. The next
--    stock run puts back the ones that are still on the dealer group's site.
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'import_sold_at') = 0,
    'ALTER TABLE `cars` ADD COLUMN `import_sold_at` DATETIME NULL DEFAULT NULL COMMENT ''0086: an importer marked it sold (same time as sold_at): it goes back on sale if it returns to the site''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SELECT '0086 applied — cars that come back to a dealer group''s site go back on sale' AS result;
