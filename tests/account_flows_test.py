"""Signing in, being remembered, resetting a password, registering and leaving, as a browser does it.  python tests/run.py account_flows"""
import os
import time
import urllib.error
import urllib.parse
import urllib.request

import _lib
from _lib import check, change, rows, value

_lib.guard()
_lib.settings(users_enabled=1, users_registration_enabled=0, rate_limit_user_login=1000, rate_limit_user_register=1000)
BASE = _lib.site()
REMEMBER = "thx_remember"
ann, bob = _lib.account("fl_ann"), _lib.account("fl_bob")


def signed_in(browser):
    return browser.call("user_me")[0] == 200


def cookie_of(browser, name=REMEMBER):
    return next((c.value for h in browser.opener.handlers if hasattr(h, "cookiejar") for c in h.cookiejar if c.name == name), "")


def comes_back_with(cookie):
    """Somebody with nothing but the remembered cookie."""
    return _lib.Browser(BASE).call("user_me", headers={"Cookie": "%s=%s" % (REMEMBER, cookie)})[0] == 200


def reset(token, password):
    browser = _lib.Browser(BASE)
    browser.page("?action=reset")
    return browser.post("user_reset_confirm", {"token": token, "password": password})


here, elsewhere = _lib.Browser(BASE).member("fl_ann", session="browser"), _lib.Browser(BASE).member("fl_ann", session="30d")
check("the password alone signs in, twice", signed_in(here) and signed_in(elsewhere))
time.sleep(1.1)
token = _lib.php("echo userResetCreate($db, (int)$data);", ann)
code, answer = reset(token, "First-Change-1")
first = value("SELECT pass_hash FROM users WHERE id = ?", ann)
check("a reset link changes the password", code == 200 and answer.get("success"), (code, answer))
code, answer = reset(token, "Second-Change-2")
check("… once", code == 400 and value("SELECT pass_hash FROM users WHERE id = ?", ann) == first, (code, answer))
check("… and ends every session that was open", not signed_in(here) and not signed_in(elsewhere))
token = _lib.php("echo userResetCreate($db, (int)$data);", ann)
change("UPDATE user_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE type = 'reset' AND user_id = ?", ann)
code, answer = reset(token, "Third-Change-3")
check("a link past its time does nothing", code == 400 and value("SELECT pass_hash FROM users WHERE id = ?", ann) == first, (code, answer))
code, answer = reset("ab" * 32, "Third-Change-3")
check("… nor does an invented one", code == 400, (code, answer))

browser = _lib.Browser(BASE).member("fl_bob", session="30d")
cookie = cookie_of(browser)
check("signing in for thirty days leaves a cookie", len(cookie) > 60)
check("the cookie alone signs in", comes_back_with(cookie))
change("UPDATE user_tokens SET used_at = used_at - INTERVAL 2 MINUTE WHERE used_at IS NOT NULL")
check("… once: the next visit has a new one", not comes_back_with(cookie))
cookie = cookie_of(_lib.Browser(BASE).member("fl_bob", session="30d"))
change("UPDATE user_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE type = 'remember' AND user_id = ?", bob)
check("a cookie past its time does not", not comes_back_with(cookie))
cookie = cookie_of(_lib.Browser(BASE).member("fl_bob", session="30d"))
number, _, secret = cookie.partition(".")
check("somebody else's number in it does not", not comes_back_with("%d.%s" % (ann, secret)))
change("UPDATE users SET status = 'banned' WHERE id = ?", bob)
check("nor one of a blocked account", not comes_back_with(cookie))
change("UPDATE users SET status = 'active' WHERE id = ?", bob)
check("… and it was not spent by that", comes_back_with(cookie))

browser = _lib.Browser(BASE).member("fl_bob", session="30d")
cookie = cookie_of(browser)
code, answer = browser.without_token("user_logout")
check("signing out needs the token", code == 403 and signed_in(browser), (code, answer))
code, answer = browser.post("user_logout")
check("signing out signs out", code == 200 and not signed_in(browser), (code, answer))
check("… and forgets the cookie", not comes_back_with(cookie))

visitor = _lib.Browser(BASE)
visitor.page("?action=register")
form = {"username": "fl_new", "email": "fl_new@example.org", "password": _lib.MEMBER_PASS, "terms_accepted": True}
made = lambda: value("SELECT COUNT(*) FROM users WHERE username = 'fl_new'")
code, answer = visitor.post("user_register", form)
check("with registration off nobody registers", code == 400 and answer.get("error") == "registration_disabled" and made() == 0, (code, answer))
_lib.settings(users_registration_enabled=1)
code, answer = visitor.post("user_register", form)
check("nor while no CAPTCHA is set up", code == 503 and made() == 0, (code, answer))
_lib.settings(recaptcha_enabled=1, recaptcha_site_key="test-site-key", recaptcha_secret="test-secret-key")
code, answer = visitor.post("user_register", form)
check("nor without its answer", code == 400 and answer.get("captcha_required") is True and made() == 0, (code, answer))

CONFIG = os.path.join(_lib.ROOT, "config", "database.php")
with open(CONFIG, encoding="utf-8") as f:
    kept = f.read()


def installer(address, fields=None):
    data = urllib.parse.urlencode(fields).encode() if fields else None
    try:
        with urllib.request.urlopen(urllib.request.Request(BASE + address, data=data), timeout=60) as answer:
            return answer.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as refused:
        return refused.read().decode("utf-8", "replace")


check("the installer says it is done", "Already Installed" in installer("install.php"))
page = installer("install.php?step=2", {"db_host": "127.0.0.1;port=1", "db_name": "elsewhere_test", "db_user": "x", "db_pass": "x"})
check("… and a form sent to it changes nothing", "Already Installed" in page and open(CONFIG, encoding="utf-8").read() == kept, page[-200:])
page = installer("install.php?test_blacklist=1", {"path": "/etc/passwd"})
check("… nor does it look at files for anybody", '"ok":false' in page.replace(" ", "") and "locked" in page, page[:200])
_lib.finish()
