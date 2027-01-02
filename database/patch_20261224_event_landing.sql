-- Special event landing pages (Oman IJC format): an event can switch to a full landing page at its own /event/{slug} address,
-- with hero, speakers, day-by-day program, registration form and e-mail notification. Registrations are kept per event.
-- Nothing changes on the site until a landing page is switched on in the admin. Safe to run twice.
-- (Keep this file free of semicolons except at the end of statements: apply_update.php splits on them.)
-- theme: the look ('ijc' dark, 'light' editorial), same content and form. form_fields: which standard fields are asked (required / optional / hidden), form_questions: the event's own extra questions.
CREATE TABLE IF NOT EXISTS `event_landing` (
    `event_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `accent` VARCHAR(12) NOT NULL DEFAULT 'gold',
    `theme` VARCHAR(12) NOT NULL DEFAULT 'ijc',
    `subtitle` VARCHAR(255) DEFAULT NULL,
    `lead_text` TEXT DEFAULT NULL,
    `hero_image` VARCHAR(500) DEFAULT NULL,
    `side_image` VARCHAR(500) DEFAULT NULL,
    `partner_logo` VARCHAR(500) DEFAULT NULL,
    `speakers_title` VARCHAR(160) DEFAULT NULL,
    `speakers_lead` VARCHAR(255) DEFAULT NULL,
    `speakers_json` MEDIUMTEXT DEFAULT NULL,
    `program_title` VARCHAR(160) DEFAULT NULL,
    `program_lead` VARCHAR(255) DEFAULT NULL,
    `program_text` MEDIUMTEXT DEFAULT NULL,
    `form_mode` VARCHAR(8) NOT NULL DEFAULT 'on',
    `form_type` VARCHAR(4) NOT NULL DEFAULT 'b2b',
    `form_countries` TEXT DEFAULT NULL,
    `form_fields` TEXT DEFAULT NULL,
    `form_questions` MEDIUMTEXT DEFAULT NULL,
    `form_title` VARCHAR(160) DEFAULT NULL,
    `form_lead` VARCHAR(255) DEFAULT NULL,
    `consent_text` TEXT DEFAULT NULL,
    `notify_to` TEXT DEFAULT NULL,
    `notify_cc` TEXT DEFAULT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`event_id`) REFERENCES `events`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- phase: 'register' (before the event ends) or 'stay' (after it ended: "stay in touch" for future events).
-- consent: the exact consent text the visitor ticked. answers_json: the event's own extra questions with the answers
-- (question text kept with each answer). mail_error: empty = notification sent.
CREATE TABLE IF NOT EXISTS `event_registrations` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `event_id` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL,
    `full_name` VARCHAR(200) NOT NULL,
    `email` VARCHAR(200) DEFAULT NULL,
    `phone` VARCHAR(60) DEFAULT NULL,
    `institution` VARCHAR(200) DEFAULT NULL,
    `country_code` VARCHAR(5) DEFAULT NULL,
    `phase` VARCHAR(8) NOT NULL DEFAULT 'register',
    `lang` VARCHAR(8) DEFAULT NULL,
    `visitor_country` VARCHAR(2) DEFAULT NULL,
    `utm_source` VARCHAR(100) DEFAULT NULL,
    `utm_medium` VARCHAR(100) DEFAULT NULL,
    `utm_campaign` VARCHAR(150) DEFAULT NULL,
    `consent` TEXT DEFAULT NULL,
    `answers_json` MEDIUMTEXT DEFAULT NULL,
    `status` VARCHAR(10) NOT NULL DEFAULT 'new',
    `note` VARCHAR(1000) DEFAULT NULL,
    `mail_error` TEXT DEFAULT NULL,
    INDEX `idx_reg_event` (`event_id`, `created_at`),
    INDEX `idx_reg_status` (`status`),
    FOREIGN KEY (`event_id`) REFERENCES `events`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
