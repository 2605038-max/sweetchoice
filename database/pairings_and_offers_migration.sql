-- Sweet Choice - Unified Special Offers (Individual Product Sales) & Meaningful Cake-Drink Pairings Migration
-- Idempotent migration script.

-- 1. Add Individual Product Sale (Special Offer) columns to products
SET @col_sale_price = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'sale_price');
SET @sql_sp1 = IF(@col_sale_price = 0, 'ALTER TABLE products ADD COLUMN sale_price INT NULL DEFAULT NULL COMMENT ''Special Offer individual sale price in JPY (< price)'' AFTER price', 'SELECT 1');
PREPARE s1 FROM @sql_sp1; EXECUTE s1; DEALLOCATE PREPARE s1;

SET @col_is_offer = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'is_special_offer');
SET @sql_sp2 = IF(@col_is_offer = 0, 'ALTER TABLE products ADD COLUMN is_special_offer TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = active individual Special Offer'' AFTER sale_price', 'SELECT 1');
PREPARE s2 FROM @sql_sp2; EXECUTE s2; DEALLOCATE PREPARE s2;

SET @col_sale_start = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'sale_starts_at');
SET @sql_sp3 = IF(@col_sale_start = 0, 'ALTER TABLE products ADD COLUMN sale_starts_at DATETIME NULL DEFAULT NULL AFTER is_special_offer', 'SELECT 1');
PREPARE s3 FROM @sql_sp3; EXECUTE s3; DEALLOCATE PREPARE s3;

SET @col_sale_end = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'sale_ends_at');
SET @sql_sp4 = IF(@col_sale_end = 0, 'ALTER TABLE products ADD COLUMN sale_ends_at DATETIME NULL DEFAULT NULL AFTER sale_starts_at', 'SELECT 1');
PREPARE s4 FROM @sql_sp4; EXECUTE s4; DEALLOCATE PREPARE s4;

-- 2. Add Bundle Discount & Pairing Note columns to product_pairings
SET @col_bundle_amt = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_pairings' AND COLUMN_NAME = 'bundle_discount_amount');
SET @sql_pp1 = IF(@col_bundle_amt = 0, 'ALTER TABLE product_pairings ADD COLUMN bundle_discount_amount INT NULL DEFAULT NULL COMMENT ''Optional fixed JPY bundle discount when both paired items are in cart'' AFTER custom_discount_percent', 'SELECT 1');
PREPARE s5 FROM @sql_pp1; EXECUTE s5; DEALLOCATE PREPARE s5;

SET @col_note_en = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_pairings' AND COLUMN_NAME = 'pairing_note_en');
SET @sql_pp2 = IF(@col_note_en = 0, 'ALTER TABLE product_pairings ADD COLUMN pairing_note_en VARCHAR(255) NULL DEFAULT NULL AFTER bundle_discount_amount', 'SELECT 1');
PREPARE s6 FROM @sql_pp2; EXECUTE s6; DEALLOCATE PREPARE s6;

SET @col_note_ja = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_pairings' AND COLUMN_NAME = 'pairing_note_ja');
SET @sql_pp3 = IF(@col_note_ja = 0, 'ALTER TABLE product_pairings ADD COLUMN pairing_note_ja VARCHAR(255) NULL DEFAULT NULL AFTER pairing_note_en', 'SELECT 1');
PREPARE s7 FROM @sql_pp3; EXECUTE s7; DEALLOCATE PREPARE s7;

-- 3. Update shop_settings pairing descriptions for bundle discount clarity
INSERT INTO shop_settings (setting_key, setting_value, description)
VALUES
    ('pairing_discount_percent', '10', 'Default bundle discount percentage applied to the paired drink when both paired items are in cart'),
    ('pairing_discount_enabled', '1', 'Global master switch for cake & drink pairing bundle discounts (1 = enabled, 0 = disabled)')
ON DUPLICATE KEY UPDATE
    description = VALUES(description);
