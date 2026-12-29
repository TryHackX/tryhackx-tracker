"""Where the panel is open, and the mail when it opens in a new place.  python tests/run.py panel_places"""
import re
import time

import _lib
from _lib import change, check, mails, php, rows, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, login_lockout_attempts=100, trusted_proxy_ips="127.0.0.1", client_ip_header="X-Forwarded-For",
         admin_session_idle_minutes=60, admin_session_absolute_hours=12, panel_place_mail="self", site_email="site@example.org")
BASE = _lib.site()
settings(site_url=BASE)
OWNER = value("SELECT id FROM users WHERE username = ?", _lib.ADMIN_USER)
change("UPDATE users SET email = 'owner@example.org', email_verified = 1 WHERE id = ?", OWNER)
MOD = _lib.account("pp_mod", ["panel.access", "panel.reports.view"])
EDGE = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36 Edg/140.0"
PHONE = "Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/140.0 Mobile Safari/537.36"
HOME, AWAY = "198.51.100.10", "203.0.113.77"
told = lambda to: len(mails(to))


class Panel(_lib.Browser):
    """A browser of a given name at a given address; `own` opens the panel with its own password, otherwise the moderator's account does."""
    def __init__(self, agent=EDGE, ip=HOME):
        super().__init__(BASE)
        self.opener.addheaders = [("User-Agent", agent), ("X-Forwarded-For", ip)]

    def move(self, ip):
        self.opener.addheaders = [self.opener.addheaders[0], ("X-Forwarded-For", ip)]
        return self

    def open(self, own=True):
        self.page("?action=admin" if own else "?action=login")
        body = {"csrf_token": self.csrf, "username": _lib.ADMIN_USER, "password": _lib.ADMIN_PASS} if own else {"csrf_token": self.csrf, "login": "pp_mod", "password": _lib.MEMBER_PASS}
        code, answer = self.call("admin/login" if own else "user_login", "POST", body)
        if code != 200:
            _lib.stop(1, "the panel did not open: %s" % answer)
        return self

    def close(self):
        self.page("?action=admin")
        self.post("admin/logout")
        return self

    def sessions(self):
        code, answer = self.call("admin/panel_sessions")
        return answer.get("sessions") if code == 200 else code


def until(want, seconds=20):
    end = time.time() + seconds
    while not want() and time.time() < end:
        time.sleep(0.2)
    return want()


settings(panel_place_mail="off")
Panel().open()
Panel().open(own=False)
settings(panel_place_mail="self")
change("DELETE FROM panel_sessions")
desk = Panel().open()
Panel().open(own=False)
time.sleep(1)
check("the first time after the upgrade: an address the log knows is not new", told("owner@example.org") == told("pp_mod@example.org") == 0 and value("SELECT COUNT(*) FROM panel_sessions") == 2)
change("DELETE FROM panel_sessions WHERE user_id IS NOT NULL")
Panel(EDGE, AWAY).open(own=False)
check("… and one it does not know is", until(lambda: told("pp_mod@example.org") == 1))
desk.close().move(AWAY).open()
check("a browser known by its mark is the same place at any address", told("owner@example.org") == 0)
Panel(EDGE, HOME).open()
check("so is the same kind of browser at a known address: marks get cleared", told("owner@example.org") == 0)
thief = Panel(EDGE, "192.0.2.9").open()
sent = mails("owner@example.org")
check("the same kind of browser at an unknown address is new", until(lambda: told("owner@example.org") == 1) and "Edge" in mails("owner@example.org")[0]["text"] and "192.0.2.9" in mails("owner@example.org")[0]["text"], sent)
link = mails("owner@example.org")[0]["link"]
check("the mail leads to the list", link == BASE + "?action=admin&next=admin#panel-sessions", link)
Panel(PHONE, HOME).open()
check("another kind of browser at a known address is new too", until(lambda: told("owner@example.org") == 2))
change("UPDATE panel_sessions SET seen_at = NOW() - INTERVAL 31 DAY, started_at = NOW() - INTERVAL 31 DAY WHERE ua LIKE '%Android%'")
Panel(PHONE, HOME).open()
check("after thirty days a place is new again", until(lambda: told("owner@example.org") == 3))

desk = Panel().open()
here = {s["id"]: s for s in desk.sessions()}
check("the owner sees every open session, this one marked", len(here) >= 4 and sum(s["current"] for s in here.values()) == 1 and {"Edge · Windows", "Chrome · Android"} <= {s["device"] for s in here.values()}, here)
mod = Panel(EDGE, HOME).open(own=False)
check("a moderator sees their own only", {(s["name"], s["account"]) for s in mod.sessions()} == {("pp_mod", True)}, mod.sessions())
stranger = next(s for s in desk.sessions() if s["ip"] == "192.0.2.9")
mod.page("?action=admin")
check("… and cannot end the owner's", mod.post("admin/panel_sessions", {"op": "end", "id": stranger["id"]})[0] == 404 and type(thief.sessions()) is list)
desk.page("?action=admin")
code, answer = desk.post("admin/panel_sessions", {"op": "end", "id": stranger["id"]})
check("a session the owner ends is over with its next request", code == 200 and answer.get("ended") == 1 and thief.sessions() == 401 and type(desk.sessions()) is list, (code, answer))
check("… and stays so", thief.sessions() == 401 and 'class="admin-body' not in thief.page("?action=admin")[1])
check("… the log says whose and where it was", rows("SELECT target_id, detail LIKE '%192.0.2.9%' AS place FROM audit_log WHERE action = 'panel.session_end' AND ok = 1") == [{"target_id": _lib.ADMIN_USER, "place": 1}], rows("SELECT * FROM audit_log WHERE action = 'panel.session_end'"))
check("ending it twice says it is over", desk.post("admin/panel_sessions", {"op": "end", "id": stranger["id"]})[1].get("code") == "gone")
mine = next(s["id"] for s in desk.sessions() if s["current"])
check("nobody ends the session they sit in from the list", desk.post("admin/panel_sessions", {"op": "end", "id": mine})[0] == 404)
change("UPDATE panel_sessions SET seen_at = NOW() - INTERVAL 61 MINUTE WHERE ua LIKE '%Android%'")
check("one that has fallen asleep is not on it", "Chrome · Android" not in {s["device"] for s in desk.sessions()})
desk.close()
check("signing out takes this one off the list", value("SELECT ended_at IS NOT NULL FROM panel_sessions WHERE id = ?", mine) == 1)

old = Panel().open()
before = told("owner@example.org")
old.session(lambda text: re.sub(r"panel_row\|i:\d+;", "", text))
change("DELETE FROM panel_sessions")
check("a session from before the list gets a place on it, without a mail", [s["current"] for s in old.sessions()] == [True] and told("owner@example.org") == before)

other = Panel().open()
old.page("?action=settings")
code, answer = old.post("admin/change_password", {"current_password": _lib.ADMIN_PASS, "new_password": "Brand-New-Pass-77!"})
check("a new password of the panel ends every other session at once, on the list too", code == 200 and [s["current"] for s in old.sessions()] == [True] and other.sessions() == 401, (code, answer, old.sessions()))
old.post("admin/change_password", {"current_password": "Brand-New-Pass-77!", "new_password": _lib.ADMIN_PASS})
second = Panel(PHONE, AWAY).open(own=False)
mod.page("?action=account")
mod.sessions()
said = mod.post("user_sessions", {"op": "others", "current_password": _lib.MEMBER_PASS})
check("so does “sign out everywhere else” of an account", [s["name"] for s in old.sessions() if s["account"]] == ["pp_mod"] and second.sessions() == 401 and type(mod.sessions()) is list, (said, old.sessions()))

check("a moderator is told at their own address, and led to their account", until(lambda: told("pp_mod@example.org") >= 2) and mails("pp_mod@example.org")[-1]["link"].endswith("?action=account#acc-change"), mails("pp_mod@example.org"))
quiet = told("owner@example.org")
settings(panel_place_mail="both")
Panel(EDGE, "192.0.2.50").open(own=False)
check("the owner can be told about the others too", until(lambda: told("owner@example.org") == quiet + 1) and "end that session" in mails("owner@example.org")[-1]["text"], mails("owner@example.org")[-1:])
settings(panel_place_mail="off")
was = (told("owner@example.org"), told("pp_mod@example.org"))
Panel(EDGE, "192.0.2.51").open(own=False)
Panel(EDGE, "192.0.2.52").open()
time.sleep(1.5)
check("switched off, nobody is", (told("owner@example.org"), told("pp_mod@example.org")) == was)
settings(panel_place_mail="self")
change("UPDATE users SET email_verified = 0 WHERE id = ?", MOD)
settings(users_require_email_verify=0)
Panel(EDGE, "192.0.2.53").open(own=False)
check("an address nobody has confirmed is not told; the owner is", until(lambda: told("owner@example.org") == was[0] + 1) and told("pp_mod@example.org") == was[1])
change("UPDATE users SET email = NULL WHERE id = ?", OWNER)
Panel(EDGE, "192.0.2.54").open()
check("an owner without an address is told at the site's", until(lambda: told("site@example.org") == 1), mails("site@example.org"))

change("RENAME TABLE panel_sessions TO panel_sessions_away")
lost = Panel(EDGE, HOME).open()
check("a database that has no such table keeps nobody out", 'class="admin-body' in lost.page("?action=admin")[1])
change("RENAME TABLE panel_sessions_away TO panel_sessions")
change("UPDATE panel_sessions SET seen_at = NOW() - INTERVAL 40 DAY WHERE id = (SELECT i FROM (SELECT MIN(id) AS i FROM panel_sessions) x)")
kept = value("SELECT COUNT(*) FROM panel_sessions")
php("require_once 'includes/retention.php'; retentionTick($db, $cfg);")
check("the clean-up forgets a place after thirty days", value("SELECT COUNT(*) FROM panel_sessions") == kept - 1)
_lib.finish()
