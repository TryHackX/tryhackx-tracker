(function () {
    'use strict';
    const { apiCall, esc } = window.AdminCommon;
    const RP = window.RP;
    const { submitInWindow, showToast } = RP;

    let trackerWarnPopover = null;

    function initTrackerService() {
        if (!document.getElementById('tracker-svc')) return;
        const restartBtn = document.getElementById('btn-restart-tracker');
        const form = document.getElementById('restart-tracker-form');
        if (restartBtn) {
            restartBtn.addEventListener('click', () => {
                const pw = document.getElementById('restart-password');
                if (pw) pw.value = '';
                window.AdminCommon.dialogAlert('restart-modal-alert');
                renderRestartModalWarnings();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('restartTrackerModal')).show();
            });
        }
        if (form) form.addEventListener('submit', handleRestartTracker);

        const reloadBtn = document.getElementById('btn-reload-tracker');
        const reloadForm = document.getElementById('reload-tracker-form');
        if (reloadBtn) {
            reloadBtn.addEventListener('click', () => {
                const pw = document.getElementById('reload-password');
                if (pw) pw.value = '';
                window.AdminCommon.dialogAlert('reload-modal-alert');
                renderReloadModalWarnings();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('reloadTrackerModal')).show();
            });
        }
        if (reloadForm) reloadForm.addEventListener('submit', handleReloadTracker);

        refreshTrackerWarnings();
        window.AdminCommon.poll(refreshTrackerWarnings, 120000);
    }

    let lastTrackerStatus = null;

    async function refreshTrackerWarnings() {
        if (!document.getElementById('tracker-svc')) return;
        const json = await apiCall('admin/tracker_service_status');
        if (!json.enabled) return;
        lastTrackerStatus = json;
        applyTrackerWarnings(json);
    }

    let trackerWarnSig = null;

    function applyTrackerWarnings(json) {
        const restartBtn = document.getElementById('btn-restart-tracker');
        const badge = document.getElementById('tracker-warn-badge');
        const countEl = document.getElementById('tracker-warn-count');
        if (!restartBtn || !badge) return;

        const level = json.level || 'none';
        const items = json.items || [];

        restartBtn.classList.remove('tracker-glow-warn', 'tracker-glow-danger');
        if (level === 'warn') restartBtn.classList.add('tracker-glow-warn');
        else if (level === 'danger') restartBtn.classList.add('tracker-glow-danger');
        restartBtn.disabled = json.exec_available === false;
        restartBtn.title = restartBtn.disabled
            ? t.key('js.reports.restart_unavailable')
            : (json.service ? t.key('js.reports.restart_tracker_title_svc', { service: json.service }) : t.key('js.reports.restart_tracker_title'));

        const reloadBtn = document.getElementById('btn-reload-tracker');
        if (reloadBtn) {
            reloadBtn.disabled = json.exec_available === false;
            reloadBtn.title = reloadBtn.disabled
                ? t.key('js.reports.reload_unavailable')
                : (json.service ? t.key('js.reports.reload_tracker_title_svc', { service: json.service }) : t.key('js.reports.reload_tracker_title'));
        }

        const sig = level + '|' + items.map(it => it.level + ':' + it.text).join('|');
        if (sig === trackerWarnSig) return;
        trackerWarnSig = sig;

        if (trackerWarnPopover) { trackerWarnPopover.dispose(); trackerWarnPopover = null; }

        if (!items.length) {
            badge.classList.add('d-hidden');
            return;
        }

        badge.classList.remove('d-hidden', 'warn', 'danger');
        badge.classList.add(level === 'danger' ? 'danger' : 'warn');
        countEl.textContent = items.length;

        trackerWarnPopover = new bootstrap.Popover(badge, {
            html: true,
            title: t.key('js.reports.restart_recommendations'),
            content: trackerWarnListHtml(items),
            trigger: 'hover focus',
            placement: 'bottom',
            container: 'body',
            customClass: 'tracker-warn-popover',
        });
    }

    function trackerWarnListHtml(items) {
        return '<ul class="tracker-warn-ul">' + items.map(it =>
            `<li class="tw-${it.level === 'danger' ? 'danger' : 'warn'}"><i class="bi bi-dot"></i>${esc(it.text)}</li>`
        ).join('') + '</ul>';
    }

    function renderRestartModalWarnings() {
        const el = document.getElementById('restart-warn-list');
        if (!el) return;
        const items = (lastTrackerStatus && lastTrackerStatus.items) || [];
        el.innerHTML = items.length
            ? '<div class="tracker-modal-warnbox">' + trackerWarnListHtml(items) + '</div>'
            : '';
    }

    function renderReloadModalWarnings() {
        const el = document.getElementById('reload-warn-list');
        if (!el) return;
        const items = (lastTrackerStatus && lastTrackerStatus.items) || [];
        el.innerHTML = items.length
            ? '<div class="tracker-modal-warnbox">' + trackerWarnListHtml(items) + '</div>'
            : '';
    }

    async function handleRestartTracker(e) {
        e.preventDefault();
        const json = await submitInWindow(e.target, 'restartTrackerModal', 'restart-modal-alert', 'js.reports.restarting', 'js.reports.restart_failed',
            () => apiCall('admin/restart_tracker', 'POST', { password: document.getElementById('restart-password').value }));
        if (!json) return;
        showToast('success', json.message || t.key('js.reports.tracker_restarted'));
        refreshTrackerWarnings();
    }

    async function handleReloadTracker(e) {
        e.preventDefault();
        const json = await submitInWindow(e.target, 'reloadTrackerModal', 'reload-modal-alert', 'js.reports.reloading', 'js.reports.reload_failed',
            () => apiCall('admin/reload_tracker', 'POST', { password: document.getElementById('reload-password').value }));
        if (!json) return;
        showToast('success', json.message || t.key('js.reports.tracker_blacklist_reloaded'));
        refreshTrackerWarnings();
    }

    document.addEventListener('DOMContentLoaded', () => {
        initTrackerService();
    });

    Object.assign(RP, { refreshTrackerWarnings });
})();
