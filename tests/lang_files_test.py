"""Languages and icon packages in the panel: a small file completes a translation, a mistake can be taken back, a damaged file stops nothing.
python tests/run.py lang_files      The part in the browser needs Playwright with its Chromium."""
import io
import json
import os
import re
import shutil
import zipfile

import _lib
from _lib import ROOT, check, settings, value

_lib.guard()
_lib.keep_settings()
settings(default_language="en", enabled_languages="en,pl", switcher_languages="", user_languages="", icon_library="fontawesome", fa_source="cdn6", fa_pack="", fa_pack_styles="[]", admin_reauth_max_attempts="20", login_lockout_attempts="1000")
site = _lib.site()
LANG = os.path.join(ROOT, "lang")
for code in ("de", "ar"):
    for place in (LANG, os.path.join(LANG, ".prev")):
        if os.path.exists(os.path.join(place, code + ".php")):
            os.remove(os.path.join(place, code + ".php"))

owner = _lib.Browser(site).sign_in()
owner.page("?action=settings")
ask = lambda **body: owner.post("admin/languages", body)
table = lambda: {x["code"]: x for x in owner.call("admin/languages")[1]["languages"]}
english = owner.call("admin/languages&export=en")[1]["strings"]
size = len(english)

code, whole = ask(op="upload", code="de", strings=english)
check("the English file sent back as a translation is taken whole, with its own markup", code == 200 and whole["dropped"] == [] and whole["skipped"] == 0 and whole["strings"] == size, whole.get("message"))
code, one = ask(op="upload", code="de", strings={"nav.home": "Startseite"})
now = owner.call("admin/languages&export=de")[1]["strings"]
check("a file with one text completes the language and takes nothing from it", code == 200 and one["strings"] == size and one["sent"] == 1 and len(now) == size and now["nav.home"] == "Startseite", one)
check("… and the version before it can come back", table()["de"]["previous"]["strings"] == size)
code, cut = ask(op="upload", code="de", mode="replace", strings={"nav.home": "Nur das"})
row = table()["de"]
check("in place of the whole it is what it says", code == 200 and row["strings"] == 1 and row["previous"]["strings"] == size, row)
code, back = ask(op="restore", code="de")
row = table()["de"]
check("… until it is taken back", code == 200 and row["strings"] == size and row["previous"]["strings"] == 1 and str(size)[:2] in re.sub(r"\D", "", back["message"]), back)
ask(op="restore", code="de")
check("… and that can be taken back too", table()["de"]["strings"] == 1)
ask(op="restore", code="de")
told = ask(op="restore", code="pl")
check("a language without an earlier version says so", told[0] == 400 and "earlier" in told[1]["error"], told)
bad = ask(op="upload", code="de", strings={"nav.home": "<img src=x onerror=alert(1)>", "nav.info": "Info"})
check("a stranger's markup is left out by name, the rest comes in", bad[0] == 200 and bad[1]["dropped"] == ["nav.home"] and owner.call("admin/languages&export=de")[1]["strings"]["nav.home"] == "Startseite", bad)

ask(op="toggle", code="de", scope="enabled", enabled=True)
settings(default_language="de")
off = ask(op="toggle", code="de", scope="enabled", enabled=False)
check("the site's own language cannot be switched off under it", off[0] == 400 and "Deutsch" in off[1]["error"] and table()["de"]["enabled"], off)
settings(default_language="en")
check("… any other can", ask(op="toggle", code="de", scope="enabled", enabled=False)[0] == 200 and not table()["de"]["enabled"])

ask(op="toggle", code="de", scope="enabled", enabled=True)
with open(os.path.join(LANG, "de.php"), "w", encoding="utf-8") as f:
    f.write("<?php\nreturn ['nav.home' => 'x' 'nav.info' => 'y'];\n")
code, rows = owner.call("admin/languages")
row = {x["code"]: x for x in rows["languages"]}["de"]
page = _lib.Browser(site).page("?action=info&lang=de")
check("a damaged file leaves the table where it was, says which one it is, and visitors read English", code == 200 and row["broken"] and row["strings"] == 0 and page[0] == 200 and '<html lang="en"' in page[1] and len(page[1]) > 3000, row)
fixed = ask(op="restore", code="de")
check("… and the earlier version puts it right", fixed[0] == 200 and not table()["de"]["broken"], fixed)

known = {x["code"]: x for x in rows["known"]}
check("a language from right to left is said to have no layout here", known["ar"]["rtl"] and known["he"]["rtl"] and not known["de"]["rtl"])

STORE = os.path.join(ROOT, "config", "iconpacks")


def package(version, styles, names=("house", "user", "clock", "images")):
    """A small Font Awesome package of the shape the import knows, or None where there is no font to put in it."""
    for base, _, files in os.walk(os.path.join(ROOT, "tests")):
        for f in files:
            if f.endswith(".woff2"):
                return os.path.join(base, f)
    return None


settings(fa_source="pack", fa_pack="fa-pro-7.3.1-0123abcd", site_name="Before")
code, html = owner.page("?action=settings")
gone = re.search(r'<option value="fa-pro-7\.3\.1-0123abcd" data-gone="1" selected>([^<]*)</option>', html)
check("a package that is not on the disk stays named in Settings", gone is not None and "not on this server" in gone[1], gone and gone[1])
code, said = owner.post("admin/save_settings", {"site_name": "After", "fa_source": "pack", "fa_pack": "fa-pro-7.3.1-0123abcd", "fa_pack_styles": "[]"})
check("… and stops nobody from saving the rest", code == 200 and value("SELECT value FROM settings WHERE `key` = 'site_name'") == "After" and value("SELECT value FROM settings WHERE `key` = 'fa_pack'") == "fa-pro-7.3.1-0123abcd", said)
settings(fa_source="cdn6", fa_pack="")


def send(blob, name="pack.zip"):
    return owner.upload("admin/iconpacks", blob, name, op="upload", confirm_password=_lib.ADMIN_PASS)


empty = send(b"PK\x05\x06" + b"\0" * 18)
check("an empty zip is refused in words that fit it", empty[0] == 422 and empty[1]["report"]["error"] == "no_root" and "larger" not in empty[1]["error"], empty[1].get("error"))
box = io.BytesIO()
with zipfile.ZipFile(box, "w") as z:
    z.writestr("readme.txt", "nothing here")
other = send(box.getvalue())
check("… so is one without a package in it", other[0] == 422 and other[1]["report"]["error"] == "no_root", other[1].get("error"))

seen = _lib.window(owner)
if seen is None:
    _lib.skip("the windows in a browser", "Playwright is not installed")
    _lib.finish()
seen.goto(site + "?action=settings")
seen.wait_for_function("window.SettingsSave && document.querySelectorAll('#lang-body tr').length >= 3")
seen.evaluate("document.getElementById('section-languages').scrollIntoView()")
seen.click("#lang-add")
seen.wait_for_selector("#langUploadModal.show")
check("a new language has nothing to complete", not seen.locator("#lu-mode").is_visible())
part = {"name": "de.json", "mimeType": "application/json", "buffer": json.dumps({"code": "de", "strings": {"nav.info": "Infos"}}).encode()}
seen.set_input_files("#lu-file", files=[{**part, "buffer": b"{ not json"}])
seen.wait_for_function("document.getElementById('lu-file-info').textContent !== ''")
wrong = seen.locator("#lu-file-info").inner_text()
seen.set_input_files("#lu-file", files=[part])
seen.wait_for_function("document.getElementById('lu-code').value === 'de'")
check("the same file chosen again after a correction is read again", "JSON" in wrong and "de.json" in seen.locator("#lu-file-info").inner_text() and seen.evaluate("document.getElementById('lu-file').value") == "", (wrong, seen.locator("#lu-file-info").inner_text()))
words = seen.locator("#lu-mode-now").inner_text()
check("for a language that is there it offers to complete it, with both numbers", seen.locator("#lu-mode").is_visible() and seen.locator("#lu-merge").is_checked() and re.sub(r"\D", "", words) == str(size) + "1", words)
seen.click("#lu-submit")
seen.wait_for_function("!document.querySelector('#langUploadModal.show')")
seen.wait_for_timeout(500)
check("… and does", table()["de"]["strings"] == size and owner.call("admin/languages&export=de")[1]["strings"]["nav.info"] == "Infos")
seen.click("#lang-add")
seen.set_input_files("#lu-file", files=[part])
seen.wait_for_function("document.getElementById('lu-code').value === 'de'")
seen.check("#lu-replace")
seen.click("#lu-submit")
seen.wait_for_function("document.querySelectorAll('.modal.show').length === 2")
question = seen.locator(".modal.show").last.inner_text()
check("replacing a whole language by a line asks first, with the numbers", str(size)[-3:] in question and " 1" in question, question[:200])
seen.click("#commonConfirm-ok")
seen.wait_for_function("document.querySelectorAll('.modal.show').length === 0")
seen.wait_for_timeout(500)
check("… and then does it", table()["de"]["strings"] == 1)
line = seen.locator("#lang-body tr", has=seen.locator("code", has_text=re.compile("^de$")))
line.locator("button:has(.bi-arrow-counterclockwise)").click()
seen.wait_for_selector("#commonConfirmModal.show")
seen.click("#commonConfirm-ok")
seen.wait_for_timeout(900)
check("the arrow in the table brings the earlier version back", table()["de"]["strings"] == size)
check("no script broke on the way", seen.errors == [], seen.errors)
ask(op="delete", code="de")
check("a language removed takes its earlier version with it", not os.path.exists(os.path.join(LANG, "de.php")) and not os.path.exists(os.path.join(LANG, ".prev", "de.php")))
shutil.rmtree(os.path.join(LANG, ".prev"), ignore_errors=True)
_lib.finish()
