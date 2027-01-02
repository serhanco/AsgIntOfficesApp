<?php
/**
 * "SSS" box of the office edit screen: which questions this office shows, in which order, and why the others
 * are not shown. Buttons post to admin/office_faq.php (hide here / show again / add to this office / remove).
 * Included by admin/office_edit.php once the FAQ patch is applied. Needs: $is_edit, $id, $office.
 */
require_once __DIR__ . '/../../includes/faq.php';
if (!faqReady()) return;
$faqAllItems = faqAll(false);
$faqRows = $is_edit ? faqForOffice($office, FAQ_SOURCE_LANG, true, false) : [];
$faqLive = siteSetting('faq_source') === 'db';
$faqShown = array_values(array_filter($faqRows, fn($r) => $r['shown'] && (int)$faqAllItems[$r['id']]['is_active']));
$faqOriginLabel = ['office' => 'Bu ofise özel', 'country' => 'Ülkeye özel', 'all' => 'Tüm ofisler'];
$faqBtn = 'text-xs font-medium px-2.5 py-1 rounded-md border border-gray-300 bg-white hover:bg-gray-50 text-gray-700';
?>
<section id="sss" class="mt-6 bg-white rounded-lg shadow-sm border border-gray-200 p-6">
    <div class="flex flex-wrap items-baseline justify-between gap-2 border-b pb-2 mb-4">
        <h3 class="text-lg font-medium text-gray-900">SSS (sık sorulan sorular)</h3>
        <?php if ($is_edit): ?><span class="text-sm text-gray-500"><?= count($faqShown) ?> soru yayında</span><?php endif; ?>
    </div>

    <?php if (!$is_edit): ?>
        <p class="text-sm text-gray-500">Soruları görmek için önce ofisi kaydedin.</p>
    <?php else: ?>
    <p class="text-sm text-gray-600">
        Ofis sayfasında sorular bu sırayla çıkar: önce bu ofise özel, sonra ülkeye özel, sonra tüm ofislerdeki sorular.
        Soruların metni ve genel ayarları <a href="faq.php" class="text-blue-600 underline">SSS</a> sayfasında.
        <?php if (!$faqLive): ?><br><span class="text-amber-700">Site şu an dil dosyalarındaki eski 5 soruyu gösteriyor; bu liste SSS sayfasında "Sitede bu listeyi göster" açılınca geçerli olur.</span><?php endif; ?>
        <a href="../office/<?= htmlspecialchars((string)$office['slug']) ?>?faq=db" target="_blank" class="text-blue-600 underline">Önizleme ↗</a>
    </p>

    <ol class="mt-4 divide-y divide-gray-100 border border-gray-200 rounded-md">
        <?php if (!$faqRows): ?><li class="px-4 py-3 text-sm text-gray-500">Henüz soru yok. SSS sayfasından hazır soru setini yükleyebilirsiniz.</li><?php endif; ?>
        <?php foreach ($faqRows as $r):
            $it = $faqAllItems[$r['id']];
            $draft = !(int)$it['is_active'];
            $hiddenHere = in_array((int)$id, $it['hide_offices'], true);
            $addedHere = in_array((int)$id, $it['show_offices'], true); ?>
        <li class="px-4 py-3 flex flex-wrap gap-3 items-start <?= $r['shown'] && !$draft ? '' : 'bg-gray-50' ?>">
            <div class="flex-1 min-w-[14rem]">
                <div class="text-sm <?= $r['shown'] && !$draft ? 'text-gray-900' : 'text-gray-500' ?>">
                    <?php if ($r['short']): ?><span class="inline-block text-xs font-semibold px-1.5 rounded <?= $r['short'] === 'yes' ? 'bg-green-100 text-green-800' : 'bg-gray-200 text-gray-700' ?>"><?= $r['short'] === 'yes' ? 'Evet' : 'Hayır' ?></span><?php endif; ?>
                    <a href="faq_edit.php?id=<?= (int)$r['id'] ?>" class="hover:text-blue-700"><?= htmlspecialchars($r['question'] !== '' ? $r['question'] : $it['code']) ?></a>
                </div>
                <div class="text-xs mt-0.5 space-x-2">
                    <?php if ($r['shown']): ?>
                        <span class="text-gray-500"><?= $faqOriginLabel[$r['origin']] ?? '' ?><?= $r['replaces'] ? ' · ülke versiyonu' : '' ?></span>
                    <?php else: ?>
                        <span class="text-gray-500">Görünmüyor: <?= htmlspecialchars(faqWhyLabel($r['why'])) ?></span>
                    <?php endif; ?>
                    <?php if ($draft): ?><span class="text-amber-700">taslak</span><?php endif; ?>
                </div>
            </div>
            <form method="POST" action="office_faq.php" class="flex gap-2 shrink-0">
                <?= csrf_field() ?>
                <input type="hidden" name="office_id" value="<?= (int)$id ?>">
                <input type="hidden" name="faq_id" value="<?= (int)$r['id'] ?>">
                <?php if ($hiddenHere): ?>
                    <button type="submit" name="do" value="unhide" class="<?= $faqBtn ?>">Tekrar göster</button>
                <?php elseif ($addedHere): ?>
                    <button type="submit" name="do" value="remove" class="<?= $faqBtn ?>">Bu ofisten çıkar</button>
                <?php elseif ($r['shown']): ?>
                    <button type="submit" name="do" value="hide" class="<?= $faqBtn ?>">Bu ofiste gizle</button>
                <?php elseif ($r['why'] === 'not_targeted'): ?>
                    <button type="submit" name="do" value="add" class="<?= $faqBtn ?>">Bu ofise ekle</button>
                <?php endif; ?>
            </form>
        </li>
        <?php endforeach; ?>
    </ol>
    <p class="mt-3 text-sm"><a href="faq_edit.php?office=<?= (int)$id ?>" class="text-blue-600 underline">+ Sadece bu ofise özel yeni soru</a></p>
    <?php endif; ?>
</section>
