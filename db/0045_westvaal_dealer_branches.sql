-- ============================================================
-- SalesDesk — 0045: a Westvaal dealership can hold several Westvaal branches
--
-- SAFE TO RE-RUN. Code: includes/westvaal.php (sdWestvaalDealerBranches, sdWestvaalBranchClaimedBy,
-- sdWestvaalLinkBranches), includes/importers/WestvaalImporter.php, includes/westvaal_branches.php (consolidate by
-- town), app/admin/westvaal-branches.php. Decision: docs/decisions/brand-importers.md, "One Westvaal dealership per
-- town" (4 Dec 2026).
--
-- Westvaal's website lists each franchise department as its own branch ("Hyundai Westvaal Secunda", "Foton Westvaal
-- Secunda", "Isuzu Westvaal Secunda"), and until now each branch became its own SalesDesk dealership. Sfiso: they're
-- one dealership with several departments, so it should be "Westvaal Secunda", and the same for every town.
--
-- Until now a dealership's branch was worked out from its last Westvaal import (vehicle_imports.source_ref =
-- 'westvaal:<branch id>'), which allows only one. This table records each dealership's branches instead:
-- one row per branch, and a branch belongs to one dealership at most (the primary key), as before.
--
-- The INSERT below copies each Westvaal dealership's current branch (its last completed Westvaal import) into it.
-- It only adds rows that are missing, so running it again changes nothing.
--
-- dealer_importers also gets the commission for a dealership's NEW Westvaal cars. Until now the nightly job took it
-- from the dealership's newest Westvaal car; once departments are merged into one dealership, its newest car can be
-- one that came from a merged department, with that department's commission. The UPDATE fills it in from the
-- newest car, as the job did, for every Westvaal dealership that has none yet (so it runs before any merging).
-- The Import page sets it from then on (the default commission the dealership picks).
-- ============================================================

CREATE TABLE IF NOT EXISTS westvaal_dealer_branches (
    branch_hash  CHAR(40)     NOT NULL COMMENT 'NetDirector location id (westvaal_stock.branch_hash)',
    dealer_id    INT UNSIGNED NOT NULL COMMENT 'The SalesDesk dealership that lists this branch''s cars',
    added_by     INT UNSIGNED NULL DEFAULT NULL COMMENT 'users.id; NULL for the nightly job or this migration',
    added_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (branch_hash),
    KEY idx_wdb_dealer (dealer_id),
    CONSTRAINT fk_wdb_dealer FOREIGN KEY (dealer_id) REFERENCES dealers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which Westvaal branches each SalesDesk dealership imports (0045)';

INSERT IGNORE INTO westvaal_dealer_branches (branch_hash, dealer_id, added_by, added_at)
SELECT SUBSTRING(vi.source_ref, 10), vi.dealer_id, NULL, COALESCE(vi.completed_at, vi.created_at)
FROM vehicle_imports vi
JOIN dealer_importers di ON di.dealer_id = vi.dealer_id AND di.importer_key = 'westvaal'
WHERE vi.id IN (
        SELECT MAX(v2.id) FROM vehicle_imports v2
        WHERE v2.source_platform = 'westvaal' AND v2.status = 'completed' AND v2.source_ref LIKE 'westvaal:%'
        GROUP BY v2.dealer_id
      )
  AND CHAR_LENGTH(vi.source_ref) = 49
  AND SUBSTRING(vi.source_ref, 10) REGEXP '^[0-9a-f]{40}$'
ORDER BY vi.id DESC;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_importers' AND COLUMN_NAME = 'default_commission_type') = 0,
    'ALTER TABLE `dealer_importers` ADD COLUMN `default_commission_type` ENUM(''fixed'',''percentage'') NULL DEFAULT NULL COMMENT ''Commission for new cars from this importer (0045)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_importers' AND COLUMN_NAME = 'default_commission_value') = 0,
    'ALTER TABLE `dealer_importers` ADD COLUMN `default_commission_value` DECIMAL(12,2) NULL DEFAULT NULL COMMENT ''Amount (R) or percentage for new cars; NULL = from the newest car (0045)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

UPDATE dealer_importers di
SET di.default_commission_type = (
        SELECT c.commission_type FROM cars c
        WHERE c.dealer_id = di.dealer_id AND c.source_platform = 'westvaal' AND c.commission_value > 0
        ORDER BY c.created_at DESC, c.id DESC LIMIT 1),
    di.default_commission_value = (
        SELECT c.commission_value FROM cars c
        WHERE c.dealer_id = di.dealer_id AND c.source_platform = 'westvaal' AND c.commission_value > 0
        ORDER BY c.created_at DESC, c.id DESC LIMIT 1)
WHERE di.importer_key = 'westvaal' AND di.default_commission_value IS NULL;
