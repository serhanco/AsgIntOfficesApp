<?php
/**
 * Feedback form of one event (/event/{slug}/feedback): questions set per event in the admin
 * (Etkinlikler → Geri bildirim formu), answers posted to /api/event-feedback (event_feedback_submit.php).
 * Shared with attendees or invitees (QR at the venue, mail, WhatsApp); kept out of search results.
 * Admins can look at a switched-off or closed form with ?preview=1.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/v2/events-ui.php';

$slug = preg_replace('/[^a-z0-9-]/', '', (string)($_GET['slug'] ?? ''));
$event = $slug !== '' ? getEventBySlug($slug) : null;
$adminLook = isAdminVisitor();
if (!$event && $slug !== '' && $adminLook && eventsReady()) {
    foreach (getEvents(false, 'all') as $ev) if ($ev['slug'] === $slug) $event = $ev;
}
$form = $event && feedbackReady() ? getEventFeedbackForm((int)$event['id']) : null;
$preview = $adminLook && isset($_GET['preview']);
if (!$event || !$form || !$form['questions'] || (!$form['is_enabled'] && !$preview)) {
    if ($event) { header('Location: ' . $event['url'], true, 302); exit; }
    require __DIR__ . '/404.php';
    exit;
}
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

// Same language as the questions (the event's own) unless the visitor picked one; the language menu still switches
if (empty($GLOBALS['lang_chosen'])) setPageLang($event['content_lang']);
$lang = $GLOBALS['current_lang'] ?? 'en';

$state = feedbackState($form, $event);
$showForm = $state === 'open' || $preview;
[$openOn, $closeOn] = feedbackWindow($form, $event);
$modes = feedbackFieldModes($form);
$contactMode = feedbackContactMode($form);
$cLang = e(LANGUAGES[$event['content_lang']]['html'] ?? 'en');
$cDir = textDir($event['title'] . ' ' . implode(' ', array_column($form['questions'], 'label')));
$cAttr = ' lang="' . $cLang . '" dir="' . $cDir . '"';
$visitorCc = strtolower((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''));
$contact = eventContact($event, $visitorCc);
$sent = ($_GET['gonderildi'] ?? '') === '1';
$failed = ($_GET['gonderildi'] ?? '') === '0';

$pageTitle = __('fb_kicker') . ': ' . $event['title'];
$currentPage = 'events';
$pageTemplate = 'event_feedback';
$trackContext = measureEventFields($event);
$noIndex = true;
$metaDescription = __('fb_intro');
if ($event['image_url']) $ogImage = imageUrl($event['image_url']);
$extraHead = '<link rel="stylesheet" href="' . asset('assets/css/feedback.css') . '">';
require __DIR__ . '/includes/v2/header.php';

$title = trim((string)$form['title']);
$intro = trim((string)$form['intro']);
$req = fn(string $mode) => $mode === 'required' ? ' required' : '';
$mark = fn(string $mode) => $mode === 'required' ? ' *' : ' <em>' . e(__('lp_optional')) . '</em>';
?>
<?php if ($preview && (!$form['is_enabled'] || $state !== 'open')): ?><div style="background:#fef3c7;color:#92400e;text-align:center;padding:8px 16px;font:600 14px/1.4 system-ui,sans-serif" dir="ltr" lang="tr">Önizleme: bu form <?= !$form['is_enabled'] ? 'kapalı' : ($state === 'soon' ? 'henüz açılmadı' : 'süresi doldu') ?>, ziyaretçiler göremez.</div><?php endif; ?>
<div class="ev-theme"<?= trackAttrs(measureEventFields($event)) ?>>
<section class="page-head">
    <div class="wrap wrap--narrow py-8 sm:py-12">
        <a href="<?= e($event['url']) ?>" class="rise inline-flex items-center gap-2 text-sm font-semibold text-[#9fc6f5] hover:text-white transition-colors">
            <i class="ph ph-arrow-left arrow-back" aria-hidden="true"></i><?= __('fb_event_link') ?>
        </a>
        <p class="rise mt-5 text-xs font-bold uppercase tracking-wider text-aqua" style="--d:.04s"><?= __('fb_kicker') ?></p>
        <h1 class="rise mt-2 text-2xl sm:text-4xl font-extrabold leading-tight" style="--d:.08s"<?= $title !== '' ? $cAttr : '' ?>><?= e($title !== '' ? $title : __('fb_title')) ?></h1>
        <p class="rise mt-3 text-[#cfdcef] text-base sm:text-lg" style="--d:.12s"><bdi<?= $cAttr ?>><?= e($event['title']) ?></bdi><?php if ($event['start']): ?> · <?= v2DateText($event['start'], $event['end']) ?><?php endif; ?></p>
    </div>
</section>

<div class="wrap wrap--narrow py-8 sm:py-12">
<?php if (!$showForm):
    $ctel = $contact['phone'] !== '' ? 'tel:' . preg_replace('/[^0-9+]/', '', $contact['phone']) : '';
?>
    <section class="card p-6 sm:p-8 text-center">
        <span class="fb-icon"><i class="ph-fill <?= $state === 'soon' ? 'ph-hourglass-medium' : 'ph-lock-simple' ?>" aria-hidden="true"></i></span>
        <h2 class="mt-4 text-xl sm:text-2xl font-extrabold text-navy"><?= __($state === 'soon' ? 'fb_soon_h' : 'fb_closed_h') ?></h2>
        <p class="mt-2 text-muted"><?= $state === 'soon' ? sprintf(e(__('fb_soon_p')), v2DateText($openOn, null)) : e(__('fb_closed_p')) ?></p>
        <div class="mt-6 flex flex-wrap justify-center gap-2">
            <?php if ($ctel): ?><a href="<?= e($ctel) ?>" class="btn btn--sm btn--line"><i class="ph-fill ph-phone" aria-hidden="true"></i><?= __('js_call') ?></a><?php endif; ?>
            <?php if ($contact['email'] !== ''): ?><a href="mailto:<?= e($contact['email']) ?>" class="btn btn--sm btn--line"><i class="ph-fill ph-envelope-simple" aria-hidden="true"></i><?= __('js_email') ?></a><?php endif; ?>
            <a href="<?= e($event['url']) ?>" class="btn btn--sm btn--primary"><?= __('fb_event_link') ?></a>
        </div>
    </section>
<?php else: ?>
    <div class="fb-done card p-6 sm:p-10 text-center<?= $sent ? '' : ' hidden' ?>" data-fb-done role="status" tabindex="-1">
        <span class="fb-icon fb-icon--ok"><i class="ph-fill ph-check-circle" aria-hidden="true"></i></span>
        <h2 class="mt-4 text-2xl font-extrabold text-navy"><?= __('fb_ok_h') ?></h2>
        <p class="mt-2 text-muted"><?= __('fb_ok_p') ?></p>
        <div class="mt-6 flex flex-wrap justify-center gap-2">
            <a href="<?= e($event['url']) ?>" class="btn btn--sm btn--line"><?= __('fb_event_link') ?></a>
            <a href="<?= getBaseUrl() ?>/events" class="btn btn--sm btn--primary"><?= __('events_upcoming') ?></a>
        </div>
    </div>

    <form class="fb-form card p-5 sm:p-8<?= $sent ? ' hidden' : '' ?>" method="post" action="<?= e(rtrim((string)parse_url(getBaseUrl(), PHP_URL_PATH), '/')) ?>/api/event-feedback" data-fb-form novalidate
          data-slug="<?= e($event['slug']) ?>" data-type="<?= e($form['form_type']) ?>" data-track-audience="<?= e($event['audience']) ?>">
        <p class="text-ink leading-relaxed"<?= $intro !== '' ? $cAttr : '' ?>><?= nl2br(e($intro !== '' ? $intro : __('fb_intro'))) ?></p>
        <p class="fb-note hidden" data-fb-again><i class="ph-fill ph-info" aria-hidden="true"></i><?= __('fb_already') ?></p>
        <input type="hidden" name="event" value="<?= e($event['slug']) ?>">
        <input type="hidden" name="page_lang" value="<?= e($lang) ?>">
        <?php foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $u): ?><input type="hidden" name="<?= $u ?>" value="<?= e(mb_substr((string)($_GET[$u] ?? ''), 0, 150)) ?>" data-utm="<?= $u ?>"><?php endforeach; ?>
        <div class="fb-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <div class="fb-err<?= $failed ? '' : ' hidden' ?>" data-fb-err role="alert"><?= e(__('lp_err')) ?></div>

        <h2 class="fb-h"><?= __('fb_your_view') ?></h2>
        <?php foreach ($form['questions'] as $n => $q):
            $qn = 'q[' . $q['id'] . ']';
            $qr = $q['required'] ? ' required' : '';
            $lbl = '<span' . $cAttr . '>' . e($q['label']) . '</span>' . ($q['required'] ? ' *' : ' <em>' . e(__('lp_optional')) . '</em>');
        ?>
        <?php if ($q['type'] === 'rating'): ?>
        <fieldset class="fb-q" data-q>
            <legend><?= $lbl ?></legend>
            <div class="fb-stars">
                <?php for ($s = 5; $s >= 1; $s--): ?><input type="radio" id="<?= e($q['id'] . '-' . $s) ?>" name="<?= e($qn) ?>" value="<?= $s ?>"<?= $qr ?>><label for="<?= e($q['id'] . '-' . $s) ?>" title="<?= e(__('fb_star', $s)) ?>"><i class="ph-fill ph-star" aria-hidden="true"></i><span class="sr-only"><?= e(__('fb_star', $s)) ?></span></label><?php endfor; ?>
            </div>
        </fieldset>
        <?php elseif ($q['type'] === 'nps'): ?>
        <fieldset class="fb-q" data-q>
            <legend><?= $lbl ?></legend>
            <div class="fb-nps" dir="ltr">
                <?php for ($s = 0; $s <= 10; $s++): ?><label><input type="radio" name="<?= e($qn) ?>" value="<?= $s ?>"<?= $qr ?>><span><?= $s ?></span></label><?php endfor; ?>
            </div>
            <div class="fb-nps__ends" dir="ltr"><span><?= __('fb_nps_low') ?></span><span><?= __('fb_nps_high') ?></span></div>
        </fieldset>
        <?php elseif ($q['type'] === 'radio' || $q['type'] === 'multi'): ?>
        <fieldset class="fb-q" data-q<?= $q['type'] === 'multi' && $q['required'] ? ' data-need-one' : '' ?>>
            <legend><?= $lbl ?><?php if ($q['type'] === 'multi'): ?> <small><?= __('fb_multi_hint') ?></small><?php endif; ?></legend>
            <div class="fb-choices">
                <?php foreach ($q['options'] as $o): ?><label<?= $cAttr ?>><input type="<?= $q['type'] === 'multi' ? 'checkbox' : 'radio' ?>" name="<?= e($qn) . ($q['type'] === 'multi' ? '[]' : '') ?>" value="<?= e($o) ?>"<?= $q['type'] === 'radio' ? $qr : '' ?>><span><?= e($o) ?></span></label><?php endforeach; ?>
            </div>
        </fieldset>
        <?php else: ?>
        <label class="fb-q fb-field" data-q><span class="fb-label"><?= $lbl ?></span>
            <?php if ($q['type'] === 'select'): ?>
            <select name="<?= e($qn) ?>"<?= $qr ?> class="field"<?= $cAttr ?>>
                <option value=""><?= e(__('lp_choose')) ?></option>
                <?php foreach ($q['options'] as $o): ?><option value="<?= e($o) ?>"><?= e($o) ?></option><?php endforeach; ?>
            </select>
            <?php elseif ($q['type'] === 'textarea'): ?>
            <textarea name="<?= e($qn) ?>"<?= $qr ?> rows="3" maxlength="2000" class="field" dir="auto"></textarea>
            <?php else: ?>
            <input type="text" name="<?= e($qn) ?>"<?= $qr ?> maxlength="300" class="field" dir="auto">
            <?php endif; ?>
        </label>
        <?php endif; ?>
        <?php endforeach; ?>

        <?php
        $countryOptions = $modes['country'] !== 'hidden' ? landingCountryOptions(['form_countries' => []], ['countries' => []], $lang) : [];
        $fieldsHtml = function () use ($modes, $req, $mark, $countryOptions, $visitorCc) {
            ob_start(); ?>
            <div class="fb-grid">
                <?php if ($modes['full_name'] !== 'hidden'): ?>
                <label class="fb-field"><span class="fb-label"><?= e(__('lp_f_name')) ?><?= $mark($modes['full_name']) ?></span>
                    <input type="text" name="full_name"<?= $req($modes['full_name']) ?> maxlength="200" autocomplete="name" class="field"></label>
                <?php endif; ?>
                <?php if ($modes['institution'] !== 'hidden'): ?>
                <label class="fb-field"><span class="fb-label"><?= e(__('lp_f_inst')) ?><?= $mark($modes['institution']) ?></span>
                    <input type="text" name="institution"<?= $req($modes['institution']) ?> maxlength="200" autocomplete="organization" placeholder="<?= e(__('lp_f_inst_ph')) ?>" class="field"></label>
                <?php endif; ?>
                <?php if ($modes['specialty'] !== 'hidden'): ?>
                <label class="fb-field"><span class="fb-label"><?= e(__('fb_f_specialty')) ?><?= $mark($modes['specialty']) ?></span>
                    <input type="text" name="specialty"<?= $req($modes['specialty']) ?> maxlength="200" autocomplete="organization-title" class="field"></label>
                <?php endif; ?>
                <?php if ($modes['email'] !== 'hidden'): ?>
                <label class="fb-field"><span class="fb-label"><?= e(__('lp_f_email')) ?><?= $mark($modes['email']) ?></span>
                    <input type="email" name="email"<?= $req($modes['email']) ?> maxlength="200" autocomplete="email" dir="ltr" class="field"></label>
                <?php endif; ?>
                <?php if ($modes['phone'] !== 'hidden'): ?>
                <label class="fb-field"><span class="fb-label"><?= e(__('lp_f_phone')) ?><?= $mark($modes['phone']) ?></span>
                    <input type="tel" name="phone"<?= $req($modes['phone']) ?> maxlength="60" autocomplete="tel" dir="ltr" class="field"></label>
                <?php endif; ?>
                <?php if ($modes['country'] !== 'hidden'): ?>
                <label class="fb-field"><span class="fb-label"><?= e(__('lp_f_country')) ?><?= $mark($modes['country']) ?></span>
                    <select name="country"<?= $req($modes['country']) ?> class="field">
                        <option value=""><?= e(__('lp_f_country_ph')) ?></option>
                        <?php foreach ($countryOptions as $cc => $name): ?><option value="<?= e($cc) ?>"<?= $cc === $visitorCc ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
            </div>
            <?php return ob_get_clean();
        };
        ?>
        <?php if ($contactMode === 'always'): ?>
        <h2 class="fb-h"><?= __('fb_about_you') ?></h2>
        <?= $fieldsHtml() ?>
        <label class="fb-consent"><input type="checkbox" name="consent" value="yes" required><span<?= trim((string)$form['consent_text']) !== '' ? $cAttr : '' ?>><?= e(feedbackConsentText($form)) ?></span></label>
        <?php else: ?>
        <label class="fb-optin"><input type="checkbox" name="optin" value="yes" data-fb-optin><span><b><?= __('fb_optin') ?></b><small><?= __('fb_anon') ?></small></span></label>
        <div class="fb-optin__box hidden" data-fb-contact>
            <p class="text-sm text-muted mb-3"><?= __('fb_optin_p') ?></p>
            <?= $fieldsHtml() ?>
            <label class="fb-consent"><input type="checkbox" name="consent" value="yes" required><span<?= trim((string)$form['consent_text']) !== '' ? $cAttr : '' ?>><?= e(feedbackConsentText($form)) ?></span></label>
        </div>
        <?php endif; ?>

        <button type="submit" class="btn btn--primary w-full mt-6" data-fb-submit data-label="<?= e(__('fb_submit')) ?>" data-busy="<?= e(__('lp_sending')) ?>"><i class="ph-fill ph-paper-plane-tilt" aria-hidden="true"></i><span><?= __('fb_submit') ?></span></button>
        <p class="mt-3 text-xs text-muted-2"><i class="ph-fill ph-lock-simple" aria-hidden="true"></i> <?= __('lp_secure') ?> <?= __('lp_required') ?></p>
    </form>
<?php endif; ?>
</div>
</div>
<?php if ($showForm): ?>
<script>
(function () {
    // UTM tags of the visit (QR code at the venue, mail campaign) go with the answer
    try {
        var q = new URLSearchParams(location.search), k = 'asg_lp_utm';
        var saved = JSON.parse(sessionStorage.getItem(k) || '{}');
        ['utm_source', 'utm_medium', 'utm_campaign'].forEach(function (u) { if (q.get(u)) saved[u] = q.get(u).slice(0, 150); });
        sessionStorage.setItem(k, JSON.stringify(saved));
        document.querySelectorAll('[data-utm]').forEach(function (el) { if (!el.value && saved[el.dataset.utm]) el.value = saved[el.dataset.utm]; });
    } catch (e) {}

    var form = document.querySelector('[data-fb-form]');
    if (!form) return;
    var done = document.querySelector('[data-fb-done]'), err = form.querySelector('[data-fb-err]'), btn = form.querySelector('[data-fb-submit]');
    var seenKey = 'asg_fb_' + form.dataset.slug;
    try { if (localStorage.getItem(seenKey)) form.querySelector('[data-fb-again]').classList.remove('hidden'); } catch (e) {}

    // B2C: contact details only after "I'd like to talk to a specialist"; hidden fields are not checked
    var optin = form.querySelector('[data-fb-optin]'), box = form.querySelector('[data-fb-contact]');
    function syncOptin() {
        if (!optin) return;
        box.classList.toggle('hidden', !optin.checked);
        box.querySelectorAll('input, select, textarea').forEach(function (el) { el.disabled = !optin.checked; });
    }
    if (optin) { optin.addEventListener('change', syncOptin); syncOptin(); }

    form.addEventListener('change', function (ev) {
        var q = ev.target.closest('[data-q], .fb-field, .fb-consent');
        if (q) q.classList.remove('is-bad');
    });
    function invalid() {
        var bad = [];
        form.querySelectorAll('input, select, textarea').forEach(function (el) {
            if (!el.disabled && !el.checkValidity()) bad.push(el.closest('[data-q], .fb-field, .fb-consent') || el);
        });
        form.querySelectorAll('[data-need-one]').forEach(function (fs) { if (!fs.querySelector('input:checked')) bad.push(fs); });
        return bad;
    }
    form.addEventListener('submit', function (ev) {
        if (!window.fetch || !window.FormData) return; // plain post, the server redirects back
        ev.preventDefault();
        err.classList.add('hidden');
        form.querySelectorAll('.is-bad').forEach(function (el) { el.classList.remove('is-bad'); });
        var bad = invalid();
        if (bad.length) {
            bad.forEach(function (el) { el.classList.add('is-bad'); });
            err.textContent = <?= json_encode(__('lp_err_fields'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
            err.classList.remove('hidden');
            bad[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }
        btn.disabled = true; btn.querySelector('span').textContent = btn.dataset.busy;
        fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
            .then(function (res) {
                if (!res.ok) throw res;
                try { localStorage.setItem(seenKey, '1'); } catch (e) {}
                form.classList.add('hidden');
                done.classList.remove('hidden');
                done.focus();
                window.scrollTo({ top: 0, behavior: 'smooth' });
                if (window.asgTrack) window.asgTrack('event_feedback', { cta_type: 'form', cta_position: 'event_feedback', cta_id: res.follow_up ? 'feedback_follow_up' : 'feedback', method: form.dataset.type, event_audience: form.dataset.trackAudience });
            })
            .catch(function (res) {
                (res && res.fields || []).forEach(function (f) {
                    form.querySelectorAll('[name="' + f + '"], [name="' + f + '[]"]').forEach(function (el) { (el.closest('[data-q], .fb-field, .fb-consent') || el).classList.add('is-bad'); });
                });
                err.textContent = (res && res.fields) ? <?= json_encode(__('lp_err_fields'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?> : <?= json_encode(__('lp_err'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
                err.classList.remove('hidden');
                btn.disabled = false; btn.querySelector('span').textContent = btn.dataset.label;
            });
    });
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/v2/footer.php'; ?>
