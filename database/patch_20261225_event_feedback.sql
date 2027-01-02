-- Event feedback forms (any event, landing or not): questions managed per event in the admin, answers collected at
-- /event/{slug}/feedback and evaluated on the admin "Geri bildirimler" screen (insights, contacts, Excel).
-- Nothing changes on the site until a form is switched on for an event. Safe to run twice.
-- (Keep this file free of semicolons except at the end of statements: apply_update.php splits on them.)
-- form_type: b2b (contact details always asked) or b2c (anonymous, contact only when the visitor asks for it).
-- contact_fields: which contact fields are asked (required / optional / hidden). questions_json: the questions in order.
-- opens_on / closes_on: empty = from the first event day / until 30 days after the last one.
CREATE TABLE IF NOT EXISTS `event_feedback_forms` (
    `event_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `form_type` VARCHAR(4) NOT NULL DEFAULT 'b2b',
    `title` VARCHAR(160) DEFAULT NULL,
    `intro` VARCHAR(600) DEFAULT NULL,
    `opens_on` DATE DEFAULT NULL,
    `closes_on` DATE DEFAULT NULL,
    `show_on_event` TINYINT(1) NOT NULL DEFAULT 1,
    `expected_count` INT UNSIGNED DEFAULT NULL,
    `contact_fields` TEXT DEFAULT NULL,
    `questions_json` MEDIUMTEXT DEFAULT NULL,
    `consent_text` TEXT DEFAULT NULL,
    `notify_to` TEXT DEFAULT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`event_id`) REFERENCES `events`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- answers_json: [{id, label, type, value}] with the question text as it was asked (value: number, text or list).
-- follow_up: the visitor asked to be contacted or picked an answer marked for follow-up (e.g. "host an event: yes").
-- consent: the exact consent text ticked (empty = no contact details given).
CREATE TABLE IF NOT EXISTS `event_feedback` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `event_id` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL,
    `answers_json` MEDIUMTEXT DEFAULT NULL,
    `rating` TINYINT UNSIGNED DEFAULT NULL,
    `nps` TINYINT UNSIGNED DEFAULT NULL,
    `follow_up` TINYINT(1) NOT NULL DEFAULT 0,
    `full_name` VARCHAR(200) DEFAULT NULL,
    `email` VARCHAR(200) DEFAULT NULL,
    `phone` VARCHAR(60) DEFAULT NULL,
    `institution` VARCHAR(200) DEFAULT NULL,
    `specialty` VARCHAR(200) DEFAULT NULL,
    `country_code` VARCHAR(5) DEFAULT NULL,
    `consent` TEXT DEFAULT NULL,
    `lang` VARCHAR(8) DEFAULT NULL,
    `visitor_country` VARCHAR(2) DEFAULT NULL,
    `utm_source` VARCHAR(100) DEFAULT NULL,
    `utm_medium` VARCHAR(100) DEFAULT NULL,
    `utm_campaign` VARCHAR(150) DEFAULT NULL,
    `status` VARCHAR(10) NOT NULL DEFAULT 'new',
    `note` VARCHAR(1000) DEFAULT NULL,
    `mail_error` TEXT DEFAULT NULL,
    INDEX `idx_fb_event` (`event_id`, `created_at`),
    INDEX `idx_fb_email` (`email`),
    FOREIGN KEY (`event_id`) REFERENCES `events`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
