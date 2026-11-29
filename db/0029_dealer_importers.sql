-- ============================================================
-- SalesDesk — 0029: Brand importers per dealership
--
-- SAFE TO RE-RUN. Code: includes/imports.php (the importer list), app/dealer/import.php (the Import hub),
-- Admin → Dealership → Platform controls (the switches).
--
-- Some importers only work for one brand's dealer platform (the first is Motus). A superadmin switches each
-- one on per dealership; one row here = that importer is on for that dealership. Turning it off deletes the
-- row (the audit log keeps who did what). Its verified sales execs then get it too.
--
-- The PHP step after this file switches Motus on for every dealership that has already imported from Motus,
-- so nobody loses access when this goes live. Before this migration, the Motus page works as it did before
-- (dealer side only).
-- ============================================================

CREATE TABLE IF NOT EXISTS `dealer_importers` (
  `dealer_id`          INT UNSIGNED NOT NULL,
  `importer_key`       VARCHAR(40)  NOT NULL COMMENT 'Key in SD_IMPORTERS (includes/imports.php), e.g. motus',
  `enabled_by_user_id` INT UNSIGNED NULL COMMENT 'Superadmin who switched it on; NULL = the 0029 backfill',
  `enabled_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`dealer_id`, `importer_key`),
  KEY `idx_dimp_key` (`importer_key`),
  KEY `idx_dimp_enabled_by` (`enabled_by_user_id`),
  CONSTRAINT `fk_dimp_dealer`     FOREIGN KEY (`dealer_id`)          REFERENCES `dealers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_dimp_enabled_by` FOREIGN KEY (`enabled_by_user_id`) REFERENCES `users` (`id`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
