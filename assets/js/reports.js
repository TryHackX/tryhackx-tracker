(function () {
    'use strict';
    const t = window.t;
    const REASON_MAX = 300;

    const el = Dom.tag;
    const tip = (anchor, text) => window.pubTip(anchor, text);

    function markIcon(btn) {
        btn.dataset.reported = '1';
        btn.classList.add('is-reported');
        btn.setAttribute('aria-label', t.key('js.report.reported'));
        btn.setAttribute('aria-pressed', 'true');
        btn.setAttribute('data-tip', t.key('js.report.reported_tip'));
        const i = btn.querySelector(':scope > .bi');
        if (i) i.className = 'bi bi-flag-fill';
    }

    function button(target, reported, cls, host, after) {
        const b = Dom.iconButton('button', 'btn btn-secondary btn-small report-btn' + (cls ? ' ' + cls : ''), 'bi-flag', t.key('js.report.report'), t.key('js.report.tip_' + target.kind));
        if (reported) markIcon(b);
        b.addEventListener('click', () => {
            if (b.dataset.reported === '1') { tip(b, t.key('js.report.reported_tip')); return; }
            open(b, typeof host === 'function' ? host() : host, target, () => markIcon(b), after);
        });
        return b;
    }

    function open(btn, host, target, done, after) {
        if (!host || host.querySelector(':scope > .report-box')) return;
        const box = el('div', 'report-box');
        const id = 'report-in-' + target.kind + '-' + (target.id || target.hash || '') + '-' + Math.random().toString(36).slice(2, 7);
        const lab = el('label', 'report-label', t.key('js.report.label'));
        lab.htmlFor = id;
        const inp = el('input', 'profile-search report-input');
        inp.type = 'text';
        inp.id = id;
        inp.maxLength = REASON_MAX;
        inp.placeholder = t.key('js.report.placeholder');
        inp.autocomplete = 'off';
        const go = el('button', 'btn btn-small report-send', t.key('js.report.send'));
        go.type = 'button';
        const no = el('button', 'btn btn-secondary btn-small report-cancel', t.key('js.common.cancel'));
        no.type = 'button';
        const note = el('div', 'report-private text-muted', t.key('js.report.private'));
        const msg = el('span', 'report-msg text-muted');
        msg.setAttribute('aria-live', 'polite');
        const row = el('div', 'report-row');
        row.append(inp, go, no);
        box.append(lab, row, note, msg);
        if (after && after.parentNode === host) after.after(box); else host.appendChild(box);
        btn.setAttribute('aria-expanded', 'true');
        inp.focus();
        const close = () => {
            box.remove();
            btn.setAttribute('aria-expanded', 'false');
            if (btn.isConnected) btn.focus();
        };
        no.addEventListener('click', close);
        inp.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); go.click(); }
            else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
        });
        go.addEventListener('click', async () => {
            if (go.disabled) return;
            const reason = inp.value.trim();
            if (!reason) { msg.textContent = t.key('js.report.need_reason'); inp.focus(); return; }
            const j = await window.Antispam.write('content_report', { kind: target.kind, id: target.id, hash: target.hash, reason }, { button: go, msg, error: 'js.report.failed' });
            if (!j) return;
            if (typeof done === 'function') done(j);
            close();
            tip(btn, j.message || t.key('js.report.sent'));
        });
    }

    if (window.Comments) {
        window.Comments.onActions((r, acts, ctx) => {
            if (!r || !r.can_report || !acts) return;
            acts.appendChild(button({ kind: 'comment', id: r.id }, !!r.reported, 'cm-report', ctx && ctx.row ? ctx.row : acts.closest('.cm-row')));
        });
    }

    window.Reports = { button, open };
})();
