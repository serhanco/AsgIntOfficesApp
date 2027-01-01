<?php
// Head office e-mail and address (not managed in the admin): one place for the whole site. The head office numbers
// are not in the code, they come from Ayarlar: see hqWhatsapp() and hqPhone() below.
const HQ_EMAIL   = 'international@acibadem.com';
const HQ_ADDRESS = 'Atatürk Mah. Feza Sok. No:3 Ataşehir / İstanbul';

require_once __DIR__ . '/language.php';
require_once __DIR__ . '/events.php';
require_once __DIR__ . '/seo.php';
require_once __DIR__ . '/structured-data.php';
require_once __DIR__ . '/measurement.php';

/**
 * Helper Functions
 * Acıbadem International Offices App
 */

/**
 * HTML escape helper (XSS prevention)
 */
function e(?string $str): string {
    return htmlspecialchars($str ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * URL of a local asset with a cache-busting version from its content
 * (scripts/build-icons.mjs writes the same version into icons.css for the icon fonts).
 */
function asset(string $path): string {
    static $versions = [];
    $path = ltrim($path, '/');
    $file = __DIR__ . '/../' . $path;
    if (!isset($versions[$path])) $versions[$path] = is_file($file) ? substr(md5_file($file), 0, 8) : '';
    return getBaseUrl() . '/' . $path . ($versions[$path] !== '' ? '?v=' . $versions[$path] : '');
}

/**
 * Get base URL dynamically
 */
function getBaseUrl(): string {
    if (defined('APP_URL') && APP_URL !== '') {
        return rtrim(APP_URL, '/');
    }
    // Behind Cloudflare / a proxy the server itself may be reached over http while the visitor is on https
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || strpos((string)($_SERVER['HTTP_CF_VISITOR'] ?? ''), '"https"') !== false;
    $protocol = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    $path = preg_replace('#/admin$#', '', $path); // links built inside the admin must still point at the public site
    return $protocol . '://' . $host . $path;
}

/** Is $ip inside the CIDR range? Works for IPv4 and IPv6. */
function ip_in_cidr(string $ip, string $cidr): bool {
    [$net, $bits] = explode('/', $cidr) + [1 => null];
    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton($net);
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) return false;
    $bits = (int)$bits;
    $bytes = intdiv($bits, 8);
    if ($bytes && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) return false;
    $rest = $bits % 8;
    if ($rest === 0) return true;
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
}

/**
 * The visitor's real IP. Behind Cloudflare every request arrives from a Cloudflare address,
 * so CF-Connecting-IP is trusted only when the connection really comes from Cloudflare.
 */
function client_ip(): string {
    $remote = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    if ($cf === '' || filter_var($cf, FILTER_VALIDATE_IP) === false) return $remote;
    $cloudflare = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];
    foreach ($cloudflare as $range) if (ip_in_cidr($remote, $range)) return $cf;
    return $remote;
}

/** Site setting saved in the admin (table site_settings). Empty string when unset or the patch is not applied yet. */
function siteSetting(string $key): string {
    static $all = null;
    if (!empty($GLOBALS['__site_settings_reload'])) { $all = null; $GLOBALS['__site_settings_reload'] = false; } // after a save in the admin
    if ($all === null) {
        $all = [];
        try {
            foreach (getDb()->query("SELECT skey, svalue FROM site_settings") as $r) $all[$r['skey']] = (string)$r['svalue'];
        } catch (\Throwable $e) {
        }
    }
    return $all[$key] ?? '';
}

/**
 * Cookie consent: visitors from the EU/EEA, UK, Switzerland and Russia (country from Cloudflare) must accept
 * before statistics and the custom codes from the admin load. Unknown country counts as "needs consent".
 * Edit CONSENT_COUNTRIES to add or remove countries (e.g. 'TR').
 */
const CONSENT_COUNTRIES = [
    'AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE',
    'IS','LI','NO','GB','CH','RU',
];

function consentRegion(): bool {
    $cc = strtoupper(trim($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''));
    if (!preg_match('/^[A-Z]{2}$/', $cc) || $cc === 'XX' || $cc === 'T1') return true;
    return in_array($cc, CONSENT_COUNTRIES, true);
}

/** 'yes', 'no' or '' (not chosen yet) */
function consentChoice(): string {
    $v = $_COOKIE['asg_consent'] ?? '';
    return $v === 'yes' || $v === 'no' ? $v : '';
}

/** 'basic': nothing loads before consent. 'advanced': Google tags load in denied mode and switch on after consent (Consent Mode v2). */
function consentMode(): string {
    return siteSetting('consent_mode') === 'advanced' ? 'advanced' : 'basic';
}

/** May statistics and custom codes load for this visitor? */
function analyticsAllowed(): bool {
    return !consentRegion() || consentMode() === 'advanced' || consentChoice() === 'yes';
}

/** Google Consent Mode v2 default state, printed before any Google tag. Only for visitors who are asked for consent. */
function consentDefaultScript(): string {
    if (!showConsentUi()) return '';
    $v = consentChoice() === 'yes' ? 'granted' : 'denied';
    return '<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}'
        . "gtag('consent','default',{ad_storage:'$v',ad_user_data:'$v',ad_personalization:'$v',analytics_storage:'$v',functionality_storage:'granted',security_storage:'granted',wait_for_update:500});</script>\n";
}

/** Count one cookie bar choice for today and the visitor's country (no visitor data is kept). Needs the consent_stats patch. */
function consentStatRecord(string $choice): void {
    if ($choice !== 'yes' && $choice !== 'no') return;
    $cc = cfCountry();
    if (!preg_match('/^[A-Z]{2}$/', $cc) || $cc === 'XX' || $cc === 'T1') $cc = '--';
    try {
        getDb()->prepare("INSERT INTO consent_stats (day, country, choice, n) VALUES (CURDATE(), ?, ?, 1) ON DUPLICATE KEY UPDATE n = n + 1")
            ->execute([$cc, $choice]);
    } catch (\Throwable $e) {
        // Table not there yet (patch not applied): nothing to count into
    }
}

/**
 * Cookie bar choices of the last $days days: ['ready' => bool, 'yes' => int, 'no' => int, 'countries' => [cc => ['yes' => n, 'no' => n]]].
 * 'ready' is false until the consent_stats patch is applied.
 */
function consentStats(int $days = 30): array {
    $out = ['ready' => false, 'yes' => 0, 'no' => 0, 'countries' => []];
    try {
        $st = getDb()->prepare("SELECT country, choice, SUM(n) AS n FROM consent_stats WHERE day >= CURDATE() - INTERVAL ? DAY GROUP BY country, choice");
        $st->execute([max(1, $days) - 1]);
        $out['ready'] = true;
        foreach ($st as $r) {
            $n = (int)$r['n'];
            $out[$r['choice']] += $n;
            $out['countries'][$r['country']][$r['choice']] = $n;
        }
    } catch (\Throwable $e) {
        // Table not there yet
    }
    uasort($out['countries'], fn($a, $b) => (($b['yes'] ?? 0) + ($b['no'] ?? 0)) <=> (($a['yes'] ?? 0) + ($a['no'] ?? 0)));
    return $out;
}

/** Number for the "countries served" tile: [number, suffix]. Admin setting, default 90+. */
function statServed(): array {
    $v = trim(siteSetting('stat_served'));
    if (!preg_match('/^(\d{1,5})(\+?)$/', $v, $m)) return [90, '+'];
    return [(int)$m[1], $m[2]];
}

/** Show the cookie bar / preferences link to this visitor? */
function showConsentUi(): bool {
    return consentRegion() && !isAdminVisitor();
}

/** Custom code from the admin for a slot (head_code, body_code, footer_code). Not printed for logged-in admins (their visits are not tracked) or before consent. */
function customCode(string $slot): string {
    return isAdminVisitor() || !analyticsAllowed() ? '' : siteSetting($slot);
}

/** GA4 measurement ID: admin setting, then config.php GA4_ID, then the built-in default. 'kapat' in the admin turns it off. */
function ga4Id(): string {
    $v = trim(siteSetting('ga4_id'));
    if (strtolower($v) === 'kapat') return '';
    if (preg_match('/^G-[A-Z0-9]{4,20}$/', $v)) return $v;
    return defined('GA4_ID') ? GA4_ID : 'G-QN9G5K8F63';
}

/** Where the GA4 ID comes from: 'admin' (Ayarlar), 'config' (config.php GA4_ID), 'default' or 'off'. */
function ga4IdSource(): string {
    $v = trim(siteSetting('ga4_id'));
    if (strtolower($v) === 'kapat') return 'off';
    if (preg_match('/^G-[A-Z0-9]{4,20}$/', $v)) return 'admin';
    if (defined('GA4_ID')) return GA4_ID === '' ? 'off' : 'config';
    return 'default';
}

/** Why the GA4 tag is not on this page (printed as an HTML comment, so a page source check shows it). */
function ga4SkipReason(): string {
    if (ga4Id() === '') return 'off';
    if (isAdminVisitor()) return 'skipped, signed-in admin (open the site in a private window to be measured)';
    if (!analyticsAllowed()) return 'waiting for cookie consent';
    return 'loaded';
}

/** Country code Cloudflare sent for this request, '' when the header is missing. */
function cfCountry(): string {
    $cc = strtoupper(trim($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''));
    return preg_match('/^[A-Z0-9]{2}$/', $cc) ? $cc : '';
}

/**
 * Get all offices
 */
function getAllOffices(bool $activeOnly = true): array {
    $db = getDb();
    $sql = 'SELECT * FROM offices';
    if ($activeOnly) $sql .= ' WHERE is_active = 1';
    $sql .= ' ORDER BY country ASC, display_name ASC';
    $stmt = $db->query($sql);
    return $stmt->fetchAll();
}

/** One office as /api/offices returns it. Shared with the API documentation page (/api) so the two never drift apart. */
/**
 * One office in the offices API. With $photos (rows from office_photos_for(), [] for none) the record also gets
 * cover_image and, unless $withPhotoList is false, photos. New fields are only ever added, never renamed or removed.
 */
function apiOfficePayload(array $o, ?array $photos = null, bool $withPhotoList = true): array {
    $base = [
        'id' => (int)$o['id'],
        'name' => $o['name'],
        'display_name' => $o['display_name'],
        'slug' => $o['slug'],
        'country' => $o['country'],
        'country_code' => $o['country_code'],
        'address' => $o['address'],
        'phone' => $o['phone'],
        'whatsapp' => officeApiWhatsapp($o),
        'email' => $o['email'],
        'latitude' => (float)$o['latitude'],
        'longitude' => (float)$o['longitude']
    ];
    if ($photos === null) return $base;
    require_once __DIR__ . '/office_photos.php';
    return $base + office_photos_api_fields($o, $photos, $withPhotoList);
}

/** Number of active offices (menu badge). */
function activeOfficeCount(): int {
    static $n = null;
    if ($n === null) {
        try {
            $n = (int)getDb()->query('SELECT COUNT(*) FROM offices WHERE is_active = 1')->fetchColumn();
        } catch (\Throwable $e) {
            $n = 0;
        }
    }
    return $n;
}

/** Digits of a phone number, as wa.me and the measurement script want them ('+90 500 000 00 00' -> '905000000000'). */
function phoneDigits(string $number): string {
    return preg_replace('/\D/', '', $number);
}

/**
 * A phone number typed in the admin is accepted when it has 8 to 15 digits and only +, spaces, dots, dashes and brackets
 * around them. '' is accepted (= no number).
 */
function phoneNumberValid(string $number): bool {
    if ($number === '') return true;
    $n = strlen(phoneDigits($number));
    return $n >= 8 && $n <= 15 && preg_match('/^\+?[0-9 ().\-]+$/', $number) === 1;
}

/**
 * Head office WhatsApp line, as typed in Ayarlar (e.g. '+90 500 000 00 00'). The number is not written in the code:
 * '' (not entered yet) hides every head office WhatsApp button (top menu, head office card, event pages, request form, footer).
 */
function hqWhatsapp(): string {
    return trim(siteSetting('hq_whatsapp'));
}

/**
 * Head office phone (call centre) as shown on the site: '' when it is switched off in Ayarlar (the default) or not entered.
 * Used by the finder's head office card, the footer, the mobile menu, event contact boxes and the structured data.
 */
function hqPhone(): string {
    return siteSetting('hq_phone_show') === '1' ? trim(siteSetting('hq_phone')) : '';
}

/**
 * Office and event WhatsApp buttons, switched in the admin (Dashboard or Ayarlar):
 *   'off'    hidden (default; the numbers stay in the database)
 *   'own'    each office's own number; offices without one show no button
 *   'shared' every office and event button goes to one number entered in the admin (crisis / pool line),
 *            offices without their own number included
 * Before 2026-12 the switch was the 'office_whatsapp' setting (1 = own); it is still read when 'office_wa_mode' is not set.
 * Head office WhatsApp (menu, head office card, request form, footer) is not affected.
 */
function officeWaMode(): string {
    $mode = siteSetting('office_wa_mode');
    if (!in_array($mode, ['off', 'own', 'shared'], true)) $mode = siteSetting('office_whatsapp') === '1' ? 'own' : 'off';
    if ($mode === 'shared' && officeWaShared() === '') $mode = 'off'; // never point buttons at an empty number
    return $mode;
}

/** The one number used by every office and event WhatsApp button in 'shared' mode, as typed in the admin. */
function officeWaShared(): string {
    return trim(siteSetting('office_wa_shared'));
}

function officeWhatsappEnabled(): bool {
    return officeWaMode() !== 'off';
}

/**
 * Head office WhatsApp button and number in the site footer, switched on in the admin (Ayarlar).
 * Hidden by default (temporarily, 2026-11): an unset setting (or no site_settings table yet) counts as off.
 * Header, head office card and event request form keep their head office WhatsApp.
 */
function footerWhatsappEnabled(): bool {
    return siteSetting('footer_whatsapp') === '1' && hqWhatsapp() !== '';
}

/**
 * WhatsApp number of an office, digits only ('' = none, the button is hidden). In 'shared' mode the shared number.
 * Before the whatsapp column exists (patch not applied yet) the phone number is used, as before.
 */
function officeWhatsapp(array $office): string {
    if (officeWaMode() === 'shared') return phoneDigits(officeWaShared());
    $value = array_key_exists('whatsapp', $office) ? (string)$office['whatsapp'] : (string)($office['phone'] ?? '');
    return phoneDigits($value);
}

/** WhatsApp number of an office in the offices API: as typed (unchanged format), the shared number in 'shared' mode, '' when off. */
function officeApiWhatsapp(array $o): string {
    $mode = officeWaMode();
    if ($mode === 'off') return '';
    if ($mode === 'shared') return officeWaShared();
    return (string)(array_key_exists('whatsapp', $o) ? $o['whatsapp'] : $o['phone']);
}

/**
 * Get single office by slug
 */
function getOfficeBySlug(string $slug): ?array {
    $db = getDb();
    $stmt = $db->prepare('SELECT * FROM offices WHERE slug = :slug AND is_active = 1 LIMIT 1');
    $stmt->execute([':slug' => $slug]);
    $result = $stmt->fetch();
    return $result ?: null;
}

/**
 * Get offices by country
 */
function getOfficesByCountry(string $country, ?int $excludeId = null): array {
    $db = getDb();
    $sql = 'SELECT * FROM offices WHERE country = :country AND is_active = 1';
    $params = [':country' => $country];
    if ($excludeId !== null) {
        $sql .= ' AND id != :excludeId';
        $params[':excludeId'] = $excludeId;
    }
    $sql .= ' ORDER BY display_name ASC';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Get countries with office count
 */
function getCountriesWithCount(): array {
    $db = getDb();
    $stmt = $db->query('SELECT country, country_code, COUNT(*) as office_count FROM offices WHERE is_active = 1 GROUP BY country, country_code ORDER BY country ASC');
    return $stmt->fetchAll();
}

/**
 * Generate URL-safe slug
 */
function generateSlug(string $text): string {
    $slug = mb_strtolower($text, 'UTF-8');
    $slug = preg_replace('/[^a-z0-9\-]/', '-', $slug);
    $slug = preg_replace('/-+/', '-', $slug);
    return trim($slug, '-');
}

/**
 * Get flag image URL
 */
function getFlagUrl(string $countryCode): string {
    return 'https://flagcdn.com/w40/' . strtolower($countryCode) . '.png';
}

/**
 * Get flag HTML img tag
 */
function getFlagImg(string $country, ?string $countryCode): string {
    if ($countryCode) {
        return '<img src="' . e(getFlagUrl($countryCode)) . '" alt="' . e($country) . '" class="w-6 h-auto object-cover rounded shadow-sm" loading="lazy">';
    }
    return '<i class="ph-fill ph-flag text-gray-400"></i>';
}

/**
 * Calculate Haversine distance in km
 */
function haversineDistance(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $R = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat/2) * sin($dLat/2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon/2) * sin($dLon/2);
    $c = 2 * atan2(sqrt($a), sqrt(1-$a));
    return $R * $c;
}

/**
 * Resolve a stored image path to a URL.
 * Absolute URLs and root-relative paths are returned as is; paths saved by the
 * admin upload (e.g. "assets/images/uploads/...") are prefixed with the base URL.
 * Returns $default when the path is empty.
 */
function imageUrl(?string $path, string $default = ''): string {
    $path = trim((string)$path);
    if ($path === '') return $default;
    if (preg_match('#^(https?:)?//#i', $path) || $path[0] === '/') return $path;
    return getBaseUrl() . '/' . ltrim($path, '/');
}

/**
 * Is the current visitor a logged-in admin? Only looks at an existing session
 * (never starts one for anonymous visitors).
 */
function isAdminVisitor(): bool {
    if (session_status() === PHP_SESSION_NONE) {
        if (empty($_COOKIE[session_name()])) return false;
        session_start();
    }
    return isset($_SESSION['admin_user_id']);
}

/**
 * Status shown for a team member. For now everyone shows as "online";
 * define('TEAM_STATUS_LIVE', true) in config.php to show the status saved in the admin panel.
 */
function teamStatus(array $member): string {
    if (!defined('TEAM_STATUS_LIVE') || !TEAM_STATUS_LIVE) return 'online';
    return $member['status'] ?? 'online';
}

/**
 * Get office URL
 */
function officeUrl(string $slug): string {
    return getBaseUrl() . '/office/' . $slug;
}

/**
 * Get team members for a specific office
 */
function getOfficeTeam(int $officeId): array {
    try {
        $db = getDb();
        $stmt = $db->prepare("SELECT * FROM office_teams WHERE office_id = ? ORDER BY sort_order ASC, id ASC");
        if (!$stmt) return [];
        $stmt->execute([$officeId]);
        return $stmt->fetchAll();
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * Get recent activities for a specific office
 */
function getOfficeActivities(int $officeId): array {
    // Events moved to events + event_locations (one event, several offices/venues)
    if (eventsReady()) {
        $rows = [];
        foreach (getEventsForOffice($officeId) as $ev) {
            $rows[] = ['id' => $ev['id'], 'tag_key' => $ev['tag_key'], 'title' => $ev['title'], 'description' => $ev['description'],
                       'activity_date' => $ev['start'], 'sort_order' => $ev['sort_order'],
                       'url' => $ev['href'], 'ext' => $ev['href_ext'], 'start' => $ev['start'], 'end' => $ev['end'], 'status' => $ev['status']];
        }
        usort($rows, fn($a, $b) => [$a['sort_order'], $a['id']] <=> [$b['sort_order'], $b['id']]);
        return $rows;
    }
    try {
        $db = getDb();
        $stmt = $db->prepare("SELECT * FROM office_activities WHERE office_id = ? ORDER BY sort_order ASC, id ASC");
        if (!$stmt) return [];
        $stmt->execute([$officeId]);
        return $stmt->fetchAll();
    } catch (\Throwable $e) {
        // Table may not exist yet (patch not applied). Fail silently.
        return [];
    }
}
