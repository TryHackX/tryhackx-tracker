(function () {
    'use strict';
    const AdminCommon = window.AdminCommon;
    const { apiCall, el } = AdminCommon;

    // Options: textId, formatId, rows, maxLength, placeholder, ariaLabel, formats, preview ('inline', 'frame' with previewFetch, 'none'), countMax, countBytes, compact, onFormat, onInput.
    let richFormatsPromise = null;
    function richFormats() {
        if (!richFormatsPromise) {
            const lost = () => { richFormatsPromise = null; return ['plain']; };
            richFormatsPromise = apiCall('admin/rich_preview', 'POST', { text: '', format: 'plain' })
                .then(r => (r && r.success && Array.isArray(r.formats) && r.formats.length) ? r.formats : lost())
                .catch(lost);
        }
        return richFormatsPromise;
    }
    const RICH_TOOLS = [
        [['bold', 'type-bold'], ['italic', 'type-italic'], ['underline', 'type-underline'], ['strike', 'type-strikethrough']],
        [['color', 'palette'], ['size', 'fonts'], ['highlight', 'highlighter']],
        [['link', 'link-45deg'], ['image', 'image'], ['list', 'list-ul'], ['olist', 'list-ol']],
        [['quote', 'quote'], ['code', 'code-slash'], ['table', 'table'], ['center', 'text-center'], ['hr', 'dash-lg']],
    ];

    function adminRichField(o) {
        o = o || {};
        const previewMode = o.preview || 'inline';
        const compact = !!o.compact;

        const root = el('div', { className: 'arf' + (compact ? ' arf-compact' : '') });
        const tools = el('div', { className: 'arf-tools d-hidden', role: 'toolbar', 'aria-label': t.key('js.rich.toolbar') });
        RICH_TOOLS.forEach(group => {
            const g = el('span', { className: 'arf-tool-group' });
            group.forEach(([name, icon]) => g.appendChild(el('button', {
                type: 'button', className: 'btn btn-sm btn-outline-secondary', title: t.key('js.rich.' + name),
                dataset: { md: name } }, Dom.glyph('bi-' + icon))));
            tools.appendChild(g);
        });
        const sel = el('select', { id: o.formatId || null, className: 'form-select form-select-sm bg-dark text-light border-secondary arf-fmt',
                                   title: t.key('js.rich.format_title'), 'aria-label': t.key('js.rich.format_title') });
        const head = el('div', { className: 'arf-head' }, [tools, sel]);
        const ta = el('textarea', { id: o.textId || null, className: 'form-control form-control-sm bg-dark text-light border-secondary arf-text',
                                    rows: String(o.rows || (compact ? 3 : 5)), maxlength: o.maxLength ? String(o.maxLength) : null,
                                    placeholder: o.placeholder || null, 'aria-label': o.ariaLabel || null });
        const hint = el('small', { className: 'settings-hint arf-hint' });
        const count = el('small', { className: 'text-muted arf-count' });
        const foot = el('div', { className: 'arf-foot' }, [hint, count]);
        const problem = el('div', { className: 'arf-problem wl-small', role: 'status' });
        const wrap = el('div', { className: 'arf-preview-wrap d-hidden' });
        wrap.appendChild(el('div', { className: 'arf-preview-head', text: t.key(previewMode === 'frame' ? 'js.rich.preview_mail' : 'js.rich.preview') }));
        let box = null, frame = null;
        if (previewMode === 'frame') {
            // The sandbox stays empty: the HTML of a campaign must not reach this page.
            frame = el('iframe', { className: 'arf-frame', title: t.key('js.rich.preview_mail') });
            frame.setAttribute('sandbox', '');
            wrap.appendChild(frame);
        } else if (previewMode === 'inline') {
            box = el('div', { className: 'arf-preview rt-body richtext' });
            wrap.appendChild(box);
        }
        [head, ta, foot, problem, wrap].forEach(n => root.appendChild(n));

        const LABEL = { plain: () => t.key('js.users.fmt_plain'), markdown: () => 'Markdown', bbcode: () => 'BBCode', flarum: () => 'Flarum', html: () => 'HTML' };
        const getFormat = () => sel.value || 'plain';
        const marks = () => window.Marks.of(getFormat());

        let wanted = '';
        function setFormats(list) {
            const keep = wanted || sel.value || 'plain';
            const formats = (Array.isArray(list) && list.length ? list : ['plain']).filter(f => LABEL[f]);
            sel.textContent = '';
            formats.forEach(f => sel.appendChild(el('option', { value: f, text: LABEL[f]() })));
            sel.value = formats.indexOf(keep) >= 0 ? keep : formats[0];
            sel.hidden = formats.length < 2;
            syncUi();
        }

        function syncUi() {
            const fmt = getFormat();
            const syn = marks();
            tools.classList.toggle('d-hidden', !syn.bold);
            tools.querySelectorAll('[data-md]').forEach(b => { b.hidden = !syn[b.dataset.md]; });
            tools.querySelectorAll('.arf-tool-group').forEach(g => { g.hidden = ![...g.querySelectorAll('[data-md]')].some(b => !b.hidden); });
            hint.textContent = '';
            hint.append(t.key(fmt === 'markdown' ? 'js.users.fmt_hint_markdown' : fmt === 'bbcode' ? 'js.users.fmt_hint_bbcode' : fmt === 'flarum' ? 'js.app.hint_flarum'
                              : fmt === 'html' ? 'js.rich.hint_html' : 'js.users.fmt_hint_plain'));
            if (o.onFormat) o.onFormat(fmt);
            previewSoon(true);
        }

        function updateCount() {
            if (!o.countMax) return;
            const n = o.countBytes ? new TextEncoder().encode(ta.value).length : [...ta.value].length;
            count.textContent = '';
            count.append(t.key(o.countBytes ? 'js.rich.count_bytes' : 'js.rich.count', { n: t.num(n), max: t.num(o.countMax) }));
            count.classList.toggle('text-danger', n > o.countMax);
            count.classList.toggle('text-muted', n <= o.countMax);
        }

        let timer = 0, seq = 0;
        async function renderPreview() {
            if (previewMode === 'none') return;
            const text = ta.value, fmt = getFormat();
            const my = ++seq;
            if (text.trim() === '' || (previewMode === 'inline' && fmt === 'plain')) {
                wrap.classList.add('d-hidden'); problem.textContent = ''; return;
            }
            const r = o.previewFetch ? await o.previewFetch(text, fmt) : await apiCall('admin/rich_preview', 'POST', { text, format: fmt });
            if (my !== seq) return;
            if (!r || r.error || r.success === false) {
                wrap.classList.add('d-hidden');
                problem.textContent = t.key('js.rich.preview_lost');
                return;
            }
            problem.textContent = r.problem || r.note || '';
            wrap.classList.remove('d-hidden');
            if (frame) frame.srcdoc = r.html || '';
            else if (box) box.innerHTML = r.html || '';
        }
        function previewSoon(now) {
            clearTimeout(timer);
            if (now) renderPreview(); else timer = setTimeout(renderPreview, 350);
        }

        tools.addEventListener('click', (e) => {
            const b = e.target.closest('[data-md]');
            if (b) window.Marks.mark(ta, getFormat(), b.dataset.md);
        });
        ta.addEventListener('input', () => { updateCount(); previewSoon(false); if (o.onInput) o.onInput(); });
        ta.addEventListener('keydown', (e) => {
            if (!(e.ctrlKey || e.metaKey) || e.altKey || !marks().bold) return;
            const kind = { b: 'bold', i: 'italic', k: 'link' }[String(e.key).toLowerCase()];
            if (!kind) return;
            e.preventDefault();
            window.Marks.mark(ta, getFormat(), kind);
        });
        sel.addEventListener('change', (e) => { if (e.isTrusted) wanted = ''; syncUi(); });

        const was = o.draft ? window.Drafts.bind(ta, o.draft, { format: sel, long: !!o.draftLong }) : null;
        if (was && was.format) wanted = was.format;

        if (Array.isArray(o.formats)) setFormats(o.formats);
        else { setFormats(['plain']); richFormats().then(setFormats); }
        updateCount();

        return {
            el: root, restored: !!was,
            getValue: () => ta.value,
            getFormat,
            setFormats,
            reset() {
                seq++;
                clearTimeout(timer);
                ta.value = '';
                if (o.draft) window.Drafts.drop(o.draft);
                problem.textContent = '';
                wrap.classList.add('d-hidden');
                updateCount();
                if (!Array.isArray(o.formats) && sel.options.length < 2) richFormats().then(setFormats);
            },
            focus() { ta.focus(); },
            isEmpty: () => ta.value.trim() === '',
            refresh: () => previewSoon(true),
        };
    }

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-toast-close]');
        if (btn) btn.closest('.toast')?.remove();
    });

    Object.assign(AdminCommon, { adminRichField });
})();
