<?php
/**
 * IndexNow: tells Bing, Yandex and the other IndexNow search engines right away that an address is new, changed,
 * moved or removed, instead of waiting for their next crawl. Bing's index also feeds ChatGPT search and Copilot.
 *
 * The key file /<key>.txt lives in the site root and in the repository, so deploys keep it.
 * A ping never blocks or breaks an admin save: short timeouts, errors ignored, nothing sent from a local copy.
 */

const INDEXNOW_KEY = '419c748dcb28b1af5fe9b955759da502';

/** Send site addresses ('/office/baku', '/events', or full URLs) to IndexNow. */
function indexNowPing(array $paths): void {
    $paths = array_values(array_unique(array_filter($paths)));
    if (!$paths || !function_exists('curl_init')) return;
    $base = rtrim(getBaseUrl(), '/');
    $host = (string)parse_url($base, PHP_URL_HOST);
    if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
        || preg_match('/\.(test|localhost|local)$/', $host)) return;
    $urls = array_map(fn($p) => preg_match('#^https?://#', $p) ? $p : $base . $p, $paths);
    $body = json_encode([
        'host' => $host,
        'key' => INDEXNOW_KEY,
        'keyLocation' => $base . '/' . INDEXNOW_KEY . '.txt',
        'urlList' => array_slice($urls, 0, 100),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    try {
        $ch = curl_init('https://api.indexnow.org/indexnow');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
        ]);
        curl_exec($ch);
        curl_close($ch);
    } catch (\Throwable $e) {
        // A failed ping changes nothing: the sitemap still lists the address.
    }
}

/** An office's addresses that search engines know (bare + market languages), plus its old address after a slug change. */
function indexNowOffice(string $slug, ?string $countryCode, string $oldSlug = ''): void {
    $path = '/office/' . $slug;
    $paths = ['/offices', $path];
    foreach (seoOfficeLangs($countryCode) ?? SUPPORTED_LANGS as $l) $paths[] = $path . '?lang=' . $l;
    if ($oldSlug !== '' && $oldSlug !== $slug) $paths[] = '/office/' . $oldSlug;
    indexNowPing($paths);
}

/**
 * An event's address in its own language, when the event is public and listed (external-link, link-only, internal and draft
 * events stay out of search engines), plus the old address after a slug change or a delete.
 */
function indexNowEvent(array $event, string $oldSlug = ''): void {
    $paths = [];
    $slug = (string)($event['slug'] ?? '');
    if ($slug !== '' && !empty($event['is_published']) && empty($event['external_only']) && ($event['visibility'] ?? 'listed') === 'listed') {
        $lang = in_array($event['content_lang'] ?? '', SUPPORTED_LANGS, true)
            ? $event['content_lang']
            : eventGuessLang(($event['title'] ?? '') . ' ' . ($event['description'] ?? ''));
        $paths[] = '/event/' . $slug . '?lang=' . $lang;
    }
    if ($oldSlug !== '' && $oldSlug !== $slug) $paths[] = '/event/' . $oldSlug;
    if ($paths) indexNowPing(array_merge(['/events'], $paths));
}
