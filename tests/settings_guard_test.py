"""Settings that could hand over or break the site: the password, and values that are not taken at all.  python tests/run.py settings_guard"""
import http.server
import json
import os
import re
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

import _lib
from _lib import change, check, php, rows, settings, value
from _settings_form import Form

_lib.guard()
_lib.keep_settings()
asked = []
SOLVED = "solved" * 4


class Provider(http.server.BaseHTTPRequestHandler):
    """Answers as Turnstile does: a secret it does not know is said with status 400."""
    def do_POST(self):
        given = dict(urllib.parse.parse_qsl(self.rfile.read(int(self.headers["Content-Length"])).decode()))
        asked.append(given)
        wrong = given.get("secret") == "wrong"
        ok = given.get("response") == SOLVED and given.get("secret") == "right"
        body = json.dumps({"success": ok, "error-codes": ["invalid-input-secret"] if wrong else [] if ok else ["invalid-input-response"]}).encode()
        self.send_response(400 if wrong else 200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *a):
        pass


provider = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Provider)
threading.Thread(target=provider.serve_forever, daemon=True).start()
os.environ["CAPTCHA_VERIFY_URL"] = "http://127.0.0.1:%d/" % provider.server_port
settings(recaptcha_enabled=0, users_enabled=1, users_registration_enabled=1, rate_limit_user_login=1000)
BASE = _lib.start_site()
owner = _lib.Browser(BASE).sign_in()
stored = lambda name: value("SELECT value FROM settings WHERE `key` = ?", name)
save = lambda body, **more: owner.post("admin/save_settings", {**body, **more})
KEYS = json.loads(php("require_once 'includes/settings_registry.php'; echo json_encode(array_combine(SETTINGS_REAUTH, array_map('settingDefault', SETTINGS_REAUTH)));"))

folder = os.path.join(_lib.FILES, "lists").replace("\\", "/")
os.makedirs(folder, exist_ok=True)
OTHER = {"tracker_mode_switch_cmd": "sudo -n /usr/local/sbin/other", "net_limit_cmd": "sudo -n /usr/local/sbin/other", "backup_cmd": "sudo -n /usr/local/sbin/other", "backup_script_path": "/root/other.sh",
         "livesync_cmd": "sudo -n /usr/local/sbin/other", "ot_perf_cmd": "sudo -n /usr/local/sbin/other", "sysctl_cmd": "sudo -n /usr/local/sbin/other", "dbmem_cmd": "sudo -n /usr/local/sbin/other",
         "ot_cluster_cmd": "sudo -n /usr/local/sbin/other", "tuner_python": "/usr/bin/python3.13", "opentracker_service_name": "other", "client_ip_header": "X-Real-IP", "hmac_secret": "f" * 64,
         "tracker_mode": "whitelist", "net_limit_pps": "91000", "net_limit_burst": "333", "net_limit_port": "7070", "net_limit_ceiling": "120000", "net_limit_trusted": "10.1.0.0/16", "net_limit_blocked": "10.2.0.0/16",
         "net_auto_target": "88000", "net_auto_target_cpu": "61", "net_auto_min": "20000", "net_auto_max": "95000", "blacklist_path": folder + "/black", "whitelist_path": folder + "/white", "backup_dir": "/var/backups/other",
         "backup_keep": "3", "backup_keep_full": "4", "backup_keep_days": "44", "backup_max_size_gb": "7", "audit_keep_days": "33", "digest_to": "other@example.org", "site_url": "https://other.example.org",
         "trusted_proxy_ips": "10.0.0.9", "cookie_secure_mode": "never", "csp_mode": "off", "csp_extra_hosts": "https://cdn.example.org", "users_default_group": "verified", "auth_bridge_merge": "email_verified",
         "user_2fa_required": "panel", "admin_session_idle_minutes": "44", "admin_session_absolute_hours": "13", "login_lockout_attempts": "7", "login_lockout_minutes": "16", "admin_reauth_max_attempts": "6"}
php("foreach ($data as $k => $v) setSetting($db, $k, $v);", {k: v for k, v in KEYS.items() if v != ""})
settings(net_limit_guard=1, net_auto_min=10000, net_auto_max=90000, net_auto_target=80000, mail_from_email="", site_url="https://example.org", site_email="contact@example.org")
unasked, refused = {}, {}
for key in KEYS:
    given = OTHER.get(key) or ("0" if stored(key) == "1" else "1")
    before = stored(key)
    code, answer = save({key: given})
    if key == "hsts_preload":
        if code != 400 or answer.get("field") != key:
            refused[key] = (code, answer)
        continue
    if code != 403 or answer.get("reauth_keys") != [key] or stored(key) != before:
        unasked[key] = (code, str(answer)[:160])
check("each of the %d settings that decide what runs, whom the site trusts or how the panel is guarded asks for the password" % len(KEYS), set(OTHER) <= set(KEYS) and unasked == {}, (set(OTHER) - set(KEYS), unasked))
code, answer = save({"site_name": "Any name"})
check("… and the name of the site does not", code == 200, (code, answer))
others = {k: OTHER.get(k) or ("0" if stored(k) == "1" else "1") for k in KEYS if k != "hsts_preload"}
code, answer = save(others, confirm_password=_lib.ADMIN_PASS)
now = {r["key"]: r["value"] for r in rows("SELECT `key`, `value` FROM settings")}
check("with the password they are saved, all of them at once", code == 200 and refused == {} and {k: v for k, v in others.items() if now[k] != v} == {}, (code, str(answer)[:300], refused))

change("DELETE FROM settings WHERE `key` IN (%s)" % ", ".join("?" * len(KEYS)), *KEYS)
form = Form(_lib.Browser(BASE).sign_in().page("?action=settings")[1]).fields
odd = {k: (v, form[k]["value"]) for k, v in KEYS.items() if k in form and not form[k]["secret"] and str(form[k]["value"] or "") != v}
check("the list knows what the page shows while nothing is stored", odd == {}, odd)
owner = _lib.Browser(BASE).sign_in()
settings(site_url="https://example.org", blacklist_path=folder + "/blacklist", tracker_mode="blacklist", opentracker_service_name="")

own = _lib.ROOT.replace("\\", "/")
WRONG = {own + "/config/hash.txt": "inside the site", own + "/data/blacklist": "inside the site", folder + "/black.php": "a program", folder + "/.htaccess": "the web server's file", "blacklist": "not a full path",
         folder + "/none/blacklist": "a directory that is not there"}
bad = {}
for path, why in WRONG.items():
    for key in ("blacklist_path", "whitelist_path"):
        code, answer = save({key: path}, confirm_password=_lib.ADMIN_PASS)
        if code != 400 or answer.get("field") != key:
            bad[key + " " + path] = (why, code, answer)
check("a list can be neither one of the site's files, nor a program, nor nowhere", bad == {}, bad)
with open(os.path.join(_lib.ROOT, "config", "hash.txt"), encoding="utf-8") as f:
    secret = f.read()
settings(blacklist_path=own + "/config/hash.txt")
hash_ = "ab" * 20
code, answer = owner.post("admin/block_hash", {"infoHash": hash_, "reason": "test"})
with open(os.path.join(_lib.ROOT, "config", "hash.txt"), encoding="utf-8") as f:
    check("… and when such a path stands in the database all the same, a block does not write there", f.read() == secret, (code, answer))
direct = php("var_export([addHashesToBlacklist(['%s'], $data), removeHashesFromBlacklist(['%s'], $data)]);" % (hash_, hash_), own + "/config/hash.txt")
with open(os.path.join(_lib.ROOT, "config", "hash.txt"), encoding="utf-8") as f:
    check("… nor does anything else that writes into the list", f.read() == secret and "true" not in direct, direct)
settings(blacklist_path=folder + "/blacklist")
change("DELETE FROM banned_hashes")
blocked = json.loads(php("echo json_encode(trackerBlockHashes($db, $cfg, ['" + hash_ + "'], ['reason' => 'test']));"))
with open(folder + "/blacklist", encoding="utf-8") as f:
    check("an ordinary path works as before", blocked["ok"] and hash_ in f.read(), blocked)
freed = json.loads(php("echo json_encode(trackerUnblockHash($db, $cfg, '" + hash_ + "'));"))
with open(folder + "/blacklist", encoding="utf-8") as f:
    check("… also for taking a hash off it", freed["ok"] and hash_ not in f.read(), freed)
_lib.account("sg_mod", ["panel.access", "panel.reports.view", "panel.reports.block"])
moderator = _lib.Browser(BASE).member("sg_mod")
code, answer = moderator.post("admin/check_list_path", {"list": "blacklist", "path": "/etc/passwd"})
check("only the owner may ask what is at a path of the server", code == 403 and owner.post("admin/check_list_path", {"list": "blacklist"})[0] == 200, (code, answer))

answers = {g: save({"users_default_group": g}, confirm_password=_lib.ADMIN_PASS) for g in ("admin", "moderator", "guest", "nobody", "verified")}
check("a group that opens the panel, the visitors' one and one that does not exist cannot be the default", [answers[g][0] for g in answers] == [400, 400, 400, 400, 200]
      and all(answers[g][1].get("field") == "users_default_group" for g in ("admin", "moderator", "guest", "nobody")), answers)
offered = lambda: re.findall(r'<option value="([^"]*)"', re.search(r'name="users_default_group">(.*?)</select>', owner.page("?action=settings")[1], re.S).group(1))
check("… and the page does not offer them", not {"admin", "moderator", "guest"} & set(offered()) and "member" in offered(), offered())
settings(users_default_group="moderator")
check("… except one that is stored already, so that opening the page changes nothing", "moderator" in offered() and "admin" not in offered(), offered())
settings(users_default_group="member")

TAKEN = json.loads(php("echo json_encode(siteReservedActions());"))
free = {}
for name in TAKEN:
    for key, usual in (("shout_page_action", "shoutbox"), ("admin_login_path", "admin")):
        if name == usual:
            continue
        code, answer = save({key: name}, confirm_password=_lib.ADMIN_PASS)
        if code != 400 or answer.get("field") != key:
            free[key + "=" + name] = (code, answer)
check("none of the %d names in use can be given to the shoutbox or to the panel's sign-in" % len(TAKEN), len(TAKEN) > 30 and {"settings", "health", "shoutbox", "login"} <= set(TAKEN) and free == {}, free)
code, answer = save({"shout_page_action": "talk"})
code2, answer2 = save({"admin_login_path": "talk"})
check("… nor one of them to the other", code == 200 and code2 == 400, (code, answer, code2, answer2))
settings(shout_page_action="settings", admin_login_path="health")
check("a name taken by hand in the database does not hide Settings or the sign-in", 'id="settings-form"' in owner.page("?action=settings")[1] and 'name="password"' in _lib.Browser(BASE).page("?action=admin")[1])
settings(shout_page_action="shoutbox", admin_login_path="admin")

code, answer = save({"health_token": "monitor123"})
check("a token too short to work is refused", code == 400 and answer.get("field") == "health_token" and not stored("health_token"), (code, answer))
code, answer = save({"health_token": "monitor-0123456789"})
shown = lambda: re.search(r'id="section-health".*?</ol>', owner.page("?action=settings")[1], re.S).group(0)
before = shown()
given = []
for headers, address in (({"X-Health-Token": "monitor-0123456789"}, "?action=health"), ({}, "?action=health&token=monitor-0123456789")):
    try:
        with urllib.request.urlopen(urllib.request.Request(BASE + address, headers=headers)) as r:
            given.append(json.loads(r.read()))
    except urllib.error.HTTPError as r:
        given.append(json.loads(r.read()))
check("… a longer one works at once, in a header and in the address", code == 200 and len(given) == 2 and all("problems" in g and "tracker" in g for g in given), (code, answer, str(given)[:300]))
check("the page tells when a monitor asked last, and does not show the token", time.strftime("%Y-%m-%d") not in before and time.strftime("%Y-%m-%d") in shown() and "monitor-0123456789" not in shown())
code, answer = save({"health_token": ""})
check("… and an empty one switches the address off", code == 200 and stored("health_token") == "", (code, answer))

settings(recaptcha_enabled=1, captcha_provider="turnstile", turnstile_site_key="site", turnstile_secret="right", hcaptcha_site_key="", hcaptcha_secret="", recaptcha_on_login=1, recaptcha_on_register=1)
code, answer = save({"captcha_provider": "hcaptcha"})
check("a provider without keys does not take the place of one that works", code == 400 and answer.get("field") == "hcaptcha_site_key" and stored("captcha_provider") == "turnstile", (code, answer))
code, answer = save({"captcha_provider": "hcaptcha", "hcaptcha_site_key": "site"})
check("… and the answer says which key is missing", code == 400 and answer.get("field") == "hcaptcha_secret", (code, answer))
code, answer = save({"turnstile_secret": "wrong"})
check("a secret that the provider does not know is refused", code == 400 and answer.get("field") == "turnstile_secret" and stored("turnstile_secret") == "right", (code, answer))
code, answer = save({"turnstile_site_key": "another"})
check("new keys are saved with the advice to try them", code == 200 and answer.get("warning"), (code, answer))
sign_in = lambda token: (lambda b: (b.page("?action=admin"), b.call("admin/login", "POST", {"username": _lib.ADMIN_USER, "password": _lib.ADMIN_PASS, "csrf_token": b.csrf, "captcha_token": token}))[1])(_lib.Browser(BASE))
code, answer = sign_in("not " + SOLVED)
check("until somebody has solved one with these keys, they do not keep the owner out", code == 200 and answer.get("success") and not stored("captcha_proven"), (code, answer))
code, answer = sign_in(SOLVED)
check("the first solved one is remembered", code == 200 and stored("captcha_proven"), (code, answer, stored("captcha_proven")))
code, answer = sign_in("not " + SOLVED)
check("… and from then on the sign-in asks for it", code == 400 and answer.get("captcha_required"), (code, answer))
code, answer = sign_in(SOLVED)
check("… and lets in who solves it", code == 200 and answer.get("success"), (code, answer))
DOORS = {"rate_limit_user_login": 1, "login_lockout_attempts": 1, "login_lockout_minutes": 1, "admin_reauth_max_attempts": 1, "password_min_length": 8}
code, answer = save({k: "0" for k in DOORS}, confirm_password=_lib.ADMIN_PASS)
check("a zero does not take away what stops somebody who guesses passwords", code == 200 and {k: int(stored(k)) for k in DOORS} == DOORS, (code, answer, {k: stored(k) for k in DOORS}))
provider.shutdown()
provider.server_close()
code, answer = save({"turnstile_secret": "another secret"})
check("a provider that does not answer does not stop the save", code == 200 and stored("turnstile_secret") == "another secret", (code, answer))
settings(recaptcha_enabled=0)
_lib.finish()
