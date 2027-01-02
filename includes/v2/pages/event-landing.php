<?php
/**
 * Special event landing page (Oman IJC format), opened by event.php when the event's landing is switched on.
 * Expects $event (getEvents() row) and $landing (getEventLanding()), plus the page variables event.php sets
 * for the head (title, meta, JSON-LD, measurement). Sections, in the Oman order:
 *   in-page menu · "event has ended" band · hero · about + speakers · program · venue · registration form
 * Labels come from the lang files (17 languages); the event's own texts keep their language and direction.
 * Every block is optional: empty fields are simply not shown.
 */
$lp       = $landing;
// Admins can compare the looks without saving: ?gorunum=ijc / ?gorunum=light
if (isset($_GET['gorunum'], LANDING_THEMES[$_GET['gorunum']]) && isAdminVisitor()) { $lp['theme'] = $_GET['gorunum']; $noIndex = true; }
$acc      = landingAccent($lp);
$past     = $event['status'] === 'past';
$cDir     = textDir($event['title'] . ' ' . $event['description'] . ' ' . $lp['subtitle']);
$cLang    = $event['content_lang'];
$days     = landingParseProgram((string)$lp['program_text']);
$speakers = $lp['speakers'];
$pdfUrl   = $event['file_url'] !== '' ? imageUrl($event['file_url']) : '';
$formOn   = $lp['form_mode'] === 'on';
$modes    = landingFieldModes($lp);
$about    = trim($event['description']);
$heroBg   = $lp['hero_image'] !== '' ? imageUrl($lp['hero_image']) : ($event['image_url'] ? imageUrl($event['image_url']) : '');
$sideImg  = $lp['side_image'] !== '' ? imageUrl($lp['side_image']) : '';
$logo     = $lp['partner_logo'] !== '' ? imageUrl($lp['partner_logo']) : '';
$lead     = trim((string)$lp['lead_text']) !== '' ? trim((string)$lp['lead_text']) : $event['meta_description'];
$places   = array_values(array_filter($event['locations'], fn($l) => !$l['floating']));
$cities   = array_values(array_unique(array_filter(array_map(fn($l) => $l['is_online'] ? __('event_online') : trim($l['city'] . ($l['country'] !== '' && $l['country'] !== $l['city'] ? ', ' . $l['country'] : '')), $places))));
$kayit    = (string)($_GET['kayit'] ?? '');
$lpe      = fn($s) => nl2br(e((string)$s));
$cAttr    = ' dir="' . $cDir . '" lang="' . e($cLang) . '"';

// In-page menu: only the parts that exist
$menu = [];
if ($about !== '' || $speakers) $menu['about'] = __('lp_nav_about');
if ($days || $pdfUrl) $menu['program'] = __('lp_nav_program');
if ($places) $menu['venue'] = __('lp_nav_venue');
if ($formOn) $menu['register'] = $past ? __('lp_cta_stay') : __('lp_nav_register');
$ctaLabel = $past ? __('lp_cta_stay') : __('lp_cta_register');

if ($lp['theme'] === 'light') $extraHead = ($extraHead ?? '') . '<link rel="stylesheet" href="' . asset('assets/css/landing-light.css') . '">';
require __DIR__ . '/../header.php';
?>
<main id="main" class="lp lp--<?= e($lp['theme']) ?> lp--acc-<?= e($lp['accent']) ?> flex-1" style="--lp-accent: <?= e($acc['color']) ?>; --lp-accent-ink: <?= e($acc['ink']) ?>" data-track-area="event_landing">
    <?php if ($menu): ?>
    <nav class="lp-subnav" aria-label="<?= e($event['title']) ?>" data-lp-subnav>
        <div class="wrap lp-subnav__bar">
            <span class="lp-subnav__title"<?= $cAttr ?>><?= e($event['title']) ?></span>
            <div class="lp-subnav__links">
                <?php foreach ($menu as $id => $label): if ($id === 'register') continue; ?>
                <a href="#<?= $id ?>" class="lp-subnav__link"><?= e($label) ?></a>
                <?php endforeach; ?>
                <?php if ($formOn): ?><a href="#register" class="lp-btn lp-btn--accent lp-btn--sm" data-track-cta="lp_register" data-track-position="subnav"><?= e($ctaLabel) ?></a><?php endif; ?>
            </div>
        </div>
    </nav>
    <?php endif; ?>

    <?php if ($past): ?>
    <div class="lp-ended" role="status">
        <div class="wrap lp-ended__in"><i class="ph-fill ph-info" aria-hidden="true"></i>
            <p><?= sprintf(e(__('lp_ended_notice')), v2DateText($event['start'], $event['end'])) ?><?= $formOn ? ' ' . e(__('lp_ended_form')) : '' ?></p>
        </div>
    </div>
    <?php endif; ?>
    <?php if (!empty($fbBox)): // the event's feedback form takes answers: offered right under the menu ?>
    <div class="lp-ended lp-ended--fb">
        <div class="wrap lp-ended__in"><i class="ph-fill ph-chat-centered-text" aria-hidden="true"></i>
            <p><b><?= e(__('fb_box_h')) ?></b> <?= e(__('fb_box_p')) ?></p>
            <a href="<?= e(feedbackUrl($event)) ?>" class="lp-btn lp-btn--accent lp-btn--sm" data-track-cta="event_feedback" data-track-position="event_landing"><?= e(__('fb_box_btn')) ?></a>
        </div>
    </div>
    <?php endif; ?>

    <section class="lp-hero<?= $heroBg ? ' lp-hero--img' : '' ?>">
        <?php if ($heroBg): ?><img class="lp-hero__bg" src="<?= e($heroBg) ?>" alt="" fetchpriority="high"><?php endif; ?>
        <div class="wrap lp-hero__grid<?= $sideImg ? '' : ' lp-hero__grid--solo' ?>">
            <div class="lp-hero__text">
                <?php if ($logo): ?><span class="lp-hero__logo"><img src="<?= e($logo) ?>" alt="" loading="eager"></span><?php endif; ?>
                <p class="lp-badge"><i class="ph-fill ph-calendar-dots" aria-hidden="true"></i><span><?= v2DateText($event['start'], $event['end']) ?><?php if ($cities): ?> <span aria-hidden="true">|</span> <span<?= $cAttr ?>><?= e(implode(' · ', $cities)) ?></span><?php endif; ?></span></p>
                <h1 class="lp-hero__title"<?= $cAttr ?>><?= e($event['title']) ?></h1>
                <?php if (trim($lp['subtitle']) !== ''): ?><p class="lp-hero__sub"<?= $cAttr ?>><?= e($lp['subtitle']) ?></p><?php endif; ?>
                <?php if ($lead !== ''): ?><p class="lp-hero__lead"<?= $cAttr ?>><?= $lpe($lead) ?></p><?php endif; ?>
                <div class="lp-hero__ctas">
                    <?php if ($formOn): ?><a href="#register" class="lp-btn lp-btn--white" data-track-cta="lp_register" data-track-position="hero"><?= e($ctaLabel) ?> <i class="ph ph-arrow-right lp-flip" aria-hidden="true"></i></a><?php endif; ?>
                    <?php if ($days || $pdfUrl): ?><a href="#program" class="lp-btn lp-btn--ghost"><?= e(__('lp_cta_program')) ?></a><?php endif; ?>
                    <?php if (!$past && $event['start']): ?><a href="<?= e($event['url']) ?>.ics" class="lp-btn lp-btn--link" rel="nofollow"><i class="ph ph-calendar-plus" aria-hidden="true"></i><?= __('event_add_cal') ?></a><?php endif; ?>
                </div>
            </div>
            <?php if ($sideImg): ?>
            <div class="lp-hero__side">
                <img src="<?= e($sideImg) ?>" alt="" class="lp-hero__side-img">
                <?php if ($speakers): $s0 = $speakers[0]; ?>
                <div class="lp-hero__card"<?= $cAttr ?>>
                    <span class="lp-hero__card-icon"><i class="ph-fill ph-user-circle" aria-hidden="true"></i></span>
                    <span><b><?= e($s0['role'] ?? '') ?: e(__('lp_speakers')) ?></b><?= e($s0['name']) ?></span>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($about !== '' || $speakers): ?>
    <section id="about" class="lp-sec lp-sec--white">
        <div class="wrap">
            <?php if ($about !== ''): ?>
            <div class="lp-about"<?= $cAttr ?>><?= $lpe($about) ?></div>
            <?php endif; ?>
            <?php if ($speakers): ?>
            <div class="lp-head<?= $about !== '' ? ' lp-head--spaced' : '' ?>">
                <p class="lp-kicker"><?= e(__('lp_speakers')) ?></p>
                <h2 class="lp-h2"<?= trim($lp['speakers_title']) !== '' ? $cAttr : '' ?>><?= e(trim($lp['speakers_title']) ?: __('lp_speakers_h')) ?></h2>
                <?php if (trim($lp['speakers_lead']) !== ''): ?><p class="lp-head__lead"<?= $cAttr ?>><?= e($lp['speakers_lead']) ?></p><?php endif; ?>
            </div>
            <div class="lp-speakers lp-speakers--<?= min(count($speakers), 4) ?>">
                <?php foreach ($speakers as $s): $photo = !empty($s['photo']) ? imageUrl($s['photo']) : ''; $url = preg_match('#^https?://#i', (string)($s['url'] ?? '')) ? $s['url'] : ''; ?>
                <article class="lp-speaker"<?= $cAttr ?>>
                    <div class="lp-speaker__photo"><?php if ($photo): ?><img src="<?= e($photo) ?>" alt="<?= e($s['name']) ?>" loading="lazy"><?php else: ?><i class="ph-fill ph-user" aria-hidden="true"></i><?php endif; ?></div>
                    <?php if (!empty($s['role'])): ?><p class="lp-speaker__role"><?= e($s['role']) ?></p><?php endif; ?>
                    <h3 class="lp-speaker__name"><?= e($s['name']) ?></h3>
                    <?php if (!empty($s['title'])): ?><p class="lp-speaker__title"><?= e($s['title']) ?></p><?php endif; ?>
                    <?php if ($url): ?><a class="lp-speaker__link" href="<?= e($url) ?>" target="_blank" rel="noopener"><?= e(__('lp_website')) ?> <i class="ph ph-arrow-up-right" aria-hidden="true"></i></a><?php endif; ?>
                </article>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($days || $pdfUrl): ?>
    <section id="program" class="lp-sec lp-sec--surface">
        <div class="wrap wrap--narrow">
            <div class="lp-head">
                <p class="lp-kicker"><?= e(__('lp_nav_program')) ?></p>
                <h2 class="lp-h2"<?= trim($lp['program_title']) !== '' ? $cAttr : '' ?>><?= e(trim($lp['program_title']) ?: __('lp_program_h')) ?></h2>
                <?php if (trim($lp['program_lead']) !== ''): ?><p class="lp-head__lead"<?= $cAttr ?>><?= e($lp['program_lead']) ?></p><?php endif; ?>
                <?php if ($pdfUrl): ?><a href="<?= e($pdfUrl) ?>" class="lp-btn lp-btn--navy lp-btn--sm lp-head__btn" target="_blank" rel="noopener" data-track-cta="lp_program_pdf"><i class="ph ph-file-pdf" aria-hidden="true"></i><?= e(__('lp_program_pdf')) ?></a><?php endif; ?>
            </div>
            <div class="lp-days">
                <?php foreach ($days as $d): ?>
                <div class="lp-day"<?= $cAttr ?>>
                    <?php if ($d['title'] !== ''): ?><h3 class="lp-day__title"><i class="ph-fill ph-calendar-blank" aria-hidden="true"></i><?= e($d['title']) ?></h3><?php endif; ?>
                    <ol class="lp-rows">
                        <?php foreach ($d['rows'] as $r): ?>
                        <?php if ($r['kind'] === 'section'): ?>
                        <li class="lp-row lp-row--section"><span><?= e($r['title']) ?></span></li>
                        <?php else: ?>
                        <li class="lp-row lp-row--<?= $r['kind'] ?>">
                            <span class="lp-row__time" dir="ltr"><?= e($r['time']) ?></span>
                            <div class="lp-row__body">
                                <p class="lp-row__title"><?= e($r['title']) ?></p>
                                <?php if ($r['note'] !== ''): ?><p class="lp-row__note"><?= e($r['note']) ?></p><?php endif; ?>
                                <?php foreach ($r['extra'] as $x): ?><p class="lp-row__note"><?= e($x) ?></p><?php endforeach; ?>
                            </div>
                        </li>
                        <?php endif; ?>
                        <?php endforeach; ?>
                    </ol>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($places): ?>
    <section id="venue" class="lp-sec lp-sec--white lp-sec--tight">
        <div class="wrap wrap--narrow">
            <div class="lp-head">
                <p class="lp-kicker"><?= e(__('lp_nav_venue')) ?></p>
                <h2 class="lp-h2"><?= e(__('event_stops')) ?></h2>
            </div>
            <div class="lp-venues">
                <?php foreach ($places as $l): ?>
                <div class="lp-venue">
                    <span class="lp-venue__icon"><i class="ph-fill <?= $l['is_online'] ? 'ph-video-camera' : 'ph-map-pin' ?>" aria-hidden="true"></i></span>
                    <div class="min-w-0">
                        <p class="lp-venue__date"><?= v2DateText($l['starts_on'], $l['ends_on'], $l['start_time'], $l['end_time']) ?></p>
                        <p class="lp-venue__name"<?= $cAttr ?>><?= e($l['is_online'] ? __('event_online') : $l['name']) ?></p>
                        <?php if (!$l['is_online'] && $l['address'] !== ''): ?><p class="lp-venue__addr" dir="auto"><?= e($l['address']) ?></p><?php endif; ?>
                        <?php if ($l['maps_url']): ?><a class="lp-venue__link" href="<?= e($l['maps_url']) ?>" target="_blank" rel="noopener"><i class="ph ph-navigation-arrow" aria-hidden="true"></i><?= e(__('office_cta_route')) ?></a><?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($formOn): $countryOptions = landingCountryOptions($lp, $event, $GLOBALS['current_lang'] ?? 'en'); ?>
    <section id="register" class="lp-sec lp-reg">
        <div class="wrap lp-reg__grid">
            <div class="lp-reg__intro">
                <p class="lp-kicker lp-kicker--light"><?= e($past ? __('lp_stay_kicker') : __('lp_reg_kicker')) ?></p>
                <h2 class="lp-h2 lp-h2--light"<?= trim($lp['form_title']) !== '' ? $cAttr : '' ?>><?= e(trim($lp['form_title']) ?: ($past ? __('lp_stay_h') : __('lp_reg_h'))) ?></h2>
                <p class="lp-reg__lead"<?= trim($lp['form_lead']) !== '' ? $cAttr : '' ?>><?= e(trim($lp['form_lead']) ?: ($past ? __('lp_stay_p') : __('lp_reg_p'))) ?></p>
                <p class="lp-reg__secure"><i class="ph-fill ph-lock-simple" aria-hidden="true"></i><?= e(__('lp_secure')) ?></p>
            </div>
            <div class="lp-form-card">
                <div class="lp-done<?= $kayit === 'ok' ? '' : ' hidden' ?>" data-lp-done role="status" tabindex="-1">
                    <span class="lp-done__icon"><i class="ph-fill ph-check-circle" aria-hidden="true"></i></span>
                    <h3><?= e(__('lp_ok_h')) ?></h3>
                    <p><?= e(__('lp_ok_p')) ?></p>
                </div>
                <form class="lp-form<?= $kayit === 'ok' ? ' hidden' : '' ?>" method="post" action="<?= e(rtrim((string)parse_url(getBaseUrl(), PHP_URL_PATH), '/')) ?>/api/event-register" data-lp-form novalidate
                      data-track-audience="<?= e($event['audience']) ?>" data-phase="<?= $past ? 'stay' : 'register' ?>">
                    <input type="hidden" name="event" value="<?= e($event['slug']) ?>">
                    <?php foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $u): ?><input type="hidden" name="<?= $u ?>" value="<?= e(mb_substr((string)($_GET[$u] ?? ''), 0, 150)) ?>" data-utm="<?= $u ?>"><?php endforeach; ?>
                    <div class="lp-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                    <div class="lp-form__err<?= $kayit === 'hata' ? '' : ' hidden' ?>" data-lp-err role="alert"><?= e(__('lp_err')) ?></div>

                    <input type="hidden" name="page_lang" value="<?= e($GLOBALS['current_lang'] ?? 'en') ?>">
                    <?php
                    // Standard fields as set for this event; two per row, the last one full width when the count is odd
                    $mark = fn(string $mode) => $mode === 'required' ? ' *' : ' <em>' . e(__('lp_optional')) . '</em>';
                    $req = fn(string $mode) => $mode === 'required' ? ' required' : '';
                    $shown = array_keys(array_filter($modes, fn($m) => $m !== 'hidden'));
                    $wide = fn(string $f) => count($shown) % 2 === 1 && end($shown) === $f ? ' lp-field--full' : '';
                    ?>
                    <label class="lp-field lp-field--full"><span><?= e(__('lp_f_name')) ?> *</span>
                        <input type="text" name="full_name" required maxlength="200" autocomplete="name" class="field"></label>
                    <?php if ($modes['email'] !== 'hidden'): ?>
                    <label class="lp-field<?= $wide('email') ?>"><span><?= e(__('lp_f_email')) ?><?= $mark($modes['email']) ?></span>
                        <input type="email" name="email"<?= $req($modes['email']) ?> maxlength="200" autocomplete="email" dir="ltr" class="field"></label>
                    <?php endif; ?>
                    <?php if ($modes['phone'] !== 'hidden'): ?>
                    <label class="lp-field<?= $wide('phone') ?>"><span><?= e(__('lp_f_phone')) ?><?= $mark($modes['phone']) ?></span>
                        <input type="tel" name="phone"<?= $req($modes['phone']) ?> maxlength="60" autocomplete="tel" dir="ltr" class="field"></label>
                    <?php endif; ?>
                    <?php if ($modes['institution'] !== 'hidden'): ?>
                    <label class="lp-field<?= $wide('institution') ?>"><span><?= e(__('lp_f_inst')) ?><?= $mark($modes['institution']) ?></span>
                        <input type="text" name="institution"<?= $req($modes['institution']) ?> maxlength="200" autocomplete="organization" placeholder="<?= e(__('lp_f_inst_ph')) ?>" class="field"></label>
                    <?php endif; ?>
                    <?php if ($modes['country'] !== 'hidden'): ?>
                    <label class="lp-field<?= $wide('country') ?>"><span><?= e(__('lp_f_country')) ?><?= $mark($modes['country']) ?></span>
                        <select name="country"<?= $req($modes['country']) ?> class="field">
                            <option value=""><?= e(__('lp_f_country_ph')) ?></option>
                            <?php foreach ($countryOptions as $cc => $name): ?><option value="<?= e($cc) ?>"><?= e($name) ?></option><?php endforeach; ?>
                        </select></label>
                    <?php endif; ?>
                    <?php foreach ($lp['questions'] as $q): $qn = 'q[' . $q['id'] . ']'; $qr = $q['required'] ? ' required' : ''; ?>
                    <?php if ($q['type'] === 'checkbox'): ?>
                    <label class="lp-consent lp-field--full">
                        <input type="checkbox" name="<?= e($qn) ?>" value="yes"<?= $qr ?>>
                        <span<?= $cAttr ?>><?= e($q['label']) ?><?= $q['required'] ? ' *' : '' ?></span>
                    </label>
                    <?php elseif ($q['type'] === 'radio'): ?>
                    <fieldset class="lp-field lp-field--full lp-choices">
                        <legend<?= $cAttr ?>><?= e($q['label']) ?><?= $q['required'] ? ' *' : ' <em>' . e(__('lp_optional')) . '</em>' ?></legend>
                        <?php foreach ($q['options'] as $o): ?><label<?= $cAttr ?>><input type="radio" name="<?= e($qn) ?>" value="<?= e($o) ?>"<?= $qr ?>> <span><?= e($o) ?></span></label><?php endforeach; ?>
                    </fieldset>
                    <?php else: ?>
                    <label class="lp-field lp-field--full"><span<?= $cAttr ?>><?= e($q['label']) ?><?= $q['required'] ? ' *' : ' <em>' . e(__('lp_optional')) . '</em>' ?></span>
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
                    <label class="lp-consent lp-field--full">
                        <input type="checkbox" name="consent" value="yes" required>
                        <span<?= trim((string)$lp['consent_text']) !== '' ? $cAttr : '' ?>><?= e(landingConsentText($lp)) ?></span>
                    </label>
                    <button type="submit" class="lp-btn lp-btn--accent lp-btn--block lp-field--full" data-lp-submit data-label="<?= e(__('lp_submit')) ?>" data-busy="<?= e(__('lp_sending')) ?>"><?= e(__('lp_submit')) ?></button>
                    <p class="lp-form__req lp-field--full"><?= e(__('lp_required')) ?></p>
                </form>
            </div>
        </div>
    </section>
    <?php endif; ?>
</main>
<script>
(function () {
    // UTM tags of the visit (QR codes, ads) go with the registration; kept for the visit if the visitor browses first
    try {
        var q = new URLSearchParams(location.search), k = 'asg_lp_utm';
        var saved = JSON.parse(sessionStorage.getItem(k) || '{}');
        ['utm_source', 'utm_medium', 'utm_campaign'].forEach(function (u) { if (q.get(u)) saved[u] = q.get(u).slice(0, 150); });
        sessionStorage.setItem(k, JSON.stringify(saved));
        document.querySelectorAll('[data-utm]').forEach(function (el) { if (!el.value && saved[el.dataset.utm]) el.value = saved[el.dataset.utm]; });
    } catch (e) {}

    var form = document.querySelector('[data-lp-form]');
    if (!form) return;
    var done = document.querySelector('[data-lp-done]'), err = form.querySelector('[data-lp-err]'), btn = form.querySelector('[data-lp-submit]');
    // A corrected field (or radio group) loses its red mark right away
    form.addEventListener('change', function (ev) {
        if (ev.target.name) form.querySelectorAll('[name="' + ev.target.name + '"]').forEach(function (el) { el.classList.remove('is-bad'); });
    });
    form.addEventListener('submit', function (ev) {
        if (!window.fetch || !window.FormData) return; // plain post, the server redirects back
        ev.preventDefault();
        err.classList.add('hidden');
        form.querySelectorAll('.is-bad').forEach(function (el) { el.classList.remove('is-bad'); });
        if (!form.checkValidity()) {
            var first = null;
            form.querySelectorAll('input, select, textarea').forEach(function (el) { if (!el.checkValidity()) { el.classList.add('is-bad'); first = first || el; } });
            err.textContent = <?= json_encode(__('lp_err_fields'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
            err.classList.remove('hidden');
            if (first) first.focus();
            return;
        }
        btn.disabled = true; btn.textContent = btn.dataset.busy;
        fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
            .then(function (res) {
                if (!res.ok) throw res;
                form.classList.add('hidden');
                done.classList.remove('hidden');
                done.focus();
                if (window.asgTrack) window.asgTrack('event_registration', { cta_type: 'form', cta_position: 'event_landing', method: form.dataset.phase, event_audience: form.dataset.trackAudience });
            })
            .catch(function (res) {
                (res && res.fields || []).forEach(function (f) { form.querySelectorAll('[name="' + f + '"]').forEach(function (el) { el.classList.add('is-bad'); }); });
                err.textContent = (res && res.fields) ? <?= json_encode(__('lp_err_fields'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?> : <?= json_encode(__('lp_err'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
                err.classList.remove('hidden');
                btn.disabled = false; btn.textContent = btn.dataset.label;
            });
    });
})();
</script>
<?php require __DIR__ . '/../footer.php'; ?>
