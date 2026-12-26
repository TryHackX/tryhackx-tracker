#!/usr/bin/env python3
"""The endpoints that apply the 1.56.x audit's answers, over real HTTP:
python tests/audit_core_test.py      (needs the local server and a bootstrapped database)"""
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.request

import _lib

_lib.guard()

BASE = _lib.site()
ADMIN_USER = os.environ.get("SMOKE_ADMIN_USER", "admin")
ADMIN_PASS = os.environ.get("SMOKE_ADMIN_PASS", "admin123")
NEW_ADMIN_PASS = "NewPass123!x"
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
HASH_FILE = os.path.join(ROOT, "config", "hash.txt")
PASS = "SmokePass123!"
BOOT = ("$root = '" + ROOT.replace("\\", "/") + "';"
        "require_once $root . '/includes/bootstrap.php'; siteLoad();"
        "$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);")

NAMES = ["audhttp", "audtarget", "audmoder", "audstaff", "audplain",
         "audrep1", "audrep2", "audfa", "audfb", "audma", "audmb", "audpa", "audpb"]

fails = 0
n = 0


def check(name, cond, info=""):
    global fails, n
    n += 1
    print(("PASS " if cond else "FAIL ") + name + ("" if cond or not info else "  -> " + str(info)[:300]))
    if not cond:
        fails += 1


def php(code):
    p = subprocess.run(["php", "-d", "display_errors=1", "-d", "error_reporting=E_ALL & ~E_DEPRECATED", "-r", BOOT + code],
                       capture_output=True, text=True, cwd=ROOT, encoding="utf-8", errors="replace")
    if p.returncode != 0:
        print("php failed: " + (p.stderr or p.stdout)[:400])
    return p.stdout.strip()


def sql(statement):
    """One statement, nothing read back — the fixture knob these checks turn between requests."""
    return php("$db->exec(\"" + statement + "\");")


def col(query):
    return php("echo (string)($db->query(\"" + query + "\")->fetchColumn() ?? '');")


def clear_throttles():
    for f in ("login_attempts.json", "rate_limits.json", "rate_limits.json.lock"):
        try:
            os.remove(os.path.join(ROOT, "config", f))
        except OSError:
            pass


class Client:
    """One browser. `page` scrapes the CSRF token the way a form or the panel shell hands it over."""

    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))
        self.csrf = None

    def page(self, action=""):
        with self.opener.open(BASE + "?action=" + action, timeout=30) as r:
            html = r.read().decode("utf-8", "replace")
        m = (re.search(r'name="csrf_token"[^>]*value="([^"]+)"', html)
             or re.search(r'data-csrf="([^"]+)"', html))
        if m:
            self.csrf = m.group(1)
        return r.status, html

    def call(self, endpoint, body=None):
        url = BASE + "api.php?endpoint=" + endpoint
        data = None
        h = {"Accept": "application/json"}
        if body is not None:
            body = dict(body)
            if self.csrf and "csrf_token" not in body:
                body["csrf_token"] = self.csrf
            data = json.dumps(body).encode()
            h["Content-Type"] = "application/json"
            if self.csrf:
                h["X-CSRF-Token"] = self.csrf
        req = urllib.request.Request(url, data=data, method="POST" if data is not None else "GET", headers=h)
        try:
            with self.opener.open(req, timeout=30) as r:
                return r.status, json.loads(r.read().decode() or "{}")
        except urllib.error.HTTPError as e:
            try:
                return e.code, json.loads(e.read().decode() or "{}")
            except Exception:
                return e.code, {}

    def sign_in(self, username, password=PASS):
        self.page("login")
        return self.call("user_login", {"login": username, "password": password})

    def open_admin(self):
        self.page("admin")
        return self.call("admin/login", {"username": ADMIN_USER, "password": ADMIN_PASS})


clear_throttles()
was = {k: php("echo $cfg['" + k + "'] ?? '';") for k in ("users_enabled", "friends_enabled", "pm_enabled", "pm_max_per_day", "fav_max_per_user", "auth_bridge_ttl")}
admin_name = php("echo (string)($cfg['admin_username'] ?? 'admin');") or "admin"
hash_backup = open(HASH_FILE, "rb").read() if os.path.isfile(HASH_FILE) else None
mirror_backup = json.loads(php(
    "$st = $db->prepare('SELECT id, pass_hash, sessions_valid_from FROM users WHERE username = ?');"
    "$st->execute(['" + admin_name + "']); $r = $st->fetch(PDO::FETCH_ASSOC);"
    "if ($r) { echo json_encode(['made' => false] + $r); }"
    "else {"
    "  $db->prepare('INSERT INTO users (username, email, pass_hash, email_verified) VALUES (?, NULL, ?, 1)')"
    "     ->execute(['" + admin_name + "', ADMIN_PASSWORD_HASH]);"
    "  $id = (int)$db->lastInsertId();"
    "  $g = (int)($db->query(\"SELECT id FROM user_groups WHERE slug = 'admin'\")->fetchColumn() ?: 0);"
    "  if ($g > 0) { $db->prepare(\"INSERT IGNORE INTO user_group_members (user_id, group_id, granted_by, note)"
    " VALUES (?, ?, 'audit test', 'panel admin')\")->execute([$id, $g]); }"
    "  echo json_encode(['made' => true, 'id' => $id, 'pass_hash' => '', 'sessions_valid_from' => 0]);"
    "}") or "{}")

php("setSetting($db, 'users_enabled', '1'); setSetting($db, 'friends_enabled', '1'); setSetting($db, 'pm_enabled', '1');")
ids = json.loads(php(
    "$names = ['" + "','".join(NAMES) + "'];"
    "$in = \"'\" . implode(\"','\", $names) . \"'\";"
    "$db->exec(\"DELETE FROM user_tokens WHERE user_id IN (SELECT id FROM users WHERE username IN ($in))\");"
    "$db->exec(\"DELETE FROM users WHERE username IN ($in)\");"
    "$db->exec(\"DELETE FROM user_groups WHERE slug = 'audgrp'\");"
    "foreach ($names as $u) { userCreate($db, $cfg, $u, $u . '@example.org', '" + PASS + "', '127.0.0.1'); }"
    "$db->exec(\"UPDATE users SET email_verified = 1, pm_who = 'all' WHERE username IN ($in)\");"
    "$db->prepare(\"INSERT INTO user_groups (slug, name, description, color, priority, is_default, is_system, permissions)"
    " VALUES ('audgrp', 'Audit Mod', 'tests/audit_core_test.py', '', 400, 0, 0, ?)\")"
    "   ->execute([json_encode(['panel.access' => true, 'panel.users.edit' => true])]);"
    "$g = userGroupBySlug($db, 'audgrp');"
    "$ids = []; foreach ($names as $u) { $st = $db->prepare('SELECT id FROM users WHERE username = ?'); $st->execute([$u]); $ids[$u] = (int)$st->fetchColumn(); userSyncVerifiedGroup($db, $ids[$u]); }"
    "userGrantGroup($db, $ids['audmoder'], (int)$g['id'], null, 'audit test', '', false);"
    "userGrantGroup($db, $ids['audstaff'], (int)$g['id'], null, 'audit test', '', false);"
    "$t = pmThreadFor($db, $ids['audrep1'], $ids['audrep2']);"
    "$ins = $db->prepare('INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, ?, ?)');"
    "$ins->execute([(int)$t['id'], $ids['audrep2'], 'the line complained about', 'bbcode']); $m1 = (int)$db->lastInsertId();"
    "$ins->execute([(int)$t['id'], $ids['audrep2'], 'a second line', 'bbcode']); $m2 = (int)$db->lastInsertId();"
    "$rep = $db->prepare('INSERT INTO message_reports (message_id, context_id, thread_id, reporter_id, reported_user_id, reason) VALUES (?, NULL, ?, ?, ?, ?)');"
    "$rep->execute([$m1, (int)$t['id'], $ids['audrep1'], $ids['audrep2'], 'rude']); $ids['r1'] = (int)$db->lastInsertId();"
    "$rep->execute([$m2, (int)$t['id'], $ids['audrep1'], $ids['audrep2'], 'rude again']); $ids['r2'] = (int)$db->lastInsertId();"
    "$ids['thread'] = (int)$t['id']; $ids['group'] = (int)$g['id']; echo json_encode($ids);") or "{}")
check("every fixture account exists", all(ids.get(u, 0) > 0 for u in NAMES), ids)
check("the two reports and the group exist", ids.get("r1", 0) > 0 and ids.get("r2", 0) > 0 and ids.get("group", 0) > 0, ids)
check("the owner is mirrored into the user list", int(mirror_backup.get("id") or 0) > 0, mirror_backup)

try:
    clear_throttles()
    sql("UPDATE users SET status = 'banned', banned_until = NOW() - INTERVAL 1 DAY WHERE id = " + str(ids["audhttp"]))
    st, j = Client().sign_in("audhttp")
    check("a ban that ran out yesterday lets the account back in", st == 200 and j.get("success") is True, (st, j))
    sql("UPDATE users SET status = 'banned', banned_until = NOW() + INTERVAL 1 DAY WHERE id = " + str(ids["audhttp"]))
    st, j = Client().sign_in("audhttp")
    check("a ban that runs until tomorrow turns it away with 403", st == 403, (st, j))
    sql("UPDATE users SET status = 'banned', banned_until = NULL WHERE id = " + str(ids["audhttp"]))
    st, j = Client().sign_in("audhttp")
    check("a ban with no date at all is still a ban", st == 403, (st, j))
    sql("UPDATE users SET status = 'active', banned_until = NULL WHERE id = " + str(ids["audhttp"]))

    clear_throttles()
    me = Client()
    st, j = me.sign_in("audhttp")
    check("the member signs in for the budget check", st == 200 and j.get("success"), (st, j))
    clear_throttles()
    codes = []
    for i in range(21):
        st, j = me.call("user_update", {"current_password": "definitely-not-it", "new_password": NEW_ADMIN_PASS})
        codes.append(st)
    check("the twenty attempts the budget allows are answered, not throttled",
          codes[:20] == [403] * 20, codes[:20])
    check("the twenty-first is refused with 429", codes[20] == 429, codes)
    clear_throttles()

    panel = Client()
    st, j = panel.open_admin()
    check("the panel signs in", st == 200 and j.get("success"), (st, j))

    sql("UPDATE users SET status = 'banned', banned_until = '2030-01-01 00:00:00' WHERE id = " + str(ids["audtarget"]))
    st, j = panel.call("admin/user_update", {"id": ids["audtarget"], "status": "active"})
    check("the Users page lifts the ban", st == 200 and "status" in (j.get("changed") or []), (st, j))
    left = col("SELECT IFNULL(banned_until, 'NULL') FROM users WHERE id = " + str(ids["audtarget"]))
    check("… and takes the date with it, so the janitor cannot undo a later ban", left == "NULL", left)
    sql("UPDATE users SET banned_until = '2030-01-01 00:00:00' WHERE id = " + str(ids["audtarget"]))
    st, j = panel.call("admin/user_update", {"id": ids["audtarget"], "status": "banned"})
    left = col("SELECT IFNULL(banned_until, 'NULL') FROM users WHERE id = " + str(ids["audtarget"]))
    check("a ban made here carries no date either", st == 200 and left == "NULL", (st, left))
    sql("UPDATE users SET status = 'active', banned_until = NULL WHERE id = " + str(ids["audtarget"]))

    st, j = panel.call("admin/message_report_action",
                       {"id": ids["r1"], "action": "close", "note": "n1", "reply": "r1"})
    check("the report closes with a note and an answer", st == 200 and j.get("status") == "closed", (st, j))
    st, j = panel.call("admin/message_report_action",
                       {"id": ids["r1"], "action": "reopen", "note": "", "reply": ""})
    check("reopening answers 200", st == 200 and j.get("status") == "open", (st, j))
    row = json.loads(php("$st = $db->prepare('SELECT status, note, reply FROM message_reports WHERE id = ?');"
                         "$st->execute([" + str(ids["r1"]) + "]); echo json_encode($st->fetch(PDO::FETCH_ASSOC) ?: []);") or "{}")
    check("… and keeps the note and the answer the first moderator left",
          row.get("note") == "n1" and row.get("reply") == "r1" and row.get("status") == "open", row)

    st, j = panel.call("admin/message_report_action",
                       {"id": ids["r2"], "action": "ban", "days": 0, "note": "", "reply": ""})
    check("a ban with no number of days answers 200", st == 200 and j.get("action") == "ban", (st, j))
    who = json.loads(php("$st = $db->prepare('SELECT status, IFNULL(banned_until, \\'NULL\\') AS until FROM users WHERE id = ?');"
                         "$st->execute([" + str(ids["audrep2"]) + "]); echo json_encode($st->fetch(PDO::FETCH_ASSOC) ?: []);") or "{}")
    check("… and is stored as a date far enough away to mean for ever",
          who.get("status") == "banned" and who.get("until") == "2099-12-31 23:59:59", who)
    st, j = panel.call("admin/message_report_action", {"id": ids["r2"], "action": "unban", "note": "", "reply": ""})
    who = json.loads(php("$st = $db->prepare('SELECT status, IFNULL(banned_until, \\'NULL\\') AS until FROM users WHERE id = ?');"
                         "$st->execute([" + str(ids["audrep2"]) + "]); echo json_encode($st->fetch(PDO::FETCH_ASSOC) ?: []);") or "{}")
    check("… and this card can lift the ban it made",
          st == 200 and who.get("status") == "active" and who.get("until") == "NULL", (st, who))

    sql("UPDATE users SET status = 'banned', banned_until = NULL WHERE id = " + str(ids["audrep2"]))
    panel.call("admin/message_report_action", {"id": ids["r2"], "action": "reopen"})
    st, j = panel.call("admin/message_report_action", {"id": ids["r2"], "action": "ban", "days": 7, "note": "", "reply": ""})
    check("a timed ban over the owner's permanent one is refused with 409",
          st == 409 and j.get("error") == "ban_is_permanent", (st, j))
    st, j = panel.call("admin/message_report_action", {"id": ids["r2"], "action": "unban", "note": "", "reply": ""})
    check("… and lifting it from here is refused with 403", st == 403 and j.get("error") == "ban_is_permanent", (st, j))
    still = col("SELECT status FROM users WHERE id = " + str(ids["audrep2"]))
    check("… and the account is still banned after both refusals", still == "banned", still)
    sql("UPDATE users SET status = 'active', banned_until = NULL WHERE id = " + str(ids["audrep2"]))

    st, j = panel.call("admin/save_settings", {"fav_max_per_user": "99999"})
    check("Settings accepts the save", st == 200 and j.get("success"), (st, j))
    check("… with the favourites ceiling clamped to its maximum",
          col("SELECT `value` FROM settings WHERE `key` = 'fav_max_per_user'") == "5000")
    st, j = panel.call("admin/save_settings", {"auth_bridge_ttl": "99999"})
    check("… and the bridge ticket's lifetime clamped to its own",
          st == 200 and col("SELECT `value` FROM settings WHERE `key` = 'auth_bridge_ttl'") == "900", (st, j))

    try:
        st, j = panel.call("admin/change_password",
                           {"current_password": ADMIN_PASS, "new_password": NEW_ADMIN_PASS})
        check("the owner changes the panel password", st == 200 and j.get("success"), (st, j))
        check("the file the panel reads holds the new password",
              php("echo password_verify('" + NEW_ADMIN_PASS + "', trim((string)file_get_contents('"
                  + HASH_FILE.replace("\\", "/") + "'))) ? '1' : '0';") == "1")
        check("… and so does the mirror row the account sign-in checks",
              php("$st = $db->prepare('SELECT pass_hash FROM users WHERE username = ?');"
                  "$st->execute(['" + admin_name + "']);"
                  "echo password_verify('" + NEW_ADMIN_PASS + "', (string)$st->fetchColumn()) ? '1' : '0';") == "1")
        check("… and the old one opens neither",
              php("$st = $db->prepare('SELECT pass_hash FROM users WHERE username = ?');"
                  "$st->execute(['" + admin_name + "']);"
                  "echo password_verify('" + ADMIN_PASS + "', (string)$st->fetchColumn()) ? '1' : '0';") == "0")
    finally:
        if hash_backup is not None:
            with open(HASH_FILE, "wb") as fh:
                fh.write(hash_backup)
        if mirror_backup.get("pass_hash"):
            php("$db->prepare('UPDATE users SET pass_hash = ?, sessions_valid_from = ? WHERE username = ?')"
                "->execute([" + json.dumps(mirror_backup.get("pass_hash", "")) + ", "
                + str(int(mirror_backup.get("sessions_valid_from") or 0)) + ", '" + admin_name + "']);")
    check("the panel password is the one the suite started with",
          php("echo password_verify('" + ADMIN_PASS + "', trim((string)file_get_contents('"
              + HASH_FILE.replace("\\", "/") + "'))) ? '1' : '0';") == "1")
    st, j = Client().open_admin()
    check("… and it still opens the panel", st == 200 and j.get("success"), (st, j))

    mod = Client()
    st, j = mod.sign_in("audmoder")
    check("the moderator signs in", st == 200 and j.get("success"), (st, j))
    st, j = mod.call("admin/user_update", {"id": ids["audplain"], "status": "banned"})
    check("a moderator with panel.users.edit may ban an ordinary member",
          st == 200 and "status" in (j.get("changed") or []), (st, j))
    sql("UPDATE users SET status = 'active', banned_until = NULL WHERE id = " + str(ids["audplain"]))
    st, j = mod.call("admin/user_update", {"id": ids["audstaff"], "status": "banned"})
    check("… and may not ban somebody who can open the panel",
          st == 403, (st, j))
    check("… who is, in fact, still active",
          col("SELECT status FROM users WHERE id = " + str(ids["audstaff"])) == "active")

    php("$db->prepare(\"INSERT INTO user_friends (user_id, friend_id, status, accepted_at) VALUES (?, ?, 'accepted', NOW())\")"
        "->execute([" + str(ids["audfb"]) + ", " + str(ids["audfa"]) + "]);")
    fa = Client()
    st, j = fa.sign_in("audfa")
    check("the follower signs in", st == 200 and j.get("success"), (st, j))
    st, j = fa.call("user_people", {"op": "follow", "user": "audfb"})
    check("following somebody who already holds the friendship says 'friends'",
          st == 200 and j.get("state") == "friends", (st, j))
    pair = col("SELECT COUNT(*) FROM user_friends WHERE (user_id = " + str(ids["audfa"]) + " AND friend_id = " + str(ids["audfb"])
               + ") OR (user_id = " + str(ids["audfb"]) + " AND friend_id = " + str(ids["audfa"]) + ")")
    check("… without a second row", pair == "1", pair)
    asked = col("SELECT COUNT(*) FROM user_notifications WHERE user_id = " + str(ids["audfb"]) + " AND type = 'friend_request'")
    check("… and without asking a question that is already answered", asked == "0", asked)

    php("$db->exec('DELETE FROM user_friends WHERE user_id IN (" + str(ids["audfa"]) + "," + str(ids["audfb"])
        + ") OR friend_id IN (" + str(ids["audfa"]) + "," + str(ids["audfb"]) + ")');"
        "$db->exec('DELETE FROM user_notifications WHERE user_id = " + str(ids["audfb"]) + "');")
    st1, j1 = fa.call("user_people", {"op": "follow", "user": "audfb"})
    st2, j2 = fa.call("user_people", {"op": "follow", "user": "audfb"})
    check("asking twice is answered twice", st1 == 200 and st2 == 200, (st1, j1, st2, j2))
    check("… and delivers exactly one request, not one per click",
          col("SELECT COUNT(*) FROM user_notifications WHERE user_id = " + str(ids["audfb"])
              + " AND type = 'friend_request'") == "1")
    check("… from exactly one row", col("SELECT COUNT(*) FROM user_friends WHERE user_id = " + str(ids["audfa"])
                                        + " AND friend_id = " + str(ids["audfb"]) + "") == "1")

    php("$db->prepare('INSERT INTO user_blocks (user_id, blocked_id, hide_profile) VALUES (?, ?, 1)')"
        "->execute([" + str(ids["audmb"]) + ", " + str(ids["audma"]) + "]);")
    ma = Client()
    st, j = ma.sign_in("audma")
    check("the blocked reader signs in", st == 200 and j.get("success"), (st, j))
    st, j = ma.call("user_messages&with=audmb")
    check("a hidden block answers not-found for the whole conversation", st == 404, (st, j))
    st, j = ma.call("user_messages", {"op": "send", "to": "audmb", "body": "x"})
    check("… and a message to them says the same word the profile does", st == 404 and j.get("error") == "not_found", (st, j))
    php("$db->exec('UPDATE user_blocks SET hide_profile = 0 WHERE user_id = " + str(ids["audmb"])
        + " AND blocked_id = " + str(ids["audma"]) + "');")
    st, j = ma.call("user_messages", {"op": "send", "to": "audmb", "body": "x"})
    check("a plain block says 'blocked' instead", st == 403 and j.get("error") == "blocked", (st, j))
    st, j = ma.call("user_messages&with=audmb")
    check("… and the conversation is readable again", st == 200 and j.get("success") is True, (st, j))

    php("setSetting($db, 'pm_max_per_day', '1');")
    pa = Client()
    st, j = pa.sign_in("audpa")
    check("the sender signs in", st == 200 and j.get("success"), (st, j))
    st, j = pa.call("user_messages", {"op": "send", "to": "audpb", "body": "the one message of the day", "format": "bbcode"})
    check("the message the ceiling allows goes through", st == 200 and j.get("success"), (st, j))
    st, j = pa.call("user_messages", {"op": "send", "to": "audpb", "body": "and one too many", "format": "bbcode"})
    check("the next one is refused with 429 and named", st == 429 and j.get("error") == "day_limit", (st, j))
    check("… and nothing was written", col("SELECT COUNT(*) FROM user_messages WHERE sender_id = " + str(ids["audpa"])) == "1")

finally:
    idlist = ",".join(str(ids.get(u, 0)) for u in NAMES) or "0"
    php("$ids = [" + idlist + "];"
        "$in = implode(',', array_map('intval', $ids)) ?: '0';"
        "$db->exec(\"DELETE FROM message_reports WHERE reporter_id IN ($in) OR reported_user_id IN ($in)\");"
        "$db->exec(\"DELETE FROM user_messages WHERE thread_id IN (SELECT id FROM message_threads WHERE u_low IN ($in) OR u_high IN ($in))\");"
        "$db->exec(\"DELETE FROM message_threads WHERE u_low IN ($in) OR u_high IN ($in)\");"
        "$db->exec(\"DELETE FROM user_friends WHERE user_id IN ($in) OR friend_id IN ($in)\");"
        "$db->exec(\"DELETE FROM user_blocks WHERE user_id IN ($in) OR blocked_id IN ($in)\");"
        "$db->exec(\"DELETE FROM user_notifications WHERE user_id IN ($in)\");"
        "$db->exec(\"DELETE FROM user_tokens WHERE user_id IN ($in)\");"
        "$db->exec(\"DELETE FROM user_twofa WHERE user_id IN ($in)\");"
        "$db->exec(\"DELETE FROM user_group_members WHERE user_id IN ($in)\");"
        "$db->exec(\"DELETE FROM users WHERE id IN ($in)\");"
        "$db->exec(\"DELETE FROM user_groups WHERE slug = 'audgrp'\");"
        + "".join("setSetting($db, '%s', '%s');" % (k, v) for k, v in was.items() if v != ""))
    if mirror_backup.get("made") and int(mirror_backup.get("id") or 0) > 0:
        php("$id = " + str(int(mirror_backup["id"])) + ";"
            "$db->exec(\"DELETE FROM user_group_members WHERE user_id = $id\");"
            "$db->exec(\"DELETE FROM users WHERE id = $id\");")
    if hash_backup is not None:
        with open(HASH_FILE, "wb") as fh:
            fh.write(hash_backup)
    clear_throttles()

print("\n%d checks, %d failed" % (n, fails))
sys.exit(1 if fails else 0)
