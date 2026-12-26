"""Formatted text looks the same wherever it stands, and no picture in it makes a page wider than the screen: a message, a profile, a page of the owner's, a report in the panel.  python tests/run.py formatted_text
The looks need Playwright (pip install playwright, playwright install chromium); without it that part is skipped."""
import re
import urllib.error

import _lib
from _lib import change, check, finish, settings, skip, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, profiles_enabled=1, pm_enabled=1, friends_enabled=1, lists_enabled=1, profile_bio_enabled=1, images_in_bio=2, images_in_pm=4, antispam_enabled=0, desc_allow_bbcode=1, rate_limit_user_login=1000, images_per_day=0, default_language="en", shout_enabled=0, wl_allow_description=1)
BASE = _lib.site()
settings(site_url=BASE)
RIGHTS = ["index.view", "index.browse", "favourites.view_others", "profile.bio", "pm.send", "friends.use", "images.upload", "content.images", "lists.use"]
ann, bob = _lib.account("ft_ann", RIGHTS), _lib.account("ft_bob", RIGHTS)
_lib.account("ft_mod", ["index.browse", "panel.access", "panel.messages.view"])
as_ann, as_bob, as_mod, owner = _lib.Browser(BASE).member("ft_ann"), _lib.Browser(BASE).member("ft_bob"), _lib.Browser(BASE).member("ft_mod"), _lib.Browser(BASE).sign_in()
change("INSERT INTO user_friends (user_id, friend_id, status) VALUES (?, ?, 'accepted')", ann, bob)
wide = as_ann.upload("images&place=pm", _lib.png(5, 1200))[1]["image"]
private = as_ann.upload("images&place=pm", _lib.png(6, 300))[1]["image"]
TEXT = "[quote=Anna]A line of a quote.[/quote]\n[center]In the middle[/center]\n[table][tr][th]Name[/th][/tr][tr][td]Film[/td][/tr][/table]\n[code]apt install[/code]\n[img]%s[/img]"
code, answer = as_ann.post("user_messages", {"op": "send", "to": "ft_bob", "body": TEXT % wide["url"], "format": "bbcode"})
check("a message with a picture goes", code == 200, (code, answer))
as_ann.post("user_messages", {"op": "send", "to": "ft_bob", "body": "Not for anybody else [img]%s[/img]" % private["url"], "format": "bbcode"})
first, second = [r["id"] for r in _lib.rows("SELECT id FROM user_messages WHERE sender_id = ? ORDER BY id", ann)]
thread = value("SELECT thread_id FROM user_messages WHERE id = ?", first)
change("INSERT INTO message_reports (message_id, thread_id, reporter_id, reported_user_id, reason, snapshot, snapshot_format) VALUES (?, ?, ?, ?, ?, ?, 'bbcode')", first, thread, bob, ann, "x" * 300, TEXT % wide["url"])
change("UPDATE users SET bio = ?, bio_updated_at = NOW() WHERE id = ?", "Me [img]%s[/img] and that is all." % wide["url"], ann)
for lang in ("en", "pl"):
    change("INSERT INTO page_content (page, lang, body, format, enabled) VALUES ('tos', ?, ?, 'bbcode', 1)", lang, TEXT % wide["url"])
_lib.php("foreach (['usermedia', 'images', 'imagerefs', 'imageplaces', 'content', 'people', 'reports', 'comments', 'richtext', 'facts', 'thumbs', 'tags'] as $f) require_once 'includes/' . $f . '.php'; imagesRefsEnsure($db, getSettings($db, true));")


def sees(browser, image):
    number, w, h, kind = re.search(r"i/(\d+)-(\d+)x(\d+)\.(\w+)$", image["url"]).groups()
    try:
        with browser.opener.open("%sapi.php?endpoint=image&id=%s&w=%s&h=%s&ext=%s" % (BASE, number, w, h, kind), timeout=30) as answer:
            return answer.status
    except urllib.error.HTTPError as refused:
        return refused.code


check("who may see reported messages opens the picture of a reported one, and no other private picture", (sees(as_mod, wide), sees(as_mod, private), sees(as_bob, private)) == (200, 404, 200), (sees(as_mod, wide), sees(as_mod, private), sees(as_bob, private)))

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    skip("the looks", "no Playwright here")
    finish()
until = lambda page, test: any(test() or page.wait_for_timeout(50) for _ in range(200))
LOOK = """root => { const one = (s, p) => { const e = root.querySelector(s); return e ? getComputedStyle(e)[p] : null; };
    const pic = root.querySelector('img'), box = root.getBoundingClientRect(), r = pic.getBoundingClientRect();
    return { quote: one('.rt-quote', 'borderLeftWidth'), cell: one('.rt-table td', 'borderTopWidth'), middle: one('.rt-center', 'textAlign'), code: one('.rt-code', 'borderTopWidth'), inside: r.right <= box.right + 1, drawn: r.width > 0,
             page: document.documentElement.scrollWidth - innerWidth }; }"""
RIGHT = {"quote": "3px", "cell": "1px", "middle": "center", "code": "1px", "inside": True, "drawn": True, "page": 0}
with sync_playwright() as play:
    try:
        browser = play.chromium.launch()
    except Exception:
        skip("the looks", "Chromium of Playwright's is not here")
        finish()

    def at(who, address, width):
        seen = browser.new_context(viewport={"width": width, "height": 900}, reduced_motion="reduce")
        if who:
            seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in who.cookies()])
        page = seen.new_page()
        page.set_default_timeout(15000)
        page.route(re.compile(r"/i/\d+-\d+x\d+\.\w+"), lambda r: r.continue_(url="%sapi.php?endpoint=image&id=%s&w=%s&h=%s&ext=%s" % ((BASE,) + re.search(r"/i/(\d+)-(\d+)x(\d+)\.(\w+)", r.request.url).groups())))
        page.goto(BASE + address)
        return page

    looks = {}
    for width in (1300, 390):
        p = at(as_bob, "?action=account#messages:ft_ann", width)
        p.wait_for_selector(".pm-body .rt-quote")
        until(p, lambda: p.evaluate("[...document.querySelectorAll('.pm-body img')].every(i => i.complete && i.naturalWidth)"))
        looks["message", width] = p.eval_on_selector(".pm-body:has(.rt-quote)", LOOK)
        looks["conversation", width] = p.evaluate("(() => { const m = document.querySelector('.pm-msgs'); return m.scrollWidth - m.clientWidth; })()")
        if width == 390:
            p.click(".pm-body:has(.rt-quote) img")
            until(p, lambda: p.is_visible(".shout-lightbox"))
            check("a press on a picture in a message opens the big view", p.is_visible(".shout-lightbox"))
        p = at(None, "?action=tos", width)
        looks["page", width] = p.eval_on_selector(".rt-page", LOOK)
        p = at(as_bob, "?action=u&name=ft_ann", width)
        until(p, lambda: p.evaluate("(i => !!i && i.complete)(document.querySelector('.profile-bio-text img'))"))
        looks["profile", width] = p.evaluate("(() => { const i = document.querySelector('.profile-bio-text img').getBoundingClientRect(); return [i.width > 0, i.right <= innerWidth, i.height <= 321, document.documentElement.scrollWidth - innerWidth]; })()")
        p = at(owner, "?action=admin", width)
        p.click("[data-source='messages'], [data-tab='messages'], #tab-messages")
        p.wait_for_selector(".msgrep-reported .rt-quote")
        until(p, lambda: p.evaluate("(i => !!i && i.complete)(document.querySelector('.msgrep-reported img'))"))
        looks["report", width] = p.eval_on_selector(".msgrep-reported .msgrep-body", LOOK)
        when = p.inner_text(".msgrep-reported .msgrep-when")
    for place in ("message", "page", "report"):
        got = [looks[place, w] for w in (1300, 390)]
        check("%s: a quote, a table, code and the middle are there, and the picture stays inside" % place, got == [RIGHT, RIGHT], got)
    check("a conversation is not wider than its window", looks["conversation", 1300] == looks["conversation", 390] == 0, looks)
    check("a picture in a profile's description stays inside too", looks["profile", 1300] == looks["profile", 390] == [True, True, True, 0], (looks["profile", 1300], looks["profile", 390]))
    check("a reported message says when it was written, not how many seconds after 1970", re.fullmatch(r"\d{4}-\d{2}-\d{2} \d{2}:\d{2}", when), when)

    p = at(None, "?action=report", 1300)
    colours = p.evaluate("""() => { const g = [...document.querySelectorAll('.form-group')].find(x => x.querySelector(':scope > textarea')), f = g.querySelector('textarea'); g.classList.add('has-error');
        f.style.transition = 'none'; const s = getComputedStyle(f), e = getComputedStyle(document.documentElement).getPropertyValue('--error').trim();
        const probe = document.createElement('i'); probe.style.color = e; document.body.append(probe); return [s.outlineColor === getComputedStyle(probe).color, s.borderTopColor]; }""")
    check("a big field with an error has one even red frame", colours == [True, "rgba(0, 0, 0, 0)"], colours)
    lines = p.evaluate("""() => ['', 'list-add-bad', 'list-add-ok'].map(c => { const i = document.createElement('input'); i.type = 'text'; i.className = 'profile-search ' + c; i.style.transition = 'none'; document.querySelector('main').append(i); return getComputedStyle(i).borderTopColor; })""")
    check("the box that adds to a list has a colour of its own for a bad and for a good one", len(set(lines)) == 3, lines)
    p = at(owner, "?action=admin-moderation#descriptions", 1300)
    frames = p.evaluate("['rq-search', 'rq-author'].map(i => { const s = getComputedStyle(document.getElementById(i)); return [s.borderTopWidth, s.paddingLeft, s.fontSize]; })")
    check("the author's box among the filters looks like the one beside it", frames[0] == frames[1] and frames[0][0] != "0px", frames)
    hidden = p.evaluate("""() => { const out = {}; for (const c of ['tn-progress', 'wl-bulk', 'wl-chips', 'wl-warnings', 'wl-tree-file', 'wl-bulkbar', 'tl-custom', 'settings-where', 'wl-badge', 'arf-tools', 'tags-bulk', 'idx-run', 'ic-btn', 'btn']) {
        const e = document.createElement('div'); e.className = c + ' d-hidden'; document.body.append(e); const h = getComputedStyle(e).display; e.className = c; out[c] = [h, getComputedStyle(e).display !== 'none']; e.remove(); } return out; }""")
    check("what is marked hidden is hidden, whatever its class says, and shown without the mark", all(v == ["none", True] for v in hidden.values()), hidden)
finish()
