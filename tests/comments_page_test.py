"""Comments under a torrent: a link leads to its comment or says that it is gone, what was written is not said to have failed, and the numbers and buttons are true.  python tests/run.py comments_page"""
import re

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, skip, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, tracker_mode="blacklist", comments_enabled=1, comments_per_page=5, comments_expanded=0, comments_reply_depth=3, comment_links=1, comment_edit_minutes=15,
         comment_delete_own_minutes=60, comments_guest_review=1, comment_max_chars=500, antispam_enabled=0, antispam_new_days=0, rate_limit_user_login=1000, rep_enabled=0, wl_allow_description=0, profiles_enabled=1, sounds_enabled=0,
         default_language="en", index_keep_saved="forever", index_max_rows=1000000)
CAPTCHA = _lib.solve_captcha()
BASE = _lib.site()
RIGHTS = ["index.view", "index.browse", "index.search", "comment.view", "comment.post", "comment.reply", "comment.edit_own", "comment.delete_own"]
ids = {n: _lib.account(n, RIGHTS + (["comment.moderate"] if n == "cp_mod" else [])) for n in ("cp_ann", "cp_bob", "cp_cat", "cp_mod")}
ann, bob, cat, mod = (Browser(BASE).member(n) for n in ids)
change("UPDATE user_groups SET permissions = JSON_MERGE_PATCH(permissions, '{\"index.view\":true,\"index.browse\":true,\"index.search\":true,\"comment.view\":true,\"comment.post\":true,\"comment.reply\":true}') WHERE slug = 'guest'")
guest = Browser(BASE)
guest.page("?action=home")
H, OTHER, EMPTY = ("c7" * 19 + n for n in ("01", "02", "03"))
for one in (H, OTHER, EMPTY):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seen, protected_until, total_size) VALUES (?, ?, 'done', NOW(), NOW(), NOW() + INTERVAL 9 DAY, 1000)", one, "Torrent " + one[-2:])
put = lambda who, words, parent=0, status="visible", hash=H, seconds=600: change(
    "INSERT INTO hash_comments (info_hash, user_id, guest_tag, body, status, parent_id, root_id, depth, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW() - INTERVAL ? SECOND)",
    hash, ids.get(who), None if who else "abcd", words, status, parent or None, parent or None, 1 if parent else 0, seconds)
post = lambda one, words, **more: one.post("comment_post", {"hash": H, "body": words, **more})
page_of = lambda more="", one=ann: one.call("comment_list&hash=" + H + more)[1]
top = lambda answer: [r["id"] for r in answer["rows"]]

all_of = [put("cp_ann", "comment number %d" % n) for n in range(1, 18)]
reply = put("cp_bob", "a reply far down", parent=all_of[2])
for n in range(14):
    put("cp_cat", "one more reply %d" % n, parent=all_of[2])
deep = put("cp_bob", "the last of many replies", parent=all_of[2])
newest = page_of("&find=%d" % all_of[-2])
check("a link to a comment of the newest page opens that page", newest["found"] == "here" and top(newest) == all_of[-5:] and newest["earlier"] is True and newest["later"] is False, newest)
old = page_of("&find=%d" % all_of[4])
check("a link to an old one opens the page it is on, and says that there are newer ones", old["found"] == "earlier" and top(old) == all_of[:5] and old["earlier"] is False and old["later"] is True, (old["found"], top(old)))
inside = page_of("&find=%d" % deep)
thread = next(r for r in inside["rows"] if r["id"] == all_of[2])["thread"]["rows"]
check("… also when it is a reply, past the first ten", inside["found"] == "earlier" and deep in [r["id"] for r in thread] and len(thread) == 16, (inside["found"], len(thread)))
walked, answer = top(old), old
while answer["later"]:
    answer = page_of("&after=%d" % walked[-1])
    walked += top(answer)
check("from there the newer pages follow without a gap", walked == all_of, walked)
lost = put("cp_ann", "taken back", status="deleted")
held = put(None, "a guest's words", status="pending")
elsewhere = put("cp_ann", "under another torrent", hash=OTHER)
gone = {n: (page_of("&find=%d" % n)["found"], top(page_of("&find=%d" % n)) == all_of[-5:]) for n in (lost, held, elsewhere, 999999999)}
check("one that is gone, waits for a moderator or was never here is \"gone\", with the newest page", set(gone.values()) == {("gone", True)} and page_of("&find=%d" % held, mod)["found"] == "here", gone)
stone = put("cp_ann", "deleted, but answered", status="deleted")
put("cp_bob", "the answer", parent=stone)
check("the place of a deleted one that was answered is still there", page_of("&find=%d" % stone)["found"] == "here")

change("DELETE FROM hash_comments WHERE status = 'pending'")
three = [put(None, "guest %d" % n, status="pending") for n in range(3)]
numbers = [page_of("", mod)["pending"], mod.post("comment_approve", {"id": three[0]})[1]["pending"], mod.post("comment_delete", {"id": three[1], "reason": "spam"})[1]["pending"], mod.post("comment_approve", {"id": three[2]})[1]["pending"]]
check("every decision says how many are still waiting", numbers == [3, 2, 1, 0] and page_of("")["pending"] == 0, numbers)

settings(comment_links=1)
change("CREATE TRIGGER cp_deaf BEFORE INSERT ON user_notifications FOR EACH ROW IF NEW.user_id = %d THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no room for news'; END IF" % ids["cp_bob"])
before = value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", ids["cp_cat"])
code, answer = post(ann, "hello @cp_bob and @cp_cat")
saved = value("SELECT COUNT(*) FROM hash_comments WHERE body LIKE 'hello @cp_bob%'")
check("a comment whose news could not be written is there, and says so", (code, answer.get("success"), saved) == (200, True, 1), (code, answer))
check("… and the others are told", value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", ids["cp_cat"]) == before + 1)
mine = answer["comment"]["id"]
again = ann.post("comment_edit", {"id": mine, "body": "hello again @cp_bob @cp_mod"})
check("… the same with its correction", again[0] == 200 and again[1]["comment"]["edited"] is True, again)
log = php("echo ini_get('error_log');")
with open(log, encoding="utf-8", errors="replace") as f:
    noted = f.read().count("[comments] ")
check("… while the log says what went wrong", noted >= 1, noted)
change("DROP TRIGGER cp_deaf")

said = [post(ann, "a comment of a member")[1]["message"], post(ann, "a reply of a member", parent=mine)[1]["message"],
        post(guest, "a comment of a guest", **CAPTCHA)[1].get("message"), post(guest, "a reply of a guest", parent=mine, **CAPTCHA)[1].get("message")]
check("a comment, a reply, and a guest's of both are four sentences", len(set(said)) == 4 and "reply" in said[1] and "reply" in said[3] and "reply" not in said[0] + said[2], said)
html = post(ann, "[url=https://example.org]see [code]x[/code] @cp_bob[/url] and @cp_bob")[1]["comment"]["html"]
check("a name after code within the words of a link stays words", html.count("<a ") == 2 and html.count("shout-mention") == 1, html)
code_only = post(ann, "[code]@cp_bob :smile:[/code]")[1]["comment"]["html"]
check("… and in code nothing is drawn", "<a " not in code_only and "<img" not in code_only, code_only)

put("cp_ann", "the last word about it", hash=OTHER)
expire = lambda: change("UPDATE index_hashes SET protected_until = NOW() - INTERVAL 5 DAY WHERE info_hash IN (?, ?)", OTHER, EMPTY)
prune = lambda: php("foreach (['index', 'whitelist', 'settings'] as $f) require_once 'includes/' . $f . '.php'; $cfg = getSettings($db, true); echo json_encode(indexPrune($db, $cfg, null, true));")
there = lambda: sorted(r["info_hash"][-2:] for r in rows("SELECT info_hash FROM index_hashes WHERE info_hash LIKE 'c7c7%'"))
expire()
prune()
check("a torrent with a comment stays in the index where kept ones do, one without goes", there() == ["01", "02"], there())
settings(index_keep_saved="off")
expire()
prune()
check("… and goes where Settings keep none", there() == ["01"], there())
check("its author can take the words back all the same, nobody else can", bob.post("comment_delete", {"id": elsewhere})[0] == 404 and ann.post("comment_delete", {"id": elsewhere})[1].get("success") is True
      and value("SELECT status FROM hash_comments WHERE id = ?", elsewhere) == "deleted")

change("DELETE FROM hash_comments")
all_of = [put("cp_ann", "comment number %d" % n) for n in range(1, 18)]
page = _lib.window(bob, 1200, 900)
if page is None:
    skip("the section in a browser", "no Playwright here")
    finish()
until = lambda test: any(test() or page.wait_for_timeout(50) for _ in range(160))
asked = []
page.on("request", lambda r: asked.append(r.url.split("&hash=")[1][40:]) if "endpoint=comment_list" in r.url else None)
numbers = lambda: [int(t.split()[-1]) for t in page.locator("#info-comments .cm-thread > .cm-row .cm-text").all_inner_texts() if t.startswith("comment number")]


def link(n):
    asked.clear()
    page.goto("about:blank")
    page.goto(BASE + "?action=search&hash=" + H + "#comment-%d" % n)
    page.wait_for_selector("#info-comments .cm-thread")


change("UPDATE hash_comments SET status = 'deleted' WHERE id = ?", all_of[1])
link(all_of[1])
page.wait_for_selector(".cm-gone-note")
page.wait_for_timeout(500)
check("a link to a deleted comment says that it is gone, after one question", "not here any more" in page.inner_text(".cm-gone-note") and len(asked) == 1 and page.is_visible(".cm-gone-note"), asked)
link(all_of[3])
row = page.locator("#comment-%d" % all_of[3])
until(lambda: "cm-target" in (row.get_attribute("class") or ""))
box = row.bounding_box()
check("a link to an old one leads to it, after one question", "cm-target" in row.get_attribute("class") and len(asked) == 1 and 0 <= box["y"] < 900, (asked, box))
check("… with the way to the newer ones below", page.is_visible(".cm-later") and numbers() == [1, 3, 4], numbers())
page.click(".cm-later")
until(lambda: len(numbers()) == 8)
check("… which are added after it", numbers() == [1, 3, 4, 5, 6, 7, 8, 9] and page.is_visible(".cm-later"), numbers())
page.fill("#cm-new", "written from the middle of the thread")
page.press("#cm-new", "Control+Enter")
until(lambda: page.locator(".cm-target .cm-text", has_text="written from the middle").count() == 1)
check("a comment written there is shown at the thread's end", numbers() == [14, 15, 16, 17] and not page.is_visible(".cm-later"), numbers())

own = page.locator(".cm-row.cm-own").last
page.route("**/*endpoint=comment_edit&id=*", lambda r: (page.wait_for_timeout(500), r.continue_()))
own.locator(".cm-edit").dispatch_event("click")
own.locator(".cm-edit").dispatch_event("click")
page.wait_for_selector(".cm-edit-box")
page.wait_for_timeout(900)
check("two quick presses of the pencil open one editor", page.locator(".cm-edit-box").count() == 1, page.locator(".cm-edit-box").count())
check("… which says how long there is", re.fullmatch(r"Time left: 1[45]:\d\d", page.inner_text(".cm-edit-left")) is not None, page.inner_text(".cm-edit-left"))
page.click(".cm-edit-cancel")
page.unroute("**/*endpoint=comment_edit&id=*")
change("DELETE FROM hash_comments")
short = [put("cp_bob", "about to be too old %d" % n, seconds=55) for n in (1, 2)]
settings(comment_edit_minutes=1, comment_delete_own_minutes=1)
link(short[0])
page.locator("#comment-%d .cm-edit" % short[0]).click()
page.wait_for_selector(".cm-edit-box")
had = page.locator("#comment-%d .cm-edit, #comment-%d .cm-delete" % (short[1], short[1])).count()
until(lambda: "has passed" in page.inner_text(".cm-edit-left") and page.locator("#comment-%d .cm-edit" % short[1]).count() == 0)
check("a pencil and a bin go by themselves when their time is over, and an open editor says so",
      had == 2 and page.locator("#comment-%d .cm-edit, #comment-%d .cm-delete" % (short[1], short[1])).count() == 0 and "has passed" in page.inner_text(".cm-edit-left") and page.is_disabled(".cm-edit-save"), had)
page.click(".cm-edit-cancel")
until(lambda: page.locator("#comment-%d .cm-edit" % short[0]).count() == 0)
check("… and is as any other comment once it is closed", page.locator("#comment-%d .cm-edit" % short[0]).count() == 0 and page.is_visible("#comment-%d .cm-text" % short[0]))
settings(comment_edit_minutes=15, comment_delete_own_minutes=60)

page.evaluate("""() => { const f = document.getElementById('cm-new'), d = new DataTransfer(); d.setData('text', 'x'.repeat(5000)); f.focus();
    f.dispatchEvent(new ClipboardEvent('paste', {clipboardData: d, bubbles: true, cancelable: true})); }""")
tip = page.locator(".pub-tip").all_inner_texts()
check("a paste that does not fit says that its end is missing", tip == ["Only 2000 characters fit here: the end of what you pasted is missing."], tip)
check("no script broke", page.errors == [], page.errors)

change("DELETE FROM hash_comments")
three = [put(None, "guest %d" % n, status="pending") for n in range(3)]
other = page.context.browser.new_context(viewport={"width": 1200, "height": 900}, reduced_motion="reduce")
other.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in mod.cookies()])
page = other.new_page()
page.errors = []
page.on("pageerror", lambda e: page.errors.append(str(e)[:300]))
page.goto(BASE + "?action=search&hash=" + H + "#comment-%d" % three[0])
page.wait_for_selector("#comment-%d .cm-approve" % three[0])
waiting = lambda: page.inner_text(".cm-pending-note").rsplit(" ", 1)[-1] if page.is_visible(".cm-pending-note") else ""
steps = [waiting()]
page.click("#comment-%d .cm-approve" % three[0])
until(lambda: waiting() == "2")
steps.append(waiting())
page.click("#comment-%d .cm-delete" % three[1])
page.fill("#cm-reason-%d" % three[1], "spam")
page.press("#cm-reason-%d" % three[1], "Enter")
until(lambda: waiting() == "1")
steps.append(waiting())
page.click("#comment-%d .cm-approve" % three[2])
until(lambda: waiting() == "")
check("a moderator sees how many are left after each decision", steps + [waiting()] == ["3", "2", "1", ""], steps + [waiting()])
check("no script broke for a moderator", page.errors == [], page.errors)
finish()
