<?php
/**
 * Counts a cookie bar choice (POST c=yes|no, sent by includes/consent-banner.php with sendBeacon).
 * Only a daily total per country and choice is stored (table consent_stats); nothing about the visitor.
 * Works as a no-op until database/patch_20261201_consent_stats.sql is applied.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

$c = (string)($_POST['c'] ?? '');
$sameHost = static function (string $url): bool {
    return $url === '' || strcasecmp((string)parse_url($url, PHP_URL_HOST), (string)parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) === 0;
};
// Our own cookie bar only: POST from our pages, by a visitor who is shown the bar and has just saved this same choice
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && $sameHost((string)($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '')))
    && ($c === 'yes' || $c === 'no') && consentChoice() === $c && showConsentUi()) {
    consentStatRecord($c);
}
http_response_code(204);
