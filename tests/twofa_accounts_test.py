"""The second factor of an account and of the panel: recovery codes, guessing, and nothing that takes it off by accident.  python tests/run.py twofa_accounts"""
import json
import os
import re
import subprocess

import _lib
from _lib import change, check, mails, settings, value

_lib.guard()
settings(users_enabled=1, user_2fa_enabled=1, rate_limit_user_login=1000, trusted_proxy_ips="127.0.0.1", client_ip_header="X-Forwarded-For",
         twofa_code_tries=10, login_lockout_attempts=5)
BASE = _lib.site()
settings(site_url=BASE)
STATE = os.path.join(_lib.ROOT, "config", "admin_2fa.json")
OWNER = value("SELECT id FROM users WHERE username = ?", _lib.ADMIN_USER)
change("UPDATE users SET email = 'owner@example.org', email_verified = 1 WHERE id = ?", OWNER)


def arm(user):
    """A second factor that is on: its secret and its recovery codes."""
    return json.loads(_lib.php("$s = user2faBeginSetup($db, $cfg, userFindById($db, (int)$data)); $c = user2faConfirmSetup($db, (int)$data, twofaCodeAt($s['secret'], time()));"
                               " $db->prepare('UPDATE user_twofa SET last_step = NULL WHERE user_id = ?')->execute([(int)$data]);"
                               " echo json_encode([$s['secret'], $c['recovery']]);", user))


def code(secret, good=True):
    """The code of this moment, or six digits that fit no moment near it."""
    near = json.loads(_lib.php("$o = []; for ($i = -4; $i <= 4; $i++) $o[] = twofaCodeAt($data, time() + 30 * $i); echo json_encode($o);", secret))
    return near[4] if good else next(d * 6 for d in "0123456789" if d * 6 not in near)


def sign_in(name, given="", address="198.51.100.1"):
    browser = _lib.Browser(BASE)
    browser.page("?action=login")
    return browser.post("user_login", {"login": name, "password": _lib.MEMBER_PASS, "code": given}, **{"X-Forwarded-For": address})


def forget_limits():
    folder = os.path.join(_lib.ROOT, "config", "ratelimit")
    for name in os.listdir(folder) if os.path.isdir(folder) else []:
        os.remove(os.path.join(folder, name))


told = lambda user, words: value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?", user, "%" + words + "%")
on = lambda user: value("SELECT COUNT(*) FROM user_twofa WHERE user_id = ? AND enabled = 1", user) == 1

ann = _lib.account("tw_ann")
secret, spare = arm(ann)
for address, field in (("?action=login", "login-code"), ("?action=admin", "al-code")):
    tag = re.search(r'<input[^>]*id="%s"[^>]*>' % field, _lib.Browser(BASE).page(address)[1]).group(0)
    check("a recovery code fits in the field %s, and a phone offers letters for it" % field,
          int(re.search(r'maxlength="(\d+)"', tag).group(1)) >= len(spare[0]) and 'inputmode="numeric"' not in tag, tag)
status, answer = sign_in("tw_ann")
check("the password alone is not enough", status == 401 and answer.get("error") == "twofa_required", (status, answer))
status, answer = sign_in("tw_ann", spare[0])
check("a recovery code gets in, and says how many are left", status == 200 and answer.get("recovery_left") == 9, (status, answer))
status, answer = sign_in("tw_ann", spare[1].replace("-", "").lower())
check("… typed without the dash too", status == 200 and answer.get("recovery_left") == 8, (status, answer))
check("… and none works twice", sign_in("tw_ann", spare[0])[0] == 401)

me = _lib.Browser(BASE)
me.page("?action=login")
me.post("user_login", {"login": "tw_ann", "password": _lib.MEMBER_PASS, "code": spare[2]})
me.page("?action=account")
status, answer = me.post("user_2fa", {"op": "begin", "current_password": _lib.MEMBER_PASS})
check("a setup does not start over one that is on", status == 409 and answer.get("error") == "already_on" and on(ann), (status, list(answer)))
status, answer = sign_in("tw_ann", code(secret))
check("… and the phone still gives good codes", status == 200, (status, answer))
status, answer = me.post("user_2fa", {"op": "disable", "current_password": "not-it"})
check("a wrong password is told apart from every other refusal", status == 403 and answer.get("code") == "wrong_password", (status, answer))
for codes, warned, words in (([], True, "no recovery codes left"), (["a"], True, "left: 1"), (["a"] * 10, False, "left: 10")):
    change("UPDATE user_twofa SET recovery = ? WHERE user_id = ?", json.dumps(codes), ann)
    page = me.page("?action=account&lang=en")[1]
    block = re.search(r'<p class="([^"]*)" id="acc-2fa-left"([^>]*)>(.*?)</p>', page, re.S)
    check("with %d codes left the page offers new ones%s" % (len(codes), " and warns" if warned else ""),
          block and "hidden" not in block.group(2) and "acc-2fa-newcodes" in block.group(3) and words in block.group(3)
          and ("acc-perm-warn" in block.group(1)) == warned, block and block.group(0))

bob = _lib.account("tw_bob")
secret, spare = arm(bob)
wrong = code(secret, good=False)
answers = [sign_in("tw_bob", wrong, "198.51.100.%d" % (10 + n))[0] for n in range(12)]
check("after ten wrong codes nobody guesses on, whatever the address", answers == [401] * 10 + [429] * 2, answers)
status, answer = sign_in("tw_bob", code(secret), "198.51.100.90")
check("… not even with the right one", status == 429 and answer.get("error") == "twofa_locked", (status, answer))
check("the owner of the account is told once, there and by mail", told(bob, "knows your password") == 1 and len(mails("tw_bob@example.org")) == 1)
check("… and it is in the log", value("SELECT COUNT(*) FROM audit_log WHERE action = 'login.2fa_fail' AND target_id = 'tw_bob'") == 1)
status, answer = sign_in("tw_bob", spare[0], "198.51.100.91")
check("a recovery code gets in all the same", status == 200, (status, answer))
status, answer = sign_in("tw_ann", code(json.loads(_lib.php("echo json_encode(user2faRow($db, (int)$data)['secret']);", ann)), good=False), "198.51.100.12")
check("another account is not held back", status == 401, (status, answer))
forget_limits()
change("UPDATE user_twofa SET last_step = NULL WHERE user_id = ?", bob)
status, answer = sign_in("tw_bob", code(secret))
check("a quarter of an hour later the phone's codes work again", status == 200, (status, answer))

mod = _lib.account("tw_mod", ["panel.access", "panel.users.view"])
settings(user_2fa_required="off")
door = _lib.Browser(BASE).member("tw_mod")
door.session(lambda text: re.sub(r"loggedin\|b:1;", "loggedin|b:0;", text))
secret, spare = arm(mod)
wrong = code(secret, good=False)
door.page("?action=admin")
opened = lambda given, n: door.post("user_panel_open", {"password": _lib.MEMBER_PASS, "code": given}, **{"X-Forwarded-For": "203.0.113.%d" % n})
answers = [opened(wrong, n)[0] for n in range(5)] + [sign_in("tw_mod", wrong, "203.0.113.%d" % (50 + n))[0] for n in range(5)] + [opened(wrong, 90)[0]]
check("the two doors of one account have one count", answers == [401] * 10 + [429], answers)

state = json.loads(_lib.php("$b = twofaBeginSetup($cfg); $c = twofaConfirmSetup(twofaCodeAt($b['secret'], time())); echo json_encode([$b['secret'], $b['recovery'], $c]);"))
check("the panel has a second factor", state[2].get("ok") is True, state[2])
secret, spare, wrong = state[0], state[1], code(state[0], good=False)
panel = _lib.Browser(BASE)
panel.page("?action=admin")


def panel_try(given, n):
    where = {"X-Forwarded-For": "192.0.2.%d" % n}
    panel.post("admin/login", {"username": _lib.ADMIN_USER, "password": _lib.ADMIN_PASS}, **where)
    return panel.post("admin/login_2fa", {"code": given}, **where)


answers = [panel_try(wrong, n)[0] for n in range(12)]
check("the panel's codes are counted the same way", answers == [401] * 10 + [429] * 2, answers)
check("its owner is told once", told(OWNER, "password of the panel") == 1 and len([m for m in mails("owner@example.org") if "panel" in m["subject"]]) == 1)
status, answer = panel_try(spare[0], 100)
check("… and gets in with a recovery code", status == 200 and answer.get("used_recovery") is True, (status, answer))

run = lambda op: subprocess.run([_lib.PHP, os.path.join(_lib.ROOT, "tools", "twofa_cli.php"), op], capture_output=True, text=True, timeout=60)
out = run("off")
check("the rescue command turns it off and the panel agrees", out.returncode == 0 and " is off" in out.stdout and json.load(open(STATE, encoding="utf-8"))["enabled"] is False, (out.stdout, out.stderr))
panel = _lib.Browser(BASE)
panel.page("?action=admin")
status, answer = panel.post("admin/login", {"username": _lib.ADMIN_USER, "password": _lib.ADMIN_PASS})
check("… and the password alone opens it", status == 200 and answer.get("success") is True, (status, answer))

secret, spare = arm(ann) if not on(ann) else (_lib.php("echo user2faRow($db, (int)$data)['secret'];", ann), None)
settings(user_2fa_enabled=0)
page = me.page("?action=account&lang=en")[1]
check("whoever has one still sees it", 'id="acc-2fa"' in page and "no longer offers it" in page)
status, answer = me.post("user_2fa", {"op": "disable", "current_password": _lib.MEMBER_PASS})
check("… and can turn it off", status == 200 and not on(ann), (status, answer))
status, answer = me.post("user_2fa", {"op": "begin", "current_password": _lib.MEMBER_PASS})
check("… but not on again", status == 404 and answer.get("error") == "twofa_disabled", (status, answer))
check("… and the page has nothing to show", 'id="acc-2fa"' not in me.page("?action=account")[1])

owner = _lib.Browser(BASE).sign_in()
row = lambda: next(u for u in owner.call("admin/fetch_users&id=%d" % bob)[1]["rows"])
check("the owner sees who has one", row()["twofa"] is True)
status, answer = owner.post("admin/user_twofa_off", {"id": bob})
check("taking it off asks for the panel's password", status == 403 and on(bob), (status, answer))
status, answer = owner.post("admin/user_twofa_off", {"id": bob, "confirm_password": _lib.ADMIN_PASS})
check("… and with it it is gone, the member told and the log written", status == 200 and not on(bob) and told(bob, "turned off") == 1
      and value("SELECT COUNT(*) FROM audit_log WHERE action = 'user.twofa_off'") >= 1 and row()["twofa"] is False, (status, answer))
status, answer = owner.post("admin/user_twofa_off", {"id": bob, "confirm_password": _lib.ADMIN_PASS})
check("an account without one says so", status == 409, (status, answer))
helper = _lib.account("tw_helper", ["panel.access", "panel.users.view", "panel.users.edit"])
status, answer = _lib.Browser(BASE).member("tw_helper").post("admin/user_twofa_off", {"id": mod, "confirm_password": _lib.ADMIN_PASS})
check("a helper cannot", status == 403 and on(mod), (status, answer))
_lib.finish()
