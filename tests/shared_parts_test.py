"""What many pages do with the same few helpers: copy, list files, send, take a file, try a setting, answer a report.  python tests/run.py shared_parts      Needs Playwright with its Chromium."""
import re

import _lib
from _lib import account, change, check, rows, settings, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled="1", default_language="en", index_enabled="1", index_search_enabled="1", index_files_mode="button", index_files_batch="100", tracker_mode="blacklist", comments_enabled="1",
         comments_live="0", pm_enabled="1", pm_who="all", content_reports_enabled="1", shout_enabled="1", shout_emotes_enabled="1", sounds_enabled="1", net_limit_enabled="0", wl_allow_description="1", info_resize="1")
site = _lib.site()
RIGHTS = ["index.view", "index.browse", "index.search", "index.magnet", "index.files", "index.files_all", "content.view", "comment.view", "comment.post", "comment.reply", "content.report", "pm.send", "pm.report", "info.resize"]
ann, bob = account("sp_ann", RIGHTS), account("sp_bob", RIGHTS)
H = "5a" * 20
change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seen, last_seeders, files_count, total_size) VALUES (?, 'Many files', 'done', NOW(), NOW(), 3, 250, 250000)", H)
for n in range(250):
    change("INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, 1000)", H, "disc/part %03d.bin" % n)
_lib.catalogue()

page = _lib.window(_lib.Browser(site).member("sp_ann"))
if page is None:
    _lib.skip("the shared helpers in a browser", "Playwright is not installed")
    _lib.finish()


def until(test, times=80):
    for _ in range(times):
        if test():
            return True
        page.wait_for_timeout(50)
    return False


def lost(where, endpoint, times=None):
    """The next questions to this endpoint get no answer, as when the connection is gone."""
    rule = re.compile(r"endpoint=" + re.escape(endpoint) + r"(&|$)")
    where.route(rule, lambda r: r.abort(), **({"times": times} if times else {}))
    return lambda: where.unroute(rule)


page.goto(site + "?action=search&search=Many")
page.wait_for_selector(".search-files-chip")
back = lost(page, "index_files")
page.click(".search-files-chip")
again = page.locator("#files-overlay button", has_text="Try again")
again.wait_for()
check("a list of files that did not come says so and offers to try again", page.locator("#files-overlay .ftree-file").count() == 0)
back()
again.click()
check("… and then it comes", until(lambda: page.locator("#files-overlay .ftree-file").count() == 100), page.locator("#files-overlay .ftree-file").count())
more = page.locator("#files-overlay .files-more button")
back = lost(page, "index_files")
more.click()
page.wait_for_timeout(400)
kept = page.locator("#files-overlay .ftree-file").count(), more.is_enabled()
back()
more.click()
check("the next part that did not come leaves what is there, and the button", kept == (100, True), kept)
check("… and pressed again it adds that part", until(lambda: page.locator("#files-overlay .ftree-file").count() == 200), page.locator("#files-overlay .ftree-file").count())
page.keyboard.press("Escape")
page.goto(site + "?action=search&hash=" + H)
page.wait_for_selector("#info-overlay .ftree-file", state="attached")
check("the torrent's own window lists them the same way", page.locator("#info-overlay .ftree-file").count() == 100 and page.locator("#info-overlay .files-more button").count() == 1, page.locator("#info-overlay .ftree-file").count())

ORDER = """() => [[...document.querySelectorAll('#info-body > *')].map((e) => e.matches('.info-comments') ? 'comments' : e.querySelector('.ftree') ? 'files' : e.querySelector('.info-grid') ? 'record' : '').filter(Boolean),
    document.querySelector('#info-overlay .info-comments').open]"""
stand = {}
for where, unfolded in (("after_rating", "1"), ("before_files", "0"), ("after_files", "0")):
    settings(comments_position=where, comments_expanded=unfolded)
    page.goto(site + "?action=search&hash=" + H)
    page.wait_for_selector("#info-overlay .ftree-file", state="attached")
    stand[where] = page.evaluate(ORDER)
check("the comments stand where Settings put them, and open unfolded when it says so",
      stand == {"after_rating": [["comments", "record", "files"], True], "before_files": [["record", "comments", "files"], False], "after_files": [["record", "files", "comments"], False]}, stand)

told = []
part = lambda n: {"path": "disc/many %03d.bin" % n, "size": 1000}
hit = re.compile(r"endpoint=index_files(&|$)")
page.route(hit, lambda r: (told.append(r.request.url), r.fulfill(json={"success": True, "name": "Many files", "files": [part(n) for n in range(3)], "files_count": 250, "truncated": True, "can_more": True, "next": 3,
                                                                       "matches": [part(1), part(240)], "matches_more": False})))
page.goto(site + "?action=search&search=Many&search_files=1")
page.click(".search-files-chip")
page.wait_for_selector("#files-overlay .ftree-file")
names = page.evaluate("[...document.querySelectorAll('#files-overlay .ftree-file:not(.ftree-cut) .ftree-name')].map((e) => [e.title, !!e.querySelector('mark')])")
check("the list opened from a hit asks with the word, marks it, and shows the hit that is further on too", len(told) == 1 and "search=Many" in told[0] and names == [["many %03d.bin" % n, True] for n in (0, 1, 2, 240)], (told, names))
check("… and says what it left out", page.locator("#files-overlay .ftree-cut").count() >= 1 and "1" in page.inner_text("#files-overlay .files-match-note"), page.inner_text("#files-overlay .files-match-note"))
page.unroute(hit)
page.goto(site + "?action=search&hash=" + H)
page.wait_for_selector("#info-overlay .ftree-file", state="attached")

frame = page.locator("#info-overlay .info-box")
size = lambda: [round(frame.bounding_box()[k]) for k in ("width", "height")]
open_again = lambda: (page.goto(site + "?action=search&hash=" + H), page.wait_for_selector("#info-overlay .ftree-file", state="attached"))
own, grip = size(), page.locator("#info-overlay .info-grip-se").bounding_box()
page.mouse.move(grip["x"] + 4, grip["y"] + 4)
page.mouse.down()
page.mouse.move(grip["x"] - 90, grip["y"] - 60, steps=6)
page.mouse.up()
mine = size()
open_again()
check("the window of a torrent keeps the size it was given, in this browser", mine[0] < own[0] - 100 and mine[1] < own[1] - 30 and size() == mine, (own, mine, size()))
page.click("#info-overlay .info-size-reset")
check("… and has its own again at a press", until(lambda: size() == own) and page.evaluate("localStorage.getItem('thx-info-size')") is None and not page.locator("#info-overlay .info-size-reset").is_visible(), (own, size()))
closed = _lib.window(_lib.Browser(site).member("sp_bob"))
closed.add_init_script("Object.defineProperty(window, 'localStorage', { get() { throw new DOMException('no storage', 'SecurityError'); } })")
closed.goto(site + "?action=search&hash=" + H)
closed.wait_for_selector("#info-overlay .ftree-file", state="attached")
check("a browser that keeps nothing shows the window all the same", closed.locator("#info-overlay .info-box").is_visible() and closed.errors == [], closed.errors)
closed.close()

settings(index_files_mode="scroll")
sent = []
page.on("request", lambda r: sent.append(r.url) if "endpoint=index_files" in r.url else None)
open_again()
page.evaluate("document.querySelector('#info-overlay .files-sentinel').scrollIntoView()")
check("a list of files goes on by itself as it is scrolled", until(lambda: page.locator("#info-overlay .ftree-file").count() >= 200), page.locator("#info-overlay .ftree-file").count())
open_again()
asked = len(sent)
page.keyboard.press("Escape")
page.evaluate("document.querySelector('#info-overlay').hidden = false; document.querySelector('#info-overlay .files-sentinel').scrollIntoView()")
page.wait_for_timeout(700)
check("… and asks for nothing more once the window is closed", len(sent) == asked, (asked, len(sent)))
settings(index_files_mode="button")
open_again()

page.evaluate("Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: (x) => { window.copied = x; return Promise.resolve(); } } })")
copy = page.locator("#info-overlay .info-copy").first
copy.click()
check("what a button copies is what stands beside it, and it says so", until(lambda: page.evaluate("window.copied") == H and "Copied" in " ".join(page.locator(".pub-tip").all_inner_texts())), page.evaluate("window.copied"))
page.evaluate("Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined })")
copy.click()
box = page.locator("#info-overlay .share-url:visible")
check("where a browser does not let a page copy, a field with the text marked opens instead", until(lambda: box.count() == 1) and box.input_value() == H
      and page.evaluate("getSelection().toString() || document.activeElement.value.slice(document.activeElement.selectionStart, document.activeElement.selectionEnd)") == H, box.count())

page.evaluate("document.querySelector('#info-overlay details.info-comments').open = true")
page.wait_for_selector("#cm-new")
back = lost(page, "comment_post")
page.fill("#cm-new", "Words I would not like to write twice")
send = page.locator("#info-overlay .cm-send")
send.click()
said = lambda: page.locator("#info-overlay .cm-send-msg").inner_text().strip()
check("a comment that could not be sent says why, keeps its words and may be sent again", until(lambda: said() not in ("", "Sending…") and send.is_enabled()) and page.input_value("#cm-new") == "Words I would not like to write twice", said())
back()
send.click()
check("… and then it goes", until(lambda: value("SELECT COUNT(*) FROM hash_comments WHERE user_id = ? AND status = 'visible'", ann) == 1) and until(lambda: page.input_value("#cm-new") == ""))
check("no script broke on the site", page.errors == [], page.errors)
page.close()

boss = page = _lib.window(_lib.Browser(site).sign_in())
page.goto(site + "?action=settings")
page.wait_for_function("window.SettingsSave")
test = page.locator("#btn-test-blacklist")
face = test.inner_html()
shown = lambda: page.locator("#blacklist-result").inner_text().strip()
back = lost(page, "admin/check_list_path")
test.evaluate("b => { b.scrollIntoView(); b.click(); }")
check("a Test that got no answer says so and gives its button back", until(lambda: test.is_enabled() and page.locator("#blacklist-result .text-danger").count() == 1) and test.inner_html() == face, shown())
back()
page.evaluate("document.querySelector('[name=blacklist_path]').value = '/no/such/folder/list.txt'")
test.evaluate("b => b.click()")
check("a path that cannot be written is a fault with a reason", until(lambda: test.is_enabled() and page.locator("#blacklist-result .text-danger").count() == 1 and len(shown()) > 20) and test.inner_html() == face, shown())

DROP = """([zone, name]) => { const d = new DataTransfer(); d.items.add(new File(['abc'], name, { type: 'image/png' })); const z = document.querySelector(zone);
    const at = (type) => z.dispatchEvent(new DragEvent(type, { dataTransfer: d, bubbles: true, cancelable: true }));
    const over = !at('dragover') && z.classList.contains('dragging'), taken = !at('drop');
    return [over, taken, z.classList.contains('dragging'), z.querySelector('.emote-drop-main, .ipl-drop-main').textContent]; }"""
for zone in ("#admin-emote-drop", "#admin-sound-drop"):
    over, taken, still, words = page.evaluate(DROP, [zone, "dropped.png"])
    check("%s takes a dropped file and names it" % zone, over and taken and not still and "dropped.png" in words, (over, taken, still, words))

page.goto(site + "?action=admin-traffic")
page.click("#btn-ipl-add")
page.wait_for_selector("#iplAddModal.show #ipl-name")
wrong = lambda: page.locator("#ipl-error").inner_text().strip() if page.locator("#ipl-error").is_visible() else ""
page.select_option("#ipl-source", "manual")
page.fill("#ipl-text", "192.0.2.0/24")
page.click("#ipl-save")
no_name = wrong()
page.fill("#ipl-name", "Mine")
page.fill("#ipl-text", "")
page.click("#ipl-save")
no_text = wrong()
page.select_option("#ipl-source", "url")
page.fill("#ipl-url", "ftp://example.org/list")
page.click("#ipl-save")
no_url = wrong()
check("a list without a name, without addresses or with a wrong link is refused in its window", len({no_name, no_text, no_url, ""}) == 4 and value("SELECT COUNT(*) FROM ip_lists") == 0, (no_name, no_text, no_url))
page.select_option("#ipl-source", "manual")
page.fill("#ipl-text", "192.0.2.0/24\n198.51.100.7")
page.click("#ipl-save")
row = page.locator("#ipl-list", has_text="Mine")
check("… and with both it is made", until(lambda: row.count() == 1 and not page.locator("#iplAddModal").is_visible()), wrong())
page.locator("#ipl-list .bi-pencil").first.click()
page.wait_for_selector("#iplAddModal.show")
until(lambda: page.locator("#ipl-text").is_enabled() and page.input_value("#ipl-text") != "")
held = page.input_value("#ipl-name"), page.input_value("#ipl-text").split()
page.fill("#ipl-name", "Mine, renamed")
page.click("#ipl-save")
check("the same window changes it, with what it holds already written in", held == ("Mine", ["192.0.2.0/24", "198.51.100.7"]) and until(lambda: page.locator("#ipl-list", has_text="Mine, renamed").count() == 1)
      and rows("SELECT name FROM ip_lists")[0]["name"] == "Mine, renamed" and value("SELECT COUNT(*) FROM ip_list_entries") == 2, held)

low, high = sorted((ann, bob))
thread = change("INSERT INTO message_threads (u_low, u_high) VALUES (?, ?)", low, high)
line = change("INSERT INTO user_messages (thread_id, sender_id, body) VALUES (?, ?, 'an ugly word')", thread, bob)
change("INSERT INTO message_reports (message_id, thread_id, reporter_id, reported_user_id, reason) VALUES (?, ?, ?, ?, 'rude')", line, thread, ann, bob)
remark = change("INSERT INTO hash_comments (info_hash, user_id, body, status) VALUES (?, ?, 'an ugly comment', 'visible')", H, bob)
change("INSERT INTO content_reports (kind, target_id, info_hash, author_id, reporter_id, reason, snapshot, snapshot_format, open_slot) VALUES ('comment', ?, ?, ?, ?, 'rude', 'an ugly comment', 'bbcode', 1)", remark, H, bob, ann)
page.goto(site + "?action=admin")
for tab, card, text, endpoint, table in (('.source-tab[data-source="messages"]', ".msgrep-card", ".msgrep-card .crep-reply-rich textarea, .msgrep-card textarea", "admin/message_report_action", "message_reports"),
                                         ('.source-tab[data-crep-kind="comment"]', ".crep-card", ".crep-card .crep-reply-rich textarea", "admin/content_report_action", "content_reports")):
    page.click(tab)
    page.wait_for_selector(card)
    page.locator(text).first.fill("Thank you, seen")
    close = page.locator(card).first.locator("button", has_text="Close").first
    back = lost(page, endpoint)
    close.click()
    page.wait_for_timeout(500)
    stays = page.locator(card).count(), page.locator(text).first.input_value(), close.is_enabled()
    back()
    close.click()
    gone = until(lambda: page.locator(card).count() == 0)
    left = rows("SELECT status, reply FROM " + table)[0]
    check("%s: a decision that did not get through leaves the report and the answer being written" % table, stays == (1, "Thank you, seen", True), stays)
    check("… and sent again it closes the report with that answer", gone and left == {"status": "closed", "reply": "Thank you, seen"}, (gone, left))
check("no script broke in the panel", page.errors == [], page.errors)
_lib.finish()
