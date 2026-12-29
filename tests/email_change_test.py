"""Links from mails: what opening one does, whose account it is after a new password, and how many go out.  python tests/run.py email_change"""
import os
import re
import urllib.error
import urllib.parse
import urllib.request

import _lib
from _lib import change, check, mails, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, users_email_change_cooldown_days=30, account_mail_per_hour=3, account_mail_daily_cap=200)
BASE = _lib.site()
settings(site_url=BASE)
NEW = "Another-Pass-9x!"


def mail_of(user):
    return value("SELECT email FROM users WHERE id = ?", user)


def confirmed(user):
    return value("SELECT email_verified FROM users WHERE id = ?", user)


def look(link, method="GET"):
    """What a stranger, or a mail scanner, gets."""
    with urllib.request.urlopen(urllib.request.Request(link, method=method), timeout=60) as answer:
        return answer.read().decode("utf-8", "replace")


def press(link, token=None):
    """Opens the link in a browser and presses the button on the page."""
    browser = _lib.Browser(BASE)
    browser.page(link[len(BASE):] + "&lang=en")
    body = urllib.parse.urlencode({"csrf_token": browser.csrf if token is None else token}).encode()
    with browser.opener.open(link, data=body, timeout=60) as answer:
        return re.sub(r"\s+", " ", answer.read().decode("utf-8", "replace"))


def forget_limits():
    folder = os.path.join(_lib.ROOT, "config", "ratelimit")
    for name in os.listdir(folder) if os.path.isdir(folder) else []:
        os.remove(os.path.join(folder, name))


def reset(user, password):
    token = _lib.php("echo userResetCreate($db, (int)$data);", user)
    browser = _lib.Browser(BASE)
    browser.page("?action=reset&token=" + token)
    return browser.post("user_reset_confirm", {"token": token, "password": password})


def ask(browser, address, password=None, **more):
    return browser.post("user_update", {"current_password": password or _lib.MEMBER_PASS, "email": address, **more})


vic = _lib.account("ec_vic")
mine = _lib.Browser(BASE).member("ec_vic")
mine.page("?action=account")
code, answer = ask(mine, "vic.new@example.org")
first = mails("ec_vic@example.org")
check("a change of address is confirmed from the present mailbox first", code == 200 and answer.get("email_stage") == "old" and len(first) == 1, (code, answer))
look(first[0]["link"], "HEAD")
page = look(first[0]["link"])
check("a scanner that opens the link changes nothing and sends nothing", len(mails()) == 1 and "ec_vic@example.org" in page and "vic.new@example.org" in page, page[-300:])
page = press(first[0]["link"], "wrong")
check("the button needs the page's own token", len(mails()) == 1 and "Press the button once more" in page)
page = press(first[0]["link"])
second = mails("vic.new@example.org")
check("the button does the first step", "Step 1 of 2 confirmed" in page and len(second) == 1 and mail_of(vic) == "ec_vic@example.org", page[-300:])
check("the used link says what became of it", "Step 1 of 2 confirmed" in look(first[0]["link"] + "&lang=en"))
look(second[0]["link"])
check("looking at the second one changes nothing either", mail_of(vic) == "ec_vic@example.org")
stale = _lib.php("echo userResetCreate($db, (int)$data);", vic)
page = press(second[0]["link"])
check("its button finishes the change", "vic.new@example.org" in page and mail_of(vic) == "vic.new@example.org" and confirmed(vic) == 1, page[-300:])
check("opened again it still says so", "vic.new@example.org" in look(second[0]["link"]))
check("a reset link from before the change is void", _lib.php("echo json_encode(userResetConsume($db, $data, false));", stale) == "null")
code, answer = ask(mine, "vic.third@example.org")
check("the next change waits for its days", code == 400 and mail_of(vic) == "vic.new@example.org", (code, answer))

forget_limits()
own = _lib.account("ec_own")
thief = _lib.Browser(BASE).member("ec_own")
thief.page("?action=account")
ask(thief, "thief@example.org")
press(mails("ec_own@example.org")[-1]["link"])
trap = mails("thief@example.org")[-1]["link"]
code, answer = reset(own, NEW)
check("the owner sets a new password with a mailed link", code == 200, (code, answer))
page = press(trap)
check("the change the thief had started is over", mail_of(own) == "ec_own@example.org" and value("SELECT pending_email FROM users WHERE id = ?", own) is None
      and "invalid" in page, page[-300:])
forget_limits()
back = _lib.Browser(BASE)
back.page("?action=login")
back.post("user_login", {"login": "ec_own", "password": NEW})
back.page("?action=account")
old_link = _lib.php("echo userResetCreate($db, (int)$data);", own)
code, answer = back.post("user_update", {"current_password": NEW, "new_password": _lib.MEMBER_PASS, "email": "own.new@example.org"})
check("a password and an address changed together both go through", code == 200 and answer.get("email_stage") == "old"
      and value("SELECT pending_email FROM users WHERE id = ?", own) == "own.new@example.org", (code, answer))
check("… and a reset link asked for before is void", _lib.php("echo json_encode(userResetConsume($db, $data, false));", old_link) == "null")
code, answer = back.post("user_update", {"current_password": _lib.MEMBER_PASS, "new_password": NEW})
check("a new password alone cancels a change that waits", code == 200 and value("SELECT pending_email FROM users WHERE id = ?", own) is None, (code, answer))

forget_limits()
typo = _lib.account("ec_typo", email="typo@gmial.example", email_verified=0)
_lib.php("userVerifySend($db, $cfg, userFindById($db, (int)$data));", typo)
wrong = mails("typo@gmial.example")[-1]["link"]
me = _lib.Browser(BASE).member("ec_typo")
me.page("?action=account")
code, answer = ask(me, "typo@gmail.example")
check("a typing error is corrected at once", code == 200 and answer.get("email_stage") == "done_direct" and mail_of(typo) == "typo@gmail.example" and confirmed(typo) == 0, (code, answer))
check("… the link goes to the new address", answer.get("verify_sent") is True and len(mails("typo@gmail.example")) == 1)
check("… and the one sent to the wrong address is void", "invalid" in press(wrong) and confirmed(typo) == 0)
code, answer = ask(me, "typo@mail.example")
check("a second correction does not wait either", code == 200 and mail_of(typo) == "typo@mail.example", (code, answer))
link = mails("typo@mail.example")[-1]["link"]
look(link, "HEAD")
look(link)
check("a scanner does not confirm the address", confirmed(typo) == 0)
page = press(link)
check("the button does", confirmed(typo) == 1 and "confirmed" in page)
check("the link opened later still says it is confirmed", "invalid" not in look(link + "&lang=en"))

forget_limits()
flood = _lib.account("ec_flood")
me = _lib.Browser(BASE).member("ec_flood")
me.page("?action=account")
codes = [ask(me, "someone%d@example.org" % n)[0] for n in range(6)]
check("three mails an hour about one account, then a refusal", codes == [200, 200, 200, 429, 429, 429] and len(mails("ec_flood@example.org")) == 3, codes)
_lib.php("userResetSend($db, $cfg, userFindById($db, (int)$data));", flood)
check("the password reset still arrives", len(mails("ec_flood@example.org")) == 4)
forget_limits()
code, answer = ask(me, "someone2@example.org")
check("asking for the same change again sends no second mail", code == 200 and answer.get("email_again") is True and len(mails("ec_flood@example.org")) == 4, (code, answer))
settings(account_mail_daily_cap=1)
strangers = [_lib.php("$u = userCreate($db, $cfg, $data, $data . '@stranger.example', 'Password-1x!', ''); echo userVerifySend($db, $cfg, $u['user']);", "ec_new%d" % n) for n in range(2)]
check("addresses nobody confirmed have a limit for the whole day", strangers == ["sent", "limit"], strangers)
settings(account_mail_daily_cap=200)

forget_limits()
down = _lib.account("ec_down")
me = _lib.Browser(BASE).member("ec_down")
me.page("?action=account")
_lib.refuse_mail()
code, answer = ask(me, "down.new@example.org")
check("when the mail cannot be sent the change does not start", code == 503 and value("SELECT pending_email FROM users WHERE id = ?", down) is None, (code, answer))
_lib.refuse_mail(False)
ask(me, "down.new@example.org")
link = mails("ec_down@example.org")[-1]["link"]
_lib.refuse_mail()
page = press(link)
check("when the second one cannot, the first link stays good", "could not be sent" in page, page[-300:])
_lib.refuse_mail(False)
forget_limits()
check("… and works later", "Step 1 of 2 confirmed" in press(link) and len(mails("down.new@example.org")) == 1)

forget_limits()
settings(users_email_change_cooldown_days=0)
panel = _lib.Browser(BASE).sign_in()
owner_id = int(value("SELECT `value` FROM settings WHERE `key` = 'owner_user_id'"))
change("UPDATE users SET email = 'ec_owner@example.org', email_verified = 1 WHERE id = ?", owner_id)
to = lambda address, password=_lib.ADMIN_PASS, **more: panel.post("admin/account_email", {"email": address, "current_password": password, **more})
refused = [to("ec_new@example.org", "")[0], to("ec_new@example.org", "wrong")[0], to("no address")[0], to("ec_owner@example.org")[0]]
check("the owner's address changes only with the password of the panel, to another one that is one", refused == [400, 403, 400, 400] and not mails("ec_owner@example.org"), refused)
code, answer = to("ec_new@example.org")
sent = mails("ec_owner@example.org")
check("… and only after the present one has agreed", code == 200 and len(sent) == 1 and mail_of(owner_id) == "ec_owner@example.org", (code, answer, len(sent)))
code, answer = to("", "", cancel=True)
check("called off, its link leads nowhere", code == 200 and "confirmed" not in press(sent[0]["link"]) and mail_of(owner_id) == "ec_owner@example.org", (code, answer))

settings(recaptcha_enabled=1, recaptcha_site_key="test-site-key", recaptcha_secret="test-secret-key")
form = lambda token: _lib.Browser(BASE).page("?action=reset&lang=en&token=" + token)[1]
token = _lib.php("echo userResetCreate($db, (int)$data);", down)
page = form(token)
check("a good reset link asks for a new password of the right account", 'id="reset-confirm-form"' in page and "ec_down" in page)
check("… also when it is opened again", 'id="reset-confirm-form"' in form(token))
change("UPDATE user_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE type = 'reset' AND user_id = ?", down)
page = form(token)
check("one past its time says so at once and offers a new one", "expired" in page and 'id="reset-request-form"' in page and 'id="reset-confirm-form"' not in page)
browser = _lib.Browser(BASE)
browser.page("?action=reset")
tries = [browser.post("user_reset_confirm", {"token": token, "password": NEW})[0] for _ in range(6)]
check("trying the old link does not use up the requests for a new one", tries == [400] * 6 and _lib.php("echo json_encode(rateLimitPeek('user_reset', '127.0.0.1', 1));") == "true", tries)
_lib.finish()
