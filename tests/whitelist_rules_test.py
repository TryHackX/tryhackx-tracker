"""The tracker's own file has to say what the database says, after every button.  python tests/run.py whitelist_rules"""
import os

import _lib
from _lib import check, change, rows, value

_lib.guard()
LIST = os.path.join(_lib.FILES, "whitelist").replace("\\", "/")
_lib.settings(tracker_mode="whitelist", whitelist_path=LIST, blacklist_path=os.path.join(_lib.FILES, "blacklist").replace("\\", "/"))
A, B, C = "a1" * 20, "b2" * 20, "c3" * 20
owner = _lib.Browser(_lib.site()).sign_in()


def served():
    if not os.path.isfile(LIST):
        return None
    with open(LIST, encoding="utf-8") as f:
        return sorted(f.read().split())


def in_database():
    return [r["info_hash"] for r in rows("SELECT info_hash FROM whitelist WHERE banned = 0 ORDER BY info_hash")]


def add(hash_):
    code, answer = owner.post("admin/whitelist_add", {"input": hash_})
    return answer["results"][0]["status"] if code == 200 else (code, answer)


check("two torrents can be added", (add(A), add(B)) == ("added", "added"))
check("… and the tracker's file has both", served() == [A, B] == in_database(), served())

code, answer = owner.post("admin/whitelist_ban", {"hashes": [A], "reason": "test"})
check("a banned torrent leaves the file", code == 200 and served() == [B] == in_database(), (answer, served()))
check("… and cannot be added again", add(A) == "banned" and served() == [B], served())
code, answer = owner.post("admin/banned_add", {"input": C, "reason": "never seen here"})
check("a torrent nobody added can be banned too", code == 200 and value("SELECT COUNT(*) FROM banned_hashes WHERE info_hash = ?", C) == 1, (code, answer))
check("… and cannot be added afterwards", add(C) == "banned" and served() == [B] and C not in in_database(), served())

for one, before in ((A, [B]), (C, [A, B])):
    code, answer = owner.post("admin/whitelist_unban", {"hash": one})
    check("lifting a ban takes it off the list of bans", code == 200 and value("SELECT COUNT(*) FROM banned_hashes WHERE info_hash = ?", one) == 0, (code, answer))
    check("… and the torrent works again", add(one) in ("exists", "added") and served() == sorted(before + [one]) == in_database(), served())

number = value("SELECT id FROM whitelist WHERE info_hash = ?", B)
code, answer = owner.post("admin/whitelist_delete", {"ids": [number]})
check("a deleted torrent leaves the file", code == 200 and served() == [A, C] == in_database(), (answer, served()))
code, answer = owner.post("admin/whitelist_delete", {"ids": [r["id"] for r in rows("SELECT id FROM whitelist")]})
check("with nothing left the file is not emptied: a tracker with an empty list would refuse everybody",
      code == 200 and in_database() == [] and len(served() or []) >= 1, (answer, served()))
code, answer = owner.post("admin/whitelist_regenerate", {"reload": False})
check("… and the panel says so", answer.get("success") is not True and bool(answer.get("error")) and len(served() or []) >= 1, (code, answer))
check("the next torrent takes the place of what was there", add(B) == "added" and served() == [B], served())

DAYS = ("mon", "tue", "wed", "thu", "fri", "sat", "sun")
mode = lambda: value("SELECT value FROM settings WHERE `key` = 'tracker_mode'")
apply = lambda: _lib.json.loads(_lib.php("require_once 'includes/schedule.php'; echo json_encode(scheduleApply($db, $cfg, true));"))
for week, wanted in (("none", "blacklist"), ("all", "whitelist")):
    _lib.settings(tracker_schedule_enabled=1, tracker_schedule=_lib.json.dumps(dict.fromkeys(DAYS, week)), tracker_mode_switch_cmd="")
    done = apply()
    check("the schedule switches to the %s when its time comes" % wanted, done["ok"] is True and done["changed"] is True and mode() == wanted, done)
    done = apply()
    check("… and leaves it alone afterwards", done["skipped"] == "in-sync" and mode() == wanted, done)
_lib.finish()
