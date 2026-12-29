"""The public pages without a mouse: every field and window has a name, a window keeps the keyboard and gives it back, rows of tabs listen to the arrows, and nothing that is drawn again throws
the reader to the top of the page.  python tests/run.py keyboard_pages"""
import re
import time

import _lib
from _lib import account, change, check, rows, settings, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, tracker_mode="blacklist", fav_enabled=1, fav_public_enabled=1, lists_enabled=1, lists_public_enabled=1, profiles_enabled=1, profile_votes_enabled=1, pm_enabled=1, pm_who="all",
         friends_enabled=1, directory_enabled=1, rep_enabled=1, rep_mode="stars", rep_min_votes=1, comments_enabled=1, comments_replies_enabled=1, comments_delete_own_minutes=60, shout_enabled=1, shout_placement="page", shout_delete_own_minutes=60,
         wl_allow_description=1, wl_content_review=0, rt_foreign_images="show", desc_allow_bbcode=1, content_reports_enabled=1, report_shouts_enabled=1, rate_limit_index_search=0, rate_limit_user_login=1000, rate_limit=1000, antispam_enabled=0, default_language="en",
         users_registration="open", captcha_provider="recaptcha", recaptcha_enabled=1, recaptcha_site_key="site", recaptcha_secret="secret", users_terms_text="Be kind.", tracker_stats_enabled=1, stats_timeline_enabled=1,
         stats_timeline_public=1, stats_timeline_custom=1, transparency_enabled=1, transparency_per_page=10)
BASE = _lib.site()
settings(site_url=BASE)
H = ["c3" * 19 + "%02x" % n for n in range(3)]
for n, h in enumerate(H):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders, last_leechers) VALUES (?, ?, 'done', NOW(), ?, 1)", h, "Torrent %d" % n, 90 - n)
RIGHTS = ["index.view", "index.browse", "index.search", "index.magnet", "index.files", "favourites.use", "favourites.public", "favourites.view_others", "lists.use", "lists.public", "pm.send", "pm.report", "friends.use", "directory.view", "rating.vote", "content.view",
          "comment.view", "comment.post", "comment.delete_own", "shout.view", "shout.post", "shout.delete_own", "stats.view", "stats.timeline", "content.report"]
at = int(time.time()) // 60 * 60
for n in range(120):
    change("INSERT IGNORE INTO stats_samples (ts, seeds, leechers, peers, torrents) VALUES (?, ?, ?, ?, ?)", at - 60 * n, 1000 + n, 500 + n, 1500 + 2 * n, 300 + n)
who, other = account("kb_ann", RIGHTS), account("kb_bob", RIGHTS)
ann, bob = _lib.Browser(BASE).member("kb_ann"), _lib.Browser(BASE).member("kb_bob")
me = _lib.window(ann, 1300)
if me is None:
    _lib.stop(77, "SKIP no Playwright here")
WIDGET = """window.grecaptcha = { render(box, o) { const f = document.createElement('iframe'); f.srcdoc = '<button>I am human</button>'; f.title = 'reCAPTCHA'; box.append(f); return 0; }, reset() {}, getResponse() { return ''; } };
    window.onCaptchaApiLoad && window.onCaptchaApiLoad();"""
now = lambda p=None: (p or me).evaluate("(() => { const a = document.activeElement; return a.id || a.className || a.tagName; })()")
within = lambda sel, p=None: (p or me).evaluate("(s) => !!document.activeElement.closest(s)", sel)
press = lambda *keys: [me.keyboard.press(k) for k in keys]


def go(address, p=None):
    p = p or me
    p.goto("about:blank")
    p.goto(BASE + address)
    p.wait_for_load_state("networkidle")


NAMELESS = """() => { const said = (id) => (id || '').split(/\\s+/).some((i) => { const n = document.getElementById(i); return n && n.textContent.trim(); });
    const named = (n) => !!(n.getAttribute('aria-label') || said(n.getAttribute('aria-labelledby')) || (n.labels && [...n.labels].some((l) => l.textContent.trim())) || n.title);
    return [...document.querySelectorAll('input:not([type=hidden], [type=file][hidden]), select, textarea, [role=dialog], [role=tablist], [role=slider], [role=log], dialog, button, a[href]')]
        .filter((n) => (n.getClientRects().length || n.matches('input, select, textarea')) && !named(n) && !(n.matches('button, a') && (n.textContent.trim() || n.querySelector('img[alt]:not([alt=""])')))).map((n) => n.outerHTML.slice(0, 120)); }"""
guest = _lib.window(_lib.Browser(BASE), 1300)
guest.route("https://www.google.com/**", lambda r: r.fulfill(content_type="text/javascript", body=WIDGET))
bare, titles = {}, {}
for page, addresses in ((guest, ["?action=home", "?action=report", "?action=status", "?action=register", "?action=login", "?action=reset", "?action=stats", "?action=transparency", "?action=tags"]),
                        (me, ["?action=search", "?action=account", "?action=u&name=kb_ann", "?action=u&name=kb_bob", "?action=shoutbox", "?action=emotes"])):
    for address in addresses:
        go(address, page)
        left = page.evaluate(NAMELESS)
        if left:
            bare[address] = left
        titles[address] = (page.title().split(" — ")[0], page.locator("h1").all_inner_texts())
check("every field, window, button and link of the public pages has a name", bare == {}, bare)
check("a profile is called by the name of its person, one that is not there by nobody's", titles["?action=u&name=kb_bob"] == ("kb_bob, profile", ["kb_bob"]) and titles["?action=u&name=kb_ann"][0] == "kb_ann, profile", titles)
go("?action=u&name=kb_nobody")
nobody = (me.title(), me.inner_text("main"))
change("UPDATE users SET status = 'suspended' WHERE id = ?", other)
go("?action=u&name=kb_bob")
check("… a suspended one as one that is not there", (me.title(), me.inner_text("main")) == nobody and "kb_bob" not in me.title(), nobody)
change("UPDATE users SET status = 'active' WHERE id = ?", other)

go("?action=register", guest)
for field, text in (("reg-username", "kb_new"), ("reg-password", "Long-River-7431"), ("reg-password2", "Long-River-7431"), ("reg-email", "kb_new@example.org")):
    if guest.locator("#" + field).count():
        guest.fill("#" + field, text)
guest.focus("#register-form [type=submit]")
guest.keyboard.press("Enter")
guest.wait_for_timeout(300)
terms = guest.evaluate("[document.activeElement.id, document.activeElement.getAttribute('aria-invalid'), document.activeElement.getAttribute('aria-describedby')]")
check("the consent that is missing is where the reader is led, and says so", terms[0] == "reg-terms" and terms[1] == "true" and "reg-terms-error" in (terms[2] or ""), terms)
guest.focus("#register-form .form-group a")
guest.keyboard.press("Enter")
guest.wait_for_selector("#terms-overlay:not([hidden])")
inside = []
for _ in range(4):
    guest.keyboard.press("Tab")
    inside.append(within("#terms-overlay", guest))
guest.keyboard.press("Escape")
check("the rules keep the keyboard while they are open, and Esc gives it back to their link", all(inside) and guest.locator("#terms-overlay").is_hidden() and within("#register-form .form-group a", guest), (inside, now(guest)))
guest.focus("#reg-terms")
guest.keyboard.press("Space")
guest.focus("#register-form [type=submit]")
guest.keyboard.press("Enter")
guest.wait_for_selector("#captcha-overlay.show iframe")
guest.wait_for_timeout(200)
box = guest.evaluate("(() => { const d = document.querySelector('#captcha-overlay [role=dialog]'); return [!!d, d && document.getElementById(d.getAttribute('aria-labelledby')).textContent.trim(), !!document.activeElement.closest('#captcha-overlay')]; })()")
inside = []
for _ in range(6):
    guest.keyboard.press("Tab")
    inside.append(within("#captcha-overlay", guest))
check("the CAPTCHA's box is a window with a name, takes the keyboard and keeps it", box[0] and box[1] and box[2] and all(inside), (box, inside))
guest.keyboard.press("Shift+Tab")
guest.focus("#captcha-cancel")
guest.keyboard.press("Escape")
guest.wait_for_selector("#captcha-overlay.show", state="hidden")
guest.wait_for_function("document.activeElement && document.activeElement.id === 'register-submit'")
check("… and gives it back to the button of the form", now(guest) == "register-submit")

go("?action=account")
me.focus("#acc-tab-overview")
state = lambda bar: me.evaluate("(s) => [...document.querySelectorAll(s + ' [role=tab]')].map((b) => [b.dataset.pane || b.dataset.view, b.getAttribute('aria-selected'), b.tabIndex]).filter((x) => x[1] === 'true' || x[2] === 0)", bar)
press("ArrowRight")
one = (now(), state("#acc-tabs"), me.locator("#acc-pane-notifications").is_visible())
press("End")
last = now()
press("ArrowRight")
check("the arrows walk the account's tabs and open them, Tab stops once", one == ("acc-tab-notifications", [["notifications", "true", 0]], True) and last != "acc-tab-overview" and now() == "acc-tab-overview" and me.locator("#acc-pane-overview").is_visible(), (one, last, now()))
go("?action=account#people")
me.focus("#pe-tab-friends")
press("ArrowRight")
me.wait_for_timeout(300)
check("… and those of one's people", now() == "pe-tab-incoming" and state("#pe-tabs") == [["incoming", "true", 0]] and me.get_attribute("#pe-list", "aria-labelledby") == "pe-tab-incoming")

for n in range(30):
    change("INSERT INTO user_notifications (user_id, type, title, body, created_at) VALUES (?, 'info', ?, '', NOW() - INTERVAL ? MINUTE)", who, "Notice %02d" % n, n)
go("?action=account#notifications")
me.wait_for_selector(".acc-notif-mark")
stand = lambda: me.evaluate("(() => { const n = document.activeElement.closest('.acc-notif'); return n && document.activeElement.matches('.acc-notif-mark') ? n.querySelector('strong').textContent : ''; })()")
marks = me.evaluate("[...document.querySelectorAll('.acc-notif')].slice(0, 3).map((n) => n.querySelector('strong').textContent)")
me.focus(".acc-notif-mark")
walked = []
for n in (1, 2):
    press("Enter")
    any(stand() == marks[n] or me.wait_for_timeout(50) for _ in range(100))
    walked.append(stand())
me.locator("#acc-notif-pagination button").last.focus()
press("Enter")
me.wait_for_function("document.querySelector('#acc-notif-pagination').textContent.includes('2 ')")
me.wait_for_timeout(200)
check("“Mark as read” goes on from notice to notice, and the pager keeps the keyboard", walked == marks[1:3] and within("#acc-notif-pagination"), (walked, now()))
for n in range(25):
    change("INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash, ip, checked) VALUES ('x', 'R', ?, 'x@example.org', 'T', '', ?, '203.0.113.9', 1)", "Firm %02d" % n, "%040x" % (77 + n))
go("?action=transparency", guest)
if guest.locator("#trans-pagination button").count():
    guest.locator("#trans-pagination button").last.focus()
    for n in (2, 3):
        guest.keyboard.press("Enter")
        guest.wait_for_function("(n) => document.querySelector('#trans-pagination').textContent.includes(n + ' / 3') || document.querySelector('#trans-pagination').textContent.includes(n + ' of 3')", arg=n)
        guest.wait_for_timeout(100)
    check("the pager of the transparency page is pressed page after page", within("#trans-pagination", guest), now(guest))
    check("… and its rows go on counting from page to page", guest.inner_text("#trans-body tr td") == "21", guest.inner_text("#trans-body")[:200])
else:
    check("the transparency page has pages", False, guest.inner_text("main")[:300])

go("?action=search&hash=" + H[0])
me.wait_for_selector("#info-body .info-strip")
me.wait_for_selector(".stars-live .star-hit")
stops = me.evaluate("[...document.querySelectorAll('.stars-live .star-hit')].filter((b) => b.tabIndex === 0).length")
me.focus(".stars-live .star-hit[tabindex='0']")
press("ArrowRight", "ArrowRight")
third = me.evaluate("[...document.querySelectorAll('.stars-live .star-hit')].indexOf(document.activeElement)")
lit = lambda: me.evaluate("[...document.querySelectorAll('.stars-live .star')].map((n) => n.className)")
painted = lit()
press("Tab")
left = lit()
check("the stars are one stop, the arrows go by a half, and nothing stays painted for nobody's rating", stops == 1 and third == 2 and painted != left and not within(".stars-live"), (stops, third, painted, left))
me.locator("#info-comments").scroll_into_view_if_needed()
if me.locator("#info-comments:not([open])").count():
    me.click("#info-comments summary")
me.wait_for_selector("#info-comments textarea")
for n in range(2):
    me.fill("#info-comments .cm-compose textarea", "Words %d" % n)
    me.keyboard.press("Control+Enter")
    me.wait_for_function("(n) => document.querySelectorAll('#info-comments .cm-row').length === n", arg=n + 1)
said = me.inner_text("#info-comments [role=status]")
quiet = me.evaluate("!!document.querySelector('.cm-list').closest('[aria-live], [role=status]')")
delete = me.locator("#info-comments .cm-delete").first
delete.focus()
press("Enter", "Enter")
me.wait_for_function("document.querySelectorAll('#info-comments .cm-row').length === 1")
me.wait_for_timeout(100)
check("a comment is announced with one sentence, and after one is deleted the keyboard is on the next", said == "Comment added." and not quiet and me.inner_text("#info-comments [role=status]") == "Comment deleted." and within(".cm-row"), (said, quiet, now()))
bob.post("comment_post", {"hash": H[0], "body": "Mine", "format": "bbcode"})
ta = "#info-comments .cm-compose textarea"
me.fill(ta, "")
me.type(ta, "@kb_")
me.wait_for_selector(".shout-mention-pop [role=option]")
combo = lambda: me.evaluate("""(s) => { const a = document.querySelector(s), l = document.getElementById(a.getAttribute('aria-controls')), o = document.getElementById(a.getAttribute('aria-activedescendant'));
    return [a.getAttribute('role'), a.getAttribute('aria-expanded'), l && l.getAttribute('role'), o && o.textContent, o && o.getAttribute('aria-selected')]; }""", ta)
first = combo()
press("ArrowDown")
second = combo()
press("Escape")
check("the names offered after @ are heard while the writing goes on", first[:3] == ["combobox", "true", "listbox"] and first[4] == second[4] == "true" and first[3] != second[3] and combo()[:2] == [None, None], (first, second, combo()))
me.fill(ta, "")
press("Escape")

change("INSERT INTO hash_content (info_hash, description, description_format, content_status) VALUES (?, ?, 'bbcode', 'approved')", H[1], "[img]https://img.example.org/a.png[/img] words " + "and more words. " * 900 + "[url=https://example.net/far]the last link[/url]")
me.route("https://img.example.org/**", lambda r: r.fulfill(content_type="image/png", body=_lib.png(1, 60)))
go("?action=search&hash=" + H[1])
me.wait_for_selector("#info-body .info-desc img.rt-img")
me.wait_for_timeout(300)
picture = me.evaluate("(() => { const i = document.querySelector('#info-body img.rt-img'); return [i.getAttribute('role'), i.tabIndex, i.getAttribute('aria-label')]; })()")
me.focus("#info-body img.rt-img")
press("Enter")
me.wait_for_selector(".shout-lightbox:not([hidden])")
press("Escape")
check("a picture in a description opens with Enter, and Esc comes back to it", picture[:2] == ["button", 0] and picture[2].startswith("Enlarge the picture") and me.locator(".shout-lightbox:not([hidden])").count() == 0 and me.evaluate("document.activeElement.matches('img.rt-img')"), (picture, now()))
folded = me.locator(".info-desc-open").count()
me.focus(".info-desc-toggle")
press("Shift+Tab")
me.wait_for_timeout(200)
check("Tab that leads under the fold of a description unfolds it", folded == 0 and me.locator(".info-desc-open").count() == 1 and me.evaluate("document.activeElement.textContent") == "the last link" and me.evaluate("document.querySelector('#info-body .info-desc .rt-body, #info-body .info-desc > :first-child').scrollTop") == 0, (folded, now()))
press("Escape")

mine = ann.post("user_lists", {"op": "create", "name": "Films"})[1]["id"]
go("?action=account#lists")
me.click(".list-card .list-edit")
me.wait_for_selector("#le-overlay:not([hidden])")
inside = []
for key in ["Tab"] * 25 + ["Shift+Tab"] * 30:
    press(key)
    inside.append(within("#le-overlay"))
press("Escape")
me.wait_for_selector("#le-overlay", state="hidden")
check("the window that corrects a list keeps Tab", all(inside), inside)
bob.post("user_messages", {"op": "send", "to": "kb_ann", "body": "Hello [b]there[/b]", "format": "bbcode"})
go("?action=account#messages:kb_bob")
me.wait_for_selector(".pm-report")
me.focus(".pm-report")
press("Enter")
me.wait_for_selector("#pmreport-overlay:not([hidden])")
inside = [now() == "pmreport-why"]
for _ in range(6):
    press("Tab")
    inside.append(within("#pmreport-overlay"))
press("Escape")
check("the window that reports a message starts in its field, keeps Tab and gives the keyboard back", all(inside) and me.locator("#pmreport-overlay").is_hidden() and me.evaluate("document.activeElement.matches('.pm-report')"), (inside, now()))
menu = me.locator(".pm-composer .rt-menu-btn")
if menu.count():
    menu.first.focus()
    press("Enter")
    items = [me.evaluate("document.activeElement.dataset.md")]
    for key in ("ArrowDown", "ArrowUp", "End", "ArrowDown"):
        press(key)
        items.append(me.evaluate("document.activeElement.dataset.md"))
    press("Escape")
    write = me.evaluate("[...document.querySelectorAll('.pm-composer .rt-tab')].map((b) => b.getAttribute('aria-pressed'))")
    check("a menu of the editor is walked with the arrows and Esc comes back to its button", items[0] == items[2] == items[4] and items[1] != items[0] and items[3] != items[0] and me.evaluate("document.activeElement.matches('.rt-menu-btn')") and write == ["true", "false"], (items, write, now()))
else:
    check("the editor of messages has its menus", False)

for n in range(12):
    change("INSERT INTO shouts (user_id, body, created_at) VALUES (?, ?, NOW() - INTERVAL ? SECOND)", other if n % 2 else who, "Line %02d [url=https://example.org/%d]a link[/url]" % (n, n), 60 - n)
go("?action=shoutbox")
stops = me.evaluate("[...document.querySelectorAll('#shout-list a[href], #shout-list button')].filter((n) => n.tabIndex >= 0).length")
me.focus("#shout-skip")
press("Enter")
skipped = now()
me.focus("#shout-list")
press("ArrowUp")
newest = me.evaluate("document.activeElement.innerText")
press("ArrowUp")
above = me.evaluate("document.activeElement.innerText")
press("ArrowRight", "ArrowRight")
part = me.evaluate("[document.activeElement.tagName, !!document.activeElement.closest('.shout-row')]")
press("Tab")
after = within("#shout-list")
log = me.evaluate("(() => { const l = document.getElementById('shout-list'); return [l.getAttribute('role'), l.getAttribute('aria-label'), document.getElementById(l.getAttribute('aria-describedby')).textContent.trim().length > 20]; })()")
check("the shoutbox is one stop of Tab, the arrows walk its lines and what is in them", stops == 0 and skipped == "shout-body" and "Line 11" in newest and "Line 10" in above and part[1] and part[0] in ("A", "BUTTON") and not after and log[0] == "log" and log[1] and log[2],
      (stops, skipped, newest, above, part, after, log))

change("INSERT INTO shouts (user_id, body, created_at) VALUES (?, 'See [url=https://elsewhere.example.net/x]it[/url]', NOW())", other)
go("?action=shoutbox")
me.focus("#shout-list")
press("ArrowUp")
link = me.locator("#shout-list a[href*='elsewhere']")
link.focus()
press("Enter")
me.wait_for_selector(".leave-modal")
name = me.evaluate("(() => { const d = document.querySelector('.leave-modal'), say = (a) => d.getAttribute(a).split(' ').map((i) => document.getElementById(i).textContent.trim()).join(' '); return [say('aria-labelledby'), say('aria-describedby')]; })()")
inside = []
for _ in range(5):
    press("Tab")
    inside.append(within(".leave-modal"))
press("Escape")
check("the window before leaving the site has a name, keeps Tab, and gives the keyboard back to the link", name[0] and "elsewhere.example.net" in name[1] and all(inside) and me.locator(".leave-modal").count() == 0 and within("a[href*='elsewhere']"), (name, inside, now()))

kept = []
me.route(re.compile("endpoint=tracker_stats"), lambda r: kept.append(r))
me.goto(BASE + "?action=stats")
me.evaluate("document.getElementById('stats-dashboard').classList.remove('hidden')")
me.wait_for_function("document.querySelector('#stats-timeline') && document.querySelector('#stats-timeline').__timeline && document.querySelector('#stats-timeline').__timeline.main.data[0].length > 50")
chart = me.evaluate("""(() => { const c = document.getElementById('stats-timeline'); return { pressed: [...c.querySelectorAll('.tl-ranges [aria-pressed="true"]')].length, canvas: c.querySelector('.tl-chart-main canvas').getAttribute('aria-label'),
    window: c.querySelector('.tl-brush').getAttribute('aria-valuetext'), legend: [...c.querySelectorAll('.tl-chart-main .u-legend [role=button]')].map((n) => n.getAttribute('aria-pressed')) }; })()""")
scale = lambda: me.evaluate("(() => { const x = document.getElementById('stats-timeline').__timeline.main.scales.x; return [x.min, x.max]; })()")
whole = scale()
me.focus(".tl-brush")
press("Shift+ArrowLeft", "Shift+ArrowLeft")
narrow = scale()
press("Home")
begin = scale()
me.focus(".tl-chart-main .u-legend [role=button]")
press("Enter")
off = me.evaluate("[document.activeElement.getAttribute('aria-pressed'), document.getElementById('stats-timeline').__timeline.main.series[1].show]")
me.focus(".tl-table-btn")
press("Enter")
me.wait_for_selector(".tl-table td")
table = me.evaluate("(() => { const t = document.querySelector('.tl-table table'); return [[...t.tHead.rows[0].cells].map((c) => c.textContent), t.tBodies[0].rows.length, t.tBodies[1].rows.length, t.tBodies[0].rows[2].cells[1].textContent]; })()")
check("the chart says what it shows, and its window and lines are worked with the keyboard", chart["pressed"] == 1 and chart["canvas"] and "20" in chart["window"] and chart["legend"][0] == "true" and narrow[1] - narrow[0] < whole[1] - whole[0]
      and begin[0] == whole[0] and off == ["false", False], (chart, whole, narrow, begin, off))
check("… and its numbers are there as a table", table[0][0] == "Time" and "Seeds" not in table[0] and "Leechers" in table[0] and table[1] == 3 and 5 < table[2] <= 50, table)
for r in kept:
    r.abort()
check("no script broke", me.errors == [] and guest.errors == [], (me.errors, guest.errors))
_lib.finish()
