"""The bell of a torrent nobody shares: where it is offered, that the one who waits is told once when somebody shares it again, and nothing about what may not be shown."""
import _lib
from _lib import account, change, check, php, rows, settings, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, tracker_mode="blacklist", fav_enabled=1, fav_bell_max=50, index_poll_minutes=30,
         index_block_on=1, index_block_words="unshowable")
BASE = _lib.site()
QUIET, ZERO, ALIVE, LISTED, BANNED, HIDDEN, GONE, STRANGE = ("be" * 19 + "0%d" % n for n in range(1, 9))
for h, name, seeders, hours in ((QUIET, "A quiet torrent", 3, 48), (ZERO, "A torrent with nobody", 0, 0), (ALIVE, "A torrent alive", 5, 3), (BANNED, "One to be banned", 2, 90), (HIDDEN, "Something plain", 2, 90)):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders, last_seen) VALUES (?, ?, 'done', NOW(), ?, NOW() - INTERVAL ? HOUR)", h, name, seeders, hours)
change("INSERT INTO whitelist (info_hash, name, source, scrape_seeders, scraped_at) VALUES (?, 'A registered torrent', 'admin', 0, NOW())", LISTED)
RIGHTS = ["index.view", "index.browse", "index.search", "index.magnet", "favourites.use"]
ann, bob = account("fb_ann", RIGHTS + ["whitelist.view"]), account("fb_bob", RIGHTS)
account("fb_cat", ["index.view", "index.browse"])
one, two, three = (_lib.Browser(BASE).member(n) for n in ("fb_ann", "fb_bob", "fb_cat"))
said = lambda who, h: who.call("index_info&hash=" + h)[1].get("bell", "no answer")
ring = lambda who, h, on=True: who.post("user_favourites", {"op": "bell", "hash": h, "on": on})
look = lambda: int(php("require_once 'includes/favourites.php'; $cfg = getSettings($db, true); $GLOBALS['cfg'] = $cfg; echo favBellTick($db, $cfg);"))
poll = lambda *seen: php("indexUpsertBatch($db, $data, 3, 10);", [[h, n, 0, 0] for h, n in seen])
told = lambda uid: [(n["title"], n["link"]) for n in rows("SELECT title, link FROM user_notifications WHERE user_id = ? AND type = 'fav_back' ORDER BY id", uid)]
waits = lambda uid, h: value("SELECT bell FROM user_favourites WHERE user_id = ? AND info_hash = ?", uid, h)

check("a torrent the tracker has not named for long, one with a zero and a registered one with nobody have a bell; one that is shared has none",
      [said(one, h) for h in (QUIET, ZERO, LISTED, ALIVE)] == [False, False, False, None], [said(one, h) for h in (QUIET, ZERO, LISTED, ALIVE)])
php("indexStateUpdate(function (array &$s) { $s['last_poll_at'] = time() - 46 * 3600; return true; });")
check("while the tracker does not answer nothing goes quiet", said(one, QUIET) is None and said(one, ZERO) is False)
php("indexStateUpdate(function (array &$s) { $s['last_poll_at'] = time(); return true; });")
check("nor has anything for a member without favourites", said(three, QUIET) is None and ring(three, QUIET)[0] == 403)
code, r = ring(one, QUIET)
check("pressed, it waits, and the torrent is a favourite", code == 200 and r["bell"] is True and r["on"] is True and said(one, QUIET) is True and waits(ann, QUIET) == 2)
check("one somebody shares cannot be waited for", ring(one, ALIVE)[0] == 409 and ring(one, ALIVE)[1]["error"] == "alive" and waits(ann, ALIVE) is None)
check("neither can one nobody has ever seen, or a registered one behind the back of the whitelist", [ring(two, h)[1].get("error") for h in (STRANGE, LISTED)] == ["hash_unknown", "hash_unknown"])
settings(fav_bell_max=1)
code, r = ring(one, ZERO)
check("no more than the owner allows", code == 409 and (r["error"], r["limit"]) == ("bell_limit", 1) and waits(ann, ZERO) is None and ring(one, QUIET)[0] == 200)
settings(fav_bell_max=50)
own = lambda: {r["info_hash"]: r.get("bell") for r in one.call("user_favourites")[1]["rows"]}
one.post("user_favourites", {"op": "add", "hash": ALIVE})
check("the list of favourites says which ones wait", own() == {QUIET: True, ALIVE: None}, own())

check("while nothing changes nobody is told", look() == 0 and told(ann) == [])
poll((ALIVE, 6), (QUIET, 1))
check("named by the tracker again, it is told once, with a link, and the bell goes off", look() == 1 and told(ann) == [("Shared again: A quiet torrent", "?action=search&hash=" + QUIET)] and waits(ann, QUIET) == 0 and look() == 0, told(ann))
for h in (ZERO, LISTED, BANNED, HIDDEN):
    ring(one, h)
ring(two, ZERO)
change("INSERT INTO user_favourites (user_id, info_hash) VALUES (?, ?)", ann, GONE)
check("one the catalogue has let go of can be waited for by those who have it", ring(one, GONE)[0] == 200 and waits(ann, GONE) == 2)
change("INSERT INTO banned_hashes (info_hash, name) VALUES (?, 'x')", BANNED)
change("UPDATE index_hashes SET name = 'Something unshowable' WHERE info_hash = ?", HIDDEN)
change("UPDATE index_hashes SET last_seeders = 2 WHERE info_hash = ?", ZERO)
change("UPDATE whitelist SET scrape_seeders = 4, scraped_at = NOW() + INTERVAL 2 SECOND WHERE info_hash = ?", LISTED)
change("UPDATE user_favourites SET bell_at = bell_at - INTERVAL 5 SECOND")
poll((BANNED, 9), (HIDDEN, 9), (GONE, 1))
n = look()
check("a count that was zero, a registered one and one that had left the index: each to whoever waits", n == 4 and {t for t, _ in told(ann)[1:]} == {"Shared again: A torrent with nobody", "Shared again: A registered torrent", "Shared again: " + GONE}
      and [t for t, _ in told(bob)] == ["Shared again: A torrent with nobody"], (n, told(ann), told(bob)))
check("about a banned or a hidden one there is no word, and it waits on", waits(ann, BANNED) == 2 and waits(ann, HIDDEN) == 2)
change("DELETE FROM banned_hashes WHERE info_hash = ?", BANNED)
check("… until it may be shown", look() == 1 and told(ann)[-1][0] == "Shared again: One to be banned")
change("UPDATE index_hashes SET name = 'Something plain' WHERE info_hash = ?", HIDDEN)
change("DELETE FROM user_group_members WHERE user_id = ?", ann)
check("a member who has lost the right hears nothing", look() == 0 and waits(ann, HIDDEN) == 2)

change("UPDATE index_hashes SET last_seen = NOW() - INTERVAL 3 DAY WHERE info_hash = ?", QUIET)
me = _lib.window(two, 1300)
if me is None:
    _lib.skip("the page", "no Playwright here")
else:
    me.goto(BASE + "?action=search&hash=" + QUIET)
    me.wait_for_selector("#info-acts .fav-bell")
    me.click("#info-acts .fav-bell")
    me.wait_for_selector("#info-acts .fav-bell[aria-pressed=true]")
    check("one press on the bell lights the star too", me.get_attribute("#info-acts .fav-star", "data-on") == "1" and waits(bob, QUIET) == 2)
    me.goto(BASE + "?action=account#favourites")
    me.wait_for_selector(".pf-row .fav-bell[aria-pressed=true]")
    check("it is in the list of favourites", me.locator(".pf-row .fav-bell").count() == 1)
    me.goto(BASE + "?action=search&hash=" + QUIET)
    me.wait_for_selector("#info-acts .fav-bell[aria-pressed=true]")
    me.click("#info-acts .fav-star")
    me.wait_for_selector("#info-acts .fav-bell[aria-pressed=false]")
    check("without the star there is nothing to wait for", waits(bob, QUIET) is None)
    check("nothing broke on the way", me.errors == [], me.errors)
settings(fav_bell_max=0)
check("switched off, there are no bells", said(two, QUIET) is None and ring(two, QUIET)[0] == 403 and look() == 0)
_lib.finish()
