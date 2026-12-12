<?php
/**
 * Addresses for search engines: canonical address, language versions (hreflang) and old-address forwarding.
 *
 * Every public page has one clean address (/offices, /office/{slug}, /event/{slug} …).
 * Language versions are that address with ?lang=xx; the bare address picks the language from the visitor's
 * browser and is the x-default version. The same helpers build the <head> links and sitemap.xml, so both
 * always say the same thing.
 */

/** Full address of a clean path ('/', '/offices', '/office/baku'), optionally in one language. */
function seoUrl(string $path, ?string $lang = null): string {
    $url = getBaseUrl() . ($path === '/' ? '/' : $path);
    return $lang !== null ? $url . '?lang=' . $lang : $url;
}

/**
 * hreflang => address for every language version of a page, plus x-default (the bare address).
 * $langs limits the list to the versions search engines should know about (an office's market languages).
 */
function seoAlternates(string $path, ?array $langs = null): array {
    $out = [];
    foreach (LANGUAGES as $code => $l) {
        if ($langs !== null && !in_array($code, $langs, true)) continue;
        $out[$l['html']] = seoUrl($path, $code);
    }
    $out['x-default'] = seoUrl($path);
    return $out;
}

/**
 * Canonical address of the page being shown: its clean path, keeping only ?lang= (other parameters such as
 * ?view=calendar or ?find=1 show the same content and point back to the plain page).
 */
function seoCanonical(string $path): string {
    $lang = $_GET['lang'] ?? null;
    return seoUrl($path, is_string($lang) && in_array($lang, SUPPORTED_LANGS, true) ? $lang : null);
}

/** Canonical address of the page being shown, taking a one-language page into account (see seoHeadLinks). */
function seoPageCanonical(string $path, ?array $langs = null, bool $single = false): string {
    return ($single && $langs) ? seoUrl($path, $langs[0]) : seoCanonical($path);
}

/**
 * Is this a language version that search engines should leave out of their index? True when ?lang= asks for a
 * language outside $langs (an office page in a language not spoken in its country). The page works the same for
 * visitors; it only carries "noindex, follow".
 */
function seoLangExcluded(?array $langs, bool $single = false): bool {
    if ($langs === null || $single) return false;
    $lang = $_GET['lang'] ?? null;
    return is_string($lang) && in_array($lang, SUPPORTED_LANGS, true) && !in_array($lang, $langs, true);
}

/**
 * Site languages in which an office page is offered to search engines: English, Turkish and the languages
 * spoken in the office's country (decided by Serhan on 2026-12-04, to stop 17 near-identical copies per office).
 * Countries not in the list get all 17. Other language versions keep working for visitors.
 */
function seoOfficeLangs(?string $countryCode): ?array {
    static $market = [
        'al' => ['sq'], 'xk' => ['sq', 'sr'], 'mk' => ['mk', 'sq'],
        'at' => ['de'], 'de' => ['de'], 'ch' => ['de', 'fr'], 'lu' => ['fr', 'de'], 'li' => ['de'],
        'be' => ['fr', 'de'], 'fr' => ['fr'], 'ci' => ['fr'], 'sn' => ['fr'], 'cm' => ['fr'], 'ca' => ['fr'], 'ma' => ['ar', 'fr'], 'dz' => ['ar', 'fr'], 'tn' => ['ar', 'fr'],
        'az' => ['az', 'ru'], 'ge' => ['ka', 'ru'], 'ru' => ['ru'], 'by' => ['ru'], 'kz' => ['ru'], 'kg' => ['ru'], 'uz' => ['ru'], 'tm' => ['ru'], 'tj' => ['ru', 'fa'],
        'am' => ['ru'], 'ee' => ['ru'], 'lv' => ['ru'], 'lt' => ['ru'], 'ua' => ['uk', 'ru'], 'md' => ['ro', 'ru'], 'ro' => ['ro'],
        'bg' => ['bg'], 'rs' => ['sr'], 'me' => ['sr', 'bs'], 'ba' => ['bs', 'hr', 'sr'], 'hr' => ['hr'], 'si' => ['hr'],
        'ir' => ['fa'], 'af' => ['fa'], 'iq' => ['ar'], 'kw' => ['ar'], 'sa' => ['ar'], 'ae' => ['ar'], 'qa' => ['ar'], 'bh' => ['ar'], 'om' => ['ar'],
        'jo' => ['ar'], 'lb' => ['ar', 'fr'], 'sy' => ['ar'], 'ye' => ['ar'], 'eg' => ['ar'], 'ly' => ['ar'], 'sd' => ['ar'],
        'gb' => [], 'us' => [], 'ie' => [], 'au' => [], 'ug' => [], 'ke' => [], 'ng' => [], 'gh' => [], 'tz' => [], 'et' => [], 'nl' => [], 'es' => [],
        'it' => [], 'gr' => [], 'cy' => [], 'pl' => [], 'cz' => [], 'hu' => [], 'se' => [], 'no' => [], 'dk' => [], 'fi' => [], 'in' => [], 'pk' => [],
    ];
    $cc = strtolower(trim((string)$countryCode));
    if (!isset($market[$cc])) return null;
    return array_values(array_unique(array_merge(['en', 'tr'], $market[$cc])));
}

/**
 * <link rel="canonical"> and <link rel="alternate" hreflang> tags for the <head>.
 * $langs: the language versions search engines should know (null = all 17).
 * $single: the page's own content exists in one language only (an event written in Azerbaijani): every language
 * version then points to that one as canonical and no hreflang alternates are given.
 */
function seoHeadLinks(string $path, ?array $langs = null, bool $single = false): string {
    $html = '<link rel="canonical" href="' . e(seoPageCanonical($path, $langs, $single)) . '">' . "\n";
    if ($single) return $html;
    foreach (seoAlternates($path, $langs) as $hreflang => $url) {
        $html .= '    <link rel="alternate" hreflang="' . e($hreflang) . '" href="' . e($url) . '">' . "\n";
    }
    return $html;
}

/**
 * Old or duplicate addresses of a page (/offices.php, /office.php?slug=baku, /offices/, /index.php …) forward
 * with a permanent redirect (301) to the clean address, keeping the other parameters (?lang, ?find, utm_* …),
 * so links and QR codes already in circulation keep working and count for one address.
 */
function seoRedirectToClean(string $path): void {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET' && $method !== 'HEAD') return;
    if (PHP_SAPI === 'cli') return;

    $requested = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $basePath = rtrim((string)parse_url(getBaseUrl(), PHP_URL_PATH), '/');
    $clean = $basePath . ($path === '/' ? '/' : $path);
    if ($requested === $clean || rawurldecode($requested) === $clean) return;
    seoForward($path, 301);
}

/** Has database/patch_20261109_url_redirects.sql been applied? Until then old addresses are simply not remembered. */
function seoRedirectsReady(): bool {
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool)getDb()->query("SHOW TABLES LIKE 'url_redirects'")->fetchColumn();
        } catch (\Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Remember that $oldPath now lives at $newPath ('/office/baku' → '/office/baki', or → '/nearest' after a delete).
 * Older addresses that pointed to $oldPath are moved along, so a visitor never goes through a chain of redirects;
 * and if the new address used to be an old one, that old row is dropped (the live page wins anyway).
 */
function seoRememberMove(string $oldPath, string $newPath): void {
    if ($oldPath === $newPath || !seoRedirectsReady()) return;
    try {
        $db = getDb();
        $db->prepare('DELETE FROM url_redirects WHERE old_path = ?')->execute([$newPath]);
        $db->prepare('UPDATE url_redirects SET new_path = ? WHERE new_path = ?')->execute([$newPath, $oldPath]);
        $db->prepare('INSERT INTO url_redirects (old_path, new_path) VALUES (?, ?) ON DUPLICATE KEY UPDATE new_path = VALUES(new_path)')
           ->execute([$oldPath, $newPath]);
    } catch (\Throwable $e) {
        // Never block an admin save because of this
    }
}

/** If $path is a remembered old address, forward (301) to where it lives now, keeping ?lang and other parameters. */
function seoFollowOldAddress(string $path): void {
    if (!seoRedirectsReady()) return;
    try {
        $stmt = getDb()->prepare('SELECT new_path FROM url_redirects WHERE old_path = ? LIMIT 1');
        $stmt->execute([$path]);
        $to = $stmt->fetchColumn();
    } catch (\Throwable $e) {
        return;
    }
    if (!$to) return;
    seoForward((string)$to, 301);
}

/** Send the visitor to a clean path of this site, keeping the query parameters (except the internal slug). */
function seoForward(string $path, int $code): void {
    $params = $_GET;
    unset($params['slug']);
    $query = http_build_query($params);
    header('Location: ' . seoUrl($path) . ($query !== '' ? '?' . $query : ''), true, $code);
    exit;
}

/** Address part used in office and event links: lower case, Latin letters, digits and hyphens. */
function seoSlug(string $text): string {
    $map = ['ş' => 's', 'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'i̇' => 'i', 'ö' => 'o', 'ü' => 'u', 'ə' => 'e', 'ß' => 'ss', 'ä' => 'a', 'â' => 'a',
            'ă' => 'a', 'î' => 'i', 'ș' => 's', 'ț' => 't', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'ô' => 'o', 'ć' => 'c',
            'č' => 'c', 'đ' => 'd', 'š' => 's', 'ž' => 'z'];
    $text = strtr(mb_strtolower($text, 'UTF-8'), $map);
    if (function_exists('iconv')) $text = (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    return generateSlug($text);
}

/** Does a typed address contain letters of a non-Latin alphabet (Georgian, Cyrillic, Arabic …)? Those letters are dropped from the address, so the admin is asked to write it in Latin letters. */
function seoSlugHasNonLatin(string $text): bool {
    return (bool)preg_match('/(?=\p{L})\P{Latin}/u', $text);
}

/** Error text shown when a typed address uses a non-Latin alphabet. */
const SEO_SLUG_NON_LATIN_ERROR = 'Adres (slug) yalnızca Latin harfleri, rakam ve tire içerebilir. Gürcüce, Kiril, Arapça gibi harfler adresten silinir ve anlamsız bir adres çıkar. Lütfen adresi Latin harfleriyle yazın (örnek: neurorehabilitation-tbilisi-2026).';
