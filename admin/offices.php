<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_login();

$db = getDb();

// Handle Delete Action
if (isset($_POST['action']) && $_POST['action'] === 'delete' && isset($_POST['id'])) {
    $id = (int)$_POST['id'];
    // Its address keeps working: QR codes and old links open the nearest-office finder
    $stmt = $db->prepare("SELECT slug FROM offices WHERE id = ?");
    $stmt->execute([$id]);
    $oldSlug = (string)$stmt->fetchColumn();
    if ($oldSlug !== '') seoRememberMove('/office/' . $oldSlug, '/nearest');
    $stmt = $db->prepare("DELETE FROM offices WHERE id = ?");
    $stmt->execute([$id]);
    if ($oldSlug !== '') indexNowPing(['/offices', '/office/' . $oldSlug]);
    header('Location: offices.php?msg=deleted');
    exit;
}

// Handle Toggle Active
if (isset($_POST['action']) && $_POST['action'] === 'toggle_active' && isset($_POST['id'])) {
    $id = (int)$_POST['id'];
    $stmt = $db->prepare("UPDATE offices SET is_active = NOT is_active WHERE id = ?");
    $stmt->execute([$id]);
    $stmt = $db->prepare("SELECT slug, country_code FROM offices WHERE id = ?");
    $stmt->execute([$id]);
    if ($row = $stmt->fetch()) indexNowOffice($row['slug'], $row['country_code']);
    header('Location: offices.php?msg=updated');
    exit;
}

// Fetch all offices
$stmt = $db->query("SELECT * FROM offices ORDER BY sort_order ASC, country ASC, name ASC");
$offices = $stmt->fetchAll();

$msg = $_GET['msg'] ?? '';
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ofis Yönetimi - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <!-- Sidebar -->
    <aside class="w-64 shrink-0 bg-gray-900 text-white md:sticky md:top-0 md:h-screen flex flex-col">
        <div class="h-16 shrink-0 flex items-center px-6 border-b border-gray-800 font-bold text-lg">
            Acıbadem Admin
        </div>
        <nav class="flex-1 min-h-0 overflow-y-auto px-4 py-6 space-y-2">
            <a href="index.php" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Dashboard</a>
            <a href="offices.php" class="block px-4 py-2 rounded-md bg-gray-800 text-white">Ofisler</a>
            <a href="teams.php" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Ekipler</a>
            <a href="events.php" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Etkinlikler</a>
            <a href="event_requests.php" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Talepler</a>
            <a href="settings.php" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Ayarlar</a>
            <a href="seo_check.php" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Arama kontrolü</a>
            <a href="admins.php" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Yöneticiler</a>
            <a href="../apply_update.php" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Güncellemeler</a>
            <a href="../" target="_blank" class="block px-4 py-2 rounded-md text-gray-300 hover:bg-gray-800 hover:text-white">Siteyi gör ↗</a>
        </nav>
        <div class="p-4 shrink-0 border-t border-gray-800">
            <div class="text-sm text-gray-400 mb-2">Giriş yapan: <?= htmlspecialchars($_SESSION['admin_username']) ?></div>
            <form method="POST" action="index.php"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit" class="block w-full text-center px-4 py-2 border border-gray-600 rounded-md text-sm text-gray-300 hover:bg-gray-800 hover:text-white">Çıkış Yap</button></form>
        </div>
    </aside>

    <!-- Main Content -->
    <main class="flex-1 flex flex-col">
        <!-- Top header -->
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-8">
            <h2 class="text-xl font-semibold text-gray-800">Ofis Yönetimi</h2>
            <div class="flex items-center gap-3">
                <a href="offices_export.php" class="inline-flex items-center gap-2 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 px-4 py-2 rounded-md text-sm font-medium" title="Tüm ofisleri ve özelliklerini Excel dosyası olarak indir">
                    <svg class="w-4 h-4 text-green-700" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v12m0 0l-4-4m4 4l4-4M4 20h16"/></svg>
                    Excel indir
                </a>
                <a href="office_edit.php" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-md text-sm font-medium">
                    + Yeni Ofis Ekle
                </a>
            </div>
        </header>

        <!-- Content Area -->
        <div class="p-8 flex-1 overflow-y-auto">
            
            <?php if ($msg === 'deleted'): ?>
                <div class="mb-4 bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg">Ofis başarıyla silindi.</div>
            <?php elseif ($msg === 'updated'): ?>
                <div class="mb-4 bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg">Güncelleme başarılı.</div>
            <?php elseif ($msg === 'export_failed'): ?>
                <div class="mb-4 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg">Excel dosyası oluşturulamadı. Lütfen tekrar deneyin.</div>
            <?php endif; ?>

            <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Durum</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Ülke / Şehir</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">İletişim</th>
                            <th scope="col" class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">İşlemler</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php foreach ($offices as $office): ?>
                        <tr>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <form method="POST" action="offices.php" class="inline">
                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="id" value="<?= $office['id'] ?>">
                                    <button type="submit" class="inline-flex items-center">
                                        <?php if ($office['is_active']): ?>
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800">Aktif</span>
                                        <?php else: ?>
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-gray-100 text-gray-800">Pasif</span>
                                        <?php endif; ?>
                                    </button>
                                </form>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="text-sm font-medium text-gray-900"><?= htmlspecialchars($office['display_name']) ?></div>
                                <div class="text-sm text-gray-500"><?= htmlspecialchars($office['country']) ?> (<?= htmlspecialchars($office['country_code']) ?>)</div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="text-sm text-gray-900"><?= htmlspecialchars($office['email']) ?></div>
                                <div class="text-sm text-gray-500"><?= htmlspecialchars($office['phone']) ?></div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                <a href="office_edit.php?id=<?= $office['id'] ?>" class="text-indigo-600 hover:text-indigo-900 mr-4">Düzenle</a>
                                
                                <form method="POST" action="offices.php" class="inline" onsubmit="return confirm('Bu ofisi silmek istediğinize emin misiniz? Bu işlem geri alınamaz.');">
                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $office['id'] ?>">
                                    <button type="submit" class="text-red-600 hover:text-red-900">Sil</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        
                        <?php if (empty($offices)): ?>
                        <tr>
                            <td colspan="4" class="px-6 py-4 text-center text-gray-500">Henüz hiç ofis eklenmemiş.</td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</body>
</html>
