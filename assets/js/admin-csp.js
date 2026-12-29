(function () {
    'use strict';
    const { apiCall, el, stateRow, confirmAction } = window.AdminCommon;
    const body = document.getElementById('csp-reports-body');
    if (!body) return;
    const alertBox = document.getElementById('csp-alert');
    const note = (words, cls) => { alertBox.replaceChildren(...(words ? [el('div', { className: 'alert py-2 px-3 alert-' + cls, text: words })] : [])); };

    async function load() {
        body.replaceChildren(stateRow(6));
        const r = await apiCall('admin/csp_reports');
        if (r.error) { body.replaceChildren(stateRow(6, r.error, true)); return; }
        note(r.reporting ? '' : t.key('js.settings.csp_reporting_off'), 'warning');
        const rows = (r.rows || []).map((x) => el('tr', null, [el('td', { text: x.scope }), el('td', { text: x.directive }), el('td', { className: 'text-break', text: x.blocked }),
            el('td', { text: x.sample_doc }), el('td', { text: t.num(x.hits) }), el('td', { className: 'text-nowrap', text: x.last_seen })]));
        body.replaceChildren(...(rows.length ? rows : [stateRow(6, t.key('js.settings.csp_no_reports'))]));
    }

    document.getElementById('csp-reload').addEventListener('click', load);
    document.getElementById('csp-clear').addEventListener('click', async () => {
        if (!await confirmAction(t.key('js.settings.csp_clear_confirm'))) return;
        const r = await apiCall('admin/csp_reports', 'POST', { op: 'clear' });
        if (r.error) { note(r.error, 'danger'); return; }
        await load();
        note(r.deleted === 1 ? t.key('js.settings.csp_cleared_one') : t.key('js.settings.csp_cleared', { n: t.num(r.deleted) }), 'success');
    });
    load();
})();
