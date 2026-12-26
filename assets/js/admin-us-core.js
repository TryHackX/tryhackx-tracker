(function () {
    'use strict';
    const { apiCall, el, showToast, fmtDate } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const US = window.US = {};

    const state = {
        view: 'users',
        us: { page: 1, search: '', status: '', group: '', rows: [] },
        picked: new Set(),
        groups: [],
        permList: {},
    };
    const permWords = (id) => (t.has('perm.' + id) ? t.key('perm.' + id) : (state.permList[id] || ''));
    const named = (g) => Object.assign(g, { name: t.find(g.name, 'groups.name_') });

    const STATUS_WORD = { active: 'js.users.status_active', banned: 'js.users.status_banned' };

    function face(u, size, cls) {
        return typeof window.userAvatarImg === 'function'
            ? window.userAvatarImg({ username: u.username, avatar: String(u.name_avatar || '') }, size, 'avatar ' + cls) : null;
    }
    function titleName(id, u) {
        const span = $(id);
        span.classList.add('av-who');
        span.textContent = u.username;
        const pic = face(u, 48, 'us-title-av');
        if (pic) span.prepend(pic);
    }

    async function loadGroups() {
        const r = await apiCall('admin/fetch_groups');
        if (r.error) { showToast(t.key('js.users.groups_error', { error: r.error }), 'danger'); return; }
        state.groups = (r.groups || []).map(named);
        state.permList = r.permission_list || {};
        state.presets = r.presets || {};
        state.owner = !!r.owner;
        state.consent = new Set(r.consent || []);
        const sel = $('us-filter-group');
        const cur = sel.value;
        sel.textContent = '';
        sel.appendChild(el('option', { value: '', text: t.key('js.users.all_groups') }));
        state.groups.forEach(g => sel.appendChild(el('option', { value: String(g.id), text: g.name })));
        sel.value = cur;
        if (sel.value !== cur) { sel.value = ''; state.us.group = ''; state.us.page = 1; US.loadUsers(); }
        if (state.view === 'groups') US.renderGroups();
        US.fillWriteGroups();
    }

    const grantTerm = (g) => g.expires_at ? t.key('js.users.until', { date: fmtDate(g.expires_at) }) : t.key('js.users.permanent');

    function mailNotSent(mail) {
        const why = { opted_out: 'js.users.mail_opted_out', no_address: 'js.users.mail_no_address', failed: 'js.users.mail_refused' }[mail];
        if (why) showToast(t.key(why), 'warning');
    }

    function syncPickAll() {
        const all = $('us-pick-all');
        if (!all) return;
        const rows = state.us.rows || [];
        all.checked = rows.length > 0 && rows.every(u => state.picked.has(u.id));
        all.indeterminate = !all.checked && rows.some(u => state.picked.has(u.id));
        $('us-picked').hidden = state.picked.size === 0;
        $('us-picked-n').textContent = t.key('js.users.picked_n', { n: state.picked.size });
    }

    function switchView(view) {
        state.view = view;
        document.querySelectorAll('#us-tabs .source-tab').forEach(b => b.classList.toggle('active', b.dataset.view === view));
        $('view-users').classList.toggle('d-hidden', view !== 'users');
        $('view-groups').classList.toggle('d-hidden', view !== 'groups');
        $('view-write').classList.toggle('d-hidden', view !== 'write');
        if (view === 'groups') US.renderGroups();
        if (view === 'write') { US.fillWriteGroups(); US.refreshPreview(); US.loadBatches(); }
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('#us-tabs .source-tab').forEach(b => b.addEventListener('click', () => switchView(b.dataset.view)));
    });

    Object.assign(US, { state, named, syncPickAll, face, STATUS_WORD, grantTerm, titleName, mailNotSent, loadGroups, permWords });
})();
