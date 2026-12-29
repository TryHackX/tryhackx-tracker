(function () {
    'use strict';
    const AdminCommon = window.AdminCommon;
    const { el, fmtBytes, apiCall, promptModal, momentOf, showToast, badge } = AdminCommon;

    function buildFileTree(files, opts = {}) {
        const mark = (opts.mark || '').toLowerCase();
        const nameNode = (text) => {
            const span = el('span', { className: 'wl-tree-name', title: text });
            if (mark && text.toLowerCase().includes(mark)) {
                let rest = text;
                while (rest) {
                    const i = rest.toLowerCase().indexOf(mark);
                    if (i === -1) { span.appendChild(document.createTextNode(rest)); break; }
                    if (i > 0) span.appendChild(document.createTextNode(rest.slice(0, i)));
                    span.appendChild(el('mark', { text: rest.slice(i, i + mark.length) }));
                    rest = rest.slice(i + mark.length);
                }
            } else span.textContent = text;
            return span;
        };
        const branch = () => ({ dirs: new Map(), files: [], n: 0 });
        const root = branch();
        files.forEach(f => {
            const parts = String(f.path).split('/').filter(Boolean);
            let node = root;
            node.n++;
            for (let i = 0; i < parts.length - 1; i++) {
                if (!node.dirs.has(parts[i])) node.dirs.set(parts[i], branch());
                node = node.dirs.get(parts[i]);
                node.n++;
            }
            node.files.push({ name: parts[parts.length - 1] || String(f.path), size: f.size });
        });
        const FIRST = 200, MORE = 500;
        const order = new Intl.Collator().compare;
        const container = el('div', { className: 'wl-tree' });
        const fileRow = (f) => el('div', { className: 'wl-tree-file' }, [Dom.glyph('bi-file-earmark'), ' ', nameNode(f.name), el('span', { className: 'wl-tree-size text-muted', text: fmtBytes(f.size) })]);
        const folder = (name, node, open) => {
            const inner = el('div', { className: 'wl-tree-children' });
            const det = el('details', { open: open ? '' : null }, [
                el('summary', null, [Dom.glyph('bi-chevron-right disc-chev'), Dom.glyph('bi-folder2'), ' ', nameNode(name), ' ', el('span', { className: 'text-muted wl-small', text: `(${node.n})` })]), inner]);
            if (open) fill(node, inner);
            else det.addEventListener('toggle', () => fill(node, inner), { once: true });
            return det;
        };
        let room = FIRST;
        function fill(node, into) {
            const rows = [...node.dirs.keys()].sort(order).map((name) => () => {
                const sub = node.dirs.get(name), open = node === root && room > 0;
                room -= sub.n;
                return folder(name, sub, open);
            }).concat(node.files.sort((x, y) => order(x.name, y.name)).map((f) => () => fileRow(f)));
            const add = (n) => into.append(...rows.splice(0, n).map((make) => make()));
            add(FIRST);
            if (!rows.length) return;
            const more = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary mt-2', text: t.key('js.common.show_more_of', { n: rows.length }) });
            more.addEventListener('click', () => {
                more.remove();
                add(MORE);
                if (!rows.length) return;
                more.textContent = t.key('js.common.show_more_of', { n: rows.length });
                into.append(more);
                more.focus({ preventScroll: true });
            });
            into.append(more);
        }
        fill(root, container);
        return container;
    }

    // The rows of the page on the screen and of `near` pages on each side of it, each one once.
    async function nearRows(o) {
        const seen = new Set(), rows = [], base = String(o.query), at = o.page;
        for (let p = Math.max(1, at - o.near); p <= Math.min(o.pages || 1, at + o.near); p++) {
            let page = o.rows;
            if (p !== at) {
                const qs = new URLSearchParams(base);
                qs.set('page', String(p));
                const r = await apiCall(o.endpoint + '&' + qs);
                if (r.error) throw new Error(r.error);
                page = r.rows || [];
            }
            page.forEach((r) => { if (!seen.has(r[o.id])) { seen.add(r[o.id]); rows.push(r); } });
        }
        return rows;
    }
    async function rangeOf(hours) {
        if (hours !== 'custom') return { since_hours: Number(hours) };
        const title = t.key('js.wl.custom_date_range');
        const from = await promptModal({ title, label: t.key('js.wl.date_from_label'), placeholder: '2026-08-20' });
        if (!momentOf(from)) return null;
        const to = await promptModal({ title, label: t.key('js.wl.date_to_label'), placeholder: '2026-08-23' });
        return to === null ? null : { from: momentOf(from), to: momentOf(to, true) || undefined };
    }
    // The button under a list of files that was cut; pressed by the scroll itself where Settings say so.
    function wholeList(box, mode, url, fill) {
        const words = t.key('js.wl.files_load_all'), all = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary mt-2', text: words });
        const load = async () => {
            if (all.disabled) return;
            all.disabled = true;
            all.textContent = t.key('js.common.loading');
            const full = await apiCall(url);
            if (full.files) { fill(full.files, false, !!full.files_short, !!full.files_capped); return; }
            showToast(full.error || t.key('js.common.failed'), 'danger');
            all.disabled = false;
            all.textContent = words;
        };
        all.addEventListener('click', load);
        box.appendChild(all);
        if (mode !== 'scroll' || !('IntersectionObserver' in window)) return;
        const end = box.appendChild(el('div'));
        new IntersectionObserver((seen, obs) => { if (seen.some((e) => e.isIntersecting)) { obs.disconnect(); load(); } }, { rootMargin: '200px' }).observe(end);
    }

    function contentBlock(c) {
        const linked = !!c && /^https?:\/\//i.test(String(c.source_url || ''));
        if (!c || (!c.description_html && !linked)) return null;
        const waits = c.content_status === 'pending';
        return el('div', { className: 'wl-content-block' }, [
            c.content_status && c.content_status !== 'approved' ? badge(waits ? t.key('js.wl.waiting_review_not_public') : t.key('js.wl.rejected_not_public', { note: c.rejected_note ? ' — ' + c.rejected_note : '' }),
                waits ? 'wl-b-pending' : 'wl-b-warn') : null,
            linked ? el('div', { className: 'rt-src-row' }, [el('span', { className: 'wl-kv-label', text: t.key('js.wl.source') }),
                el('a', { className: 'rt-src-url', href: c.source_url, text: c.source_url, rel: 'nofollow noopener noreferrer ugc', target: '_blank',
                    title: t.key(c.source_trusted ? 'js.wl.src_trusted_title' : 'js.wl.src_offsite_title'), 'data-external': c.source_trusted ? null : '1' })]) : null,
            c.description_html ? el('div', { className: 'wl-kv-label wl-desc-label', text: t.key('js.wl.description') }) : null,
            c.description_html ? window.DescFold(Dom.rich(c.description_html, 'rt-body'), 420, 'btn btn-sm btn-outline-secondary') : null,
        ]);
    }

    Object.assign(AdminCommon, { buildFileTree, contentBlock, nearRows, rangeOf, wholeList });
})();
