"""Finding and filling in Settings: the search without accents, sizes, shares, switches, the Test buttons, the language.  python tests/run.py settings_ease"""
import json
import os
import re

import _lib
from _lib import ROOT, change, check, php, rows, settings, value

_lib.guard()
_lib.keep_settings()
settings(default_language="pl", enabled_languages="", net_monitor_enabled="1", ot_cluster_enabled="0", sysctl_enabled="0", dbmem_enabled="0", backup_enabled="0")
site = _lib.site()
owner = _lib.Browser(site).sign_in()
_, html = owner.page("?action=settings")

turned = [m[1] for m in re.finditer(r'<select [^>]*name="([a-z0-9_]+)"[^>]*>(.*?)</select>', html, re.S)
          if re.findall(r'<option value="([^"]*)"', m[2]) == ["0", "1"]]
check("a switch has what turns it on first, everywhere", turned == [], turned)
places = dict(re.findall(r'<div class="settings-section" id="([^"]+)" data-group="([^"]+)"', html))
check("the search, the covers and the tags have a group of their own", [places.get("section-" + s) for s in ("search", "info", "facts", "bulkmail", "users")] == ["search", "search", "search", "mail", "users"], places)
inside = lambda section, key: re.search(r'id="section-%s".*?(?=<div class="settings-section")' % section, html, re.S)[0].count('name="%s"' % key)
check("… with their fields, each once on the page", all(inside(s, k) == 1 and html.count('name="%s"' % k) == 1 for s, k in (
    ("search", "index_search_enabled"), ("search", "index_files_skip_words"), ("info", "thumbs_width"), ("info", "rows_open_info"), ("facts", "tags_enabled"), ("bulkmail", "mail_sender_address"))))

change("DELETE FROM settings WHERE `key` IN ('wl_content_autopublish', 'language_auto')")
change("INSERT INTO settings (`key`, value) VALUES ('wl_content_autopublish', '1'), ('language_auto', '1')")
settings(wl_content_review="1", default_language="pl")
change("DELETE FROM settings WHERE `key` = 'schema_once_v119_two_settings_less'")
php("setSetting($db, 'schema_version', '118'); $cfg = getSettings($db, true); ensureSchema($db, $cfg);")
after = {r["key"]: r["value"] for r in rows("SELECT `key`, value FROM settings WHERE `key` IN ('wl_content_autopublish', 'language_auto', 'wl_content_review', 'default_language', 'schema_version')")}
now = value("SELECT value FROM settings WHERE `key` = 'schema_version'")
check("the upgrade takes the two settings that said the same as another, with what they said", after == {"wl_content_review": "0", "default_language": "auto", "schema_version": now}, after)
settings(default_language="pl")

owner.page("?action=settings")
bad = owner.post("admin/save_settings", {"default_language": "xx"})
good = owner.post("admin/save_settings", {"default_language": "auto"})
check("the site's language is a field like any other, and only a language there is", bad[0] == 400 and bad[1].get("field") == "default_language" and good[0] == 200 and value("SELECT value FROM settings WHERE `key` = 'default_language'") == "auto", (bad, good))
page_in = lambda want: re.search(r'<html lang="(\w+)"', _lib.urllib.request.urlopen(_lib.urllib.request.Request(site + "?action=info", headers={"Accept-Language": want})).read().decode())[1]
check("'automatic' gives a visitor what their browser asks for", page_in("pl-PL,pl;q=0.9,en;q=0.8") == "pl" and page_in("de,en;q=0.5") == "en" and page_in("pls,plt;q=0.9") == "en")
told = json.loads(php("$out = []; foreach (['fil-PH', 'nb-NO', 'iw', 'pol', 'pl-PL'] as $h) { $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $h; $GLOBALS['__lang']['available'] = ['en' => 'E', 'pl' => 'P', 'tl' => 'T', 'no' => 'N', 'he' => 'H', 'fi' => 'F'];"
                      " $GLOBALS['__lang']['lists'] = []; $out[] = langFromAcceptLanguage([]); } echo json_encode($out);"))
check("codes of three letters and the other names of a language are understood", told == ["tl", "no", "he", None, "pl"], told)
settings(default_language="pl")

page = _lib.window(owner)
if page is None:
    _lib.skip("the page in a browser", "Playwright is not installed")
    _lib.finish()
page.goto(site + "?action=settings")
page.wait_for_function("window.SettingsSave")
page.wait_for_timeout(600)

box = page.locator("#settings-search")
box.focus()


def found(word):
    box.fill(word)
    page.wait_for_timeout(260)
    return page.evaluate("[...document.querySelectorAll('.settings-section')].filter(s => s.offsetParent).reduce((n, s) => n + [...s.querySelectorAll('[name]')].filter(f => f.offsetParent).length, 0)")


same = [(a, found(a), b, found(b)) for a, b in (("hasło", "haslo"), ("obciążenie", "obciazenie"), ("przeglądarka", "przegladarka"), ("użytkownicy", "uzytkownicy"), ("język", "jezyk"), ("dźwięki", "dzwieki"), ("wiadomości", "wiadomosci"), ("zgłoszenia", "zgloszenia"))]
check("a word finds the same with its accents and without them", all(x[1] == x[3] > 0 for x in same), same)
box.fill("")
page.wait_for_timeout(260)

first = page.input_value("[name=api_rate_limit_bytes_day]")
page.evaluate("document.getElementById('set-api_rate_limit_bytes_day').scrollIntoView()")
page.fill("#set-api_rate_limit_bytes_day", "5")
page.select_option("#set-api_rate_limit_bytes_day + select", "1048576")
page.select_option("#set-api_rate_limit_bytes_day + select", "1073741824")
check("another unit leaves the number and means what it says", page.input_value("#set-api_rate_limit_bytes_day") == "5" and page.input_value("[name=api_rate_limit_bytes_day]") == str(5 * 1024 ** 3), page.input_value("[name=api_rate_limit_bytes_day]"))
page.fill("#set-fed_export_max_bytes", "1.5")
check("… a fraction of a unit can be saved", page.evaluate("document.getElementById('set-fed_export_max_bytes').checkValidity()") and page.input_value("[name=fed_export_max_bytes]").isdigit(), page.input_value("[name=fed_export_max_bytes]"))
page.select_option("#set-fed_export_max_bytes + select", "1024")
check("… and what it was before stands beside it", re.search(r"Było [\d,.]+ (?:MiB|KiB|B)", page.locator("#set-fed_export_max_bytes").locator("xpath=ancestor::div[contains(@class,'settings-size')]/following-sibling::small[1]").inner_text()) is not None)

page.evaluate("document.getElementById('meta-order-mode').value = 'mix'; document.getElementById('meta-order-mode').dispatchEvent(new Event('change'))")
shares = lambda: page.evaluate("Object.fromEntries([...document.querySelectorAll('.meta-order-share')].map(f => [f.dataset.share, Number(f.value)]))")
SET = """(want) => { const all = [...document.querySelectorAll('.meta-order-share')]; all.forEach(f => { f.value = want.start[f.dataset.share] || 0; });
    const f = all.find(f => f.dataset.share === want.which); f.value = want.to; f.dispatchEvent(new Event('input', { bubbles: true })); f.dispatchEvent(new Event('change', { bubbles: true })); }"""
page.evaluate(SET, {"start": {"seeders": 100}, "which": "seeders", "to": 60})
one = shares()
check("the only share made smaller does not take the whitelist's first turn", one["whitelist"] == 0 and sum(one.values()) == 100 and one["seeders"] == 60, one)
page.evaluate(SET, {"start": {"seeders": 33, "newest": 33, "random": 34}, "which": "random", "to": 1})
two = shares()
check("… and rounding never leaves the sum off a hundred", sum(two.values()) == 100 and min(two.values()) >= 0 and two["random"] == 1 and two["whitelist"] == 0, two)

sent = []
page.on("request", lambda r: sent.append(r.url.split("endpoint=")[1]) if r.method == "POST" and "endpoint=admin/" in r.url else None)
page.evaluate("document.getElementById('shout-purge-days').scrollIntoView()")
page.fill("#shout-purge-days", "5")
page.press("#shout-purge-days", "Enter")
page.wait_for_timeout(500)
check("Enter in the shoutbox's cleaning does not save the whole page", "admin/save_settings" not in sent and page.locator(".modal.show").count() == 1, sent)
page.evaluate("document.querySelectorAll('.modal.show').forEach(m => bootstrap.Modal.getInstance(m).hide())")
page.wait_for_timeout(500)

tests = page.locator(".settings-test-btn[data-test]")
said = []
for i in range(tests.count()):
    button = tests.nth(i)
    if button.get_attribute("data-test") not in ("admin/ot_cluster_test", "admin/sysctl_test", "admin/dbmem_test"):
        continue
    button.evaluate("b => { b.scrollIntoView(); b.click(); }")
    page.wait_for_timeout(1500)
    text = button.evaluate("b => b.parentNode.querySelector('.settings-test-result').innerHTML")
    said.append((button.get_attribute("data-test"), len(text) > 40, "text-danger" in text))
check("each Test button shows its result, and a feature that is off is not a fault", len(said) == 3 and all(ok and not red for _, ok, red in said), said)

page.goto(site + "?action=settings")
page.wait_for_function("window.SettingsSave")
page.wait_for_timeout(500)
check("the page as it opened has nothing to save", page.evaluate("!document.querySelector('.settings-save-bar.is-on, #settings-dirty:not([hidden]):not(.d-hidden)')"))
check("no script broke on the way", page.errors == [], page.errors)
_lib.finish()
