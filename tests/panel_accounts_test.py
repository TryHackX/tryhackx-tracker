"""What the panel's account and group windows may change, for whom, and when they ask for the owner's password.  python tests/run.py panel_accounts"""
import json

import _lib
from _lib import change, check, mails, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, users_registration_enabled=1)
BASE = _lib.site()
settings(site_url=BASE)
OWNER = value("SELECT id FROM users WHERE username = ?", _lib.ADMIN_USER)
NEW = "Another-Pass-9x!"
PASS = {"confirm_password": _lib.ADMIN_PASS}


def of(user, column):
    return value("SELECT `%s` FROM users WHERE id = ?" % column, user)


def group_id(slug):
    return value("SELECT id FROM user_groups WHERE slug = ?", slug)


def member_of(user, slug):
    return value("SELECT COUNT(*) FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.slug = ?", user, slug) == 1


def reset_link(user):
    return _lib.php("echo userResetCreate($db, (int)$data);", user)


def link_works(token):
    return _lib.php("echo json_encode(userResetConsume($db, $data, false));", token) != "null"


staff = _lib.account("pa_staff", ["panel.access", "panel.reports.view"])
plain = _lib.account("pa_plain")
_lib.account("pa_mod", ["panel.access", "panel.users.view", "panel.users.edit", "panel.users.groups", "panel.moderation.view", "panel.moderation.handle"])
_lib.group("pa_club", ["index.browse"])
moderator = _lib.Browser(BASE).member("pa_mod")
owner = _lib.Browser(BASE).sign_in()

before = of(plain, "pass_hash")
code, answer = moderator.post("admin/user_update", {"id": plain, "password": NEW, "status": "banned"})
check("a helper cannot set a member's password, nor anything sent with it", code == 403 and of(plain, "pass_hash") == before and of(plain, "status") == "active", (code, answer))
code, answer = moderator.post("admin/user_update", {"id": plain, "email": "taken@example.org"})
check("… nor their address", code == 403 and of(plain, "email") == "pa_plain@example.org", (code, answer))
code, answer = moderator.post("admin/user_update", {"id": plain, "email_verified": 0})
check("… but can say whether it is confirmed", code == 200 and of(plain, "email_verified") == 0, (code, answer))
code, answer = moderator.post("admin/user_update", {"id": plain, "status": "banned"})
check("… block them", code == 200 and of(plain, "status") == "banned", (code, answer))
code, answer = moderator.post("admin/user_update", {"id": plain, "status": "active", "email_verified": 1})
check("… and let them back", code == 200 and of(plain, "status") == "active", (code, answer))
code, page = moderator.page("?action=admin-users")
check("their edit window has no address and no password to change", code == 200 and 'id="ue-status"' in page and 'id="ue-email"' not in page and 'id="ue-password"' not in page)
check("… the owner's has both", all('id="%s"' % one in owner.page("?action=admin-users")[1] for one in ("ue-email", "ue-password")))
new = {"username": "pa_made", "email": "pa_made@example.org", "password": NEW, "status": "active"}
for how in ("auto", "none"):
    code, answer = moderator.post("admin/user_create", dict(new, verify=how))
    check("a helper cannot make an account nobody confirms (%s)" % how, code == 403 and value("SELECT COUNT(*) FROM users WHERE username = 'pa_made'") == 0, (code, answer))
code, answer = moderator.post("admin/user_create", dict(new, verify="send"))
check("… one that gets the link they can", code == 200 and len(mails("pa_made@example.org")) == 1, (code, answer))

waits = _lib.account("pa_waits", email_verified=0)
_lib.php("userSyncVerifiedGroup($db, (int)$data);", waits)
may = lambda: len(json.loads(_lib.php("echo json_encode(userEffectivePermissions($db, (int)$data, getSettings($db, true)));", waits)))
before = may()
_lib.account("pa_looks", ["panel.access", "panel.users.view"])
looks = _lib.Browser(BASE).member("pa_looks")
for body in ({"email_verified": 1}, {"op": "verify_send"}):
    code, answer = looks.post("admin/user_update", dict(body, id=waits))
    check("who may only look at accounts cannot do that: %s" % list(body)[0], code == 403 and of(waits, "email_verified") == 0 and not mails("pa_waits@example.org"), (code, answer))
code, answer = looks.call("admin/fetch_users&search=pa_waits")
check("… and is not offered it", answer.get("can_edit") is False and answer.get("verify_required") is True, answer)
code, answer = moderator.post("admin/user_update", {"id": waits, "op": "verify_send"})
sent = mails("pa_waits@example.org")
check("a helper sends the link once more", code == 200 and len(sent) == 1 and "action=verify&token=" in sent[0]["text"] and value("SELECT COUNT(*) FROM user_tokens WHERE user_id = ? AND type = 'verify'", waits) == 1, (code, answer, sent))
_lib.refuse_mail(True)
code, answer = moderator.post("admin/user_update", {"id": waits, "op": "verify_send"})
_lib.refuse_mail(False)
check("… and is told when it did not go out", code == 502 and answer.get("code") == "failed" and "success" not in answer, (code, answer))
moderator.post("admin/user_update", {"id": waits, "op": "verify_send"})
code, answer = moderator.post("admin/user_update", {"id": waits, "op": "verify_send"})
check("… and when enough of them went already", code == 429 and answer.get("code") == "limit", (code, answer))
code, answer = moderator.post("admin/user_update", {"id": waits, "email_verified": 1})
check("… or takes the address as it is, and the account may do what a confirmed member may", code == 200 and member_of(waits, "verified") and may() > before + 10, (code, answer, before, may()))
code, answer = moderator.post("admin/user_update", {"id": waits, "op": "verify_send"})
check("a confirmed address needs no link", code == 400, (code, answer))
none = _lib.account("pa_none", email_verified=0)
change("UPDATE users SET email = NULL WHERE id = ?", none)
code, answer = moderator.post("admin/user_update", {"id": none, "op": "verify_send"})
check("an account without an address gets none", code == 400 and answer.get("code") == "no_address", (code, answer))
change("UPDATE users SET email_verified = 0 WHERE id = ?", staff)
code, answer = moderator.post("admin/user_update", {"id": staff, "op": "verify_send"})
check("… nor somebody who works in the panel, from a helper", code == 403 and not mails("pa_staff@example.org"), (code, answer))
change("UPDATE users SET email_verified = 1 WHERE id = ?", staff)
said = _lib.rows("SELECT summary FROM audit_log WHERE action = 'user.update' AND target_id = 'pa_waits' AND ok = 1 ORDER BY id")
check("the log names the account both times", len(said) >= 2 and all("pa_waits" in one["summary"] for one in said), said)

_lib.php("userGrantGroup($db, (int)$data, (int)userGroupBySlug($db, 'pa_club')['id'], null, 'test', '', false);", staff)
for name, target in (("another helper", staff), ("the owner", OWNER)):
    change("UPDATE users SET bio = 'About me' WHERE id = ?", target)
    code, answer = moderator.post("admin/user_bio", {"op": "clear", "id": target})
    check("a helper cannot clear the description of %s" % name, code == 403 and of(target, "bio") == "About me", (code, answer))
    code, answer = moderator.post("admin/user_media", {"op": "remove_avatar", "id": target})
    check("… nor take their picture down", code == 403, (code, answer))
change("UPDATE users SET bio = 'About me' WHERE id = ?", plain)
code, answer = moderator.post("admin/user_bio", {"op": "clear", "id": plain})
check("… a member's description they can", code == 200 and of(plain, "bio") is None, (code, answer))
code, answer = moderator.post("admin/user_revoke", {"id": staff, "group_id": group_id("pa_club")})
check("a helper takes no group from another helper", code == 403 and member_of(staff, "pa_club"), (code, answer))

code, answer = owner.post("admin/user_update", {"id": staff, "status": "banned"})
check("the owner blocks a helper without being asked for the password", code == 200 and of(staff, "status") == "banned", (code, answer))
code, answer = moderator.post("admin/user_update", {"id": staff, "status": "active"})
check("another helper does not let them back from the Users page", code == 403 and of(staff, "status") == "banned", (code, answer))
code, answer = moderator.post("admin/moderation_action", {"op": "lift", "user_id": staff, "what": "ban"})
check("… nor from the moderation block", code == 403 and answer.get("error") == "staff_ban" and of(staff, "status") == "banned", (code, answer))
warning = change("INSERT INTO user_warnings (user_id, reason, action, loud, by_name) VALUES (?, 'x', 'ban', 1, 'owner')", staff)
change("UPDATE users SET banned_until = NOW() + INTERVAL 5 DAY WHERE id = ?", staff)
code, answer = moderator.post("admin/moderation_action", {"op": "revoke", "id": warning, "lift_current": True})
check("… nor with a warning taken back", code == 200 and answer.get("lift_skipped") == "staff_ban" and of(staff, "status") == "banned", (code, answer))
code, answer = owner.post("admin/moderation_action", {"op": "lift", "user_id": staff, "what": "ban"})
check("the owner does", code == 200 and of(staff, "status") == "active", (code, answer))

victim = _lib.account("pa_victim")
thief = _lib.Browser(BASE).member("pa_victim")
thief.page("?action=account")
link = reset_link(victim)
thief.post("user_update", {"current_password": _lib.MEMBER_PASS, "email": "thief@example.org"})
check("somebody else holds the account and has started to change its address", thief.post("user_me", {})[1].get("user") is not None and of(victim, "pending_email") == "thief@example.org")
code, answer = owner.post("admin/user_update", {"id": victim, "password": NEW})
check("the owner sets a new password", code == 200 and answer.get("changed") == ["password"], (code, answer))
check("… that ends every session opened with the old one", not thief.post("user_me", {})[1].get("user"))
check("… and what was mailed before it", not link_works(link) and of(victim, "pending_email") is None)
check("… and the member finds a word about it", value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE '%password%'", victim) == 1)
link = reset_link(victim)
code, answer = owner.post("admin/user_update", {"id": victim, "email": "right@example.org"})
told = [one for one in mails("pa_victim@example.org") if "right@example.org" in one["text"]]
check("a new address set by the owner is told to the old one", code == 200 and of(victim, "email") == "right@example.org" and len(told) == 1, (code, answer))
check("… and voids the links mailed before", not link_works(link))
change("UPDATE users SET email_verified = 0 WHERE id = ?", victim)
owner.post("admin/user_update", {"id": victim, "email": "other@example.org"})
check("… an address nobody confirmed is told nothing", not mails("right@example.org"))

def asks(name, endpoint, body, done):
    code, answer = owner.post(endpoint, body)
    check("%s: not without the password" % name, code == 403 and "attempts_left" in answer and not done(), (code, list(answer)))
    code, answer = owner.post(endpoint, dict(body, **PASS))
    check("… with it, yes", code == 200 and done(), (code, list(answer)))
    return answer


def freely(name, endpoint, body, done):
    code, answer = owner.post(endpoint, body)
    check("%s needs no password" % name, code == 200 and done(), (code, answer))
    return answer


def saved(slug, *permissions, **more):
    return dict({"slug": slug, "name": slug, "permissions": {one: True for one in permissions}}, **more)


def holds(slug):
    return set(json.loads(_lib.php("echo json_encode(array_keys(userGroupPermissions(userGroupBySlug($db, $data)['permissions'] ?? null)));", slug)))


friend = _lib.account("pa_friend")
freely("an ordinary group", "admin/user_grant", {"id": friend, "group": "pa_club"}, lambda: member_of(friend, "pa_club"))
asks("the Admin group", "admin/user_grant", {"id": friend, "group": "admin"}, lambda: member_of(friend, "admin"))
was = of(friend, "pass_hash")
asks("a new password for somebody with the panel", "admin/user_update", {"id": friend, "password": NEW}, lambda: of(friend, "pass_hash") != was)
asks("a new address for somebody with the panel", "admin/user_update", {"id": friend, "email": "friend@example.org"}, lambda: of(friend, "email") == "friend@example.org")
asks("deleting an account", "admin/user_delete", {"id": friend}, lambda: of(friend, "id") is None)

club = group_id("pa_club")
freely("a group's own permission", "admin/group_save", saved("pa_club", "index.browse", "index.search", id=club), lambda: "index.search" in holds("pa_club"))
asks("a panel permission in a group", "admin/group_save", saved("pa_club", "index.browse", "panel.access", id=club), lambda: "panel.access" in holds("pa_club"))
freely("the same group saved again", "admin/group_save", saved("pa_club", "index.browse", "panel.access", id=club, description="Again"),
       lambda: value("SELECT description FROM user_groups WHERE id = ?", club) == "Again")
code, answer = owner.post("admin/group_save", dict(saved("pa_club", "index.browse", "panel.access", id=club, is_default=1), **PASS))
check("a group that opens the panel is never given to every new account", code == 400 and value("SELECT is_default FROM user_groups WHERE id = ?", club) == 0, (code, answer))
for slug in ("moderator", "admin"):
    group = _lib.rows("SELECT * FROM user_groups WHERE slug = ?", slug)[0]
    code, answer = owner.post("admin/group_save", dict(saved(slug, *json.loads(group["permissions"]), id=group["id"], name=group["name"], is_default=1), **PASS))
    check("… %s neither, password or not" % slug, code == 400 and value("SELECT is_default FROM user_groups WHERE id = ?", group["id"]) == 0, (code, answer))
member = group_id("member")
was = holds("member")
code, answer = owner.post("admin/group_save", dict(saved("member", "index.view", "panel.access", id=member, is_default=1), **PASS))
check("nor can the panel be added to the group every account has, and the answer names it", code == 400 and "panel.access" in answer.get("error", "") and holds("member") == was, (code, answer))
start = _lib.group("pa_start", ["index.view"])
settings(users_default_group="pa_start")
code, answer = owner.post("admin/group_save", dict(saved("pa_start", "index.view", "panel.reports.view", id=start), **PASS))
check("… nor to the one the settings give to new accounts", code == 400 and holds("pa_start") == {"index.view"}, (code, answer))
code, answer = owner.post("admin/group_save", saved("pa_start", "index.view", "index.browse", id=start, is_default=1))
check("an ordinary group can be both", code == 200 and value("SELECT is_default FROM user_groups WHERE id = ?", start) == 1, (code, answer))
change("UPDATE user_groups SET is_default = 1 WHERE slug = 'moderator'")
settings(users_default_group="admin")
fresh = _lib.account("pa_fresh")
check("whatever the database says, a new account does not get into the panel", not member_of(fresh, "moderator") and not member_of(fresh, "admin") and member_of(fresh, "pa_start") and member_of(fresh, "member"))
change("UPDATE user_groups SET is_default = 0 WHERE slug IN ('moderator', 'pa_start')")
settings(users_default_group="member")
asks("a new group with the panel", "admin/group_save", saved("pa_new", "panel.access"), lambda: group_id("pa_new") is not None)
moderators = group_id("moderator")
change("UPDATE user_groups SET permissions = JSON_REMOVE(permissions, '$.\"panel.reports.block\"') WHERE id = ?", moderators)
asks("the recommended set, when it brings a panel permission", "admin/group_recommended",
     {"id": moderators, "mode": "add", "expect": {"add": ["panel.reports.block"], "remove": []}}, lambda: "panel.reports.block" in holds("moderator"))

keys = lambda label: value("SELECT COUNT(*) FROM api_clients WHERE label = ?", label) == 1
freely("a key for the whitelist", "admin/api_client_create", {"label": "pa list", "scope": "whitelist"}, lambda: keys("pa list"))
for scope in ("users", "all"):
    asks("a key with the scope '%s'" % scope, "admin/api_client_create", {"label": "pa " + scope, "scope": scope}, lambda: keys("pa " + scope))

row = lambda: next(one for one in owner.call("admin/fetch_groups")[1]["groups"] if one["slug"] == "premium")
old = row()
change("UPDATE user_groups SET permissions = JSON_SET(permissions, '$.\"info.resize\"', TRUE) WHERE slug = 'premium'")
body = saved("premium", *old["permissions"], id=old["id"], name="Premium", description="New words", rev=old["rev"])
code, answer = owner.post("admin/group_save", body)
check("a group saved from an old page is not overwritten", code == 409 and answer.get("code") == "changed" and "info.resize" in holds("premium"), (code, answer))
now = row()
code, answer = owner.post("admin/group_save", dict(body, rev=now["rev"], permissions={one: True for one in now["permissions"]}))
check("… from a fresh one it is saved", code == 200 and "info.resize" in holds("premium") and row()["own"]["description"] == "New words", (code, answer))
_lib.finish()
