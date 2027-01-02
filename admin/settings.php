<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/mailer.php';
require_admin_login();
require_once __DIR__ . '/includes/office_wa_card.php';

$db = getDb();
$ready = (bool)$db->query("SHOW TABLES LIKE 'site_settings'")->fetchColumn();

// One-click office WhatsApp switch (card on this page and on the Dashboard): saved on its own, the rest of the form is untouched
$waErr = '';
$waBack = ($_POST['back'] ?? '') === 'index' ? 'index' : 'settings';
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'office_wa') {
    $waErr = office_wa_card_save($db);
    if ($waErr === '') {
        header('Location: ' . ($waBack === 'index' ? 'index.php?msg=wa_saved#office-wa' : 'settings.php?msg=wa_saved#office-wa'));
        exit;
    }
    if ($waBack === 'index') { // the Dashboard shows the error in its card
        $_SESSION['wa_card_err'] = [$waErr, (string)($_POST['office_wa_shared'] ?? '')];
        header('Location: index.php#office-wa');
        exit;
    }
}
$waPosted = $waErr !== '' ? $_POST : null;

$fields = [
    'head_code'   => ['<head> içine eklenecek kod', 'Her sayfanın <head> bölümünün sonuna eklenir. Doğrulama etiketleri (meta) ve ek stil için uygundur. Google Tag Manager, GA4 ve Meta Pixel için buraya kod koymayın; yukarıdaki Ölçüm bölümündeki alanları kullanın.'],
    'body_code'   => ['<body> başlangıcına eklenecek kod', 'Açılan <body> etiketinden hemen sonra eklenir. Google Tag Manager\'ın <noscript> parçasını site kendisi ekler, buraya koymanıza gerek yoktur.'],
    'footer_code' => ['Sayfa sonuna eklenecek kod', 'Kapanan </body> etiketinden hemen önce eklenir. Sohbet (chat) araçları, ısı haritası ve gecikmesi sorun olmayan izleme kodları için uygundur.'],
];
$maxLen = 20000;
$msg = '';
$err = '';

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST' && $waErr === '') {
    $values = [];
    foreach ($fields as $key => $_) {
        $v = str_replace("\r\n", "\n", (string)($_POST[$key] ?? ''));
        if (mb_strlen($v) > $maxLen) { $err = 'Bir alan ' . $maxLen . ' karakterden uzun olamaz.'; break; }
        $values[$key] = trim($v);
    }
    $ga = strtoupper(trim((string)($_POST['ga4_id'] ?? '')));
    if ($ga !== '' && $ga !== 'KAPAT' && !preg_match('/^G-[A-Z0-9]{4,20}$/', $ga)) {
        $err = 'GA4 ölçüm kimliği "G-XXXXXXXXXX" biçiminde olmalı (kapatmak için "kapat" yazın, varsayılan için boş bırakın).';
    }
    $values['ga4_id'] = $ga === 'KAPAT' ? 'kapat' : $ga;
    // Measurement method (direct GA4 / Google Tag Manager / off), GTM ID and Meta Pixel IDs.
    // A pasted snippet is accepted: only the ID is kept.
    $method = (string)($_POST['measure_method'] ?? 'ga4');
    $values['measure_method'] = in_array($method, ['ga4', 'gtm', 'off'], true) ? $method : 'ga4';
    $gtmRaw = trim((string)($_POST['gtm_id'] ?? ''));
    $values['gtm_id'] = parseGtmId($gtmRaw);
    if ($values['measure_method'] === 'gtm' && $values['gtm_id'] === '') $err = 'Google Tag Manager seçildi ama GTM kimliği girilmedi.';
    if ($gtmRaw !== '' && $values['gtm_id'] === '') $err = 'Google Tag Manager kimliği bulunamadı. "GTM-XXXXXXX" biçiminde yazın ya da GTM\'in verdiği kodu olduğu gibi yapıştırın.';
    $pixelRaw = trim((string)($_POST['meta_pixel_id'] ?? ''));
    $values['meta_pixel_id'] = parseMetaPixelId($pixelRaw);
    if ($pixelRaw !== '' && $values['meta_pixel_id'] === '') $err = 'Meta Pixel kimliği bulunamadı. Yalnızca rakamlardan oluşan kimliği (ör. 1234567890123456) yazın ya da Meta\'nın verdiği kodu yapıştırın.';
    $values['consent_mode'] = ($_POST['consent_mode'] ?? '') === 'advanced' ? 'advanced' : 'basic';
    $served = trim((string)($_POST['stat_served'] ?? ''));
    if ($served !== '' && !preg_match('/^\d{1,5}\+?$/', $served)) $err = 'Hizmet verilen ülke sayısı bir sayı olmalı (ör. 90 veya 90+).';
    $values['stat_served'] = $served;
    foreach (['acb_hospitals' => 'Hastane sayısı', 'acb_years' => 'Yıllık deneyim'] as $k => $lbl) {
        $v = trim((string)($_POST[$k] ?? ''));
        if ($v !== '' && !preg_match('/^\d{1,5}\+?$/', $v)) $err = $lbl . ' bir sayı olmalı (ör. 20 veya 20+).';
        $values[$k] = $v;
    }
    $values['acb_map_btn'] = ($_POST['acb_map_btn'] ?? '') === '1' ? '1' : '0';
    // Head office numbers: typed here, never written in the code ('' = the buttons for that number are left out)
    foreach (['hq_whatsapp' => 'Genel merkez WhatsApp numarası', 'hq_phone' => 'Genel merkez telefon numarası'] as $k => $lbl) {
        $v = trim((string)($_POST[$k] ?? ''));
        if (!phoneNumberValid($v)) $err = $lbl . ' geçersiz. Ülke koduyla yazın, ör. +90 216 xxx xx xx.';
        $values[$k] = $v;
    }
    $values['hq_phone_show'] = ($_POST['hq_phone_show'] ?? '') === '1' ? '1' : '0';
    if ($values['hq_phone_show'] === '1' && $values['hq_phone'] === '') $err = 'Genel merkez telefonunu göstermek için numarasını yazın.';
    $values['footer_whatsapp'] = ($_POST['footer_whatsapp'] ?? '') === '1' ? '1' : '0';
    // E-mail (SMTP) for the landing page registration notifications. The password is only replaced when a new one is typed.
    foreach (['smtp_host' => 190, 'smtp_user' => 190, 'mail_from' => 190, 'mail_from_name' => 120, 'mail_cc_all' => 1000] as $k => $max) {
        $values[$k] = mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
    }
    $port = trim((string)($_POST['smtp_port'] ?? ''));
    if ($port !== '' && !preg_match('/^\d{2,5}$/', $port)) $err = 'SMTP portu bir sayı olmalı (genellikle 587 veya 465).';
    $values['smtp_port'] = $port;
    $values['smtp_secure'] = in_array($_POST['smtp_secure'] ?? '', ['tls', 'ssl', 'none'], true) ? $_POST['smtp_secure'] : 'tls';
    $newPass = (string)($_POST['smtp_pass'] ?? '');
    if ($newPass !== '') $values['smtp_pass'] = $newPass;
    if (isset($_POST['smtp_pass_clear'])) $values['smtp_pass'] = '';
    if ($values['mail_from'] !== '' && !filter_var($values['mail_from'], FILTER_VALIDATE_EMAIL)) $err = 'Gönderen adresi geçerli bir e-posta olmalı.';
    foreach (preg_split('/[\s,;]+/', $values['mail_cc_all'], -1, PREG_SPLIT_NO_EMPTY) as $a) {
        if (!filter_var($a, FILTER_VALIDATE_EMAIL)) { $err = 'Her kayıtta CC: "' . $a . '" geçerli bir e-posta adresi değil.'; break; }
    }
    $testTo = trim((string)($_POST['mail_test_to'] ?? ''));
    if (isset($_POST['mail_test']) && !filter_var($testTo, FILTER_VALIDATE_EMAIL)) $err = 'Test e-postası için geçerli bir alıcı adresi yazın.';
    if ($err === '') {
        $st = $db->prepare("INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)");
        foreach ($values as $k => $v) $st->execute([$k, $v]);
        if (isset($_POST['mail_test'])) {
            $GLOBALS['__site_settings_reload'] = true;
            $testErr = sendMailTestNow($testTo);
            $_SESSION['mail_test_result'] = $testErr === '' ? 'ok:' . $testTo : 'err:' . $testErr;
            header('Location: settings.php?msg=mailtest#mail');
            exit;
        }
        header('Location: settings.php?msg=saved');
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $err !== '' && $waErr === '') {
    $cur = $_POST;
} else {
    $cur = [];
    if ($ready) foreach (array_merge(array_keys($fields), ['ga4_id', 'consent_mode', 'stat_served', 'acb_hospitals', 'acb_years', 'acb_map_btn', 'hq_whatsapp', 'hq_phone', 'hq_phone_show', 'footer_whatsapp', 'measure_method', 'gtm_id', 'meta_pixel_id',
        'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'mail_from', 'mail_from_name', 'mail_cc_all']) as $k) $cur[$k] = siteSetting($k);
}
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

/** Sends the Ayarlar test mail with the settings just saved. Returns '' on success, else the error. */
function sendMailTestNow(string $to): string {
    return sendSiteMail([$to], [], 'Acıbadem World: test e-postası', mailLayout('acibadem.world', 'Test e-postası', 'Bu e-posta Ayarlar → E-posta gönderimi bölümünden gönderildi. Geldiyse özel landing kayıt bildirimleri de bu ayarlarla gönderilir.', [['Sunucu', mailSetting('smtp_host')], ['Gönderen', mailSetting('mail_from') ?: mailSetting('smtp_user')], ['Zaman', date('d.m.Y H:i')]]), 'Test e-postası. Ayarlar doğru.');
}
$nav = ['index.php' => 'Dashboard', 'offices.php' => 'Ofisler', 'teams.php' => 'Ekipler', 'events.php' => 'Etkinlikler', 'event_requests.php' => 'Talepler', 'event_registrations.php' => 'Kayıtlar', 'settings.php' => 'Ayarlar', 'admins.php' => 'Yöneticiler', '../apply_update.php' => 'Güncellemeler'];
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ayarlar - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <aside class="w-64 shrink-0 bg-gray-900 text-white md:sticky md:top-0 md:h-screen flex-col hidden md:flex">
        <div class="h-16 shrink-0 flex items-center px-6 border-b border-gray-800 font-bold text-lg">Acıbadem Admin</div>
        <nav class="flex-1 min-h-0 overflow-y-auto px-4 py-6 space-y-2">
            <?php foreach (admin_with_faq($nav) as $href => $label): ?>
            <a href="<?= $href ?>" class="block px-4 py-2 rounded-md <?= $href === 'settings.php' ? 'bg-gray-800 text-white' : 'text-gray-300 hover:bg-gray-800 hover:text-white' ?>"><?= $label ?></a>
            <?php endforeach; ?>
            <a href="../" target="_blank" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Siteyi gör ↗</a>
        </nav>
    </aside>

    <main class="flex-1 flex flex-col min-w-0">
        <header class="h-16 bg-white shadow-sm flex items-center px-4 md:px-8">
            <h2 class="text-xl font-semibold text-gray-800">Ayarlar</h2>
        </header>
        <nav class="md:hidden bg-gray-900 text-sm flex overflow-x-auto">
            <?php foreach (admin_with_faq($nav) as $href => $label): ?>
            <a href="<?= $href ?>" class="px-4 py-3 whitespace-nowrap <?= $href === 'settings.php' ? 'text-white bg-gray-800' : 'text-gray-300' ?>"><?= $label ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="p-4 md:p-8 max-w-4xl w-full space-y-6">
            <?php if (!$ready): ?>
                <div class="bg-amber-50 border border-amber-200 text-amber-800 px-4 py-4 rounded-lg">
                    <p class="font-semibold">Bu ekran için veritabanı yaması gerekiyor.</p>
                    <p class="mt-1 text-sm"><code>patch_20261010_site_settings.sql</code> bir ayar tablosu ekler, mevcut verilere dokunmaz.</p>
                    <a href="../apply_update.php" class="inline-block mt-3 bg-amber-600 hover:bg-amber-700 text-white px-4 py-2 rounded-md text-sm font-medium">Yamayı uygula</a>
                </div>
            <?php else: ?>
                <?php if (in_array($_GET['msg'] ?? '', ['saved', 'wa_saved'], true)): ?>
                    <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg">Kaydedildi. Değişiklik sitede hemen geçerli olur.</div>
                <?php endif; ?>

                <?= office_wa_card($db, 'settings', $waErr, $waPosted) ?>

                <?php if ($err): ?>
                    <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg"><?= $h($err) ?></div>
                <?php endif; ?>
                <?php $mt = ($_GET['msg'] ?? '') === 'mailtest' ? (string)($_SESSION['mail_test_result'] ?? '') : ''; unset($_SESSION['mail_test_result']); ?>
                <?php if ($mt !== ''): ?>
                    <div class="<?= strpos($mt, 'ok:') === 0 ? 'bg-green-50 border-green-200 text-green-700' : 'bg-red-50 border-red-200 text-red-700' ?> border px-4 py-3 rounded-lg">Ayarlar kaydedildi. <?= strpos($mt, 'ok:') === 0 ? 'Test e-postası gönderildi: ' . $h(substr($mt, 3)) . ' (gelen kutusunu ve spam klasörünü kontrol edin).' : 'Test e-postası gönderilemedi: ' . $h(substr($mt, 4)) ?></div>
                <?php endif; ?>

                <form method="POST" class="space-y-6">
                    <?= csrf_field() ?>

                    <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6">
                        <h3 class="font-semibold text-gray-900">Genel merkez iletişim numaraları</h3>
                        <p class="text-sm text-gray-600 mt-1">Numaralar kodda yazılı değildir, yalnızca buradan gelir. Boş bırakılan numaranın düğmesi sitede hiçbir yerde görünmez; diğer düğmeler boşluk bırakmadan yerleşir. Ülke koduyla, sitede görünmesini istediğiniz biçimde yazın (ör. <code>+90 5xx xxx xx xx</code>).</p>
                        <div class="mt-4 grid gap-5 sm:grid-cols-2">
                            <div>
                                <label for="hq_whatsapp" class="block text-sm font-medium text-gray-800">Genel merkez WhatsApp numarası</label>
                                <input type="text" id="hq_whatsapp" name="hq_whatsapp" value="<?= $h($cur['hq_whatsapp'] ?? '') ?>" placeholder="+90 5xx xxx xx xx" maxlength="30" inputmode="tel" dir="ltr"
                                       class="mt-1 w-full border border-gray-300 rounded-md px-3 py-2 text-sm font-mono">
                                <p class="text-xs text-gray-500 mt-1">Üst menü (mobil), en yakın ofis aramasındaki genel merkez kartı, ofisi olmayan ülke kartı, genel merkeze bağlı etkinlikler, etkinlik talep formu ve (aşağıdaki anahtar açıksa) alt bilgi.</p>
                            </div>
                            <div>
                                <label for="hq_phone" class="block text-sm font-medium text-gray-800">Genel merkez telefon numarası</label>
                                <input type="text" id="hq_phone" name="hq_phone" value="<?= $h($cur['hq_phone'] ?? '') ?>" placeholder="+90 216 xxx xx xx" maxlength="30" inputmode="tel" dir="ltr"
                                       class="mt-1 w-full border border-gray-300 rounded-md px-3 py-2 text-sm font-mono">
                                <label class="mt-2 flex gap-3 items-start text-sm text-gray-800">
                                    <input type="checkbox" name="hq_phone_show" value="1" class="mt-0.5 h-4 w-4" <?= ($cur['hq_phone_show'] ?? '') === '1' ? 'checked' : '' ?>>
                                    <span><strong>Telefonu sitede göster</strong></span>
                                </label>
                                <p class="text-xs text-gray-500 mt-1">Kapalıyken (varsayılan) numara kayıtlı kalır ama sitede görünmez: en yakın ofis aramasındaki genel merkez kartı, alt bilgi, mobil menü, genel merkeze bağlı etkinlikler ve arama motorlarına verilen bilgi (yapılandırılmış veri, llms.txt). Şu an sitede: <?= hqPhone() !== '' ? '<span class="font-semibold text-green-700">görünüyor</span>' : '<span class="font-semibold text-gray-700">gizli</span>' ?></p>
                            </div>
                        </div>
                    </section>

                    <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6">
                        <h3 class="font-semibold text-gray-900">Alt bilgi (footer) WhatsApp</h3>
                        <p class="text-sm text-gray-600 mt-1">Kapalıyken sayfaların en altındaki alt bilgide merkez WhatsApp düğmesi ve WhatsApp numarası satırı görünmez; Ara düğmesi ve diğer iletişim satırları boşluk bırakmadan yerleşir. Üst menü, genel merkez kartı ve etkinlik talep formundaki merkez WhatsApp bu ayardan etkilenmez. Numara yukarıdaki "Genel merkez WhatsApp numarası" alanından gelir; alan boşsa anahtar açık olsa da görünmez.</p>
                        <label class="mt-3 flex gap-3 items-start text-sm text-gray-800">
                            <input type="checkbox" name="footer_whatsapp" value="1" class="mt-0.5 h-4 w-4" <?= ($cur['footer_whatsapp'] ?? '') === '1' ? 'checked' : '' ?>>
                            <span><strong>Alt bilgide merkez WhatsApp'ı göster</strong></span>
                        </label>
                        <p class="mt-2 text-xs text-gray-500">Şu an sitede: <?= ($cur['footer_whatsapp'] ?? '') === '1' ? '<span class="font-semibold text-green-700">açık</span>' : '<span class="font-semibold text-gray-700">kapalı</span>' ?></p>
                    </section>

                    <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6">
                        <h3 class="font-semibold text-gray-900">Ölçüm: Google Analytics (GA4), Google Tag Manager, Meta Pixel</h3>
                        <p class="text-sm text-gray-600 mt-1">Site, her sayfada ve her tıklamada (WhatsApp, telefon, e-posta, yol tarifi, form…) ne olduğunu sabit adlarla kendisi bildirir. Burada bu bilgilerin hangi yolla ölçüleceğini seçersiniz. Aynı anda yalnızca biri yüklenir, bu yüzden ziyaretler iki kez sayılmaz.</p>
                        <?php $mm = $cur['measure_method'] ?? ''; $mm = in_array($mm, ['ga4', 'gtm', 'off'], true) ? $mm : 'ga4'; ?>
                        <div class="mt-4 space-y-4 text-sm text-gray-800">
                            <label class="flex gap-3 items-start"><input type="radio" name="measure_method" value="ga4" class="mt-1" <?= $mm === 'ga4' ? 'checked' : '' ?>>
                                <span><strong>Doğrudan GA4</strong> (varsayılan): GA4 kodu sitede doğrudan yüklenir, tıklamalar da GA4'e doğrudan gider.</span></label>
                            <div class="ms-7">
                                <label for="ga4_id" class="block text-xs font-medium text-gray-700">GA4 ölçüm kimliği</label>
                                <input type="text" id="ga4_id" name="ga4_id" value="<?= $h($cur['ga4_id'] ?? '') ?>" placeholder="G-XXXXXXXXXX" maxlength="30"
                                       class="mt-1 w-full sm:w-72 border border-gray-300 rounded-md px-3 py-2 text-sm font-mono">
                                <p class="text-xs text-gray-500 mt-1">Boş bırakırsanız mevcut kimlik (<code><?= $h(ga4Id() ?: 'yok') ?></code>) kullanılır. Ölçümü tamamen kapatmak için <code>kapat</code> yazın. Google Tag Manager kullanırken bu kimlik GTM'in içinde tanımlanır.</p>
                            </div>
                            <label class="flex gap-3 items-start"><input type="radio" name="measure_method" value="gtm" class="mt-1" <?= $mm === 'gtm' ? 'checked' : '' ?>>
                                <span><strong>Google Tag Manager:</strong> Sitede yalnızca GTM yüklenir; GA4 ve diğer etiketler GTM'in içinden yönetilir. Doğrudan GA4 kodu otomatik olarak kapanır.</span></label>
                            <div class="ms-7">
                                <label for="gtm_id" class="block text-xs font-medium text-gray-700">GTM kapsayıcı kimliği</label>
                                <input type="text" id="gtm_id" name="gtm_id" value="<?= $h($cur['gtm_id'] ?? '') ?>" placeholder="GTM-XXXXXXX" maxlength="5000"
                                       class="mt-1 w-full sm:w-72 border border-gray-300 rounded-md px-3 py-2 text-sm font-mono">
                                <p class="text-xs text-gray-500 mt-1">Yalnızca kimliği yazın. GTM'in verdiği uzun kodu yapıştırırsanız kimlik kendiliğinden ayıklanır; kodu aşağıdaki özel kod alanlarına <strong>koymayın</strong>. Kimliği kaydedip yöntemi henüz değiştirmeden GTM'in "Önizleme" düğmesiyle canlı sitede deneme yapabilirsiniz.</p>
                            </div>
                            <label class="flex gap-3 items-start"><input type="radio" name="measure_method" value="off" class="mt-1" <?= $mm === 'off' ? 'checked' : '' ?>>
                                <span><strong>Kapalı:</strong> Hiçbir ölçüm kodu yüklenmez.</span></label>
                            <div class="pt-2 border-t border-gray-200">
                                <label for="meta_pixel_id" class="block text-sm font-medium text-gray-800">Meta Pixel kimliği</label>
                                <input type="text" id="meta_pixel_id" name="meta_pixel_id" value="<?= $h($cur['meta_pixel_id'] ?? '') ?>" placeholder="1234567890123456" maxlength="5000"
                                       class="mt-1 w-full sm:w-72 border border-gray-300 rounded-md px-3 py-2 text-sm font-mono">
                                <p class="text-xs text-gray-500 mt-1">Boşken Pixel yüklenmez. Doluyken: Doğrudan GA4 modunda site Pixel'i kendisi yükler; Google Tag Manager modunda kimlik GTM'e iletilir ve GTM'deki Meta etiketi kullanır. Her iki durumda da onay şeridi gösterilen ziyaretçide Pixel ancak "Kabul et"ten sonra çalışır. WhatsApp, telefon, e-posta ve yol tarifi tıklamaları Meta'ya "Contact", etkinlik talebi ve konsültasyon tıklaması "Lead" olarak gider.</p>
                            </div>
                        </div>
                        <?php
                        $gaSrc = ga4IdSource();
                        $gaSrcText = ['admin' => 'bu sayfadaki alan', 'config' => 'sunucudaki config.php (GA4_ID)', 'default' => 'yerleşik varsayılan', 'off' => 'ölçüm kapalı'][$gaSrc];
                        $cc = cfCountry();
                        $mode = measureMode();
                        $modeText = ['ga4' => 'Doğrudan GA4 (' . (ga4Id() ?: '-') . ')', 'gtm' => 'Google Tag Manager (' . gtmId() . ')', 'off' => 'kapalı'][$mode];
                        $warnings = customCodeMeasureWarnings();
                        if (measureMethodSetting() === 'gtm' && $mode !== 'gtm') $warnings[] = 'Google Tag Manager seçili ama geçerli GTM kimliği yok: site doğrudan GA4 ile ölçmeye devam ediyor.';
                        ?>
                        <div class="mt-4 rounded-md border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700 space-y-1.5">
                            <p class="font-medium text-gray-900">Ölçüm durumu</p>
                            <p>Sitede şu an kullanılan yöntem: <strong><?= $h($modeText) ?></strong></p>
                            <p>GA4 kimliğinin kaynağı: <?= $h($gaSrcText) ?></p>
                            <p>Meta Pixel: <?= metaPixelId() !== '' ? '<code class="font-mono">' . $h(metaPixelId()) . '</code>' . ($mode === 'gtm' ? ' (GTM içindeki Meta etiketi kullanır)' : ($mode === 'ga4' ? ' (site yükler)' : ' (ölçüm kapalı olduğu için yüklenmez)')) : 'yok' ?></p>
                            <p>Cloudflare ülke bilgisi (sizin bu isteğiniz): <?php if ($cc !== ''): ?><code><?= $h($cc) ?></code><?php else: ?><strong class="text-red-700">gelmiyor</strong>. Bu durumda tüm ziyaretçiler "ülkesi bilinmeyen" sayılır, çerez şeridi herkese çıkar ve Temel modda onay vermeyen hiçbir ziyaretçi ölçülmez. Cloudflare'de "IP Geolocation" ayarını açın.<?php endif; ?></p>
                            <p>Çerez onayı modu: <?= ($cur['consent_mode'] ?? '') === 'advanced' ? 'Gelişmiş' : 'Temel' ?></p>
                            <?php $cs = consentStats(30); $csAll = $cs['yes'] + $cs['no']; ?>
                            <p>Çerez şeridi tercihleri (son 30 gün):
                                <?php if (!$cs['ready']): ?>
                                    <span class="text-gray-600">sayım için <em>Güncellemeler</em> menüsünden <code>patch_20261201_consent_stats.sql</code> güncellemesini uygulayın.</span>
                                <?php elseif ($csAll === 0): ?>
                                    <span class="text-gray-600">henüz tercih yok.</span>
                                <?php else: ?>
                                    <strong>Kabul <?= $cs['yes'] ?></strong> · <strong>Ret <?= $cs['no'] ?></strong> (ret oranı %<?= round($cs['no'] * 100 / $csAll) ?>)
                                    <span class="text-gray-600">· <?= $h(implode(', ', array_map(fn($k, $v) => ($k === '--' ? 'ülkesi bilinmeyen' : $k) . ' ' . ($v['yes'] ?? 0) . '/' . ($v['no'] ?? 0), array_keys(array_slice($cs['countries'], 0, 6, true)), array_slice($cs['countries'], 0, 6, true)))) ?> (kabul/ret)</span>
                                <?php endif; ?>
                            </p>
                            <p class="text-gray-600">Şeritte "Reddet" diyen ziyaretçiler Google Analytics'te hiç görünmez (yasal zorunluluk); yukarıdaki sayı bu görünmeyen kısmın büyüklüğünü gösterir. Şeridi hiç yanıtlamayanlar da GA4'te görünmez ve burada sayılmaz. Yalnızca günlük, ülke bazında toplam tutulur; ziyaretçiye ait bilgi saklanmaz.</p>
                            <p class="text-gray-600">Yönetici olarak giriş yapmış tarayıcıda ölçüm kodu yüklenmez, kendi ziyaretleriniz ölçülmez (GTM önizlemesi hariç). Ölçümü denemek için siteyi gizli pencerede açın ve GA4'te <em>Raporlar &gt; Gerçek zamanlı</em> ekranına bakın. Sayfa kaynağında <code>olcum:</code> ile başlayan not, o sayfada neyin yüklendiğini ya da neden yüklenmediğini söyler.</p>
                        </div>
                        <?php if ($warnings): ?>
                        <div class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 space-y-1.5">
                            <p class="font-medium">Dikkat: ölçüm iki kez yüklenebilir veya beklenenden farklı çalışıyor</p>
                            <?php foreach ($warnings as $w): ?><p>• <?= $h($w) ?></p><?php endforeach; ?>
                            <p class="text-xs">Özel kod alanlarındaki GA4/GTM/Meta kodları yukarıdaki seçimden bağımsız yüklenir. Ölçüm kodunu yalnızca bu bölümdeki alanlara girin, özel kod alanından silin.</p>
                        </div>
                        <?php endif; ?>
                    </section>

                    <section id="mail" class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6">
                        <h3 class="font-semibold text-gray-900">E-posta gönderimi (özel landing kayıt bildirimleri)</h3>
                        <p class="text-sm text-gray-600 mt-1">Özel landing sayfalarındaki formdan kayıt geldiğinde etkinliğe girilen alıcılara e-posta gider. Bunun için bir e-posta hesabının SMTP bilgileri gerekir (Hostinger e-posta, kurumsal e-posta vb.). Ayar yokken kayıtlar yine saklanır, yalnız e-posta gitmez.</p>
                        <?php $src = fn($k) => mailSettingSource($k) === 'config' ? '<span class="text-xs text-blue-700"> (config.php\'deki değer geçerli)</span>' : ''; ?>
                        <div class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                            <label class="block"><span class="text-xs font-medium text-gray-700">SMTP sunucusu<?= $src('smtp_host') ?></span>
                                <input type="text" name="smtp_host" value="<?= $h($cur['smtp_host'] ?? '') ?>" placeholder="smtp.hostinger.com" class="mt-1 w-full border border-gray-300 rounded-md px-3 py-2 font-mono" dir="ltr"></label>
                            <div class="grid grid-cols-2 gap-3">
                                <label class="block"><span class="text-xs font-medium text-gray-700">Port<?= $src('smtp_port') ?></span>
                                    <input type="text" name="smtp_port" value="<?= $h($cur['smtp_port'] ?? '') ?>" placeholder="587" class="mt-1 w-full border border-gray-300 rounded-md px-3 py-2 font-mono" dir="ltr"></label>
                                <label class="block"><span class="text-xs font-medium text-gray-700">Güvenlik</span>
                                    <select name="smtp_secure" class="mt-1 w-full border border-gray-300 rounded-md px-2 py-2">
                                        <?php $sec = $cur['smtp_secure'] ?? 'tls'; foreach (['tls' => 'TLS (587)', 'ssl' => 'SSL (465)', 'none' => 'Yok'] as $k => $l): ?><option value="<?= $k ?>" <?= $sec === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
                                    </select></label>
                            </div>
                            <label class="block"><span class="text-xs font-medium text-gray-700">Kullanıcı (e-posta hesabı)<?= $src('smtp_user') ?></span>
                                <input type="text" name="smtp_user" value="<?= $h($cur['smtp_user'] ?? '') ?>" placeholder="noreply@acibadem.world" autocomplete="off" class="mt-1 w-full border border-gray-300 rounded-md px-3 py-2 font-mono" dir="ltr"></label>
                            <label class="block"><span class="text-xs font-medium text-gray-700">Şifre<?= $src('smtp_pass') ?></span>
                                <input type="password" name="smtp_pass" value="" placeholder="<?= mailSetting('smtp_pass') !== '' ? '•••••••• (kayıtlı, değiştirmek için yazın)' : 'Şifre' ?>" autocomplete="new-password" class="mt-1 w-full border border-gray-300 rounded-md px-3 py-2" dir="ltr">
                                <?php if (siteSetting('smtp_pass') !== ''): ?><span class="mt-1 inline-flex items-center gap-1 text-xs text-gray-600"><input type="checkbox" name="smtp_pass_clear" value="1"> Kayıtlı şifreyi sil</span><?php endif; ?></label>
                            <label class="block"><span class="text-xs font-medium text-gray-700">Gönderen adresi <span class="font-normal text-gray-500">(boşsa kullanıcı)</span><?= $src('mail_from') ?></span>
                                <input type="email" name="mail_from" value="<?= $h($cur['mail_from'] ?? '') ?>" class="mt-1 w-full border border-gray-300 rounded-md px-3 py-2 font-mono" dir="ltr"></label>
                            <label class="block"><span class="text-xs font-medium text-gray-700">Gönderen adı<?= $src('mail_from_name') ?></span>
                                <input type="text" name="mail_from_name" value="<?= $h($cur['mail_from_name'] ?? '') ?>" placeholder="Acıbadem International" class="mt-1 w-full border border-gray-300 rounded-md px-3 py-2"></label>
                            <label class="block sm:col-span-2"><span class="text-xs font-medium text-gray-700">Her kayıtta CC <span class="font-normal text-gray-500">(tüm etkinliklerde bilgiye girecek adresler; virgülle ayırın)</span><?= $src('mail_cc_all') ?></span>
                                <input type="text" name="mail_cc_all" value="<?= $h($cur['mail_cc_all'] ?? '') ?>" class="mt-1 w-full border border-gray-300 rounded-md px-3 py-2 font-mono" dir="ltr"></label>
                        </div>
                        <p class="text-xs text-gray-500 mt-2">Şifre veritabanında saklanır ve bu ekranda bir daha gösterilmez. İsterseniz sunucudaki config.php'ye <code>define('SMTP_PASS', '...');</code> yazabilirsiniz; o zaman buradaki değerin yerine o kullanılır (diğer alanlar için SMTP_HOST, SMTP_USER, MAIL_FROM, MAIL_CC_ALL).</p>
                        <div class="mt-4 flex flex-wrap items-end gap-3 rounded-md border border-gray-200 bg-gray-50 p-3">
                            <label class="block text-sm"><span class="text-xs font-medium text-gray-700">Test alıcısı</span>
                                <input type="email" name="mail_test_to" value="" placeholder="adiniz@ornek.com" class="mt-1 w-64 max-w-full border border-gray-300 rounded-md px-3 py-2" dir="ltr"></label>
                            <button type="submit" name="mail_test" value="1" class="bg-white border border-gray-300 hover:bg-gray-100 text-gray-800 px-4 py-2 rounded-md text-sm font-medium">Kaydet ve test e-postası gönder</button>
                            <span class="text-xs text-gray-600">Durum: <?= mailConfigured() ? '<b class="text-green-700">ayarlı</b>' : '<b class="text-gray-700">ayarlı değil</b>' ?></span>
                        </div>
                    </section>

                    <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6">
                        <h3 class="font-semibold text-gray-900">Çerez onayı modu (Google Consent Mode v2)</h3>
                        <p class="text-sm text-gray-600 mt-1">Onay şeridi AB/AEA, Birleşik Krallık, İsviçre, Rusya ve ülkesi bilinmeyen ziyaretçilere çıkar. Her iki modda da Google'a gerekli onay sinyalleri (analytics_storage, ad_storage, ad_user_data, ad_personalization) gönderilir: onaydan önce "denied", "Kabul et"ten sonra "granted".</p>
                        <div class="mt-3 space-y-3 text-sm text-gray-800">
                            <label class="flex gap-3 items-start"><input type="radio" name="consent_mode" value="basic" class="mt-1" <?= ($cur['consent_mode'] ?? '') !== 'advanced' ? 'checked' : '' ?>>
                                <span><strong>Temel (önerilen başlangıç):</strong> GA4 ve aşağıdaki özel kodlar onay verilmeden hiç yüklenmez. En güvenli seçenek, onaysız ziyaretçi ölçülmez.</span></label>
                            <label class="flex gap-3 items-start"><input type="radio" name="consent_mode" value="advanced" class="mt-1" <?= ($cur['consent_mode'] ?? '') === 'advanced' ? 'checked' : '' ?>>
                                <span><strong>Gelişmiş:</strong> GA4/GTM ve özel kodlar her zaman yüklenir, ama Google etiketleri onay verilene kadar çerez kullanmadan (denied) çalışır; Meta Pixel ise onaya kadar bekletilir. Google Tag Manager ile önerilen moddur. <em>Dikkat: bu modda özel alanlara Google dışı araçlar (Meta Pixel, sohbet vb.) koymayın, onaysız çalışırlar. Onları GTM içinde onay koşuluna bağlayın.</em></span></label>
                        </div>
                    </section>

                    <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6">
                        <h3 class="font-semibold text-gray-900">Ana sayfa istatistiği: hizmet verilen ülke</h3>
                        <p class="text-sm text-gray-600 mt-1">Ofis ve ülke sayıları veritabanından otomatik hesaplanır. Hastalara hizmet verilen ülke sayısı veritabanında olmadığı için buradan girilir (ör. <code>90+</code> veya <code>92</code>). Boşsa 90+ gösterilir.</p>
                        <input type="text" name="stat_served" value="<?= $h($cur['stat_served'] ?? '') ?>" placeholder="90+" maxlength="6"
                               class="mt-3 w-full sm:w-40 border border-gray-300 rounded-md px-3 py-2 text-sm">
                    </section>

                    <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6">
                        <h3 class="font-semibold text-gray-900">Ana sayfa: Acıbadem tanıtım bölümü</h3>
                        <p class="text-sm text-gray-600 mt-1">Fotoğrafın üzerindeki rakam şeridi. Ofis ve ülke sayıları veritabanından, hizmet verilen ülke yukarıdaki alandan gelir. Hastane sayısı ve yıllık deneyim buradan girilir (ör. <code>20</code> veya <code>20+</code>); boş bırakılan kutu sitede görünmez.</p>
                        <div class="mt-3 flex flex-wrap gap-4">
                            <label class="text-sm text-gray-700">Hastane sayısı<input type="text" name="acb_hospitals" value="<?= $h($cur['acb_hospitals'] ?? '') ?>" maxlength="6" class="mt-1 block w-32 border border-gray-300 rounded-md px-3 py-2 text-sm"></label>
                            <label class="text-sm text-gray-700">Yıllık deneyim<input type="text" name="acb_years" value="<?= $h($cur['acb_years'] ?? '') ?>" maxlength="6" class="mt-1 block w-32 border border-gray-300 rounded-md px-3 py-2 text-sm"></label>
                        </div>
                        <label class="mt-4 flex gap-3 items-start text-sm text-gray-800"><input type="checkbox" name="acb_map_btn" value="1" class="mt-0.5 h-4 w-4" <?= ($cur['acb_map_btn'] ?? '') === '1' ? 'checked' : '' ?>>
                            <span><strong>"Dünya haritasında gör" butonunu göster</strong> (bölümün altında, /map sayfasına gider). Varsayılan: gizli.</span></label>
                    </section>

                    <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6 space-y-6">
                        <div>
                            <h3 class="font-semibold text-gray-900">Özel kod alanları</h3>
                            <p class="text-sm text-gray-600 mt-1">Buraya yapıştırdığınız kod sitenin tüm sayfalarında olduğu gibi (değiştirilmeden) yayınlanır. Yalnızca güvendiğiniz kaynaklardan gelen kodu ekleyin. Yönetici olarak giriş yapmışken siteyi gezdiğinizde bu kodlar çalışmaz, böylece kendi ziyaretleriniz ölçüme karışmaz. Onay şeridi gösterilen ziyaretçilerde kodların ne zaman yüklendiği yukarıdaki çerez onayı moduna bağlıdır. Bir kod siteyi bozarsa alanı boşaltıp kaydetmeniz yeterlidir; bu ekran her zaman açılır.</p>
                        </div>
                        <?php foreach ($fields as $key => [$label, $hint]): ?>
                        <div>
                            <label for="<?= $key ?>" class="block text-sm font-medium text-gray-800"><?= $h($label) ?></label>
                            <p class="text-xs text-gray-500 mt-0.5"><?= $h($hint) ?></p>
                            <textarea id="<?= $key ?>" name="<?= $key ?>" rows="6" spellcheck="false" autocomplete="off"
                                      class="mt-2 w-full border border-gray-300 rounded-md px-3 py-2 text-xs font-mono leading-relaxed"
                                      placeholder="<!-- kodu buraya yapıştırın -->"><?= $h($cur[$key] ?? '') ?></textarea>
                        </div>
                        <?php endforeach; ?>
                    </section>

                    <div class="flex items-center gap-4">
                        <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded-md text-sm font-medium">Kaydet</button>
                        <a href="index.php" class="text-sm text-gray-500 hover:underline">İptal</a>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
