(function () {
    'use strict';
    const badge = document.getElementById('nav-unread');
    const chip = document.getElementById('sound-chip');
    let cfg = null;
    try { cfg = badge && badge.dataset.sounds ? JSON.parse(badge.dataset.sounds) : null; } catch (e) { cfg = null; }
    const AC = window.AudioContext || window.webkitAudioContext;
    const KEYS = { unread: 'notification', unread_pm_friend: 'message_friend', unread_pm_other: 'message',
                   unread_shout_friend: 'shout_friend', unread_shout_other: 'shout', unread_shout_mention: 'mention',
                   unread_comment_other: 'comment', unread_comment_mention: 'comment_mention', unread_comment_reply: 'comment_reply' };
    const SHOUT_KEYS = { unread_shout_friend: 1, unread_shout_other: 1, unread_shout_mention: 1 };
    const PATH_OVERLAP_MS = 8000;
    let quietUntil = 0;
    const PENDING_MAX_MS = 300000;
    let ctx = null;
    let idleTimer = 0;
    let busyUntil = 0;
    let pending = null;
    const buffers = new Map();
    const last = {};
    const log = [];

    function context() {
        if (!AC) return null;
        if (!ctx) { try { ctx = new AC(); } catch (e) { ctx = null; } }
        return ctx;
    }
    function showChip(on) { if (chip) chip.hidden = !on; }
    async function ensureRunning() {
        const c = context();
        if (!c) return false;
        if (c.state !== 'running') { try { await c.resume(); } catch (e) { } }
        return c.state === 'running';
    }
    async function load(url) {
        if (buffers.has(url)) return buffers.get(url);
        const c = context();
        if (!c) return null;
        const r = await fetch(url, { credentials: 'same-origin' });
        if (!r.ok) return null;
        const buf = await c.decodeAudioData(await r.arrayBuffer());
        buffers.set(url, buf);
        return buf;
    }

    async function play(kind, opts) {
        const o = Object.assign({ vol: 60, pre: 1000, pre_kind: 'hum' }, cfg || {}, opts || {});
        const url = o.url || (cfg && cfg.ev && cfg.ev[kind] ? cfg.ev[kind].url : null);
        const done = (r) => { log.push({ kind, r, at: Date.now() }); return r; };
        if (!url) return done('none');
        if (!AC) return done('unsupported');
        if (!(await ensureRunning())) { pending = { kind, opts, at: Date.now() }; showChip(true); return done('blocked'); }
        let buf = null;
        try { buf = await load(url); } catch (e) { buf = null; }
        if (!buf) return done('missing');
        const c = ctx;
        clearTimeout(idleTimer);
        const vol = Math.max(0, Math.min(100, Number(o.vol) || 0)) / 100;
        const pre = Math.max(0, Math.min(3000, Number(o.pre) || 0)) / 1000;
        const t0 = c.currentTime + 0.05;
        if (pre > 0 && o.pre_kind === 'hum') {
            const osc = c.createOscillator();
            osc.type = 'sine';
            osc.frequency.value = 60;
            const g = c.createGain();
            g.gain.setValueAtTime(0, t0);
            g.gain.linearRampToValueAtTime(0.004, t0 + 0.08);
            g.gain.setValueAtTime(0.004, t0 + Math.max(0.08, pre - 0.08));
            g.gain.linearRampToValueAtTime(0, t0 + pre);
            osc.connect(g).connect(c.destination);
            osc.start(t0);
            osc.stop(t0 + pre + 0.01);
        } else if (pre > 0) {
            const z = c.createBuffer(1, Math.max(1, Math.ceil(c.sampleRate * pre)), c.sampleRate);
            const s = c.createBufferSource();
            s.buffer = z;
            s.connect(c.destination);
            s.start(t0);
        }
        const gain = c.createGain();
        gain.gain.value = vol * vol;
        const src = c.createBufferSource();
        src.buffer = buf;
        src.connect(gain).connect(c.destination);
        src.start(t0 + pre);
        busyUntil = Math.max(busyUntil, t0 + pre + buf.duration);
        idleTimer = setTimeout(() => { if (ctx && ctx.state === 'running') ctx.suspend().catch(() => {}); },
                               (busyUntil - c.currentTime + 1.5) * 1000);
        return done('played');
    }

    function adopt(counts) { observe(counts, true); }
    function observe(counts, elsewhere) {
        if (!counts || typeof counts !== 'object') return;
        const c = Object.assign({}, counts);
        if (c.unread_pm !== undefined && c.unread_pm !== null) {
            const total = Math.max(0, Number(c.unread_pm) || 0);
            if (c.unread_pm_friend === undefined || c.unread_pm_friend === null) { c.unread_pm_other = total; delete c.unread_pm_friend; }
            else c.unread_pm_other = Math.max(0, total - Math.max(0, Number(c.unread_pm_friend) || 0));
        }
        if (c.unread_shout !== undefined && c.unread_shout !== null) {
            const total = Math.max(0, Number(c.unread_shout) || 0);
            if (c.unread_shout_friend === undefined || c.unread_shout_friend === null) { c.unread_shout_other = total; delete c.unread_shout_friend; }
            else c.unread_shout_other = Math.max(0, total - Math.max(0, Number(c.unread_shout_friend) || 0));
        }
        if (c.unread_comment !== undefined && c.unread_comment !== null) {
            const total = Math.max(0, Number(c.unread_comment) || 0);
            const named = Math.max(0, Number(c.unread_comment_mention) || 0);
            const answered = Math.max(0, Number(c.unread_comment_reply) || 0);
            if (c.unread_comment_reply === undefined || c.unread_comment_reply === null) delete c.unread_comment_reply;
            else c.unread_comment_reply = answered;
            c.unread_comment_other = Math.max(0, total - named - answered);
            c.unread_comment_mention = named;
            if (c.unread !== undefined && c.unread !== null) c.unread = Math.max(0, (Number(c.unread) || 0) - total);
        }
        Object.keys(KEYS).forEach((key) => {
            if (c[key] === undefined || c[key] === null) return;
            const n = Math.max(0, Number(c[key]) || 0);
            const prev = last[key];
            last[key] = n;
            if (elsewhere || prev === undefined || n <= prev) return;
            if (SHOUT_KEYS[key] && Date.now() < quietUntil) return;
            if (cfg && cfg.ev && cfg.ev[KEYS[key]]) play(KEYS[key]);
        });
    }

    function shoutKind(rows) {
        if (!Array.isArray(rows)) return null;
        let kind = null;
        for (const r of rows) {
            if (!r || r.own || r.system || r.blocked) continue;
            if (r.mentions_me) return 'mention';
            if (r.friend) kind = 'shout_friend';
            else if (kind === null) kind = 'shout';
        }
        return kind;
    }

    function onShoutRows(rows) {
        const kind = shoutKind(rows);
        if (!kind) return null;
        quietUntil = Date.now() + PATH_OVERLAP_MS;
        play(kind);
        return kind;
    }
    window.addEventListener('shout:new', (e) => { onShoutRows(e && e.detail ? e.detail.rows : null); });

    let unlocked = false;
    function onGesture() {
        if (unlocked || (!ctx && !cfg)) return;
        ensureRunning().then((ok) => {
            if (!ok) return;
            unlocked = true;
            showChip(false);
            const p = pending;
            pending = null;
            if (p && Date.now() - p.at < PENDING_MAX_MS) play(p.kind, p.opts);
            else if (ctx && ctx.state === 'running') ctx.suspend().catch(() => {});
        });
    }
    ['pointerdown', 'keydown'].forEach((ev) => document.addEventListener(ev, onGesture, { passive: true, capture: true }));

    if (cfg && AC) {
        const c = context();
        if (c && c.state === 'running') { unlocked = true; c.suspend().catch(() => {}); }
        else if (c) showChip(true);
    }

    function initPane() {
        const root = document.getElementById('account-sounds');
        const dataEl = document.getElementById('snd-data');
        if (!root || !dataEl) return;
        const t = window.t;
        let data = null;
        try { data = JSON.parse(dataEl.textContent || 'null'); } catch (e) { data = null; }
        if (!data || !data.library) return;
        const $ = (id) => document.getElementById(id);
        const on = $('snd-on'), vol = $('snd-vol'), volOut = $('snd-vol-out'), pre = $('snd-pre'), preKind = $('snd-pre-kind');
        const status = $('snd-status');
        let sayTimer = 0;
        const say = (msg, keep) => {
            if (!status) return;
            status.textContent = msg;
            clearTimeout(sayTimer);
            if (!keep) sayTimer = setTimeout(() => { if (status.textContent === String(msg)) status.textContent = ''; }, 3500);
        };
        const byId = {};
        data.library.forEach((s) => { byId[s.id] = s; });
        const opt = (value, text) => { const o = document.createElement('option'); o.value = value; o.textContent = text; return o; };
        const label = (s) => s.name + (s.ms ? ' · ' + t.dec(s.ms / 1000, 1) + ' s' : '');
        data.kinds.forEach((k) => {
            const sel = $('snd-ev-' + k);
            if (!sel) return;
            const defId = data.defaults[k] || '';
            sel.textContent = '';
            sel.appendChild(opt('default', t.key('js.sounds.site_default', { name: defId && byId[defId] ? byId[defId].name : t.key('js.sounds.none') })));
            sel.appendChild(opt('off', t.key('js.sounds.off')));
            data.library.forEach((s) => sel.appendChild(opt(s.id, label(s))));
            const v = data.prefs.ev ? data.prefs.ev[k] : null;
            sel.value = v === null || v === undefined ? 'default' : (v === '' ? 'off' : v);
            if (!sel.value) sel.value = 'default';
        });
        on.checked = !!data.prefs.on;
        vol.value = data.prefs.vol;
        volOut.textContent = data.prefs.vol + '%';
        pre.value = String(data.prefs.pre);
        if (!pre.value) pre.value = '1000';
        preKind.value = data.prefs.pre_kind;
        vol.addEventListener('input', () => { volOut.textContent = vol.value + '%'; });
        const current = () => {
            const ev = {};
            data.kinds.forEach((k) => { const v = $('snd-ev-' + k).value; ev[k] = v === 'default' ? null : (v === 'off' ? '' : v); });
            return { on: on.checked ? 1 : 0, vol: Number(vol.value), pre: Number(pre.value), pre_kind: preKind.value, ev };
        };
        root.querySelectorAll('.snd-test').forEach((btn) => btn.addEventListener('click', async () => {
            const k = btn.dataset.kind;
            const p = current();
            const choice = p.ev[k];
            const id = choice === null ? (data.defaults[k] || '') : choice;
            const s = id ? byId[id] : null;
            if (!s) { say(t.key('js.sounds.nothing_to_play')); return; }
            say(t.key('js.sounds.testing'), true);
            const r = await play(k, { url: s.url, vol: p.vol, pre: p.pre, pre_kind: p.pre_kind });
            say(t.key('js.sounds.test_' + r));
        }));
        $('snd-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = $('snd-save');
            btn.disabled = true;
            const r = await postJson('user_sound_prefs', { csrf_token: window.csrfToken(), prefs: current() });
            btn.disabled = false;
            if (!r || !r.success) { say(window.siteErrorText(r, 'js.sounds.save_failed')); return; }
            data.prefs = r.prefs;
            cfg = r.client || null;
            say(t.key('js.common.saved'));
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initPane);
    else initPane();
    if (badge && badge.dataset.counts) { try { adopt(JSON.parse(badge.dataset.counts)); } catch (e) { } }

    window.Sounds = {
        play, observe, adopt, shoutKind,
        wants: () => !!cfg,
        last, log,
    };
})();
