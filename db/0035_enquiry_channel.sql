-- SalesDesk 0035 — buyer experience phase 3: how a buyer enquired, and fast "similar cars" lookups (30 Nov 2026).
-- Safe to run more than once.

-- leads.enquiry_channel: 'form' (the enquiry form) or 'whatsapp' (the buyer chose WhatsApp: the lead is saved
-- first, then WhatsApp opens to the sales exec working it, or the dealer). NULL = before 0035.
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'enquiry_channel') = 0,
    'ALTER TABLE `leads` ADD COLUMN `enquiry_channel` VARCHAR(20) NULL DEFAULT NULL AFTER `buyer_message`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- Similar cars for price context: same make and model, close year.
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'cars' AND INDEX_NAME = 'idx_car_make_model_year') = 0,
    'ALTER TABLE `cars` ADD INDEX `idx_car_make_model_year` (`make`, `model`, `year`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
