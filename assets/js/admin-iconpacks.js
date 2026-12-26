(function () {
    'use strict';
    const root = document.getElementById('admin-iconpacks');
    if (!root) return;
    const { apiCall, el, showToast, confirmAction, promptPassword, withPassword, fmtBytes, debounce } = window.AdminCommon;
    const t = window.t;
    const $ = (id) => document.getElementById(id);
    const sourceSel = $('set-fa_source'), packSel = $('set-fa_pack'), styleSel = $('set-fa_style');
    const stylesIn = $('set-fa_pack_styles'), stylesBox = $('ip-styles'), stylesGrid = $('ip-styles-grid'), stylesCore = $('ip-styles-core');
    const frame = $('ip-preview'), note = $('ip-preview-note'), cover = $('ip-coverage');
    const list = $('ip-list'), countEl = $('ip-count'), report = $('ip-report');
    const drop = $('ip-drop'), fileIn = $('ip-file'), upBtn = $('ip-upload'), pathIn = $('ip-path'), pathBtn = $('ip-install-path');
    const libSel = document.getElementById('set-icon_library');
    if (!sourceSel || !packSel || !styleSel || !stylesIn || !frame) return;

    let state = null;
    let preview = null;
    let dropped = null;
    let busy = false;
    let seq = 0;

    const ticks = () => { try { const j = JSON.parse(stylesIn.value || '[]'); return Array.isArray(j) ? j : []; } catch (e) { return []; } };
    const setTicks = (arr) => { stylesIn.value = JSON.stringify(arr); };

    async function refresh() {
        const my = ++seq;
        const q = 'admin/iconpacks&op=preview&source=' + encodeURIComponent(sourceSel.value)
            + '&pack=' + encodeURIComponent(packSel.value || '') + '&styles=' + encodeURIComponent(stylesIn.value || '[]')
            + '&style=' + encodeURIComponent(styleSel.value || 'solid');
        const j = await apiCall(q);
        if (my !== seq) return;
        [packSel, $('set-fa_small')].forEach((s) => s && s.closest('[data-setting]').classList.toggle('ip-dim', sourceSel.value !== 'pack'));
        if (!j.success) {
            preview = null;
            stylesBox.hidden = true;
            paintFrame(null, null);
            cover.textContent = '';
            cover.appendChild(el('div', { className: 'alert alert-warning py-1 px-2 wl-small mb-0' }, [Dom.glyph('bi-exclamation-triangle'), ' ',
                j.error ? t.find(j.error, 'api.iconpack.') : t.key('js.iconpack.failed')]));
            return;
        }
        preview = j;
        paintChoices(j.setup, j.applied);
        paintStyles(j.setup);
        paintFrame(j.setup, j.map);
        paintCoverage(j.setup.coverage, null);
        paintNote();
    }
    const refreshSoon = debounce(refresh, 250);

    function paintChoices(setup, applied) {
        const want = styleSel.value;
        styleSel.textContent = '';
        Object.entries(setup.choices || {}).forEach(([k, label]) => styleSel.appendChild(el('option', { value: k }, label)));
        styleSel.value = Object.prototype.hasOwnProperty.call(setup.choices || {}, want) ? want : (applied && applied.fa_style) || 'solid';
    }

    function paintStyles(setup) {
        const ps = setup.pack_styles || [];
        stylesBox.hidden = setup.source !== 'pack' || !ps.length;
        stylesGrid.textContent = '';
        if (stylesBox.hidden) return;
        stylesCore.textContent = '';
        const fixed = ps.filter((s) => s.fixed);
        stylesCore.appendChild(el('span', {}, [setup.core === 'fontawesome' ? t.key('js.iconpack.core_fontawesome') : t.key('js.iconpack.core_all'), ' ']));
        stylesCore.appendChild(el('span', { className: 'ip-core-list' }, fixed.reduce((out, s, i) =>
            out.concat(i ? [' · '] : [], [s.label], s.layers > 1 ? [' (', t.key('js.iconpack.two_layers'), ')'] : []), [])));
        const on = ticks();
        ps.filter((s) => !s.fixed).forEach((s) => {
            const id = 'ip-st-' + s.key;
            const box = el('input', { type: 'checkbox', className: 'form-check-input', id: id, value: s.key });
            box.checked = on.includes(s.key);
            box.disabled = !s.choosable;
            box.addEventListener('change', () => {
                const now = ticks().filter((k) => k !== s.key);
                if (box.checked) now.push(s.key);
                setTicks(now);
                refreshSoon();
            });
            const size = (s.css_bytes ? fmtBytes(s.css_bytes) : '') + (s.font_bytes ? ' + ' + fmtBytes(s.font_bytes) : '');
            const row = el('label', { className: 'ip-style' + (s.loaded ? ' is-loaded' : ''), for: id, title: String(s.file || '') }, [
                box,
                el('span', { className: 'ip-style-name' }, s.label),
                el('span', { className: 'ip-style-facts' }, String(s.weight)),
                size ? el('span', { className: 'ip-style-size', title: t.key('js.iconpack.size_title') }, size) : null,
                s.layers > 1 ? el('span', { className: 'wl-badge wl-b-muted', title: t.key('js.iconpack.two_layers_title') }, t.key('js.iconpack.two_layers')) : null,
            ]);
            stylesGrid.appendChild(row);
        });
        if (!stylesGrid.children.length) stylesGrid.appendChild(el('div', { className: 'text-muted small' }, t.key('js.iconpack.no_extra')));
    }

    function paintFrame(setup, map) {
        const base = frame.dataset.base || '/';
        const q = (s) => String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
        let head = '<!doctype html><html><head><meta charset="utf-8"><base href="' + q(base) + '">';
        if (setup) {
            (setup.css || []).forEach((c) => {
                head += '<link rel="stylesheet" href="' + q(c.href) + '"' + (c.integrity ? ' integrity="' + q(c.integrity) + '" crossorigin="anonymous"' : '') + '>';
            });
        }
        head += '<link rel="stylesheet" href="' + q(frame.dataset.css || '') + '">'
            + '<style>html,body{background:#0d0f14;margin:0}body{padding:.55rem .7rem;font-size:15px}'
            + '.ipv-row{display:flex;flex-wrap:wrap;gap:.35rem .55rem;align-items:center}'
            + '.ipv{display:inline-flex;align-items:center;justify-content:center;width:2.1em;height:2.1em;border:1px solid #232733;border-radius:4px;font-size:1.2em;color:#cdd1da}'
            + '.ipv-probe{position:absolute;left:-9999px;top:0}</style></head><body>';
        let body = '<div class="ipv-row">';
        const names = (state && state.preview) || [];
        if (setup && map) names.forEach((n) => { if (map[n]) body += '<span class="ipv" title="bi-' + q(n) + ' → ' + q(map[n]) + '"><i class="bi bi-' + q(n) + ' ' + q(map[n]) + '" aria-hidden="true"></i></span>'; });
        body += '</div>';
        if (setup && map) {
            body += '<div class="ipv-probe" id="ipv-probe">';
            Object.keys(map).forEach((n) => { body += '<i class="bi bi-' + q(n) + ' ' + q(map[n]) + '" data-n="' + q(n) + '"></i>'; });
            body += '</div>';
        }
        frameSetup = setup;
        frame.srcdoc = head + body + '</body></html>';
    }
    let frameSetup = null;
    frame.addEventListener('load', () => probe(frameSetup));

    const FULL_FAMILIES = ['classic', 'duotone', 'sharp', 'sharp-duotone', 'brands'];
    const glyphOf = (c) => {
        const m = /^"((?:[^"\\]|\\.)*)"/.exec(String(c || ''));
        return m ? m[1].replace(/\\(.)/g, '$1') : '';
    };
    async function probe(setup) {
        if (!setup) return;
        const my = seq;
        const doc = frame.contentDocument, win = frame.contentWindow;
        if (!doc || !win) return;
        const box = doc.getElementById('ipv-probe');
        if (!box) return;
        const pick = (setup.styles || {})[setup.style] || null;
        if (!pick || FULL_FAMILIES.includes(pick.family)) {
            if (preview) paintCoverage(preview.setup.coverage, { own: box.children.length, other: 0, missing: 0, lacks: [], family: pick ? pick.font_family : '' });
            return;
        }
        try { await doc.fonts.ready; } catch (e) { }
        const cv = doc.createElement('canvas'); cv.width = 48; cv.height = 48;
        const ctx = cv.getContext('2d', { willReadFrequently: true });
        const draw = (font, ch) => { ctx.clearRect(0, 0, 48, 48); ctx.font = font; ctx.fillStyle = '#000'; ctx.textBaseline = 'top'; ctx.fillText(ch, 4, 4); return ctx.getImageData(0, 0, 48, 48).data; };
        const same = (a, b) => { for (let i = 3; i < a.length; i += 4) if (a[i] !== b[i]) return false; return true; };
        const blank = (a) => { for (let i = 3; i < a.length; i += 4) if (a[i]) return false; return true; };
        const chosen = (setup.styles || {})[setup.style] || null;
        const classic = '"' + String(((setup.styles || {}).solid || {}).font_family || '').replace(/"/g, '') + '"';
        let own = 0, other = 0, missing = 0;
        const lacks = [];
        for (const i of box.children) {
            const cs = win.getComputedStyle(i, '::before');
            const ch = glyphOf(cs.content);
            if (!ch) { missing++; continue; }
            const first = String(cs.fontFamily || '').split(',')[0].trim();
            const w = cs.fontWeight + ' 36px ';
            try { await doc.fonts.load(w + first, ch); await doc.fonts.load(w + classic, ch); } catch (e) { }
            if (my !== seq) return;
            const alone = draw(w + classic, ch);
            if (first.replace(/"/g, '') === classic.replace(/"/g, '') || /Brands/.test(first)) {
                if (blank(alone) && !/Brands/.test(first)) missing++; else own++;
                continue;
            }
            const chain = draw(w + first + ', ' + classic, ch);
            if (same(chain, alone)) {
                if (blank(alone)) missing++;
                else { other++; lacks.push(i.dataset.n); }
            } else own++;
        }
        if (my !== seq || !preview) return;
        paintCoverage(preview.setup.coverage, { own, other, missing, lacks, family: chosen ? chosen.font_family : '' });
    }

    function paintCoverage(c, measured) {
        cover.textContent = '';
        if (!c) return;
        const line = el('div', { className: 'ip-cov-line' }, [
            el('strong', {}, t.key('js.iconpack.cov_total', { n: c.total })), ' ',
            el('span', { className: 'wl-badge wl-b-ok' }, t.key('js.iconpack.cov_exact', { n: c.exact })), ' ',
            c.twins ? el('span', { className: 'wl-badge wl-b-api' }, t.key('js.iconpack.cov_twins', { n: c.twins })) : null, c.twins ? ' ' : null,
            el('span', { className: 'wl-badge wl-b-muted' }, t.key('js.iconpack.cov_approx', { n: c.approx })), ' ',
            el('span', { className: 'wl-badge ' + (c.fallbacks.length ? 'wl-b-warn' : 'wl-b-muted') }, t.key('js.iconpack.cov_fallbacks', { n: c.fallbacks.length })),
        ]);
        cover.appendChild(line);
        const known = c.fallbacks.some((f) => f.why === 'style_lacks');
        if (measured && (measured.missing || measured.other || !known)) {
            cover.appendChild(el('div', { className: 'ip-cov-measure ' + (measured.missing ? 'text-danger' : (measured.other ? 'text-warning' : 'text-muted')) },
                measured.missing ? t.key('js.iconpack.probe_missing', { n: measured.missing })
                    : (measured.other ? t.key('js.iconpack.probe_other', { n: measured.other, family: measured.family }) : t.key('js.iconpack.probe_all', { family: measured.family }))));
        }
        if (!c.fallbacks.length) return;
        const groups = {};
        c.fallbacks.forEach((f) => {
            const k = f.why + '|' + (f.wanted || '') + '|' + (f.style || '');
            (groups[k] = groups[k] || { f, names: [] }).names.push(f.bi);
        });
        const labels = {};
        ((preview && preview.setup.pack_styles) || []).forEach((s) => { labels[s.key] = s.label; });
        Object.entries((preview && preview.setup.styles) || {}).forEach(([k, s]) => { labels[k] = labels[k] || s.label; });
        const lab = (k) => labels[k] || k;
        const det = el('details', { className: 'ip-cov-list' }, [el('summary', {}, [Dom.glyph('bi-chevron-right disc-chev'), ' ', t.key('js.iconpack.cov_show')])]);
        Object.values(groups).forEach(({ f, names }) => {
            let why;
            if (f.why === 'twin_missing') why = t.key('js.iconpack.fb_twin', { wanted: f.wanted });
            else if (f.why === 'name_missing') why = t.key('js.iconpack.fb_name', { wanted: f.wanted });
            else if (f.why === 'style_not_loaded') why = t.key('js.iconpack.fb_not_loaded', { wanted: lab(f.wanted), drawn: lab(f.style) });
            else why = t.key('js.iconpack.fb_style', { wanted: lab(f.wanted), drawn: lab(f.style) });
            det.appendChild(el('div', { className: 'ip-fb' }, [el('span', { className: 'ip-fb-why' }, why), ' ', el('code', {}, names.map((n) => 'bi-' + n).join(' '))]));
        });
        cover.appendChild(det);
    }

    function paintNote() {
        const lib = libSel ? libSel.value : 'bootstrap';
        note.textContent = lib === 'fontawesome' ? '' : t.key('js.iconpack.note_bootstrap');
    }

    function renderSmall() {
        const s = (state && state.small) || { is: 'none' }, box = $('ip-small');
        if (!box) return;
        box.replaceChildren();
        box.hidden = s.is === 'none' || s.is === 'off';
        if (box.hidden) return;
        const mark = (tone, icon, words) => el('div', { className: 'ip-small-line ' + tone }, [Dom.glyph(icon), ' '].concat(words));
        if (s.is === 'ready') box.appendChild(mark('text-success', 'bi-check-circle', [t.key('js.iconpack.small_ready', { size: fmtBytes(s.bytes), whole: fmtBytes(s.instead_of) })]));
        else if (s.is === 'wait') box.appendChild(mark('text-muted', 'bi-hourglass-split', [t.key('js.iconpack.small_wait')]));
        else if (s.is === 'failed' && s.error === 'brotli') box.appendChild(mark('text-warning', 'bi-exclamation-triangle', [t.key('js.iconpack.small_brotli'), ' ', el('code', {}, 'sudo apt install python3-brotli')]));
        else if (s.is === 'failed') box.appendChild(mark('text-warning', 'bi-exclamation-triangle', [t.key(s.error === 'python3' || s.error === 'proc_open' ? 'js.iconpack.small_python' : 'js.iconpack.small_failed')]));
        if ((s.whole || []).length) box.appendChild(mark('text-muted', 'bi-info-circle', [t.key('js.iconpack.small_whole', { names: s.whole.join(', ') })]));
    }

    function renderList() {
        renderSmall();
        const packs = (state && state.packages) || [];
        list.textContent = '';
        if (countEl) { countEl.hidden = false; countEl.textContent = t.key('js.iconpack.count', { n: packs.filter((p) => !p.broken).length, max: state.limits.packages }); }
        if (!packs.length) { list.appendChild(el('div', { className: 'text-muted small' }, t.key('js.iconpack.none'))); return; }
        const table = el('table', { className: 'table table-dark table-sm align-middle mb-0 ip-table' }, [
            el('thead', {}, [el('tr', {}, [
                el('th', { scope: 'col' }, t.key('js.iconpack.col_package')),
                el('th', { scope: 'col' }, t.key('js.iconpack.col_styles')),
                el('th', { scope: 'col' }, t.key('js.iconpack.col_size')),
                el('th', { scope: 'col' }, t.key('js.iconpack.col_installed')),
                el('th', { scope: 'col', className: 'text-end' }, [el('span', { className: 'visually-hidden' }, t.key('js.iconpack.col_actions'))]),
            ])]),
        ]);
        const body = el('tbody');
        packs.forEach((p) => body.appendChild(rowFor(p)));
        table.appendChild(body);
        list.appendChild(el('div', { className: 'table-responsive' }, [table]));
    }

    function rowFor(p) {
        if (p.broken) {
            const del = el('button', { type: 'button', className: 'btn btn-sm btn-outline-danger', title: t.key('js.iconpack.delete'), 'aria-label': t.key('js.iconpack.delete') }, [Dom.glyph('bi-trash')]);
            del.addEventListener('click', () => remove(p));
            return el('tr', {}, [el('td', { colspan: '4' }, [el('code', {}, p.id), ' ', el('span', { className: 'wl-badge wl-b-bad' }, t.key('js.iconpack.broken'))]),
                                 el('td', { className: 'text-end' }, [del])]);
        }
        const use = el('button', { type: 'button', className: 'btn btn-sm btn-outline-info', title: t.key('js.iconpack.activate_title') }, [Dom.glyph('bi-check2-circle'), ' ', t.key('js.iconpack.activate')]);
        use.addEventListener('click', () => activate(p));
        use.hidden = !!p.active;
        const ver = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary', title: t.key('js.iconpack.verify'), 'aria-label': t.key('js.iconpack.verify') }, [Dom.glyph('bi-shield-check')]);
        ver.addEventListener('click', () => verify(p, ver));
        const rei = p.index ? el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary', title: t.key('js.iconpack.reindex'), 'aria-label': t.key('js.iconpack.reindex') }, [Dom.glyph('bi-arrow-repeat')]) : null;
        if (rei) rei.addEventListener('click', () => reindex(p, rei));
        const del = el('button', { type: 'button', className: 'btn btn-sm btn-outline-danger', title: p.active ? t.key('js.iconpack.delete_active') : t.key('js.iconpack.delete'), 'aria-label': t.key('js.iconpack.delete') }, [Dom.glyph('bi-trash')]);
        del.disabled = !!p.active;
        del.addEventListener('click', () => remove(p));
        const name = el('td', { className: 'ip-cell-name' }, [
            el('span', { className: 'ip-name' }, 'Font Awesome ' + (p.edition === 'pro' ? 'Pro' : 'Free') + ' ' + p.version),
            p.active ? el('span', { className: 'wl-badge wl-b-ok ms-1' }, t.key('js.iconpack.active')) : null,
            el('div', { className: 'ip-id' }, p.id),
            p.problem ? el('div', { className: 'small text-danger' }, [Dom.glyph('bi-exclamation-triangle'), ' ', t.key('js.iconpack.unsafe', { why: p.problem })]) : null,
        ]);
        const styles = el('td', { className: 'small' }, [t.key('js.iconpack.n_styles', { n: p.styles }),
            p.outside_all ? el('div', { className: 'text-muted' }, t.key('js.iconpack.n_outside', { n: p.outside_all })) : null]);
        const size = el('td', { className: 'small text-nowrap' }, [fmtBytes(p.bytes), el('div', { className: 'text-muted' }, t.key('js.iconpack.n_icons', { n: p.icons }))]);
        const when = el('td', { className: 'small' }, [String(p.installed_at || '').replace('T', ' ').replace('Z', ' UTC'),
            el('div', { className: 'text-muted' }, [t.key('js.iconpack.by', { who: p.installed_by || '?' })]
                .concat(p.metadata && p.metadata !== 'none' ? [' · ', t.key('js.iconpack.meta_' + (p.metadata === 'pro' ? 'pro' : p.metadata === 'free' ? 'free' : 'unknown'))] : [])),
            p.index ? el('div', { className: 'text-muted ip-catalog' }, p.catalog ? t.key('js.iconpack.catalog', { n: p.catalog.icons, c: p.catalog.categories }) : t.key('js.iconpack.catalog_none')) : null]);
        return el('tr', { className: p.active ? 'ip-row-active' : '', 'data-id': p.id }, [name, styles, size, when,
            el('td', { className: 'text-end text-nowrap' }, [el('div', { className: 'd-inline-flex gap-1' }, [use, ver, rei, del])])]);
    }

    function syncPackSelect() {
        const packs = ((state && state.packages) || []).filter((p) => !p.broken);
        const was = packSel.value;
        const gone = was !== '' && !packs.some((p) => p.id === was);
        packSel.textContent = '';
        if (gone) packSel.appendChild(el('option', { value: was, 'data-gone': '1' }, t.key('js.iconpack.absent', { id: was })));
        else if (!packs.length) packSel.appendChild(el('option', { value: '' }, t.key('js.iconpack.none_short')));
        packs.forEach((p) => packSel.appendChild(el('option', { value: p.id }, 'Font Awesome ' + (p.edition === 'pro' ? 'Pro' : 'Free') + ' ' + p.version + ' — ' + p.id)));
        if (gone || packs.some((p) => p.id === was)) packSel.value = was;
        const packOpt = sourceSel.querySelector('option[value="pack"]');
        if (packOpt) packOpt.disabled = !packs.length && sourceSel.value !== 'pack';
    }

    async function activate(p) {
        const j = await withPassword(t.key('js.iconpack.activate_title'), t.key('js.iconpack.password_why'), (pw) => apiCall('admin/iconpacks', 'POST', { op: 'activate', id: p.id, confirm_password: pw }));
        if (!j) return;
        if (!j.success) { showToast(j.error || t.key('js.iconpack.failed'), 'danger'); return; }
        showToast(j.message || 'OK', 'success');
        window.SettingsSave.reload(900);
    }

    async function verify(p, btn) {
        btn.disabled = true;
        const j = await apiCall('admin/iconpacks&op=verify&id=' + encodeURIComponent(p.id));
        btn.disabled = false;
        if (!j.success) { showToast(j.error || t.key('js.iconpack.failed'), 'danger'); return; }
        const v = j.verify;
        if (v.ok) showToast(t.key('js.iconpack.verify_ok', { n: v.files }), 'success');
        else if (v.problem) showToast(t.key('js.iconpack.unsafe', { why: v.problem }), 'danger');
        else showToast(t.key('js.iconpack.verify_bad', { missing: v.missing.length, changed: v.changed.length }), 'danger');
    }

    async function reindex(p, btn) {
        btn.disabled = true;
        const j = await apiCall('admin/iconpacks', 'POST', { op: 'reindex', id: p.id });
        btn.disabled = false;
        if (j && Array.isArray(j.packages)) { state = j; renderList(); }
        if (!j || !j.success) { showToast((j && j.error) || t.key('js.iconpack.failed'), 'danger'); return; }
        showToast(j.message || 'OK', 'success');
    }

    async function remove(p) {
        if (!(await confirmAction(t.key('js.iconpack.delete'), t.key('js.iconpack.delete_confirm', { id: p.id }), { code: p.id }))) return;
        const j = await withPassword(t.key('js.iconpack.delete'), t.key('js.iconpack.password_why'), (pw) => apiCall('admin/iconpacks', 'POST', { op: 'delete', id: p.id, confirm_password: pw }), { danger: true, okLabel: t.key('js.iconpack.delete') });
        if (!j) return;
        if (!j.success) { showToast(j.error || t.key('js.iconpack.failed'), 'danger'); return; }
        state = j;
        renderList();
        syncPackSelect();
        refreshSoon();
        showToast(j.message || 'OK', 'success');
    }

    const markFile = (f) => Dom.fileNamed(drop, f, 'js.iconpack.drop_choose', 'js.iconpack.drop_or');
    Dom.fileDrop(drop, fileIn, (f) => { if (!busy) { dropped = f; markFile(f); } });

    function sending(part) {
        const main = drop.querySelector('.ipl-drop-main');
        drop.classList.toggle('is-sending', part !== null);
        if (part === null) { drop.style.removeProperty('--sent'); markFile(dropped); return; }
        drop.style.setProperty('--sent', Math.round(part * 100) + '%');
        main.textContent = part < 1 ? t.key('js.iconpack.sending', { n: Math.round(part * 100) }) : t.key('js.iconpack.checking');
    }

    async function sendZip(file, password) {
        const fd = new FormData();
        fd.append('op', 'upload');
        fd.append('confirm_password', password);
        fd.append('file', file, file.name);
        sending(0);
        const r = await siteUpload('admin/iconpacks', fd, { 'X-CSRF-Token': document.body.dataset.csrf || '' }, sending);
        return r.json || { error: !r.status ? t.key('js.common.net_offline') : r.status === 413 ? t.key('js.iconpack.upload_too_large', { max: fmtBytes(state.limits.upload) }) : t.key('js.common.invalid_response', { status: r.status }) };
    }

    function setBusy(on) {
        busy = on;
        [upBtn, pathBtn, pathIn, fileIn].forEach((x) => { if (x) x.disabled = on; });
        root.classList.toggle('is-busy', on);
    }

    function paintReport(j) {
        report.hidden = false;
        report.textContent = '';
        const r = j.report || {};
        report.classList.toggle('is-refused', !j.success);
        report.appendChild(el('div', { className: 'ip-report-head' }, [Dom.glyph(j.success ? 'bi-check-circle-fill text-success' : 'bi-x-circle text-danger'), ' ',
            j.success ? t.find(j.message || '', 'api.iconpack.') : (j.error ? t.find(j.error, 'api.iconpack.') : t.key('js.iconpack.failed'))]));
        const dl = el('dl', { className: 'ip-report-list' });
        const add = (k, v) => { if (v === null || v === undefined || v === '') return; dl.appendChild(el('dt', {}, k)); dl.appendChild(el('dd', {}, v)); };
        if (r.root !== null && r.root !== undefined) add(t.key('js.iconpack.rep_root'), r.root === '' ? t.key('js.iconpack.rep_root_top') : r.root);
        if (r.ok) {
            add(t.key('js.iconpack.col_package'), ['Font Awesome ' + (r.edition === 'pro' ? 'Pro' : 'Free') + ' ' + r.version + ' — ', t.key('js.iconpack.n_styles', { n: r.styles })]);
            const kinds = {};
            (r.kept || []).forEach((k) => { const d = String(k.path).split('/')[0]; kinds[d] = (kinds[d] || 0) + 1; });
            add(t.key('js.iconpack.rep_kept'), [t.key('js.iconpack.rep_kept_n', { n: (r.kept || []).length, size: fmtBytes(r.bytes) }), ' (' + Object.entries(kinds).map(([d, n]) => d + ' ' + n).join(', ') + ')']);
        }
        const sk = Object.entries(r.skipped || {});
        if (sk.length) {
            const parts = [];
            sk.forEach(([k, n], i) => {
                if (i) parts.push(', ');
                const m = /^(outside|too_large):/.exec(k);
                if (m) parts.push(t.key(m[1] === 'outside' ? 'js.iconpack.rep_outside' : 'js.iconpack.rep_too_large'), ' ' + k.slice(m[0].length) + ' ' + n);
                else parts.push(k + ' ' + n);
            });
            add(t.key('js.iconpack.rep_skipped'), parts);
        }
        (r.skipped_notes || []).forEach((n) => add(t.key('js.iconpack.rep_note'), [n.path + ' — ', t.key('js.iconpack.note_' + n.why)]));
        (r.refused || []).forEach((x) => add(t.key('js.iconpack.rep_refused'), x.path + (x.detail && x.detail !== x.path ? ' — ' + x.detail : '')));
        report.appendChild(dl);
    }

    async function install(kind) {
        if (busy) return;
        let body = null;
        if (kind === 'upload') {
            const f = dropped;
            if (!f) { showToast(t.key('js.iconpack.pick_file'), 'warning'); fileIn.focus(); return; }
            const lim = state && state.limits ? Number(state.limits.upload) : 0;
            if (lim > 0 && f.size > lim) { showToast(t.key('js.iconpack.upload_too_large', { max: fmtBytes(lim) }), 'danger'); return; }
            body = f;
        } else if (!pathIn.value.trim()) { showToast(t.key('js.iconpack.pick_path'), 'warning'); pathIn.focus(); return; }
        const pw = await promptPassword(t.key('js.iconpack.install_title'), t.key('js.iconpack.password_why'));
        if (pw === null) return;
        setBusy(true);
        let j;
        try {
            if (kind === 'upload') {
                j = await sendZip(body, pw);
                sending(null);
            } else {
                j = await apiCall('admin/iconpacks', 'POST', { op: 'install_path', path: pathIn.value.trim(), confirm_password: pw });
            }
        } catch (e) { j = { error: t.key('js.iconpack.failed') }; }
        setBusy(false);
        if (j && j.signed_out) { showToast(j.error, 'danger'); window.SettingsSave.reload(1500); return; }
        if (j && j.packages) { state = j; renderList(); syncPackSelect(); refreshSoon(); }
        if (j && (j.report || j.success !== undefined)) paintReport(j);
        if (!j || !j.success) { showToast((j && j.error) || t.key('js.iconpack.failed'), 'danger'); return; }
        showToast(j.message || 'OK', 'success');
        if (kind === 'upload') { dropped = null; markFile(null); }
    }
    upBtn.addEventListener('click', () => install('upload'));
    pathBtn.addEventListener('click', () => install('path'));
    pathIn.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); install('path'); } });

    [sourceSel, packSel, styleSel].forEach((s) => s.addEventListener('change', () => {
        refreshSoon();
    }));
    const every = (on) => {
        const own = [...stylesGrid.querySelectorAll('input[type=checkbox]:not(:disabled)')].map((b) => b.value);
        setTicks(ticks().filter((k) => !own.includes(k)).concat(on ? own : []));
        stylesGrid.querySelectorAll('input[type=checkbox]:not(:disabled)').forEach((b) => { b.checked = on; });
        refreshSoon();
    };
    document.getElementById('ip-styles-every').addEventListener('click', () => every(true));
    document.getElementById('ip-styles-none').addEventListener('click', () => every(false));
    if (libSel) libSel.addEventListener('change', paintNote);

    document.addEventListener('langswap', () => {
        if (state) renderList();
        if (preview) { paintStyles(preview.setup); paintCoverage(preview.setup.coverage, null); paintNote(); }
        markFile(dropped);
    });

    async function load() {
        const j = await apiCall('admin/iconpacks');
        if (!j.success) { list.textContent = j.error || t.key('js.iconpack.failed'); return; }
        state = j;
        renderList();
        refresh();
    }
    load();
})();
