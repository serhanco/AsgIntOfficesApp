<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_admin_login();

// Logout logic
if (($_POST['action'] ?? '') === 'logout') { // POST only (CSRF-checked in auth.php)
    admin_logout();
    header('Location: login.php');
    exit;
}
if (is_contributor()) { // the dashboard is for admins
    header('Location: events.php');
    exit;
}


$db = getDb();
// Uploads found in the site folder (old place, or a restored hosting backup) move to the storage folder that deploys
// cannot delete; then once a day: delete uploaded files no record has used for 30+ days (see includes/upload_cleanup.php)
require_once __DIR__ . '/includes/upload_cleanup.php';
$movedUploads = migrate_legacy_uploads();
maybe_cleanup_unused_uploads($db);
$one = fn(string $sql) => (int)$db->query($sql)->fetchColumn();

$officeCount = $one("SELECT COUNT(*) FROM offices WHERE is_active = 1");
$countryCount = $one("SELECT COUNT(DISTINCT country) FROM offices WHERE is_active = 1");
$teamCount = $one("SELECT COUNT(*) FROM office_teams");
$hasWhatsapp = (bool)$db->query("SHOW COLUMNS FROM offices LIKE 'whatsapp'")->fetchColumn();

$ready = eventsReady();
$events = $ready ? sortEvents(getEvents(false, 'all')) : [];
$upcoming = array_values(array_filter($events, fn($e) => $e['status'] === 'upcoming'));
$drafts = array_values(array_filter($events, fn($e) => !$e['is_published']));

// Things that need attention
$todo = [];
if (!storage_is_safe()) $todo[] = ['Yüklenen görseller site klasörünün içinde saklanıyor; GitHub\'dan her yayında silinebilir. Site klasörünün yanında klasör açılamadı: config.php içinde STORAGE_DIR ayarlanmalı.', 'Ayarlar', 'settings.php', 'amber'];
if (!$ready) $todo[] = ['Etkinlik veritabanı yaması bekliyor', 'Yamayı uygula', '../apply_update.php', 'amber'];
// Database patches that were added to the project but not applied yet
$pendingPatches = [];
try {
    $applied = $db->query("SHOW TABLES LIKE 'schema_patches'")->fetchColumn() ? $db->query("SELECT filename FROM schema_patches")->fetchAll(PDO::FETCH_COLUMN) : [];
    $pendingPatches = array_values(array_diff(array_map('basename', glob(__DIR__ . '/../database/patch_*.sql') ?: []), $applied));
} catch (\Throwable $e) {
}
if ($pendingPatches) $todo[] = [count($pendingPatches) . ' veritabanı yaması bekliyor (' . implode(', ', array_map(fn($f) => preg_replace('/^patch_|\.sql$/', '', $f), $pendingPatches)) . ')', 'Güncellemeler', '../apply_update.php', 'amber'];
$reqReady = (bool)$db->query("SHOW TABLES LIKE 'event_requests'")->fetchColumn();
if ($reqReady) {
    $n = $one("SELECT COUNT(*) FROM event_requests WHERE status = 'new'");
    if ($n > 0) array_unshift($todo, [$n . ' etkinlik talebi yanıt bekliyor', 'Talepler', 'event_requests.php', 'blue']);
}
if (landingReady()) {
    $n = $one("SELECT COUNT(*) FROM event_registrations WHERE status = 'new'");
    if ($n > 0) array_unshift($todo, [$n . ' yeni etkinlik kaydı (landing formu)', 'Kayıtlar', 'event_registrations.php?status=new', 'blue']);
}
$settingsReady = (bool)$db->query("SHOW TABLES LIKE 'site_settings'")->fetchColumn();
if ($settingsReady && hqWhatsapp() === '') $todo[] = ['Genel merkez WhatsApp numarası girilmemiş: sitede merkez WhatsApp düğmeleri görünmüyor', 'Ayarlar', 'settings.php', 'amber'];
if ($hasWhatsapp && officeWaMode() === 'own') { // hidden or redirected to one number: empty office numbers are not a to-do
    $n = $one("SELECT COUNT(*) FROM offices WHERE is_active = 1 AND (whatsapp IS NULL OR whatsapp = '')");
    if ($n > 0) $todo[] = [$n . ' ofiste WhatsApp numarası boş (butonu görünmez)', 'Ofisler', 'offices.php', 'blue'];
}
$n = $one("SELECT COUNT(*) FROM offices WHERE is_active = 1 AND (email = '' OR phone = '')");
if ($n > 0) $todo[] = [$n . ' ofiste telefon veya e-posta eksik', 'Ofisler', 'offices.php', 'blue'];
if ($drafts) $todo[] = [count($drafts) . ' etkinlik yayında değil (taslak)', 'Etkinlikler', 'events.php', 'blue'];
$undated = count(array_filter($upcoming, fn($e) => !$e['start']));
if ($undated > 0) $todo[] = [$undated . ' etkinliğin tarihi yok', 'Etkinlikler', 'events.php', 'blue'];

$fmt = fn($d) => $d ? date('d.m.Y', strtotime($d)) : 'Tarih yok';
$nav = ['index.php' => 'Dashboard', 'offices.php' => 'Ofisler', 'teams.php' => 'Ekipler', 'events.php' => 'Etkinlikler', 'event_requests.php' => 'Talepler', 'event_registrations.php' => 'Kayıtlar', 'settings.php' => 'Ayarlar', 'admins.php' => 'Yöneticiler', '../apply_update.php' => 'Güncellemeler'];
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <aside class="w-64 shrink-0 bg-gray-900 text-white md:sticky md:top-0 md:h-screen flex-col hidden md:flex">
        <div class="h-16 shrink-0 flex items-center px-6 border-b border-gray-800 font-bold text-lg">Acıbadem Admin</div>
        <nav class="flex-1 min-h-0 overflow-y-auto px-4 py-6 space-y-2">
            <?php foreach (admin_with_faq($nav) as $href => $label): ?>
            <a href="<?= $href ?>" class="block px-4 py-2 rounded-md <?= $href === 'index.php' ? 'bg-gray-800 text-white' : 'text-gray-300 hover:bg-gray-800 hover:text-white' ?>"><?= $label ?></a>
            <?php endforeach; ?>
            <a href="../" target="_blank" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Siteyi gör ↗</a>
        </nav>
        <div class="p-4 shrink-0 border-t border-gray-800">
            <div class="text-sm text-gray-400 mb-2">Giriş yapan: <?= $h($_SESSION['admin_username']) ?></div>
            <form method="POST" action="index.php"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit" class="block w-full text-center px-4 py-2 border border-gray-600 rounded-md text-sm text-gray-300 hover:bg-gray-800 hover:text-white">Çıkış Yap</button></form>
        </div>
    </aside>

    <main class="flex-1 flex flex-col min-w-0">
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-4 md:px-8 gap-4">
            <h2 class="text-xl font-semibold text-gray-800">Dashboard</h2>
            <form method="POST" action="index.php" class="md:hidden"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit" class="text-sm text-gray-500 underline">Çıkış</button></form>
        </header>
        <!-- Mobile menu -->
        <nav class="md:hidden bg-gray-900 text-sm flex overflow-x-auto">
            <?php foreach (admin_with_faq($nav) as $href => $label): ?>
            <a href="<?= $href ?>" class="px-4 py-3 whitespace-nowrap <?= $href === 'index.php' ? 'text-white bg-gray-800' : 'text-gray-300' ?>"><?= $label ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="p-4 md:p-8 space-y-6 max-w-6xl w-full">
            <!-- Stats -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <a href="offices.php" class="bg-white border border-gray-200 rounded-lg p-5 shadow-sm hover:border-blue-300">
                    <div class="text-sm font-medium text-blue-600">Aktif ofis</div>
                    <div class="text-3xl font-bold text-gray-900 mt-1"><?= $officeCount ?></div>
                </a>
                <a href="offices.php" class="bg-white border border-gray-200 rounded-lg p-5 shadow-sm hover:border-blue-300">
                    <div class="text-sm font-medium text-sky-600">Ülke</div>
                    <div class="text-3xl font-bold text-gray-900 mt-1"><?= $countryCount ?></div>
                </a>
                <a href="events.php" class="bg-white border border-gray-200 rounded-lg p-5 shadow-sm hover:border-purple-300">
                    <div class="text-sm font-medium text-purple-600">Yaklaşan etkinlik</div>
                    <div class="text-3xl font-bold text-gray-900 mt-1"><?= $ready ? count($upcoming) : '–' ?></div>
                    <?php if ($ready): ?><div class="text-xs text-gray-500 mt-1">Toplam <?= count($events) ?></div><?php endif; ?>
                </a>
                <a href="teams.php" class="bg-white border border-gray-200 rounded-lg p-5 shadow-sm hover:border-green-300">
                    <div class="text-sm font-medium text-green-600">Ekip üyesi</div>
                    <div class="text-3xl font-bold text-gray-900 mt-1"><?= $teamCount ?></div>
                </a>
            </div>

            <?php if ($settingsReady):
                require_once __DIR__ . '/includes/office_wa_card.php';
                [$waErr, $waShared] = $_SESSION['wa_card_err'] ?? ['', null];
                unset($_SESSION['wa_card_err']);
                if (($_GET['msg'] ?? '') === 'wa_saved'): ?>
                <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg">WhatsApp düğmeleri kaydedildi. Değişiklik sitede hemen geçerli olur.</div>
                <?php endif; ?>
            <?= office_wa_card($db, 'index', $waErr, $waShared !== null ? ['office_wa_shared' => $waShared] : null) ?>
            <?php endif; ?>

            <!-- Quick actions -->
            <div class="flex flex-wrap gap-3">
                <a href="event_edit.php" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-md text-sm font-medium">+ Yeni etkinlik</a>
                <a href="office_edit.php" class="bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 px-4 py-2 rounded-md text-sm font-medium">+ Yeni ofis</a>
                <a href="../" target="_blank" class="bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 px-4 py-2 rounded-md text-sm font-medium">Siteyi gör ↗</a>
            </div>

            <div class="grid lg:grid-cols-2 gap-6">
                <!-- Attention -->
                <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5">
                    <h3 class="font-semibold text-gray-900 mb-3">Dikkat edilecekler</h3>
                    <?php if (!$todo): ?>
                        <p class="text-sm text-green-700 bg-green-50 border border-green-100 rounded-md px-3 py-2">Her şey yolunda, bekleyen bir iş yok.</p>
                    <?php else: ?>
                    <ul class="space-y-2">
                        <?php foreach ($todo as [$text, $label, $href, $tone]): ?>
                        <li class="flex items-center justify-between gap-3 text-sm rounded-md px-3 py-2 <?= $tone === 'amber' ? 'bg-amber-50 border border-amber-200 text-amber-900' : 'bg-gray-50 border border-gray-200 text-gray-700' ?>">
                            <span><?= $h($text) ?></span>
                            <a href="<?= $h($href) ?>" class="font-medium underline whitespace-nowrap"><?= $h($label) ?></a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </section>

                <!-- Upcoming events -->
                <section class="bg-white border border-gray-200 rounded-lg shadow-sm p-5">
                    <div class="flex items-center justify-between mb-3">
                        <h3 class="font-semibold text-gray-900">Yaklaşan etkinlikler</h3>
                        <a href="events.php" class="text-sm text-blue-600 hover:underline">Tümü</a>
                    </div>
                    <?php if (!$ready): ?>
                        <p class="text-sm text-gray-500">Etkinlik yapısı için veritabanı yaması gerekiyor.</p>
                    <?php elseif (!$upcoming): ?>
                        <p class="text-sm text-gray-500">Yaklaşan etkinlik yok. <a href="event_edit.php" class="text-blue-600 underline">Yeni etkinlik ekle</a></p>
                    <?php else: ?>
                    <ul class="divide-y divide-gray-100">
                        <?php foreach (array_slice($upcoming, 0, 5) as $ev): ?>
                        <li class="py-2 flex items-center justify-between gap-3 text-sm">
                            <div class="min-w-0">
                                <div class="font-medium text-gray-900 truncate"><?= $h($ev['title']) ?><?= $ev['is_published'] ? '' : ' <span class="text-xs text-amber-700">(taslak)</span>' ?></div>
                                <div class="text-xs text-gray-500"><?= $h($fmt($ev['start'])) ?> · <?= count($ev['locations']) ?> durak</div>
                            </div>
                            <span class="whitespace-nowrap">
                                <a href="event_edit.php?id=<?= (int)$ev['id'] ?>" class="text-indigo-600 hover:underline mr-3">Düzenle</a>
                                <a href="<?= $h($ev['url']) ?>" target="_blank" class="text-gray-500 hover:underline">Gör</a>
                            </span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </section>
            </div>

            <div class="text-sm text-gray-500 flex flex-wrap gap-x-6 gap-y-1">
                <a href="../apply_update.php" class="hover:underline">Veritabanı güncellemeleri</a>
            </div>
        </div>
    </main>
</body>
</html>
