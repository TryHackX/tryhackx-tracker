"""What opens the panel, and what only signs in to the site.  python tests/run.py panel_door"""
import json
import os
import re
import time

import _lib
from _lib import check, change, rows, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, admin_reauth_max_attempts=3, login_lockout_attempts=20, audit_enabled=1)
BASE = _lib.site()
OWNER = value("SELECT id FROM users WHERE username = ?", _lib.ADMIN_USER)
WRONG = "Not-the-password-1"
NEW = "Another-Pass-9x!"
STATE = os.path.join(_lib.ROOT, "config", "admin_2fa.json")
MOD = _lib.account("pd_mod", ["panel.access", "panel.reports.view"])
_lib.account("pd_plain")


def remembered(browser):
    return next((c.value for c in browser.cookies() if c.name == "thx_remember"), "")


def shown(browser, address="?action=admin"):
    html = browser.page(address)[1]
    return "panel" if 'class="admin-body' in html else "account" if 'id="panel-account-form"' in html else "owner" if 'id="admin-login-form"' in html else "site"


def forget_failures():
    for name in ("login_attempts.json", "rate_limits.json"):
        path = os.path.join(_lib.ROOT, "config", name)
        if os.path.isfile(path):
            os.remove(path)


def log(floor=0):
    return [(r["action"], r["target_id"], r["ok"]) for r in rows("SELECT action, target_id, ok FROM audit_log WHERE id > ? AND action LIKE 'login.%' ORDER BY id", floor)]


def alive(user):
    return value("SELECT COUNT(*) FROM user_tokens WHERE type = 'remember' AND used_at IS NULL AND user_id = ?", user)


mod = _lib.Browser(BASE).member("pd_mod", session="forever")
check("signing in with the password opens the panel too", shown(mod) == "panel")
mod.lose_session()
check("the remembered cookie alone signs in to the site", mod.call("user_me")[0] == 200)
check("… and not to the panel", mod.call("admin/fetch_reports")[0] == 401 and shown(mod) == "account", shown(mod))
check("the panel's other pages ask for the password as well", shown(mod, "?action=admin-users") == "account")
code, answer = mod.post("user_panel_open", {"password": WRONG})
check("a wrong password does not open it", code == 401 and mod.call("admin/fetch_reports")[0] == 401, (code, answer))
code, answer = mod.without_token("user_panel_open", {"password": _lib.MEMBER_PASS})
check("nor the right one without the token", code == 403 and mod.call("admin/fetch_reports")[0] == 401, (code, answer))
code, answer = mod.post("user_panel_open", {"password": _lib.MEMBER_PASS})
check("the account's own password does", code == 200 and mod.call("admin/fetch_reports")[0] == 200 and shown(mod) == "panel", (code, answer))
check("every one of them is in the log, with the account",
      log() == [("login.ok", "pd_mod", 1), ("login.fail", "pd_mod", 0), ("login.ok", "pd_mod", 1)], log())
forget_failures()

plain = _lib.Browser(BASE).member("pd_plain")
check("a member without the right to the panel is shown the owner's form, like anybody", shown(plain) == "owner")
code, answer = plain.post("user_panel_open", {"password": _lib.MEMBER_PASS})
check("… and their password opens nothing", code == 403 and plain.call("admin/fetch_reports")[0] == 401, (code, answer))
check("a guest is sent home from the panel's pages", shown(_lib.Browser(BASE), "?action=admin-users") == "site")
floor = value("SELECT MAX(id) FROM audit_log")
for name in ("pd_plain", "pd_nobody", "pd_mod"):
    one = _lib.Browser(BASE)
    one.page("?action=login")
    one.post("user_login", {"login": name, "password": WRONG})
check("a wrong password is in the log only for an account that can open the panel", log(floor) == [("login.fail", "pd_mod", 0)], log(floor))

mod = _lib.Browser(BASE).member("pd_mod")
opened = mod.call("admin/fetch_reports")[0]
for one in [c for c in mod.cookies() if c.name == "thx_remember"]:
    mod.cookies().clear(one.domain, one.path, one.name)
code, answer = mod.post("admin/logout")
check("leaving the panel shuts it and leaves the member signed in to the site", (opened, code) == (200, 200) and mod.call("admin/fetch_reports")[0] == 401 and mod.call("user_me")[0] == 200, (opened, code, answer))
owner = _lib.Browser(BASE).sign_in()
opened = owner.call("admin/fetch_reports")[0]
code, answer = owner.without_token("admin/logout")
check("nobody else can sign the owner out", code == 403 and owner.call("admin/fetch_reports")[0] == 200, (code, answer))
code, answer = owner.post("admin/logout")
check("the owner's own way out shuts it", (opened, code) == (200, 200) and owner.call("admin/fetch_reports")[0] == 401, (opened, code, answer))

tabs = remembered(_lib.Browser(BASE).member("pd_plain", session="30d"))
change("DELETE FROM user_tokens WHERE type = 'remember' AND user_id = (SELECT id FROM users WHERE username = 'pd_plain') AND token_hash <> SHA2(?, 256)", tabs.split(".")[1])
seen = [_lib.Browser(BASE).call("user_me", headers={"Cookie": "thx_remember=" + tabs})[0] for _ in range(5)]
PLAIN = value("SELECT id FROM users WHERE username = 'pd_plain'")
check("five tabs with one cookie are all signed in and one new cookie is made", seen == [200] * 5 and alive(PLAIN) == 1, (seen, alive(PLAIN)))
change("UPDATE user_tokens SET used_at = NOW() - INTERVAL 2 MINUTE WHERE used_at IS NOT NULL")
check("two minutes later the old one is worth nothing", _lib.Browser(BASE).call("user_me", headers={"Cookie": "thx_remember=" + tabs})[0] == 401)

short = _lib.Browser(BASE).member("pd_plain", session="1d")
change("UPDATE user_tokens SET expires_at = NOW() + INTERVAL 4 SECOND WHERE type = 'remember' AND used_at IS NULL AND token_hash = SHA2(?, 256)", remembered(short).split(".")[1])
short.lose_session()
check("somebody who comes back in time is signed in", short.call("user_me")[0] == 200)
time.sleep(5.5)
check("… and no longer once the day is over", short.call("user_me")[0] == 401)

here, there = (_lib.Browser(BASE).member("pd_plain", session="forever") for _ in range(2))
here.page("?action=account")
code, answer = here.post("user_update", {"current_password": _lib.MEMBER_PASS, "new_password": NEW})
here.lose_session()
there.lose_session()
check("the browser that changed the password stays remembered", code == 200 and here.call("user_me")[0] == 200, (code, answer))
check("… the others do not", there.call("user_me")[0] == 401)

change("UPDATE users SET pass_hash = (SELECT pass_hash FROM (SELECT pass_hash FROM users WHERE username = 'pd_mod') x) WHERE id = ?", OWNER)
owner = _lib.Browser(BASE).member(_lib.ADMIN_USER, session="forever")
owner.page("?action=settings")
seen = [owner.post("admin/change_password", {"current_password": WRONG, "new_password": NEW})[0] for _ in range(3)]
check("the last wrong answer ends the panel's session", seen == [403, 403, 401] and owner.call("admin/fetch_reports")[0] == 401, seen)
check("… and the browser is no longer remembered", owner.call("user_me")[0] == 401)
settings(login_lockout_attempts=3)
owner = _lib.Browser(BASE)
owner.page("?action=login")
owner.member(_lib.ADMIN_USER)
owner.page("?action=settings")
code, answer = owner.post("admin/change_password", {"current_password": _lib.ADMIN_PASS, "new_password": NEW})
check("while the address is locked even the right password waits", code == 429, (code, answer))
code, answer = owner.post("user_panel_open", {"password": _lib.MEMBER_PASS})
check("… at the account's way in too", code == 429, (code, answer))
forget_failures()

settings(login_lockout_attempts=20)
owner = _lib.Browser(BASE).sign_in()
owner.page("?action=settings")
now = lambda: (value("SELECT value FROM settings WHERE `key` = 'admin_username'"), value("SELECT username FROM users WHERE id = ?", OWNER))
send = lambda **more: owner.post("admin/change_password", {"current_password": _lib.ADMIN_PASS, **more})
code, answer = send(admin_username="boss_two", new_password="short")
check("a new name with a password that is too short changes neither", code == 400 and now() == (_lib.ADMIN_USER,) * 2, (code, answer, now()))
code, answer = send(admin_username="PD_Mod")
check("the name of somebody's account is refused", code == 400 and now() == (_lib.ADMIN_USER,) * 2, (code, answer))
code, answer = send(admin_username="boss two")
check("… and one no account can have", code == 400 and now() == (_lib.ADMIN_USER,) * 2, (code, answer))
code, answer = send(admin_username="boss_two")
check("a free one is taken by the panel and by the owner's account", code == 200 and now() == ("boss_two",) * 2, (code, answer, now()))
code, answer = send(admin_username="Boss_Two")
check("changing only its letter case works too", code == 200 and now() == ("Boss_Two",) * 2, (code, answer, now()))
code, answer = owner.post("admin/user_delete", {"id": OWNER})
check("the renamed account is still protected", code == 400 and value("SELECT COUNT(*) FROM users WHERE id = ?", OWNER) == 1, (code, answer))
code, answer = send(new_password=NEW)
check("the password changes later, by itself", code == 200, (code, answer))


def lets_in(name, password):
    one = _lib.Browser(BASE)
    one.page("?action=login")
    return one.post("user_login", {"login": name, "password": password})[0] == 200


check("the old name opens nothing", not lets_in(_lib.ADMIN_USER, _lib.ADMIN_PASS) and not lets_in(_lib.ADMIN_USER, NEW))
check("the old password opens nothing", not lets_in("Boss_Two", _lib.ADMIN_PASS))
check("the new ones do", lets_in("Boss_Two", NEW))

forget_failures()
door = _lib.Browser(BASE)
door.page("?action=admin")
code, answer = door.call("admin/login", "POST", {"username": "Boss_Two", "password": NEW, "csrf_token": door.csrf})
door.page("?action=settings")
code, answer = door.post("admin/twofa", {"op": "status"})
check("before it is switched on the owner reads how many would lose the panel", (answer.get("staff_without"), answer.get("accounts_2fa")) == (1, False), (code, answer))
secret = _lib.php("$s = twofaBase32Encode(random_bytes(20)); twofaStateWrite(['enabled' => true, 'secret' => $s, 'recovery' => [], 'last_step' => 0, 'confirmed_at' => 1, 'pending' => null]); echo $s;")
mod = _lib.Browser(BASE).member("pd_mod")
said = lambda text: re.sub(r"\s+", " ", text)
check("with it on, a moderator without one signs in to the site only", mod.call("user_me")[0] == 200 and mod.call("admin/fetch_reports")[0] == 401)
page = said(mod.page("?action=admin&lang=en")[1])
check("… and the panel says why, and that accounts cannot have one here", "accounts on this site cannot turn it on" in page and 'id="panel-account-form"' not in page)
check("… as does the account page", "accounts on this site cannot turn it on" in said(mod.page("?action=account&lang=en")[1]))
settings(user_2fa_enabled=1)
check("where accounts can have one, both say where to turn it on", "action=account#acc-security" in mod.page("?action=admin&lang=en")[1]
      and "the panel will not open" in said(mod.page("?action=account&lang=en")[1]))
mine = _lib.php("$u = userFindById($db, (int)$data); $s = user2faBeginSetup($db, $cfg, $u)['secret']; user2faConfirmSetup($db, (int)$data, twofaCodeAt($s, time() - 30)); echo $s;", MOD)
mod.page("?action=admin")
code, answer = mod.post("user_panel_open", {"password": _lib.MEMBER_PASS})
check("once it is set up, the password asks for the code", code == 401 and answer.get("twofa") is True and mod.call("admin/fetch_reports")[0] == 401, (code, answer))
code, answer = mod.post("user_panel_open", {"password": _lib.MEMBER_PASS, "code": "000000"})
check("a wrong code opens nothing", code == 401 and mod.call("admin/fetch_reports")[0] == 401, (code, answer))
code, answer = mod.post("user_panel_open", {"password": _lib.MEMBER_PASS, "code": _lib.php("echo twofaCodeAt((string)$data, time());", mine)})
check("the right one opens the panel", code == 200 and mod.call("admin/fetch_reports")[0] == 200, (code, answer))
forget_failures()

guesses = [door.post("admin/twofa", {"op": "disable", "password": NEW, "code": "00000%d" % n})[0] for n in range(3)]
check("guessing the code that switches it off ends the session as well", guesses == [403, 403, 401] and door.call("admin/fetch_reports")[0] == 401, guesses)
check("… and counts at the door", len(json.load(open(os.path.join(_lib.ROOT, "config", "login_attempts.json"), encoding="utf-8")).get("127.0.0.1", [])) == 3)
os.remove(STATE)
_lib.finish()
