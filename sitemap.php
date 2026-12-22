<?php
/**
 * Sitemap for search engines (/sitemap.xml), built from the database on every request, so it is always current:
 * a new office or event appears as soon as it is saved, a closed office or unpublished event disappears.
 * What is listed is decided in includes/sitemap-data.php; every page is given in all site languages (?lang=xx),
 * with hreflang links between the versions; the bare address (language from the browser) is the x-default link.
 * People get the same list as a page at /sitemap.
 *
 * /sitemap.xml is an index of three sitemaps, one per kind of page (/sitemap-pages.xml, /sitemap-offices.xml,
 * /sitemap-events.xml), so Search Console reports indexing for each kind separately.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/sitemap-data.php';

$entries = sitemapEntries();
$groups = ['pages', 'offices', 'events'];
$type = $_GET['type'] ?? '';

header('Content-Type: application/xml; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: public, max-age=3600');

// Compress here too (about 2 MB → 20 KB), so it does not depend on the server's mod_deflate.
// ob_gzhandler only compresses when the client asks for it and sets Content-Encoding / Vary itself.
if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
    ob_start('ob_gzhandler');
}

$x = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";

if (!in_array($type, $groups, true)) {
    // Index: one child sitemap per kind of page, dated by its newest change
    echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($groups as $g) {
        $dates = array_filter(array_column(array_filter($entries, fn($e) => $e['group'] === $g), 'lastmod'));
        echo "  <sitemap>\n    <loc>" . $x(getBaseUrl() . '/sitemap-' . $g . '.xml') . "</loc>\n";
        if ($dates) echo '    <lastmod>' . max($dates) . "</lastmod>\n";
        echo "  </sitemap>\n";
    }
    echo "</sitemapindex>\n";
    exit;
}

$entries = array_filter($entries, fn($e) => $e['group'] === $type);
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
foreach ($entries as $entry) {
    if (!empty($entry['single'])) { // written in one language only (events): one address, no alternates
        echo "  <url>\n    <loc>" . $x(seoUrl($entry['path'], $entry['langs'][0])) . "</loc>\n";
        if ($entry['lastmod']) echo '    <lastmod>' . $entry['lastmod'] . "</lastmod>\n";
        echo "  </url>\n";
        continue;
    }
    $alternates = seoAlternates($entry['path'], $entry['langs'] ?? null);
    $links = '';
    // Office photos shown on the page (Google Images finds them faster this way)
    foreach ($entry['images'] ?? [] as $img) {
        $links .= '    <image:image><image:loc>' . $x($img) . "</image:loc></image:image>\n";
    }
    foreach ($alternates as $hreflang => $url) {
        $links .= '    <xhtml:link rel="alternate" hreflang="' . $x($hreflang) . '" href="' . $x($url) . '"/>' . "\n";
    }
    // Each language version is listed once; the bare address (language picked from the browser) is only named
    // as the x-default alternate, since search engines see it the same as the English version
    foreach (array_diff_key($alternates, ['x-default' => true]) as $url) {
        echo "  <url>\n    <loc>" . $x($url) . "</loc>\n";
        if ($entry['lastmod']) echo '    <lastmod>' . $entry['lastmod'] . "</lastmod>\n";
        echo $links . "  </url>\n";
    }
}
echo "</urlset>\n";
