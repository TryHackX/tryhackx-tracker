(function () {
    'use strict';

    var BASE = (typeof APP_BASE === 'string') ? APP_BASE : '';

    var el = Dom.el;


    var CODES = { flood: 1, too_long: 1, muted: 1, empty: 1, invalid_body: 1, disabled: 1,
                  no_permission: 1, login_required: 1, not_found: 1, rate_limit: 1,
                  too_large: 1, bad_code: 1 };
    var OVER = { login_required: 'js.shout.signed_out', no_permission: 'js.shout.no_view', disabled: 'js.shout.err_disabled' };
    function errText(r, maxChars) {
        if (r && (r.lost || r.error === 'invalid_body') && r.message) return r.message;
        var code = (r && r.error) || 'failed';
        if (typeof code !== 'string') code = 'failed';
        if (code === 'flood') return t.key('js.shout.err_flood', { seconds: Number(r.retry_after || 0) });
        if (code === 'too_long') return t.key('js.shout.err_too_long', { limit: Number(r.limit || maxChars || 0) });
        if (code === 'muted') return r.message;
        if (code === 'too_large') return t.key('js.shout.err_too_large', { kb: Number(r.limit || r.kb || 0) });
        if (CODES[code]) return t.key('js.shout.err_' + code);
        if (/\s/.test(code)) return code;
        return t.key('js.shout.err_failed');
    }

    function emoteErr(r) {
        var m = r && typeof r.message === 'string' ? r.message.trim() : '';
        return m || errText(r);
    }

    var askInPlace = window.askInPlace;

    var Picker = window.EmojiPicker;

    function emoteImg(row, cls) {
        return el('img', { className: cls, src: row.url, alt: ':' + row.code + ':',
                           title: row.name || row.code, loading: 'lazy' });
    }

    function lightbox() { return window.SiteLightbox; }

    function mountShoutbox() {
        var box = document.getElementById('shoutbox');
        if (!box) return;

        var listEl = document.getElementById('shout-list');
        var olderBtn = document.getElementById('shout-older');
        var ta = document.getElementById('shout-body');
        var sendBtn = document.getElementById('shout-send');
        var countEl = document.getElementById('shout-count');
        var noteEl = document.getElementById('shout-note');
        var fmtEl = document.getElementById('shout-body-format');
        var emojiBtn = document.getElementById('shout-emoji');
        var refreshBtn = document.getElementById('shout-refresh');
        var pinnedEl = document.getElementById('shout-pinned');
        var jumpBtn = document.getElementById('shout-jump');
        var jumpN = jumpBtn ? jumpBtn.querySelector('.shout-jump-n') : null;
        if (!listEl) return;

        var newestTop = box.dataset.order === 'top';
        var cursor = Number(box.dataset.newest || 0);
        var oldest = Number(box.dataset.oldest || 0);
        var since = Number(box.dataset.now || 0);
        var live = 0;
        var maxChars = Number(box.dataset.max || 500) || 500;
        var format = box.dataset.format || 'bbcode';
        var meId = Number(box.dataset.me || 0);
        var mayModerate = box.dataset.mayModerate === '1';
        var emptyEl = document.getElementById('shout-empty');
        var seen = 0;
        var seeing = false;
        var endInView = !window.IntersectionObserver;
        var flight = null;
        var answered = 0;
        var over = false;
        var later = {};
        var timer = 0;
        var swapping = false;

        function visible() { return !document.hidden && box.offsetParent !== null; }

        function rowOf(id) { return document.getElementById('shout-' + Number(id)); }

        function folded(row) { return !!row.querySelector('.shout-show[aria-expanded="false"]'); }
        function unfold(btn) {
            var row = btn.closest('.shout-row'), open = folded(row);
            btn.setAttribute('aria-expanded', String(open));
            btn.textContent = t.key(open ? 'js.shout.hide' : 'js.shout.show');
            row.querySelector('.shout-body').hidden = !open;
        }

        function note(text) { if (noteEl) noteEl.textContent = text || ''; }

        var stick = true;
        var unseen = 0;
        var autoUntil = 0;
        function reduceMotion() {
            return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        }
        function fromEnd() {
            return newestTop ? listEl.scrollTop : listEl.scrollHeight - listEl.scrollTop - listEl.clientHeight;
        }
        function atEnd(slack) { return fromEnd() < (slack === undefined ? 40 : slack); }
        function hideJump() {
            unseen = 0;
            if (!jumpBtn) return;
            jumpBtn.hidden = true;
            if (jumpN) jumpN.textContent = '';
        }
        function showJump(n) {
            unseen += n;
            if (!jumpBtn || unseen <= 0) return;
            if (jumpN) jumpN.textContent = String(unseen);
            jumpBtn.hidden = false;
        }
        function toEnd(smooth) {
            var top = newestTop ? 0 : listEl.scrollHeight;
            stick = true;
            hideJump();
            if (smooth && !reduceMotion() && typeof listEl.scrollTo === 'function') {
                autoUntil = Date.now() + 900;
                try { listEl.scrollTo({ top: top, behavior: 'smooth' }); return; } catch (e) { }
            }
            autoUntil = 0;
            listEl.scrollTop = top;
        }

        function who(r) {
            var name = String(r.user || '');
            var pic = window.userAvatarImg({ username: name, avatar: String(r.avatar || '') }, 20, 'avatar shout-av');
            var kids = pic ? [pic, name] : [name];
            return (Number(r.user_id) || 0) > 0
                ? el('a', { className: 'shout-who', title: name, href: BASE + '?action=u&name=' + encodeURIComponent(name) }, kids)
                : el('span', { className: 'shout-who', title: name }, kids);
        }

        function renderRow(r) {
            var name = String(r.user || '');
            var row = el('div', { className: 'shout-row' + (r.own ? ' shout-row-own' : '') + (r.mentions_me ? ' shout-row-mention' : '') + (r.system ? ' shout-row-system' : '') });
            row.id = 'shout-' + (Number(r.id) || 0);
            row.dataset.id = String(Number(r.id) || 0);
            row.dataset.user = name;
            row.appendChild(who(r));
            row.appendChild(timeEl(r));
            var mark = editedMark(r, 'shout-ed-' + (Number(r.id) || 0));
            if (mark) row.appendChild(mark);
            if (r.blocked) {
                row.appendChild(el('span', { className: 'shout-fold text-muted', id: 'shout-fold-' + (Number(r.id) || 0) }, [t.key('js.shout.blocked'), ' ',
                    el('button', { type: 'button', className: 'shout-show', 'aria-expanded': 'false', text: t.key('js.shout.show') })]));
            }
            var words = Dom.rich(r.html, 'shout-body rt-body', 'span');
            words.hidden = !!r.blocked;
            row.appendChild(words);
            var ctl = [];
            if (r.editable) {
                ctl.push(el('button', { type: 'button', className: 'shout-edit', title: t.key('js.shout.edit_title'),
                                        'aria-label': t.key('js.common.edit'),
                                        'data-left': Number(r.edit_left) > 0 ? String(Number(r.edit_left)) : null },
                            Dom.glyph('bi-pencil')));
            }
            if (mayModerate) ctl.push(pinButton(!!r.pinned));
            if (r.deletable) {
                ctl.push(el('button', { type: 'button', className: 'shout-del',
                                        title: t.key('js.shout.delete_title'), 'aria-label': t.key('js.common.delete'),
                                        'data-left': Number(r.del_left) > 0 ? String(Number(r.del_left)) : null },
                            Dom.glyph('bi-trash')));
            }
            if (r.can_report) ctl.push(reportButton(!!r.reported));
            if (ctl.length) row.appendChild(el('span', { className: 'shout-ctl' }, ctl));
            stampDeadlines(row, Date.now());
            return row;
        }

        function reportButton(on) {
            var b = el('button', { type: 'button', className: 'shout-report' + (on ? ' shout-report-on' : '') },
                       Dom.glyph(on ? 'bi-flag-fill' : 'bi-flag'));
            labelReport(b, on);
            return b;
        }
        function labelReport(b, on) {
            b.classList.toggle('shout-report-on', !!on);
            b.title = t.key(on ? 'js.shout.reported_title' : 'js.shout.report_title');
            b.setAttribute('aria-label', t.key(on ? 'js.shout.reported' : 'js.shout.report'));
            if (on) b.setAttribute('aria-pressed', 'true'); else b.removeAttribute('aria-pressed');
            var i = b.querySelector('i');
            if (i) i.className = 'bi ' + (on ? 'bi-flag-fill' : 'bi-flag');
        }
        function reportLine(b) {
            var row = b.closest('.shout-row');
            if (!row) return;
            if (b.classList.contains('shout-report-on')) {
                window.pubTip(b, t.key('js.shout.reported_title'));
                return;
            }
            if (!window.Reports) return;
            window.Reports.open(b, row, { kind: 'shout', id: Number(row.dataset.id) || 0 }, function () { labelReport(b, true); });
        }

        function pinButton(on) {
            var b = el('button', { type: 'button', className: 'shout-pin' + (on ? ' shout-pin-on' : '') },
                       Dom.glyph(on ? 'bi-pin-angle-fill' : 'bi-pin-angle'));
            labelPin(b, on);
            return b;
        }
        function labelPin(b, on) {
            b.classList.toggle('shout-pin-on', !!on);
            b.title = t.key(on ? 'js.shout.unpin_title' : 'js.shout.pin_title');
            b.setAttribute('aria-label', t.key(on ? 'js.shout.unpin' : 'js.shout.pin'));
            var i = b.querySelector('i');
            if (i) i.className = 'bi ' + (on ? 'bi-pin-angle-fill' : 'bi-pin-angle');
        }
        function syncPins(pinnedId) {
            Array.prototype.forEach.call(listEl.querySelectorAll('.shout-row .shout-pin'), function (b) {
                var row = b.closest('.shout-row');
                labelPin(b, pinnedId > 0 && !!row && (Number(row.dataset.id) || 0) === pinnedId);
            });
        }

        function timeEl(r) {
            var span = el('span', { className: 'shout-time', title: String(r.at || '') });
            var day = String(r.day || ''), time = String(r.time || '');
            if (day !== '') {
                span.appendChild(el('span', { className: 'shout-dow', 'data-dow': String(Number(r.dow) || 0), text: day }));
                span.appendChild(document.createTextNode(' ' + time));
            } else {
                span.appendChild(document.createTextNode(time));
            }
            return span;
        }

        function editedMark(r, id) {
            if (!r || !r.edited) return null;
            var mod = !!r.edited_mod, at = String(r.edited_at || '');
            return el('span', { className: 'shout-edited' + (mod ? ' shout-edited-mod' : ''), id: id || null,
                                title: t.key(mod ? 'js.shout.edited_mod_title' : 'js.shout.edited_title', { at: at }),
                                'data-at': at, text: t.key(mod ? 'js.shout.edited_mod' : 'js.shout.edited') });
        }

        function stampDeadlines(scope, base) {
            Array.prototype.forEach.call(scope.querySelectorAll('.shout-edit[data-left], .shout-del[data-left]'), function (b) {
                if (b.dataset.until) return;
                var left = Number(b.dataset.left) || 0;
                if (left > 0) b.dataset.until = String(Math.round(base + left * 1000));
            });
        }

        function expire() {
            var now = Date.now();
            Array.prototype.forEach.call(listEl.querySelectorAll('.shout-edit[data-until], .shout-del[data-until]'), function (b) {
                if (Number(b.dataset.until) > now) return;
                var row = b.closest('.shout-row');
                if (row && row.classList.contains('shout-editing') && b.classList.contains('shout-edit')) return;
                var group = b.parentElement;
                b.remove();
                if (group && group.classList.contains('shout-ctl') && !group.children.length) group.remove();
            });
        }

        function renderPinned(row) {
            syncPins(row ? Number(row.id) || 0 : 0);
            if (!pinnedEl) return;
            pinnedEl.textContent = '';
            if (!row) { pinnedEl.hidden = true; delete pinnedEl.dataset.id; return; }
            pinnedEl.dataset.id = String(Number(row.id) || 0);
            pinnedEl.hidden = false;
            pinnedEl.appendChild(el('span', { className: 'shout-pin-icon', 'aria-hidden': 'true' },
                                    Dom.glyph('bi-pin-angle-fill')));
            pinnedEl.appendChild(who(row));
            var mark = editedMark(row, 'shout-pinned-ed');
            if (mark) pinnedEl.appendChild(mark);
            pinnedEl.appendChild(Dom.rich(row.html, 'shout-body rt-body', 'span'));
            if (mayModerate) {
                pinnedEl.appendChild(el('button', { type: 'button', className: 'shout-unpin',
                                                    title: t.key('js.shout.unpin_title'), 'aria-label': t.key('js.shout.unpin') },
                                        Dom.glyph('bi-x-lg')));
            }
        }

        async function pin(id, on) {
            if (!id) return;
            var r = await postJson('shout_pin', { id: id, pin: !!on });
            if (r.error === 'not_found') dropRow(id);
            if (!r.success) { note(errText(r, maxChars)); return; }
            note('');
            renderPinned(r.pinned || null);
        }

        function place(row) {
            var id = Number(row.dataset.id), at = newestTop ? listEl.firstElementChild : listEl.lastElementChild;
            while (at && !(Number(at.dataset.id) < id)) at = newestTop ? at.nextElementSibling : at.previousElementSibling;
            listEl.insertBefore(row, newestTop ? at : (at ? at.nextSibling : listEl.firstChild));
            if (emptyEl) emptyEl.hidden = true;
        }

        function dropRow(id) {
            var row = rowOf(id);
            if (row) row.remove();
            if (pinnedEl && Number(pinnedEl.dataset.id) === Number(id)) renderPinned(null);
            if (listEl.querySelector('.shout-row')) return;
            if (olderBtn && !olderBtn.hidden) older(); else if (emptyEl) emptyEl.hidden = false;
        }

        function appendRows(rows, opts) {
            // Measured now: the browser tells of a scroll one frame later.
            var wasHeight = listEl.scrollHeight, wasTop = listEl.scrollTop;
            var following = listEl.clientHeight <= 0 ? stick : (atEnd() || (stick && Date.now() < autoUntil));
            if (!following) stick = false;
            var added = (rows || []).filter(function (r) {
                var id = Number(r && r.id) || 0;
                if (!id || rowOf(id)) return false;
                place(renderRow(r));
                if (!oldest || id < oldest) oldest = id;
                return true;
            });
            if (added.length) {
                if ((opts && opts.mine) || following) {
                    toEnd(true);
                } else {
                    if (newestTop) listEl.scrollTop = wasTop + (listEl.scrollHeight - wasHeight);
                    showJump(added.length);
                }
            }
            return added;
        }

        function holding(change) {
            if (stick) {
                var n = change();
                if (n && listEl.clientHeight > 0) toEnd(false);
                return n;
            }
            var edge = listEl.getBoundingClientRect().top;
            var seenAt = Array.prototype.map.call(listEl.querySelectorAll('.shout-row'), function (row) { return { row: row, at: row.getBoundingClientRect() }; })
                .filter(function (x) { return x.at.bottom > edge; });
            var done = change();
            var kept = seenAt.filter(function (x) { return x.row.isConnected; })[0];
            if (kept) listEl.scrollTop += kept.row.getBoundingClientRect().top - kept.at.top;
            return done;
        }

        function busy(row) { return row.matches('.shout-editing, .shout-asking') || !!row.querySelector('.report-box'); }

        function same(a, b) {
            var mark = function (row) { var m = row.querySelector('.shout-edited'); return m ? m.dataset.at : ''; };
            return mark(a) === mark(b) && a.classList.contains('shout-row-mention') === b.classList.contains('shout-row-mention')
                && a.querySelector('.shout-body').innerHTML === b.querySelector('.shout-body').innerHTML;
        }

        function settle() {
            var waiting = Object.keys(later);
            return waiting.length ? holding(function () { return waiting.filter(settled).length; }) : 0;
        }
        function settled(id) {
            var row = rowOf(id), r = later[id];
            if (row && busy(row)) return false;
            delete later[id];
            if (!r) { if (row) dropRow(id); return !!row; }
            var fresh = renderRow(r);
            if (!row) { place(fresh); return true; }
            if (same(row, fresh)) return false;
            var held = row.contains(document.activeElement) ? document.activeElement.className : '';
            row.replaceWith(fresh);
            var control = held && fresh.getElementsByClassName(held)[0];
            if (control) control.focus({ preventScroll: true });
            return true;
        }

        function catchUp(j) {
            (j.gone || []).forEach(function (id) { later[id] = null; });
            (j.changed || []).forEach(function (r) {
                later[r.id] = r;
                if (r.mentions_me) seen = 0;
            });
            if (j.first > oldest) {
                Array.prototype.forEach.call(listEl.querySelectorAll('.shout-row'), function (row) { if (Number(row.dataset.id) < j.first && row.dataset.id !== pinnedEl.dataset.id) later[row.dataset.id] = null; });
                oldest = j.first;
                if (olderBtn) olderBtn.hidden = true;
            }
            var n = settle();
            if (j.pinned === undefined) return n;
            renderPinned(j.pinned);
            return n + 1;
        }

        async function markSeen() {
            if (!meId || seeing || cursor <= seen || !stick || !endInView || !visible()) return;
            var id = cursor;
            seeing = true;
            var r = await postJson('shout_seen', { id: id });
            seeing = false;
            if (!r.success) return;
            seen = id;
            if (seen === cursor && window.NavUnread) window.NavUnread.shoutRead();
            markSeen();
        }

        function stop() { if (timer) { clearInterval(timer); timer = 0; } }

        function pace(seconds) {
            if (seconds === live && (timer || !seconds)) return;
            stop();
            live = seconds;
            if (live > 0) timer = setInterval(poll, live * 1000);
        }

        function fetchNew() {
            if (!flight) flight = ask().finally(function () { flight = null; answered = Date.now(); });
            return flight;
        }

        async function ask() {
            var added = [], n = 0, again = false, bad = null;
            for (var i = 0; i < 20; i++) {
                var j = await getJson('shout_list&after=' + cursor + '&from=' + oldest + '&since=' + since + '&pin=' + (Number(pinnedEl && pinnedEl.dataset.id) || 0));
                if (!j.success) { bad = j; break; }
                if (stale(j)) { if (again) break; again = true; continue; }
                if (over) { over = false; note(''); }
                n += catchUp(j);
                added = added.concat(appendRows(j.rows));
                cursor = Math.max(cursor, Number(j.newest) || 0);
                since = Number(j.now) || since;
                pace(Number(j.live) || 0);
                if (!j.more) break;
            }
            markSeen();
            if (added.length) window.dispatchEvent(new CustomEvent('shout:new', { detail: { rows: added } }));
            if (bad && OVER[bad.error]) {
                stop();
                over = true;
                note(t.key(bad.error === 'login_required' && !meId ? 'js.shout.err_login_required' : OVER[bad.error]));
            }
            return bad || added.length + n;
        }

        function poll() { return !live || !visible() || swapping || flight ? Promise.resolve(null) : fetchNew(); }

        function stale(j) {
            var mine = String(t.lang || '');
            return !!(j && j.success && j.lang && mine && String(j.lang) !== mine);
        }

        var refreshCool = 0;
        async function refresh() {
            if (!refreshBtn || refreshBtn.disabled) return;
            refreshBtn.disabled = true;
            refreshBtn.classList.add('is-spinning');
            note('');
            var r = await fetchNew();
            refreshBtn.classList.remove('is-spinning');
            if (r === 0) window.pubTip(refreshBtn, t.key('js.shout.nothing_new'));
            else if (r && r.lost) window.pubTip(refreshBtn, r.message);
            else if (r && r.error && !OVER[r.error]) note(errText(r, maxChars));
            clearTimeout(refreshCool);
            refreshCool = setTimeout(function () { refreshBtn.disabled = false; }, 2000);
        }

        async function older(page) {
            if (!olderBtn || olderBtn.disabled || !oldest) return false;
            olderBtn.disabled = true;
            listEl.setAttribute('aria-busy', 'true');
            var from = 'shout_list&before=' + oldest + (page ? '&page=1' : '');
            var j = await getJson(from);
            if (stale(j)) j = await getJson(from);
            olderBtn.disabled = false;
            setTimeout(function () { listEl.removeAttribute('aria-busy'); }, 0);
            if (!j.success) { note(errText(j, maxChars)); return false; }
            var rows = j.rows || [];
            if (!rows.length) { olderBtn.hidden = true; note(t.key('js.shout.no_more')); return false; }
            var wasHeight = listEl.scrollHeight, wasTop = listEl.scrollTop;
            var frag = document.createDocumentFragment();
            (newestTop ? rows.slice().reverse() : rows).forEach(function (r) {
                var id = Number(r && r.id) || 0;
                if (!id || rowOf(id)) return;
                frag.appendChild(renderRow(r));
                if (!oldest || id < oldest) oldest = id;
            });
            if (emptyEl) emptyEl.hidden = true;
            if (newestTop) {
                listEl.appendChild(frag);
            } else {
                listEl.insertBefore(frag, listEl.firstChild);
                listEl.scrollTop = wasTop + (listEl.scrollHeight - wasHeight);
            }
            olderBtn.hidden = !j.has_more;
            renderPinned(j.pinned || null);
            note('');
            return true;
        }

        async function land(id) {
            stick = false;
            for (var i = 0; i < 10 && !rowOf(id) && id < oldest && olderBtn && !olderBtn.hidden; i++) if (!await older(true)) break;
            var row = rowOf(id);
            if (!row) { note(t.key('js.shout.err_not_found')); toEnd(false); return; }
            stick = false;
            var lr = listEl.getBoundingClientRect(), at = row.getBoundingClientRect();
            listEl.scrollTop += at.top - lr.top - (lr.height - at.height) / 2;
            at = row.getBoundingClientRect();
            if (at.top < 0 || at.bottom > window.innerHeight) window.scrollBy(0, at.top - window.innerHeight / 2);
            row.classList.add('shout-target');
            setTimeout(function () { row.classList.remove('shout-target'); }, 4000);
        }
        function aim() {
            var named = /^#shout-(\d{1,15})$/.exec(location.hash);
            if (named) land(Number(named[1]));
            return !!named;
        }

        function askDelete(btn) {
            var row = btn.closest('.shout-row');
            if (!row) return;
            if (row.classList.contains('shout-editing')) return;
            var id = Number(row.dataset.id) || 0;
            askInPlace(btn, t.key('js.shout.delete_q'), async function () {
                var r = await postJson('shout_delete', { id: id });
                if (r.success || r.error === 'not_found') { dropRow(id); note(''); return true; }
                if (r.error === 'too_late') {
                    note(t.key('js.shout.err_too_late_delete'));
                    btn.dataset.until = '1';
                    setTimeout(expire, 0);
                    return false;
                }
                note(errText(r, maxChars));
                return false;
            }, {
                host: row,
            });
        }

        function fitComposer() {
            if (!ta) return;
            var acts = box.querySelector('.shout-in-acts');
            if (!acts) return;
            if (ta.offsetWidth > 0 && acts.parentNode) {
                var cs = getComputedStyle(ta);
                var sb = ta.offsetWidth - ta.clientWidth
                       - (parseFloat(cs.borderLeftWidth) || 0) - (parseFloat(cs.borderRightWidth) || 0);
                acts.parentNode.style.setProperty('--shout-sb', Math.max(0, Math.round(sb)) + 'px');
            }
            var w = acts.getBoundingClientRect().width;
            if (w > 0) ta.style.paddingRight = Math.ceil(w + 14) + 'px';
        }

        function countUpdate() {
            if (!countEl || !ta) return;
            countEl.textContent = t.key('js.shout.chars', { n: ta.value.length, max: maxChars });
        }

        async function postShout(body, after) {
            var fmt = fmtEl && fmtEl.value ? fmtEl.value : format;
            var doPost = function (extra) { return postJson('shout_post', Object.assign({ body: body, format: fmt }, extra || {})); };
            var r = await window.Antispam.send(doPost, { button: sendBtn, note: note, action: 'shout_post' });
            if (!r || !r.success) {
                if (r && r.antispam) { if (!window.Antispam.waiting(sendBtn)) note(r.message || errText(r, maxChars)); }
                else note(errText(r, maxChars));
                if (r && r.lost) fetchNew();
                return false;
            }
            note(r.note || '');
            if (typeof after === 'function') after();
            if (r.row) {
                appendRows([r.row], { mine: true });
                if (stale(r)) { var mineRow = rowOf(r.row.id); if (mineRow) relabelRow(mineRow); }
            }
            if (flight) flight.then(fetchNew); else fetchNew();
            return true;
        }

        async function send() {
            if (!ta || !sendBtn || sendBtn.disabled) return;
            var body = ta.value.trim();
            if (!body) { ta.focus(); return; }
            if (window.ImagesEditor && window.ImagesEditor.busy(ta)) { note(t.key('js.images.wait_uploads')); return; }
            sendBtn.disabled = true;
            await postShout(body, function () { window.Drafts.sent(ta, body); });
            if (!window.Antispam.waiting(sendBtn)) sendBtn.disabled = false;
        }

        async function sendSticker(code) {
            if (!sendBtn || sendBtn.disabled) return;
            sendBtn.disabled = true;
            await postShout(':' + code + ':');
            if (!window.Antispam.waiting(sendBtn)) sendBtn.disabled = false;
        }

        function insert(text) {
            if (!ta) return false;
            var went = Picker.insert(ta, text, note);
            if (went) note('');
            return went;
        }

        var editing = null;
        var editSeq = 0;

        var viaPointer = false;
        box.addEventListener('pointerdown', function () { viaPointer = true; }, true);
        document.addEventListener('keydown', function () { viaPointer = false; }, true);

        function editErr(r) {
            var code = r && r.error;
            if (code === 'too_late') return t.key('js.shout.err_too_late_edit');
            if (code === 'no_permission') return t.key('js.shout.err_edit_denied');
            return errText(r, maxChars);
        }

        function buildEditor(id, body, fmt) {
            var base = 'shout-edit-' + id, taId = base + '-body';
            var form = el('div', { className: 'shout-edit-form', id: base });
            var tarea = el('textarea', { id: taId, className: 'pm-input shout-input shout-edit-input', rows: '2',
                                         maxlength: String(maxChars), 'aria-label': t.key('js.shout.edit_label') });
            tarea.value = body;
            if (fmt === 'plain') {
                form.appendChild(tarea);
            } else {
                var editor = el('div', { className: 'rt-editor pm-editor shout-editor shout-edit-editor' });
                var tabs = el('div', { className: 'rt-tabs' }, [
                    el('button', { type: 'button', className: 'rt-tab active', 'data-rt': 'write', text: t.key('js.shout.edit_write') }),
                    el('button', { type: 'button', className: 'rt-tab', 'data-rt': 'preview', text: t.key('js.shout.edit_preview') }),
                    el('input', { type: 'hidden', id: taId + '-format', value: fmt }),
                ]);
                var rail = document.getElementById('shout-body-tools');
                if (rail) {
                    var tools = rail.cloneNode(true);
                    tools.id = taId + '-tools';
                    tabs.appendChild(tools);
                }
                editor.appendChild(tabs);
                editor.appendChild(tarea);
                editor.appendChild(el('div', { className: 'rt-preview rt-body', id: taId + '-preview', hidden: true }));
                form.appendChild(editor);
            }
            var save = el('button', { type: 'button', className: 'btn btn-small shout-edit-save', text: t.key('js.common.save') });
            var cancel = el('button', { type: 'button', className: 'btn btn-secondary btn-small shout-edit-cancel', text: t.key('js.common.cancel') });
            var enote = el('span', { className: 'shout-edit-note', role: 'status', 'aria-live': 'polite' });
            form.appendChild(el('div', { className: 'shout-edit-acts' }, [save, cancel,
                el('span', { className: 'shout-edit-hint text-muted', text: t.key('js.shout.edit_hint') }), enote]));
            return { form: form, ta: tarea, save: save, cancel: cancel, enote: enote, taId: taId };
        }

        async function openEdit(btn) {
            var row = btn.closest('.shout-row');
            if (!row || row.classList.contains('shout-asking')) return;
            if (editing && editing.row === row) { editing.ta.focus({ preventScroll: true }); return; }
            if (editing && window.Drafts.unsent(editing.form).length) {
                window.Drafts.ask(editing.form, function () { closeEdit(false); openEdit(btn); });
                revealInList(editing.row);
                return;
            }
            var id = Number(row.dataset.id) || 0;
            if (!id) return;
            var mine = ++editSeq;
            btn.disabled = true;
            var j = await getJson('shout_edit&id=' + id);
            btn.disabled = false;
            if (mine !== editSeq || !row.isConnected || row.classList.contains('shout-asking')) return;
            if (!j.success) {
                if (j.error === 'not_found') dropRow(id);
                if (j.error === 'too_late' || j.error === 'no_permission') btn.remove();
                note(editErr(j));
                return;
            }
            if (editing) closeEdit(false);
            var ed = buildEditor(id, String(j.body || ''), String(j.format || format));
            ed.row = row; ed.id = id; ed.busy = false;
            var bodyEl = row.querySelector('.shout-body');
            if (bodyEl) { bodyEl.hidden = true; bodyEl.insertAdjacentElement('afterend', ed.form); }
            else row.appendChild(ed.form);
            row.classList.add('shout-editing');
            editing = ed;
            if (ed.form.querySelector('.rt-editor')) window.RichText.mount(ed.taId, { previewFor: 'shout' });
            ed.save.addEventListener('click', saveEdit);
            ed.cancel.addEventListener('click', function () { closeEdit(true); });
            ed.form.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeEdit(true); return; }
                if (e.target === ed.ta && e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.altKey && !e.metaKey && !e.isComposing) {
                    e.preventDefault();
                    saveEdit();
                }
            });
            revealInList(row);
            ed.ta.focus({ preventScroll: true });
            try { ed.ta.setSelectionRange(ed.ta.value.length, ed.ta.value.length); } catch (err) { }
            note('');
        }

        function revealInList(node) {
            var lr = listEl.getBoundingClientRect(), nr = node.getBoundingClientRect();
            if (lr.height <= 0) return;
            if (nr.top < lr.top || nr.height > lr.height) listEl.scrollTop += Math.floor(nr.top - lr.top) - 4;
            else if (nr.bottom > lr.bottom) listEl.scrollTop += Math.ceil(nr.bottom - lr.bottom) + 4;
        }

        function closeEdit(focusBack) {
            var ed = editing;
            if (!ed) return;
            editing = null;
            ed.form.remove();
            ed.row.classList.remove('shout-editing');
            var bodyEl = ed.row.querySelector('.shout-body');
            if (bodyEl) bodyEl.hidden = folded(ed.row);
            settle();
            expire();
            if (focusBack && !viaPointer) {
                var b = ed.row.querySelector('.shout-edit');
                if (b) b.focus({ preventScroll: true });
            }
        }

        async function saveEdit() {
            var ed = editing;
            if (!ed || ed.busy) return;
            var body = ed.ta.value.trim();
            if (!body) { ed.enote.textContent = t.key('js.shout.err_empty'); ed.ta.focus({ preventScroll: true }); return; }
            ed.busy = true;
            ed.save.disabled = true;
            var doPost = function (extra) { return postJson('shout_edit', Object.assign({ id: ed.id, body: body }, extra || {})); };
            var r = await window.Antispam.send(doPost, { button: ed.save, note: function (s) { ed.enote.textContent = s || ''; }, action: 'shout_edit' });
            ed.busy = false;
            if (!window.Antispam.waiting(ed.save)) ed.save.disabled = false;
            if (editing !== ed) return;
            if (!r.success) {
                if (r.error === 'not_found') later[ed.id] = null;
                if (r.antispam) { if (!window.Antispam.waiting(ed.save)) ed.enote.textContent = r.message || editErr(r); }
                else ed.enote.textContent = editErr(r);
                return;
            }
            var was = ed.row;
            delete later[ed.id];
            closeEdit(false);
            if (r.row) {
                var fresh = renderRow(r.row);
                if (stale(r)) relabelRow(fresh);
                was.replaceWith(fresh);
                if (pinnedEl && pinnedEl.dataset.id === String(Number(r.row.id) || 0)) renderPinned(r.row);
                var b = fresh.querySelector('.shout-edit');
                if (b && !viaPointer) b.focus({ preventScroll: true });
                if (stick) toEnd(false);
            }
            note(r.note || '');
        }

        function relabelRow(row) {
            Array.prototype.forEach.call(row.querySelectorAll('.shout-dow[data-dow]'), function (d) {
                var n = Number(d.dataset.dow) || 0;
                if (n >= 1 && n <= 7) d.textContent = t.key('js.common.dow_' + n);
            });
            var mark = row.querySelector('.shout-edited');
            if (mark) {
                var mod = mark.classList.contains('shout-edited-mod');
                mark.textContent = t.key(mod ? 'js.shout.edited_mod' : 'js.shout.edited');
                mark.title = t.key(mod ? 'js.shout.edited_mod_title' : 'js.shout.edited_title', { at: mark.dataset.at || '' });
            }
            var b;
            if ((b = row.querySelector('.shout-pin'))) labelPin(b, b.classList.contains('shout-pin-on'));
            if ((b = row.querySelector('.shout-edit'))) { b.title = t.key('js.shout.edit_title'); b.setAttribute('aria-label', t.key('js.common.edit')); }
            if ((b = row.querySelector('.shout-del'))) { b.title = t.key('js.shout.delete_title'); b.setAttribute('aria-label', t.key('js.common.delete')); }
            if ((b = row.querySelector('.shout-unpin'))) { b.title = t.key('js.shout.unpin_title'); b.setAttribute('aria-label', t.key('js.shout.unpin')); }
            if ((b = row.querySelector('.shout-report'))) labelReport(b, b.classList.contains('shout-report-on'));
            if ((b = row.querySelector('.shout-show'))) b.textContent = t.key(folded(row) ? 'js.shout.show' : 'js.shout.hide');
        }

        function relabelEdit(ed) {
            var tabs = ed.form.querySelectorAll('.rt-tab');
            if (tabs[0]) tabs[0].textContent = t.key('js.shout.edit_write');
            if (tabs[1]) tabs[1].textContent = t.key('js.shout.edit_preview');
            ed.save.textContent = t.key('js.common.save');
            ed.cancel.textContent = t.key('js.common.cancel');
            ed.ta.setAttribute('aria-label', t.key('js.shout.edit_label'));
            var hint = ed.form.querySelector('.shout-edit-hint');
            if (hint) hint.textContent = t.key('js.shout.edit_hint');
            var rail = document.getElementById('shout-body-tools');
            var copy = document.getElementById(ed.taId + '-tools');
            if (rail && copy) {
                var from = rail.querySelectorAll('button'), to = copy.querySelectorAll('button');
                for (var i = 0; i < to.length && i < from.length; i++) to[i].title = from[i].title;
                copy.setAttribute('aria-label', rail.getAttribute('aria-label') || '');
            }
        }

        function relabelAll() {
            Array.prototype.forEach.call(listEl.querySelectorAll('.shout-row'), relabelRow);
            if (pinnedEl) relabelRow(pinnedEl);
            if (editing) relabelEdit(editing);
            if (jumpBtn) {
                jumpBtn.title = t.key('js.shout.new_lines_title');
                var jt = jumpBtn.querySelector('.shout-jump-text');
                if (jt) jt.textContent = t.key('js.shout.new_lines');
            }
        }

        listEl.addEventListener('click', function (e) {
            if (!e.target.closest) return;
            if (e.target.closest('.shout-edit-form')) return;
            var del = e.target.closest('.shout-del');
            if (del && listEl.contains(del)) { askDelete(del); return; }
            var eb = e.target.closest('.shout-edit');
            if (eb && listEl.contains(eb)) { openEdit(eb); return; }
            var fold = e.target.closest('.shout-show');
            if (fold) { unfold(fold); return; }
            if (e.target.closest('.report-box')) return;
            var rp = e.target.closest('.shout-report');
            if (rp && listEl.contains(rp)) { reportLine(rp); return; }
            var p = e.target.closest('.shout-pin');
            if (p && listEl.contains(p)) {
                var row = p.closest('.shout-row');
                if (row) pin(Number(row.dataset.id) || 0, !p.classList.contains('shout-pin-on'));
            }
        });
        // The list is one stop for Tab; what opens in a line is Tab's again.
        var OPENED = '.shout-edit-form, .shout-confirm, .report-box';
        var quiet = function () { listEl.querySelectorAll('a[href], button, summary').forEach(function (n) { if (!n.closest(OPENED)) n.tabIndex = -1; }); };
        quiet();
        new MutationObserver(quiet).observe(listEl, { childList: true, subtree: true });
        listEl.addEventListener('keydown', function (e) {
            var step = { ArrowDown: 1, ArrowUp: -1, ArrowRight: 1, ArrowLeft: -1, Home: -1e6, End: 1e6 }[e.key];
            if (!step || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || e.target.closest(OPENED)) return;
            var rows = Array.prototype.slice.call(listEl.querySelectorAll('.shout-row')), row = e.target.closest('.shout-row'), to;
            if (!rows.length) return;
            e.preventDefault();
            if (row && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
                var parts = [row].concat(Array.prototype.filter.call(row.querySelectorAll('a[href], button, summary'), function (n) { return n.getClientRects().length > 0; }));
                to = parts[parts.indexOf(document.activeElement) + step];
            } else if (row) {
                to = rows[Math.min(rows.length - 1, Math.max(0, rows.indexOf(row) + step))];
            } else {
                var view = listEl.getBoundingClientRect();
                var inView = rows.filter(function (r) { var at = r.getBoundingClientRect(); return at.bottom > view.top + 2 && at.top < view.bottom - 2; });
                to = inView[newestTop ? 0 : inView.length - 1] || rows[0];
            }
            if (!to) return;
            if (rows.indexOf(to) !== -1) { to.tabIndex = -1; to.setAttribute('role', 'article'); to.setAttribute('aria-labelledby', to.id); }
            to.focus({ preventScroll: true });
            revealInList(to.closest('.shout-row'));
        });
        var skip = document.getElementById('shout-skip');
        if (skip && ta) skip.addEventListener('click', function (e) { e.preventDefault(); ta.focus(); });
        if (pinnedEl) {
            pinnedEl.addEventListener('click', function (e) {
                var b = e.target.closest ? e.target.closest('.shout-unpin') : null;
                if (b) pin(Number(pinnedEl.dataset.id) || 0, false);
            });
        }
        box.addEventListener('click', function (e) {
            var a = e.target && e.target.closest ? e.target.closest('a.shout-img-link') : null;
            if (!a || !box.contains(a)) return;
            if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            e.preventDefault();
            lightbox().open(a);
        });
        if (olderBtn) olderBtn.addEventListener('click', function () { older(); });
        if (refreshBtn) refreshBtn.addEventListener('click', refresh);
        if (sendBtn) sendBtn.addEventListener('click', send);
        if (ta) {
            var nameKey = window.Mentions.attach(ta, { from: 'shout_mentions', label: 'js.shout.mention_list', host: ta.closest('.shout-input-wrap') || ta.parentNode });
            ta.addEventListener('input', countUpdate);
            ta.addEventListener('input', fitComposer);
            ta.addEventListener('keydown', function (e) {
                if (nameKey(e)) return;
                if (e.key !== 'Enter' || e.shiftKey || e.ctrlKey || e.altKey || e.metaKey || e.isComposing) return;
                e.preventDefault();
                send();
            });
            countUpdate();
            fitComposer();
            window.addEventListener('resize', fitComposer);
            document.addEventListener('langswap', fitComposer);
            if (window.ResizeObserver) {
                var fitQueued = false;
                new ResizeObserver(function () {
                    if (fitQueued) return;
                    fitQueued = true;
                    requestAnimationFrame(function () { fitQueued = false; fitComposer(); });
                }).observe(ta);
            }
            if (format !== 'plain') window.RichText.mount('shout-body', { previewFor: 'shout', images: 'shout' });
            window.Drafts.bind(ta, 'shout', { format: fmtEl });
        }
        if (emojiBtn && ta) {
            Picker.mount({
                button: emojiBtn,
                host: emojiBtn.closest('.shout-input-wrap') || emojiBtn.closest('.shout-acts')
                      || emojiBtn.closest('.shout-compose') || box,
                insert: insert,
                sticker: sendSticker,
                emotes: box.dataset.emotes === '1',
                stickers: box.dataset.stickers === '1',
                files: (function () { try { return JSON.parse(box.dataset.emojiFiles || '{}') || {}; } catch (e) { return {}; } })(),
                fa: box.dataset.emojiFa || 'off',
                faVer: box.dataset.emojiFaV || '',
            });
        }

        if (!aim()) toEnd(false);
        window.addEventListener('hashchange', aim);
        stampDeadlines(listEl, (window.performance && performance.timeOrigin) ? performance.timeOrigin : Date.now());
        listEl.addEventListener('scroll', function () {
            if (listEl.clientHeight <= 0) return;
            if (autoUntil) {
                if (Date.now() < autoUntil && !atEnd(2)) return;
                autoUntil = 0;
            }
            stick = atEnd();
            if (stick) { hideJump(); markSeen(); }
        }, { passive: true });
        ['wheel', 'touchstart', 'pointerdown', 'keydown'].forEach(function (ev) {
            listEl.addEventListener(ev, function () { autoUntil = 0; }, { passive: true });
        });
        listEl.addEventListener('load', function (e) {
            if (e.target && e.target.tagName === 'IMG' && stick && !autoUntil) toEnd(false);
        }, true);
        if (window.ResizeObserver) {
            var lastH = listEl.clientHeight, wasStick = true;
            new ResizeObserver(function () {
                var h = listEl.clientHeight;
                if (h <= 0) { if (lastH > 0) wasStick = stick; lastH = 0; return; }
                var reappeared = lastH <= 0;
                lastH = h;
                if (reappeared) stick = wasStick;
                if (stick) toEnd(false);
            }).observe(listEl);
        }
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) return;
            if (stick && listEl.clientHeight > 0) toEnd(false);
            if (Date.now() - answered > live * 1000) poll();
            markSeen();
        });
        window.addEventListener('resize', function () { if (stick && listEl.clientHeight > 0) toEnd(false); });
        if (jumpBtn) jumpBtn.addEventListener('click', function () { toEnd(true); markSeen(); });
        setInterval(expire, 5000);
        document.addEventListener('langswap:begin', function () { swapping = true; });
        document.addEventListener('langswap:end', function () { swapping = false; });
        document.addEventListener('langswap', function () {
            swapping = false;
            relabelAll();
            if (stick && listEl.clientHeight > 0) toEnd(false);
        });

        if (window.IntersectionObserver) {
            var endEl = el('span', { id: 'shout-end', className: 'shout-end', 'aria-hidden': 'true' });
            listEl.parentNode.appendChild(endEl);
            new IntersectionObserver(function (es) { endInView = es[es.length - 1].isIntersecting; markSeen(); }).observe(endEl);
        }
        markSeen();
        pace(Number(box.dataset.live) || 0);
        window.Shout = { tick: poll, refresh: refresh, render: renderRow };
    }

    function mountEmotesPage() {
        var root = document.getElementById('emotes-page');
        if (!root) return;
        var noteEl = document.getElementById('emote-note');
        function note(text, bad) {
            if (!noteEl) return;
            noteEl.textContent = text || '';
            noteEl.classList.toggle('emote-note-bad', !!bad);
        }

        root.addEventListener('click', function (e) {
            var chip = e.target.closest ? e.target.closest('[data-emote-copy]') : null;
            if (!chip || !root.contains(chip)) return;
            e.preventDefault();
            var token = chip.dataset.emoteCopy || chip.textContent;
            window.ShareLink(chip, token, token, function () {
                if (chip.dataset.was === undefined) chip.dataset.was = chip.textContent;
                chip.textContent = t.key('js.common.copied');
                chip.classList.add('is-copied');
                setTimeout(function () {
                    chip.textContent = chip.dataset.was;
                    chip.classList.remove('is-copied');
                }, 1500);
            });
        });

        var mine = document.getElementById('emote-mine');
        if (mine) {
            mine.addEventListener('click', function (e) {
                var btn = e.target.closest ? e.target.closest('.emote-del') : null;
                if (!btn || !mine.contains(btn)) return;
                var card = btn.closest('.emote-card');
                var id = Number(btn.dataset.id || (card && card.dataset.id) || 0);
                askInPlace(btn, t.key('js.shout.emote_delete_q'), async function () {
                    var r = await postJson('shout_emote_delete', { id: id });
                    if (r && r.success) {
                        if (card) card.remove();
                        var twin = document.querySelector('.emote-grid .emote-card[data-id="' + id + '"]');
                        if (twin) twin.remove();
                        if (Picker) Picker.forgetEmotes();
                        note(t.key('js.shout.emote_deleted'));
                        return true;
                    }
                    if (r && r.error === 'not_found') { if (card) card.remove(); return true; }
                    note(emoteErr(r), true);
                    return false;
                }, {
                    host: card,
                });
            });
        }

        var form = document.getElementById('emote-upload');
        if (!form) return;
        var drop = document.getElementById('emote-drop');
        var fileIn = document.getElementById('emote-file');
        var codeIn = document.getElementById('emote-code');
        var nameIn = document.getElementById('emote-name');
        var stickIn = document.getElementById('emote-sticker');
        var btn = document.getElementById('emote-send');
        var maxKb = Number(form.dataset.maxKb) || 64;

        var dropped = null;
        function markFile(file) {
            dropped = file;
            Dom.fileNamed(drop, file, 'js.shout.drop_choose', 'js.shout.drop_or');
            if (file && codeIn && !codeIn.value.trim()) {
                codeIn.value = file.name.replace(/\.[a-z0-9]+$/i, '').toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 32);
            }
        }
        if (drop && fileIn) Dom.fileDrop(drop, fileIn, markFile);

        function myCard(row, pending) {
            var card = el('div', { className: 'emote-card', dataset: { id: String(row.id || 0), code: String(row.code || '') } });
            card.appendChild(el('div', { className: 'emote-shot' },
                [emoteImg(row, row.sticker ? 'shout-sticker' : 'shout-emote')]));
            card.appendChild(el('button', { type: 'button', className: 'emote-copy', title: t.key('js.shout.emote_copy_title'),
                                            dataset: { emoteCopy: ':' + row.code + ':' }, text: ':' + row.code + ':' }));
            card.appendChild(el('span', { className: 'emote-name', text: row.name || row.code }));
            if (pending) {
                card.appendChild(el('span', { className: 'emote-wait', title: t.key('js.shout.emote_waiting_hint'),
                                              text: t.key('js.shout.emote_waiting') }));
            }
            card.appendChild(el('button', { type: 'button', className: 'emote-del', dataset: { id: String(row.id || 0) },
                                            text: t.key('js.common.delete') }));
            return card;
        }

        if (!btn) return;
        btn.addEventListener('click', function () {
            var f = dropped;
            if (!f) { note(t.key('js.shout.pick_file'), true); return; }
            if (f.size > maxKb * 1024) { note(t.key('js.shout.err_too_large', { kb: maxKb }), true); return; }
            var code = (codeIn ? codeIn.value : '').trim().toLowerCase();
            if (!/^[a-z0-9_]{2,32}$/.test(code)) { note(t.key('js.shout.err_bad_code'), true); return; }
            Dom.readFile(f).then(async function (data) {
                if (btn.disabled) return;
                btn.disabled = true;
                note(t.key('js.shout.uploading'));
                var body = {
                    code: code,
                    name: (nameIn ? nameIn.value : '').trim(),
                    sticker: !!(stickIn && stickIn.checked),
                    data: data,
                };
                var doPost = function (extra) { return postJson('shout_emote_upload', Object.assign({}, body, extra || {})); };
                var r = await window.Antispam.send(doPost, { button: btn, note: function (s) { note(s, true); }, action: 'shout_emote_upload' });
                if (!window.Antispam.waiting(btn)) btn.disabled = false;
                if (!r || !r.success) {
                    if (!(r && r.antispam && window.Antispam.waiting(btn))) note(emoteErr(r), true);
                    return;
                }
                var row = r.emote || r.added || r.row || null;
                if (row && row.code && row.url && mine) {
                    var empty = mine.querySelector('.emote-empty');
                    if (empty) empty.remove();
                    mine.insertBefore(myCard(row, !!r.pending), mine.firstChild);
                } else {
                    location.reload();
                    return;
                }
                if (codeIn) codeIn.value = '';
                if (nameIn) nameIn.value = '';
                if (stickIn) stickIn.checked = false;
                markFile(null);
                if (Picker) Picker.forgetEmotes();
                note(r.pending ? t.key('js.shout.emote_pending') : t.key('js.shout.emote_added', { token: ':' + row.code + ':' }));
            }, function () { note(t.key('js.shout.err_failed'), true); });
        });
    }

    mountShoutbox();
    mountEmotesPage();
})();
