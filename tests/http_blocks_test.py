import json as _json
import os
import re
import sys
import urllib.error as _er
import urllib.request as _rq

import _lib

_lib.guard()
_lib.keep_settings()
bl_path = os.path.join(_lib.FILES, "blacklist").replace("\\", "/")
_lib.php("setSettings($db, $data);", {"tracker_mode": "whitelist", "blacklist_path": bl_path, "rate_limit": "50", "transparency_enabled": "1",
                                      "whitelist_path": os.path.join(_lib.FILES, "whitelist").replace("\\", "/")})
_lib.php("foreach (['whitelist', 'banned_hashes', 'api_bans', 'api_clients', 'reports', 'archives', 'appeals', 'appeal_archives', 'sent_emails', 'antispam_state']"
         " as $t) $db->exec(\"DELETE FROM `$t`\");")
BASE = _lib.site()
panel = _lib.Browser(BASE).sign_in()
call, CSRF = panel.call, panel.csrf
FAILS = 0


def check(name, cond, info=""):
    global FAILS
    print(("PASS " if cond else "FAIL ") + name + ("" if cond else "  -> " + str(info)[:400]))
    if not cond:
        FAILS += 1


H = "cd34cd34cd34cd34cd34cd34cd34cd34cd34cd34"

def mode(m):
    s, j = call("admin/save_settings", "POST", {"tracker_mode": m, "csrf_token": CSRF, "confirm_password": _lib.ADMIN_PASS})
    check(f"save_settings tracker_mode={m}", s == 200 and j.get("success"), (s, j))

def bl_lines():
    try:
        return [l.strip().lower() for l in open(bl_path, encoding="utf-8", errors="replace") if l.strip()]
    except FileNotFoundError:
        return []

mode("blacklist")
open(bl_path, "a").close()
s, j = call("submit_report", "POST", {"csrf_token": CSRF, "name": "Rep Orter", "representative": "ACME", "company": "ACME Inc", "email": "rep2@example.org", "objectTitle": "Thing", "link": "https://example.org/y", "infoHash": H})
check("submit_report blacklist mode (whitelisted flag null)", s == 200 and j.get("success") and j.get("whitelisted") is None and j.get("tracker_mode") == "blacklist", j)
rid = j.get("id")
s, j = call("admin/block_hash", "POST", {"id": rid})
check("block_hash (blacklist mode) success + file_ok", s == 200 and j.get("success") and j.get("file_ok", True), j)
check("hash appended to blacklist file", H in bl_lines(), bl_lines()[-3:])
s, j = call("check_block&hash=" + H)
check("check_block reports blocked; no whitelisted key in blacklist mode", j.get("blocked") is True and j.get("whitelisted") is None, j)
s, j = call("admin/restore_report", "POST", {"id": rid})
check("restore_report leaves the hash blocked", s == 200 and j.get("success") and H in bl_lines(), j)
s, j = call("admin/unblock_hash", "POST", {"id": rid})
check("unblock_hash (blacklist mode) -> unblocked", s == 200 and j.get("success"), j)
check("hash removed from blacklist file", H not in bl_lines(), bl_lines()[-3:])
s, j = call("check_block&hash=" + H)
check("check_block reports not blocked after unblock", j.get("blocked") is False, j)

def s2s(endpoint, body=None, token=None, method="POST"):
    url = BASE + "api.php?endpoint=" + endpoint
    data = _json.dumps(body).encode() if body is not None else None
    h = {"Accept": "application/json", "Content-Type": "application/json"}
    if token:
        h["Authorization"] = "Bearer " + token
    req = _rq.Request(url, data=data, method=method, headers=h)
    try:
        with _rq.urlopen(req, timeout=20) as r:
            return r.status, _json.loads(r.read().decode() or "{}")
    except _er.HTTPError as e:
        try:
            return e.code, _json.loads(e.read().decode() or "{}")
        except Exception:
            return e.code, {}

HR = "ab99ab99ab99ab99ab99ab99ab99ab99ab99ab99"
HB = "ba99ba99ba99ba99ba99ba99ba99ba99ba99ba99"
HD = "ca99ca99ca99ca99ca99ca99ca99ca99ca99ca99"
REPORTER = {"name": "Acme Pictures", "representative": "A. Nowak", "company": "Acme Anti-Piracy",
            "email": "abuse@acme.example"}

s, j = call("admin/save_settings", "POST", {"api_enabled": "1", "csrf_token": CSRF, "password": _lib.ADMIN_PASS})
check("the server-to-server API is on for this section", s == 200 and j.get("success"), (s, j))

s, j = call("admin/api_client_create", "POST", {"label": "smoke abuse", "scope": "abuse",
                                                "required_fields": ["title", "evidence_url", "reporter"]})
check("api key with the abuse scope can be made", s == 200 and j.get("bearer") and j.get("scope") == "abuse", j)
check("… and it does NOT block on arrival unless somebody said so", j.get("abuse_auto_block") is False, j)
abuse_key = j.get("bearer")
abuse_id = j.get("id")
check("… and the fields it demands are the abuse ones",
      sorted(j.get("required_fields") or []) == ["evidence_url", "reporter", "title"], j)

s, j = call("admin/api_client_create", "POST", {"label": "smoke wl only", "scope": "whitelist"})
wl_key = j.get("bearer")
s, j = s2s("v1/blacklist/submit", {"items": [{"hash": HR}]}, token=wl_key)
check("a whitelist key is refused by the abuse endpoint", s == 403, (s, j))

s, j = s2s("v1/blacklist/submit", {
    "reporter": REPORTER,
    "items": [{"hash": HR, "title": "Some Film", "evidence_url": "https://acme.example/c/1"},
              {"hash": "ca11ca11ca11ca11ca11ca11ca11ca11ca11ca11", "title": "No evidence"},
              {"hash": "nonsense"}],
}, token=abuse_key)
res = j.get("results") or []
sm = j.get("summary") or {}
check("v1/blacklist/submit accepts the complete item", s == 200 and j.get("ok") and len(res) == 3
      and res[0].get("status") == "received" and sm.get("received") == 1, j)
check("… refuses the one missing a required field, naming it",
      len(res) > 1 and res[1].get("status") == "invalid" and res[1].get("error") == "missing_evidence_url", res[1:2])
check("… and the unreadable one, without taking the batch down",
      len(res) > 2 and res[2].get("status") == "invalid" and sm.get("invalid") == 2, sm)
check("… and says it is holding them", j.get("auto_block") is False, j)

check("a report waiting for review has NOT been blocked", HR not in bl_lines(), bl_lines()[-3:])
s, j = call("check_block&hash=" + HR)
check("… and the tracker still serves it", j.get("blocked") is False, j)

s, j = call("admin/fetch_reports&status=pending&search=" + HR)
row = (j.get("reports") or [{}])[0]
check("the report is in the panel queue", s == 200 and row.get("infoHash") == HR, j.get("total"))
check("… labelled with the partner that filed it", row.get("api_client_label") == "smoke abuse", row.get("api_client_label"))
check("… and carries the reporter the partner sent", row.get("company") == "Acme Anti-Piracy", row.get("company"))

s, j = s2s("v1/blacklist/submit", {"reporter": REPORTER, "items": [{"hash": HR, "title": "Some Film",
           "evidence_url": "https://acme.example/c/1"}]}, token=abuse_key)
res = j.get("results") or [{}]
check("filing the same hash twice is a duplicate, not a second report",
      res[0].get("status") == "duplicate" and (j.get("summary") or {}).get("duplicate") == 1, j)

s, j = call("admin/api_client_create", "POST", {"label": "smoke abuse auto", "scope": "abuse",
                                                "abuse_auto_block": 1})
check("a key can be given the power to block on arrival", s == 200 and j.get("abuse_auto_block") is True, j)
auto_key = j.get("bearer")
s, j = s2s("v1/blacklist/submit", {"reporter": REPORTER, "items": [{"hash": HB, "title": "Another Film"}]}, token=auto_key)
res = j.get("results") or [{}]
check("its report comes back blocked", s == 200 and res[0].get("status") == "blocked"
      and (j.get("summary") or {}).get("blocked") == 1 and j.get("auto_block") is True, j)
check("and the hash IS in the blacklist file", HB in bl_lines(), bl_lines()[-3:])
s, j = call("check_block&hash=" + HB)
check("the tracker refuses it", j.get("blocked") is True, j)

s, j = s2s("v1/blacklist/submit", {"reporter": REPORTER, "items": [{"hash": HB, "title": "Another Film"}]}, token=auto_key)
res = j.get("results") or [{}]
check("reporting something already blocked says so instead of filing again",
      res[0].get("status") == "already_blocked" and (j.get("summary") or {}).get("already_blocked") == 1, j)

s, j = call("admin/fetch_reports&source=archives&search=" + HB)
arch = (j.get("reports") or [{}])[0]
check("an auto-blocked report is archived, with the partner still named",
      arch.get("infoHash") == HB and arch.get("api_client_label") == "smoke abuse auto", arch.get("api_client_label"))
if arch.get("id"):
    call("admin/restore_report", "POST", {"id": arch["id"]})
    call("admin/unblock_hash", "POST", {"id": arch["id"]})
check("restored and unblocked, its hash is out of the file", HB not in bl_lines(), bl_lines()[-3:])
s, j = call("admin/fetch_reports&search=" + HB)
back = (j.get("reports") or [{}])[0]
check("… and it still knows which partner filed it", back.get("api_client_label") == "smoke abuse auto", back.get("api_client_label"))
for cid in (abuse_id,):
    call("admin/api_client_delete", "POST", {"id": cid})

s, html = panel.opener.open(BASE + "?action=whitelist", timeout=20).status, panel.opener.open(BASE + "?action=whitelist", timeout=20).read().decode()
check("?action=whitelist shows blacklist-mode notice", "open (blacklist) mode" in html, html[:200])
mode("whitelist")
sys.exit(1 if FAILS else 0)
