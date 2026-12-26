"""Whose address the panel shows to whom, and what an account leaves behind when it is deleted.  python tests/run.py privacy"""
import json

import _lib
from _lib import change, check, rows, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, tracker_mode="whitelist", whitelist_public_enabled=1, whitelist_submit_mode="users", wl_probe_enabled=0)
BASE = _lib.site()
PASS = {"confirm_password": _lib.ADMIN_PASS}
FAR, NEAR = "203.0.113.77", "203.0.113.78"

member = _lib.account("pr_member")
_lib.account("pr_helper", ["panel.access", "panel.whitelist.view", "panel.users.view"])
owner = _lib.Browser(BASE).sign_in()
helper = _lib.Browser(BASE).member("pr_helper")

code, answer = _lib.Browser(BASE).member("pr_member").post("whitelist_submit", {"input": "ab" * 20})
mine = rows("SELECT id, submitter_id, source_ref FROM whitelist WHERE info_hash = ?", "ab" * 20)
check("a member's registration keeps its author in one place", code == 200 and mine and mine[0]["submitter_id"] == member and mine[0]["source_ref"] is None, (code, answer, mine))
mine = mine[0]["id"]
change("UPDATE whitelist SET ip = ?, ip_bucket = ? WHERE id = ?", FAR, FAR, mine)
for n, ip in enumerate((FAR, NEAR, NEAR, "")):
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, created_at) VALUES (?, ?, 'web', ?, ?, NOW())", "c%d" % n * 20, "row %d" % n, ip, ip)


def listed(who, **query):
    code, answer = who.call("admin/fetch_whitelist&" + "&".join("%s=%s" % one for one in query.items()))
    return answer["rows"] if code == 200 else [code, answer]


full = {r["id"]: r for r in listed(owner)}
short = {r["id"]: r for r in listed(helper)}
check("the owner sees who sent a torrent and from where", full[mine]["ip"] == FAR and full[mine]["submitter_id"] == member, full[mine])
check("a helper who may not edit accounts sees the same torrents", set(full) == set(short) and len(short) == 5, len(short))
check("… with the network only", short[mine]["ip"] == "203.0.113.0/24" and "submitter_id" not in short[mine] and "ip_bucket" not in short[mine], short[mine])
check("… and nowhere in the answer the address", FAR not in json.dumps(short) and NEAR not in json.dumps(short))
one = helper.call("admin/whitelist_item&id=%d" % mine)[1]
check("… nor in a torrent's window", one["item"]["ip"] == "203.0.113.0/24" and "submitter_id" not in one["item"] and FAR not in json.dumps(one), one["item"])
check("the owner's window has it whole", owner.call("admin/whitelist_item&id=%d" % mine)[1]["item"]["ip"] == FAR)
check("a helper asks for the torrents from the address of this one, and gets those alone", {r["id"] for r in listed(helper, ip_of=mine)} == {i for i, r in full.items() if r["ip"] == FAR} != set())
check("… and nothing for a torrent without an address", listed(helper, ip_of=next(i for i, r in full.items() if not r["ip"])) == [])
check("… cannot search by an address, which would tell it digit by digit", listed(helper, search=FAR) == [] and len(listed(owner, search=FAR)) == 2, listed(helper, search=FAR))
for who, name in ((owner, "the owner"), (helper, "a helper")):
    grouped = listed(who, group="ip")
    seen = {}
    for r in grouped:
        seen.setdefault(full[r["id"]]["ip"], set()).add((r["ip_group"], r["ip_count"]))
    order = [r["ip_group"] for r in grouped]
    check("grouped for %s, one address is one group, with how many it has" % name,
          all(len(s) == 1 for s in seen.values()) and next(iter(seen[NEAR]))[1] == 2 and len({g for g, _ in map(lambda s: next(iter(s)), seen.values())}) == 3
          and len(order) == 5 and sum(1 for a, b in zip(order, order[1:]) if a != b) == 2, (order, seen))

code, answer = owner.post("admin/user_create", {"username": "pr_made", "email": "pr_made_long@example.org", "password": "Another-Pass-9x!", "status": "active", "verify": "auto"})
made = value("SELECT id FROM users WHERE username = 'pr_made'")
check("an account made in the panel has no address of its own", code == 200 and value("SELECT created_ip FROM users WHERE id = ?", made) is None, (code, answer))
check("… one that somebody made on the site has", value("SELECT created_ip FROM users WHERE id = ?", member) == "127.0.0.1")
code, log = owner.post("admin/audit_log", {"op": "list", "search": "pr_made"})
check("the log says which account, with its e-mail address shortened", code == 200 and log["total"] == 1 and "pr_made" in json.dumps(log) and "pr_made_long@" not in json.dumps(log), log)

change("INSERT INTO user_warnings (user_id, action, by_name, reason) VALUES (?, 'warn', 'x', 'x')", member)
change("INSERT INTO user_favourites (user_id, info_hash, created_at) VALUES (?, ?, NOW())", member, "ab" * 20)
code, answer = owner.post("admin/user_delete", {"id": member, "op": "count"})
check("before the deletion the panel is told how much there is", code == 200 and answer["counts"].get("favourites") == 1 and answer["counts"].get("warnings") == 1 and answer["counts"].get("torrents") == 1, (code, answer))
check("… and nothing has gone", value("SELECT COUNT(*) FROM users WHERE id = ?", member) == 1 and value("SELECT COUNT(*) FROM user_favourites WHERE user_id = ?", member) == 1)
code, answer = helper.post("admin/user_delete", {"id": member, "op": "count"})
check("… a helper may not ask", code == 403, (code, answer))
code, answer = owner.post("admin/user_delete", {"id": member})
check("the deletion asks for the owner's password", code == 403 and value("SELECT COUNT(*) FROM users WHERE id = ?", member) == 1, (code, answer))
change("CREATE TRIGGER pr_refuse BEFORE DELETE ON user_warnings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'")
code, answer = owner.post("admin/user_delete", dict(PASS, id=member))
left = [value("SELECT COUNT(*) FROM `%s` WHERE `%s` = ?" % one, member) for one in (("users", "id"), ("user_favourites", "user_id"), ("user_warnings", "user_id"), ("whitelist", "submitter_id"))]
check("a deletion the database refuses half way says so and has deleted nothing", code == 503 and answer.get("error") and left == [1, 1, 1, 1], (code, answer, left))
change("DROP TRIGGER pr_refuse")
code, answer = owner.post("admin/user_delete", dict(PASS, id=member))
left = [value("SELECT COUNT(*) FROM `%s` WHERE `%s` = ?" % one, member) for one in (("users", "id"), ("user_favourites", "user_id"), ("user_warnings", "user_id"), ("whitelist", "submitter_id"))]
check("… and the next try deletes everything", code == 200 and answer.get("success") and left == [0, 0, 0, 0], (code, answer, left))
check("… the torrent stays, without the address it was sent from", rows("SELECT ip, ip_bucket FROM whitelist WHERE id = ?", mine) == [{"ip": "", "ip_bucket": ""}])

_lib.finish()
