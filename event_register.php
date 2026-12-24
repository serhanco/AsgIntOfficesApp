<?php
/**
 * Registration form of a special event landing page (POST /api/event-register).
 * Stores the entry first (event_registrations), then mails the organizers; a mail failure never loses an entry
 * (the error is kept with it and shown in the admin). Answers JSON to the page script, or redirects back
 * (?kayit=ok / ?kayit=hata) when the browser posted the form without JavaScript.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

$wantsJson = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
$backUrl = '';

function reg_done(int $code, string $status, array $extra = []): void {
    global $wantsJson, $backUrl;
    if ($wantsJson || $backUrl === '') {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $status === 'ok'] + $extra);
    } else {
        header('Location: ' . $backUrl . (strpos($backUrl, '?') === false ? '?' : '&') . 'kayit=' . ($status === 'ok' ? 'ok' : 'hata') . '#register', true, 303);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') reg_done(405, 'error');

// Only our own pages may post here
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '' && strcasecmp((string)parse_url($origin, PHP_URL_HOST), (string)parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) !== 0) {
    reg_done(403, 'error');
}

$str = function (string $k, int $max): string {
    $v = $_POST[$k] ?? '';
    $v = is_string($v) ? preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) : '';
    return mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v)), 0, $max);
};

$slug = preg_replace('/[^a-z0-9-]/', '', $str('event', 190));
$event = $slug !== '' ? getEventBySlug($slug) : null;
$landing = $event ? getEventLanding((int)$event['id']) : null;
if (!$event || !$landing || !$landing['is_enabled'] || $landing['form_mode'] !== 'on') reg_done(404, 'error');
$backUrl = $event['url'];
// Same language as the page the visitor filled in (country names, the consent text that is stored)
$pageLang = $str('page_lang', 8);
if ($pageLang !== '') setPageLang($pageLang);

if ($str('website', 50) !== '') reg_done(200, 'ok'); // honeypot: pretend success so bots move on

$modes = landingFieldModes($landing);
$reg = [
    'full_name'   => $str('full_name', 200),
    'email'       => $modes['email'] !== 'hidden' ? $str('email', 200) : '',
    'phone'       => $modes['phone'] !== 'hidden' ? $str('phone', 60) : '',
    'institution' => $modes['institution'] !== 'hidden' ? $str('institution', 200) : '',
    'country'     => $modes['country'] !== 'hidden' ? strtolower($str('country', 5)) : '',
];
$bad = [];
if ($reg['full_name'] === '') $bad[] = 'full_name';
foreach ($modes as $f => $mode) {
    if ($mode === 'required' && $reg[$f] === '') $bad[] = $f;
}
if ($reg['email'] !== '' && !filter_var($reg['email'], FILTER_VALIDATE_EMAIL)) $bad[] = 'email';
if ($reg['phone'] !== '' && strlen(preg_replace('/\D/', '', $reg['phone'])) < 6) $bad[] = 'phone';
$lang = langHtml();
$countryOptions = landingCountryOptions($landing, $event, $GLOBALS['current_lang'] ?? 'en');
if ($reg['country'] !== '' && !isset($countryOptions[$reg['country']])) $bad[] = 'country';

// The event's own questions: answers are kept together with the question text as it was asked
$answers = [];
$posted = is_array($_POST['q'] ?? null) ? $_POST['q'] : [];
foreach ($landing['questions'] as $q) {
    $raw = $posted[$q['id']] ?? '';
    $raw = is_string($raw) ? trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $raw)) : '';
    $val = '';
    switch ($q['type']) {
        case 'textarea': $val = mb_substr(preg_replace("/\R{3,}/u", "\n\n", str_replace("\r\n", "\n", $raw)), 0, 2000); break;
        case 'select':
        case 'radio':    $val = in_array($raw, $q['options'], true) ? $raw : ''; if ($raw !== '' && $val === '') $bad[] = 'q[' . $q['id'] . ']'; break;
        case 'checkbox': $val = $raw === 'yes' ? 'yes' : ''; break;
        default:         $val = mb_substr(preg_replace('/\s+/u', ' ', $raw), 0, 300);
    }
    if ($q['required'] && $val === '') $bad[] = 'q[' . $q['id'] . ']';
    if ($val !== '') $answers[] = ['id' => $q['id'], 'label' => $q['label'], 'type' => $q['type'], 'value' => $val];
}
if (($_POST['consent'] ?? '') !== 'yes') $bad[] = 'consent';
if ($bad) reg_done(422, 'error', ['fields' => array_values(array_unique($bad))]);

// At most 20 per hour per connection (people at one venue or hotel often share one Wi-Fi address)
$rl = sys_get_temp_dir() . '/asg_evreg_' . hash('sha256', client_ip() . (defined('APP_SECRET') ? APP_SECRET : ''));
$times = array_filter((array)json_decode((string)@file_get_contents($rl), true), fn($t) => is_int($t) && $t > time() - 3600);
if (count($times) >= 20) reg_done(429, 'error');
$times[] = time();
@file_put_contents($rl, json_encode(array_values($times)), LOCK_EX);

$phase = $event['status'] === 'past' ? 'stay' : 'register';
$visitorCc = strtoupper((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''));
$visitorCc = preg_match('/^[A-Z]{2}$/', $visitorCc) ? $visitorCc : '';
$utm = [];
foreach (['utm_source' => 100, 'utm_medium' => 100, 'utm_campaign' => 150] as $k => $max) $utm[$k] = $str($k, $max);
$consent = landingConsentText($landing);
$now = gmdate('Y-m-d H:i:s');

$db = getDb();
try {
    $db->prepare("INSERT INTO event_registrations (event_id, created_at, full_name, email, phone, institution, country_code, phase, lang, visitor_country,
                  utm_source, utm_medium, utm_campaign, consent, answers_json, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'new')")
       ->execute([(int)$event['id'], $now, $reg['full_name'], $reg['email'] ?: null, $reg['phone'] ?: null, $reg['institution'] ?: null,
                  $reg['country'] ?: null, $phase, mb_substr($lang, 0, 8), $visitorCc ?: null,
                  $utm['utm_source'] ?: null, $utm['utm_medium'] ?: null, $utm['utm_campaign'] ?: null, $consent,
                  $answers ? json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);
    $id = (int)$db->lastInsertId();
} catch (\Throwable $e) {
    error_log('event registration store failed: ' . $e->getMessage());
    reg_done(503, 'error');
}

// Notify the organizers: the event's own addresses + the copy address set once in Ayarlar
require_once __DIR__ . '/includes/mailer.php';
$to = landingEmailList((string)$landing['notify_to']);
$cc = array_values(array_diff(array_merge(landingEmailList((string)$landing['notify_cc']), landingEmailList(mailSetting('mail_cc_all'))), $to));
$mailError = '';
if ($to || $cc) {
    $istanbul = (new DateTime($now, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('d.m.Y H:i');
    $countryName = $reg['country'] === 'zz' ? 'Other' : ($reg['country'] !== '' ? landingCountryName($reg['country'], 'en') : '');
    $who = $reg['full_name'] . ($reg['institution'] !== '' ? ' (' . $reg['institution'] . ')' : '');
    $isStay = $phase === 'stay';
    $source = trim(implode(' / ', array_filter([$utm['utm_source'], $utm['utm_medium'], $utm['utm_campaign']])));
    $rows = [
        ['Event', $event['title']],
        ['Full name', $reg['full_name']],
        ['Email', $reg['email']],
        ['Phone', $reg['phone']],
        ['Institution', $reg['institution']],
        ['Country', $countryName],
    ];
    foreach ($answers as $a) $rows[] = [$a['label'], $a['type'] === 'checkbox' ? 'Yes' : str_replace("\n", ' / ', $a['value'])];
    $rows = [...$rows,
        ['Page language', strtoupper($lang)],
        ['Visitor location', $visitorCc !== '' ? landingCountryName($visitorCc, 'en') : ''],
        ['Source (UTM)', $source],
        ['Received (Istanbul)', $istanbul],
    ];
    $subject = ($isStay ? 'New contact request: ' : 'New registration: ') . $who . ' · ' . $event['title'];
    $intro = $isStay
        ? 'A new contact request (future events and collaborations) was submitted on the event page.'
        : 'A new registration was submitted on the event page.';
    $dates = $event['start'] ? v2DateTextPlain($event['start'], $event['end']) : '';
    $html = mailLayout($event['title'], $isStay ? 'New contact request' : 'New registration', $intro, $rows,
        $reg['email'] !== '' ? 'Reply to this email to answer the sender directly.' : '',
        trim($dates . ' · acibadem.world', ' ·'), 'Open registrations', getBaseUrl() . '/admin/event_registrations.php?event=' . (int)$event['id']);
    $text = implode("\n", array_map(fn($r) => $r[0] . ': ' . $r[1], array_filter($rows, fn($r) => (string)$r[1] !== '')));
    $mailError = sendSiteMail($to, $cc, $subject, $html, $text, $reg['email'] !== '' ? [$reg['email'], $reg['full_name']] : null);
} else {
    $mailError = 'Bildirim adresi girilmemiş.';
}
try {
    $db->prepare("UPDATE event_registrations SET mail_error = ? WHERE id = ?")->execute([$mailError !== '' ? $mailError : null, $id]);
} catch (\Throwable $e) {
    error_log('could not store mail status: ' . $e->getMessage());
}
reg_done(200, 'ok');

/** "11–12 Dec 2026" in English for the mail footer. */
function v2DateTextPlain(string $start, ?string $end): string {
    $s = strtotime($start);
    $e = $end ? strtotime($end) : $s;
    if (date('Y-m', $s) === date('Y-m', $e)) return date('j', $s) . (date('j', $e) !== date('j', $s) ? '–' . date('j', $e) : '') . ' ' . date('M Y', $s);
    return date('j M', $s) . ' – ' . date('j M Y', $e);
}
