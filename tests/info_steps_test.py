"""The arrows of the Info window: to the torrents beside this one in the list it was opened from, on to the next page, and never past words nobody has sent."""
import _lib
from _lib import account, change, check, settings

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, tracker_mode="blacklist", fav_enabled=1, comments_enabled=1, rate_limit_index_search=0, info_steps=1)
BASE = _lib.site()
H = ["e5" * 19 + "%02x" % n for n in range(32)]
for n, h in enumerate(H):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders) VALUES (?, ?, 'done', NOW(), ?)", h, "Torrent %02d" % n, 100 - n)
_lib.catalogue()
who = account("st_all", ["index.view", "index.browse", "index.search", "index.magnet", "favourites.use", "comment.view", "comment.post", "content.view"])
for n in (4, 5, 6):
    change("INSERT INTO user_favourites (user_id, info_hash, created_at) VALUES (?, ?, NOW() - INTERVAL ? MINUTE)", who, H[n], n)
browser = _lib.Browser(BASE).member("st_all")
me = _lib.window(browser, 1300)
if me is None:
    _lib.stop(77, "SKIP no Playwright here")
title = lambda: me.inner_text("#info-title").strip()
asked = []
me.on("request", lambda r: asked.append(r.url[-40:]) if "index_info&" in r.url else None)
leads = lambda: [b.get_attribute("aria-disabled") == "false" for b in me.locator("#info-steps [data-step]").all()]
press = lambda dir: me.click("#info-steps [data-step='%d']" % dir)


def shows(n):
    me.wait_for_function("(name) => document.getElementById('info-title').textContent.trim() === name && document.querySelector('#info-body .info-strip')", arg="Torrent %02d" % n)
    return "hash=" + H[n] in me.url or "action=search" not in me.url


me.goto(BASE + "?action=search&per_page=15&sort=seeders:desc")
me.wait_for_selector("#search-body tr")
me.click("#search-body tr >> nth=0 >> .search-act-info")
shows(0)
length = me.evaluate("history.length")
check("the first torrent of all has only a next one", leads() == [False, True], leads())
me.dispatch_event("#info-steps [data-step='-1']", "click")
me.wait_for_timeout(300)
check("… and the other arrow does nothing", title() == "Torrent 00")
press(1)
check("the arrow opens the next torrent, with its address and no new step in the history", shows(1) and me.evaluate("history.length") == length and leads() == [True, True], (me.url, leads()))
check("the arrow keeps the keyboard", me.evaluate("document.activeElement.dataset.step") == "1")
me.keyboard.press("ArrowRight")
check("so does the key", shows(2))
me.keyboard.press("ArrowLeft")
check("… both ways", shows(1))
asked.clear()
for _ in range(8):
    me.keyboard.press("ArrowRight")
check("a key held down asks only about the torrent it stops at", shows(9) and asked == [H[9]], asked)
for _ in range(5):
    me.keyboard.press("ArrowRight")
shows(14)
check("the last one of a page leads to the next page", leads() == [True, True])
me.keyboard.press("ArrowRight")
check("… where it opens the first", shows(15) and "page=2" in me.url and me.locator("#search-body tr").count() == 15, me.url)
me.keyboard.press("ArrowLeft")
check("… and back to the last one of the page before", shows(14) and "page=2" not in me.url, me.url)
me.keyboard.press("Escape")
me.wait_for_selector("#info-overlay", state="hidden")
check("closed, the reader stands at the row they came to", me.evaluate("document.activeElement.dataset.infoHash") == H[14] and "hash=" not in me.url)
me.click("#search-body tr >> nth=1 >> .search-act-info")
shows(1)
for n in (2, 3, 4):
    press(1)
    shows(n)
me.go_back()
me.wait_for_timeout(500)
check("Back leads to the list, not through every torrent on the way", "hash=" not in me.url and not me.is_visible("#info-overlay"), me.url)

me.goto(BASE + "?action=search&per_page=15&sort=seeders:desc&hash=" + H[3])
shows(3)
me.wait_for_selector("#info-steps:not([hidden])")
check("a window opened by an address has them as soon as its list is there", leads() == [True, True])
me.click("#info-comments summary")
me.wait_for_selector(".cm-compose textarea")
me.fill(".cm-compose textarea", "words nobody has sent")
me.keyboard.press("ArrowRight")
me.wait_for_timeout(400)
check("in a field the key moves the caret", title() == "Torrent 03")
press(1)
me.wait_for_selector(".draft-ask")
check("an arrow asks before it leaves unsent words", title() == "Torrent 03")
me.click(".draft-keep")
me.evaluate("window.SiteLightbox.show([{ src: 'data:image/gif;base64,R0lGODlhAQABAAAAACw=' }], 0, null)")
me.evaluate("document.activeElement.blur()")
me.keyboard.press("ArrowRight")
me.wait_for_timeout(400)
check("over the window a picture has the keys", title() == "Torrent 03" and me.locator(".draft-ask").count() == 0)
me.keyboard.press("Escape")
check("… and Escape closes the picture alone", me.is_visible("#info-overlay") and not me.is_visible(".shout-lightbox"))

me.goto(BASE + "?action=search&per_page=15&sort=seeders:desc&hash=" + H[3])
shows(3)
me.wait_for_selector("#info-steps:not([hidden])")
SWIPE = """([from, to, down]) => { const box = document.querySelector('#info-body .info-strip'), at = (x, y) => new Touch({ identifier: 1, target: box, clientX: x, clientY: y });
    box.dispatchEvent(new TouchEvent('touchstart', { bubbles: true, touches: [at(from, 300)], changedTouches: [at(from, 300)] }));
    box.dispatchEvent(new TouchEvent('touchend', { bubbles: true, touches: [], changedTouches: [at(to, 300 + down)] })); }"""
me.evaluate(SWIPE, [500, 300, 10])
check("a finger drawn to the left brings the next one", shows(4))
me.evaluate(SWIPE, [300, 500, 10])
check("… to the right the one before", shows(3))
me.evaluate(SWIPE, [500, 380, 200])
me.wait_for_timeout(400)
check("… and down the window it only scrolls", title() == "Torrent 03")

me.goto(BASE + "?action=account#favourites")
me.wait_for_selector(".pf-row .pf-info")
order = [H.index(b.get_attribute("data-info-hash")) for b in me.locator(".pf-row .pf-info").all()]
me.click(".pf-row .pf-info >> nth=0")
shows(order[0])
press(1)
check("favourites have the arrows too, and end where they end", shows(order[1]) and leads() == [True, True] and sorted(order) == [4, 5, 6])
press(1)
shows(order[2])
check("… the last has no next one", leads() == [True, False])
me.evaluate("(h) => window.TorrentInfo.open(h)", H[20])
shows(20)
check("a torrent that is in no list of the page has none", not me.is_visible("#info-steps"))
settings(info_steps=0)
me.goto(BASE + "?action=search&per_page=15&sort=seeders:desc&hash=" + H[3])
shows(3)
me.keyboard.press("ArrowRight")
me.wait_for_timeout(400)
check("switched off, there are no arrows and no keys", me.locator("#info-steps").count() == 0 and title() == "Torrent 03")
check("nothing broke on the way", me.errors == [], me.errors)
_lib.finish()
