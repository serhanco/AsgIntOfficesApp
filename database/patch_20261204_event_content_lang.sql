-- Language an event's own texts (title, description) are written in: en, tr, az, ru, ar … (one of the 17 site languages).
-- Search engines are then shown the event page only in that language (canonical, hreflang, sitemap), visitors can
-- still open it with any site language. Empty: the language is guessed from the text, as before the patch.
-- Safe to run twice. (Keep this file free of semicolons except at the end of statements: apply_update.php splits on them.)
SET @add_content_lang = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE events ADD COLUMN content_lang VARCHAR(5) NULL AFTER meta_description', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'events' AND COLUMN_NAME = 'content_lang');
PREPARE add_content_lang_stmt FROM @add_content_lang;
EXECUTE add_content_lang_stmt;
DEALLOCATE PREPARE add_content_lang_stmt;
