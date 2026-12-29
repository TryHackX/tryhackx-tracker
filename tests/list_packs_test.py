"""A list as a ready pack: many torrents pasted at once, each with its answer, and all its magnets copied or saved as a file.  python tests/run.py list_packs
The window needs Playwright (pip install playwright, playwright install chromium); without it that part is skipped."""
import os
import re
from urllib.parse import unquote

import _lib
from _lib import change, check, finish, rows, settings, skip, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, index_enabled=1, profiles_enabled=1, lists_enabled=1, lists_public_enabled=1, lists_max_items=30, rate_limit_user_login=1000, antispam_enabled=0, tracker_mode="whitelist", default_language="en",
         announce_url="udp://tracker.example:6969/announce", index_hide_words="secretword", whitelist_path=os.path.join(_lib.FILES, "whitelist").replace("\\", "/"))
BASE = _lib.site()
MAY = ["index.view", "index.browse", "index.magnet", "whitelist.view", "favourites.view_others", "lists.use", "lists.public"]
ann = _lib.account("lp_ann", MAY)
bob = _lib.account("lp_bob", MAY)
_lib.account("lp_cid", [r for r in MAY if r != "index.magnet"])
as_ann, as_bob, as_cid = (_lib.Browser(BASE).member("lp_" + n) for n in ("ann", "bob", "cid"))
H = lambda n: "%040x" % (0xbeef0000 + n)
for n in range(1, 60):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, last_seen) VALUES (?, ?, ?, NOW())", H(n), "Pack %d" % n if n != 5 else None, "done" if n != 5 else "pending")
change("INSERT INTO banned_hashes (info_hash, reason, source) VALUES (?, 'test', 'admin')", H(3))
pack = as_ann.post("user_lists", {"op": "create", "name": "Pack"})[1]["id"]
held = lambda: [r["info_hash"] for r in rows("SELECT info_hash FROM user_list_items WHERE list_id = ? ORDER BY added_at DESC, id DESC", pack)]
as_ann.post("user_list_items", {"op": "add", "list": pack, "hash": H(2)})
_lib.php("foreach (glob('config/rate_limits*') ?: [] as $f) if (is_file($f)) @unlink($f);")

text = "\n".join([H(1), H(2).upper(), H(3), "magnet:?xt=urn:btih:%s&dn=A+name%%2C+with+a+comma&tr=udp://x" % H(4), "magnet:?xt=urn:btih:%s&dn=From+the+magnet" % H(5), "f" * 40, "not a hash", H(1), H(6) + ", " + H(7)])
code, answer = as_ann.post("user_list_items", {"op": "add", "list": pack, "text": text})
states = [(l["state"], l["name"]) for l in answer["lines"]]
check("each line of a paste has its own answer", code == 200 and states == [("added", "Pack 1"), ("already", "Pack 2"), ("blocked", None), ("added", "Pack 4"), ("added", "From the magnet"), ("unknown", None), ("invalid", None), ("invalid", None), ("invalid", None), ("added", "Pack 6"), ("added", "Pack 7")], (code, states))
check("… what was added stands in the order it was pasted, on top", held() == [H(1), H(4), H(5), H(6), H(7), H(2)] and answer["items"] == 6, held())
code, answer = as_ann.post("user_list_items", {"op": "add", "list": pack, "text": "\n".join(H(n) for n in range(8, 45))})
count = lambda state: sum(l["state"] == state for l in answer["lines"])
check("a list takes as many as the site allows and says where it stopped", (count("added"), count("full"), len(held())) == (24, 13, 30), (count("added"), count("full"), len(held())))
code, one = as_ann.post("user_list_items", {"op": "add", "list": pack, "hash": H(50)})
code2, two = as_ann.post("user_list_items", {"op": "add", "list": pack, "hash": H(1)})
check("one at a time answers as it did, and one that is there already is there also on a full list", (code, one["error"], code2, two.get("already")) == (409, "list_full", 200, True), (code, one, code2, two))
code, answer = as_bob.post("user_list_items", {"op": "add", "list": pack, "text": H(50)})
check("nobody pastes into somebody else's list", code == 404 and H(50) not in held(), (code, answer))
_lib.php("@unlink(rateLimitFile('listedit')); rateLimitAllow('listedit', 'u' . $data, 240, 3600, 210);", bob)
codes = [as_bob.post("user_lists", {"op": "create", "name": "Bob's"})[0]]
his = value("SELECT id FROM user_lists WHERE name LIKE 'Bob%%'")
answers = [as_bob.post("user_list_items", {"op": "add", "list": his, "text": "\n".join("%040x" % (0xaa0000 + 1000 * k + n) for n in range(200))}) for k in range(2)]
check("a long paste costs more than a short one", codes == [200] and [a[0] for a in answers] == [200, 429] and answers[1][1]["retry_after"] <= 3600, [(a[0], str(a[1])[:120]) for a in answers])
_lib.php("foreach (glob('config/rate_limits*') ?: [] as $f) if (is_file($f)) @unlink($f);")

change("INSERT INTO banned_hashes (info_hash, reason, source) VALUES (?, 'test', 'admin')", H(6))
change("UPDATE user_lists SET visibility = 'public' WHERE id = ?", pack)
change("UPDATE users SET lists_public = 1 WHERE id = ?", ann)
everything = "user_list_items&all=1&list=%d" % pack
code, whole = as_ann.call(everything)
code2, his_view = as_bob.call(everything)
code3, no = as_cid.call(everything)
mine = [i["info_hash"] for i in whole["items"]]
check("the whole list at once: every hash its rows show, and a blocked one left out and counted", code == 200 and len(mine) == 29 and H(6) not in mine and whole["left_out"] == 1, (code, len(mine), whole["left_out"]))
check("… to a reader of a shared list too, but to nobody who may not have magnets", code2 == 200 and H(6) not in str(his_view) and len(his_view["items"]) == 29 and code3 == 403 and "items" not in no, (code2, code3, no))
change("UPDATE user_lists SET visibility = 'private' WHERE id = ?", pack)
check("… and of a private one to its owner alone", as_bob.call(everything)[0] == 404 and as_ann.call(everything)[0] == 200)

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    skip("the window of a list", "no Playwright here")
    finish()
until = lambda page, test: any(test() or page.wait_for_timeout(50) for _ in range(200))
with sync_playwright() as play:
    try:
        browser = play.chromium.launch()
    except Exception:
        skip("the window of a list", "Chromium of Playwright's is not here")
        finish()
    settings(lists_max_items=500)
    seen = browser.new_context(viewport={"width": 1300, "height": 900}, reduced_motion="reduce", accept_downloads=True, permissions=["clipboard-read", "clipboard-write"])
    seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in as_ann.cookies()])
    p = seen.new_page()
    p.set_default_timeout(40000)
    errors = []
    p.on("pageerror", lambda e: errors.append(str(e)[:300]))
    p.goto(BASE + "?action=account#lists")
    p.click('.list-card[data-list-id="%d"] .list-name' % pack)
    box = p.locator("#lo-body .list-add textarea")
    until(p, lambda: p.locator("#lo-body .pf-row").count() == 25)
    box.fill("\n".join([H(51), H(52), "f" * 40, "nonsense"]))
    counted = p.inner_text("#lo-body .list-add-msg")
    box.press("Enter")
    still = (len(held()), box.input_value().count("\n"))
    box.fill("\n".join([H(51), H(52), "f" * 40, "nonsense"]))
    box.press("Control+Enter")
    until(p, lambda: p.locator("#lo-body .list-line").count() == 4)
    lines = p.locator("#lo-body .list-line").all_inner_texts()
    check("a paste is recognised before it is sent, Enter begins a line in it, and after sending each line says what became of it", "3 of 4" in counted and still == (30, 4) and ["added" in l for l in lines] == [True, True, False, False] and "not known here" in lines[2]
          and "2 of 4" in p.inner_text("#lo-body .list-add-msg") and box.input_value() == "" and len(held()) == 32, (counted, still, lines, p.inner_text("#lo-body .list-add-msg"), len(held())))
    sent = []
    p.route("**/api.php?endpoint=user_list_items", lambda r: (sent.append(1), r.continue_() if len(sent) == 1 else r.fulfill(status=429, content_type="application/json", body='{"error": "rate_limit", "retry_after": 1800}'))[1])
    long = ["%040x" % (0xcc0000 + n) for n in range(450)]
    box.fill("\n".join(long))
    p.click("#lo-body .list-add button")
    until(p, lambda: "30 min" in p.inner_text("#lo-body .list-add-msg"))
    left = box.input_value().split("\n")
    check("a refusal half way through a long one leaves the rest in the box", left == long[200:] and p.locator("#lo-body .list-line").count() == 200 and "30 min" in p.inner_text("#lo-body .list-add-msg"), (len(left), p.locator("#lo-body .list-line").count(), p.inner_text("#lo-body .list-add-msg")))
    p.unroute("**/api.php?endpoint=user_list_items")
    with p.expect_download() as got:
        p.click("#lo-body .list-pack button:has(.bi-download)")
    saved = open(got.value.path(), encoding="utf-8").read().strip().split("\n")
    p.click("#lo-body .list-pack button:has(.bi-magnet)")
    until(p, lambda: p.evaluate("navigator.clipboard.readText()").count("magnet:") == len(saved))
    copied = p.evaluate("navigator.clipboard.readText()").replace("\r", "").strip().split("\n")
    check("a file with a magnet in each line, named after the list, and the same copied", got.value.suggested_filename == "pack.txt" and len(saved) == 31 and copied == saved and all(re.match(r"magnet:\?xt=urn:btih:[0-9a-f]{40}(&dn=[^&]+)?&tr=", m) for m in saved)
          and "dn=Pack 1&" in unquote("\n".join(saved)), (got.value.suggested_filename, len(saved), len(copied), saved[:2]))
    check("no script broke", errors == [], errors)
finish()
