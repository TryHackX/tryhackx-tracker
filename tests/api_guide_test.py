"""The partners' guide says what the API does: every example on it is sent and the reply has the fields the page shows.  python tests/run.py api_guide"""
import html
import http.server
import json
import os
import re
import subprocess
import sys
import threading
import urllib.error
import urllib.request

import _lib
from _lib import change, check, php, settings, value

_lib.guard()
settings(users_enabled=1, api_enabled=1, auth_bridge_enabled=1, auth_bridge_create=1, auth_bridge_logout=1, api_rate_limit_per_min=0, api_rate_limit_bytes_day=0, users_require_email_verify=0,
         tracker_mode="whitelist", wl_allow_description=1, wl_probe_enabled=0, index_enabled=1, fed_enabled=1, fed_export_enabled=1, fed_export_files=1, account_mail_per_hour=0,
         whitelist_path=(_lib.FILES + "/list").replace("\\", "/"), blacklist_path=(_lib.FILES + "/black").replace("\\", "/"))
BASE = _lib.site()
settings(site_url=BASE)
owner = _lib.Browser(BASE).sign_in()
HASH = "0123456789abcdef0123456789abcdef01234567"


def key(scope, **more):
    code, answer = owner.post("admin/api_client_create", {"label": "Guide " + scope, "scope": scope, "confirm_password": _lib.ADMIN_PASS, **more})
    if code != 200:
        _lib.stop(1, "no key: %s" % answer)
    return answer


def call(method, address, bearer, body=None):
    head = {"Content-Type": "application/json", **({"Authorization": "Bearer " + bearer} if bearer else {})}
    try:
        with urllib.request.urlopen(urllib.request.Request(address, data=body.encode() if body else None, method=method, headers=head), timeout=60) as answer:
            return answer.status, json.loads(answer.read().decode())
    except urllib.error.HTTPError as refused:
        return refused.code, json.loads(refused.read().decode() or "{}")


def shape(node):
    """The names of the fields, all the way down; of a list the first thing in it."""
    if isinstance(node, dict):
        return {k: shape(v) for k, v in node.items()}
    if isinstance(node, list) and node and isinstance(node[0], (dict, list)):
        return [shape(node[0])]
    return ""


def same(told, given):
    """What the page has and the reply has not, and the other way round. An empty value on either side says nothing of what would be in it."""
    out = []

    def walk(a, b, at):
        if isinstance(a, dict) and isinstance(b, dict):
            out.extend(["%s only on the page" % (at + k) for k in a if k not in b] + ["%s only in the reply" % (at + k) for k in b if k not in a])
            for k in a:
                if k in b:
                    walk(a[k], b[k], at + k + ".")
        elif isinstance(a, list) and isinstance(b, list):
            walk(a[0], b[0], at + "[].")

    walk(shape(told), shape(given), "")
    return out


def ready(path, body, client):
    """The world as an example finds it."""
    kasia = value("SELECT id FROM users WHERE username = 'kasia'")
    if path == "v1/auth/merge" and not value("SELECT COUNT(*) FROM users WHERE username = 'marek'"):
        _lib.account("marek")
    if path in ("v1/auth/status", "v1/users/lookup") and not kasia:
        kasia = _lib.account("kasia")
    if path == "v1/users/grant" and not kasia:
        _lib.account("kasia")
    if path == "v1/users/provision":
        change("DELETE FROM users WHERE username = 'zosia'")
    if path == "v1/auth/verify":
        body = body.replace("c3d4…", php("require_once 'includes/authbridge.php'; echo authHandoffMint($db, (int)$data[0], (int)$data[1], 'out', 120);", [kasia, client]))
    if path == "v1/federation/export" and not value("SELECT COUNT(*) FROM index_hashes"):
        change("INSERT INTO index_hashes (info_hash, name, meta_status, total_size, files_count, piece_length, first_seen, last_seen, meta_fetched_at) VALUES (?, 'x', 'done', 5, 1, 16384, NOW(), NOW(), NOW() - INTERVAL 1 HOUR)", HASH)
        change("INSERT INTO index_files (info_hash, path, size) VALUES (?, 'a.bin', 5)", HASH)
    return body


def calls(page):
    """[(method, address, body, reply)] of every example on a page."""
    for block in re.findall(r'<div class="apidocs-call" data-call="[^"]+">(.*?)</div>', page, re.S):
        asked, *told = [html.unescape(code) for code in re.findall(r"<code>(.*?)</code>", block, re.S)]
        first, _, body = asked.partition("\n\n")
        method, address = first.split(" ", 1)
        yield method, address, body, told[0] if told else None


visitor = _lib.Browser(BASE)
seen = set()
for scope, choices in (("whitelist", {"auto_approve": 1, "describe_mode": "publish"}), ("whitelist", {"auto_approve": 0, "describe_mode": "queue", "required_fields": ["name", "url", "source_id"]}),
                       ("abuse", {"abuse_auto_block": 0}), ("abuse", {"abuse_auto_block": 1, "required_fields": ["title", "evidence_url", "reason", "reporter", "statement"]}),
                       ("users", {}), ("shop", {}), ("federation", {}), ("all", {"required_fields": ["name", "title"], "describe_mode": "publish"})):
    made = key(scope, **choices)
    for table in ("whitelist", "index_hashes", "index_files", "banned_hashes", "reports", "forum_descs", "user_group_orders", "user_identities"):
        change("DELETE FROM " + table)
    change("DELETE FROM users WHERE username IN ('kasia', 'marek', 'zosia')")
    page = visitor.page("?" + made["docs_url"].split("?", 1)[1] + "&lang=en")[1]
    wrong, sent = [], 0
    for method, address, body, told in calls(page):
        path = address.split("endpoint=")[1].split("&")[0]
        code, given = call(method, address, made["bearer"], ready(path, body, made["id"]))
        sent += 1
        seen.add(path)
        if code != 200 or not given.get("ok"):
            wrong.append((path, code, given))
        elif told is not None:
            wrong += [(path, line) for line in same(json.loads(told), given)]
    check("%s %s: every example goes through and answers what the page shows" % (scope, choices or ""), sent > 0 and wrong == [], wrong)
endpoints = {"v1/" + name[:-4].replace("_", "/", 1) for name in os.listdir(os.path.join(_lib.ROOT, "api", "v1"))}
check("every endpoint of the API has its example", endpoints - seen == set(), endpoints - seen)

users, shop, federation = key("users"), key("shop"), key("federation")
page = visitor.page("?action=apidocs&scope=all&approve=review&block=review&describe=queue&lang=en")[1]
api = BASE + "api.php?endpoint=v1/"
kasia = _lib.account("kasia2")
told = lambda *codes: all("<code>%s</code>" % c in page for c in codes)
grant = {"login": "kasia2", "group": "premium", "duration": "1m"}
refusals = [("users/grant", users, {"group": "premium"}, 422, "identity_required"), ("users/revoke", users, {"group": "premium"}, 422, "identity_required"), ("users/lookup", users, {}, 422, "login_required"),
            ("users/grant", users, {**grant, "user_id": kasia}, 422, "identity_ambiguous"), ("users/grant", users, {**grant, "group": "admin"}, 403, "group_not_grantable"),
            ("users/revoke", users, {"login": "kasia2", "group": "admin"}, 403, "group_not_revocable"), ("users/grant", users, {**grant, "group": "none"}, 404, "group_not_found"),
            ("users/grant", users, {**grant, "duration": "2w"}, 422, "invalid_duration"), ("users/provision", users, {"username": "kasia2"}, 409, "username_taken"),
            ("users/provision", users, {"username": "nowy", "email": "kasia2@example.org"}, 409, "email_taken"), ("users/provision", users, {"username": "x!"}, 422, "invalid_username"),
            ("users/provision", users, {"username": "nowy", "password": "abc"}, 422, "weak_password"), ("auth/merge", users, {"external_id": "9"}, 422, "login_or_user_id_required"),
            ("auth/merge", users, {"login": "kasia2"}, 422, "external_id_required"), ("auth/merge", users, {"external_id": "9", "login": "nobody"}, 404, "user_not_found"),
            ("auth/verify", users, {}, 422, "token_required"), ("auth/verify", users, {"token": "ab"}, 403, "invalid_token"), ("auth/logout", users, {}, 422, "external_id_required"),
            ("auth/status", users, {}, 422, "external_id_or_user_required")]
off = [(path, body, given) for path, by, body, code, error in refusals for given in [call("POST", api + path, by["bearer"], json.dumps(body))] if given[0] != code or given[1].get("error") != error or not told(error)]
check("each refusal is the one on the page", off == [], off)
call("POST", api + "auth/merge", users["bearer"], json.dumps({"external_id": "9", "login": "kasia2"}))
other = _lib.account("ela2")
clash = [call("POST", api + "auth/merge", users["bearer"], json.dumps(b))[1].get("error") for b in ({"external_id": "9", "login": "ela2"}, {"external_id": "10", "login": "kasia2"})]
check("a number and an account that are taken", clash == ["external_id_linked_elsewhere", "account_linked_elsewhere"] and told(*clash), clash)
code, given = call("POST", api + "whitelist/ping", shop["bearer"], "{}")
check("a key without the scope reads which one it needs", code == 403 and "whitelist" in given.get("detail", ""), (code, given))
change("UPDATE api_clients SET enabled = 0 WHERE id = ?", shop["id"])
code, given = call("POST", api + "users/lookup", shop["bearer"], '{"login": "kasia2"}')
check("… and a key switched off reads nothing more", code == 403 and "detail" not in given, (code, given))
change("INSERT IGNORE INTO index_hashes (info_hash, name, meta_status, total_size, files_count, piece_length, first_seen, last_seen, meta_fetched_at) VALUES (?, 'x', 'done', 5, 1, 16384, NOW(), NOW(), NOW() - INTERVAL 1 HOUR)", HASH)
change("DELETE FROM whitelist")
change("DELETE FROM index_files")
change("INSERT INTO index_files (info_hash, path, size) VALUES (?, 'a.bin', 5)", HASH)
lists = [bool(call("POST", api + "federation/export", federation["bearer"], json.dumps(b))[1]["rows"][0].get("files")) for b in ({"since": 0}, {"since": 0, "files": False})]
check("the lists of files come along unless they are declined", lists == [True, False], lists)

for lang in ("en", "pl"):
    for scope in ("whitelist", "abuse", "users", "shop", "federation", "all"):
        text = visitor.page("?action=apidocs&scope=%s&approve=review&block=review&describe=queue&lang=%s" % (scope, lang))[1]
        if re.search(r"&lt;/?(code|strong|em|a)\b", text) or "apidocs." in re.sub(r"<[^>]+>", "", text):
            check("%s in %s: no markup and no key of a word on the page" % (scope, lang), False, re.findall(r".{60}&lt;/?(?:code|strong|em|a)\b.{40}", text)[:3])
            break
    else:
        check("in %s: no markup and no key of a word on any page" % lang, True)

class Busy(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        self.send_response(429)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(b'{"ok": false, "error": "rate_limited", "retry_after": 42}')

    def log_message(self, *_):
        pass


busy = http.server.HTTPServer(("127.0.0.1", 0), Busy)
threading.Thread(target=busy.serve_forever, daemon=True).start()


def client(url, *words, bearer=users["bearer"]):
    done = subprocess.run([sys.executable, os.path.join(_lib.ROOT, "tools", "api_client_example.py"), *words], capture_output=True, text=True, encoding="utf-8", timeout=90,
                          env={**os.environ, "TRACKER_API_URL": url, "TRACKER_API_KEY": bearer, "PYTHONIOENCODING": "utf-8"})
    return done.returncode, (done.stdout + done.stderr).strip()


for what, url, needle in (("nobody at the address", "http://127.0.0.1:9", "127.0.0.1:9"), ("an address without https", "http://tracker.example.org", "https"), ("too many requests", "http://127.0.0.1:%d" % busy.server_port, "42")):
    code, said = client(url, "ping")
    check("the example client, %s: one sentence and exit code 1" % what, code == 1 and needle in said and "Traceback" not in said and said.count("\n") <= 1, (code, said))
busy.shutdown()
code, said = client(BASE.rstrip("/"), "auth-status", "9")
check("… it asks about somebody signed in through the bridge", code == 0 and '"linked": true' in said, (code, said))
reporter = key("abuse")
code, said = client(BASE.rstrip("/"), "report", HASH, "Example Film", "https://rightsholder.example/1", bearer=reporter["bearer"])
check("… files a report", code == 0 and '"received": 1' in said, (code, said))
forum = key("whitelist", describe_mode="publish")
client(BASE.rstrip("/"), "submit", HASH, bearer=forum["bearer"])
code, said = client(BASE.rstrip("/"), "describe", "160", "162", "https://partner.example.org/d/160", "What it is and why it is here", HASH, bearer=forum["bearer"])
check("… and describes a torrent", code == 0 and '"created": 1' in said, (code, said))
_lib.finish()
