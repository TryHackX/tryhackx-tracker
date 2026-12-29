(function () {
    'use strict';

    const { apiCall, el, showToast, confirmAction, promptModal } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const modalEl = $('homeLayoutModal');
    const openBtn = $('hl-open');
    if (!modalEl || !openBtn) return;

    let rows = [];
    let taglineDefault = '';
    let customMax = 6;
    let newSeq = 0;
    let mark = '', removed = [];

    async function addSection() {
        if (rows.filter(x => x.is_custom).length >= customMax) { showToast(t.key('js.homelayout.at_most_custom', {n: customMax}), 'info'); return; }
        const label = await promptModal({ title: t.key('js.homelayout.new_section'), label: t.key('js.homelayout.heading'), placeholder: t.key('js.homelayout.new_section_placeholder'), okLabel: t.key('js.homelayout.add'), maxlength: 80 });
        if (label === null || !label.trim()) return;
        rows.push({ key: 'new_' + (++newSeq), label: label.trim(), about: t.key('js.homelayout.own_section_about'),
                    fixed: false, is_custom: true, hidden: false, heading: 'custom', value: label.trim(),
                    live: true, why: '', content: 'none' });
        dirty = true; render();
    }
    let dirty = false;
    let closing = false;
    let dragKey = null;

    function setError(msg) {
        const box = $('hl-error');
        box.textContent = msg || '';
        box.classList.toggle('d-none', !msg);
    }

    function move(key, delta) {
        const i = rows.findIndex(r => r.key === key);
        const j = i + delta;
        if (i < 0 || j < 0 || j >= rows.length) return;
        const [r] = rows.splice(i, 1);
        rows.splice(j, 0, r);
        dirty = true;
        render();
    }

    function dropOn(key) {
        if (!dragKey || dragKey === key) return;
        const from = rows.findIndex(r => r.key === dragKey);
        const to = rows.findIndex(r => r.key === key);
        if (from < 0 || to < 0) return;
        const [r] = rows.splice(from, 1);
        rows.splice(to, 0, r);
        dirty = true;
        render();
    }

    function render() {
        const list = $('hl-list');
        list.textContent = '';
        rows.forEach((r, i) => {
            const row = el('div', { className: 'hl-row' + (r.hidden ? ' hl-off' : ''), 'data-key': r.key });
            row.draggable = true;

            row.appendChild(el('div', { className: 'hl-grip', 'aria-hidden': 'true' }, Dom.glyph('bi-grip-vertical')));

            const mid = el('div', { className: 'hl-mid' });
            const head = el('div', { className: 'hl-head' }, [
                el('span', { className: 'hl-pos', text: String(i + 1) }),
                el('span', { className: 'hl-label', text: r.label }),
            ]);
            if (!r.live) {
                head.appendChild(el('span', { className: 'wl-badge wl-b-muted', text: t.key('js.homelayout.not_showing') }));
            }
            if (r.fixed) {
                head.appendChild(el('span', { className: 'wl-badge wl-b-muted', text: t.key('js.homelayout.always_shown') }));
            }
            if (r.content && r.content !== 'none') {
                head.appendChild(el('span', { className: 'pc-lang-dot pc-dot-' + r.content, title: r.content === 'live' ? t.key('js.homelayout.text_live') : t.key('js.homelayout.draft_saved') }));
            }
            if (r.is_custom) head.appendChild(el('span', { className: 'wl-badge wl-b-ok', text: t.key('js.homelayout.your_section') }));
            mid.appendChild(head);
            mid.appendChild(el('div', { className: 'hl-about wl-small text-muted', text: r.about }));
            if (!r.live) {
                mid.appendChild(el('div', { className: 'hl-why wl-small', text: r.why }));
            }
            if (r.heading !== null) {
                const inp = el('input', { className: 'form-control form-control-sm bg-dark text-light border-secondary hl-heading' });
                inp.type = 'text';
                inp.maxLength = 80;
                inp.value = r.value || '';
                inp.placeholder = r.heading;
                inp.setAttribute('aria-label', t.key('js.homelayout.heading_for', {label: r.label}));
                inp.addEventListener('input', () => { r.value = inp.value; dirty = true; });
                inp.addEventListener('mousedown', (e) => { e.stopPropagation(); row.draggable = false; });
                inp.addEventListener('blur', () => { row.draggable = true; });
                mid.appendChild(el('div', { className: 'hl-heading-wrap' }, [
                    el('span', { className: 'wl-small text-muted', text: t.key('js.homelayout.heading') }), inp,
                ]));
            }
            row.appendChild(mid);

            const acts = el('div', { className: 'hl-acts' });
            if (r.key !== 'header') {
                const ed = el('button', { className: 'btn btn-sm btn-outline-info hl-content' });
                ed.type = 'button'; ed.title = r.content === 'none' ? t.key('js.homelayout.write_text_title') : t.key('js.homelayout.edit_text_title');
                ed.appendChild(Dom.glyph('bi-pencil-square'));
                ed.append(' ', t.key('js.homelayout.text_btn'));
                ed.addEventListener('click', () => {
                    if (!window.PageContentEditor) { showToast(t.key('js.homelayout.editor_not_loaded'), 'danger'); return; }
                    if (r.is_custom && !/^custom_[1-9][0-9]?$/.test(r.key)) { showToast(t.key('js.homelayout.save_layout_first'), 'info'); return; }
                    window.PageContentEditor.open('home:' + r.key, null);
                });
                acts.appendChild(ed);
            }
            if (r.is_custom) {
                const rm = el('button', { className: 'btn btn-sm btn-outline-danger hl-remove' });
                rm.type = 'button'; rm.title = t.key('js.homelayout.remove_title');
                rm.appendChild(Dom.glyph('bi-trash'));
                rm.addEventListener('click', async () => {
                    if (!await confirmAction(t.key('js.homelayout.remove_confirm_title', {label: r.label}), t.key('js.homelayout.remove_confirm_body'), { okLabel: t.key('js.homelayout.remove'), danger: true })) return;
                    rows = rows.filter(x => x.key !== r.key); removed.push(r.key); dirty = true; render();
                });
                acts.appendChild(rm);
            }
            const up = el('button', { className: 'btn btn-sm btn-outline-secondary hl-up' });
            up.type = 'button'; up.title = t.key('js.homelayout.move_up'); up.setAttribute('aria-label', t.key('js.homelayout.move_up_label', {label: r.label}));
            up.disabled = i === 0;
            up.appendChild(Dom.glyph('bi-arrow-up'));
            up.addEventListener('click', () => move(r.key, -1));
            const down = el('button', { className: 'btn btn-sm btn-outline-secondary hl-down' });
            down.type = 'button'; down.title = t.key('js.homelayout.move_down'); down.setAttribute('aria-label', t.key('js.homelayout.move_down_label', {label: r.label}));
            down.disabled = i === rows.length - 1;
            down.appendChild(Dom.glyph('bi-arrow-down'));
            down.addEventListener('click', () => move(r.key, 1));
            acts.appendChild(up);
            acts.appendChild(down);

            if (!r.fixed) {
                const sw = el('div', { className: 'form-check form-switch hl-switch mb-0' });
                const cb = el('input', { className: 'form-check-input' });
                cb.type = 'checkbox';
                cb.checked = !r.hidden;
                cb.id = 'hl-vis-' + r.key;
                cb.addEventListener('change', () => { r.hidden = !cb.checked; dirty = true; render(); });
                const lb = el('label', { className: 'form-check-label wl-small', text: r.hidden ? t.key('js.homelayout.hidden') : t.key('js.homelayout.shown') });
                lb.htmlFor = cb.id;
                sw.appendChild(cb); sw.appendChild(lb);
                acts.appendChild(sw);
            }
            row.appendChild(acts);

            row.addEventListener('dragstart', (e) => {
                dragKey = r.key;
                row.classList.add('hl-dragging');
                e.dataTransfer.effectAllowed = 'move';
                // Firefox starts no drag without data on it.
                try { e.dataTransfer.setData('text/plain', r.key); } catch (_) { }
            });
            row.addEventListener('dragend', () => { dragKey = null; row.classList.remove('hl-dragging'); });
            row.addEventListener('dragover', (e) => {
                if (!dragKey || dragKey === r.key) return;
                e.preventDefault();
                row.classList.add('hl-over');
            });
            row.addEventListener('dragleave', () => row.classList.remove('hl-over'));
            row.addEventListener('drop', (e) => {
                e.preventDefault();
                row.classList.remove('hl-over');
                dropOn(r.key);
            });

            list.appendChild(row);
        });
    }

    async function open() {
        setError('');
        const r = await apiCall('admin/home_layout');
        if (r.error) { showToast(r.error, 'danger'); return; }
        rows = (r.sections || []).map(s => Object.assign({}, s, s.is_custom ? {}
            : { label: t.find(s.label, 'a.home.sec_name_'), about: t.find(s.about, 'a.home.sec_line_') }));
        customMax = r.custom_max || 6;
        mark = r.mark || '';
        removed = [];
        taglineDefault = r.tagline_default || '';
        $('hl-tagline').value = r.tagline || '';
        $('hl-tagline').placeholder = taglineDefault;
        $('hl-note').textContent = r.note || '';
        dirty = false;
        closing = false;
        render();
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    async function save() {
        setError('');
        const btn = $('hl-save');
        btn.disabled = true;
        try {
            const headings = {};
            rows.forEach(r => { if (r.heading !== null) headings[r.key] = r.value || ''; });
            const res = await apiCall('admin/home_layout', 'POST', {
                op: 'save', mark, removed,
                order: rows.map(r => r.key),
                hidden: rows.filter(r => r.hidden).map(r => r.key),
                headings,
                tagline: $('hl-tagline').value,
                custom: rows.filter(r => r.is_custom).map(r => ({ key: r.key, label: (r.value || r.label || '').trim() || r.label })),
            });
            if (res.error) { setError(res.error); return; }
            dirty = false;
            showToast(res.message || t.key('js.common.saved'), 'success');
            window.SettingsSave.reload(600);
        } finally {
            btn.disabled = false;
        }
    }

    async function reset() {
        const ok = await confirmAction(t.key('js.homelayout.reset_title'),
            t.key('js.homelayout.reset_body'),
            { okLabel: t.key('js.homelayout.restore'), danger: true });
        if (!ok) return;
        const res = await apiCall('admin/home_layout', 'POST', { op: 'reset' });
        if (res.error) { setError(res.error); return; }
        showToast(res.message || t.key('js.homelayout.restored'), 'success');
        window.SettingsSave.reload(600);
    }

    openBtn.addEventListener('click', open);
    window.addEventListener('pagecontent:saved', (e) => {
        const row = rows.find(r => 'home:' + r.key === e.detail.page);
        if (row) { row.content = e.detail.content; render(); }
    });
    $('hl-save').addEventListener('click', save);
    $('hl-reset').addEventListener('click', reset);
    const addBtn = $('hl-add');
    if (addBtn) addBtn.addEventListener('click', addSection);
    $('hl-tagline').addEventListener('input', () => { dirty = true; });
    // Bootstrap wants its answer at once and a question takes time, so the window is held, asked about and closed again.
    modalEl.addEventListener('hide.bs.modal', (e) => {
        if (!dirty || closing) return;
        e.preventDefault();
        confirmAction(t.key('js.homelayout.close_title'),
            t.key('js.homelayout.close_body'),
            { okLabel: t.key('js.homelayout.discard_changes'), danger: true }).then((ok) => {
                if (!ok) return;
                closing = true;
                dirty = false;
                bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            });
    });
})();
