(function () {
    'use strict';
    const A = window.AdminCommon;
    const { apiCall, el, debounce, showToast, confirmAction, withBusy, fmtDate } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const US = window.US;
    const { state } = US;

    function writeAudience() {
        const mode = $('bm-mode').value;
        if (mode === 'group') return { mode: 'group', group_id: parseInt($('bm-group').value, 10) || 0 };
        if (mode === 'all') return { mode: 'all' };
        return { mode: 'selected', ids: [...state.picked] };
    }

    function fillWriteGroups() {
        const sel = $('bm-group');
        if (!sel) return;
        const was = sel.value;
        sel.textContent = '';
        state.groups.forEach(g => sel.appendChild(el('option', { value: String(g.id), text: g.name, selected: String(g.id) === was })));
    }

    let previewSeq = 0;
    async function refreshPreview() {
        const box = $('bm-preview');
        if (!box) return;
        $('bm-group-wrap').style.display = $('bm-mode').value === 'group' ? '' : 'none';
        box.textContent = '';
        box.appendChild(el('span', { className: 'text-muted', text: t.key('js.users.write_counting') }));
        const my = ++previewSeq;
        const r = await apiCall('admin/bulk_send', 'POST', { op: 'preview', audience: writeAudience() });
        if (my !== previewSeq) return;
        if (!r || !r.success) {
            box.textContent = '';
            box.appendChild(el('span', { className: 'text-danger', text: (r && r.error) || t.key('js.users.write_count_failed') }));
            return;
        }
        $('bm-off-note').style.display = r.enabled ? 'none' : '';
        bmFillFormats(r.formats);
        const lbl = $('bm-send-label');
        if (lbl) {
            const mode = $('bm-mode').value;
            const who = mode === 'group'
                ? ($('bm-group').options[$('bm-group').selectedIndex] || {}).text || t.key('js.users.write_who_group')
                : (mode === 'selected' ? t.key('js.users.write_who_selected') : t.key('js.users.write_who_all'));
            const n = $('bm-email').checked ? r.recipients : r.audience;
            $('bm-send').disabled = !(($('bm-email').checked && r.recipients > 0) || ($('bm-notify').checked && r.audience > 0));
            lbl.textContent = n > 0
                ? t.key('js.users.write_send_to', { who: who, n: n })
                : t.key('js.users.write_nobody');
        }
        box.textContent = '';
        box.appendChild(el('strong', { text: String(r.recipients) }));
        const why = [];
        if (r.no_email) why.push(t.key('js.users.write_why_no_email', { n: r.no_email }));
        if (r.unverified) why.push(t.key('js.users.write_why_unverified', { n: r.unverified }));
        if (r.inactive) why.push(t.key('js.users.write_why_inactive', { n: r.inactive }));
        if (r.opted_out) why.push(t.key('js.users.write_why_opted_out', { n: r.opted_out }));
        if (r.unsubscribed) why.push(t.key('js.users.write_why_unsubscribed', { n: r.unsubscribed }));
        box.append(t.key('js.users.write_of_audience', { n: r.audience }),
            ...(why.length ? [' - '].concat(why.reduce((out, w, i) => (i ? out.push(', ', w) : out.push(w), out), [])) : []), '. ');
        box.appendChild(el('span', { className: 'text-muted wl-small',
            text: t.key('js.users.write_inapp_note', { n: r.audience }) }));
    }

    async function loadBatches() {
        const tb = $('bm-batches');
        if (!tb) return;
        const r = await apiCall('admin/bulk_send', 'POST', { op: 'batches' });
        tb.textContent = '';
        if (!r || !r.success) return;
        $('bm-depth').textContent = !r.depth ? '' : r.enabled ? t.key('js.users.write_depth', { n: r.depth, rate: r.per_minute }) : t.key('js.users.write_depth_off', { n: r.depth, days: r.stale_days });
        if (!(r.batches || []).length) {
            tb.appendChild(el('tr', {}, el('td', { colSpan: 7, className: 'text-center text-muted py-4', text: t.key('js.users.write_nothing_sent') })));
            return;
        }
        r.batches.forEach(b => {
            const tr = el('tr', { 'data-id': b.batch_id });
            tr.appendChild(el('td', { className: 'wl-small', text: fmtDate(b.started) }));
            tr.appendChild(el('td', { text: b.subject || '-', title: b.subject || '' }));
            tr.appendChild(el('td', { text: String(b.total) }));
            tr.appendChild(el('td', { text: String(b.sent) }));
            tr.appendChild(el('td', { className: Number(b.failed) ? 'text-warning' : '', text: String(b.failed) }));
            tr.appendChild(el('td', { text: String(b.pending) }));
            const act = el('td', { className: 'td-actions' });
            if (Number(b.pending) > 0) {
                const stop = el('button', { type: 'button', className: 'btn btn-sm btn-outline-warning wl-act', title: t.key('js.users.batch_stop_title') },
                    Dom.glyph('bi-stop-circle'));
                stop.addEventListener('click', () => cancelBatch(b.batch_id, Number(b.pending)));
                act.appendChild(stop);
            }
            tr.appendChild(act);
            tb.appendChild(tr);
        });
    }

    async function cancelBatch(id, pending) {
        const pw = await A.promptPassword(t.key('js.users.batch_stop_head'),
            t.key('js.users.batch_stop_body', { n: pending }));
        if (!pw) return;
        const r = await apiCall('admin/bulk_send', 'POST', { op: 'cancel', batch_id: id, password: pw });
        showToast((r && (r.message || r.error)) || t.key('js.users.done'), r && r.success ? 'success' : 'error');
        loadBatches();
    }

    const BULK_MAX_BYTES = 60000;
    let bmField = null, bmFormatsSet = false;
    let bmBatch = '';
    function bmFormat() { return bmField ? bmField.getFormat() : 'plain'; }
    function bmFrame() { const c = $('bm-frame'); return c && !c.checked ? 'none' : 'site'; }
    function bmBox() {
        if (!bmField) {
            bmField = A.adminRichField({
                textId: 'bm-body', formatId: 'bm-format', rows: 9,
                countMax: BULK_MAX_BYTES, countBytes: true,
                placeholder: t.key('js.rich.bulk_ph'),
                draft: 'letter', draftLong: true,
                formats: ['plain'],
                preview: 'frame',
                previewFetch: async (text, format) => {
                    const r = await apiCall('admin/bulk_send', 'POST', { op: 'render', subject: $('bm-subject').value.trim(), body: text, format, frame: bmFrame() });
                    return r && r.success ? { html: r.html, problem: r.problem } : null;
                },
            });
            $('bm-rich').appendChild(bmField.el);
            const subject = window.Drafts.bind($('bm-subject'), 'letter:subject', { long: true });
            $('bm-draft').classList.toggle('d-hidden', !bmField.restored && !subject);
            $('bm-draft-clear').addEventListener('click', () => { bmClear(); $('bm-subject').focus(); });
        }
        return bmField;
    }
    function bmClear() {
        $('bm-subject').value = '';
        window.Drafts.drop('letter:subject');
        bmBox().reset();
        $('bm-draft').classList.add('d-hidden');
    }
    function bmFillFormats(formats) {
        if (!Array.isArray(formats) || bmFormatsSet) return;
        bmFormatsSet = true;
        bmBox().setFormats(formats);
    }
    async function sendTest() {
        const r = await apiCall('admin/bulk_send', 'POST',
            { op: 'test', subject: $('bm-subject').value, body: bmBox().getValue(), format: bmFormat(), frame: bmFrame() });
        showToast((r && (r.message || r.error)) || t.key('js.common.failed'), r && r.success ? 'success' : 'error');
    }

    async function sendWrite() {
        const subject = $('bm-subject').value.trim();
        const body = bmBox().getValue().trim();
        if (!subject || !body) { showToast(t.key('js.users.write_need_subject_body'), 'error'); return; }
        const wantMail = $('bm-email').checked;
        const wantNotify = $('bm-notify').checked;
        if (!wantMail && !wantNotify) { showToast(t.key('js.users.write_need_channel'), 'error'); return; }
        const pre = await apiCall('admin/bulk_send', 'POST', { op: 'preview', audience: writeAudience() });
        if (!pre || !pre.success) { showToast((pre && pre.error) || t.key('js.users.write_audience_failed'), 'error'); return; }
        const what = [];
        if (wantNotify) what.push(t.key('js.users.write_count_notify', { n: pre.audience }));
        if (wantMail) what.push(t.key('js.users.write_count_email', { n: pre.recipients }));
        if (!await confirmAction(t.key('js.users.write_send_head'),
            t.key(wantMail ? 'js.users.write_send_body' : 'js.users.write_send_body_inapp', { what: what.join(t.key('js.users.write_and')) }),
            { okLabel: t.key('js.users.write_send_ok'), danger: true })) return;
        const pw = await A.promptPassword(t.key('js.users.write_send_head'), t.key('js.common.confirm_password'));
        if (!pw) return;
        bmBatch = bmBatch || [...crypto.getRandomValues(new Uint8Array(8))].map(b => b.toString(16).padStart(2, '0')).join('');
        const r = await A.apiCall('admin/bulk_send', 'POST', {
            op: 'queue', password: pw, audience: writeAudience(), batch_id: bmBatch,
            subject, body, format: bmFormat(), frame: bmFrame(), notify: wantNotify, email: wantMail });
        if (!r.lost) bmBatch = '';
        showToast(r.message || r.error || t.key('js.common.failed'), r.success ? 'success' : 'error');
        if (r.success) bmClear();
        loadBatches();
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('bm-mode').addEventListener('change', refreshPreview);
        $('bm-group').addEventListener('change', refreshPreview);
        $('bm-refresh').addEventListener('click', refreshPreview);
        bmBox();
        $('bm-frame').addEventListener('change', () => bmBox().refresh());
        $('bm-subject').addEventListener('input', debounce(() => bmBox().refresh(), 600));
        ['bm-email', 'bm-notify'].forEach(id => {
            const el2 = $(id);
            if (el2) el2.addEventListener('change', refreshPreview);
        });
        $('bm-test').addEventListener('click', () => withBusy($('bm-test'), sendTest));
        $('bm-send').addEventListener('click', () => withBusy($('bm-send'), sendWrite));
    });

    Object.assign(US, { fillWriteGroups, refreshPreview, loadBatches });
})();
