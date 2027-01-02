<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$slug = $_GET['slug'] ?? '';
$slug = preg_replace('/[^a-z0-9\-]/', '', $slug);
$office = getOfficeBySlug($slug);

if (!$office) {
    // Address changed or office deleted in the admin: forward to where it lives now
    seoFollowOldAddress('/office/' . $slug);
    // Office switched off (may come back): visitors from QR codes / old links get the nearest-office finder
    if ($slug !== '') {
        $stmt = getDb()->prepare('SELECT COUNT(*) FROM offices WHERE slug = ? AND is_active = 0');
        $stmt->execute([$slug]);
        if ((int)$stmt->fetchColumn()) seoForward('/nearest', 302);
    }
    http_response_code(404);
    require_once __DIR__ . '/404.php';
    exit;
}

$seoPath = '/office/' . $office['slug'];
seoRedirectToClean($seoPath);

$relatedOffices = getOfficesByCountry($office['country'], $office['id']);
$seoLangs = seoOfficeLangs($office['country_code']); // language versions offered to search engines
$countryName = seoCountryName($office['country_code'], $office['country']); // in the visitor's language
$pageTitle = __('seo_office_title', $office['display_name'], $countryName);
$currentPage = 'office';
$trackContext = measureOfficeFields($office); // measurement: which office this page is about
$needsMap = true;
$metaDescription = __('seo_office_desc', $office['display_name'], $countryName);
$officeUrl = seoUrl($seoPath);

// Photos (admin › Ofisler › Fotoğraflar): cover = top image, 2+ photos = gallery; also used for sharing previews,
// structured data and the image sitemap. Empty before database/patch_20261127_office_photos.sql is applied.
require_once __DIR__ . '/includes/office_photos.php';
$officePhotos = office_photos_for([$office['id']])[(int)$office['id']] ?? [];
$coverPhoto = null;
foreach ($officePhotos as $ph) { if ($ph['is_cover']) { $coverPhoto = $ph; break; } }
if ($coverPhoto) {
    $ogImage = office_photo_abs_url($coverPhoto['path']);
    $ogImageWidth = (int)$coverPhoto['width'];
    $ogImageHeight = (int)$coverPhoto['height'];
    $ogImageAlt = office_photo_page_alt($coverPhoto, $office)[0];
} elseif (!empty($office['image_url'])) {
    $ogImage = office_photo_abs_url($office['image_url']);
}

$jsonLd = [
    sdOffice($office, $officeUrl, __('seo_office_name', $office['display_name']), $countryName, office_photos_schema($officePhotos, $office)),
    sdBreadcrumb([[__('site_name'), seoUrl('/')], [__('offices_title'), seoUrl('/offices')], [$office['display_name'], $officeUrl]]),
];

// Questions (admin › SSS): from the database once it is switched on, else the five of the language files (null).
// The office's and its country's own questions also go to search engines as FAQPage (in the page's language).
require_once __DIR__ . '/includes/faq.php';
$faqs = faqFromDb() ? faqForOffice($office) : null;
if ($faqs && ($faqLd = sdOfficeFaq($faqs, $officeUrl))) $jsonLd[] = $faqLd;

$team = getOfficeTeam($office['id']);
$activities = getOfficeActivities($office['id']);

// ===== DEMO MODE =====
// '?demo' at the end of an office URL (logged-in admins only) fills an empty team / event list
// with sample data, to show the office page with staff before real records are entered.
$demoMode = isset($_GET['demo']) && isAdminVisitor();
$demoParts = [];
if (empty($team) && $demoMode) {
    $demoParts[] = 'team';
    $team = [
        [
            'name' => 'Cem Üstündağ',
            'role_key' => 'team_role_coord',
            'languages' => 'Turkish, English',
            'status' => 'online',
            'image_url' => getBaseUrl() . '/assets/images/team-cem-ustundag-sm.jpg'
        ],
        [
            'name' => 'Erim Ekiz',
            'role_key' => 'team_role_patient',
            'languages' => 'Turkish, English, German',
            'status' => 'online',
            'image_url' => getBaseUrl() . '/assets/images/team-erim-ekiz-sm.jpg'
        ],
        [
            'name' => 'Ionea Ruxandra',
            'role_key' => 'team_role_liaison',
            'languages' => 'Romanian, English, French',
            'status' => 'away',
            'image_url' => getBaseUrl() . '/assets/images/team-ionea-ruxandra-sm.jpg'
        ]
    ];
}

// Sample events are shown next to the office's real events (never instead of them),
// as upcoming event cards in the same style. They link nowhere.
$demoActs = [];
if ($demoMode) {
    $demoParts[] = 'activities';
    $soon = fn(int $days) => date('Y-m-d', strtotime('+' . $days . ' days'));
    $demoActs = [
        ['tag_key' => 'act_tag_doctor',       'title' => 'Prof. Yaşar Çolak',            'description' => 'Gastroenterology, Endoscopy and Nutrition',    'start' => $soon(12), 'end' => $soon(12)],
        ['tag_key' => 'act_tag_presentation', 'title' => 'Robotic Single Port Surgery',  'description' => 'Latest techniques in minimal-invasive care',   'start' => $soon(26), 'end' => $soon(26)],
        ['tag_key' => 'act_tag_exhibition',   'title' => 'Growing B2B Network',          'description' => 'International healthcare partnerships fair', 'start' => $soon(40), 'end' => $soon(42)],
    ];
    $demoActs = array_map(fn($a) => $a + ['url' => '', 'ext' => false, 'status' => 'upcoming', 'demo' => true], $demoActs);
}
// ==============================

$hasTeam = !empty($team);
$hasActivities = !empty($activities) || !empty($demoActs);

// Determine grid layout based on available data
$gridCols = ($hasTeam && $hasActivities) ? 'md:grid-cols-2' : 'md:grid-cols-1';

require __DIR__ . '/includes/v2/pages/office.php';
