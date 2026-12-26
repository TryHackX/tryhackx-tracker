"""A helper sees in the panel only what they may use: every button they can see is pressed, and none is refused for want of a right.
python tests/run.py panel_rights      Needs Playwright with its Chromium; without them the file is skipped."""
import json
import re

import _lib
from _lib import account, change, check, php, settings, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled="1", pm_enabled="1", comments_enabled="1", tags_enabled="1", whitelist_enabled="1", index_enabled="1", net_monitor_enabled="1", net_limit_enabled="1", stats_timeline_enabled="1",
         ot_cluster_enabled="1", sysctl_enabled="1", backup_enabled="1", wl_allow_description="1", wl_requests_enabled="1", default_language="en", items_per_page="10", torrent_reports_enabled="1", shout_enabled="1")
site = _lib.site()
presets = json.loads(php("echo json_encode(array_map(fn($p) => $p['perms'], userGroupPresets()));"))
owner = _lib.Browser(site).sign_in()

kinds = json.loads(php("require_once 'includes/reports.php'; echo json_encode(array_map(fn($k) => contentReportPerm($k, 'view'), array_keys(CONTENT_REPORT_KINDS)));"))
shut = []
for n, right in enumerate(kinds):
    account("pr_kind%d" % n, ["panel.access", right])
    code, text = _lib.Browser(site).member("pr_kind%d" % n).page("?action=admin")
    if 'id="crep-view"' not in text:
        shut.append(right)
check("one queue is enough to open the Reports page, whichever it is", shut == [] and len(kinds) > 4, shut)

member = account("pr_target")
for n in range(3):
    h = "%040x" % (0xdd0 + n)
    change("INSERT INTO reports (id, name, representative, company, email, objectTitle, link, infoHash, ip, checked) VALUES (?, 'A', 'B', 'C', 'a@example.org', 'T', '', ?, '203.0.113.9', ?)", 70 + n, h, int(n == 2))
    change("INSERT INTO whitelist (info_hash, name, source, content_status, description) VALUES (?, ?, 'admin', 'pending', 'text')", h, "Row %d" % n)
    change("INSERT INTO index_hashes (info_hash, name, last_seen, meta_status) VALUES (?, ?, NOW(), 'done')", "%040x" % (0xee0 + n), "Index %d" % n)
    change("INSERT INTO tags (slug, name, status, origin, created_at) VALUES (?, ?, 'pending', 'member', NOW())", "pr-%d" % n, "Tag %d" % n)
change("INSERT INTO banned_hashes (info_hash, name, reason, source) VALUES (?, 'Banned', 'x', 'admin')", "f" * 40)
change("INSERT INTO appeals (report_id, name, email, message, infoHash, ip, status) VALUES (70, 'A', 'a@example.org', 'why', ?, '203.0.113.9', 'pending')", "%040x" % 0xdd0)
change("INSERT INTO wl_requests (info_hash, name, user_id, created_at) VALUES (?, 'Asked', ?, NOW())", "%040x" % 0xaa0, member)
change("INSERT INTO content_reports (kind, target_id, info_hash, author_id, reporter_id, reason, snapshot, status) VALUES ('description', 0, ?, ?, ?, 'why', 'x', 'open')", "%040x" % 0xdd1, member, member)

page = _lib.window(owner)
if page is None:
    _lib.skip("pressing every button", "Playwright is not installed")
    _lib.finish()
page.close()

PRESS = """async () => {
    const wait = (ms) => new Promise((r) => setTimeout(r, ms));
    const kept = JSON.parse(sessionStorage.getItem('pr') || '{"done":[],"n":0,"bad":[]}');
    const keep = () => sessionStorage.setItem('pr', JSON.stringify(kept));
    let name = '', going = 0;
    const real = window.fetch;
    window.fetch = async (...a) => {
        const by = name;
        going++;
        try {
            const r = await real(...a);
            if (r.status === 403) {
                const said = await r.clone().json().catch(() => ({}));
                if (['owner_only', 'no_right', 'no_permission'].includes(said.code)) { kept.bad.push([by, String(a[0].url || a[0]).split('endpoint=')[1]]); keep(); }
            }
            return r;
        } finally { going--; }
    };
    const settle = async () => { await wait(12); for (let i = 0; going && i < 60; i++) await wait(15); await wait(5); };
    const seen = () => [...document.querySelectorAll('button, a.btn, a.source-tab, input[type=checkbox], input[type=submit]')].filter((e) => e.offsetParent && !e.disabled
        && !e.closest('.admin-header-actions, .admin-lang, .modal') && !/^(?:https?:|magnet:)|action=/.test(e.getAttribute('href') || ''));
    await settle();
    for (let turn = 0; turn < 4; turn++) {
        let more = false;
        for (const b of seen()) {
            const key = (b.id || b.dataset.view || b.dataset.source || b.title || b.textContent).trim().slice(0, 60);
            if (kept.done.includes(key) || key === 'btn-logout' || !b.isConnected || !b.offsetParent) continue;
            more = true;
            kept.done.push(key);
            kept.n++;
            keep();
            name = key;
            b.click();
            await settle();
            for (let n = 0; n < 3; n++) {
                const box = [...document.querySelectorAll('.modal.show')].pop();
                if (!box) break;
                box.querySelectorAll('input[type=password], input[type=text], textarea').forEach((f) => { if (!f.value) { f.value = 'x1'; f.dispatchEvent(new Event('input', { bubbles: true })); } });
                const go = [...box.querySelectorAll('.btn')].filter((x) => x.offsetParent && !x.disabled && !x.matches('[data-bs-dismiss], .btn-close, #commonConfirm-cancel, #commonPrompt-cancel'));
                if (!go.length) break;
                go[go.length - 1].click();
                await settle();
            }
            document.querySelectorAll('.modal.show').forEach((m) => { const x = window.bootstrap && bootstrap.Modal.getInstance(m); if (x) x.hide(); });
            await wait(10);
        }
        if (!more) break;
    }
    return true;
}"""


def press(who, address):
    """Every button that can be seen, one after another, and the main button of whatever window it opens: what was refused for want of a right."""
    seen = _lib.window(who)
    seen.on("dialog", lambda d: d.accept())
    for _ in range(12):
        seen.goto(site + address)
        try:
            if seen.evaluate(PRESS):
                break
        except Exception as e:
            if "context was destroyed" not in str(e) and "navigation" not in str(e):
                raise
            seen.wait_for_load_state()
    seen.goto(site + address)
    kept = json.loads(seen.evaluate("sessionStorage.getItem('pr')"))
    errors = list(seen.errors)
    seen.context.close()
    return [(address, *x) for x in kept["bad"]], kept["n"], errors


PAGES = {"admin": "panel.reports.view", "admin-whitelist": "panel.whitelist.view", "admin-index": "panel.whitelist.view", "admin-traffic": "panel.traffic.view", "admin-users": "panel.users.view",
         "admin-moderation": "panel.moderation.view", "admin-images": "panel.images.view", "admin-tags": "panel.tags.view", "admin-backups": "panel.backups.view", "admin-audit": "panel.audit.view"}
for role, rights in presets.items():
    if "panel.access" not in rights:
        continue
    account("pr_" + role, rights)
    who = _lib.Browser(site).member("pr_" + role)
    bad, count, broke = [], 0, []
    for action, right in PAGES.items():
        if right in rights or (action == "admin-moderation" and "panel.whitelist.content" in rights):
            refused, pressed, errors = press(who, "?action=" + action)
            bad, count, broke = bad + refused, count + pressed, broke + errors
    check("the ready-made role %s: no button they can see is refused (%d pressed)" % (role, count), bad == [] and count > 3, bad[:12])
    check("… and no script broke", broke == [], broke[:3])

looker = _lib.Browser(site).member("pr_auditor")
seen = _lib.window(looker)
seen.goto(site + "?action=admin-traffic")
seen.wait_for_timeout(1200)
left = [b for b in seen.evaluate("[...document.querySelectorAll('[data-no-right]')].filter(e => e.offsetParent).map(e => e.id)")]
check("the Traffic page says that one can only look, and has none of its controls", seen.locator(".admin-only-look").is_visible() and left == [] and not seen.locator("#btn-net-panic").is_visible()
      and not seen.locator("#btn-ot-restart").is_visible() and seen.locator("#net-card").is_visible(), left)
code, answer = looker.post("admin/tuner", {"op": "start", "password": "guess"})
check("the probe refuses them before it looks at the password", code == 403 and answer.get("code") == "owner_only" and "attempts_left" not in answer, (code, answer))
mine = _lib.window(owner)
mine.goto(site + "?action=admin-traffic")
mine.wait_for_timeout(900)
check("the owner has them all and no such sentence", mine.locator(".admin-only-look").count() == 0 and mine.locator("#btn-net-panic").is_visible() and mine.locator("[data-no-right]").count() == 0)

scripts = [re.findall(r"admin-wl-(\w+)\.js", who.page("?action=admin-whitelist")[1]) for who in (looker, owner)]
check("the script of the API keys and bans comes only to the owner", "list" in scripts[0] and "api" not in scripts[0] and "api" in scripts[1], scripts)

account("pr_guess", ["panel.access", "panel.users.view", "panel.users.edit", "panel.whitelist.view", "panel.whitelist.content"])
settings(admin_reauth_max_attempts="20", login_lockout_attempts="1000", rate_limit_user_login="1000")
tries = []
for round_ in range(2):
    guess = _lib.Browser(site).member("pr_guess")
    guess.page("?action=admin-users")
    for n in range(6):
        tries.append(guess.post("admin/wl_content", {"op": "bulk", "action": "clear", "items": [], "password": "guess%d" % n})[0])
check("ten wrong guesses an hour are all an account has, also when it signs in again", tries[:10] == [403] * 10 and tries[10:] == [429] * 2, tries)
_lib.finish()
