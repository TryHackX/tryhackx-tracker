(function () {
    'use strict';
    const { apiCall, el, busyWith } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const typed = (name) => { const f = document.querySelector('[name="' + name + '"]'); return f ? f.value.trim() : ''; };
    const code = (value) => el('code', { text: value });
    const some = (list) => list.filter((x) => x !== null && x !== undefined && x !== '' && x !== false);
    const lines = (list) => list.flatMap((x, i) => i ? [el('br'), x] : [x]);
    const more = (kids, cls) => kids.length ? el('div', { className: 'settings-test-more' + (cls ? ' ' + cls : '') }, kids) : null;
    const said = (cls, icon, words) => el('div', { className: cls }, [Dom.glyph(icon), ' ', ...lines(words)]);
    const machine = (r) => [t.key('js.settings.meta_os'), r.os || '', ' | ', t.key('js.settings.meta_php_user'), r.php_user || ''];
    const ran = (r) => [r.command ? [t.key('js.settings.meta_command'), code(r.command), el('br')] : [], r.output ? [t.key('js.settings.meta_output'), code(r.output), el('br')] : []].flat();

    function verdict(r, o) {
        if (r.ok) return said('text-success', 'bi-check-lg', [o.good]);
        if (r.configured === false) return said('text-info', 'bi-info-circle', [t.key('js.settings.test_not_set_up')]);
        return said('text-danger', 'bi-x-lg', o.bad ? [o.bad] : (r.errors || []).length ? r.errors : [r.error || o.fail || t.key('js.settings.test_failed_short')]);
    }

    async function runTest(btn, box, o) {
        box.replaceChildren(el('span', { className: 'text-info', text: o.asks || t.key('js.settings.testing') }));
        const r = await busyWith(btn, t.key('js.settings.testing'), () => apiCall(o.url, o.body ? 'POST' : 'GET', o.body ? o.body() : null));
        if (r.lost) { box.replaceChildren(said('text-danger', 'bi-x-lg', [r.error])); return; }
        box.replaceChildren(...some([verdict(r, o), ...(o.under ? o.under(r) : [more(lines(r.suggestions || []), r.ok ? '' : 'text-warning')]), o.facts ? more(o.facts(r)) : null]));
    }

    const on = (id, box, o) => { const btn = $(id); if (btn) btn.addEventListener('click', () => runTest(btn, $(box), o)); };
    [['blacklist', 'js.settings.path_ok'], ['whitelist', 'js.settings.dir_ok']].forEach(([list, good]) => on('btn-test-' + list, list + '-result', {
        url: 'admin/check_list_path', body: () => ({ list, path: typed(list + '_path') }), good: t.key(good),
        facts: (r) => !r.ok ? [t.key('js.settings.os_php_user', { os: r.os || '', user: r.php_user || '' })]
            : r.file ? [t.key('js.settings.file_exists', { lines: t.num(r.file.lines), size: t.num(r.file.size), mode: r.file.mode, owner: r.file.owner })] : [],
    }));
    [['restart', 'js.settings.op_restart'], ['reload', 'js.settings.op_reload']].forEach(([op, name]) => on('btn-test-' + op, 'tracker-perm-result', {
        url: 'admin/test_tracker_permission&op=' + op, asks: t.key('js.settings.testing_perm', { op: t.key(name) }), good: t.key('js.settings.perm_ok', { op: t.key(name) }), fail: t.key('js.settings.perm_test_failed'),
        facts: (r) => [...ran(r), ...machine(r)],
    }));
    on('btn-test-backup-dir', 'backup-dir-result', {
        url: 'admin/backup_test_path', body: () => ({ backup_dir: typed('backup_dir') }), asks: t.key('js.settings.checking_backup_dir'), good: t.key('js.settings.backup_dir_ok'),
        facts: (r) => {
            const mode = (r.check || {}).mode;
            const facts = some([!r.exists ? t.key('js.settings.not_exist_yet') : t.key('js.settings.fact_mode_owner', { mode: r.mode || '?', owner: r.owner || '?' }),
                r.exists && r.archives !== undefined ? t.key('js.settings.fact_archives', { n: t.num(r.archives) }) : null,
                r.free_bytes ? t.key('js.settings.fact_free', { n: Math.round(r.free_bytes / 1073741824) }) : null,
                mode ? t.key('js.settings.fact_backup_mode', { mode: t.key(mode === 'script' ? 'js.settings.backup_mode_full' : 'js.settings.backup_mode_builtin') }) : null]);
            return [...facts.flatMap((f, i) => i ? [' | ', f] : [f]), el('br'), ...machine(r)];
        },
    });
    on('btn-test-netlimit', 'netlimit-result', {
        url: 'admin/net_test', asks: t.key('settings.js_checking_fw_helper'), good: t.key('settings.js_netlimit_ok'),
        facts: (r) => [...ran(r), ...machine(r), ...(r.cpus ? [' | ', t.key('settings.js_meta_cpu_cores'), t.num(r.cpus)] : [])],
    });
    on('btn-ot-test', 'ot-test-result', {
        url: 'admin/ot_test', asks: t.key('settings.js_asking_helper'), good: t.key('settings.js_ot_test_ok'),
        under: (r) => [more(some([r.hint]), r.ok ? '' : 'text-warning')],
        facts: (r) => [...(r.unit ? [t.key('settings.js_meta_unit'), code(r.unit), ' | '] : []), ...(r.cpus ? [t.key('settings.js_meta_cores'), t.num(r.cpus), ' | '] : []),
            t.key('settings.js_meta_dropin_dir'), code(r.dropin_dir || '?'), ...(r.dropin_writable === false ? [' ', t.key('settings.js_dropin_readonly')] : [])],
    });

    const mark = (r, c) => c.ok ? ['text-success', 'bi-check-lg'] : c.info ? ['', 'bi-dot'] : r.configured === false ? ['text-info', 'bi-circle'] : ['text-danger', 'bi-x-lg'];
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('.settings-test-btn[data-test]');
        if (!btn) return;
        const box = btn.parentNode.querySelector('.settings-test-result') || btn.parentNode.appendChild(el('div', { className: 'settings-test-result mt-2' }));
        runTest(btn, box, {
            url: btn.dataset.test, asks: t.key('js.settings.asking_helper'), good: btn.dataset.okText || t.key('js.settings.test_all_in_place'), bad: t.key('js.settings.test_path_missing'),
            under: (r) => [
                el('ul', { className: 'settings-test-checks' }, (r.checks || []).map((c) => {
                    const [cls, icon] = mark(r, c);
                    return el('li', null, [el('span', { className: cls || 'settings-test-more' }, Dom.glyph(icon)), ' ' + c.name, c.detail ? el('small', { className: 'settings-test-more' }, ' — ' + c.detail) : null]);
                })),
                ...some([more(lines(r.errors || []), 'text-warning'), (r.suggestions || []).length ? el('div', { className: 'settings-hint mt-2', text: t.key('js.settings.run_as_root') }) : null,
                    (r.suggestions || []).length ? el('pre', { className: 'nl-preview settings-test-run', text: r.suggestions.join('\n') }) : null])],
        });
    });
})();
