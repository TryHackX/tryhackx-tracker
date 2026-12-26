"""An open shoutbox shows what the room says: every line, every correction, nothing that was deleted, and counts as read only what was in front of the reader.  python tests/run.py shout_live"""
import re

import _lib
from _lib import Browser, change, check, finish, rows, settings, skip, value

_lib.guard()
settings(users_enabled=1, shout_enabled=1, shout_placement="both", shout_order="bottom", shout_live_seconds=120, shout_live_seconds_guest=30, shout_flood_seconds=0, shout_widget_rows=5, shout_page_rows=100, shout_format="bbcode",
         shout_nav=1, pm_enabled=1, wl_allow_description=1, shout_edit_minutes=10, shout_delete_own_minutes=10, shout_max_chars=500, shout_keep_rows=2000, desc_max_images=3, desc_max_links=10, images_foreign_places="all", antispam_enabled=0, antispam_new_days=0, rate_limit_user_login=1000,
         recaptcha_enabled=0, default_language="en", profiles_enabled=1, sounds_enabled=0, home_layout="stats,shoutbox")
BASE = _lib.site()
WRITE = ["shout.view", "shout.post", "shout.edit_own", "shout.delete_own", "content.report", "pm.send"]
ids = {"sl_ann": _lib.account("sl_ann", WRITE, profile_listed=1), "sl_bob": _lib.account("sl_bob", WRITE, profile_listed=1), "sl_mod": _lib.account("sl_mod", WRITE + ["shout.moderate", "shout.edit_any"], profile_listed=1)}
ann, bob, mod = (Browser(BASE).member(n) for n in ids)
say = lambda one, words, **more: one.post("shout_post", {"body": words, "format": "bbcode", **more})
line = lambda who, words, minutes=60: change("INSERT INTO shouts (user_id, body, body_format, created_at) VALUES (?, ?, 'plain', NOW() - INTERVAL ? MINUTE)", ids[who], words, minutes)


def fill(many, start=1):
    change("INSERT INTO shouts (user_id, body, body_format, created_at) SELECT ?, CONCAT('line ', seq), 'plain', NOW() - INTERVAL 60 MINUTE FROM seq_%d_to_%d ORDER BY seq" % (start, start + many - 1), ids["sl_ann"])
    return [r["id"] for r in rows("SELECT id FROM shouts WHERE body LIKE 'line %' ORDER BY id")]


def empty():
    change("DELETE FROM shout_mentions")
    change("DELETE FROM shouts")


empty()
fill(3)
after, got, steps = value("SELECT MAX(id) FROM shouts"), [], []
mine = fill(150, 4)[3:]
while True:
    answer = bob.call("shout_list&after=%d" % after)[1]
    got += [r["id"] for r in answer["rows"]]
    steps.append((len(answer["rows"]), answer["more"], answer["newest"] == got[-1]))
    after = answer["newest"]
    if not answer["more"]:
        break
check("a hundred and fifty lines come in portions, none left out", got == mine and steps == [(100, True, True), (50, False, True)], steps)
quiet = bob.call("shout_list&after=%d" % after)[1]
check("… and when there is nothing new, the next question starts where this one did", quiet["rows"] == [] and quiet["newest"] == after and quiet["more"] is False and "gone" not in quiet, quiet)
shown = got[-20:]
ask = lambda since, pin=0, first=None: bob.call("shout_list&after=%d&from=%d&since=%d&pin=%d" % (after, first or shown[0], since, pin))[1]
still = ask(quiet["now"])
check("a page that says what it shows hears that nothing has changed", still["gone"] == [] and still["changed"] == [] and "pinned" not in still and 0 < still["first"] <= shown[0], still)
mod.post("shout_delete", {"id": shown[2]})
mod.post("shout_delete", {"id": got[0]})
mod.post("shout_edit", {"id": shown[5], "body": "corrected by a moderator"})
mod.post("shout_pin", {"id": shown[7], "pin": True})
heard = ask(still["now"])
check("… or which line went, which was corrected and which is pinned", heard["gone"] == [shown[2]] and [(r["id"], r["html"], r["edited_mod"]) for r in heard["changed"]] == [(shown[5], "corrected by a moderator", True)]
      and heard["pinned"]["id"] == shown[7], heard)
check("… the pinned line only until the page has it", "pinned" not in ask(still["now"], shown[7]) and ask(still["now"], shown[1])["pinned"]["id"] == shown[7])
mod.post("shout_pin", {"id": shown[7], "pin": False})
check("… and that it was taken down", ask(still["now"], shown[7]).get("pinned", 0) is None)
change("UPDATE shouts SET edited_at = NOW() WHERE id >= ?", got[0])
change("UPDATE shouts SET deleted_at = NOW() WHERE id BETWEEN ? AND ?", shown[8], shown[9])
claims = ask(1, first=1)
check("a page that claims to show everything is told of five hundred lines at most", len(claims["changed"]) + len(claims["gone"]) <= 500 and shown[8] in claims["gone"], len(claims["changed"]))
change("DELETE FROM shouts WHERE id < ?", shown[4])
check("lines swept away for good are named by the oldest one left", ask(still["now"])["first"] == shown[4])
change("DELETE FROM shouts")
check("… also when none is left", ask(still["now"])["first"] == after + 1)

offered = lambda: re.search(r'id="shout-older"( hidden)?>', bob.page("?action=shoutbox")[1]).group(1) is None
found = {}
for size in (20, 499, 500):
    settings(shout_page_rows=size)
    empty()
    fill(size)
    exact = offered()
    line("sl_ann", "one more", 1)
    found[size] = (exact, offered())
check("the button for older lines is there exactly when there are any, whatever a page holds", found == {n: (False, True) for n in found}, found)
settings(shout_page_rows=100)

empty()
polish = Browser(BASE).member("sl_bob")
polish.page("?action=home&lang=pl")
many = "[img]https://e.org/a.png[/img]" * 14
code, answer = say(polish, many)
check("a line with fourteen pictures says what is too much", code == 400 and answer["error"] == "invalid_body" and "14" in answer["message"] and "limit to 3" in answer["message"], (code, answer))
own = say(polish, "a line to correct")[1]["row"]["id"]
code, answer = polish.post("shout_edit", {"id": own, "body": many})
check("… so does its correction", code == 400 and "limit to 3" in answer.get("message", ""), (code, answer))
said = [polish.post("richtext_preview", {"text": many, "format": "bbcode", "for": place})[1] for place in ("shout", "message")]
check("… and the preview, here and in a message", all("limit to 3" in (s.get("problem") or "") for s in said), said)

owner = Browser(BASE).sign_in()
html = owner.page("?action=shoutbox")[1]
check("the owner's panel alone signs nobody in here: no pins that would be refused", 'data-may-moderate="0"' in html and 'class="shout-pin"' not in html and 'id="shout-note"' in html)

page = _lib.window(bob, 1200, 900)
if page is None:
    skip("the open room", "no Playwright here")
    finish()
until = lambda test: any(test() or page.wait_for_timeout(50) for _ in range(160))
listed = lambda: page.locator("#shout-list .shout-body").all_inner_texts()
seen = lambda: value("SELECT shout_seen_id FROM users WHERE id = ?", ids["sl_bob"])
note = lambda: page.inner_text("#shout-note")
tick = lambda: page.evaluate("Shout.tick()")
badge = lambda: page.evaluate("(b => b && getComputedStyle(b).display !== 'none' ? b.textContent : '')(document.getElementById('nav-shout-unread'))")
HIDDEN = "Object.defineProperty(document, 'hidden', {configurable: true, get: () => window.away === true});"


def room(address="?action=shoutbox"):
    page.goto("about:blank")
    page.goto(BASE + address)
    page.wait_for_function("window.Shout")


def away(on):
    page.evaluate(HIDDEN + "window.away = %s; document.dispatchEvent(new Event('visibilitychange'));" % ("true" if on else "false"))


for order in ("bottom", "top"):
    settings(shout_order=order)
    empty()
    line("sl_ann", "first")
    room()
    say(ann, "said just before, @sl_bob")
    page.fill("#shout-body", "my own")
    page.press("#shout-body", "Enter")
    until(lambda: len(listed()) == 3)
    wanted = ["first", "said just before, @sl_bob", "my own"]
    check("the line somebody wrote just before mine is there, above mine (newest at the %s)" % order, listed() == (wanted if order == "bottom" else wanted[::-1]), listed())
    until(lambda: seen() == value("SELECT MAX(id) FROM shouts"))
    tick()
    check("… each once, and read", len(listed()) == 3 and seen() == value("SELECT MAX(id) FROM shouts"), (listed(), seen()))
settings(shout_order="bottom")

page.route("**/*endpoint=shout_post", lambda r: (page.wait_for_timeout(700), r.continue_()))
page.fill("#shout-body", "sent")
page.press("#shout-body", "Enter")
page.type("#shout-body", " and the next thought")
until(lambda: "sent" in listed())
until(lambda: page.input_value("#shout-body") == "and the next thought")
check("what is typed while a line is on its way stays", page.input_value("#shout-body") == "and the next thought" and page.inner_text("#shout-count").startswith("20/"), page.input_value("#shout-body"))
page.unroute("**/*endpoint=shout_post")
page.reload()
page.wait_for_function("window.Shout")
check("… also when the page is loaded again", page.input_value("#shout-body") == "and the next thought")
page.evaluate("window.ImagesEditor = Object.assign({}, window.ImagesEditor, {busy: () => true})")
page.press("#shout-body", "Enter")
check("Enter during an upload says what is waited for", "finished uploading" in note(), note())
page.reload()

empty()
some = fill(8)
own = line("sl_bob", "mine, being corrected", 1)
last = line("sl_ann", "the last one", 1)
mod.post("shout_pin", {"id": some[0], "pin": True})
room()
page.fill("#shout-body", "half a sentence")
page.click("#shout-%d .shout-edit" % own, force=True)
page.wait_for_selector("#shout-edit-%d-body" % own)
page.fill("#shout-edit-%d-body" % own, "mine, half corrected")
mod.post("shout_delete", {"id": some[2]})
mod.post("shout_edit", {"id": some[4], "body": "corrected, @sl_bob"})
mod.post("shout_edit", {"id": own, "body": "a moderator was faster"})
mod.post("shout_pin", {"id": some[5], "pin": True})
tick()
check("a line deleted, one corrected and another pinned: the open page follows", page.locator("#shout-%d" % some[2]).count() == 0 and page.inner_text("#shout-%d .shout-body" % some[4]) == "corrected, @sl_bob"
      and page.locator("#shout-%d .shout-edited-mod" % some[4]).count() == 1 and page.inner_text("#shout-pinned .shout-body") == "line 6", listed())
check("… and what is being written stays where it is", page.input_value("#shout-body") == "half a sentence" and page.input_value("#shout-edit-%d-body" % own) == "mine, half corrected")
until(lambda: value("SELECT COUNT(*) FROM shout_mentions WHERE user_id = ? AND late = 1", ids["sl_bob"]) == 0)
check("… a name added to a line already read stops counting once it was in view", value("SELECT COUNT(*) FROM shout_mentions WHERE user_id = ? AND late = 1", ids["sl_bob"]) == 0)
page.press("#shout-edit-%d-body" % own, "Escape")
check("the line whose correction was given up shows its new words", page.inner_text("#shout-%d .shout-body" % own) == "a moderator was faster", listed())
change("UPDATE shouts SET body = 'mine again', edited_at = NULL, created_at = NOW() WHERE id = ?", own)
page.click("#shout-%d .shout-edit" % own, force=True)
page.wait_for_selector("#shout-edit-%d-body" % own)
page.type("#shout-edit-%d-body" % own, " and more")
mod.post("shout_delete", {"id": own})
page.press("#shout-edit-%d-body" % own, "Enter")
until(lambda: "already gone" in page.inner_text(".shout-edit-note"))
check("a correction of a line deleted meanwhile keeps its words to be copied", "and more" in page.input_value("#shout-edit-%d-body" % own) and "already gone" in page.inner_text(".shout-edit-note"))
page.click(".shout-edit-cancel")
check("… until it is closed", page.locator("#shout-%d" % own).count() == 0)
mod.post("shout_delete", {"id": some[5]})
tick()
check("the strip goes with the line it showed", not page.is_visible("#shout-pinned"))
two = [line("sl_bob", "mine %d" % n, 0) for n in (1, 2)]
tick()
page.click("#shout-%d .shout-edit" % two[0], force=True)
page.wait_for_selector("#shout-edit-%d-body" % two[0])
page.type("#shout-edit-%d-body" % two[0], ", changed")
page.click("#shout-%d .shout-edit" % two[1], force=True)
check("another pencil asks before it throws a correction away", page.is_visible(".draft-ask") and page.locator("#shout-edit-%d-body" % two[0]).count() == 1 and page.locator("#shout-edit-%d-body" % two[1]).count() == 0)
page.click(".draft-lose")
page.wait_for_selector("#shout-edit-%d-body" % two[1])
check("… and opens when told to", page.locator("#shout-edit-%d-body" % two[0]).count() == 0 and page.inner_text("#shout-%d .shout-body" % two[0]) == "mine 1")
page.click(".shout-edit-cancel")

empty()
some = fill(60)
room()
page.evaluate("document.getElementById('shout-list').scrollTop = 600")
page.wait_for_timeout(100)
top = lambda n: page.evaluate("document.getElementById('shout-%d').getBoundingClientRect().top" % n)
reading = next(n for n in some if top(n) > page.locator("#shout-list").bounding_box()["y"])
stood = top(reading)
for n in some[:3]:
    mod.post("shout_delete", {"id": n})
mod.post("shout_edit", {"id": some[4], "body": "much longer now " * 25})
say(ann, "a new one meanwhile")
before = seen()
tick()
check("whoever reads further up is not moved by what happens above", abs(top(reading) - stood) < 2 and page.locator("#shout-%d" % some[0]).count() == 0 and "much longer" in page.inner_text("#shout-%d" % some[4]), (stood, top(reading)))
check("… the new line waits on the button, not read yet", page.inner_text("#shout-jump .shout-jump-n") == "1" and seen() == before)
page.click("#shout-jump")
until(lambda: seen() == value("SELECT MAX(id) FROM shouts"))
check("… until its end of the list is reached", seen() == value("SELECT MAX(id) FROM shouts") and not page.is_visible("#shout-jump"))

away(True)
some = fill(150, 200)
say(ann, "after them all")
page.wait_for_timeout(300)
waiting = seen()
away(False)
tick()
until(lambda: "after them all" in listed())
numbers = [int(t.split()[1]) for t in listed() if re.fullmatch(r"line \d+", t)]
check("a tab that comes back shows all of a hundred and fifty lines, in order", numbers[-150:] == list(range(200, 350)), (len(numbers), numbers[-5:]))
until(lambda: seen() == value("SELECT MAX(id) FROM shouts"))
check("… and only now are they read", waiting < some[-1] and seen() == value("SELECT MAX(id) FROM shouts"), (waiting, seen()))
change("DELETE FROM shouts")
tick()
check("a room emptied in Settings is empty on the open page, and says so", listed() == [] and page.is_visible("#shout-empty") and not page.is_visible("#shout-older"), listed())
say(ann, "and it begins again")
tick()
until(lambda: listed() == ["and it begins again"])
check("… until somebody speaks", listed() == ["and it begins again"] and not page.is_visible("#shout-empty"))

until(lambda: seen() == value("SELECT MAX(id) FROM shouts"))
page.goto("about:blank")
empty()
line("sl_ann", "for you, @sl_bob")
change("UPDATE users SET shout_seen_id = 0, created_at = NOW() - INTERVAL 1 DAY WHERE id = ?", ids["sl_bob"])
quiet = page.context.new_page()
quiet.add_init_script(HIDDEN + "window.away = true;")
page, front = quiet, page
page.goto(BASE + "?action=shoutbox")
page.wait_for_function("window.Shout")
page.wait_for_timeout(700)
check("a page opened behind another one has read nothing to anybody", seen() == 0 and badge() == "1", (seen(), badge()))
away(False)
until(lambda: seen() > 0 and badge() == "")
check("… until it is looked at: then it is read and the counter goes at once", seen() == value("SELECT MAX(id) FROM shouts") and badge() == "", (seen(), badge()))
page.close()
page = front
change("UPDATE users SET shout_seen_id = 0 WHERE id = ?", ids["sl_bob"])
fill(8)
page.set_viewport_size({"width": 390, "height": 500})
room("?action=home")
page.wait_for_timeout(700)
frame = page.locator("#shout-list").bounding_box()
check("a shoutbox whose newest lines are below the edge of the screen leaves the counter alone", frame["y"] + frame["height"] > 520 and seen() == 0 and badge() == "9", (frame, seen(), badge()))
page.locator("#shout-body").scroll_into_view_if_needed()
until(lambda: seen() > 0 and badge() == "")
check("… until somebody scrolls down to it", seen() == value("SELECT MAX(id) FROM shouts") and badge() == "", (seen(), badge()))
change("UPDATE users SET shout_seen_id = 0 WHERE id = ?", ids["sl_bob"])
page.route("**/*endpoint=shout_seen", lambda r: r.abort())
page.set_viewport_size({"width": 1200, "height": 900})
room()
page.wait_for_timeout(500)
page.unroute("**/*endpoint=shout_seen")
missed = seen()
tick()
until(lambda: seen() > 0)
check("a word that did not get through is said again", missed == 0 and seen() == value("SELECT MAX(id) FROM shouts"))

tips = lambda: page.locator(".pub-tip:visible").all_inner_texts()


def refreshed():
    page.wait_for_function("!document.getElementById('shout-refresh').disabled")
    page.click("#shout-refresh")
    page.wait_for_function("!document.getElementById('shout-refresh').classList.contains('is-spinning')")
    page.wait_for_timeout(80)
    return " ".join(tips())


check("nothing new is said when there is nothing new", "Nothing new" in refreshed(), tips())
page.route("**/*endpoint=shout_list*", lambda r: r.abort())
said = refreshed()
check("… and not when nobody knows", "No connection" in said and "Nothing new" not in said, said)
page.unroute("**/*endpoint=shout_list*")
page.route("**/*endpoint=shout_list*", lambda r: r.fulfill(status=429, content_type="application/json", body='{"error": "rate_limit", "retry_after": 60}'))
said = refreshed()
check("a refusal is said as one", "Too many requests" in note() and "Nothing new" not in said, (note(), said))
page.unroute("**/*endpoint=shout_list*")
page.wait_for_function("!document.getElementById('shout-refresh').disabled")
asked = []
page.on("request", lambda r: asked.append(r.url) if "endpoint=shout_list" in r.url else None)
page.route("**/*endpoint=shout_list*", lambda r: (page.wait_for_timeout(500), r.continue_()))
say(ann, "while you were asking")
page.evaluate("Shout.tick(); Shout.refresh()")
until(lambda: "while you were asking" in listed())
page.wait_for_timeout(200)
check("pressed while a question is in the air, it waits for that answer", len(asked) == 1 and tips() == [], (len(asked), tips()))
page.unroute("**/*endpoint=shout_list*")

settings(shout_live_seconds=3)
tick()
asked.clear()
page.wait_for_timeout(3600)
quick = len(asked)
settings(shout_live_seconds=0)
tick()
asked.clear()
page.wait_for_timeout(3600)
check("a page already open asks as often as Settings now say, and not at all when they say so", quick >= 1 and asked == [], (quick, len(asked)))
settings(shout_live_seconds=120)

empty()
some = fill(300)
gone = some[40]
change("UPDATE shouts SET deleted_at = NOW() - INTERVAL 1 HOUR WHERE id = ?", gone)
for address, place in (("?action=shoutbox", "page"), ("?action=home", "block on the front page")):
    room(address + "#shout-%d" % some[-150])
    row = page.locator("#shout-%d" % some[-150])
    row.wait_for()
    until(lambda: row.evaluate("e => e.classList.contains('shout-target')"))
    box, frame = row.bounding_box(), page.locator("#shout-list").bounding_box()
    check("a link to an old line leads to it (%s)" % place, frame["y"] <= box["y"] and box["y"] + box["height"] <= frame["y"] + frame["height"] and 0 <= box["y"] < 900 and "shout-target" in row.get_attribute("class"), (box, frame))
room("?action=shoutbox#shout-%d" % gone)
until(lambda: "already gone" in note())
check("… and says so when it is gone", "already gone" in note() and page.locator("#shout-%d" % some[-1]).count() == 1, note())

page.goto(BASE + "?action=shoutbox")
page.wait_for_function("window.Shout")
offers = lambda: page.locator(".shout-mention-item").all_inner_texts()
page.route("**/*endpoint=shout_mentions*", lambda r: r.abort(), times=1)
page.fill("#shout-body", "")
page.type("#shout-body", "@sl")
page.wait_for_timeout(500)
empty_first = offers()
page.press("#shout-body", "Backspace")
page.type("#shout-body", "l")
until(lambda: len(offers()) == 3)
check("a question that failed is not taken for \"nobody of that name\"", empty_first == [] and offers() == ["sl_ann", "sl_bob", "sl_mod"], offers())
page.reload()
page.wait_for_function("window.Shout")
page.route("**/*endpoint=shout_mentions*", lambda r: (page.wait_for_timeout(900), r.continue_()))
page.fill("#shout-body", "")
page.type("#shout-body", "@sl")
page.wait_for_timeout(400)
page.type("#shout-body", "_m")
until(lambda: offers() == ["sl_mod"])
check("on a slow line the names come for what was typed meanwhile", offers() == ["sl_mod"], offers())
page.press("#shout-body", "Enter")
check("… and Enter takes one instead of sending", page.input_value("#shout-body") == "@sl_mod " and offers() == [], page.input_value("#shout-body"))
page.unroute("**/*endpoint=shout_mentions*")
page.fill("#shout-body", "")

page.context.clear_cookies()
tick()
check("a room that has gone quiet because the session is over says so", "session has ended" in note(), note())
check("no script of the room broke", page.errors == [], page.errors)

empty()
some = fill(3)
words = line("sl_ann", "a sentence long enough to reach the very end of the line it is written on, whatever the width of the window may be " * 2, 1)
change("UPDATE users SET pm_muted_until = NOW() + INTERVAL 1 DAY WHERE id = ?", ids["sl_mod"])
other = page.context.browser.new_context(viewport={"width": 1200, "height": 900}, reduced_motion="reduce")
other.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in mod.cookies()])
page = other.new_page()
page.errors = []
page.on("pageerror", lambda e: page.errors.append(str(e)[:300]))
room()
check("a moderator who was silenced has no field to write in", page.locator("#shout-body").count() == 0 and page.locator("#shout-%d .shout-del" % some[1]).count() == 1)
change("DELETE FROM shouts WHERE id = ?", some[0])
page.click("#shout-%d .shout-pin" % some[0], force=True)
until(lambda: "already gone" in note())
check("… and still hears why a button did nothing", "already gone" in note() and page.locator("#shout-%d" % some[0]).count() == 0, note())
page.click("#shout-%d .shout-pin" % some[1], force=True)
until(lambda: page.is_visible("#shout-pinned"))
page.click("#shout-%d .shout-del" % some[1], force=True)
page.click(".shout-yes")
until(lambda: not page.is_visible("#shout-pinned"))
check("the strip goes with the pinned line its moderator deletes", not page.is_visible("#shout-pinned") and page.locator("#shout-%d" % some[1]).count() == 0)
change("UPDATE users SET pm_muted_until = NULL WHERE id = ?", ids["sl_mod"])
covered = {}
for width in (360, 390, 1280):
    page.set_viewport_size({"width": width, "height": 900})
    room()
    covered[width] = page.evaluate("""id => {
        const row = document.getElementById('shout-' + id), ctl = row.querySelector('.shout-ctl').getBoundingClientRect(), r = document.createRange();
        r.selectNodeContents(row.querySelector('.shout-body'));
        return [row.querySelectorAll('.shout-ctl > button').length, Math.round(Math.max(...[...r.getClientRects()].map(x => x.right)) - ctl.left)];
    }""", words)
check("four buttons of a moderator cover no letter", all(n == 4 and over <= 0 for n, over in covered.values()), covered)
check("no script broke here either", page.errors == [], page.errors)
finish()
