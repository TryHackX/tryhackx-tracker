(function () {
    'use strict';
    const App = window.App;
    const { fetchWithCaptcha, showResult, showFormSubmitError, extractHashFromMagnet, csrfToken, escAttr, escHtml, formFields, showAnswer, wlCountInput, submitOnce, hashCounter, countSigns } = App;

    async function handleReportSubmit(form) {
        const alert = document.getElementById('report-alert');
        const btn = document.getElementById('report-submit');
        alert.className = 'alert';
        alert.textContent = '';

        btn.disabled = true;

        const data = {};
        new FormData(form).forEach((v, k) => data[k] = v);

        const json = await fetchWithCaptcha('submit_report', data, form);

        if (json.success) {
            const many = json.ids.length > 1;
            const note = !json.unknown ? [] : [' ', many ? t.key('js.app.report_not_registered_many', {n: json.unknown}) : t.key('js.app.report_not_registered_note')];
            const done = document.getElementById('report-done'), number = document.getElementById('report-done-id');
            number.textContent = '#' + json.id;
            document.getElementById('report-done-text').replaceChildren(many ? t.key('js.app.report_submitted_many', {n: json.ids.length}) : '', ...note, ...leftOut(json));
            ['objectTitle', 'link', 'torrents', 'add_message'].forEach(name => {
                form.elements[name].value = '';
                form.elements[name].dispatchEvent(new Event('input', { bubbles: true }));
            });
            form.hidden = true;
            done.hidden = false;
            showResult(done);
            btn.disabled = false;
        } else {
            showFormSubmitError(form, alert, btn, json, {
                duplicate: t.key('js.app.report_duplicate', {id: json.id}),
            });
            if ((json.skipped || []).length > 1) alert.append(...leftOut(json));
        }
    }

    function leftOut(json) {
        if (!(json.skipped || []).length) return [];
        const list = document.createElement('ul');
        list.className = 'report-torrents';
        json.skipped.forEach((one) => {
            const line = document.createElement('li'), hash = document.createElement('code');
            hash.textContent = one.hash;
            line.append(hash, ' ', one.why === 'duplicate' ? t.key('js.app.report_skip_duplicate', {id: one.id}) : t.key('js.app.report_skip_blocked'));
            list.appendChild(line);
        });
        return [list];
    }

    function statusBadges(r) {
        const words = { pending: 'status.b_pending', opened: 'status.b_opened', checked: 'status.b_checked', blocked: 'status.b_blocked', archived: 'status.b_archived' };
        const said = [r.blocked ? 'blocked' : null, r.checked && !r.blocked && r.archived ? 'checked' : null, r.archived ? 'archived' : null].filter(Boolean);
        return (said.length ? said : [words[r.status] ? r.status : 'pending']).map(state => '<span class="status-badge ' + state + '">' + t.html(words[state]) + '</span>').join(' ');
    }

    async function handleStatusCheck(form) {
        const alert = document.getElementById('status-alert');
        const result = document.getElementById('status-result');
        alert.className = 'alert';
        result.style.display = 'none';
        const asked = form.elements.search_query.value.trim(), email = form.elements.email.value.trim();
        const query = asked.startsWith('magnet:?') ? extractHashFromMagnet(asked) : asked.replace(/^#/, '');

        const body = {
            search_query: query,
            email: email,
            csrf_token: csrfToken(form),
        };

        const json = await fetchWithCaptcha('check_status', body, form);

        if (json.success) {
            document.getElementById('res-id').textContent = '#' + json.id;
            document.getElementById('res-reporter').textContent = json.name || '—';
            document.getElementById('res-email').textContent = json.email || '—';
            document.getElementById('res-company').textContent = json.company || '—';
            document.getElementById('res-representative').textContent = json.representative || '—';
            const linkEl = document.getElementById('res-link');
            if (json.link) {
                const ok = /^https?:\/\//i.test(String(json.link).trim());
                if (ok) {
                    linkEl.innerHTML = '<a href="' + escAttr(json.link) + '" rel="noopener noreferrer" target="_blank" class="status-link">' + escHtml(json.link) + '</a>';
                } else {
                    linkEl.textContent = json.link;
                }
            } else {
                linkEl.textContent = '—';
            }

            document.getElementById('res-object').textContent = json.objectTitle || '—';
            document.getElementById('res-hash').textContent = json.infoHash;
            const magnetRow = document.getElementById('res-magnet-row');
            if (json.magnet_link) {
                document.getElementById('res-magnet').textContent = json.magnet_link;
                magnetRow.style.display = '';
            } else {
                magnetRow.style.display = 'none';
            }
            document.getElementById('res-date').textContent = json.timestamp;

            document.getElementById('res-status').innerHTML = statusBadges(json);
            const torrents = json.torrents || [];
            document.getElementById('res-torrents-row').hidden = !torrents.length;
            document.getElementById('res-torrents').innerHTML = torrents.map(one => '<li>#' + one.id + ' <code>' + escHtml(one.infoHash) + '</code> ' + statusBadges(one) + '</li>').join('');

            const letter = json.team_message;
            document.getElementById('res-letter-row').hidden = !letter;
            document.getElementById('res-letter').innerHTML = letter ? letter.html : '';
            document.getElementById('res-letter-date').textContent = letter ? letter.date : '';

            const statusAppealSection = document.getElementById('status-appeal-section');
            if (statusAppealSection) {
                if ((json.archived || json.checked) && !json.blocked) {
                    statusAppealSection.style.display = '';
                    document.getElementById('status-appeal-hash').value = json.infoHash;
                    document.getElementById('status-appeal-type').value = 'block';
                    document.getElementById('status-appeal-report-id').value = json.id;
                    document.getElementById('status-appeal-desc').textContent = t.key('js.app.status_appeal_desc');
                } else {
                    statusAppealSection.style.display = 'none';
                }
            }

            showResult(result);
        } else {
            alert.className = 'alert alert-error show';
            alert.textContent = json.error === 'not_found' ? t.key('js.app.status_not_found') : siteErrorText(json, 'js.app.error');
        }
    }

    async function handleBlockCheck(form) {
        const alert = document.getElementById('block-check-alert');
        const result = document.getElementById('block-check-result');
        alert.className = 'alert';
        alert.textContent = '';
        result.style.display = 'none';
        const asked = form.elements.block_query.value.trim();
        const hash = asked.startsWith('magnet:?') ? extractHashFromMagnet(asked) : asked;

        const json = await fetchWithCaptcha('check_block', { hash: hash.toLowerCase() }, form);

        if (json.success) {
            document.getElementById('bc-hash').textContent = json.infoHash;
            const statusEl = document.getElementById('bc-status');
            if (json.blocked) {
                statusEl.innerHTML = '<span class="status-badge blocked">' + t.html('js.app.status_blocked') + '</span>';
            } else {
                statusEl.innerHTML = '<span class="status-badge checked">' + t.html('js.app.status_not_blocked') + '</span>';
            }
            const wlRow = document.getElementById('bc-row-whitelist');
            if (wlRow) {
                if (typeof json.whitelisted === 'boolean') {
                    const wlEl = document.getElementById('bc-whitelist');
                    wlEl.textContent = '';
                    const badge = document.createElement('span');
                    badge.className = 'status-badge ' + (json.whitelisted ? 'checked' : 'blocked');
                    badge.textContent = json.whitelisted ? t.key('js.app.whitelisted') : t.key('js.app.not_whitelisted');
                    wlEl.appendChild(badge);
                    wlEl.append(json.whitelisted ? t.key('js.app.whitelisted_desc') : t.key('js.app.not_whitelisted_desc'));
                    wlRow.style.display = '';
                } else {
                    wlRow.style.display = 'none';
                }
            }
            document.getElementById('bc-row-company').style.display = json.blocked ? '' : 'none';
            document.getElementById('bc-row-entity').style.display = json.blocked ? '' : 'none';
            document.getElementById('bc-company').textContent = json.company || '—';
            document.getElementById('bc-entity').textContent = json.representative || '—';
            const appealSection = document.getElementById('appeal-section');
            if (appealSection) {
                appealSection.style.display = json.blocked ? '' : 'none';
                if (json.blocked) {
                    document.getElementById('appeal-hash').value = json.infoHash;
                }
            }
            showResult(result);
        } else {
            alert.className = 'alert alert-error show';
            alert.textContent = siteErrorText(json, 'js.app.error');
        }
    }

    function initAppealForm(form, alert, btn) {
        const said = (v) => v !== '';
        const right = formFields(form, { name: said, email: Dom.isEmail, message: said });
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!right()) return;
            alert.className = 'alert';
            alert.textContent = '';
            btn.disabled = true;
            const data = {};
            new FormData(form).forEach((v, k) => data[k] = v);
            const json = await fetchWithCaptcha('submit_appeal', data, form);
            if (!json.success) { showFormSubmitError(form, alert, btn, json); return; }
            alert.className = 'alert alert-success show';
            alert.textContent = t.key('js.app.appeal_submitted');
            ['name', 'email', 'message'].forEach(name => {
                form.elements[name].value = '';
                form.elements[name].dispatchEvent(new Event('input', { bubbles: true }));
            });
            showAnswer(alert);
            btn.disabled = false;
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        const reportForm = document.getElementById('report-form');
        if (reportForm) {
            const said = (v) => v !== '';
            const right = formFields(reportForm, { name: said, representative: said, company: said, email: Dom.isEmail, objectTitle: said, link: (v) => { try { return !!new URL(v); } catch (e) { return false; } },
                torrents: (v) => { const c = wlCountInput(v); return c.valid > 0 && !c.invalid && c.valid <= parseInt(reportForm.elements.torrents.dataset.max, 10); } });
            reportForm.addEventListener('submit', (e) => { e.preventDefault(); if (right()) handleReportSubmit(reportForm); });
            const copyNumber = document.getElementById('report-done-copy');
            copyNumber.addEventListener('click', () => window.ShareLink(copyNumber, document.getElementById('report-done-id').textContent.slice(1), copyNumber.getAttribute('aria-label')));
            document.getElementById('report-again').addEventListener('click', () => {
                document.getElementById('report-done').hidden = true;
                reportForm.hidden = false;
                reportForm.elements.objectTitle.focus();
            });
        }

        const statusForm = document.getElementById('status-form');
        if (statusForm) {
            const right = formFields(statusForm, { search_query: (v) => v.startsWith('magnet:?') ? !!extractHashFromMagnet(v) : v !== '', email: Dom.isEmail });
            statusForm.addEventListener('submit', (e) => { e.preventDefault(); if (right()) submitOnce(statusForm.querySelector('[type="submit"]'), () => handleStatusCheck(statusForm)); });
        }

        const reported = document.getElementById('report-torrents');
        if (reported) hashCounter(reported, document.getElementById('report-torrents-count'));

        const blockCheckForm = document.getElementById('block-check-form');
        if (blockCheckForm) {
            const right = formFields(blockCheckForm, { block_query: (v) => /^[a-f0-9]{40}$/i.test(v.startsWith('magnet:?') ? extractHashFromMagnet(v) || '' : v) });
            blockCheckForm.addEventListener('submit', (e) => { e.preventDefault(); if (right()) submitOnce(blockCheckForm.querySelector('[type="submit"]'), () => handleBlockCheck(blockCheckForm)); });
        }

        const appealForm = document.getElementById('appeal-form');
        if (appealForm) initAppealForm(appealForm, document.getElementById('appeal-alert'), document.getElementById('appeal-submit'));

        const statusAppealForm = document.getElementById('status-appeal-form');
        if (statusAppealForm) initAppealForm(statusAppealForm, document.getElementById('status-appeal-alert'), document.getElementById('status-appeal-submit'));

        [['appeal-message', 'appeal-counter'], ['status-appeal-message', 'status-appeal-counter'], ['add_message', 'msg-counter']].forEach(([field, out]) => countSigns(document.getElementById(field), document.getElementById(out)));
    });
})();
