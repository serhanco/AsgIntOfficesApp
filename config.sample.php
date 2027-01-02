<?php
// Copy this file to config.php and fill in your database credentials
define('DB_HOST', 'localhost');
define('DB_PORT', '3306');
define('DB_NAME', 'asg_offices');
define('DB_USER', 'root');
define('DB_PASS', '');
define('APP_SECRET', 'change-this-to-random-string');
define('APP_INSTALLED', false);
define('APP_URL', ''); // e.g. https://offices.example.com (no trailing slash)
// Optional: lets apply_update.php run via ?key=... without logging in to the admin panel.
// Leave empty to allow only admin login or the command line.
define('UPDATE_KEY', '');
// Optional: Google Analytics 4 measurement ID. Defaults to the production ID in includes/v2/header.php; set '' to turn the tag off.
// define('GA4_ID', 'G-XXXXXXXXXX');
// Optional: show the team status saved in the admin panel (default: everyone shows as online).
// define('TEAM_STATUS_LIVE', true);
// Optional: e-mail (SMTP) for special event landing form notifications. Normally set in admin
// Ayarlar → E-posta gönderimi; a value defined here wins over the admin field (e.g. keep the password here).
// define('SMTP_HOST', 'smtp.hostinger.com');
// define('SMTP_PORT', 587);
// define('SMTP_SECURE', 'tls'); // tls | ssl | none
// define('SMTP_USER', 'noreply@example.com');
// define('SMTP_PASS', '');
// define('MAIL_FROM', 'noreply@example.com');
// define('MAIL_FROM_NAME', 'Acıbadem International');
// define('MAIL_CC_ALL', 'marketing@example.com');
