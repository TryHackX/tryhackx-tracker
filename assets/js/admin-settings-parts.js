(function () {
    'use strict';
    const { el, copyToClipboard } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const all = (sel, from) => [...(from || document).querySelectorAll(sel)];
    const form = $('settings-form');
    const picked = (boxes) => boxes.filter((c) => c.checked).map((c) => c.value);
    const keep = (fields, say) => { fields.forEach((f) => ['input', 'change'].forEach((ev) => f.addEventListener(ev, say))); form.addEventListener('submit', say, true); say(); };

    (function captcha() {
        const sel = document.querySelector('[name="captcha_provider"]'), on = document.querySelector('[name="recaptcha_enabled"]');
        const state = $('captcha-state'), section = $('section-captcha'), stored = sel.value;
        const say = () => {
            all('[data-captcha-provider]').forEach((c) => c.classList.toggle('captcha-prov-hidden', c.dataset.captchaProvider !== sel.value));
            const site = document.querySelector('[name="' + sel.value + '_site_key"]'), secret = document.querySelector('[name="' + sel.value + '_secret"]');
            const typed = sel.value !== stored || secret.value !== '' || site.value !== site.defaultValue;
            const missing = site.value.trim() === '' ? 'site' : secret.value === '' && !secret.dataset.stored ? 'secret' : '';
            const word = on.value !== '1' ? '' : missing ? 'missing_' + missing : typed ? 'new' : state.dataset.proven === sel.value ? 'proven' : 'unproven';
            state.classList.toggle('text-warning', !!missing || word === 'unproven');
            state.replaceChildren(word ? t.key('settings.js_captcha_' + word) : '');
        };
        ['input', 'change'].forEach((ev) => section.addEventListener(ev, say));
        say();
    })();

    (function sender() {
        const local = $('mail-from-local'), domain = $('mail-from-domain'), hidden = $('mail-from-email'), address = $('set-site_url');
        if (!local || !domain || !hidden) return;
        const say = () => {
            const name = local.value.trim().replace(/@.*$/, '');
            if (local.value !== name) local.value = name;
            hidden.value = name ? name + '@' + domain.value : '';
        };
        ['input', 'change'].forEach((ev) => local.addEventListener(ev, say));
        domain.addEventListener('change', say);
        address.addEventListener('change', () => {
            let host = '';
            try { host = new URL(address.value.trim()).hostname; } catch (e) { return; }
            const labels = host.split('.'), now = domain.value;
            const allowed = /^[\d.]+$|:/.test(host) ? [] : labels.slice(0, -1).map((l, i) => labels.slice(i).join('.'));
            if (!allowed.length) return;
            const gone = now && !allowed.includes(now) ? [new Option(now + ' ' + t('settings.mail_domain_not_allowed'), now)] : [];
            domain.replaceChildren(...gone, ...allowed.map((d) => new Option(d, d)));
            domain.value = now || allowed[0];
        });
    })();

    (function backupPlan() {
        const days = all('.bk-day-check'), time = $('bk-sched-time'), json = $('backup-schedule-json'), summary = $('bk-sched-summary'), zone = $('set-backup_schedule_tz');
        if (!days.length || !time || !json) return;
        const word = { mon: t.key('js.settings.day_mon'), tue: t.key('js.settings.day_tue'), wed: t.key('js.settings.day_wed'), thu: t.key('js.settings.day_thu'), fri: t.key('js.settings.day_fri'), sat: t.key('js.settings.day_sat'), sun: t.key('js.settings.day_sun') };
        keep([...days, time, zone].filter(Boolean), () => {
            const on = picked(days), at = /^\d{2}:\d{2}$/.test(time.value) ? time.value : '04:00';
            json.value = on.length ? JSON.stringify({ days: on, time: at }) : '';
            if (summary) summary.textContent = !on.length ? t.key('js.settings.no_auto_backups')
                : t.key('js.settings.schedule_summary', { days: on.length === 7 ? t.key('js.settings.every_day') : on.map((d) => word[d]).join(', '), time: at, tz: zone ? zone.value : '' });
        });
    })();

    (function backupItems() {
        const items = all('.bk-item-check'), hidden = $('backup-items-json'), profile = $('set-backup_profile'), own = $('bk-items-own'), bad = $('bk-items-bad');
        const typed = () => own.value.toLowerCase().split(/[\s,;]+/).filter(Boolean), isName = (x) => /^[a-z][a-z0-9-]{1,39}$/.test(x);
        own.addEventListener('change', () => {
            const wrong = typed().filter((x) => !isName(x));
            bad.classList.toggle('d-hidden', !wrong.length);
            bad.replaceChildren(wrong.length ? t.key('js.settings.backup_not_names', { names: wrong.join(', ') }) : '');
        });
        keep([...items, profile, own], () => {
            const custom = profile.value === 'custom';
            hidden.value = [...new Set(picked(items).concat(typed().filter(isName)))].join(',');
            $('backup-items-cell').classList.toggle('bk-items-dim', !custom);
            $('backup-items-empty').classList.toggle('d-hidden', !custom || hidden.value !== '');
        });
    })();

    $('password-rules').addEventListener('change', (e) => { $('set-password_rules').value = picked(all('input', e.currentTarget)).join(','); });
    all('.rtf-row').forEach((row) => {
        const boxes = all('.rtf-check', row), csv = row.querySelector('.rtf-csv');
        keep(boxes, () => {
            if (csv) { csv.value = picked(boxes).join(',') || 'bbcode'; return; }
            boxes.forEach((c) => { const h = row.querySelector('.rtf-bool[data-format="' + c.value + '"]'); if (h) h.value = c.checked ? '1' : '0'; });
        });
    });

    const MOST = 15, list = $('donation-fields-list');
    const donation = (label, value) => {
        const field = (name, max, words, now) => el('input', { type: 'text', className: 'form-control form-control-sm bg-dark text-light border-secondary', maxlength: max, 'data-df': name, placeholder: words, value: now || '' });
        return el('div', { className: 'row g-2 mb-2 donation-field-row' }, [
            el('div', { className: 'col-md-3' }, field('label', 100, t.key('settings.donation_field_label_ph'), label)), el('div', { className: 'col' }, field('value', 500, t.key('settings.donation_field_value_ph'), value)),
            el('div', { className: 'col-auto' }, el('button', { type: 'button', className: 'btn btn-sm btn-outline-danger donation-field-remove', title: t.key('settings.donation_field_remove_title'),
                'aria-label': t.key('settings.donation_field_remove_title') }, Dom.glyph('bi-x-lg')))]);
    };
    const donations = () => JSON.stringify(all('.donation-field-row', list).map((row) => ({ label: row.querySelector('[data-df="label"]').value.trim(), value: row.querySelector('[data-df="value"]').value.trim() }))
        .filter((f) => f.label && f.value));
    $('donation-field-add').addEventListener('click', () => { if (all('.donation-field-row', list).length < MOST) list.appendChild(donation()); });
    list.addEventListener('click', (e) => { const btn = e.target.closest('.donation-field-remove'); if (btn) btn.closest('.donation-field-row').remove(); });

    const days = all('#sched-table tr[data-sched-day]'), of = (row, what) => row.querySelector('[data-sched-' + what + ']');
    const plan = () => {
        const out = {};
        days.forEach((row) => {
            const kind = of(row, 'kind').value;
            out[row.dataset.schedDay] = kind === 'window' ? { from: of(row, 'from').value || '00:00', to: of(row, 'to').value || '00:00' } : kind === 'all' ? 'all' : 'none';
        });
        return days.length ? JSON.stringify(out) : undefined;
    };
    const sayDay = (row) => {
        const kind = of(row, 'kind').value, from = of(row, 'from'), to = of(row, 'to'), note = of(row, 'note');
        from.disabled = to.disabled = kind !== 'window';
        if (kind !== 'window') note.textContent = t.key(kind === 'all' ? 'settings.sched_all_day' : 'settings.sched_open_mode');
        else if (!from.value || !to.value) note.textContent = t.key('settings.sched_set_both_times');
        else if (to.value <= from.value) note.replaceChildren(t.key('settings.sched_ends_next_day_at'), to.value);
        else note.textContent = t.key('settings.sched_same_day');
    };
    days.forEach((row) => {
        sayDay(row);
        all('input', row).forEach((f) => f.addEventListener('input', () => sayDay(row)));
        all('select, input', row).forEach((f) => f.addEventListener('change', () => { sayDay(row); if ($('sched-json')) $('sched-json').value = plan(); }));
    });

    all('[data-generate]').forEach((btn) => {
        const field = $(btn.dataset.generate), note = $(btn.dataset.generateNote);
        field.addEventListener('input', () => { note.hidden = field.value === ''; });
        btn.addEventListener('click', () => {
            field.value = [...crypto.getRandomValues(new Uint8Array(32))].map((b) => b.toString(16).padStart(2, '0')).join('');
            ['input', 'change'].forEach((ev) => field.dispatchEvent(new Event(ev, { bubbles: true })));
        });
    });
    $('health-token-copy').addEventListener('click', (e) => copyToClipboard($('set-health_token').value, e.currentTarget));
    all('[data-copy-field]').forEach((btn) => btn.addEventListener('click', () => {
        const typed = $('set-health_token').value;
        copyToClipboard(btn.dataset.copyField === 'health-header' && typed ? 'X-Health-Token: ' + typed : $(btn.dataset.copyField).value, btn);
    }));

    window.SettingsParts = { donations, plan, setDonations: (json) => list.replaceChildren(...JSON.parse(json).map((f) => donation(f.label, f.value))) };
})();
