"""A value of an address that is a list instead of a text (?q[]=1) is taken for no value: every page and every address of the API answers as ever, and nothing goes into the error log
python tests/run.py array_address"""
import glob
import json
import os
import re
import urllib.error
import urllib.request

import _lib
from _lib import account, change, check, php, settings

_lib.guard()
_lib.keep_settings()
LOG = os.path.join(_lib.FILES, "of-the-addresses.txt")
site = _lib.start_site(log=LOG)
settings(site_url=site, recaptcha_enabled=0, wl_allow_description=1, stats_timeline_public=1, transparency_enabled=1, rate_limit_index_search=100000,
         **{name + "_enabled": 1 for name in ("users", "pm", "friends", "directory", "fav", "fav_public", "fav_who", "profiles", "lists", "lists_public", "stats_timeline",
                                              "torrent_reports", "rep", "shout", "index", "index_search", "comments", "api", "tags", "sounds", "whitelist_public", "net_monitor")})
HASH = "%040x" % 0xa11
change("REPLACE INTO index_hashes (info_hash, name, last_seen, meta_status) VALUES (?, 'A torrent', NOW(), 'done')", HASH)
ann = account("aa_ann")
account("aa_bob")
member, owner, guest = _lib.Browser(site).member("aa_bob"), _lib.Browser(site).sign_in(), _lib.Browser(site)
bearer = owner.post("admin/api_client_create", {"label": "Lists", "scope": "whitelist", "confirm_password": _lib.ADMIN_PASS})[1]["bearer"]

SOURCES = {}
for path in glob.glob("**/*.php", root_dir=_lib.ROOT, recursive=True):
    if not re.match(r"tests|lang|config", path):
        with open(os.path.join(_lib.ROOT, path), encoding="utf-8") as f:
            SOURCES[path.replace("\\", "/")] = f.read()
BODIES = dict(re.findall(r"(?ms)^function (\w+)\((.*?)(?=^function |\Z)", "\n".join(SOURCES.values())))
either = lambda found: {a or b for a, b in found}


def names_of(path):
    """What a file reads out of the address, by itself or through a function that is given all of it."""
    names = either(re.findall(r"\$_GET\['(\w+)'\]|strInput\(\$_GET, '(\w+)'", SOURCES[path]))
    for function in set(re.findall(r"(\w+)\((?:[^()]|\([^()]*\))*\$_GET[,)]", SOURCES[path])) - {"strInput"}:
        names |= either(re.findall(r"\$(?:q|get|query)\['(\w+)'\]|strInput\(\$(?:q|get|query), '(\w+)'", BODIES.get(function, "")))
    return names - {"endpoint", "action"}


GOOD = {"hash": HASH, "hashes": HASH, "h": HASH, "user": "aa_ann", "name": "aa_ann", "with": "aa_ann", "kind": "comment", "section": "fav", "range": "24h", "search": "torrent", "q": "ann", "id": str(ann)}
EVERY = set().union(*map(names_of, SOURCES))
odd = []


def ask(who, address):
    head = {"Authorization": "Bearer " + bearer} if "=v1/" in address else {}
    try:
        with who.opener.open(urllib.request.Request(site + address, headers=head), timeout=60) as answer:
            code = answer.status
    except urllib.error.HTTPError as refused:
        code = refused.code
    if code >= 500 and code != 503:
        odd.append((address[:120], code))


table = {e: at for e, at in _lib.endpoints().items() if at.get("method") != "POST"}
pages = json.loads(php("echo json_encode(array_merge(array_keys(siteRoutes()), array_column(adminNavItems(), 'action'), ['settings', 'health', 'bridge']));"))
lists = "".join("&%s[]=1" % name for name in sorted(EVERY))
check("the names that the site reads out of an address were found", len(EVERY) > 60 and len(table) > 90 and len(pages) > 30, (len(EVERY), len(table), len(pages)))
for page in pages:
    for who in (guest, owner):
        ask(who, "?action=" + page + lists)
for file in ("i18n.php", "iconpack.php"):
    ask(guest, file + "?_=1" + lists)
for endpoint, at in table.items():
    insider = owner if endpoint.startswith("admin/") else member
    for who in (guest, insider):
        ask(who, "api.php?endpoint=" + endpoint + lists)
    names = sorted(names_of(at["file"]))
    for name in names:
        ask(insider, "api.php?endpoint=" + endpoint + "".join("&" + n + ("[]=1" if n == name else "=" + GOOD.get(n, "1")) for n in names))
check("every address answers", odd == [], odd[:12])
said = ""
if os.path.isfile(LOG):
    with open(LOG, encoding="utf-8", errors="replace") as f:
        said = f.read()
told = sorted({re.sub(r"^\[[^\]]*\] ", "", row)[:200] for row in said.splitlines() if "PHP " in row})
check("… and PHP has nothing to say about it", told == [], told[:12])
_lib.finish()
