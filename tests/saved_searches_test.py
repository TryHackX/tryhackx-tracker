"""Searches a member keeps: what may be kept, what a new name has to have, who is told what, and that one search says something once until it is read."""
import urllib.parse

import _lib
from _lib import account, change, check, php, rows, settings, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, tracker_mode="blacklist", facts_source="desc_name", index_block_on=1, index_block_words="unshowable",
         rate_limit_index_search=0, saved_search_max=20, saved_search_minutes=60, saved_search_mail=0)
BASE = _lib.site()
RIGHTS = ["index.view", "index.browse", "index.search", "index.magnet"]
ann, bob = account("ss_ann", RIGHTS + ["whitelist.view"], email="ss_ann@example.org", email_verified=1), account("ss_bob", RIGHTS)
one, two, guest = _lib.Browser(BASE).member("ss_ann"), _lib.Browser(BASE).member("ss_bob"), _lib.Browser(BASE)
guest.page("?action=search")
add = lambda who, query: who.post("saved_searches", {"op": "add", "query": query})
kept = lambda who: who.call("saved_searches")[1]["rows"]
serial = iter(range(1, 90000))
PHP = "require_once 'includes/mail.php'; require_once 'includes/tags.php'; require_once 'includes/savedsearch.php'; "


def comes(name, minutes=20, size=1 << 30, seeders=1, table="index_hashes"):
    """A torrent whose name has arrived so many minutes ago; returns its hash."""
    h = "%040x" % (0xabc << 100 | next(serial))
    if table == "whitelist":
        change("INSERT INTO whitelist (info_hash, name, source, total_size, created_at) VALUES (?, ?, 'admin', ?, NOW() - INTERVAL ? MINUTE)", h, name, size, minutes)
    else:
        change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders, total_size) VALUES (?, ?, 'done', NOW() - INTERVAL ? MINUTE, ?, ?)", h, name, minutes, seeders, size)
        php("require_once 'includes/facts.php'; require_once 'includes/tags.php'; indexCatalogSync($db, [$data[0]]); factsNameStore($db, [['info_hash' => $data[0], 'name' => $data[1]]]);", [h, name])
    return h


def look(since=30, seconds=20.0, forced=True):
    """The janitor's look at the names of the last so many minutes."""
    if forced:
        settings(saved_search_at=0, saved_search_from=value("SELECT CONCAT(NOW() - INTERVAL ? MINUTE, '||', NOW() - INTERVAL ? MINUTE)", since, since))
    return int(php(PHP + "$cfg = getSettings($db, true); $GLOBALS['cfg'] = $cfg; echo savedSearchTick($db, $cfg, (float)$data);", seconds))


notes = lambda uid, more="": rows("SELECT id, title, body, link, read_at FROM user_notifications WHERE user_id = ? AND type = 'saved_search' " + more + " ORDER BY id", uid)
finds = lambda i: {r["info_hash"] for r in rows("SELECT info_hash FROM saved_search_hits WHERE search_id = ?", i)}

check("a guest keeps nothing", guest.call("saved_searches")[0] == 401 and add(guest, "search=matrix")[0] == 401)
code, r = add(one, "tags=q%3A1080p&search=The%20Matrix&page=3&sort=size%3Adesc")
matrix = r["id"]
check("a search is kept with its words and filters, without the page and the order", code == 200 and [(k["query"], k["label"], k["found"]) for k in kept(one)] == [("search=the%20matrix&tags=q%3A1080p", "the matrix, 1080p", 0)], kept(one))
check("kept again it is still one", add(one, "search=the matrix&tags=q:1080p")[1]["id"] == matrix and len(kept(one)) == 1)
check("without a word or a filter there is nothing to keep", [add(one, q)[0] for q in ("", "search=ab", "search=" + "ab12" * 10, "desc=1", "sort=size:desc", "search=magnet:?xt=urn:btih:" + "ab" * 20)] == [400] * 6)
said = lambda who, q: who.call("index_search&" + q)[1].get("keep")
check("the search says whether it is kept", (said(one, "search=the%20matrix&tags=q:1080p") or {}).get("id") == matrix and (said(one, "search=matrix") or {}).get("id") == 0 and said(one, "sort=size:desc") is None and said(two, "search=the%20matrix&tags=q:1080p")["id"] == 0)
settings(saved_search_max=1)
code, r = add(one, "search=another")
check("no more than the owner allows", code == 409 and "one search" in r["error"], r)
settings(saved_search_max=20)
check("nobody touches somebody else's", two.post("saved_searches", {"op": "remove", "id": matrix})[0] == 200 and len(kept(one)) == 1 and two.call("index_search&saved=%d" % matrix)[0] == 404)

check("the first look only marks the place", (settings(saved_search_from="", saved_search_at=0), look(forced=False))[1] == 0 and value("SELECT value FROM settings WHERE `key` = 'saved_search_from'") != "")
right = [comes("Matrix.Reloaded.2003.1080p.BluRay.x264"), comes("The Matrix 1999 [1080p] WEB-DL")]
wrong = [comes("Matrix.Reloaded.2003.720p.BluRay"), comes("The.Mat.rix.1999.1080p"), comes("Another.Film.1999.1080p.BluRay"), comes("The.Matrix.1999.1080p.old", 45), comes("The.Matrix.unshowable.1080p.WEB")]
listed = comes("The Matrix Resurrections 2021 1080p", table="whitelist")
others = {q: add(two, "search=" + urllib.parse.quote(q))[1]["id"] for q in ("matrix", "pokemon", "top gear uk", "c++ primer", "of the")}
size = add(two, "search=matrix&size=2GB..")[1]["id"]
accent, uk, cpp, ofthe = comes("Pokémon Detective Pikachu 2019 1080p"), comes("Top.Gear.UK.S01E01.720p"), comes("C++ Primer 5th Edition PDF"), comes("Lord.of.the.Rings.2001.1080p", size=5 << 30)
comes("Top.Gear.Ukraine.S01E01.720p"), comes("C Primer Plus PDF")
told = look()
check("a name with every word and what the filters ask for", finds(matrix) == {*right, listed}, (finds(matrix), told))
check("… a longer word begins one, an accent does not matter, a short word is a whole one", (finds(others["pokemon"]), finds(others["top gear uk"]), finds(others["c++ primer"]), finds(others["of the"])) == ({accent}, {uk}, {cpp}, {ofthe}))
check("… and the whitelist is for those who may see it", listed not in finds(others["matrix"]) and set(right) <= finds(others["matrix"]) and finds(size) == set())

note = notes(ann)
check("one notification for the search, with how many there are and their names", len(note) == 1 and note[0]["title"] == "3 new torrents for: the matrix, 1080p" and "Matrix.Reloaded.2003.1080p.BluRay.x264" in note[0]["body"] and note[0]["link"] == "?action=search&saved=%d" % matrix, note)
check("the same names are not new twice", look() == 0 and len(notes(ann)) == 1)
fresh = comes("The.Matrix.1999.REMASTERED.1080p.BluRay")
look()
check("the next ones are counted in the same one, in silence", [(n["id"], n["title"], n["read_at"]) for n in notes(ann)] == [(note[0]["id"], "4 new torrents for: the matrix, 1080p", None)], notes(ann))
check("the list shows it as not looked at", [(k["found"], k["fresh"]) for k in kept(one)] == [(4, True)])
code, page = one.call("index_search&saved=%d" % matrix)
check("the page of the search shows what it has found, the newest first, and calls it by its name",
      code == 200 and page["rows"][0]["info_hash"] == fresh and {r["info_hash"] for r in page["rows"]} == {*right, listed, fresh} and page["saved"] == {"label": "the matrix, 1080p", "query": "search=the%20matrix&tags=q%3A1080p"}, page.get("saved"))
check("… and then it is read", notes(ann, "AND read_at IS NULL") == [] and kept(one)[0]["fresh"] is False)
change("UPDATE saved_search_hits SET found_at = found_at - INTERVAL 1 HOUR")
comes("Matrix.Revolutions.2003.1080p.BluRay")
look()
check("after that a new one tells only about what is new", [n["title"] for n in notes(ann, "AND read_at IS NULL")] == ["A new torrent for: the matrix, 1080p"], notes(ann))
check("nothing before its time", (settings(saved_search_at=value("SELECT UNIX_TIMESTAMP()")), comes("Matrix.Again.2003.1080p.BluRay"), look(forced=False))[2] == 0)

was = len(finds(others["matrix"]))
change("DELETE FROM user_group_members WHERE user_id = ?", bob)
check("without the right to search a member can still take away what is theirs, and add nothing", add(two, "search=another")[0] == 403 and two.post("saved_searches", {"op": "remove", "id": size})[0] == 200 and len(kept(two)) == 5)
comes("Matrix.Yet.Again.2003.1080p.BluRay")
look()
check("a member who may not search any more hears nothing", len(finds(others["matrix"])) == was)
change("DELETE FROM saved_searches WHERE user_id = ?", bob)

change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders) SELECT SHA1(CONCAT('many', seq)), CONCAT('Crowd ', seq), 'done', NOW() - INTERVAL 15 MINUTE, 1 FROM seq_1_to_6000")
for end in ("MIN", "MAX"):
    change("UPDATE index_hashes SET name = CONCAT(name, ' matrix 1080p') WHERE info_hash = ?", value("SELECT %s(info_hash) FROM index_hashes WHERE name LIKE 'Crowd %%'" % end))
php("require_once 'includes/facts.php'; require_once 'includes/tags.php'; $st = $db->query(\"SELECT info_hash, name FROM index_hashes WHERE name LIKE 'Crowd % matrix%'\"); factsNameStore($db, $st->fetchAll());")
_lib.catalogue()
crowd = {r["info_hash"] for r in rows("SELECT info_hash FROM index_hashes WHERE name LIKE 'Crowd % matrix%'")}
look(seconds=0.0)
mark = value("SELECT value FROM settings WHERE `key` = 'saved_search_from'")
half = len(finds(matrix) & crowd)
look(seconds=0.0, forced=False)
check("they are looked at in portions, and the next minute goes on where this one stopped", mark.count("|") == 2 and mark.split("|")[1] != "" and half == 1 and crowd <= finds(matrix) and value("SELECT value FROM settings WHERE `key` = 'saved_search_from'").split("|")[1] == "", (mark, half))

check("no mail unless the owner allows it", one.post("saved_searches", {"op": "mail", "id": matrix, "on": True})[0] == 403 and one.call("saved_searches")[1]["mail"] is False)
settings(saved_search_mail=1)
r = one.post("saved_searches", {"op": "mail", "id": matrix, "on": True})[1]
check("a member asks for it, search by search", r["mail"] is True and r["rows"][0]["mail"] is True)
before = len(_lib.mails("ss_ann@example.org"))
look()
letters = _lib.mails("ss_ann@example.org")[before:]
look()
check("one mail a day, about everything they have found", len(letters) == 1 and len(_lib.mails("ss_ann@example.org")) == before + 1 and "saved=%d" % matrix in letters[0]["text"] and "for: the matrix, 1080p" in letters[0]["text"], [m["text"] for m in letters])

me = _lib.window(one, 1300)
if me is None:
    _lib.skip("the page", "no Playwright here")
else:
    me.goto(BASE + "?action=search")
    me.wait_for_selector("#search-body tr")
    check("nothing asked for, nothing to keep; the list is there and folded", not me.is_visible("#search-save") and me.inner_text("#search-saved summary").strip() == "Saved searches (1)")
    me.fill("#search-input", "gear")
    me.wait_for_selector("#search-save:not([hidden])")
    me.click("#search-save")
    me.wait_for_selector("#search-save[aria-pressed=true]")
    check("one press keeps the search on the page", me.inner_text("#search-save").strip() == "You hear about new ones" and me.inner_text("#search-saved summary").strip() == "Saved searches (2)" and len(kept(one)) == 2, (me.inner_text("#search-save"), me.inner_text("#search-saved summary"), kept(one)))
    me.click("#search-saved summary")
    me.wait_for_selector(".saved-row")
    me.click(".saved-row >> nth=1 >> .saved-found")
    me.wait_for_selector("#search-body tr")
    check("what a search has found opens as a page of results", "saved=%d" % matrix in me.url and "New torrents for: the matrix, 1080p." in me.inner_text("#search-hint") and not me.is_visible("#search-save"), (me.url, me.inner_text("#search-hint"), me.is_visible("#search-save")))
    me.click("#search-body tr >> nth=0 >> .search-act-info")
    me.wait_for_selector("#info-body .info-strip")
    check("… with an address that brings it back", "saved=%d" % matrix in me.url and "hash=" in me.url and me.is_visible("#info-steps"))
    me.keyboard.press("Escape")
    me.fill("#search-input", "pikachu")
    me.wait_for_function("() => document.querySelectorAll('#search-body tr').length === 1")
    check("a word typed there is a search again", "saved=" not in me.url and "search=pikachu" in me.url)
    me.click("#search-saved summary")
    me.wait_for_selector(".saved-row")
    me.click(".saved-row >> nth=0 >> .saved-remove")
    me.wait_for_function("() => document.querySelectorAll('.saved-row').length === 1")
    check("one press lets go of it", len(kept(one)) == 1)
    check("nothing broke on the way", me.errors == [], me.errors)
settings(saved_search_max=0)
check("switched off, there is none of it", one.call("saved_searches")[0] == 404 and 'id="search-save"' not in one.page("?action=search")[1] and look() == 0)
_lib.finish()
