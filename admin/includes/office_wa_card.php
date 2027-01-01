<?php
/**
 * One-click switch for the office and event WhatsApp buttons (see officeWaMode() in includes/functions.php),
 * shown on the Dashboard and at the top of Ayarlar. Each button saves at once; the form posts to settings.php,
 * which comes back to the page given in "back".
 *
 * Needs the site_settings table (patch_20261010_site_settings.sql). $waCardBack: 'index' or 'settings'.
 */

/** Saves the mode posted by the card. Returns an error text, or '' when saved. */
function office_wa_card_save(PDO $db): string {
    $mode = (string)($_POST['wa_mode'] ?? '');
    if (!in_array($mode, ['off', 'own', 'shared'], true)) return 'Geçersiz seçim.';
    $shared = trim((string)($_POST['office_wa_shared'] ?? ''));
    if (!phoneNumberValid($shared)) return 'Ortak WhatsApp numarası geçersiz. Ülke koduyla yazın, ör. +90 5xx xxx xx xx.';
    if ($mode === 'shared' && $shared === '') return 'Düğmeleri tek numaraya yönlendirmek için önce ortak WhatsApp numarasını yazın.';
    $who = (string)($_SESSION['admin_username'] ?? '');
    $values = [
        'office_wa_mode'    => $mode,
        'office_wa_shared'  => $shared,
        'office_whatsapp'   => $mode === 'off' ? '0' : '1', // the old switch, kept in step (older code reads it)
        'office_wa_changed' => json_encode(['by' => $who, 'at' => (new DateTime('now', new DateTimeZone('Europe/Istanbul')))->format('d.m.Y H:i'), 'mode' => $mode], JSON_UNESCAPED_UNICODE),
    ];
    $st = $db->prepare("INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)");
    foreach ($values as $k => $v) $st->execute([$k, $v]);
    return '';
}

/** The card itself. $err/$posted: shown again after a failed save. */
function office_wa_card(PDO $db, string $back, string $err = '', ?array $posted = null): string {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $mode = officeWaMode();
    $shared = $posted !== null ? (string)($posted['office_wa_shared'] ?? '') : officeWaShared();
    $changed = json_decode(siteSetting('office_wa_changed'), true);

    $total = 0; $withOwn = null;
    try {
        $total = (int)$db->query("SELECT COUNT(*) FROM offices WHERE is_active = 1")->fetchColumn();
        if ($db->query("SHOW COLUMNS FROM offices LIKE 'whatsapp'")->fetchColumn()) {
            $withOwn = (int)$db->query("SELECT COUNT(*) FROM offices WHERE is_active = 1 AND whatsapp IS NOT NULL AND whatsapp <> ''")->fetchColumn();
        }
    } catch (\Throwable $e) {
    }

    $status = [
        'off'    => ['Gizli', 'bg-gray-100 text-gray-800 border-gray-300', 'Ofis sayfalarında, ana sayfadaki ofis kartında ve etkinlik sayfalarında WhatsApp düğmesi görünmüyor.'],
        'own'    => ['Her ofis kendi numarasında', 'bg-green-50 text-green-800 border-green-200', 'Düğmeler her ofisin kendi WhatsApp numarasına gidiyor' . ($withOwn !== null ? ' (' . $total . ' ofisten ' . $withOwn . ' tanesinde numara var; numarası olmayan ofiste düğme görünmüyor).' : '.')],
        'shared' => ['Tümü tek numaraya yönlendiriliyor', 'bg-amber-50 text-amber-900 border-amber-300', 'Bütün ofis ve etkinlik WhatsApp düğmeleri ' . officeWaShared() . ' numarasına gidiyor (numarası olmayan ofisler dahil, ' . $total . ' ofis). Ofislerin kendi numaraları silinmedi.'],
    ][$mode];

    $btn = function (string $value, string $label, string $cls) use ($mode, $h) {
        $current = $value === $mode && $value !== 'shared';
        return '<button type="submit" name="wa_mode" value="' . $value . '"' . ($current ? ' disabled' : '')
            . ' class="px-4 py-2 rounded-md text-sm font-medium ' . ($current ? 'bg-gray-100 text-gray-400 cursor-default' : $cls) . '">'
            . $h($label) . ($current ? ' (şu an)' : '') . '</button>';
    };

    ob_start(); ?>
    <section id="office-wa" class="bg-white border border-gray-200 rounded-lg shadow-sm p-5 md:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h3 class="font-semibold text-gray-900">Ofis ve etkinlik WhatsApp düğmeleri</h3>
            <span class="inline-block px-3 py-1 rounded-full border text-xs font-semibold <?= $status[1] ?>"><?= $h($status[0]) ?></span>
        </div>
        <p class="text-sm text-gray-600 mt-2"><?= $h($status[2]) ?></p>
        <?php if (is_array($changed) && !empty($changed['at'])): ?>
        <p class="text-xs text-gray-500 mt-1">Son değişiklik: <?= $h($changed['at']) ?> (TR saati)<?= !empty($changed['by']) ? ', ' . $h($changed['by']) : '' ?></p>
        <?php endif; ?>
        <?php if ($err): ?>
        <div class="mt-3 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm"><?= $h($err) ?></div>
        <?php endif; ?>
        <form method="POST" action="settings.php" class="mt-4">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="office_wa">
            <input type="hidden" name="back" value="<?= $h($back) ?>">
            <label for="office_wa_shared_<?= $h($back) ?>" class="block text-sm font-medium text-gray-800">Ortak WhatsApp numarası (kriz / yönlendirme)</label>
            <input type="text" id="office_wa_shared_<?= $h($back) ?>" name="office_wa_shared" value="<?= $h($shared) ?>" placeholder="+90 5xx xxx xx xx" maxlength="30" inputmode="tel" dir="ltr"
                   class="mt-1 w-full sm:w-72 border border-gray-300 rounded-md px-3 py-2 text-sm font-mono">
            <p class="text-xs text-gray-500 mt-1">Ülke koduyla yazın. Yalnızca "tek numaraya yönlendir" seçiliyken kullanılır; numara kayıtlı kalır, sonra tek tıkla yeniden açabilirsiniz.</p>
            <div class="mt-4 flex flex-wrap gap-2">
                <?= $btn('shared', $mode === 'shared' ? 'Numarayı güncelle' : 'Tümünü bu numaraya yönlendir', 'bg-amber-600 hover:bg-amber-700 text-white') ?>
                <?= $btn('own', 'Ofislerin kendi numaralarına dön', 'bg-green-600 hover:bg-green-700 text-white') ?>
                <?= $btn('off', 'Düğmeleri gizle', 'bg-white border border-gray-300 text-gray-800 hover:bg-gray-50') ?>
            </div>
        </form>
        <p class="text-xs text-gray-500 mt-3">Kaydedince sitede hemen geçerli olur. Genel merkez WhatsApp hattı (üst menü, genel merkez kartı, etkinlik talep formu) bu düğmelerden etkilenmez; onu Ayarlar'daki "Genel merkez iletişim" bölümü yönetir.</p>
    </section>
    <?php
    return (string)ob_get_clean();
}
