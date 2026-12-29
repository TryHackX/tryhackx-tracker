(function () {
    'use strict';
    const $id = (x) => document.getElementById(x);
    const App = window.App;
    const { csrfToken } = App;

    const tellTorrent = (hash, what) => document.dispatchEvent(new CustomEvent('torrent:changed', { detail: { hash, ...what } }));

    function buildHist(hist, total) {
        const box = document.createElement('div');
        box.className = 'rep-hist';
        [5, 4, 3, 2, 1].forEach(s => {
            const n = Number(hist[s] || 0);
            const lab = document.createElement('span');
            lab.className = 'rep-hist-s';
            lab.append(String(s), ' ', Dom.glyph('bi-star-fill'));
            const bar = document.createElement('span');
            bar.className = 'rep-hist-bar';
            bar.title = t.key('js.app.hist_row', { n: t.num(n), s: s });
            const fill = document.createElement('span');
            fill.style.width = (total > 0 ? Math.round(n * 100 / total) : 0) + '%';
            bar.appendChild(fill);
            const cnt = document.createElement('span');
            cnt.className = 'rep-hist-n';
            cnt.textContent = t.num(n);
            box.append(lab, bar, cnt);
        });
        return box;
    }

    function rateOpenButton(r, json, hash) {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-secondary btn-small rep-open';
        b.append(Dom.glyph('bi-star'), ' ', t.key('js.app.rate_open'));
        b.addEventListener('click', () => {
            const dlg = document.createElement('dialog');
            dlg.className = 'rep-dialog';
            dlg.setAttribute('aria-label', t.key('js.app.rate_open'));
            const head = document.createElement('div');
            head.className = 'rep-dialog-head';
            head.textContent = t.key('js.app.rate_open');
            const close = document.createElement('button');
            close.type = 'button';
            close.className = 'btn btn-secondary btn-small';
            close.textContent = t.key('js.common.close');
            close.addEventListener('click', () => dlg.close());
            dlg.append(head, buildStars(r, json, hash), close);
            const rated = (e) => { if (e.detail.hash === hash) dlg.close(); };
            document.addEventListener('rating:changed', rated);
            const done = window.SiteWindows.open(() => dlg.close());
            dlg.addEventListener('close', () => {
                document.removeEventListener('rating:changed', rated);
                dlg.remove();
                done();
                const again = $id('info-overlay').querySelector('.rep-open');
                if (again && document.activeElement === document.body) again.focus();
            });
            document.body.appendChild(dlg);
            dlg.showModal();
        });
        return b;
    }

    const halfStars = (v) => t.dec(v, v % 1 ? 1 : 0);

    function buildStars(r, json, hash) {
        const wrap = document.createElement('div');
        wrap.className = 'stars-wrap';

        const row = document.createElement('div');
        row.className = 'stars' + (json.can_vote ? ' stars-live' : '');
        row.setAttribute('role', json.can_vote ? 'group' : 'img');
        if (json.can_vote) row.setAttribute('aria-label', t.key('js.app.rate_open'));

        const shown = r.stars === null ? 0 : r.stars;
        const mine = json.my_vote > 0 ? json.my_vote / 2 : 0;

        const paint = (value) => {
            [...row.querySelectorAll('.star')].forEach((st, i) => {
                const full = value >= i + 1;
                const half = !full && value >= i + 0.5;
                st.classList.toggle('star-full', full);
                st.classList.toggle('star-half', half);
            });
        };

        for (let i = 0; i < 5; i++) {
            const st = document.createElement('span');
            st.className = 'star';
            st.setAttribute('aria-hidden', 'true');
            const back = document.createElement('span');
            back.className = 'star-layer star-back';
            back.appendChild(Dom.glyph('bi-star-fill'));
            const front = document.createElement('span');
            front.className = 'star-layer star-front';
            front.appendChild(Dom.glyph('bi-star-fill'));
            st.append(back, front);
            if (json.can_vote) {
                [0.5, 1].forEach(part => {
                    const hit = document.createElement('button');
                    hit.type = 'button';
                    hit.className = 'star-hit star-hit-' + (part === 0.5 ? 'l' : 'r');
                    const value = i + part;
                    const words = value === 1 ? t.key('js.app.stars_one') : t.key('js.app.stars_many', {n: halfStars(value)});
                    const pressed = value === mine;
                    hit.title = pressed ? t.key('js.app.stars_mine_title', {stars: words}) : words;
                    hit.setAttribute('aria-label', t.key('js.app.rate_aria', {n: halfStars(value)}));
                    hit.setAttribute('aria-pressed', pressed ? 'true' : 'false');
                    if (pressed) hit.classList.add('star-hit-mine');
                    hit.tabIndex = -1;
                    hit.addEventListener('mouseenter', () => paint(value));
                    hit.addEventListener('focus', () => { if (hit.matches(':focus-visible')) paint(value); });
                    hit.addEventListener('click', () => castVote(hash, Math.round(value * 2), wrap, pressed));
                    st.appendChild(hit);
                });
            }
            row.appendChild(st);
        }
        row.addEventListener('mouseleave', () => paint(mine || shown));
        const hits = [...row.querySelectorAll('.star-hit')];
        if (hits.length) hits[Math.max(0, mine * 2 - 1)].tabIndex = 0;
        row.addEventListener('focusout', (e) => { if (!row.contains(e.relatedTarget)) paint(mine || shown); });
        row.addEventListener('keydown', (e) => {
            const step = { ArrowRight: 1, ArrowUp: 1, ArrowLeft: -1, ArrowDown: -1, Home: -10, End: 10 }[e.key], i = hits.indexOf(document.activeElement);
            if (!step || i < 0) return;
            e.preventDefault();
            const to = hits[Math.min(hits.length - 1, Math.max(0, i + step))];
            hits.forEach((h) => { h.tabIndex = h === to ? 0 : -1; });
            to.focus();
        });
        paint(mine || shown);
        wrap.appendChild(row);

        const label = document.createElement('div');
        label.className = 'rep-label';
        if (r.stars === null) {
            label.classList.add('text-muted');
            label.textContent = r.total === 0
                ? t.key('js.app.no_ratings')
                : t.key('js.app.stars_needed', {n: r.total, min: r.min_votes});
        } else {
            label.replaceChildren(t.child(t.dec(r.stars, 1)), ' / 5 · ',
                r.total === 1 ? t.key('js.app.ratings_one') : t.key('js.app.ratings_many', {n: r.total}),
                ...(mine ? [' · ', t.key('js.app.stars_yours', {n: halfStars(mine)})] : []));
        }
        wrap.appendChild(label);
        row.title = r.stars === null
            ? t.key('js.app.stars_so_far', {n: r.total, min: r.min_votes})
            : (r.total === 1 ? t.key('js.app.rep_stars_title_one', {stars: t.dec(r.stars, 1)}) : t.key('js.app.rep_stars_title_many', {stars: t.dec(r.stars, 1), n: r.total}));
        return wrap;
    }

    async function castVote(hash, value, holder, pressed) {
        if (holder.dataset.voting === '1') return;
        holder.dataset.voting = '1';
        const buttons = [...holder.querySelectorAll('button')];
        const at = buttons.indexOf(document.activeElement);
        buttons.forEach(b => { b.disabled = true; });
        const body = pressed ? { hash, op: 'remove', csrf_token: csrfToken(holder) }
                             : { hash, vote: value, csrf_token: csrfToken(holder) };
        const whyLine = () => {
            let why = holder.querySelector('.rep-why');
            if (!why) {
                why = document.createElement('div');
                why.className = 'rep-label rep-why text-muted';
                holder.appendChild(why);
            }
            return why;
        };
        const doPost = (extra) => postJson('rate_hash', Object.assign({}, body, extra || {}));
        const r = await window.Antispam.send(doPost, { action: 'rate_hash' });
        const release = () => { delete holder.dataset.voting; buttons.forEach(b => { b.disabled = false; }); };
        const wait = window.Antispam.waitSeconds(r);
        if (wait > 0) {
            const why = whyLine();
            const until = Date.now() + wait * 1000;
            const tick = () => {
                const left = Math.ceil((until - Date.now()) / 1000);
                if (left <= 0 || !holder.isConnected) { clearInterval(timer); release(); if (why.isConnected) why.textContent = ''; return; }
                why.textContent = window.Antispam.sentence(r, left) || r.message || '';
            };
            const timer = setInterval(tick, 500);
            tick();
            return;
        }
        if (!r || !r.success) {
            release();
            whyLine().textContent = siteErrorText(r, 'js.app.vote_failed');
            return;
        }
        const old = App.openHash() === hash ? $id('info-overlay').querySelector('.rep-block') : null;
        if (old) {
            const fresh = ratingBlock(r, hash);
            old.replaceWith(fresh);
            const again = at === -1 ? null : fresh.querySelectorAll('.star-hit, .rep-btn')[at];
            if (again && (document.activeElement === document.body || !document.activeElement)) again.focus();
        }
        document.dispatchEvent(new CustomEvent('rating:changed',
            { detail: { hash, vote: Number(r.my_vote) || 0, removed: !!pressed } }));
        tellTorrent(hash, { rating: r.rating });
    }

    function ratingBlock(json, hash) {
        const rep = document.createElement('div');
        rep.className = 'rep-block info-section';
        const r = json.rating;

        if (r.mode === 'stars') {
            rep.appendChild(buildStars(r, json, hash));
            if (json.can_vote && window.matchMedia && window.matchMedia('(max-width: 576px)').matches) rep.appendChild(rateOpenButton(r, json, hash));
            if (json.rating_hist && r.total > 0) rep.appendChild(buildHist(json.rating_hist, r.total));
        } else if (r.percent !== null) {
            const bar = document.createElement('div');
            bar.className = 'rep-bar';
            bar.setAttribute('role', 'img');
            bar.setAttribute('aria-label', t.key('js.app.rating_aria', {percent: r.percent, total: r.total}));
            const up = document.createElement('span');
            up.className = 'rep-bar-up';
            up.style.width = r.percent + '%';
            bar.appendChild(up);
            rep.appendChild(bar);
            const label = document.createElement('div');
            label.className = 'rep-label';
            label.textContent = t.key('js.app.rating_label', {percent: r.percent, up: r.up, down: r.down});
            rep.appendChild(label);
        } else {
            const label = document.createElement('div');
            label.className = 'rep-label text-muted';
            label.textContent = r.total === 0
                ? t.key('js.app.no_ratings')
                : t.key('js.app.ratings_needed', {total: r.total, min: r.min_votes});
            rep.appendChild(label);
        }

        if (json.can_vote && r.mode !== 'stars') {
            const acts = document.createElement('div');
            acts.className = 'rep-acts';
            const mk = (dir, icon, label, title) => {
                const mine = json.my_vote === dir;
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-secondary btn-small rep-btn rep-btn-' + (dir > 0 ? 'up' : 'down') + (mine ? ' rep-mine' : '');
                b.setAttribute('aria-pressed', mine ? 'true' : 'false');
                b.append(Dom.glyph(mine ? icon + '-fill' : icon), ' ', label);
                b.title = mine ? t.key('js.app.vote_mine_title') : title;
                b.addEventListener('click', () => castVote(hash, dir, rep, mine));
                return b;
            };
            acts.appendChild(mk(1, 'bi-hand-thumbs-up', t.key('js.app.vote_good'), t.key('js.app.vote_good_title')));
            acts.appendChild(mk(-1, 'bi-hand-thumbs-down', t.key('js.app.vote_bad'), t.key('js.app.vote_bad_title')));
            rep.appendChild(acts);
        } else if (!json.can_vote && json.vote_refusal) {
            const why = document.createElement('div');
            why.className = 'rep-label text-muted';
            why.textContent = t.find(json.vote_refusal, 'api.rep.');
            rep.appendChild(why);
        }
        if (json.rated_at && r.total > 0) {
            const ratedAt = document.createElement('div');
            ratedAt.className = 'rep-label text-muted rep-at';
            ratedAt.textContent = t.key('js.app.rated_at', { date: json.rated_at });
            rep.appendChild(ratedAt);
        }
        return rep;
    }

    Object.assign(App, { tellTorrent, ratingBlock });
})();
