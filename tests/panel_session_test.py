"""When the panel closes by itself, and the way back in.  python tests/run.py panel_session"""
import os
import re
import time

import _lib
from _lib import check, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, index_enabled=1, index_search_enabled=1, admin_session_idle_minutes=30, admin_session_absolute_hours=12)
BASE = _lib.site()
_lib.account("ps_mod", ["panel.access", "panel.reports.view", "panel.whitelist.view"])


def back(browser, **seconds):
    """Moves moments the session remembers into the past."""
    for key, ago in seconds.items():
        browser.session(lambda text: re.sub(r"(%s\|i:)\d+" % key, r"\g<1>%d" % (time.time() - ago), text))


def quiet_for(browser):
    return round(time.time()) - int(re.search(r"last_activity\|i:(\d+)", browser.session()).group(1))


def shown(browser, address):
    with browser.opener.open(BASE + address, timeout=60) as answer:
        html = answer.read().decode("utf-8", "replace")
        found = re.search(r'name="csrf_token" value="([a-f0-9]+)"|data-csrf="([a-f0-9]+)"', html)
        browser.csrf = (found.group(1) or found.group(2)) if found else browser.csrf
        kind = "panel" if 'class="admin-body' in html else "account" if 'id="panel-account-form"' in html else "owner" if 'id="admin-login-form"' in html else "site"
        return kind, answer.url[len(BASE):], html


owner = _lib.Browser(BASE).sign_in()
back(owner, last_activity=28 * 60)
code, _ = owner.call("admin/whitelist_status", headers={"X-Panel-Idle": str(28 * 60)})
check("a question the page asks by itself is answered", code == 200)
check("… and does not count as work", quiet_for(owner) >= 28 * 60 - 5, quiet_for(owner))
owner.call("admin/whitelist_status", headers={"X-Panel-Idle": "120"})
check("… unless somebody typed two minutes ago", 115 <= quiet_for(owner) <= 130, quiet_for(owner))
owner.call("admin/whitelist_status", headers={"X-Panel-Idle": "3000"})
check("an older page does not shorten it", 115 <= quiet_for(owner) <= 130, quiet_for(owner))
owner.call("admin/whitelist_status")
check("a click does count", quiet_for(owner) <= 5, quiet_for(owner))
back(owner, last_activity=31 * 60)
check("after half an hour the panel is closed for its own questions too", owner.call("admin/whitelist_status", headers={"X-Panel-Idle": "1"})[0] == 401)
panel = [n for n in sorted(os.listdir(os.path.join(_lib.ROOT, "assets", "js"))) if re.match(r"admin.*\.js$", n)]
timers = {}
for name in panel:
    with open(os.path.join(_lib.ROOT, "assets", "js", name), encoding="utf-8") as f:
        found = re.findall(r"setInterval\((\w+)", f.read())
    if found:
        timers[name] = found
check("no script of the panel asks the server from a timer of its own: poll() marks such questions", len(panel) > 30 and timers == {"admin-sysctl.js": ["paintCountdown"]}, timers)

kind, address, html = shown(owner, "?action=admin-whitelist&lang=en")
check("a page asked for after that leads to the sign-in and says why", kind == "owner" and "expired=1" in address and "The panel session has ended" in html, (kind, address))
code, answer = owner.call("admin/login", "POST", {"username": _lib.ADMIN_USER, "password": _lib.ADMIN_PASS, "csrf_token": owner.csrf})
kind, address, _ = shown(owner, address)
check("… and after it back to the page", code == 200 and kind == "panel" and address == "?action=admin-whitelist", (code, kind, address))
check("a stranger learns nothing", shown(_lib.Browser(BASE), "?action=admin-whitelist")[:2] == ("site", ""))
settings(admin_login_path="back-door-7")
back(owner, last_activity=31 * 60)
owner.page("")
kind, address, _ = shown(owner, "?action=admin-users")
check("with a sign-in address of your own too, also when a public page noticed first", kind == "owner" and address.startswith("?action=back-door-7&"), (kind, address))
check("… which a stranger is not shown", shown(_lib.Browser(BASE), "?action=admin-users")[:2] == ("site", ""))
kind, address, _ = shown(_lib.Browser(BASE), "?action=back-door-7&expired=1&next=https://elsewhere.example")
owner.page("?action=back-door-7&next=//elsewhere.example")
owner.call("admin/login", "POST", {"username": _lib.ADMIN_USER, "password": _lib.ADMIN_PASS, "csrf_token": owner.csrf})
kind, address, _ = shown(owner, "?action=back-door-7&next=//elsewhere.example")
check("the way back leads to pages of the panel only", kind == "panel" and address == "?action=admin", (kind, address))
settings(admin_login_path="admin")

search = lambda browser: browser.call("index_search&search=anything")[0]
check("a guest cannot search", search(_lib.Browser(BASE)) == 403)
check("the owner's session can", search(owner) == 200)
back(owner, last_activity=20 * 60)
search(owner)
owner.page("")
check("… but reading the public pages does not keep the panel open", quiet_for(owner) >= 20 * 60 - 5, quiet_for(owner))
back(owner, last_activity=31 * 60)
check("once the panel is closed its rights end there as well", search(owner) == 403)

here, there = _lib.Browser(BASE).sign_in(), _lib.Browser(BASE).sign_in()
here.page("?action=settings")
code, answer = here.post("admin/change_password", {"current_password": _lib.ADMIN_PASS, "new_password": "Changed-Here-9x!"})
check("a new password closes the panel in the other browser", code == 200 and there.call("admin/whitelist_status")[0] == 401, (code, answer))
check("… and not in the one it was set in", here.call("admin/whitelist_status")[0] == 200)

mod = _lib.Browser(BASE).member("ps_mod", session="1h")
check("a sign-in for an hour opens the panel", mod.call("admin/fetch_reports")[0] == 200)
back(mod, user_expires_at=1)
check("once the hour is over the panel is closed with it", mod.call("admin/fetch_reports")[0] == 401 and mod.call("user_me")[0] == 401)
mod = _lib.Browser(BASE).member("ps_mod")
back(mod, last_activity=31 * 60)
kind, address, html = shown(mod, "?action=admin&lang=en")
check("a moderator whose panel ran out is asked for their own password", kind == "account" and "The panel session has ended" in html, (kind, address))
code, answer = mod.post("user_panel_open", {"password": _lib.MEMBER_PASS})
check("… which opens it", code == 200 and mod.call("admin/fetch_reports")[0] == 200, (code, answer))

door = _lib.Browser(BASE)
door.page("?action=admin")
kept = door.csrf
door.member("ps_mod")
code, answer = door.call("admin/login", "POST", {"username": _lib.ADMIN_USER, "password": "Changed-Here-9x!", "csrf_token": kept})
check("the owner's password gives the owner's rights where a moderator is signed in", code == 200 and shown(door, "?action=settings")[:2] == ("panel", "?action=settings"),
      (code, answer, shown(door, "?action=settings")[:2]))
_lib.finish()
