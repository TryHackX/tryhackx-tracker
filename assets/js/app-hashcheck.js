(function () {
    'use strict';
    const App = window.App;
    const { formFields, showResult, submitOnce } = App;

    const form = document.getElementById('hc-form');
    if (!form) return;
    const input = document.getElementById('hc-input');
    const alertBox = document.getElementById('hc-alert');
    const out = document.getElementById('hc-result');
    const btn = document.getElementById('hc-go');
    const right = formFields(form, { hash: (v) => v !== '' });

    function row(label, value, cls) {
        const r = document.createElement('div');
        r.className = 'hc-row';
        const k = document.createElement('span');
        k.className = 'hc-key';
        k.textContent = label;
        const v = document.createElement('span');
        v.className = 'hc-val' + (cls ? ' ' + cls : '');
        if (value instanceof Node) v.appendChild(value); else v.textContent = value;
        r.appendChild(k); r.appendChild(v);
        return r;
    }

    function render(j) {
        out.textContent = '';
        const hash = document.createElement('code');
        hash.className = 'hc-hash';
        hash.textContent = j.hash;
        out.appendChild(row(t.key('js.app.row_info_hash'), hash));
        out.setAttribute('aria-label', t.key('js.app.hc_result', { hash: j.hash }));
        if (!j.known) {
            const p = document.createElement('p');
            p.className = 'hc-unknown';
            p.textContent = t.key('js.app.hc_unknown');
            out.appendChild(p);
            out.hidden = false;
            showResult(out);
            return;
        }
        const name = (j.meta && j.meta.name) || (j.seen && j.seen.name) || (j.registered && j.registered.name) || '';
        if (name) out.appendChild(row(t.key('js.app.hc_name'), name));

        const off = new Set(j.withheld || []);
        const reg = j.registered;
        if (!off.has('registered')) {
        const regText = !reg ? t.key('js.app.hc_reg_no')
            : t.key('js.app.hc_reg_' + (['live', 'review', 'probing', 'rejected', 'failed', 'banned'].includes(reg.state) ? reg.state : 'live'),
                {date: reg.since_time});
        out.appendChild(row(t.key('js.app.hc_registered'), regText, !reg ? 'hc-no' : (reg.state === 'live' ? 'hc-yes' : (reg.state === 'banned' || reg.state === 'rejected' ? 'hc-bad' : 'hc-wait'))));
        }
        if (j.content && j.content.status && j.content.status !== 'none') {
            const cs = j.content.status;
            out.appendChild(row(t.key('js.app.hc_description'),
                t.key(cs === 'approved' ? 'js.app.hc_description_yes' : (cs === 'pending' ? 'js.app.hc_description_pending' : 'js.app.hc_description_rejected')),
                cs === 'approved' ? 'hc-yes' : (cs === 'pending' ? 'hc-wait' : 'hc-no')));
        }

        const banLabel = j.mode === 'blacklist' ? t.key('js.app.hc_blacklisted') : t.key('js.app.wl_label_banned');
        out.appendChild(row(banLabel, j.banned ? t.key('js.app.hc_banned_yes', {date: j.banned.since_time}) : t.key('js.app.hc_reg_no'),
                            j.banned ? 'hc-bad' : 'hc-no'));

        const seen = j.seen;
        if (!off.has('seen')) out.appendChild(row(t.key('js.app.hc_seen'), seen
            ? t.key('js.app.hc_seen_yes', {first: seen.first_time, last: seen.last_time, n: t.num(Number(seen.times)),
                                       s: t.num(Number(seen.seeders)), l: t.num(Number(seen.leechers))})
            : t.key('js.common.never'), seen ? 'hc-yes' : 'hc-no'));

        const ms = (j.meta && j.meta.status) || 'none';
        const mKey = ['done', 'pending', 'fetching', 'failed'].includes(ms) ? ms : 'none';
        out.appendChild(row(t.key('js.app.hc_meta'), t.key('js.app.hc_meta_' + mKey), mKey === 'done' ? 'hc-yes' : (mKey === 'failed' ? 'hc-bad' : 'hc-no')));
        const f = j.files || {};
        const fetched = Number(f.fetched) || 0;
        const total = f.total === null || f.total === undefined ? null : Number(f.total);
        let filesText;
        if (!fetched) filesText = total ? t.key('js.app.hc_files_known_only', {total: t.num(total)}) : t.key('js.app.hc_files_none');
        else if (total && total > fetched) filesText = t.key('js.app.hc_files_partial', {n: t.num(fetched), total: t.num(total)});
        else filesText = t.key('js.app.hc_files_all', {n: t.num(fetched)});
        out.appendChild(row(t.key('js.app.files'), filesText, fetched ? 'hc-yes' : 'hc-no'));
        out.hidden = false;
        showResult(out);
    }

    form.addEventListener('submit', (e) => { e.preventDefault(); submitOnce(btn, look); });
    async function look() {
        const q = input.value.trim();
        alertBox.className = 'alert';
        out.hidden = true;
        if (!right()) return;
        const j = await getJson('hash_check&hash=' + encodeURIComponent(q));
        if (!j || !j.success) {
            alertBox.className = 'alert alert-error show';
            alertBox.textContent = (j.error === 'rate_limit' ? t.key('js.app.hc_rate_limited') : (j.error || t.key('js.app.hc_failed')));
            return;
        }
        render(j);
    }
    input.addEventListener('input', () => form.querySelector('.form-group').classList.remove('has-error'));
})();
