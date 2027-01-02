<?php
/**
 * Special event landing pages (Oman IJC format).
 *
 * An event can switch on a landing page in the admin (admin/event_landing.php). Its own /event/{slug} address then
 * opens the landing template (includes/v2/pages/event-landing.php) instead of the standard event page:
 * hero, speakers, day-by-day program, venue and a registration form whose entries are stored in
 * event_registrations and mailed to the organizers (includes/mailer.php). Lists, the home page, office pages,
 * sitemap and QR codes keep linking to the same address, so nothing else changes.
 *
 * Until database/patch_20261224_event_landing.sql is applied every function here answers "no landing".
 */

/** Accent colours the admin can pick (hero badge, subtitle, buttons). */
const LANDING_ACCENTS = [
    'gold'  => ['label' => 'Altın (IJC)',  'color' => '#d4a843', 'ink' => '#0a1c36'],
    'aqua'  => ['label' => 'Turkuaz',      'color' => '#25aae1', 'ink' => '#03102b'],
    'coral' => ['label' => 'Mercan',       'color' => '#f26b50', 'ink' => '#ffffff'],
    'white' => ['label' => 'Beyaz',        'color' => '#ffffff', 'ink' => '#092c74'],
];

/**
 * Looks of the landing page: same template, content, form and admin; only the styling differs
 * (the 'light' look adds assets/css/landing-light.css on top of landing.css).
 */
const LANDING_THEMES = [
    'ijc'   => ['label' => 'Koyu (Oman IJC)',   'hint' => 'Lacivert, fotoğraf üzerinde büyük başlık, koyu kayıt bölümü.'],
    'light' => ['label' => 'Açık (editoryal)',  'hint' => 'Açık zemin, fotoğraf yanda, zaman çizelgesi program, açık kayıt bölümü. Beyaz vurgu burada lacivert olur.'],
];

/**
 * Form presets: the starting setting of the standard fields (the full name is always asked and required).
 * Each event can change them in the admin (event_landing.form_fields): 'required', 'optional' or 'hidden'.
 */
const LANDING_FORM_TYPES = [
    'b2b' => ['label' => 'Sağlık profesyonelleri / kurumlar (B2B)', 'fields' => ['email' => 'required', 'phone' => 'required', 'institution' => 'required', 'country' => 'required']],
    'b2c' => ['label' => 'Hastalar ve yakınları (B2C)',             'fields' => ['email' => 'optional', 'phone' => 'required', 'institution' => 'hidden', 'country' => 'required']],
];
const LANDING_FIELD_NAMES = ['email' => 'E-posta', 'phone' => 'Telefon', 'institution' => 'Kurum / hastane', 'country' => 'Ülke'];
const LANDING_FIELD_MODES = ['required' => 'Zorunlu', 'optional' => 'İsteğe bağlı', 'hidden' => 'Sorulmasın'];

/** The event's own extra questions (written in the event's language): types and limits. */
const LANDING_QUESTION_TYPES = [
    'text'     => 'Kısa metin',
    'textarea' => 'Uzun metin',
    'select'   => 'Açılır liste',
    'radio'    => 'Tek seçim',
    'checkbox' => 'Onay kutusu',
];
const LANDING_QUESTIONS_MAX = 8;
const LANDING_OPTIONS_MAX = 30;

/** Has patch_20261224_event_landing.sql been applied? */
function landingReady(): bool {
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = eventsReady() && (bool)getDb()->query("SHOW TABLES LIKE 'event_registrations'")->fetchColumn();
        } catch (\Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Ids of the events whose landing page is switched on. */
function landingEnabledIds(): array {
    static $ids = null;
    if ($ids === null) {
        $ids = [];
        if (landingReady()) {
            try {
                $ids = array_map('intval', getDb()->query("SELECT event_id FROM event_landing WHERE is_enabled = 1")->fetchAll(PDO::FETCH_COLUMN));
            } catch (\Throwable $e) {
                $ids = [];
            }
        }
    }
    return $ids;
}

/** Empty landing settings (a new landing in the admin). */
function landingDefaults(int $eventId = 0): array {
    return [
        'event_id' => $eventId, 'is_enabled' => 0, 'accent' => 'gold', 'theme' => 'ijc', 'subtitle' => '', 'lead_text' => '',
        'hero_image' => '', 'side_image' => '', 'partner_logo' => '',
        'speakers_title' => '', 'speakers_lead' => '', 'speakers' => [],
        'program_title' => '', 'program_lead' => '', 'program_text' => '',
        'form_mode' => 'on', 'form_type' => 'b2b', 'form_countries' => [], 'form_fields' => [], 'questions' => [], 'form_title' => '', 'form_lead' => '',
        'consent_text' => '', 'notify_to' => '', 'notify_cc' => '',
    ];
}

/** Landing settings of one event (also when switched off), or null when it has none / the patch is missing. */
function getEventLanding(int $eventId): ?array {
    if (!landingReady() || $eventId <= 0) return null;
    try {
        $st = getDb()->prepare("SELECT * FROM event_landing WHERE event_id = ?");
        $st->execute([$eventId]);
        $row = $st->fetch();
    } catch (\Throwable $e) {
        return null;
    }
    if (!$row) return null;
    $l = array_merge(landingDefaults($eventId), array_map(fn($v) => $v ?? '', $row));
    $l['is_enabled'] = (int)$row['is_enabled'];
    $l['accent'] = isset(LANDING_ACCENTS[$l['accent']]) ? $l['accent'] : 'gold';
    $l['theme'] = isset(LANDING_THEMES[$l['theme']]) ? $l['theme'] : 'ijc';
    $l['form_type'] = isset(LANDING_FORM_TYPES[$l['form_type']]) ? $l['form_type'] : 'b2b';
    $l['form_mode'] = in_array($l['form_mode'], ['on', 'off'], true) ? $l['form_mode'] : 'on';
    $sp = json_decode((string)$row['speakers_json'], true);
    $l['speakers'] = is_array($sp) ? array_values(array_filter($sp, fn($s) => is_array($s) && trim((string)($s['name'] ?? '')) !== '')) : [];
    $l['form_countries'] = landingCodeList((string)$row['form_countries']);
    $ff = json_decode((string)($row['form_fields'] ?? ''), true);
    $l['form_fields'] = is_array($ff) ? $ff : [];
    $l['questions'] = landingCleanQuestions(json_decode((string)($row['form_questions'] ?? ''), true));
    return $l;
}

/** Standard field setting of a landing: the preset of its form type, changed by the admin's own choices. */
function landingFieldModes(array $landing): array {
    $modes = LANDING_FORM_TYPES[$landing['form_type']]['fields'] ?? LANDING_FORM_TYPES['b2b']['fields'];
    foreach ((array)($landing['form_fields'] ?? []) as $k => $m) {
        if (isset($modes[$k]) && isset(LANDING_FIELD_MODES[$m])) $modes[$k] = $m;
    }
    return $modes;
}

/** Extra questions as stored: [{id, label, type, required, options[]}], broken entries dropped. */
function landingCleanQuestions($list): array {
    $out = [];
    $seen = [];
    foreach (is_array($list) ? $list : [] as $q) {
        if (!is_array($q)) continue;
        $id = (string)($q['id'] ?? '');
        $label = trim((string)($q['label'] ?? ''));
        $type = (string)($q['type'] ?? '');
        if (!preg_match('/^q[a-f0-9]{6}$/', $id) || isset($seen[$id]) || $label === '' || !isset(LANDING_QUESTION_TYPES[$type])) continue;
        $opts = in_array($type, ['select', 'radio'], true) ? array_values(array_filter(array_map(fn($o) => trim((string)$o), (array)($q['options'] ?? [])), fn($o) => $o !== '')) : [];
        if (in_array($type, ['select', 'radio'], true) && count($opts) < 2) continue;
        $seen[$id] = true;
        $out[] = ['id' => $id, 'label' => $label, 'type' => $type, 'required' => !empty($q['required']), 'options' => $opts];
        if (count($out) >= LANDING_QUESTIONS_MAX) break;
    }
    return $out;
}

/** Stored answers of one registration: [{label, type, value}] in the order asked. */
function landingAnswers(?string $json): array {
    $a = json_decode((string)$json, true);
    return is_array($a) ? array_values(array_filter($a, fn($x) => is_array($x) && isset($x['label'], $x['value']))) : [];
}

/** "bh, iq,KW" -> ['bh', 'iq', 'kw'] */
function landingCodeList(string $s): array {
    return array_values(array_unique(array_filter(array_map(fn($c) => strtolower(trim($c)), explode(',', $s)), fn($c) => preg_match('/^[a-z]{2}$/', $c))));
}

/** "a@x.com; b@y.com, c@z.com" -> valid addresses only */
function landingEmailList(string $s): array {
    $out = [];
    foreach (preg_split('/[\s,;]+/', $s) as $a) {
        $a = trim($a);
        if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) $out[strtolower($a)] = $a;
    }
    return array_values($out);
}

/**
 * Program text -> days. One line per row, typed in the admin:
 *   # Friday, December 11, 2026          a day
 *   ## Preoperative Matters               a section heading inside the day
 *   9:00 - 9:10 | Introduction | J. Parvizi   time | title | speaker or note (time and note optional)
 *   ~ 10:30 - 11:00 | Break               ~ = a pause (coffee, lunch), shown muted
 *   * 19:00 | Gala Dinner | ...           * = a highlighted row (dinner, ceremony)
 *   > Moderator: J. Parvizi               > = an extra line under the previous row
 * Rows before the first "#" go into a day without a title.
 */
function landingParseProgram(string $text): array {
    $days = [];
    $cur = null;
    foreach (preg_split('/\R/u', $text) as $raw) {
        $line = trim($raw);
        if ($line === '') continue;
        if (preg_match('/^#(?!#)\s*(.+)$/u', $line, $m)) {
            if ($cur !== null) $days[] = $cur;
            $cur = ['title' => trim($m[1]), 'rows' => []];
            continue;
        }
        if ($cur === null) $cur = ['title' => '', 'rows' => []];
        if (preg_match('/^##\s*(.+)$/u', $line, $m)) {
            $cur['rows'][] = ['kind' => 'section', 'title' => trim($m[1]), 'time' => '', 'note' => '', 'extra' => []];
            continue;
        }
        if (preg_match('/^>\s*(.+)$/u', $line, $m)) {
            $n = count($cur['rows']);
            if ($n && $cur['rows'][$n - 1]['kind'] !== 'section') $cur['rows'][$n - 1]['extra'][] = trim($m[1]);
            continue;
        }
        $kind = 'session';
        if ($line[0] === '~') { $kind = 'break'; $line = ltrim(substr($line, 1)); }
        elseif ($line[0] === '*') { $kind = 'highlight'; $line = ltrim(substr($line, 1)); }
        $parts = array_map('trim', explode('|', $line));
        $time = '';
        if (count($parts) > 1 && preg_match('/^\d{1,2}[:.]\d{2}(\s*[-–—]\s*\d{1,2}[:.]\d{2})?$/u', $parts[0])) {
            $time = preg_replace('/\s*[-–—]\s*/u', ' – ', array_shift($parts));
        }
        $title = (string)array_shift($parts);
        $note = implode(' · ', array_filter($parts, fn($p) => $p !== ''));
        if ($title === '' && $note === '') continue;
        $cur['rows'][] = ['kind' => $kind, 'time' => $time, 'title' => $title, 'note' => $note, 'extra' => []];
    }
    if ($cur !== null) $days[] = $cur;
    return array_values(array_filter($days, fn($d) => $d['rows'] || $d['title'] !== ''));
}

/** Country name in the visitor's language (intl), else from our offices / the Turkish admin list. */
function landingCountryName(string $cc, string $lang): string {
    $cc = strtoupper($cc);
    if (class_exists('Locale')) {
        $n = \Locale::getDisplayRegion('-' . $cc, str_replace('-', '_', $lang));
        if ($n && strcasecmp($n, $cc) !== 0) return $n;
    }
    $n = countryNameFor(strtolower($cc), '');
    if ($n !== '' && strcasecmp($n, $cc) !== 0) return $n;
    if (!defined('COUNTRY_NAMES_TR')) require_once __DIR__ . '/countries-tr.php';
    return COUNTRY_NAMES_TR[$cc] ?? $cc;
}

/**
 * Countries offered in the form (code => localized name, 'other' last): the admin's list, else the event's
 * own countries, else every country. Sorted by name in the visitor's language.
 */
function landingCountryOptions(array $landing, array $event, string $lang): array {
    $codes = $landing['form_countries'] ?: $event['countries'];
    if (!$codes) {
        if (!defined('COUNTRY_NAMES_TR')) require_once __DIR__ . '/countries-tr.php';
        $codes = array_map('strtolower', array_keys(COUNTRY_NAMES_TR));
    }
    $out = [];
    foreach ($codes as $cc) if ($cc !== 'zz') $out[$cc] = landingCountryName($cc, $lang);
    if (class_exists('Collator')) {
        $col = new \Collator(str_replace('-', '_', $lang));
        uasort($out, fn($a, $b) => $col->compare($a, $b));
    } else {
        asort($out, SORT_STRING | SORT_FLAG_CASE);
    }
    $out['zz'] = __('lp_country_other');
    return $out;
}

/** The consent sentence the visitor ticks: the admin's own text, else the preset's text in the page language. */
function landingConsentText(array $landing): string {
    $own = trim((string)$landing['consent_text']);
    return $own !== '' ? $own : __($landing['form_type'] === 'b2c' ? 'lp_consent_b2c' : 'lp_consent_b2b');
}

/** Registration count per event (admin lists). */
function landingRegistrationCounts(): array {
    if (!landingReady()) return [];
    try {
        return array_map('intval', getDb()->query("SELECT event_id, COUNT(*) FROM event_registrations GROUP BY event_id")->fetchAll(PDO::FETCH_KEY_PAIR));
    } catch (\Throwable $e) {
        return [];
    }
}

/** Accent colour pair for the page. */
function landingAccent(array $landing): array {
    return LANDING_ACCENTS[$landing['accent']] ?? LANDING_ACCENTS['gold'];
}
