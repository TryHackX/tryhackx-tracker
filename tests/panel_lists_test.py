"""The lists of the panel in a real browser: sorting, paging, copying, a broken connection, signing out.  python tests/run.py panel_lists
Needs Playwright with its Chromium, like settings_page_test.py; without them the file is skipped."""
import os
import re

import _lib
from _lib import ROOT, account, change, check, settings, value

_lib.guard()
_lib.keep_settings()
settings(items_per_page="5", users_enabled="1", whitelist_enabled="1")
site = _lib.site()
owner = _lib.Browser(site).sign_in()
page = _lib.window(owner)
if page is None:
    _lib.skip("the lists of the panel", "Playwright is not installed")
    _lib.finish()
page.context.grant_permissions(["clipboard-read", "clipboard-write"])

for n in range(6):
    change("INSERT INTO reports (id, name, representative, company, email, objectTitle, link, infoHash, ip, checked, timestamp)"
           " VALUES (?, ?, 'R', ?, 'r@example.org', 'O', 'https://example.org', ?, '203.0.113.9', 1, NOW() - INTERVAL ? MINUTE)", 900 + n, "Reporter %d" % n, "Firma %s" % "CAFBED"[n], "%040x" % (0xabc0 + n), n)
for n in range(7):
    account("pl_%s" % "gacebdf"[n])

asked = []
page.on("request", lambda r: asked.append(r.url.split("endpoint=", 1)[1]) if "endpoint=" in r.url else None)
since = lambda at, what: [a for a in asked[at:] if a.startswith(what)]
column = lambda table, n: page.locator("#%s tbody tr td:nth-child(%d)" % (table, n)).all_inner_texts()
toasts = lambda: " ".join(page.locator(".toast").all_inner_texts())


def go(action, ready):
    page.goto(site + "?action=" + action)
    page.wait_for_selector(ready)


def after(act, endpoint, wait=1500):
    """What the page asked for because of `act`."""
    at = len(asked)
    act()
    page.wait_for_timeout(wait)
    return since(at, endpoint)


USERS = "#us-table tbody tr td.us-name, #us-table tbody tr:nth-child(3)"
go("admin-users", USERS)
head = page.locator("#us-table th[data-sort=username] button")
sent = after(head.click, "admin/fetch_users", 1900)
check("one click on a column asks for that column first, the date only decides the ties", len(sent) == 1 and "sort=username%3Adesc%2Ccreated%3Adesc" in sent[0], sent)
names = [re.search(r"pl_\w", t).group(0) for t in page.locator("#us-table tbody tr").all_inner_texts() if "pl_" in t]
check("… and the rows come in its order", names == sorted(names, reverse=True) and len(names) > 3, names)
sent = after(head.click, "admin/fetch_users", 1900)
check("the second click turns it round", "sort=username%3Aasc%2Ccreated%3Adesc" in "".join(sent), sent)
sent = after(page.locator("#us-table th[data-sort=email] button").click, "admin/fetch_users", 1900)
check("another column goes before it", "sort=email%3Adesc%2Cusername%3Aasc%2Ccreated%3Adesc" in "".join(sent), sent)
go("admin", "#reports-body tr:nth-child(5)")
sent = after(page.locator("#reports-table th[data-sort=company] button").click, "admin/fetch_reports", 1900)
firms = [t for t in column("reports-table", 4)]
check("the reports sort the same way", "sort=company%3Adesc%2Cdate%3Adesc" in "".join(sent) and firms == sorted(firms, reverse=True), [sent, firms])
page.click('.source-tab[data-source="appeals"]')
page.wait_for_timeout(500)
sent = after(page.locator("#reports-table th[data-sort=email] button").click, "admin/fetch_appeals", 1900)
check("… also when the table was drawn again for the appeals", "sort=email%3Adesc%2Cdate%3Adesc" in "".join(sent), sent)

go("admin", "#reports-body tr:nth-child(5)")
box = page.locator("#pagination .pg-input")


def jump():
    box.fill("2")
    box.press("Enter")


sent = after(jump, "admin/fetch_reports", 900)
check("a page number and Enter are one question", len(sent) == 1 and "page=2" in sent[0], sent)
check("the second page has the one report that is left", len(column("reports-table", 1)) == 1)
page.locator("#reports-body [data-report-id]").first.click()
page.wait_for_selector("#actionModal.show")
page.click("#modal-archive")
page.wait_for_selector(".modal.show #commonConfirm-ok, #commonConfirm-ok:visible")
page.click("#commonConfirm-ok")
page.wait_for_function("document.querySelectorAll('#reports-body tr').length === 5")
check("when its last row has gone, the page before it is shown, with the real count", "5" in page.inner_text("#total-count") and len(column("reports-table", 1)) == 5, page.inner_text("#total-count"))

cell = page.locator("#reports-body [data-copy-hash]").first
whole = cell.inner_text()
cell.dblclick()
page.wait_for_timeout(1800)
check("a double click on a hash copies it and leaves it standing", cell.inner_text() == whole and page.evaluate("navigator.clipboard.readText()") == whole, cell.inner_text())

go("admin-users", USERS)
page.route("**/api.php?endpoint=admin/**", lambda r: r.abort())
page.click("#us-table th[data-sort=username] button")
page.wait_for_timeout(1900)
check("a list that could not be loaded says why and can be clicked again", "tbl-loading" not in page.get_attribute("#us-table", "class") and re.search(r"connection|połączenia", toasts()) is not None, toasts())
at = len(asked)
page.click("#btn-logout")
page.wait_for_timeout(400)
check("signing out without a connection does not pretend", "action=admin-users" in page.url and page.locator("#btn-logout").is_enabled() and len(since(at, "admin/logout")) == 1, page.url)
page.unroute("**/api.php?endpoint=admin/**")
change("INSERT INTO api_clients (label, scope, key_id, secret_hash, secret_hint, enabled) VALUES ('Shop', 'whitelist', 'k_lists', 'x', 'abcd', 1)")
go("admin-whitelist", "#wl-tabs")
page.click('#wl-tabs [data-view="clients"]')
page.wait_for_selector("#cl-body input[role=switch]")
page.route("**/api.php?endpoint=admin/api_client_update", lambda r: r.abort())
page.locator("#cl-body input[role=switch]").first.click()
page.wait_for_timeout(500)
check("a key that could not be switched off is not drawn as switched off", page.locator("#cl-body input[role=switch]").first.is_checked() and value("SELECT enabled FROM api_clients WHERE key_id = 'k_lists'") == 1)
page.unroute("**/api.php?endpoint=admin/api_client_update")

for name in ("archivist", "reader"):
    account("pl_mod_" + name, ["panel.access", "panel.reports.view"] + (["panel.reports.archive"] if name == "archivist" else []))
seen = {}
for name in ("archivist", "reader"):
    other = _lib.window(_lib.Browser(site).member("pl_mod_" + name))
    other.goto(site + "?action=admin")
    other.wait_for_selector("#reports-body tr:nth-child(5)")
    seen[name] = other.locator("#btn-archive-all").count()
    if name == "archivist":
        other.click("#btn-archive-all")
        other.wait_for_selector("#commonConfirm-ok:visible")
        other.click("#commonConfirm-ok")
        other.wait_for_timeout(700)
        check("whoever may archive one report may archive all the reviewed ones", value("SELECT COUNT(*) FROM reports") == 0, other.locator(".toast").all_inner_texts())
        for n in range(5):
            change("INSERT INTO reports (id, name, representative, company, email, objectTitle, link, infoHash, ip) VALUES (?, 'x', 'x', 'x', 'x@example.org', 'x', '', ?, '203.0.113.9')", 950 + n, "%040x" % (0xdef0 + n))
check("the button is there for whoever may, and for nobody else", seen == {"archivist": 1, "reader": 0}, seen)

panel = sorted(set(re.findall(r"\$action === '((?:admin|settings)[a-z-]*)'", open(os.path.join(ROOT, "index.php"), encoding="utf-8").read())))
left = []
for action in panel:
    mine = _lib.window(_lib.Browser(site).sign_in())
    out = []
    mine.on("request", lambda r: out.append(r.url) if "admin/logout" in r.url else None)
    mine.goto(site + "?action=" + action)
    mine.wait_for_selector("#btn-logout")
    mine.wait_for_timeout(250)
    mine.click("#btn-logout")
    try:
        mine.wait_for_url(re.compile(r"action=admin$"), timeout=8000)
        mine.wait_for_selector("input[type=password]", timeout=8000)
        gone = mine.evaluate("fetch('api.php?endpoint=admin/session').then(r => r.status)")
    except Exception as e:
        gone = str(e)[:80]
    if len(out) != 1 or gone != 401:
        left.append((action, len(out), gone))
    mine.context.close()
check("signing out works on every page of the panel, with one request", left == [] and len(panel) > 8, left or panel)
check("no script broke on the way", page.errors == [], page.errors)
_lib.finish()
