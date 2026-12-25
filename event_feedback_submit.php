<?php
/**
 * Answers of an event feedback form (POST /api/event-feedback).
 * Stores the answer first (event_feedback); when it needs a follow-up (the visitor asked to be contacted, or picked
 * an answer marked for follow-up such as "yes, let's organise an event") the organizers get an e-mail too.
 * A mail failure never loses an answer (the error is kept with it). Answers JSON to the page script, or redirects
 * back (?gonderildi=1 / 0) when the browser posted the form without JavaScript.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

$wantsJson = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
$backUrl = '';

function fb_done(int $code, bool $ok, array $extra = []): void {
    global $wantsJson, $backUrl;
    if ($wantsJson || $backUrl === '') {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok] + $extra);
    } else {
        header('Location: ' . $backUrl . '?gonderildi=' . ($ok ? '1' : '0'), true, 303);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fb_done(405, false);

// Only our own pages may post here
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '' && strcasecmp((string)parse_url($origin, PHP_URL_HOST), (string)parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) !== 0) {
    fb_done(403, false);
}

$str = function ($v, int $max): string {
    $v = is_string($v) ? preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) : '';
    return mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v)), 0, $max);
};
$post = fn(string $k, int $max) => $str($_POST[$k] ?? '', $max);

$slug = preg_replace('/[^a-z0-9-]/', '', $post('event', 190));
$event = $slug !== '' ? getEventBySlug($slug) : null;
$form = $event && feedbackReady() ? getEventFeedbackForm((int)$event['id']) : null;
if (!$event || !$form || !$form['is_enabled'] || !$form['questions'] || feedbackState($form, $event) !== 'open') fb_done(404, false);
$backUrl = feedbackUrl($event);
$pageLang = $post('page_lang', 8);
if ($pageLang !== '') setPageLang($pageLang);

if ($post('website', 50) !== '') fb_done(200, true); // honeypot: pretend success so bots move on

// Questions: answers are kept with the question text as it was asked
$bad = [];
$answers = [];
$rating = $nps = null;
$followUp = false;
$posted = is_array($_POST['q'] ?? null) ? $_POST['q'] : [];
foreach ($form['questions'] as $q) {
    $raw = $posted[$q['id']] ?? '';
    $val = null;
    switch ($q['type']) {
        case 'rating':
        case 'nps':
            [$min, $max] = $q['type'] === 'rating' ? [1, 5] : [0, 10];
            $s = is_string($raw) ? trim($raw) : '';
            if ($s !== '' && ctype_digit($s) && (int)$s >= $min && (int)$s <= $max) $val = (int)$s;
            elseif ($s !== '') $bad[] = 'q[' . $q['id'] . ']';
            break;
        case 'radio':
        case 'select':
            $s = $str($raw, 200);
            if ($s !== '' && in_array($s, $q['options'], true)) $val = $s;
            elseif ($s !== '') $bad[] = 'q[' . $q['id'] . ']';
            break;
        case 'multi':
            $picked = array_values(array_intersect($q['options'], array_map(fn($x) => $str($x, 200), is_array($raw) ? $raw : [])));
            if ($picked) $val = $picked;
            break;
        case 'textarea':
            $s = is_string($raw) ? trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', str_replace("\r\n", "\n", $raw))) : '';
            $s = mb_substr(preg_replace("/\n{3,}/u", "\n\n", $s), 0, 2000);
            if ($s !== '') $val = $s;
            break;
        default:
            $s = $str($raw, 300);
            if ($s !== '') $val = $s;
    }
    if ($val === null) {
        if ($q['required']) $bad[] = 'q[' . $q['id'] . ']';
        continue;
    }
    if ($q['type'] === 'rating' && $rating === null) $rating = $val;
    if ($q['type'] === 'nps' && $nps === null) $nps = $val;
    // An answer marked for follow-up in the admin (e.g. "Yes, let's organise an event") asks for a call back
    foreach ((array)$val as $v) {
        $i = array_search($v, $q['options'], true);
        if ($i !== false && !empty($q['flags'][$i])) $followUp = true;
    }
    $answers[] = ['id' => $q['id'], 'label' => $q['label'], 'type' => $q['type'], 'value' => $val];
}

// Contact details: B2B always with the answers, B2C only after "I'd like to talk to a specialist"
$modes = feedbackFieldModes($form);
$withContact = feedbackContactMode($form) === 'always' || ($_POST['optin'] ?? '') === 'yes';
$c = ['full_name' => '', 'institution' => '', 'specialty' => '', 'email' => '', 'phone' => '', 'country' => ''];
if ($withContact) {
    foreach ($c as $k => $_) {
        if ($modes[$k] === 'hidden') continue;
        $c[$k] = $post($k, $k === 'phone' ? 60 : ($k === 'country' ? 5 : 200));
        if ($modes[$k] === 'required' && $c[$k] === '') $bad[] = $k;
    }
    $c['country'] = strtolower($c['country']);
    if ($c['email'] !== '' && !filter_var($c['email'], FILTER_VALIDATE_EMAIL)) $bad[] = 'email';
    if ($c['phone'] !== '' && strlen(preg_replace('/\D/', '', $c['phone'])) < 6) $bad[] = 'phone';
    if ($c['country'] !== '' && !preg_match('/^([a-z]{2})$/', $c['country'])) $bad[] = 'country';
    if ($c['email'] === '' && $c['phone'] === '') { $bad[] = $modes['email'] !== 'hidden' ? 'email' : 'phone'; }
    if (($_POST['consent'] ?? '') !== 'yes') $bad[] = 'consent';
    if (feedbackContactMode($form) === 'optin') $followUp = true; // they asked to be contacted
}
if ($bad) fb_done(422, false, ['fields' => array_values(array_unique($bad))]);

// At most 20 per hour per connection (people at one venue often share one Wi-Fi address)
$rl = sys_get_temp_dir() . '/asg_evfb_' . hash('sha256', client_ip() . (defined('APP_SECRET') ? APP_SECRET : ''));
$times = array_filter((array)json_decode((string)@file_get_contents($rl), true), fn($t) => is_int($t) && $t > time() - 3600);
if (count($times) >= 20) fb_done(429, false);
$times[] = time();
@file_put_contents($rl, json_encode(array_values($times)), LOCK_EX);

$visitorCc = strtoupper((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''));
$visitorCc = preg_match('/^[A-Z]{2}$/', $visitorCc) ? $visitorCc : '';
$utm = [];
foreach (['utm_source' => 100, 'utm_medium' => 100, 'utm_campaign' => 150] as $k => $max) $utm[$k] = $post($k, $max);
$consent = $withContact ? feedbackConsentText($form) : '';
$followUp = $followUp && $withContact; // a call back needs someone to call
$now = gmdate('Y-m-d H:i:s');
$lang = langHtml();

$db = getDb();
try {
    $db->prepare("INSERT INTO event_feedback (event_id, created_at, answers_json, rating, nps, follow_up, full_name, email, phone, institution, specialty,
                  country_code, consent, lang, visitor_country, utm_source, utm_medium, utm_campaign, status)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'new')")
       ->execute([(int)$event['id'], $now, $answers ? json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, $rating, $nps, $followUp ? 1 : 0,
                  $c['full_name'] ?: null, $c['email'] ?: null, $c['phone'] ?: null, $c['institution'] ?: null, $c['specialty'] ?: null,
                  $c['country'] ?: null, $consent ?: null, mb_substr($lang, 0, 8), $visitorCc ?: null,
                  $utm['utm_source'] ?: null, $utm['utm_medium'] ?: null, $utm['utm_campaign'] ?: null]);
    $id = (int)$db->lastInsertId();
} catch (\Throwable $e) {
    error_log('event feedback store failed: ' . $e->getMessage());
    fb_done(503, false);
}

// Follow-ups go to the form's own addresses + the copy address set once in Ayarlar; other answers stay in the panel
if ($followUp) {
    require_once __DIR__ . '/includes/mailer.php';
    $to = landingEmailList((string)$form['notify_to']);
    $cc = array_values(array_diff(landingEmailList(mailSetting('mail_cc_all')), $to));
    if (!$to && $cc) { $to = $cc; $cc = []; }
    $mailError = '';
    if ($to) {
        $istanbul = (new DateTime($now, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('d.m.Y H:i');
        $who = $c['full_name'] . ($c['institution'] !== '' ? ' (' . $c['institution'] . ')' : '');
        $rows = [
            ['Event', $event['title']],
            ['Full name', $c['full_name']],
            ['Institution', $c['institution']],
            ['Title / specialty', $c['specialty']],
            ['Email', $c['email']],
            ['Phone', $c['phone']],
            ['Country', $c['country'] === 'zz' ? 'Other' : ($c['country'] !== '' ? landingCountryName($c['country'], 'en') : '')],
        ];
        foreach ($answers as $a) $rows[] = [$a['label'], str_replace("\n", ' / ', feedbackAnswerText($a))];
        $rows[] = ['Received (Istanbul)', $istanbul];
        $subject = 'Feedback follow-up: ' . ($who !== '' ? $who : 'visitor') . ' · ' . $event['title'];
        $html = mailLayout($event['title'], 'Feedback: follow-up needed', 'A feedback answer asks for a follow-up (contact request or an answer marked for follow-up, e.g. organising an event together).',
            $rows, $c['email'] !== '' ? 'Reply to this email to answer the sender directly.' : '', 'acibadem.world',
            'Open feedback', getBaseUrl() . '/admin/feedback.php?event=' . (int)$event['id'] . '&follow=1');
        $text = implode("\n", array_map(fn($r) => $r[0] . ': ' . $r[1], array_filter($rows, fn($r) => (string)$r[1] !== '')));
        $mailError = sendSiteMail($to, $cc, $subject, $html, $text, $c['email'] !== '' ? [$c['email'], $c['full_name']] : null);
    } else {
        $mailError = 'Bildirim adresi girilmemiş.';
    }
    try {
        $db->prepare("UPDATE event_feedback SET mail_error = ? WHERE id = ?")->execute([$mailError !== '' ? $mailError : null, $id]);
    } catch (\Throwable $e) {
        error_log('could not store feedback mail status: ' . $e->getMessage());
    }
}
fb_done(200, true, ['follow_up' => $followUp]);
