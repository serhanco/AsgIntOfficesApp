    </main>

    <footer class="site-footer mt-auto" data-track-area="footer">
        <div class="wrap py-14 md:py-16 grid gap-10 md:grid-cols-12">
            <div class="md:col-span-5 text-center md:text-start">
                <img class="h-7 w-auto mx-auto md:mx-0 mb-5" src="<?= getBaseUrl() ?>/assets/images/acibadem-white-logo.webp" alt="Acıbadem" width="175" height="28" loading="lazy">
                <p class="text-sm font-semibold text-white/90"><?= __('site_name') ?></p>
                <p class="text-sm mt-1">acibadem.world</p>
                <?php $hqWaDigits = phoneDigits(hqWhatsapp()); $hqTel = hqPhone(); // numbers and switches: Ayarlar ?>
                <?php if (footerWhatsappEnabled() || $hqTel !== ''): ?>
                <div class="mt-6 flex flex-wrap justify-center md:justify-start gap-2" data-track-owner="hq">
                    <?php if (footerWhatsappEnabled()): // Ayarlar switch, off by default ?>
                    <a href="https://wa.me/<?= e($hqWaDigits) ?>" target="_blank" rel="noopener noreferrer" class="btn btn--sm bg-wa/15 text-[#7ef0a8] hover:!bg-wa hover:!text-white">
                        <i class="ph-fill ph-whatsapp-logo" aria-hidden="true"></i><?= __('js_whatsapp') ?>
                    </a>
                    <?php endif; ?>
                    <?php if ($hqTel !== ''): ?>
                    <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $hqTel)) ?>" class="btn btn--sm bg-white/5 text-white border-white/15 hover:!bg-white/15">
                        <i class="ph-fill ph-phone" aria-hidden="true"></i><?= __('js_call') ?>
                    </a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="md:col-span-3 text-center md:text-start">
                <h3 class="footer-h"><?= __('footer_quick_links') ?></h3>
                <ul class="space-y-2.5 text-sm">
                    <li><a href="<?= getBaseUrl() ?>/"><?= __('footer_home') ?></a></li>
                    <li><a href="<?= getBaseUrl() ?>/offices"><?= __('nav_all_offices') ?></a></li>
                    <li><a href="<?= getBaseUrl() ?>/map"><?= __('nav_map') ?></a></li>
                    <li><a href="<?= getBaseUrl() ?>/nearest"><?= __('nav_nearest') ?></a></li>
                    <li><a href="<?= getBaseUrl() ?>/events"><?= __('nav_events') ?></a></li>
                    <li><a href="<?= getBaseUrl() ?>/contracted-institutions"><?= __('inst_title') ?></a></li>
                    <li><a href="<?= e(partnerUrl('london')) ?>" target="_blank" rel="noopener noreferrer"><?= __('footer_partner') ?></a></li>
                    <li><a href="https://www.acibadem.com.tr/acibademonline/#/login" target="_blank" rel="noopener noreferrer">Acıbadem Online</a></li>
                </ul>
            </div>

            <div class="md:col-span-4 text-center md:text-start">
                <h3 class="footer-h"><?= __('footer_contact') ?></h3>
                <ul class="space-y-3 text-sm" data-track-owner="hq">
                    <?php if (footerWhatsappEnabled()): ?>
                    <li><a href="https://wa.me/<?= e($hqWaDigits) ?>" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2.5"><i class="ph-fill ph-whatsapp-logo text-lg text-[#4ee38a]" aria-hidden="true"></i><span dir="ltr"><?= e(hqWhatsapp()) ?></span></a></li>
                    <?php endif; ?>
                    <?php if ($hqTel !== ''): ?>
                    <li><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $hqTel)) ?>" class="inline-flex items-center gap-2.5"><i class="ph-fill ph-phone text-lg text-aqua" aria-hidden="true"></i><span dir="ltr"><?= e($hqTel) ?></span></a></li>
                    <?php endif; ?>
                    <li><a href="mailto:<?= e(HQ_EMAIL) ?>" class="inline-flex items-center gap-2.5"><i class="ph-fill ph-envelope-simple text-lg text-aqua" aria-hidden="true"></i><span dir="ltr"><?= e(HQ_EMAIL) ?></span></a></li>
                    <li class="inline-flex items-start gap-2.5 text-start"><i class="ph-fill ph-map-pin text-lg text-aqua flex-shrink-0" aria-hidden="true"></i><span dir="ltr"><?= e(HQ_ADDRESS) ?></span></li>
                </ul>
            </div>
        </div>

        <div class="border-t border-white/10">
            <div class="wrap py-5 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs">
                <p><?= __('footer_copyright') ?><?php if (showConsentUi()): ?> · <a href="#" data-consent-open class="underline underline-offset-2"><?= __('cookie_manage') ?></a><?php endif; ?></p>
                <p class="flex items-center gap-4">
                    <a href="<?= getBaseUrl() ?>/sitemap" class="inline-flex items-center gap-1 opacity-70"><i class="ph-fill ph-tree-structure" aria-hidden="true"></i> <?= __('sitemap_title') ?></a>
                    <a href="<?= getBaseUrl() ?>/api" class="inline-flex items-center gap-1 opacity-70"><i class="ph-fill ph-code" aria-hidden="true"></i> API</a>
                </p>
            </div>
        </div>
    </footer>
    <?php require __DIR__ . '/../consent-banner.php'; ?>
    <?= customCode('footer_code') ?>
</body>
</html>
