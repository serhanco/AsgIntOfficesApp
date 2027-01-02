<?php
/**
 * Geri bildirimler: answers of the event feedback forms (event_feedback), evaluated.
 *   (no event)     overview: every event with a form side by side (answers, rating, NPS, follow-ups)
 *   ?event=ID      insights of one event: key figures, every question as a chart / list, breakdowns
 *   &view=answers  the answers one by one, with follow-up status and note
 *   ?view=contacts lasting contacts across events: feedback answers with contact details + landing registrations,
 *                  merged by e-mail / phone, with the events they joined and their latest preferences
 *   &export=xlsx   Excel of what is shown (answers + summary, or the contact list)
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/countries-tr.php';
require_admin_login();

$db = getDb();
$ready = feedbackReady();
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
const FB_STATUS = ['new' => 'Yeni', 'contacted' => 'İletişime geçildi', 'closed' => 'Kapandı'];

$eventId = (int)($_GET['event'] ?? 0);
$view = in_array($_GET['view'] ?? '', ['answers', 'contacts'], true) ? $_GET['view'] : 'insights';
$onlyFollow = !empty($_GET['follow']);
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rid = (int)($_POST['id'] ?? 0);
    $act = (string)($_POST['action'] ?? '');
    if ($rid > 0 && isset(FB_STATUS[$act])) {
        $db->prepare("UPDATE event_feedback SET status = ?, note = ? WHERE id = ?")->execute([$act, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 1000) ?: null, $rid]);
    } elseif ($rid > 0 && $act === 'delete') {
        $db->prepare("DELETE FROM event_feedback WHERE id = ?")->execute([$rid]);
    }
    header('Location: feedback.php?' . (string)($_POST['back'] ?? ''));
    exit;
}

$tr = fn(string $utc, string $fmt = 'd.m.Y H:i') => (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format($fmt);
$cName = fn(?string $cc) => $cc === null || $cc === '' ? '' : ($cc === 'zz' ? 'Diğer' : (COUNTRY_NAMES_TR[strtoupper($cc)] ?? strtoupper($cc)));
$fmtDay = fn($d) => $d ? date('d.m.Y', strtotime($d)) : '';
$stars = fn(?float $v) => $v === null ? '—' : number_format($v, 1, ',', '') . ' / 5';
$npsText = fn($n) => $n === null ? '—' : ($n > 0 ? '+' : '') . $n;
$source = function (array $r): string {
    $s = trim((string)$r['utm_source']);
    return $s !== '' ? $s . ($r['utm_medium'] ? ' / ' . $r['utm_medium'] : '') : 'Doğrudan / bilinmiyor';
};
$bar = function (array $data, int $limit = 8, ?int $of = null) use ($h): string {
    if (!$data) return '<p class="text-sm text-gray-400">Veri yok</p>';
    $max = max($data);
    $out = '<ul class="space-y-1.5">';
    foreach (array_slice($data, 0, $limit, true) as $k => $n) {
        $pct = $of ? ' <span class="text-gray-400 font-normal">%' . round($n / $of * 100) . '</span>' : '';
        $out .= '<li class="text-sm"><div class="flex justify-between gap-3"><span class="truncate" dir="auto">' . $h($k) . '</span><b class="tabular-nums whitespace-nowrap">' . $n . $pct . '</b></div>'
              . '<div class="h-1.5 mt-0.5 rounded bg-gray-100"><div class="h-1.5 rounded bg-blue-500" style="width:' . max(3, round($n / max(1, $max) * 100)) . '%"></div></div></li>';
    }
    if (count($data) > $limit) $out .= '<li class="text-xs text-gray-500">+' . (count($data) - $limit) . ' diğer (Excel\'de tamamı)</li>';
    return $out . '</ul>';
};

// Events with a form or answers
$events = [];
$byId = [];
if ($ready) {
    $forms = [];
    foreach ($db->query("SELECT event_id FROM event_feedback_forms UNION SELECT DISTINCT event_id FROM event_feedback")->fetchAll(PDO::FETCH_COLUMN) as $eid) $forms[(int)$eid] = true;
    foreach (sortEvents(getEvents(false, 'all')) as $e) if (isset($forms[$e['id']])) { $events[] = $e; $byId[$e['id']] = $e; }
}
if ($eventId && !isset($byId[$eventId])) $eventId = 0;
$event = $eventId ? $byId[$eventId] : null;
$form = $event ? getEventFeedbackForm($eventId) : null;

// Answers of the chosen event (or all)
$rows = [];
if ($ready && $view !== 'contacts') {
    $where = [];
    $args = [];
    if ($eventId) { $where[] = 'event_id = ?'; $args[] = $eventId; }
    if ($onlyFollow) $where[] = 'follow_up = 1';
    if ($q !== '') {
        $where[] = '(full_name LIKE ? OR email LIKE ? OR phone LIKE ? OR institution LIKE ? OR specialty LIKE ? OR answers_json LIKE ?)';
        array_push($args, ...array_fill(0, 5, '%' . $q . '%'));
        $args[] = '%' . trim(json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"') . '%';
    }
    $st = $db->prepare("SELECT * FROM event_feedback" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY created_at DESC, id DESC");
    $st->execute($args);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) $r['answers'] = feedbackAnswers($r['answers_json']);
    unset($r);
}

/** Figures of a set of answers. */
$figures = function (array $rows): array {
    $ratings = array_values(array_filter(array_map(fn($r) => $r['rating'] === null ? null : (int)$r['rating'], $rows), fn($v) => $v !== null));
    $scores = array_values(array_filter(array_map(fn($r) => $r['nps'] === null ? null : (int)$r['nps'], $rows), fn($v) => $v !== null));
    return [
        'n'        => count($rows),
        'rating'   => $ratings ? array_sum($ratings) / count($ratings) : null,
        'nps'      => feedbackNps($scores),
        'follow'   => count(array_filter($rows, fn($r) => (int)$r['follow_up'] === 1)),
        'open'     => count(array_filter($rows, fn($r) => (int)$r['follow_up'] === 1 && $r['status'] === 'new')),
        'contacts' => count(array_filter($rows, fn($r) => trim((string)$r['consent']) !== '')),
    ];
};

// Registrations per event (landing form): the base of the answer rate when no attendee count is typed
$regCounts = [];
if ($ready && landingReady()) {
    try { $regCounts = array_map('intval', $db->query("SELECT event_id, COUNT(*) FROM event_registrations WHERE phase = 'register' GROUP BY event_id")->fetchAll(PDO::FETCH_KEY_PAIR)); } catch (\Throwable $e) {}
}
$base = function (int $eid, ?array $f) use ($regCounts): array {
    if ($f && $f['expected_count'] > 0) return [$f['expected_count'], 'katılımcı/davetli'];
    if (!empty($regCounts[$eid])) return [$regCounts[$eid], 'kayıt'];
    return [0, ''];
};

// Contact list: feedback answers with contact details + landing registrations, merged per person
$contacts = [];
if ($ready && $view === 'contacts') {
    $add = function (array $r, string $kind, string $answersJson = '') use (&$contacts, $byId) {
        $email = strtolower(trim((string)$r['email']));
        $digits = preg_replace('/\D/', '', (string)$r['phone']);
        $key = $email !== '' ? 'e:' . $email : ($digits !== '' ? 'p:' . $digits : '');
        if ($key === '') return;
        $c = $contacts[$key] ?? ['name' => '', 'institution' => '', 'specialty' => '', 'email' => '', 'phone' => '', 'country' => '', 'events' => [], 'last' => '', 'first' => '', 'follow' => false, 'feedback' => 0, 'registrations' => 0, 'prefs' => [], 'rating' => null];
        $newer = $r['created_at'] >= $c['last'];
        foreach (['name' => 'full_name', 'institution' => 'institution', 'specialty' => 'specialty', 'email' => 'email', 'phone' => 'phone', 'country' => 'country_code'] as $k => $col) {
            $v = trim((string)($r[$col] ?? ''));
            if ($v !== '' && ($newer || $c[$k] === '')) $c[$k] = $v;
        }
        $title = $byId[(int)$r['event_id']]['title'] ?? ('#' . $r['event_id']);
        $c['events'][$title] = true;
        $c['first'] = $c['first'] === '' || $r['created_at'] < $c['first'] ? $r['created_at'] : $c['first'];
        $c['last'] = $newer ? $r['created_at'] : $c['last'];
        if ($kind === 'feedback') {
            $c['feedback']++;
            if ((int)$r['follow_up'] === 1 && $r['status'] === 'new') $c['follow'] = true;
            if ($r['rating'] !== null && $newer) $c['rating'] = (int)$r['rating'];
            // Choice answers (formats, "organise an event?") are the preferences; latest answer per question wins
            foreach (feedbackAnswers($answersJson) as $a) {
                if (in_array($a['type'], FEEDBACK_CHOICE_TYPES, true) && ($newer || !isset($c['prefs'][$a['label']]))) $c['prefs'][$a['label']] = feedbackAnswerText($a);
            }
        } else {
            $c['registrations']++;
        }
        $contacts[$key] = $c;
    };
    foreach ($db->query("SELECT * FROM event_feedback WHERE consent IS NOT NULL AND consent <> '' ORDER BY created_at") as $r) $add($r, 'feedback', (string)$r['answers_json']);
    if (landingReady()) {
        try { foreach ($db->query("SELECT * FROM event_registrations ORDER BY created_at") as $r) { $r['specialty'] = ''; $add($r, 'registration'); } } catch (\Throwable $e) {}
    }
    if ($q !== '') {
        $needle = mb_strtolower($q);
        $contacts = array_filter($contacts, fn($c) => mb_strpos(mb_strtolower(implode(' ', [$c['name'], $c['institution'], $c['specialty'], $c['email'], $c['phone'], implode(' ', array_keys($c['events'])), implode(' ', $c['prefs'])])), $needle) !== false);
    }
    if ($onlyFollow) $contacts = array_filter($contacts, fn($c) => $c['follow']);
    uasort($contacts, fn($a, $b) => strcmp($b['last'], $a['last']));
}

// Per-question results of one event, in the form's order (questions no longer on the form follow)
$questionStats = [];
if ($event && $view === 'insights') {
    $order = [];
    foreach (($form['questions'] ?? []) as $qq) $order[$qq['id']] = ['label' => $qq['label'], 'type' => $qq['type'], 'options' => $qq['options'], 'flags' => $qq['flags']];
    foreach ($rows as $r) foreach ($r['answers'] as $a) {
        $id = (string)($a['id'] ?? $a['label']);
        if (!isset($order[$id])) $order[$id] = ['label' => $a['label'], 'type' => $a['type'], 'options' => [], 'flags' => []];
    }
    foreach ($order as $id => $meta) {
        $vals = [];
        foreach ($rows as $r) foreach ($r['answers'] as $a) if ((string)($a['id'] ?? $a['label']) === $id) $vals[] = ['v' => $a['value'], 'r' => $r];
        $s = $meta + ['answered' => count($vals), 'counts' => [], 'texts' => [], 'avg' => null, 'nps' => null];
        if ($meta['type'] === 'rating') {
            $s['counts'] = array_fill_keys([5, 4, 3, 2, 1], 0);
            foreach ($vals as $v) $s['counts'][(int)$v['v']] = ($s['counts'][(int)$v['v']] ?? 0) + 1;
            $s['avg'] = $vals ? array_sum(array_map(fn($v) => (int)$v['v'], $vals)) / count($vals) : null;
        } elseif ($meta['type'] === 'nps') {
            $s['counts'] = array_fill_keys(range(0, 10), 0);
            foreach ($vals as $v) $s['counts'][(int)$v['v']]++;
            $s['nps'] = feedbackNps(array_map(fn($v) => (int)$v['v'], $vals));
        } elseif (in_array($meta['type'], FEEDBACK_CHOICE_TYPES, true)) {
            foreach ($meta['options'] as $o) $s['counts'][$o] = 0;
            foreach ($vals as $v) foreach ((array)$v['v'] as $o) $s['counts'][$o] = ($s['counts'][$o] ?? 0) + 1;
            arsort($s['counts']);
        } else {
            foreach ($vals as $v) $s['texts'][] = $v;
        }
        $questionStats[$id] = $s;
    }
}

$breakdown = function (array $rows) use ($cName, $source, $tr): array {
    $by = ['country' => [], 'lang' => [], 'source' => [], 'day' => []];
    foreach ($rows as $r) {
        $k = $cName($r['country_code'] ?: ($r['visitor_country'] ? strtolower($r['visitor_country']) : '')) ?: 'Bilinmiyor';
        $by['country'][$k] = ($by['country'][$k] ?? 0) + 1;
        $k = strtoupper((string)$r['lang']) ?: '—';
        $by['lang'][$k] = ($by['lang'][$k] ?? 0) + 1;
        $k = $source($r);
        $by['source'][$k] = ($by['source'][$k] ?? 0) + 1;
        $k = $tr($r['created_at'], 'Y-m-d');
        $by['day'][$k] = ($by['day'][$k] ?? 0) + 1;
    }
    arsort($by['country']); arsort($by['lang']); arsort($by['source']); ksort($by['day']);
    return $by;
};

// ---- Excel ----
if ($ready && in_array($_GET['export'] ?? '', ['xlsx', 'contacts'], true)) {
    require_once __DIR__ . '/includes/xlsx.php';
    $sheets = [];
    if ($_GET['export'] === 'contacts') {
        $prefLabels = [];
        foreach ($contacts as $c) foreach ($c['prefs'] as $l => $_) $prefLabels[$l] = true;
        $prefLabels = array_keys($prefLabels);
        $cols = [['title' => 'Ad soyad', 'width' => 26, 'type' => 'bold'], ['title' => 'Kurum / hastane', 'width' => 30, 'type' => 'wrap'], ['title' => 'Unvan / uzmanlık', 'width' => 24, 'type' => 'wrap'],
                 ['title' => 'E-posta', 'width' => 30], ['title' => 'Telefon', 'width' => 18], ['title' => 'Ülke', 'width' => 16],
                 ['title' => 'Etkinlikler', 'width' => 40, 'type' => 'wrap'], ['title' => 'Kayıt', 'width' => 7, 'type' => 'number'], ['title' => 'Geri bildirim', 'width' => 9, 'type' => 'number'],
                 ['title' => 'Son puan', 'width' => 9], ['title' => 'Takip bekliyor', 'width' => 10]];
        foreach ($prefLabels as $l) $cols[] = ['title' => mb_strimwidth($l, 0, 80, '…'), 'width' => 28, 'type' => 'wrap'];
        $cols[] = ['title' => 'İlk temas', 'width' => 12];
        $cols[] = ['title' => 'Son temas', 'width' => 12];
        $out = [];
        foreach ($contacts as $c) {
            $out[] = [$c['name'], $c['institution'], $c['specialty'], $c['email'], $c['phone'], $cName($c['country']), implode("\n", array_keys($c['events'])),
                      $c['registrations'], $c['feedback'], $c['rating'] !== null ? $c['rating'] . ' / 5' : '', $c['follow'] ? 'Evet' : '',
                      ...array_map(fn($l) => $c['prefs'][$l] ?? '', $prefLabels), $tr($c['first'], 'd.m.Y'), $tr($c['last'], 'd.m.Y')];
        }
        $sheets[] = ['name' => 'İrtibatlar', 'columns' => $cols, 'rows' => $out, 'freeze_cols' => 1, 'first' => true];
        $fileName = 'irtibatlar-' . date('Y-m-d');
    } else {
        $qLabels = [];
        if ($form) foreach ($form['questions'] as $qq) $qLabels[$qq['label']] = true;
        foreach ($rows as $r) foreach ($r['answers'] as $a) $qLabels[$a['label']] = true;
        $qLabels = array_keys($qLabels);
        $cols = [['title' => 'ID', 'width' => 7, 'type' => 'number'], ['title' => 'Tarih (TR saati)', 'width' => 17], ['title' => 'Etkinlik', 'width' => 34, 'type' => 'wrap']];
        foreach ($qLabels as $l) $cols[] = ['title' => mb_strimwidth($l, 0, 80, '…'), 'width' => 26, 'type' => 'wrap'];
        $cols = [...$cols, ['title' => 'Takip', 'width' => 8], ['title' => 'Ad soyad', 'width' => 24, 'type' => 'bold'], ['title' => 'Kurum / hastane', 'width' => 28, 'type' => 'wrap'],
            ['title' => 'Unvan / uzmanlık', 'width' => 22, 'type' => 'wrap'], ['title' => 'E-posta', 'width' => 28], ['title' => 'Telefon', 'width' => 16], ['title' => 'Ülke', 'width' => 16],
            ['title' => 'Sayfa dili', 'width' => 9], ['title' => 'Ziyaretçi konumu', 'width' => 15], ['title' => 'Kaynak (utm_source)', 'width' => 18], ['title' => 'Ortam (utm_medium)', 'width' => 16],
            ['title' => 'Kampanya (utm_campaign)', 'width' => 22], ['title' => 'Durum', 'width' => 16], ['title' => 'Not', 'width' => 30, 'type' => 'wrap'], ['title' => 'Onay metni', 'width' => 40, 'type' => 'wrap']];
        $out = [];
        foreach ($rows as $r) {
            $byLabel = [];
            foreach ($r['answers'] as $a) $byLabel[$a['label']] = feedbackAnswerText($a);
            $out[] = [(int)$r['id'], $tr($r['created_at']), $byId[(int)$r['event_id']]['title'] ?? '', ...array_map(fn($l) => $byLabel[$l] ?? '', $qLabels),
                (int)$r['follow_up'] ? 'Evet' : '', (string)$r['full_name'], (string)$r['institution'], (string)$r['specialty'], (string)$r['email'], (string)$r['phone'], $cName($r['country_code']),
                strtoupper((string)$r['lang']), $cName($r['visitor_country'] ? strtolower($r['visitor_country']) : ''), (string)$r['utm_source'], (string)$r['utm_medium'], (string)$r['utm_campaign'],
                (int)$r['follow_up'] ? (FB_STATUS[$r['status']] ?? $r['status']) : '', (string)$r['note'], (string)$r['consent']];
        }
        $fig = $figures($rows);
        $summary = [['Toplam', 'Yanıt', $fig['n']], ['Ortalama puan', $stars($fig['rating']), ''], ['NPS', $npsText($fig['nps'][0]), $fig['nps'][4]],
            ['NPS', 'Destekçi (9-10)', $fig['nps'][1]], ['NPS', 'Pasif (7-8)', $fig['nps'][2]], ['NPS', 'Eleştiren (0-6)', $fig['nps'][3]],
            ['Takip', 'Takip gerektiren', $fig['follow']], ['Takip', 'Bekleyen (yeni)', $fig['open']], ['İrtibat', 'İletişim bilgisi bırakan', $fig['contacts']]];
        foreach ($rows ? $breakdown($rows) : [] as $g => $data) foreach ($data as $k => $n) $summary[] = [['country' => 'Ülke', 'lang' => 'Dil', 'source' => 'Kaynak', 'day' => 'Gün'][$g], $g === 'day' ? date('d.m.Y', strtotime($k)) : $k, $n];
        // Choice / rating questions: count per answer
        $dist = [];
        foreach ($rows as $r) foreach ($r['answers'] as $a) {
            if (!in_array($a['type'], [...FEEDBACK_CHOICE_TYPES, 'rating', 'nps'], true)) continue;
            foreach ((array)$a['value'] as $v) { $v = (string)$v; $dist[$a['label']][$v] = ($dist[$a['label']][$v] ?? 0) + 1; }
        }
        foreach ($dist as $l => $counts) { arsort($counts); foreach ($counts as $v => $n) $summary[] = [mb_strimwidth($l, 0, 60, '…'), $v, $n]; }
        $summary[] = ['Filtre', ($event ? 'Etkinlik: ' . $event['title'] : 'Tüm etkinlikler') . ($onlyFollow ? ' · yalnız takip' : '') . ($q !== '' ? ' · arama: ' . $q : ''), ''];
        $summary[] = ['Oluşturma', date('d.m.Y H:i'), ''];
        $sheets[] = ['name' => 'Yanıtlar', 'columns' => $cols, 'rows' => $out, 'freeze_cols' => 3, 'first' => true];
        $sheets[] = ['name' => 'Özet', 'columns' => [['title' => 'Grup', 'width' => 30, 'type' => 'bold'], ['title' => 'Değer', 'width' => 48, 'type' => 'wrap'], ['title' => 'Sayı', 'width' => 10, 'type' => 'number']], 'rows' => $summary];
        $fileName = 'geri-bildirim-' . ($event ? preg_replace('/[^a-z0-9-]/', '', $event['slug']) : 'tum-etkinlikler') . '-' . date('Y-m-d');
    }
    try {
        $path = xlsx_build($sheets, 'Geri bildirimler');
    } catch (Throwable $e) {
        die('Excel oluşturulamadı: ' . $h($e->getMessage()));
    }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $fileName . '.xlsx"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store, private');
    readfile($path);
    @unlink($path);
    exit;
}

$query = http_build_query(array_filter(['event' => $eventId ?: '', 'view' => $view === 'insights' ? '' : $view, 'follow' => $onlyFollow ? 1 : '', 'q' => $q], fn($v) => $v !== ''));
$link = fn(array $over) => 'feedback.php?' . http_build_query(array_filter(array_merge(['event' => $eventId ?: '', 'view' => $view === 'insights' ? '' : $view, 'follow' => $onlyFollow ? 1 : '', 'q' => $q], $over), fn($v) => $v !== '' && $v !== null && $v !== 0));
$input = 'rounded-md border-gray-300 border px-2 py-1.5 text-sm bg-white';
$card = 'bg-white rounded-lg border border-gray-200 p-4';
$kpi = function (string $label, string $value, string $sub = '', string $color = 'text-gray-900') use ($h, $card): string {
    return '<div class="' . $card . '"><p class="text-xs text-gray-500">' . $h($label) . '</p><p class="text-2xl font-bold tabular-nums ' . $color . '">' . $value . '</p>' . ($sub !== '' ? '<p class="text-xs text-gray-500 mt-0.5">' . $sub . '</p>' : '') . '</div>';
};
$npsColor = fn($n) => $n === null ? 'text-gray-400' : ($n >= 50 ? 'text-green-700' : ($n >= 0 ? 'text-amber-600' : 'text-red-700'));
$npsBar = function (array $nps, bool $labels = true) use ($h): string {
    [$score, $p, $pa, $d, $n] = $nps;
    if (!$n) return '';
    $w = fn($x) => round($x / $n * 100, 1);
    return '<div class="flex h-2.5 rounded overflow-hidden mt-2" title="Destekçi ' . $p . ' · Pasif ' . $pa . ' · Eleştiren ' . $d . '">'
         . '<div class="bg-red-500" style="width:' . $w($d) . '%"></div><div class="bg-gray-300" style="width:' . $w($pa) . '%"></div><div class="bg-green-600" style="width:' . $w($p) . '%"></div></div>'
         . ($labels ? '<div class="flex justify-between gap-2 text-[11px] text-gray-500 mt-1"><span>Eleştiren ' . $d . '</span><span>Pasif ' . $pa . '</span><span>Destekçi ' . $p . '</span></div>'
                    : '<p class="text-[11px] text-gray-500 mt-1">' . $p . ' destekçi · ' . $d . ' eleştiren</p>');
};
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Geri bildirimler - Yönetim Paneli</title>
    <link rel="stylesheet" href="../assets/css/tailwind.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.css') ?>">
</head>
<body class="bg-gray-100 flex min-h-screen">
    <?= admin_sidebar('feedback.php') ?>
    <main class="flex-1 flex flex-col min-w-0">
        <header class="h-16 bg-white shadow-sm flex items-center px-4 md:px-8 gap-4">
            <h2 class="text-xl font-semibold text-gray-800 truncate">Geri bildirimler</h2>
            <?php if ($ready && ($view === 'contacts' ? $contacts : $rows)): ?><a href="<?= $h($link(['export' => $view === 'contacts' ? 'contacts' : 'xlsx'])) ?>" class="ml-auto inline-flex items-center gap-2 text-sm font-medium text-white bg-green-700 hover:bg-green-800 rounded-md px-3 py-2 whitespace-nowrap">Excel indir (<?= $view === 'contacts' ? count($contacts) : count($rows) ?>)</a><?php endif; ?>
        </header>
        <?= admin_mobile_nav('feedback.php') ?>

        <div class="p-4 md:p-8 flex-1 overflow-y-auto">
        <?php if (!$ready): ?>
            <div class="max-w-3xl bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm">Geri bildirimler için <code>patch_20261225_event_feedback.sql</code> yaması gerekiyor. <a href="../apply_update.php" class="underline font-medium">Güncellemeler</a> ekranından uygulayabilirsiniz.</div>
        <?php else: ?>
            <nav class="flex flex-wrap gap-2 mb-4 text-sm">
                <a href="feedback.php" class="px-3 py-1.5 rounded-md border <?= !$eventId && $view !== 'contacts' ? 'bg-gray-800 text-white border-gray-800' : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50' ?>">Genel bakış</a>
                <?php if ($eventId): ?>
                <a href="feedback.php?event=<?= $eventId ?>" class="px-3 py-1.5 rounded-md border <?= $view === 'insights' ? 'bg-gray-800 text-white border-gray-800' : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50' ?>">İçgörüler</a>
                <a href="feedback.php?event=<?= $eventId ?>&view=answers" class="px-3 py-1.5 rounded-md border <?= $view === 'answers' ? 'bg-gray-800 text-white border-gray-800' : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50' ?>">Yanıtlar</a>
                <?php endif; ?>
                <a href="feedback.php?view=contacts" class="px-3 py-1.5 rounded-md border <?= $view === 'contacts' ? 'bg-gray-800 text-white border-gray-800' : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50' ?>">İrtibat listesi</a>
                <form method="GET" class="ms-auto flex flex-wrap gap-2 items-center">
                    <?php if ($view === 'contacts'): ?><input type="hidden" name="view" value="contacts"><?php else: ?>
                    <select name="event" class="<?= $input ?> max-w-[16rem]" onchange="this.form.submit()"><option value="">Etkinlik seçin…</option>
                        <?php foreach ($events as $e): ?><option value="<?= $e['id'] ?>" <?= $eventId === $e['id'] ? 'selected' : '' ?>><?= $h(mb_strimwidth($e['title'], 0, 55, '…')) ?></option><?php endforeach; ?>
                    </select><?php if ($view === 'answers'): ?><input type="hidden" name="view" value="answers"><?php endif; ?><?php endif; ?>
                    <label class="text-xs text-gray-700 inline-flex items-center gap-1"><input type="checkbox" name="follow" value="1" <?= $onlyFollow ? 'checked' : '' ?> onchange="this.form.submit()"> Yalnız takip</label>
                    <input type="search" name="q" value="<?= $h($q) ?>" placeholder="ad, kurum, e-posta, cevap" class="<?= $input ?> w-48">
                    <button class="text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 rounded-md px-3 py-1.5">Ara</button>
                </form>
            </nav>

            <?php if ($view === 'contacts'): ?>
            <!-- ================= Contacts ================= -->
            <p class="text-sm text-gray-600 mb-4 max-w-4xl">Etkinliklerden kalıcı irtibatlar: geri bildirim formunda iletişim bilgisi bırakıp onay verenler ve özel landing kayıt formundan gelenler, e-posta (yoksa telefon) ile tek kişide birleştirilir. Tercihler sütunu kişinin seçimli sorulara verdiği son cevaplardır (format, konu, "etkinlik düzenleyelim mi").</p>
            <?php if ($contacts): ?>
            <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500"><tr><th class="px-3 py-2">Kişi</th><th class="px-3 py-2">İletişim</th><th class="px-3 py-2">Ülke</th><th class="px-3 py-2">Etkinlikler</th><th class="px-3 py-2">Tercihler</th><th class="px-3 py-2">Son temas</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                    <?php foreach ($contacts as $c): $digits = preg_replace('/\D/', '', $c['phone']); ?>
                    <tr class="align-top<?= $c['follow'] ? ' bg-amber-50/60' : '' ?>">
                        <td class="px-3 py-2 min-w-[12rem]"><b dir="auto"><?= $h($c['name']) ?></b><?php if ($c['follow']): ?> <span class="text-[11px] font-semibold text-amber-700">takip bekliyor</span><?php endif; ?>
                            <?php if ($c['specialty']): ?><br><span class="text-gray-600" dir="auto"><?= $h($c['specialty']) ?></span><?php endif; ?><?php if ($c['institution']): ?><br><span class="text-gray-600" dir="auto"><?= $h($c['institution']) ?></span><?php endif; ?></td>
                        <td class="px-3 py-2 whitespace-nowrap"><?php if ($c['email']): ?><a class="text-blue-600 hover:underline" href="mailto:<?= $h($c['email']) ?>"><?= $h($c['email']) ?></a><br><?php endif; ?><?php if ($c['phone']): ?><a class="text-gray-700 hover:underline" href="tel:<?= $h($digits) ?>" dir="ltr"><?= $h($c['phone']) ?></a><?php endif; ?></td>
                        <td class="px-3 py-2"><?= $h($cName($c['country'])) ?></td>
                        <td class="px-3 py-2 max-w-[16rem] text-xs text-gray-700"><?php foreach (array_keys($c['events']) as $t): ?><div dir="auto">· <?= $h(mb_strimwidth($t, 0, 50, '…')) ?></div><?php endforeach; ?><div class="text-gray-500 mt-0.5"><?= $c['registrations'] ? $c['registrations'] . ' kayıt' : '' ?><?= $c['registrations'] && $c['feedback'] ? ' · ' : '' ?><?= $c['feedback'] ? $c['feedback'] . ' geri bildirim' : '' ?><?= $c['rating'] !== null ? ' · ' . $c['rating'] . '★' : '' ?></div></td>
                        <td class="px-3 py-2 max-w-[22rem] text-xs text-gray-700"><?php foreach ($c['prefs'] as $l => $v): ?><div><span class="text-gray-500" dir="auto"><?= $h(mb_strimwidth($l, 0, 60, '…')) ?>:</span> <span dir="auto"><?= $h($v) ?></span></div><?php endforeach; ?></td>
                        <td class="px-3 py-2 whitespace-nowrap text-xs text-gray-600"><?= $tr($c['last'], 'd.m.Y') ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?><div class="bg-white rounded-lg border border-gray-200 p-8 text-center text-gray-500 text-sm">Henüz irtibat yok.</div><?php endif; ?>

            <?php elseif (!$eventId): ?>
            <!-- ================= Overview ================= -->
            <?php $all = $figures($rows); ?>
            <p class="text-sm text-gray-600 mb-4 max-w-4xl">Geri bildirim formu açılan tüm etkinlikler. Bir etkinliğe tıklayınca soru soru sonuçlar, yanıtlar ve takip listesi açılır. Form, etkinlik ekranındaki "Geri bildirim formu" bağlantısından açılır.</p>
            <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-5">
                <?= $kpi('Toplam yanıt', (string)$all['n']) ?>
                <?= $kpi('Ortalama puan', $stars($all['rating']), '', 'text-amber-600') ?>
                <?= $kpi('NPS', $npsText($all['nps'][0]), $all['nps'][4] ? $all['nps'][4] . ' puanlama' : '', $npsColor($all['nps'][0])) ?>
                <?= $kpi('Takip bekleyen', (string)$all['open'], $all['follow'] . ' takip gerektiren', $all['open'] ? 'text-red-700' : 'text-gray-400') ?>
                <?= $kpi('İletişim bırakan', (string)$all['contacts'], '<a class="text-blue-600 hover:underline" href="feedback.php?view=contacts">İrtibat listesi →</a>', 'text-blue-700') ?>
            </div>
            <?php if ($events): ?>
            <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500"><tr><th class="px-3 py-2">Etkinlik</th><th class="px-3 py-2">Form</th><th class="px-3 py-2 text-right">Yanıt</th><th class="px-3 py-2 text-right">Yanıt oranı</th><th class="px-3 py-2 text-right">Puan</th><th class="px-3 py-2 text-right">NPS</th><th class="px-3 py-2 text-right">Takip</th><th class="px-3 py-2"></th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                    <?php foreach ($events as $e):
                        $f = getEventFeedbackForm($e['id']);
                        $er = array_filter($rows, fn($r) => (int)$r['event_id'] === $e['id']);
                        $fg = $figures($er);
                        [$bn, $bl] = $base($e['id'], $f);
                        $st = $f ? (!$f['is_enabled'] ? 'Kapalı' : ['open' => 'Yanıt alıyor', 'soon' => 'Açılacak', 'closed' => 'Süresi doldu'][feedbackState($f, $e)]) : 'Silinmiş';
                    ?>
                    <tr class="align-top">
                        <td class="px-3 py-2 max-w-[20rem]"><a href="feedback.php?event=<?= $e['id'] ?>" class="font-semibold text-blue-700 hover:underline" dir="auto"><?= $h($e['title']) ?></a><br><span class="text-xs text-gray-500"><?= $e['start'] ? $fmtDay($e['start']) : 'Tarihsiz' ?><?= $f ? ' · ' . strtoupper($f['form_type']) : '' ?></span></td>
                        <td class="px-3 py-2 text-xs whitespace-nowrap <?= $st === 'Yanıt alıyor' ? 'text-green-700 font-semibold' : 'text-gray-600' ?>"><?= $st ?></td>
                        <td class="px-3 py-2 text-right tabular-nums font-semibold"><?= $fg['n'] ?></td>
                        <td class="px-3 py-2 text-right tabular-nums text-gray-700"><?= $bn ? '%' . round($fg['n'] / $bn * 100) . '<br><span class="text-[11px] text-gray-500">' . $bn . ' ' . $bl . '</span>' : '—' ?></td>
                        <td class="px-3 py-2 text-right tabular-nums"><?= $stars($fg['rating']) ?></td>
                        <td class="px-3 py-2 text-right tabular-nums font-semibold <?= $npsColor($fg['nps'][0]) ?>"><?= $npsText($fg['nps'][0]) ?></td>
                        <td class="px-3 py-2 text-right tabular-nums"><?= $fg['open'] ? '<a class="text-red-700 font-semibold hover:underline" href="feedback.php?event=' . $e['id'] . '&view=answers&follow=1">' . $fg['open'] . ' bekliyor</a>' : '<span class="text-gray-400">' . $fg['follow'] . '</span>' ?></td>
                        <td class="px-3 py-2 text-right whitespace-nowrap"><a class="text-xs text-gray-600 hover:underline" href="event_feedback.php?id=<?= $e['id'] ?>">Form ayarları</a></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?><div class="bg-white rounded-lg border border-gray-200 p-8 text-center text-gray-500 text-sm">Henüz geri bildirim formu açılmış etkinlik yok. <a class="text-blue-600 underline" href="events.php">Etkinlikler</a> listesinde bir etkinliğin "Geri bildirim" bağlantısından başlayabilirsiniz.</div><?php endif; ?>

            <?php elseif ($view === 'insights'): ?>
            <!-- ================= One event: insights ================= -->
            <?php $fg = $figures($rows); [$bn, $bl] = $base($eventId, $form); $by = $breakdown($rows); ?>
            <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1 mb-4">
                <h3 class="text-lg font-semibold text-gray-900" dir="auto"><?= $h($event['title']) ?></h3>
                <span class="text-sm text-gray-500"><?= $event['start'] ? $fmtDay($event['start']) : '' ?><?= $form ? ' · ' . strtoupper($form['form_type']) . ' formu' : '' ?></span>
                <span class="ms-auto text-sm"><a class="text-gray-600 hover:underline" href="event_feedback.php?id=<?= $eventId ?>">Form ayarları</a><?php if ($form): ?> · <a class="text-blue-600 hover:underline" target="_blank" href="<?= $h(feedbackUrl($event) . '?preview=1') ?>">Formu gör ↗</a><?php endif; ?></span>
            </div>
            <div class="grid grid-cols-2 lg:grid-cols-6 gap-3 mb-5">
                <?= $kpi('Yanıt', (string)$fg['n'], $onlyFollow ? 'yalnız takip' : '') ?>
                <?= $kpi('Yanıt oranı', $bn ? '%' . round($fg['n'] / $bn * 100) : '—', $bn ? $bn . ' ' . $bl : '<a class="text-blue-600 hover:underline" href="event_feedback.php?id=' . $eventId . '">sayı girin</a>') ?>
                <?= $kpi('Ortalama puan', $stars($fg['rating']), '', 'text-amber-600') ?>
                <div class="<?= $card ?>"><p class="text-xs text-gray-500">NPS</p><p class="text-2xl font-bold tabular-nums <?= $npsColor($fg['nps'][0]) ?>"><?= $npsText($fg['nps'][0]) ?></p><?= $npsBar($fg['nps'], false) ?></div>
                <?= $kpi('Takip bekleyen', (string)$fg['open'], $fg['follow'] ? '<a class="text-blue-600 hover:underline" href="' . $h($link(['view' => 'answers', 'follow' => 1])) . '">' . $fg['follow'] . ' takip →</a>' : '', $fg['open'] ? 'text-red-700' : 'text-gray-400') ?>
                <?= $kpi('İletişim bırakan', (string)$fg['contacts'], $fg['n'] ? '%' . round($fg['contacts'] / $fg['n'] * 100) . ' yanıtın' : '', 'text-blue-700') ?>
            </div>

            <?php if (!$rows): ?>
            <div class="bg-white rounded-lg border border-gray-200 p-8 text-center text-gray-500 text-sm"><?= $q !== '' || $onlyFollow ? 'Bu filtreye uyan yanıt yok.' : 'Henüz yanıt yok. Form linkini katılımcılarla paylaştığınızda sonuçlar burada görünür.' ?></div>
            <?php else: ?>
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-3 mb-5">
                <?php $no = 0; foreach ($questionStats as $s): $no++; ?>
                <section class="<?= $card ?><?= in_array($s['type'], ['text', 'textarea'], true) ? ' lg:col-span-2' : '' ?>">
                    <div class="flex items-start gap-3 mb-3"><h4 class="text-sm font-semibold text-gray-800 flex-1" dir="auto"><?= $no ?>. <?= $h($s['label']) ?></h4><span class="text-xs text-gray-500 whitespace-nowrap"><?= $s['answered'] ?> yanıt · <?= $h(FEEDBACK_QUESTION_TYPES[$s['type']] ?? $s['type']) ?></span></div>
                    <?php if ($s['type'] === 'rating'): ?>
                        <p class="text-3xl font-bold text-amber-600 tabular-nums mb-2"><?= $stars($s['avg']) ?></p>
                        <?php foreach ($s['counts'] as $k => $n): ?><div class="flex items-center gap-2 text-sm"><span class="w-20 text-amber-500 whitespace-nowrap"><?= str_repeat('★', $k) ?></span><div class="flex-1 h-2 rounded bg-gray-100"><div class="h-2 rounded bg-amber-400" style="width:<?= $s['answered'] ? round($n / $s['answered'] * 100) : 0 ?>%"></div></div><b class="w-14 text-right tabular-nums"><?= $n ?> <span class="text-gray-400 font-normal"><?= $s['answered'] ? '%' . round($n / $s['answered'] * 100) : '' ?></span></b></div><?php endforeach; ?>
                    <?php elseif ($s['type'] === 'nps'): $mx = max(1, max($s['counts'])); ?>
                        <p class="text-3xl font-bold tabular-nums <?= $npsColor($s['nps'][0]) ?>">NPS <?= $npsText($s['nps'][0]) ?></p>
                        <div class="flex items-end gap-1 h-24 mt-3"><?php foreach ($s['counts'] as $k => $n): ?><div class="flex-1 flex flex-col items-center justify-end h-full" title="<?= $k ?>: <?= $n ?>"><span class="text-[10px] text-gray-500"><?= $n ?: '' ?></span><div class="w-full rounded-t <?= $k >= 9 ? 'bg-green-600' : ($k >= 7 ? 'bg-gray-300' : 'bg-red-400') ?>" style="height:<?= max(2, round($n / $mx * 80)) ?>%"></div></div><?php endforeach; ?></div>
                        <div class="flex gap-1 text-[10px] text-gray-500 mt-1"><?php for ($k = 0; $k <= 10; $k++): ?><span class="flex-1 text-center"><?= $k ?></span><?php endfor; ?></div>
                        <?= $npsBar($s['nps']) ?>
                    <?php elseif (in_array($s['type'], FEEDBACK_CHOICE_TYPES, true)): ?>
                        <?= $bar($s['counts'], 20, max(1, $s['answered'])) ?>
                        <?php if (in_array(true, $s['flags'], true)): ?><p class="mt-2 text-xs text-amber-700">Takip işaretli seçenekler: <?= $h(implode(', ', array_values(array_filter($s['options'], fn($o, $i) => !empty($s['flags'][$i]), ARRAY_FILTER_USE_BOTH)))) ?></p><?php endif; ?>
                        <?php if ($s['type'] === 'multi'): ?><p class="mt-1 text-[11px] text-gray-500">Yüzdeler bu soruyu yanıtlayanlara göre; bir kişi birden fazla seçebilir.</p><?php endif; ?>
                    <?php else: ?>
                        <?php if (!$s['texts']): ?><p class="text-sm text-gray-400">Yanıt yok</p><?php else: ?>
                        <ul class="space-y-2">
                            <?php foreach ($s['texts'] as $i => $t): ?>
                            <?php if ($i === 6): ?></ul><details class="mt-2"><summary class="text-sm text-blue-700 cursor-pointer">Tümünü göster (<?= count($s['texts']) ?>)</summary><ul class="space-y-2 mt-2"><?php endif; ?>
                            <li class="text-sm border-s-4 border-blue-100 ps-3"><p class="whitespace-pre-line text-gray-800" dir="auto"><?= $h($t['v']) ?></p><p class="text-[11px] text-gray-500 mt-0.5"><?= $tr($t['r']['created_at'], 'd.m.Y') ?><?= $t['r']['full_name'] ? ' · ' . $h($t['r']['full_name']) : '' ?><?= $t['r']['institution'] ? ' · ' . $h($t['r']['institution']) : '' ?><?= $t['r']['rating'] !== null ? ' · ' . (int)$t['r']['rating'] . '★' : '' ?></p></li>
                            <?php endforeach; ?>
                        </ul><?php if (count($s['texts']) > 6): ?></details><?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
                <?php endforeach; ?>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-3 mb-5">
                <div class="<?= $card ?>"><h4 class="text-sm font-semibold text-gray-800 mb-3">Ülkeye göre</h4><?= $bar($by['country']) ?></div>
                <div class="<?= $card ?>"><h4 class="text-sm font-semibold text-gray-800 mb-3">Kaynağa göre (QR, e-posta…)</h4><?= $bar($by['source']) ?></div>
                <div class="<?= $card ?>"><h4 class="text-sm font-semibold text-gray-800 mb-3">Güne göre</h4>
                    <?php $mxd = max($by['day']); ?>
                    <div class="flex items-end gap-1 h-24"><?php foreach (array_slice($by['day'], -30, null, true) as $d => $n): ?><div class="flex-1 min-w-[4px] bg-blue-500 rounded-t" style="height:<?= max(4, round($n / $mxd * 100)) ?>%" title="<?= date('d.m.Y', strtotime($d)) ?>: <?= $n ?>"></div><?php endforeach; ?></div>
                    <p class="text-xs text-gray-500 mt-2"><?= date('d.m', strtotime(array_key_first($by['day']))) ?> – <?= date('d.m.Y', strtotime(array_key_last($by['day']))) ?> · dil: <?= $h(implode(', ', array_map(fn($k, $n) => $k . ' ' . $n, array_keys($by['lang']), $by['lang']))) ?></p></div>
            </div>
            <?php endif; ?>

            <?php else: ?>
            <!-- ================= One event: answers ================= -->
            <h3 class="text-lg font-semibold text-gray-900 mb-1" dir="auto"><?= $h($event['title']) ?></h3>
            <p class="text-sm text-gray-600 mb-4">Saatler İstanbul saatidir. Takip gerektiren yanıtlar (uzmanla görüşmek isteyenler ve takip işaretli cevabı seçenler) sarı ile işaretlidir; durumunu ve notunu buradan güncelleyin.</p>
            <?php if ($rows): ?>
            <div class="space-y-3">
                <?php foreach ($rows as $r): $digits = preg_replace('/\D/', '', (string)$r['phone']); $fu = (int)$r['follow_up'] === 1; ?>
                <article class="bg-white rounded-lg border <?= $fu ? 'border-amber-300' : 'border-gray-200' ?> p-4">
                    <div class="flex flex-wrap items-start gap-x-6 gap-y-2">
                        <div class="min-w-[12rem]">
                            <p class="text-xs text-gray-500"><?= $tr($r['created_at']) ?> · <?= $h(strtoupper((string)$r['lang'])) ?> · <?= $h($source($r)) ?></p>
                            <?php if ($r['full_name'] || $r['email'] || $r['phone']): ?>
                            <p class="mt-1"><b dir="auto"><?= $h($r['full_name']) ?></b><?php if ($r['specialty']): ?> · <span class="text-gray-600" dir="auto"><?= $h($r['specialty']) ?></span><?php endif; ?></p>
                            <?php if ($r['institution']): ?><p class="text-sm text-gray-600" dir="auto"><?= $h($r['institution']) ?><?= $r['country_code'] ? ' · ' . $h($cName($r['country_code'])) : '' ?></p><?php endif; ?>
                            <p class="text-sm"><?php if ($r['email']): ?><a class="text-blue-600 hover:underline" href="mailto:<?= $h($r['email']) ?>"><?= $h($r['email']) ?></a><?php endif; ?><?php if ($r['phone']): ?> · <a class="text-gray-700 hover:underline" href="tel:<?= $h($digits) ?>" dir="ltr"><?= $h($r['phone']) ?></a><?php if (strlen($digits) >= 8): ?> · <a class="text-green-700 hover:underline" target="_blank" rel="noopener" href="https://wa.me/<?= $h($digits) ?>">WA</a><?php endif; ?><?php endif; ?></p>
                            <?php else: ?><p class="mt-1 text-sm text-gray-500 italic">İsimsiz yanıt</p><?php endif; ?>
                        </div>
                        <dl class="flex-1 min-w-[16rem] text-sm text-gray-800 space-y-1">
                            <?php foreach ($r['answers'] as $a): ?><div><dt class="inline text-gray-500" dir="auto"><?= $h($a['label']) ?>:</dt> <dd class="inline whitespace-pre-line font-medium" dir="auto"><?= $a['type'] === 'rating' ? str_repeat('★', (int)$a['value']) . '<span class="text-gray-300">' . str_repeat('★', 5 - (int)$a['value']) . '</span>' : $h(feedbackAnswerText($a)) ?></dd></div><?php endforeach; ?>
                        </dl>
                    </div>
                    <form method="POST" class="mt-3 pt-3 border-t border-gray-100 flex flex-wrap gap-1 items-center">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= $h($query) ?>">
                        <?php if ($fu): ?>
                        <span class="text-xs font-semibold text-amber-700 me-2">Takip</span>
                        <input type="text" name="note" value="<?= $h($r['note']) ?>" placeholder="Not" class="<?= $input ?> flex-1 min-w-[10rem]">
                        <?php foreach (FB_STATUS as $k => $l): ?><button name="action" value="<?= $k ?>" class="text-xs rounded px-2 py-1 border <?= $r['status'] === $k ? 'bg-gray-800 text-white border-gray-800' : 'border-gray-300 text-gray-700 hover:bg-gray-50' ?>"><?= $l ?></button><?php endforeach; ?>
                        <?php if (trim((string)$r['mail_error']) !== ''): ?><span class="text-xs text-red-700" title="<?= $h($r['mail_error']) ?>">E-posta gitmedi</span><?php endif; ?>
                        <?php endif; ?>
                        <button name="action" value="delete" class="text-xs text-red-700 hover:underline ms-auto" onclick="return confirm('Bu yanıt kalıcı olarak silinsin mi?')">Sil</button>
                    </form>
                </article>
                <?php endforeach; ?>
            </div>
            <?php else: ?><div class="bg-white rounded-lg border border-gray-200 p-8 text-center text-gray-500 text-sm"><?= $q !== '' || $onlyFollow ? 'Bu filtreye uyan yanıt yok.' : 'Henüz yanıt yok.' ?></div><?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </main>
</body>
</html>
