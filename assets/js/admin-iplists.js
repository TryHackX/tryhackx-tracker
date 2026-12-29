(function () {
    'use strict';

    const card = document.getElementById('iplists-card');
    if (!card) return;
    const { apiCall, el, showToast, confirmAction, withBusy } = window.AdminCommon;
    const { operation, note } = window.AdminCards;

    const $ = (id) => document.getElementById(id);
    const MAX_UPLOAD = 8 * 1024 * 1024;

    let state = null;
    let busy = false;
    let editing = null;

    const fmt = (n) => t.num(Number(n || 0));
    const short = (n) => {
        n = Number(n || 0);
        if (n >= 1e9) return t.dec(n / 1e9, n >= 1e10 ? 0 : 1) + ' B';
        if (n >= 1e6) return t.dec(n / 1e6, n >= 1e7 ? 0 : 1) + ' M';
        if (n >= 1e3) return t.dec(n / 1e3, n >= 1e4 ? 0 : 1) + ' k';
        return String(n);
    };

    function ago(at) {
        if (!at) return t.key('js.common.never');
        const s = Math.max(0, Date.now() / 1000 - at);
        if (s < 90) return t.key('js.iplists.ago_s', { n: Math.round(s) });
        if (s < 5400) return t.key('js.iplists.ago_min', { n: Math.round(s / 60) });
        if (s < 172800) return t.key('js.iplists.ago_h', { n: Math.round(s / 3600) });
        return t.key('js.iplists.ago_d', { n: Math.round(s / 86400) });
    }

    function badge(l) {
        if (l.kind === 'allow') return [t.key('js.iplists.badge_allow'), 'text-success', t.key('js.iplists.badge_allow_desc')];
        if (l.mode === 'soft') return [t.key('js.iplists.badge_soft'), 'text-warning', t.key('js.iplists.badge_soft_desc')];
        return [t.key('js.iplists.badge_block'), 'text-danger', t.key('js.iplists.badge_block_desc')];
    }

    function iconBtn(icon, title, cls, fn, of) {
        const b = el('button', { needs: 'owner', type: 'button', className: 'btn btn-sm ' + cls + ' ms-1 py-0 px-1', title: title, 'aria-label': of(title) },
                     [Dom.glyph(icon)]);
        b.addEventListener('click', fn);
        return b;
    }

    function render() {
        if (!state) return;
        const box = $('ipl-list');
        box.textContent = '';

        const c = state.counts || {};
        const cv = state.cover || {};
        const total = (c.allow || 0) + (c.hard || 0) + (c.soft || 0);
        const totalAddr = (cv.allow || 0) + (cv.hard || 0) + (cv.soft || 0);
        const head = $('ipl-updated');
        if (head) {
            head.replaceChildren(...(state.enabled
                ? [t.key(state.waiting || !state.limit_on ? 'js.iplists.head_enabled' : 'js.iplists.head_enforced', { n: fmt(total) })]
                  .concat(totalAddr ? [' · ', t.key('js.iplists.head_addresses', { n: short(totalAddr) })] : [])
                  .concat([' · ', t.key('js.iplists.head_max', { n: fmt(state.max) })])
                : [t.key('js.iplists.head_off')]));
            head.className = 'wl-status-updated' + (state.enabled ? '' : ' text-warning');
        }

        const say = (kind, icon, words) => box.appendChild(note(kind, [Dom.glyph(icon), ' ', el('span', { text: words })], 'mt-0 mb-2'));
        $('btn-ipl-push').classList.toggle('btn-warning', !!state.waiting);
        $('btn-ipl-push').classList.toggle('btn-outline-warning', !state.waiting);
        if (state.load_error) say('bad', 'bi-exclamation-triangle', t.key('js.iplists.load_refused', { error: state.load_error.text }));
        if (state.waiting) say('warn', 'bi-clock-history', t.key('js.iplists.waiting'));
        else if (state.enabled && !state.limit_on && state.lists.length) say('info', 'bi-info-circle', t.key('js.iplists.no_limit'));
        if (state.truncated) say('warn', 'bi-exclamation-triangle', t.key('js.iplists.over_total', { n: fmt(state.truncated), max: fmt(state.max) }));

        if (!state.lists.length) {
            box.appendChild(el('p', { className: 'wl-small text-muted mb-0',
                text: t.key('js.iplists.no_lists') }));
            return;
        }

        const thead = el('thead', null, [el('tr', null, [
            el('th', { style: 'width:1%' }),
            el('th', { text: t.key('js.iplists.th_list') }),
            el('th', { text: t.key('js.iplists.th_what') }),
            el('th', { className: 'text-end', text: t.key('js.iplists.th_networks') }),
            el('th', { text: t.key('js.iplists.th_source') }),
            el('th', { className: 'text-end', text: t.key('js.iplists.th_actions') }),
        ])]);
        const tb = el('tbody');

        state.lists.forEach((l) => {
            const tr = el('tr', { className: l.enabled ? null : 'ipl-off', 'data-id': l.id });
            const of = (what) => t.key('js.common.of_named', { what, name: l.name });

            const cb = el('input', { type: 'checkbox', className: 'form-check-input',
                                     title: l.enabled ? t.key('js.iplists.enabled') : t.key('js.iplists.disabled'), 'aria-label': of(t.key('js.iplists.enabled')) });
            cb.checked = !!l.enabled;
            cb.disabled = busy;
            cb.addEventListener('change', () => act('toggle', { id: l.id, enabled: cb.checked }));
            tr.appendChild(el('td', null, [el('div', { className: 'form-check form-switch mb-0' }, [cb])]));

            const name = el('td', null, [el('span', { className: 'text-light', text: l.name })]);
            if (l.last_error) {
                name.appendChild(el('br'));
                name.appendChild(el('span', {
                    className: 'wl-small text-danger',
                    title: t.key('js.iplists.last_error_title'),
                }, [Dom.glyph('bi-exclamation-triangle'), ' ' + l.last_error]));
            }
            tr.appendChild(name);

            const b = badge(l);
            tr.appendChild(el('td', null, [
                el('span', { className: b[1], text: b[0] }),
                el('br'),
                el('span', { className: 'wl-small text-muted', text: b[2] }),
            ]));

            const n = el('td', { className: 'text-end' },
                [el('span', { className: 'text-light', text: fmt(l.entries) })]);
            if (l.addr4 || l.nets6) {
                n.appendChild(el('br'));
                const parts = [];
                if (l.addr4) parts.push(t.key('js.iplists.addr_short', { n: short(l.addr4) }));
                if (l.nets6) parts.push(t.key('js.iplists.v6_short', { n: fmt(l.nets6) }));
                const v4 = l.addr4 ? t.key('js.iplists.ipv4_addresses', { n: fmt(l.addr4) }) : null;
                const v6 = l.nets6 ? t.key('js.iplists.ipv6_ranges', { n: fmt(l.nets6) }) : null;
                n.appendChild(el('span', { className: 'wl-small text-muted', title: v4 && v6 ? t.key('js.iplists.title_pair', { a: v4, b: v6 }) : (v4 || v6) },
                    parts.reduce((out, p, i) => out.concat(i ? [' · ', p] : [p]), [])));
            }
            tr.appendChild(n);

            const src = el('td');
            if (l.source === 'url') {
                src.appendChild(el('a', {
                    className: 'wl-small', href: l.url, target: '_blank', rel: 'noopener noreferrer',
                    title: l.url, text: l.url.length > 46 ? l.url.slice(0, 44) + '…' : l.url,
                }));
                src.appendChild(el('br'));
                src.appendChild(el('span', { className: 'wl-small text-muted',
                    text: t.key('js.iplists.fetched_every', { ago: ago(l.last_fetch_at), n: fmt(l.ttl_minutes) }) }));
            } else {
                src.appendChild(el('span', { className: 'wl-small text-muted', text: t.key('js.iplists.uploaded', { ago: ago(l.last_fetch_at) }) }));
            }
            tr.appendChild(src);

            const acts = el('td', { className: 'text-end text-nowrap' });
            acts.appendChild(iconBtn('bi-pencil', t.key('js.iplists.edit_list'), 'btn-outline-secondary', () => openEdit(l), of));
            if (l.source === 'url') {
                acts.appendChild(iconBtn('bi-arrow-clockwise', t.key('js.iplists.refresh_now'), 'btn-outline-info',
                    () => refresh(l), of));
            } else {
                acts.appendChild(iconBtn('bi-upload', t.key('js.iplists.replace_from_file'), 'btn-outline-info',
                    () => replaceEntries(l), of));
            }
            acts.appendChild(iconBtn('bi-trash', t.key('js.iplists.delete_list'), 'btn-outline-danger', async () => {
                const ok = await confirmAction(t.key('js.iplists.delete_title'),
                    t.key('js.iplists.delete_body', { name: l.name, count: fmt(l.entries) }), { danger: true, okLabel: t.key('js.common.delete') });
                if (ok) act('delete', { id: l.id });
            }, of));
            tr.appendChild(acts);
            tb.appendChild(tr);
        });

        box.appendChild(el('div', { className: 'table-responsive' }, el('table', { className: 'table table-sm table-dark align-middle mb-0 ipl-table' }, [thead, tb])));

        if (!state.conflicts.length && state.conflicts_count) box.appendChild(el('div', { className: 'alert alert-info py-2 wl-small mb-0 mt-2', text: t.key('js.iplists.conflicts_n', { n: fmt(state.conflicts_count) }) }));
        (state.conflicts || []).length && box.appendChild(el('div', {
            className: 'alert alert-info py-2 wl-small mb-0 mt-2',
            text: t.key(state.conflicts.length === 1 ? 'js.iplists.conflict_one' : 'js.iplists.conflict_many',
                { list: state.conflicts.map(c => t.key('js.iplists.conflict_item', { addr: c.manual, net: c.covered_by })).join(', ') }) }));

        (state.exceptions || []).length && box.appendChild(el('div', {
            className: 'alert alert-secondary py-2 wl-small mb-0 mt-2',
            text: t.key('js.iplists.exceptions', { list: state.exceptions.map(c => t.key('js.iplists.exception_item', { addr: c.manual, net: c.covered_by })).join(', ') }) }));
        const cov = state.cover || {};
        const withCover = (n, a) => a ? t.key('js.iplists.with_cover', { n: fmt(n), a: short(a) }) : fmt(n);
        box.appendChild(el('p', { className: 'wl-small text-muted mb-0 mt-2' }, [
            t.key(state.waiting || !state.enabled || !state.limit_on ? 'js.iplists.in_panel' : 'js.iplists.enforced_now', { allow: withCover(c.allow, cov.allow), hard: withCover(c.hard, cov.hard), soft: withCover(c.soft, cov.soft) }),
            state.manual_count ? t.key('js.iplists.plus_trusted', { n: state.manual_count }) : '',
            state.blocked_count
                ? t.key(state.manual_count ? 'js.iplists.plus_blocked_and' : 'js.iplists.plus_blocked', { n: state.blocked_count })
                : '.']));
    }

    async function load() {
        const r = await apiCall('admin/ip_lists');
        if (r.error) {
            if (state) { showToast(r.error, 'danger'); render(); return; }
            $('ipl-list').replaceChildren(el('p', { className: 'wl-small text-danger mb-0' }, [
                t.key('js.iplists.load_failed', { error: r.error }), ' ',
                el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary ms-1', onclick: load },
                   [Dom.glyph('bi-arrow-clockwise'), ' ', t.key('js.common.try_again')])]));
            return;
        }
        state = r;
        render();
    }

    async function act(op, body) {
        if (busy) return null;
        busy = true;
        render();
        const r = await apiCall('admin/ip_list_action', 'POST', Object.assign({ op: op }, body));
        if (r.error && !r.needs) showToast(r.error, 'danger');
        else if (!r.error) showToast(r.message || t.key('js.common.done'), r.note ? 'warning' : 'success');
        busy = false;
        await load();
        return r;
    }

    async function refresh(l) {
        const r = await act('refresh', { id: l.id });
        if (!r || r.needs !== 'smaller') return;
        const ok = await confirmAction(t.key('js.iplists.smaller_title'),
            t.key('js.iplists.smaller_body', { name: l.name, had: fmt(r.had), has: fmt(r.has) }), { danger: true, okLabel: t.key('js.iplists.smaller_ok') });
        if (ok) await act('refresh', { id: l.id, any_size: true });
    }

    function readFile(file, onText) {
        if (file.size > MAX_UPLOAD) {
            showToast(t.key('js.iplists.file_too_big', { size: fmtSize(file.size) }), 'danger');
            return;
        }
        if (file.size === 0) { showToast(t.key('js.iplists.file_empty'), 'danger'); return; }
        Dom.readFile(file, 'text').then((text) => { if (text.includes('\u0000')) showToast(t.key('js.iplists.file_binary'), 'danger'); else onText(text); },
            () => showToast(t.key('js.iplists.file_read_failed'), 'danger'));
    }

    const fmtSize = (n) => {
        const u = ['B', 'KiB', 'MiB'];
        let i = 0;
        while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
        return (i === 0 ? n : t.dec(n, 1)) + ' ' + u[i];
    };

    const CIDR4 = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?:\/(\d{1,2}))?$/;
    function looksLikeCidr(t) {
        if (t.indexOf(':') !== -1) {
            if (!/^[0-9A-Fa-f:]+(?:\/\d{1,3})?$/.test(t)) return false;
            const b = t.indexOf('/') === -1 ? 128 : Number(t.slice(t.indexOf('/') + 1));
            return b >= 0 && b <= 128;
        }
        const m = CIDR4.exec(t);
        if (!m) return false;
        for (let i = 1; i <= 4; i++) if (Number(m[i]) > 255) return false;
        return m[5] === undefined || Number(m[5]) <= 32;
    }

    function describe(text) {
        const seen = new Set();
        let bad = 0, addr4 = 0, nets6 = 0;
        const badSamples = [];
        for (let line of text.split(/\r\n|\r|\n/)) {
            line = line.trim();
            if (line === '' || line[0] === '#' || line[0] === ';') continue;
            const t = line.split(/[\s,;#]/)[0].trim();
            if (t === '') continue;
            if (!looksLikeCidr(t)) {
                bad++;
                if (badSamples.length < 3) badSamples.push(line.slice(0, 40));
                continue;
            }
            if (seen.has(t)) continue;
            seen.add(t);
            if (t.indexOf(':') !== -1) { nets6++; continue; }
            const bits = t.indexOf('/') === -1 ? 32 : Number(t.slice(t.indexOf('/') + 1));
            addr4 += Math.pow(2, 32 - bits);
        }
        return { entries: seen.size, addr4, nets6, bad, badSamples };
    }

    function showPreview(text, file, current) {
        const box = $('ipl-preview');
        if (!box) return;
        box.textContent = '';
        if (text.trim() === '') { box.classList.add('d-none'); return; }
        const d = describe(text);
        box.classList.remove('d-none');
        const head = el('div', null, [
            el('strong', { text: t.key(d.entries === 1 ? 'js.iplists.entries_one' : 'js.iplists.entries_many', { n: fmt(d.entries) }) }),
            el('span', { text: file ? t.key('js.iplists.read_from', { name: file.name, size: fmtSize(file.size) })
                                    : t.key(current ? 'js.iplists.in_list' : 'js.iplists.pasted') }),
        ]);
        box.appendChild(head);
        if (d.addr4 || d.nets6) {
            const parts = [];
            if (d.addr4) parts.push(t.key('js.iplists.ipv4_addresses', { n: fmt(d.addr4) }));
            if (d.nets6) parts.push(t.key(d.nets6 === 1 ? 'js.iplists.ipv6_range_one' : 'js.iplists.ipv6_ranges', { n: fmt(d.nets6) }));
            box.appendChild(el('div', { text: t.key('js.iplists.covering', { parts: parts.join(t.key('js.iplists.join_and')) }) }));
        }
        if (d.bad) {
            box.appendChild(el('div', { className: 'ipl-preview-bad',
                text: t.key(d.bad === 1 ? 'js.iplists.bad_lines_one' : 'js.iplists.bad_lines_many', { n: fmt(d.bad), samples: d.badSamples.join(' · ') }) }));
        }
    }

    function replaceEntries(l) {
        const inp = el('input', { type: 'file', accept: '.txt,.zone,.list,.cidr,text/plain', style: 'display:none' });
        inp.addEventListener('change', () => {
            const f = inp.files && inp.files[0];
            if (f) {
                readFile(f, async (text, file) => {
                    const d = describe(text);
                    if (!d.entries) { showToast(t.key('js.iplists.no_addresses'), 'danger'); return; }
                    const ok = await confirmAction(t.key('js.iplists.replace_title'),
                        t.key('js.iplists.replace_body', { count: fmt(d.entries),
                            file: d.bad ? t.key('js.iplists.file_lines_ignored', { name: file.name, n: fmt(d.bad) }) : file.name,
                            name: l.name }),
                        { okLabel: t.key('js.iplists.replace') });
                    if (ok) act('entries', { id: l.id, text: text });
                });
            }
            inp.remove();
        });
        document.body.appendChild(inp);
        inp.click();
    }

    function syncAddForm() {
        const url = $('ipl-source').value === 'url';
        $('ipl-url-wrap').classList.toggle('d-none', !url);
        $('ipl-text-wrap').classList.toggle('d-none', url);
        $('ipl-mode-wrap').classList.toggle('invisible', $('ipl-kind').value === 'allow');
    }

    function resetDialog(edit) {
        editing = edit;
        ['ipl-name', 'ipl-url', 'ipl-text'].forEach((id) => { $(id).value = ''; });
        const dz = $('ipl-drop');
        if (dz) {
            dz.classList.remove('has-file', 'dragging');
            const main = dz.querySelector('.ipl-drop-main');
            if (main) { main.textContent = t.key('js.iplists.drop_here'); main.appendChild(el('u', { text: t.key('js.iplists.choose_file') })); }
        }
        const pv = $('ipl-preview');
        if (pv) { pv.textContent = ''; pv.classList.add('d-none'); }
        $('ipl-error').classList.add('d-none');
        $('ipl-source').disabled = !!edit;
        $('ipl-text').disabled = false;
        $('ipl-save').disabled = false;
        $('ipl-modal-title').textContent = t.key(edit ? 'js.iplists.edit_title' : 'js.iplists.add_title');
        $('ipl-save').textContent = t.key(edit ? 'js.iplists.edit_save' : 'js.iplists.add_save');
    }

    function openAdd() {
        resetDialog(null);
        $('ipl-kind').value = 'block';
        $('ipl-mode').value = 'hard';
        $('ipl-source').value = 'url';
        $('ipl-ttl').value = card.dataset.ttl || '720';
        syncAddForm();
        bootstrap.Modal.getOrCreateInstance($('iplAddModal')).show();
    }

    async function openEdit(l) {
        const me = { id: l.id, source: l.source, text: null };
        resetDialog(me);
        $('ipl-name').value = l.name;
        $('ipl-kind').value = l.kind;
        $('ipl-mode').value = l.mode;
        $('ipl-source').value = l.source;
        $('ipl-url').value = l.source === 'url' ? l.url : '';
        $('ipl-ttl').value = String(l.ttl_minutes || card.dataset.ttl || '720');
        syncAddForm();
        bootstrap.Modal.getOrCreateInstance($('iplAddModal')).show();
        if (l.source !== 'manual') return;

        const ta = $('ipl-text');
        const pv = $('ipl-preview');
        ta.disabled = true;
        $('ipl-save').disabled = true;
        if (pv) { pv.textContent = t.key('js.iplists.entries_loading'); pv.classList.remove('d-none'); }
        const r = await apiCall('admin/ip_lists&id=' + encodeURIComponent(l.id));
        if (editing !== me) return;
        $('ipl-save').disabled = false;
        if (r.error) {
            if (pv) { pv.textContent = ''; pv.classList.add('d-none'); }
            $('ipl-error').textContent = t.key('js.iplists.entries_load_failed', { error: r.error });
            $('ipl-error').classList.remove('d-none');
            return;
        }
        me.text = String(r.text || '');
        ta.value = me.text;
        ta.disabled = false;
        showPreview(me.text, null, true);
        if (!r.original && pv) {
            pv.appendChild(el('div', { className: 'wl-small text-muted mt-1', text: t.key('js.iplists.no_original') }));
        }
    }

    async function save() {
        const err = $('ipl-error'), source = editing ? editing.source : $('ipl-source').value;
        const refuse = (words) => { err.textContent = words; err.classList.remove('d-none'); };
        const body = { op: editing ? 'update' : 'create', name: $('ipl-name').value.trim(), kind: $('ipl-kind').value, mode: $('ipl-mode').value };
        const url = $('ipl-url').value.trim(), text = $('ipl-text').value;
        if (editing) body.id = editing.id; else body.source = source;
        if (source === 'url') Object.assign(body, { url, ttl_minutes: parseInt($('ipl-ttl').value, 10) || 720 });
        else if (!editing || text !== (editing.text === null ? '' : editing.text)) body.text = text;
        err.classList.add('d-none');
        if (!body.name) return refuse(t.key('js.iplists.need_name'));
        if (source === 'url' && !/^https?:\/\//i.test(url)) return refuse(t.key('js.iplists.need_url'));
        if (body.text !== undefined && body.text.trim() === '') return refuse(t.key('js.iplists.need_text'));
        await withBusy($('ipl-save'), async () => {
            const r = await apiCall('admin/ip_list_action', 'POST', body);
            if (r.error) return refuse(r.error);
            bootstrap.Modal.getOrCreateInstance($('iplAddModal')).hide();
            showToast(r.message || t.key(editing ? 'js.common.saved' : 'js.iplists.added'), r.note ? 'warning' : 'success');
            await load();
        });
    }

    const push = () => operation({ endpoint: 'admin/ip_list_action', body: { op: 'push', enabled: true }, title: t.key('js.iplists.push_title'), why: t.key('js.iplists.push_body'), btn: $('btn-ipl-push'),
        said: (r) => [r.message || t.key('js.iplists.loaded'), 'success'], card: { again: load } });

    $('btn-ipl-add').addEventListener('click', openAdd);
    $('btn-ipl-push').addEventListener('click', push);
    $('ipl-save').addEventListener('click', save);
    $('ipl-source').addEventListener('change', syncAddForm);
    $('ipl-kind').addEventListener('change', syncAddForm);
    $('ipl-text').addEventListener('input', () => showPreview($('ipl-text').value, null));

    function markDropped(file) {
        const z = $('ipl-drop');
        z.classList.add('has-file');
        z.querySelector('.ipl-drop-main').textContent = file.name;
    }

    Dom.fileDrop($('ipl-drop'), $('ipl-file'), (f) => readFile(f, (words) => { $('ipl-text').value = words; showPreview(words, f); markDropped(f); }));

    load();
})();
