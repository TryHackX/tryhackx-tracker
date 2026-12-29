(function () {
    'use strict';
    const App = window.App;

    function markInto(parent, text, tokens) {
        text = String(text == null ? '' : text);
        if (!tokens || !tokens.length) { parent.appendChild(document.createTextNode(text)); return; }
        let rest = text;
        while (rest) {
            let best = -1, bestLen = 0;
            const low = rest.toLowerCase();
            for (const t of tokens) {
                const i = low.indexOf(t);
                if (i !== -1 && (best === -1 || i < best || (i === best && t.length > bestLen))) { best = i; bestLen = t.length; }
            }
            if (best === -1) { parent.appendChild(document.createTextNode(rest)); break; }
            if (best > 0) parent.appendChild(document.createTextNode(rest.slice(0, best)));
            const m = document.createElement('mark');
            m.textContent = rest.slice(best, best + bestLen);
            parent.appendChild(m);
            rest = rest.slice(best + bestLen);
        }
    }

    const againButton = (again) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-secondary btn-small';
        b.textContent = t.key('js.common.try_again');
        b.addEventListener('click', again);
        return b;
    };
    const filesFailed = (json, again) => [t.child(siteErrorText(json, 'js.app.files_load_failed')), ' ', againButton(again)];

    async function pagedFiles(box, o) {
        const files = [], tree = Dom.tag('div'), notes = Dom.tag('div'), found = Dom.tag('p', 'text-muted files-match-note'), sentinel = Dom.tag('div', 'files-sentinel');
        const btn = Dom.el('button', { type: 'button', className: 'btn btn-secondary btn-small' }), foot = Dom.el('div', { className: 'files-more' }, [btn, sentinel]);
        const opened = treeOpenState(tree);
        let first = null, next = 0, total = o.total || 0, more = false, loading = false, stalled = false;
        const say = () => {
            o.head(files.length, total, more || (first.truncated && !first.can_more), first);
            btn.textContent = loading ? t.key('js.common.loading') : t.key('js.app.files_load_more', { n: t.num(files.length) });
            btn.disabled = loading;
            foot.hidden = !more;
        };
        const draw = (json) => {
            const matches = Array.isArray(first.matches) ? first.matches : [], built = buildTreePub(files, o.tokens || [], { matches, total }, opened);
            const beyond = Number(built.dataset.extra || 0), words = [];
            tree.replaceChildren(built);
            if (beyond) words.push(t.key('js.app.files_matches_beyond', { n: t.num(beyond) }), ' ');
            if (first.matches_more) words.push(t.key('js.app.files_matches_more', { n: t.num(matches.length) }));
            found.replaceChildren(...words);
            found.hidden = !words.length;
            notes.replaceChildren(...[json.truncated && !json.can_more ? t.key('js.app.files_truncated') : null,
                json.stored_short ? t.key('js.app.files_stored_cap', { n: t.num(json.stored_total || files.length) }) : null,
                json.capped ? t.key('js.app.files_cap_reached', { n: t.num(json.max || files.length) }) : null].filter(Boolean).map((w) => Dom.tag('p', 'text-muted', w)));
            say();
        };
        const load = async () => {
            if (loading || (first && !more)) return false;
            loading = true;
            if (first) say();
            const json = await getJson('index_files&hash=' + encodeURIComponent(o.hash) + (first ? '&offset=' + next : o.term ? '&search=' + encodeURIComponent(o.term) : ''));
            loading = false;
            if (!o.ours()) return false;
            stalled = !json.success;
            if (stalled) {
                if (first) say(); else box.replaceChildren(...filesFailed(json, () => { box.textContent = t.key('js.common.loading'); start(); }));
                return false;
            }
            const begins = !first;
            first = first || json;
            total = total || Number(json.files_count) || 0;
            (json.files || []).forEach((f) => files.push(f));
            next = typeof json.next === 'number' ? json.next : files.length;
            more = !!json.truncated && !!json.can_more;
            if (!files.length) { o.head(0, 0, false, json); box.textContent = t.key('js.app.no_file_list'); return false; }
            if (begins) box.replaceChildren(tree, foot, found, notes);
            draw(json);
            return true;
        };
        const start = async () => {
            if (!await load()) return;
            if (o.mode === 'all') { while (more && await load()); return; }
            if (o.mode !== 'scroll' || !('IntersectionObserver' in window)) return;
            const seer = new IntersectionObserver(async (entries) => {
                if (!o.ours()) { seer.disconnect(); return; }
                if (!entries.some((e) => e.isIntersecting) || stalled || !await load() || !more) return;
                seer.unobserve(sentinel);
                seer.observe(sentinel);
            }, { root: o.root, rootMargin: '200px' });
            seer.observe(sentinel);
        };
        btn.addEventListener('click', load);
        await start();
    }

    function buildTreePub(files, tokens, extra, openMap) {
        const newDir = () => ({ dirs: new Map(), files: [], hit: false, cut: false, skipped: false });
        const root = newDir();
        const put = (f, mark) => {
            const parts = String(f.path).split('/').filter(Boolean);
            let node = root;
            const chain = [root];
            for (let i = 0; i < parts.length - 1; i++) {
                if (!node.dirs.has(parts[i])) node.dirs.set(parts[i], newDir());
                node = node.dirs.get(parts[i]);
                chain.push(node);
            }
            node.files.push({ name: parts[parts.length - 1] || String(f.path), size: f.size,
                              hit: !!mark, extra: mark === 'extra' });
            return chain;
        };
        const matchList = (extra && Array.isArray(extra.matches)) ? extra.matches : [];
        const loaded = new Set(files.map(f => String(f.path)));
        const hitPaths = new Set();
        const beyond = [];
        matchList.forEach(m => {
            const p = String(m && m.path || '');
            if (!p || hitPaths.has(p)) return;
            hitPaths.add(p);
            if (!loaded.has(p)) beyond.push(m);
        });
        const total = extra ? Number(extra.total) || 0 : 0;
        const cutAround = beyond.length > 0 && !(total && files.length + beyond.length >= total);
        files.forEach(f => {
            const isHit = hitPaths.has(String(f.path));
            const chain = put(f, isHit ? 'page' : null);
            if (isHit) chain.forEach(n => { n.hit = true; });
        });
        beyond.forEach(m => {
            put(m, 'extra').forEach(n => { n.hit = true; if (cutAround) n.cut = true; });
        });
        const container = document.createElement('div');
        container.className = 'ftree';
        container.dataset.extra = String(beyond.length);
        let drawn = 0, skipped = 0;
        const countFiles = (n) => { let c = n.files.length; n.dirs.forEach(d => { c += countFiles(d); }); return c; };
        const nameEl = (cls, text) => {
            const sp = document.createElement('span');
            sp.className = cls;
            sp.title = text;
            if (tokens && tokens.length) markInto(sp, text, tokens);
            else sp.textContent = text;
            return sp;
        };
        const cutRow = () => {
            const d = document.createElement('div');
            d.className = 'ftree-file ftree-cut';
            d.title = t.key('js.app.files_cut_title');
            d.textContent = '…';
            return d;
        };
        (function render(node, parent, depth, path) {
            [...node.dirs.keys()].sort().forEach(name => {
                const subNode = node.dirs.get(name);
                const det = document.createElement('details');
                const here = path ? path + '/' + name : name;
                det.dataset.path = here;
                const said = openMap && typeof openMap.get === 'function' ? openMap.get(here) : undefined;
                if (said === undefined) { if (depth === 0 || subNode.hit) det.open = true; }
                else det.open = !!said;
                const sum = document.createElement('summary');
                sum.appendChild(Dom.glyph('bi-chevron-right disc-chev'));
                sum.appendChild(nameEl('ftree-dir', name));
                const cnt = document.createElement('span');
                cnt.className = 'text-muted ftree-count';
                cnt.textContent = ' (' + countFiles(subNode) + (subNode.cut ? '+' : '') + ')';
                sum.appendChild(cnt);
                if (subNode.hit) {
                    const dot = document.createElement('span');
                    dot.className = 'ftree-dot';
                    dot.title = t.key('js.app.files_folder_hit');
                    dot.setAttribute('aria-hidden', 'true');
                    sum.appendChild(dot);
                }
                det.appendChild(sum);
                const inner = document.createElement('div');
                inner.className = 'ftree-children';
                render(subNode, inner, depth + 1, here);
                det.appendChild(inner);
                parent.appendChild(det);
            });
            node.files.sort((a, b) => a.name.localeCompare(b.name)).forEach(f => {
                if (!f.hit && drawn >= PUB_TREE_LEAVES) { skipped++; node.skipped = true; return; }
                drawn++;
                const line = document.createElement('div');
                line.className = 'ftree-file' + (f.hit ? ' ftree-hit' : '') + (f.extra ? ' ftree-extra' : '');
                line.appendChild(nameEl('ftree-name', f.name));
                const sz = document.createElement('span');
                sz.className = 'ftree-size text-muted';
                sz.textContent = t.bytes(f.size);
                line.appendChild(sz);
                parent.appendChild(line);
            });
            if (node.cut || (node.hit && node.skipped)) parent.appendChild(cutRow());
        })(root, container, 0, '');
        if (skipped) {
            const cut = document.createElement('p');
            cut.className = 'text-muted';
            cut.textContent = t.key('js.app.files_tree_cap', {n: t.num(drawn), rest: t.num(skipped)});
            container.appendChild(cut);
        }
        return container;
    }

    function treeOpenState(holder) {
        const map = new Map();
        holder.addEventListener('toggle', (e) => {
            const d = e.target;
            if (d && d.tagName === 'DETAILS' && typeof d.dataset.path === 'string') map.set(d.dataset.path, d.open);
        }, true);
        return map;
    }

    const PUB_TREE_LEAVES = 5000;

    Object.assign(App, { pagedFiles, againButton, markInto });
})();
