(function () {
    'use strict';
    const $id = (x) => document.getElementById(x);
    const iconButton = Dom.iconButton;
    const App = window.App;
    const { profileHref, csrfToken, redrawInfo } = App;

    function creditLine(credits, tail) {
        const by = document.createElement('p');
        by.className = 'info-desc-by text-muted info-section';
        const many = credits.length > 1;
        const headEnd = document.createTextNode(' ');
        by.append(t.key(many ? 'js.app.desc_by_many' : 'js.app.desc_by'), headEnd);
        const entry = (c) => {
            const shown = c.state === 'shown' && c.name;
            const forum = c.state === 'forum' && c.name;
            const who = document.createElement(shown && c.profile ? 'a' : 'span');
            who.className = 'av-who info-credit-who' + (shown ? '' : forum ? ' info-credit-forum' : ' info-credit-' + (c.state === 'hidden' ? 'hidden' : 'deleted'));
            if (shown) {
                if (c.profile) who.href = profileHref(c.name);
                const pic = typeof window.userAvatarImg === 'function'
                    ? window.userAvatarImg({ username: c.name, avatar: String(c.avatar || '') }, 20, 'avatar info-av') : null;
                if (pic) who.appendChild(pic);
                who.appendChild(document.createTextNode(c.name));
            } else if (forum) {
                who.appendChild(document.createTextNode(c.name));
            } else {
                who.append(c.state === 'hidden'
                    ? t.key(c.you ? 'js.app.credit_hidden_you' : 'js.app.credit_hidden') : t.key('js.app.credit_deleted'));
            }
            const one = document.createElement('span');
            one.className = 'info-credit';
            one.appendChild(who);
            const role = c.kind === 'edit' ? t.key('js.app.credit_edit', { pct: c.pct }) : (many ? t.key('js.app.credit_first') : '');
            if (role) one.append(' (', role, ')');
            return one;
        };
        const sep = () => {
            const s = document.createElement('span');
            s.className = 'info-credit-sep';
            const i = document.createElement('i');
            i.className = 'bi bi-arrow-right';
            i.setAttribute('aria-hidden', 'true');
            s.appendChild(i);
            const sr = document.createElement('span');
            sr.className = 'pv-sr';
            sr.textContent = ', ';
            s.appendChild(sr);
            return s;
        };
        const draw = (all) => {
            while (by.lastChild && by.lastChild !== headEnd) by.removeChild(by.lastChild);
            const fold = !all && credits.length > 4;
            const list = fold ? [credits[0], null].concat(credits.slice(-3)) : credits;
            list.forEach((c, k) => {
                if (k) by.appendChild(sep());
                if (c) { by.appendChild(entry(c)); return; }
                const more = document.createElement('button');
                more.type = 'button';
                more.className = 'info-credit-more';
                more.textContent = '+' + (credits.length - 4);
                more.title = t.key('js.app.credit_more_title');
                more.addEventListener('click', () => draw(true));
                by.appendChild(more);
            });
            if (tail) by.append(' ', tail);
        };
        draw(false);
        return by;
    }

    function forumChip(forum) {
        const a = document.createElement(forum.url ? 'a' : 'span');
        a.className = 'info-chip info-chip-forum';
        a.append(t.key('js.app.from_forum'));
        const at = forum.shown_at || forum.at;
        a.title = at ? t.key('js.app.from_forum_title_at', { at: at }) : t.key('js.app.from_forum_title');
        if (forum.url) {
            a.href = forum.url;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            if (!forum.trusted) a.setAttribute('data-external', '1');
            const i = document.createElement('i');
            i.className = 'bi bi-box-arrow-up-right';
            i.setAttribute('aria-hidden', 'true');
            a.append(' ', i);
        }
        return a;
    }

    function forumNote(forum, older) {
        const keys = { too_long: older ? 'js.app.forum_too_long_newer' : 'js.app.forum_too_long', drift: 'js.app.forum_drift', proposed: 'js.app.forum_proposed',
                       invalid: 'js.app.forum_invalid', removed: 'js.app.forum_removed', declined: 'js.app.forum_declined',
                       withdrawn: 'js.app.forum_withdrawn' };
        const p = document.createElement('p');
        p.className = 'info-desc-note info-section text-muted';
        p.append(t.key(keys[forum.state] || 'js.app.forum_drift', { chars: t.num(Number(forum.chars || 0)),
            max: t.num(Number(forum.max || 0)), at: forum.at || '', note: forum.note || '' }));
        if (forum.url) {
            const a = document.createElement('a');
            a.href = forum.url;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            if (!forum.trusted) a.setAttribute('data-external', '1');
            a.textContent = t.key('js.app.forum_open');
            p.append(' ', a);
        }
        return p;
    }

    function renderContentExtras(json, body, hash) {
        const credits = Array.isArray(json.content_credits) ? json.content_credits : [];
        const forum = json.content_forum || null;
        const chip = forum && forum.shown ? forumChip(forum) : null;
        if (credits.length) {
            body.appendChild(creditLine(credits, chip));
        } else if (json.content_author) {
            body.appendChild(creditLine([{ kind: 'first', state: 'shown', name: json.content_author,
                                           avatar: json.content_author_avatar || '', profile: !!json.content_author_profile }], chip));
        } else if (chip) {
            const p = document.createElement('p');
            p.className = 'info-desc-by text-muted info-section';
            p.appendChild(chip);
            body.appendChild(p);
        }
        if (forum && forum.state) body.appendChild(forumNote(forum, !!json.description_html));
        const note = (key, vars, cls) => {
            const p = document.createElement('p');
            p.className = 'info-desc-note info-section ' + (cls || 'text-muted');
            p.textContent = t.key(key, vars);
            body.appendChild(p);
        };
        if (json.content_hidden) note('js.app.content_hidden');
        if (json.content_mine === 'pending') note('js.app.content_mine_pending');
        if (json.content_mine === 'rejected') note(json.content_mine_note ? 'js.app.content_mine_rejected_note' : 'js.app.content_mine_rejected', {note: json.content_mine_note || ''});
        const overlay = $id('info-overlay');
        if (!csrfToken(overlay)) return;
        const canAdd = !!json.can_content_submit, canPropose = !!json.can_content_propose;
        const canEdit = !!json.can_content_edit && !!json.content_edit;
        const del = json.can_content_delete === 'own' || json.can_content_delete === 'any' ? json.can_content_delete : null;
        const tpl = $id('info-desc-tpl');
        const row = document.createElement('div');
        row.className = 'info-desc-acts info-section';
        const button = (cls, icon, name, tip) => {
            const b = iconButton('button', 'btn btn-secondary btn-small ' + cls, icon, name, tip);
            row.appendChild(b);
            return b;
        };
        if ((canAdd || canPropose) && tpl) {
            button('info-desc-open', canAdd ? 'bi-pen' : 'bi-vector-pen', canAdd ? t.key('js.app.desc_add') : t.key('js.app.desc_propose'),
                   canAdd ? t.key('js.app.desc_add_title') : t.key('js.app.desc_propose_title'))
                .addEventListener('click', () => openContentEditor(json, row, hash, canAdd ? 'add' : 'rewrite'));
        }
        if (canEdit && tpl) {
            button('info-desc-edit', 'bi-pencil-square', t.key('js.common.edit'), t.key('js.app.desc_edit_title'))
                .addEventListener('click', () => openContentEditor(json, row, hash, 'edit'));
        }
        if (del) {
            const delName = t.key('js.app.desc_delete'), delTip = t.key(del === 'own' ? 'js.app.desc_delete_title_own' : 'js.app.desc_delete_title_any');
            const d = button('info-desc-delete', 'bi-trash', delName, delTip);
            const say = document.createElement('span');
            say.className = 'text-muted info-desc-msg info-desc-delete-msg';
            say.setAttribute('aria-live', 'polite');
            let armTimer = 0, armTip = null;
            const glyph = (icon) => { const i = d.querySelector(':scope > .bi'); if (i) i.className = 'bi ' + icon; };
            const disarm = () => {
                clearTimeout(armTimer);
                d.dataset.armed = '0';
                d.classList.remove('is-armed');
                glyph('bi-trash');
                d.setAttribute('aria-label', delName);
                d.setAttribute('data-tip', delTip);
                if (armTip) { armTip.drop(); armTip = null; }
            };
            d.addEventListener('click', async () => {
                if (d.dataset.armed !== '1') {
                    d.dataset.armed = '1';
                    d.classList.add('is-armed');
                    glyph('bi-trash-fill');
                    d.setAttribute('aria-label', t.key('js.app.desc_delete_sure'));
                    d.setAttribute('data-tip', t.key('js.app.desc_delete_sure'));
                    armTip = pubTip(d, t.key('js.app.desc_delete_sure'), { hold: true });
                    armTimer = setTimeout(disarm, 4000);
                    return;
                }
                clearTimeout(armTimer);
                if (armTip) { armTip.drop(); armTip = null; }
                d.disabled = true;
                const r = await postJson('content_delete', { csrf_token: csrfToken(overlay), hash });
                if (!r || !r.success) {
                    d.disabled = false;
                    disarm();
                    say.textContent = (r.error === 'rate_limit' ? t.key('js.app.desc_rate_limited') : (r.error || t.key('js.app.desc_failed')));
                    return;
                }
                say.textContent = r.message || t.key('js.app.desc_deleted');
                redrawInfo(hash, json.name, 900);
            });
            row.appendChild(say);
        }
        if (json.can_content_report && window.Reports) {
            const rb = window.Reports.button({ kind: 'description', hash }, !!json.content_reported, 'info-desc-report', body, row);
            const sayEl = row.querySelector('.info-desc-delete-msg');
            if (sayEl) row.insertBefore(rb, sayEl); else row.appendChild(rb);
        }
        if (row.children.length) body.appendChild(row);
    }

    function openContentEditor(json, host, hash, mode) {
        if ($id('info-desc') || $id('info-desc-editor')) return;
        const tpl = $id('info-desc-tpl');
        if (!tpl) return;
        const opened = Array.prototype.filter.call(host.children, (n) => n.tagName === 'BUTTON' && !n.hidden);
        const copy = tpl.content.cloneNode(true);
        const copied = [...copy.childNodes];
        host.appendChild(copy);
        window.LangSwap.adopt(copied, 'info-desc-tpl');
        opened.forEach((b) => { b.hidden = true; });
        const ta = $id('info-desc');
        const src = $id('info-desc-source');
        const fmtEl = $id('info-desc-format');
        const editor = $id('info-desc-editor');
        if (editor) editor.dataset.mode = mode;
        if (ta && json.content_max) ta.dataset.limit = json.content_max;
        const pre = mode === 'edit' ? json.content_edit : null;
        if (pre) {
            if (ta) ta.value = String(pre.description || '');
            if (src) src.value = String(pre.source_url || '');
            if (fmtEl && pre.description_format && (fmtEl.tagName !== 'SELECT'
                || Array.prototype.some.call(fmtEl.options, (o) => o.value === pre.description_format))) {
                fmtEl.value = pre.description_format;
            }
        }
        if (ta) {
            window.RichText.mount('info-desc', { previewFor: 'description', hash });
            if (pre && fmtEl && fmtEl.tagName === 'SELECT') fmtEl.dispatchEvent(new Event('change'));
            if (pre) ta.dispatchEvent(new Event('input', { bubbles: true }));
        }
        const key = 'desc:' + hash + ':' + mode;
        const back = ta ? window.Drafts.bind(ta, key, { format: fmtEl, from: pre ? ta.value : '', more: { base: (pre && pre.base) || '' } }) : null;
        const base = back && back.more ? back.more.base : ((pre && pre.base) || '');
        if (src) window.Drafts.bind(src, key + ':link', { from: src.value });
        const send = $id('info-desc-send'), cancel = $id('info-desc-cancel'), msg = $id('info-desc-msg');
        cancel.addEventListener('click', () => window.Drafts.ask(editor, () => { editor.remove(); opened.forEach((b) => { b.hidden = false; }); }));
        send.addEventListener('click', async () => {
            if (send.disabled) return;
            if (ta && window.ImagesEditor && window.ImagesEditor.busy(ta)) { msg.textContent = t.key('js.images.wait_uploads'); return; }
            const text = ta ? ta.value.trim() : '';
            const sUrl = src ? src.value.trim() : '';
            if (!text && !sUrl) { msg.textContent = t.key('js.app.desc_empty'); return; }
            const r = await window.Antispam.write('content_submit', { hash, description: text, description_format: fmtEl ? fmtEl.value : 'bbcode', source_url: sUrl, kind: mode === 'edit' ? 'edit' : 'rewrite', base },
                { button: send, msg, failed: (no) => no.error === 'rate_limit' ? t.key('js.app.desc_rate_limited') : no.message || no.error || t.key('js.app.desc_failed') });
            if (!r) return;
            msg.textContent = r.message || (r.proposed ? t.key('js.app.desc_sent_proposed') : (r.pending ? t.key('js.app.desc_sent_pending') : t.key('js.app.desc_sent_published')));
            if (r.note) msg.append(' ', r.note);
            send.hidden = true; cancel.hidden = true;
            [ta, src].forEach((f) => { if (f) f.readOnly = true; });
            window.Drafts.drop(key);
            window.Drafts.drop(key + ':link');
            if (r.saved && !r.pending) redrawInfo(hash, json.name, r.note ? 8000 : 1200);
        });
        if (ta) {
            ta.focus();
            if (pre) { try { ta.setSelectionRange(ta.value.length, ta.value.length); } catch (e) { } }
        }
    }

    Object.assign(App, { renderContentExtras });
})();
