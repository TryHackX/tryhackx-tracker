"""In a real browser: what somebody is writing does not vanish without a question.  python tests/run.py drafts
Needs Playwright with its Chromium (pip install playwright, playwright install chromium); without them it is skipped."""
import json
import re

import _lib
from _lib import check, change, settings, value

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    _lib.stop(77, "SKIP no Playwright here")

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, tracker_mode="blacklist", wl_allow_description=1, wl_content_review=0, comments_enabled=1, rep_enabled=1, rep_mode="stars", pm_enabled=1, pm_who="all", pm_live_seconds=0, profiles_enabled=1, profile_bio_enabled=1, antispam_enabled=0, rate_limit_user_login=1000, favourites_enabled=1)
BASE = _lib.site()
RIGHTS = ["index.view", "index.browse", "index.search", "index.magnet", "content.submit", "content.propose", "content.view", "comment.view", "comment.post", "comment.reply",
          "comment.edit_own", "pm.send", "pm.report", "profile.bio", "favourites.use", "rating.vote", "whitelist.view"]
ids = {n: _lib.account(n, RIGHTS, bio="About me") for n in ("dr_ann", "dr_bob", "dr_cat")}
H, OTHER = "b4" * 19 + "01", "b4" * 19 + "02"
for one, name in ((H, "First torrent"), (OTHER, "Second torrent")):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders) VALUES (?, ?, 'done', NOW(), 3)", one, name)
change("INSERT INTO hash_comments (info_hash, user_id, body, status) VALUES (?, ?, 'the first comment', 'visible')", H, ids["dr_bob"])
for a, b in (("dr_ann", "dr_bob"), ("dr_ann", "dr_cat")):
    low, high = sorted((ids[a], ids[b]))
    thread = change("INSERT INTO message_threads (u_low, u_high) VALUES (?, ?)", low, high)
    change("INSERT INTO user_messages (thread_id, sender_id, body) VALUES (?, ?, ?)", thread, ids[b], "hello from " + b)

with sync_playwright() as play:
    try:
        chrome = play.chromium.launch()
    except Exception as why:
        _lib.stop(77, "SKIP Chromium does not start: " + str(why)[:200])
    faults = []

    def window(browser):
        seen = chrome.new_context(viewport={"width": 1300, "height": 900}, reduced_motion="reduce")
        seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in browser.cookies()])
        page = seen.new_page()
        page.set_default_timeout(15000)
        page.on("pageerror", lambda x: faults.append(str(x)[:300]))
        page.on("dialog", lambda d: d.accept())
        return page

    def held(page, endpoint):
        """The next request to this endpoint waits; what is returned lets it go."""
        waiting = []
        page.route(re.compile(r"endpoint=" + re.escape(endpoint) + r"(&|$)"), lambda route: waiting.append(route))

        def let_go(**answer):
            for route in waiting:
                route.fulfill(**answer) if answer else route.continue_()
            page.unroute(re.compile(r"endpoint=" + re.escape(endpoint) + r"(&|$)"))
        return waiting, let_go

    def until(page, test):
        for _ in range(100):
            if test():
                return True
            page.wait_for_timeout(50)
        return False

    ann = window(_lib.Browser(BASE).member("dr_ann"))
    is_open = lambda: ann.is_visible("#info-overlay")
    asked = lambda page=ann: page.locator(".draft-ask").count() == 1

    def editor():
        ann.goto(BASE + "?action=search")
        ann.evaluate("(h) => window.TorrentInfo.open(h)", H)
        ann.click(".info-desc-open")
        ann.wait_for_selector("#info-desc")

    editor()
    ann.keyboard.press("Escape")
    check("a window with nothing written in it closes at once", until(ann, lambda: not is_open()) and not asked())
    editor()
    ann.click("#info-desc")
    ann.keyboard.type("A long description")
    ann.click(".info-desc-editor .rt-menu-btn")
    ann.keyboard.press("Escape")
    check("Esc closes the open menu of the editor, not the window", is_open() and not asked() and ann.locator(".rt-menu:not([hidden])").count() == 0)
    ann.keyboard.press("Escape")
    check("… and the next one asks, in words", is_open() and asked() and "js." not in ann.inner_text(".draft-ask"), ann.inner_text(".draft-ask"))
    ann.keyboard.press("Escape")
    check("… and Esc again goes back to writing", is_open() and not asked() and ann.input_value("#info-desc") == "A long description")
    ann.mouse.click(8, 450)
    check("a click beside the window asks too", is_open() and asked())
    ann.click(".draft-keep")
    ann.click("#info-close")
    check("… and the cross", is_open() and asked())
    ann.click(".draft-keep")
    ann.go_back()
    until(ann, asked)
    check("… and the browser's Back, with the address of the window kept", is_open() and asked() and H in ann.url, ann.url)
    ann.click(".draft-lose")
    check("thrown away, it is gone and the window closes", until(ann, lambda: not is_open()))
    editor()
    check("… and does not come back", ann.input_value("#info-desc") == "")
    ann.click("#info-desc")
    ann.keyboard.type("Kept over a reload")
    editor()
    check("a page loaded again has the description that was being written", ann.input_value("#info-desc") == "Kept over a reload")
    ann.keyboard.press("Escape")
    check("… and does not ask about words nobody touched since", until(ann, lambda: not is_open()))
    editor()
    ann.click("#info-desc-send")
    until(ann, lambda: value("SELECT COUNT(*) FROM hash_content WHERE info_hash = ? AND description = 'Kept over a reload'", H) == 1)
    ann.goto(BASE + "?action=search&hash=" + H)
    ann.click(".info-desc-edit")
    check("sent, it is no draft any more: the editor opens with the text of the site", ann.input_value("#info-desc") == "Kept over a reload")
    ann.click("#info-desc-cancel")

    def talk(torrent):
        ann.goto(BASE + "?action=search&hash=" + torrent)
        ann.wait_for_selector("#info-comments")
        if ann.locator("#info-comments[open]").count() == 0:
            ann.click("#info-comments > summary")
        ann.wait_for_selector("#cm-new")

    talk(H)
    ann.click("#cm-new")
    ann.keyboard.type("Half a comment")
    ann.locator(".star-hit").nth(7).focus()
    scrolled = ann.evaluate("document.querySelector('#info-body').scrollTop")
    asked_for = []
    ann.on("request", lambda r: asked_for.append(r.url) if "api.php" in r.url else None)
    ann.keyboard.press("Enter")
    until(ann, lambda: ann.locator(".star-hit-mine").count() == 1)
    check("rating the torrent keeps the comment that is being written, the place in the window and the keyboard on the star",
          ann.input_value("#cm-new") == "Half a comment" and ann.evaluate("document.querySelector('#info-body').scrollTop") == scrolled
          and ann.evaluate("document.activeElement.classList.contains('star-hit-mine')"), (ann.input_value("#cm-new"), scrolled))
    check("… and asks the server for the vote alone", [u.split("endpoint=")[1].split("&")[0] for u in asked_for if "rate_hash" in u or "index_" in u or "comment_" in u] == ["rate_hash"], asked_for)
    talk(OTHER)
    elsewhere = ann.input_value("#cm-new")
    talk(H)
    check("a comment that was not sent waits under its own torrent", elsewhere == "" and ann.input_value("#cm-new") == "Half a comment", (elsewhere, ann.input_value("#cm-new")))
    waiting, let_go = held(ann, "comment_post")
    ann.click(".cm-send")
    until(ann, lambda: waiting)
    ann.click("#cm-new")
    ann.keyboard.press("End")
    ann.keyboard.type(" and one more thing")
    let_go()
    until(ann, lambda: ann.locator(".cm-row").count() == 2)
    check("what is typed while a comment is being sent stays in the field, and the comment appears once",
          ann.input_value("#cm-new") == "and one more thing" and value("SELECT COUNT(*) FROM hash_comments WHERE info_hash = ? AND body = 'Half a comment'", H) == 1, ann.input_value("#cm-new"))
    ann.fill("#cm-new", "")
    ann.click(".cm-own .cm-edit")
    ann.click(".cm-edit-box textarea")
    ann.keyboard.type(" corrected")
    ann.click(".cm-edit-cancel")
    check("a correction of a comment is not thrown away by one press either", asked() and ann.locator(".cm-edit-box").count() == 1)
    ann.click(".draft-lose")
    check("… only by the second", ann.locator(".cm-edit-box").count() == 0)

    def account(tab):
        ann.click('#account-tabs .rt-tab[data-pane="%s"], .rt-tab[data-pane="%s"]' % (tab, tab))

    ann.goto(BASE + "?action=account#messages:dr_bob")
    ann.wait_for_selector("#pm-body")
    ann.click("#pm-body")
    ann.keyboard.type("To Bob")
    account("overview")
    account("messages")
    check("a message that was begun is still there after a look at another tab", ann.input_value("#pm-body") == "To Bob")
    ann.click("#pm-th-dr_cat")
    until(ann, lambda: ann.locator(".pm-head-name", has_text="dr_cat").count() == 1 and ann.locator("#pm-body").count() == 1)
    second = ann.input_value("#pm-body")
    ann.click("#pm-body")
    ann.keyboard.type("To Cat")
    ann.goto(BASE + "?action=info")
    ann.goto(BASE + "?action=account#messages:dr_bob")
    until(ann, lambda: ann.locator(".pm-head-name", has_text="dr_bob").count() == 1 and ann.locator("#pm-body").count() == 1)
    check("… and each conversation has its own", second == "" and ann.input_value("#pm-body") == "To Bob", (second, ann.input_value("#pm-body")))
    waiting, let_go = held(ann, "user_messages")
    ann.click(".pm-composer-row .btn")
    until(ann, lambda: waiting)
    ann.click("#pm-body")
    ann.keyboard.press("End")
    ann.keyboard.type(" again")
    let_go()
    until(ann, lambda: ann.locator(".pm-msg").count() == 2)
    check("what is typed while a message is being sent stays, and the message joins the conversation", ann.input_value("#pm-body") == "again"
          and ann.locator(".pm-msg-mine").count() == 1, ann.input_value("#pm-body"))
    waiting, let_go = held(ann, "user_messages")
    ann.click(".pm-composer-row .btn")
    until(ann, lambda: waiting)
    ann.click("#pm-th-dr_cat")
    until(ann, lambda: len(waiting) == 2)
    waiting.pop().continue_()
    until(ann, lambda: ann.locator(".pm-head-name", has_text="dr_cat").count() == 1 and ann.locator("#pm-body").count() == 1)
    let_go()
    until(ann, lambda: value("SELECT COUNT(*) FROM user_messages WHERE body = 'again'") == 1)
    ann.wait_for_timeout(400)
    check("a message that arrives after another conversation was opened leaves that one on the screen", ann.locator(".pm-head-name", has_text="dr_cat").count() == 1
          and ann.input_value("#pm-body") == "To Cat", ann.input_value("#pm-body"))

    ann.goto(BASE + "?action=u&name=dr_ann#bio")
    ann.wait_for_selector("#profile-bio-editor textarea")
    ann.click("#profile-bio-editor textarea")
    ann.keyboard.press("Escape")
    check("the text of a profile that was not changed closes at once", not ann.is_visible("#profile-bio-editor") and not asked())
    ann.click("#profile-bio-text")
    ann.keyboard.type(", longer")
    ann.keyboard.press("Escape")
    check("… and one that was changed asks", asked() and ann.is_visible("#profile-bio-editor"))
    ann.click(".draft-keep")
    ann.click("#profile-bio-save")
    until(ann, lambda: not ann.is_visible("#profile-bio-editor"))
    check("… but not after it was saved", not asked() and value("SELECT bio FROM users WHERE id = ?", ids["dr_ann"]) == "About me, longer")

    talk(OTHER)
    ann.click("#cm-new")
    ann.keyboard.type("Nobody else reads this")
    kept = ann.evaluate("sessionStorage.getItem('thx-drafts')")
    ann.goto(BASE + "?action=account")
    ann.click("#account-logout")
    ann.wait_for_load_state()
    until(ann, lambda: "Nobody else" not in (ann.evaluate("sessionStorage.getItem('thx-drafts')") or ""))
    check("drafts are not left to whoever sits down next", "Nobody else" in kept and "Nobody else" not in (ann.evaluate("sessionStorage.getItem('thx-drafts')") or ""))

    change("INSERT INTO appeals (name, email, infoHash, message, ip, status, appeal_type, report_id) VALUES ('Appellant', 'a@example.org', ?, 'please', '127.0.0.1', 'pending', 'unblock', 1)", H)
    appeal = value("SELECT MAX(id) FROM appeals")
    change("INSERT INTO reports (id, name, email, company, representative, objectTitle, link, infoHash, ip, checked) VALUES (1, 'Reporter', 'r@example.org', 'C', 'R', 'O', 'https://example.org/', ?, '127.0.0.1', 1)", H)
    for who, text in ((ids["dr_bob"], "one"), (ids["dr_cat"], "two")):
        comment = change("INSERT INTO hash_comments (info_hash, user_id, body, status) VALUES (?, ?, ?, 'visible')", OTHER, who, "reported " + text)
        change("INSERT INTO content_reports (kind, target_id, info_hash, author_id, reporter_id, reason, snapshot, status, open_slot) VALUES ('comment', ?, ?, ?, ?, 'bad', '', 'open', 1)", comment, OTHER, who, ids["dr_ann"])
    boss = window(_lib.Browser(BASE).sign_in())
    boss.goto(BASE + "?action=admin-users")
    boss.wait_for_selector("#us-body tr")
    boss.locator("#us-body tr", has_text="dr_bob").locator(".bi-bell, .bi-envelope, .bi-send").first.click()
    boss.wait_for_selector("#usNotifyModal.show")
    boss.wait_for_timeout(400)
    boss.mouse.click(5, 450)
    boss.wait_for_selector("#usNotifyModal", state="hidden")
    check("an empty window of the panel closes at once", True)
    boss.locator("#us-body tr", has_text="dr_bob").locator(".bi-bell, .bi-envelope, .bi-send").first.click()
    boss.wait_for_selector("#usNotifyModal.show")
    boss.wait_for_timeout(400)
    boss.click("#un-title")
    boss.keyboard.type("A notice")
    boss.click("#un-body")
    boss.keyboard.type("written for minutes")
    boss.mouse.click(5, 450)
    until(boss, lambda: asked(boss))
    check("… and one with a letter in it asks", asked(boss) and boss.is_visible("#usNotifyModal") and boss.input_value("#un-body") == "written for minutes")
    boss.click(".draft-keep")
    boss.click("#un-send")
    boss.wait_for_selector("#usNotifyModal", state="hidden")
    check("… but not once it was sent", not asked(boss) and value("SELECT COUNT(*) FROM user_notifications WHERE title = 'A notice'") == 1)

    boss.goto(BASE + "?action=admin")
    boss.click('.source-tab[data-source="appeals"]')
    boss.locator('[data-appeal-id="%s"]' % appeal).first.click()
    boss.wait_for_selector("#appealModal.show")
    boss.wait_for_timeout(400)
    boss.locator("#appealModal .arf-text").click()
    boss.keyboard.type("An answer of five minutes")
    boss.locator("#appealModal [data-appeal-report]").click()
    boss.wait_for_selector("#actionModal.show")
    boss.wait_for_timeout(500)
    boss.keyboard.press("Escape")
    boss.wait_for_selector("#appealModal.show")
    check("after a look at the report the appeal is back with the answer", boss.locator("#appealModal .arf-text").input_value() == "An answer of five minutes")
    boss.wait_for_timeout(400)
    boss.keyboard.press("Escape")
    until(boss, lambda: asked(boss))
    check("… which is still asked about", asked(boss) and boss.is_visible("#appealModal"))
    boss.click(".draft-lose")
    boss.wait_for_selector("#appealModal", state="hidden")

    boss.click('.source-tab[data-crep-kind="comment"]')
    until(boss, lambda: boss.locator(".crep-card").count() == 2)
    boss.locator(".crep-card").nth(1).locator(".crep-reply-rich textarea").fill("a long reason")
    keeps = boss.locator(".crep-card").nth(1).get_attribute("data-target")
    boss.locator(".crep-card").nth(0).locator(".crep-close").click()
    until(boss, lambda: boss.locator(".crep-card").count() == 1)
    check("closing one report keeps what is being written on another", boss.locator('.crep-card[data-target="%s"] .crep-reply-rich textarea' % keeps).input_value() == "a long reason")

    boss.goto(BASE + "?action=admin-whitelist")
    boss.click('.source-tab[data-view="clients"]')
    boss.click("#btn-cl-create")
    boss.wait_for_selector("#clOptsModal.show")
    boss.wait_for_timeout(400)
    boss.fill("#cl-opts-label", "a partner")
    waiting, let_go = held(boss, "admin/api_client_create")
    boss.click("#cl-opts-save")
    until(boss, lambda: waiting)
    let_go(status=500, content_type="application/json", body=json.dumps({"error": "the server is ill"}))
    until(boss, lambda: "ill" in boss.inner_text("#cl-opts-alert"))
    check("a key the server refused to make keeps its window and what was chosen in it", boss.is_visible("#clOptsModal") and boss.input_value("#cl-opts-label") == "a partner"
          and "the server is ill" in boss.inner_text("#cl-opts-alert"), boss.inner_text("#cl-opts-alert"))
    boss.click("#cl-opts-save")
    boss.wait_for_selector("#tokenModal.show")
    boss.wait_for_timeout(400)
    boss.keyboard.press("Escape")
    boss.wait_for_timeout(400)
    check("the key that is shown once does not vanish on Esc", boss.is_visible("#tokenModal") and len(boss.inner_text("#token-value")) > 20)

    boss.goto(BASE + "?action=admin-users")
    boss.click('#us-tabs .source-tab[data-view="write"]')
    boss.click("#bm-subject")
    boss.keyboard.type("News")
    boss.click("#bm-body")
    boss.keyboard.type("The longest letter")
    boss.reload()
    boss.click('#us-tabs .source-tab[data-view="write"]')
    check("a letter to members is there after a reload, and says so", boss.input_value("#bm-body") == "The longest letter" and boss.input_value("#bm-subject") == "News" and boss.is_visible("#bm-draft"))
    boss.select_option("#bm-mode", "selected")
    until(boss, lambda: boss.is_disabled("#bm-send"))
    check("with nobody chosen it cannot be sent", boss.is_disabled("#bm-send"))
    boss.select_option("#bm-mode", "all")
    until(boss, lambda: not boss.is_disabled("#bm-send"))
    boss.click("#bm-send")
    boss.wait_for_selector("#commonConfirmModal.show")
    says = boss.inner_text("#commonConfirm-msg")
    check("a letter that goes to the notifications alone does not speak of e-mails", "recalled" not in says, says)
    boss.click("#commonConfirm-cancel")
    boss.click("#bm-draft-clear")
    boss.reload()
    boss.click('#us-tabs .source-tab[data-view="write"]')
    check("… and cleared, it stays cleared", boss.input_value("#bm-body") == "" and not boss.is_visible("#bm-draft"))
    check("no script of these pages broke", faults == [], faults)
    chrome.close()
_lib.finish()
