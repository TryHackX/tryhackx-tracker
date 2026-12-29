"""Every setting is written down once (includes/settings_registry.php): it has a field, words for the search and a default that fits; a value that does not fit is brought into its range or refused with the field's name; and the page opens with the everyday ones.
python tests/run.py settings_register"""
import json
import re

import _lib
from _lib import check, php, rows, settings, value

_lib.guard()
_lib.keep_settings()
site = _lib.site()
owner = _lib.Browser(site).sign_in()
REG = json.loads(php("require_once 'includes/index.php'; foreach (glob('includes/*.php') as $f) if (!preg_match('/install|cli/', $f)) require_once $f;"
                     "$out = []; foreach (settingsRegistry() as $k => $r) { $out[$k] = ['type' => $r[0], 'fresh' => $r[1], 'more' => array_slice($r, 2)];"
                     " if (in_array($r[0], ['int', 'int?', 'num'], true)) $out[$k]['limits'] = settingLimits($k); } echo json_encode($out);"))
stored = lambda name: value("SELECT value FROM settings WHERE `key` = ?", name)
save = lambda body: owner.post("admin/save_settings", {**body, "confirm_password": _lib.ADMIN_PASS})
check("the register holds every setting", len(REG) > 550, len(REG))

settings(shout_enabled=1, comments_enabled=1, users_enabled=1)
page = owner.page("?action=settings&lang=en")[1]
fields = set(re.findall(r'\bname="(\w+)"', page)) | set(re.findall(r'data-setting="(\w+)"', page))
PRO = {"shout_emoji_fa_style", "shout_emoji_fa_scope"}
check("each has its field on the page", set(REG) - PRO <= fields, sorted(set(REG) - PRO - fields))
tags = {t["name"]: t for t in (dict(re.findall(r'([\w-]+)="([^"]*)"', tag)) for tag in re.findall(r"<input\b[^>]*>", page)) if "name" in t}
lets = {k: tuple(float(t[a]) for a in (("min", "max") if "max" in t else ("data-size-min", "data-size-max")) if a in t) for k, t in tags.items() if k in REG and "limits" in REG[k]}
apart = {k: (v, REG[k]["limits"]) for k, v in lets.items() if v != tuple(map(float, REG[k]["limits"]))}
check("a field of a number lets through what the save would keep", len(lets) > 200 and apart == {}, apart)
words = owner.call("admin/settings_catalog")[1]
check("… and words the search finds it by", set(REG) <= set(words["keywords"]), sorted(set(REG) - set(words["keywords"])))
kinds = {r["type"] for r in REG.values()}
check("no setting is of a kind the save does not know", kinds == {"text", "lines", "secret", "int", "int?", "num", "choice", "set", "switch", "zone", "json"}, kinds)
off = {}
for k, r in REG.items():
    v = r["fresh"]
    if v is None or (v == "" and r["type"] in ("int?", "text", "lines", "secret", "zone", "json", "set")):
        continue
    if r["type"] in ("int", "int?", "num") and not r["limits"][0] <= float(v) <= r["limits"][1] or r["type"] == "choice" and v not in r["more"][0] or r["type"] == "switch" and v not in ("0", "1") \
            or r["type"] == "set" and set(v.split(",")) - set(r["more"][0]) or r["type"] in ("text", "lines") and len(v) > r["more"][0]:
        off[k] = v
check("every default fits the setting's own range", off == {}, off)
fresh = json.loads(php("require_once 'includes/schema.php'; echo json_encode(settingsFresh());"))
check("a new site is given all of them but those the installer asks for", {k for k, r in REG.items() if r["fresh"] is None} == set(REG) - set(fresh), sorted(set(REG) - set(fresh)))

OWN = {"net_limit_ceiling", "net_auto_min", "net_auto_max"} | {k for k in REG if k.startswith("meta_order_mix_")}
numbers = {k: r for k, r in REG.items() if r["type"] in ("int", "int?", "num") and k not in OWN}
odd = {}
for given, want in ((lambda r: r["limits"][1] + 1, lambda r: r["limits"][1]), (lambda r: r["limits"][0] - 1, lambda r: r["limits"][0]), (lambda r: "many", lambda r: float(r["fresh"] or r["limits"][0]))):
    code, answer = save({k: str(given(r)) for k, r in numbers.items()})
    now = {r["key"]: r["value"] for r in rows("SELECT `key`, value FROM settings")}
    odd.update({k + " " + str(given(r)): (code, now.get(k), str(answer)[:120]) for k, r in numbers.items() if code != 200 or now.get(k) is None or abs(float(now[k]) - want(r)) > 1e-9})
check("a number too big, too small or no number is brought into the range of its field", odd == {}, dict(list(odd.items())[:12]))
odd = {}
for k, r in REG.items():
    if r["type"] == "choice" and k != "tracker_mode":
        code, answer = save({k: "none of them"})
        if code != 400 or answer.get("field") != k:
            odd[k] = (code, str(answer)[:120])
    elif r["type"] in ("text", "secret") and k not in ("admin_login_path",):
        code, answer = save({k: "a" * (r["more"][0] + 1)})
        if code != 400 or answer.get("field") != k:
            odd[k] = (code, str(answer)[:120])
switches = [k for k, r in REG.items() if r["type"] == "switch" and k not in ("hsts_enabled", "hsts_preload", "recaptcha_enabled")]
save({k: "1" for k in switches})
save({k: "yes" for k in switches})
odd.update({k: stored(k) for k in switches if stored(k) != "0"})
check("a choice that is not on the list and a text that is too long are refused with the name of the field; a switch is on only for 1", odd == {}, dict(list(odd.items())[:12]))
empty = [k for k, r in REG.items() if r["type"] == "int?"]
save({k: "" for k in empty})
check("a number that may be left empty stays empty", len(empty) > 3 and [stored(k) for k in empty] == [""] * len(empty), {k: stored(k) for k in empty})
before = {r["key"]: r["value"] for r in rows("SELECT `key`, value FROM settings")}
code, answer = save({k: ["an array"] for k in REG})
check("a value that is not a text is left out", code == 400 and {r["key"]: r["value"] for r in rows("SELECT `key`, value FROM settings")} == before, (code, answer))

window = _lib.window(owner, everyday=True)
if window is None:
    print("  SKIP  no Chromium for Playwright here")
else:
    window.goto(site + "?action=settings&lang=en")
    window.wait_for_function("window.SettingsSave")
    seen = "[...document.querySelectorAll('#settings-form [data-setting]')].filter((x) => x.offsetParent).length"
    few = window.evaluate(seen)
    basic = json.loads(php("require_once 'includes/settings_registry.php'; echo json_encode(SETTINGS_BASIC);"))
    lost = window.evaluate("(ks) => ks.filter((k) => { const f = document.querySelector('[data-setting=\"' + k + '\"]') || document.querySelector('[name=\"' + k + '\"]').parentElement; return !f.closest('[data-basic]'); })", basic)
    check("the page opens with the settings of every day", 60 < few < 160 and lost == [], (few, lost))
    head = "document.querySelector('#section-limits .settings-rest')"
    hidden = window.evaluate("document.querySelectorAll('#section-limits [data-setting]').length")
    check("a section says how many more it has, and opens", window.evaluate(head + ".textContent") == "Show settings (%d)" % hidden and not window.is_visible("#set-rate_limit"), window.evaluate(head + ".textContent"))
    window.click("#section-limits .settings-rest")
    check("… and closes again", window.is_visible("#set-rate_limit") and window.evaluate(head + ".getAttribute('aria-expanded')") == "true" and (window.click("#section-limits .settings-rest") or not window.is_visible("#set-rate_limit")))
    window.click("#settings-search")
    window.fill("#settings-search", "lockout")
    window.wait_for_timeout(400)
    check("the search finds a setting that is not of every day", window.is_visible("#set-login_lockout_minutes"))
    window.fill("#settings-search", "")
    window.wait_for_timeout(400)
    check("… and leaves the page as it was", not window.is_visible("#set-login_lockout_minutes") and window.evaluate(seen) == few, window.evaluate(seen))
    window.evaluate("window.SettingsPage.reveal(document.getElementById('set-csp_extra_hosts'))")
    check("a field somebody is led to is shown with its section", window.is_visible("#set-csp_extra_hosts"))
    window.click("[data-mode=all]")
    every = window.evaluate(seen)
    window.reload()
    window.wait_for_function("window.SettingsSave")
    check("all of them can be shown, and the browser remembers it", every > 500 and window.evaluate(seen) == every and window.get_attribute("[data-mode=all]", "aria-pressed") == "true", (few, every))
    window.click("[data-mode=basic]")
    window.goto(site + "?action=settings&lang=en#set-login_lockout_minutes")
    window.wait_for_function("window.SettingsSave")
    window.wait_for_timeout(300)
    check("an address that names a field leads to it", window.is_visible("#set-login_lockout_minutes"))
    zones = window.evaluate("[...document.querySelectorAll('select[data-zones]')].map((s) => [s.id, s.options.length, s.value])")
    check("the lists of time zones are whole, and hold what is stored", len(zones) == 2 and all(n > 300 for _, n, _ in zones) and zones[1][2] == (stored("backup_schedule_tz") or "") or zones[0][2] == (stored("tracker_schedule_tz") or ""), zones)
    check("no script broke", window.errors == [], window.errors)
_lib.finish()
