"""Every page can be read and walked with the keyboard: contrast, edges of tick boxes, the smallest letters, a ring at every stop.
python tests/run.py legibility      Needs Playwright with its Chromium; without them the file is skipped."""
import json
import pathlib
import time

import _lib
from _lib import account, change, check, settings

_lib.guard()
_lib.keep_settings()
settings(users_enabled="1", default_language="pl", tags_enabled="1", index_enabled="1", index_search_enabled="1", facts_source="desc_name", facts_chips_panel="1", items_per_page="10", shout_enabled="1", shout_emotes_enabled="1",
         shout_guest_view="1", comments_enabled="1", torrent_reports_enabled="1", tracker_mode="whitelist", profiles_enabled="1", tracker_stats_enabled="1", net_monitor_enabled="1", net_limit_enabled="1", ot_cluster_enabled="1", backup_enabled="1")
site = _lib.site()
JS = (pathlib.Path(__file__).resolve().parent / "legibility.js").read_text("utf-8")
for n in range(12):
    h = "%040x" % (0xcccc0000 + n * 7919)
    name = ("Sintel.2010.Open.Movie.Project.1080p.BluRay.x264-Blender.%02d", "Big Buck Bunny 2008 %02d", "debian-13.%02d-amd64-DVD-1.iso")[n % 3] % n
    change("INSERT INTO whitelist (info_hash, name, source, ip, scrape_seeders, scrape_leechers, scraped_at, total_size, files_count, meta_status) VALUES (?, ?, 'admin', '203.0.113.7', 12, 3, NOW(), 1234567890, 12, 'done')", h, name)
    change("INSERT INTO index_hashes (info_hash, name, last_seen, last_seeders, last_leechers, total_size, files_count, meta_status) VALUES (?, ?, NOW(), 1234, 56, 987654321, 3, 'done')", "%040x" % (0xdddd0000 + n), name)
    change("INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash, ip, checked, blocked) VALUES ('Anna Example', 'Example Rights', 'Example Studio', 'rights@example.org', ?, '', ?, '203.0.113.9', ?, ?)", name, h, int(n % 3 > 0), int(n % 3 > 1))
    change("INSERT IGNORE INTO tags (slug, name, status, origin, created_at) VALUES (?, ?, ?, 'member', NOW())", "lg-%d" % n, "example %d" % n, ("approved", "pending", "rejected")[n % 3])
for name in ("lg_ann", "lg_bob"):
    account(name)
change("UPDATE users SET email = CONCAT(username, '@example.org'), email_verified = 1 WHERE username LIKE 'lg\\_%'")
owner = _lib.Browser(site).sign_in()
first = _lib.window(owner)
if first is None:
    _lib.skip("what one sees", "Playwright is not installed")
    _lib.finish()
first.close()
COPY = pathlib.Path(_lib.ROOT) / "config" / "stats_cache.json"
KEPT = COPY.read_bytes() if COPY.exists() else None
COPY.write_text(json.dumps({"success": True, "torrents": 4321, "peers": 90, "seeds": 40, "leechers": 50, "completed": 1234567, "uptime": 90000, "uptime_string": "1 day", "tracker_id": 7, "version": "2.2.1", "fetched_at": int(time.time()),
    "connections": {"livesync": 0, "tcp": {"accept": 9, "announce": 8, "scrape": 1}, "udp": {"announce": 80, "connect": 90, "mismatch": 2, "scrape": 3}}, "renew_intervals": [{"interval": "%02dm" % (i * 5), "count": i * i * 7 if i % 5 else 0} for i in range(24)], "http_errors": [{"code": "400 Bad", "count": 3}, {"code": "500", "count": 1}]}), "utf-8")
LEAVE = _lib.php("echo explode('?action=', getUnsubscribeUrl('lg_ann@example.org', $cfg))[1];").strip()
PAGES = {
    "a guest": (_lib.Browser(site), ["home", "info", "tos", "whitelist", "report", "status", "transparency", "stats", "search", "tags", "register", "login", "reset", "shoutbox", "adminlogin", "no-such-page", LEAVE]),
    "a member": (_lib.Browser(site).member("lg_ann"), ["account", "account&tab=notifications", "account&tab=lists", "account&tab=messages", "account&tab=settings", "emotes", "shoutbox", "search", "tags", "u&name=lg_ann", "u&name=lg_bob"]),
    "the owner": (owner, ["admin", "admin-whitelist", "admin-index", "admin-traffic", "admin-users", "admin-moderation", "admin-images", "admin-tags", "admin-backups", "admin-audit", "settings"]),
}
faint, small, edges, rings, loose, twice, walked, errors = {}, {}, {}, {}, {}, set(), 0, []
for who, (browser, pages) in PAGES.items():
    for width in (1366, 390):
        seen = _lib.window(browser, width, 900)
        for a in pages:
            for _ in range(2):
                del seen.errors[:]
                seen.goto(site + "?action=" + a)
                seen.wait_for_timeout(700)
                seen.wait_for_function("!document.querySelector('.tbl-loading, .rq-loading')")
                if not seen.errors:
                    break
            errors += [(a, width, e) for e in seen.errors]
            seen.evaluate(JS)
            seen.keyboard.press("Tab")
            t, box, left, stop = seen.evaluate("[legible.texts(), legible.boxes(), legible.loose(), %s]" % ("legible.stops()" if width > 1000 else "{bad: {}, n: 1, hidden: []}"))
            for into, found in ((faint, t["bad"]), (small, t["small"]), (edges, box), (loose, left), (rings, stop["bad"])):
                for what, how in found.items():
                    into.setdefault(what, [a, width, how])
            twice.update(stop["hidden"])
            walked += stop["n"]
        seen.context.close()
show = lambda d: json.dumps(dict(list(d.items())[:12]), ensure_ascii=False)
check("every text stands out from its ground (4.5 to 1, large ones 3 to 1)", not faint, show(faint))
check("no letters are smaller than 11 pixels", not small, show(small))
check("a box one can tick has an edge one can see (3 to 1)", not edges, show(edges))
check("what is marked as hidden is not on the page", not loose, show(loose))
check("each of some thousand stops of the Tab key shows itself", walked > 900 and not rings, (walked, show(rings)))
check("a place for a file is one stop, not two", not twice, sorted(twice))

seen = _lib.window(_lib.Browser(site), 1366, 900)
seen.goto(site + "?action=stats&lang=pl")
got = seen.evaluate("[...document.querySelectorAll('.heat-block')].map(b => [b.getAttribute('role'), b.getAttribute('aria-label')])")
check("the map of renewals says its numbers to a screen reader", len(got) == 24 and all(r == "img" and "05" in l for r, l in got[1:2]) and all(l for r, l in got), got[:3])
heads = seen.evaluate("[...document.querySelectorAll('.metric-card h2')].map(h => h.textContent.trim())")
check("… and a card's heading is what the number is, not the number", heads and not any(h.replace(" ", "").replace("—", "").isdigit() or h == "" for h in heads), heads)
seen.context.close()

seen = _lib.window(owner, 390, 800)
seen.goto(site + "?action=admin&lang=pl")
got = seen.evaluate("""() => { const d = document.createElement('div'); d.className = 'alert alert-danger modal-alert-sm'; d.style.width = '340px'; d.textContent = 'x '.repeat(400); document.querySelector('.admin-container, .admin-wide, main, body').append(d); const r = [d.scrollHeight, d.clientHeight]; d.remove(); return r; }""")
check("a long message in a window is shown whole", got[0] <= got[1] + 1 and got[1] > 150, got)
seen.context.close()
COPY.unlink() if KEPT is None else COPY.write_bytes(KEPT)
check("no script broke on the way", errors == [], errors[:3])
_lib.finish()
