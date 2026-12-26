(function () {
    'use strict';
    var el = Dom.el;
    const App = window.App;
    const { fileCheck, post, why, get, listFailed, magnetFor, searchKey, loadFailed, torrentRow, renderPagerInto, trackersFrom, viaLayer, layerWaiting } = App;

    function listCardsInto(box, cfg) {
        var state = { lists: [], ctx: {}, loaded: false };

        function itemsBox(countHolder, list, hooks) {
            var wrap = el('div', { className: 'list-items' });
            var tools = el('div', { className: 'profile-toolbar list-items-tools' });
            var search = el('input', { type: 'text', className: 'profile-search', maxlength: 120,
                                       placeholder: t.key('js.fav.search_ph') });
            var sort = el('select', { title: t.key('js.fav.sort') });
            [['added:desc', 'sort_added'], ['name:asc', 'sort_name'], ['size:desc', 'sort_size'],
             ['seeders:desc', 'sort_seeders']].forEach(function (o) {
                sort.appendChild(el('option', { value: o[0], text: t.key('js.fav.' + o[1]) }));
            });
            var total = el('span', { className: 'profile-total' });
            var files = fileCheck();
            tools.appendChild(search); tools.appendChild(sort);
            if (files) tools.appendChild(files.label);
            tools.appendChild(total);
            wrap.appendChild(tools);

            if (list.own) {
                var addRow = el('div', { className: 'list-add' });
                var addIn = el('textarea', { className: 'profile-search', rows: 1, placeholder: t.key('js.lists.add_ph'), title: t.key('js.lists.add_title') });
                var addLines = el('ul', { className: 'list-add-lines', hidden: true });
                var addGo = el('button', { type: 'button', className: 'btn btn-small', text: t.key('js.lists.add') });
                var addMsg = el('span', { className: 'list-add-msg text-muted', role: 'status' });
                var hashOf = function (v) {
                    v = (v || '').trim();
                    var m = /^([0-9a-fA-F]{40})$/.exec(v);
                    if (m) return m[1].toLowerCase();
                    m = /[?&]xt=urn:btih:([0-9a-fA-F]{40})(?![0-9a-zA-Z])/.exec(v);
                    if (m) return m[1].toLowerCase();
                    if (/^magnet:\?/i.test(v) && /[?&]xt=urn:btih:[a-zA-Z2-7]{32}(?![a-zA-Z0-9])/.test(v)) return 'base32';
                    return null;
                };
                var checkTimer = 0, checkSeq = 0;
                var setState = function (cls, text) {
                    addIn.classList.remove('list-add-bad', 'list-add-ok');
                    if (cls) addIn.classList.add(cls);
                    addMsg.textContent = text || '';
                };
                var tellLines = function (lines) {
                    addLines.replaceChildren.apply(addLines, lines.map(function (l) {
                        var good = l.state === 'added' || l.state === 'already';
                        return el('li', { className: 'list-line list-line-' + (good ? l.state : 'no') }, [
                            Dom.glyph(l.state === 'added' ? 'bi-check-lg' : good ? 'bi-dash-lg' : 'bi-x-lg'),
                            el('span', { className: 'list-line-name', title: l.name || l.text, text: l.name || l.hash || l.text }),
                            el('span', { className: 'list-line-state', text: t.key('js.lists.line_' + l.state) }),
                        ]);
                    }));
                    addLines.hidden = !lines.length;
                };
                addIn.addEventListener('input', function () {
                    clearTimeout(checkTimer);
                    var mine = ++checkSeq, v = addIn.value.trim();
                    addIn.rows = Math.min(8, addIn.value.split('\n').length);
                    addLines.hidden = true;
                    if (!v) { setState(null, ''); addGo.disabled = false; return; }
                    var pieces = window.splitHashInput(v);
                    if (pieces.length > 1) {
                        var good = pieces.filter(hashOf).length;
                        addGo.disabled = !good;
                        setState(good ? null : 'list-add-bad', good === pieces.length ? t.key('js.lists.paste_all', { n: good }) : t.key('js.lists.paste_some', { n: good, all: pieces.length }));
                        return;
                    }
                    var h = hashOf(v);
                    if (!h) { setState('list-add-bad', t.key('js.lists.add_failed_invalid')); addGo.disabled = true; return; }
                    setState(null, t.key('js.lists.checking'));
                    addGo.disabled = false;
                    if (h === 'base32') { setState(null, ''); return; }
                    checkTimer = setTimeout(async function () {
                        var r = await post('user_list_items', { op: 'check', list: list.id, magnet: v });
                        if (mine !== checkSeq) return;
                        if (!r.success) { setState(null, ''); return; }
                        if (r.blocked) { setState('list-add-bad', t.key('js.lists.add_failed_blocked')); addGo.disabled = true; return; }
                        if (!r.known) { setState('list-add-bad', t.key('js.lists.add_failed_unknown')); addGo.disabled = true; return; }
                        setState('list-add-ok', r.name ? t.key('js.lists.known_named', { name: r.name }) : t.key('js.lists.known'));
                    }, 600);
                });
                var addMany = async function (pieces) {
                    var lines = [], items = list.items, r = { success: true };
                    addIn.disabled = true;
                    for (var i = 0; i < pieces.length && r.success; i += 200) {
                        setState(null, t.key('js.lists.pasting', { n: i, all: pieces.length }));
                        r = await post('user_list_items', { op: 'add', list: list.id, text: pieces.slice(i, i + 200).join('\n') });
                        if (r.success) { lines = lines.concat(r.lines); items = r.items; }
                    }
                    addIn.disabled = addGo.disabled = false;
                    addIn.value = r.success ? '' : pieces.slice(i - 200).join('\n');
                    addIn.rows = Math.min(8, addIn.value.split('\n').length);
                    tellLines(lines);
                    var n = lines.filter(function (l) { return l.state === 'added'; }).length;
                    setState(r.success ? null : 'list-add-bad', r.success ? t.key('js.lists.pasted', { n: n, all: lines.length }) : why(r));
                    if (n) { counted(items); load(1); }
                };
                var doAdd = async function () {
                    var v = addIn.value.trim();
                    if (!v || addGo.disabled) return;
                    clearTimeout(checkTimer);
                    checkSeq++;
                    addGo.disabled = true;
                    var pieces = window.splitHashInput(v);
                    if (pieces.length > 1) { await addMany(pieces); return; }
                    var r = await post('user_list_items', { op: 'add', list: list.id, magnet: v });
                    addGo.disabled = false;
                    if (!r.success) { setState('list-add-bad', why(r)); return; }
                    setState(null, '');
                    addIn.value = '';
                    addMsg.textContent = t.key(r.already ? 'js.lists.already' : 'js.lists.added');
                    counted(r.items);
                    load(1);
                };
                addGo.addEventListener('click', doAdd);
                addIn.addEventListener('keydown', function (e) {
                    if (e.key !== 'Enter' || e.shiftKey || (addIn.value.indexOf('\n') !== -1 && !e.ctrlKey && !e.metaKey)) return;
                    e.preventDefault();
                    doAdd();
                });
                addRow.appendChild(addIn); addRow.appendChild(addGo); addRow.appendChild(addMsg); addRow.appendChild(addLines);
                wrap.appendChild(addRow);
            }

            var pack = el('div', { className: 'list-pack', hidden: !cfg.trackers || !list.items });
            if (cfg.trackers) {
                var magnets = async function () {
                    var r = await get('user_list_items&all=1&list=' + list.id);
                    if (!r.success) { listFailed(r); return null; }
                    if (r.left_out) window.siteToast({ text: 'js.lists.left_out', args: { n: r.left_out }, key: 'list-pack' });
                    return r.items.map(function (x) { return magnetFor(x.info_hash, x.name, cfg.trackers); }).join('\n') + '\n';
                };
                var packBtn = function (icon, word, press) {
                    var b = el('button', { type: 'button', className: 'btn btn-secondary btn-small' }, [Dom.glyph(icon), ' ', t.key(word)]);
                    b.addEventListener('click', async function () { b.disabled = true; try { await press(b); } finally { b.disabled = false; } });
                    pack.appendChild(b);
                };
                packBtn('bi-magnet', 'js.lists.copy_all', async function (b) {
                    var text = await magnets();
                    if (text) window.ShareLink(b, text, t.key('js.lists.copy_all'));
                });
                packBtn('bi-download', 'js.lists.save_all', async function () {
                    var text = await magnets();
                    if (!text) return;
                    var a = el('a', { href: URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' })), download: (list.slug || 'list') + '.txt' });
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
                });
            }
            wrap.appendChild(pack);

            var rows = el('div', { className: 'profile-list' });
            var pager = el('div', { className: 'trans-pagination' });
            wrap.appendChild(rows); wrap.appendChild(pager);

            function counted(n) {
                list.items = n;
                pack.hidden = !cfg.trackers || !n;
                var c = countHolder.querySelector('.list-count');
                if (c) c.textContent = t.key(n === 1 ? 'js.lists.count_one' : 'js.lists.count_many', { n: n });
            }

            function takeOut(rm, r, row) {
                var at = Array.prototype.indexOf.call(rows.children, row);
                var gone = async function () {
                    rm.disabled = true;
                    var rr = await post('user_list_items', Object.assign({ op: 'remove', list: list.id }, r.info_hash ? { hash: r.info_hash } : { id: r.id }));
                    rm.disabled = false;
                    if (!rr.success) { listFailed(rr); return false; }
                    counted(rr.items);
                    await load(page, at);
                    if (back) window.siteToast({ text: 'js.lists.removed_named', args: { name: r.name || String(r.info_hash).slice(0, 12) + '…' }, key: 'list-item', undo: async function () {
                        var again = await post('user_list_items', { op: 'add', list: list.id, hash: r.info_hash });
                        if (!again.success) { listFailed(again); return; }
                        counted(again.items);
                        load(page);
                    } });
                    return true;
                };
                var back = !!r.info_hash && !r.banned && r.gone === false;
                if (back) gone();
                else window.askInPlace(rm, t.key('js.lists.remove_sure'), gone);
            }

            var timer = 0, asked = null, page = 1, seq = 0;
            async function load(p, focusAt) {
                var mine = ++seq;
                asked = searchKey(search, [files && files.box]);
                rows.textContent = '';
                rows.appendChild(el('div', { className: 'pf-loading', text: t.key('js.common.loading') }));
                var qs = 'user_list_items&list=' + list.id + '&page=' + (p || 1) + '&per_page=25'
                       + '&sort=' + encodeURIComponent(sort.value);
                if (search.value.trim()) qs += '&search=' + encodeURIComponent(search.value.trim());
                if (files) qs += '&files=' + (files.box.checked ? '1' : '0');
                var j = await get(qs);
                if (mine !== seq) return;
                rows.textContent = '';
                if (!j.success) { rows.appendChild(loadFailed(j)); return; }
                page = j.page;
                if (hooks && typeof hooks.onList === 'function' && j.list) hooks.onList(j.list);
                if (!j.rows.length) rows.appendChild(search.value.trim() ? window.nothingFound(search, function () { load(1); }) : el('div', { className: 'pf-empty', text: t.key('js.lists.empty') }));
                j.rows.forEach(function (r) {
                    var row = torrentRow(r, { trackers: cfg.trackers, star: false });
                    if (list.own && (r.info_hash || r.id)) {
                        var rm = el('button', { type: 'button', className: 'btn btn-secondary btn-small ic-btn list-remove',
                                                'aria-label': t.key('js.lists.remove_title'), dataset: { tip: t.key('js.lists.remove_title') } },
                                    Dom.glyph('bi-x-lg'));
                        rm.addEventListener('click', function () { takeOut(rm, r, row); });
                        row.querySelector('.pf-acts').appendChild(rm);
                    }
                    rows.appendChild(row);
                });
                total.textContent = j.total ? t.key('js.app.results_many', { n: t.num(j.total) }) : '';
                renderPagerInto(pager, j.page, j.pages, load);
                if (focusAt !== undefined) {
                    var next = rows.querySelectorAll('.list-remove');
                    (next[Math.min(focusAt, next.length - 1)] || search).focus();
                }
            }
            search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { load(1); }, 350); });
            sort.addEventListener('change', function () { load(1); });
            if (files) files.box.addEventListener('change', function () {
                if (searchKey(search, [files.box]) === asked) return;
                clearTimeout(timer);
                load(1);
            });
            load(1);
            return wrap;
        }

        function openEdit(list, from, focus) {
            App.listEdit.open(list, {
                returnTo: from,
                focus: focus || '',
                sectionShown: state.ctx.sectionShown !== false,
                onSaved: function () {
                    render();
                    var again = box.querySelector('.list-card[data-list-id="' + String(list.id) + '"] '
                        + (focus === 'vis' ? '.list-vis' : '.list-edit'));
                    if (again) again.focus();
                },
            });
        }

        function card(list) {
            var c = el('div', { className: 'list-card', dataset: { listId: String(list.id) } });
            c.addEventListener('click', function (e) {
                if (e.target.closest('button') || e.target.closest('input') || e.target.closest('a')) return;
                openListOverlay(list, state);
            });
            var head = el('div', { className: 'list-card-head' });
            var name = el('button', { type: 'button', className: 'list-name', text: list.name, title: t.key('js.lists.open') });
            head.appendChild(name);
            head.appendChild(el('span', { className: 'list-count text-muted',
                text: t.key(list.items === 1 ? 'js.lists.count_one' : 'js.lists.count_many', { n: list.items }) }));
            if (list.own && list.visibility) {
                var chip = visChip(list, !!App.listEdit, unseen(list, state));
                if (App.listEdit) chip.addEventListener('click', function () { openEdit(list, chip, 'vis'); });
                head.appendChild(chip);
            }
            c.appendChild(head);
            if (list.excerpt) c.appendChild(el('div', { className: 'list-desc text-muted', text: String(list.excerpt) }));

            var acts = el('div', { className: 'list-card-acts' });
            if (shareEnabled() && (!list.own || list.visibility === 'public' || list.visibility === 'friends')) {
                acts.appendChild(shareButton(list, state));
            }
            if (list.own) {
                if (App.listEdit) {
                    var edit = el('button', { type: 'button', className: 'btn btn-secondary btn-small list-edit',
                                              text: t.key('js.common.edit'), title: t.key('js.lists.edit_title') });
                    edit.addEventListener('click', function () { openEdit(list, edit, ''); });
                    acts.appendChild(edit);
                }
                var del = el('button', { type: 'button', className: 'btn btn-danger-soft btn-small list-del', text: t.key('js.common.delete') });
                var disarmTimer = 0;
                var disarm = function () { clearTimeout(disarmTimer); del.dataset.armed = '0'; del.textContent = t.key('js.common.delete'); };
                del.addEventListener('click', async function () {
                    if (del.dataset.armed !== '1') {
                        del.dataset.armed = '1';
                        del.textContent = t.key('js.lists.delete_sure');
                        disarmTimer = setTimeout(function () { if (del.dataset.armed === '1') disarm(); }, 4000);
                        return;
                    }
                    del.disabled = true;
                    var r = await post('user_lists', { op: 'delete', id: list.id });
                    del.disabled = false;
                    if (!r || !r.success) { disarm(); listFailed(r); return; }
                    state.lists = state.lists.filter(function (x) { return x.id !== list.id; });
                    render();
                });
                acts.appendChild(del);
            }
            if (acts.children.length) c.appendChild(acts);

            name.addEventListener('click', function () { openListOverlay(list, state); });
            return c;
        }

        function render() {
            paintTotal();
            box.textContent = '';
            if (!state.lists.length) {
                box.appendChild(cfg.searchEl && cfg.searchEl.value.trim() ? window.nothingFound(cfg.searchEl, load) : el('div', { className: 'pf-empty', text: t.key('js.lists.none') }));
                return;
            }
            state.lists.forEach(function (l) { box.appendChild(card(l)); });
        }

        function options() { return [document.getElementById('ul-items'), document.getElementById('ul-files')]; }
        var asked = null, seq = 0;

        async function load() {
            var mine = ++seq;
            asked = searchKey(cfg.searchEl, options());
            box.textContent = '';
            box.appendChild(el('div', { className: 'pf-loading', text: t.key('js.common.loading') }));
            var qs = 'user_lists';
            if (cfg.user) qs += '&user=' + encodeURIComponent(cfg.user);
            if (cfg.searchEl && cfg.searchEl.value.trim()) {
                qs += '&search=' + encodeURIComponent(cfg.searchEl.value.trim());
                var opt = options();
                if (opt[0] && opt[0].checked) qs += '&items=1';
                if (opt[1] && opt[1].checked) qs += '&files=1';
            }
            var j = await get(qs);
            if (mine !== seq) return;
            if (!j.success) {
                box.replaceChildren(loadFailed(j));
                return;
            }
            state.ctx = { sharing: !!j.sharing, sectionShown: j.section_shown !== false };
            state.owner = String(j.owner || '');
            state.lists = (j.lists || []).map(function (l) { return Object.assign({}, l, { own: !!j.own }); });
            state.loaded = true;
            render();
        }
        function paintTotal() {
            if (!cfg.totalEl) return;
            cfg.totalEl.textContent = state.lists.length
                ? t.key(state.lists.length === 1 ? 'js.lists.count_lists_one' : 'js.lists.count_lists_many', { n: state.lists.length })
                : '';
        }
        document.addEventListener('lists:section', function (e) {
            if (!state.loaded) return;
            state.ctx.sectionShown = !!e.detail.shown;
            render();
            if (e.detail.shown) document.querySelectorAll('.list-vis-unseen').forEach(function (n) { n.remove(); });
        });

        itemsBoxFor = function (holder, list, hooks) { return itemsBox(holder, list, hooks); };
        state.reload = load;
        return { load: load, changed: function () {
            return searchKey(cfg.searchEl, options()) !== asked;
        }, create: async function (name, extra) {
            var r = await post('user_lists', Object.assign({ op: 'create', name: name }, extra || {}));
            if (r.success) await load();
            return r;
        }, open: function (slug) {
            var hit = null;
            state.lists.forEach(function (l) { if (!hit && l.slug === slug) hit = l; });
            if (hit) openListOverlay(hit, state);
            return !!hit;
        } };
    }

    var LIST_VIS_ICON = { 'private': 'bi-lock', 'friends': 'bi-people', 'public': 'bi-globe2' };
    function listVisOf(v) { return v === 'friends' || v === 'public' ? v : 'private'; }
    function visChip(list, button, hiddenYet) {
        var v = listVisOf(list.visibility), word = t.key('js.lists.vis_' + v);
        var c = el(button ? 'button' : 'span', { className: 'list-vis list-vis-' + v, dataset: { vis: v } },
                   [Dom.glyph(LIST_VIS_ICON[v]), el('span', { className: 'list-vis-t', text: word }),
                    hiddenYet ? el('span', { className: 'list-vis-unseen', text: t.key('js.lists.unseen') }) : null]);
        if (button) {
            c.type = 'button';
            c.setAttribute('aria-label', t.key('js.lists.vis_aria', { state: word }));
            c.title = t.key('js.lists.vis_change');
        } else {
            c.title = t.key('js.lists.vis_aria', { state: word });
        }
        return c;
    }

    function unseen(list, state) {
        return !!list.own && listVisOf(list.visibility) !== 'private' && !!state && !!state.ctx.sharing && state.ctx.sectionShown === false;
    }
    async function showSection() {
        var r = await post('user_privacy', { lists_public: 1 });
        if (!r.success) { listFailed(r); return false; }
        var box = document.getElementById('acc-lists-public');
        if (box) box.checked = true;
        document.dispatchEvent(new CustomEvent('lists:section', { detail: { shown: true } }));
        return true;
    }

    function shareEnabled() {
        return !!document.querySelector('[data-share="1"]');
    }
    function listAddress(list, state) {
        var owner = (state && state.owner) || '';
        if (!owner || !list.slug) return '';
        var u;
        try { u = new URL(location.href); } catch (e) { return ''; }
        u.search = '';
        u.hash = '';
        u.searchParams.set('action', 'u');
        u.searchParams.set('name', owner);
        return u.href + '#list:' + encodeURIComponent(list.slug);
    }
    function shareButton(list, state) {
        var b = el('button', { type: 'button', className: 'btn btn-secondary btn-small share-btn list-share',
                               text: t.key('js.lists.share'), title: t.key('js.lists.share_link') });
        var copy = function (near) {
            var url = listAddress(list, state);
            if (url) window.ShareLink(near, url, t.key('js.lists.share_link'));
        };
        b.addEventListener('click', function () {
            if (!unseen(list, state)) { copy(b); return; }
            window.askInPlace(b, t.key('js.lists.unseen_ask'), async function () {
                if (await showSection()) setTimeout(function () { copy(b.isConnected ? b : document.querySelector('.list-card[data-list-id="' + list.id + '"] .list-share') || document.body); }, 0);
                return false;
            }, { life: 15000 });
        });
        return b;
    }

    function openListOverlay(list, state) {
        var box = document.getElementById('list-overlay');
        if (!box) return;
        var head = document.getElementById('lo-title');
        var body = document.getElementById('lo-body');
        head.textContent = '';
        head.appendChild(el('span', { className: 'lo-name', text: list.name }));
        head.appendChild(el('span', { className: 'list-count text-muted',
            text: t.key(list.items === 1 ? 'js.lists.count_one' : 'js.lists.count_many', { n: list.items }) }));
        if (list.own && list.visibility) head.appendChild(visChip(list, false, unseen(list, state)));
        if (shareEnabled() && (!list.own || list.visibility === 'public' || list.visibility === 'friends')) head.appendChild(shareButton(list, state));
        body.textContent = '';
        var desc = el('div', { className: 'list-desc-full rt-body', hidden: true });
        var shownHtml = null;
        body.appendChild(desc);
        body.appendChild(itemsBoxFor(head, list, { onList: function (info) {
            var html = typeof info.description_html === 'string' ? info.description_html : '';
            if (html === shownHtml) return;
            shownHtml = html;
            desc.innerHTML = html;
            desc.hidden = html === '';
        } }));
        box.hidden = false;
        if (listLayer) listLayer.on();
        App.listDirty = false;
        App.listReload = state && state.reload ? state.reload : null;
    }
    var listLayer = null;
    function closeListOverlay() {
        var box = document.getElementById('list-overlay');
        if (!box) return;
        box.hidden = true;
        if (listLayer) listLayer.off();
        var reload = App.listReload;
        var dirty = App.listDirty;
        App.listDirty = false;
        if (!dirty || !reload) return;
        if (App.listWrites > 0) App.listReloadWhenIdle = reload;
        else reload();
    }
    function initListOverlay() {
        var box = document.getElementById('list-overlay');
        if (!box) return;
        listLayer = App.escLayer(box, closeListOverlay);
        closeOnBackdrop(box, closeListOverlay);
        var x = document.getElementById('lo-close');
        if (x) x.addEventListener('click', closeListOverlay);
    }
    var itemsBoxFor = function () { return el('div'); };

    function initLists() {
        var shared = String(location.hash || '').indexOf('#list:') === 0 && document.getElementById('profile-body') ? decodeURIComponent(location.hash.slice(6)) : '';
        var notThere = function () { window.siteToast({ text: 'js.lists.not_there', key: 'list-not-there', life: 12000 }); };
        var own = document.getElementById('account-lists');
        var pub = document.getElementById('pl-cards');
        if (own) {
            var box = document.getElementById('ul-cards');
            var searchEl = document.getElementById('ul-search');
            var api = listCardsInto(box, {
                trackers: trackersFrom(own), searchEl: searchEl,
                totalEl: document.getElementById('ul-total'),
            });
            var timer = 0;
            var wider = [document.getElementById('ul-items'), document.getElementById('ul-files')];
            if (searchEl) searchEl.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(api.load, 350); });
            wider.forEach(function (c) {
                if (c) c.addEventListener('change', function () {
                    if (!api.changed()) return;
                    clearTimeout(timer);
                    api.load();
                });
            });
            var mk = document.getElementById('ul-new');
            if (mk) mk.addEventListener('click', function () { newListInline(own, api); });
            App.whenOpened(box, api.load);
        }
        if (pub) {
            var body = document.getElementById('profile-body');
            var papi = listCardsInto(pub, {
                trackers: trackersFrom(body || pub),
                user: body ? body.dataset.user : '',
                searchEl: document.getElementById('pl-search'),
                totalEl: document.getElementById('pl-total'),
            });
            var t2 = 0;
            var ps = document.getElementById('pl-search');
            if (ps) ps.addEventListener('input', function () { clearTimeout(t2); t2 = setTimeout(papi.load, 350); });
            papi.load().then(function () { if (shared && !papi.open(shared)) notThere(); });
        } else if (shared) {
            notThere();
        }
    }

    function newListInline(section, api) {
        var holder = section.querySelector('.profile-toolbar');
        if (!holder) return;
        var open = section.querySelector('.list-new-form');
        if (open) { open.remove(); return; }
        var form = el('div', { className: 'list-new-form' });
        var input = el('input', { type: 'text', className: 'profile-search', maxlength: 80, placeholder: t.key('js.lists.new_ph') });
        var go = el('button', { type: 'button', className: 'btn btn-small', text: t.key('js.lists.create') });
        var msg = el('span', { className: 'text-muted list-add-msg', role: 'status' });
        var submit = async function () {
            if (go.disabled) return;
            var v = input.value.trim();
            if (!v) { input.focus(); return; }
            go.disabled = true;
            var r = await viaLayer(function (extra) { return api.create(v, extra); }, go, function (m) { msg.textContent = m || ''; });
            if (layerWaiting(go)) return;
            go.disabled = false;
            if (!r.success) { msg.textContent = why(r); return; }
            form.remove();
        };
        go.addEventListener('click', submit);
        input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); submit(); } });
        form.appendChild(input); form.appendChild(go); form.appendChild(msg);
        holder.after(form);
        input.focus();
    }

    document.addEventListener('DOMContentLoaded', function () {
        initListOverlay();
        initLists();
    });

    Object.assign(App, { listVisOf, showSection });
})();
