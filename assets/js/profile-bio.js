(function () {
    'use strict';

    // The same rules as includes/profilebio.php: change both.
    var MAX_LINKS = 3;
    var MAX_DEPTH = 8;
    var cc = function (a, b) { return String.fromCharCode(a) + (b === undefined ? '' : '-' + String.fromCharCode(b)); };
    var STRIP = new RegExp('[' + cc(0x00, 0x09) + cc(0x0B, 0x1F) + cc(0x7F, 0x9F) + cc(0x180E) + cc(0x200B) + cc(0x202A, 0x202E)
                           + cc(0x2060, 0x2064) + cc(0x2066, 0x2069) + cc(0xFEFF) + cc(0xFFF9, 0xFFFB) + ']', 'g');
    var NEWLINES = new RegExp('\r\n|\r|' + cc(0x2028) + '|' + cc(0x2029), 'g');
    var NOT_ADDRESS = new RegExp('[\\s' + cc(0x00, 0x1F) + cc(0x7F) + cc(0x85) + cc(0x180E) + ']');

    function clean(raw) {
        var s = String(raw == null ? '' : raw).replace(NEWLINES, '\n').replace(/\t/g, ' ');
        s = s.replace(STRIP, '').replace(/ {2,}/g, ' ').replace(/ *\n */g, '\n').replace(/\n{3,}/g, '\n\n');
        return s.replace(/^[ \n]+|[ \n]+$/g, '');
    }

    function cpLen(s) { return Array.from(s).length; }

    function utf8Len(s) {
        try { return new TextEncoder().encode(s).length; } catch (e) { return s.length; }
    }

    function phpTrim(s) { return s.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, ''); }

    function addrOf(raw) {
        var u = phpTrim(String(raw));
        if (u.length >= 2 && (u[0] === '"' || u[0] === "'") && u[u.length - 1] === u[0]) u = phpTrim(u.slice(1, -1));
        return u;
    }

    function urlOk(raw) {
        var u = addrOf(raw);
        if (u === '' || NOT_ADDRESS.test(u) || /[<>\\]/.test(u)) return false;
        if (utf8Len(u) > 2000) return false;
        var m = /^https?:\/\/([^\/?#]*)/i.exec(u);
        if (!m) return false;
        var auth = m[1];
        var port = /:(\d*)$/.exec(auth);
        if (port && !(auth[0] === '[' && !/\]:\d*$/.test(auth))) {
            if (port[1] !== '' && Number(port[1]) > 65535) return false;
            auth = auth.slice(0, port.index);
        }
        return /^(?:\[[0-9a-f:.]+\]|[\p{L}\p{M}\p{N}._-]+)$/iu.test(auth);
    }

    var here = document.getElementById('profile-bio');
    var bases = String((here && here.getAttribute('data-pictures')) || '').split(' ').filter(Boolean).map(function (b) { return /^https?:\/\/([^\/]+)(.*)$/i.exec(b); }).filter(Boolean);
    function ownPicture(raw) {
        var u = /^https?:\/\/([^\/]+)(.*)$/i.exec(addrOf(raw));
        return !!u && urlOk(raw) && bases.some(function (b) {
            return u[1].toLowerCase() === b[1].toLowerCase() && u[2].indexOf(b[2]) === 0
                && /^i\/(?=0*[1-9])\d{1,10}-(?=0*[1-9])\d{1,5}x(?=0*[1-9])\d{1,5}\.(?:webp|gif)$/.test(u[2].slice(b[2].length));
        });
    }

    function measure(s) {
        var re = /\[(?:(b|i|u|s)|\/(b|i|u|s|url)|url(?:(=)([^\]\n]*))?|(img))\]/gi;
        var closeRe = /\[\/url\]/gi, imgRe = /\[\/img\]/gi;
        var chars = 0, links = 0, bad = 0, pos = 0, nextCloser = -1;
        var stack = [];
        var text = function (t) { chars += cpLen(t); };
        var close = function (f) { if (f.tag === 'url' && chars === f.mark) text(f.url); };
        var inLink = function () { for (var k = 0; k < stack.length; k++) if (stack[k].tag === 'url') return true; return false; };
        var m;
        re.lastIndex = 0;
        while ((m = re.exec(s)) !== null) {
            var tok = m[0], at = m.index;
            text(s.slice(pos, at));
            pos = at + tok.length;
            re.lastIndex = pos;
            if (m[1] !== undefined) {
                if (stack.length >= MAX_DEPTH) { text(tok); continue; }
                stack.push({ tag: m[1].toLowerCase(), mark: chars });
                continue;
            }
            if (m[2] !== undefined) {
                var name = m[2].toLowerCase(), idx = -1;
                for (var k = stack.length - 1; k >= 0; k--) { if (stack[k].tag === name) { idx = k; break; } }
                if (idx < 0) { text(tok); continue; }
                var reopen = [];
                while (stack.length - 1 > idx) {
                    var f = stack.pop();
                    close(f);
                    if (f.tag !== 'url') reopen.unshift(f.tag);
                }
                close(stack.pop());
                for (var r = 0; r < reopen.length; r++) stack.push({ tag: reopen[r], mark: chars });
                continue;
            }
            if (m[5] !== undefined) {
                imgRe.lastIndex = pos;
                var im = inLink() ? null : imgRe.exec(s);
                if (!im || !ownPicture(s.slice(pos, im.index))) { text(tok); continue; }
                pos = im.index + im[0].length;
                re.lastIndex = pos;
                continue;
            }
            if (inLink() || stack.length >= MAX_DEPTH) { text(tok); continue; }
            if (m[3] !== undefined) {
                if (!urlOk(m[4] || '')) { bad++; text(tok); continue; }
                if (++links > MAX_LINKS) { text(tok); continue; }
                stack.push({ tag: 'url', mark: chars, url: addrOf(m[4] || '') });
                continue;
            }
            if (nextCloser < pos) {
                closeRe.lastIndex = pos;
                var cm = closeRe.exec(s);
                nextCloser = cm ? cm.index : Infinity;
            }
            if (nextCloser === Infinity) { text(tok); continue; }
            var inner = s.slice(pos, nextCloser);
            if (!urlOk(inner)) { bad++; text(tok); continue; }
            if (++links > MAX_LINKS) { text(tok); continue; }
            text(addrOf(inner));
            pos = nextCloser + 6;
            re.lastIndex = pos;
        }
        text(s.slice(pos));
        while (stack.length) close(stack.pop());
        return { chars: chars, links: links, bad: bad, lines: s === '' ? 0 : s.split('\n').length };
    }

    window.ProfileBio = { measure: function (raw) { return measure(clean(raw)); } };

    var root = document.getElementById('profile-bio');
    if (!root || root.getAttribute('data-edit') !== '1') return;
    var textEl = document.getElementById('profile-bio-text');
    var phEl = document.getElementById('profile-bio-ph');
    var max = parseInt(root.getAttribute('data-max') || '300', 10) || 300;
    var cap = parseInt(root.getAttribute('data-cap') || '1200', 10) || 1200;
    var T = t.key;

    var TOOLS = [
        { tag: 'bold', icon: 'bi-type-bold', label: 'js.comments.tb_bold' },
        { tag: 'italic', icon: 'bi-type-italic', label: 'js.comments.tb_italic' },
        { tag: 'underline', icon: 'bi-type-underline', label: 'js.comments.tb_underline' },
        { tag: 'strike', icon: 'bi-type-strikethrough', label: 'js.comments.tb_strike' },
        { tag: 'link', icon: 'bi-link-45deg', label: 'js.comments.tb_link' },
    ];
    var editor = null, tools = null, ta = null, count = null, err = null, saveBtn = null, cancelBtn = null;
    var busy = false;
    var emojiBtn = null, picker = null;

    function build() {
        var el = Dom.el;
        tools = el('div', { className: 'profile-bio-tools', id: 'profile-bio-tools', role: 'toolbar' }, TOOLS.map(function (d) {
            return el('button', { type: 'button', className: 'profile-bio-tool', id: 'profile-bio-tool-' + d.tag, 'data-tag': d.tag }, Dom.glyph(d.icon));
        }));
        if (root.getAttribute('data-emoji-for') && window.EmojiPicker) {
            emojiBtn = el('button', { type: 'button', className: 'profile-bio-tool profile-bio-emoji', id: 'profile-bio-tool-emoji', 'aria-haspopup': 'dialog', 'aria-expanded': 'false' }, Dom.glyph('bi-emoji-smile'));
            tools.appendChild(emojiBtn);
        }
        ta = el('textarea', { className: 'profile-bio-input', id: 'profile-bio-input', rows: 3, maxlength: cap, dir: 'auto', 'aria-describedby': 'profile-bio-count' });
        saveBtn = el('button', { type: 'button', className: 'btn btn-small profile-bio-save', id: 'profile-bio-save' });
        cancelBtn = el('button', { type: 'button', className: 'profile-bio-cancel', id: 'profile-bio-cancel' });
        count = el('span', { className: 'profile-bio-count', id: 'profile-bio-count' });
        err = el('div', { className: 'profile-bio-err', id: 'profile-bio-err', role: 'alert', hidden: true });
        editor = el('div', { className: 'profile-bio-editor', id: 'profile-bio-editor', hidden: true },
            [tools, ta, err, el('div', { className: 'profile-bio-foot', id: 'profile-bio-foot' }, [saveBtn, cancelBtn, count])]);
        root.appendChild(editor);
        if (emojiBtn) picker = window.EmojiPicker.attach({ textarea: ta, button: emojiBtn, data: root.dataset });
        if (window.ImagesEditor) {
            window.ImagesEditor.mini({ textarea: ta, place: 'bio', format: function () { return 'bbcode'; }, host: tools, cls: 'profile-bio-tool' });
        }

        tools.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('[data-tag]') : null;
            if (b) window.Marks.mark(ta, 'bbcode', b.getAttribute('data-tag'));
        });
        tools.addEventListener('mousedown', function (e) { if (e.target.closest && e.target.closest('[data-tag]')) e.preventDefault(); });
        ta.addEventListener('input', function () { recount(); grow(); });
        window.Drafts.leaving(function () { return !editor.hidden && window.Drafts.unsent(editor).length > 0; });
        saveBtn.addEventListener('click', save);
        cancelBtn.addEventListener('click', cancel);
        editor.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); cancel(); return; }
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); save(); return; }
            if (e.target === ta && (e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey) {
                var tag = { b: 'bold', i: 'italic', k: 'link' }[String(e.key).toLowerCase()];
                if (tag) { e.preventDefault(); window.Marks.mark(ta, 'bbcode', tag); }
            }
        });
        label();
    }

    function label() {
        if (!editor) return;
        tools.setAttribute('aria-label', T('js.comments.toolbar'));
        TOOLS.forEach(function (d) {
            var b = document.getElementById('profile-bio-tool-' + d.tag);
            if (b) { b.title = T(d.label); b.setAttribute('aria-label', T(d.label)); }
        });
        if (emojiBtn) {
            var lab = T(root.getAttribute('data-emotes') === '1' ? 'js.comments.emoji_emotes' : 'js.comments.emoji');
            emojiBtn.title = lab;
            emojiBtn.setAttribute('aria-label', lab);
        }
        ta.setAttribute('aria-label', T('js.bio.input'));
        ta.placeholder = T('js.bio.input_ph');
        saveBtn.textContent = busy ? T('js.common.saving') : T('js.common.save');
        saveBtn.title = T('js.bio.save_title');
        cancelBtn.textContent = T('js.common.cancel');
        cancelBtn.title = T('js.bio.cancel_title');
        recount();
    }

    function recount() {
        if (!ta) return;
        var m = measure(clean(ta.value));
        count.textContent = T('js.bio.count', { n: m.chars, max: max });
        count.title = T('js.bio.count_title', { n: m.chars, max: max });
        count.classList.toggle('is-near', m.chars <= max && m.chars >= Math.floor(max * 0.9));
        count.classList.toggle('is-over', m.chars > max);
    }

    function grow() {
        if (!ta) return;
        ta.style.height = 'auto';
        ta.style.height = Math.min(ta.scrollHeight + (ta.offsetHeight - ta.clientHeight), 320) + 'px';
    }

    function showError(msg) {
        if (!err) return;
        err.textContent = msg || '';
        err.hidden = !msg;
    }

    function setBusy(on) {
        busy = on;
        saveBtn.disabled = on;
        cancelBtn.disabled = on;
        saveBtn.textContent = on ? T('js.common.saving') : T('js.common.save');
    }

    function open() {
        if (busy) return;
        if (!editor) build();
        if (!editor.hidden) { ta.focus(); return; }
        ta.value = root.getAttribute('data-source') || '';
        window.Drafts.begin(ta);
        showError('');
        if (textEl) textEl.hidden = true;
        if (phEl) phEl.hidden = true;
        editor.hidden = false;
        recount();
        grow();
        ta.focus();
        ta.setSelectionRange(ta.value.length, ta.value.length);
    }

    function close() {
        var had = editor && editor.contains(document.activeElement);
        if (picker) picker.close();
        if (editor) editor.hidden = true;
        var empty = !textEl || textEl.innerHTML.trim() === '';
        if (textEl) textEl.hidden = empty;
        if (phEl) phEl.hidden = !empty;
        if (had) (empty ? phEl : textEl).focus();
    }

    function cancel() {
        if (busy) return;
        window.Drafts.ask(editor, function () { showError(''); close(); });
    }

    async function save() {
        var anti = window.Antispam;
        if (busy || !ta || anti.waiting(saveBtn)) return;
        if (window.ImagesEditor && window.ImagesEditor.busy(ta)) return;
        setBusy(true);
        showError('');
        var doPost = async function (extra) {
            try {
                var res = await siteFetch(APP_API + 'profile_bio', {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify(Object.assign({ csrf_token: window.csrfToken(root), bio: ta.value }, extra || {})),
                });
                return await res.json();
            } catch (e) { return null; }
        };
        var r = await anti.send(doPost, { button: saveBtn, note: showError, action: 'profile_bio' });
        setBusy(false);
        if (anti.waiting(saveBtn)) saveBtn.disabled = true;
        if (!r || !r.success) {
            if (!anti.waiting(saveBtn)) showError((r && (r.message || r.error)) || T('js.bio.failed'));
            ta.focus();
            return;
        }
        root.setAttribute('data-source', typeof r.text === 'string' ? r.text : '');
        if (textEl) textEl.innerHTML = typeof r.html === 'string' ? r.html : '';
        close();
    }

    if (textEl) {
        textEl.addEventListener('click', function (e) {
            if (e.target.closest && e.target.closest('a')) return;
            var sel = window.getSelection ? String(window.getSelection()) : '';
            if (sel !== '' && textEl.contains(window.getSelection().anchorNode)) return;
            open();
        });
        textEl.addEventListener('keydown', function (e) {
            if (e.target !== textEl) return;
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); }
        });
    }
    if (phEl) phEl.addEventListener('click', open);
    document.addEventListener('langswap', label);

    if (location.hash === '#bio') {
        open();
        try { history.replaceState(history.state, '', location.pathname + location.search); } catch (e) { }
    }
})();
