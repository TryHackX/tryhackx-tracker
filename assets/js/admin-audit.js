(function () {
    'use strict';
    const { apiCall, el, debounce, renderPagination, fmtDate, fmtDateFull, bindSearchClear } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);

    const state = { page: 1, group: 'all', actor: '', search: '', failed: false };

    const GROUP_STYLE = {
        auth:     { cls: 'au-g-auth',     label: t.key('js.audit.group_auth') },
        settings: { cls: 'au-g-settings', label: t.key('js.audit.group_settings') },
        content:  { cls: 'au-g-content',  label: t.key('js.audit.group_content') },
        hashes:   { cls: 'au-g-hashes',   label: t.key('js.audit.group_hashes') },
        reports:  { cls: 'au-g-reports',  label: t.key('js.audit.group_reports') },
        users:    { cls: 'au-g-users',    label: t.key('js.audit.group_users') },
        machine:  { cls: 'au-g-machine',  label: t.key('js.audit.group_machine') },
        mail:     { cls: 'au-g-mail',     label: t.key('js.audit.group_mail') },
        api:      { cls: 'au-g-api',      label: t.key('js.audit.group_api') },
        other:    { cls: 'au-g-other',    label: t.key('js.audit.group_other') },
    };

    const ACTOR_TITLE = {
        owner:     t.key('js.audit.actor_owner'),
        admin:     t.key('js.audit.actor_admin'),
        moderator: t.key('js.audit.actor_moderator'),
        user:      t.key('js.audit.actor_user'),
        api:       t.key('js.audit.actor_api'),
        system:    t.key('js.audit.actor_system'),
        guest:     t.key('js.audit.actor_guest'),
    };

    const note = (...words) => $('au-rows').replaceChildren(el('tr', {}, el('td', { colSpan: 5, className: 'table-empty-state' }, words)));

    let asked = 0;
    async function load() {
        const mine = ++asked;
        const wait = setTimeout(() => { if (mine === asked) note(t.key('js.common.loading')); }, 200);
        const r = await apiCall('admin/audit_log', 'POST', {
            op: 'list', page: state.page, group: state.group, actor: state.actor,
            search: state.search, failed_only: state.failed,
        });
        clearTimeout(wait);
        if (mine !== asked) return;
        const body = $('au-rows');
        body.textContent = '';
        if (!r || !r.success) {
            note((r && r.error) || t.key('js.audit.read_failed'), ' ',
                el('button', { type: 'button', className: 'btn btn-sm btn-outline-info ms-2', onclick: load }, t.key('js.common.try_again')));
            return;
        }

        $('au-note').textContent = r.enabled
            ? t.key('js.audit.note_enabled', { days: r.keep_days })
            : t.key('js.audit.note_disabled');

        $('au-total').textContent = r.total
            ? (r.total === 1 ? t.key('js.audit.entry_one', { n: t.num(r.total) }) : t.key('js.audit.entry_many', { n: t.num(r.total) }))
            : '';

        fillGroups(r.groups);

        if (!r.rows.length) {
            body.appendChild(el('tr', {}, el('td', { colSpan: 5, className: 'table-empty-state' },
                state.search || state.failed || state.group !== 'all' || state.actor
                    ? t.key('js.audit.no_match')
                    : t.key('js.audit.nothing_recorded'))));
            renderPagination($('au-pagination'), { total: 0, page: 1, pages: 1, onPage: () => {} });
            return;
        }

        r.rows.forEach(row => body.appendChild(rowEl(row)));
        renderPagination($('au-pagination'), {
            total: r.total, page: r.page, pages: r.pages,
            onPage: (p) => { state.page = p; load(); },
        });
    }

    function rowEl(row) {
        const g = GROUP_STYLE[row.action_group] || GROUP_STYLE.other;
        const tr = el('tr', { className: row.ok ? '' : 'au-failed', role: 'row', 'data-id': row.id });

        tr.appendChild(el('td', { className: 'au-c-when', role: 'cell' }, [el('span', { text: fmtDate(row.at), title: fmtDateFull(row.at) })]));

        tr.appendChild(el('td', { className: 'au-c-who', role: 'cell' }, [
            el('span', { text: row.actor_name || '—', title: row.actor_name || '' }),
            el('div', { className: 'wl-small text-muted', text: t.has('js.audit.role_' + row.actor_type) ? t.key('js.audit.role_' + row.actor_type) : row.actor_type,
                        title: ACTOR_TITLE[row.actor_type] || '' }),
        ]));

        const what = el('td', { className: 'au-c-what col-badge', role: 'cell' }, [
            el('span', { className: 'au-badge ' + g.cls, title: row.action, text: t.has('js.audit.act.' + row.action) ? t.key('js.audit.act.' + row.action) : row.action }),
        ]);
        if (!row.ok) what.appendChild(el('span', { className: 'au-badge au-failed-badge', text: t.key('js.audit.failed_badge') }));
        tr.appendChild(what);

        const cell = el('td', { className: 'au-c-sum', role: 'cell' });
        if (row.summary || !row.target) cell.appendChild(el('div', { className: 'au-summary', text: row.summary || '—' }));
        if (row.target) cell.appendChild(el('code', { className: 'au-target', text: row.target, title: row.target_id }));
        if (row.detail) cell.appendChild(detailEl(row.detail));
        tr.appendChild(cell);

        tr.appendChild(el('td', { className: 'au-c-ip', role: 'cell' }, el('code', { className: 'wl-small', text: row.ip || '—', title: row.ip || '' })));
        return tr;
    }

    function detailEl(detail) {
        const det = el('details', { className: 'au-detail' });
        det.appendChild(el('summary', null, [Dom.glyph('bi-chevron-right disc-chev'), t.key('js.audit.details')]));
        const isDiff = Object.values(detail).every(v => v && typeof v === 'object'
            && ('from' in v || 'to' in v || 'changed' in v));
        if (isDiff && Object.keys(detail).length) {
            const tbl = el('table', { className: 'au-diff' });
            Object.keys(detail).forEach(k => {
                const v = detail[k];
                tbl.appendChild(el('tr', {}, [
                    el('td', { className: 'au-diff-k' }, el('code', { text: k })),
                    v.changed
                        ? el('td', { className: 'au-diff-hidden', colSpan: 2, text: t.key('js.audit.changed_hidden') })
                        : el('td', { className: 'au-diff-from' }, el('code', { text: String(v.from ?? '') || t.key('js.audit.empty_value') })),
                    v.changed ? '' : el('td', { className: 'au-diff-to' }, el('code', { text: String(v.to ?? '') || t.key('js.audit.empty_value') })),
                ]));
            });
            det.appendChild(tbl);
        } else {
            det.appendChild(el('pre', { className: 'au-json', text: JSON.stringify(detail, null, 2) }));
        }
        return det;
    }

    let groupsFilled = false;
    function fillGroups(groups) {
        if (groupsFilled || !Array.isArray(groups)) return;
        const sel = $('au-group');
        groups.forEach(g => sel.appendChild(el('option', {
            value: g, text: (GROUP_STYLE[g] || { label: g }).label })));
        groupsFilled = true;
    }

    async function fillActors() {
        const r = await apiCall('admin/audit_log', 'POST', { op: 'actors' });
        if (!r || !r.success) return;
        const sel = $('au-actor');
        (r.actors || []).forEach(a => sel.appendChild(el('option', {
            value: a.actor_name, text: a.actor_name + ' (' + a.n + ')' })));
    }

    document.addEventListener('DOMContentLoaded', () => {
        const search = $('au-search');
        const doSearch = debounce(() => { state.search = search.value.trim(); state.page = 1; load(); }, window.AdminCommon.DEBOUNCE.search);
        search.addEventListener('input', doSearch);
        bindSearchClear(search, $('au-search-clear'), () => { state.search = ''; state.page = 1; load(); });
        $('au-group').addEventListener('change', e => { state.group = e.target.value; state.page = 1; load(); });
        $('au-actor').addEventListener('change', e => { state.actor = e.target.value; state.page = 1; load(); });
        $('au-failed').addEventListener('change', e => { state.failed = e.target.checked; state.page = 1; load(); });
        fillActors();
        load();
        document.addEventListener('langswap', load);
    });
})();
