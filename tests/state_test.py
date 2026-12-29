"""The panel's page State: what it says when all is well and when it is not, who may read it, its mark in the menu, the mails, and the same answer in the terminal and for a monitor.
python tests/run.py state_test"""
import json
import os
import shutil
import subprocess
import time

import _lib
from _lib import account, change, check, php, rows, settings

_lib.guard()
_lib.keep_settings()
KEPT = {}
for name in ("site_state.json", "janitor_state.json", "ping_state.json", "backup_state.json", "net_state.json"):
    path = os.path.join(_lib.ROOT, "config", name)
    KEPT[path] = open(path, "rb").read() if os.path.exists(path) else None


def state(name, data):
    with open(os.path.join(_lib.ROOT, "config", name), "w", encoding="utf-8") as f:
        json.dump(data, f)


now = int(time.time())
settings(users_enabled=1, default_language="en", tracker_mode="blacklist", digest_enabled=0, digest_to="", site_email="owner@example.org", hmac_secret="0123456789abcdef0123456789abcdef", recaptcha_enabled=0, net_limit_enabled=0,
         net_auto_enabled=0, backup_enabled=1, backup_schedule="", tracker_stats_enabled=0, stats_timeline_enabled=0, tracker_ping_enabled=1, tracker_ping_address="127.0.0.1:9", opentracker_service_name="", site_timezone="Europe/Warsaw",
         state_alarm_mail=1, state_mail=0, state_mail_last=0, health_token="abcdefghijklmnopqrstuvwxyz")
state("janitor_state.json", {"tick": {"at": now - 20, "failed": {}}})
state("ping_state.json", {"at": now - 15, "where": "127.0.0.1:9", "ok": True, "ms": 0.4, "error": None, "misses": 0, "since": None, "answered_at": now - 15, "told": False})
site = _lib.site()
owner = _lib.Browser(site).sign_in()
CHECKS = "require_once 'includes/sitestate.php'; "


def look():
    code, r = owner.call("admin/state")
    return r, {c["id"]: c for c in r.get("checks", [])}


room = shutil.disk_usage(_lib.ROOT)
low = room.free < max(room.total / 10, 5 * 2**30)
if low:
    _lib.skip("the disk of a site where all is well", "less than a tenth of it is free on this computer, and the page says so")
r, said = look()
worse = {k: (v["level"], v["text"]) for k, v in said.items() if v["level"] in ("warn", "fail") and not (low and k == "disk")}
check("on a site where all is well the page says so", r["success"] and (low or r["level"] == "ok") and not worse, worse)
check("… every part has a sentence, the tracker the time of its answer", all(c["text"] and c["title"] and "api.state" not in c["title"] + "".join(c["text"]) for c in r["checks"]) and "0.4 ms" in said["tracker"]["text"][0], said["tracker"])
check("… the disk its free space, the database its version", "free of" in said["disk"]["text"][-1] and "MariaDB" in said["database"]["text"][0], (said["disk"], said["database"]))

state("janitor_state.json", {"tick": {"at": now - 7200, "failed": {}}})
settings(recaptcha_enabled=1, recaptcha_site_key="", recaptcha_secret_key="", turnstile_site_key="", turnstile_secret_key="", net_limit_enabled=1, net_limit_pps=95000)
state("net_state.json", {"status": {"mode": "count"}, "status_at": now, "last_ok_at": now, "last_error_at": 0})
r, said = look()
check("jobs that stand still for two hours do not work", said["jobs"]["level"] == "fail" and "2 h" in said["jobs"]["text"][0], said["jobs"])
check("a limit the firewall does not have is told", said["limit"]["level"] == "fail" and "95,000" in said["limit"]["text"][0], said["limit"])
check("a CAPTCHA without keys is advice about settings, with the way to the field", said["settings"]["level"] == "warn" and said["settings"]["page"] == "settings#set-recaptcha_enabled", said["settings"])
check("… and the whole is what its worst part is", r["level"] == "fail")

seen = php(CHECKS + "$h = healthReport($db, $cfg); echo json_encode([$h['status'], $h['http'], $h['body']['problems']]);".replace("$h =", "require_once 'includes/health.php'; $h =", 1))
seen = json.loads(seen)
check("a monitor from outside is told the same, but not the advice", seen[0] == "fail" and seen[1] == 503 and any("95,000" in p for p in seen[2]) and not any("CAPTCHA" in p for p in seen[2]), seen)
out = subprocess.run([_lib.PHP, "tools/doctor.php"], cwd=_lib.ROOT, capture_output=True, text=True, encoding="utf-8", errors="replace")
check("the terminal says it as well and ends with 2", out.returncode == 2 and "[fail] Background jobs" in out.stdout and "[ok" in out.stdout, (out.returncode, out.stdout[:400], out.stderr[:200]))
out = subprocess.run([_lib.PHP, "tools/doctor.php", "--json"], cwd=_lib.ROOT, capture_output=True, text=True, encoding="utf-8", errors="replace")
check("… or in JSON", json.loads(out.stdout)["level"] == "fail")

account("st_mod", {"panel.access": 1, "panel.audit.view": 1})
mod = _lib.Browser(site).member("st_mod")
mod.post("user_panel_open", {"password": _lib.MEMBER_PASS})
code, _ = mod.post("admin/audit_log", {"op": "actors"})
refused, _ = mod.call("admin/state")
check("a moderator without the right does not read it", code == 200 and refused == 403, (code, refused))
code, _ = _lib.Browser(site).call("admin/state")
check("a stranger gets nothing", code in (401, 403, 404), code)

state("site_state.json", {"at": now, "level": "warn", "warn": 2, "fail": 0, "seen": {}, "certificate": None})
code, page = owner.page("?action=admin-audit")
check("the menu of every page says how many parts need a look", 'data-state-mark="warn"' in page and ">2</span>" in page.split('data-state-mark="warn"')[1][:120])
state("site_state.json", {"at": now - 4000, "level": "ok", "warn": 0, "fail": 0, "seen": {}, "certificate": None})
code, page = owner.page("?action=admin-audit")
check("… also when nobody has looked for an hour", 'data-state-mark="fail"' in page)
state("site_state.json", {"at": now, "level": "ok", "warn": 0, "fail": 0, "seen": {}, "certificate": None})
code, page = owner.page("?action=admin-audit")
check("… and nothing when all is well", 'data-state-mark="ok" hidden' in page)

CERT = CHECKS + "$GLOBALS['cfg2'] = $cfg; "
def paper(days, error=""):
    state("site_state.json", {"at": now, "level": "ok", "warn": 0, "fail": 0, "seen": {}, "certificate": {"at": now, "until": 0 if days is None else now + days * 86400 + 60, "error": error}})
    return look()[1]["certificate"]
levels = [paper(60)["level"], paper(10)["level"], paper(1)["level"], paper(-2)["level"], paper(None, "refused")["level"]]
check("a certificate that ends in ten days needs a look, tomorrow it does not work", levels == ["ok", "warn", "fail", "fail", "warn"], levels)

state("janitor_state.json", {"tick": {"at": now, "failed": {}}})
settings(net_limit_enabled=0, recaptcha_enabled=0)
change("DELETE FROM sent_emails")
paper(5)
TICK = CHECKS + "$n = 0; for ($i = 1; $i <= 6; $i++) { siteStateTick($db, $cfg, time() + $i * 400, false); if ($i === 2) $two = (int)$db->query(\"SELECT COUNT(*) FROM sent_emails WHERE report_id = 0\")->fetchColumn(); } echo json_encode([$two, $db->query(\"SELECT subject, message FROM sent_emails WHERE report_id = 0\")->fetchAll(PDO::FETCH_NUM)]);"
two, mails = json.loads(php(TICK))
check("a trouble nothing else tells of is one mail, after a quarter of an hour", two == 0 and len(mails) == 1 and "Certificate" in mails[0][1] and "admin-state" in mails[0][1], (two, mails))
change("DELETE FROM sent_emails")
settings(state_alarm_mail=0)
paper(5)
two, mails = json.loads(php(TICK))
check("… and none when that is switched off", mails == [], mails)

change("DELETE FROM sent_emails")
settings(state_mail=1, state_mail_day=3, state_mail_hour=9)
WEEK = CHECKS + """$z = new DateTimeZone('Europe/Warsaw'); $out = [];
foreach (['2026-12-29 09:30', '2026-12-30 08:59', '2026-12-30 09:01', '2026-12-30 09:02', '2027-01-05 20:00', '2027-01-06 09:10'] as $w) { $cfg = getSettings($db, true); $out[] = siteStateWeekMail($db, $cfg, (new DateTimeImmutable($w, $z))->getTimestamp()); }
echo json_encode([$out, $db->query("SELECT subject, message FROM sent_emails WHERE report_id = 0 ORDER BY id")->fetchAll(PDO::FETCH_NUM)]);"""
sent, mails = json.loads(php(WEEK))
check("the weekly mail goes out on its day after its hour, once a week", sent == [False, False, True, False, False, True], sent)
check("… with the state and the week in numbers", len(mails) == 2 and "seven days" in mails[0][1] and "New torrents" in mails[0][1], mails[:1])

seen = _lib.window(owner, 390, 800)
if seen is None:
    _lib.skip("the page in a browser", "Playwright is not installed")
else:
    state("janitor_state.json", {"tick": {"at": int(time.time()) - 7200, "failed": {}}})
    seen.goto(site + "?action=admin-state&lang=en")
    seen.wait_for_selector(".st-check")
    got = seen.evaluate("[document.getElementById('st-head').dataset.level, document.querySelector('.st-check h3').textContent, document.querySelectorAll('.st-check').length, document.documentElement.scrollWidth - innerWidth, document.getElementById('st-word').textContent]")
    check("on a phone the trouble stands first and nothing is past the edge", got[0] == "fail" and got[1].startswith("Background jobs") and got[2] > 8 and got[3] <= 0 and "look" in got[4], got)
    seen.click(".admin-menu-btn")
    seen.click("a[hreflang=pl]")
    seen.wait_for_function("!!(document.querySelector('.st-check h3').textContent.startsWith('Zadania w tle'))", timeout=15000)
    check("the sentences follow the language", "Ostatni przebieg" in seen.inner_text("#st-checks") or "Zadania w tle" in seen.inner_text("#st-checks"))
    check("no script broke on the way", seen.errors == [], seen.errors[:3])
for path, was in KEPT.items():
    if was is None:
        if os.path.exists(path):
            os.unlink(path)
    else:
        with open(path, "wb") as f:
            f.write(was)
_lib.finish()
