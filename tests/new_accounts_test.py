"""Registering and signing in without dead ends: mistakes, taken names, the way back, the list of devices.  python tests/run.py new_accounts"""
import html
import json
import re
import urllib.parse

import _lib
from _lib import change, check, rows, settings, value

_lib.guard()
settings(users_enabled=1, users_registration_enabled=1, users_require_email_verify=0, rate_limit_user_login=1000, rate_limit_user_register=2, rate_limit_user_register_try=30, search_enabled=1)
BASE = _lib.site()
solved = _lib.solve_captcha()
_lib.account("na_jan")


def register(name, **more):
    browser = _lib.Browser(BASE)
    browser.page("?action=register")
    return (browser, *browser.post("user_register", dict({"username": name, "email": name + "@example.org", "password": _lib.MEMBER_PASS, "terms_accepted": 1}, **solved, **more)))


tries = [register("na_jan")[1:] for _ in range(9)]
check("a taken name is said, with a few free ones", all(code == 400 and answer.get("code") == "username_taken" for code, answer in tries) and tries[0][1].get("free") == ["na_jan2", "na_jan3", "na_jan4"], tries[0])
browser, code, answer = register("na_jan2", email="na_jan@example.org")
check("a taken address too", code == 400 and answer.get("code") == "email_taken" and "free" not in answer, (code, answer))
browser, code, answer = register("na_jan2", session="30d")
check("after ten mistakes the eleventh try makes the account", code == 200 and answer.get("success"), (code, answer))
check("… and the free names go on from there", register("na_jan")[2].get("free") == ["na_jan3", "na_jan4", "na_jan5"])
check("the browser that registered is remembered", browser.lose_session().call("user_me")[0] == 200 and 29 < value("SELECT TIMESTAMPDIFF(DAY, NOW(), expires_at) + 1 FROM user_tokens WHERE type = 'remember' ORDER BY id DESC LIMIT 1") <= 30)
browser, code, answer = register("na_ola", session="1h")
check("… or not, when they ask for an hour", code == 200 and browser.call("user_me")[0] == 200 and browser.lose_session().call("user_me")[0] == 401, (code, answer))
browser, code, answer = register("na_ewa")
check("two accounts an hour is the limit, and the answer says for how long", code == 429 and answer.get("error") == "rate_limit" and 0 < answer.get("retry_after", 0) <= 3600 and value("SELECT COUNT(*) FROM users WHERE username = 'na_ewa'") == 0, (code, answer))
settings(rate_limit_user_register=100, rate_limit_user_register_try=5)
browser, code, answer = register("na_ewa")
check("the form itself has a limit of its own", code == 429 and value("SELECT COUNT(*) FROM users WHERE username = 'na_ewa'") == 0, (code, answer))
settings(rate_limit_user_register_try=0)
check("… that can be taken off", register("na_ewa")[1] == 200)

bare = _lib.account("na_bare")
change("UPDATE users SET email = NULL, email_verified = 0 WHERE id = ?", bare)
me = _lib.Browser(BASE).member("na_bare", session="30d")
code, answer = me.post("user_update", {"current_password": _lib.MEMBER_PASS, "new_password": "Other-Pass-1x", "email": ""})
check("an account without an address changes its password", code == 200 and answer.get("changed") == ["password"], (code, answer))
code, answer = me.post("user_update", {"current_password": "Other-Pass-1x", "email": ""})
check("… and asked for nothing but the same address, the site says so", code == 400, (code, answer))
code, page = me.page("?action=account&lang=pl")
check("the page says by a mark, not by a word, that there is none", 'data-has-email="0"' in page)

told = [me.post("user_update", {"current_password": "Other-Pass-1x", "email": "na_jan@example.org"})[0] for _ in range(6)]
code, answer = me.post("user_update", {"current_password": "Other-Pass-1x", "email": "nobody.here@example.org"})
check("five such answers a day and no more, whatever is asked next", told == [400] * 5 + [429] and code == 429 and value("SELECT email FROM users WHERE id = ?", bare) is None, (told, code, answer))

old = _lib.account("na_old")
_lib.php("$db->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($data[1], PASSWORD_BCRYPT, ['cost' => 5]), $data[0]]);", [old, _lib.MEMBER_PASS])
first = _lib.Browser(BASE).member("na_old")
cost = lambda: int(_lib.php("echo password_get_info($data)['options']['cost'];", value("SELECT pass_hash FROM users WHERE id = ?", old)))
default = int(_lib.php("echo PASSWORD_BCRYPT_DEFAULT_COST;"))
check("signing in brings the password up to date", cost() == default and default > 5, (cost(), default))
second = _lib.Browser(BASE).member("na_old")
check("… it still opens the account, and nobody is signed out by it", first.call("user_me")[0] == 200 and second.call("user_me")[0] == 200)
for name in ("na_old", "na_nobody"):
    code, answer = _lib.Browser(BASE).member("na_jan").post("user_login", {"login": name, "password": "a\x00b"})
    check("a password with a zero byte is a wrong password (%s)" % name, code == 401, (code, answer))

AGENTS = {
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0": "Edge · Windows",
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Safari/537.36 OPR/123.0.0.0": "Opera · Windows",
    "Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36": "Chrome · Android",
    "Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36 EdgA/140.0.0.0": "Edge · Android",
    "Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Mobile/15E148 Safari/604.1": "Safari · iPhone",
    "Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/140.0.0.0 Mobile/15E148 Safari/604.1": "Chrome · iPhone",
    "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Safari/605.1.15": "Safari · macOS",
    "Mozilla/5.0 (X11; Linux x86_64; rv:142.0) Gecko/20100101 Firefox/142.0": "Firefox · Linux",
    "curl/8.5.0": "",
}
named = json.loads(_lib.php("echo json_encode(array_map('userAgentName', $data));", list(AGENTS)))
check("a browser and its system by their names", named == list(AGENTS.values()), named)
here = _lib.Browser(BASE).member("na_jan", session="30d")
here.post("user_update", {"timezone": "Asia/Tokyo"})
token = value("SELECT MAX(id) FROM user_tokens WHERE type = 'remember'")
change("UPDATE user_tokens SET first_at = '2026-01-02 03:04:00', created_at = NOW() - INTERVAL 5 DAY WHERE id = ?", token)
this_one = lambda: next(one for one in here.call("user_sessions")[1]["sessions"] if one["current"])
was = this_one()
here.lose_session().call("user_me")
now = this_one()
tokyo = _lib.php("date_default_timezone_set('Asia/Tokyo'); echo date('Y-m-d H:i', (int)$data);", value("SELECT UNIX_TIMESTAMP('2026-01-02 03:04:00')"))
check("a browser that comes back keeps the day it signed in, in the reader's own time", now["first"] == was["first"] == tokyo and now["current"], (was, now, tokyo))
check("… and says when it was last here, also when its cookie is older", value("SELECT MAX(COALESCE(seen_at, created_at)) > NOW() - INTERVAL 1 MINUTE FROM user_tokens WHERE type = 'remember' AND first_at = '2026-01-02 03:04:00'") == 1
      and was["last"][:10] > was["first"][:10], (was, now))
change("UPDATE user_tokens SET first_at = NULL WHERE type = 'remember'")
here.lose_session().call("user_me")
check("signed in before the site kept that day: nothing is made up", this_one()["first"] is None)
check("the answer names the device and never the token", set(now) == {"id", "current", "ip", "device", "first", "last", "expires"}, now)

guest = _lib.Browser(BASE)
field = lambda page: html.unescape(re.search(r'name="next" value="([^"]*)"', page)[1])
torrent = "/?action=search&hash=" + "ab" * 20
for door in ("login", "register"):
    code, page = guest.page("?action=%s&next=%s" % (door, urllib.parse.quote(torrent, safe="")))
    check("%s keeps the place to go back to" % door, field(page) == torrent, field(page))
    other = {"login": "register", "register": "login"}[door]
    check("… also on the way to %s" % other, "action=%s&amp;next=%s" % (other, urllib.parse.quote(torrent, safe="")) in page)
for bad in ("https://elsewhere.example/", "//elsewhere.example", "/\\elsewhere.example", "javascript:alert(1)", "?action=search", "/?action=login", "/?action=verify&token=" + "ab" * 32, "/?action=emailchange&token=x", "/?action=reset&token=x",
            "/%s" % ("x" * 2000), "/\nSet-Cookie: a=b"):
    code, page = guest.page("?action=login&next=" + urllib.parse.quote(bad, safe=""))
    check("%s is no place to go to" % bad[:40].encode("unicode_escape").decode(), code == 200 and field(page) == "", field(page))
code, page = guest.page("?action=login&next[]=x")
check("nor is a list", code == 200 and field(page) == "")
code, page = guest.page(torrent[1:])
links = re.findall(r'href="([^"]*action=(?:login|register)[^"]*)"', page)
check("every way in from a shared torrent leads back to it", links and all(urllib.parse.quote(torrent, safe="") in html.unescape(one) for one in links), links)
code, page = guest.page("?action=reset&token=" + "ab" * 32)
check("a link from a mail is never carried on", "next=" not in page)
waits = _lib.account("na_waits", email_verified=0)
token = _lib.php("echo userVerifyCreate($db, (int)$data);", waits)
reader = _lib.Browser(BASE)
reader.page("?action=verify&token=" + token)
page = reader.send(urllib.request.Request(BASE + "?action=verify&token=" + token, data=urllib.parse.urlencode({"csrf_token": reader.csrf}).encode()))[1]["text"]
check("a confirmed address opened where nobody is signed in offers to sign in", value("SELECT email_verified FROM users WHERE id = ?", waits) == 1 and re.search(r'<a class="btn" href="[^"]*\?action=login">', page) is not None, page[-1500:])

_lib.finish()
