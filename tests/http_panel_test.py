#!/usr/bin/env python3
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.request

import _lib

_lib.guard()
_lib.keep_settings()
BLACKLIST = os.path.join(_lib.FILES, "blacklist").replace("\\", "/")
_lib.php("setSettings($db, $data);", {
    "tracker_mode": "whitelist", "whitelist_path": os.path.join(_lib.FILES, "whitelist").replace("\\", "/"), "blacklist_path": BLACKLIST,
    "api_enabled": "1", "index_enabled": "0", "rate_limit": "50", "rate_limit_whitelist": "100", "transparency_enabled": "1", "net_monitor_enabled": "1",
    "whitelist_scrape_url": "http://127.0.0.1:9/scrape", "index_source_url": "http://127.0.0.1:9/scrape", "stats_timeline_enabled": "0", "users_enabled": "0"})
_lib.php("foreach (['whitelist_files', 'whitelist', 'banned_hashes', 'api_bans', 'api_clients', 'reports', 'archives', 'appeals', 'appeal_archives', 'sent_emails',"
         " 'stats_samples', 'stats_samples_5m', 'stats_samples_1h', 'index_hashes', 'index_files', 'net_samples', 'antispam_state'] as $t) $db->exec(\"DELETE FROM `$t`\");")
BASE = _lib.site()
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
CSRF = None
FAILS = 0


def call(endpoint, method="GET", body=None, headers=None, raw=False):
    url = BASE + "api.php?endpoint=" + endpoint
    data = None
    h = {"Accept": "application/json"}
    if body is not None:
        data = json.dumps(body).encode()
        h["Content-Type"] = "application/json"
    if CSRF:
        h["X-CSRF-Token"] = CSRF
    if headers:
        h.update(headers)
    req = urllib.request.Request(url, data=data, method=method, headers=h)
    try:
        with opener.open(req, timeout=20) as r:
            txt = r.read().decode()
            return r.status, (txt if raw else json.loads(txt or "{}"))
    except urllib.error.HTTPError as e:
        txt = e.read().decode()
        try:
            return e.code, (txt if raw else json.loads(txt or "{}"))
        except Exception:
            return e.code, txt


def check(name, cond, info=""):
    global FAILS
    print(("PASS " if cond else "FAIL ") + name + ("" if cond else "  -> " + str(info)[:400]))
    if not cond:
        FAILS += 1


with opener.open(BASE + "?action=admin") as r:
    html = r.read().decode()
m = re.search(r'name="csrf_token" value="([a-f0-9]+)"', html)
CSRF = m.group(1) if m else None
check("csrf token found on login page", CSRF is not None)

s, j = call("admin/login", "POST", {"username": "admin", "password": _lib.ADMIN_PASS, "csrf_token": CSRF})
check("admin login", s == 200 and j.get("success"), j)

s, j = call("admin/whitelist_status")
check("whitelist_status", s == 200 and j.get("mode") == "whitelist" and "counts" in j, j)
print("   status warnings:", [w["text"][:80] for w in j.get("warnings", [])])

s, j = call("admin/check_list_path", "POST", {"list": "whitelist", "path": ""})
check("the test of a list's path falls back to the saved one", s == 200 and "ok" in j and j["path"] != "", j)
print("   path check:", j.get("ok"), j.get("errors"), j.get("suggestions"))

magnet = "magnet:?xt=urn:btih:ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12&dn=Test+Torrent+%3Cimg+src%3Dx%3E&tr=udp%3A%2F%2Ftracker.example.org%3A6969%2Fannounce"
s, j = call("admin/whitelist_add", "POST", {"input": magnet + "\nAB12AB12AB12AB12AB12AB12AB12AB12AB12AB13\nnotahash\nurn:btih:c0ffeec0ffeec0ffeec0ffeec0ffeec0ffeec0ff"})
check("whitelist_add", s == 200 and j.get("success") and j["summary"]["added"] == 3 and j["summary"]["invalid"] == 1, j)
print("   file:", j.get("file"), "reload:", j.get("reload"))

s, j = call("admin/whitelist_add", "POST", {"input": magnet})
check("whitelist_add duplicate -> exists", s == 200 and j["summary"]["exists"] == 1, j)

s, j = call("admin/fetch_whitelist&sort=ip:asc,id:desc&search=ab12ab")
check("fetch_whitelist hash prefix search", s == 200 and j["total"] == 2, j)
rows = j["rows"]
row_id = rows[0]["id"]
name_row = [r for r in rows if r["info_hash"] == "ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12"][0]
check("dn= name cleaned & stored", name_row["name"] == "Test Torrent <img src=x>", name_row["name"])

s, j = call("admin/fetch_whitelist&search=Torrent")
check("fetch_whitelist name search (fulltext/like)", s == 200 and j["total"] >= 1, j)

s, j = call("admin/fetch_whitelist&group=ip")
check("fetch_whitelist group by ip", s == 200 and j["rows"] and all("ip_group" in r and "ip_count" in r for r in j["rows"]), j)

s, j = call("admin/whitelist_item&id=%d" % row_id)
check("whitelist_item", s == 200 and j["item"]["id"] == row_id and j["magnet"].startswith("magnet:?xt=urn:btih:"), j)

s, j = call("admin/whitelist_regenerate", "POST", {"reload": False})
check("whitelist_regenerate", s == 200 and j.get("success") and j["count"] == 3, j)

s, j = call("admin/whitelist_ban", "POST", {"hashes": ["ab12ab12ab12ab12ab12ab12ab12ab12ab12ab13"], "reason": "test ban"})
check("whitelist_ban", s == 200 and j.get("success") and j["banned"] == 1 and j["affected"] == 1, j)

s, j = call("whitelist_check&hash=ab12ab12ab12ab12ab12ab12ab12ab12ab12ab13")
check("whitelist_check banned", s == 200 and j["banned"] is True and j["whitelisted"] is False, j)

s, j = call("admin/whitelist_status")
check("status count active after ban", j["counts"]["active"] == 2 and j["state"]["count"] == 2, j.get("state"))

s, j = call("admin/fetch_banned")
check("fetch_banned", s == 200 and j["total"] == 1 and j["rows"][0]["reason"] == "test ban", j)

s, j = call("admin/whitelist_unban", "POST", {"hash": "ab12ab12ab12ab12ab12ab12ab12ab12ab12ab13"})
check("whitelist_unban", s == 200 and j.get("success"), j)
s, j = call("admin/whitelist_status")
check("status count active after unban", j["counts"]["active"] == 3, j["counts"])

s, j = call("admin/banned_add", "POST", {"input": "deadbeefdeadbeefdeadbeefdeadbeefdeadbeef", "reason": "manual"})
check("banned_add", s == 200 and j["banned"] == 1, j)
s, j = call("admin/whitelist_add", "POST", {"input": "deadbeefdeadbeefdeadbeefdeadbeefdeadbeef"})
check("add banned hash -> banned status", j["summary"]["banned"] == 1, j)

s, j = call("admin/whitelist_fetch_meta", "POST", {"ids": [row_id]})
check("whitelist_fetch_meta", s == 200 and "queued" in j, j)
s, j = call("admin/whitelist_scrape", "POST", {"id": row_id})
check("whitelist_scrape (no tracker) -> success false", s == 200 and j.get("success") is False, j)
s, j = call("admin/whitelist_meta_queue", "POST", {"scope": "missing_failed"})
check("whitelist_meta_queue missing_failed", s == 200 and j.get("success") is True and isinstance(j.get("queued"), int) and j["queued"] >= 0, j)
_lib.change("INSERT INTO whitelist (info_hash, name, total_size, source, ip, ip_bucket, meta_status, meta_error, meta_priority) VALUES (?, 'Known already', 5, 'admin', '', '', 'pending', 'timeout', 10),"
            " (?, NULL, NULL, 'admin', '', '', 'pending', NULL, 10)", "d1" * 20, "d2" * 20)
s, j = call("admin/whitelist_meta_queue", "POST", {"scope": "restore"})
check("what is known already leaves the queue, what is not stays in it", s == 200 and j["restored"] >= 1 and [r["meta_status"] for r in _lib.rows("SELECT meta_status FROM whitelist WHERE info_hash IN (?, ?) ORDER BY info_hash", "d1" * 20, "d2" * 20)]
      == ["done", "pending"], (s, j))
_lib.change("DELETE FROM whitelist WHERE info_hash IN (?, ?)", "d1" * 20, "d2" * 20)
s, j = call("admin/whitelist_meta_queue", "POST", {"scope": "bogus"})
check("whitelist_meta_queue bad scope -> 400", s == 400, (s, j))
s, j = call("admin/whitelist_scrape_bulk", "POST", {"scope": "stale"})
check("whitelist_scrape_bulk stale (no tracker) -> success, scraped>=0, no 500", s == 200 and j.get("success") is True and isinstance(j.get("scraped"), int) and j["scraped"] >= 0 and j.get("truncated") is False, (s, j))
s, j = call("admin/whitelist_scrape_bulk", "POST", {"scope": "page", "ids": [row_id]})
check("whitelist_scrape_bulk page (no tracker) -> success, scraped>=0", s == 200 and j.get("success") is True and j.get("scraped", -1) >= 0 and j.get("requests", 0) >= 1, (s, j))

s, j = call("admin/api_client_create", "POST", {"label": "smoke"})
check("api_client_create", s == 200 and j.get("bearer"), j)
bearer = j["bearer"]
client_id = j["id"]
s, j = call("admin/fetch_api_clients")
check("fetch_api_clients", s == 200 and any(c["id"] == client_id for c in j["clients"]), j)

def s2s(endpoint, method="GET", body=None, token=bearer):
    url = BASE + "api.php?endpoint=" + endpoint
    data = json.dumps(body).encode() if body is not None else None
    h = {"Accept": "application/json", "Content-Type": "application/json"}
    if token is not None:
        h["Authorization"] = "Bearer " + token
    req = urllib.request.Request(url, data=data, method=method, headers=h)
    try:
        with urllib.request.urlopen(req, timeout=20) as r:
            return r.status, json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read().decode() or "{}")
        except Exception:
            return e.code, {}

s, j = s2s("v1/whitelist/ping")
check("v1 ping ok", s == 200 and j.get("ok") and j.get("mode") == "whitelist", j)
s, j = s2s("v1/whitelist/submit", "POST", {"items": [{"magnet": "magnet:?xt=urn:btih:1111111111111111111111111111111111111111&dn=Forum+Post", "ref": {"post_id": 5, "discussion_id": 2, "url": "https://forum.example.org/d/2/1"}}, {"hash": "ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12"}, {"hash": "zzz"}], "source": "forum"})
check("v1 submit", s == 200 and j.get("ok") and j["summary"]["added"] == 1 and j["summary"]["exists"] == 1 and j["summary"]["invalid"] == 1, j)
s, j = call("admin/api_client_create", "POST", {"label": "smoke review", "auto_approve": 0,
                                                "required_fields": ["name"]})
check("a key can be created that holds submissions and demands a title",
      s == 200 and j.get("auto_approve") is False and j.get("required_fields") == ["name"], j)
rev_key = j.get("bearer")
s, j = s2s("v1/whitelist/submit", "POST", {"items": [
    {"hash": "9911991199119911991199119911991199119911", "name": "Held For Review"},
    {"hash": "9922992299229922992299229922992299229922"},
]}, token=rev_key)
check("its submissions come back PENDING, not added",
      s == 200 and j["results"][0]["status"] == "pending" and j["summary"].get("pending") == 1, j)
check("… and an item without the title it demands is refused, naming the field",
      j["results"][1]["status"] == "invalid" and j["results"][1].get("error") == "missing_name", j["results"][1])
check("… and the reply repeats the key's own settings",
      j.get("auto_approve") is False and j.get("required_fields") == ["name"], j)

HELD = "9911991199119911991199119911991199119911"
s, j = s2s("v1/whitelist/status&hash=" + HELD, token=rev_key)
check("v1 status: a held row reads back as pending, as theirs, and as not served",
      s == 200 and j["results"][0]["status"] == "pending" and j["results"][0]["mine"] is True
      and j["results"][0]["served"] is False, j)
s, j = call("admin/whitelist_review", "POST", {"op": "reject", "hashes": [HELD], "note": "Duplicate of an earlier post"})
check("a moderator turns it down with a note", s == 200 and j.get("changed") == 1, j)
s, j = s2s("v1/whitelist/status", "POST", {"items": [
    "magnet:?xt=urn:btih:" + HELD,
    "0000000000000000000000000000000000000000",
    "not a hash",
]}, token=rev_key)
check("v1 status: the partner is told the decision AND the reason",
      s == 200 and j["results"][0]["status"] == "rejected"
      and j["results"][0]["review_note"] == "Duplicate of an earlier post"
      and j["results"][0]["reviewed_at"], j)
check("… a hash this tracker never saw is 'unknown', not an error", j["results"][1]["status"] == "unknown", j["results"][1])
check("… and something that is not a hash is 'invalid', still with an index", j["results"][2]["status"] == "invalid", j["results"][2])
s, j = s2s("v1/whitelist/status&hash=" + HELD)
check("v1 status: another key sees the decision but not the note",
      s == 200 and j["results"][0]["status"] == "rejected" and j["results"][0]["mine"] is False
      and j["results"][0]["review_note"] is None, j)
s, j = s2s("v1/whitelist/status", "POST", {"items": []}, token=rev_key)
check("v1 status: an empty batch is refused rather than answered with nothing", s == 422, (s, j))

s, j = s2s("v1/whitelist/ping", token=None)
check("v1 no auth -> 401", s == 401, (s, j))
s, j = s2s("v1/whitelist/ping", token=bearer[:17] + "0" * 64)
check("v1 bad secret -> 403", s == 403, (s, j))
s, j = call("admin/fetch_api_bans&status=all")
check("no ban row for exempt localhost", s == 200 and j["total"] == 0, j)
s, j = call("admin/api_ban_add", "POST", {"ip": "203.0.113.9", "days": 3, "reason": "smoke"})
check("api_ban_add", s == 200 and j.get("success"), j)
ban_id = j["id"]
s, j = call("admin/fetch_api_bans&id=%d" % ban_id)
check("fetch_api_bans single", s == 200 and j["ban"]["ip"] == "203.0.113.9", j)
s, j = call("admin/api_ban_lift", "POST", {"id": ban_id})
check("api_ban_lift", s == 200 and j.get("lifted"), j)
s, j = call("admin/save_settings", "POST", {"api_ban_exempt_ips": "", "api_rate_limit_per_min": "3"})
check("rate limit settings saved", s == 200, (s, j))
codes = [s2s("v1/whitelist/ping")[0] for _ in range(6)]
check("rate limit: the first requests still pass", codes[:3] == [200, 200, 200], codes)
check("rate limit: going over answers 429", 429 in codes, codes)
hdr_retry = None
try:
    req = urllib.request.Request(BASE + "api.php?endpoint=v1/whitelist/ping", method="GET")
    req.add_header("Authorization", "Bearer " + bearer)
    urllib.request.urlopen(req)
except urllib.error.HTTPError as e:
    hdr_retry = e.headers.get("Retry-After")
check("rate limit: 429 carries Retry-After", hdr_retry is not None and hdr_retry.isdigit() and 0 < int(hdr_retry) <= 60, hdr_retry)
s, j = call("admin/save_settings", "POST", {"api_rate_limit_per_min": "0"})
check("rate limit off (0) lets traffic through again", s == 200 and s2s("v1/whitelist/ping")[0] == 200, (s, j))
s, j = call("admin/save_settings", "POST", {"api_ban_exempt_ips": "127.0.0.1, ::1", "api_rate_limit_per_min": "60"})
check("rate limit settings restored", s == 200, (s, j))

def plain_get(url, headers=None):
    req = urllib.request.Request(url, headers=headers or {})
    try:
        with urllib.request.urlopen(req, timeout=20) as r:
            return r.status, r.read().decode(errors="replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode(errors="replace")

s, j = call("admin/save_settings", "POST", {"health_token": ""})
check("health: the token can be cleared", s == 200, (s, j))
st, body = plain_get(BASE + "?action=health")
check("health: with no token set, the address is one nobody knows", st == 404 and not body.lstrip().startswith("{"), st)
HTOK = "smoke-health-token-9f2c41ab77"
s, j = call("admin/save_settings", "POST", {"health_token": HTOK})
check("health: a token can be set", s == 200, (s, j))
st, body = plain_get(BASE + "?action=health")
check("health: without the token it is still one nobody knows", st == 404 and not body.lstrip().startswith("{"), st)
st, body = plain_get(BASE + "?action=health&token=wrong-but-long-enough-token")
check("health: a WRONG token gets exactly the same — never a 403 that confirms the secret",
      st == 404 and not body.lstrip().startswith("{"), st)
st, body = plain_get(BASE + "?action=health&token=" + HTOK)
hj = json.loads(body) if body.lstrip().startswith("{") else {}
check("health: with the token it answers JSON",
      st in (200, 503) and hj.get("status") in ("ok", "warn", "fail"), (st, body[:160]))
check("health: which carries the schema, the mode and the queues",
      isinstance(hj.get("schema"), dict) and isinstance(hj.get("mode"), dict) and isinstance(hj.get("queues"), dict), body[:200])
check("health: and 503 exactly when it says fail",
      (st == 503) == (hj.get("status") == "fail"), (st, hj.get("status")))
st2, body2 = plain_get(BASE + "?action=health", {"X-Health-Token": HTOK})
check("health: the header works too, so the token need not be in the access log",
      st2 == st and body2.lstrip().startswith("{"), (st2, body2[:120]))
s, j = call("admin/save_settings", "POST", {"health_token": "short"})
st, body = plain_get(BASE + "?action=health&token=short")
check("health: a token below the floor switches the endpoint OFF rather than protecting it weakly",
      st == 404 and not body.lstrip().startswith("{"), st)
call("admin/save_settings", "POST", {"health_token": ""})

s, j = call("admin/api_client_update", "POST", {"id": client_id, "enabled": 0})
check("api_client_update disable", s == 200 and j.get("success"), j)
s, j = s2s("v1/whitelist/ping")
check("disabled key -> 403 (no ban)", s == 403, (s, j))
s, j = call("admin/api_client_delete", "POST", {"id": client_id, "force": 1})
check("api_client_delete", s == 200 and j.get("success"), j)

s, j = call("whitelist_submit", "POST", {"input": "ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12", "csrf_token": CSRF})
check("public submit without captcha config -> 503", s == 503 and j.get("error") == "registration_unavailable", (s, j))

s, j = call("submit_report", "POST", {"csrf_token": CSRF, "name": "Rep Orter", "representative": "ACME", "company": "ACME Inc", "email": "rep@example.org", "objectTitle": "Thing", "link": "https://example.org/x", "infoHash": "ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12"})
check("submit_report whitelist mode", s == 200 and j.get("success") and j.get("whitelisted") is True, j)
rid = j.get("id")
s, j = call("admin/block_hash", "POST", {"id": rid})
check("block_hash -> banned", s == 200 and j.get("success"), j)
s, j = call("whitelist_check&hash=ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12")
check("hash banned after block", j["banned"] is True, j)
s, j = call("check_block&hash=ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12")
check("check_block reports blocked", j["blocked"] is True, j)

s, j = call("admin/fetch_whitelist&banned=all")
ids = [r["id"] for r in j["rows"]]
s, j = call("admin/whitelist_delete", "POST", {"ids": ids})
check("whitelist_delete cleanup", s == 200 and j["removed"] == len(ids), j)
s, j = call("admin/whitelist_regenerate", "POST", {"reload": False})
check("regenerate refuses empty file", s == 200 and j.get("success") is False and j.get("error", "").startswith("Refusing"), j)

from datetime import datetime
from zoneinfo import ZoneInfo
REPO = _lib.ROOT
SCRAPE = _lib.start_script("_scrape.php")
example = {"mon": {"from": "10:00", "to": "02:30"}, "tue": {"from": "10:00", "to": "02:30"}, "wed": {"from": "10:00", "to": "02:30"},
           "thu": {"from": "10:00", "to": "02:30"}, "fri": {"from": "10:00", "to": "02:30"}, "sat": "all", "sun": "all"}
s, j = call("admin/save_settings", "POST", {"tracker_schedule": json.dumps({"mon": "sometimes"})})
check("save_settings rejects bad schedule value", s == 400, (s, j))
s, j = call("admin/save_settings", "POST", {"tracker_schedule": json.dumps({"mon": {"from": "25:00", "to": "02:00"}})})
check("save_settings rejects bad schedule time", s == 400, (s, j))
s, j = call("admin/save_settings", "POST", {"tracker_schedule": json.dumps({"mon": "all", "xyz": "all"})})
check("save_settings rejects unknown schedule key", s == 400, (s, j))
s, j = call("admin/save_settings", "POST", {"tracker_schedule_tz": "Mars/Olympus"})
check("save_settings rejects bad timezone", s == 400, (s, j))
s, j = call("admin/save_settings", "POST", {"tracker_mode_switch_cmd": "sudo x; rm -rf /"})
check("save_settings rejects switch cmd with metacharacters", s == 400, (s, j))

TRANSPORT_UNCHANGED = {"cookie_secure_mode": "auto", "client_proto_header": "X-Forwarded-Proto",
                       "hsts_enabled": "0", "hsts_max_age": "86400",
                       "hsts_include_subdomains": "0", "hsts_preload": "0"}
body = dict(TRANSPORT_UNCHANGED); body["api_rate_limit_per_min"] = "60"
s, j = call("admin/save_settings", "POST", body)
check("transport guards do not fire when the posted transport values match the stored ones",
      s == 200 and j.get("success"), (s, j))
s, j = call("admin/save_settings", "POST", dict(TRANSPORT_UNCHANGED, cookie_secure_mode="always"))
check("cookie_secure_mode=always is refused over plain HTTP (it would lock the operator out)",
      s == 400, (s, j))
s, j = call("admin/save_settings", "POST", dict(TRANSPORT_UNCHANGED, hsts_enabled="1"))
check("HSTS cannot be switched on from a plain-HTTP request", s == 400, (s, j))
s, j = call("admin/save_settings", "POST", dict(TRANSPORT_UNCHANGED, hsts_preload="1"))
check("the preload token is refused without includeSubDomains and a year of max-age",
      s == 400, (s, j))
s, j = call("admin/save_settings", "POST", dict(TRANSPORT_UNCHANGED, trusted_proxy_ips="10.0.0.0/33",
                                                confirm_password=_lib.ADMIN_PASS))
check("a malformed CIDR in the trusted-proxy box is refused", s == 400, (s, j))
s, j = call("admin/save_settings", "POST", dict(TRANSPORT_UNCHANGED, trusted_proxy_ips="0.0.0.0/0",
                                                confirm_password=_lib.ADMIN_PASS))
check("a range wide enough to trust the whole internet is refused", s == 400, (s, j))
s, j = call("admin/save_settings", "POST", dict(TRANSPORT_UNCHANGED, trusted_proxy_ips="10.0.0.0/24, 2001:db8::/32"))
check("changing whom the server trusts asks for the owner password first",
      s == 403 and j.get("reauth_required") is True, (s, j))
s, j = call("admin/save_settings", "POST", dict(TRANSPORT_UNCHANGED, trusted_proxy_ips="10.0.0.0/24, 2001:db8::/32",
                                                confirm_password=_lib.ADMIN_PASS))
check("a narrow v4 range and a v6 range are accepted together", s == 200 and j.get("success"), (s, j))
s, j = call("admin/save_settings", "POST", dict(TRANSPORT_UNCHANGED, trusted_proxy_ips="",
                                                confirm_password=_lib.ADMIN_PASS))
check("and the box can be emptied again", s == 200 and j.get("success"), (s, j))
s, j = call("admin/save_settings", "POST", {"tracker_schedule_enabled": "1", "tracker_schedule": json.dumps(example), "tracker_schedule_tz": "Europe/Warsaw", "tracker_mode_switch_cmd": "", "confirm_password": _lib.ADMIN_PASS})
check("save_settings enables schedule", s == 200 and j.get("success"), (s, j))
now = datetime.now(ZoneInfo("Europe/Warsaw"))
minute = now.weekday() * 1440 + now.hour * 60 + now.minute
windows = [(d * 1440 + 600, (d + 1) * 1440 + 150) for d in range(5)] + [(5 * 1440, 6 * 1440), (6 * 1440, 7 * 1440)]
expected = "whitelist" if any(s0 <= m < e0 for (s0, e0) in windows for m in (minute, minute + 10080)) else "blacklist"
print("   now (Warsaw):", now.strftime("%a %H:%M"), "-> expected mode:", expected)
s, j = call("admin/whitelist_status")
sc = j.get("schedule") or {}
check("whitelist_status has schedule item (enabled, desired)", s == 200 and sc.get("enabled") is True and sc.get("desired") == expected and sc.get("valid") is True, sc)
check("whitelist_status schedule describe", sc.get("describe") == "Mon–Fri 10:00–02:30 (next day), Sat–Sun all day (Europe/Warsaw)", sc.get("describe"))
with opener.open(BASE + "?action=whitelist") as r:
    html = r.read().decode()
check("public whitelist page shows the schedule notice + registration UI", "Whitelist hours:" in html and "wl-schedule-notice" in html and ('id="wl-form"' in html or 'id="wl-check-form"' in html) and "open (blacklist) mode</strong>: every torrent" not in html, html[:300])
check("nav shows Whitelist link under schedule", "?action=whitelist" in html.split("</nav>")[0], html[:300])
s, j = call("whitelist_submit", "POST", {"input": "ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12", "csrf_token": CSRF})
check("public submit gate under schedule -> 503 (captcha), not registration_disabled", s == 503 and j.get("error") == "registration_unavailable", (s, j))
cli = subprocess.run(["php", "tools/whitelist_cli.php", "mode"], cwd=REPO, capture_output=True, text=True, timeout=60)
check("cli mode prints schedule", cli.returncode == 0 and "schedule=on" in cli.stdout and ("desired=" + expected) in cli.stdout, cli.stdout + cli.stderr)
cli = subprocess.run(["php", "tools/whitelist_cli.php", "mode", "--apply"], cwd=REPO, capture_output=True, text=True, timeout=120)
print("   cli apply:", " | ".join(l for l in cli.stdout.strip().splitlines() if l.startswith("apply:")))
check("cli mode --apply exits 0", cli.returncode == 0, cli.stdout + cli.stderr)
s, j = call("admin/whitelist_status")
check("tracker_mode follows the schedule after apply (%s)" % expected, s == 200 and j.get("mode") == expected, j.get("mode"))
sc = j.get("schedule") or {}
if expected == "blacklist":
    check("apply recorded a switch (whitelist->blacklist)", sc.get("last_result") == "ok" and sc.get("last_to") == "blacklist", sc)
    bl_path = BLACKLIST
    try:
        bl = [l.strip() for l in open(bl_path, encoding="utf-8") if l.strip()]
    except FileNotFoundError:
        bl = []
    check("banned hashes synced into the blacklist file at switch", "deadbeefdeadbeefdeadbeefdeadbeefdeadbeef" in bl, bl[-5:])
else:
    check("apply was a no-op (already whitelist)", sc.get("last_result") in (None, "ok"), sc)
cli = subprocess.run(["php", "tools/janitor.php", "-v"], cwd=REPO, capture_output=True, text=True, timeout=60)
check("janitor -v runs with schedule on", "schedule=on" in cli.stdout and "[schedule]" not in cli.stdout + cli.stderr, cli.stdout + cli.stderr)
s, j = call("admin/save_settings", "POST", {"tracker_schedule_enabled": "0", "tracker_mode": "whitelist", "tracker_mode_switch_cmd": "sudo -n /usr/local/sbin/tracker-mode.sh", "confirm_password": _lib.ADMIN_PASS})
check("save_settings disables schedule + restores whitelist mode", s == 200 and j.get("success"), (s, j))
s, j = call("admin/whitelist_status")
check("mode whitelist, schedule off", j.get("mode") == "whitelist" and (j.get("schedule") or {}).get("enabled") is False, (j.get("mode"), j.get("schedule")))
cli = subprocess.run(["php", "tools/whitelist_cli.php", "mode", "--apply"], cwd=REPO, capture_output=True, text=True, timeout=60)
check("cli apply with schedule off is a no-op", cli.returncode == 0 and "schedule=off" in cli.stdout and "skipped=disabled" in cli.stdout, cli.stdout + cli.stderr)
s, j = call("admin/whitelist_status")
check("mode still whitelist after no-op apply", j.get("mode") == "whitelist", j.get("mode"))

s, j = call("admin/save_settings", "POST", {"captcha_provider": "bogus"})
check("save_settings rejects unknown captcha provider", s == 400, (s, j))
s, j = call("admin/save_settings", "POST", {"recaptcha_enabled": "1", "captcha_provider": "recaptcha_v3", "recaptcha_on_login": "1",
                                            "recaptcha_v3_site_key": "6LfakeSiteKey_v3", "recaptcha_v3_secret": "6LfakeSecret_v3", "recaptcha_v3_min_score": "0.7"})
check("save_settings accepts recaptcha_v3 provider", s == 200 and j.get("success"), (s, j))
with opener.open(BASE + "?action=whitelist") as r:
    html = r.read().decode()
check("public whitelist page loads the v3 script + CAPTCHA_PROVIDER + notice",
      "recaptcha/api.js?render=6LfakeSiteKey_v3" in html and "const CAPTCHA_PROVIDER = 'recaptcha_v3'" in html
      and 'id="wl-form"' in html and "protected by reCAPTCHA" in html, html[:300])
with urllib.request.urlopen(BASE + "?action=admin") as r:
    html = r.read().decode()
check("the panel's sign-in form (login captcha on) loads the v3 script", "recaptcha/api.js?render=6LfakeSiteKey_v3" in html and "const CAPTCHA_PROVIDER = 'recaptcha_v3'" in html, html[:300])
with opener.open(BASE + "?action=settings") as r:
    html = r.read().decode()
check("settings page shows v3 fields + min score 0.7", 'name="recaptcha_v3_min_score" value="0.7"' in html and 'value="recaptcha_v3" selected' in html, html[:300])
s, j = call("admin/save_settings", "POST", {"recaptcha_v3_min_score": "1.7"})
with opener.open(BASE + "?action=settings") as r:
    html = r.read().decode()
check("min score clamped to 1.0", s == 200 and 'name="recaptcha_v3_min_score" value="1.0"' in html, html[:300])
s, j = call("whitelist_submit", "POST", {"input": "ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12", "csrf_token": CSRF})
check("public submit under v3 without token -> 400 captcha_required", s == 400 and j.get("captcha_required") is True, (s, j))
s, j = call("whitelist_submit", "POST", {"input": "ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12", "csrf_token": CSRF, "captcha_token": "bogus-token"})
check("public submit under v3 with bogus token -> fails closed", s == 400 and j.get("captcha_required") is True, (s, j))
s, j = call("admin/save_settings", "POST", {"recaptcha_enabled": "0", "captcha_provider": "recaptcha", "recaptcha_on_login": "0",
                                            "recaptcha_v3_site_key": "", "recaptcha_v3_secret": "", "recaptcha_v3_min_score": "0.5"})
check("save_settings restores captcha state", s == 200 and j.get("success"), (s, j))
s, j = call("whitelist_submit", "POST", {"input": "ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12", "csrf_token": CSRF})
check("public submit after restore -> 503 again", s == 503 and j.get("error") == "registration_unavailable", (s, j))
with opener.open(BASE + "?action=whitelist") as r:
    html = r.read().decode()
check("whitelist page has no captcha loader after restore", "recaptcha/api.js" not in html and "CAPTCHA_PROVIDER" not in html, html[:300])

s, j = call("admin/save_settings", "POST", {"stats_timeline_enabled": "1", "stats_timeline_interval": "5", "stats_timeline_raw_days": "0",
                                            "stats_timeline_keep_days": "9999", "stats_timeline_public": "0", "tracker_stats_enabled": "1",
                                            "tracker_stats_url": "http://127.0.0.1:8090/stats?mode=everything"})
check("timeline settings saved", s == 200 and j.get("success"), (s, j))
with opener.open(BASE + "?action=settings") as r:
    html = r.read().decode()
check("timeline settings clamped (interval 30, raw 1, keep 3650) + section present",
      'name="stats_timeline_interval" value="30"' in html and 'name="stats_timeline_raw_days" value="1"' in html
      and 'name="stats_timeline_keep_days" value="3650"' in html and 'id="section-timeline"' in html, html[:300])
s, j = call("stats_timeline&range=24h")
check("stats_timeline as admin (non-public) -> 200 with series", s == 200 and j.get("success") and "t" in j and "seeds" in j and j.get("table") in ("raw", "5m", "1h"), (s, str(j)[:200]))
with opener.open(BASE + "api.php?endpoint=stats_timeline&range=24h") as r:
    cc = r.headers.get("Cache-Control", "")
check("stats_timeline admin-only -> Cache-Control private/no-store (not public)", "public" not in cc and "no-store" in cc, cc)
s, j = call("stats_timeline&range=2w&series=seeds,udp_rps")
check("stats_timeline series filter keeps only t/mode + requested", s == 200 and set(["t", "mode", "seeds", "udp_rps"]) <= set(j) and "leechers" not in j, list(j)[:20])
s, j = call("stats_timeline&range=9d")
check("stats_timeline unknown range -> 400", s == 400, (s, j))
with opener.open(BASE + "?action=admin-traffic") as r:
    html = r.read().decode()
check("admin traffic page has the timeline card + uPlot", 'id="wl-timeline"' in html and "uPlot.iife.min.js" in html and "stats-timeline.js" in html, html[:300])
for page, label in [("admin-whitelist", "whitelist"), ("admin-index", "index")]:
    with opener.open(BASE + "?action=" + page) as r:
        h2 = r.read().decode()
    check("admin %s page does not carry the swarm timeline" % label,
          "stats-timeline.js" not in h2 and 'id="wl-timeline"' not in h2, h2[:200])
with opener.open(BASE + "?action=admin-whitelist") as r:
    hw = r.read().decode()
check("the whitelist page pulls no chart library at all", "uPlot" not in hw, hw[:200])
with opener.open(BASE + "?action=admin-index") as r:
    hi = r.read().decode()
check("the index page carries its own scrape-coverage chart, drawn without a chart library",
      'id="idx-cov-card"' in hi and "admin-index-coverage.js" in hi
      and "uPlot.iife.min.js" not in hi and "uPlot.min.css" not in hi, hi[:300])
check("every panel page links every panel page", all(
    ('?action=' + a) in html for a in ["admin", "admin-whitelist", "admin-index", "admin-traffic", "admin-users", "admin-moderation", "admin-backups", "settings"]), html[:300])
check("the current page is marked active in the nav", 'btn btn-sm btn-outline-info active"' in html, html[:300])
anon = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
try:
    with anon.open(BASE + "api.php?endpoint=stats_timeline&range=24h") as r:
        s_anon = r.status
except urllib.error.HTTPError as e:
    s_anon = e.code
check("stats_timeline anonymous while not public -> 403", s_anon == 403, s_anon)
with anon.open(BASE + "?action=stats") as r:
    html = r.read().decode()
check("public stats page hides the chart while not public", 'id="stats-timeline"' not in html and "uPlot" not in html, html[:200])
s, j = call("admin/save_settings", "POST", {"stats_timeline_public": "1"})
with anon.open(BASE + "?action=stats") as r:
    html = r.read().decode()
check("public stats page shows the chart when public", 'id="stats-timeline"' in html and "assets/vendor/uplot/uPlot.iife.min.js" in html and "stats-timeline.js" in html, html[:200])
try:
    with anon.open(BASE + "api.php?endpoint=stats_timeline&range=24h") as r:
        s_anon = r.status; j_anon = json.loads(r.read().decode())
except urllib.error.HTTPError as e:
    s_anon = e.code; j_anon = {}
check("stats_timeline anonymous when public -> 200", s_anon == 200 and j_anon.get("success"), (s_anon, str(j_anon)[:120]))
req = urllib.request.Request(BASE + "api.php?endpoint=stats_timeline&range=2w", headers={"Accept-Encoding": "gzip"})
with anon.open(req) as r:
    cc = r.headers.get("Cache-Control", ""); enc = r.headers.get("Content-Encoding", ""); body = r.read()
check("stats_timeline public -> Cache-Control public (+ gzip when payload is large)", "public" in cc and (enc == "gzip" or len(body) < 4096), (cc, enc, len(body)))
check("stats_timeline 2w alias shares the 14d cache file", os.path.isfile(os.path.join(_lib.ROOT, "config", "stats_timeline_14d.json")) and not os.path.isfile(os.path.join(_lib.ROOT, "config", "stats_timeline_2w.json")))
for f in ["assets/vendor/uplot/uPlot.iife.min.js", "assets/vendor/uplot/uPlot.min.css", "assets/js/stats-timeline.js"]:
    with anon.open(BASE + f) as r:
        body = r.read()
    check("asset served: " + f, r.status == 200 and len(body) > 1000, len(body))
s, j = call("admin/save_settings", "POST", {"stats_timeline_enabled": "0"})
s, j = call("stats_timeline&range=24h")
check("stats_timeline disabled -> 403", s == 403, (s, j))
s, j = call("admin/save_settings", "POST", {"stats_timeline_enabled": "1", "stats_timeline_interval": "60", "stats_timeline_raw_days": "7", "stats_timeline_keep_days": "60"})

s, j = call("admin/save_settings", "POST", {"index_enabled": "1", "index_source_url": SCRAPE + "/scrape?n=300",
                                            "index_min_seeders": "1", "index_poll_minutes": "5", "index_max_rows": "50000",
                                            "index_grace_days": "3", "index_protect_days": "10", "index_meta_daily_budget": "20",
                                            "whitelist_scrape_url": SCRAPE + "/scrape"})
check("index settings saved", s == 200 and j.get("success"), (s, j))
s, j = call("admin/index_status")
check("index_status enabled", s == 200 and j.get("enabled") is True and "counts" in j, (s, str(j)[:150]))
s, j = call("admin/index_poll_now", "POST", {})
check("index_poll_now scrapes the fake tracker (entries=300, kept>0)", s == 200 and j.get("success") is True and j.get("entries") == 300 and j.get("kept", 0) > 0, (s, str(j)[:200]))
kept = j.get("kept", 0)
s, j = call("admin/fetch_index&page=1&sort=seeders:desc")
check("fetch_index lists rows", s == 200 and j.get("total", 0) == kept and len(j.get("rows", [])) > 0, (s, j.get("total")))
first_hash = j["rows"][0]["info_hash"]
check("fetch_index rows sorted by seeders desc", j["rows"][0]["last_seeders"] >= j["rows"][-1]["last_seeders"])
s, j = call("admin/index_item&hash=" + first_hash)
check("index_item returns item + magnet + files array", s == 200 and j["item"]["info_hash"] == first_hash and j["magnet"].startswith("magnet:?xt=urn:btih:") and isinstance(j.get("files"), list), (s, str(j)[:150]))
s, j = call("admin/index_item&hash=notahash")
check("index_item invalid hash -> 400", s == 400, (s, j))
s, j = call("admin/index_scrape_bulk", "POST", {"scope": "all"})
check("index_scrape_bulk all -> success (S/L refreshed against fake tracker)", s == 200 and j.get("success") is True and j.get("scraped", -1) >= 0, (s, str(j)[:150]))
s, j = call("admin/index_fetch_meta", "POST", {"scope": "missing"})
check("index_fetch_meta scope -> how many", s == 200 and j.get("success") is True and isinstance(j.get("n"), int), (s, j))
s, j = call("admin/index_fetch_meta", "POST", {"hashes": [first_hash]})
check("index_fetch_meta hashes -> queued>=1", s == 200 and j.get("queued", 0) >= 1, (s, j))
s, j = call("admin/index_promote", "POST", {"hashes": [first_hash]})
check("index_promote -> whitelist (promoted 1)", s == 200 and j.get("success") is True and j.get("promoted") == 1, (s, j))
s, j = call("whitelist_check&hash=" + first_hash)
check("promoted hash now whitelisted", s == 200 and j.get("whitelisted") is True, (s, j))
s, j = call("admin/fetch_index&search=" + first_hash[:10])
s, j = call("admin/index_delete", "POST", {"hashes": [first_hash]})
check("index_delete -> removed", s == 200 and j.get("success") is True and j.get("removed") >= 0, (s, j))
s, j = call("admin/whitelist_meta_queue", "POST", {"scope": "date", "since_hours": 24})
check("whitelist meta queue by date (24h) -> queued int", s == 200 and j.get("success") is True and isinstance(j.get("queued"), int), (s, j))
s, j = call("admin/whitelist_meta_queue", "POST", {"scope": "cancel"})
check("whitelist meta cancel -> cancelled int", s == 200 and j.get("success") is True and isinstance(j.get("cancelled"), int), (s, j))
s, j = call("admin/whitelist_meta_queue", "POST", {"scope": "date", "from": "not-a-date"})
check("whitelist meta date invalid -> 400", s == 400, (s, j))
s, j = call("admin/index_fetch_meta", "POST", {"scope": "date", "since_hours": 24})
check("index meta queue by date -> how many", s == 200 and j.get("success") is True and isinstance(j.get("n"), int), (s, j))
s, j = call("admin/index_fetch_meta", "POST", {"scope": "cancel"})
check("index meta cancel -> how many", s == 200 and j.get("success") is True and isinstance(j.get("n"), int), (s, j))
s, j = call("admin/whitelist_scrape_bulk", "POST", {"scope": "date", "since_hours": 24})
check("whitelist scrape by date -> success", s == 200 and j.get("success") is True, (s, str(j)[:150]))
s, j = call("admin/index_scrape_bulk", "POST", {"scope": "date", "from": "2020-01-01", "to": "2030-01-01"})
check("index scrape by date -> success", s == 200 and j.get("success") is True, (s, str(j)[:150]))
s, j = call("admin/fetch_index&meta=done&page=1")
check("fetch_index meta filter: total/pages consistent", s == 200 and j.get("pages") >= 1 and j.get("total") >= 0 and (j["total"] == 0 or len(j["rows"]) > 0), (s, j.get("total"), j.get("pages")))
s, j = call("stats_timeline&range=all")
check("stats_timeline range=all -> success", s == 200 and j.get("success") is True and j.get("table") in ("raw", "5m", "1h"), (s, str(j)[:120]))
s, j = call("admin/save_settings", "POST", {"index_enabled": "0"})
s, j = call("admin/index_poll_now", "POST", {})
check("index_poll_now while disabled -> 400", s == 400, (s, j))
s, j = call("admin/save_settings", "POST", {"index_enabled": "1"})
with opener.open(BASE + "?action=admin-index") as r:
    html = r.read().decode()
check("admin-index page renders with the Index table + admin-index.js", 'id="idx-table"' in html and "admin-index.js" in html and "observed hashes" in html, html[:200])

for page in ["", "?action=whitelist", "?action=info", "?action=tos", "?action=status", "?action=stats", "?action=admin-whitelist", "?action=admin-index", "?action=admin-traffic", "?action=admin-users", "?action=admin-moderation", "?action=admin-backups", "?action=settings", "?action=admin"]:
    with opener.open(BASE + page) as r:
        html = r.read().decode()
    check("page renders " + (page or "/"), r.status == 200 and not re.search(r"<b>(Fatal error|Warning|Notice|Deprecated)</b>:|^(Fatal error|Warning|Notice|Deprecated): .* in .* on line", html, re.M), html[:300])

sys.exit(1 if FAILS else 0)
