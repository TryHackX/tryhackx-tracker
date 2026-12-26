"""Changing the language on a page that stands open: everything changes, nothing typed is lost, and the account's own choice counts.
python tests/run.py lang_live      Needs Playwright with its Chromium; without them the part in the browser is skipped."""
import html as htmllib
import json
import re

import _lib
from _lib import account, change, check, php, settings

_lib.guard()
_lib.keep_settings()
settings(users_enabled="1", default_language="en", enabled_languages="", lang_swap_enabled="1", tags_enabled="1", index_enabled="1", index_search_enabled="1", comments_enabled="1", shout_enabled="1",
         facts_source="desc_name", facts_filter_counts="1", items_per_page="10", pm_enabled="1")
php("require_once 'includes/facts.php'; $n = []; foreach (array_merge(array_keys(FACTS_LABELS), FACTS_WORDS) as $i => $id) $n[$id] = 3 + $i % 7;"
    " setSetting($db, 'facts_counts', json_encode(['at' => time(), 'n' => $n, 'g' => ['dramat' => 'Dramat']]));")
site = _lib.site()
account("ll_ann")
account("ll_ben")

ann = _lib.Browser(site).member("ll_ann")
lang = lambda who, address="?action=account": re.search(r'<html lang="(\w+)"', who.page(address)[1])[1]
check("the switcher in the menu counts for the session", lang(ann, "?action=account&lang=pl") == "pl" and lang(ann) == "pl")
said = ann.post("user_language", {"language": "en"})
check("a language chosen on the account counts at once, whatever the switcher said before", said[0] == 200 and lang(ann) == "en" and lang(ann, "?action=info") == "en", said)
check("… and the switcher may still say otherwise for a while", lang(ann, "?action=info&lang=pl") == "pl" and lang(ann) == "pl")
ann.post("user_language", {"language": ""})

page = _lib.window(ann)
if page is None:
    _lib.skip("the switch in a browser", "Playwright is not installed")
    _lib.finish()
context = page.context
SWITCH = "a.lang-opt[hreflang='%s'], a.admin-lang-opt[hreflang='%s']"


def switch(seen, code, wait=True):
    seen.locator(SWITCH % (code, code)).first.click()
    if wait:
        seen.wait_for_function("(c) => document.documentElement.lang === c && !document.documentElement.hasAttribute('data-lang-swapping')", arg=code)
        seen.wait_for_timeout(120)


page.goto(site + "?action=account&lang=pl")
page.select_option("#acc-language", "en")
page.wait_for_function("document.documentElement.lang === 'en'")
check("on the account page it is seen at once, and the address no longer asks for another", "lang=" not in page.url, page.url)

WORDS = """() => { const out = []; const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    while (walk.nextNode()) { const n = walk.currentNode, p = n.parentElement; const s = n.nodeValue.replace(/\\s+/g, ' ').replace(/\\d+:\\d\\d(:\\d\\d)?/g, 'T').trim();
        if (s && p && p.offsetParent && !p.closest('script, style, textarea, time, [data-lang-keep], .shout-panel')) out.push(s); } return out; }"""


def quiet(seen, ready):
    seen.wait_for_timeout(ready)
    try:
        seen.wait_for_load_state("networkidle", timeout=12000)
    except Exception:
        pass
    seen.wait_for_timeout(250)


def same(seen, address, ready=500):
    """What differs between a page switched from English to Polish in place and the same page opened in Polish; in the panel,
    whose cards load in their own time, what was left in English."""
    seen.goto(site + address + "&lang=en")
    if "action=admin" in address or "action=settings" in address:
        assert seen.evaluate("document.documentElement.dataset.user").startswith("panel-"), address + " is not a page of the panel"
    quiet(seen, ready)
    seen.evaluate("window.stoi = 1")
    english = set(seen.evaluate(WORDS))
    switch(seen, "pl")
    quiet(seen, 200 if seen is page else 700)
    live, stayed = seen.evaluate(WORDS), seen.evaluate("window.stoi === 1")
    seen.goto(site + address + "&lang=pl")
    quiet(seen, ready)
    fresh = seen.evaluate(WORDS)
    if seen is not page:
        return stayed, sorted((set(live) & english) - set(fresh))
    return stayed, sorted(set(live) ^ set(fresh))


change("INSERT INTO index_hashes (info_hash, name, last_seen, meta_status) VALUES (?, 'Some.Film.2019.1080p.BluRay.PLSUB', NOW(), 'done')", "%040x" % 0x2b0)
_lib.catalogue()
odd = {}
for address in ("?action=home", "?action=info", "?action=tags", "?action=search", "?action=account", "?action=favourites", "?action=transparency", "?action=terms", "?action=check", "?action=stats"):
    stayed, differ = same(page, address)
    if not stayed or differ:
        odd[address] = (stayed, differ[:8])
        print("     ", address, stayed, differ)
check("a public page switched in place reads as one opened in the other language", odd == {}, odd)

page.goto(site + "?action=tags&lang=en")
page.wait_for_timeout(500)
switch(page, "pl")
now = dict(page.evaluate("[...document.querySelectorAll('.tags-group:not(.tags-mine) a[data-id]')].map(a => [a.dataset.id, a.dataset.s])"))
polish = {htmllib.unescape(a): htmllib.unescape(b) for a, b in re.findall(r'data-id="([^"]+)" data-s="([^"]*)"', ann.page("?action=tags&lang=pl")[1])}
wrong = [(k, v, polish.get(k)) for k, v in now.items() if polish.get(k) != v]
check("the tags page is searched in the language it is read in", len(now) > 20 and wrong == [], wrong[:5])
box = page.locator("#tags-page-q")
one = page.evaluate("(() => { const a = [...document.querySelectorAll('.tags-group:not(.tags-mine) a[data-id]')].find(a => /[ąćęłńóśźż]/i.test(a.firstChild.nodeValue)); return a ? [a.dataset.id, a.firstChild.nodeValue.trim()] : null; })()")
box.fill(one[1])
page.wait_for_timeout(200)
check("… a Polish name typed there finds its tag", page.evaluate("(id) => [...document.querySelectorAll('.tags-group:not(.tags-mine) a[data-id]')].some(a => a.dataset.id === id && a.offsetParent)", one[0]), one)

page.goto(site + "?action=search&lang=en")
page.wait_for_selector("#search-filters .sf-more")
if page.locator(".sf-more").get_attribute("aria-expanded") != "true":
    page.click(".sf-more")
chosen = page.evaluate("""() => { const host = document.getElementById('search-filters'); const b = [...host.querySelectorAll('.sf-tag')].find(b => b.offsetParent && /^[a-z]/i.test(b.dataset.id) && b.closest('.sf-group')); b.click(); return b.dataset.id; }""")
share = page.locator("#search-share").inner_text() or page.locator("#search-share").get_attribute("aria-label")
switch(page, "pl")
want = {c["id"]: c["l"] for c in json.loads(htmllib.unescape(re.search(r'data-catalog="([^"]*)"', ann.page("?action=search&lang=pl")[1])[1]))}
names = dict(page.evaluate("[...document.querySelectorAll('#search-filters .sf-tag')].map(b => [b.dataset.id, b.firstChild.nodeValue])"))
bad = [(k, v, want[k]) for k, v in names.items() if k in want and v != want[k]]
check("the names of the filters follow", len(names) > 20 and bad == [], bad[:5])
check("… what was picked stays picked", page.evaluate("(id) => document.querySelector(`#search-filters .sf-tag[data-id=\"${id}\"]`).getAttribute('aria-pressed')", chosen) == "true" and page.locator(".sf-active .sf-chip").count() == 1)
after = page.locator("#search-share").inner_text() or page.locator("#search-share").get_attribute("aria-label")
check("… and so does the Share button that stands among them", after != share and after == "Udostępnij", (share, after))

page.goto(site + "?action=report&lang=en")
page.wait_for_timeout(400)
field = page.locator("#report-form textarea:visible, #report-form input[type=text]:visible").first
field.click()
page.keyboard.type("Something half written")
typed = page.evaluate("document.activeElement.value")
context.set_offline(True)
switch(page, "pl", wait=False)
page.wait_for_selector(".site-toast")
check("without a connection the page stays as it was, with what was typed, and says so", page.evaluate("document.documentElement.lang") == "en" and page.evaluate("document.activeElement && [...document.querySelectorAll('textarea, input')].some(f => f.value === %s)" % json.dumps(typed))
      and "still here" in page.locator(".site-toast").inner_text() and not page.evaluate("document.documentElement.hasAttribute('data-lang-swapping')"), page.locator(".site-toast").inner_text())
context.set_offline(False)
page.click(".site-toast-undo")
page.wait_for_function("document.documentElement.lang === 'pl'")
check("… 'Try again' changes the language and leaves the text", page.evaluate("[...document.querySelectorAll('textarea, input')].some(f => f.value === %s)" % json.dumps(typed)))

page.goto(site + "?action=info&lang=en")
page.route(re.compile(r"lang=pl"), lambda r: r.fulfill(status=500, body="no") if r.request.headers.get("x-lang-swap") else r.continue_())
switch(page, "pl", wait=False)
page.wait_for_function("document.documentElement.lang === 'pl'")
check("a swap that fails on a page with nothing typed is an ordinary visit", "lang=pl" in page.url)
page.unroute(re.compile(r"lang=pl"))

page.goto(site + "?action=account&lang=en")
page.wait_for_function("!/Loading…/.test(document.body.innerText)")
page.wait_for_timeout(300)
before = page.evaluate(WORDS)
kept = context.cookies()
context.clear_cookies()
switch(page, "pl", wait=False)
page.wait_for_selector(".site-toast")
page.wait_for_timeout(200)
words = page.evaluate(WORDS)
check("a page of somebody whose session has ended is not mixed with a guest's", page.evaluate("document.documentElement.lang") == "en" and not set(before) - set(words) and "ign in" in page.locator(".site-toast").inner_text(), (sorted(set(before) - set(words))[:6], page.locator(".site-toast").inner_text()))
context.add_cookies(kept)

page.goto(site + "?action=info&lang=en")
page.route(re.compile(r"lang=pl"), lambda r: (page.wait_for_timeout(0), r.continue_()))
seen = page.evaluate("""() => new Promise((done) => { const a = document.querySelector("a.lang-opt[hreflang='pl']"); a.click(); const g = a.closest('[role=group]');
    done([a.hasAttribute('data-wait'), g.getAttribute('aria-busy'), getComputedStyle(a).cursor]); })""")
page.wait_for_function("document.documentElement.lang === 'pl'")
check("while it waits, the language pressed shows it", seen == [True, "true", "progress"] and page.locator("[data-wait], [aria-busy=true]").count() == 0, seen)
page.unroute(re.compile(r"lang=pl"))

told = page.evaluate("""() => { const T = window.t; const k = Object.keys(window.I18N_DICT ? Object.values(window.I18N_DICT)[0] : {}).find(k => /:name\\b/.test(T(k)) && /:n\\b/.test(T(k))); return [k, T(k), T(k, { name: 'List :n and :count', n: 7, count: 8 })]; }""")
check("a name that reads like a placeholder stays as it is", told[0] and "List :n and :count" in told[2], told)
check("no script broke on the public pages", page.errors == [], page.errors)

owner = _lib.Browser(site).sign_in()
panel = _lib.window(owner)
panel.set_default_timeout(45000)
odd = {}
for address in ("?action=admin", "?action=admin-whitelist", "?action=admin-index", "?action=admin-users", "?action=admin-tags", "?action=admin-images", "?action=admin-moderation", "?action=admin-backups", "?action=settings", "?action=admin-traffic"):
    stayed, differ = same(panel, address)
    if not stayed or differ:
        odd[address] = (stayed, differ[:8])
        print("     ", address, stayed, differ)
check("a page of the panel switched in place reads as one opened in the other language", odd == {}, odd)

panel.goto(site + "?action=settings&lang=en")
panel.wait_for_function("window.SettingsSave")
panel.wait_for_timeout(500)
panel.evaluate("document.querySelector('[name=site_name]').scrollIntoView()")
panel.fill("[name=site_name]", "Half changed")
panel.context.set_offline(True)
switch(panel, "pl", wait=False)
panel.wait_for_selector(".session-expired-bar")
check("changes in Settings wait where they are when the language cannot be changed", panel.input_value("[name=site_name]") == "Half changed" and "still here" in panel.locator(".session-expired-bar").inner_text())
panel.context.set_offline(False)
panel.click(".session-expired-bar button")
panel.wait_for_function("document.documentElement.lang === 'pl'")
check("… and stay after it was", panel.input_value("[name=site_name]") == "Half changed" and panel.locator(".session-expired-bar").count() == 0)

panel.evaluate("document.getElementById('ip-drop').scrollIntoView()")
panel.set_input_files("#ip-file", files=[{"name": "nothing.zip", "mimeType": "application/zip", "buffer": b"PK\x05\x06" + b"\0" * 18}])
panel.evaluate("window.mowi = []; new MutationObserver(() => window.mowi.push([document.querySelector('#ip-drop .ipl-drop-main').textContent, document.getElementById('ip-drop').classList.contains('is-sending')])).observe(document.getElementById('ip-drop'), { subtree: true, childList: true, characterData: true, attributes: true })")
panel.click("#ip-upload")
panel.locator(".modal.show input[type=password]").fill(_lib.ADMIN_PASS)
panel.locator(".modal.show .btn-primary, .modal.show .modal-footer .btn:last-child").first.click()
panel.wait_for_function("window.mowi.length > 2 && !document.getElementById('ip-drop').classList.contains('is-sending')")
heard = panel.evaluate("window.mowi")
check("sending a package says how far it is, and gives the box back", any(s and re.search(r"\d+%|Sprawdzanie", w) for w, s in heard) and "nothing.zip" in panel.locator("#ip-drop .ipl-drop-main").inner_text(), heard[:6])
check("no script broke in the panel", panel.errors == [], panel.errors)
_lib.finish()
