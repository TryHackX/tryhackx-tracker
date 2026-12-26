"""A request that breaks off, an address nobody knows, a field that is not text: every one gets a real answer.  python tests/run.py failure"""
import json
import os
import re
import subprocess
import urllib.error
import urllib.request

import _lib
from _lib import PHP, ROOT, account, change, check, php, rows, settings

_lib.guard()
_lib.keep_settings()
settings(users_enabled="1", health_token="monitor-token-0123456789", api_enabled="1", audit_enabled="1", admin_hidden_behavior="404", profiles_enabled="1")
site = _lib.site()
owner = _lib.Browser(site).sign_in()
account("fl_member")
member = _lib.Browser(site).member("fl_member")
at = os.path.join(ROOT, "config")
LEAK = re.compile(r"SQLSTATE|user_groups|PDOException|Stack trace|\.php\b|Fatal error|[A-Z]:\\")
title = lambda text: (re.search(r"<title>(.*?)</title>", text, re.S) or [None, ""])[1]


def get(address, headers=None):
    """(code, headers, text) of an address asked by nobody in particular."""
    try:
        with urllib.request.urlopen(urllib.request.Request(site + address, headers=headers or {}), timeout=30) as r:
            return r.status, r.headers, r.read().decode()
    except urllib.error.HTTPError as e:
        return e.code, e.headers, e.read().decode()


def log():
    """What PHP wrote down since this lane began."""
    path = php("echo ini_get('error_log');")
    return open(path, encoding="utf-8", errors="replace").read() if os.path.isfile(path) else ""


gid = change("INSERT INTO user_groups (slug, name, description, color, priority, is_default, is_system, permissions) VALUES ('fl_group', 'fl_group', '', '', 2, 0, 0, '{}')")
owner.page("?action=admin-users")
change("RENAME TABLE user_groups TO user_groups_away")
try:
    code, answer = owner.post("admin/group_delete", {"id": gid})
    check("an action of the panel answers with a sentence and a code", code == 500 and answer.get("code") == "server_error" and answer.get("success") is False
          and re.search(r"error log, under [0-9a-f]{6}\.$", answer.get("error", "")) is not None, (code, answer))
    check("… without a word of what the database said", LEAK.search(json.dumps(answer)) is None, answer)
    line = [x for x in log().splitlines() if "[tracker] " + answer.get("ref", "?") in x]
    check("the log has the reason and the way there under that code", len(line) == 1 and "user_groups" in line[0] and "group_delete.php:" in line[0], line)
    kept = rows("SELECT action, ok FROM audit_log ORDER BY id DESC LIMIT 1")
    check("the audit log has the attempt as one that failed", kept and int(kept[0]["ok"]) == 0 and kept[0]["action"] == "group.delete", kept)
    code, head, text = get("?action=u&name=fl_member", {"Cookie": "; ".join(c.name + "=" + c.value for c in member.cookies())})
    whole = code == 500 and text.rstrip().endswith("</html>") and text.count("<html") == 1 and "Something went wrong" in text and "Nie udało się złożyć tej strony" in text
    check("a page that cannot be made is a page of its own, never half of one", whole and LEAK.search(text) is None, (code, text[-300:]))
    ref = re.search(r"code: ([0-9a-f]{6})", text)
    check("… with the code that its line in the log has", ref is not None and "[tracker] " + ref[1] in log(), text[-300:])
    check("… and a policy as strict as it needs", "default-src 'none'" in (head["Content-Security-Policy"] or "") and head["Content-Security-Policy-Report-Only"] is None, dict(head))
finally:
    change("RENAME TABLE user_groups_away TO user_groups")
check("with the table back everything works", owner.post("admin/group_delete", {"id": gid})[0] == 200 and get("?action=u&name=fl_member", {"Cookie": "; ".join(c.name + "=" + c.value for c in member.cookies())})[0] == 200)

kinds = php("""require_once 'includes/failure.php';
    $made = function (int $n) { $e = new PDOException('x'); $e->errorInfo = ['HY000', $n, 'x']; return $e; };
    echo json_encode([failureKind($made(1969)), failureKind($made(1213)), failureKind($made(2006)), failureKind($made(1146)), failureKind(new TypeError('x')),
                      failureKind(new RuntimeException('y', 0, $made(1205)))]);""")
check("a query that took too long or waited for another is worth asking again, a broken one is not",
      json.loads(kinds) == [[503, 10], [503, 10], [503, 60], [500, 0], [500, 0], [503, 10]], kinds)
said = php("""require_once 'includes/failure.php';
    function flSecret(string $password): void { throw new RuntimeException('no'); }
    ini_set('zend.exception_ignore_args', '0');
    try { flSecret('Very-secret-1'); } catch (Throwable $e) { echo failureLine($e); }""")
check("the line for the log never has the arguments", "Very-secret-1" not in said and "RuntimeException: no at" in said, said)
broken = subprocess.run([PHP, "-d", "display_errors=0", "-d", "log_errors=0", "-d", "memory_limit=16M", "-r",
                         "require 'includes/failure.php'; failureGuard(true); echo 'half a page'; $x = []; while (true) $x[] = str_repeat('x', 1000);"],
                        cwd=ROOT, capture_output=True, text=True, encoding="utf-8")
check("a script that runs out of memory ends with the same page", "half a page" not in broken.stdout and "Something went wrong" in broken.stdout, broken.stdout[-300:])

change("RENAME TABLE api_clients TO api_clients_away")
try:
    asked = urllib.request.Request(site + "api.php?endpoint=v1/whitelist/ping", data=b"{}", headers={"Content-Type": "application/json", "Authorization": "Bearer %s.%s" % ("a" * 16, "b" * 64)}, method="POST")
    try:
        code, text = 200, urllib.request.urlopen(asked, timeout=30).read().decode()
    except urllib.error.HTTPError as e:
        code, text = e.code, e.read().decode()
finally:
    change("RENAME TABLE api_clients_away TO api_clients")
check("a partner gets the shape it knows", code == 500 and json.loads(text).get("ok") is False and json.loads(text).get("error") == "server_error" and LEAK.search(text) is None, (code, text[:200]))

code, _, front = get("")
check("the front page is where it was", code == 200 and title(front) != "")
lost = title(get("?action=no-such-page")[2])
for address in ("?action=no-such-page", "?action=wp-login.php", "?action=%C5%82", "?action[]=home", "?action=health", "?action=health&token=wrong", "?action=settings", "?action=admin-users"):
    code, _, text = get(address)
    check("GET %s is the 404 page of the site" % address, code == 404 and title(text) == lost != title(front) and text.rstrip().endswith("</html>"), (code, title(text)))
for address in ("?action=", "?action=home", "?action=stats.", "?action=INFO"):
    code, _, text = get(address)
    check("GET %s is a page as before" % address, code == 200 and title(text) != lost, (code, title(text)))
code, head, text = get("?action=health&token=monitor-token-0123456789")
check("the monitor with its token is answered as before", code in (200, 503) and "json" in head["Content-Type"], (code, text[:100]))
code, head, text = get("robots.txt")
check("the robots have a file of their own that names no page of the panel", code == 200 and "User-agent: *" in text and "admin" not in text and "<" not in text, (code, text[:200]))

before = log().count("TypeError")
code, _, text = get("api.php?endpoint[]=x")
check("the API says that it does not know it", code == 404 and "error" in json.loads(text), (code, text[:100]))
code, answer = _lib.Browser(site).post("admin/login", {"username": ["admin"], "password": {"a": "b"}})
check("signing in to the panel with lists is a wrong password, not a crash", code in (400, 401, 403) and "error" in answer and log().count("TypeError") == before, (code, answer))

lock, installer = os.path.join(at, "installed.lock"), os.path.join(ROOT, "install.php")
os.rename(lock, lock + ".away")
try:
    asked = urllib.request.build_opener(type("Stay", (urllib.request.HTTPRedirectHandler,), {"redirect_request": lambda *a: None}))
    try:
        asked.open(site, timeout=30)
        where = ""
    except urllib.error.HTTPError as e:
        where = e.headers.get("Location", "")
    check("with the installer there it leads to it", where == "install.php", where)
    os.rename(installer, installer + ".away")
    try:
        code, head, text = get("")
        check("without it the page says which file is missing, in both languages", code == 503 and "config/installed.lock" in text and "Brakuje pliku" in text and ROOT not in text, (code, text[:200]))
        check("… and so does the API", get("api.php?endpoint=tracker_stats")[0] == 503)
    finally:
        os.rename(installer + ".away", installer)
finally:
    os.rename(lock + ".away", lock)

config = os.path.join(at, "database.php")
with open(config, encoding="utf-8") as f:
    connect = f.read()
with open(config, "w", encoding="utf-8", newline="") as f:
    f.write("<?php\nfunction getDb(): PDO { throw new PDOException('SQLSTATE[HY000] [1045] Access denied for tracker_secret'); }\n")
try:
    closed, silent = get(""), get("api.php?endpoint=tracker_stats")
finally:
    with open(config, "w", encoding="utf-8", newline="") as f:
        f.write(connect)
answer = json.loads(silent[2])
check("without its database the site is closed for a minute, and says so in both languages", closed[0] == 503 and closed[1]["Retry-After"] == "60" and 'lang="pl"' in closed[2], closed[:2])
check("… the API too, in a shape a program can read", silent[0] == 503 and silent[1]["Retry-After"] == "60" and answer["success"] is False and answer["retry_after"] == 60, (silent[0], answer))
check("… and why stays in the log", "tracker_secret" not in closed[2] + silent[2] and "tracker_secret" in log())

page = _lib.window(member)
if page is None:
    _lib.skip("the badge goes on after an outage", "Playwright is not installed")
else:
    page.goto(site + "?action=info")
    page.wait_for_function("typeof window.PulseTick === 'function'")
    down = {"on": True, "asked": 0}

    def pulse(route):
        down["asked"] += 1
        if down["on"]:
            route.fulfill(status=503, content_type="application/json", body='{"success":false,"error":"The database is not answering.","retry_after":60}')
        else:
            route.continue_()

    page.route("**/api.php?endpoint=user_pulse*", pulse)
    ask = "async () => { localStorage.clear(); await window.PulseTick(); }"
    page.evaluate(ask)
    down["on"] = False
    page.evaluate(ask)
    page.evaluate(ask)
    check("one answer about the database does not end the counting", down["asked"] == 3, down)
    page.context.clear_cookies()
    page.evaluate(ask)
    at_end = down["asked"]
    page.evaluate(ask)
    check("… and signing out does", down["asked"] == at_end == 4, down)
    check("no script broke on the way", page.errors == [], page.errors)
_lib.finish()
