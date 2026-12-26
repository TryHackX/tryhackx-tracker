"""The public pages under a finger: everything of a result on the screen, a press goes to the button that is pressed, and a form says what it did where one looks.  python tests/run.py phone_test"""
import _lib
from _lib import account, change, check, settings, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, tracker_mode="blacklist", fav_enabled=1, lists_enabled=1, lists_public_enabled=1, profiles_enabled=1, pm_enabled=1, pm_who="all", rep_enabled=1, rep_mode="stars", rep_min_votes=1, rep_chip_enabled=1,
         rate_limit_index_search=0, rate_limit_user_login=1000, antispam_enabled=0, default_language="en", rate_limit=1000, recaptcha_enabled=0, rate_limit_status=1000, rate_limit_block_check=1000)
BASE = _lib.site()
settings(site_url=BASE)
H = ["b6" * 19 + "%02x" % n for n in range(20)]
LONG = "Some.Longer.Release.Name.2026.MULTi.2160p.UHD.BluRay.x265-GROUP"
for n, h in enumerate(H):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders, last_leechers, files_count, total_size) VALUES (?, ?, 'done', NOW(), ?, 45, 3, 9876543210)", h, LONG if n == 1 else "Torrent %02d" % n, 2345 - n)
_lib.catalogue()
RIGHTS = ["index.view", "index.browse", "index.search", "index.magnet", "index.files", "favourites.use", "favourites.view_others", "lists.use", "lists.public", "pm.send", "rating.vote", "content.view"]
who, other = account("ph_ann", RIGHTS), account("ph_bob", RIGHTS)
change("UPDATE users SET lists_public = 1 WHERE id = ?", who)
ann = _lib.Browser(BASE).member("ph_ann")
mine = ann.post("user_lists", {"op": "create", "name": LONG})[1]["id"]
change("UPDATE user_lists SET visibility = 'public' WHERE id = ?", mine)
ann.post("user_list_items", {"op": "add", "list": mine, "text": "\n".join(H[:3])})
sent = _lib.Browser(BASE).member("ph_bob").post("user_messages", {"op": "send", "to": "ph_ann", "body": "Hello", "format": "bbcode"})
if _lib.window(ann) is None:
    _lib.stop(77, "SKIP no Playwright here")
errors = []


def phone(width, browser=ann, height=800):
    seen = _lib._chromium[0].new_context(viewport={"width": width, "height": height}, reduced_motion="reduce", has_touch=True, is_mobile=True, device_scale_factor=2, bypass_csp=True)
    seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in browser.cookies()])
    p = seen.new_page()
    p.set_default_timeout(15000)
    p.on("pageerror", lambda e: errors.append(str(e)[:300]))
    return p


SEARCH = BASE + "?action=search&per_page=15&sort=seeders:desc"
OWN = """(sel) => [...document.querySelectorAll(sel)].filter((b) => { const r = b.getBoundingClientRect(); return r.width && r.top > 0 && r.bottom < innerHeight; }).slice(0, 12).map((b) => { const r = b.getBoundingClientRect(), y = r.top + r.height / 2; let own = 0, all = 0;
    for (let x = Math.ceil(r.left); x < r.right; x++) { all++; const at = document.elementFromPoint(x, y); if (at && (at === b || b.contains(at))) own++; } return [b.className || b.tagName, Math.round(own * 100 / all)]; })"""
wide, off = [], []
for width in (360, 390, 412):
    p = phone(width)
    p.goto(SEARCH)
    p.wait_for_selector("#search-body tr")
    wide.append(p.evaluate("(() => { const w = document.querySelector('.transparency-table-wrap'); return [w.scrollWidth - w.clientWidth, document.documentElement.scrollWidth - innerWidth]; })()"))
    off += p.evaluate("[...document.querySelectorAll('#search-body .search-act-btn, #search-body .fav-star')].map((b) => b.getBoundingClientRect()).filter((r) => r.right > innerWidth || r.left < 0 || !r.width).length") and [width] or []
check("every result fits the screen of a phone with all its buttons", wide == [[0, 0]] * 3 and off == [], (wide, off))
p.locator("#search-body tr >> nth=0").scroll_into_view_if_needed()
own = p.evaluate(OWN, "#search-body .search-act-btn, #search-body .fav-star")
check("a press on a button of a result is that button's", len(own) >= 4 and all(n >= 85 for _, n in own), own)
p.click("#search-table th[data-sort=seeders] button")
p.wait_for_function("document.querySelector('#search-body tr').textContent.includes('Torrent 19')")
p.tap("#search-body tr >> nth=0 >> .search-name span >> nth=0")
p.wait_for_selector("#info-body .info-strip")
check("the numbers sort there too, and the name opens the torrent", "Torrent 19" in p.inner_text("#info-title"))
p.tap(".rep-open")
size = p.locator(".rep-dialog .star-hit").first.bounding_box()
check("the stars of the rating box are made for a finger", size["width"] >= 22 and size["height"] >= 40, size)
desk = _lib.window(ann, 1300)
desk.goto(SEARCH)
desk.wait_for_selector("#search-body tr")
check("a wide screen keeps the table", desk.evaluate("getComputedStyle(document.querySelector('#search-table')).display") == "table" and desk.locator(".search-seen").first.is_visible())

p = phone(375)
p.goto(BASE + "?action=account#lists")
p.wait_for_selector(".list-card")
over = [p.evaluate("document.documentElement.scrollWidth - innerWidth")]
p.tap(".list-name")
p.wait_for_selector("#lo-body .pf-row")
own = p.evaluate(OWN, "#lo-body .pf-acts > *")
p.goto(BASE + "?action=u&name=ph_ann")
p.wait_for_selector(".list-card")
over.append(p.evaluate("document.documentElement.scrollWidth - innerWidth"))
check("a long name without spaces widens neither the account nor the profile", over == [0, 0], over)
check("a press beside the star of one's own list does not take the torrent out", len(own) > 3 and all(n >= 85 for _, n in own), own)
p.goto(BASE + "?action=account#messages")
p.wait_for_selector(".pm-row-acts button", state="attached")
own = p.evaluate(OWN, ".pm-row-acts button")
check("… and in the inbox", len(own) >= 2 and all(n >= 85 for _, n in own), own)
p.goto(SEARCH)
p.wait_for_selector("#search-body tr")
p.tap("#search-body tr >> nth=0 >> .search-act-info")
p.wait_for_selector("#info-body .info-strip")
p.click("#info-acts button[aria-label*='list'], #info-acts .list-add-btn")
p.wait_for_selector(".lp-row")
seen = p.evaluate("(() => { const c = document.querySelector('.lp-count').getBoundingClientRect(); return [c.right, innerWidth]; })()")
check("the choice of a list shows how many it holds, however long its name", seen[0] <= seen[1], seen)
small = p.evaluate("[...document.querySelectorAll('.files-close')].filter((b) => b.getClientRects().length).map((b) => b.getBoundingClientRect()).map((r) => Math.min(r.width, r.height))")
check("the cross of a window is as large as a finger needs", small and min(small) >= 28, small)

guest = _lib.Browser(BASE)
guest.page("?action=report")
p = phone(375, guest, 812)
inside = lambda sel: p.evaluate("(s) => { const r = document.querySelector(s).getBoundingClientRect(); return r.top >= 0 && r.top < innerHeight - 40; }", sel)
at = lambda: p.evaluate("[document.activeElement.name || document.activeElement.id, document.activeElement.getAttribute('aria-invalid'), document.activeElement.getAttribute('aria-describedby')]")
p.goto(BASE + "?action=report")
p.locator("#report-submit").scroll_into_view_if_needed()
p.tap("#report-submit")
p.wait_for_timeout(300)
first = at()
check("an empty report leads to the first field that is wrong and says so", first[0] == "name" and first[1] == "true" and inside("#name") and "required" in p.inner_text("#" + first[2]), first)
for name, text in (("name", "Jan"), ("representative", "Studio"), ("company", "Films"), ("email", "jan@example.org"), ("objectTitle", "Film"), ("link", "https://example.org/x"), ("torrents", "e1" * 20)):
    p.fill("#report-form [name=%s]" % name, text)
p.tap("#report-submit")
p.wait_for_selector("#report-done:not([hidden])")
p.wait_for_timeout(200)
number = value("SELECT MAX(id) FROM reports")
check("sent, its number stands on the screen", inside("#report-done-id") and p.inner_text("#report-done-id") == "#%d" % number and not p.locator("#report-form").is_visible())
p.goto(BASE + "?action=status")
p.fill("#search_query", "#%d" % number)
p.tap("#status-form [type=submit]")
p.wait_for_timeout(200)
missing = at()
p.fill("#status_email", "jan@example.org")
p.tap("#status-form [type=submit]")
p.wait_for_selector("#status-result", state="visible")
check("the state of a report is asked for as its number was given, and the reader is taken to it", missing[0] == "email" and missing[1] == "true" and p.inner_text("#res-id") == "#%d" % number and p.evaluate("document.activeElement.id") == "status-result" and inside("#status-result"), (missing, at()))
drawn = {}
for link in ("javascript:alert(1)//https://example.org", 'https://example.org/a" onmouseover="alert(1)'):
    change("UPDATE reports SET link = ? WHERE id = ?", link, number)
    p.evaluate("document.querySelector('#res-link').textContent = ''")
    p.tap("#status-form [type=submit]")
    p.wait_for_function("document.querySelector('#res-link').textContent !== ''")
    drawn[link] = p.evaluate("[...document.querySelectorAll('#res-link *')].map((e) => [e.tagName, e.getAttribute('href'), e.getAttributeNames().sort().join(' ')])")
check("an address somebody gave is a link only when it is one of the web, and stays inside its quotes", list(drawn.values()) == [[], [["A", list(drawn)[1], "class href rel target"]]], drawn)
change("INSERT INTO banned_hashes (info_hash, reason, source) VALUES (?, 'x', 'admin')", H[9])
p.fill("#block_query", "nonsense")
p.tap("#block-check-form [type=submit]")
p.wait_for_timeout(200)
wrong = at()
p.fill("#block_query", H[9])
p.tap("#block-check-form [type=submit]")
p.wait_for_selector("#appeal-section", state="visible")
p.tap("#appeal-submit")
p.wait_for_timeout(200)
appeal = at()
for name, text in (("name", "Jan"), ("email", "jan@example.org"), ("message", "It is mine")):
    p.fill("#appeal-form [name=%s]" % name, text)
p.tap("#appeal-submit")
p.wait_for_selector("#appeal-alert.show")
p.wait_for_timeout(200)
check("the check of a block and an appeal do the same", wrong[0] == "block_query" and wrong[1] == "true" and appeal[0] == "name" and appeal[1] == "true" and inside("#appeal-alert") and value("SELECT COUNT(*) FROM appeals WHERE infoHash = ?", H[9]) == 1, (wrong, appeal))
check("one heading of the first level on the page", p.locator("h1").count() == 1)
check("no script broke", errors == [], errors)
_lib.finish()
