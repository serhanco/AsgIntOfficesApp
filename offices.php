<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$seoPath = '/offices';
seoRedirectToClean($seoPath);

$offices = getAllOffices();
$countries = getCountriesWithCount();
$totalOffices = count($offices);
$totalCountries = count($countries);

$pageTitle = __('offices_title');
$currentPage = 'offices';
$needsMap = false;
$metaDescription = __('seo_offices_desc', $totalOffices, $totalCountries);

// Group by country. Headings show the country in the visitor's language and are sorted the way that language
// sorts; anchors (#country-…) keep the stored English name so links stay the same in every language.
$grouped = [];
foreach ($offices as $o) {
    $grouped[$o['country']][] = $o;
}
$groups = [];
foreach ($grouped as $country => $list) {
    $groups[] = [
        'label'   => countryLabel($list[0]),
        'slug'    => strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $country)),
        'code'    => $list[0]['country_code'],
        'country' => $country,
        'offices' => $list,
    ];
}
$collator = class_exists('Collator') ? new Collator(str_replace('-', '_', langHtml())) : null;
usort($groups, fn($a, $b) => $collator ? $collator->compare($a['label'], $b['label']) : strcmp($a['label'], $b['label']));

// Short answer to "In which countries is Acıbadem?" (search engines and AI answers quote this kind of sentence).
$countryListSep = in_array($GLOBALS['current_lang'] ?? 'en', ['ar', 'fa'], true) ? '، ' : ', ';
$countryList = implode($countryListSep, array_column($groups, 'label'));

$jsonLd = [
    sdItemList(__('offices_title'), array_map(fn($o) => [$o['display_name'], officeUrl($o['slug'])], $offices)),
    sdBreadcrumb([[__('site_name'), seoUrl('/')], [__('offices_title'), seoUrl('/offices')]]),
];

require __DIR__ . '/includes/v2/pages/offices.php';
