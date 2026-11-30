-- ============================================================
-- SalesDesk — 0033: one vehicle vocabulary (buyer experience phase 1)
--
-- SAFE TO RE-RUN. Plan: docs/decisions/buyer-experience.md. Code: includes/vehicle_vocab.php,
-- vocabulary: includes/data/vehicle-vocabulary.php. Run from Admin → Database updates.
--
-- The vocabulary itself (makes, models, body types and their usual spellings) ships as a PHP file.
-- This table holds the mappings a superadmin adds in Admin → Vehicle names for spellings the file
-- doesn't know yet:
--   kind       make | model | body_type
--   make       the canonical make a model mapping belongs to ('' for make and body_type rows)
--   raw_key    the spelling, reduced to letters and digits (how matching compares names)
--   raw_label  the spelling as it was first seen, for the admin list
--   canonical  the name to write instead (for "add as a new make / model": the spelling itself)
--
-- After the SQL, a PHP step (sdVocabBackfillMigration) rewrites existing cars to the vocabulary:
-- make, model (anything after a known model moves to the variant), and body type. Nothing else
-- changes, and a car's updated date is left as it was.
-- ============================================================

CREATE TABLE IF NOT EXISTS `vehicle_name_aliases` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `kind`        ENUM('make','model','body_type') NOT NULL,
    `make`        VARCHAR(60)  NOT NULL DEFAULT '',
    `raw_key`     VARCHAR(150) NOT NULL,
    `raw_label`   VARCHAR(150) NOT NULL,
    `canonical`   VARCHAR(150) NOT NULL,
    `created_by`  INT UNSIGNED NULL DEFAULT NULL,
    `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_vehicle_alias` (`kind`, `make`, `raw_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
