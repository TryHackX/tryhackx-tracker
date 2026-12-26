#!/usr/bin/env python3
"""
Every public page, fetched as a visitor, answers and carries no PHP warning or notice.
"""
import json
import os
import re
import sys
import urllib.error
import urllib.request

import _lib

_lib.guard()

BASE = _lib.site()
ROUTES = json.loads(_lib.php("echo json_encode(array_keys(siteRoutes()));"))
PAGES = [""] + ["?action=" + r for r in ROUTES if r not in ("home", "u")] + ["?action=u&name=admin", "?action=u&name=no-such-user-here",
                                                                            "?action=admin", "?action=no-such-action"]
NEEDS_NOTHING = {"tos", "info", "report", "status", "transparency", "login", "register", "tags", "apidocs"}
NEEDS_ACCOUNTS = {"login", "register"}
ON = {k: "1" for k in ("users_enabled", "index_enabled", "tracker_stats_enabled", "comments_enabled", "shout_enabled", "fed_enabled", "api_enabled")}
LEAK = re.compile(r"(Warning|Notice|Deprecated|Fatal error|Parse error)</b>:|PHP (Warning|Notice|Fatal|Parse)|Undefined (variable|array key|index)|Stack trace:|Uncaught ")

fails = 0
n = 0


def check(name, cond, info=""):
    global fails, n
    n += 1
    print(("PASS " if cond else "FAIL ") + name + ("" if cond or not info else "  -> " + str(info)[:220]))
    if not cond:
        fails += 1


def fetch(address):
    request = urllib.request.Request(BASE + address, headers={"User-Agent": "guest-pages-test"})
    try:
        with urllib.request.urlopen(request, timeout=60) as r:
            return r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace")


def title(body):
    found = re.search(r"<title>(.*?)</title>", body, re.S)
    return found.group(1).strip() if found else ""


probe = os.path.join(_lib.ROOT, "probe-%s.php" % os.urandom(4).hex())
try:
    with open(probe, "w") as f:
        f.write("<?php echo $missing;")
    seen = LEAK.search(fetch(os.path.basename(probe))[1]) is not None
finally:
    os.remove(probe)
if not seen:
    _lib.stop(1, "this server hides its warnings, so the test would see none of them: display_errors has to be on")

home = title(fetch("")[1])
_lib.keep_settings()
for state, switches, own in (("fresh", {}, NEEDS_NOTHING - NEEDS_ACCOUNTS), ("all on", ON, NEEDS_NOTHING)):
    if switches:
        _lib.php("setSettings($db, $data);", switches)
    for p in PAGES:
        name = "%s: GET %s" % (state, p or "/")
        try:
            code, body = fetch(p)
        except OSError as e:
            check(name + " answers", False, e)
            continue
        route = p.partition("=")[2].partition("&")[0]
        check(name + " answers", code == 200 or (code == 404 and route not in own), code)
        m = LEAK.search(body)
        check(name + " leaks no PHP warning into the page", m is None, body[max(0, (m.start() if m else 0) - 80):(m.end() if m else 0) + 120])
        if route in own:
            check(name + " is a page of its own, not the front page", title(body) not in ("", home), title(body))
    if route == "no-such-action":
        check("… an address nobody knows says so", code == 404 and title(body) not in ("", home), (code, title(body)))

print("\n%d checks, %d failed" % (n, fails))
sys.exit(1 if fails else 0)
