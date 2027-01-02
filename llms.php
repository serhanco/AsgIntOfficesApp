<?php
/**
 * /llms.txt: a plain summary of this site for AI assistants and answer engines (llmstxt.org format),
 * built from the database on every request, so offices and events are always current. English only.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$base = getBaseUrl();
$offices = getAllOffices();
usort($offices, fn($a, $b) => [$a['country'], $a['display_name']] <=> [$b['country'], $b['display_name']]);
$countries = array_unique(array_column($offices, 'country'));
$events = array_values(array_filter(sortEvents(getEvents()), fn($e) => $e['status'] === 'upcoming' && $e['visibility'] === 'listed'));
$clean = fn(string $s) => trim(preg_replace('/\s+/u', ' ', $s));

$out = [];
$out[] = '# Acıbadem International Offices';
$out[] = '';
$out[] = '> Directory of the local information and contact offices of Acıbadem Healthcare Group (Türkiye) for international patients, and of the doctor visits, talks and fairs they organise. '
       . count($offices) . ' offices in ' . count($countries) . ' countries.';
$out[] = '';
$out[] = 'What the offices do: they are patient-support and information offices, not clinics. No treatment is given at an office: treatment takes place at Acıbadem hospitals in Türkiye. The office team guides patients from the first enquiry to follow-up care, forwards medical reports to the relevant Acıbadem specialist for a free online consultation or written second opinion, can provide an invitation letter for visa formalities, and hosts local doctor visits and talks.';
$out[] = '';
$out[] = 'Head office (international patients): ' . (hqPhone() !== '' ? 'phone ' . hqPhone() . ', ' : '') . 'email ' . SEO_HQ_EMAIL . ', address ' . implode(', ', array_slice(SEO_HQ_ADDRESS, 0, 3)) . ', Türkiye. Countries without an office are served by the head office.';
$out[] = '';
$out[] = 'Every page is available in 17 languages with ?lang=xx (en, tr, de, fr, ru, uk, ar, fa, az, ka, ro, bg, sq, sr, bs, hr, mk).';
$out[] = '';
$out[] = '## Main pages';
$out[] = '';
$out[] = '- [Nearest office finder](' . $base . '/): finds the closest office for the visitor\'s country or location';
$out[] = '- [All offices](' . $base . '/offices): list by country';
$out[] = '- [World map](' . $base . '/map)';
$out[] = '- [Events](' . $base . '/events): upcoming doctor visits, talks, webinars and fairs';
$out[] = '- [Insurance and contracted institutions](' . $base . '/contracted-institutions)';
$out[] = '- [Offices API](' . $base . '/api): public JSON list of all offices with contact details and office photos (cover_image, photos)';
$out[] = '';
$out[] = '## Offices';
$out[] = '';
foreach ($offices as $o) {
    $bits = array_filter([$clean((string)$o['address']), $clean((string)$o['phone']), $clean((string)$o['email'])]);
    $out[] = '- [Acıbadem ' . $o['display_name'] . ' Office, ' . $o['country'] . '](' . officeUrl($o['slug']) . ')' . ($bits ? ': ' . implode(' · ', $bits) : '');
}
if ($events) {
    $out[] = '';
    $out[] = '## Upcoming events';
    $out[] = '';
    foreach ($events as $ev) {
        $when = array_filter(array_map(fn($l) => $l['starts_on'] ? $l['starts_on'] . ($l['ends_on'] !== $l['starts_on'] ? ' to ' . $l['ends_on'] : '') . ' ' . ($l['is_online'] ? 'online' : trim($l['city'] . ', ' . $l['country'], ', ')) : '', $ev['locations']));
        $out[] = '- [' . $clean($ev['title']) . '](' . $ev['url'] . ')' . ($when ? ': ' . implode('; ', $when) : '');
    }
}
// Questions answered the same way at every office (once the admin shows the database questions on the site)
require_once __DIR__ . '/includes/faq.php';
if (faqReady() && siteSetting('faq_source') === 'db') {
    $faqLines = [];
    foreach (faqAll(true) as $it) {
        $t = $it['t']['en'] ?? null;
        if ($it['scope'] !== 'all' || $it['replaces_id'] || !$t || trim((string)$t['question']) === '' || trim((string)$t['answer']) === '') continue;
        if (faqPlaceholdersIn($t['question'] . ' ' . $t['answer'])) continue; // needs one office's details
        $short = ['yes' => 'Yes. ', 'no' => 'No. '][$it['short_answer']] ?? '';
        $faqLines[] = '- ' . $clean($t['question']) . ' ' . $short . $clean($t['answer']);
    }
    if ($faqLines) {
        $out[] = '';
        $out[] = '## Frequently asked questions';
        $out[] = '';
        $out[] = 'Answers that apply to every office. Office pages may add questions for their own country or office.';
        $out[] = '';
        array_push($out, ...$faqLines);
    }
}
$out[] = '';
$out[] = '## Optional';
$out[] = '';
$out[] = '- [Sitemap](' . $base . '/sitemap.xml)';
echo implode("\n", $out) . "\n";
