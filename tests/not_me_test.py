"""The mail about a changed account and its button "It was not me", and the list of devices.  python tests/run.py not_me"""
import json
import re
import urllib.parse
import urllib.request

import _lib
from _lib import change, check, mails, php, rows, settings, value

_lib.guard()
settings(users_enabled=1, user_2fa_enabled=1, api_enabled=1, auth_bridge_enabled=1, api_rate_limit_per_min=0, rate_limit_user_login=1000, users_email_change_cooldown_days=0,
         account_mail_per_hour=100, account_mail_daily_cap=0, account_alert_days=7, users_remember_idle_days=90)
BASE = _lib.site()
settings(site_url=BASE)
THIEF = "Stolen-Lamp-9x!"
MINE = "Mine-Again-9x!"

browser = lambda name, password=_lib.MEMBER_PASS, **more: _lib.Browser(BASE).member(name, **{"password": password, **more})
signed = lambda who: who.call("user_me")[0] == 200
email = lambda user: value("SELECT email FROM users WHERE id = ?", user)
buttons = lambda to: [m for m in mails(to) if "action=notme" in m["link"]]


def can_sign_in(name, password):
    who = _lib.Browser(BASE)
    who.page("?action=login")
    return who.post("user_login", {"login": name, "password": password})[0] == 200


def look(link):
    return _lib.Browser(BASE).page(link[len(BASE):] + "&lang=en")[1]


def press(link, token=None):
    """Opens the link and presses the button on the page; that browser and what it shows."""
    who = _lib.Browser(BASE)
    who.page(link[len(BASE):] + "&lang=en")
    body = urllib.parse.urlencode({"csrf_token": who.csrf if token is None else token}).encode()
    with who.opener.open(link + "&lang=en", data=body, timeout=60) as answer:
        return who, answer.read().decode("utf-8", "replace")


def set_password(who, page, password):
    token = re.search(r'id="resetc-token" value="([a-f0-9]{64})"', page)
    return who.post("user_reset_confirm", {"token": token.group(1), "password": password})[0] if token else page[-400:]


ann = _lib.account("nm_ann")
thief, own = browser("nm_ann"), browser("nm_ann")
code, answer = thief.post("user_update", {"current_password": _lib.MEMBER_PASS, "new_password": THIEF})
told = mails("nm_ann@example.org")
check("a new password is told by mail, with a button", code == 200 and len(told) == 1 and "action=notme" in told[0]["link"] and "Your password was changed" in told[0]["text"], (code, answer, told))
check("… saying when, from where, and for how long the button works", re.search(r"When: \d{4}-\d\d-\d\d \d\d:\d\d \S+\. From: .*127\.0\.0\.1", told[0]["text"]) and "7 days" in told[0]["text"], told[0]["text"])
page = look(told[0]["link"])
check("a scanner that opens the link changes nothing", "nm_ann" in page and signed(thief) and can_sign_in("nm_ann", THIEF), page[-400:])
press(told[0]["link"], "wrong")
check("the button needs the page's own token", signed(thief) and can_sign_in("nm_ann", THIEF))
who, page = press(told[0]["link"])
check("pressed, it signs everybody out and the password is gone", not signed(thief) and not signed(own) and not can_sign_in("nm_ann", THIEF) and not can_sign_in("nm_ann", _lib.MEMBER_PASS))
check("… and the same page sets a new one", set_password(who, page, MINE) == 200 and can_sign_in("nm_ann", MINE), page[-400:])
again = press(told[0]["link"])[1]
check("a second press does nothing more", "pressed already" in again and can_sign_in("nm_ann", MINE), again[-400:])
check("the log and the account say it", value("SELECT COUNT(*) FROM audit_log WHERE action = 'user.not_me' AND target_id = 'nm_ann'") == 1
      and value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title = 'The account was taken back'", ann) == 1)

ben = _lib.account("nm_ben")
thief = browser("nm_ben")
thief.post("user_update", {"current_password": _lib.MEMBER_PASS, "email": "thief@example.org"})
step = lambda link: urllib.request.urlopen(urllib.request.Request(link), timeout=60).read()


def confirm(link):
    who = _lib.Browser(BASE)
    who.page(link[len(BASE):])
    who.opener.open(link, data=urllib.parse.urlencode({"csrf_token": who.csrf}).encode(), timeout=60).read()


confirm(mails("nm_ben@example.org")[-1]["link"])
confirm(mails("thief@example.org")[-1]["link"])
mine = buttons("nm_ben@example.org")
check("whoever loses the address is told at that address, with the new one and a button", email(ben) == "thief@example.org" and len(mine) == 1 and "thief@example.org" in mine[0]["text"], mine)
thief.post("user_update", {"current_password": _lib.MEMBER_PASS, "new_password": THIEF})
theirs = buttons("thief@example.org")
who, page = press(theirs[0]["link"])
check("the button in a later mail cannot take the earlier one away", set_password(who, page, THIEF) == 200 and "Take my account back" in look(mine[0]["link"]), page[-300:])
latest = buttons("thief@example.org")[-1]
squat = _lib.account("nm_squat")
change("UPDATE users SET email = 'nm_ben@example.org', email_verified = 0 WHERE id = ?", squat)
check("the page says which address returns", "nm_ben@example.org" in look(mine[0]["link"]))
who, page = press(mine[0]["link"])
check("the address is back, also from an account that has only typed it", email(ben) == "nm_ben@example.org" and value("SELECT email_verified FROM users WHERE id = ?", ben) == 1
      and email(squat) is None and set_password(who, page, MINE) == 200 and can_sign_in("nm_ben", MINE), (email(ben), email(squat), page[-300:]))
check("… and the stranger's buttons are dead", latest["link"] != theirs[0]["link"] and "no longer works" in look(latest["link"]) and "no longer works" in press(latest["link"])[1])

cid = _lib.account("nm_cid")
settings_row = lambda user: rows("SELECT email, email_verified FROM users WHERE id = ?", user)[0]
php("userAlert($db, $cfg, userFindById($db, (int)$data), 'email', ['email' => 'x@example.org']);", cid)
change("UPDATE users SET email = 'x@example.org' WHERE id = ?", cid)
change("UPDATE users SET email = 'nm_cid@example.org', email_verified = 1 WHERE id = ?", squat)
who, page = press(buttons("nm_cid@example.org")[0]["link"])
check("an address another account has confirmed stays there, and the page says so", settings_row(cid) == {"email": None, "email_verified": 0} and email(squat) == "nm_cid@example.org"
      and "belongs to another account" in page and set_password(who, page, MINE) == 200, (settings_row(cid), page[-400:]))

arm = lambda user: php("$s = user2faBeginSetup($db, $cfg, userFindById($db, (int)$data)); echo $s['secret'];", user)
has_factor = lambda user: value("SELECT COUNT(*) FROM user_twofa WHERE user_id = ? AND enabled = 1", user) == 1
dora = _lib.account("nm_dora")
thief = browser("nm_dora")
code, answer = thief.post("user_2fa", {"op": "begin", "current_password": _lib.MEMBER_PASS})
code, answer = thief.post("user_2fa", {"op": "confirm", "code": php("echo twofaCodeAt($data, time());", answer["secret"])})
sent = buttons("nm_dora@example.org")
check("a second factor switched on is told as well", code == 200 and has_factor(dora) and len(sent) == 1 and "turned on" in sent[0]["text"], (code, answer, sent))
who, page = press(sent[0]["link"])
check("… and the button takes it off: the owner could never sign in with it", not has_factor(dora) and set_password(who, page, MINE) == 200 and can_sign_in("nm_dora", MINE), page[-300:])

owner = _lib.Browser(BASE).sign_in()
code, made = owner.post("admin/api_client_create", {"label": "Forum", "scope": "users", "confirm_password": _lib.ADMIN_PASS})
def forum(endpoint, body):
    request = urllib.request.Request(BASE + "api.php?endpoint=v1/" + endpoint, data=json.dumps(body).encode(), headers={"Content-Type": "application/json", "Authorization": "Bearer " + made["bearer"]})
    return json.loads(urllib.request.urlopen(request, timeout=60).read().decode())


eva = _lib.account("nm_eva")
arm(eva)
change("UPDATE user_twofa SET enabled = 1, confirmed_at = NOW() - INTERVAL 30 DAY WHERE user_id = ?", eva)
change("INSERT INTO user_identities (user_id, client_id, provider, external_id, created_at) VALUES (?, 999, 'Old forum', '5', NOW() - INTERVAL 30 DAY)", eva)
forum("auth/merge", {"external_id": "66", "login": "nm_eva"})
sent = buttons("nm_eva@example.org")
links = lambda: [r["provider"] for r in rows("SELECT provider FROM user_identities WHERE user_id = ?", eva)]
check("a forum that can sign you in is told, without the address of its server", len(sent) == 1 and "Forum can now sign you in" in sent[0]["text"] and "From:" not in sent[0]["text"], sent)
page = look(sent[0]["link"])
press(sent[0]["link"])
check("the button cuts that link; an old link and an old second factor stay", links() == ["Old forum"] and has_factor(eva) and "Old forum" not in page and "unlink the account from" in page, (links(), page[-600:]))

fay = _lib.account("nm_fay", email_verified=0)
browser("nm_fay").post("user_update", {"current_password": _lib.MEMBER_PASS, "new_password": MINE})
check("an address nobody has confirmed hears nothing", mails("nm_fay@example.org") == [])
gus = _lib.account("nm_gus")
owner.post("admin/user_update", {"id": gus, "password": THIEF, "confirm_password": _lib.ADMIN_PASS})
sent = mails("nm_gus@example.org")
check("a password set by the staff is told without a button", len(sent) == 1 and "action=notme" not in sent[0]["text"] and "site administrator" in sent[0]["text"], sent)
owner.post("admin/user_update", {"id": gus, "email": "gus.new@example.org", "confirm_password": _lib.ADMIN_PASS})
sent = mails("nm_gus@example.org")
check("… and so is an address", len(sent) == 2 and "gus.new@example.org" in sent[1]["text"] and "action=notme" not in sent[1]["text"], sent)

hal = _lib.account("nm_hal")
for n in range(8):
    php("userAlert($db, $cfg, userFindById($db, (int)$data), 'password');", hal)
sent = buttons("nm_hal@example.org")
check("somebody who changes things over and over does not flood the mailbox", len(sent) == 6, len(sent))
change("UPDATE users SET status = 'banned' WHERE id = ?", hal)
owner.post("admin/user_update", {"id": hal, "status": "banned"})
check("… and a ban leaves the buttons in it working", "Take my account back" in look(sent[0]["link"]))
change("UPDATE user_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE user_id = ? AND type = 'notme'", hal)
check("after its days a button does nothing", "no longer works" in press(sent[0]["link"])[1] and can_sign_in("nm_hal", _lib.MEMBER_PASS) is False and value("SELECT pass_set FROM users WHERE id = ?", hal) == 1)

settings(account_alert_days=0)
ida = _lib.account("nm_ida")
php("foreach (['password', 'twofa_on', 'email_removed'] as $k) userAlert($db, $cfg, userFindById($db, (int)$data), $k);", ida)
sent = mails("nm_ida@example.org")
check("switched off: only the lost address is told, without a button", len(sent) == 1 and "email address was removed" in sent[0]["text"] and "notme" not in sent[0]["text"] and "answer this message" in sent[0]["text"], sent)
settings(account_alert_days=7)

jan = _lib.account("nm_jan")
here, phone, work, hour = browser("nm_jan"), browser("nm_jan"), browser("nm_jan"), browser("nm_jan", session="1h")
listed = lambda who: who.call("user_sessions")[1]["sessions"]
devices = [r["id"] for r in rows("SELECT id FROM user_tokens WHERE user_id = ? AND type = 'remember' ORDER BY id", jan)]
check("every remembered browser is on the list, once", sorted(s["id"] for s in listed(here)) == devices and len(devices) == 3 and [s["id"] for s in listed(here) if s["current"]] == devices[:1], (listed(here), devices))
out = lambda who, ident, password=_lib.MEMBER_PASS: who.post("user_sessions", {"op": "one", "id": ident, "current_password": password})
check("signing one out asks for the password", out(here, devices[1], "wrong")[0] == 403 and signed(phone))
stranger = browser("nm_ann", MINE)
check("nobody signs out a device of somebody else", out(stranger, devices[1], MINE)[0] == 404 and signed(phone))
code, answer = out(here, devices[1])
check("the one chosen is out at once; the others stay", code == 200 and not signed(phone) and signed(work) and signed(hour) and signed(here), (code, answer))
check("… and it does not come back with its cookie", not signed(phone.lose_session()) and len(listed(here)) == 2)
check("a device that came back under a new number is still the same device", signed(work.lose_session()) and out(here, devices[2])[0] == 200 and not signed(work) and not signed(work.lose_session()))
check("signed out twice: it says it is gone", out(here, devices[2])[1].get("code") == "gone")

change("UPDATE user_tokens SET created_at = NOW() - INTERVAL 3 DAY WHERE user_id = ? AND type = 'remember'", jan)
check("a session in use says when it was last here", signed(here) and value("SELECT MAX(seen_at) > NOW() - INTERVAL 1 MINUTE FROM user_tokens WHERE user_id = ? AND type = 'remember'", jan) == 1)
for cookie in list(here.cookies()):
    if cookie.name != "PHPSESSID" and "lang" not in cookie.name:
        here.cookies().clear(cookie.domain, cookie.path, cookie.name)
here.page("?action=account")
check("whoever has lost the cookie signs the others out and stays", here.post("user_sessions", {"op": "others", "current_password": _lib.MEMBER_PASS})[0] == 200 and signed(here) and not signed(hour))

kim = _lib.account("nm_kim")
idle = browser("nm_kim")
old = lambda days: change("UPDATE user_tokens SET created_at = NOW() - INTERVAL ? DAY, seen_at = NULL WHERE user_id = ? AND type = 'remember' AND used_at IS NULL", days, kim)
old(80)
check("a browser unused for eighty days still comes back", signed(idle.lose_session()))
old(91)
check("… for ninety it signs in again", not signed(idle.lose_session()))
settings(users_remember_idle_days=0)
check("… unless the site never lets one go", signed(idle.lose_session()))
settings(users_remember_idle_days=90)
old(91)
php("@unlink('config/users_state.json'); usersTick($db, $cfg);")
check("the clean-up takes it off the list", value("SELECT COUNT(*) FROM user_tokens WHERE user_id = ? AND type = 'remember' AND used_at IS NULL", kim) == 0)
_lib.finish()
