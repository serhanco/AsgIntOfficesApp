<?php
/**
 * SSS (frequently asked questions): list, the ready-made question set, and the switch that shows the database
 * questions on office pages. Editing one question: faq_edit.php. Per office: the "SSS" box on the office screen.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/faq.php';
require_admin_login();

$db = getDb();
$ready = faqReady();
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$action = $_POST['action'] ?? '';

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'import') {
        [$q, $t] = faqSeedImport();
        header('Location: faq.php?msg=imported&q=' . $q . '&t=' . $t);
        exit;
    }
    if ($action === 'source') {
        $v = ($_POST['source'] ?? '') === 'db' ? 'db' : 'static';
        $db->prepare("INSERT INTO site_settings (skey, svalue) VALUES ('faq_source', ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)")->execute([$v]);
        header('Location: faq.php?msg=source');
        exit;
    }
    if ($action === 'toggle' && $id > 0) {
        $db->prepare("UPDATE faq_items SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
        header('Location: faq.php?msg=toggled#q' . $id);
        exit;
    }
    if ($action === 'delete' && $id > 0) {
        $db->prepare("DELETE FROM faq_items WHERE id = ?")->execute([$id]);
        header('Location: faq.php?msg=deleted');
        exit;
    }
}

$items = $ready ? faqAll(false) : [];
$pending = $ready ? faqSeedPending() : ['new' => [], 'langs' => []];
$pendingLangs = array_sum(array_map('count', $pending['langs']));
$source = siteSetting('faq_source') === 'db' ? 'db' : 'static';
$offices = $db->query("SELECT id, display_name, country, country_code, slug FROM offices WHERE is_active = 1 ORDER BY country, display_name")->fetchAll();
$officeName = [];
foreach ($offices as $o) $officeName[(int)$o['id']] = $o['display_name'];
$countryName = [];
foreach ($offices as $o) if ($o['country_code']) $countryName[strtolower($o['country_code'])] = $o['country'];
$officeCountry = [];
foreach ($offices as $o) $officeCountry[(int)$o['id']] = strtolower((string)$o['country_code']);
$previewOffice = $offices[0] ?? null;

// Where a question is shown, in a few words
$where = function (array $it) use ($officeName, $countryName, $items, $h): string {
    $parts = [];
    if ($it['scope'] === 'all') $parts[] = 'Tüm ofisler';
    foreach ($it['show_countries'] as $cc) $parts[] = $h($countryName[$cc] ?? strtoupper($cc));
    if ($it['show_offices']) {
        $names = array_map(fn($oid) => $officeName[$oid] ?? ('#' . $oid), $it['show_offices']);
        $parts[] = count($names) <= 2 ? $h(implode(', ', $names)) : count($names) . ' ofis';
    }
    if (!$parts) $parts[] = '<span class="text-red-600">Hiçbir yer seçilmedi</span>';
    $out = implode(' · ', $parts);
    $hidden = count($it['hide_offices']) + count($it['hide_countries']);
    if ($hidden) $out .= ' <span class="text-gray-500">(' . $hidden . ' yerde gizli)</span>';
    if ($it['replaces_id'] && isset($items[$it['replaces_id']])) {
        $r = $items[$it['replaces_id']];
        $out .= '<div class="text-xs text-indigo-700 mt-0.5">"' . $h(mb_strimwidth((string)($r['t'][FAQ_SOURCE_LANG]['question'] ?? $r['code']), 0, 50, '…')) . '" sorusunun yerine</div>';
    }
    return $out;
};

// Filters
$fTopic = (string)($_GET['topic'] ?? '');
$fState = (string)($_GET['state'] ?? '');
$fLang = (string)($_GET['tr'] ?? '');
$rows = [];
foreach ($items as $it) {
    if ($fTopic !== '' && $it['topic'] !== $fTopic) continue;
    if ($fState === 'on' && !(int)$it['is_active']) continue;
    if ($fState === 'off' && (int)$it['is_active']) continue;
    $langsDone = array_keys(array_filter($it['t'], fn($t) => trim((string)$t['question']) !== '' && trim((string)$t['answer']) !== ''));
    $stale = array_values(array_filter($langsDone, fn($l) => faqIsStale($it, $l)));
    $reviewed = array_values(array_filter($langsDone, fn($l) => ($it['t'][$l]['status'] ?? '') === 'reviewed' || $l === FAQ_SOURCE_LANG));
    $prio = faqPriorityLangs(faqItemCountries($it, $officeCountry));
    $prioReviewed = count(array_intersect($prio, $reviewed));
    $missing = array_values(array_diff(SUPPORTED_LANGS, $langsDone));
    if ($fLang === 'missing' && !$missing) continue;
    if ($fLang === 'stale' && !$stale) continue;
    if ($fLang === 'review' && $prioReviewed >= count($prio)) continue;
    $rows[] = $it + ['_done' => count($langsDone), '_stale' => $stale, '_missing' => $missing, '_prio' => $prio, '_prioReviewed' => $prioReviewed];
}
$msg = $_GET['msg'] ?? '';
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SSS - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <?= admin_sidebar('faq.php') ?>

    <main class="flex-1 flex flex-col min-w-0">
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-4 md:px-8 gap-4">
            <h2 class="text-xl font-semibold text-gray-800">Sıkça Sorulan Sorular (SSS)</h2>
            <?php if ($ready): ?>
            <a href="faq_edit.php" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-md text-sm font-medium whitespace-nowrap">+ Yeni soru</a>
            <?php endif; ?>
        </header>
        <?= admin_mobile_nav('faq.php') ?>

        <div class="flex-1 overflow-auto p-4 md:p-8 space-y-6">
            <?php if (!$ready): ?>
            <div class="bg-yellow-50 border border-yellow-200 text-yellow-900 rounded-lg p-5 text-sm">
                SSS'yi buradan yönetmek için önce <a href="../apply_update.php" class="underline font-medium">Güncellemeler</a> sayfasından <code>patch_20270102_faq.sql</code> yamasını uygulayın.
                Yama uygulanana kadar ofis sayfaları bugünkü 5 soruyu göstermeye devam eder.
            </div>
            <?php else: ?>

            <?php if ($msg === 'imported'): ?>
            <div class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">Hazır soru seti yüklendi: <?= (int)($_GET['q'] ?? 0) ?> yeni soru, <?= (int)($_GET['t'] ?? 0) ?> çeviri. Yeni sorular <strong>taslak</strong> olarak geldi; kontrol edip "Yayına al" deyince sitede görünür.</div>
            <?php elseif ($msg === 'source'): ?>
            <div class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">Kaydedildi.</div>
            <?php elseif ($msg === 'deleted'): ?>
            <div class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">Soru silindi.</div>
            <?php elseif ($msg === 'saved'): ?>
            <div class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">Soru kaydedildi.</div>
            <?php endif; ?>

            <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6">
                <h3 class="font-semibold text-gray-900">Ofis sayfalarında hangi sorular görünsün?</h3>
                <p class="text-sm text-gray-600 mt-1">
                    Şu an ziyaretçiler <?= $source === 'db' ? '<strong class="text-green-700">bu listedeki yayındaki soruları</strong> görüyor.' : '<strong>dil dosyalarındaki sabit 5 soruyu</strong> görüyor (eski düzen).' ?>
                    Açmadan önce bir ofis sayfasının adresine <code>?faq=db</code> ekleyerek (yalnızca giriş yapmış yöneticiler için) nasıl görüneceğine bakabilirsiniz<?php if ($previewOffice): ?>: <a class="text-blue-600 underline" target="_blank" href="../office/<?= $h($previewOffice['slug']) ?>?faq=db"><?= $h($previewOffice['display_name']) ?> önizleme ↗</a><?php endif; ?>.
                </p>
                <form method="POST" class="mt-3 flex flex-wrap items-center gap-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="source">
                    <?php if ($source === 'db'): ?>
                    <input type="hidden" name="source" value="static">
                    <button type="submit" class="bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 px-4 py-2 rounded-md text-sm font-medium">Eski 5 soruya geri dön</button>
                    <?php else: ?>
                    <input type="hidden" name="source" value="db">
                    <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-md text-sm font-medium" <?= $items ? '' : 'disabled title="Önce hazır soru setini yükleyin"' ?>>Sitede bu listeyi göster</button>
                    <?php endif; ?>
                    <span class="text-xs text-gray-500">Geri dönmek her zaman mümkün; hiçbir soru silinmez.</span>
                </form>
            </section>

            <?php if ($pending['new'] || $pendingLangs): ?>
            <section class="bg-white border border-blue-200 rounded-lg shadow-sm p-5 md:p-6">
                <h3 class="font-semibold text-gray-900">Hazır soru seti</h3>
                <p class="text-sm text-gray-600 mt-1">
                    <?= count($pending['new']) ?> yeni soru<?= $pendingLangs ? ' ve mevcut sorular için ' . $pendingLangs . ' eksik çeviri' : '' ?> yüklenmeyi bekliyor (17 dil).
                    Siteye eskiden beri gelen 5 soru yayında olarak, diğerleri <strong>taslak</strong> olarak gelir. Sizin yazdığınız ya da düzelttiğiniz hiçbir metin değiştirilmez.
                </p>
                <form method="POST" class="mt-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="import">
                    <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-md text-sm font-medium">Hazır soru setini yükle</button>
                </form>
            </section>
            <?php endif; ?>

            <form method="GET" class="flex flex-wrap gap-3 items-end text-sm">
                <label class="block"><span class="block text-gray-600 mb-1">Konu</span>
                    <select name="topic" class="border border-gray-300 rounded-md px-3 py-2 bg-white">
                        <option value="">Tümü</option>
                        <?php foreach (FAQ_TOPICS as $k => $v): ?><option value="<?= $k ?>" <?= $fTopic === $k ? 'selected' : '' ?>><?= $h($v) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="block"><span class="block text-gray-600 mb-1">Durum</span>
                    <select name="state" class="border border-gray-300 rounded-md px-3 py-2 bg-white">
                        <option value="">Tümü</option>
                        <option value="on" <?= $fState === 'on' ? 'selected' : '' ?>>Yayında</option>
                        <option value="off" <?= $fState === 'off' ? 'selected' : '' ?>>Taslak</option>
                    </select>
                </label>
                <label class="block"><span class="block text-gray-600 mb-1">Çeviri</span>
                    <select name="tr" class="border border-gray-300 rounded-md px-3 py-2 bg-white">
                        <option value="">Tümü</option>
                        <option value="missing" <?= $fLang === 'missing' ? 'selected' : '' ?>>Eksik dili olan</option>
                        <option value="stale" <?= $fLang === 'stale' ? 'selected' : '' ?>>Türkçesi değişmiş (eski çeviri)</option>
                        <option value="review" <?= $fLang === 'review' ? 'selected' : '' ?>>Öncelikli dillerde kontrol bekleyen</option>
                    </select>
                </label>
                <button type="submit" class="bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 px-4 py-2 rounded-md font-medium">Filtrele</button>
            </form>

            <div class="bg-white border border-gray-200 rounded-lg shadow-sm overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-gray-600 text-left">
                        <tr>
                            <th class="px-4 py-3 font-medium">Soru (Türkçe)</th>
                            <th class="px-4 py-3 font-medium">Konu</th>
                            <th class="px-4 py-3 font-medium">Nerede</th>
                            <th class="px-4 py-3 font-medium">Çeviri</th>
                            <th class="px-4 py-3 font-medium">Durum</th>
                            <th class="px-4 py-3 font-medium text-right">İşlem</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php if (!$rows): ?>
                        <tr><td colspan="6" class="px-4 py-6 text-gray-500"><?= $items ? 'Bu filtreye uyan soru yok.' : 'Henüz soru yok. Yukarıdan hazır soru setini yükleyebilir ya da yeni soru ekleyebilirsiniz.' ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($rows as $it):
                            $trq = (string)($it['t'][FAQ_SOURCE_LANG]['question'] ?? ''); ?>
                        <tr id="q<?= (int)$it['id'] ?>" class="align-top">
                            <td class="px-4 py-3 min-w-[16rem] max-w-md">
                                <a href="faq_edit.php?id=<?= (int)$it['id'] ?>" class="font-medium text-gray-900 hover:text-blue-700"><?= $trq !== '' ? $h($trq) : '<span class="text-red-600">Türkçe metin yok</span>' ?></a>
                                <div class="text-xs text-gray-400 mt-0.5"><?= $h($it['code']) ?><?= $it['short_answer'] ? ' · rozet: ' . ($it['short_answer'] === 'yes' ? 'Evet' : 'Hayır') : '' ?><?= $it['audience'] !== 'b2c' ? ' · ' . $h(FAQ_AUDIENCES[$it['audience']] ?? $it['audience']) : '' ?></div>
                            </td>
                            <td class="px-4 py-3 text-gray-600 whitespace-nowrap"><?= $h(FAQ_TOPICS[$it['topic']] ?? $it['topic']) ?></td>
                            <td class="px-4 py-3 text-gray-700 min-w-[10rem] max-w-[16rem]"><?= $where($it) ?></td>
                            <td class="px-4 py-3 text-gray-700 min-w-[9rem] max-w-[13rem]">
                                <div><?= $it['_done'] ?>/<?= count(SUPPORTED_LANGS) ?> dil</div>
                                <div class="text-xs <?= $it['_prioReviewed'] >= count($it['_prio']) ? 'text-green-700' : 'text-gray-500' ?>">Kontrol: <?= $it['_prioReviewed'] ?>/<?= count($it['_prio']) ?> öncelikli dil</div>
                                <?php if ($it['_stale']): ?><div class="text-xs text-amber-700">Eski: <?= $h(strtoupper(implode(', ', $it['_stale']))) ?></div><?php endif; ?>
                                <?php if ($it['_missing'] && count($it['_missing']) < count(SUPPORTED_LANGS)): ?><div class="text-xs text-red-600">Eksik: <?= $h(strtoupper(implode(', ', $it['_missing']))) ?></div><?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <?= (int)$it['is_active'] ? '<span class="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-green-100 text-green-800">Yayında</span>' : '<span class="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-gray-100 text-gray-700">Taslak</span>' ?>
                                <div class="text-xs text-gray-400 mt-1">Sıra <?= (int)$it['sort_order'] ?></div>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <a href="faq_edit.php?id=<?= (int)$it['id'] ?>" class="text-indigo-600 hover:underline">Düzenle</a>
                                <form method="POST" class="inline ml-3">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
                                    <button type="submit" class="text-gray-600 hover:underline"><?= (int)$it['is_active'] ? 'Taslağa al' : 'Yayına al' ?></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <section class="text-sm text-gray-600 space-y-1">
                <p><strong>Nasıl çalışır?</strong> Bir sorunun cevabı her yerde aynıdır. Soru "Tüm ofisler"de, seçili ülkelerde (o ülkedeki bütün ofisler, sonradan açılanlar dahil) ya da seçili ofislerde görünür. Bir ülkeye özel farklı cevap gerekiyorsa genel sorunun <strong>ülke versiyonu</strong>nu açın: o ülkede genel sorunun yerine geçer.</p>
                <p>Bir ofiste hangi soruların göründüğünü ve istisnaları (bu ofiste gizle / sadece bu ofise ekle) <a href="offices.php" class="text-blue-600 underline">Ofisler</a> › Düzenle › <em>SSS</em> bölümünde görebilirsiniz.</p>
                <p>Ziyaretçinin dilinde metin yoksa soru İngilizce gösterilir; İngilizcesi de yoksa o soru görünmez. Kendi ofisine ya da ülkesine özel sorular arama motorlarına da (FAQPage) verilir; her ofiste tekrar eden genel sorular verilmez.</p>
            </section>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
