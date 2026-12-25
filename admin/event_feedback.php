<?php
/**
 * Etkinlik → Geri bildirim formu: switch the form on, pick B2B / B2C, manage its questions, contact fields,
 * when it takes answers and who gets the follow-up e-mails. Full admins only (contributors are sent back by
 * require_admin_login). Answers are evaluated on feedback.php (Geri bildirimler).
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/mailer.php';
require_admin_login();

$id = (int)($_GET['id'] ?? 0);
$db = getDb();
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$input = 'mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm px-3 py-2 border';
$error = '';

$ev = null;
if ($id > 0 && eventsReady()) foreach (getEvents(false, 'all') as $e) if ($e['id'] === $id) $ev = $e;
if (!$ev) { header('Location: events.php'); exit; }
$lang = $ev['content_lang'] ?: 'en';

$ready = feedbackReady();
$isNew = !($ready && getEventFeedbackForm($id));
$fb = ($ready ? getEventFeedbackForm($id) : null) ?? feedbackDefaults($id, $ev['audience'] === 'b2c' ? 'b2c' : 'b2b', $lang);

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $t = fn(string $k, int $max) => mb_substr(trim(str_replace("\r\n", "\n", (string)($_POST[$k] ?? ''))), 0, $max);
    $date = fn(string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST[$k] ?? '')) ? $_POST[$k] : '';
    $fb['is_enabled'] = isset($_POST['is_enabled']) ? 1 : 0;
    $fb['form_type'] = isset(FEEDBACK_TYPES[$_POST['form_type'] ?? '']) ? $_POST['form_type'] : 'b2b';
    $fb['title'] = $t('title', 160);
    $fb['intro'] = $t('intro', 600);
    $fb['opens_on'] = $date('opens_on');
    $fb['closes_on'] = $date('closes_on');
    $fb['show_on_event'] = isset($_POST['show_on_event']) ? 1 : 0;
    $fb['expected_count'] = max(0, min(100000, (int)($_POST['expected_count'] ?? 0)));
    $cf = [];
    foreach (FEEDBACK_FIELD_NAMES as $k => $_) {
        $m = (string)($_POST['field_' . $k] ?? '');
        $cf[$k] = isset(FEEDBACK_FIELD_MODES[$m]) ? $m : FEEDBACK_TYPES[$fb['form_type']]['fields'][$k];
    }
    $fb['contact_fields'] = $cf;
    $fb['consent_text'] = $t('consent_text', 2000);
    $fb['notify_to'] = $t('notify_to', 2000);

    // Questions in the order shown. Options: one per line, a leading "!" marks an answer that needs a follow-up
    $questions = [];
    foreach (array_slice(array_values((array)($_POST['questions'] ?? [])), 0, FEEDBACK_QUESTIONS_MAX) as $q) {
        $q = (array)$q;
        $label = mb_substr(trim((string)($q['label'] ?? '')), 0, 300);
        if ($label === '') continue;
        $type = isset(FEEDBACK_QUESTION_TYPES[$q['type'] ?? '']) ? $q['type'] : 'text';
        $opts = $flags = [];
        if (in_array($type, FEEDBACK_CHOICE_TYPES, true)) {
            foreach (preg_split('/\R/u', (string)($q['options'] ?? '')) as $o) {
                $o = trim($o);
                $flag = $o !== '' && $o[0] === '!';
                $o = mb_substr(trim(ltrim($o, '!')), 0, 150);
                if ($o === '' || in_array($o, $opts, true)) continue;
                $opts[] = $o;
                $flags[] = $flag;
            }
            $opts = array_slice($opts, 0, FEEDBACK_OPTIONS_MAX);
            $flags = array_slice($flags, 0, FEEDBACK_OPTIONS_MAX);
            if (count($opts) < 2 && !$error) $error = 'Soru "' . mb_strimwidth($label, 0, 40, '…') . '": seçimli sorular için en az iki seçenek yazın (her satıra bir seçenek).';
        }
        $qid = (string)($q['id'] ?? '');
        if (!preg_match('/^q[a-f0-9]{6}$/', $qid) || in_array($qid, array_column($questions, 'id'), true)) $qid = 'q' . bin2hex(random_bytes(3));
        $questions[] = ['id' => $qid, 'label' => $label, 'type' => $type, 'required' => !empty($q['required']), 'options' => $opts, 'flags' => $flags];
    }
    $fb['questions'] = $questions;
    if (($_POST['action'] ?? '') === 'template') $fb['questions'] = feedbackTemplate($fb['form_type'], $lang);

    if (!$error && !$fb['questions']) $error = 'En az bir soru gerekli.';
    if (!$error && $cf['email'] !== 'required' && $cf['phone'] !== 'required') $error = 'İletişim alanları: kişiye geri dönebilmek için e-posta ya da telefondan en az biri "Zorunlu" olmalı.';
    if (!$error && $fb['opens_on'] && $fb['closes_on'] && $fb['closes_on'] < $fb['opens_on']) $error = 'Kapanış tarihi açılış tarihinden önce olamaz.';
    foreach (preg_split('/[\s,;]+/', $fb['notify_to'], -1, PREG_SPLIT_NO_EMPTY) as $a) {
        if (!$error && !filter_var($a, FILTER_VALIDATE_EMAIL)) $error = 'Bildirim alıcıları: "' . $a . '" geçerli bir e-posta adresi değil.';
    }

    if (!$error) {
        $cols = [
            'is_enabled' => $fb['is_enabled'], 'form_type' => $fb['form_type'], 'title' => $fb['title'] ?: null, 'intro' => $fb['intro'] ?: null,
            'opens_on' => $fb['opens_on'] ?: null, 'closes_on' => $fb['closes_on'] ?: null, 'show_on_event' => $fb['show_on_event'],
            'expected_count' => $fb['expected_count'] ?: null, 'contact_fields' => json_encode($fb['contact_fields']),
            'questions_json' => json_encode($fb['questions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'consent_text' => $fb['consent_text'] ?: null, 'notify_to' => $fb['notify_to'] ?: null,
        ];
        try {
            $names = array_keys($cols);
            $db->prepare("INSERT INTO event_feedback_forms (event_id, " . implode(', ', $names) . ") VALUES (?" . str_repeat(', ?', count($names)) . ")
                          ON DUPLICATE KEY UPDATE " . implode(', ', array_map(fn($c) => "$c = VALUES($c)", $names)))
               ->execute(array_merge([$id], array_values($cols)));
            header('Location: event_feedback.php?id=' . $id . '&saved=' . (($_POST['action'] ?? '') === 'template' ? 'template' : '1'));
            exit;
        } catch (PDOException $e) {
            $error = 'Veritabanı hatası: ' . $e->getMessage();
        }
    }
}

$count = feedbackCounts()[$id] ?? 0;
$state = feedbackState($fb, $ev);
[$openOn, $closeOn] = feedbackWindow(array_merge($fb, ['opens_on' => '', 'closes_on' => '']), $ev); // the automatic dates
$fmt = fn($d) => $d ? date('d.m.Y', strtotime($d)) : '';
$formUrl = feedbackUrl($ev);
$qrUrl = $formUrl . '?utm_source=qr&utm_medium=offline&utm_campaign=' . rawurlencode($ev['slug'] . '-feedback');
$mailUrl = $formUrl . '?utm_source=email&utm_medium=email&utm_campaign=' . rawurlencode($ev['slug'] . '-feedback');
$mailOk = mailConfigured();
$ccAll = landingEmailList(mailSetting('mail_cc_all'));
$curModes = feedbackFieldModes($fb);

/** One question row in the editor. */
function feedbackQuestionRow(string $i, array $q, callable $h): string {
    $choice = in_array($q['type'], FEEDBACK_CHOICE_TYPES, true);
    $opts = [];
    foreach ($q['options'] as $k => $o) $opts[] = (!empty($q['flags'][$k]) ? '!' : '') . $o;
    ob_start(); ?>
    <div class="rounded-md border border-gray-200 bg-white p-3" data-question>
        <input type="hidden" name="questions[<?= $i ?>][id]" value="<?= $h($q['id']) ?>">
        <div class="flex flex-wrap items-center gap-2 mb-2 text-xs"><b class="text-gray-700"><span data-qno><?= is_numeric($i) ? (int)$i + 1 : '' ?></span>. soru</b>
            <label class="inline-flex items-center gap-1 ms-3 text-gray-700"><input type="checkbox" name="questions[<?= $i ?>][required]" value="1" <?= $q['required'] ? 'checked' : '' ?>> Zorunlu</label>
            <span class="ms-auto flex gap-3"><button type="button" class="text-gray-600 hover:underline" data-qup>↑ Yukarı</button><button type="button" class="text-red-700 hover:underline" data-qremove>Sil</button></span></div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
            <input type="text" name="questions[<?= $i ?>][label]" value="<?= $h($q['label']) ?>" maxlength="300" dir="auto" placeholder="Soru metni" class="md:col-span-2 rounded-md border-gray-300 border px-3 py-2 text-sm">
            <select name="questions[<?= $i ?>][type]" data-qtype class="rounded-md border-gray-300 border px-2 py-2 text-sm bg-white">
                <?php foreach (FEEDBACK_QUESTION_TYPES as $k => $l): ?><option value="<?= $k ?>" <?= $q['type'] === $k ? 'selected' : '' ?>><?= $h($l) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="mt-2<?= $choice ? '' : ' hidden' ?>" data-qopts>
            <textarea name="questions[<?= $i ?>][options]" rows="3" dir="auto" placeholder="Seçenekler: her satıra bir seçenek. Takip gerektiren seçeneğin başına ! koyun." class="block w-full rounded-md border-gray-300 border px-3 py-2 text-sm"><?= $h(implode("\n", $opts)) ?></textarea>
        </div>
    </div>
    <?php return ob_get_clean();
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Geri bildirim formu - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <?= admin_sidebar('events.php') ?>
    <main class="flex-1 flex flex-col min-w-0">
        <header class="h-16 bg-white shadow-sm flex items-center px-4 md:px-8 gap-4">
            <a href="event_edit.php?id=<?= $id ?>" class="text-gray-500 hover:text-gray-700">← Etkinlik</a>
            <h2 class="text-lg md:text-xl font-semibold text-gray-800 truncate">Geri bildirim formu</h2>
            <?php if ($ready && !$isNew): ?><a href="<?= $h($formUrl . ($fb['is_enabled'] && $state === 'open' ? '' : '?preview=1')) ?>" target="_blank" class="ml-auto text-sm text-blue-600 hover:underline whitespace-nowrap"><?= $fb['is_enabled'] && $state === 'open' ? 'Formu gör' : 'Önizle' ?> ↗</a><?php endif; ?>
        </header>
        <?= admin_mobile_nav('events.php') ?>

        <div class="p-4 md:p-8 flex-1 overflow-y-auto">
            <div class="max-w-3xl mb-4">
                <p class="text-sm text-gray-500">Etkinlik</p>
                <p class="text-lg font-semibold text-gray-900" dir="auto"><?= $h($ev['title']) ?></p>
                <p class="text-sm text-gray-600 mt-1">Katılımcılardan veya davetlilerden görüş, tercih ve iletişim bilgisi toplar. Form kendi adresinde açılır; linki QR koduna, e-postaya veya WhatsApp mesajına koyabilirsiniz. Form açıkken etkinlik sayfasında da "Görüşünüzü paylaşın" kutusu çıkar. Yanıtlar <a class="text-blue-600 underline" href="feedback.php?event=<?= $id ?>">Geri bildirimler</a> ekranında değerlendirilir.</p>
                <p class="text-sm text-gray-600 mt-1">Dil: soruları etkinliğin dilinde yazın (<?= $h(LANGUAGES[$lang]['name'] ?? $lang) ?>, etkinlik ekranındaki "İçerik dili"). Hazır şablon bu dilde gelir. Düğmeler, iletişim alanları ve onay metni 17 dilde hazırdır.</p>
                <?php if ($count): ?><p class="mt-2 text-sm"><a class="font-semibold text-blue-700 hover:underline" href="feedback.php?event=<?= $id ?>"><?= $count ?> yanıt →</a></p><?php endif; ?>
            </div>

            <?php if (!$ready): ?>
            <div class="max-w-3xl bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm">
                Geri bildirim formları için <code>patch_20261225_event_feedback.sql</code> yaması gerekiyor. <a href="../apply_update.php" class="underline font-medium">Güncellemeler</a> ekranından uygulayabilirsiniz; mevcut verilere dokunmaz.
            </div>
            <?php else: ?>
            <?php if ($error): ?><div class="mb-4 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg max-w-3xl"><?= $h($error) ?></div><?php endif; ?>
            <?php if (isset($_GET['saved'])): ?><div class="mb-4 bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg max-w-3xl"><?= $_GET['saved'] === 'template' ? 'Kaydedildi, sorular hazır şablonla değiştirildi.' : 'Kaydedildi.' ?></div><?php endif; ?>
            <?php if ($isNew): ?><div class="mb-4 bg-blue-50 border border-blue-200 text-blue-800 px-4 py-3 rounded-lg max-w-3xl text-sm">Bu etkinlik için henüz form yok. Aşağıdaki hazır şablonla başlayabilir, soruları değiştirip kaydedebilirsiniz. Kaydedince önizleme açılır; formu "Form açık" işaretleyince ziyaretçiler görür.</div><?php endif; ?>

            <form method="POST" class="max-w-3xl space-y-6">
                <?= csrf_field() ?>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <label class="flex gap-3 items-start">
                        <input type="checkbox" name="is_enabled" value="1" class="mt-1 h-5 w-5" <?= $fb['is_enabled'] ? 'checked' : '' ?>>
                        <span><span class="block font-semibold text-gray-900">Form açık</span>
                        <span class="block text-sm text-gray-600">Kapalıyken link etkinlik sayfasına yönlenir. Önizleme yalnız yöneticilere görünür.</span></span>
                    </label>
                    <?php if (!$isNew): ?>
                    <p class="text-sm <?= $fb['is_enabled'] && $state === 'open' ? 'text-green-700' : 'text-gray-600' ?>">Şu an: <b><?= !$fb['is_enabled'] ? 'kapalı' : ($state === 'open' ? 'yanıt alıyor' : ($state === 'soon' ? 'açılış tarihini bekliyor' : 'süresi doldu')) ?></b></p>
                    <?php endif; ?>
                    <div>
                        <span class="block text-sm font-medium text-gray-700">Form tipi</span>
                        <div class="mt-2 space-y-2 text-sm">
                            <?php foreach (FEEDBACK_TYPES as $k => $ft): ?>
                            <label class="flex items-start gap-2"><input type="radio" name="form_type" value="<?= $k ?>" class="mt-1" data-preset='<?= $h(json_encode($ft['fields'])) ?>' <?= $fb['form_type'] === $k ? 'checked' : '' ?>>
                                <span><b><?= $h($ft['label']) ?></b><span class="block text-xs text-gray-500"><?= $h($ft['hint']) ?></span></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">1. Ne zaman yanıt alsın?</h3>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div><label class="block text-sm font-medium text-gray-700">Açılış</label>
                            <input type="date" name="opens_on" value="<?= $h($fb['opens_on']) ?>" class="<?= $input ?>">
                            <p class="mt-1 text-xs text-gray-500">Boşsa etkinliğin ilk günü<?= $openOn ? ' (' . $fmt($openOn) . ')' : ' (tarih yoksa hemen)' ?>. Davetlilere etkinlikten önce soracaksanız bugünü seçin.</p></div>
                        <div><label class="block text-sm font-medium text-gray-700">Kapanış</label>
                            <input type="date" name="closes_on" value="<?= $h($fb['closes_on']) ?>" class="<?= $input ?>">
                            <p class="mt-1 text-xs text-gray-500">Boşsa etkinlik bittikten <?= FEEDBACK_OPEN_DAYS_AFTER ?> gün sonra<?= $closeOn ? ' (' . $fmt($closeOn) . ')' : '' ?>.</p></div>
                    </div>
                    <label class="flex gap-2 items-start text-sm"><input type="checkbox" name="show_on_event" value="1" class="mt-0.5" <?= $fb['show_on_event'] ? 'checked' : '' ?>>
                        <span>Form açıkken etkinlik sayfasında "Görüşünüzü paylaşın" kutusu gösterilsin <span class="block text-xs text-gray-500">Yalnız davetlilere özel bir anket için kapatın; o zaman form sadece linkle açılır.</span></span></label>
                    <div class="max-w-xs"><label class="block text-sm font-medium text-gray-700">Katılımcı / davetli sayısı <span class="font-normal text-gray-500">(isteğe bağlı)</span></label>
                        <input type="number" name="expected_count" min="0" value="<?= $fb['expected_count'] ?: '' ?>" class="<?= $input ?>">
                        <p class="mt-1 text-xs text-gray-500">Yazarsanız yanıt oranı hesaplanır.</p></div>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <div class="flex flex-wrap items-center gap-3"><h3 class="font-semibold text-gray-900">2. Sorular</h3>
                        <button type="submit" name="action" value="template" class="ms-auto text-xs text-blue-700 hover:underline" onclick="return confirm('Mevcut sorular silinip seçili form tipinin hazır şablonu yüklensin mi? Diğer ayarlar kaydedilir.')">Hazır şablonu yükle</button></div>
                    <div class="space-y-3" data-questions>
                        <?php foreach ($fb['questions'] as $i => $q) echo feedbackQuestionRow((string)$i, $q, $h); ?>
                    </div>
                    <template data-question-tpl><?= feedbackQuestionRow('new', ['id' => '', 'label' => '', 'type' => 'text', 'required' => false, 'options' => [], 'flags' => []], $h) ?></template>
                    <button type="button" class="text-sm font-medium text-blue-700 hover:underline" data-question-add>+ Soru ekle</button>
                    <div class="text-xs text-gray-600 bg-gray-50 border border-gray-200 rounded-md p-3 leading-5">
                        En fazla <?= FEEDBACK_QUESTIONS_MAX ?> soru. Soru tipleri: <b>Puan</b> 1-5 yıldız (ortalaması raporlanır), <b>Tavsiye puanı</b> 0-10 (NPS hesaplanır), <b>Tek / çoklu seçim</b> ve <b>açılır liste</b> (dağılımı grafikle gösterilir), <b>kısa / uzun metin</b>.<br>
                        <b>Takip:</b> bir seçeneğin başına <code>!</code> koyarsanız (ör. <code>!Evet, görüşelim</code>) o seçeneği işaretleyen kişi "takip" listesine düşer ve bildirim e-postası gider. Hazır şablonda "etkinlik düzenlemek ister misiniz" sorusunun Evet ve Belki seçenekleri böyledir.<br>
                        Soru metnini sonradan değiştirmek eski yanıtları bozmaz; her yanıt soruyu soruldukları haliyle saklar.
                    </div>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">3. İletişim bilgileri</h3>
                    <p class="text-xs text-gray-500">B2B'de bu alanlar soruların altında her zaman sorulur. B2C'de yalnız ziyaretçi "uzmanla görüşmek istiyorum" kutusunu işaretlerse açılır. İletişim bilgisi bırakan herkes onay kutusunu işaretler.</p>
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2 text-sm">
                        <?php foreach (FEEDBACK_FIELD_NAMES as $k => $lbl): ?>
                        <label class="flex items-center justify-between gap-2 rounded-md border border-gray-200 px-3 py-2"><span><?= $h($lbl) ?></span>
                            <select name="field_<?= $k ?>" data-field="<?= $k ?>" class="rounded border-gray-300 border px-2 py-1 text-sm bg-white">
                                <?php foreach (FEEDBACK_FIELD_MODES as $m => $ml): ?><option value="<?= $m ?>" <?= $curModes[$k] === $m ? 'selected' : '' ?>><?= $ml ?></option><?php endforeach; ?>
                            </select></label>
                        <?php endforeach; ?>
                    </div>
                    <p class="text-xs text-gray-500">Form tipini değiştirince alanlar o tipin başlangıç ayarına döner. E-posta ya da telefondan en az biri zorunlu olmalı.</p>
                    <div><label class="block text-sm font-medium text-gray-700">Onay metni <span class="font-normal text-gray-500">(boşsa form tipine göre hazır metin, 17 dilde)</span></label>
                        <textarea name="consent_text" dir="auto" rows="2" maxlength="2000" class="<?= $input ?>" placeholder="<?= $h(feedbackText($fb['form_type'] === 'b2c' ? 'lp_consent_b2c' : 'lp_consent_b2b', 'tr')) ?>"><?= $h($fb['consent_text']) ?></textarea></div>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">4. Başlık ve giriş metni <span class="font-normal text-sm text-gray-500">(isteğe bağlı)</span></h3>
                    <div><label class="block text-sm font-medium text-gray-700">Başlık <span class="font-normal text-gray-500">(boşsa "Görüşünüz bizim için değerli", 17 dilde)</span></label>
                        <input type="text" name="title" dir="auto" maxlength="160" value="<?= $h($fb['title']) ?>" class="<?= $input ?>"></div>
                    <div><label class="block text-sm font-medium text-gray-700">Giriş metni <span class="font-normal text-gray-500">(boşsa kısa hazır metin)</span></label>
                        <textarea name="intro" dir="auto" rows="2" maxlength="600" class="<?= $input ?>"><?= $h($fb['intro']) ?></textarea></div>
                </section>

                <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-3">
                    <h3 class="font-semibold text-gray-900">5. Takip bildirimi</h3>
                    <p class="text-xs text-gray-500">Yalnız takip gerektiren yanıtlar (uzmanla görüşmek isteyenler ve <code>!</code> işaretli seçeneği seçenler) e-posta ile bildirilir. Diğer yanıtlar sadece panelde görünür.</p>
                    <div><label class="block text-sm font-medium text-gray-700">Bildirim alıcıları</label>
                        <input type="text" name="notify_to" value="<?= $h($fb['notify_to']) ?>" placeholder="ornek@acibadem.com, ikinci@acibadem.com" class="<?= $input ?>" dir="ltr"></div>
                    <p class="text-xs text-gray-500">Her bildirimin bilgisi (CC): <?= $ccAll ? $h(implode(', ', $ccAll)) : 'yok' ?> (Ayarlar → E-posta gönderimi). <?= $mailOk ? '' : '<b class="text-amber-700">E-posta gönderimi henüz ayarlanmamış; yanıtlar yine kaydedilir.</b>' ?></p>
                </section>

                <div class="flex items-center gap-4">
                    <button type="submit" class="inline-flex items-center px-5 py-2.5 rounded-md bg-blue-600 text-white font-medium hover:bg-blue-700">Kaydet</button>
                    <a href="event_edit.php?id=<?= $id ?>" class="text-sm text-gray-600 hover:underline">Vazgeç</a>
                </div>
            </form>

            <?php if (!$isNew): ?>
            <section class="max-w-3xl mt-6 bg-white rounded-lg shadow-sm border border-gray-200 p-4 md:p-6 space-y-3">
                <h3 class="font-semibold text-gray-900">Paylaşım linkleri</h3>
                <?php foreach ([['Form adresi', $formUrl], ['QR kod için (kaynak: QR)', $qrUrl], ['E-posta / mesaj için (kaynak: e-posta)', $mailUrl]] as [$l, $u]): ?>
                <div><p class="text-xs text-gray-500"><?= $h($l) ?></p>
                    <div class="flex gap-2 mt-1"><input type="text" readonly value="<?= $h($u) ?>" class="flex-1 rounded-md border-gray-300 border px-3 py-2 text-sm bg-gray-50" dir="ltr" onclick="this.select()">
                        <button type="button" class="text-sm text-blue-700 hover:underline whitespace-nowrap" data-copy="<?= $h($u) ?>">Kopyala</button></div></div>
                <?php endforeach; ?>
                <p class="text-xs text-gray-500">QR kodu kendi QR yazılımınızla bu linkten üretebilirsiniz. Linklerdeki kaynak etiketi (utm) yanıtlarla birlikte saklanır, raporda "kaynağa göre" görünür.</p>
            </section>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>
<script>
(function () {
    var qList = document.querySelector('[data-questions]'), qTpl = document.querySelector('[data-question-tpl]'), qMax = <?= FEEDBACK_QUESTIONS_MAX ?>;
    var choice = <?= json_encode(FEEDBACK_CHOICE_TYPES) ?>;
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
            e.target.closest('[data-question]').querySelector('[data-qopts]').classList.toggle('hidden', choice.indexOf(e.target.value) < 0);
        });
        qRenumber();
    }
    document.querySelectorAll('[name="form_type"]').forEach(function (r) {
        r.addEventListener('change', function () {
            var p = JSON.parse(r.dataset.preset || '{}');
            Object.keys(p).forEach(function (k) { var s = document.querySelector('[data-field="' + k + '"]'); if (s) s.value = p[k]; });
        });
    });
    document.querySelectorAll('[data-copy]').forEach(function (b) {
        b.addEventListener('click', function () {
            if (navigator.clipboard) navigator.clipboard.writeText(b.dataset.copy).then(function () { b.textContent = 'Kopyalandı'; setTimeout(function () { b.textContent = 'Kopyala'; }, 1500); });
        });
    });
})();
</script>
</body>
</html>
