"""The account page asks for a list when its tab is opened, not before; the numbers on the tabs come with the page.  python tests/account_tabs_test.py"""
import re

import _lib
from _lib import account, change, check, php, settings, value

BASE = _lib.site()
settings(users_enabled=1, pm_enabled=1, friends_enabled=1, profiles_enabled=1, directory_enabled=1, lists_enabled=1, lists_public_enabled=1, rep_enabled=1, fav_enabled=1, fav_public_enabled=1,
         wl_submitter_public=1, pm_who="all", wl_allow_description=1, whitelist_public_enabled=1, whitelist_submit_mode="users", tracker_mode="whitelist")
ANN, BEA, GONE = account("at_ann"), account("at_bea"), account("at_gone")
change("UPDATE users SET status = 'disabled' WHERE id = ?", GONE)
for one in (BEA, GONE):
    change("INSERT INTO user_friends (user_id, friend_id, status) VALUES (?, ?, 'pending')", one, ANN)
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket) VALUES (?, 'A film', 'admin', '', '')", "ab" * 20)
change("INSERT INTO user_favourites (user_id, info_hash) VALUES (?, ?)", ANN, "ab" * 20)
ann = _lib.Browser(BASE).member("at_ann")
_, sent = _lib.Browser(BASE).member("at_bea").post("user_messages", {"op": "send", "to": "at_ann", "body": "Hello", "format": "bbcode"})
badge = lambda html, name: re.search(r'id="%s"( hidden)?>(\d*)<' % name, html).groups()
html = ann.page("?action=account")[1]
_, people = ann.call("user_people&view=incoming")
check("the page says how many requests and messages wait", badge(html, "pe-incoming") == (None, "1") and people["counts"]["incoming"] == 1 and badge(html, "pm-unread") == (None, "1"),
      (badge(html, "pe-incoming"), people["counts"], badge(html, "pm-unread"), sent))
check("… and nothing where there are none", badge(_lib.Browser(BASE).member("at_bea").page("?action=account")[1], "pe-incoming") == (" hidden", ""))

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    print("SKIP the half in a browser: no Playwright here")
    _lib.finish()

TABS = {"favourites": "user_favourites", "votes": "user_votes", "descriptions": "user_descriptions", "uploads": "user_uploads", "lists": "user_lists", "messages": "user_messages", "people": "user_people", "members": "user_directory"}
with sync_playwright() as play:
    chrome = play.chromium.launch()
    faults, asked = [], []
    seen = chrome.new_context(viewport={"width": 1300, "height": 900}, reduced_motion="reduce", bypass_csp=True)
    seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in ann.cookies()])

    def window(address):
        one = seen.new_page()
        one.set_default_timeout(15000)
        one.on("pageerror", lambda x: faults.append(str(x)[:300]))
        one.on("request", lambda r: asked.append(re.sub(r"^.*endpoint=", "", r.url)) if "endpoint=" in r.url else None)
        asked.clear()
        one.goto(BASE + address)
        one.wait_for_load_state("networkidle")
        return one

    def after(one, do):
        asked.clear()
        do()
        one.wait_for_timeout(250)
        one.wait_for_load_state("networkidle")
        return [a.split("&")[0] for a in asked if a.split("&")[0] in TABS.values()]

    me = window("?action=account")
    check("the overview asks for no list", not [a for a in asked if a.split("&")[0] in TABS.values()], asked)
    tab = lambda name: me.click('#acc-tabs [data-pane="%s"]' % name)
    first = {name: after(me, lambda: tab(name)) for name in TABS}
    check("a tab opened for the first time asks once for its own list", first == {name: [endpoint] for name, endpoint in TABS.items()}, first)
    tab("favourites")
    check("… and shows it", "A film" in me.inner_text("#acc-pane-favourites"), me.inner_text("#acc-pane-favourites"))
    again = {name: after(me, lambda: tab(name)) for name in TABS}
    check("opened again it is there without asking, and only the messages look what is new", again == {name: ["user_messages"] if name == "messages" else [] for name in TABS}, again)
    tab("overview")
    star = "document.dispatchEvent(new CustomEvent('favourites:changed', { detail: { hash: '%s', on: false } }))" % ("ab" * 20)
    check("a star changed elsewhere asks for nothing while the list is out of sight", after(me, lambda: [me.evaluate(star), me.evaluate(star)]) == [], asked)
    check("… and the list is fresh when it is opened", after(me, lambda: tab("favourites")) == ["user_favourites"], asked)
    check("… or at once where it is on the screen", after(me, lambda: me.evaluate(star)) == ["user_favourites"], asked)
    me.close()
    for name in ("lists", "people", "members", "messages"):
        one = window("?action=account#" + name)
        got = [a.split("&")[0] for a in asked if a.split("&")[0] in TABS.values()]
        check("an address that names the tab #%s opens it with its list, asked for once" % name, got == [TABS[name]] and one.is_visible("#acc-pane-" + name), got)
        one.close()
    talk = lambda one: one.wait_for_function("() => document.getElementById('pm-thread').innerText.includes('Hello') && document.getElementById('pm-threads').innerText.includes('at_bea')", timeout=8000) is not None
    one = window("?action=account#messages:at_bea")
    check("an address that names a person opens the conversation beside the list of them all", talk(one))
    one.close()
    one = window("?action=account")
    after(one, lambda: one.evaluate("location.hash = '#messages:at_bea'"))
    check("… also when the page is open already and the messages were never looked at", talk(one))
    one.close()
    change("UPDATE users SET fav_public = 1 WHERE id = ?", ANN)
    one = window("?action=u&name=at_ann")
    check("a profile has no tabs: its lists come by themselves", [a.split("&")[0] for a in asked if a.split("&")[0] in TABS.values()] != [] and "A film" in one.inner_text("body"), asked)
    check("nothing broke on the way", faults == [], faults)
    chrome.close()
_lib.finish()
