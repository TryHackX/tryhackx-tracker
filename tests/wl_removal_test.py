"""A partner's key asks for its own torrent to be taken off the whitelist, and a person decides.  python tests/run.py wl_removal"""
import os

import _lib
from _lib import Browser, account, change, check, finish, php, rows, settings, site, value

_lib.guard()
LIST = os.path.join(_lib.FILES, "whitelist").replace("\\", "/")
settings(tracker_mode="whitelist", whitelist_path=LIST, api_enabled=1, api_ban_exempt_ips="127.0.0.1", users_enabled=1, wl_req_enabled=1, wl_req_days=7, wl_removal_per_day=3, default_language="en",
         opentracker_service_name="")
BASE = site()
owner = Browser(BASE).sign_in()


def key(label, scope="whitelist"):
    made = owner.post("admin/api_client_create", {"label": label, "scope": scope, "confirm_password": _lib.ADMIN_PASS})[1]
    return lambda endpoint, body=None: Browser(BASE).call(endpoint, "POST", body or {}, {"Authorization": "Bearer " + made["bearer"]})


forum, other, shop = key("Forum"), key("Other site"), key("Shop", "shop")
H = ["%040x" % (0xd00 + n) for n in range(6)]
sent = forum("v1/whitelist/submit", {"items": [{"hash": h, "name": "Torrent %d" % n} for n, h in enumerate(H[:5])]})[1]
other("v1/whitelist/submit", {"items": [{"hash": H[5], "name": "Of the other site"}]})
served = lambda: set(open(LIST).read().split())
php("whitelistRegenerate($db, $cfg);")
check("the partner's torrents are served", sent["summary"]["added"] == 5 and set(H) <= served(), sent)

ask = lambda who, h, reason="The topic <b>was</b> deleted": who("v1/whitelist/removal", {"hash": h, "reason": reason})
code, first = ask(forum, H[0])
check("a partner asks for its own torrent to be taken off", code == 200 and first["ok"] and first["status"] == "asked" and first["removal"]["state"] == "open", (code, first))
check("... nothing disappears by itself", H[0] in served() and value("SELECT COUNT(*) FROM whitelist WHERE info_hash = ?", H[0]) == 1)
check("... asking twice is one request", ask(forum, H[0].upper())[1]["status"] == "already" and value("SELECT COUNT(*) FROM wl_requests") == 1)
magnet = forum("v1/whitelist/removal", {"magnet": "magnet:?xt=urn:btih:" + H[1]})[1]
check("... a magnet link does as well as a hash", magnet["status"] == "asked" and magnet["hash"] == H[1], magnet)
no = [ask(*a)[1].get("error") for a in ((other, H[0]), (forum, H[5]), (forum, "ab" * 20), (forum, "nonsense"))]
check("nobody asks about what another key sent, and nonsense is nonsense", no == ["not_found", "not_found", "not_found", "invalid_hash"], no)
check("a key of another scope is refused", ask(shop, H[0])[0] == 403)
check("a body that is not JSON is refused", Browser(BASE).call("v1/whitelist/removal", "POST", None)[0] in (400, 401, 422))
ask(forum, H[2])
check("one key has a limit for a day", ask(forum, H[3])[1]["error"] == "removal_limit")

listed = owner.call("admin/wl_requests&status=open")[1]
got = {r["info_hash"]: r for r in listed["rows"]}
check("the requests stand in the panel with who asks and why", listed["total"] == 3 and got[H[0]]["kind"] == "remove" and got[H[0]]["client"] == "Forum" and got[H[0]]["note"] == "The topic b was /b deleted"
      and listed["manage"] == {"add": True, "remove": True}, listed)
check("... and count among what waits", php("require_once 'includes/queues.php'; echo queueCounts($db, $cfg)['requests'];").strip() == "3")
adds = account("rm_adds", ["panel.access", "panel.whitelist.view", "panel.whitelist.add"])
helper = Browser(BASE).member("rm_adds")
helper.page("?action=admin-whitelist")
asked = {r["info_hash"]: r["id"] for r in rows("SELECT id, info_hash FROM wl_requests")}
code, said = helper.post("admin/wl_request_act", {"id": asked[H[0]], "op": "approve"})
check("who may only add takes nothing off", code == 403 and value("SELECT COUNT(*) FROM whitelist WHERE info_hash = ?", H[0]) == 1 and helper.call("admin/wl_requests")[1]["manage"] == {"add": True, "remove": False}, (code, said))

code, done = owner.post("admin/wl_request_act", {"id": asked[H[0]], "op": "approve"})
check("approved: off the list and off the tracker", code == 200 and done["success"] and value("SELECT COUNT(*) FROM whitelist WHERE info_hash = ?", H[0]) == 0 and H[0] not in served() and H[1] in served(), (code, done))
owner.post("admin/wl_request_act", {"id": asked[H[1]], "op": "reject", "reply": "Others share it too"})
state = {r["hash"]: r for r in forum("v1/whitelist/status", {"items": H})[1]["results"]}
check("the partner reads the decision", state[H[0]]["status"] == "unknown" and state[H[1]]["status"] == "live" and state[H[1]]["removal"]["state"] == "kept" and state[H[1]]["removal"]["reply"] == "Others share it too"
      and state[H[2]]["removal"]["state"] == "open" and state[H[3]]["removal"] is None, state)
check("... and only the one that asked", all(r.get("removal") is None for r in other("v1/whitelist/status", {"items": H})[1]["results"]))
check("what was left on the list is not asked about again for the set days", ask(forum, H[1])[1]["status"] == "kept")
change("UPDATE wl_requests SET decided_at = decided_at - INTERVAL 8 DAY, created_at = created_at - INTERVAL 8 DAY WHERE info_hash = ?", H[1])
check("... and can be asked about later", ask(forum, H[1])[1]["status"] == "asked")

owner.post("admin/whitelist_delete", {"ids": [value("SELECT id FROM whitelist WHERE info_hash = ?", H[2])]})
php("wlReqTick($db, $cfg);")
closed = {r["info_hash"]: r["status"] for r in rows("SELECT info_hash, status FROM wl_requests WHERE info_hash IN (?, ?) ORDER BY id", H[1], H[2])}
check("a torrent taken off another way closes its request, the others wait", closed == {H[1]: "open", H[2]: "approved"}, closed)
log = {r["action"]: r["n"] for r in rows("SELECT action, COUNT(*) AS n FROM audit_log WHERE action LIKE 'whitelist.re%' AND ok = 1 GROUP BY action")}
check("the log has every request and every decision", log == {"whitelist.removal_ask": 4, "whitelist.request_approve": 1, "whitelist.request_reject": 1}, log)
words = " ".join(r["summary"] or "" for r in rows("SELECT summary FROM audit_log WHERE action LIKE 'whitelist.request_%'"))
check("... in words that fit", "Took" in words and "Left" in words, words)

guest = Browser(BASE)
check("the page for partners tells about it", "v1/whitelist/removal" in guest.page("?action=apidocs&scope=whitelist")[1])
settings(wl_removal_per_day=0)
check("0 turns it off, on the page for partners as well", ask(forum, H[3])[1]["error"] == "removal_off" and "v1/whitelist/removal" not in guest.page("?action=apidocs&scope=whitelist")[1])
finish()
