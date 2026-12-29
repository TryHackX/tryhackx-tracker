"""Every text of the dictionary is used, and one area says a thing once. The texts the code asks for: lang_test.php, lang_plural_test.php.  python tests/run.py dictionary"""
import collections
import importlib.util
import os
import re

from _lib import ROOT, check, finish

spec = importlib.util.spec_from_file_location("lang_src", os.path.join(ROOT, "tools", "lang_src.py"))
lang_src = importlib.util.module_from_spec(spec)
spec.loader.exec_module(lang_src)
S = lang_src.collect()

SKIP = {".git", "lang", "lang_src.d", "vendor", "node_modules", "__pycache__", "tests"}
KEY = r"(?:[\w-]+\.)+"
quoted, words, ends, joins = set(), set(), set(), []
for folder, inside, files in os.walk(ROOT):
    inside[:] = [d for d in inside if d not in SKIP]
    for name in files:
        if not name.endswith((".php", ".js", ".py", ".sh")):
            continue
        with open(os.path.join(folder, name), encoding="utf-8", errors="replace") as f:
            code = re.sub(r"(?ms)^\s*/\*.*?\*/|^\s*(?://|#)[^\n]*|\s//\s[^\n]*", " ", f.read())
        quoted |= set(re.findall(r"['\"`](" + KEY + r"[\w-]+)['\"`]", code))
        words |= {re.sub(r"[:/ ]", "_", w).strip("_") for w in re.findall(r"['\"`]([\w.:/ -]+)['\"`]", code)} | set(re.findall(r"[{,(]\s*([A-Za-z_]\w*)\s*:", code))
        starts = set(re.findall(r"['\"`](" + KEY + r"[\w-]*)['\"`]\s*[.+]", code)) | set(re.findall(r"['\"`](" + KEY + r"[\w-]*?)\{?\$", code)) | set(re.findall(r"[(\[,>]\s*'(" + KEY + r"(?:\w+_)?)'\s*[,\])]", code))
        starts = {p for p in starts if p[-1] in "._" and p.rstrip("._") not in ("settings", "js", "api", "a", "mail")}
        tails = set(re.findall(r"[.+?:]\s*['\"](_\w+)['\"]", code))
        ends |= tails
        if starts:
            joins.append((starts, tails | {""}))
with open(os.path.join(ROOT, "includes", "settings_registry.php"), encoding="utf-8") as f:
    register = f.read()
of_a_field = {k + end for k in re.findall(r"^ +'(\w+)' => \['[\w?]+'", register, re.M) for end in ("", "_hint")}
of_a_field |= {"%s_%s" % (k, v) for k, choices in re.findall(r"^ +'(\w+)' => \['choice', [^,]*, \[([^\]]*)\]", register, re.M) for v in re.findall(r"'([\w-]*)'", choices)}
for name in os.listdir(os.path.join(ROOT, "templates", "admin", "settings")):
    with open(os.path.join(ROOT, "templates", "admin", "settings", name), encoding="utf-8") as f:
        code = f.read()
    of_a_field |= set(re.findall(r"'([a-z0-9_]+)'", code)) | {start + word for start in re.findall(r"'([a-z0-9_]+_)' \. \$", code) for word in words}
named = {m for pair in S.values() for text in pair for m in re.findall(r"\{=([\w.]+)\}", text)}
family = lambda k: re.sub(r"_(?:one|few|many)$", "", k)
DATA = ("a.head.nav.", "account.standing_act_", "account.votes_listed_", "account.votes_public_", "api.events.by_", "api.iconpack.err_", "api.livesync.err_", "api.net.src.", "audit.say.", "digest.line_", "emoji.facat.", "facts.tag.",
        "js.audit.act.", "js.dbmem.why_", "js.shout.tab_", "js.users.gone_", "js.users.kept_", "lists.vis_why_", "notify.group_granted_", "notify.warn_about_", "notify.warn_removed_",
        "settings.js_captcha_", "tags.base_", "tz.region_", "votes.col_own_")


def composed(key):
    return key.startswith(DATA) or key.startswith("settings.") and key[9:] in of_a_field or any(key.startswith(start) and key.endswith(tail) and key[len(start):len(key) - len(tail)] in words
                                       for starts, tails in joins for start in starts if key.startswith(start) for tail in tails)


def used(key):
    if key in quoted or key in named or composed(key) or any(key.endswith(e) and key[:-len(e)] in quoted for e in ends):
        return True
    return family(key) != key and any(family(key) + e in quoted or composed(family(key) + e) for e in ("", "_one", "_few", "_many", "_n"))


lost = sorted(k for k in S if not used(k))
check("every text of the dictionary is used somewhere", lost == [], " ".join(lost))

TWO_MEANINGS = [{"a.wl.meta_done", "a.wl.token_done"}, {"search.h1", "search.go"}]


def area(key):
    p = key.split(".")
    return ".".join(p[:2]) if p[0] in ("js", "api", "a") else "settings." + p[1].split("_")[0] if p[0] == "settings" else p[0]


same = collections.defaultdict(set)
for key, pair in S.items():
    if key in quoted and not composed(key):
        same[(area(key), pair)].add(key)
twice = [" = ".join(sorted(ks)) for ks in same.values() if len(ks) > 1 and ks not in TWO_MEANINGS]
check("no area has the same text under two keys", twice == [], ", ".join(twice))

with open(os.path.join(ROOT, "includes", "lang_moved.php"), encoding="utf-8") as f:
    moved = dict(re.findall(r"(?m)^    '([^']+)' => '([^']+)',$", f.read()))
wrong = [was for was, now in moved.items() if was in S or now not in S]
check("a key that gave way to another is gone, and the other one is there", len(moved) > 400 and wrong == [], " ".join(wrong))
finish()
