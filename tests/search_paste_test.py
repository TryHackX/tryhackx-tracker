"""A magnet link or a hash given to the search: the torrent in it is listed and its window opens. One that is not here is said not to be,
with the way to register it, and says no more than the Info window does."""
import base64
import urllib.parse

import _lib
from _lib import account, change, check, settings

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, tracker_mode="whitelist", whitelist_public_enabled=1, whitelist_submit_mode="users",
         index_block_on=1, index_block_words="unshowable", rate_limit_index_search=0)
BASE = _lib.site()
RIGHTS = ["index.view", "index.browse", "index.search", "index.magnet", "whitelist.view", "whitelist.add"]
H, LISTED, BANNED, HIDDEN, STRANGE = ("d7" * 19 + "0%d" % n for n in range(1, 6))
for one, name in ((H, "A torrent of the index"), (HIDDEN, "Something unshowable")):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders) VALUES (?, ?, 'done', NOW(), 3)", one, name)
change("INSERT INTO index_blocked (info_hash, name, word, allowed, created_at) VALUES (?, 'Something unshowable', 'unshowable', 0, NOW())", HIDDEN)
for one, name, banned in ((LISTED, "A registered torrent", 0), (BANNED, "A torrent taken away", 1)):
    change("INSERT INTO whitelist (info_hash, name, source, banned, scrape_seeders) VALUES (?, ?, 'admin', ?, 1)", one, name, banned)
magnet = lambda h: "magnet:?xt=urn:btih:" + h
base32 = lambda h: base64.b32encode(bytes.fromhex(h)).decode()


def ask(browser, text, more=""):
    code, body = browser.call("index_search&search=" + urllib.parse.quote(text) + more)[:2]
    return body if code == 200 else code


for name, rights in (("sp_all", RIGHTS), ("sp_no_hash", ["index.view", "index.browse", "index.search"]), ("sp_no_index", ["index.view"])):
    account(name, rights)
one, two, three = (_lib.Browser(BASE).member(n) for n in ("sp_all", "sp_no_hash", "sp_no_index"))

owner = _lib.Browser(BASE).sign_in()
building = lambda: (ask(one, "torrent index")["building"], owner.call("admin/fetch_index&search=torrent")[1]["building"], owner.call("admin/fetch_index")[1]["building"])
early = building()
_lib.catalogue()
check("until the index has been gone through once a search says that some torrents cannot be found yet", early == (True, True, False) and building() == (False, False, False), (early, building()))

ways = {"a magnet": magnet(H), "one with everything in front of the hash": "magnet:?dn=" + "Long%20name%20" * 20 + "&tr=udp%3A%2F%2Fx&xt=urn:btih:" + H.upper(),
        "one in base32": magnet(base32(H)) + "&dn=x", "a hash": H, "one in capitals": "  " + H.upper() + " ", "one in base32 alone": base32(H).lower(), "one with its label": "urn:btih:" + H}
said = {w: ask(one, text) for w, text in ways.items()}
check("the torrent in a link is found, however it is written", all([r["info_hash"] for r in s["rows"]] == [H] and s["named"] == {"hash": H, "known": True, "open": True} for s in said.values()),
      {w: (len(s["rows"]), s["named"]) for w, s in said.items()})
check("a filter that hides it does not make it a stranger", (lambda s: s["rows"] == [] and s["named"]["known"])(ask(one, magnet(H), "&seeders=50..")))
check("words are words, and a part of a hash is a part", ask(one, "torrent index")["named"] is None and ask(one, "torrent index")["rows"][0]["info_hash"] == H
      and ask(one, H[:39])["named"] is None and H in [r["info_hash"] for r in ask(one, H[:39])["rows"]])
gone = {n: ask(one, magnet(h)) for n, h in (("banned", BANNED), ("hidden by its name", HIDDEN), ("never seen", STRANGE))}
check("one that may not be shown is as unknown as one nobody has seen", all(s["rows"] == [] and s["named"]["known"] is False for s in gone.values()), {n: s["named"] for n, s in gone.items()})
check("a registered one is known to those who may see the whitelist", ask(one, LISTED)["named"]["known"] and not ask(two, LISTED)["named"]["known"])
check("a reader who is not shown hashes finds the one torrent, and not by a part of the hash",
      [r["name"] for r in ask(two, magnet(H))["rows"]] == ["A torrent of the index"] and "info_hash" not in ask(two, magnet(H))["rows"][0] and ask(two, H[:39])["rows"] == [])
check("without the right to the index there is no answer to either", [ask(three, magnet(h)) for h in (H, STRANGE)] == [403, 403])

me = _lib.window(one, 1300)
if me is None:
    _lib.skip("the page", "no Playwright here")
    _lib.finish()
else:
    def paste(page, text):
        page.evaluate("""(text) => { const box = document.getElementById('search-input'), d = new DataTransfer(); d.setData('text', text); box.focus();
            if (box.dispatchEvent(new ClipboardEvent('paste', { clipboardData: d, bubbles: true, cancelable: true }))) { box.value = text; box.dispatchEvent(new Event('input')); } }""", text)

    is_open = lambda: me.is_visible("#info-overlay")
    me.goto(BASE + "?action=search")
    me.wait_for_selector("#search-body tr")
    paste(me, ways["one with everything in front of the hash"])
    me.wait_for_selector("#info-overlay:not([hidden]) .info-strip")
    check("a pasted link opens its torrent", me.input_value("#search-input") == H and "A torrent of the index" in me.inner_text("#info-title") and "hash=" + H in me.url, me.url)
    me.keyboard.press("Escape")
    me.wait_for_selector("#info-overlay", state="hidden")
    check("… and behind the window is its row", me.locator("#search-body tr").count() == 1)
    me.click("#search-table th[data-sort=size]")
    me.wait_for_timeout(1800)
    check("another order does not open it again", not is_open())
    me.focus("#search-input")
    me.keyboard.press("Enter")
    me.wait_for_selector("#info-overlay:not([hidden]) .info-strip")
    check("Enter does", is_open())
    me.keyboard.press("Escape")
    me.goto(BASE + "?action=search&search=" + H)
    me.wait_for_selector("#search-body tr")
    me.wait_for_timeout(500)
    check("an address with a hash is a list, as it was", not is_open())
    given = magnet(STRANGE) + "&dn=A%20stranger&tr=udp%3A%2F%2Ftracker.example"
    paste(me, given)
    me.wait_for_selector("#search-note:not([hidden])")
    check("a torrent that is not here: no window, one sentence and the way to register it", not is_open() and me.locator("#search-note").inner_text().strip() == "This torrent is not here. Register it", me.locator("#search-note").inner_text())
    me.click("#search-note a")
    me.wait_for_selector("#wl-input")
    check("… which takes the whole link along", me.input_value("#wl-input") == given, me.input_value("#wl-input"))
    settings(tracker_mode="blacklist")
    me.goto(BASE + "?action=search")
    paste(me, magnet(STRANGE))
    me.wait_for_selector("#search-note:not([hidden])")
    check("a tracker that serves everything has nothing to register", me.locator("#search-note").inner_text().strip() == "This torrent is not here.")
    settings(search_paste_opens=0)
    paste(me, magnet(H))
    me.wait_for_selector("#search-body tr")
    me.wait_for_timeout(500)
    check("switched off, the torrent is only listed", me.locator("#search-body tr").count() == 1 and not is_open())
    _lib.php("@unlink(indexStateFile());")
    told = []
    for _ in range(2):
        me.goto(BASE + "?action=search")
        me.wait_for_selector("#search-body tr")
        told.append(me.locator("#search-hint").inner_text() if me.is_visible("#search-hint") else "")
        _lib.catalogue()
    check("… and the page does too", "being put in order" in told[0] and told[1] == "", told)
    check("nothing broke on the way", me.errors == [], me.errors)
    _lib.finish()
