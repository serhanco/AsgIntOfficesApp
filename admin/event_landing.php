<?php
/**
 * Etkinlik → Özel landing sayfası (Oman IJC formatı). Full admins only (contributors are sent back by require_admin_login).
 * Title, dates, places, description, cover and PDF stay on the event screen (event_edit.php); this screen adds the
 * landing parts: hero, speakers, program, registration form and who gets the notification e-mails.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/upload.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/countries-tr.php';
require_once __DIR__ . '/../includes/mailer.php';
require_admin_login();

$id = (int)($_GET['id'] ?? 0);
$db = getDb();
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$input = 'mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm px-3 py-2 border';
$error = '';

$row = null;
if ($id > 0 && eventsReady()) {
    $st = $db->prepare("SELECT * FROM events WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
}
if (!$row) { header('Location: events.php'); exit; }
$ev = null;
foreach (getEvents(false, 'all') as $e) if ($e['id'] === $id) $ev = $e;

$ready = landingReady();
$lp = ($ready ? getEventLanding($id) : null) ?? landingDefaults($id);
const LANDING_SPEAKERS_MAX = 12;

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $t = fn(string $k, int $max) => mb_substr(trim(str_replace("\r\n", "\n", (string)($_POST[$k] ?? ''))), 0, $max);
    $lp['is_enabled'] = isset($_POST['is_enabled']) ? 1 : 0;
    $lp['accent'] = isset(LANDING_ACCENTS[$_POST['accent'] ?? '']) ? $_POST['accent'] : 'gold';
    $lp['theme'] = isset(LANDING_THEMES[$_POST['theme'] ?? '']) ? $_POST['theme'] : 'ijc';
    $lp['subtitle'] = $t('subtitle', 255);
    $lp['lead_text'] = $t('lead_text', 2000);
    $lp['speakers_title'] = $t('speakers_title', 160);
    $lp['speakers_lead'] = $t('speakers_lead', 255);
    $lp['program_title'] = $t('program_title', 160);
    $lp['program_lead'] = $t('program_lead', 255);
    $lp['program_text'] = $t('program_text', 60000);
    $lp['form_mode'] = ($_POST['form_mode'] ?? 'on') === 'off' ? 'off' : 'on';
    $lp['form_type'] = isset(LANDING_FORM_TYPES[$_POST['form_type'] ?? '']) ? $_POST['form_type'] : 'b2b';
    $lp['form_countries'] = array_values(array_filter(array_map(fn($c) => strtolower((string)$c), (array)($_POST['form_countries'] ?? [])), fn($c) => isset(COUNTRY_NAMES_TR[strtoupper($c)])));
    // Standard fields: the whole setting is stored, so it stays as chosen whatever the preset says later
    $ff = [];
    foreach (LANDING_FIELD_NAMES as $k => $_) {
        $m = (string)($_POST['field_' . $k] ?? '');
        $ff[$k] = isset(LANDING_FIELD_MODES[$m]) ? $m : LANDING_FORM_TYPES[$lp['form_type']]['fields'][$k];
    }
    $lp['form_fields'] = $ff;
    // Extra questions, in the order shown
    $questions = [];
    $qErr = '';
    foreach (array_slice(array_values((array)($_POST['questions'] ?? [])), 0, LANDING_QUESTIONS_MAX) as $i => $q) {
        $q = (array)$q;
        $label = mb_substr(trim((string)($q['label'] ?? '')), 0, 300);
        if ($label === '') continue;
        $type = isset(LANDING_QUESTION_TYPES[$q['type'] ?? '']) ? $q['type'] : 'text';
        $opts = [];
        if (in_array($type, ['select', 'radio'], true)) {
            foreach (preg_split('/\R/u', (string)($q['options'] ?? '')) as $o) {
                $o = mb_substr(trim($o), 0, 150);
                if ($o !== '' && !in_array($o, $opts, true)) $opts[] = $o;
            }
            $opts = array_slice($opts, 0, LANDING_OPTIONS_MAX);
            if (count($opts) < 2 && !$qErr) $qErr = 'Ek soru "' . mb_strimwidth($label, 0, 40, '…') . '": açılır liste ve tek seçim için en az iki seçenek yazın (her satıra bir seçenek).';
        }
        $qid = (string)($q['id'] ?? '');
        if (!preg_match('/^q[a-f0-9]{6}$/', $qid) || in_array($qid, array_column($questions, 'id'), true)) $qid = 'q' . bin2hex(random_bytes(3));
        $questions[] = ['id' => $qid, 'label' => $label, 'type' => $type, 'required' => !empty($q['required']), 'options' => $opts];
    }
    $lp['questions'] = $questions;
    if ($qErr) $error = $qErr;
    if (!$error && $ff['email'] !== 'required' && $ff['phone'] !== 'required') $error = 'Kayıt formu: kişiye geri dönebilmek için e-posta ya da telefondan en az biri "Zorunlu" olmalı.';
    $lp['form_title'] = $t('form_title', 160);
    $lp['form_lead'] = $t('form_lead', 255);
    $lp['consent_text'] = $t('consent_text', 2000);
    $lp['notify_to'] = $t('notify_to', 2000);
    $lp['notify_cc'] = $t('notify_cc', 2000);

    foreach (['notify_to' => 'Bildirim alıcıları', 'notify_cc' => 'Bilgi (CC)'] as $k => $lbl) {
        foreach (preg_split('/[\s,;]+/', $lp[$k], -1, PREG_SPLIT_NO_EMPTY) as $a) {
            if (!filter_var($a, FILTER_VALIDATE_EMAIL)) { $error = $lbl . ': "' . $a . '" geçerli bir e-posta adresi değil.'; break 2; }
        }
    }

    try {
        // Images: new upload replaces, "kaldır" removes
        foreach (['hero_image' => [1920, 'Arka plan görseli'], 'side_image' => [1400, 'Yan görsel'], 'partner_logo' => [600, 'Logo']] as $k => [$w, $_]) {
            if (isset($_POST['remove_' . $k])) $lp[$k] = '';
            $up = handle_image_upload($k . '_file', 'landing', $w);
            if ($up !== null) $lp[$k] = $up;
        }
        // Speakers: rows in the order shown, each with an optional photo
        $speakers = [];
        foreach (array_slice((array)($_POST['speakers'] ?? []), 0, LANDING_SPEAKERS_MAX, true) as $i => $s) {
            $s = array_map(fn($v) => is_string($v) ? trim($v) : '', (array)$s);
            $photo = isset($s['remove_photo']) && $s['remove_photo'] === '1' ? '' : (string)($s['photo'] ?? '');
            if ($photo !== '' && !preg_match('#^assets/images/uploads/[a-z0-9_-]+/[A-Za-z0-9._-]+$#', $photo)) $photo = '';
            $up = handle_image_upload('speaker_photo_' . (int)$i, 'landing', 600);
            if ($up !== null) $photo = $up;
            $url = mb_substr((string)($s['url'] ?? ''), 0, 300);
            if ($url !== '' && !preg_match('#^https?://#i', $url)) $url = 'https://' . ltrim($url, '/');
            $sp = ['name' => mb_substr((string)($s['name'] ?? ''), 0, 160), 'role' => mb_substr((string)($s['role'] ?? ''), 0, 80),
                   'title' => mb_substr((string)($s['title'] ?? ''), 0, 200), 'url' => $url, 'photo' => $photo];
            if ($sp['name'] !== '') $speakers[] = $sp;
        }
        $lp['speakers'] = $speakers;
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }

    if (!$error) {
        $cols = [
            'is_enabled' => $lp['is_enabled'], 'accent' => $lp['accent'], 'theme' => $lp['theme'], 'subtitle' => $lp['subtitle'] ?: null, 'lead_text' => $lp['lead_text'] ?: null,
            'hero_image' => $lp['hero_image'] ?: null, 'side_image' => $lp['side_image'] ?: null, 'partner_logo' => $lp['partner_logo'] ?: null,
            'speakers_title' => $lp['speakers_title'] ?: null, 'speakers_lead' => $lp['speakers_lead'] ?: null,
            'speakers_json' => $lp['speakers'] ? json_encode($lp['speakers'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'program_title' => $lp['program_title'] ?: null, 'program_lead' => $lp['program_lead'] ?: null, 'program_text' => $lp['program_text'] ?: null,
            'form_mode' => $lp['form_mode'], 'form_type' => $lp['form_type'], 'form_countries' => $lp['form_countries'] ? implode(',', $lp['form_countries']) : null,
            'form_fields' => json_encode($lp['form_fields']),
            'form_questions' => $lp['questions'] ? json_encode($lp['questions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'form_title' => $lp['form_title'] ?: null, 'form_lead' => $lp['form_lead'] ?: null, 'consent_text' => $lp['consent_text'] ?: null,
            'notify_to' => $lp['notify_to'] ?: null, 'notify_cc' => $lp['notify_cc'] ?: null,
        ];
        try {
            $names = array_keys($cols);
            $db->prepare("INSERT INTO event_landing (event_id, " . implode(', ', $names) . ") VALUES (?" . str_repeat(', ?', count($names)) . ")
                          ON DUPLICATE KEY UPDATE " . implode(', ', array_map(fn($c) => "$c = VALUES($c)", $names)))
               ->execute(array_merge([$id], array_values($cols)));
            // The sitemap date and caches follow the event row
            $db->prepare("UPDATE events SET updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$id]);
            header('Location: event_landing.php?id=' . $id . '&saved=1');
            exit;
        } catch (PDOException $e) {
            $error = 'Veritabanı hatası: ' . $e->getMessage();
        }
    }
}

$regCount = landingRegistrationCounts()[$id] ?? 0;
$mailOk = mailConfigured();
$ccAll = landingEmailList(mailSetting('mail_cc_all'));
$eventCountries = $ev['countries'] ?? [];
$selCountries = $lp['form_countries'];
$countryList = COUNTRY_NAMES_TR;
// Selected countries first, then the event's own, then all others (Turkish alphabetical)
uksort($countryList, function ($a, $b) use ($selCountries, $eventCountries) { // stable: keeps the Turkish alphabetical order inside each group
    $ra = in_array(strtolower($a), $selCountries, true) ? 0 : (in_array(strtolower($a), $eventCountries, true) ? 1 : 2);
    $rb = in_array(strtolower($b), $selCountries, true) ? 0 : (in_array(strtolower($b), $eventCountries, true) ? 1 : 2);
    return $ra <=> $rb;
});
$speakerRows = $lp['speakers'] ?: [['name' => '', 'role' => '', 'title' => '', 'url' => '', 'photo' => '']];
$programSample = "# Friday, December 11, 2026\n* 20:00 | Opening Dinner | Welcome reception and networking.\n# Saturday, December 12, 2026\n## Preoperative Matters\n9:00 - 9:10 | Introduction and objectives | S. Al Maskari / J. Parvizi\n9:10 - 9:20 | Modern Arthroplasty: What are the essential elements?\n~ 10:30 - 11:00 | Break\n11:00 - 12:30 | Case Discussions\n> Moderator: S. Al Maskari\n~ 12:30 - 14:00 | Lunch\n* 19:00 | Gala Dinner | A special evening to conclude the scientific sessions.";
$previewUrl = $ev ? $ev['url'] . ($lp['is_enabled'] ? '' : '?landing=1') : '';

/** One extra question row in the form editor. */
function landingQuestionRow(string $i, array $q, callable $h): string {
    $choice = in_array($q['type'], ['select', 'radio'], true);
    ob_start(); ?>
    <div class="rounded-md border border-gray-200 p-3" data-question>
        <input type="hidden" name="questions[<?= $i ?>][id]" value="<?= $h($q['id']) ?>">
        <div class="flex flex-wrap items-center gap-2 mb-2 text-xs"><b class="text-gray-700"><span data-qno><?= is_numeric($i) ? (int)$i + 1 : '' ?></span>. soru</b>
            <label class="inline-flex items-center gap-1 ms-3 text-gray-700"><input type="checkbox" name="questions[<?= $i ?>][required]" value="1" <?= $q['required'] ? 'checked' : '' ?>> Zorunlu</label>
            <span class="ms-auto flex gap-3"><button type="button" class="text-gray-600 hover:underline" data-qup>↑ Yukarı</button><button type="button" class="text-red-700 hover:underline" data-qremove>Sil</button></span></div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
            <input type="text" name="questions[<?= $i ?>][label]" value="<?= $h($q['label']) ?>" maxlength="300" dir="auto" placeholder="Soru metni (örn. Uzmanlık alanınız)" class="md:col-span-2 rounded-md border-gray-300 border px-3 py-2 text-sm">
            <select name="questions[<?= $i ?>][type]" data-qtype class="rounded-md border-gray-300 border px-2 py-2 text-sm bg-white">
                <?php foreach (LANDING_QUESTION_TYPES as $k => $l): ?><option value="<?= $k ?>" <?= $q['type'] === $k ? 'selected' : '' ?>><?= $h($l) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="mt-2<?= $choice ? '' : ' hidden' ?>" data-qopts>
            <textarea name="questions[<?= $i ?>][options]" rows="3" dir="auto" placeholder="Seçenekler: her satıra bir seçenek" class="block w-full rounded-md border-gray-300 border px-3 py-2 text-sm"><?= $h(implode("\n", $q['options'])) ?></textarea>
        </div>
    </div>
    <?php return ob_get_clean();
}

/** Image field with current preview, upload and remove. */
function landingImageField(string $key, string $label, string $hint, string $current, callable $h): string {
    ob_start(); ?>
    <div>
        <label class="block text-sm font-medium text-gray-700"><?= $h($label) ?></label>
        <?php if ($current !== ''): ?>
        <div class="mt-1 flex items-center gap-3"><img src="<?= $h(admin_image_src($current)) ?>" alt="" class="h-16 w-auto max-w-[10rem] rounded border border-gray-200 object-contain bg-gray-50">
            <label class="text-xs text-red-700 inline-flex items-center gap-1"><input type="checkbox" name="remove_<?= $key ?>" value="1"> Kaldır</label></div>
        <?php endif; ?>
        <input type="file" name="<?= $key ?>_file" accept="image/jpeg,image/png,image/webp" class="mt-1 block w-full text-sm">
        <p class="mt-1 text-xs text-gray-500"><?= $h($hint) ?></p>
    </div>
    <?php return ob_get_clean();
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Özel landing sayfası - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <?= admin_sidebar('events.php') ?>
    <main class="flex-1 flex flex-col min-w-0">
        <header class="h-16 bg-white shadow-sm flex items-center px-4 md:px-8 gap-4">
            <a href="event_edit.php?id=<?= $id ?>" class="text-gray-500 hover:text-gray-700">← Etkinlik</a>
            <h2 class="text-lg md:text-xl font-semibold text-gray-800 truncate">Özel landing sayfası</h2>
            <?php if ($ready && $previewUrl): ?><a href="<?= $h($previewUrl) ?>" target="_blank" class="ml-auto text-sm text-blue-600 hover:underline whitespace-nowrap"><?= $lp['is_enabled'] ? 'Sitede gör' : 'Önizle' ?> ↗</a><?php endif; ?>
        </header>
        <?= admin_mobile_nav('events.php') ?>

        <div class="p-4 md:p-8 flex-1 overflow-y-auto">
            <div class="max-w-3xl mb-4">
                <p class="text-sm text-gray-500">Etkinlik</p>
                <p class="text-lg font-semibold text-gray-900" dir="auto"><?= $h($row['title']) ?></p>
                <p class="text-sm text-gray-600 mt-1">Başlık, tarih, lokasyon, açıklama, kapak görseli, program PDF'i ve ilişkiler <a class="text-blue-600 underline" href="event_edit.php?id=<?= $id ?>">etkinlik ekranından</a> gelir. Bu ekran yalnızca landing sayfasına özel bölümleri yönetir. Landing açıkken etkinliğin adresi (<code><?= $h('/event/' . $row['slug']) ?></code>) bu sayfayı açar; listeler, ana sayfa, ofis sayfaları ve QR kodlar aynı adrese gitmeye devam eder.</p>
                <p class="text-sm text-gray-600 mt-1">Dil: bu ekrandaki metinleri etkinliğin dilinde yazın (<?= $h(LANGUAGES[$ev['content_lang'] ?? 'en']['name'] ?? 'English') ?>, etkinlik ekranındaki "İçerik dili"). Sayfa, ziyaretçi dil seçmediyse bu dilde açılır; düğmeler ve form alan adları 17 dilde hazırdır, ziyaretçi dil menüsünden değiştirebilir.</p>
                <?php if ($regCount): ?><p class="mt-2 text-sm"><a class="font-semibold text-blue-700 hover:underline" href="event_registrations.php?event=<?= $id ?>"><?= $regCount ?> kayıt →</a></p><?php endif; ?>
            </div>

            <?php if (!$ready): ?>
            <div class="max-w-3xl bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm">
                Özel landing sayfaları için <code>patch_20261224_event_landing.sql</code> yaması gerekiyor. <a href="../apply_update.php" class="underline font-medium">Güncellemeler</a> ekranından uygulayabilirsiniz; mevcut verilere dokunmaz.
            </div>
            <?php else: ?>
            <?php if ($error): ?><div class="mb-4 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg max-w-3xl"><?= $h($error) ?></div><?php endif; ?>
            <?php if (isset($_GET['saved'])): ?><div class="mb-4 bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg max-w-3xl">Kaydedildi.</div><?php endif; ?>
            <?php if (!empty($row['external_only']) && $lp['is_enabled']): ?><div class="mb-4 bg-blue-50 border border-blue-200 text-blue-800 px-4 py-3 rounded-lg max-w-3xl text-sm">Bu etkinlik "dış linkte" olarak işaretli. Landing açık olduğu sürece kartlar ve QR kodlar dış sayfaya değil, bu sitedeki landing sayfasına gider.</div><?php endif; ?>

            <form method="POST" enctype="multipart/form-data" class="max-w-3xl space-y-6">
                <?= csrf_field() ?>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6">
                    <label class="flex gap-3 items-start">
                        <input type="checkbox" name="is_enabled" value="1" class="mt-1 h-5 w-5" <?= $lp['is_enabled'] ? 'checked' : '' ?>>
                        <span><span class="block font-semibold text-gray-900">Landing sayfası açık</span>
                        <span class="block text-sm text-gray-600">Kapalıyken etkinlik standart sayfasıyla görünür. Kaydetmeden önce sağ üstteki <b>Önizle</b> ile bakabilirsiniz (yalnız yöneticiler görür).</span></span>
                    </label>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">1. Üst bölüm (hero)</h3>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Alt başlık <span class="font-normal text-gray-500">(başlığın altında renkli satır; örn. "Issues We Face in the Middle East")</span></label>
                        <input type="text" name="subtitle" dir="auto" maxlength="255" value="<?= $h($lp['subtitle']) ?>" class="<?= $input ?>">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Kısa tanıtım <span class="font-normal text-gray-500">(boşsa etkinliğin "Kısa açıklama"sı)</span></label>
                        <textarea name="lead_text" dir="auto" rows="3" maxlength="2000" class="<?= $input ?>"><?= $h($lp['lead_text']) ?></textarea>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <?= landingImageField('hero_image', 'Arka plan görseli', 'Geniş fotoğraf (en az 1600 px). Koyu görünümde başlığın arkasında, açık görünümde yanda görünür. Boşsa etkinlik kapağı kullanılır.', (string)$lp['hero_image'], $h) ?>
                        <?= landingImageField('side_image', 'Yan görsel', 'Sağdaki afiş/banner (örn. konuşmacı görseli). Boşsa metin tek sütun olur.', (string)$lp['side_image'], $h) ?>
                        <?= landingImageField('partner_logo', 'Logo', 'İsteğe bağlı ortak/merkez logosu (örn. IJC). Beyaz kutu içinde gösterilir.', (string)$lp['partner_logo'], $h) ?>
                    </div>
                    <div>
                        <span class="block text-sm font-medium text-gray-700">Görünüm <span class="font-normal text-gray-500">(içerik, form ve kayıtlar aynı; yalnız tasarım değişir)</span></span>
                        <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <?php foreach (LANDING_THEMES as $k => $th): ?>
                            <label class="flex items-start gap-2 rounded-md border border-gray-200 px-3 py-2 text-sm cursor-pointer has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/40">
                                <input type="radio" name="theme" value="<?= $k ?>" class="mt-1" <?= $lp['theme'] === $k ? 'checked' : '' ?>>
                                <span class="min-w-0"><b><?= $h($th['label']) ?></b><span class="block text-xs text-gray-500"><?= $h($th['hint']) ?></span>
                                    <?php if ($previewUrl): ?><a class="text-xs text-blue-700 hover:underline" target="_blank" rel="noopener" href="<?= $h($previewUrl . (strpos($previewUrl, '?') === false ? '?' : '&') . 'gorunum=' . $k) ?>">Bu görünümle önizle ↗</a><?php endif; ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">Önizleme kaydedilmiş içerikle açılır; görünümü denemek için kaydetmeniz gerekmez.</p>
                    </div>
                    <div>
                        <span class="block text-sm font-medium text-gray-700">Vurgu rengi</span>
                        <div class="mt-2 flex flex-wrap gap-4">
                            <?php foreach (LANDING_ACCENTS as $k => $a): ?>
                            <label class="inline-flex items-center gap-2 text-sm"><input type="radio" name="accent" value="<?= $k ?>" <?= $lp['accent'] === $k ? 'checked' : '' ?>>
                                <span class="inline-block w-5 h-5 rounded-full border border-gray-300" style="background: <?= $h($a['color']) ?>"></span><?= $h($a['label']) ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">2. Konuşmacılar / liderlik</h3>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div><label class="block text-sm font-medium text-gray-700">Bölüm başlığı <span class="font-normal text-gray-500">(boşsa "Uzman liderlik", 17 dilde)</span></label>
                            <input type="text" name="speakers_title" dir="auto" maxlength="160" value="<?= $h($lp['speakers_title']) ?>" placeholder="Conference Leadership" class="<?= $input ?>"></div>
                        <div><label class="block text-sm font-medium text-gray-700">Bölüm alt metni</label>
                            <input type="text" name="speakers_lead" dir="auto" maxlength="255" value="<?= $h($lp['speakers_lead']) ?>" placeholder="Guided by leading experts in ..." class="<?= $input ?>"></div>
                    </div>
                    <div class="space-y-3" data-speakers>
                        <?php foreach ($speakerRows as $i => $s): ?>
                        <div class="rounded-lg border border-gray-200 p-3 bg-gray-50" data-speaker>
                            <div class="flex items-center justify-between mb-2"><span class="text-sm font-semibold text-gray-700"><span data-no><?= $i + 1 ?></span>. kişi</span>
                                <span class="flex gap-3 text-xs"><button type="button" class="text-gray-600 hover:underline" data-up>↑ Yukarı</button><button type="button" class="text-red-700 hover:underline" data-remove>Sil</button></span></div>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <input type="text" name="speakers[<?= $i ?>][name]" dir="auto" maxlength="160" value="<?= $h($s['name']) ?>" placeholder="Ad soyad (örn. Prof. Dr. Javad Parvizi)" class="<?= $input ?>">
                                <input type="text" name="speakers[<?= $i ?>][role]" dir="auto" maxlength="80" value="<?= $h($s['role'] ?? '') ?>" placeholder="Rol (örn. Course Leader, Co-Chair)" class="<?= $input ?>">
                                <input type="text" name="speakers[<?= $i ?>][title]" dir="auto" maxlength="200" value="<?= $h($s['title'] ?? '') ?>" placeholder="Uzmanlık / kurum" class="<?= $input ?>">
                                <input type="url" name="speakers[<?= $i ?>][url]" maxlength="300" value="<?= $h($s['url'] ?? '') ?>" placeholder="Web sitesi (isteğe bağlı)" class="<?= $input ?>">
                            </div>
                            <div class="mt-2 flex flex-wrap items-center gap-3">
                                <input type="hidden" name="speakers[<?= $i ?>][photo]" value="<?= $h($s['photo'] ?? '') ?>">
                                <?php if (!empty($s['photo'])): ?><img src="<?= $h(admin_image_src($s['photo'])) ?>" alt="" class="h-12 w-12 rounded-full object-cover border border-gray-200">
                                <label class="text-xs text-red-700 inline-flex items-center gap-1"><input type="checkbox" name="speakers[<?= $i ?>][remove_photo]" value="1"> Fotoğrafı kaldır</label><?php endif; ?>
                                <label class="text-sm text-gray-700">Fotoğraf <input type="file" name="speaker_photo_<?= $i ?>" accept="image/jpeg,image/png,image/webp" class="text-sm" data-photo></label>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="text-sm font-medium text-blue-700 hover:underline" data-speaker-add>+ Kişi ekle</button>
                    <p class="text-xs text-gray-500">En fazla <?= LANDING_SPEAKERS_MAX ?> kişi. İlk kişi, yan görsel varsa üstteki kartta da görünür. Kare fotoğraf önerilir (en az 400 px). Adı boş bırakılan satır kaydedilmez.</p>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">3. Program</h3>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div><label class="block text-sm font-medium text-gray-700">Bölüm başlığı <span class="font-normal text-gray-500">(boşsa "Etkinlik programı")</span></label>
                            <input type="text" name="program_title" dir="auto" maxlength="160" value="<?= $h($lp['program_title']) ?>" placeholder="Scientific Program" class="<?= $input ?>"></div>
                        <div><label class="block text-sm font-medium text-gray-700">Bölüm alt metni</label>
                            <input type="text" name="program_lead" dir="auto" maxlength="255" value="<?= $h($lp['program_lead']) ?>" class="<?= $input ?>"></div>
                    </div>
                    <div>
                        <div class="flex items-center justify-between"><label class="block text-sm font-medium text-gray-700">Program satırları</label>
                            <button type="button" class="text-xs text-blue-700 hover:underline" data-sample>Örnek doldur</button></div>
                        <textarea name="program_text" dir="auto" rows="14" class="<?= $input ?> font-mono text-xs leading-5" data-program><?= $h($lp['program_text']) ?></textarea>
                        <div class="mt-2 text-xs text-gray-600 bg-gray-50 border border-gray-200 rounded-md p-3 leading-5">
                            Her satır bir program satırı. Word/PDF'ten kopyalayıp düzenleyebilirsiniz:<br>
                            <code># Cuma, 11 Aralık 2026</code> gün başlığı ·
                            <code>## Preoperative Matters</code> bölüm başlığı ·
                            <code>9:00 - 9:10 | Konu | Konuşmacı</code> saat | başlık | konuşmacı/not (saat ve not isteğe bağlı) ·
                            <code>~ 10:30 - 11:00 | Ara</code> soluk satır (ara, öğle yemeği) ·
                            <code>* 19:00 | Gala Yemeği | açıklama</code> vurgulu satır ·
                            <code>&gt; Moderatör: J. Parvizi</code> önceki satırın altına ek not.<br>
                            Program PDF'i etkinlik ekranındaki PDF alanından gelir ve "Programı indir" düğmesiyle gösterilir.
                        </div>
                    </div>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">4. Kayıt formu</h3>
                    <div class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                        <label class="inline-flex items-center gap-2"><input type="radio" name="form_mode" value="on" <?= $lp['form_mode'] === 'on' ? 'checked' : '' ?>> Form açık</label>
                        <label class="inline-flex items-center gap-2"><input type="radio" name="form_mode" value="off" <?= $lp['form_mode'] === 'off' ? 'checked' : '' ?>> Form yok (yalnız tanıtım)</label>
                    </div>
                    <p class="text-xs text-gray-500">Etkinlik bittiğinde form kendiliğinden "İletişimde kalalım" formuna döner ve sayfanın üstünde "Bu etkinlik gerçekleşti" bandı çıkar. Bu dönemdeki kayıtlar listede "iletişimde kalın" olarak ayrılır.</p>
                    <div>
                        <span class="block text-sm font-medium text-gray-700">Form tipi <span class="font-normal text-gray-500">(alanların başlangıç ayarı ve hazır onay metni)</span></span>
                        <div class="mt-2 space-y-1 text-sm">
                            <?php foreach (LANDING_FORM_TYPES as $k => $ft): ?>
                            <label class="flex items-start gap-2"><input type="radio" name="form_type" value="<?= $k ?>" class="mt-1" data-preset='<?= $h(json_encode($ft['fields'])) ?>' <?= $lp['form_type'] === $k ? 'checked' : '' ?>>
                                <span><b><?= $h($ft['label']) ?></b><span class="block text-xs text-gray-500">Ad soyad, <?= $h(implode(', ', array_filter(array_map(fn($f, $m) => $m === 'hidden' ? '' : mb_strtolower(LANDING_FIELD_NAMES[$f]) . ($m === 'optional' ? ' (isteğe bağlı)' : ''), array_keys($ft['fields']), $ft['fields'])))) ?> + onay kutusu</span></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div>
                        <span class="block text-sm font-medium text-gray-700">Alanlar</span>
                        <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2 text-sm">
                            <div class="flex items-center justify-between gap-2 rounded-md border border-gray-200 bg-gray-50 px-3 py-2"><span>Ad soyad</span><span class="text-xs text-gray-500">Her zaman zorunlu</span></div>
                            <?php $curModes = landingFieldModes($lp); foreach (LANDING_FIELD_NAMES as $k => $lbl): ?>
                            <label class="flex items-center justify-between gap-2 rounded-md border border-gray-200 px-3 py-2"><span><?= $h($lbl) ?></span>
                                <select name="field_<?= $k ?>" data-field="<?= $k ?>" class="rounded border-gray-300 border px-2 py-1 text-sm bg-white">
                                    <?php foreach (LANDING_FIELD_MODES as $m => $ml): ?><option value="<?= $m ?>" <?= $curModes[$k] === $m ? 'selected' : '' ?>><?= $ml ?></option><?php endforeach; ?>
                                </select></label>
                            <?php endforeach; ?>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">Form tipini değiştirince alanlar o tipin başlangıç ayarına döner. Kişiye geri dönebilmek için e-posta ya da telefondan en az biri zorunlu olmalı. Alan adları ziyaretçinin dilinde (17 dil) görünür.</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Ülke listesi <span class="font-normal text-gray-500">(Ctrl/Cmd ile birden çok seçin)</span></label>
                        <select name="form_countries[]" multiple size="9" class="<?= $input ?>">
                            <?php foreach ($countryList as $cc => $name): ?><option value="<?= strtolower($cc) ?>" <?= in_array(strtolower($cc), $selCountries, true) ? 'selected' : '' ?>><?= $h($name) ?><?= in_array(strtolower($cc), $eventCountries, true) ? ' · etkinlik ülkesi' : '' ?></option><?php endforeach; ?>
                        </select>
                        <p class="mt-1 text-xs text-gray-500">Seçim yoksa etkinliğin ülkeleri (lokasyon ve ilişkiler), o da yoksa tüm ülkeler listelenir. "Diğer" seçeneği her zaman en sonda bulunur. Ülke adları ziyaretçinin dilinde gösterilir.</p>
                    </div>
                    <div>
                        <span class="block text-sm font-medium text-gray-700">Ek sorular <span class="font-normal text-gray-500">(en fazla <?= LANDING_QUESTIONS_MAX ?>, isteğe bağlı)</span></span>
                        <p class="mt-1 text-xs text-gray-500">Bu etkinliğe özel sorular: uzmanlık alanı, katılım şekli, konaklama, not gibi. Soruları etkinliğin dilinde yazın; ziyaretçi dili ne olursa olsun bu metin aynen görünür. Cevaplar kayıtla birlikte saklanır, Kayıtlar ekranında ve Excel'de ayrı sütun olarak çıkar. Sonradan soru metnini değiştirseniz de eski kayıtlarda o günkü soru metni kalır.</p>
                        <div class="mt-3 space-y-3" data-questions>
                            <?php foreach ($lp['questions'] as $i => $q): ?><?= landingQuestionRow((string)$i, $q, $h) ?><?php endforeach; ?>
                        </div>
                        <template data-question-tpl><?= landingQuestionRow('__i__', ['id' => '', 'label' => '', 'type' => 'text', 'required' => false, 'options' => []], $h) ?></template>
                        <button type="button" class="mt-2 text-sm text-blue-700 hover:underline" data-question-add>+ Soru ekle</button>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div><label class="block text-sm font-medium text-gray-700">Form başlığı <span class="font-normal text-gray-500">(boşsa "Kayıt talebi" / "İletişimde kalalım")</span></label>
                            <input type="text" name="form_title" dir="auto" maxlength="160" value="<?= $h($lp['form_title']) ?>" class="<?= $input ?>"></div>
                        <div><label class="block text-sm font-medium text-gray-700">Form alt metni</label>
                            <input type="text" name="form_lead" dir="auto" maxlength="255" value="<?= $h($lp['form_lead']) ?>" class="<?= $input ?>"></div>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Onay metni <span class="font-normal text-gray-500">(boşsa form tipine göre hazır metin, 17 dilde)</span></label>
                        <textarea name="consent_text" dir="auto" rows="2" maxlength="2000" class="<?= $input ?>" placeholder="<?= $h(__('lp_consent_' . $lp['form_type'])) ?>"><?= $h($lp['consent_text']) ?></textarea>
                        <p class="mt-1 text-xs text-gray-500">Ziyaretçinin işaretlediği metin her kayıtla birlikte saklanır. Kendi metninizi yazarsanız tek dilde görünür.</p>
                    </div>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">5. E-posta bildirimi</h3>
                    <?php if (!$mailOk): ?><div class="bg-amber-50 border border-amber-200 text-amber-800 px-3 py-2 rounded-md text-sm">E-posta gönderimi henüz ayarlanmadı. Kayıtlar yine de saklanır; bildirim için <a class="underline" href="settings.php#mail">Ayarlar → E-posta gönderimi</a> bölümünü doldurun.</div><?php endif; ?>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Alıcılar <span class="font-normal text-gray-500">(her yeni kayıtta e-posta gider; virgülle ayırın)</span></label>
                        <input type="text" name="notify_to" maxlength="2000" value="<?= $h($lp['notify_to']) ?>" placeholder="organizator@acibadem.com, bolge.muduru@acibadem.com" class="<?= $input ?>" dir="ltr">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Bilgi (CC)</label>
                        <input type="text" name="notify_cc" maxlength="2000" value="<?= $h($lp['notify_cc']) ?>" class="<?= $input ?>" dir="ltr">
                        <p class="mt-1 text-xs text-gray-500"><?= $ccAll ? 'Her etkinlikte ayrıca CC: <b>' . $h(implode(', ', $ccAll)) . '</b> (Ayarlar).' : 'Her etkinlikte CC\'ye girecek adresler (ör. pazarlama direktörü) Ayarlar → E-posta gönderimi bölümünde bir kez girilebilir.' ?> E-postada "Yanıtla" doğrudan kayıt olan kişiye gider.</p>
                    </div>
                </section>

                <div class="flex justify-end gap-3 pb-8">
                    <a href="event_edit.php?id=<?= $id ?>" class="bg-white py-2 px-4 border border-gray-300 rounded-md shadow-sm text-sm font-medium text-gray-700 hover:bg-gray-50">İptal</a>
                    <button type="submit" class="py-2 px-5 rounded-md shadow-sm text-sm font-medium text-white bg-blue-600 hover:bg-blue-700">Kaydet</button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </main>
<?= upload_size_guard_script() ?>
<script>
(function () {
    var list = document.querySelector('[data-speakers]');
    if (!list) return;
    var max = <?= LANDING_SPEAKERS_MAX ?>;
    function renumber() {
        list.querySelectorAll('[data-speaker]').forEach(function (row, i) {
            row.querySelector('[data-no]').textContent = i + 1;
            row.querySelectorAll('[name^="speakers["]').forEach(function (el) { el.name = el.name.replace(/^speakers\[\d+\]/, 'speakers[' + i + ']'); });
            var f = row.querySelector('[data-photo]'); if (f) f.name = 'speaker_photo_' + i;
        });
    }
    list.addEventListener('click', function (e) {
        var row = e.target.closest('[data-speaker]');
        if (!row) return;
        if (e.target.matches('[data-remove]')) {
            if (list.querySelectorAll('[data-speaker]').length > 1) row.remove();
            else row.querySelectorAll('input[type=text], input[type=url], input[type=hidden]').forEach(function (el) { el.value = ''; });
            renumber();
        } else if (e.target.matches('[data-up]') && row.previousElementSibling) {
            list.insertBefore(row, row.previousElementSibling);
            renumber();
        }
    });
    document.querySelector('[data-speaker-add]').addEventListener('click', function () {
        var rows = list.querySelectorAll('[data-speaker]');
        if (rows.length >= max) return;
        var node = rows[rows.length - 1].cloneNode(true);
        node.querySelectorAll('input').forEach(function (el) { if (el.type === 'checkbox') el.checked = false; else el.value = ''; });
        node.querySelectorAll('img, label.text-red-700').forEach(function (el) { el.remove(); });
        list.appendChild(node);
        renumber();
    });
    // Extra questions: add from the template, move up, remove; options only for list / single choice
    var qList = document.querySelector('[data-questions]'), qTpl = document.querySelector('[data-question-tpl]'), qMax = <?= LANDING_QUESTIONS_MAX ?>;
    function qRenumber() {
        qList.querySelectorAll('[data-question]').forEach(function (row, i) {
            row.querySelector('[data-qno]').textContent = i + 1;
            row.querySelectorAll('[name^="questions["]').forEach(function (el) { el.name = el.name.replace(/^questions\[[^\]]+\]/, 'questions[' + i + ']'); });
        });
        document.querySelector('[data-question-add]').classList.toggle('hidden', qList.children.length >= qMax);
    }
    if (qList && qTpl) {
        document.querySelector('[data-question-add]').addEventListener('click', function () {
            if (qList.children.length >= qMax) return;
            qList.appendChild(qTpl.content.firstElementChild.cloneNode(true));
            qRenumber();
            qList.lastElementChild.querySelector('input[type=text]').focus();
        });
        qList.addEventListener('click', function (e) {
            var row = e.target.closest('[data-question]');
            if (!row) return;
            if (e.target.matches('[data-qremove]')) { row.remove(); qRenumber(); }
            else if (e.target.matches('[data-qup]') && row.previousElementSibling) { qList.insertBefore(row, row.previousElementSibling); qRenumber(); }
        });
        qList.addEventListener('change', function (e) {
            if (!e.target.matches('[data-qtype]')) return;
            e.target.closest('[data-question]').querySelector('[data-qopts]').classList.toggle('hidden', ['select', 'radio'].indexOf(e.target.value) < 0);
        });
        qRenumber();
    }
    // Form type: fields go back to that type's starting setting
    document.querySelectorAll('[name="form_type"]').forEach(function (r) {
        r.addEventListener('change', function () {
            var p = JSON.parse(r.dataset.preset || '{}');
            Object.keys(p).forEach(function (k) { var s = document.querySelector('[data-field="' + k + '"]'); if (s) s.value = p[k]; });
        });
    });
    var sample = document.querySelector('[data-sample]'), ta = document.querySelector('[data-program]');
    if (sample && ta) sample.addEventListener('click', function () {
        if (ta.value.trim() === '' || confirm('Mevcut program metninin yerine örnek yazılsın mı?')) ta.value = <?= json_encode($programSample, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    });
})();
</script>
</body>
</html>
