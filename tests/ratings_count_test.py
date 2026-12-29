"""Ratings: a tally is right when two vote at once, follows the torrent, leaves out who must not count and says nothing before there are enough votes.  python tests/run.py ratings_count"""
import threading
from time import time

import _lib
from _lib import change, check, finish, rows, settings, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, rep_enabled=1, rep_mode="thumbs", rep_who_can_vote="users", rep_min_votes=3, rep_rate_per_hour=1000, rep_chip=1, rep_anon_weight=25, rep_recounted_at=0,
         tracker_mode="blacklist", antispam_enabled=0, rate_limit_user_login=1000, profile_votes_enabled=1, default_language="en")
BASE = _lib.site()
MAY = ["index.view", "index.browse", "index.search", "index.magnet", "whitelist.view", "rating.vote", "favourites.view_others"]
people = {n: _lib.account("rc_" + n, MAY) for n in ("ann", "bob", "cid", "dan")}
who = {n: _lib.Browser(BASE).member("rc_" + n) for n in people}
H = lambda n: "%040x" % (0xaced0000 + n)
for n in range(1, 9):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, last_seen) VALUES (?, ?, 'done', NOW())", H(n), "Rated %d" % n)
REP = "require_once 'includes/reputation.php';"
kept = lambda n, table="index_hashes": tuple(rows("SELECT votes_up, votes_down, votes_count, score_x100 FROM %s WHERE info_hash = ?" % table, H(n))[0].values())
rate = lambda name, n, vote=1: who[name].post("rate_hash", {"hash": H(n), "vote": vote})
panel = lambda name, n: who[name].call("index_info&hash=" + H(n))[1]

_lib.account("rc_new", ["index.view", "rating.vote"])
new = _lib.Browser(BASE).member("rc_new")
code, answer = new.post("rate_hash", {"hash": H(1), "vote": 1})
check("an account that may not look at the catalogue does not rate it", code == 403 and "catalogue" in answer["error"] and value("SELECT COUNT(*) FROM hash_votes") == 0, (code, answer))
code, answer = who["ann"].post("rate_hash", {"hash": "9" * 40, "vote": 1})
check("a torrent nobody here knows cannot be rated", code == 404 and value("SELECT COUNT(*) FROM hash_votes") == 0, (code, answer))
guest = _lib.Browser(BASE)
code, answer = guest.call("rate_hash&hash=" + H(1))
check("the tally is not told to whoever asks the address by hand", code == 405 and "rating" not in answer, (code, answer))

code, first = rate("ann", 1, -1)
seen = panel("bob", 1)["rating"]
check("one vote does not say which way it went", code == 200 and (seen["total"], seen["enough"], seen["up"], seen["down"], seen["percent"]) == (1, False, None, None, None) and first["my_vote"] == -1, seen)
rate("bob", 1)
rate("cid", 1)
seen = panel("dan", 1)["rating"]
check("the third one does", (seen["total"], seen["up"], seen["down"], seen["percent"]) == (3, 2, 1, 67) and kept(1) == (2, 1, 3, 6667), (seen, kept(1)))
settings(rep_mode="stars")
rate("ann", 2, 10)
few = panel("bob", 2)
rate("bob", 2, 7)
rate("cid", 2, 4)
many = panel("bob", 2)
settings(rep_mode="thumbs")
check("in stars neither the average nor the chart is shown before that", few["rating"]["stars"] is None and few["rating_hist"] is None and many["rating"]["stars"] == 3.5 and many["rating_hist"] == {"5": 1, "4": 1, "3": 0, "2": 1, "1": 0}, (few["rating"], few["rating_hist"], many["rating"], many["rating_hist"]))

owner = _lib.Browser(BASE).sign_in()
state = lambda: (kept(1)[2], panel("dan", 1)["rating"]["total"])
three = state()
code, answer = owner.post("admin/user_update", {"id": people["bob"], "status": "banned"})
two = state()
owner.post("admin/user_update", {"id": people["bob"], "status": "active"})
again = state()
check("a member suspended for good has no say, and has it back when the suspension is lifted", (three, two, again) == ((3, 3), (2, 2), (3, 3)), (code, answer, three, two, again))
change("UPDATE users SET status = 'banned', banned_until = NOW() + INTERVAL 3 DAY WHERE id = ?", people["bob"])
_lib.php(REP + "repRecountUser($db, $cfg, %d);" % people["bob"])
week = state()
change("UPDATE users SET status = 'active', banned_until = NULL WHERE id = ?", people["bob"])
check("one suspended for a few days keeps it", week == (3, 3), week)
change("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale, weight) VALUES (?, 'ip', '198.51.100.7', 1, 'thumbs', 0), (?, 'ip', '198.51.100.8', 1, 'thumbs', 0), (?, 'ip', '2001:db8:1:2', 1, 'thumbs', 0)", H(3), H(3), H(3))
_lib.php(REP + "repRecount($db, '%s', $cfg);" % H(3))
check("votes the site gives no weight are no votes, so there is no 0% under three thumbs up", kept(3) == (0, 0, 0, 0) and panel("ann", 3)["rating"]["total"] == 0, (kept(3), panel("ann", 3)["rating"]))

settings(tracker_mode="whitelist")
_lib.php("whitelistAddHashes($db, $cfg, [['hash' => '%s', 'name' => 'Rated 1', 'input' => '']], ['source' => 'admin']);" % H(1))
listed = value("SELECT COUNT(*) FROM whitelist WHERE info_hash = ?", H(1))
_lib.catalogue()
found = [r for r in who["ann"].call("index_search&search=Rated")[1].get("rows", []) if r["info_hash"] == H(1)]
liked = [r for r in who["ann"].call("user_votes")[1]["rows"] if r["info_hash"] == H(1)]
check("a rated torrent put on the whitelist has its score there: in the search, among the likes and in the panel", listed == 1 and kept(1, "whitelist") == (2, 1, 3, 6667) and [r["rep"]["pct"] for r in found] == [67] and [(r["votes_count"], r["score_x100"]) for r in liked] == [(3, 6667)]
      and panel("ann", 1)["rating"]["percent"] == 67, (listed, found, liked))
settings(tracker_mode="blacklist")
change("UPDATE index_hashes SET votes_up = 9, votes_count = 9, score_x100 = 10000 WHERE info_hash = ?", H(2))
rate("ann", 4)
change("UPDATE index_hashes SET votes_up = 9, votes_down = 5, votes_count = 14, score_x100 = 1 WHERE info_hash = ?", H(4))
_lib.php(REP + "repUpkeepTick($db, getSettings($db, true));")
once = kept(4)
change("UPDATE index_hashes SET votes_count = 14 WHERE info_hash = ?", H(4))
_lib.php(REP + "repUpkeepTick($db, getSettings($db, true));")
check("once a day every tally is counted again, and not more often", once == (1, 0, 1, 10000) and kept(4)[2] == 14, (once, kept(4)))

change("DELETE FROM hash_votes")
change("UPDATE index_hashes SET votes_up = 0, votes_down = 0, votes_count = 0, score_x100 = 0")
CAST = (REP + "while (microtime(true) < $data['at']) usleep(200);"
        "for ($i = 0; $i < 40; $i++) { $db->prepare('INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale, weight) VALUES (?, \\'ip\\', ?, 1, \\'thumbs\\', 100)')->execute([$data['hash'], $data['who'] . $i]); repRecount($db, $data['hash'], $cfg); }")
wrong = []
for turn in (5, 6, 7):
    at = time() + 1.5
    jobs = [threading.Thread(target=_lib.php, args=(CAST, {"at": at, "hash": H(turn), "who": name})) for name in ("a", "b", "c", "d")]
    [j.start() for j in jobs]
    [j.join() for j in jobs]
    if kept(turn) != (160, 0, 160, 10000):
        wrong.append(kept(turn))
check("four people voting at once leave the tally of all their votes", wrong == [], wrong)
rate("ann", 8)
change("DELETE FROM index_hashes WHERE info_hash = ?", H(8))
code, answer = who["ann"].post("rate_hash", {"hash": H(8), "op": "remove"})
check("a vote on a torrent that is gone can still be taken back", code == 200 and answer["removed"] and value("SELECT COUNT(*) FROM hash_votes WHERE info_hash = ?", H(8)) == 0, (code, answer))
finish()
