"""Coming in from a partner's site: whose account it opens, what it tells, and how it ends.  python tests/run.py bridge"""
import html
import json
import re
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

import _lib
from _lib import change, check, mails, rows, settings, value

_lib.guard()
settings(users_enabled=1, api_enabled=1, auth_bridge_enabled=1, auth_bridge_create=1, auth_bridge_logout=1, auth_bridge_merge="none", api_rate_limit_per_min=0, api_ban_exempt_ips="",
         users_require_email_verify=1, rate_limit_user_login=1000, account_mail_per_hour=100, user_2fa_enabled=1, auth_bridge_ttl=600, profiles_enabled=1)
BASE = _lib.site()
settings(site_url=BASE)
owner = _lib.Browser(BASE).sign_in()
code, answer = owner.post("admin/api_client_create", {"label": "Forum", "scope": "users", "confirm_password": _lib.ADMIN_PASS})
BEARER = answer["bearer"]


def call(endpoint, **body):
    request = urllib.request.Request(BASE + "api.php?endpoint=v1/" + endpoint, data=json.dumps(body).encode(), method="POST",
                                     headers={"Content-Type": "application/json", "Authorization": "Bearer " + BEARER})
    try:
        with urllib.request.urlopen(request, timeout=60) as answer:
            return answer.status, json.loads(answer.read().decode())
    except urllib.error.HTTPError as refused:
        return refused.code, json.loads(refused.read().decode() or "{}")


def ticket(person, **more):
    code, answer = call("auth/login", external_id=person, username=person, **more)
    return answer["handoff"]["token"] if code == 200 else (code, answer)


def come(browser, person, **more):
    browser.page("?action=bridge&token=" + ticket(person, **more))
    return browser


who = lambda browser: (browser.call("user_me")[1].get("user") or {}).get("username")
of = lambda name, column: value("SELECT `%s` FROM users WHERE username = ?" % column, name)
told = lambda name, title: value("SELECT COUNT(*) FROM user_notifications n JOIN users u ON u.id = n.user_id WHERE u.username = ? AND n.title LIKE ?", name, "%" + title + "%")

new = come(_lib.Browser(BASE), "bf_ala", email="bf_ala@example.org")
check("somebody new comes in", who(new) == "bf_ala" and of("bf_ala", "pass_set") == 0)
check("… and this site mails them the link that confirms their address", len([one for one in mails("bf_ala@example.org") if "action=verify&token=" in one["text"]]) == 1)
code, page = new.page("?action=account")
check("the account page says there is no password yet, and offers a link", 'data-password-send' in page and 'id="acc-cur-pass"' in page)
for endpoint, body in (("user_update", {"new_password": "New-Pass-1x", "current_password": "x"}), ("user_2fa", {"op": "begin", "current_password": "x"}), ("user_sessions", {"op": "others", "current_password": "x"})):
    code, answer = new.post(endpoint, body)
    check("%s says so too, not that the password is wrong" % endpoint, code == 409 and answer.get("code") == "no_password", (code, answer))
code, answer = new.post("user_update", {"set_password": 1})
link = re.search(r"action=reset&token=([0-9a-f]{64})", "".join(one["text"] for one in mails("bf_ala@example.org")))
check("the link goes to the account's address", code == 200 and answer.get("sent") is True and link is not None, (code, answer))
code, answer = new.post("user_reset_confirm", {"token": link[1], "password": "New-Pass-1x"})
check("… and sets a password", code == 200 and of("bf_ala", "pass_set") == 1, (code, answer))
again = _lib.Browser(BASE)
again.page("?action=login")
code, answer = again.post("user_login", {"login": "bf_ala", "password": "New-Pass-1x"})
check("from now on it opens the account here too", code == 200 and answer.get("success"), (code, answer))
code, answer = again.post("user_update", {"set_password": 1})
check("an account that has a password asks for it as ever", code == 400 and again.post("user_update", {"new_password": "Other-Pass-1x", "current_password": "no"})[0] == 403, (code, answer))

bare = come(_lib.Browser(BASE), "bf_bez")
code, answer = bare.post("user_update", {"set_password": 1})
check("without an address there is nowhere to send a link", code == 400, (code, answer))
check("… so for a while the first address can be given without a password", 'id="account-form" class="user-form" novalidate>' in bare.page("?action=account")[1])
code, answer = bare.post("user_update", {"email": "bf_bez@example.org", "new_password": "Sneaked-In-1x"})
check("… but no password with it", code == 409 and of("bf_bez", "email") is None and of("bf_bez", "pass_set") == 0, (code, answer))
code, answer = bare.post("user_update", {"email": "bf_bez@example.org"})
check("… and it gets its link at once", code == 200 and of("bf_bez", "email") == "bf_bez@example.org" and of("bf_bez", "email_verified") == 0 and len(mails("bf_bez@example.org")) == 1, (code, answer))
bare.session(lambda text: re.sub(r"bridge_login_at\|i:(\d+)", lambda m: "bridge_login_at|i:%d" % (int(m[1]) - 700), text))
code, answer = bare.post("user_update", {"email": "else@example.org"})
check("ten minutes later it cannot", code == 409 and of("bf_bez", "email") == "bf_bez@example.org", (code, answer))
come(bare, "bf_bez")
change("UPDATE users SET email_verified = 1 WHERE username = 'bf_bez'")
code, answer = bare.post("user_update", {"email": "else@example.org"})
check("nor can a confirmed address be changed that way", code == 409 and of("bf_bez", "email") == "bf_bez@example.org", (code, answer))

home, phone = come(_lib.Browser(BASE), "bf_ala"), None
change("UPDATE user_identities SET logout_at = NULL, left_at = NULL")
code, answer = call("auth/logout", external_id="bf_ala")
check("the forum says that they signed out there", code == 200 and answer.get("ended") is True, (code, answer))
phone = come(_lib.Browser(BASE), "bf_ala")
check("the browser they left is signed out, though they came back from another", who(home) is None and who(phone) == "bf_ala", (who(home), who(phone)))
check("… and the forum is told that they are in again", call("auth/status", external_id="bf_ala")[1].get("logged_out_at") is None or value("SELECT logout_at = last_login_at FROM user_identities WHERE external_id = 'bf_ala'") == 1)
tablet = come(_lib.Browser(BASE), "bf_ala")
change("UPDATE user_identities SET last_login_at = last_login_at - INTERVAL 1 MINUTE, logout_at = logout_at - INTERVAL 2 MINUTE")
phone.post("user_logout")
check("signing out here ends this browser only", who(phone) is None and who(tablet) == "bf_ala", (who(phone), who(tablet)))
check("… and the forum can learn of it", bool(call("auth/status", external_id="bf_ala")[1].get("logged_out_at")))
settings(auth_bridge_logout=0)
change("UPDATE user_identities SET logout_at = NULL, left_at = NULL")
code, answer = call("auth/logout", external_id="bf_ala")
check("with two-way sign-out off the forum ends nothing", code == 200 and answer.get("found") is True and answer.get("ended") is False and who(tablet) == "bf_ala", (code, answer))
settings(auth_bridge_logout=1)
here = come(_lib.Browser(BASE), "bf_ala")
_lib.account("bf_basia")
here.member("bf_basia", session="1h")
change("UPDATE user_identities SET logout_at = NOW() + INTERVAL 1 MINUTE")
check("somebody who then signs in there with a password is not the forum's to sign out", who(here) == "bf_basia")
change("UPDATE user_identities SET logout_at = NULL")

basia = _lib.Browser(BASE).member("bf_basia", session="30d")
given = ticket("bf_ala")
code, page = basia.page("?action=bridge&token=" + given + "&next=" + urllib.parse.quote("/?action=info", safe=""))
check("a ticket of another account asks first, by both names", code == 200 and who(basia) == "bf_basia" and "bf_basia" in page and "bf_ala" in page and page.count('method="post"') == 1, (code, who(basia)))
form = lambda browser, token, csrf: browser.send(urllib.request.Request(BASE + "?action=bridge&token=" + token, data=urllib.parse.urlencode({"csrf_token": csrf}).encode()))
form(basia, given, "0" * 64)
check("… and a form of another site does not answer for them", who(basia) == "bf_basia")
form(basia, given, basia.csrf)
check("… they say yes, and are the other one", who(basia) == "bf_ala")
check("… with nothing left that would make them the first one again", basia.lose_session().call("user_me")[0] == 401)
same = _lib.Browser(BASE).member("bf_basia")
call("auth/merge", external_id="basia", login="bf_basia")
same.page("?action=bridge&token=" + ticket("basia"))
check("one's own account is not asked about", who(same) == "bf_basia")
code, page = same.page("?action=bridge&token=" + "ab" * 32)
check("an invented ticket changes nothing", who(same) == "bf_basia")

zosia = _lib.account("bf_zosia")
code, answer = call("auth/merge", external_id="z1", login="bf_zosia")
check("linking an account tells its holder, on the site and by mail", code == 200 and told("bf_zosia", "Forum") == 1 and len(mails("bf_zosia@example.org")) == 1, (code, answer))
call("auth/merge", external_id="z1", login="bf_zosia")
check("… once", told("bf_zosia", "Forum") == 1 and len(mails("bf_zosia@example.org")) == 1)
helper = _lib.account("bf_helper", ["panel.access", "panel.reports.view"])
for name in ("bf_helper", _lib.ADMIN_USER):
    code, answer = call("auth/merge", external_id="p1", login=name)
    check("whoever works in the panel is linked to nobody (%s)" % name, code == 403 and answer.get("error") == "account_opens_panel" and value("SELECT COUNT(*) FROM user_identities WHERE external_id = 'p1'") == 0, (code, answer))
settings(auth_bridge_merge="email_verified")
code, answer = call("auth/login", external_id="p2", username="x", email="bf_helper@example.org")
check("… nor by their address", code == 403 and answer.get("error") == "account_opens_panel", (code, answer))
settings(auth_bridge_merge="none")
visitor = come(_lib.Browser(BASE), "z1")
number = value("SELECT id FROM user_identities WHERE external_id = 'z1'")
check("somebody else's link cannot be cut", basia.member("bf_basia").post("user_update", {"unlink": number})[0] == 404 and value("SELECT COUNT(*) FROM user_identities WHERE id = ?", number) == 1)
waiting = ticket("z1")
code, answer = visitor.post("user_update", {"unlink": number})
check("one's own can, and one stays signed in", code == 200 and who(visitor) == "bf_zosia" and told("bf_zosia", "Forum") == 2, (code, answer))
check("… with no ticket left that would still open it", who(come(_lib.Browser(BASE), "nobody_else")) is not None and value("SELECT COUNT(*) FROM auth_handoffs WHERE user_id = ? AND used_at IS NULL", zosia) == 0)
code, answer = bare.post("user_update", {"unlink": value("SELECT id FROM user_identities WHERE external_id = 'bf_bez'")})
check("an account without a password keeps the only way into it", code == 409, (code, answer))

RESOLVE = """foreach (['api_auth', 'audit', 'moderation', 'authbridge'] as $f) require_once 'includes/' . $f . '.php';
    while (microtime(true) < $data['at']) usleep(1000);
    $r = authBridgeResolve($db, getSettings($db, true), $db->query("SELECT * FROM api_clients WHERE label = 'Forum'")->fetch(PDO::FETCH_ASSOC), $data['who']);
    echo json_encode([$r['error'] ?? '', (int)($r['user']['id'] ?? 0), $r['created'] ?? null]);"""


def at_once(*people):
    out, start = [None] * len(people), time.time() + 3
    clicks = [threading.Thread(target=lambda n=n, one=one: out.__setitem__(n, json.loads(_lib.php(RESOLVE, {"at": start, "who": one})))) for n, one in enumerate(people)]
    [one.start() for one in clicks]
    [one.join() for one in clicks]
    return out


same = at_once(*[{"external_id": "twice", "name": "bf_twice"}] * 6)
check("six requests at once make one account", all(one[0] == "" for one in same) and len({one[1] for one in same}) == 1 and value("SELECT COUNT(*) FROM users WHERE username LIKE 'bf_twice%'") == 1 and [one[2] for one in same].count(True) == 1, same)
namesakes = at_once(*[{"external_id": "name%d" % n, "name": "bf_imie"} for n in range(3)])
check("three people of one name at once get an account each", all(one[0] == "" for one in namesakes) and len({one[1] for one in namesakes}) == 3, namesakes)

change("UPDATE users SET status = 'banned', banned_until = NOW() - INTERVAL 1 MINUTE WHERE username = 'bf_zosia'")
call("auth/merge", external_id="z2", login="bf_zosia")
check("it holds nobody back at the forum's door either", isinstance(ticket("z2"), str) and who(come(_lib.Browser(BASE), "z2")) == "bf_zosia")
before = len(mails("bf_zosia@example.org"))
_lib.php("userResetSend($db, getSettings($db, true), userFindById($db, (int)$data));", zosia)
check("… nor when they ask for a new password", len(mails("bf_zosia@example.org")) == before + 1)
seen = lambda: json.loads(_lib.php("echo json_encode([(bool)$db->query('SELECT ' . userActiveSql('u') . ' FROM users u WHERE id = ' . (int)$data)->fetchColumn(), userIsActive(userFindById($db, (int)$data))]);", zosia))
check("a list and a page agree about it", seen() == [True, True])
for until in ("NULL", "NOW() + INTERVAL 1 DAY"):
    change("UPDATE users SET banned_until = %s WHERE username = 'bf_zosia'" % until)
    check("a block that holds, holds (%s)" % until, ticket("z2")[0] == 403 and seen() == [False, False])

strip = lambda browser: (re.search(r'<div class="alert alert-warn show verify-nudge".*?</div>', browser.page("?action=info")[1], re.S) or [""])[0]
ela = come(_lib.Browser(BASE), "bf_ela", email="bf_ela@example.org")
sent = strip(ela)
change("DELETE FROM user_tokens WHERE type = 'verify'")
check("the strip speaks of a mail only when one was sent", "data-verify-send" in sent and "data-verify-send" in strip(ela) and sent != strip(ela))
_lib.refuse_mail(True)
ela.post("user_verify_send")
_lib.refuse_mail(False)
check("… and not of one that did not go out", strip(ela) != sent and value("SELECT COUNT(*) FROM user_tokens WHERE type = 'verify'") == 0)

_lib.finish()
