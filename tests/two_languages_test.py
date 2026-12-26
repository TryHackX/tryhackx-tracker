"""What the site and the panel answer is in the reader's language, and codes are for scripts.  python tests/run.py two_languages"""
import json
import os
import re

import _lib
from _lib import change, check, php, rows, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, users_require_email_verify=0, tracker_mode="whitelist")
BASE = _lib.site()
settings(site_url=BASE)
owner = _lib.Browser(BASE).sign_in()
COMMAND = re.compile(r"^(sudo |echo '|include \"|systemctl )")


def both(who, endpoint, body=None):
    """The same question in English and in Polish."""
    said = []
    for lang in ("en", "pl"):
        who.page("?lang=" + lang)
        said.append(who.post(endpoint, body)[1] if body is not None else who.call(endpoint)[1])
    return said


def sentences(answer):
    """Everything in an answer that is for a person to read."""
    out = []
    for key, v in answer.items():
        if key in ("errors", "suggestions"):
            out += [str(x) for x in v]
        elif key == "checks":
            out += [x for c in v for x in (c["name"], c.get("detail") or "")]
        elif key in ("error", "message", "warning") and isinstance(v, str):
            out.append(v)
    return [s for s in out if s and s != answer.get("output") and not COMMAND.match(s)]


def untranslated(who, endpoint, body=None):
    en, pl = both(who, endpoint, body)
    a, b = sentences(en), sentences(pl)
    same = [s for s in a if s in b and re.search(r"[a-z]{3,} [a-z]{2,}", s)]
    return same if a and len(a) == len(b) else ["%s answered %s / %s" % (endpoint, en, pl)]


TESTS = {"net_limit_cmd": "admin/net_test", "sysctl_cmd": "admin/sysctl_test", "dbmem_cmd": "admin/dbmem_test", "ot_cluster_cmd": "admin/ot_cluster_test",
         "ot_perf_cmd": "admin/ot_test", "livesync_cmd": "admin/livesync_test"}
known = {r["key"] for r in rows("SELECT `key` FROM settings")}
check("the settings of the helpers are the ones this test knows", [k for k in TESTS if k not in known] == [], [k for k in known if k.endswith("_cmd")])
for command in ("", "sudo -n /nowhere/helper.sh"):
    settings(**{k: command for k in TESTS})
    for endpoint in TESTS.values():
        left = untranslated(owner, endpoint)
        check("%s with %s speaks both languages" % (endpoint[6:], "a command that is not there" if command else "no command"), left == [], left)
settings(net_limit_cmd="sudo rm; ls")
check("so does a command that is refused", untranslated(owner, "admin/net_test") == [], both(owner, "admin/net_test"))
settings(net_limit_cmd="")
for name in ("", "bad name;", "opentracker"):
    settings(opentracker_service_name=name)
    left = untranslated(owner, "admin/test_tracker_permission&op=reload")
    check("the service's test speaks both languages (%r)" % name, left == [], left)
for what in ("whitelist", "blacklist"):
    for path in ("relative/list.txt", "/nowhere/at/all/list.txt", "/list.php"):
        left = untranslated(owner, "admin/check_list_path", {"list": what, "path": path})
        check("so does the test of a path of the %s: %s" % (what, path), left == [], left)

words = {lang: json.loads(php("echo json_encode(require 'lang/' . $data . '.php');", lang)) for lang in ("en", "pl")}
code = lambda answer: str(answer.get("code") or answer.get("error"))
settings(recaptcha_enabled=1, recaptcha_site_key="k", recaptcha_secret="s", recaptcha_on_login=1, captcha_proven="", captcha_threshold=1, rate_limit_captcha=0)
os.environ["CAPTCHA_VERIFY_URL"] = "http://127.0.0.1:9/"
en, pl = both(_lib.Browser(BASE), "user_login", {"login": "nobody", "password": "x"})
check("a CAPTCHA that is not solved: a sentence in the reader's language, and the code beside it",
      en["error"] != pl["error"] and " " in pl["error"] and en["code"] == pl["code"] == "captcha_failed" and pl["captcha_required"] is True, (en, pl))
settings(recaptcha_enabled=0)
settings(users_registration_enabled=0)
for endpoint in ("user_register", "user_reset_request"):
    answer = both(_lib.Browser(BASE), endpoint, {"username": "tl_new", "email": "tl_new@example.org", "password": "Rzeka-Most-58!", "login": "nobody"})[1]
    check("the script has words for the refusal of %s" % endpoint, " " in str(answer.get("error")) or "js.err." + code(answer) in words["pl"], answer)

HASH = {n: ("%02x" % n) * 20 for n in range(1, 8)}
WHY = ["Block request #7 accepted", "Torrent report #8: a virus", "API report #9 (Partner)", "Hidden name: word", "Imported from blacklist file", "Banned from admin panel", "a moderator's own words"]
for n, why in enumerate(WHY, 1):
    change("INSERT INTO banned_hashes (info_hash, reason, source, source_id) VALUES (?, ?, 'admin', NULL)", HASH[n], why)
en, pl = ({r["info_hash"]: r["reason"] for r in answer["rows"]} for answer in both(owner, "admin/fetch_banned&per_page=100"))
check("the reasons of bans the site gives itself have words in both languages", all(en[HASH[n]] and pl[HASH[n]] and en[HASH[n]] != pl[HASH[n]] and WHY[n - 1] != pl[HASH[n]] for n in range(1, 6)), (en, pl))
check("… with the number and the words that belong to them", "8" in pl[HASH[2]] and "a virus" in pl[HASH[2]] and "Partner" in pl[HASH[3]] and "word" in pl[HASH[4]], pl)
check("… one that said nothing is empty, and a person's words stay as they are", pl[HASH[6]] is None and pl[HASH[7]] == en[HASH[7]] == WHY[6], pl)
code_, answer = owner.post("admin/banned_add", {"input": "ef" * 20, "reason": ""})
check("a ban without a reason has none", value("SELECT reason FROM banned_hashes WHERE info_hash = ?", "ef" * 20) is None, (code_, answer))

ann = _lib.account("tl_ann")
me = _lib.Browser(BASE).member("tl_ann")
en, pl = ({g["slug"]: (g["name"], g["description"]) for g in answer["groups"]} for answer in both(me, "user_me"))
check("the groups the program makes have names and lines in both languages", en["member"] == (words["en"]["groups.name_member"], words["en"]["groups.description_member"])
      and pl["member"] == (words["pl"]["groups.name_member"], words["pl"]["groups.description_member"]), (en, pl))
check("the account's page says the same", all(words[lang]["groups.description_member"] in me.page("?action=account&lang=" + lang)[1] for lang in ("en", "pl")))
seeded = json.loads(php("$out = []; foreach (USER_GROUPS_SEEDED as $slug => $said) { $st = $db->prepare('SELECT name, description FROM user_groups WHERE slug = ?'); $st->execute([$slug]);"
                        "if ($st->fetch(PDO::FETCH_NUM) !== $said) $out[] = $slug; } echo json_encode($out);"))
check("every group a new site has is one of them, word for word", seeded == [], seeded)
change("UPDATE user_groups SET name = 'Załoga' WHERE slug = 'member'")
check("a name the owner has given is the same everywhere", [next(g["name"] for g in a["groups"] if g["slug"] == "member") for a in both(me, "user_me")] == ["Załoga", "Załoga"])
listed = {g["slug"]: g for g in both(owner, "admin/fetch_groups")[1]["groups"]}
check("the panel shows the names the same way, and its editor holds what is stored", listed["member"]["name"] == "Załoga" and listed["verified"]["name"] == words["pl"]["groups.name_verified"]
      and listed["verified"]["own"]["name"] == "Member verified", listed["verified"])

TAGS = "require_once 'includes/facts.php'; require_once 'includes/tags.php';"
base = json.loads(php(TAGS + "$out = []; foreach (TAGS_BASE as $slug => [$name]) { $k = 'tags.base_' . str_replace('-', '_', $slug); $out[$slug] = [$name, langFor('pl', $k), langFor('en', $k)]; } echo json_encode($out);"))
check("every tag the program makes has its name in both languages", all(own == pl and en and not en.startswith("tags.") for own, pl, en in base.values()), base)
said = lambda lang, name: php(TAGS + "$_GET['lang'] = $data[0]; langInit($cfg); echo tagsNameSaid('gra', $data[1]);", [lang, name])
check("… shown to the reader in theirs, unless somebody has renamed it", (said("en", "Gra"), said("pl", "Gra"), said("en", "Gry wideo")) == ("Game", "Gra", "Gry wideo"))
check("… and found by either name", php(TAGS + "echo tagsNamed($db, 'Game')['slug'] ?? '-', ' ', tagsNamed($db, 'gra')['slug'] ?? '-';") == "gra gra")

settings(default_language="pl", tracker_stats_url="http://127.0.0.1:9/stats")
stored = php("require_once 'includes/stats_timeline.php'; langInit($cfg); trackerStatsRefresh($cfg, 2); echo trackerStatsCopy()['last_fetch_error'] ?? '-';")
check("a stored reason is in the site's language", words["pl"]["api.stats.why_curl"].split(":")[0].split("(")[0].strip() in stored, stored)

page = _lib.window(owner)
if page:
    page.context.add_cookies([{"name": "lang", "value": "pl", "url": BASE}])
    change("INSERT INTO api_bans (ip, ip_bucket, reason, detail, key_id, endpoint, request_snapshot, expires_at) VALUES ('203.0.113.9', '203.0.113.9', 'unknown_key', 'no client with this key id', 'k', 'v1/x', NULL, NOW() + INTERVAL 1 DAY)")
    page.goto(BASE + "?action=admin-whitelist")
    page.click(".source-tab[data-view=bans]")
    page.wait_for_function("() => document.querySelector('#ab-body') && document.querySelector('#ab-body').textContent.includes('203.0.113.9')")
    said_ = page.inner_text("#ab-body")
    check("the table of the API's bans says why in words", words["pl"]["js.wl.ab_unknown_key"].lower() in said_.lower() and "unknown_key" not in said_.lower() and "no client" not in said_.lower(), said_)
    check("no script failed", page.errors == [], page.errors)
_lib.finish()
