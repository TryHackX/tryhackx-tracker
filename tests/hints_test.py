"""The hints say what to enter and what it changes, shortly, and nothing that is not so any more.  python tests/run.py hints"""
import html
import json
import re

import _lib
from _lib import Browser, account, check, php, settings, value

_lib.guard()
_lib.keep_settings()
site = _lib.site()
words = {code: json.loads(php("echo json_encode(include 'lang/%s.php', JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);" % code)) for code in ("en", "pl")}
plain = lambda s: html.unescape(re.sub(r"<[^>]+>", "", s))
mine = {code: {k: plain(v) for k, v in all_of.items() if k.startswith("settings.")} for code, all_of in words.items()}
found = lambda rx, of=mine: {code + " " + k: v[:120] for code, d in of.items() for k, v in d.items() if re.search(rx, v)}

long = {code + " " + k: len(v) for code, d in mine.items() for k, v in d.items() if len(v) > 300}
check("no text of the Settings page is longer than 300 characters", long == {}, long)
total = {code: sum(len(v.split()) for v in d.values()) for code, d in mine.items()}
check("… and all of them together stay a page that can be read", max(total.values()) < 16000, total)
odd = found(r"\b1\.\d{2,3}\.\d+\b|\bas before\b|before this|until now|jak dotąd|[Dd]otychczas|jak wcześniej|[Pp]rzed 1\.|od wersji 1")
check("they say how it is and not how it was", odd == {}, odd)
odd = found(r"\w\(\)|\b[\w-]+\.php\b|filesort|ORDER BY|RLIMIT|fetchAll|json_encode")
check("… without the names of functions and files of the program", odd == {}, odd)
odd = found(r"guest level|guest's rights|acts? as (?:a )?guest|poziomie gościa|uprawnienia gościa|jak gość", {code: {k: plain(v) for k, v in d.items()} for code, d in words.items()})
check("nothing says that an account without a confirmed address is a guest", odd == {}, odd)

owner = Browser(site).sign_in()
settings(net_limit_pps="90000", users_enabled="1")
for code, burst in (("en", "With a limit of 90,000 set about 2,000"), ("pl", "Przy limicie 90 000 ustaw około 2000")):
    page = re.sub(r"(?s)<(script|style|textarea)\b.*?</\1>", "", owner.page("?action=settings&lang=" + code)[1])
    hints = [re.sub(r"\s+", " ", plain(m.group(2))).strip() for m in re.finditer(r'(?s)<(small|p|div|span)[^>]*class="[^"]*settings-hint[^"]*"[^>]*>(.*?)</\1>', page)]
    odd = [h[:120] for h in hints if re.search(r"\{=|\bsettings\.[a-z_]+|(?<![\w:]):[a-z]+\b(?!:)|</?(?:code|strong|em|a)\b", h)]
    check("%s: every hint on the page is whole, with its numbers and names" % code, len(hints) > 400 and odd == [], (len(hints), odd))
    check("%s: the burst advised beside the field is the one the Traffic page advises" % code, any(burst in h.replace("\xa0", " ") for h in hints), [h for h in hints if "90" in h][:3])

settings(tracker_mode="whitelist", users_registration_enabled="1", users_require_email_verify="1", index_enabled="1", users_search_enabled="1", index_search_include_whitelist="1", wl_allow_description="1",
         whitelist_public_enabled="1", whitelist_submit_mode="public", tracker_stats_enabled="1", recaptcha_enabled="1", recaptcha_site_key="test-site-key", recaptcha_secret="test-secret-key")
sees = ["index.view", "index.browse", "index.search", "whitelist.view", "whitelist.add"]
account("hi_member", sees)
account("hi_moderator", sees + ["panel.access", "panel.whitelist.content"])
member, moderator = Browser(site).member("hi_member"), Browser(site).member("hi_moderator")
state = '<select id="search-content"'
check("the list of a description's states is for those who decide about descriptions", state not in member.page("?action=search")[1] and state in moderator.page("?action=search")[1])
code, answer = member.call("index_search&search=anything&content=rejected")
check("… and an old address with it still works for everybody", code == 200 and "rows" in answer, (code, answer))
pages = lambda browser, name: {code: plain(browser.page("?action=%s&lang=%s" % (name, code))[1]).replace("\xa0", " ") for code in ("en", "pl")}
rule = pages(Browser(site), "whitelist")
check("a guest reads what is kept about a registration", "Your IP address is stored with every registration" in rule["en"] and "Twój adres IP jest zapisywany przy każdej rejestracji" in rule["pl"])
settings(whitelist_submit_mode="users")
rule = pages(member, "whitelist")
check("… and a member that the account's name is kept too", "Your IP address and account name are stored" in rule["en"] and "Twój adres IP i nazwa konta są zapisywane" in rule["pl"])
stats = pages(Browser(site), "stats")
check("the statistics claim nothing nobody measures", not re.search(r"Integrity|Secure", stats["en"]) and not re.search(r"Integralność|bezpieczna", stats["pl"]) and "Zgłoszone przez klientów od startu trackera" in stats["pl"])
check("a new account hears that it has the basic functions first", "until then the account has only the basic ones" in pages(Browser(site), "register")["en"])
check("a new site starts with numbers that fit", value("SELECT 1") == 1 and php("echo settingsFresh()['net_limit_burst'], ' ', settingsFresh()['index_files_admin_max'];") == "660 100000")
_lib.finish()
