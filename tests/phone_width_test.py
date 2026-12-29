"""No page is wider than the phone it is read on.  python tests/run.py phone_width
Needs Playwright with its Chromium, like settings_page_test.py; without them the file is skipped."""
import os
import re

import _lib
from _lib import ROOT, change, check

PHONE = 390
source = lambda name: open(os.path.join(ROOT, name), encoding="utf-8").read()
_lib.guard()
owner = _lib.Browser(_lib.site()).sign_in()
page = _lib.window(owner, PHONE, 800)
if page is None:
    _lib.skip("the width of the pages on a phone", "Playwright is not installed")
    _lib.finish()

change("INSERT INTO shout_emotes (code, name, mime, bytes, enabled, sha1, data) VALUES ('phone', 'A name of quite some length', 'image/png', 1, 1, ?, 'x')", "a" * 40)
public = re.findall(r"^\s+'([a-z]+)'\s+=> 'templates/pages/\w+\.php',", source("includes/site.php"), re.M)
panel = sorted(set(re.findall(r"\$action === '((?:admin|settings)[a-z-]*)'", source("index.php"))))
check("the pages are found in the code", len(public) > 15 and len(panel) > 8, [public, panel])

WIDE = """() => [document.documentElement.scrollWidth - innerWidth, ...Array.from(document.querySelectorAll('body *')).filter(e => {
    const r = e.getBoundingClientRect();
    if (!r.width || r.right <= innerWidth + 1) return false;
    for (let box = e.offsetParent; box && box !== document.body; box = box.offsetParent) if (getComputedStyle(box).overflowX !== 'visible') return false;
    return true;
}).slice(0, 4).map(e => e.tagName.toLowerCase() + (e.id ? '#' + e.id : '') + '.' + e.className + ' ' + (e.textContent || '').trim().slice(0, 30))]"""

for action in public + panel:
    page.goto(owner.base + "?action=" + action)
    page.wait_for_timeout(700 if action in panel else 350)
    wide = page.evaluate(WIDE)
    check("?action=%s fits a phone" % action, wide[0] <= 1, wide)
check("no script of these pages broke", page.errors == [], page.errors)
_lib.finish()
