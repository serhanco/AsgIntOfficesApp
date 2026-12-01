-- Cookie bar choices, counted per day, country and choice. No visitor data (no IP, cookie id or page).
-- Visitors who decline are not seen by Google Analytics at all. These counts show how many there are.
CREATE TABLE IF NOT EXISTS `consent_stats` (
    `day` DATE NOT NULL,
    `country` CHAR(2) NOT NULL DEFAULT '--',
    `choice` ENUM('yes','no') NOT NULL,
    `n` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`day`, `country`, `choice`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
