<?php
/**
 * One FAQ question: where it is shown, its badge and topic, and its text in every site language.
 *   ?id=N          edit
 *   ?copy=N        new question prefilled from N
 *   ?version_of=N  new country version of N (it replaces N where it is shown)
 *   ?office=N      new question only for office N
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/faq.php';
require_admin_login();

if (!faqReady()) { header('Location: faq.php'); exit; }

$db = getDb();
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$all = faqAll(false);
$offices = $db->query("SELECT id, display_name, country, country_code FROM offices ORDER BY country ASC, display_name ASC")->fetchAll();
$countries = [];
foreach ($offices as $o) if ($o['country_code'] !== '') $countries[strtolower($o['country_code'])] = $o['country'];
asort($countries);
$officeCountry = [];
foreach ($offices as $o) $officeCountry[(int)$o['id']] = strtolower((string)$o['country_code']);

$blank = ['id' => 0, 'code' => '', 'topic' => 'office', 'audience' => 'b2c', 'scope' => 'all', 'replaces_id' => null, 'short_answer' => null,
    'sort_order' => 100, 'is_active' => 0, 'show_offices' => [], 'show_countries' => [], 'hide_offices' => [], 'hide_countries' => [], 't' => []];
$item = $blank;
if ($id > 0) {
    if (!isset($all[$id])) { header('Location: faq.php'); exit; }
    $item = $all[$id];
} elseif (($src = (int)($_GET['copy'] ?? $_GET['version_of'] ?? 0)) && isset($all[$src])) {
    $item = $all[$src];
    $item['id'] = 0;
    $item['code'] = '';
    $item['is_active'] = 0;
    if (isset($_GET['version_of'])) {
        // A country version: same topic and place in the list, shown only where chosen, instead of the general one
        $item['replaces_id'] = $src;
        $item['scope'] = 'targeted';
        $item['show_offices'] = $item['show_countries'] = $item['hide_offices'] = $item['hide_countries'] = [];
        foreach ($item['t'] as &$t) $t['status'] = 'draft';
        unset($t);
    }
} elseif (($oid = (int)($_GET['office'] ?? 0)) > 0) {
    $item['scope'] = 'targeted';
    $item['show_offices'] = [$oid];
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $in = $_POST;
    $item['code'] = strtolower(trim((string)($in['code'] ?? '')));
    $item['topic'] = isset(FAQ_TOPICS[$in['topic'] ?? '']) ? $in['topic'] : 'office';
    $item['audience'] = isset(FAQ_AUDIENCES[$in['audience'] ?? '']) ? $in['audience'] : 'b2c';
    $item['scope'] = ($in['scope'] ?? '') === 'targeted' ? 'targeted' : 'all';
    $item['short_answer'] = in_array($in['short_answer'] ?? '', ['yes', 'no'], true) ? $in['short_answer'] : null;
    $item['sort_order'] = (int)($in['sort_order'] ?? 100);
    $item['is_active'] = !empty($in['is_active']) ? 1 : 0;
    $rep = (int)($in['replaces_id'] ?? 0);
    $item['replaces_id'] = ($rep > 0 && $rep !== $id && isset($all[$rep])) ? $rep : null;
    $pickCountries = fn($k) => array_values(array_intersect(array_map('strtolower', (array)($in[$k] ?? [])), array_keys($countries)));
    $pickOffices = fn($k) => array_values(array_intersect(array_map('intval', (array)($in[$k] ?? [])), array_keys($officeCountry)));
    $item['show_countries'] = $item['scope'] === 'targeted' ? $pickCountries('show_countries') : [];
    $item['show_offices'] = $item['scope'] === 'targeted' ? $pickOffices('show_offices') : [];
    $item['hide_countries'] = $pickCountries('hide_countries');
    $item['hide_offices'] = $pickOffices('hide_offices');

    $texts = [];
    foreach (SUPPORTED_LANGS as $l) {
        $q = trim((string)($in['q'][$l] ?? ''));
        $a = trim(str_replace("\r\n", "\n", (string)($in['a'][$l] ?? '')));
        $texts[$l] = ['q' => $q, 'a' => $a, 'reviewed' => !empty($in['reviewed'][$l])];
    }
    $srcText = $texts[FAQ_SOURCE_LANG];
    if ($item['code'] === '' && $srcText['q'] !== '') $item['code'] = str_replace('-', '_', seoSlug(mb_substr($srcText['q'], 0, 40)));
    if (!preg_match('/^[a-z0-9_]{2,64}$/', $item['code'])) $error = 'Kod yalnızca küçük harf, rakam ve alt çizgiden oluşmalı (ör. visit_free).';
    elseif ($srcText['q'] === '' || $srcText['a'] === '') $error = 'Türkçe soru ve cevap zorunlu (diğer diller Türkçeden çevrilir).';
    elseif (mb_strlen($srcText['q']) > 300) $error = 'Soru en fazla 300 karakter olabilir.';
    elseif ($item['scope'] === 'targeted' && !$item['show_countries'] && !$item['show_offices']) $error = '"Seçili ülke ve ofisler" için en az bir ülke ya da ofis seçin.';
    else {
        $st = $db->prepare("SELECT id FROM faq_items WHERE code = ? AND id <> ?");
        $st->execute([$item['code'], $id]);
        if ($st->fetchColumn()) $error = 'Bu kod başka bir soruda kullanılıyor.';
    }
    foreach ($texts as $l => $t) {
        if ($error !== '') break;
        if (($t['q'] === '') !== ($t['a'] === '')) $error = strtoupper($l) . ': soru ve cevabı birlikte doldurun ya da ikisini de boş bırakın.';
        if (preg_match('/\{(?!(' . implode('|', FAQ_PLACEHOLDERS) . ')\})[a-z_]+\}/', $t['q'] . ' ' . $t['a'], $m)) $error = strtoupper($l) . ': bilinmeyen yer tutucu ' . $m[0] . '. Kullanılabilenler: {' . implode('}, {', FAQ_PLACEHOLDERS) . '}.';
    }

    if ($error === '') {
        $db->beginTransaction();
        try {
            $fields = [$item['code'], $item['topic'], $item['audience'], $item['scope'], $item['replaces_id'], $item['short_answer'], $item['sort_order'], $item['is_active']];
            if ($id > 0) {
                $db->prepare("UPDATE faq_items SET code = ?, topic = ?, audience = ?, scope = ?, replaces_id = ?, short_answer = ?, sort_order = ?, is_active = ? WHERE id = ?")->execute(array_merge($fields, [$id]));
            } else {
                $db->prepare("INSERT INTO faq_items (code, topic, audience, scope, replaces_id, short_answer, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")->execute($fields);
                $id = (int)$db->lastInsertId();
            }
            $db->prepare("DELETE FROM faq_targets WHERE faq_id = ?")->execute([$id]);
            $ins = $db->prepare("INSERT INTO faq_targets (faq_id, office_id, country_code, mode) VALUES (?, ?, ?, ?)");
            foreach ($item['show_countries'] as $cc) $ins->execute([$id, null, $cc, 'show']);
            foreach ($item['show_offices'] as $oid) $ins->execute([$id, $oid, null, 'show']);
            foreach ($item['hide_countries'] as $cc) $ins->execute([$id, null, $cc, 'hide']);
            foreach ($item['hide_offices'] as $oid) $ins->execute([$id, $oid, null, 'hide']);

            // Translations. A language whose text is saved now (changed, or marked as checked) counts as written
            // from the current Turkish text; an untouched one keeps its old mark, so it shows as out of date.
            $old = $all[$id]['t'] ?? [];
            $hash = faqSourceHash($srcText['q'], $srcText['a']);
            $up = $db->prepare("INSERT INTO faq_translations (faq_id, lang, question, answer, status, source_hash) VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE question = VALUES(question), answer = VALUES(answer), status = VALUES(status), source_hash = VALUES(source_hash)");
            $del = $db->prepare("DELETE FROM faq_translations WHERE faq_id = ? AND lang = ?");
            foreach ($texts as $l => $t) {
                if ($t['q'] === '') { $del->execute([$id, $l]); continue; }
                $prev = $old[$l] ?? null;
                $changed = !$prev || $prev['question'] !== $t['q'] || $prev['answer'] !== $t['a'];
                $status = $t['reviewed'] ? 'reviewed' : 'draft';
                if ($l === FAQ_SOURCE_LANG) {
                    $rowHash = null;
                } elseif ($changed || ($status === 'reviewed' && ($prev['status'] ?? '') !== 'reviewed') || !$prev) {
                    $rowHash = $hash;
                } else {
                    $rowHash = $prev['source_hash'];
                }
                $up->execute([$id, $l, $t['q'], $t['a'], $status, $rowHash]);
            }
            $db->commit();
            header('Location: faq_edit.php?id=' . $id . '&msg=saved');
            exit;
        } catch (\Throwable $e) {
            $db->rollBack();
            $error = 'Kaydedilemedi: ' . $e->getMessage();
        }
    }
    // Show what was typed again
    foreach ($texts as $l => $t) $item['t'][$l] = ['question' => $t['q'], 'answer' => $t['a'], 'status' => $t['reviewed'] ? 'reviewed' : 'draft', 'source_hash' => $all[$id]['t'][$l]['source_hash'] ?? null];
}

// Which offices would show it (the current saved state, drafts included)
$reach = [];
if ($id > 0 && isset($all[$id])) {
    foreach ($offices as $o) {
        $st = faqTargetState($all[$id], (int)$o['id'], (string)$o['country_code']);
        if ($st['shown']) $reach[] = $o['display_name'];
    }
}
$replacedBy = array_filter($all, fn($x) => $x['replaces_id'] === $id && $id > 0);
$prio = faqPriorityLangs(faqItemCountries($item, $officeCountry));
$langOrder = array_values(array_unique(array_merge([FAQ_SOURCE_LANG, 'en'], $prio, SUPPORTED_LANGS)));
$msg = $_GET['msg'] ?? '';
$input = 'mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm';
$officesByCountry = [];
foreach ($offices as $o) $officesByCountry[$o['country']][] = $o;
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $id ? 'SSS düzenle' : 'Yeni SSS' ?> - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <?= admin_sidebar('faq.php') ?>

    <main class="flex-1 flex flex-col min-w-0">
        <header class="h-16 bg-white shadow-sm flex items-center px-4 md:px-8 gap-4">
            <a href="faq.php" class="text-gray-500 hover:text-gray-700">← SSS</a>
            <h2 class="text-xl font-semibold text-gray-800"><?= $id ? 'Soruyu düzenle' : ($item['replaces_id'] ? 'Yeni ülke versiyonu' : 'Yeni soru') ?></h2>
        </header>
        <?= admin_mobile_nav('faq.php') ?>

        <div class="flex-1 overflow-auto p-4 md:p-8">
            <?php if ($error): ?><div class="mb-4 bg-red-50 border border-red-200 text-red-700 rounded-lg p-4 text-sm"><?= $h($error) ?></div><?php endif; ?>
            <?php if ($msg === 'saved'): ?><div class="mb-4 bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">Kaydedildi.</div><?php endif; ?>

            <form method="POST" class="space-y-6 max-w-5xl">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= (int)$id ?>">

                <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6 grid gap-4 md:grid-cols-3">
                    <label class="block"><span class="text-sm font-medium text-gray-700">Kod</span>
                        <input type="text" name="code" value="<?= $h($item['code']) ?>" maxlength="64" placeholder="boş bırakılırsa sorudan üretilir" class="<?= $input ?>">
                        <span class="text-xs text-gray-500">Değişmeyen kısa ad; ölçümde (faq_open) bu görünür.</span></label>
                    <label class="block"><span class="text-sm font-medium text-gray-700">Konu</span>
                        <select name="topic" class="<?= $input ?>"><?php foreach (FAQ_TOPICS as $k => $v): ?><option value="<?= $k ?>" <?= $item['topic'] === $k ? 'selected' : '' ?>><?= $h($v) ?></option><?php endforeach; ?></select></label>
                    <label class="block"><span class="text-sm font-medium text-gray-700">Kimin için</span>
                        <select name="audience" class="<?= $input ?>"><?php foreach (FAQ_AUDIENCES as $k => $v): ?><option value="<?= $k ?>" <?= $item['audience'] === $k ? 'selected' : '' ?>><?= $h($v) ?></option><?php endforeach; ?></select>
                        <span class="text-xs text-gray-500">Şimdilik sadece listede bilgi; hepsi ofis sayfasında görünür.</span></label>
                    <label class="block"><span class="text-sm font-medium text-gray-700">Kısa cevap rozeti</span>
                        <select name="short_answer" class="<?= $input ?>">
                            <option value="">Yok</option>
                            <option value="yes" <?= $item['short_answer'] === 'yes' ? 'selected' : '' ?>>Evet (yeşil)</option>
                            <option value="no" <?= $item['short_answer'] === 'no' ? 'selected' : '' ?>>Hayır (gri)</option>
                        </select>
                        <span class="text-xs text-gray-500">Cevabın başında ziyaretçinin dilinde "Evet"/"Hayır". Cevap metni ayrıca "Evet/Hayır" ile başlamasın.</span></label>
                    <label class="block"><span class="text-sm font-medium text-gray-700">Sıra</span>
                        <input type="number" name="sort_order" value="<?= (int)$item['sort_order'] ?>" class="<?= $input ?>">
                        <span class="text-xs text-gray-500">Küçük olan önce. Sayfada önce ofise, sonra ülkeye özel sorular gelir.</span></label>
                    <label class="flex gap-3 items-start text-sm text-gray-800 md:pt-6">
                        <input type="checkbox" name="is_active" value="1" class="mt-0.5 h-4 w-4" <?= (int)$item['is_active'] ? 'checked' : '' ?>>
                        <span><strong>Yayında</strong><br><span class="text-xs text-gray-500">Kapalıyken taslaktır, sitede görünmez.</span></span></label>
                </section>

                <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">Nerede görünsün?</h3>
                    <div class="flex flex-wrap gap-6 text-sm">
                        <label class="flex gap-2 items-center"><input type="radio" name="scope" value="all" <?= $item['scope'] === 'all' ? 'checked' : '' ?> data-scope> Tüm ofisler</label>
                        <label class="flex gap-2 items-center"><input type="radio" name="scope" value="targeted" <?= $item['scope'] === 'targeted' ? 'checked' : '' ?> data-scope> Seçili ülke ve ofisler</label>
                    </div>
                    <div data-targets class="grid gap-4 md:grid-cols-2 <?= $item['scope'] === 'all' ? 'hidden' : '' ?>">
                        <div>
                            <div class="text-sm font-medium text-gray-700 mb-1">Ülkeler <span class="text-xs text-gray-500 font-normal">(o ülkedeki tüm ofisler)</span></div>
                            <div class="border border-gray-200 rounded-md p-3 max-h-64 overflow-auto space-y-1 text-sm">
                                <?php foreach ($countries as $cc => $cn): ?>
                                <label class="flex gap-2 items-center"><input type="checkbox" name="show_countries[]" value="<?= $h($cc) ?>" <?= in_array($cc, $item['show_countries'], true) ? 'checked' : '' ?>> <?= $h($cn) ?></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div>
                            <div class="text-sm font-medium text-gray-700 mb-1">Ofisler</div>
                            <div class="border border-gray-200 rounded-md p-3 max-h-64 overflow-auto space-y-1 text-sm">
                                <?php foreach ($officesByCountry as $cn => $list): ?>
                                <div class="text-xs text-gray-500 pt-1"><?= $h($cn) ?></div>
                                <?php foreach ($list as $o): ?>
                                <label class="flex gap-2 items-center"><input type="checkbox" name="show_offices[]" value="<?= (int)$o['id'] ?>" <?= in_array((int)$o['id'], $item['show_offices'], true) ? 'checked' : '' ?>> <?= $h($o['display_name']) ?></label>
                                <?php endforeach; endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <details class="text-sm" <?= ($item['hide_countries'] || $item['hide_offices']) ? 'open' : '' ?>>
                        <summary class="cursor-pointer text-gray-700 font-medium">Şu ülke / ofislerde gizle<?= ($n = count($item['hide_countries']) + count($item['hide_offices'])) ? ' (' . $n . ')' : '' ?></summary>
                        <div class="grid gap-4 md:grid-cols-2 mt-3">
                            <div class="border border-gray-200 rounded-md p-3 max-h-48 overflow-auto space-y-1">
                                <?php foreach ($countries as $cc => $cn): ?>
                                <label class="flex gap-2 items-center"><input type="checkbox" name="hide_countries[]" value="<?= $h($cc) ?>" <?= in_array($cc, $item['hide_countries'], true) ? 'checked' : '' ?>> <?= $h($cn) ?></label>
                                <?php endforeach; ?>
                            </div>
                            <div class="border border-gray-200 rounded-md p-3 max-h-48 overflow-auto space-y-1">
                                <?php foreach ($offices as $o): ?>
                                <label class="flex gap-2 items-center"><input type="checkbox" name="hide_offices[]" value="<?= (int)$o['id'] ?>" <?= in_array((int)$o['id'], $item['hide_offices'], true) ? 'checked' : '' ?>> <?= $h($o['display_name']) ?> <span class="text-xs text-gray-400"><?= $h($o['country']) ?></span></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </details>
                    <label class="block text-sm"><span class="font-medium text-gray-700">Ülke versiyonu: bu soru hangi genel sorunun yerine geçsin?</span>
                        <select name="replaces_id" class="<?= $input ?>">
                            <option value="">Hiçbirinin (bağımsız soru)</option>
                            <?php foreach ($all as $other): if ($other['id'] === $id) continue; ?>
                            <option value="<?= (int)$other['id'] ?>" <?= $item['replaces_id'] === $other['id'] ? 'selected' : '' ?>><?= $h(mb_strimwidth((string)($other['t'][FAQ_SOURCE_LANG]['question'] ?? $other['code']), 0, 90, '…')) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="text-xs text-gray-500">Bu soru bir ofiste görünüyorsa, seçtiğiniz genel soru orada gösterilmez ve bu soru onun sırasına geçer.</span></label>
                    <?php if ($id > 0): ?>
                    <p class="text-sm text-gray-700">Kayıtlı haliyle <strong><?= count($reach) ?> ofiste</strong> görünür<?= (int)$all[$id]['is_active'] ? '' : ' (yayına alınınca)' ?><?= $reach ? ': <span class="text-gray-500">' . $h(implode(', ', array_slice($reach, 0, 30))) . (count($reach) > 30 ? '…' : '') . '</span>' : '' ?>.</p>
                    <?php if ($replacedBy): ?><p class="text-sm text-indigo-700">Bu sorunun <?= count($replacedBy) ?> ülke versiyonu var: <?= $h(implode(', ', array_map(fn($x) => $x['code'], $replacedBy))) ?></p><?php endif; ?>
                    <p class="text-sm"><a class="text-blue-600 underline" href="faq_edit.php?version_of=<?= (int)$id ?>">+ Bu sorunun bir ülke versiyonunu oluştur</a> · <a class="text-blue-600 underline" href="faq_edit.php?copy=<?= (int)$id ?>">Kopyala</a></p>
                    <?php endif; ?>
                </section>

                <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6 space-y-3">
                    <h3 class="font-semibold text-gray-900">Metinler</h3>
                    <p class="text-sm text-gray-600">Kaynak dil Türkçedir. Diğer diller Türkçeden çevrilir; Türkçe değişirse o dillerde "eski" uyarısı çıkar (site eski çeviriyi göstermeye devam eder). Ziyaretçinin dilinde metin yoksa İngilizce gösterilir.
                        Cevapta kullanılabilecek yer tutucular: <code>{<?= implode('}</code>, <code>{', FAQ_PLACEHOLDERS) ?>}</code> (ofis adı, şehir, ülke, adres, telefon, e-posta, WhatsApp). Ofiste o bilgi yoksa soru o ofiste gösterilmez. Web adresleri otomatik bağlantı olur.</p>
                    <p class="text-xs text-gray-500">Öncelikli diller (önce native kontrol): <?= $h(strtoupper(implode(', ', $prio))) ?></p>
                    <?php foreach ($langOrder as $i => $l):
                        $t = $item['t'][$l] ?? null;
                        $has = $t && trim((string)$t['question']) !== '';
                        $stale = $id > 0 && isset($all[$id]) && faqIsStale($all[$id], $l);
                        $rtl = (LANGUAGES[$l]['dir'] ?? 'ltr') === 'rtl';
                        $badge = !$has ? '<span class="text-xs px-2 py-0.5 rounded-full bg-red-50 text-red-700">boş</span>'
                            : ($stale ? '<span class="text-xs px-2 py-0.5 rounded-full bg-amber-50 text-amber-800">eski</span>'
                            : (($t['status'] ?? '') === 'reviewed' || $l === FAQ_SOURCE_LANG ? '<span class="text-xs px-2 py-0.5 rounded-full bg-green-50 text-green-800">' . ($l === FAQ_SOURCE_LANG ? 'kaynak' : 'kontrol edildi') . '</span>' : '<span class="text-xs px-2 py-0.5 rounded-full bg-gray-100 text-gray-700">taslak</span>')); ?>
                    <details class="border border-gray-200 rounded-md" <?= $i < 2 ? 'open' : '' ?>>
                        <summary class="cursor-pointer px-4 py-2 flex items-center gap-3 text-sm">
                            <strong class="w-8"><?= strtoupper($l) ?></strong>
                            <span class="text-gray-600"><?= $h(LANGUAGES[$l]['name']) ?></span>
                            <?= in_array($l, $prio, true) && $l !== FAQ_SOURCE_LANG ? '<span class="text-xs text-blue-700">öncelikli</span>' : '' ?>
                            <span class="ml-auto"><?= $badge ?></span>
                        </summary>
                        <div class="px-4 pb-4 space-y-2">
                            <input type="text" name="q[<?= $l ?>]" value="<?= $h($t['question'] ?? '') ?>" maxlength="300" placeholder="Soru" class="<?= $input ?>"<?= $rtl ? ' dir="rtl"' : '' ?>>
                            <textarea name="a[<?= $l ?>]" rows="3" placeholder="Cevap" class="<?= $input ?>"<?= $rtl ? ' dir="rtl"' : '' ?>><?= $h($t['answer'] ?? '') ?></textarea>
                            <?php if ($l !== FAQ_SOURCE_LANG): ?>
                            <label class="flex gap-2 items-center text-xs text-gray-700"><input type="checkbox" name="reviewed[<?= $l ?>]" value="1" <?= ($t['status'] ?? '') === 'reviewed' ? 'checked' : '' ?>> Ana dili konuşan biri kontrol etti</label>
                            <?php endif; ?>
                        </div>
                    </details>
                    <?php endforeach; ?>
                </section>

                <div class="flex flex-wrap gap-3 items-center">
                    <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded-md text-sm font-medium">Kaydet</button>
                    <a href="faq.php" class="bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 px-4 py-2 rounded-md text-sm font-medium">Vazgeç</a>
                </div>
            </form>

            <?php if ($id > 0): ?>
            <form method="POST" action="faq.php" class="mt-8" onsubmit="return confirm('Bu soru ve tüm çevirileri silinsin mi?');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$id ?>">
                <button type="submit" class="text-sm text-red-600 hover:underline">Soruyu sil</button>
            </form>
            <?php endif; ?>
        </div>
    </main>
    <script>
    (function () {
        var box = document.querySelector('[data-targets]');
        [].forEach.call(document.querySelectorAll('[data-scope]'), function (r) {
            r.addEventListener('change', function () { box.classList.toggle('hidden', r.value === 'all' && r.checked); });
        });
    })();
    </script>
</body>
</html>
