"""The owner's own pages and the front page: a draft never touches what is published, an old window never deletes a text, and the two editors say how things are.  python tests/run.py site_pages
The part in a browser needs Playwright (pip install playwright, playwright install chromium); without it that part is skipped."""
import json
import re

import _lib
from _lib import change, check, finish, rows, settings, skip, value

_lib.guard()
_lib.keep_settings()
settings(default_language="en", enabled_languages="en,pl", switcher_languages="en,pl", site_name="Tracker [one]", site_url="https://pages.example/", shout_enabled=0, whitelist_public_enabled=1, tracker_mode="whitelist",
         announce_url="udp://pages.example:6969/announce", announce_url_https="https://pages.example/announce", site_email="owner@pages.example", contact_visible=1, contact_obfuscate=0, desc_max_images=5, home_layout="", users_enabled=1, index_enabled=0)
change("DELETE FROM page_content")
BASE = _lib.site()
owner = _lib.Browser(BASE).sign_in()
setting = lambda name: value("SELECT value FROM settings WHERE `key` = ?", name) or ""
stored = lambda page, lang: (rows("SELECT * FROM page_content WHERE page = ? AND lang = ?", page, lang) or [None])[0]


def guest(address, lang):
    reader = _lib.Browser(BASE)
    return reader.page(address + ("&" if "?" in address else "?") + "lang=" + lang)[1]


def ask(op, page, lang, **more):
    return owner.post("admin/page_content", {"op": op, "page": page, "lang": lang, "format": "markdown", **more})


for page, address in (("tos", "?action=tos"), ("home:about", "")):
    code, answer = ask("save", page, "pl", body="Opublikowane słowa", enabled=True)
    check(page + ": published, a visitor gets it", code == 200 and "Opublikowane słowa" in guest(address, "pl"), (code, answer))
    code, answer = ask("save", page, "pl", body="Szkic na jutro", enabled=False)
    seen = guest(address, "pl")
    row = stored(page, "pl")
    check("… and still gets it after a draft of the next version is saved", code == 200 and "Opublikowane słowa" in seen and "Szkic na jutro" not in seen
          and (int(row["enabled"]), row["body"], row["draft_body"]) == (1, "Opublikowane słowa", "Szkic na jutro"), (code, answer, row))
    check("… which the answer says", "still get the published version" in answer.get("message", ""), answer)
    code, answer = owner.call("admin/page_content&page=%s&version=pl" % page)
    check("… and the editor opens the draft", answer.get("body") == "Szkic na jutro" and answer["draft"] and answer["enabled"] and answer["kept"]
          and {"code": "pl", "name": "Polski", "enabled": True, "draft": True} in answer["languages"], answer.get("languages"))
    check("… without the panel changing its own language", 'lang="en"' in owner.page("?action=admin-audit")[1][:400])
    code, answer = ask("discard", page, "pl")
    code2, again = owner.call("admin/page_content&page=%s&version=pl" % page)
    check("a draft thrown away brings the published words back", code == 200 and again["body"] == "Opublikowane słowa" and not again["draft"] and ask("discard", page, "pl")[0] == 409, (code, answer, again["body"]))
    ask("save", page, "pl", body="Szkic na jutro", enabled=False)
    code, answer = ask("save", page, "pl", body="Szkic na jutro", enabled=True)
    seen = guest(address, "pl")
    check("the draft published takes the place of the old words and is no draft any more", "Szkic na jutro" in seen and "Opublikowane słowa" not in seen and stored(page, "pl")["draft_body"] is None, (code, answer))
    code, answer = ask("save", page, "en", body="A draft in English", enabled=False)
    check("a draft in a language that has nothing: its readers get the other version, and the answer says which", "get the PL version" in answer.get("message", "") and "Szkic na jutro" in guest(address, "en"), answer)
    code, answer = ask("unpublish", page, "pl")
    check("taken down, the built-in text is back and the words are kept", code == 200 and "Szkic na jutro" not in guest(address, "pl") and stored(page, "pl")["body"] == "Szkic na jutro" and "built-in text" in answer["message"]
          and ask("unpublish", page, "pl")[0] == 409, (code, answer))
    code, answer = ask("save", page, "pl", body="Trzecia wersja", enabled=False)
    check("… also after another draft", code == 200 and stored(page, "pl")["body"] == "Szkic na jutro" and stored(page, "pl")["draft_body"] == "Trzecia wersja", (code, stored(page, "pl")))
    ask("discard", page, "en")
    check("a draft with nothing under it leaves no row behind", stored(page, "en") is None, stored(page, "en"))
change("DELETE FROM page_content")

letters = "ż" * 60000
code, answer = ask("save", "tos", "pl", body=letters, enabled=False)
check("the limit counts letters: 60 000 Polish ones fit", code == 200 and stored("tos", "pl")["draft_body"] == letters, (code, str(answer)[:200]))
code, answer = ask("save", "tos", "pl", body=letters + "ż", enabled=False)
code2, preview = ask("preview", "tos", "pl", body=letters + "ż")
check("… and one more does not, in the preview neither", code == 400 and code2 == 400 and "60" in answer.get("error", ""), (code, code2, str(answer)[:200]))
code, answer = ask("save", "tos", "pl", body="![x](https://a.example/1.png)\n" * 6, enabled=True)
check("too many pictures are refused with both numbers", code == 400 and "6" in answer.get("error", "") and "5" in answer.get("error", ""), (code, answer))
code, answer = ask("save", "tos", "pl", body="[Regulamin](strona.html)", enabled=False)
check("an address that is left out is named, and the text is kept", code == 200 and "left out: 1" in answer.get("message", ""), (code, answer))

first = owner.call("admin/home_layout")[1]
KEYS = [s["key"] for s in first["sections"]]


def layout(mark, **more):
    return owner.post("admin/home_layout", {"op": "save", "mark": mark, "order": KEYS, "hidden": [], "headings": {}, "tagline": "", "custom": [], "removed": [], **more})


code, answer = layout(first["mark"], order=KEYS + ["new_1"], custom=[{"key": "new_1", "label": "Rules"}])
ask("save", "home:custom_1", "en", body="What we ask for", enabled=True)
check("a section of one's own with its text", code == 200 and "What we ask for" in guest("", "en"), (code, answer))
code, answer = layout(first["mark"], order=KEYS[::-1])
check("the window opened before it does not take it away with a new order", code == 409 and answer.get("code") == "changed" and stored("home:custom_1", "en") is not None
      and "custom_1" in setting("home_layout"), (code, answer))
now = owner.call("admin/home_layout")[1]["mark"]
code, answer = layout(now)
check("a section that is only missing from the list keeps its text", code == 200 and "custom_1" not in setting("home_layout") and stored("home:custom_1", "en") is not None, (code, answer))
code, answer = layout(owner.call("admin/home_layout")[1]["mark"], order=KEYS + ["new_1"], custom=[{"key": "new_1", "label": "Another"}])
check("… which is not given to a new one", code == 200 and "custom_2" in setting("home_layout") and "What we ask for" not in guest("", "en"), setting("home_layout"))
ask("save", "home:custom_2", "en", body="Second", enabled=True)
code, answer = layout(owner.call("admin/home_layout")[1]["mark"], removed=["custom_2", "about", "tos"])
check("a removed one takes its own text, and nobody else's", code == 200 and stored("home:custom_2", "en") is None and stored("home:custom_1", "en") is not None, (code, answer))
change("DELETE FROM page_content")
settings(home_layout="")

row = lambda key: next(s for s in owner.call("admin/home_layout")[1]["sections"] if s["key"] == key)
rights = value("SELECT permissions FROM user_groups WHERE slug = 'guest'")
given = ("home.stats", "shout.view")
as_guests = lambda *may: change("UPDATE user_groups SET permissions = ? WHERE slug = 'guest'", json.dumps({**{k: v for k, v in json.loads(rights).items() if k not in given}, **{k: True for k in may}}))
as_guests(*given)
said = {}
for name, values in (("off", {"shout_enabled": 0}), ("page", {"shout_enabled": 1, "shout_placement": "page"}), ("on", {"shout_enabled": 1, "shout_placement": "home"})):
    settings(**values)
    said[name] = (row("shoutbox")["live"], row("shoutbox")["why"])
check("the layout says why the shoutbox is not on the page", said["off"][0] is False and said["page"][0] is False and said["off"][1] != said["page"][1] and said["on"] == (True, ""), said)
settings(tracker_stats_enabled=1, tracker_stats_show_home=1)
before = row("stats")["live"]
as_guests()
check("… and that visitors may not see the statistics or the room, although the owner may", before is True and row("stats")["live"] is False and "home.stats" in row("stats")["why"]
      and row("shoutbox")["live"] is False and "shout.view" in row("shoutbox")["why"], (before, row("stats"), row("shoutbox")))
change("UPDATE user_groups SET permissions = ? WHERE slug = 'guest'", rights)
settings(shout_enabled=0)

LINK = "[url=https://pages.example/?q={{contact_email}}]a[/url] [url={{site_url}}]home[/url] [url=https://pages.example/{{block:announce}}]b[/url] {{site_name}} {{year}} {{contact_email}}"
code, answer = owner.post("admin/page_content", {"op": "save", "page": "home:about", "lang": "en", "format": "bbcode", "body": LINK, "enabled": True})
part = re.search(r'<div class="rt rt-home">(.*?)</div>', guest("", "en"), re.S)
part = part.group(1) if part else ""
check("a piece inside an address never breaks the page: finished ones go, plain ones work", re.findall(r'href="([^"]*)"', part) == ["https://pages.example/?q=", "https://pages.example/", "https://pages.example/", "mailto:owner@pages.example"]
      and "Tracker [one]" in part and "{{" not in part, part)
settings(site_email="")
bare = guest("", "en")
settings(site_email="owner@pages.example")
check("the sentence that ends with the site's address stands only where there is one", 'class="contact-disclaimer"' in guest("", "en") and 'class="contact-disclaimer"' not in bare and "contact-report-cta" in bare)
code, answer = owner.post("admin/page_content", {"op": "preview", "page": "home:about", "lang": "en", "format": "bbcode", "body": LINK})
check("… and the editor names the ones it left out", "contact_email" in str(answer.get("warning")) and "block:announce" in str(answer.get("warning")), answer.get("warning"))
settings(contact_obfuscate=1)
seen = guest("", "en")
check("an address hidden from robots is hidden in a pasted piece too", "owner@pages.example" not in seen and "data-reveal-email" in seen, re.findall(r".{60}owner@pages\.example.{40}", seen)[:2])
settings(contact_obfuscate=0, donations_enabled=1, donation_fields=json.dumps([{"label": 'Coffee & "cake"', "value": "abc"}]))
seen = guest("", "en")
check("a donation's label is said as it was typed", 'Coffee &amp; &quot;cake&quot;' in seen and "&amp;amp;" not in seen and "&amp;quot;" not in seen, re.findall(r'data-tip="[^"]*Coffee[^"]*"', seen))
settings(donation_fields="[]", wallet_btc="bc1 & old", wallet_eth="")
upgraded = "$db->exec(\"DELETE FROM settings WHERE `key` = 'schema_once_v123_wallets'\"); $db->beginTransaction(); trackerSchemaDataMigrations($db, $cfg); $db->commit();"
_lib.php(upgraded)
seen = guest("", "en")
check("the wallets of an old site become fields one can edit", value("SELECT value FROM settings WHERE `key` = 'donation_fields'") == '[{"label":"Bitcoin (BTC)","value":"bc1 & old"}]'
      and "bc1 &amp; old" in seen and not value("SELECT COUNT(*) FROM settings WHERE `key` LIKE 'wallet%%'"), value("SELECT value FROM settings WHERE `key` = 'donation_fields'"))
settings(wallet_btc="another")
_lib.php(upgraded)
check("… and fields that are there already stay as they are", "another" not in value("SELECT value FROM settings WHERE `key` = 'donation_fields'"))
settings(donations_enabled=0, donation_fields="[]")
change("DELETE FROM page_content")

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    skip("the editor in a browser", "no Playwright here")
    finish()
until = lambda page, test: any(test() or page.wait_for_timeout(50) for _ in range(160))
with sync_playwright() as play:
    try:
        browser = play.chromium.launch()
    except Exception:
        skip("the editor in a browser", "Chromium of Playwright's is not here")
        finish()
    seen = browser.new_context(viewport={"width": 1400, "height": 1000}, reduced_motion="reduce")
    seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in owner.cookies()] + [{"name": "lang", "value": "en", "url": BASE}])
    page = seen.new_page()
    page.set_default_timeout(15000)
    errors = []
    page.on("pageerror", lambda e: errors.append(str(e)[:300]))
    page.goto(BASE + "?action=settings")
    page.wait_for_function("window.PageContentEditor")
    page.evaluate("PageContentEditor.open('info', 'en')")
    page.wait_for_selector("#pageEditModal.show")
    text = lambda: page.input_value("#pc-body")
    asked = lambda: page.locator("#commonConfirmModal").is_visible()
    buttons = lambda: [b for b in ("unpublish", "discard", "draft", "publish") if page.is_visible("#pc-" + b)]
    check("a page nobody has rewritten can be saved as a draft or published", buttons() == ["draft", "publish"], buttons())
    page.click("#pc-markers summary")
    listed = page.locator("#pc-markers li")
    on = page.locator("#pc-markers li:has(> code:text-is('whitelist'))")
    off = page.locator("#pc-markers li:has(> code:text-is('open'))")
    check("the conditions are listed with what they mean and how they stand", listed.count() > 50 and "registered torrents only" in on.inner_text() and on.locator(".pc-dot-live").count() == 1 and off.locator(".pc-dot-none").count() == 1, listed.count())
    page.fill("#pc-body", "Always.\nOnly registered torrents.\nEnd.")
    page.evaluate("(() => { const f = document.getElementById('pc-body'); f.setSelectionRange(8, 34); })()")
    off.locator("button").first.click()
    kept = text()
    until(page, lambda: "Always." in page.frame_locator("#pc-preview").locator("body").inner_text())
    seen_now = page.frame_locator("#pc-preview").locator("body").inner_text()
    check("a press puts the marks round the selected lines, and the preview follows", kept == "Always.\n[[if:open]]\nOnly registered torrents.\n[[/if]]\nEnd." and "Only registered" not in seen_now and "End." in seen_now, (kept, seen_now))
    page.press("#pc-body", "Control+z")
    check("… and Ctrl+Z takes them back", text() == "Always.\nOnly registered torrents.\nEnd.", text())
    page.click("#pc-values summary")
    page.press("#pc-body", "Control+End")
    page.locator("#pc-values button", has_text="shout_keep_days").click()
    check("the values are listed too, with what they say now", text().endswith("End.[[value:shout_keep_days]]") and "day" in page.locator("#pc-values li", has_text="shout_keep_days").inner_text(), text())

    page.keyboard.press("Escape")
    until(page, asked)
    check("closing with words not saved asks", asked() and page.is_visible("#pageEditModal"))
    page.click("#commonConfirm-cancel")
    page.click("#pc-draft")
    until(page, lambda: buttons() == ["draft", "publish"] and "draft" in page.inner_text("#pc-title"))
    check("a saved draft leaves the window open and says what it is", page.is_visible("#pageEditModal") and "draft" in page.inner_text("#pc-title") and value("SELECT draft_body FROM page_content WHERE page = 'info'") == text(), page.inner_text("#pc-title"))
    page.select_option("#pc-format", "bbcode")
    page.keyboard.press("Escape")
    until(page, asked)
    check("… and a format changed since is a change", asked())
    page.click("#commonConfirm-cancel")
    until(page, lambda: not asked())
    page.select_option("#pc-format", "markdown")
    page.click("#pc-publish")
    until(page, lambda: "unpublish" in buttons())
    check("published, it can be taken down", buttons() == ["unpublish", "draft", "publish"] and "Always." in guest("?action=info", "en"), buttons())
    page.fill("#pc-body", "Something new.")
    page.click("#pc-draft")
    until(page, lambda: "discard" in buttons())
    check("a draft beside it can be thrown away", buttons() == ["unpublish", "discard", "draft", "publish"] and "Always." in guest("?action=info", "en"), buttons())

    late = []
    hold = lambda r: late.append(r) if json.loads(r.request.post_data)["op"] == "preview" and not late else r.continue_()
    page.route("**/*endpoint=admin/page_content", hold)
    page.fill("#pc-body", "The older words")
    until(page, lambda: late)
    page.fill("#pc-body", "The newer words")
    shown = lambda: page.frame_locator("#pc-preview").locator("body").inner_text()
    until(page, lambda: "newer" in shown())
    late[0].continue_()
    page.wait_for_timeout(500)
    check("a preview that comes late does not take the place of the newer one", "newer" in shown(), shown())
    page.unroute("**/*endpoint=admin/page_content")

    page.click("#pc-discard")
    until(page, asked)
    page.click("#commonConfirm-ok")
    until(page, lambda: text().startswith("Always."))
    check("the draft gone, the published words are in the window", text().startswith("Always.") and "discard" not in buttons(), text())
    page.fill("#pc-body", "x" * 59999 + "\U0001F680\U0001F680")
    check("the counter counts letters, an emoji is one", "60,001" in page.inner_text("#pc-count") and "text-danger" in page.get_attribute("#pc-count", "class"), page.inner_text("#pc-count"))
    check("no script broke", errors == [], errors)
finish()
