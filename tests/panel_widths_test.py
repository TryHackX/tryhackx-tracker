"""The panel and the site's menu on a laptop and on a phone: nothing past the edge, names one can read, one bar instead of five rows.
python tests/run.py panel_widths      Needs Playwright with its Chromium; without them the file is skipped."""
import _lib
from _lib import account, change, check, settings

_lib.guard()
_lib.keep_settings()
settings(users_enabled="1", default_language="pl", tags_enabled="1", index_enabled="1", index_search_enabled="1", facts_source="desc_name", facts_chips_panel="1", items_per_page="15", shout_enabled="1", shout_emotes_enabled="1",
         comments_enabled="1", torrent_reports_enabled="1", tracker_mode="whitelist", site_name="A tracker with quite a long name of its own")
site = _lib.site()
NAME = "Sintel.2010.Open.Movie.Project.1080p.BluRay.x264.DTS-HD.MA.5.1.PLSUB-Blender.%02d"
for n in range(16):
    h = "%040x" % (0xaaaa0000 + n * 7919)
    change("INSERT INTO whitelist (info_hash, name, source, ip, scrape_seeders, scrape_leechers, scraped_at, total_size, files_count, meta_status) VALUES (?, ?, 'admin', '2001:db8:85a3:8d3:1319:8a2e:370:7348', 12345, 6789, NOW(), 1234567890, 12, 'done')", h, NAME % n)
    change("INSERT INTO index_hashes (info_hash, name, last_seen, last_seeders, last_leechers, total_size, files_count, meta_status) VALUES (?, ?, NOW(), 1234, 56, 987654321, 3, 'done')", "%040x" % (0xbbbb0000 + n), NAME % n)
    change("INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash, ip) VALUES ('Anna Example-Kowalska', 'Example Rights Agency', 'Example Studio', 'rights@a-rather-long-domain.example.org', ?, '', ?, '203.0.113.9')", NAME % n, h)
change("INSERT INTO shout_emotes (code, name, mime, bytes, width, height, sha1, data, approved_at) VALUES ('pw', 'Pw', 'image/png', 10, 32, 32, SHA1('pw'), 'x', NOW())")
for name in ("pw_ann", "pw_a_name_of_thirty_characters_"):
    account(name)
owner = _lib.Browser(site).sign_in()
first = _lib.window(owner)
if first is None:
    _lib.skip("the widths", "Playwright is not installed")
    _lib.finish()
first.close()
PAGES = ["admin", "admin-whitelist", "admin-index", "admin-traffic", "admin-users", "admin-moderation", "admin-images", "admin-tags", "admin-backups", "admin-audit", "settings"]
LOOK = """() => ({ past: document.documentElement.scrollWidth - innerWidth, tables: [...document.querySelectorAll('.table-responsive')].filter(t => t.getClientRects().length && t.scrollWidth > t.clientWidth + 1).map(t => (t.querySelector('table') || {}).id || t.parentElement.id) })"""


def look(width, height, pages, lang="pl"):
    seen = _lib.window(owner, width, height)
    out = {}
    for a in pages:
        seen.goto(site + "?action=%s&lang=%s" % (a, lang))
        seen.wait_for_timeout(900)
        out[a] = seen.evaluate(LOOK)
    return seen, out


past, wide = [], []
for width in (390, 820, 1280, 1366, 1440):
    for lang in (("pl", "en") if width in (390, 1366) else ("pl",)):
        seen, got = look(width, 900, PAGES, lang)
        past += [(width, lang, a, x["past"]) for a, x in got.items() if x["past"] > 0]
        if width >= 1280:
            wide += [(width, lang, a, x["tables"]) for a, x in got.items() if x["tables"] and a != "settings"]
        seen.context.close()
check("no page of the panel is wider than its window", past == [], past)
check("on a laptop no list has to be moved sideways", wide == [], wide)

seen = _lib.window(owner, 1366, 900)
seen.goto(site + "?action=admin-whitelist&lang=pl")
seen.wait_for_selector("#wl-body tr td.wl-name")
seen.wait_for_timeout(400)
got = seen.evaluate("""() => { const rows = [...document.querySelectorAll('#wl-body tr')]; const bar = [...document.querySelectorAll('.admin-header-actions > *')].filter(e => e.getClientRects().length).map(e => Math.round(e.getBoundingClientRect().top));
    return [Math.round(rows[0].querySelector('.wl-name').getBoundingClientRect().width), Math.max(...rows.map(r => r.getBoundingClientRect().height)), Math.max(...bar) - Math.min(...bar)]; }""")
check("there a torrent's name has 300 pixels at least, a row is low, and the pages of the panel stand in one line", got[0] >= 300 and got[1] < 100 and got[2] < 20, got)
seen.context.close()

phone = _lib.window(owner, 390, 800)
READ = """(sel) => { const body = document.querySelector(sel); body.scrollIntoView(); const names = [...body.querySelectorAll('tr')].map(r => r.querySelector('.wl-name span, .idx-name')).filter(Boolean);
    const r = names[0].getBoundingClientRect(); const range = document.createRange(); range.selectNodeContents(names[0]); const seen = [...body.querySelectorAll('tr')].filter(r => { const b = r.getBoundingClientRect(); return b.top >= 0 && b.bottom <= innerHeight; }).length;
    return { width: Math.round(r.width), lines: Math.round(r.height / parseFloat(getComputedStyle(names[0]).lineHeight)), rows: seen, right: Math.round(r.right), way: [...body.querySelector('tr').querySelectorAll('.btn')].filter(b => b.getClientRects().length).length }; }"""
for a, body in (("admin-whitelist", "#wl-body"), ("admin-index", "#idx-body")):
    phone.goto(site + "?action=%s&lang=pl" % a)
    phone.wait_for_selector(body + " tr :is(.wl-actions, .th-actions) .btn")
    phone.wait_for_timeout(400)
    got = phone.evaluate(READ, body)
    check("on a phone %s says which torrent a row is: two lines of its name, the way in, six rows at once" % a, got["width"] >= 150 and got["lines"] == 2 and got["rows"] >= 6 and got["right"] < 390 and got["way"] == 1, got)
phone.goto(site + "?action=admin-audit&lang=pl")
phone.wait_for_selector("#au-rows .au-c-what")
got = phone.evaluate("[...document.querySelectorAll('#au-rows tr')].slice(0, 5).map(r => ['.au-c-when', '.au-c-who', '.au-c-what', '.au-c-sum'].map(c => { const b = r.querySelector(c).getBoundingClientRect(); return b.width > 60 && b.left >= 0 && b.right <= innerWidth; }))")
check("… and the log says what was done, by whom and when", got and all(all(r) for r in got), got)
phone.goto(site + "?action=admin-users&lang=pl")
phone.wait_for_selector("#us-body tr, #us-table tbody tr")
phone.fill("#us-search, .toolbar-search input[type=text]", "zzzz")
phone.wait_for_timeout(900)
got = phone.evaluate("(() => { const td = document.querySelector('#us-table td[colspan]'); const r = document.createRange(); r.selectNodeContents(td); const b = r.getBoundingClientRect(); return [td.textContent.trim(), Math.round(b.left), Math.round(b.right)]; })()")
check("an empty list says so where one looks", got[1] < 60 and got[2] <= 390, got)
got = phone.evaluate("(() => { const t = document.querySelector('#us-table'); return [t.querySelector('td[colspan]').colSpan, [...t.rows[0].cells].filter(c => c.getClientRects().length).length]; })()")
check("… and takes the columns one sees, so that their headings keep their width", got[0] == got[1], got)
phone.goto(site + "?action=admin-backups&lang=pl")
phone.wait_for_timeout(900)
got = phone.evaluate("[document.querySelector('#bk-table').offsetWidth, document.querySelector('#bk-table').parentElement.clientWidth]")
check("the backups fit a phone as well", got[0] <= got[1], got)

desk = _lib.window(owner, 1500, 900)
tops = {}
for a in PAGES:
    desk.goto(site + "?action=%s&lang=pl" % a)
    tops[a] = desk.evaluate("Math.round(document.querySelector('.admin-header-actions').getBoundingClientRect().top)")
check("the menu stands at the same height on every page of the panel", max(tops.values()) - min(tops.values()) <= 2, tops)
desk.context.close()

wide_open = _lib.window(owner, 2560, 1200)
wide_open.goto(site + "?action=settings&lang=pl")
got = wide_open.evaluate("""() => { const at = (e) => (typeof e === 'string' ? document.querySelector(e) : e).getBoundingClientRect(), menu = at('.admin-header-actions'), list = at('#settings-groups'), form = at('#settings-form');
    const buttons = [...document.querySelectorAll('.settings-group-btn')], first = at(buttons[0]), last = at(buttons.at(-1));
    return { left: Math.round(list.left - menu.left), right: Math.round(menu.right - form.right), between: Math.round(form.left - list.right), column: Math.round(last.left - first.left) === 0 && last.top > first.top, seen: last.bottom < innerHeight }; }""")
check("the groups of Settings stand in a column beside them, in line with the menu, and the settings take the rest of the width", got["left"] == 0 and got["right"] == 0 and 0 < got["between"] < 60 and got["column"] and got["seen"], got)
wide_open.evaluate("scrollTo(0, 3000)")
wide_open.wait_for_timeout(300)
got = wide_open.evaluate("['#settings-groups', '#settings-toolbar'].map((e) => Math.round(document.querySelector(e).getBoundingClientRect().top))")
check("… and both the groups and the search stay in sight", all(0 <= y < 20 for y in got), got)
wide_open.goto(site + "?action=admin-state&lang=pl")
wide_open.wait_for_selector("#st-checks li")
got = wide_open.evaluate("new Set([...document.querySelectorAll('#st-checks li:not([data-level=warn], [data-level=fail])')].map((x) => Math.round(x.getBoundingClientRect().left))).size")
check("what is all right on the State page stands in several columns", got >= 3, got)
wide_open.context.close()

phone.goto(site + "?action=admin-whitelist&lang=pl")
phone.wait_for_timeout(300)
bar = lambda: phone.evaluate("[document.getElementById('admin-menu').getClientRects().length > 0, document.getElementById('admin-menu-btn').getAttribute('aria-expanded'), Math.round(document.querySelector('.admin-header').getBoundingClientRect().bottom)]")
shut = bar()
phone.focus("#admin-menu-btn")
phone.keyboard.press("Enter")
check("the panel's pages stand behind one button, which the keyboard opens as well", shut[0] is False and shut[1] == "false" and shut[2] < 90 and bar()[0] is True and bar()[1] == "true", (shut, bar()))
sides = phone.evaluate("[...document.querySelectorAll('#admin-menu > .btn')].map(b => b.getBoundingClientRect()).every(b => b.left >= 0 && b.right <= innerWidth && b.height >= 40)")
check("… every page of it can be pressed with a thumb", sides)

ann = _lib.window(_lib.Browser(site).member("pw_ann"), 390, 800)
tops = {}
for a in ("home", "info", "tos", "search", "account", "report"):
    ann.goto(site + "?action=" + a)
    ann.wait_for_timeout(250)
    tops[a] = ann.evaluate("Math.round(document.getElementById('main-content').getBoundingClientRect().top)")
check("on a phone a public page begins with its content", max(tops.values()) < 160, tops)
links = lambda: ann.evaluate("[...document.querySelectorAll('#nav-links > a')].filter(a => a.getClientRects().length).length")
few = links()
ann.click("#nav-menu-btn")
many = links()
ann.keyboard.press("Escape")
check("… its menu opens under the bar and Esc puts it away, the account stays in sight", few == 1 and many > 6 and links() == 1 and ann.evaluate("document.querySelector('.nav-user').getClientRects().length") == 1, (few, many))
ann.goto(site + "?action=account")
ann.wait_for_timeout(400)
row = ann.evaluate("(() => { const r = document.getElementById('acc-tabs'); return [Math.round(r.getBoundingClientRect().height), r.scrollWidth > r.clientWidth, document.documentElement.scrollWidth - innerWidth]; })()")
check("… the tabs of the account are one row that moves", row[0] < 60 and row[1] and row[2] <= 0, row)
bare = _lib._chromium[0].new_context(viewport={"width": 390, "height": 800}, java_script_enabled=False)
page = bare.new_page()
page.goto(site + "?action=info")
check("without scripts every link stays where it can be pressed", page.locator("#nav-links > a:visible").count() > 5 and not page.locator("#nav-menu-btn").is_visible())
bare.close()
check("no script broke on the way", phone.errors + ann.errors == [], (phone.errors + ann.errors)[:3])
_lib.finish()
