"""What a moderator may not do to accounts and groups, and what the panel asks its owner.  python tests/run.py panel_guards"""
import json
import os
import re
import time

import _lib
from _lib import check, change, rows, value

_lib.guard()
_lib.settings(users_enabled=1, rate_limit_user_login=1000, admin_reauth_max_attempts=2, login_lockout_attempts=3,
              admin_session_idle_minutes=30, admin_session_absolute_hours=12)
OWNER = value("SELECT id FROM users WHERE username = ?", _lib.ADMIN_USER)
HASH_FILE = os.path.join(_lib.ROOT, "config", "hash.txt")
WRONG = "Not-the-password-1"


def forget_failures():
    for name in ("login_attempts.json", "rate_limits.json"):
        path = os.path.join(_lib.ROOT, "config", name)
        if os.path.isfile(path):
            os.remove(path)


def password_of(user):
    return value("SELECT pass_hash FROM users WHERE id = ?", user)


def groups_of(user):
    return {r["slug"] for r in rows("SELECT g.slug FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ?", user)}


def group_id(slug):
    return value("SELECT id FROM user_groups WHERE slug = ?", slug)


staff = _lib.account("gd_staff", ["panel.access", "panel.reports.view"])
plain = _lib.account("gd_plain")
_lib.account("gd_mod", ["panel.access", "panel.users.view", "panel.users.edit", "panel.users.groups"])
_lib.group("gd_club", ["index.browse"])
moderator = _lib.Browser(_lib.site()).member("gd_mod")
owner = _lib.Browser(_lib.site()).sign_in()

for name, target in (("the owner", OWNER), ("another moderator", staff)):
    if not target:
        check("the owner has an account of their own", False)
        continue
    before = password_of(target)
    code, answer = moderator.post("admin/user_update", {"id": target, "password": "Taken-Over-1x"})
    check("a moderator cannot set the password of %s" % name, code == 403 and password_of(target) == before, (code, answer))
    code, answer = moderator.post("admin/user_update", {"id": target, "email": "taken@example.org"})
    check("… nor the address", code == 403 and value("SELECT email FROM users WHERE id = ?", target) != "taken@example.org", (code, answer))
code, answer = moderator.post("admin/user_update", {"id": staff, "status": "banned"})
check("… nor block another moderator", code == 403 and value("SELECT status FROM users WHERE id = ?", staff) == "active", (code, answer))

for slug in ("gd_staff", "admin"):
    code, answer = moderator.post("admin/user_grant", {"id": plain, "group": slug, "duration": "7d"})
    check("a moderator cannot give the group %s, and is not asked for the owner's password" % slug, code == 403 and "attempts_left" not in answer and slug not in groups_of(plain), (code, answer))
code, answer = moderator.post("admin/user_grant", {"id": plain, "group": "gd_club", "duration": "7d"})
check("… but can give one without the panel", code == 200 and "gd_club" in groups_of(plain), (code, answer))
code, answer = moderator.post("admin/user_revoke", {"id": staff, "group_id": group_id("gd_staff")})
check("a moderator cannot take a group with the panel away", code == 403 and "gd_staff" in groups_of(staff), (code, answer))
change("INSERT INTO user_group_members (user_id, group_id, granted_at) VALUES (?, ?, NOW() + INTERVAL 5 DAY)", plain, group_id("gd_staff"))
code, answer = moderator.post("admin/user_revoke", {"id": plain, "group_id": group_id("gd_staff")})
check("… nor one that has yet to begin", code == 403 and "gd_staff" in groups_of(plain), (code, answer))
code, answer = moderator.post("admin/user_revoke", {"id": plain, "group_id": group_id("gd_club")})
check("… but can take one without it", code == 200 and "gd_club" not in groups_of(plain), (code, answer))

code, answer = owner.post("admin/user_delete", {"id": OWNER})
check("the owner's account cannot be deleted", code == 400 and value("SELECT COUNT(*) FROM users WHERE id = ?", OWNER) == 1, (code, answer))
code, answer = owner.post("admin/user_delete", {"id": plain, "confirm_password": _lib.ADMIN_PASS})
check("… another one can", code == 200 and value("SELECT COUNT(*) FROM users WHERE id = ?", plain) == 0, (code, answer))
code, answer = owner.post("admin/user_revoke", {"id": OWNER, "group_id": group_id("admin")})
check("the owner keeps the admin group", code == 400 and "admin" in groups_of(OWNER), (code, answer))
code, answer = owner.post("admin/group_delete", {"id": group_id("member")})
check("a group of the system cannot be deleted", code == 400 and group_id("member") is not None, (code, answer))
code, answer = owner.post("admin/group_delete", {"id": group_id("gd_staff")})
check("… one of your own can", code == 200 and group_id("gd_staff") is None, (code, answer))

report = change("INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash, ip, checked)"
                " VALUES ('Somebody', 'Old person', 'Old company', 'r@example.org', 'A title', 'https://example.org/x', ?, '192.0.2.1', 0)", "ab" * 20)
row = lambda: rows("SELECT * FROM reports WHERE id = ?", report)[0]
before = row()
for field in ("checked", "email", "company = 'x', representative"):
    code, answer = owner.post("admin/update_field", {"id": report, "field": field, "value": "hacked", "source": "reports"})
    check("a report's column outside the list cannot be written: %s" % field[:20], code == 400 and row() == before, (code, answer))
code, answer = owner.post("admin/update_field", {"id": report, "field": "company", "value": "New company", "source": "users"})
check("… nor a table outside the list", code == 400 and row() == before, (code, answer))
code, answer = owner.post("admin/update_field", {"id": report, "field": "company", "value": "New company", "source": "reports"})
check("… the company can", code == 200 and row()["company"] == "New company", (code, answer))

code, answer = owner.post("admin/save_settings", {"cookie_secure_mode": "always", "current_password": _lib.ADMIN_PASS})
check("cookies for https only cannot be switched on where there is no https",
      code == 400 and value("SELECT value FROM settings WHERE `key` = 'cookie_secure_mode'") != "always", (code, answer))

with open(HASH_FILE, encoding="utf-8") as f:
    kept = f.read()
now = lambda: open(HASH_FILE, encoding="utf-8").read()
code, answer = owner.post("admin/change_password", {"new_password": "Another-Pass-9x!"})
check("the panel's password does not change without the present one", code == 400 and now() == kept, (code, answer))
code, answer = owner.post("admin/change_password", {"current_password": WRONG, "new_password": "Another-Pass-9x!"})
check("… nor with a wrong one", code == 403 and answer.get("attempts_left") == 1 and now() == kept, (code, answer))
code, answer = owner.post("admin/change_password", {"current_password": WRONG, "new_password": "Another-Pass-9x!"})
check("the last wrong answer ends the session", code == 401 and answer.get("signed_out") is True and now() == kept, (code, answer))
check("… really", owner.call("admin/whitelist_status")[0] == 401)
forget_failures()

door = _lib.Browser(_lib.site())
door.page("?action=admin")
for n in range(3):
    code, answer = door.call("admin/login", "POST", {"username": _lib.ADMIN_USER, "password": WRONG, "csrf_token": door.csrf})
    check("a wrong password at the door is refused, attempt %d" % (n + 1), code == 401, (code, answer))
code, answer = door.call("admin/login", "POST", {"username": _lib.ADMIN_USER, "password": _lib.ADMIN_PASS, "csrf_token": door.csrf})
check("after three of them even the right one waits", code == 429 and door.call("admin/whitelist_status")[0] == 401, (code, answer))
forget_failures()

for name, key, back in (("half an hour without a move", "last_activity", 31 * 60), ("twelve hours after signing in", "login_time", 13 * 3600)):
    owner = _lib.Browser(_lib.site()).sign_in()
    check("the panel is open: %s" % name, owner.call("admin/whitelist_status")[0] == 200)
    was = owner.session(lambda text: re.sub(r"(%s\|i:)\d+" % key, r"\g<1>%d" % (time.time() - back), text))
    check("… the session's own file was found", key in was)
    code, answer = owner.call("admin/whitelist_status")
    check("… and closes %s" % name, code == 401, (code, json.dumps(answer)[:200]))
_lib.finish()
