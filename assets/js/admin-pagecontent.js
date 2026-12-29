(function () {
    'use strict';

    const { apiCall, el, showToast, confirmAction } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const modalEl = $('pageEditModal');
    if (!modalEl) return;

    const state = { page: null, lang: null, defaults: {}, max: 60000, was: '', closing: false, stale: false };
    let previewTimer = null, asked = 0;
    const written = () => $('pc-format').value + '\n' + $('pc-body').value;
    const dirty = () => written() !== state.was;

    function serverWords(text) {
        let w = text || '';
        for (const prefix of ['tos.h1', 'info.h1', 'a.pages.', 'a.home.ph_']) { if (!t.isKey(w)) w = t.find(w, prefix); }
        if (t.isKey(w) && w.params && typeof w.params.section === 'string') {
            w = t.key(w.key, { section: t.find(w.params.section, 'a.home.sec_name_') });
        }
        return w;
    }

    function setError(msg) {
        const box = $('pc-error');
        box.textContent = msg || '';
        box.classList.toggle('d-none', !msg);
    }

    function count() {
        const n = [...$('pc-body').value].length;
        $('pc-count').textContent = t.key('js.pagecontent.count', { n: t.num(n), max: t.num(state.max) });
        $('pc-count').className = 'wl-small ' + (n > state.max ? 'text-danger' : 'text-muted');
    }

    function setPreview(html) {
        const fr = $('pc-preview');
        if (!fr || fr.tagName !== 'IFRAME') { if (fr) fr.innerHTML = html; return; }
        const css = String(fr.dataset.css || '').split(/\s+/).filter(Boolean), base = fr.dataset.base || '/';
        const q = (s) => String(s || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;');
        const hrefs = String(fr.dataset.iconCss || '').split(/\s+/).filter(Boolean);
        const icons = hrefs.map((h) => '<link rel="stylesheet" href="' + q(h) + '"'
            + (hrefs.length === 1 && fr.dataset.iconSri ? ' integrity="' + q(fr.dataset.iconSri) + '" crossorigin="anonymous"' : '') + '>').join('');
        if (window.IconLibrary) html = window.IconLibrary.html(html);
        fr.srcdoc = '<!doctype html><html><head><meta charset="utf-8"><base href="' + base.replace(/"/g, '&quot;') + '">'
            + icons + css.map((h) => '<link rel="stylesheet" href="' + q(h) + '">').join('')
            + '<style>html,body{background:#000011;margin:0}body{padding:0.9rem 1.1rem 0.9rem 1.4rem}.container{max-width:none;padding:0}'
            + 'ol,ul{padding-left:1.6em;margin-left:0}'
            + 'main{margin:0}.rt-page h1{margin-top:0}</style></head>'
            + '<body class="page-preview"><div class="container"><main><div class="rt rt-page rt-home">' + html + '</div></main></div></body></html>';
    }

    function schedulePreview() {
        clearTimeout(previewTimer);
        const mine = ++asked;
        previewTimer = setTimeout(async () => {
            const r = await apiCall('admin/page_content', 'POST', {
                op: 'preview', page: state.page, lang: state.lang,
                format: $('pc-format').value, body: $('pc-body').value,
            });
            if (mine !== asked) return;
            if (r.error) { setError(r.error); return; }
            setError(r.warning || '');
            setPreview(r.html || '');
        }, 350);
    }

    function renderLangs(list, current, serving, isDraft) {
        const rail = $('pc-langs');
        rail.textContent = '';
        (list || []).forEach((l) => {
            const b = el('button', { className: 'pc-lang' + (l.code === current ? ' active' : '') });
            b.type = 'button';
            b.appendChild(el('span', { className: 'pc-lang-code', text: l.code.toUpperCase() }));
            b.appendChild(el('span', { className: 'pc-lang-name', text: l.name }));
            const dot = l.enabled ? (l.draft ? 'both' : 'live') : (l.draft ? 'draft' : 'none');
            b.appendChild(el('span', { className: 'pc-lang-dot pc-dot-' + dot }));
            b.title = t.key('js.pagecontent.lang_title', { name: l.name, state: t.key('js.pagecontent.lang_' + dot) });
            if (l.code !== current) b.addEventListener('click', () => switchLang(l.code));
            rail.appendChild(b);
        });
        const note = $('pc-serving');
        if (!serving) {
            note.textContent = t.key('js.pagecontent.serving_builtin');
        } else if (serving === current) {
            note.textContent = isDraft ? t.key('js.pagecontent.serving_published') : t.key('js.pagecontent.serving_this');
        } else {
            note.textContent = t.key('js.pagecontent.serving_other', { lang: serving.toUpperCase() });
        }
    }

    function renderPlaceholders(list) {
        const box = $('pc-placeholders');
        if (!box) return;
        box.textContent = '';
        box.hidden = !list.length;
        if (!list.length) return;
        box.appendChild(el('span', { className: 'wl-small text-muted me-1', text: t.key('js.pagecontent.paste_in') }));
        list.forEach(p => {
            const b = el('button', { className: 'pc-ph', type: 'button', title: serverWords(p.what) });
            b.appendChild(el('code', { text: '{{' + p.name + '}}' }));
            b.addEventListener('click', () => window.Marks.put($('pc-body'), '{{' + p.name + '}}'));
            box.appendChild(b);
        });
    }

    function wrap(open, close) {
        const ta = $('pc-body'), v = ta.value, at = ta.selectionStart, to = ta.selectionEnd, sel = v.slice(at, to);
        const lines = sel !== '' && (at === 0 || v[at - 1] === '\n') && (to === v.length || v[to] === '\n' || sel.endsWith('\n'));
        const words = lines ? '\n' + sel.replace(/\n$/, '') + '\n' : sel;
        if (window.Marks.put(ta, open + words + close + (lines && sel.endsWith('\n') ? '\n' : '')) && sel === '') ta.setSelectionRange(at + open.length, at + open.length);
    }

    function renderNames(markers, values) {
        const list = (id, title, rows) => {
            const box = $(id);
            box.querySelector('summary').textContent = title;
            box.querySelector('ul').replaceChildren(...rows);
            box.hidden = !rows.length;
        };
        const button = (word, press) => {
            const b = el('button', { className: 'pc-ph', type: 'button' }, el('code', { text: word }));
            b.addEventListener('click', press);
            return b;
        };
        list('pc-markers', t.key('js.pagecontent.markers', { n: markers.length }), markers.map(m => el('li', {}, [
            el('span', { className: 'pc-lang-dot pc-dot-' + (m.on ? 'live' : 'none'), role: 'img', title: t.key(m.on ? 'js.pagecontent.marker_on' : 'js.pagecontent.marker_off'), 'aria-label': t.key(m.on ? 'js.pagecontent.marker_on' : 'js.pagecontent.marker_off') }),
            el('code', { text: m.name }), el('span', { className: 'pc-what', text: m.what }),
            button('if', () => wrap('[[if:' + m.name + ']]', '[[/if]]')), button('ifnot', () => wrap('[[ifnot:' + m.name + ']]', '[[/if]]')),
        ])));
        list('pc-values', t.key('js.pagecontent.values', { n: values.length }), values.map(v => el('li', {}, [
            button('[[value:' + v.name + ']]', () => window.Marks.put($('pc-body'), '[[value:' + v.name + ']]')),
            el('span', { className: 'pc-what', text: v.what }), el('strong', { text: v.now }),
        ])));
    }

    async function switchLang(code) {
        if (dirty() && !await confirmAction(t.key('js.pagecontent.switch_title'),
                t.key('js.pagecontent.switch_body'),
                { okLabel: t.key('js.pagecontent.switch_ok'), danger: true })) return;
        open(state.page, code);
    }

    const address = (page, lang) => 'admin/page_content&page=' + encodeURIComponent(page) + (lang ? '&version=' + encodeURIComponent(lang) : '');

    async function open(page, lang) {
        setError('');
        const r = await apiCall(address(page, lang));
        if (r.error) { showToast(r.error, 'danger'); return null; }
        state.page = page;
        state.closing = false;
        state.lang = r.lang;
        state.defaults = r.default || {};
        state.max = r.max || 60000;
        renderLangs(r.languages, r.lang, r.serving, r.draft);
        renderPlaceholders(r.placeholders || []);
        renderNames(r.markers || [], r.values || []);
        $('pc-title').replaceChildren(serverWords(r.label), ' · ' + String(r.lang).toUpperCase() + ' — ',
            t.key('js.pagecontent.title_' + (!r.stored ? 'builtin' : r.enabled ? (r.draft ? 'both' : 'live') : 'draft')));
        $('pc-unpublish').hidden = !r.enabled;
        $('pc-discard').hidden = !r.kept;
        $('pc-format').value = r.format || 'markdown';
        $('pc-body').value = r.body || '';
        state.was = written();
        $('pc-note').textContent = r.note || '';
        const at = r.draft_at || r.updated_at;
        $('pc-saved').textContent = r.stored && at
            ? (r.updated_by && !r.draft_at ? t.key('js.pagecontent.last_saved_by', { at: window.AdminCommon.fmtDate(at), by: r.updated_by }) : t.key('js.pagecontent.last_saved', { at: window.AdminCommon.fmtDate(at) }))
            : t.key('js.pagecontent.never_edited');
        const allowed = r.formats || ['bbcode', 'markdown'];
        [...$('pc-format').options].forEach(o => { o.disabled = !allowed.includes(o.value); });
        count();
        setPreview('');
        schedulePreview();
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        return r;
    }

    async function step(op, more, question) {
        if (question && !await confirmAction(question.title, question.body, { okLabel: question.ok, danger: true })) return;
        setError('');
        const buttons = [...modalEl.querySelectorAll('.modal-footer button, #pc-restore')], held = document.activeElement;
        buttons.forEach(b => { b.disabled = true; });
        const r = await apiCall('admin/page_content', 'POST', Object.assign({ op, page: state.page, lang: state.lang, format: $('pc-format').value }, more));
        buttons.forEach(b => { b.disabled = false; });
        if (r.error) { setError(r.error); return; }
        state.stale = !state.page.startsWith('home:');
        showToast(r.message, 'success');
        const now = await open(state.page, state.lang);
        (held && held.offsetParent ? held : $('pc-body')).focus();
        if (now) window.dispatchEvent(new CustomEvent('pagecontent:saved', { detail: { page: state.page, content: now.languages.some(l => l.enabled) ? 'live' : now.languages.some(l => l.draft) ? 'draft' : 'none' } }));
    }
    const save = (enabled) => step('save', { body: $('pc-body').value, enabled });
    const question = (name) => ({ title: t.key('js.pagecontent.' + name + '_title'), body: t.key('js.pagecontent.' + name + '_body', { lang: String(state.lang).toUpperCase() }), ok: t.key('js.pagecontent.' + name + '_ok') });

    document.addEventListener('click', (e) => {
        const b = e.target.closest('.pc-edit');
        if (b) { e.preventDefault(); open(b.dataset.page, b.dataset.lang || null); }
    });
    $('pc-body').addEventListener('input', () => { count(); schedulePreview(); });
    $('pc-format').addEventListener('change', () => {
        const cur = $('pc-body').value.trim();
        const wasDefault = Object.values(state.defaults).some(d => (d || '').trim() === cur);
        if (wasDefault && state.defaults[$('pc-format').value]) {
            $('pc-body').value = state.defaults[$('pc-format').value];
            count();
        }
        schedulePreview();
    });
    $('pc-draft').addEventListener('click', () => save(false));
    $('pc-publish').addEventListener('click', () => save(true));
    $('pc-unpublish').addEventListener('click', () => step('unpublish', {}, question('unpublish')));
    $('pc-discard').addEventListener('click', () => step('discard', {}, question('discard')));
    $('pc-restore').addEventListener('click', () => step('reset', {}, question('restore')));
    document.addEventListener('langswap', async () => {
        if (!modalEl.classList.contains('show')) return;
        const r = await apiCall(address(state.page, state.lang));
        if (r.error) return;
        renderNames(r.markers || [], r.values || []);
        $('pc-note').textContent = r.note || '';
    });
    // Bootstrap wants its answer at once and a question takes time, so the window is held, asked about and closed again.
    window.PageContentEditor = { open };

    modalEl.addEventListener('hide.bs.modal', (e) => {
        if (state.closing || !dirty()) return;
        e.preventDefault();
        confirmAction(t.key('js.pagecontent.close_title'),
            t.key('js.pagecontent.close_body'),
            { okLabel: t.key('js.pagecontent.close_ok'), danger: true }).then((ok) => {
                if (!ok) return;
                state.closing = true;
                bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            });
    });
    modalEl.addEventListener('hidden.bs.modal', () => { if (state.stale) window.SettingsSave.reload(); });
})();
