"""What has been written lately, and taking down in one go what one member wrote.  python tests/run.py cleanup_test"""
import json
import time

import _lib
from _lib import change, check, php, rows, settings, value

_lib.guard()
settings(users_enabled=1, comments_enabled=1, shout_enabled=1, wl_allow_description=1, tags_enabled=1, index_enabled=1, rate_limit_user_login=1000, cleanup_undo_days=7)
BASE = _lib.site()
SPAM = _lib.account("cl_spam")
OLA = _lib.account("cl_ola")
MOD = _lib.account("cl_mod", ["panel.access", "panel.moderation.view"])
CLEAN = _lib.account("cl_clean", ["panel.access", "panel.moderation.view", "panel.moderation.clean"])
owner = _lib.Browser(BASE).sign_in()
owner.page("?action=admin-moderation")
helper = _lib.Browser(BASE).member("cl_clean")
helper.page("?action=admin-moderation")
now = int(time.time())
hs = lambda n: ("%02x" % n) * 20
minutes = {"n": 0}


def ago(days=0):
    """Every entry a minute older than the one before."""
    minutes["n"] += 1
    return now - days * 86400 - minutes["n"] * 60


def comment(user, text, days=0, status="visible", torrent=1, **more):
    at = ago(days)
    row = {"info_hash": hs(torrent), "user_id": user, "body": text, "body_format": "bbcode", "status": status, **more}
    return change("INSERT INTO hash_comments (%s, created_at) VALUES (%s, FROM_UNIXTIME(?))" % (", ".join(row), ", ".join(["?"] * len(row))), *row.values(), at)


def shout(user, text, days=0, system=0):
    return change("INSERT INTO shouts (user_id, body, body_format, is_system, created_at) VALUES (?, ?, 'bbcode', ?, FROM_UNIXTIME(?))", user, text, system, ago(days))


def torrent(n, name, author=None, text=None, days=0, status="approved"):
    at = ago(days)
    credits = json.dumps([{"u": author, "k": "f", "t": at}], separators=(",", ":")) if author else None
    return change("INSERT INTO whitelist (info_hash, name, source, description, description_format, content_status, content_user_id, content_credits, content_reviewed_at, created_at) "
                  "VALUES (?, ?, 'web', ?, 'bbcode', ?, ?, ?, NOW(), '2020-01-01 00:00:00')", hs(n), name, text, status if text else "none", author, credits)


def tag(user, n, name, days=0):
    at = ago(days)
    change("INSERT INTO hash_tags (info_hash, tag, origin, added_by, created_at) VALUES (?, ?, 1, ?, FROM_UNIXTIME(?))", hs(n), name, user, at)
    change("INSERT INTO hash_tag_log (info_hash, tag, action, user_id, created_at) VALUES (?, ?, 'add', ?, FROM_UNIXTIME(?))", hs(n), name, user, at)


recent = lambda who, more="": who.call("admin/recent" + more)[1]
def clean(who, op, **body):
    return who.post("admin/cleanup", {"op": op, **body})


def finish(who, number):
    for _ in range(200):
        code, answer = clean(who, "step", cleanup=number)
        if code != 200 or answer["left"] == 0:
            return code, answer
    return 0, "never ends"


change("INSERT INTO tags (slug, name, status, origin, created_at) VALUES ('cheap-pills', 'Cheap pills', 'approved', 'member', NOW())")
for table in ("hash_comments", "shouts", "hash_tags", "hash_tag_log"):
    change("DELETE FROM " + table)
torrent(1, "A quiet torrent")
torrent(2, "Described by the spammer", SPAM, "[b]Buy[/b] pills <script>")
torrent(3, "Described long ago", SPAM, "An old and honest text", days=60)
torrent(4, "Described by Ola", OLA, "What Ola thinks")
edit = change("INSERT INTO wl_content_edits (whitelist_id, info_hash, description, description_format, status, user_id, created_at) "
              "VALUES ((SELECT id FROM whitelist WHERE info_hash = ?), ?, 'A proposal with pills', 'bbcode', 'pending', ?, FROM_UNIXTIME(?))", hs(4), hs(4), SPAM, ago())
first = comment(SPAM, "[b]Buy[/b] pills")
second = comment(SPAM, "Pills once more", status="pending")
old = comment(SPAM, "I liked it", days=60)
hers = comment(OLA, "Please stop")
guest = comment(None, "A guest was here", guest_tag="ab12", status="pending")
staff = comment(MOD, "A moderator writes")
line, other = shout(SPAM, "Pills!"), shout(OLA, "No pills")
site = shout(SPAM, "Said by the site", system=1)
tag(SPAM, 1, "x:cheap-pills")
tag(OLA, 4, "q:1080p")
thread = change("INSERT INTO message_threads (u_low, u_high) VALUES (?, ?)", *sorted((SPAM, OLA)))
change("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, 'a private word', 'bbcode')", thread, SPAM)

answer = recent(helper)
got = answer["rows"]
check("the newest of everybody, the newest first, of all four kinds", [r["at"] for r in got] == sorted((r["at"] for r in got), reverse=True) and {r["kind"] for r in got} == {"comment", "description", "shout", "tag"}, got)
check("nothing private, nothing the site said and nothing deleted is there", not any("private" in r["text"] or "Said by the site" in r["text"] for r in got))
words = {r["text"]: r for r in got}
check("words come without their markup, with the torrent's name", "Buy pills" in words and words["Buy pills"]["torrent"] == "A quiet torrent" and "Cheap pills" in words and words["Cheap pills"]["kind"] == "tag", list(words))
check("what waits for a decision says so", words["Pills once more"]["state"] == "pending" and words["A proposal with pills"]["state"] == "proposal")
check("a description is dated by its author's day, not by the torrent's", words["What Ola thinks"]["at"] > now - 3600 and words["An old and honest text"]["at"] < now - 50 * 86400)
check("a helper is offered to take down a member's, not a guest's and not the staff's", words["Buy pills"]["may_clean"] and not words["A guest was here"]["may_clean"] and not words["A moderator writes"]["may_clean"], words)
check("the owner also the staff's", {r["text"]: r for r in recent(owner)["rows"]}["A moderator writes"]["may_clean"])
mod = _lib.Browser(BASE).member("cl_mod")
mod.page("?action=admin-moderation")
check("without the permission nobody is", not any(r["may_clean"] for r in recent(mod)["rows"]) and mod.post("admin/cleanup", {"op": "count", "id": SPAM, "days": 7})[0] == 403)
check("one kind only, one person only", {r["kind"] for r in recent(helper, "&kinds=shout")["rows"]} == {"shout"} and {r["name"] for r in recent(helper, "&user=%d" % OLA)["rows"]} == {"cl_ola"})
paged, before = [], ""
for _ in range(20):
    page = json.loads(php("require_once 'includes/cleanup.php'; echo json_encode(recentEntries($db, $cfg, CLEANUP_KINDS, null, $data ?: null, 3));", before or 0))
    paged += [r["key"] for r in page["rows"]]
    if not page["next"]:
        break
    before = page["next"]
check("page after page gives every entry once", len(paged) == len(set(paged)) == len(got), (paged, len(got)))

code, answer = clean(helper, "count", id=SPAM, days=7)
check("it counts what the person wrote in those days, by kind", code == 200 and answer["counts"] == {"comment": 2, "description": 2, "shout": 1, "tag": 1}, answer)
check("a longer time takes in more", clean(helper, "count", id=SPAM, days=90)[1]["counts"] == {"comment": 3, "description": 3, "shout": 1, "tag": 1})
check("days that are no number of days are refused", [clean(helper, "count", id=SPAM, days=d)[0] for d in (0, -3, "x", None, 99999999)] == [400] * 5)
check("a helper cannot touch the staff nor the owner", [clean(helper, "start", id=i, days=7, kinds=["comment"])[0] for i in (MOD, CLEAN, value("SELECT id FROM users WHERE username = ?", _lib.ADMIN_USER))] == [403] * 3)
check("counting takes nothing down", value("SELECT COUNT(*) FROM hash_comments WHERE status = 'deleted'") == 0 and value("SELECT COUNT(*) FROM cleanups") == 0)

picture = lambda: (rows("SELECT id, status, body, delete_reason, deleted_by FROM hash_comments ORDER BY id"), rows("SELECT id, deleted_at IS NULL AS here, deleted_by FROM shouts ORDER BY id"),
                   rows("SELECT info_hash, description, description_format, content_status, content_user_id, content_credits FROM whitelist ORDER BY info_hash"),
                   rows("SELECT id, status, note FROM wl_content_edits ORDER BY id"), rows("SELECT info_hash, tag, origin, added_by, created_at, pending FROM hash_tags ORDER BY 1, 2"))
was = picture()
told = value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", SPAM)
change("DELETE FROM audit_log")
code, begun = clean(helper, "start", id=SPAM, days=7, kinds=["comment", "description", "shout", "tag"], reason="Pills")
check("starting only writes it down", code == 200 and begun["total"] == 6 and picture() == was, (code, begun))
code, answer = finish(helper, begun["cleanup"])
check("the steps take down all of it", code == 200 and value("SELECT COUNT(*) FROM hash_comments WHERE status = 'deleted' AND delete_reason = 'Pills' AND deleted_by = ? AND id IN (?, ?)", CLEAN, first, second) == 2
      and value("SELECT deleted_at IS NOT NULL FROM shouts WHERE id = ?", line) == 1 and value("SELECT description FROM whitelist WHERE info_hash = ?", hs(2)) is None
      and value("SELECT status FROM wl_content_edits WHERE id = ?", edit) == "rejected" and value("SELECT COUNT(*) FROM hash_tags WHERE added_by = ?", SPAM) == 0, answer)
check("… and nothing else: not what is older, not what others wrote, not what the site said",
      value("SELECT COUNT(*) FROM hash_comments WHERE status <> 'deleted' AND id IN (?, ?, ?, ?)", old, hers, guest, staff) == 4 and value("SELECT COUNT(*) FROM shouts WHERE deleted_at IS NULL AND id IN (?, ?)", other, site) == 2
      and value("SELECT description FROM whitelist WHERE info_hash = ?", hs(3)) == "An old and honest text" and value("SELECT description FROM whitelist WHERE info_hash = ?", hs(4)) == "What Ola thinks" and value("SELECT COUNT(*) FROM hash_tags") == 1)
check("a private message stays where it was", value("SELECT COUNT(*) FROM user_messages WHERE body = 'a private word'") == 1)
lines = rows("SELECT action, actor_name, target_id FROM audit_log")
check("the log has one line for all of it", lines == [{"action": "cleanup.run", "actor_name": "cl_clean", "target_id": "cl_spam"}], lines)
check("the person is not told", value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", SPAM) == told)
listed = recent(helper)["cleanups"]
check("the page lists it with what it took and until when it can be undone", len(listed) == 1 and listed[0]["gone"] == 6 and listed[0]["state"] == "done" and 6 * 86400 < listed[0]["until"] - now <= 8 * 86400, listed)

check("a moderator without the permission cannot undo", mod.post("admin/cleanup", {"op": "undo", "cleanup": begun["cleanup"]})[0] == 403)
change("UPDATE whitelist SET description = 'Ola wrote this meanwhile', content_status = 'approved', content_user_id = ? WHERE info_hash = ?", OLA, hs(2))
code, answer = clean(helper, "undo", cleanup=begun["cleanup"])
check("undoing puts back every piece whose place is free", code == 200 and answer["left"] == 0 and value("SELECT description FROM whitelist WHERE info_hash = ?", hs(2)) == "Ola wrote this meanwhile", answer)
change("UPDATE whitelist SET description = ?, content_user_id = ? WHERE info_hash = ?", was[2][1]["description"], SPAM, hs(2))
change("UPDATE whitelist SET content_credits = ? WHERE info_hash = ?", was[2][1]["content_credits"], hs(2))
check("… exactly as it was", picture() == was, [(a, b) for a, b in zip(picture(), was) if a != b])
check("… with its own line in the log", value("SELECT COUNT(*) FROM audit_log WHERE action = 'cleanup.undo' AND actor_name = 'cl_clean'") == 1)
check("undone twice: it says it is over", clean(helper, "undo", cleanup=begun["cleanup"])[0] == 409)

code, begun = clean(helper, "start", id=SPAM, days=7, kinds=["description"], reason="")
finish(helper, begun["cleanup"])
check("only the kinds that were ticked", value("SELECT COUNT(*) FROM hash_comments WHERE id IN (?, ?) AND status <> 'deleted'", first, second) == 2 and value("SELECT description FROM whitelist WHERE info_hash = ?", hs(2)) is None)
clean(helper, "undo", cleanup=begun["cleanup"])
check("a description comes back with its author", rows("SELECT description, content_user_id, content_credits FROM whitelist WHERE info_hash = ?", hs(2)) == [{k: was[2][1][k] for k in ("description", "content_user_id", "content_credits")}])
code, begun = clean(owner, "start", id=MOD, days=7, kinds=["comment"], reason="")
check("the owner takes down also what a moderator wrote", code == 200 and finish(owner, begun["cleanup"])[0] == 200 and value("SELECT status FROM hash_comments WHERE id = ?", staff) == "deleted")

for n in range(130):
    shout(SPAM, "Pills %d" % n)
code, begun = clean(helper, "start", id=SPAM, days=7, kinds=["shout"], reason="Flood")
code, answer = clean(helper, "step", cleanup=begun["cleanup"])
check("one request does a part", code == 200 and answer["left"] == begun["total"] - 100, (begun, answer))
change("DELETE FROM audit_log")
tick = lambda: php("require_once 'includes/cleanup.php'; echo cleanupTick($db, $cfg);")
tick()
check("the janitor leaves alone what a page is still doing", value("SELECT state FROM cleanups WHERE id = ?", begun["cleanup"]) == "running")
change("UPDATE cleanups SET touched_at = NOW() - INTERVAL 5 MINUTE WHERE id = ?", begun["cleanup"])
tick()
check("… and finishes what a closed page has left, in the name of whoever began", value("SELECT state FROM cleanups WHERE id = ?", begun["cleanup"]) == "done"
      and value("SELECT COUNT(*) FROM shouts WHERE user_id = ? AND deleted_at IS NULL AND is_system = 0", SPAM) == 0 and rows("SELECT actor_name FROM audit_log WHERE action = 'cleanup.run'") == [{"actor_name": "cl_clean"}])
change("UPDATE cleanups SET done_at = NOW() - INTERVAL 8 DAY WHERE id = ?", begun["cleanup"])
check("after its days it cannot be undone", clean(helper, "undo", cleanup=begun["cleanup"])[0] == 409)
tick()
check("… and what it kept is gone", value("SELECT COUNT(*) FROM cleanup_items WHERE cleanup_id = ?", begun["cleanup"]) == 0 and value("SELECT COUNT(*) FROM cleanups WHERE id = ?", begun["cleanup"]) == 0)

page = _lib.window(owner)
if page:
    page.goto(BASE + "?action=admin-moderation#recent")
    page.wait_for_selector(".mr-row")
    page.click(".mr-row:has-text('Buy pills') .mr-name")
    page.wait_for_selector("#mr-user:not(.d-hidden)")
    page.wait_for_function("() => [...document.querySelectorAll('.mr-row .mr-name')].every(b => b.textContent === 'cl_spam')")
    page.click(".mr-row .btn-outline-danger")
    page.wait_for_selector(".mr-kinds input:not(:disabled)", state="attached")
    page.wait_for_function("() => !document.querySelector('.modal.show .btn-danger').disabled")
    check("the window counts before anything goes", "comments 2" in " ".join(page.inner_text(".mr-kinds").split()), page.inner_text(".mr-kinds"))
    page.click(".modal.show .btn-danger")
    page.wait_for_function("() => [...document.querySelectorAll('.toast-body')].some(b => b.textContent.includes('Taken down'))")
    page.wait_for_selector(".mr-cleanup:has-text('cl_spam') .btn-outline-warning")
    check("one press takes it down, and the page offers to undo it", value("SELECT COUNT(*) FROM hash_comments WHERE id IN (?, ?) AND status = 'deleted'", first, second) == 2)
    page.locator(".mr-cleanup:has-text('cl_spam') .btn-outline-warning").first.click()
    page.click("#commonConfirm-ok")
    page.wait_for_function("() => document.querySelector('.mr-row') !== null")
    end = time.time() + 15
    while value("SELECT COUNT(*) FROM hash_comments WHERE id IN (?, ?) AND status <> 'deleted'", first, second) < 2 and time.time() < end:
        time.sleep(0.2)
    check("… which puts it back", value("SELECT COUNT(*) FROM hash_comments WHERE id IN (?, ?) AND status <> 'deleted'", first, second) == 2 and page.errors == [], page.errors)
_lib.finish()
