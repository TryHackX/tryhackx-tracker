"""Single texts of the site in the operator's own words: found by a fragment, held to the marks and the formatting of the original, kept through an update, and brought back.
python tests/run.py lang_texts"""
import json
import os
import re

import _lib
from _lib import account, check, php, settings

_lib.guard()
_lib.keep_settings()
OWN = os.path.join(_lib.ROOT, "config", "lang_own.json")
if os.path.exists(OWN):
    os.unlink(OWN)
settings(users_enabled=1, default_language="en", enabled_languages="", site_name="Texts")
site = _lib.site()
owner = _lib.Browser(site).sign_in()
owner.page("?action=settings")
find = lambda q: owner.call("admin/lang_texts&q=" + _lib.urllib.parse.quote(q))[1]
save = lambda key, lang, text: owner.post("admin/lang_texts", {"op": "save", "key": key, "lang": lang, "text": text})
back = lambda key, lang: owner.post("admin/lang_texts", {"op": "restore", "key": key, "lang": lang})
told = lambda r: {l["code"]: l for l in r["item"]["langs"]}

r = find("Terms of Service")
check("a fragment seen on a page leads to its text, the exact one first, in every language", r["success"] and r["items"] and r["items"][0]["langs"][0]["original"].lower().startswith("terms of service") and {l["code"] for l in r["items"][0]["langs"]} >= {"en", "pl"}, r["items"][:1])
r = find("Found: 25")
check("a number on the page stands where the text has a mark", any(i["key"] == "js.langtexts.found" for i in r["items"]), [i["key"] for i in r["items"]])
check("one letter finds nothing, nonsense neither", find("x")["items"] == [] and find("qwpeoriqwpeoriqwe")["total"] == 0)

code, r = save("nav.info", "en", "All about us")
page = _lib.Browser(site)
check("own words are said at once", code == 200 and told(r)["en"]["own"] and "All about us" in page.page("?action=info&lang=en")[1], r)
check("… and the other language keeps its own", "All about us" not in _lib.Browser(site).page("?action=info&lang=pl")[1])
code, before = page.page("?action=info&lang=en")
DICT = re.compile(r'<script src="[^"]*(i18n\.php\?[^"]+)"')
was = DICT.search(before)[1]
code, r = save("js.common.close", "en", "Shut it")
code, after = page.page("?action=info&lang=en")
now = DICT.search(after)[1]
check("the scripts' dictionary has them too, under a new address", was != now and "Shut it" in page.page(now.replace("&amp;", "&"))[1], (was, now))

R = {k: save(*k)[0:2] for k in (("js.langtexts.found", "en", "I found them"), ("js.langtexts.found", "en", "Found :n of :all"), ("nav.info", "en", "<script>alert(1)</script>"), ("nav.info", "en", "<strong>About"),
                               ("nav.info", "en", "x" * 6000), ("nav.no_such", "en", "x"), ("nav.info", "xx", "x"))}
check("what would break a page is refused: a mark that is missing or new, a script, an open tag, too much of it", [c for c, _ in R.values()] == [400, 400, 400, 400, 400, 404, 404], {str(k)[:60]: v[0] for k, v in R.items()})
check("… and the reason names the marks", ":n" in R[("js.langtexts.found", "en", "I found them")][1]["error"])
check("a time and an address are not marks", php("echo json_encode([langOwnRefused('Open 12:30', 'Closed 13:00'), langOwnRefused('See https://example.org', 'Go to https://example.org')]);").strip() == "[null,null]")
check("nothing of it was written", "alert(1)" not in open(OWN, encoding="utf-8").read())
r = owner.call("admin/lang_texts")[1]
check("without a fragment the own texts are listed", sorted(i["key"] for i in r["items"]) == ["js.common.close", "nav.info"] and r["own"] == 2, [i["key"] for i in r["items"]])
code, r = owner.call("admin/languages&export=en")
check("the file of the language stays as it is, for a download too", r["strings"]["nav.info"] != "All about us")

own = json.load(open(OWN, encoding="utf-8"))
own["en"]["nav.info"]["was"] = "00000000"
own["pl"] = {"js.wl.delete": dict(own["en"]["nav.info"], text="Do kosza", was=php("echo hash('crc32b', langRead('pl')['js.common.delete']);"))}
json.dump(own, open(OWN, "w", encoding="utf-8"))
r = owner.call("admin/lang_texts")[1]
check("an original that has changed since is told", [l["moved"] for i in r["items"] if i["key"] == "nav.info" for l in i["langs"] if l["code"] == "en"] == [True])
check("own words of a text that has another key now go with it", [(l["text"], l["moved"]) for i in r["items"] if i["key"] == "js.common.delete" for l in i["langs"] if l["code"] == "pl"] == [("Do kosza", False)]
      and "Do kosza" in page.page(DICT.search(owner.page("?action=admin-tags&lang=pl")[1])[1].replace("&amp;", "&"))[1])
back("js.common.delete", "pl")
code, r = back("nav.info", "en")
check("the original comes back", code == 200 and not told(r)["en"]["own"] and "All about us" not in page.page("?action=info&lang=en")[1])
code, r = save("js.common.close", "en", told(owner.post("admin/lang_texts", {"op": "save", "key": "js.common.close", "lang": "en", "text": "Shut it"})[1])["en"]["original"])
check("typing the original again is going back", not told(r)["en"]["own"] and r["own"] == 0)
account("lt_mod", {"panel.access": 1, "panel.audit.view": 1})
mod = _lib.Browser(site).member("lt_mod")
mod.post("user_panel_open", {"password": _lib.MEMBER_PASS})
check("only the owner rewords the site", mod.post("admin/lang_texts", {"op": "save", "key": "nav.info", "lang": "en", "text": "Mine"})[0] == 403 and _lib.Browser(site).call("admin/lang_texts")[0] in (401, 403, 404))

seen = _lib.window(owner, 1366, 900)
if seen is None:
    _lib.skip("the window", "Playwright is not installed")
else:
    seen.goto(site + "?action=settings&lang=en#section-languages")
    seen.wait_for_timeout(500)
    seen.click("#lang-own")
    seen.wait_for_selector("#langTextsModal.show")
    seen.fill("#lang-texts-q", "Terms of Service")
    seen.wait_for_selector(".lt-item textarea")
    field = seen.locator(".lt-item >> nth=0 >> textarea >> nth=0")
    key = seen.inner_text(".lt-item >> nth=0 >> .lt-key")
    field.fill("House rules")
    seen.click(".lt-item >> nth=0 >> .lt-lang >> nth=0 >> .btn-primary")
    seen.wait_for_selector(".lt-item >> nth=0 >> .lt-original")
    check("in the panel: found, rewritten and saved", json.load(open(OWN, encoding="utf-8"))["en"][key]["text"] == "House rules")
    seen.click(".lt-item >> nth=0 >> .lt-lang >> nth=0 >> .btn-outline-secondary")
    seen.wait_for_function("!!(!document.querySelector('.lt-item .lt-original'))")
    check("… and brought back", json.load(open(OWN, encoding="utf-8")) in ([], {}))
    check("the settings form knows nothing of it", not seen.locator(".settings-bar:not(.d-hidden)").count())
    check("no script broke on the way", seen.errors == [], seen.errors[:3])
os.path.exists(OWN) and os.unlink(OWN)
_lib.finish()
