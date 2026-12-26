"""The Settings page in a real browser: what is not saved yet is counted, asked about and kept.  python tests/run.py settings_page
Needs Playwright with its Chromium (pip install playwright; playwright install chromium); without them the file is skipped."""
import json

import _lib
from _lib import check, settings, value

_lib.guard()
_lib.keep_settings()
owner = _lib.Browser(_lib.site()).sign_in()
page = _lib.window(owner)
if page is None:
    _lib.skip("the Settings page in a browser", "Playwright is not installed")
    _lib.finish()
stored = lambda name: value("SELECT value FROM settings WHERE `key` = ?", name)
sent = []
page.on("request", lambda r: sent.append(json.loads(r.post_data)) if "admin/save_settings" in r.url else None)
page.on("dialog", lambda d: (asked.append(d.type), d.accept()))
asked = []
unsaved = lambda: page.evaluate("SettingsSave.unsaved()")
shown = lambda what: page.locator(what).is_visible()


def open_page():
    page.goto(owner.base + "?action=settings")
    page.wait_for_function("window.SettingsSave", timeout=60000)


def answered(act):
    with page.expect_response(lambda r: "admin/save_settings" in r.url) as got:
        act()
    page.wait_for_timeout(250)
    return got.value.status


def put(name, given):
    page.evaluate("""([n, v]) => { const c = document.getElementById('set-' + n) || document.getElementsByName(n)[0]; c.value = v;
        c.dispatchEvent(new Event('input', { bubbles: true })); c.dispatchEvent(new Event('change', { bubbles: true })); }""", [name, given])


SAVE = lambda: page.keyboard.press("Control+s")
settings(announce_url="", site_name="Before", items_per_page="25", trusted_proxy_ips="", site_url="https://old.example.org", mail_from_email="noreply@old.example.org", captcha_threshold="6")
open_page()
check("a page that was only opened has nothing to save, and no bar", unsaved() == 0 and not shown(".settings-bar"))
SAVE()
page.wait_for_timeout(300)
check("… and saving it sends nothing", sent == [])

page.fill("#set-site_name", "After")
page.fill("#set-items_per_page", "30")
page.wait_for_timeout(300)
check("two changes are counted in the bar", shown(".settings-bar") and "2" in page.inner_text(".settings-bar-count"))
page.click(".settings-bar-count")
check("… and named by their labels", page.locator(".settings-bar-name").all_inner_texts() == [page.locator("label[for=set-site_name]").inner_text(), page.locator("label[for=set-items_per_page]").inner_text()],
      page.locator(".settings-bar-name").all_inner_texts())
code = answered(SAVE)
check("only these two are sent, with the marks of what they were", code == 200 and {k for k in sent[-1] if k != "seen"} == {"site_name", "items_per_page"} and set(sent[-1]["seen"]) == {"site_name", "items_per_page"}, sent[-1])
check("… and afterwards there is nothing left to save", unsaved() == 0 and stored("site_name") == "After")

put("captcha_threshold", "0")
SAVE()
page.wait_for_timeout(300)
check("a number out of its limits is stopped in the page", unsaved() == 1 and len(sent) == 1)
put("captcha_threshold", "")
answered(SAVE)
check("a value the server corrects is put into its field, with a word about it that stays", page.input_value("#set-captcha_threshold") == "6" and shown("#settings-alert .alert-warning") and unsaved() == 0)

put("announce_url", "no address")
code = answered(SAVE)
field = page.locator("#set-announce_url")
check("a refusal stands at its field and in the note, and the field is in sight", code == 400 and "is-invalid" in field.get_attribute("class") and shown("#settings-refused") and shown("#settings-alert .alert-danger")
      and page.evaluate("(() => { const r = document.getElementById('set-announce_url').getBoundingClientRect(); return r.top > 0 && r.bottom < innerHeight; })()"))
field.fill("")
check("… until something else is typed there", "is-invalid" not in field.get_attribute("class"))

settings(site_name="Theirs")
page.fill("#set-site_name", "Mine")
page.fill("#set-items_per_page", "35")
code = answered(SAVE)
check("a setting changed elsewhere is asked about, both values in sight", code == 409 and shown("#settingsMovedModal") and page.locator("#settings-moved-list td").all_inner_texts()[1:] == ["Theirs", "Mine"])
page.click("#settings-moved-theirs")
page.wait_for_timeout(300)
page.wait_for_function("window.SettingsSave")
check("keeping theirs brings it into the page and keeps my other change", page.input_value("#set-site_name") == "Theirs" and page.input_value("#set-items_per_page") == "35" and unsaved() == 1, unsaved())
settings(site_name="Theirs again")
page.fill("#set-site_name", "Mine")
answered(SAVE)
page.wait_for_selector("#settingsMovedModal.show")
answered(lambda: page.click("#settings-moved-mine"))
check("keeping mine writes over it", stored("site_name") == "Mine" and unsaved() == 0, stored("site_name"))

put("trusted_proxy_ips", "10.0.0.1")
answered(SAVE)
page.wait_for_selector("#settingsConfirmModal.show")
name = page.inner_text("#settings-confirm-body")
check("the password's window names the setting as the page does, not by its key", "trusted_proxy_ips" not in name and stored("trusted_proxy_ips") == "", name)
page.fill("#settings-confirm-password", "wrong")
answered(lambda: page.keyboard.press("Enter"))
check("a wrong one is said there, and the window stays", shown("#settings-confirm-alert .alert-danger") and shown("#settingsConfirmModal"))
page.fill("#settings-confirm-password", _lib.ADMIN_PASS)
answered(lambda: page.keyboard.press("Enter"))
check("the right one saves", stored("trusted_proxy_ips") == "10.0.0.1" and unsaved() == 0)
page.wait_for_selector("#settingsConfirmModal", state="hidden")

page.fill("#set-site_url", "https://www.new.example.com/")
page.locator("#set-site_url").blur()
check("a new address of the site offers its own domains for the sender, and the old one stays chosen",
      page.evaluate("[...document.getElementById('mail-from-domain').options].map((o) => o.value)") == ["old.example.org", "www.new.example.com", "new.example.com", "example.com"]
      and page.input_value("#mail-from-domain") == "old.example.org" and page.input_value("#mail-from-email") == "noreply@old.example.org")

page.click("#donation-field-add")
page.fill(".donation-field-row:last-child [data-df=label]", "Coin")
page.fill(".donation-field-row:last-child [data-df=value]", "address")
page.evaluate("document.querySelector('.tl-range-check').click()")
page.wait_for_timeout(300)
check("fields made of several controls count as one change each", unsaved() == 3, unsaved())
page.reload()
page.wait_for_function("window.SettingsSave")
check("leaving with unsaved changes is asked about", asked == ["beforeunload"], asked)
page.fill("#set-site_name", "Never saved")
page.click("#donation-field-add")
page.fill(".donation-field-row:last-child [data-df=label]", "Coin")
page.fill(".donation-field-row:last-child [data-df=value]", "address")
page.wait_for_timeout(300)
page.click(".settings-bar .btn-outline-secondary")
page.click("#commonConfirm-ok")
page.wait_for_timeout(400)
check("Discard puts everything back", unsaved() == 0 and page.input_value("#set-site_name") == "Mine" and page.locator(".donation-field-row").count() == 0)

page.fill("#set-site_name", "Typed before the session ended")
put("recaptcha_secret", "a secret")
cookies = page.context.cookies()
page.context.clear_cookies()
code = answered(SAVE)
kept = page.evaluate("sessionStorage.getItem('settings-unsaved')")
check("a session that has ended: the page says so, and keeps what was typed", code == 401 and shown("#settings-alert .alert-warning") and "Typed before" in (kept or ""), (code, kept))
check("… but never a secret", "a secret" not in (kept or ""), kept)
page.context.add_cookies(cookies)
asked.clear()
open_page()
check("… and after signing in the changes are back, not saved yet", page.input_value("#set-site_name") == "Typed before the session ended" and unsaved() == 1 and stored("site_name") == "Mine" and asked == [], (unsaved(), asked))
settings(backup_profile="custom", backup_items="tracker-db,web-certificates")
open_page()
check("the backup's own choice offers the parts of the tracker, and shows a part of the server by its name", page.locator(".bk-item-check").count() == 10 and page.locator(".bk-item-check:checked").count() == 1 and page.input_value("#bk-items-own") == "web-certificates")
page.evaluate("document.getElementById('bk-set-tracker-config').click()")
put_own = lambda given: page.evaluate("(v) => { const c = document.getElementById('bk-items-own'); c.value = v; ['input', 'change'].forEach((e) => c.dispatchEvent(new Event(e, { bubbles: true }))); }", given)
put_own("web-certificates, Mail-Boxes, ../etc, $(id)")
page.wait_for_timeout(300)
check("what is not a name is said to be none", shown("#bk-items-bad") and "../etc, $(id)" in page.inner_text("#bk-items-bad"), page.locator("#bk-items-bad").text_content())
code = answered(SAVE)
check("… and a name nobody here knows is saved, the rest is not", code == 200 and stored("backup_items") == "tracker-db,tracker-config,web-certificates,mail-boxes", stored("backup_items"))
check("no script of the page broke on the way", page.errors == [], page.errors)
_lib.finish()
