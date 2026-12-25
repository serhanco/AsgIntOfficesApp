<?php
/**
 * Event feedback forms (any event: standard page or special landing).
 *
 * An admin switches a form on per event (admin/event_feedback.php) and manages its questions. Visitors answer at
 * /event/{slug}/feedback (feedback.php, posted to /api/event-feedback = event_feedback_submit.php). The link is
 * shared with attendees or invitees (QR at the venue, mail, WhatsApp) and, while the form is open, a box on the
 * event page points to it. Answers are evaluated on admin/feedback.php (insights, follow-ups, contacts, Excel).
 *
 * B2B (default): contact details are asked with the questions, so every answer is also a lasting contact with
 * its preferences (topics, formats, "shall we organise an event with you?"). B2C: anonymous, contact details only
 * when the visitor ticks "I'd like to talk to a specialist".
 *
 * Question texts are written in the event's own language (like the event text). A new form starts from a
 * template taken from the translation files in that language; the admin can change, remove or add questions.
 *
 * Until database/patch_20261225_event_feedback.sql is applied every function here answers "no form".
 */

const FEEDBACK_TYPES = [
    'b2b' => [
        'label'   => 'B2B: sağlık profesyonelleri / kurumlar',
        'hint'    => 'İletişim bilgileri soruların yanında her zaman istenir; her yanıt kalıcı bir irtibat olur.',
        'contact' => 'always',
        'fields'  => ['full_name' => 'required', 'institution' => 'required', 'specialty' => 'optional', 'email' => 'required', 'phone' => 'optional', 'country' => 'required'],
    ],
    'b2c' => [
        'label'   => 'B2C: hastalar ve yakınları',
        'hint'    => 'Yanıtlar isimsiz. İletişim bilgileri yalnız ziyaretçi "uzmanla görüşmek istiyorum" kutusunu işaretlerse istenir.',
        'contact' => 'optin',
        'fields'  => ['full_name' => 'required', 'institution' => 'hidden', 'specialty' => 'hidden', 'email' => 'optional', 'phone' => 'required', 'country' => 'hidden'],
    ],
];
const FEEDBACK_FIELD_NAMES = ['full_name' => 'Ad soyad', 'institution' => 'Kurum / hastane', 'specialty' => 'Unvan / uzmanlık', 'email' => 'E-posta', 'phone' => 'Telefon', 'country' => 'Ülke'];
const FEEDBACK_FIELD_MODES = ['required' => 'Zorunlu', 'optional' => 'İsteğe bağlı', 'hidden' => 'Sorulmasın'];

const FEEDBACK_QUESTION_TYPES = [
    'rating'   => 'Puan (1-5 yıldız)',
    'nps'      => 'Tavsiye puanı (0-10, NPS)',
    'radio'    => 'Tek seçim',
    'multi'    => 'Çoklu seçim',
    'select'   => 'Açılır liste',
    'text'     => 'Kısa metin',
    'textarea' => 'Uzun metin',
];
const FEEDBACK_CHOICE_TYPES = ['radio', 'multi', 'select'];
const FEEDBACK_QUESTIONS_MAX = 15;
const FEEDBACK_OPTIONS_MAX = 20;
/** Without an end date set by the admin the form stays open this many days after the last event day. */
const FEEDBACK_OPEN_DAYS_AFTER = 30;

/**
 * Template questions per form type: translation key, type, required, options (translation keys; a leading "!"
 * marks an answer that needs a follow-up, e.g. "yes, let's organise an event").
 */
const FEEDBACK_TEMPLATE = [
    'b2b' => [
        ['fb_t_overall', 'rating', true, []],
        ['fb_t_nps', 'nps', false, []],
        ['fb_t_topics', 'textarea', false, []],
        ['fb_t_format', 'multi', false, ['fb_o_inperson', 'fb_o_handson', 'fb_o_webinar', 'fb_o_visit', 'fb_o_case']],
        ['fb_t_host', 'radio', false, ['!fb_o_yes', '!fb_o_maybe', 'fb_o_no']],
        ['fb_t_liked', 'textarea', false, []],
        ['fb_t_improve', 'textarea', false, []],
    ],
    'b2c' => [
        ['fb_t_overall', 'rating', true, []],
        ['fb_t_nps', 'nps', false, []],
        ['fb_t_liked', 'textarea', false, []],
        ['fb_t_improve', 'textarea', false, []],
    ],
];

/** Has patch_20261225_event_feedback.sql been applied? */
function feedbackReady(): bool {
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = eventsReady() && (bool)getDb()->query("SHOW TABLES LIKE 'event_feedback'")->fetchColumn();
        } catch (\Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** A translation in a given language (not the page language): for the template questions. */
function feedbackText(string $key, string $lang): string {
    static $cache = [];
    if (!isset($cache[$lang])) {
        $cache[$lang] = require __DIR__ . '/../lang/en.php';
        $file = __DIR__ . '/../lang/' . preg_replace('/[^a-z]/', '', $lang) . '.php';
        if ($lang !== 'en' && is_file($file)) $cache[$lang] = array_merge($cache[$lang], require $file);
    }
    return (string)($cache[$lang][$key] ?? $key);
}

/** Template questions of a form type, written in the given language. */
function feedbackTemplate(string $type, string $lang): array {
    $out = [];
    foreach (FEEDBACK_TEMPLATE[$type] ?? FEEDBACK_TEMPLATE['b2b'] as [$key, $qType, $req, $opts]) {
        $options = $flags = [];
        foreach ($opts as $o) {
            $flag = $o[0] === '!';
            $options[] = feedbackText(ltrim($o, '!'), $lang);
            $flags[] = $flag;
        }
        $out[] = ['id' => 'q' . substr(hash('sha256', $key), 0, 6), 'label' => feedbackText($key, $lang), 'type' => $qType, 'required' => $req, 'options' => $options, 'flags' => $flags];
    }
    return $out;
}

/** Settings of a new form (the admin screen before the first save). */
function feedbackDefaults(int $eventId = 0, string $type = 'b2b', string $lang = 'en'): array {
    return [
        'event_id' => $eventId, 'is_enabled' => 0, 'form_type' => $type, 'title' => '', 'intro' => '',
        'opens_on' => '', 'closes_on' => '', 'show_on_event' => 1, 'expected_count' => 0,
        'contact_fields' => [], 'questions' => feedbackTemplate($type, $lang), 'consent_text' => '', 'notify_to' => '',
    ];
}

/** Form settings of one event (also when switched off), or null when it has none / the patch is missing. */
function getEventFeedbackForm(int $eventId): ?array {
    if (!feedbackReady() || $eventId <= 0) return null;
    try {
        $st = getDb()->prepare("SELECT * FROM event_feedback_forms WHERE event_id = ?");
        $st->execute([$eventId]);
        $row = $st->fetch();
    } catch (\Throwable $e) {
        return null;
    }
    if (!$row) return null;
    $f = array_merge(feedbackDefaults($eventId), array_map(fn($v) => $v ?? '', $row));
    $f['is_enabled'] = (int)$row['is_enabled'];
    $f['show_on_event'] = (int)$row['show_on_event'];
    $f['expected_count'] = (int)$row['expected_count'];
    $f['form_type'] = isset(FEEDBACK_TYPES[$f['form_type']]) ? $f['form_type'] : 'b2b';
    $cf = json_decode((string)$row['contact_fields'], true);
    $f['contact_fields'] = is_array($cf) ? $cf : [];
    $f['questions'] = feedbackCleanQuestions(json_decode((string)$row['questions_json'], true));
    return $f;
}

/** Ids of events whose form is switched on (admin lists). */
function feedbackEnabledIds(): array {
    if (!feedbackReady()) return [];
    try {
        return array_map('intval', getDb()->query("SELECT event_id FROM event_feedback_forms WHERE is_enabled = 1")->fetchAll(PDO::FETCH_COLUMN));
    } catch (\Throwable $e) {
        return [];
    }
}

/** Answer count per event (admin lists). */
function feedbackCounts(): array {
    if (!feedbackReady()) return [];
    try {
        return array_map('intval', getDb()->query("SELECT event_id, COUNT(*) FROM event_feedback GROUP BY event_id")->fetchAll(PDO::FETCH_KEY_PAIR));
    } catch (\Throwable $e) {
        return [];
    }
}

/** Questions as stored: [{id, label, type, required, options[], flags[]}], broken entries dropped. */
function feedbackCleanQuestions($list): array {
    $out = [];
    $seen = [];
    foreach (is_array($list) ? $list : [] as $q) {
        if (!is_array($q)) continue;
        $id = (string)($q['id'] ?? '');
        $label = trim((string)($q['label'] ?? ''));
        $type = (string)($q['type'] ?? '');
        if (!preg_match('/^q[a-f0-9]{6}$/', $id) || isset($seen[$id]) || $label === '' || !isset(FEEDBACK_QUESTION_TYPES[$type])) continue;
        $opts = $flags = [];
        if (in_array($type, FEEDBACK_CHOICE_TYPES, true)) {
            foreach (array_values((array)($q['options'] ?? [])) as $i => $o) {
                $o = trim((string)$o);
                if ($o === '' || in_array($o, $opts, true)) continue;
                $opts[] = $o;
                $flags[] = !empty($q['flags'][$i]);
            }
            if (count($opts) < 2) continue;
        }
        $seen[$id] = true;
        $out[] = ['id' => $id, 'label' => $label, 'type' => $type, 'required' => !empty($q['required']), 'options' => $opts, 'flags' => $flags];
        if (count($out) >= FEEDBACK_QUESTIONS_MAX) break;
    }
    return $out;
}

/** Contact field setting of a form: its type's preset, changed by the admin's own choices. */
function feedbackFieldModes(array $form): array {
    $modes = FEEDBACK_TYPES[$form['form_type']]['fields'] ?? FEEDBACK_TYPES['b2b']['fields'];
    foreach ((array)($form['contact_fields'] ?? []) as $k => $m) {
        if (isset($modes[$k]) && isset(FEEDBACK_FIELD_MODES[$m])) $modes[$k] = $m;
    }
    return $modes;
}

/** 'always' (B2B: contact details with the questions) or 'optin' (B2C: only after "I'd like to be contacted"). */
function feedbackContactMode(array $form): string {
    return FEEDBACK_TYPES[$form['form_type']]['contact'] ?? 'always';
}

/** The consent sentence for contact details: the admin's own text, else the preset's text in the page language. */
function feedbackConsentText(array $form): string {
    $own = trim((string)$form['consent_text']);
    return $own !== '' ? $own : __($form['form_type'] === 'b2c' ? 'lp_consent_b2c' : 'lp_consent_b2b');
}

/** First and last day the form takes answers ('' = no limit on that side). */
function feedbackWindow(array $form, array $event): array {
    $open = (string)$form['opens_on'] ?: (string)($event['start'] ?? '');
    $close = (string)$form['closes_on'];
    if ($close === '' && !empty($event['end'] ?? $event['start'] ?? '')) {
        $close = date('Y-m-d', strtotime(($event['end'] ?: $event['start']) . ' +' . FEEDBACK_OPEN_DAYS_AFTER . ' days'));
    }
    return [$open, $close];
}

/** 'open', 'soon' (not yet) or 'closed' on the Istanbul calendar day. */
function feedbackState(array $form, array $event): string {
    [$open, $close] = feedbackWindow($form, $event);
    $today = (new DateTime('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
    if ($open !== '' && $today < $open) return 'soon';
    if ($close !== '' && $today > $close) return 'closed';
    return 'open';
}

/** Address of the form. */
function feedbackUrl(array $event): string {
    return eventUrl($event['slug']) . '/feedback';
}

/** The switched-on form of an event that takes answers today and is meant to be shown on the event page, or null. */
function feedbackBoxFor(array $event): ?array {
    $f = feedbackReady() ? getEventFeedbackForm((int)$event['id']) : null;
    return ($f && $f['is_enabled'] && $f['show_on_event'] && $f['questions'] && feedbackState($f, $event) === 'open') ? $f : null;
}

/** Stored answers of one response: [{id, label, type, value}] in the order asked. */
function feedbackAnswers(?string $json): array {
    $a = json_decode((string)$json, true);
    return is_array($a) ? array_values(array_filter($a, fn($x) => is_array($x) && isset($x['label'], $x['value']))) : [];
}

/** An answer as one line of text (lists joined). */
function feedbackAnswerText(array $a): string {
    $v = $a['value'];
    if (is_array($v)) return implode(', ', array_map('strval', $v));
    if (($a['type'] ?? '') === 'rating') return $v . ' / 5';
    if (($a['type'] ?? '') === 'nps') return $v . ' / 10';
    return (string)$v;
}

/** NPS from 0-10 scores: [score, promoters, passives, detractors, count]. */
function feedbackNps(array $scores): array {
    $n = count($scores);
    if (!$n) return [null, 0, 0, 0, 0];
    $p = count(array_filter($scores, fn($s) => $s >= 9));
    $d = count(array_filter($scores, fn($s) => $s <= 6));
    return [(int)round(($p - $d) / $n * 100), $p, $n - $p - $d, $d, $n];
}
