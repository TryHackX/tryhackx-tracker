(function () {
    'use strict';
    const App = window.App;
    const { listVisOf, showSection, viaLayer, post, layerWaiting } = App;

    // The same patterns as listDescStrip() in includes/lists.php: change both.
    function listDescStrip(text, fmt) {
        var s = String(text || '').replace(/\r\n?/g, '\n');
        s = s.replace(/\[magnet(?:=[^\]\n]*)?\][\s\S]*?\[\/magnet\]/gi, '');
        if (fmt !== 'markdown') {
            s = s.replace(/\[img(?:=[^\]\n]*)?\][\s\S]*?\[\/img\]/gi, '');
            s = s.replace(/\[\/?(?:b|i|u|s|sub|sup|color|size|font|highlight|mark|center|right|left|quote|spoiler|url|email|list|table|tr|th|td|code|hide|postshide|youtube|yt|hr|thxlabels|thxrow|del|\*)(?:=[^\]\n]*)?\]/gi, '');
        }
        if (fmt !== 'bbcode') {
            s = s.replace(/!\[[^\]\n]*\]\([^) \t\n\x0B\f\r]*\)/g, '');
            s = s.replace(/\[([^\]\n]*)\]\([^) \t\n\x0B\f\r]*\)/g, '$1');
            s = s.replace(/(^|\n)[ \t]*(?:#{1,6}|>|[-*+]|\d{1,3}[.)])[ \t]+/g, '$1');
            s = s.replace(/==/g, '');
            s = s.replace(/[*~^`|]/g, '');
        }
        return s.replace(/\u2060/g, '').replace(/[ \t\n\x0B\f]+/g, ' ').replace(/^ +| +$/g, '');
    }
    function listDescVisible(text, fmt) { return Array.from(listDescStrip(text, fmt)).length; }

    App.listEdit = null;
    function initListEdit() {
        var box = document.getElementById('le-overlay');
        if (!box) return null;
        var $ = function (id) { return document.getElementById(id); };
        var nameIn = $('le-name'), ta = $('le-desc'), fmtEl = $('le-desc-format');
        var save = $('le-save'), cancel = $('le-cancel'), x = $('le-close'), msg = $('le-msg');
        var ask = $('le-ask'), discard = $('le-discard'), keep = $('le-keep'), hint = $('le-close-hint');
        var help = $('le-desc-help'), writeTab = $('le-desc-tab-write');
        if (!nameIn || !ta || !save) return null;
        var visBox = $('le-vis');
        var visBtns = visBox ? [].slice.call(visBox.querySelectorAll('.vis-opt')) : [];
        var visHidden = $('le-vis-hidden'), visShow = $('le-vis-show'), reload = $('le-reload');
        var visChosen = 'private';
        function visNow() { return visBtns.length ? visChosen : null; }
        function paintVis() {
            var tabbed = null;
            visBtns.forEach(function (b) {
                var on = b.dataset.vis === visChosen;
                b.setAttribute('aria-checked', on ? 'true' : 'false');
                if (on && !b.disabled) tabbed = b;
            });
            if (!tabbed) tabbed = visBtns.filter(function (b) { return !b.disabled; })[0] || null;
            visBtns.forEach(function (b) { b.tabIndex = b === tabbed ? 0 : -1; });
            [].slice.call(box.querySelectorAll('.le-vis-means')).forEach(function (p) { p.hidden = p.dataset.vis !== visChosen; });
            if (visHidden) visHidden.hidden = !(cur && cur.sectionShown === false && visChosen !== 'private');
        }
        function chooseVis(b, focus) {
            if (!b || b.disabled) return;
            visChosen = listVisOf(b.dataset.vis);
            paintVis();
            if (focus) b.focus();
        }
        visBtns.forEach(function (b) { b.addEventListener('click', function () { chooseVis(b, false); }); });
        if (visShow) visShow.addEventListener('click', async function () {
            visShow.disabled = true;
            var shown = await showSection();
            visShow.disabled = false;
            if (!shown || !cur) return;
            cur.sectionShown = true;
            paintVis();
            say(t.key('js.lists.section_on'));
        });
        if (visBox) visBox.addEventListener('keydown', function (e) {
            var open = visBtns.filter(function (b) { return !b.disabled; });
            if (!open.length) return;
            var at = open.indexOf(document.activeElement);
            var to = null;
            if (e.key === 'ArrowRight' || e.key === 'ArrowDown') to = open[(at + 1) % open.length];
            else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') to = open[(at - 1 + open.length) % open.length];
            else if (e.key === 'Home') to = open[0];
            else if (e.key === 'End') to = open[open.length - 1];
            if (!to) return;
            e.preventDefault();
            chooseVis(to, true);
        });
        var max = Number(box.dataset.descMax) || 1000;
        window.RichText.mount('le-desc', {
            previewFor: 'list',
            images: 'list',
            measure: function (text, f) { return { used: listDescVisible(text, f), limit: max }; },
        });
        var cur = null;
        var saving = false, armed = 0, closed = null;

        function fmtNow() { return fmtEl && ['markdown', 'flarum'].indexOf(fmtEl.value) !== -1 ? fmtEl.value : 'bbcode'; }
        function now() { return { name: nameIn.value.trim(), desc: ta.value.trim(), fmt: fmtNow(), vis: visNow() }; }
        function dirty() {
            if (!cur) return false;
            var a = cur.start, b = now();
            return a.name !== b.name || a.desc !== b.desc || (b.desc !== '' && a.fmt !== b.fmt) || a.vis !== b.vis;
        }
        function fill(list, kept) {
            nameIn.value = String(list.name || '');
            if (kept) window.Marks.put(ta, String(list.description || ''), 0, ta.value.length);
            else ta.value = String(list.description || '');
            visChosen = listVisOf(list.visibility);
            paintVis();
            if (fmtEl && fmtEl.tagName === 'SELECT') {
                fmtEl.value = ['markdown', 'flarum'].indexOf(list.description_format) !== -1 ? list.description_format : 'bbcode';
                fmtEl.dispatchEvent(new Event('change'));
            }
            ta.dispatchEvent(new Event('input', { bubbles: true }));
        }
        function say(text, bad) {
            if (reload) reload.hidden = true;
            msg.textContent = text || '';
            msg.classList.toggle('le-msg-bad', !!bad);
        }
        function asking(on) {
            ask.hidden = !on;
            save.hidden = on;
            cancel.hidden = on;
        }
        function disarm() {
            if (!armed) return;
            clearTimeout(armed);
            armed = 0;
            hint.hidden = true;
            hint.textContent = '';
        }
        function picker() {
            var all = window.EmojiPicker ? window.EmojiPicker.attached() : {};
            return all['le-desc-picker'] || null;
        }
        function guard(e) { if (dirty() && !saving) { e.preventDefault(); e.returnValue = ''; } }

        function finish() {
            if (!cur) return;
            var back = cur.returnTo;
            disarm();
            asking(false);
            var p = picker();
            if (p) p.close();
            box.hidden = true;
            window.removeEventListener('keydown', onKey, true);
            window.removeEventListener('beforeunload', guard);
            if (cur) closed();
            cur = null;
            if (back && back.isConnected) { try { back.focus(); } catch (e) { } }
        }
        function tryClose() {
            if (!cur || saving) return;
            disarm();
            if (dirty()) { asking(true); keep.focus(); return; }
            finish();
        }
        function closeX() {
            if (!cur || saving) return;
            if (!dirty() || armed) { finish(); return; }
            hint.textContent = t.key('js.lists.close_again');
            hint.hidden = false;
            armed = setTimeout(disarm, 3000);
        }
        function onKey(e) {
            if (!cur) return;
            var p = document.getElementById('le-desc-picker');
            if (!p || p.hidden) App.escLayerTab(box, e);
            if (e.key === 'Escape') {
                if ((p && !p.hidden) || document.querySelector('.leave-modal')) return;
                e.preventDefault();
                if (!ask.hidden) { keep.click(); return; }
                tryClose();
                return;
            }
            if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && box.contains(e.target) && !(p && p.contains(e.target))) {
                e.preventDefault();
                doSave();
                return;
            }
            if (armed && e.key !== 'Enter' && e.key !== ' ') disarm();
        }

        async function doSave() {
            if (!cur || saving) return;
            if (window.ImagesEditor && window.ImagesEditor.busy(ta)) { say(t.key('js.images.wait_uploads'), true); return; }
            var s = now();
            if (!s.name) { say(t.key('js.lists.name_required'), true); nameIn.focus(); return; }
            saving = true;
            save.disabled = true;
            cancel.disabled = true;
            disarm();
            say(t.key('js.common.saving'));
            var was = cur.start, payload = { op: 'edit', id: cur.list.id, base: cur.list.base };
            if (s.name !== was.name) payload.name = s.name;
            if (s.desc !== was.desc || s.fmt !== was.fmt) { payload.description = s.desc; payload.format = s.fmt; }
            if (s.vis && s.vis !== was.vis) payload.visibility = s.vis;
            var r = await viaLayer(function (extra) { return post('user_lists', Object.assign({}, payload, extra || {})); },
                                   save, function (m) { say(m || '', true); });
            saving = false;
            if (!layerWaiting(save)) save.disabled = false;
            cancel.disabled = false;
            if (!cur) return;
            if (!r.success) {
                if (layerWaiting(save)) return;
                say(window.siteErrorText(r, 'js.lists.edit_failed'), true);
                if (r.error === 'changed' && r.now && reload) {
                    reload.hidden = false;
                    reload.onclick = function () {
                        Object.assign(cur.list, r.now);
                        fill(cur.list, true);
                        cur.start = now();
                        say('');
                    };
                }
                return;
            }
            var l = cur.list, done = cur.onSaved;
            ['name', 'description', 'description_format', 'visibility', 'excerpt', 'base'].forEach(function (k) { l[k] = r[k]; });
            cur.start = now();
            finish();
            if (typeof done === 'function') done(l);
            if (r.note) window.pubTip(document.activeElement, r.note, { ms: 8000 });
        }

        function open(list, o) {
            if (!list || !list.own) return;
            if (cur) finish();
            o = o || {};
            cur = { list: list, start: null, onSaved: o.onSaved || null, returnTo: o.returnTo || null,
                    sectionShown: o.sectionShown !== false };
            if (writeTab) writeTab.click();
            fill(list);
            if (help) { help.textContent = ''; help.classList.remove('form-hint-bad'); }
            say('');
            asking(false);
            disarm();
            saving = false;
            save.disabled = false;
            cancel.disabled = false;
            cur.start = now();
            box.hidden = false;
            window.addEventListener('keydown', onKey, true);
            window.addEventListener('beforeunload', guard);
            closed = window.SiteWindows.open(tryClose);
            var onVis = o.focus === 'vis' ? visBtns.filter(function (b) { return b.tabIndex === 0; })[0] : null;
            if (onVis) { onVis.focus(); return; }
            nameIn.focus();
            try { nameIn.setSelectionRange(nameIn.value.length, nameIn.value.length); } catch (e) { }
        }

        save.addEventListener('click', doSave);
        cancel.addEventListener('click', tryClose);
        x.addEventListener('click', closeX);
        discard.addEventListener('click', finish);
        keep.addEventListener('click', function () {
            asking(false);
            (ta.hidden ? (writeTab || nameIn) : ta).focus();
        });
        nameIn.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.ctrlKey && !e.metaKey && !e.isComposing) { e.preventDefault(); doSave(); }
        });
        box.addEventListener('pointerdown', function (e) { if (armed && !x.contains(e.target)) disarm(); }, true);
        closeOnBackdrop(box, tryClose);
        return { open: open, close: finish, state: function () {
            return { open: !!cur, dirty: dirty(), saving: saving, asking: !ask.hidden, armed: !!armed,
                     name: nameIn.value, desc: ta.value, fmt: fmtNow(), visible: listDescVisible(ta.value, fmtNow()), max: max,
                     vis: visNow() };
        }, visible: listDescVisible, strip: listDescStrip };
    }

    document.addEventListener('DOMContentLoaded', function () {
        App.listEdit = initListEdit();
    });
})();
