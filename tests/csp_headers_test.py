#!/usr/bin/env python3
"""The Content-Security-Policy, checked on SERVED pages rather than in the source:"""
import http.cookiejar
import json
import os
import re
import sys
import urllib.error
import urllib.request

import _lib

_lib.guard()

BASE = _lib.site()
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ADMIN_USER = os.environ.get("SMOKE_ADMIN_USER", "admin")
ADMIN_PASS = os.environ.get("SMOKE_ADMIN_PASS", "admin123")

fails = 0
n = 0


def check(name, cond, info=""):
    global fails, n
    n += 1
    if not cond:
        fails += 1
    print(("PASS " if cond else "FAIL ") + name + ("" if cond else "  -> " + str(info)[:400]))


jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
CSRF = None


def get(path):
    """(status, headers, body) for a page, following redirects like a browser."""
    try:
        with opener.open(BASE + path, timeout=20) as r:
            return r.status, r.headers, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.headers, e.read().decode("utf-8", "replace")
    except Exception as e:                                    # noqa: BLE001 - a dead server is a result
        return 0, {}, str(e)


def api(endpoint, body):
    req = urllib.request.Request(
        BASE + "api.php?endpoint=" + endpoint,
        data=json.dumps(body).encode(),
        headers={"Content-Type": "application/json", **({"X-CSRF-Token": CSRF} if CSRF else {})},
        method="POST",
    )
    try:
        with opener.open(req, timeout=20) as r:
            return r.status, json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read().decode() or "{}")
        except Exception:                                     # noqa: BLE001
            return e.code, {}


s, _, body = get("?action=admin")
if s == 0:
    print("SKIP csp_headers_test -> no server at " + BASE + " (" + str(body)[:80] + ")")
    sys.exit(0)
m = re.search(r'name="csrf_token"[^>]*value="([^"]+)"', body)
CSRF = m.group(1) if m else None
check("csrf token found on the login page", CSRF is not None)
st, j = api("admin/login", {"username": ADMIN_USER, "password": ADMIN_PASS, "csrf_token": CSRF})
signed_in = st == 200 and bool(j.get("success"))
check("signed in for the panel half of the sweep", signed_in, (st, j))

ROUTES = [
    "", "?action=info", "?action=tos", "?action=search", "?action=status", "?action=stats",
    "?action=whitelist", "?action=report", "?action=transparency", "?action=login",
    "?action=register", "?action=admin", "?action=settings", "?action=admin-traffic",
    "?action=admin-index", "?action=admin-users", "?action=admin-whitelist", "?action=admin-backups",
    "?action=admin-audit", "?action=admin-moderation",
]

ENFORCED, REPORTED = "content-security-policy", "content-security-policy-report-only"
SCRIPT_RE = re.compile(r"<script(?![a-zA-Z])([^>]*)>", re.I)
ON_ATTR_RE = re.compile(r"<[a-zA-Z][^>]*?\son[a-z]{3,20}\s*=", re.I)

_lib.keep_settings()
for mode, reported in (("report", 1), ("enforce", 0), ("off", 0)):
    _lib.settings(csp_mode=mode)
    seen, wrong_count, missing_nonce, inline_handlers = [], [], [], []
    for route in ROUTES:
        status, headers, html = get(route)
        if status == 0 or not html.lstrip().lower().startswith(("<!doctype", "<html")):
            continue
        seen.append(route or "/")
        names = [k.lower() for k in headers.keys()]
        if names.count(ENFORCED) != 1 or names.count(REPORTED) != reported:
            wrong_count.append((route or "/", names.count(ENFORCED), names.count(REPORTED)))
            continue
        strict = headers["Content-Security-Policy-Report-Only" if reported else "Content-Security-Policy"]
        nonce_m = re.search(r"'nonce-([A-Za-z0-9+/=_-]+)'", strict)
        nonce = nonce_m.group(1) if nonce_m else None
        for attrs in SCRIPT_RE.findall(html):
            low = attrs.lower()
            if " src=" in low or low.startswith("src="):
                continue
            if 'type="application/json"' in low or "type='application/json'" in low:
                continue
            if mode != "off" and (nonce is None or ('nonce="' + nonce + '"') not in attrs):
                missing_nonce.append(((route or "/"), attrs.strip()[:70]))
        for hit in ON_ATTR_RE.findall(html):
            inline_handlers.append(((route or "/"), hit[:70]))
    check("mode %s: the sweep rendered pages, each with exactly one policy in force%s" % (mode, " and one that records" if reported else ""),
          len(seen) >= 8 and wrong_count == [], wrong_count or seen)
    check("mode %s: every inline script carries that response's nonce" % mode, missing_nonce == [], missing_nonce[:6])
    check("mode %s: no served page carries an inline on*= handler" % mode, inline_handlers == [], inline_handlers[:6])
    status, headers, _ = get("api.php?endpoint=tracker_stats")
    check("mode %s: the API's answer allows nothing at all" % mode, (headers["Content-Security-Policy"] or "").startswith("default-src 'none'")
          and [k.lower() for k in headers.keys()].count(ENFORCED) == 1 and REPORTED not in [k.lower() for k in headers.keys()], dict(headers))

js_hits = []
jsdir = os.path.join(ROOT, "assets", "js")
for fn in sorted(os.listdir(jsdir)) if os.path.isdir(jsdir) else []:
    if not fn.endswith(".js"):
        continue
    src = open(os.path.join(jsdir, fn), encoding="utf-8", errors="replace").read()
    for m2 in re.finditer(r"""["'][^"'\n]{0,80}\son[a-z]{3,20}\s*=\s*["']""", src):
        js_hits.append((fn, m2.group(0)[:60]))
    for m2 in re.finditer(r"""setAttribute\(\s*["']on[a-z]{3,20}["']""", src):
        js_hits.append((fn, m2.group(0)[:60]))
check("no script builds an inline on*= handler into markup", js_hits == [], js_hits[:6])

print(f"{n} checks, {fails} failed")
sys.exit(1 if fails else 0)
