<?php
/**
 * Frequently asked questions (SSS) shown on office pages, kept in the database and managed in admin › SSS.
 *
 * - faq_items: one question. scope 'all' = every office, 'targeted' = only the countries/offices in faq_targets.
 *   replaces_id: a country version of a general question; where it is shown, the general one is left out.
 * - faq_translations: question + answer per site language (status draft = machine/Claude translation,
 *   reviewed = checked by a native speaker; source_hash tells when the Turkish source changed since).
 * - faq_targets: show or hide a question for one office or a whole country (a country = all of its offices,
 *   also the ones opened later).
 *
 * The answer to a question is the same everywhere. A country that needs another answer gets its own question.
 * Until database/patch_20270102_faq.sql is applied, and while admin › SSS › "Sitede göster" is off, office pages
 * keep the five questions from the language files (faq_q1…faq_q5).
 */

/** Topics (admin filter; later the headings of an FAQ page). Labels are admin-only (Turkish). */
const FAQ_TOPICS = [
    'office'    => 'Ofis ve hizmetler',
    'cost'      => 'Ücret ve fiyat',
    'travel'    => 'Seyahat, vize ve konaklama',
    'treatment' => 'Tedavi ve doktorlar',
    'after'     => 'Tedavi sonrası',
    'b2b'       => 'Kurumlar (B2B)',
];
const FAQ_AUDIENCES = ['b2c' => 'Hasta (B2C)', 'b2b' => 'Kurum (B2B)', 'all' => 'Herkes'];
/** Source language of every question: the other languages are translated from it. */
const FAQ_SOURCE_LANG = 'tr';
/** How many questions are open on the page before "Show all questions". */
const FAQ_VISIBLE = 6;
/** Placeholders an answer or question may contain, filled in per office. */
const FAQ_PLACEHOLDERS = ['office', 'city', 'country', 'address', 'phone', 'email', 'whatsapp'];

/** Have the FAQ tables been created (patch_20270102_faq.sql)? */
function faqReady(): bool {
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool)getDb()->query("SHOW TABLES LIKE 'faq_targets'")->fetchColumn();
        } catch (\Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Are office pages showing the questions from the database? (admin › SSS switch, or ?faq=db for a logged-in admin) */
function faqFromDb(): bool {
    if (!faqReady()) return false;
    if (siteSetting('faq_source') === 'db') return true;
    return ($_GET['faq'] ?? '') === 'db' && isAdminVisitor();
}

/** Hash of the Turkish source of a question: other languages translated from another text are "out of date". */
function faqSourceHash(string $question, string $answer): string {
    return sha1(trim($question) . "\n" . trim($answer));
}

/** Languages a question should be checked in first: English, Turkish and the market languages of its countries. */
function faqPriorityLangs(array $countryCodes): array {
    $langs = ['en', 'tr'];
    foreach ($countryCodes as $cc) {
        $market = function_exists('seoOfficeLangs') ? seoOfficeLangs($cc) : null;
        if ($market) $langs = array_merge($langs, $market);
    }
    return array_values(array_unique($langs));
}

/** Countries a targeted question is for (its countries and the countries of its offices); [] = every office. */
function faqItemCountries(array $item, array $officeCountry): array {
    if ($item['scope'] === 'all') return [];
    $cc = $item['show_countries'];
    foreach ($item['show_offices'] as $oid) if (!empty($officeCountry[$oid])) $cc[] = $officeCountry[$oid];
    return array_values(array_unique($cc));
}

/**
 * Every question with its targets and translations, read once per request.
 * [id => item + ['show_offices' => [id…], 'show_countries' => [cc…], 'hide_offices' => …, 'hide_countries' => …, 't' => [lang => row]]]
 */
function faqAll(bool $activeOnly = true): array {
    static $cache = [];
    $key = $activeOnly ? 'active' : 'all';
    if (isset($cache[$key])) return $cache[$key];
    if (!faqReady()) return $cache[$key] = [];
    $db = getDb();
    $items = [];
    try {
        $sql = "SELECT * FROM faq_items" . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY sort_order ASC, id ASC";
        foreach ($db->query($sql) as $r) {
            $r['id'] = (int)$r['id'];
            $r['replaces_id'] = $r['replaces_id'] !== null ? (int)$r['replaces_id'] : null;
            $r += ['show_offices' => [], 'show_countries' => [], 'hide_offices' => [], 'hide_countries' => [], 't' => []];
            $items[$r['id']] = $r;
        }
        if (!$items) return $cache[$key] = [];
        foreach ($db->query("SELECT faq_id, office_id, country_code, mode FROM faq_targets") as $t) {
            $id = (int)$t['faq_id'];
            if (!isset($items[$id])) continue;
            $mode = $t['mode'] === 'hide' ? 'hide' : 'show';
            if ($t['office_id'] !== null) $items[$id][$mode . '_offices'][] = (int)$t['office_id'];
            elseif ($t['country_code'] !== null && $t['country_code'] !== '') $items[$id][$mode . '_countries'][] = strtolower($t['country_code']);
        }
        foreach ($db->query("SELECT * FROM faq_translations") as $t) {
            $id = (int)$t['faq_id'];
            if (isset($items[$id])) $items[$id]['t'][$t['lang']] = $t;
        }
    } catch (\Throwable $e) {
        return $cache[$key] = [];
    }
    return $cache[$key] = $items;
}

/** Values for the placeholders of one office ('' = this office has none, the question is left out there). */
function faqPlaceholderValues(array $office): array {
    $country = function_exists('seoCountryName') ? seoCountryName($office['country_code'] ?? '', (string)($office['country'] ?? '')) : (string)($office['country'] ?? '');
    $wa = officeWhatsappEnabled() ? officeWhatsapp($office) : '';
    return [
        'office'   => __('seo_office_name', (string)$office['display_name']),
        'city'     => (string)$office['display_name'],
        'country'  => $country,
        'address'  => trim((string)preg_replace('/\s+/u', ' ', (string)($office['address'] ?? ''))),
        'phone'    => trim((string)($office['phone'] ?? '')),
        'email'    => trim((string)($office['email'] ?? '')),
        'whatsapp' => $wa !== '' ? '+' . $wa : '',
    ];
}

/** Placeholders used in a text: ['city', 'phone'] */
function faqPlaceholdersIn(string $text): array {
    preg_match_all('/\{(' . implode('|', FAQ_PLACEHOLDERS) . ')\}/', $text, $m);
    return array_values(array_unique($m[1]));
}

/**
 * Where a question stands for one office. Returns
 *   ['shown' => bool, 'origin' => 'office'|'country'|'all', 'why' => reason when not shown]
 * Replacement by a country version is handled in faqForOffice().
 */
function faqTargetState(array $item, int $officeId, string $cc): array {
    $cc = strtolower($cc);
    if (in_array($officeId, $item['hide_offices'], true)) return ['shown' => false, 'origin' => '', 'why' => 'hidden_office'];
    if ($cc !== '' && in_array($cc, $item['hide_countries'], true)) return ['shown' => false, 'origin' => '', 'why' => 'hidden_country'];
    if (in_array($officeId, $item['show_offices'], true)) return ['shown' => true, 'origin' => 'office', 'why' => ''];
    if ($cc !== '' && in_array($cc, $item['show_countries'], true)) return ['shown' => true, 'origin' => 'country', 'why' => ''];
    if ($item['scope'] === 'all') return ['shown' => true, 'origin' => 'all', 'why' => ''];
    return ['shown' => false, 'origin' => '', 'why' => 'not_targeted'];
}

/**
 * The questions of one office, in page order, ready to print.
 * $lang: the visitor's language (default: current). Falls back to English; a question in neither is left out.
 * $withHidden (admin): also the questions that are not shown, each with 'why'.
 * Each entry: code, id, question, answer (filled in, plain text), lang, dir, short, origin, fallback,
 *             replaces (id of the general question it stands in for), shown, why.
 */
function faqForOffice(array $office, ?string $lang = null, bool $withHidden = false, bool $activeOnly = true): array {
    $items = faqAll($activeOnly);
    if (!$items) return [];
    $lang = $lang ?: ($GLOBALS['current_lang'] ?? DEFAULT_LANG);
    $officeId = (int)$office['id'];
    $cc = (string)($office['country_code'] ?? '');
    $values = faqPlaceholderValues($office);

    // 1. Targets
    $state = [];
    foreach ($items as $id => $it) $state[$id] = faqTargetState($it, $officeId, $cc);
    // 2. Country versions: a shown version leaves out the general question it replaces
    $replacedBy = [];
    foreach ($items as $id => $it) {
        $r = $it['replaces_id'];
        if ($r && $state[$id]['shown'] && isset($items[$r])) $replacedBy[$r] = $id;
    }

    $out = [];
    foreach ($items as $id => $it) {
        $st = $state[$id];
        $why = $st['why'];
        if ($st['shown'] && isset($replacedBy[$id])) $why = 'replaced';

        // Text in the visitor's language, else English
        $tr = $it['t'][$lang] ?? null;
        $fallback = false;
        if (!$tr || trim((string)$tr['question']) === '' || trim((string)$tr['answer']) === '') {
            $tr = $it['t']['en'] ?? null;
            $fallback = true;
        }
        $hasText = $tr && trim((string)$tr['question']) !== '' && trim((string)$tr['answer']) !== '';
        if ($why === '' && !$hasText) $why = 'no_translation';

        $q = $hasText ? (string)$tr['question'] : '';
        $a = $hasText ? (string)$tr['answer'] : '';
        if ($why === '') {
            foreach (faqPlaceholdersIn($q . ' ' . $a) as $ph) {
                if (($values[$ph] ?? '') === '') { $why = 'missing_' . $ph; break; }
            }
        }
        $shown = $why === '';
        if (!$shown && !$withHidden) continue;

        // Numbers and addresses keep left-to-right order inside Arabic/Persian text (Unicode isolate marks)
        $fill = function (string $s) use ($values) {
            return preg_replace_callback('/\{(' . implode('|', FAQ_PLACEHOLDERS) . ')\}/', function ($m) use ($values) {
                $v = $values[$m[1]];
                if ($v === '') return $m[0];
                return in_array($m[1], ['address', 'phone', 'email', 'whatsapp'], true) ? "\u{2066}" . $v . "\u{2069}" : $v;
            }, $s);
        };
        // Position: a country version takes the place of the question it replaces
        $posItem = ($it['replaces_id'] && isset($items[$it['replaces_id']]) && $shown) ? $items[$it['replaces_id']] : $it;
        $posOrigin = ($posItem !== $it) ? faqTargetState($posItem, $officeId, $cc)['origin'] : $st['origin'];
        if ($posOrigin === '') $posOrigin = $st['origin'];
        $rank = ['office' => 0, 'country' => 1, 'all' => 2][$posOrigin] ?? 3;
        $textLang = $fallback ? 'en' : $lang;
        $out[] = [
            'id' => $id,
            'code' => (string)$it['code'],
            'question' => $fill($q),
            'answer' => $fill($a),
            'lang' => $textLang,
            'dir' => LANGUAGES[$textLang]['dir'] ?? 'ltr',
            'short' => in_array($it['short_answer'], ['yes', 'no'], true) ? $it['short_answer'] : '',
            'origin' => $st['origin'],
            'fallback' => $fallback && $lang !== 'en',
            'replaces' => $it['replaces_id'],
            'shown' => $shown,
            'why' => $why,
            // The filled text is this office's own (its address), so search engines may read it as this page's question
            'local' => in_array('address', faqPlaceholdersIn($q . ' ' . $a), true),
            '_sort' => [$shown ? 0 : 1, $rank, (int)$posItem['sort_order'], (int)$posItem['id'], $posItem === $it ? 0 : 1],
        ];
    }
    usort($out, fn($x, $y) => $x['_sort'] <=> $y['_sort']);
    foreach ($out as &$o) unset($o['_sort']);
    return $out;
}

/** Answer text as HTML: escaped, line breaks kept, web addresses made into links. */
function faqAnswerHtml(string $text): string {
    $html = e(trim($text));
    $html = preg_replace_callback('~\bhttps?://[^\s<>"\']+[^\s<>"\'.,;:!?)]~u', function ($m) {
        $url = html_entity_decode($m[0], ENT_QUOTES, 'UTF-8');
        return '<a href="' . e($url) . '" target="_blank" rel="noopener" class="underline hover:text-navy">' . $m[0] . '</a>';
    }, $html);
    return nl2br($html, false);
}

/**
 * FAQPage structured data for an office page: only the questions that are this office's or this country's own
 * (a question repeated on every office page must not be marked up on each of them), and only in the page's own
 * language (no English fallback). null when there is none.
 */
function sdOfficeFaq(array $faqs, string $url): ?array {
    $entities = [];
    foreach ($faqs as $f) {
        if (!$f['shown'] || $f['fallback']) continue;
        if ($f['origin'] === 'all' && !$f['replaces'] && empty($f['local'])) continue;
        $entities[] = [
            '@type' => 'Question',
            'name' => faqPlain($f['question']),
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => faqPlain($f['answer'])],
        ];
    }
    if (!$entities) return null;
    return ['@type' => 'FAQPage', '@id' => $url . '#faq', 'url' => $url, 'inLanguage' => langHtml(), 'mainEntity' => $entities];
}

/** Text without the invisible direction marks (for structured data and llms.txt). */
function faqPlain(string $text): string {
    return trim(str_replace(["\u{2066}", "\u{2069}"], '', $text));
}

/** Admin: why a question is not shown at an office, in Turkish. */
function faqWhyLabel(string $why): string {
    $labels = [
        'hidden_office' => 'Bu ofiste gizlendi',
        'hidden_country' => 'Bu ülkede gizlendi',
        'not_targeted' => 'Bu ofis için seçilmedi',
        'replaced' => 'Yerine ülke versiyonu gösteriliyor',
        'no_translation' => 'İngilizce ve ziyaretçi dilinde metni yok',
        'missing_phone' => 'Ofisin telefonu boş',
        'missing_email' => 'Ofisin e-postası boş',
        'missing_whatsapp' => 'Ofis WhatsApp\'ı kapalı veya numara yok',
        'missing_office' => 'Ofis adı boş',
        'missing_city' => 'Şehir adı boş',
        'missing_country' => 'Ülke adı boş',
        'missing_address' => 'Ofisin adresi boş',
    ];
    return $labels[$why] ?? $why;
}

/** The ready-made question set (includes/faq-seed.json) with the texts of every language filled in. */
function faqSeedItems(): array {
    $raw = @file_get_contents(__DIR__ . '/faq-seed.json');
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data) || !is_array($data['items'] ?? null)) return [];
    $langFiles = [];
    $items = [];
    foreach ($data['items'] as $it) {
        if (!empty($it['lang_keys'])) {
            // Texts of the questions the site showed before: taken from the language files
            [$qk, $ak] = $it['lang_keys'];
            $it['t'] = [];
            foreach (SUPPORTED_LANGS as $l) {
                if (!isset($langFiles[$l])) {
                    $f = __DIR__ . '/../lang/' . $l . '.php';
                    $langFiles[$l] = is_file($f) ? (array)require $f : [];
                }
                $q = $langFiles[$l][$qk] ?? '';
                $a = $langFiles[$l][$ak] ?? '';
                if ($q !== '' && $a !== '') $it['t'][$l] = ['q' => $q, 'a' => $a];
            }
        }
        $items[] = $it;
    }
    return $items;
}

/**
 * What loading the ready-made set would add: questions that are not in the database yet, and missing languages of
 * the ones that are. Nothing that an admin typed or edited is ever changed.
 * ['new' => [code…], 'langs' => [code => [lang…]]]
 */
function faqSeedPending(): array {
    $have = [];
    foreach (faqAll(false) as $it) $have[$it['code']] = array_keys(array_filter($it['t'], fn($t) => trim((string)$t['question']) !== ''));
    $new = [];
    $langs = [];
    foreach (faqSeedItems() as $s) {
        if (!isset($have[$s['code']])) { $new[] = $s['code']; continue; }
        $missing = array_values(array_diff(array_keys($s['t'] ?? []), $have[$s['code']]));
        if ($missing) $langs[$s['code']] = $missing;
    }
    return ['new' => $new, 'langs' => $langs];
}

/** Loads the ready-made set (see faqSeedPending). Returns [questions added, translations added]. */
function faqSeedImport(): array {
    $db = getDb();
    $existing = [];
    foreach (faqAll(false) as $it) $existing[$it['code']] = $it;
    $addedQ = 0;
    $addedT = 0;
    $db->beginTransaction();
    try {
        $insItem = $db->prepare("INSERT INTO faq_items (code, topic, audience, scope, short_answer, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $insTarget = $db->prepare("INSERT INTO faq_targets (faq_id, office_id, country_code, mode) VALUES (?, NULL, ?, 'show')");
        $insT = $db->prepare("INSERT IGNORE INTO faq_translations (faq_id, lang, question, answer, status, source_hash) VALUES (?, ?, ?, ?, 'draft', ?)");
        foreach (faqSeedItems() as $s) {
            $t = $s['t'] ?? [];
            $src = $t[FAQ_SOURCE_LANG] ?? null;
            if (isset($existing[$s['code']])) {
                $id = (int)$existing[$s['code']]['id'];
                $have = $existing[$s['code']]['t'];
                // The hash follows the Turkish text in the database (it may have been edited since)
                $srcRow = $have[FAQ_SOURCE_LANG] ?? null;
                $hash = $srcRow ? faqSourceHash($srcRow['question'], $srcRow['answer']) : ($src ? faqSourceHash($src['q'], $src['a']) : null);
            } else {
                $topic = isset(FAQ_TOPICS[$s['topic'] ?? '']) ? $s['topic'] : 'office';
                $aud = isset(FAQ_AUDIENCES[$s['audience'] ?? '']) ? $s['audience'] : 'b2c';
                $short = in_array($s['short_answer'] ?? null, ['yes', 'no'], true) ? $s['short_answer'] : null;
                // A question for some countries only (e.g. the Acıbadem hospital in that country)
                $countries = array_values(array_filter(array_map('strtolower', (array)($s['countries'] ?? []))));
                $insItem->execute([$s['code'], $topic, $aud, $countries ? 'targeted' : 'all', $short, (int)($s['sort_order'] ?? 100), !empty($s['is_active']) ? 1 : 0]);
                $id = (int)$db->lastInsertId();
                foreach ($countries as $cc) $insTarget->execute([$id, $cc]);
                $have = [];
                $hash = $src ? faqSourceHash($src['q'], $src['a']) : null;
                $addedQ++;
            }
            foreach ($t as $lang => $qa) {
                if (!in_array($lang, SUPPORTED_LANGS, true)) continue;
                if (isset($have[$lang]) && trim((string)$have[$lang]['question']) !== '') continue;
                $insT->execute([$id, $lang, (string)$qa['q'], (string)$qa['a'], $lang === FAQ_SOURCE_LANG ? null : $hash]);
                $addedT += $insT->rowCount();
            }
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return [$addedQ, $addedT];
}

/** Admin: is this translation written from an older version of the Turkish text? */
function faqIsStale(array $item, string $lang): bool {
    if ($lang === FAQ_SOURCE_LANG) return false;
    $t = $item['t'][$lang] ?? null;
    $src = $item['t'][FAQ_SOURCE_LANG] ?? null;
    if (!$t || !$src || $t['source_hash'] === null || $t['source_hash'] === '') return false;
    return $t['source_hash'] !== faqSourceHash($src['question'], $src['answer']);
}
