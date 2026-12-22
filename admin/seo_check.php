<?php
/**
 * Arama kontrolü: every address in the sitemap is opened (from the browser, a few at a time) and checked the way a
 * search engine reads it: status, canonical, robots, hreflang, structured data, title, description, H1.
 * Nothing is stored and nothing is sent anywhere; the pages are read as HTML only (no scripts run, so no analytics hit).
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sitemap-data.php';
require_admin_login();

// Page names in Turkish, like the rest of the admin (not in the language last picked on the site)
$GLOBALS['current_lang'] = 'tr';
$GLOBALS['__translations'] = array_merge(require __DIR__ . '/../lang/en.php', require __DIR__ . '/../lang/tr.php');

$groupNames = ['pages' => 'Sayfa', 'offices' => 'Ofis', 'events' => 'Etkinlik'];
$checks = [];
foreach (sitemapEntries() as $entry) {
    if (!empty($entry['single'])) {
        $urls = [$entry['langs'][0] => seoUrl($entry['path'], $entry['langs'][0])];
        $alternates = 0;
    } else {
        $all = seoAlternates($entry['path'], $entry['langs'] ?? null);
        $urls = array_diff_key($all, ['x-default' => true]);
        $alternates = count($all);
    }
    foreach ($urls as $lang => $url) {
        $p = parse_url($url);
        $checks[] = [
            'group' => $entry['group'],
            'label' => (string)$entry['label'],
            'lang' => $lang,
            'path' => ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : ''),
            'alternates' => $alternates,
        ];
    }
}
$counts = array_count_values(array_column($checks, 'group'));
$nav = ['index.php' => 'Dashboard', 'offices.php' => 'Ofisler', 'teams.php' => 'Ekipler', 'events.php' => 'Etkinlikler', 'event_requests.php' => 'Talepler', 'settings.php' => 'Ayarlar', 'seo_check.php' => 'Arama kontrolü', 'admins.php' => 'Yöneticiler', '../apply_update.php' => 'Güncellemeler'];
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Arama kontrolü - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <aside class="w-64 shrink-0 bg-gray-900 text-white md:sticky md:top-0 md:h-screen flex-col hidden md:flex">
        <div class="h-16 shrink-0 flex items-center px-6 border-b border-gray-800 font-bold text-lg">Acıbadem Admin</div>
        <nav class="flex-1 min-h-0 overflow-y-auto px-4 py-6 space-y-2">
            <?php foreach ($nav as $href => $label): ?>
            <a href="<?= $href ?>" class="block px-4 py-2 rounded-md <?= $href === 'seo_check.php' ? 'bg-gray-800 text-white' : 'text-gray-300 hover:bg-gray-800 hover:text-white' ?>"><?= $label ?></a>
            <?php endforeach; ?>
            <a href="../" target="_blank" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Siteyi gör ↗</a>
        </nav>
    </aside>

    <main class="flex-1 flex flex-col min-w-0">
        <header class="h-16 bg-white shadow-sm flex items-center px-4 md:px-8">
            <h2 class="text-xl font-semibold text-gray-800">Arama kontrolü</h2>
        </header>
        <nav class="md:hidden bg-gray-900 text-sm flex overflow-x-auto">
            <?php foreach ($nav as $href => $label): ?>
            <a href="<?= $href ?>" class="px-4 py-3 whitespace-nowrap <?= $href === 'seo_check.php' ? 'text-white bg-gray-800' : 'text-gray-300' ?>"><?= $label ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="p-4 md:p-8 w-full max-w-6xl space-y-6">
            <div class="bg-white rounded-lg shadow-sm p-5 md:p-6">
                <p class="text-gray-700 text-sm leading-relaxed">
                    Site haritasındaki <strong><?= count($checks) ?></strong> adres
                    (<?= (int)($counts['pages'] ?? 0) ?> sayfa, <?= (int)($counts['offices'] ?? 0) ?> ofis, <?= (int)($counts['events'] ?? 0) ?> etkinlik adresi)
                    Google'ın okuduğu gibi açılıp kontrol edilir: sayfa açılıyor mu, kendi adresini mi gösteriyor (canonical), dizine kapalı mı,
                    dil bağlantıları (hreflang), yapılandırılmış veri (ofis, etkinlik, breadcrumb), başlık ve açıklama uzunluğu, tek H1.
                    Kontrol yalnızca sizin tarayıcınızda çalışır, hiçbir yere bir şey göndermez ve ziyaret istatistiklerine yansımaz.
                </p>
                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <button id="start" type="button" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-md text-sm font-medium">Kontrolü başlat</button>
                    <select id="group" class="border border-gray-300 rounded-md px-3 py-2 text-sm">
                        <option value="">Tümü</option>
                        <?php foreach ($groupNames as $g => $n): ?><option value="<?= $g ?>"><?= $n ?> (<?= (int)($counts[$g] ?? 0) ?>)</option><?php endforeach; ?>
                    </select>
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700"><input id="onlyIssues" type="checkbox" class="rounded"> Yalnızca sorunlu olanlar</label>
                    <span id="progress" class="text-sm text-gray-500"></span>
                </div>
                <div id="summary" class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-3 hidden">
                    <div class="rounded-md bg-gray-50 border border-gray-200 px-4 py-3"><div class="text-xs text-gray-500">Kontrol edilen</div><div id="sDone" class="text-2xl font-semibold text-gray-800">0</div></div>
                    <div class="rounded-md bg-green-50 border border-green-200 px-4 py-3"><div class="text-xs text-green-700">Sorunsuz</div><div id="sOk" class="text-2xl font-semibold text-green-700">0</div></div>
                    <div class="rounded-md bg-amber-50 border border-amber-200 px-4 py-3"><div class="text-xs text-amber-700">Uyarı</div><div id="sWarn" class="text-2xl font-semibold text-amber-700">0</div></div>
                    <div class="rounded-md bg-red-50 border border-red-200 px-4 py-3"><div class="text-xs text-red-700">Hata</div><div id="sErr" class="text-2xl font-semibold text-red-700">0</div></div>
                </div>
                <ul id="siteChecks" class="mt-4 space-y-1 text-sm"></ul>
            </div>

            <div class="bg-white rounded-lg shadow-sm overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-gray-500 text-xs uppercase tracking-wide">
                        <tr><th class="text-left px-4 py-3 w-10"></th><th class="text-left px-4 py-3">Adres</th><th class="text-left px-4 py-3">Tür</th><th class="text-left px-4 py-3">Bulunanlar</th></tr>
                    </thead>
                    <tbody id="rows" class="divide-y divide-gray-100"></tbody>
                </table>
            </div>

            <div class="text-xs text-gray-500 leading-relaxed">
                <p><strong>Hata</strong>: sayfa açılmıyor, başka adrese yönleniyor, dizine kapalı (noindex) ya da canonical başka adresi gösteriyor. Bu adres site haritasında olmamalı ya da düzeltilmeli.</p>
                <p><strong>Uyarı</strong>: sayfa dizine girebilir ama eksik var (ör. tarihi girilmemiş etkinlikte Event verisi yok, başlık çok uzun, açıklama yok).</p>
            </div>
        </div>
    </main>

<script>
(() => {
    const CHECKS = <?= json_encode($checks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const GROUPS = <?= json_encode($groupNames, JSON_UNESCAPED_UNICODE) ?>;
    const INDEXNOW_KEY = <?= json_encode(INDEXNOW_KEY) ?>;
    const ORIGIN = location.origin;
    const $ = (id) => document.getElementById(id);
    const rowsEl = $('rows');
    let running = false;

    const norm = (u) => { try { const x = new URL(u, ORIGIN); return x.pathname + x.search; } catch (e) { return String(u); } };
    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; };

    function typesOf(node, out) {
        if (Array.isArray(node)) { node.forEach((n) => typesOf(n, out)); return; }
        if (!node || typeof node !== 'object') return;
        if (node['@type']) [].concat(node['@type']).forEach((t) => out.add(t));
        if (node['@graph']) typesOf(node['@graph'], out);
    }

    async function checkOne(c) {
        const issues = [];   // [level, text]  level: 'err' | 'warn'
        const found = [];
        let res;
        try {
            res = await fetch(c.path, { credentials: 'omit', cache: 'no-store' });
        } catch (e) {
            return { issues: [['err', 'Sayfa açılamadı']], found };
        }
        if (res.redirected) issues.push(['err', 'Başka adrese yönleniyor: ' + norm(res.url)]);
        if (!res.ok) issues.push(['err', 'HTTP ' + res.status]);
        const robotsHeader = res.headers.get('X-Robots-Tag') || '';
        const html = await res.text();
        const doc = new DOMParser().parseFromString(html, 'text/html');

        const robots = ((doc.querySelector('meta[name="robots"]') || {}).content || '') + ' ' + robotsHeader;
        if (/noindex/i.test(robots)) issues.push(['err', 'Dizine kapalı (noindex)']);

        const canonicalEl = doc.querySelector('link[rel="canonical"]');
        const canonical = canonicalEl ? canonicalEl.getAttribute('href') || '' : '';
        if (!canonical) issues.push(['err', 'Canonical yok']);
        else if (norm(canonical) !== norm(c.path)) issues.push(['err', 'Canonical başka adresi gösteriyor: ' + norm(canonical)]);
        else if (!canonical.startsWith(ORIGIN)) issues.push(['warn', 'Canonical başka alan adında: ' + canonical.replace(/^(https?:\/\/[^/]+).*/, '$1')]);

        const htmlLang = (doc.documentElement.getAttribute('lang') || '').toLowerCase();
        if (c.lang !== 'x-default' && htmlLang && !htmlLang.startsWith(c.lang.toLowerCase())) issues.push(['warn', 'Sayfa dili ' + htmlLang + ', beklenen ' + c.lang]);

        const hreflang = doc.querySelectorAll('link[rel="alternate"][hreflang]').length;
        if (c.alternates && hreflang !== c.alternates) issues.push(['warn', 'hreflang ' + hreflang + ' (site haritasında ' + c.alternates + ')']);
        found.push('hreflang ' + hreflang);

        const title = (doc.querySelector('title') || {}).textContent || '';
        if (!title.trim()) issues.push(['err', 'Başlık (title) yok']);
        else if (title.length > 70) issues.push(['warn', 'Başlık uzun (' + title.length + ' karakter)']);
        found.push('başlık ' + title.length);

        const desc = (doc.querySelector('meta[name="description"]') || {}).content || '';
        if (!desc.trim()) issues.push(['warn', 'Açıklama (description) yok']);
        else if (desc.length > 170) issues.push(['warn', 'Açıklama uzun (' + desc.length + ' karakter)']);
        else if (desc.length < 50) issues.push(['warn', 'Açıklama kısa (' + desc.length + ' karakter)']);
        found.push('açıklama ' + desc.length);

        const h1 = doc.querySelectorAll('h1').length;
        if (h1 !== 1) issues.push(['warn', h1 + ' adet H1']);

        const types = new Set();
        let badJson = 0;
        doc.querySelectorAll('script[type="application/ld+json"]').forEach((s) => {
            try { typesOf(JSON.parse(s.textContent), types); } catch (e) { badJson++; }
        });
        if (badJson) issues.push(['err', 'Yapılandırılmış veri okunamıyor (JSON hatası)']);
        if (c.group === 'offices' && !['LocalBusiness', 'MedicalBusiness', 'MedicalClinic'].some((t) => types.has(t))) issues.push(['warn', 'Ofis verisi (LocalBusiness) yok']);
        if (c.group === 'events' && !types.has('Event') && ![...types].some((t) => /Event$/.test(t))) issues.push(['warn', 'Etkinlik verisi (Event) yok: lokasyona tarih girilmemiş olabilir']);
        if (c.path !== '/' && !c.path.startsWith('/?') && !types.has('BreadcrumbList')) issues.push(['warn', 'Breadcrumb yok']);
        if (types.size) found.push([...types].filter((t) => !['WebSite', 'WebPage', 'ListItem', 'PostalAddress', 'GeoCoordinates', 'ImageObject', 'Place', 'Offer', 'Country', 'City'].includes(t)).join(', '));
        return { issues, found };
    }

    function render(c, r) {
        const level = r.issues.some((i) => i[0] === 'err') ? 'err' : (r.issues.length ? 'warn' : 'ok');
        const tr = el('tr', level === 'ok' ? 'row-ok' : 'row-issue');
        tr.dataset.group = c.group;
        tr.dataset.level = level;
        tr.appendChild(el('td', 'px-4 py-2 text-lg ' + (level === 'ok' ? 'text-green-600' : level === 'warn' ? 'text-amber-500' : 'text-red-600'), level === 'ok' ? '✓' : level === 'warn' ? '!' : '✗'));
        const tdUrl = el('td', 'px-4 py-2');
        const a = el('a', 'text-blue-700 hover:underline break-all', c.path);
        a.href = c.path; a.target = '_blank'; a.rel = 'noopener';
        tdUrl.appendChild(el('div', 'text-gray-800 font-medium', c.label));
        tdUrl.appendChild(a);
        tr.appendChild(tdUrl);
        tr.appendChild(el('td', 'px-4 py-2 text-gray-500 whitespace-nowrap', (GROUPS[c.group] || c.group) + ' · ' + c.lang));
        const tdF = el('td', 'px-4 py-2');
        r.issues.forEach(([lv, text]) => tdF.appendChild(el('div', lv === 'err' ? 'text-red-700' : 'text-amber-700', text)));
        tdF.appendChild(el('div', 'text-gray-400 text-xs', r.found.filter(Boolean).join(' · ')));
        tr.appendChild(tdF);
        rowsEl.appendChild(tr);
        applyFilter(tr);
        return level;
    }

    function applyFilter(tr) {
        const g = $('group').value, only = $('onlyIssues').checked;
        const rows = tr ? [tr] : rowsEl.querySelectorAll('tr');
        rows.forEach((row) => { row.hidden = (g && row.dataset.group !== g) || (only && row.dataset.level === 'ok'); });
    }
    $('group').addEventListener('change', () => applyFilter());
    $('onlyIssues').addEventListener('change', () => applyFilter());

    async function siteChecks() {
        const ul = $('siteChecks');
        ul.textContent = '';
        const line = (ok, text) => ul.appendChild(el('li', ok ? 'text-green-700' : 'text-red-700', (ok ? '✓ ' : '✗ ') + text));
        try {
            const r = await fetch('/sitemap.xml', { cache: 'no-store' });
            const x = new DOMParser().parseFromString(await r.text(), 'application/xml');
            const children = x.querySelectorAll('sitemap > loc').length;
            line(r.ok && children > 0, 'Site haritası dizini: ' + children + ' alt harita (sayfalar, ofisler, etkinlikler)');
        } catch (e) { line(false, 'Site haritası açılamadı'); }
        try {
            const r = await fetch('/robots.txt', { cache: 'no-store' });
            const t = await r.text();
            line(r.ok && /sitemap:/i.test(t), 'robots.txt site haritasını gösteriyor');
        } catch (e) { line(false, 'robots.txt açılamadı'); }
        try {
            const r = await fetch('/' + INDEXNOW_KEY + '.txt', { cache: 'no-store' });
            line(r.ok && (await r.text()).trim() === INDEXNOW_KEY, 'IndexNow anahtar dosyası yerinde (yeni ve değişen sayfalar Bing ve Yandex\'e hemen bildirilir)');
        } catch (e) { line(false, 'IndexNow anahtar dosyası açılamadı'); }
    }

    $('start').addEventListener('click', async () => {
        if (running) return;
        running = true;
        $('start').disabled = true;
        $('start').classList.add('opacity-50');
        rowsEl.textContent = '';
        $('summary').classList.remove('hidden');
        const tally = { done: 0, ok: 0, warn: 0, err: 0 };
        const show = () => { $('sDone').textContent = tally.done; $('sOk').textContent = tally.ok; $('sWarn').textContent = tally.warn; $('sErr').textContent = tally.err; $('progress').textContent = tally.done + ' / ' + CHECKS.length; };
        siteChecks();
        let next = 0;
        const worker = async () => {
            while (next < CHECKS.length) {
                const c = CHECKS[next++];
                const level = render(c, await checkOne(c));
                tally.done++; tally[level]++; show();
            }
        };
        await Promise.all([worker(), worker(), worker()]);
        $('progress').textContent = 'Bitti: ' + CHECKS.length + ' adres';
        running = false;
        $('start').disabled = false;
        $('start').classList.remove('opacity-50');
        $('start').textContent = 'Yeniden kontrol et';
    });
})();
</script>
</body>
</html>
