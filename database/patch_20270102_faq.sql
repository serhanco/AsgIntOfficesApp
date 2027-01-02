-- Frequently asked questions (SSS) in the database: managed in admin › SSS, shown on office pages.
-- * faq_items: one question (where it is shown, topic, optional yes/no badge, country version of a general question).
-- * faq_translations: the question and answer in each site language, with a review status.
-- * faq_targets: show or hide a question for one office or a whole country.
-- Nothing changes on the site when this runs: office pages keep the five questions from the language files until
-- the ready-made question set is loaded and "Sitede göster" is switched on in admin › SSS.
-- Every statement is safe to run twice. (Keep this file free of semicolons except at the end of statements: apply_update.php splits on them.)

CREATE TABLE IF NOT EXISTS `faq_items` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(64) NOT NULL,
    `topic` VARCHAR(20) NOT NULL DEFAULT 'office',
    `audience` VARCHAR(3) NOT NULL DEFAULT 'b2c',
    `scope` VARCHAR(8) NOT NULL DEFAULT 'all',
    `replaces_id` INT UNSIGNED DEFAULT NULL,
    `short_answer` VARCHAR(3) DEFAULT NULL,
    `sort_order` INT NOT NULL DEFAULT 100,
    `is_active` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_faq_code` (`code`),
    INDEX `idx_faq_active` (`is_active`, `sort_order`),
    FOREIGN KEY (`replaces_id`) REFERENCES `faq_items`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `faq_translations` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `faq_id` INT UNSIGNED NOT NULL,
    `lang` VARCHAR(5) NOT NULL,
    `question` VARCHAR(300) NOT NULL,
    `answer` TEXT NOT NULL,
    `status` VARCHAR(8) NOT NULL DEFAULT 'draft',
    `source_hash` CHAR(40) DEFAULT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_faq_lang` (`faq_id`, `lang`),
    FOREIGN KEY (`faq_id`) REFERENCES `faq_items`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `faq_targets` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `faq_id` INT UNSIGNED NOT NULL,
    `office_id` INT UNSIGNED DEFAULT NULL,
    `country_code` VARCHAR(5) DEFAULT NULL,
    `mode` VARCHAR(4) NOT NULL DEFAULT 'show',
    FOREIGN KEY (`faq_id`) REFERENCES `faq_items`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`office_id`) REFERENCES `offices`(`id`) ON DELETE CASCADE,
    INDEX `idx_faq_target_faq` (`faq_id`),
    INDEX `idx_faq_target_office` (`office_id`),
    INDEX `idx_faq_target_country` (`country_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
