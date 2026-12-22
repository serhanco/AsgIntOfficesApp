<?php
/**
 * Office photos (up to OFFICE_PHOTOS_MAX per office), managed in the admin office screen and shared in the API.
 *
 * Each photo is stored in three widths with the same unique key in the file name, e.g.
 *   offices_20261127_3fa9c01b22aa.webp      large  (up to 1600 px)
 *   offices-md_20261127_3fa9c01b22aa.webp   medium (up to 800 px)
 *   offices-sm_20261127_3fa9c01b22aa.webp   small  (up to 400 px)
 * so the unused-upload cleanup keeps or removes all three together (see admin/includes/upload_cleanup.php).
 *
 * The cover photo is mirrored into offices.image_url, which the office page already uses as its top image.
 * Works before database/patch_20261127_office_photos.sql is applied: office_photos_ready() is false then,
 * the API sends no photos and the admin shows the old single image field.
 */

require_once __DIR__ . '/storage.php';

const OFFICE_PHOTOS_MAX = 5;
const OFFICE_PHOTO_SIZES = ['large' => 1600, 'medium' => 800, 'small' => 400];

/** True once the office_photos table exists. */
function office_photos_ready(): bool {
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool)getDb()->query("SHOW TABLES LIKE 'office_photos'")->fetchColumn();
        } catch (\Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Photos of the given offices as [office_id => [rows in display order]]; cover first.
 * Missing width/height (photos copied from the old image field by the patch) are read from the file once and saved.
 */
function office_photos_for(array $officeIds): array {
    $officeIds = array_values(array_unique(array_filter(array_map('intval', $officeIds))));
    if (!$officeIds || !office_photos_ready()) return [];
    $db = getDb();
    $in = implode(',', array_fill(0, count($officeIds), '?'));
    $stmt = $db->prepare("SELECT * FROM office_photos WHERE office_id IN ($in) ORDER BY office_id, is_cover DESC, sort_order, id");
    $stmt->execute($officeIds);
    $out = [];
    foreach ($stmt->fetchAll() as $p) {
        if (empty($p['width']) || empty($p['height'])) {
            $abs = upload_file_path($p['path']);
            // An image that ships with the site (not an upload), e.g. copied from the old field by the patch
            if ($abs === null && !preg_match('#^(https?:)?//#i', (string)$p['path'])) {
                $local = realpath(app_root_dir() . '/' . ltrim((string)$p['path'], '/'));
                $abs = ($local && strpos($local, app_root_dir() . '/') === 0) ? $local : null;
            }
            $info = $abs ? @getimagesize($abs) : false;
            if ($info) {
                [$p['width'], $p['height']] = [(int)$info[0], (int)$info[1]];
                try {
                    $db->prepare('UPDATE office_photos SET width = ?, height = ? WHERE id = ?')->execute([$p['width'], $p['height'], $p['id']]);
                } catch (\Throwable $e) { /* read-only is fine */ }
            }
        }
        $out[(int)$p['office_id']][] = $p;
    }
    return $out;
}

/** English alt text of a photo (API, structured data); when left empty: "Acıbadem <city> office, <country>". */
function office_photo_alt(array $photo, array $office): string {
    $alt = trim((string)($photo['alt_text'] ?? ''));
    if ($alt !== '') return $alt;
    $country = trim((string)($office['country'] ?? ''));
    return 'Acıbadem ' . trim((string)($office['display_name'] ?? $office['name'] ?? '')) . ' office' . ($country !== '' ? ', ' . $country : '');
}

/**
 * Alt text on the site: the English text typed in the admin, else "Acıbadem <city> Office" in the visitor's
 * language. Returns [alt, lang]: lang is "en" when the typed English text is shown on a page in another language
 * (screen readers then pronounce it correctly), else ''.
 */
function office_photo_page_alt(array $photo, array $office): array {
    $alt = trim((string)($photo['alt_text'] ?? ''));
    if ($alt === '') return [__('seo_office_name', $office['display_name']), ''];
    return [$alt, ($GLOBALS['current_lang'] ?? 'en') === 'en' ? '' : 'en'];
}

/** First part of a new photo's file name: acibadem-<office slug>-<country>-office (Google Images reads file names). */
function office_photo_file_slug(array $office): string {
    $slugify = function_exists('seoSlug') ? 'seoSlug' : fn($t) => trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($t)), '-');
    $slug = $slugify((string)($office['slug'] ?? ''));
    $country = $slugify((string)($office['country'] ?? ''));
    $parts = ['acibadem', $slug];
    if ($country !== '' && strpos($slug, $country) === false) $parts[] = $country;
    $parts[] = 'office';
    return implode('-', array_filter($parts, 'strlen'));
}

/** Absolute URL of a stored path (the API is read by other sites). */
function office_photo_abs_url(string $path): string {
    $url = imageUrl($path);
    if (substr($url, 0, 2) === '//') return 'https:' . $url;
    if ($url !== '' && $url[0] === '/') {
        $host = preg_replace('#^(https?://[^/]+).*$#i', '$1', rtrim(getBaseUrl(), '/'));
        return preg_match('#^https?://#i', $host) ? $host . $url : $url;
    }
    return $url;
}

/** One photo in the API shape: id, order, is_cover, alt, updated_at and sizes (url, width, height). */
function office_photo_payload(array $p, array $office, int $order): array {
    $w = (int)($p['width'] ?? 0);
    $h = (int)($p['height'] ?? 0);
    $paths = ['large' => $p['path'], 'medium' => $p['path_md'] ?: $p['path'], 'small' => $p['path_sm'] ?: $p['path']];
    $sizes = [];
    foreach (OFFICE_PHOTO_SIZES as $name => $max) {
        $own = $name === 'large' || !empty($p[$name === 'medium' ? 'path_md' : 'path_sm']);
        // A smaller copy is the large one scaled to $max px wide (never upscaled); without a copy it is the large file itself
        $scale = ($own && $w > $max) ? $max / $w : 1;
        $sizes[$name] = [
            'url' => office_photo_abs_url($paths[$name]),
            'width' => $w ? (int)round($w * $scale) : null,
            'height' => $h ? (int)round($h * $scale) : null,
        ];
    }
    $updated = $p['updated_at'] ?? $p['created_at'] ?? null;
    return [
        'id' => (int)$p['id'],
        'order' => $order,
        'is_cover' => (bool)$p['is_cover'],
        'alt' => office_photo_alt($p, $office),
        'updated_at' => $updated ? date('c', strtotime($updated)) : null,
        'sizes' => $sizes,
    ];
}

/** API fields for one office: cover_image (or null) and photos (list, empty when none). */
function office_photos_api_fields(array $office, array $photos, bool $withList = true): array {
    $list = [];
    foreach (array_values($photos) as $i => $p) $list[] = office_photo_payload($p, $office, $i + 1);
    $cover = null;
    foreach ($list as $item) {
        if ($item['is_cover']) {
            $cover = ['url' => $item['sizes']['large']['url'], 'width' => $item['sizes']['large']['width'], 'height' => $item['sizes']['large']['height'], 'alt' => $item['alt']];
            break;
        }
    }
    $fields = ['cover_image' => $cover];
    if ($withList) $fields['photos'] = $list;
    return $fields;
}

/** srcset for an <img> ("url 400w, url 800w, url 1600w"); '' when the photo has no smaller copies or no known width. */
function office_photo_srcset(array $p, array $office): string {
    $sizes = office_photo_payload($p, $office, 1)['sizes'];
    $seen = [];
    foreach (array_reverse($sizes) as $s) { // small → large
        if ($s['width'] && !isset($seen[$s['url']])) $seen[$s['url']] = $s['url'] . ' ' . $s['width'] . 'w';
    }
    return count($seen) > 1 ? implode(', ', $seen) : '';
}

/**
 * Photos as schema.org ImageObjects for the office's structured data (LocalBusiness.image): full-size URL,
 * size, English caption and credit. Google uses them for the business in Search, Maps and Images.
 */
function office_photos_schema(array $photos, array $office): array {
    $out = [];
    foreach (array_values($photos) as $i => $p) {
        $item = office_photo_payload($p, $office, $i + 1);
        $large = $item['sizes']['large'];
        $out[] = array_filter([
            '@type' => 'ImageObject',
            'contentUrl' => $large['url'],
            'url' => $large['url'],
            'width' => $large['width'],
            'height' => $large['height'],
            'thumbnailUrl' => $item['sizes']['small']['url'] !== $large['url'] ? $item['sizes']['small']['url'] : null,
            'caption' => $item['alt'],
            'representativeOfPage' => $item['is_cover'] ?: null,
            'creditText' => 'Acıbadem',
        ], fn($v) => $v !== null);
    }
    return $out;
}

/**
 * Full-size URLs of the office's images that are shown on its page (cover in the top image, all photos in the
 * gallery), for the image part of sitemap.xml. Falls back to the single image_url when there are no photo rows;
 * the site's default image is never listed.
 */
function office_sitemap_images(array $office, array $photos): array {
    if ($photos) {
        return array_values(array_unique(array_map(fn($p) => office_photo_abs_url($p['path']), $photos)));
    }
    $img = trim((string)($office['image_url'] ?? ''));
    return $img !== '' ? [office_photo_abs_url($img)] : [];
}

