<?php
/**
 * Buttons of the "SSS" box on the office edit screen (admin/includes/office_faq_box.php).
 * do=hide    do not show this question at this office
 * do=unhide  show it here again
 * do=add     show a question meant for selected places at this office too
 * do=remove  take this office out of the question's places
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/faq.php';
require_admin_login();

$officeId = (int)($_POST['office_id'] ?? 0);
$faqId = (int)($_POST['faq_id'] ?? 0);
$do = (string)($_POST['do'] ?? '');
$back = 'office_edit.php?id=' . $officeId . '#sss';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !faqReady() || $officeId <= 0 || $faqId <= 0) { header('Location: ' . ($officeId > 0 ? $back : 'offices.php')); exit; }

$db = getDb();
$st = $db->prepare("SELECT (SELECT COUNT(*) FROM offices WHERE id = ?) + (SELECT COUNT(*) FROM faq_items WHERE id = ?)");
$st->execute([$officeId, $faqId]);
if ((int)$st->fetchColumn() !== 2) { header('Location: ' . $back); exit; }

$drop = fn(string $mode) => $db->prepare("DELETE FROM faq_targets WHERE faq_id = ? AND office_id = ? AND mode = ?")->execute([$faqId, $officeId, $mode]);
$put = fn(string $mode) => $db->prepare("INSERT INTO faq_targets (faq_id, office_id, country_code, mode) VALUES (?, ?, NULL, ?)")->execute([$faqId, $officeId, $mode]);

if ($do === 'hide') { $drop('hide'); $put('hide'); }
elseif ($do === 'unhide') { $drop('hide'); }
elseif ($do === 'add') { $drop('hide'); $drop('show'); $put('show'); }
elseif ($do === 'remove') { $drop('show'); }

header('Location: ' . $back);
exit;
