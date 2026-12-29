"""Every action of the panel, asked by a stranger, by a moderator without rights and without the token.  python tests/run.py panel_access"""
import json
import re

import _lib
from _lib import check, php

_lib.guard()
_lib.settings(users_enabled=1, rate_limit_user_login=1000)
PANEL = {e: at for e, at in _lib.endpoints().items() if e.startswith("admin/") and e not in ("admin/login", "admin/login_2fa")}
ROUTES = list(PANEL)
RIGHTS = {e: at["right"] for e, at in PANEL.items() if at["right"] != "owner"}
RESERVED = ("Only the owner of the site can do that.", "Your account does not have the right to do that.")
check("the list of actions was read", len(ROUTES) > 100 and len(RIGHTS) > 30, (len(ROUTES), len(RIGHTS)))

stranger = _lib.Browser(_lib.site())
stranger.page("")
_lib.account("panel_guest", ["panel.access"])
moderator = _lib.Browser(_lib.site()).member("panel_guest")
owner = _lib.Browser(_lib.site()).sign_in()

let_in, wrong_reason, refused, no_token = [], [], [], []
for route in ROUTES:
    for method in ("GET", "POST"):
        code, answer = stranger.call(route, method, {} if method == "POST" else None)
        if code != 401:
            let_in.append((method, route, code))
    if route == "admin/logout":
        continue
    code, answer = moderator.post(route)
    said = answer.get("error") in RESERVED
    if RIGHTS.get(route) == "panel.access":
        if said:
            refused.append(route)
    elif code != 403 or not said:
        wrong_reason.append((route, code, str(answer)[:80]))
    elif (answer["error"] == RESERVED[0]) != (route not in RIGHTS):
        wrong_reason.append((route, answer["error"]))
    code, answer = owner.without_token(route)
    if code != 403 or answer.get("code") != "csrf":
        no_token.append((route, code, str(answer)[:80]))
check("a stranger gets 401 from every one of them", not let_in, let_in[:6])
check("a moderator without the right gets 403 and the reason", not wrong_reason, wrong_reason[:6])
check("what everybody in the panel needs is open to that moderator", not refused, refused)
check("a write without the token is refused, even to the owner", not no_token, no_token[:6])
check("the moderator is still signed in, so the refusals were about rights", moderator.call("admin/content_reports")[0] != 401)
code, answer = moderator.post("admin/logout")
check("signing out of the panel works for the moderator", code == 200 and moderator.call("admin/content_reports")[0] == 401, (code, answer))
_lib.finish()
