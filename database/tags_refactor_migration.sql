-- Sweet Choice - Recommendation Tags Refactor Schema Migration
-- Additive migration: creates central `tags` and `product_tags` tables
-- while preserving the existing `products.tags` column for backward compatibility.

CREATE TABLE IF NOT EXISTS `tags` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name_en` VARCHAR(120) NOT NULL,
    `name_ja` VARCHAR(120) DEFAULT NULL,
    `slug` VARCHAR(120) NOT NULL,
    `category` ENUM('feeling', 'flavor', 'unassigned') NOT NULL DEFAULT 'unassigned',
    `is_active` TINYINT(1) NOT NULL DEFAULT 0,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_tags_slug` (`slug`),
    KEY `idx_tags_cat_active` (`category`, `is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_tags` (
    `product_id` INT NOT NULL,
    `tag_id` INT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`product_id`, `tag_id`),
    KEY `idx_product_tags_tag` (`tag_id`),
    CONSTRAINT `fk_product_tags_product`
        FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_product_tags_tag`
        FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
