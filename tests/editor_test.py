"""The editor of the site and of the panel, in Chromium and in Firefox: a button keeps what is selected, Ctrl+Z takes back what it wrote and what was typed before, and the preview is of the words that are there.  python tests/run.py editor_test
Needs Playwright (pip install playwright, playwright install chromium firefox); without it, or without one of the browsers, that part is skipped."""
import json
import re

import _lib
from _lib import change, check, finish, settings, skip, value

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    _lib.stop(77, "SKIP no Playwright here")

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, tracker_mode="blacklist", wl_allow_description=1, wl_content_review=0, comments_enabled=1, comments_expanded=1, comment_max_chars=500, desc_max_chars=4000, antispam_enabled=0,
         rate_limit_user_login=1000, profiles_enabled=1, shout_enabled=1, shout_format="bbcode", shout_flood_seconds=0, pm_enabled=1, lists_enabled=1, rep_enabled=0, default_language="en")
BASE = _lib.site()
_lib.account("ed_ann", ["index.view", "index.browse", "index.search", "content.view", "content.submit", "content.propose", "comment.view", "comment.post", "profile.bio", "shout.view", "shout.post", "pm.send", "lists.use"])
_lib.account("ed_bob", ["profile.view", "pm.send"])
H = "ed" * 20
change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders) VALUES (?, 'A torrent to write about', 'done', NOW(), 3)", H)
MEMBER, OWNER = _lib.Browser(BASE).member("ed_ann"), _lib.Browser(BASE).sign_in()
until = lambda page, test: any(test() or page.wait_for_timeout(50) for _ in range(160))


def window(browser, who):
    seen = browser.new_context(viewport={"width": 1300, "height": 900}, reduced_motion="reduce")
    seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in who.cookies()])
    page = seen.new_page()
    page.set_default_timeout(15000)
    page.errors = []
    page.on("pageerror", lambda e: page.errors.append(str(e)[:300]))
    page.on("dialog", lambda d: d.accept())
    return page


def description(page):
    page.goto(BASE + "?action=search")
    page.wait_for_function("window.TorrentInfo && window.TorrentInfo.open")
    page.evaluate("(h) => window.TorrentInfo.open(h)", H)
    page.click(".info-desc-open")
    page.wait_for_selector("#info-desc")


def in_a_browser(name, browser):
    page = window(browser, MEMBER)
    description(page)
    text = lambda: page.input_value("#info-desc")
    chosen = lambda: page.evaluate("(() => { const f = document.getElementById('info-desc'); return f.value.slice(f.selectionStart, f.selectionEnd); })()")
    undo = lambda: page.press("#info-desc", "Control+z")

    def press(kind):
        b = page.locator('.info-desc-editor [data-md="%s"]' % kind).first
        if not b.is_visible():
            page.click(".info-desc-editor .rt-menu-btn >> nth=%d" % (1 if kind in ("alist", "h1") else 0))
        b.click()

    def start(words, select=None):
        page.click("#info-desc")
        page.press("#info-desc", "Control+a")
        page.press("#info-desc", "Delete")
        page.keyboard.type(words)
        if select:
            page.evaluate("s => { const f = document.getElementById('info-desc'), i = f.value.indexOf(s); f.setSelectionRange(i, i + s.length); }", select)

    page.select_option("#info-desc-format", "bbcode")
    both = "first line\nsecond line"
    for kind, sign in (("table", "[table]"), ("hr", "[hr]")):
        start(both, both)
        press(kind)
        kept = text()
        undo()
        back = text()
        undo()
        check("%s: \"%s\" goes below what is selected, and Ctrl+Z takes it back, then the typing" % (name, kind), kept.startswith(both + "\n") and sign in kept and back == both and len(text()) < len(both), (kept, back, text()))
    start("one two three", "two")
    page.press("#info-desc", "Control+b")
    bold = text()
    undo()
    check("%s: so does Ctrl+B" % name, bold == "one [b]two[/b] three" and text() == "one two three", (bold, text()))
    start("see https://www.example.com/film?a=1 now", "https://www.example.com/film?a=1")
    press("link")
    check("%s: a selected address becomes the link" % name, text() == "see [url]https://www.example.com/film?a=1[/url] now", text())
    start("read this page", "this")
    press("link")
    waiting = chosen()
    page.keyboard.insert_text("https://www.example.com/x")
    check("%s: a word becomes a link to the address pasted next" % name, waiting == "https://example.org" and text() == "read [url=https://www.example.com/x]this[/url] page", (waiting, text()))
    start("a\nb\n\nc", "a\nb\n\nc")
    press("list")
    check("%s: three selected lines are a list of three points" % name, text() == "[list]\n[*] a\n[*] b\n[*] c\n[/list]", text())
    start("")
    press("italic")
    page.keyboard.type("new")
    check("%s: with nothing selected the next words go inside" % name, text() == "[i]new[/i]", text())
    start("typed before ")
    page.click("#info-desc-emoji")
    page.locator(".shout-picker-cell").first.click()
    until(page, lambda: text() != "typed before ")
    picked = text()
    page.keyboard.press("Escape")
    page.click("#info-desc")
    undo()
    gone = text()
    undo()
    check("%s: an emoji can be taken back, and what was typed before it as well" % name, len(picked) > len("typed before ") and gone == "typed before " and text() != "typed before ", (picked, gone, text()))
    page.select_option("#info-desc-format", "markdown")
    start("a\nb", "a\nb")
    press("list")
    listed = text()
    start("see https://www.example.com/film now", "https://www.example.com/film")
    press("link")
    check("%s: Markdown keeps a bare address, which is a link already, and lists every line" % name, listed == "- a\n- b" and text() == "see https://www.example.com/film now", (listed, text()))
    page.evaluate("(() => { const f = document.getElementById('info-desc'); f.maxLength = f.value.length + 4; f.setSelectionRange(0, 3); })()")
    press("bold")
    fits = text()
    press("bold")
    check("%s: what does not fit is not written, and that is said" % name, fits == "**see** https://www.example.com/film now" and text() == fits and any("no room" in s for s in page.locator(".pub-tip").all_inner_texts()), (text(), page.locator(".pub-tip").all_inner_texts()))
    check("%s: no script broke" % name, page.errors == [], page.errors)
    page.context.close()


with sync_playwright() as play:
    ran = 0
    for name, kind in (("Chromium", play.chromium), ("Firefox", play.firefox)):
        try:
            browser = kind.launch()
        except Exception:
            skip("the editor in " + name, "it is not installed here")
            continue
        ran += 1
        in_a_browser(name, browser)
        if name == "Chromium":
            chrome = browser
        else:
            browser.close()
    if not ran:
        _lib.stop(77, "SKIP no browser of Playwright's here")
    page = window(chrome, MEMBER)

    description(page)
    page.fill("#info-desc", "[b]first[/b]")
    late = []
    page.route("**/*endpoint=richtext_preview", lambda r: late.append(r) if not late else r.continue_())
    page.click('.info-desc-editor .rt-tab[data-rt="preview"]')
    until(page, lambda: late)
    page.select_option("#info-desc-format", "markdown")
    until(page, lambda: "[b]first[/b]" in page.inner_text("#info-desc-preview"))
    late[0].continue_()
    page.wait_for_timeout(500)
    check("an answer about an older text does not take the place of the newer one's", "[b]first[/b]" in page.inner_text("#info-desc-preview"), page.inner_text("#info-desc-preview"))
    page.unroute("**/*endpoint=richtext_preview")

    LOST = "[url=page.example/file]get it[/url] and [url=www.example.com]this[/url]"
    page.select_option("#info-desc-format", "bbcode")
    page.click('.info-desc-editor .rt-tab[data-rt="write"]')
    page.fill("#info-desc", LOST)
    page.click('.info-desc-editor .rt-tab[data-rt="preview"]')
    said = lambda place: "left out: 1" in page.inner_text(place)
    until(page, lambda: said("#info-desc-help"))
    check("the preview says which addresses are left out, and why", said("#info-desc-help") and page.locator('#info-desc-preview a[href="https://www.example.com"]').count() == 1, page.inner_text("#info-desc-help"))
    page.locator(".info-desc-editor .btn-primary, .info-desc-editor .btn").filter(has_text="Send").first.click()
    until(page, lambda: "left out: 1" in page.inner_text("#info-overlay") and value("SELECT description FROM hash_content WHERE info_hash = ?", H) is not None)
    check("... and so does the answer to a save, which refuses nothing", value("SELECT description FROM hash_content WHERE info_hash = ?", H) == LOST and "left out: 1" in page.inner_text("#info-overlay"), page.inner_text("#info-overlay")[:900])
    change("DELETE FROM hash_content")
    ann = value("SELECT id FROM users WHERE username = 'ed_ann'")
    change("INSERT INTO user_friends (user_id, friend_id, status) VALUES (?, (SELECT id FROM users WHERE username = 'ed_bob'), 'accepted')", ann)
    change("INSERT INTO user_lists (user_id, name, slug, description, visibility) VALUES (?, 'Mine', 'mine', '', 'private')", ann)
    answers = [MEMBER.post("shout_post", {"body": LOST, "format": "bbcode"}), MEMBER.post("user_messages", {"to": "ed_bob", "body": LOST, "format": "bbcode"}),
               MEMBER.post("user_lists", {"op": "edit", "id": value("SELECT id FROM user_lists WHERE user_id = ?", ann), "name": "Mine", "description": LOST, "format": "bbcode"}), MEMBER.post("shout_post", {"body": "[url=https://www.example.com]fine[/url]", "format": "bbcode"})]
    check("the shoutbox, a message and a list say it too, and say nothing when nothing is left out", all(code == 200 for code, _ in answers) and ["left out: 1" in str(a.get("note")) for _, a in answers] == [True, True, True, False], [(code, a.get("note"), a.get("error")) for code, a in answers])

    description(page)
    page.wait_for_selector("#cm-new")
    over = lambda: "rt-counter-over" in (page.locator("#cm-new-count").get_attribute("class") or "")
    page.fill("#cm-new", "x" * 501)
    red = over()
    page.fill("#cm-new", "x" * 500)
    check("the counter of a comment turns red past the limit, and back", red and not over(), (red, page.inner_text("#cm-new-count")))
    check("no script of the page broke", page.errors == [], page.errors)

    page = window(chrome, OWNER)
    calls = []

    def answer(route):
        body = json.loads(route.request.post_data or "{}")
        calls.append(body.get("text"))
        if len(calls) == 1:
            route.fulfill(status=503, content_type="application/json", body='{"error": "busy"}')
        elif body.get("text") == "refuse this":
            route.fulfill(status=429, content_type="application/json", body='{"error": "rate_limit"}')
        else:
            route.continue_()

    page.route("**/*endpoint=admin/rich_preview", answer)
    page.goto(BASE + "?action=admin-users")
    page.wait_for_function("window.AdminCommon && document.readyState === 'complete'")
    page.evaluate("() => { const f = window.probe = AdminCommon.adminRichField({rows: 3, maxLength: 2000}); f.el.querySelector('textarea').id = 'probe'; document.body.prepend(f.el); }")
    page.wait_for_timeout(300)
    before = page.is_visible(".arf-fmt")
    page.evaluate("probe.reset()")
    until(page, lambda: page.is_visible(".arf-fmt"))
    check("formats that did not come once are asked for again in the next window", before is False and page.is_visible(".arf-fmt") and page.locator(".arf-fmt").first.locator("option").count() >= 2, (before, len(calls)))
    page.locator(".arf-fmt").first.select_option("bbcode")
    page.click("#probe")
    page.keyboard.type("refuse this")
    problem = lambda: page.locator(".arf-problem").first.inner_text()
    until(page, lambda: "not available" in problem())
    check("a preview that did not come is said, instead of an empty frame", "not available" in problem() and not page.locator(".arf-preview-wrap").first.is_visible(), problem())
    page.press("#probe", "Control+a")
    page.keyboard.type("one two")
    page.evaluate("document.getElementById('probe').setSelectionRange(4, 7)")
    page.locator('.arf [data-md="table"]').first.click()
    table = page.input_value("#probe")
    page.press("#probe", "Control+z")
    check("the panel's buttons are the same: nothing selected is lost, and Ctrl+Z works", table.startswith("one two\n[table]") and page.input_value("#probe") == "one two", (table, page.input_value("#probe")))
    until(page, lambda: page.locator(".arf-preview").first.is_visible() and "one two" in page.locator(".arf-preview").first.inner_text())
    check("… and the preview is back", problem() == "" and "one two" in page.locator(".arf-preview").first.inner_text(), problem())
    check("no script of the panel broke", page.errors == [], page.errors)
finish()
