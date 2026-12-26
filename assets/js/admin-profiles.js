(function () {
    'use strict';
    const dataEl = document.getElementById('adm-media-data');
    if (!dataEl || !window.AdminCommon || !window.MediaEditor) return;
    const { apiCall, showToast, confirmAction } = window.AdminCommon;
    let site;
    try { site = JSON.parse(dataEl.textContent || '{}'); } catch (e) { return; }
    if (!site || !site.avatar) return;
    const API = () => document.body.dataset.apiBase || '';
    const CSRF = () => document.body.dataset.csrf || '';
    const BUTTONS = { primary: 'btn btn-sm btn-primary', secondary: 'btn btn-sm btn-outline-secondary', danger: 'btn btn-sm btn-outline-danger' };

    async function upload(kind, file, st) {
        const fd = new FormData();
        fd.append('op', 'default_upload');
        fd.append('kind', kind);
        fd.append('x', String(st.x));
        fd.append('y', String(st.y));
        fd.append('zoom', String(st.zoom));
        fd.append('file', file, file.name || 'image');
        let j;
        try {
            const res = await siteFetch(API() + 'admin/user_media', { method: 'POST', body: fd,
                                    headers: { 'Accept': 'application/json', 'X-CSRF-Token': CSRF() } });
            j = await res.json();
        } catch (e) { return { ok: false, message: t.key('js.media.failed') }; }
        return j && j.success ? { ok: true, message: j.message, site: j.site } : { ok: false, message: (j && j.error) || t.key('js.media.failed') };
    }

    function block(kind) {
        const root = document.getElementById('adm-media-' + kind);
        if (!root) return;
        const preview = document.getElementById('adm-media-' + kind + '-preview');
        const drop = document.getElementById('adm-media-' + kind + '-drop');
        const input = document.getElementById('adm-media-' + kind + '-file');
        const adjust = document.getElementById('adm-media-' + kind + '-adjust');
        const remove = document.getElementById('adm-media-' + kind + '-remove');

        function paint() {
            const st = site[kind] || {};
            preview.textContent = '';
            if (adjust) adjust.hidden = !st.has;
            if (remove) remove.hidden = !st.has;
            if (!st.has) { preview.append(t.key('js.mediaadmin.not_set')); return; }
            const im = document.createElement('img');
            im.alt = '';
            if (kind === 'avatar') {
                im.src = st.preview;
            } else {
                preview.style.setProperty('--fe-x', st.x + '%');
                preview.style.setProperty('--fe-y', st.y + '%');
                preview.style.setProperty('--fe-z', String(st.zoom));
                im.className = 'adm-media-framed';
                im.src = st.src;
            }
            preview.appendChild(im);
        }

        const edit = (src, fresh, file) => window.MediaEditor.open({
            mode: kind, src: src, file: fresh ? file : null, fresh: fresh, buttons: BUTTONS,
            title: t.key(kind === 'cover' ? 'js.mediaadmin.title_cover' : 'js.mediaadmin.title_avatar'),
            x: fresh ? 50 : site[kind].x, y: fresh ? 50 : site[kind].y, zoom: fresh ? 1 : site[kind].zoom,
            coverH: site.cover_h, coverHm: site.cover_hm, desktopW: site.desk_w, phoneW: site.phone_w,
            note: t.key(kind === 'cover' ? 'js.mediaadmin.note_cover' : 'js.mediaadmin.note_avatar'),
            returnFocus: fresh ? input : adjust,
            save: async (st) => {
                let r;
                if (fresh) r = await upload(kind, file, st);
                else {
                    const j = await apiCall('admin/user_media', 'POST', { op: 'default_position', kind: kind, x: st.x, y: st.y, zoom: st.zoom });
                    r = j && j.success ? { ok: true, message: j.message, site: j.site } : { ok: false, message: (j && j.error) || t.key('js.media.failed') };
                }
                if (r.ok) { site = Object.assign(site, r.site || {}); paintAll(); showToast(r.message || 'OK', 'success'); }
                return r;
            },
        });

        function take(file) {
            const bad = window.MediaEditor.preflight(file, Number(site.max_bytes) || 0);
            if (bad) { showToast(bad, 'warning'); return; }
            edit(null, true, file);
        }
        if (drop && input) Dom.fileDrop(drop, input, take);
        if (adjust) adjust.addEventListener('click', () => { if (site[kind].has && site[kind].src) edit(site[kind].src, false, null); });
        if (remove) remove.addEventListener('click', async () => {
            if (!(await confirmAction(t.key('js.mediaadmin.remove_title'), t.key(kind === 'cover' ? 'js.mediaadmin.remove_q_cover' : 'js.mediaadmin.remove_q_avatar')))) return;
            const j = await apiCall('admin/user_media', 'POST', { op: 'default_remove', kind: kind });
            if (!j || !j.success) { showToast((j && j.error) || t.key('js.media.failed'), 'danger'); return; }
            site = Object.assign(site, j.site || {});
            paintAll();
            showToast(j.message || t.key('js.mediaadmin.removed'), 'success');
        });
        return paint;
    }
    const painters = [block('avatar'), block('cover')].filter(Boolean);
    function paintAll() { painters.forEach((p) => p()); }
    paintAll();
})();
