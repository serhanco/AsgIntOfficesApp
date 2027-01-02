<?php
/**
 * Kayıtlar: entries from the special event landing forms (event_registrations).
 * Filters (event, period, status, country, search), a summary (by country, source, day, event),
 * follow-up status with a note, and Excel download of exactly what is filtered (?export=xlsx).
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/countries-tr.php';
require_admin_login();

$db = getDb();
$ready = landingReady();
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
const REG_STATUS = ['new' => 'Yeni', 'contacted' => 'İletişime geçildi', 'closed' => 'Kapandı'];
const REG_PHASE = ['register' => 'Kayıt', 'stay' => 'İletişimde kalın'];

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rid = (int)($_POST['id'] ?? 0);
    $act = (string)($_POST['action'] ?? '');
    if ($rid > 0 && isset(REG_STATUS[$act])) {
        $db->prepare("UPDATE event_registrations SET status = ?, note = ? WHERE id = ?")
           ->execute([$act, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 1000) ?: null, $rid]);
    } elseif ($rid > 0 && $act === 'delete') {
        $db->prepare("DELETE FROM event_registrations WHERE id = ?")->execute([$rid]);
    }
    header('Location: event_registrations.php?' . (string)($_POST['back'] ?? ''));
    exit;
}

// Filters
$f = [
    'event'   => (int)($_GET['event'] ?? 0),
    'status'  => isset(REG_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '',
    'phase'   => isset(REG_PHASE[$_GET['phase'] ?? '']) ? $_GET['phase'] : '',
    'country' => preg_match('/^[a-z]{2}$/', (string)($_GET['country'] ?? '')) ? $_GET['country'] : '',
    'from'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : '',
    'to'      => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : '',
    'q'       => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
];
$query = http_build_query(array_filter($f, fn($v) => $v !== '' && $v !== 0));

$events = $rows = [];
$eventTitles = [];
if ($ready) {
    $events = $db->query("SELECT e.id, e.title, e.slug, COUNT(r.id) AS n FROM events e
                          LEFT JOIN event_registrations r ON r.event_id = e.id
                          LEFT JOIN event_landing l ON l.event_id = e.id
                          WHERE r.id IS NOT NULL OR l.event_id IS NOT NULL
                          GROUP BY e.id, e.title, e.slug ORDER BY MAX(r.created_at) DESC, e.id DESC")->fetchAll();
    foreach ($events as $e) $eventTitles[(int)$e['id']] = $e['title'];

    $where = [];
    $args = [];
    if ($f['event']) { $where[] = 'r.event_id = ?'; $args[] = $f['event']; }
    if ($f['status']) { $where[] = 'r.status = ?'; $args[] = $f['status']; }
    if ($f['phase']) { $where[] = 'r.phase = ?'; $args[] = $f['phase']; }
    if ($f['country']) { $where[] = 'r.country_code = ?'; $args[] = $f['country']; }
    // Dates are picked in Istanbul time; stored in UTC
    if ($f['from']) { $where[] = 'r.created_at >= ?'; $args[] = (new DateTime($f['from'] . ' 00:00', new DateTimeZone('Europe/Istanbul')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
    if ($f['to']) { $where[] = 'r.created_at < ?'; $args[] = (new DateTime($f['to'] . ' 00:00 +1 day', new DateTimeZone('Europe/Istanbul')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
    if ($f['q'] !== '') {
        $where[] = '(r.full_name LIKE ? OR r.email LIKE ? OR r.phone LIKE ? OR r.institution LIKE ? OR r.answers_json LIKE ?)';
        array_push($args, ...array_fill(0, 4, '%' . $f['q'] . '%'));
        $args[] = '%' . trim(json_encode($f['q'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"') . '%';
    }
    $st = $db->prepare("SELECT r.* FROM event_registrations r" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY r.created_at DESC, r.id DESC");
    $st->execute($args);
    $rows = $st->fetchAll();
}

$tr = fn(string $utc, string $fmt = 'd.m.Y H:i') => (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format($fmt);
$cName = fn(?string $cc) => $cc === null || $cc === '' ? '' : ($cc === 'zz' ? 'Diğer' : (COUNTRY_NAMES_TR[strtoupper($cc)] ?? strtoupper($cc)));
$source = function (array $r): string {
    $s = trim((string)$r['utm_source']);
    return $s !== '' ? $s . ($r['utm_medium'] ? ' / ' . $r['utm_medium'] : '') : 'Doğrudan / bilinmiyor';
};

// Answers to the events' own questions; a checkbox answer reads "Evet"
$ansText = fn(array $a) => $a['type'] === 'checkbox' ? 'Evet' : (string)$a['value'];
foreach ($rows as &$r) $r['answers'] = landingAnswers($r['answers_json'] ?? null);
unset($r);
// Choice questions (list, single choice, checkbox) get a count per answer, by question text
$byAnswer = [];
foreach ($rows as $r) foreach ($r['answers'] as $a) {
    if (!in_array($a['type'] ?? '', ['select', 'radio', 'checkbox'], true)) continue;
    $v = $ansText($a);
    $byAnswer[$a['label']][$v] = ($byAnswer[$a['label']][$v] ?? 0) + 1;
}
foreach ($byAnswer as &$counts) arsort($counts);
unset($counts);

// Summary of what is filtered
$sum = ['total' => count($rows), 'new' => 0, 'contacted' => 0, 'closed' => 0, 'mail_err' => 0, 'stay' => 0];
$byCountry = $bySource = $byDay = $byEvent = $byCampaign = [];
foreach ($rows as $r) {
    $sum[$r['status']] = ($sum[$r['status']] ?? 0) + 1;
    if (trim((string)$r['mail_error']) !== '') $sum['mail_err']++;
    if ($r['phase'] === 'stay') $sum['stay']++;
    $k = $cName($r['country_code']) ?: '—';
    $byCountry[$k] = ($byCountry[$k] ?? 0) + 1;
    $k = $source($r);
    $bySource[$k] = ($bySource[$k] ?? 0) + 1;
    if (trim((string)$r['utm_campaign']) !== '') $byCampaign[$r['utm_campaign']] = ($byCampaign[$r['utm_campaign']] ?? 0) + 1;
    $k = $tr($r['created_at'], 'Y-m-d');
    $byDay[$k] = ($byDay[$k] ?? 0) + 1;
    $k = $eventTitles[(int)$r['event_id']] ?? ('#' . $r['event_id']);
    $byEvent[$k] = ($byEvent[$k] ?? 0) + 1;
}
arsort($byCountry); arsort($bySource); arsort($byEvent); arsort($byCampaign); ksort($byDay);

// Excel: the filtered list + a summary sheet
if ($ready && ($_GET['export'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/includes/xlsx.php';
    $cols = [
        ['title' => 'ID', 'width' => 7, 'type' => 'number'],
        ['title' => 'Tarih (TR saati)', 'width' => 17],
        ['title' => 'Etkinlik', 'width' => 36, 'type' => 'wrap'],
        ['title' => 'Aşama', 'width' => 15],
        ['title' => 'Ad soyad', 'width' => 26, 'type' => 'bold'],
        ['title' => 'E-posta', 'width' => 30],
        ['title' => 'Telefon', 'width' => 18],
        ['title' => 'Kurum / hastane', 'width' => 30, 'type' => 'wrap'],
        ['title' => 'Ülke', 'width' => 18],
    ];
    // One column per extra question: the filtered event's questions in their order, then any other asked in these rows
    $qLabels = [];
    if ($f['event']) foreach ((getEventLanding($f['event'])['questions'] ?? []) as $q) $qLabels[$q['label']] = true;
    foreach ($rows as $r) foreach ($r['answers'] as $a) $qLabels[$a['label']] = true;
    $qLabels = array_keys($qLabels);
    foreach ($qLabels as $l) $cols[] = ['title' => mb_strimwidth($l, 0, 80, '…'), 'width' => 24, 'type' => 'wrap'];
    $cols = [...$cols,
        ['title' => 'Sayfa dili', 'width' => 9],
        ['title' => 'Ziyaretçi konumu', 'width' => 15],
        ['title' => 'Kaynak (utm_source)', 'width' => 18],
        ['title' => 'Ortam (utm_medium)', 'width' => 16],
        ['title' => 'Kampanya (utm_campaign)', 'width' => 22],
        ['title' => 'Durum', 'width' => 16],
        ['title' => 'Not', 'width' => 30, 'type' => 'wrap'],
        ['title' => 'E-posta bildirimi', 'width' => 22, 'type' => 'wrap'],
        ['title' => 'Onay metni', 'width' => 50, 'type' => 'wrap'],
    ];
    $out = [];
    foreach ($rows as $r) {
        $byLabel = [];
        foreach ($r['answers'] as $a) $byLabel[$a['label']] = $ansText($a);
        $out[] = [(int)$r['id'], $tr($r['created_at']), $eventTitles[(int)$r['event_id']] ?? '', REG_PHASE[$r['phase']] ?? $r['phase'],
            $r['full_name'], (string)$r['email'], (string)$r['phone'], (string)$r['institution'], $cName($r['country_code']),
            ...array_map(fn($l) => $byLabel[$l] ?? '', $qLabels),
            strtoupper((string)$r['lang']), $cName($r['visitor_country'] ? strtolower($r['visitor_country']) : ''),
            (string)$r['utm_source'], (string)$r['utm_medium'], (string)$r['utm_campaign'],
            REG_STATUS[$r['status']] ?? $r['status'], (string)$r['note'],
            trim((string)$r['mail_error']) === '' ? 'Gönderildi' : 'Hata: ' . $r['mail_error'], (string)$r['consent']];
    }
    $summary = [];
    $summary[] = ['Toplam', 'Kayıt', $sum['total']];
    foreach (REG_STATUS as $k => $lbl) $summary[] = ['Durum', $lbl, $sum[$k] ?? 0];
    $summary[] = ['Aşama', 'İletişimde kalın (etkinlik sonrası)', $sum['stay']];
    foreach ($byEvent as $k => $n) $summary[] = ['Etkinlik', $k, $n];
    foreach ($byCountry as $k => $n) $summary[] = ['Ülke', $k, $n];
    foreach ($bySource as $k => $n) $summary[] = ['Kaynak', $k, $n];
    foreach ($byCampaign as $k => $n) $summary[] = ['Kampanya', $k, $n];
    foreach ($byDay as $k => $n) $summary[] = ['Gün', date('d.m.Y', strtotime($k)), $n];
    foreach ($byAnswer as $label => $counts) foreach ($counts as $v => $n) $summary[] = [mb_strimwidth($label, 0, 60, '…'), $v, $n];
    $filterText = [];
    if ($f['event']) $filterText[] = 'Etkinlik: ' . ($eventTitles[$f['event']] ?? $f['event']);
    if ($f['from'] || $f['to']) $filterText[] = 'Tarih: ' . ($f['from'] ?: '…') . ' – ' . ($f['to'] ?: '…');
    if ($f['status']) $filterText[] = 'Durum: ' . REG_STATUS[$f['status']];
    if ($f['phase']) $filterText[] = 'Aşama: ' . REG_PHASE[$f['phase']];
    if ($f['country']) $filterText[] = 'Ülke: ' . $cName($f['country']);
    if ($f['q'] !== '') $filterText[] = 'Arama: ' . $f['q'];
    $summary[] = ['Filtre', $filterText ? implode(' · ', $filterText) : 'Yok (tüm kayıtlar)', ''];
    $summary[] = ['Oluşturma', date('d.m.Y H:i'), ''];
    try {
        $path = xlsx_build([
            ['name' => 'Kayıtlar', 'columns' => $cols, 'rows' => $out, 'freeze_cols' => 5, 'first' => true],
            ['name' => 'Özet', 'columns' => [['title' => 'Grup', 'width' => 24, 'type' => 'bold'], ['title' => 'Değer', 'width' => 48, 'type' => 'wrap'], ['title' => 'Kayıt', 'width' => 10, 'type' => 'number']], 'rows' => $summary],
        ], 'Etkinlik kayıtları');
    } catch (Throwable $e) {
        die('Excel oluşturulamadı: ' . $h($e->getMessage()));
    }
    $slug = $f['event'] ? preg_replace('/[^a-z0-9-]/', '', (string)($db->query('SELECT slug FROM events WHERE id = ' . (int)$f['event'])->fetchColumn() ?: 'etkinlik')) : 'tum-etkinlikler';
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="kayitlar-' . $slug . '-' . date('Y-m-d') . '.xlsx"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store, private');
    readfile($path);
    @unlink($path);
    exit;
}

$countriesInData = [];
if ($ready) foreach ($db->query("SELECT DISTINCT country_code FROM event_registrations WHERE country_code IS NOT NULL ORDER BY country_code") as $c) $countriesInData[$c['country_code']] = $cName($c['country_code']);
asort($countriesInData);
$input = 'rounded-md border-gray-300 border px-2 py-1.5 text-sm bg-white';
$maxDay = $byDay ? max($byDay) : 1;
$bar = function (array $data, int $limit = 8) use ($h): string {
    if (!$data) return '<p class="text-sm text-gray-400">Veri yok</p>';
    $max = max($data);
    $out = '<ul class="space-y-1.5">';
    foreach (array_slice($data, 0, $limit, true) as $k => $n) {
        $out .= '<li class="text-sm"><div class="flex justify-between gap-3"><span class="truncate" dir="auto">' . $h($k) . '</span><b class="tabular-nums">' . $n . '</b></div>'
              . '<div class="h-1.5 mt-0.5 rounded bg-gray-100"><div class="h-1.5 rounded bg-blue-500" style="width:' . max(3, round($n / $max * 100)) . '%"></div></div></li>';
    }
    if (count($data) > $limit) $out .= '<li class="text-xs text-gray-500">+' . (count($data) - $limit) . ' diğer (Excel\'de tamamı)</li>';
    return $out . '</ul>';
};
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Etkinlik kayıtları - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <?= admin_sidebar('event_registrations.php') ?>
    <main class="flex-1 flex flex-col min-w-0">
        <header class="h-16 bg-white shadow-sm flex items-center px-4 md:px-8 gap-4">
            <h2 class="text-xl font-semibold text-gray-800">Etkinlik kayıtları</h2>
            <?php if ($ready && $rows): ?><a href="?<?= $h($query . ($query ? '&' : '') . 'export=xlsx') ?>" class="ml-auto inline-flex items-center gap-2 text-sm font-medium text-white bg-green-700 hover:bg-green-800 rounded-md px-3 py-2">Excel indir (<?= count($rows) ?>)</a><?php endif; ?>
        </header>
        <?= admin_mobile_nav('event_registrations.php') ?>

        <div class="p-4 md:p-8 flex-1 overflow-y-auto">
            <?php if (!$ready): ?>
            <div class="max-w-3xl bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm">Kayıtlar için <code>patch_20261224_event_landing.sql</code> yaması gerekiyor. <a href="../apply_update.php" class="underline font-medium">Güncellemeler</a> ekranından uygulayabilirsiniz.</div>
            <?php else: ?>
            <p class="text-sm text-gray-600 mb-4 max-w-4xl">Özel landing sayfalarındaki formlardan gelen kayıtlar. Saatler İstanbul saatidir. Excel, aşağıdaki filtrenin aynısını iki sayfa olarak indirir: kayıt listesi (ek soruların cevapları ayrı sütunlarda) ve özet (ülke, kaynak, kampanya, gün, seçimli soruların dağılımı).</p>

            <form method="GET" class="bg-white rounded-lg border border-gray-200 p-3 md:p-4 mb-5 flex flex-wrap gap-3 items-end">
                <label class="text-xs text-gray-600">Etkinlik<br>
                    <select name="event" class="<?= $input ?> max-w-[18rem]"><option value="">Tümü</option>
                        <?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= $f['event'] === (int)$e['id'] ? 'selected' : '' ?>><?= $h(mb_strimwidth($e['title'], 0, 60, '…')) ?> (<?= (int)$e['n'] ?>)</option><?php endforeach; ?>
                    </select></label>
                <label class="text-xs text-gray-600">Başlangıç<br><input type="date" name="from" value="<?= $h($f['from']) ?>" class="<?= $input ?>"></label>
                <label class="text-xs text-gray-600">Bitiş<br><input type="date" name="to" value="<?= $h($f['to']) ?>" class="<?= $input ?>"></label>
                <label class="text-xs text-gray-600">Durum<br><select name="status" class="<?= $input ?>"><option value="">Tümü</option><?php foreach (REG_STATUS as $k => $l): ?><option value="<?= $k ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
                <label class="text-xs text-gray-600">Aşama<br><select name="phase" class="<?= $input ?>"><option value="">Tümü</option><?php foreach (REG_PHASE as $k => $l): ?><option value="<?= $k ?>" <?= $f['phase'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
                <label class="text-xs text-gray-600">Ülke<br><select name="country" class="<?= $input ?>"><option value="">Tümü</option><?php foreach ($countriesInData as $cc => $n): ?><option value="<?= $h($cc) ?>" <?= $f['country'] === $cc ? 'selected' : '' ?>><?= $h($n) ?></option><?php endforeach; ?></select></label>
                <label class="text-xs text-gray-600">Ara<br><input type="search" name="q" value="<?= $h($f['q']) ?>" placeholder="ad, e-posta, telefon, kurum, cevap" class="<?= $input ?> w-64"></label>
                <button class="text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 rounded-md px-3 py-1.5">Filtrele</button>
                <?php if ($query): ?><a href="event_registrations.php" class="text-sm text-gray-600 hover:underline py-1.5">Temizle</a><?php endif; ?>
            </form>

            <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-5">
                <?php foreach ([['Toplam', $sum['total'], 'text-gray-900'], ['Yeni', $sum['new'] ?? 0, 'text-blue-700'], ['İletişime geçildi', $sum['contacted'] ?? 0, 'text-green-700'], ['İletişimde kalın', $sum['stay'], 'text-amber-700'], ['E-posta hatası', $sum['mail_err'], $sum['mail_err'] ? 'text-red-700' : 'text-gray-400']] as [$l, $n, $c]): ?>
                <div class="bg-white rounded-lg border border-gray-200 p-4"><p class="text-xs text-gray-500"><?= $l ?></p><p class="text-2xl font-bold tabular-nums <?= $c ?>"><?= (int)$n ?></p></div>
                <?php endforeach; ?>
            </div>

            <?php if ($rows): ?>
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-3 mb-5">
                <div class="bg-white rounded-lg border border-gray-200 p-4"><h3 class="text-sm font-semibold text-gray-800 mb-3">Ülkeye göre</h3><?= $bar($byCountry) ?></div>
                <div class="bg-white rounded-lg border border-gray-200 p-4"><h3 class="text-sm font-semibold text-gray-800 mb-3">Kaynağa göre (UTM)</h3><?= $bar($bySource) ?></div>
                <div class="bg-white rounded-lg border border-gray-200 p-4"><h3 class="text-sm font-semibold text-gray-800 mb-3"><?= $f['event'] ? 'Güne göre' : 'Etkinliğe göre' ?></h3>
                    <?php if ($f['event']): ?>
                    <div class="flex items-end gap-1 h-28" title="Günlük kayıt">
                        <?php foreach (array_slice($byDay, -30, null, true) as $d => $n): ?><div class="flex-1 min-w-[4px] bg-blue-500 rounded-t" style="height:<?= max(4, round($n / $maxDay * 100)) ?>%" title="<?= date('d.m.Y', strtotime($d)) ?>: <?= $n ?>"></div><?php endforeach; ?>
                    </div>
                    <p class="text-xs text-gray-500 mt-2"><?= date('d.m', strtotime(array_key_first(array_slice($byDay, -30, null, true)))) ?> – <?= date('d.m.Y', strtotime(array_key_last($byDay))) ?> · en yoğun gün <?= $maxDay ?> kayıt</p>
                    <?php else: ?><?= $bar($byEvent) ?><?php endif; ?>
                </div>
            </div>

            <?php if ($byAnswer): ?>
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-3 mb-5">
                <?php foreach ($byAnswer as $label => $counts): ?><div class="bg-white rounded-lg border border-gray-200 p-4"><h3 class="text-sm font-semibold text-gray-800 mb-3" dir="auto"><?= $h($label) ?></h3><?= $bar($counts) ?></div><?php endforeach; ?>
            </div>
            <?php endif; ?>

            <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500"><tr>
                        <th class="px-3 py-2">Tarih</th><th class="px-3 py-2">Kişi</th><th class="px-3 py-2">İletişim</th><th class="px-3 py-2">Ülke</th>
                        <?php if (!$f['event']): ?><th class="px-3 py-2">Etkinlik</th><?php endif; ?><th class="px-3 py-2">Kaynak</th><th class="px-3 py-2">E-posta</th><th class="px-3 py-2">Durum</th>
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100">
                    <?php foreach ($rows as $r): $digits = preg_replace('/\D/', '', (string)$r['phone']); ?>
                    <tr class="align-top <?= $r['status'] === 'new' ? 'bg-blue-50/40' : '' ?>">
                        <td class="px-3 py-2 whitespace-nowrap"><?= $tr($r['created_at']) ?><?php if ($r['phase'] === 'stay'): ?><br><span class="text-[11px] text-amber-700">iletişimde kalın</span><?php endif; ?></td>
                        <td class="px-3 py-2<?= $r['answers'] ? ' min-w-[15rem]' : '' ?>"><b dir="auto"><?= $h($r['full_name']) ?></b><?php if ($r['institution']): ?><br><span class="text-gray-600" dir="auto"><?= $h($r['institution']) ?></span><?php endif; ?>
                            <?php if ($r['answers']): ?><dl class="mt-1 text-xs text-gray-700 space-y-0.5 max-w-[22rem]"><?php foreach ($r['answers'] as $a): ?><div><dt class="inline text-gray-500" dir="auto"><?= $h($a['label']) ?>:</dt> <dd class="inline whitespace-pre-line" dir="auto"><?= $h($ansText($a)) ?></dd></div><?php endforeach; ?></dl><?php endif; ?></td>
                        <td class="px-3 py-2 whitespace-nowrap"><?php if ($r['email']): ?><a class="text-blue-600 hover:underline" href="mailto:<?= $h($r['email']) ?>"><?= $h($r['email']) ?></a><br><?php endif; ?>
                            <?php if ($r['phone']): ?><a class="text-gray-700 hover:underline" href="tel:<?= $h($digits) ?>" dir="ltr"><?= $h($r['phone']) ?></a><?php if (strlen($digits) >= 8): ?> · <a class="text-green-700 hover:underline" target="_blank" rel="noopener" href="https://wa.me/<?= $h($digits) ?>">WA</a><?php endif; ?><?php endif; ?></td>
                        <td class="px-3 py-2"><?= $h($cName($r['country_code'])) ?><?php if ($r['visitor_country'] && strtolower($r['visitor_country']) !== $r['country_code']): ?><br><span class="text-[11px] text-gray-500" title="Ziyaretçinin bağlandığı ülke (Cloudflare)">konum: <?= $h($cName(strtolower($r['visitor_country']))) ?></span><?php endif; ?></td>
                        <?php if (!$f['event']): ?><td class="px-3 py-2 max-w-[14rem]"><a class="hover:underline" href="?event=<?= (int)$r['event_id'] ?>" dir="auto"><?= $h(mb_strimwidth($eventTitles[(int)$r['event_id']] ?? '', 0, 50, '…')) ?></a></td><?php endif; ?>
                        <td class="px-3 py-2 text-xs text-gray-600"><?= $h($source($r)) ?><?= $r['utm_campaign'] ? '<br>' . $h($r['utm_campaign']) : '' ?></td>
                        <td class="px-3 py-2 text-xs"><?= trim((string)$r['mail_error']) === '' ? '<span class="text-green-700">Gönderildi</span>' : '<span class="text-red-700" title="' . $h($r['mail_error']) . '">Hata</span>' ?></td>
                        <td class="px-3 py-2 min-w-[14rem]">
                            <form method="POST" class="flex flex-wrap gap-1 items-center">
                                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= $h($query) ?>">
                                <input type="text" name="note" value="<?= $h($r['note']) ?>" placeholder="Not" class="<?= $input ?> w-full">
                                <?php foreach (REG_STATUS as $k => $l): ?><button name="action" value="<?= $k ?>" class="text-xs rounded px-2 py-1 border <?= $r['status'] === $k ? 'bg-gray-800 text-white border-gray-800' : 'border-gray-300 text-gray-700 hover:bg-gray-50' ?>"><?= $l ?></button><?php endforeach; ?>
                                <button name="action" value="delete" class="text-xs text-red-700 hover:underline ms-auto" onclick="return confirm('Bu kayıt kalıcı olarak silinsin mi?')">Sil</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="bg-white rounded-lg border border-gray-200 p-8 text-center text-gray-500 text-sm"><?= $query ? 'Bu filtreye uyan kayıt yok.' : 'Henüz kayıt yok. Bir etkinlikte özel landing sayfasını açtığınızda formdan gelen kayıtlar burada listelenir.' ?></div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
