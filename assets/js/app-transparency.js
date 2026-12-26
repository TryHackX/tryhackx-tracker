(function () {
    'use strict';
    const App = window.App;
    const { escHtml, sortMarkPub } = App;

    let transCurrentPage = 1;
    let transSortStack = [{ col: 'total', dir: 'desc' }];
    let transSeq = 0;

    function nextTransSort(stack, col, other) {
        const first = col === 'company' || col === 'representative' ? 'asc' : 'desc';
        const at = stack.findIndex(s => s.col === col);
        const rest = stack.filter(s => s.col !== col && s.col !== other);
        if (at === -1) return [{ col, dir: first }, ...rest];
        if (at > 0) return [stack[at], ...rest];
        return stack[0].dir === first ? [{ col, dir: first === 'asc' ? 'desc' : 'asc' }, ...rest] : rest;
    }

    async function loadTransparency(page) {
        if (page) transCurrentPage = page;
        const sortParam = transSortStack.length
            ? transSortStack.map(s => s.col + ':' + s.dir).join(',')
            : 'total:desc';
        const params = new URLSearchParams({ page: transCurrentPage, sort: sortParam });
        const my = ++transSeq;
        const json = await getJson('transparency&' + params.toString());
        if (my !== transSeq) return;

        document.getElementById('transparency-loading').style.display = 'none';
        const fault = document.getElementById('trans-alert');
        fault.className = json.success ? 'alert' : 'alert alert-error show';
        if (!json.success) {
            const again = document.createElement('button');
            again.type = 'button';
            again.className = 'btn btn-secondary';
            again.dataset.transAgain = '1';
            again.append(t.child(t.key('js.common.try_again')));
            fault.replaceChildren(t.child(siteErrorText(json, 'js.app.load_failed')), ' ', again);
            fault.scrollIntoView({ block: 'nearest' });
            return;
        }
        fault.textContent = '';
        document.getElementById('transparency-content').style.display = 'block';

        const a = json.aggregates || {};
        document.getElementById('trans-names').hidden = !json.data.length;
        if (!a.total_requests) {
            document.getElementById('trans-summary').innerHTML = '<p>' + t.html('js.app.trans_no_data_yet') + '</p>';
            document.getElementById('trans-pagination').innerHTML = '';
            return;
        }
        const pct = (n) => a.total_requests ? ' (' + Math.round(n / a.total_requests * 100) + '%)' : '';
        document.getElementById('trans-summary').innerHTML =
            '<div class="trans-stats">' +
            (json.total ? '<div class="trans-stat-accent"><strong>' + a.total_entities + '</strong><br><small>' + t.html('js.app.trans_organizations') + '</small></div>' +
            '<div class="trans-stat-accent"><strong>' + a.total_groups + '</strong><br><small>' + t.html('js.app.trans_groups') + '</small></div>' : '') +
            '<div class="trans-stat-text"><strong>' + (a.total_requests || 0) + '</strong><br><small>' + t.html('js.app.trans_total_requests') + '</small></div>' +
            '<div class="trans-stat-success"><strong>' + (a.total_reviewed || 0) + pct(a.total_reviewed || 0) + '</strong><br><small>' + t.html('js.app.trans_reviewed') + '</small></div>' +
            '<div class="trans-stat-error"><strong>' + (a.total_blocked || 0) + pct(a.total_blocked || 0) + '</strong><br><small>' + t.html('js.app.trans_blocked') + '</small></div>' +
            '<div class="trans-stat-warning"><strong>' + (a.total_pending || 0) + pct(a.total_pending || 0) + '</strong><br><small>' + t.html('js.app.trans_awaiting_review') + '</small></div>' +
            '</div>';

        const pageSize = Number(json.per_page) || Number(json.limit) || json.data.length;
        const offset = (json.page - 1) * pageSize;
        document.getElementById('trans-body').innerHTML = json.data.map((r, i) => `
        <tr>
            <td>${offset + i + 1}</td>
            <td>${escHtml(r.company)}</td>
            <td>${escHtml(r.representative)}</td>
            <td>${r.total_requests}</td>
            <td>${r.accepted}</td>
            <td>${r.blocked}</td>
        </tr>
    `).join('');

        const pagEl = document.getElementById('trans-pagination');
        if (json.pages <= 1) {
            pagEl.innerHTML = '';
        } else {
            pagEl.innerHTML = `
            <button ${json.page <= 1 ? 'disabled' : ''} data-trans-page="${json.page - 1}">${t.html('js.common.pg_prev')}</button>
            <span>${t.html('js.app.page_of', {page: json.page, pages: json.pages})}</span>
            <button ${json.page >= json.pages ? 'disabled' : ''} data-trans-page="${json.page + 1}">${t.html('js.common.pg_next')}</button>
        `;
        }
    }

    function updateTransSortIcons() {
        document.querySelectorAll('.trans-sortable').forEach(th => {
            const icon = th.querySelector('.trans-sort-icon');
            if (!icon) return;
            const col = th.dataset.sort;
            const idx = transSortStack.findIndex(s => s.col === col);
            const oldBadge = th.querySelector('.trans-sort-priority');
            if (oldBadge) oldBadge.remove();

            if (idx !== -1) {
                const s = transSortStack[idx];
                icon.className = s.dir === 'asc' ? 'bi bi-arrow-up trans-sort-icon active' : 'bi bi-arrow-down trans-sort-icon active';
                if (transSortStack.length > 1) {
                    const badge = document.createElement('sup');
                    badge.className = 'trans-sort-priority';
                    badge.setAttribute('aria-hidden', 'true');
                    badge.textContent = idx + 1;
                    icon.after(badge);
                }
                sortMarkPub(th, s.dir, idx === 0);
            } else {
                icon.className = 'bi bi-arrow-down-up trans-sort-icon';
                sortMarkPub(th, null, false);
            }
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (!document.getElementById('trans-table')) return;
        updateTransSortIcons();
        loadTransparency();
        document.querySelectorAll('.trans-sortable').forEach(th => {
            th.addEventListener('click', () => {
                transSortStack = nextTransSort(transSortStack, th.dataset.sort, th.dataset.exclusive);
                updateTransSortIcons();
                loadTransparency(1);
            });
        });
        document.addEventListener('click', (e) => {
            const page = e.target.closest('[data-trans-page]');
            if (page && !page.disabled) loadTransparency(parseInt(page.dataset.transPage, 10));
            if (e.target.closest('[data-trans-again]')) loadTransparency();
        });
    });
})();
