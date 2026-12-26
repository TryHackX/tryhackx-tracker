"""The panel without a mouse: the focus stays where the work is, every window and field has a name, a question is asked where its button stood.
python tests/run.py keyboard      Needs Playwright with its Chromium; without them only the installer is looked at."""
import re

import _lib
from _lib import account, change, check, settings, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled="1", users_require_email_verify="0", pm_enabled="1", comments_enabled="1", tags_enabled="1", whitelist_enabled="1", index_enabled="1", net_monitor_enabled="1", net_limit_enabled="1", iplists_enabled="1",
         stats_timeline_enabled="1", backup_enabled="1", wl_allow_description="1", default_language="en", items_per_page="15", torrent_reports_enabled="1", shout_enabled="1", sounds_enabled="1", net_limit_cmd="", password_rules="",
         net_limit_pps="30000", net_limit_max="0")
site = _lib.site()

source = open(_lib.ROOT + "/install.php", encoding="utf-8").read()
fors, ids = re.findall(r'<label for="([\w-]+)"', source), set(re.findall(r'\bid="([\w-]+)"', source))
check("every caption of the installer leads to its field", "<label>" not in source and len(fors) == 19 and set(fors) <= ids, set(fors) - ids)

ann = account("kb_ann")
for n in range(36):
    change("INSERT INTO users (username, email, pass_hash, status, created_at) VALUES (?, ?, 'x', 'active', NOW() - INTERVAL ? DAY)", "kb_%02d" % n, "kb%02d@example.org" % n, 40 + n)
for n in range(4):
    h = "%040x" % (0xcc0 + n)
    change("INSERT INTO reports (id, name, representative, company, email, objectTitle, link, infoHash, ip) VALUES (?, 'A', 'Studio', 'Firm', 'a@example.org', 'T', '', ?, '203.0.113.9')", 80 + n, h)
    change("INSERT INTO whitelist (info_hash, name, source, content_status, description, submitter_id, content_user_id) VALUES (?, ?, 'admin', 'approved', 'text', ?, ?)", h, "Row %d" % n, ann, ann)
    change("INSERT INTO whitelist (info_hash, name, source, content_status, description, submitter_id, content_user_id) VALUES (?, ?, 'web', 'pending', 'Two sentences to read. This is the second.', ?, ?)", "%040x" % (0xdd0 + n), "Waiting %d" % n, ann, ann)
rep = account("kb_rep")
for n in range(2):
    change("INSERT INTO content_reports (kind, target_id, info_hash, author_id, reporter_id, reason, snapshot, status) VALUES ('description', 0, ?, ?, ?, 'why', 'text', 'open')", "%040x" % (0xcc0 + n), ann, rep)

owner = _lib.Browser(site).sign_in()
page = _lib.window(owner)
if page is None:
    _lib.skip("the panel by keyboard", "Playwright is not installed")
    _lib.finish()
key = page.keyboard.press
WHERE = """(() => { const a = document.activeElement, row = a.closest && a.closest('[data-id], [data-key]');
    return a === document.body ? 'body' : [a.id || a.tagName.toLowerCase(), (a.getAttribute('aria-label') || a.title || a.textContent || '').trim(), row ? row.dataset.id || row.dataset.key : ''].join('|'); })()"""
where = lambda: page.evaluate(WHERE)
count = lambda js: page.evaluate(js)


def go(action, ready=None):
    page.goto(site + "?action=" + action)
    if ready:
        page.wait_for_selector(ready)
    page.wait_for_load_state("networkidle")


NAMELESS = """() => {
    const text = (id) => (document.getElementById(id) || {}).textContent || '';
    const named = (e) => [...(e.labels || [])].some((l) => l.textContent.trim()) || (e.getAttribute('aria-label') || e.title || '').trim() || text((e.getAttribute('aria-labelledby') || '-').split(' ')[0]).trim();
    const out = [...document.querySelectorAll('input:not([type=hidden]):not([aria-hidden]), select, textarea')].filter((e) => !named(e)).map((e) => e.id || e.name || e.className);
    [...document.querySelectorAll('.modal')].forEach((m) => { if (!document.getElementById(m.getAttribute('aria-labelledby') || '-')) out.push('window ' + m.id); });
    [...document.querySelectorAll('label')].forEach((l) => { if (!l.control && l.htmlFor !== 'un-body') out.push('caption ' + l.textContent.trim().slice(0, 30)); });
    [...document.querySelectorAll('[aria-describedby]')].forEach((e) => e.getAttribute('aria-describedby').split(' ').forEach((id) => { if (!document.getElementById(id)) out.push('no ' + id); }));
    [...document.querySelectorAll('.source-tab')].forEach((b) => { if (b.tagName === 'BUTTON' && b.getAttribute('aria-selected') !== String(b.classList.contains('active'))) out.push('tab ' + b.textContent.trim()); });
    return out;
}"""
nameless = {}
for action in ("admin", "admin-whitelist", "admin-index", "admin-traffic", "admin-users", "admin-moderation", "admin-images", "admin-tags", "admin-backups", "admin-audit", "settings"):
    go(action)
    found = page.evaluate(NAMELESS)
    if found:
        nameless[action] = found
check("every field, window and tab of the panel has a name and says its state", nameless == {}, nameless)
check("the hints of Settings are read out with their fields", count("document.querySelectorAll('.settings-section [name][aria-describedby]').length") > 400, count("document.querySelectorAll('.settings-section [name][aria-describedby]').length"))
check("a place for a file is one stop for Tab", count("[...document.querySelectorAll('.ipl-drop')].map((d) => (d.tabIndex >= 0) + d.querySelectorAll('input, button, [tabindex]').length)") == [1] * 6)

page.evaluate("document.querySelector('.settings-group-btn[data-group=all]').click()")
page.wait_for_selector("#lang-enabled-pl, #lang-switcher-pl", state="attached")
page.evaluate("""() => { const b = document.querySelector('#lang-switcher-pl') || document.querySelector('#lang-enabled-pl'); b.scrollIntoView(); b.focus(); }""")
row = where()
key("Space")
page.wait_for_timeout(700)
key("Space")
page.wait_for_timeout(700)
check("a switch can be pressed twice in a row, though its table is drawn anew each time", row != "body" and where() == row, (row, where()))

page.evaluate("document.querySelector('#hl-open').focus()")
key("Enter")
page.wait_for_selector("#homeLayoutModal.show .hl-row")
page.evaluate("document.querySelectorAll('#hl-list .hl-up:not([disabled])')[1].focus()")
row = where().split("|")[2]
moved = []
for _ in range(9):
    key("Enter")
    moved.append(where())
    if "down" in moved[-1]:
        break
check("a section pushed to the top by Enter alone leaves the keyboard on its way back down", all(m.split("|")[2] == row for m in moved) and "down" in moved[-1] and len(moved) > 1, moved)
page.evaluate("document.querySelector('#hl-vis-announce').focus()")
seen = []
for _ in range(2):
    key("Space")
    seen.append((where().split("|")[0], count("document.activeElement.checked")))
check("… and the switch of a section answers twice", seen == [("hl-vis-announce", False), ("hl-vis-announce", True)], seen)

go("admin-moderation#review", ".rq-toggle")
page.evaluate("document.querySelectorAll('.rq-toggle')[1].focus()")
row, seen = where().split("|")[2], []
for _ in range(2):
    key("Enter")
    page.wait_for_timeout(150)
    seen.append((where().split("|")[2], count("document.activeElement.getAttribute('aria-expanded')")))
check("Enter opens a description and Enter closes it", seen == [(row, "true"), (row, "false")], (row, seen))

go("admin-users", "#us-body tr[data-id]")
page.focus(".admin-pagination button:nth-of-type(3)")
key("Enter")
page.wait_for_function("() => document.querySelector('.pg-input').value === '2'")
second = where()
key("Enter")
page.wait_for_function("() => document.querySelector('.pg-input').value === '3'")
check("the next page twice with Enter alone, and the last one leaves the way back", "Next" in second and "Prev" in where(), (second, where()))
go("admin-users", "#us-body tr[data-id]")
page.evaluate("document.querySelectorAll('#us-body tr[data-id]')[2].querySelectorAll('button')[1].focus()")
row = where()
key("Enter")
page.wait_for_selector("#usEditModal.show")
inside = count("document.querySelector('#usEditModal').contains(document.activeElement)")
key("Escape")
page.wait_for_selector("#usEditModal", state="hidden")
check("a closed window gives the focus back to the button it was opened with", inside and where() == row and row.split("|")[2] != "", (row, where()))
key("Tab")
check("… and Tab goes on from there", where().split("|")[2] == row.split("|")[2] and where() != row, where())

page.focus("#us-tabs .source-tab.active")
key("ArrowRight")
tab = where()
key("End")
last = where()
key("Home")
check("a row of tabs is walked with the arrows", "Groups" in tab and "Write" in last and "Users" in where() and count("document.querySelectorAll('#us-tabs [tabindex=\"0\"]').length") == 1, (tab, last, where()))

page.focus("#us-add-btn")
key("Enter")
page.wait_for_selector("#userAddModal.show")
page.wait_for_function("() => document.activeElement.id === 'ua-username'")
page.keyboard.type("kb_new")
key("Enter")
page.wait_for_timeout(300)
early = value("SELECT COUNT(*) FROM users WHERE username = 'kb_new'")
page.fill("#ua-email", "kbnew@example.org")
page.fill("#ua-password", "Rzeka-Most-58!")
page.select_option("#ua-verify", "auto")
page.focus("#ua-email")
key("Enter")
page.wait_for_selector("#ua-done:not([hidden])")
check("Enter in a field of a window sends it, once it is right", early == 0 and value("SELECT COUNT(*) FROM users WHERE username = 'kb_new'") == 1)

go("admin-whitelist", "#wl-body tr[data-id]")
page.evaluate("document.querySelector('#wl-body tr[data-id] button').focus()")
row = where()
key("Enter")
page.wait_for_selector("#wlDetailsModal.show .text-danger, #wlDetailsModal.show .btn-outline-danger")
page.evaluate("[...document.querySelectorAll('#wlDetailsModal .btn-outline-danger')].pop().focus()")
asked = where()
key("Enter")
page.wait_for_selector("#commonConfirmModal.show")
named = count("document.getElementById(document.querySelector('#commonConfirmModal').getAttribute('aria-labelledby')).textContent.trim()")
key("Escape")
page.wait_for_selector("#commonConfirmModal", state="hidden")
back = where()
held = []
for _ in range(5):
    key("Shift+Tab")
    held.append(count("document.querySelector('#wlDetailsModal').contains(document.activeElement)"))
check("a question over a window has a name and gives the window its focus back, which stays inside", bool(named) and back == asked and all(held), (named, asked, back, held))
key("Escape")
page.wait_for_selector("#wlDetailsModal", state="hidden")
check("… and the window under it gives it back to its row", where() == row, (row, where()))

page.evaluate("document.querySelectorAll('#wl-body tr[data-id]')[1].querySelectorAll('button')[2].focus()")
row = where()
change("INSERT INTO whitelist (info_hash, name, source, created_at) VALUES (?, 'Newest', 'admin', NOW() + INTERVAL 1 MINUTE)", "%040x" % 0xccf)
page.evaluate("document.querySelector('#wl-filter-source').dispatchEvent(new Event('change', { bubbles: true }))")
page.wait_for_function("() => document.querySelector('#wl-body').textContent.includes('Newest')")
page.wait_for_timeout(100)
check("a row that moved keeps the focus on the same button", where() == row and row != "body", (row, where()))

go("admin")
page.click("[data-source='c_descriptions'], [data-crep-kind='description']")
page.wait_for_selector(".crep-card .crep-remove")
page.focus(".crep-card .crep-remove")
row = where()
key("Enter")
no, group = where(), count("(() => { const g = document.activeElement.closest('[role=group]'); return g && document.getElementById(g.getAttribute('aria-labelledby')).textContent; })()")
page.wait_for_timeout(300)
key("Escape")
check("a question in place starts on No, has its words for a name, and Esc is No", no.split("|")[1] == "No" and bool(group) and where() == row, (no, group, row, where()))
key("Enter")
key("Shift+Tab")
key("Enter")
page.wait_for_function("() => document.querySelectorAll('.crep-card').length === 1")
page.wait_for_timeout(200)
check("after Yes the focus is on the card that is left", where() != "body" and count("!!document.activeElement.closest('.crep-card')"), where())

page.click("[data-source='reports']")
page.wait_for_selector("#reports-body tr[data-id='83']")
page.focus("#reports-body tr[data-id='83'] [data-report-id]")
key("Enter")
page.wait_for_selector("#actionModal.show .report-pencil")
page.focus(".report-pencil")
pencil = where()
key("Enter")
key("Control+a")
key("Delete")
key("Enter")
page.wait_for_function("() => document.querySelector('#toast-container') && document.querySelector('#toast-container').textContent.includes('Company')")
check("the pencil empties a company by keyboard, and says so in words", value("SELECT company FROM reports WHERE id = 83") == "" and where() == pencil and "Change" in pencil and count("document.querySelector('#reports-body tr[data-id=\"83\"] [data-edit-field=company]').textContent") == "", (pencil, where()))
key("Enter")
page.keyboard.type("Other")
key("Escape")
check("… and Esc leaves the name and the window as they were", value("SELECT company FROM reports WHERE id = 83") == "" and count("document.querySelector('#actionModal').classList.contains('show')"))

page.focus("#modal-delete-perm")
key("Enter")
page.wait_for_selector("#deletePermModal.show")
page.wait_for_timeout(50)
check("a window that wants the password can be typed in at once", where().startswith("del-password|"), where())

go("admin-traffic", "#net-pps-range")
page.evaluate("if (!document.querySelector('#net-pps-range').offsetParent) document.querySelector('#btn-net-toggle').click()")
page.fill("#net-pps-input", "30000")
page.evaluate("document.querySelector('#net-pps-input').dispatchEvent(new Event('change'))")
page.focus("#net-pps-range")
steps = []
for name in ("ArrowRight", "ArrowLeft", "ArrowLeft", "PageUp"):
    key(name)
    steps.append(page.input_value("#net-pps-input"))
said = count("document.querySelector('#net-pps-range').getAttribute('aria-valuetext')")
check("one press of an arrow moves the limit by one round step, and it is said in packets", steps == ["31000", "30000", "29000", "32000"] and said == "32,000 packets per second", (steps, said))
page.focus("#net-pps-input")
page.keyboard.press("Control+a")
page.keyboard.type("45")
with page.expect_response(lambda r: "admin/net_status" in r.url, timeout=20000):
    pass
page.wait_for_timeout(200)
check("a number being typed stays as it is when the card asks again", page.input_value("#net-pps-input") == "45", page.input_value("#net-pps-input"))
page.focus("#net-pps-range")
for _ in range(6):
    key("Tab")
    if where().startswith("btn-net-suggest"):
        break
page.wait_for_timeout(100)
tip = count("(() => { const t = document.querySelector('.pub-tip'), a = document.activeElement; return [t && t.textContent, a.title]; })()")
check("what a button is for is shown to the keyboard too", bool(tip[0]) and tip[0] == tip[1], (tip, where()))
page.evaluate("(() => { const r = document.querySelector('#net-epps-range'); r.disabled = false; r.focus(); })()")
start = int(page.evaluate("document.querySelector('#net-epps-input').value || '50000'"))
key("ArrowRight")
check("the outbound budget is moved the same way", int(page.input_value("#net-epps-input")) == start + 1000, (start, page.input_value("#net-epps-input")))

page.goto(site)
page.wait_for_load_state("networkidle")
page.evaluate("document.body.insertAdjacentHTML('afterbegin', '<p id=\"kb-row\"><button id=\"kb-a\" data-tip=\"What the first one is for\">A</button> <button id=\"kb-b\">B</button></p>')")
def ask(answer, opts, by="mouse"):
    page.evaluate("""([a, o]) => { window.kbSaid = 0; const b = document.getElementById('kb-a');
        b.onclick = () => window.askInPlace(b, t.key('js.shout.delete_q'), async () => { window.kbSaid++; return a; }, Object.assign({ host: b.parentNode }, o)); }""", [answer, opts])
    if by == "mouse":
        page.click("#kb-a")
    else:
        page.focus("#kb-a")
        key("Enter")
state = lambda: page.evaluate("[!!document.querySelector('.shout-confirm'), document.getElementById('kb-a').hidden, document.getElementById('kb-row').className, window.kbSaid, document.activeElement.id]")
ask(False, {"life": 150})
begun = page.evaluate("[document.activeElement.className, document.querySelector('.shout-confirm').getAttribute('role'), document.getElementById('kb-row').className]")
page.wait_for_timeout(400)
check("an unanswered question goes away with its time and gives the focus back", begun == ["shout-no", "group", "shout-asking"] and state() == [False, False, "", 0, "kb-a"], (begun, state()))
ask(False, {"life": 150}, "keyboard")
page.wait_for_timeout(400)
waits = state()[0]
key("Escape")
check("… and waits longer for somebody at the keyboard", waits and state() == [False, False, "", 0, "kb-a"], (waits, state()))
ask(False, {})
page.mouse.click(5, 700)
check("a press elsewhere is a no", state()[:4] == [False, False, "", 0], state())
ask(False, {"stay": True})
page.mouse.click(5, 700)
stays = state()[0]
page.click(".shout-yes")
page.wait_for_timeout(100)
check("… unless the question waits for an answer; a yes that changed nothing brings the button back", stays and state() == [False, False, "", 1, "kb-a"], (stays, state()))
page.evaluate("document.activeElement.blur()")
spots = []
for style in ("position:fixed;top:300px;left:0", "position:fixed;top:300px;right:0", "position:fixed;top:0;left:500px"):
    page.evaluate("(s) => { const b = document.getElementById('kb-a'); b.style.cssText = s; b.dataset.tip = 'A long explanation of what this one button is for'; }", style)
    page.focus("#kb-b")
    key("Shift+Tab")
    page.wait_for_timeout(60)
    spots.append(page.evaluate("(() => { const t = document.querySelector('.pub-tip'); if (!t) return null; const r = t.getBoundingClientRect(), b = document.getElementById('kb-a').getBoundingClientRect(); return [r.left >= 0 && r.right <= innerWidth, r.top >= 0 && (r.bottom <= b.top || r.top >= b.bottom)]; })()"))
check("the tooltip stays in the window and off its button, wherever the button stands", spots == [[True, True]] * 3, spots)

member = _lib.Browser(site).member("kb_ann")
sent = [member.upload("images", _lib.png(40 * n + 7, 200))[0] for n in range(4)]
mine = _lib.window(member)
mine.goto(site + "?action=account#images")
mine.wait_for_selector(".ug-thumb")
AT = "(() => { const a = document.activeElement, l = a.closest('.ug-grid > li'); return l ? [[...l.parentNode.children].indexOf(l), l.querySelector('img').src, a.className.includes('ug-thumb')] : a.className; })()"
mine.evaluate("document.querySelectorAll('.ug-thumb')[2].focus()")
third = mine.evaluate(AT)
mine.keyboard.press("Enter")
mine.wait_for_selector(".shout-lb-frame")
mine.keyboard.press("Escape")
check("a closed preview gives the focus back to its picture", sent == [200] * 4 and mine.evaluate(AT) == third and third[2], (sent, third, mine.evaluate(AT)))
after = mine.evaluate("document.querySelectorAll('.ug-grid img')[2].src")
mine.evaluate("document.querySelectorAll('.ug-grid > li')[1].querySelector('.ug-del').focus()")
mine.keyboard.press("Enter")
mine.wait_for_selector(".shout-confirm")
mine.keyboard.press("Shift+Tab")
mine.keyboard.press("Enter")
mine.wait_for_function("() => document.querySelectorAll('.ug-grid > li').length === 3")
mine.wait_for_timeout(100)
check("a deleted picture leaves the keyboard on the one that took its place", mine.evaluate(AT)[:2] == [1, after], (after, mine.evaluate(AT)))
check("no script broke on the way", page.errors == [] and mine.errors == [], (page.errors, mine.errors))
_lib.finish()
