"""Every time on the site is on the clock of whoever reads it.  python tests/run.py clocks
Every table gets rows, every time in them is one of two known moments, both at 37 minutes past, and then nothing the site shows may
say the hour of the server's clock. Run it with PHP in other zones too: PHP_INI_SCAN_DIR naming a folder with date.timezone."""
import json
import re

import _lib
from _lib import change, check, mails, php, rows, settings, value

PAST, AHEAD = "2026-07-15 23:37:00", "2031-07-15 23:37:00"
READER, SITE = "America/Denver", "Asia/Tokyo"
BASE = _lib.site()
settings(users_enabled=1, site_timezone=SITE, pm_enabled=1, friends_enabled=1, directory_enabled=1, comments_enabled=1, profiles_enabled=1, index_enabled=1, index_search_enabled=1, lists_enabled=1,
         lists_public_enabled=1, shout_enabled=1, shout_placement="both", sounds_enabled=1, tags_enabled=1, rep_enabled=1, bulk_mail_enabled=1, users_2fa_enabled=1, wl_requests_enabled=1, audit_enabled=1, antispam_enabled=0,
         wl_content_review=1, rate_limit_user_login=0, rate_limit_hash_check=0, users_require_email_verify=0, tracker_mode="whitelist", whitelist_public_enabled=1, site_url=BASE.rstrip("/"))
solved = _lib.solve_captcha()
_lib.account("cl_key")

filled = json.loads(php("""
    $db->exec('SET FOREIGN_KEY_CHECKS = 0, sql_mode = ""');
    $skip = ['settings', 'user_groups', 'page_content', 'rate_limits'];
    $all = $db->query("SELECT TABLE_NAME t, COLUMN_NAME c, DATA_TYPE d, COLUMN_TYPE ct, EXTRA e, CHARACTER_MAXIMUM_LENGTH len, IS_NULLABLE n FROM information_schema.COLUMNS
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE')
                        ORDER BY TABLE_NAME, ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
    $tables = $out = [];
    foreach ($all as $c) if (!in_array($c['t'], $skip, true)) $tables[$c['t']][] = $c;
    foreach ($tables as $table => $columns) foreach ([1, 2] as $k) {
        $set = [];
        foreach ($columns as $c) {
            if (str_contains($c['e'], 'GENERATED')) continue;
            $name = $c['c'];
            $isTime = $c['d'] === 'datetime';
            $v = match (true) {
                $isTime => preg_match('/until|expires|again|next/', $name) ? $data['ahead'] : (preg_match('/^(deleted|removal|removed|lifted|revoked|logout|left|archived)_at$/', $name) && $k === 1 ? null : $data['past']),
                $c['d'] === 'date' => substr($data['past'], 0, 10),
                $c['d'] === 'enum' => (function () use ($c, $k) { preg_match_all("/'([^']*)'/", $c['ct'], $m); return $m[1][($k - 1) % count($m[1])]; })(),
                (bool)preg_match('/info_?hash/i', $name) => str_repeat('c1', 19) . '0' . $k,
                $name === 'id' || str_ends_with($name, '_id') || in_array($name, ['u_low', 'user', 'submitter', 'tag'], true) => 900 + $k,
                $name === 'u_high' => 910 + $k,
                (bool)preg_match('/int|decimal|float|double/', $c['d']) => in_array($name, ['banned', 'deleted', 'hidden', 'pending'], true) ? 0 : 1,
                str_contains($name, 'email') => "x$k@example.org",
                $name === 'ip' => "10.9.8.$k",
                in_array($name, ['detail', 'scopes', 'allowed_ips', 'permissions', 'facts', 'data'], true) => '[]',
                $c['d'] === 'binary' || $c['d'] === 'varbinary' => str_repeat(chr(64 + $k), (int)$c['len']),
                default => substr("x$k", 0, max(1, (int)$c['len'])),
            };
            if ($v === null && $c['n'] !== 'YES') $v = $data['past'];
            $set[$name] = $v;
        }
        try {
            $db->prepare('INSERT IGNORE INTO `' . $table . '` (`' . implode('`, `', array_keys($set)) . '`) VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')')->execute(array_values($set));
            $out[$table] = true;
        } catch (Throwable $e) { $out[$table] = substr($e->getMessage(), 0, 160); }
    }
    foreach ($all as $c) if ($c['d'] === 'datetime' && !in_array($c['t'], $skip, true) && !str_contains($c['e'], 'GENERATED')) {
        $db->prepare("UPDATE IGNORE `{$c['t']}` SET `{$c['c']}` = ? WHERE `{$c['c']}` IS NOT NULL" . ($c['t'] === 'user_tokens' ? ' AND user_id > 900' : ''))
           ->execute([preg_match('/until|expires|again|next/', $c['c']) ? $data['ahead'] : $data['past']]);
    }
    echo json_encode($out);""", {"past": PAST, "ahead": AHEAD}))
change("UPDATE users SET username = 'cl_me', pass_hash = (SELECT p FROM (SELECT pass_hash AS p FROM users WHERE username = 'cl_key') k), status = 'active', banned_until = NULL, pm_muted_until = NULL,"
       " email_verified = 1, pending_email = NULL, language = NULL, timezone = ?, sessions_valid_from = 0, pass_set = 1 WHERE id = 901", READER)
change("DELETE FROM user_group_members WHERE user_id = 901")
change("INSERT INTO user_group_members (user_id, group_id, granted_at, expires_at) SELECT 901, id, ?, IF(slug = 'admin', ?, NULL) FROM user_groups WHERE slug IN ('admin', 'member')", PAST, AHEAD)
change("DELETE FROM user_twofa WHERE user_id = 901")
change("UPDATE users SET username = 'cl_other', status = 'active', banned_until = NULL WHERE id = 902")
change("UPDATE hash_votes SET voter_type = 'user', voter_key = '901', scale = 'thumbs' WHERE id = 901")
change("UPDATE user_friends SET friend_id = 902, status = 'accepted' WHERE user_id = 901")
change("DELETE FROM user_blocks")
change("DELETE FROM unsubscribed_emails")
change("DELETE FROM email_preferences")
change("UPDATE shouts SET is_system = 0 WHERE id = 901")
change("UPDATE message_threads SET u_high = 902, u_low_hidden = 0, u_high_hidden = 0, u_low_cleared_id = 0, u_high_cleared_id = 0, u_low_trash_upto = 0, u_high_trash_upto = 0 WHERE id = 901")
change("UPDATE user_groups SET permissions = JSON_SET(permissions, '$.\"index.view\"', TRUE, '$.\"index.browse\"', TRUE, '$.\"index.search\"', TRUE, '$.\"shout.view\"', TRUE) WHERE slug = 'guest'")
left = {t: why for t, why in filled.items() if why is not True}
check("every table has rows to show", left == {} and len(filled) > 60, left)
clock = json.loads(php("foreach ($data['at'] as $at) foreach ($data['zones'] as $z) $o[$z][] = userDisplayTime(dbInstant($at), new DateTimeZone($z), 'Y-m-d H:i'); echo json_encode($o);", {"at": [PAST, AHEAD], "zones": [READER, SITE]}))
RAW = {PAST[:16], AHEAD[:16], PAST[11:16]}
MINE, ITS = clock[READER], clock[SITE]
check("the three clocks differ", not RAW & {*MINE, *ITS, *(m[11:] for m in MINE + ITS)}, (MINE, ITS))

owner = _lib.Browser(BASE).sign_in()
routes = [e for e in _lib.endpoints() if e.startswith("admin/")]
asked = "&id=901&hash=" + "c1" * 19 + "01&user=901&user_id=901&status=all&view=all&state=all&kind=comment&op=list&page=1&info_hash=" + "c1" * 19 + "01"
texts, heard = {}, 0


def walk(node, path):
    global heard
    if isinstance(node, dict):
        for k, v in node.items():
            walk(v, path + "." + k)
    elif isinstance(node, list):
        for v in node:
            walk(v, path + "[]")
    elif isinstance(node, str) and re.fullmatch(r"\d{4}-\d\d-\d\d[ T]\d\d:\d\d(:\d\d)?", node):
        texts[path] = node
    elif isinstance(node, int) and node % 3600 == 37 * 60:
        heard += 1


for route in routes:
    if route in ("admin/logout", "admin/login", "admin/login_2fa"):
        continue
    for more in (asked, *([asked.replace("kind=comment", "kind=" + kind) for kind in ("description", "shout", "image", "torrent")] if route == "admin/content_reports" else [])):
        code, answer = owner.call(route + more)
        if code == 200:
            walk(answer, route)
check("no answer of the panel's API carries a time as a text", texts == {} and heard > 60, (heard, texts))

moment = lambda text, zone: int(php("echo (new DateTimeImmutable($data[0], new DateTimeZone($data[1])))->getTimestamp();", [text, zone]))
for season, day, name, there in (("summer", "2031-07-20", "MDT", "2031-07-21 11:00 JST"), ("winter", "2031-01-20", "MST", "2031-01-21 12:00 JST")):
    until = moment(day + " 20:00", READER)
    code, answer = owner.post("admin/user_grant", {"id": 901, "group": "verified", "duration": "custom", "to": until, "email": 1})
    letter = mails("x1@example.org")[-1]["text"] if mails("x1@example.org") else ""
    note = value("SELECT body FROM user_notifications WHERE user_id = 901 ORDER BY id DESC LIMIT 1")
    log = owner.post("admin/audit_log", {"op": "list"})[1]["rows"][0]["summary"]
    check("“until 20:00” in %s ends at 20:00, and everybody is told so on their clock" % season, answer.get("expires_at") == until and "%s 20:00 %s" % (day, name) in letter
          and day + " 20:00." in note and there in log, (answer, letter[:200], note, log))
warnings = lambda day: owner.call("admin/fetch_moderation&tab=warnings&from=%d&to=%d" % (moment(day + " 00:00:00", READER), moment(day + " 23:59:59", READER)))[1].get("total")
check("a day in a filter is a day of the reader's", (warnings(MINE[0][:10]), warnings("2026-07-14")) == (2, 0), (warnings(MINE[0][:10]), warnings("2026-07-14")))
stranger = _lib.Browser(BASE)
stranger.page("?action=status")
code, answer = stranger.post("check_status", {"search_query": "901", "email": "x1@example.org", **solved})
table = php("echo strip_tags(implode(' ', reportMailTable($db->query('SELECT * FROM reports WHERE id = 901')->fetch(PDO::FETCH_ASSOC), 'pending', 'en', $cfg)));")
check("whoever sent a report reads the same hour on the status page and in the mail, with the name of the clock", answer.get("timestamp") == ITS[0] + " JST" and ITS[0] + " JST" in table, (code, answer, table))
code, answer = _lib.Browser(BASE).member("cl_me").call("hash_check&hash=" + "c1" * 19 + "01")
check("the check of a hash says when on the reader's clock", (answer.get("seen") or {}).get("last_time") == MINE[0], answer)

fresh = "d7" * 20
change("INSERT INTO index_hashes (info_hash, name, meta_status, first_seen, last_seen) VALUES (?, 'Fresh one', 'done', NOW(), NOW())", fresh)
change("UPDATE user_groups SET permissions = JSON_SET(permissions, '$.\"whitelist.request\"', TRUE, '$.\"tags.add\"', TRUE, '$.\"tags.create\"', TRUE) WHERE slug = 'member'")
wants = _lib.Browser(BASE).member("cl_key")
said_yes = [wants.post("wl_request", {"hash": fresh, "note": "please"})[1].get("success"), wants.post("tag_add", {"hash": fresh, "name": "Clockwork"})[1].get("success")]
late = value("SELECT MAX(ABS(s)) FROM (SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) s FROM wl_requests WHERE info_hash = ? UNION ALL SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) FROM hash_tags WHERE info_hash = ?) q", fresh, fresh)
check("requests and tags are written on the clock of everything else", said_yes == [True, True] and late is not None and int(late) < 600, (said_yes, late))

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    print("SKIP the pages: no Playwright here")
    _lib.finish()

SEEN = """() => { const out = [document.body.innerText];
    document.querySelectorAll('[title], [aria-label], [data-tip], input, option').forEach(n => out.push(n.title || '', n.getAttribute('aria-label') || '', n.getAttribute('data-tip') || '', n.type === 'password' ? '' : n.value || ''));
    return out.join('\\n'); }"""
said = {}


def look(page, where, wanted=()):
    page.wait_for_load_state("networkidle")
    text = page.evaluate(SEEN)
    wrong = sorted({line.strip()[:160] for line in text.split("\n") if any(re.search(r"(?<![\d:])" + r + r"(?!\d)", line) for r in RAW)})
    if wrong:
        said[where] = wrong
    lost = [w for w in wanted if w not in text]
    if lost:
        said[where + " lacks"] = lost


with sync_playwright() as play:
    chrome = play.chromium.launch()

    def window(browser, zone):
        seen = chrome.new_context(viewport={"width": 1500, "height": 1000}, reduced_motion="reduce", timezone_id=zone, bypass_csp=True)
        seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in browser.cookies()])
        page = seen.new_page()
        page.set_default_timeout(15000)
        return page

    panel = window(owner, READER)
    shown = {"admin": MINE[:1], "settings": [], "admin-whitelist": MINE[:1], "admin-index": MINE[:1], "admin-users": MINE[:1], "admin-moderation": MINE[:1], "admin-images": MINE[:1], "admin-backups": [],
             "admin-traffic": [], "admin-audit": MINE[:1], "admin-tags": MINE[:1]}
    for name, wanted in shown.items():
        panel.goto(BASE + "?action=" + name)
        look(panel, name, wanted)
        for tab in range(panel.locator(".source-tab, .admin-tabs button, [data-view]").count()):
            one = panel.locator(".source-tab, .admin-tabs button, [data-view]").nth(tab)
            if one.is_visible():
                one.click()
                look(panel, "%s / %s" % (name, one.inner_text().strip().split("\n")[0]))
    check("a date typed in the panel is one of this browser's clock", panel.evaluate("[AdminCommon.momentOf('2031-07-20T20:00'), AdminCommon.momentOf('2031-01-20'), AdminCommon.momentOf('2031-01-20', true), AdminCommon.momentOf('2031-02-31')]")
          == [moment("2031-07-20 20:00", READER), moment("2031-01-20 00:00", READER), moment("2031-01-20 23:59:59", READER), ""])
    panel.goto(BASE + "?action=admin-moderation")
    panel.click(".source-tab[data-view=warnings]")
    with panel.expect_request(lambda q: "tab=warnings" in q.url and "from=" in q.url) as sent:
        panel.fill("#mod-f-from", "2026-07-15")
    check("… and so is a day in a filter", "from=%d" % moment("2026-07-15 00:00", READER) in sent.value.url, sent.value.url)
    me = window(_lib.Browser(BASE).member("cl_me"), "Europe/London")
    change("UPDATE users SET last_login_at = ? WHERE id = 901", PAST)
    me.goto(BASE + "?action=account")
    look(me, "account", MINE)
    tabs = {"notifications": MINE[:1], "votes": MINE[:1], "descriptions": MINE[:1], "lists": [], "messages": MINE[:1], "people": MINE[:1]}
    for tab in me.evaluate("[...document.querySelectorAll('#acc-tabs .rt-tab')].map(b => b.dataset.pane)"):
        me.click("#acc-tabs [data-pane=%s]" % tab)
        try:
            me.wait_for_function("([pane, words]) => words.every(w => document.getElementById('acc-pane-' + pane).innerText.includes(w))", arg=[tab, tabs.get(tab, [])], timeout=8000)
        except Exception:
            pass
        look(me, "account / " + tab, tabs.get(tab, []))
    for address, wanted in (("?action=search", MINE[:1]), ("?action=search&hash=" + "c1" * 19 + "01", []), ("?action=u&name=cl_me", [MINE[0][:10]]), ("?action=u&name=x2", []), ("?action=members", []), ("?action=shoutbox", [MINE[0][11:]]), ("?action=whitelist", []), ("", [])):
        me.goto(BASE + address)
        look(me, address or "home", wanted)
    me.goto(BASE + "?action=account")
    try:
        with me.expect_navigation(timeout=8000):
            me.select_option("#acc-timezone", SITE)
    except Exception:
        pass
    check("another zone chosen, the page tells its times in it", ITS[0] in me.inner_text("#acc-card-profile"), me.inner_text("#acc-card-profile"))
    guest = window(_lib.Browser(BASE), "Europe/London")
    guest.goto(BASE + "?action=search")
    look(guest, "a guest's search", ITS[:1])
    guest.goto(BASE + "?action=shoutbox")
    look(guest, "a guest's shoutbox", [ITS[0][11:]])
    chrome.close()
check("no page tells the server's hour", said == {}, json.dumps(said, ensure_ascii=False)[:6000])
_lib.finish()
