(function () {
    'use strict';
    const AdminCommon = window.AdminCommon;
    const { el, heldBack, askHere, sendPenalty, apiCall, handledWords, moderationError } = AdminCommon;

    const richBlock = (html) => Dom.rich(html, 'arf-answer rt-body richtext');
    const withFaces = (tag, cls, key, people, plain) => {
        const names = Object.keys(people), vars = {};
        Object.keys(plain || {}).forEach((k) => { vars[k] = String(plain[k]).split('\u0001').join(''); });
        names.forEach((k, i) => { vars[k] = window.userAvatarSlot(i); });
        return el(tag, { className: cls }, window.userAvatarPhrase(t.key(key, vars), names.map((k) => {
            const p = people[k] || { name: '' };
            return [window.userAvatarImg({ username: p.name, avatar: String(p.avatar || '') }, 20, 'avatar msgrep-av'), p.name];
        })));
    };
    function reportedState(st) {
        if (!st) return [];
        const facts = [];
        if (st.reports > 1) facts.push(t.key('js.msgrep.seen_before', { n: st.reports }));
        if (st.warnings > 0) facts.push(t.key('js.creport.warned_n', { n: st.warnings }));
        facts.push(...heldBack(st));
        if (st.staff) facts.push(t.key('js.msgrep.is_staff'));
        if (st.you) facts.push(t.key('js.creport.is_you'));
        const out = facts.length ? [el('div', { className: 'msgrep-state' }, facts.flatMap((f, i) => i ? [' · ', f] : [f]))] : [];
        if (!(st.latest_warnings || []).length) return out;
        out.push(el('div', { className: 'msgrep-warn-head text-muted', text: t.key('js.creport.latest_warnings') }));
        out.push(el('ul', { className: 'msgrep-warnings', 'aria-label': t.key('js.creport.latest_warnings') }, st.latest_warnings.map((w) => {
            const marks = [], at = String(w.at || '').slice(0, 16);
            if (w.auto) marks.push(t.key('js.moderation.mark_auto'));
            else if (w.loud === false) marks.push(t.key('js.moderation.mark_silent'));
            if (w.revoked) marks.push(t.key('js.moderation.mark_revoked'));
            const tail = marks.length ? [' (', ...marks.flatMap((m, i) => i ? [', ', m] : [m]), ')'] : [];
            const own = w.auto && w.auto_info ? t.key('js.moderation.auto_reason', { n: w.auto_info.count, days: w.auto_info.days }) : w.reason || '';
            const words = w.reason_html && !(w.auto && w.auto_info) ? [t.key('js.creport.warning_head', { at }), ...tail, richBlock(w.reason_html)]
                : [t.key('js.creport.warning_line', { at, reason: own }), ...tail];
            return el('li', { className: w.revoked ? 'mod-revoked' : null }, words);
        })));
        return out;
    }
    const reportAnswer = (r) => [
        r.reply_html ? el('div', { className: 'msgrep-answer' }, [t.key('js.msgrep.answered_lead'), richBlock(r.reply_html)])
            : r.reply ? el('div', { className: 'msgrep-answer', text: t.key('js.msgrep.answered', { text: r.reply }) }) : null,
        r.note ? el('div', { className: 'msgrep-answer text-muted', text: t.key('js.msgrep.noted', { text: r.note }) }) : null].filter(Boolean);
    const reportButton = (label, cls, go, question) => el('button', { type: 'button', className: 'btn btn-sm ' + cls, text: label,
        onclick: (e) => { if (question) askHere(e.currentTarget, question, go); else go(e.currentTarget); } });
    // Options: draft, endpoint, body(action), replyLabel, account, person, state, liftable, why, done(answer, action), over(words), failed(answer).
    function reportDesk(o) {
        const field = (name, cls, label) => {
            const box = AdminCommon.adminRichField({ compact: true, rows: 2, maxLength: 2000, countMax: 2000, placeholder: label, ariaLabel: label, draft: o.draft + name });
            return [box, el('div', { className: 'crep-rich ' + cls }, box.el)];
        };
        const note = el('input', { type: 'text', className: 'form-control form-control-sm bg-dark text-light border-secondary msgrep-note-in', maxlength: 500,
            placeholder: t.key('js.msgrep.note_ph'), 'aria-label': t.key('js.msgrep.note_ph') });
        window.Drafts.bind(note, o.draft + ':note');
        const [reply, replyBox] = field(':reply', 'crep-reply-rich', o.replyLabel);
        const say = el('span', { className: 'msgrep-said text-muted', 'aria-live': 'polite' });
        let modeRow = null, loudly = null, reason = null;
        if (o.account) {
            const radio = (value, label, checked) => el('input', { type: 'radio', name: 'mode:' + o.draft, value, checked });
            const silently = radio('silent', null, true), [box, reasonBox] = field(':reason', 'crep-reason-rich', t.key('js.creport.reason_ph'));
            loudly = radio('loud');
            reason = box;
            const option = (input, label) => el('label', { className: 'msgrep-mode-opt' }, [input, ' ', label]);
            modeRow = el('div', { className: 'msgrep-acts msgrep-mode' }, [el('span', { className: 'msgrep-mode-label', text: t.key('js.creport.mode_label') }),
                option(silently, t.key('js.creport.mode_silent')), option(loudly, t.key('js.creport.mode_loud')), reasonBox,
                el('div', { className: 'crep-mode-hint text-muted', text: t.key('js.creport.mode_hint') })]);
        }
        const run = async (action, days, btn) => {
            const loud = !!reason && (action === 'warn' || loudly.checked);
            if (loud && ['remove', 'delete_message', 'warn', 'mute', 'ban'].includes(action) && reason.isEmpty()) {
                say.textContent = t.key('js.moderation.err_reason_required');
                reason.focus();
                return false;
            }
            btn.disabled = true;
            const r = await sendPenalty((more) => apiCall(o.endpoint, 'POST', Object.assign(o.body(action), { action, days, note: note.value.trim(),
                reply: reply.getValue().trim(), reply_format: reply.getFormat(), mode: loud ? 'loud' : 'silent',
                reason: reason ? reason.getValue().trim() : '', reason_format: reason ? reason.getFormat() : 'plain' }, more)));
            btn.disabled = false;
            if (r.success) {
                [':note', ':reply', ':reason'].forEach((k) => window.Drafts.drop(o.draft + k));
                return o.done(r, action);
            }
            if (r.error === 'handled') return o.over(handledWords(r));
            if (r.error === 'gone' && o.gone) return o.over(o.gone);
            const own = 'js.creport.err_' + r.error;
            say.textContent = t.has(own) ? t.key(own) : moderationError(r);
            return false;
        };
        const act = (action, label, cls, question) => reportButton(label, cls, (btn) => run(action, 0, btn), question);
        const penalties = () => {
            const st = o.state || {}, row = el('div', { className: 'msgrep-acts msgrep-punish' });
            if (o.account) {
                const pick = el('select', { className: 'form-select form-select-sm bg-dark text-light border-secondary msgrep-pick', 'aria-label': t.key('js.msgrep.apply') },
                    ['mute_1', 'mute_7', 'mute_30', 'mute_forever', 'ban_7', 'ban_30', 'ban_forever'].map((k) => el('option', { value: k, text: t.key('js.creport.' + k) })));
                row.append(pick, reportButton(t.key('js.msgrep.apply'), 'btn-outline-warning crep-apply', (btn) => {
                    const [what, days] = pick.value.split('_');
                    askHere(btn, t.key('js.creport.sure_' + what, { user: o.person }), (yes) => run(what, Number(days) || 0, yes));
                }));
            } else if (o.why) row.append(el('span', { className: 'text-muted', text: o.why }));
            if (o.liftable && st.muted_until) row.append(act('unmute', t.key('js.msgrep.unmute'), 'btn-outline-success crep-unmute'));
            if (o.liftable && st.banned && st.banned_until) row.append(act('unban', t.key('js.msgrep.unban'), 'btn-outline-success crep-unban'));
            row.append(say);
            return row;
        };
        return { note, replyBox, modeRow, act, penalties };
    }

    Object.assign(AdminCommon, { richBlock, withFaces, reportedState, reportAnswer, reportDesk });
})();
