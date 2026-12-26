"""What a page loads: only what it uses, and nothing it misses.  python tests/run.py page_scripts      Needs Playwright with its Chromium."""
import json
import re

import _lib
from _lib import account, change, check, php, rows, settings, solve_captcha

_lib.guard()
_lib.keep_settings()
solve_captcha()
settings(users_enabled="1", default_language="en", pm_enabled="1", friends_enabled="1", directory_enabled="1", favourites_enabled="1", lists_enabled="1", profiles_enabled="1", comments_enabled="1",
         shout_enabled="1", shout_nav="1", shout_placement="both", sounds_enabled="1", tags_enabled="1", index_enabled="1", index_search_enabled="1", wl_allow_description="1", facts_source="desc_name", rep_enabled="1",
         torrent_reports_enabled="1", users_registration_enabled="1", whitelist_submit_mode="public", whitelist_public_enabled="1", tracker_stats_enabled="1", transparency_enabled="1")
site = _lib.site()
account("ps_ann")
ann = _lib.Browser(site).member("ps_ann")

said = json.loads(php("""require_once 'includes/icons.php'; $GLOBALS['__lang']['loaded'] = []; $a = langJsVersion('pl', ['js.app.']); $read = count($GLOBALS['__lang']['loaded']);
    $b = langJsVersion('pl', ['js.app.']); $c = langJsVersion('pl', ['js.pm.']); $s = iconSetupDefault(); $x = iconFaMap($s); $t = hrtime(true); for ($i = 0; $i < 200; $i++) $y = iconFaMap($s);
    echo json_encode([$a === $b, $a !== $c, $read, $x === $y, (hrtime(true) - $t) / 1e6]);"""))
check("the name of the scripts' dictionary is told without reading a language, the map of icons is made once", said[0] and said[1] and said[2] == 0 and said[3] and said[4] < 40, said)

first = _lib.window(ann)
if first is None:
    _lib.skip("the pages in a browser", "Playwright is not installed")
    _lib.finish()
first.close()


BUBBLE = """() => {
    const at = [...document.querySelectorAll('.main-nav a')].find((a) => a.getClientRects().length), tip = window.pubTip(at, 'Copied').tip;
    const a = at.getBoundingClientRect(), t = tip.getBoundingClientRect(), look = getComputedStyle(tip);
    const bubble = look.position === 'fixed' && look.pointerEvents === 'none' && look.backgroundColor !== 'rgba(0, 0, 0, 0)' && t.height > 0 && Math.min(Math.abs(t.top - a.bottom), Math.abs(a.top - t.bottom)) < 12;
    tip.remove();
    return bubble;
}"""


def walk(who, addresses):
    """Every address opened: what each loaded, and whatever went wrong."""
    seen = _lib.window(who)
    wrong, loaded, asked = [], {}, {}
    seen.bare = []
    now = [""]
    seen.on("console", lambda m: wrong.append((now[0], m.text[:160])) if m.type == "error" and "Failed to load resource" not in m.text else None)
    seen.on("response", lambda r: wrong.append((now[0], r.status, r.url[-70:])) if r.status >= 400 and r.url.startswith(site) and "tracker_stats" not in r.url else None)
    seen.on("request", lambda r: asked.setdefault(now[0], []).append(r.url) if "api.php" in r.url else None)
    for address in addresses:
        now[0] = address
        seen.goto(site + address)
        seen.wait_for_timeout(450)
        loaded[address] = seen.evaluate("[...document.scripts].filter(s => s.src).map(s => s.src.split('/assets/').pop().replace(/^js\\//, '').replace(/\\.js.*$/, ''))")
        asked.setdefault(address, [])
        if not seen.evaluate(BUBBLE):
            seen.bare.append(address)
    wrong += [(None, e) for e in seen.errors]
    return seen, wrong, loaded, asked


PAGES = ["?action=home", "?action=info", "?action=tos", "?action=report", "?action=status", "?action=transparency", "?action=stats", "?action=whitelist", "?action=search", "?action=shoutbox", "?action=emotes",
         "?action=tags", "?action=u&name=ps_ann", "?action=apidocs"]
guest = _lib.Browser(site)
guest.page("")
out, wrong, loaded, asked = walk(guest, PAGES + ["?action=login", "?action=register", "?action=reset", "?action=unsubscribe", "?action=verify", "?action=notme"])
check("a visitor meets no error on any page", wrong == [], wrong[:6])
check("“Copied” and every other tip is a bubble beside its button on each page, not a line under the footer", out.bare == [], out.bare)
HEAVY = {"captcha", "antispam", "emoji-picker", "favourites", "people", "shoutbox", "filters", "comments", "sounds", "user-images", "images-editor", "mentions"}
light = [n for n in loaded["?action=tos"] if n in HEAVY or n.startswith("app-") and n != "app-texts"]
check("the terms load nothing they do not use", light == [] and "app" in loaded["?action=tos"], loaded["?action=tos"])
PARTS = {"app-search": ["search"], "app-info": ["search", "u&name=ps_ann"], "app-stats": ["home", "stats"], "app-reports": ["report", "status"], "app-transparency": ["transparency"], "app-whitelist": ["whitelist"],
         "app-hashcheck": ["status", "whitelist"], "app-account": ["login", "register", "reset"], "app-editor": ["search", "u&name=ps_ann", "whitelist"], "lists": ["u&name=ps_ann"], "list-edit": [], "inbox": []}
where = {n: sorted(a[len("?action="):] for a, x in loaded.items() if n in x) for n in PARTS}
check("… and each part of the site's script comes with the pages it is for", where == {n: sorted(x) for n, x in PARTS.items()}, {n: x for n, x in where.items() if x != sorted(PARTS[n])})
check("a visitor who may not see the room does not load it", all("shoutbox" not in x for x in loaded.values()), [a for a, x in loaded.items() if "shoutbox" in x])
check("… and asks nothing a visitor is refused", not [u for u in sum(asked.values(), []) if "user_me" in u or "user_pulse" in u])
was = rows("SELECT permissions FROM user_groups WHERE slug = 'guest'")[0]["permissions"]
change("UPDATE user_groups SET permissions = ? WHERE slug = 'guest'", json.dumps({**json.loads(was or "{}"), "shout.view": 1}))
out.goto(site + "?action=info")
out.wait_for_timeout(300)
check("… also when they may read the room: the way there is a plain link", out.locator("#nav-shout-unread").count() == 1 and out.evaluate("typeof window.PulseTick") == "undefined")
change("UPDATE user_groups SET permissions = ? WHERE slug = 'guest'", was)
check("the search has its stars and filters, a form its CAPTCHA", {"favourites", "filters"} <= set(loaded["?action=search"]) and "captcha" in loaded["?action=report"] and "passwords" in loaded["?action=register"])

mine, wrong, loaded, asked = walk(ann, PAGES + ["?action=account", "?action=account#acc-messages", "?action=account#acc-people", "?action=account#acc-lists", "?action=account#acc-security"])
check("a member meets none either", wrong == [], wrong[:6])
check("the room comes where the room is", [a for a, x in loaded.items() if "shoutbox" in x] == ["?action=home", "?action=shoutbox", "?action=emotes"], [a for a, x in loaded.items() if "shoutbox" in x])
check("friends come with the account and the profiles, the inbox with the account alone", [a for a, x in loaded.items() if "people" in x and "account" not in a] == ["?action=u&name=ps_ann"] and {"account" in a for a, x in loaded.items() if "inbox" in x} == {True})
check("a page that has its numbers does not ask for them", not [a for a, x in asked.items() if "account" not in a and any("user_me" in u for u in x)])

change("INSERT INTO user_notifications (user_id, type, title, body, created_at) VALUES ((SELECT id FROM users WHERE username = 'ps_ann'), 'account', 'One', 'x', NOW())")
ann.page("?action=account")
ann.post("user_sound_prefs", {"prefs": {"on": 1, "ev": {"notification": "b:ding", "message": "b:ding"}}})
html = ann.page("?action=info")[1]
counts = re.search(r'data-counts="([^"]*)"', html)
told = json.loads(counts[1].replace("&quot;", '"')) if counts else {}
mine.goto(site + "?action=info")
mine.wait_for_timeout(300)
check("a page for somebody who hears sounds carries every number", told.get("unread") == 1 and "unread_pm_friend" in told and mine.evaluate("window.Sounds.last.unread") == 1, (told, mine.evaluate("window.Sounds && window.Sounds.last")))
pulse = ann.call("user_pulse")[1]
check("… the same the pulse says", {k: v for k, v in pulse.items() if k.startswith("unread")} == told, pulse)

settings(tracker_mode="whitelist")
mine.goto(site + "?action=whitelist")
mine.wait_for_timeout(300)
names = lambda: mine.evaluate("[...document.scripts].map(s => s.src).filter(s => /emoji-/.test(s)).map(s => s.split('/').pop().split('?')[0])")
before = names()
button = mine.locator(".rt-tool-emoji:visible").first
button.click()
mine.wait_for_function("document.querySelectorAll('.shout-picker:not([hidden]) button').length > 40")
mine.wait_for_timeout(500)
check("the picker is fetched when its button is pressed, and opens at that press", before == ["emoji-lazy.js"] and "emoji-picker.js" in names(), (before, names()))
stops = mine.evaluate("[...document.querySelectorAll('.shout-picker:not([hidden]) .shout-picker-tab')].map((b) => [b.dataset.g, b.tabIndex])")
check("its tabs are one stop of the Tab key, the ones that come later too", len(stops) > 5 and [t for t in stops if t[1] >= 0] == [t for t in stops if t[1] >= 0][:1] and len([t for t in stops if t[1] >= 0]) == 1, stops)
mine.locator(".shout-picker:not([hidden]) .shout-picker-cell").first.click()
check("… and puts the emoji into the text", mine.evaluate("document.getElementById('wl-desc').value.trim().length") > 0)

mine.goto(site + "?action=shoutbox")
mine.wait_for_function("!!(window.EmojiPicker && window.EmojiPicker.mount)")
left = mine.evaluate("""() => { for (let i = 0; i < 20; i++) { const box = document.createElement('div'); box.innerHTML = '<textarea id="gone' + i + '"></textarea><button type="button"></button>'; document.body.append(box);
    window.EmojiPicker.attach({ textarea: box.querySelector('textarea'), button: box.querySelector('button') }); box.remove(); } return Object.keys(window.EmojiPicker.attached()).length; }""")
check("twenty editors opened and closed leave one panel at most", left <= 1, left)

out.goto(site + "?action=register")
out.wait_for_timeout(300)
sent = []
out.on("request", lambda r: sent.append(json.loads(r.post_data or "{}")) if "user_register" in r.url else None)
out.evaluate("window.showCaptchaModal = async () => 'solved'")
for field, words in (("#reg-username", "ps_new"), ("#reg-email", "ps_new@example.org"), ("#reg-password", "Kwiat-Lampa-7!"), ("#reg-password2", "Kwiat-Lampa-7!")):
    out.fill(field, words)
out.evaluate("document.getElementById('reg-terms').checked = true; document.getElementById('reg-terms').dispatchEvent(new Event('change'))")
out.click("#register-submit")
out.wait_for_timeout(1500)
check("a new account is sent once, with the CAPTCHA already solved", len(sent) == 1 and sent[0].get("captcha_token") == "solved", [{k: v for k, v in s.items() if "pass" not in k} for s in sent])

out.goto(site + "?action=home")
dot = out.evaluate("""() => { const d = document.createElement('span'); d.className = 'pulse-dot'; document.getElementById('main-content').prepend(d); const s = getComputedStyle(d, '::after'); return [s.animationName, getComputedStyle(d).animationName]; }""")
full = _lib.window(guest)
full.emulate_media(reduced_motion="no-preference")
full.goto(site + "?action=tos")
full.wait_for_timeout(500)
wire = full.context.new_cdp_session(full)
wire.send("Performance.enable")
counted = lambda: {m["name"]: m["value"] for m in wire.send("Performance.getMetrics")["metrics"]}["RecalcStyleCount"]
full.evaluate("(() => { const d = document.createElement('span'); d.className = 'pulse-dot'; document.getElementById('main-content').prepend(d); })()")
full.wait_for_timeout(300)
start = counted()
full.wait_for_timeout(1000)
beats = counted() - start
check("the dot is moved by the graphics card, not by counting the page anew", dot == ["pulse-ring", "none"] and beats < 10, (dot, beats))
full.emulate_media(reduced_motion="reduce")
check("… and rests for whoever asked for less motion", full.evaluate("getComputedStyle(document.querySelector('.pulse-dot'), '::after').animationIterationCount") == "1")

panel = _lib.window(_lib.Browser(site).sign_in())
panel.goto(site + "?action=admin-whitelist")
panel.wait_for_function("!!(window.AdminCommon && AdminCommon.buildFileTree)")
tree = panel.evaluate("""() => { const files = []; for (let i = 0; i < 5000; i++) files.push({ path: 'Big/part ' + (i % 300) + '/file ' + i + '.bin', size: i * 1000 });
    const from = performance.now(); const box = AdminCommon.buildFileTree(files, { mark: 'file 1' }); document.body.append(box); const took = performance.now() - from; const n = box.querySelectorAll('*').length;
    const top = box.querySelector('details'); const again = () => box.querySelectorAll('*').length;
    return { took, n, open: top.open, words: top.querySelector('summary').textContent.trim(), more: [...box.querySelectorAll('button')].map(b => b.textContent) }; }""")
check("five thousand files are drawn as they are looked at", tree["n"] < 3000 and tree["took"] < 200 and "(5000)" in tree["words"], tree)
inside = panel.evaluate("""async () => { const box = [...document.querySelectorAll('.wl-tree')].pop(); const one = box.querySelectorAll('details')[3]; one.open = true; await new Promise(r => setTimeout(r, 60));
    const files = one.querySelectorAll('.wl-tree-file').length; const more = [...box.querySelectorAll('button')].pop(); const was = box.querySelectorAll('details').length; more.click();
    return [files, was, box.querySelectorAll('details').length, box.querySelectorAll('mark').length > 0, [...box.querySelectorAll('button')].length]; }""")
check("… a folder brings its files when it is opened, the rest comes on a press, what was searched for is marked", inside[0] in (16, 17) and inside[1] == 201 and inside[2] == 301 and inside[3] and inside[4] == 0, inside)
check("no script broke on the way", out.errors + mine.errors + panel.errors == [], (out.errors + mine.errors + panel.errors)[:4])
_lib.finish()
