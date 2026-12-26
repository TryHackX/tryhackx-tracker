"""What the site does not show does not come back through somebody else's lists.  python tests/run.py hidden_torrents"""
import json
import os

import _lib
from _lib import Browser, account, change, check, finish, php, rows, settings, site, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, profiles_enabled=1, fav_enabled=1, fav_public_enabled=1, lists_enabled=1, lists_public_enabled=1,
         rep_enabled=1, rep_mode="thumbs", rep_guests_can_vote=0, wl_allow_description=1, tracker_mode="whitelist", whitelist_path=os.path.join(_lib.FILES, "whitelist").replace("\\", "/"), index_block_on=1, index_block_words="forbiddenword",
         index_search_include_whitelist=1, rate_limit_user_login=1000, rate_limit_index_search=100000, torrent_reports_enabled=1, wl_submitter_public=1)
BASE = site()
ALL = ["index.view", "index.browse", "index.search", "index.files", "index.magnet", "favourites.use", "favourites.view_others", "favourites.public", "lists.use", "lists.public",
       "rating.public", "rating.view_own", "content.view", "content.public", "content.report", "uploads.public"]
ann = account("ht_ann", ALL + ["whitelist.view"], fav_public=1, lists_public=1, votes_public=1, descriptions_public=1)
account("ht_bob", ALL + ["whitelist.view"])
account("ht_cid", ALL)
as_ann, as_bob, as_cid = (Browser(BASE).member("ht_" + n) for n in ("ann", "bob", "cid"))
owner = Browser(BASE).sign_in()

PLAIN, BANNED, HIDDEN, LISTED, GONE = ("%02x" % n * 20 for n in range(0x11, 0x16))
NAMES = {PLAIN: "Plain title", BANNED: "Banned title", HIDDEN: "The forbiddenword title", LISTED: "Listed title", GONE: "Another forbiddenword title"}
for one in (PLAIN, BANNED, HIDDEN, GONE):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders) VALUES (?, ?, 'done', NOW(), 3)", one, NAMES[one])
    change("INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, 1)", one, "needle %s.txt" % one[:2])
wid = change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, submitter_id, submitter_public) VALUES (?, ?, 'web', '', '', ?, 1)", LISTED, NAMES[LISTED], ann)
change("INSERT INTO whitelist_files (whitelist_id, path, size) VALUES (?, 'needle listed.txt', 1)", wid)
lid = change("INSERT INTO user_lists (user_id, name, slug, description, visibility) VALUES (?, 'Pack', 'pack', 'Words of the pack', 'public')", ann)
for one, name in NAMES.items():
    change("INSERT INTO user_favourites (user_id, info_hash) VALUES (?, ?)", ann, one)
    change("INSERT INTO user_list_items (list_id, info_hash, name) VALUES (?, ?, ?)", lid, one, name)
    change("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale) VALUES (?, 'user', ?, 1, 'thumbs')", one, str(ann))
for one in (PLAIN, BANNED, HIDDEN):
    change("INSERT INTO hash_content (info_hash, description, description_format, content_status, content_user_id) VALUES (?, 'Words', 'bbcode', 'approved', ?)", one, ann)
walk = "do { $w = indexCatalogWalk($db, 5.0); } while (!$w['passed']);"
php(walk)
owner.post("admin/banned_add", {"input": BANNED, "reason": "test"})

WHERE = {"favourites": "user_favourites&user=ht_ann", "a list": "user_list_items&list=%d" % lid, "likes": "user_votes&user=ht_ann"}


def seen(who, what, more=""):
    code, answer = who.call(WHERE[what] + more)
    return (sorted(r["info_hash"] or "?" for r in answer.get("rows", [])), answer.get("total"), json.dumps(answer))


for what in WHERE:
    full, some = sorted((PLAIN, LISTED)), [PLAIN]
    got = seen(as_bob, what)
    check("%s: somebody else sees neither what is banned nor what is hidden" % what, got[:2] == (full, 2) and "forbiddenword" not in got[2] and BANNED not in got[2], got)
    got = seen(as_cid, what)
    check("… nor what is registered, when they may not see that", got[:2] == (some, 1) and "Listed" not in got[2] and LISTED not in got[2], got)
    if what != "likes":
        got = [seen(who, what, "&search=needle&files=1")[:2] for who in (as_bob, as_cid)]
        check("… and a name of a file does not tell them either", got == [(full, 2), (some, 1)], got)
shelf = lambda who, more="": [(x["name"], x["items"]) for x in who.call("user_lists&user=ht_ann" + more)[1].get("lists", [])]
check("the number on the list is the number of its rows", shelf(as_bob) == [("Pack", 2)] and shelf(as_cid) == [("Pack", 1)], (shelf(as_bob), shelf(as_cid)))
check("… and what is not shown does not find the list", shelf(as_bob, "&items=1&search=forbiddenword") == [] and shelf(as_cid, "&items=1&files=1&search=listed") == []
      and shelf(as_bob, "&items=1&search=plain") == [("Pack", 2)])
who = lambda reader: [(r["name"], r["items"]) for r in reader.call("hash_who&hash=%s&section=lists" % PLAIN)[1].get("rows", [])]
check("… in the list of who has a torrent too", who(as_bob) == [("Pack", 2)] and who(as_cid) == [("Pack", 1)], (who(as_bob), who(as_cid)))
code, answer = as_bob.call("user_descriptions&user=ht_ann")
check("descriptions: the same", [r["info_hash"] for r in answer["rows"]] == [PLAIN] and answer["total"] == 1 and "forbiddenword" not in json.dumps(answer), answer)
code, answer = as_cid.call("user_uploads&user=ht_ann")
check("registered torrents: none for a reader who may not see them", code == 200 and answer["rows"] == [] and answer["total"] == 0, (code, answer))
check("… and all of them for one who may", [r["name"] for r in as_bob.call("user_uploads&user=ht_ann")[1]["rows"]] == ["Listed title"])

change("DELETE FROM index_blocked")
got = seen(as_bob, "likes")
check("a name that nothing has looked at yet is hidden by its words all the same", "forbiddenword" not in got[2] and HIDDEN not in got[2] and got[1] == len(got[0]), got)
php(walk)

flags = lambda answer: {(r["info_hash"] or r.get("id")): (r["name"], r["banned"], r["hidden"]) for r in answer["rows"]}
code, answer = as_ann.call("user_favourites")
mine = flags(answer)
check("the owner still has every entry, the hidden ones without a name", answer["total"] == 5 and mine[HIDDEN] == (None, False, True) and mine[GONE] == (None, False, True) and mine[BANNED] == ("Banned title", True, False), mine)
code, answer = as_ann.call("user_list_items&list=%d" % lid)
hidden = [r for r in answer["rows"] if r["hidden"]]
check("… on a list too, and no hash to make a magnet of", answer["total"] == 5 and len(hidden) == 2 and all(r["info_hash"] is None and r["name"] is None for r in hidden), hidden)
code, answer = as_ann.call("user_votes")
check("… and among the likes", answer["total"] == 5 and flags(answer)[HIDDEN] == (None, False, True), flags(answer))
code, answer = as_ann.post("user_list_items", {"op": "check", "list": lid, "hash": HIDDEN})
check("a hidden torrent is not known to a list", code == 200 and answer["known"] is False and answer["name"] is None, (code, answer))
code, answer = as_ann.post("user_list_items", {"op": "remove", "list": lid, "id": hidden[0]["id"]})
check("the owner can take the entry off", code == 200 and answer["items"] == 4, (code, answer))
change("INSERT IGNORE INTO user_list_items (list_id, info_hash, name) VALUES (?, ?, ?), (?, ?, ?)", lid, HIDDEN, NAMES[HIDDEN], lid, GONE, NAMES[GONE])

php("indexDelete($db, [$data]); indexBlockedTick($db);", GONE)
got = seen(as_bob, "a list")
check("a hidden torrent that left the index does not come back by the name the list remembers", got[:2] == (sorted((PLAIN, LISTED)), 2) and "forbiddenword" not in got[2] and shelf(as_bob) == [("Pack", 2)], got)

code, answer = as_cid.post("content_report", {"kind": "torrent", "hash": LISTED, "reason": "other", "note": "x"})
check("a report of a torrent the reader may not open is a report of nothing", code == 404 and "Listed" not in json.dumps(answer), (code, answer))
code, answer = as_cid.post("content_report", {"kind": "torrent", "hash": HIDDEN, "reason": "other", "note": "x"})
check("… nor of a hidden one", code == 404 and "forbiddenword" not in json.dumps(answer), (code, answer))
code, answer = as_bob.post("content_report", {"kind": "torrent", "hash": PLAIN, "reason": "other", "note": "x"})
check("… and of one they see it is taken", code == 200, (code, answer))
answers = [as_bob.call(q)[1] for q in ("user_favourites&user=ht_ann", "user_uploads&user=ht_ann", "user_lists&user=ht_ann", "user_list_items&list=%d" % lid)]
check("somebody else's lists say nothing about the account and give no raw text", not any(w in json.dumps(answers) for w in ("member_since", '"description"', "description_format")), str(answers)[:300])
account("ht_dan", ["index.view", "index.browse", "index.search"])
code, answer = Browser(BASE).member("ht_dan").call("index_search&search=plain")
check("the number of files is in the results for anybody who may search", code == 200 and "files_count" in answer["rows"][0], answer)

tick = lambda: php("$GLOBALS['cfg'] = $cfg; indexCatalogTick($db);")
tick()
settings(index_block_words="somethingelse")
tick()
got = seen(as_bob, "favourites")
check("a word taken off the list hides nothing any more, from the next minute", HIDDEN in got[0] and value("SELECT COUNT(*) FROM index_blocked") == 0
      and value("SELECT COUNT(*) FROM index_catalog WHERE info_hash = ?", HIDDEN) == 1, (got[:2], rows("SELECT * FROM index_blocked")))
settings(index_block_words="somethingelse\nforbiddenword")
tick()
check("a word put on it hides what is there already", value("SELECT COUNT(*) FROM index_catalog WHERE info_hash = ?", HIDDEN) == 0 and value("SELECT word FROM index_blocked WHERE info_hash = ?", HIDDEN) == "forbiddenword")
owner.post("admin/index_blocked_act", {"op": "allow", "hashes": [HIDDEN]})
settings(index_block_words="another")
tick()
check("what a moderator allowed stays allowed", value("SELECT allowed FROM index_blocked WHERE info_hash = ?", HIDDEN) == 1)
settings(index_block_on=0)
code, answer = owner.call("admin/index_blocked")
check("the panel knows when hiding is switched off", code == 200 and answer["on"] is False, (code, str(answer)[:200]))
finish()
