<?php
/**
 * Structured data (schema.org JSON-LD) for search engines and AI assistants.
 *
 * Built from the database on every request, never typed by hand and never written by AI, so it always says the
 * same as the page. Pages add their own nodes to $jsonLd before including the header; the header adds the
 * organization and the website and prints everything as one @graph.
 *
 * Offices are information/contact offices, not clinics: they are described as LocalBusiness, never as
 * Hospital or MedicalClinic.
 */

const SEO_HQ_PHONE   = '+90 216 444 5544';
const SEO_HQ_EMAIL   = 'international@acibadem.com';
const SEO_HQ_ADDRESS = ['streetAddress' => 'Atatürk Mah. Feza Sok. No:3', 'addressLocality' => 'Ataşehir', 'addressRegion' => 'İstanbul', 'addressCountry' => 'TR'];

function sdOrgId(): string { return getBaseUrl() . '/#organization'; }

/** Organization and WebSite: the same on every page. */
function sdSiteNodes(): array {
    $base = getBaseUrl();
    return [
        [
            '@type' => 'Organization',
            '@id' => sdOrgId(),
            'name' => 'Acıbadem International Offices',
            'alternateName' => 'Acıbadem International',
            'url' => $base . '/',
            'logo' => $base . '/assets/images/og-logo.png',
            'description' => 'Local information and contact offices of Acıbadem Healthcare Group for international patients who want treatment in Türkiye.',
            'email' => SEO_HQ_EMAIL,
            'telephone' => SEO_HQ_PHONE,
            'address' => ['@type' => 'PostalAddress'] + SEO_HQ_ADDRESS,
            'contactPoint' => [[
                '@type' => 'ContactPoint',
                'contactType' => 'customer service',
                'telephone' => SEO_HQ_PHONE,
                'email' => SEO_HQ_EMAIL,
                'areaServed' => 'Worldwide',
            ]],
            'parentOrganization' => ['@type' => 'Organization', 'name' => 'Acıbadem Healthcare Group', 'url' => 'https://www.acibadem.com.tr'],
        ],
        [
            '@type' => 'WebSite',
            '@id' => $base . '/#website',
            'url' => $base . '/',
            'name' => __('site_name'),
            'inLanguage' => langHtml(),
            'publisher' => ['@id' => sdOrgId()],
        ],
    ];
}

/** Breadcrumb trail: [[name, url], …], the last one is the page itself. */
function sdBreadcrumb(array $items): array {
    $list = [];
    foreach (array_values($items) as $i => [$name, $url]) {
        $list[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $name, 'item' => $url];
    }
    return ['@type' => 'BreadcrumbList', 'itemListElement' => $list];
}

/** One office as a LocalBusiness. $images: its photos as ImageObjects (office_photos_schema()), cover first. */
function sdOffice(array $office, string $url, string $name, string $country, array $images = []): array {
    $node = [
        '@type' => 'LocalBusiness',
        '@id' => $url . '#office',
        'name' => $name,
        'url' => $url,
        'image' => $images ?: ($office['image_url'] ? imageUrl($office['image_url']) : getBaseUrl() . '/assets/images/og-logo.png'),
        'description' => __('seo_office_desc', $office['display_name'], $country),
        'address' => array_filter([
            '@type' => 'PostalAddress',
            'streetAddress' => trim((string)$office['address']),
            'addressLocality' => $office['display_name'],
            'addressCountry' => strtoupper((string)$office['country_code']),
        ]),
        'areaServed' => ['@type' => 'Country', 'name' => $country],
        'parentOrganization' => ['@id' => sdOrgId()],
    ];
    if (trim((string)$office['phone']) !== '') $node['telephone'] = trim((string)$office['phone']);
    if (trim((string)$office['email']) !== '') $node['email'] = trim((string)$office['email']);
    if ($office['latitude'] !== null && $office['longitude'] !== null && (float)$office['latitude'] != 0.0) {
        $node['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float)$office['latitude'], 'longitude' => (float)$office['longitude']];
    }
    return $node;
}

/** One event as an Event (dates, places, online or not). Returns null when it has no date (Google requires one). */
function sdEvent(array $event, string $url, string $description, string $image): ?array {
    $stops = $event['locations'];
    $dated = array_values(array_filter($stops, fn($l) => $l['starts_on']));
    if (!$dated) return null;

    $first = $dated[0];
    foreach ($dated as $l) if ($l['starts_on'] < $first['starts_on']) $first = $l;
    $last = $dated[0];
    foreach ($dated as $l) if ($l['ends_on'] > $last['ends_on']) $last = $l;
    $start = $first['starts_on'] . ($first['start_time'] ? 'T' . $first['start_time'] : '');
    $end = $last['ends_on'] . ($last['end_time'] ? 'T' . $last['end_time'] : '');

    $places = [];
    $online = $offline = false;
    foreach ($stops as $l) {
        if ($l['is_online']) {
            $online = true;
            $places[] = ['@type' => 'VirtualLocation', 'url' => $url];
        } elseif (!$l['floating']) {
            $offline = true;
            $places[] = [
                '@type' => 'Place',
                'name' => $l['name'],
                'address' => array_filter([
                    '@type' => 'PostalAddress',
                    'streetAddress' => $l['address'],
                    'addressLocality' => $l['city'],
                    'addressCountry' => strtoupper((string)$l['country_code']),
                ]),
            ];
        }
    }
    if (!$places) return null;

    $node = [
        '@type' => 'Event',
        '@id' => $url . '#event',
        'name' => $event['title'],
        'url' => $url,
        'description' => $description,
        'startDate' => $start,
        'endDate' => $end,
        'eventStatus' => 'https://schema.org/EventScheduled',
        'eventAttendanceMode' => 'https://schema.org/' . ($online && $offline ? 'MixedEventAttendanceMode' : ($online ? 'OnlineEventAttendanceMode' : 'OfflineEventAttendanceMode')),
        'location' => count($places) === 1 ? $places[0] : $places,
        'organizer' => ['@id' => sdOrgId()],
        'inLanguage' => LANGUAGES[$event['content_lang'] ?? 'en']['html'] ?? 'en',
    ];
    if ($image !== '') $node['image'] = [$image];
    return $node;
}

/** The <script type="application/ld+json"> block for the head. */
function sdScript(array $pageNodes): string {
    $graph = array_merge(sdSiteNodes(), array_values(array_filter($pageNodes)));
    $json = json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) return '';
    return '<script type="application/ld+json">' . $json . '</script>' . "\n";
}

/** Country name in the visitor's language (from the ISO code via intl), else the name stored with the office. */
function seoCountryName(?string $code, string $fallback): string {
    $code = strtoupper(trim((string)$code));
    if ($code !== '' && class_exists('Locale')) {
        $n = \Locale::getDisplayRegion('-' . $code, str_replace('-', '_', langHtml()));
        if ($n && strcasecmp($n, $code) !== 0) return $n;
    }
    return $fallback;
}

/** ItemList of pages (name, url): the offices list, the upcoming events list. */
function sdItemList(string $name, array $items): array {
    $list = [];
    foreach (array_values($items) as $i => [$itemName, $url]) {
        $list[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $itemName, 'url' => $url];
    }
    return ['@type' => 'ItemList', 'name' => $name, 'numberOfItems' => count($list), 'itemListElement' => $list];
}

/** Country name to show visitors, in their language; the stored (English) name when intl has none. */
function countryLabel(array $row): string {
    return seoCountryName($row['country_code'] ?? '', (string)($row['country'] ?? ''));
}

/** og:locale value (ll_CC) for the current language. */
function seoOgLocale(): string {
    $map = ['en' => 'en_US', 'tr' => 'tr_TR', 'de' => 'de_DE', 'fr' => 'fr_FR', 'ru' => 'ru_RU', 'uk' => 'uk_UA', 'ar' => 'ar_AR',
            'fa' => 'fa_IR', 'az' => 'az_AZ', 'ka' => 'ka_GE', 'ro' => 'ro_RO', 'bg' => 'bg_BG', 'sq' => 'sq_AL', 'sr' => 'sr_RS',
            'bs' => 'bs_BA', 'hr' => 'hr_HR', 'mk' => 'mk_MK'];
    return $map[$GLOBALS['current_lang'] ?? 'en'] ?? 'en_US';
}
