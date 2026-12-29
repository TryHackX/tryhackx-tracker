"""Pictures on their way: a cover as soon as a description is approved, one bad address that does not stop the rest, an animation that says why it stands still, more files than a minute takes.  python tests/run.py pictures_flow
The part in a browser needs Playwright (pip install playwright, playwright install chromium); without it that part is skipped."""
import base64
import http.server
import json
import re
import struct
import threading

import _lib
from _lib import change, check, finish, rows, settings, skip, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, profiles_enabled=1, images_gallery_enabled=1, wl_allow_description=1, wl_content_review=1, antispam_enabled=0, rate_limit_user_login=1000, images_per_day=0, images_per_day_mb=0, images_quota_mb=0,
         images_max_mb=8, images_max_edge=2048, desc_max_images=10, thumbs_enabled=1, facts_ticked_at=0, profile_bio_enabled=1, images_in_bio=5, default_language="en")
BASE = _lib.site()
settings(site_url=BASE)
RIGHTS = ["index.view", "index.browse", "index.search", "content.images", "content.submit", "content.view", "images.upload", "images.public", "profile.bio", "favourites.view_others"]
ann = _lib.account("pf_ann", RIGHTS)
as_ann, owner = _lib.Browser(BASE).member("pf_ann"), _lib.Browser(BASE).sign_in()
H = lambda n: "%040x" % (0xc0de0000 + n)
LOAD = ("foreach (['usermedia', 'images', 'imagerefs', 'imageplaces', 'content', 'people', 'reports', 'comments', 'richtext', 'facts', 'thumbs', 'tags'] as $f) if (is_file('includes/' . $f . '.php')) require_once 'includes/' . $f . '.php';"
        "$cfg = getSettings($db, true); $GLOBALS['cfg'] = $cfg;")


def gif(frames, w, h, loop=True):
    """An animation of plain frames, written without any compression."""
    out = b"GIF89a" + struct.pack("<HHBBB", w, h, 0xF6, 0, 0) + bytes(range(256)) + bytes(128)
    if loop:
        out += b"\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00\x00"
    for n in range(frames):
        dots = bytes([n % 120 + 1])
        codes, left = b"", w * h
        while left > 0:
            some = min(left, 120)
            codes += b"\x80" + dots * some
            left -= some
        codes += b"\x81"
        out += b"\x21\xf9\x04\x04\x0a\x00\x00\x00" + b"\x2c" + struct.pack("<HHHHB", 0, 0, w, h, 0) + b"\x07"
        out += b"".join(bytes([len(codes[i:i + 255])]) + codes[i:i + 255] for i in range(0, len(codes), 255)) + b"\x00"
    return out + b"\x3b"


change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seen) VALUES (?, 'With a poster', 'done', NOW(), NOW())", H(1))
code, answer = as_ann.upload("images", _lib.png(7, 300))
poster = answer["image"]
covers = lambda: value("SELECT COUNT(*) FROM hash_thumbs WHERE info_hash = ?", H(1))
tidy = lambda: _lib.php(LOAD + "thumbsTick($db, $cfg); factsTick($db);")
code, answer = as_ann.post("content_submit", {"hash": H(1), "description": "Look: [img]%s[/img]" % poster["url"], "description_format": "bbcode"})
before = covers()
code, answer = owner.post("admin/wl_content", {"op": "approve", "kind": "idx", "id": value("SELECT id FROM hash_content WHERE info_hash = ?", H(1))})
check("an approved description with a member's own poster has its cover at once", code == 200 and before == 0 and covers() == 1, (code, answer, before, covers()))
owner.post("admin/banned_add", {"input": H(1)})
tidy()
banned = covers()
owner.post("admin/whitelist_unban", {"hash": H(1)})
check("… and has it back when a ban is lifted", covers() == 1, (banned, covers()))
code, answer = as_ann.post("user_images", {"op": "delete", "id": poster["id"]})
tidy()
going = covers()
code, answer = as_ann.post("user_images", {"op": "cancel", "id": poster["id"]})
check("… and when the member leaves the picture after all", going == 0 and covers() == 1, (going, covers(), code, answer))
change("DELETE FROM hash_thumbs")
change("DELETE FROM settings WHERE `key` = 'schema_once_v119_covers_own'")
tidy()
quiet = covers()
_lib.php(LOAD + "trackerSchemaDataMigrations($db, $cfg);")
tidy()
check("the upgrade has the covers made that were missed before", quiet == 0 and covers() == 1, (quiet, covers()))

change("INSERT INTO api_clients (label, key_id, secret_hash, enabled, image_domains, image_consent) VALUES ('Partner', 'pfkey', ?, 1, 'copy.test', 1)", "f" * 64)
PNG = base64.b64encode(_lib.png(5, 120)).decode()
address = lambda n: "https://img.copy.test/%d.png" % n
change("INSERT INTO index_hashes (info_hash, name, meta_status, last_seen) VALUES (?, 'From the partner', 'done', NOW())", H(2))
change("INSERT INTO hash_content (info_hash, description, content_status, content_user_id) VALUES (?, ?, 'approved', ?)", H(2), " ".join("[img]%s[/img]" % address(n) for n in range(1, 6)), ann)
RUN = (LOAD + "$png = base64_decode($data['png']); $n = 0; $io = ['resolve' => fn($h) => ['93.184.216.34'], 'force_scan' => true, 'get' => function ($url) use ($png, &$n) {"
       " if (str_ends_with($url, '/1.png')) throw new RuntimeException('something nobody thought of');"
       " return ['ok' => true, 'bytes' => $png . str_repeat('x', ++$n), 'etag' => str_ends_with($url, '/2.png') ? \"\\\"a\\xFFb\\\"\" : '\"tag\"', 'last_modified' => 'Fri, 25 Dec 2026 10:00:00 GMT']; }];"
       "echo json_encode(imagesRemoteTick($db, $cfg, $io));")
told = json.loads(_lib.php(RUN, {"png": PNG}))
state = {r["url"][-5:-4]: (r["status"], int(r["tries"]), r["error"], r["etag"]) for r in rows("SELECT url, status, tries, error, etag FROM image_remote")}
check("an address that breaks something waits for its next turn, and the others are copied", state.get("1") == ("pending", 1, "internal", "") and [state[str(n)][0] for n in range(2, 6)] == ["done"] * 4, (told, state))
check("… one with a header no database takes among them, without that header", state["2"][3] == "" and state["3"][3] == '"tag"', state)
change("UPDATE image_remote SET check_after = NOW() - INTERVAL 1 MINUTE WHERE status = 'done'")
CHECKS = (LOAD + "$io = ['resolve' => fn($h) => ['93.184.216.34'], 'get' => function ($url) { if (str_ends_with($url, '/2.png')) throw new RuntimeException('again'); return ['ok' => true, 'not_modified' => true]; }];"
          "echo json_encode(imagesRemoteTick($db, $cfg, $io));")
told = json.loads(_lib.php(CHECKS))
due = value("SELECT COUNT(*) FROM image_remote WHERE status = 'done' AND check_after <= NOW()")
check("the same when copies are compared with what the partner has now", told["rechecked"] == 4 and due == 0, (told, due))


class Partner(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        body = b"\0\0\0\x20ftypavif" + b"\0" * 40 if "image/avif" in self.headers.get("Accept", "") else base64.b64decode(PNG)
        self.send_response(200)
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *_):
        pass


partner = http.server.HTTPServer(("127.0.0.1", 0), Partner)
threading.Thread(target=partner.serve_forever, daemon=True).start()
port = partner.server_address[1]
kind = _lib.php(LOAD + "$r = imagesRemoteGet('http://localhost:%d/a.png', 'localhost', %d, '127.0.0.1', 1000000); echo userMediaSniff((string)($r['bytes'] ?? '')), ' ', $r['error'] ?? '';" % (port, port))
partner.shutdown()
check("a partner whose server chooses the kind of picture is not asked for one the site cannot read", kind.strip() == "png", kind)

change("DELETE FROM image_remote")
for n, status, days in ((11, "failed", 3), (12, "pending", 3), (13, "failed", 0), (14, "ignored", 3), (1, "failed", 3)):
    change("INSERT INTO image_remote (url_sha, url, host, status, tries, error, created_at, next_at) VALUES (SHA2(?, 256), ?, 'img.copy.test', ?, 5, 'timeout', NOW() - INTERVAL ? DAY, NOW() + INTERVAL 1 DAY)", address(n), address(n), status, days)
_lib.php(LOAD + "imagesSweep($db, $cfg, true);")
left = {re.search(r"(\d+)\.png", r["url"]).group(1) for r in rows("SELECT url FROM image_remote WHERE url LIKE '%%/11.png' OR url LIKE '%%/12.png' OR url LIKE '%%/13.png' OR url LIKE '%%/14.png' OR url LIKE '%%/1.png'")}
check("an address no text has any more leaves the queue after a day; one that is used, a fresh one and one taken out by hand stay", left == {"13", "14", "1"}, left)
code, answer = owner.post("admin/image_action", {"op": "retry_all"})
again = value("SELECT COUNT(*) FROM image_remote WHERE status = 'failed'"), value("SELECT COUNT(*) FROM image_remote WHERE status = 'pending' AND tries = 0")
change("UPDATE image_remote SET status = 'failed' WHERE status = 'pending'")
code2, answer2 = owner.post("admin/image_action", {"op": "forget_all"})
check("all that failed go back at once, or are dropped at once", code == code2 == 200 and answer["n"] >= 2 and again[0] == 0 and again[1] >= 2 and value("SELECT COUNT(*) FROM image_remote WHERE status = 'failed'") == 0, (answer, again, answer2))

code, moving = as_ann.upload("images", gif(2, 60, 40, loop=False), "two.gif")
check("an animation of two pictures that does not repeat is still an animation", code == 200 and moving["image"]["animated"] is True and moving["note"] is None, (code, moving))
digits = lambda text: re.sub(r"\D", "", text or "")
code, wide = as_ann.upload("images", gif(3, 2100, 30), "wide.gif")
code2, long = as_ann.upload("images", gif(1001, 20, 20), "long.gif")
check("one that is too wide or too long is kept as its first picture, and says so and why", code == code2 == 200 and not wide["image"]["animated"] and "2048" in digits(wide["note"]) and not long["image"]["animated"] and "1000" in digits(long["note"]), (wide["note"], long["note"]))
code, plain = as_ann.upload("images", gif(1, 60, 40), "one.gif")
check("a still one says nothing", code == 200 and plain["note"] is None, plain)

change("UPDATE users SET pm_muted_until = NOW() + INTERVAL 2 DAY WHERE id = ?", ann)
code, answer = as_ann.upload("images", _lib.png(8, 60))
change("UPDATE users SET pm_muted_until = NULL WHERE id = ?", ann)
check("a silenced member reads that they are silenced, not that they have no right to pictures", code == 403 and answer["code"] == "muted" and "silenced" in answer["error"], (code, answer))
codes = [as_ann.upload("images", _lib.png(n % 200 + 20, 48), "n%d.png" % n) for n in range(32)]
last = codes[-1]
check("more than a minute takes: the answer says how long to wait", last[0] == 429 and last[1]["code"] == "rate_limited" and 1 <= last[1]["retry_after"] <= 60, last)
_lib.php("@unlink('config/rate_limits.json'); foreach (glob('config/rate_limits*') ?: [] as $f) if (is_file($f)) @unlink($f);")

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    skip("the editor in a browser", "no Playwright here")
    finish()
until = lambda page, test: any(test() or page.wait_for_timeout(50) for _ in range(240))
with sync_playwright() as play:
    try:
        browser = play.chromium.launch()
    except Exception:
        skip("the editor in a browser", "Chromium of Playwright's is not here")
        finish()

    def window(who, address):
        seen = browser.new_context(viewport={"width": 1300, "height": 900}, reduced_motion="reduce")
        seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in who.cookies()])
        p = seen.new_page()
        p.set_default_timeout(15000)
        p.errors = []
        p.on("pageerror", lambda e: p.errors.append(str(e)[:300]))
        p.goto(BASE + address)
        return p

    p = window(as_ann, "?action=u&name=pf_ann")
    p.click("#profile-bio-ph")
    box = p.locator("#profile-bio-input")
    until(p, lambda: box.is_visible())
    sent, answers = [], []

    def take(route):
        if route.request.method != "POST":
            return route.continue_()
        n = len(sent)
        sent.append(n)
        kind = answers[n] if n < len(answers) else "ok"
        if kind == "off":
            return route.abort()
        if kind == "ok":
            return route.fulfill(status=200, content_type="application/json", body=json.dumps({"success": True, "note": None, "image": {"id": 900 + n, "url": "%si/%d-60x40.webp" % (BASE, 900 + n), "bytes": 10}}))
        body = {"wait": {"error": "Too quickly.", "code": "rate_limited", "retry_after": 2}, "full": {"error": "That is all for today.", "code": "daily_mb"}, "bad": {"error": "Not a picture.", "code": "bad_type"}}[kind]
        return route.fulfill(status=429 if kind != "bad" else 400, content_type="application/json", body=json.dumps(body))

    p.route("**/api.php?endpoint=images*", take)
    small = lambda name, size=2000: {"name": name, "mimeType": "image/png", "buffer": _lib.png(3, 20) + b"\0" * size}
    chooser = p.locator("#profile-bio-tools input[type=file]")
    said = lambda: p.inner_text(".rt-images-mini-say")
    chooser.set_input_files([small("huge.png", 9 * 1048576), {"name": "paper.pdf", "mimeType": "application/pdf", "buffer": b"%PDF"}, small("good.png")])
    until(p, lambda: "900-60x40" in box.input_value())
    p.wait_for_timeout(200)
    check("three files: the good one is in the text, and of the other two it is said which and why, without sending them", len(sent) == 1 and box.input_value().count("[img]") == 1 and "huge.png" in said() and "paper.pdf" in said(), (sent, said()))
    box.fill("")
    sent.clear()
    answers[:] = ["off", "ok"]
    chooser.set_input_files([small("lost.png")])
    until(p, lambda: p.locator(".rt-images-mini-say button").count() == 1)
    lost = said()
    p.click(".rt-images-mini-say button")
    until(p, lambda: "[img]" in box.input_value())
    check("a connection that broke: the file is named, and one press sends it again", "lost.png" in lost and box.input_value().count("[img]") == 1 and p.locator(".rt-images-mini-say button").count() == 0, (lost, box.input_value()))
    box.fill("")
    p.evaluate("""() => { const d = new DataTransfer(); d.setData('text/plain', 'cell'); d.items.add(new File(['x'], 'cell.png', { type: 'image/png' }));
                          const e = new ClipboardEvent('paste', { clipboardData: d, bubbles: true, cancelable: true }); window.left = document.querySelector('#profile-bio-input').dispatchEvent(e); }""")
    before = len(sent)
    p.wait_for_timeout(300)
    check("words that come with a picture of them are pasted as words", p.evaluate("window.left") is True and len(sent) == before)
    check("no script of the profile broke", p.errors == [], p.errors)

    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seen) VALUES (?, 'To describe', 'done', NOW(), NOW())", H(3))
    p = window(as_ann, "?action=search")
    p.wait_for_function("!!window.TorrentInfo && !!window.ImagesEditor")
    p.evaluate("h => { TorrentInfo.open(h, 'To describe'); }", H(3))
    p.click(".info-desc-open")
    area = p.locator("#info-desc")
    sent.clear()
    answers[:] = ["ok"] * 5 + ["wait", "wait"] + ["ok"] * 40
    p.route("**/api.php?endpoint=images*", take)
    rows_of = lambda: p.locator("li.rt-images-up").count()
    files = p.locator("#info-desc-images-file")
    files.set_input_files([small("p%d.png" % n, 10) for n in range(12)])
    until(p, lambda: "takes a set number" in p.inner_text("#info-desc-images-ups"))
    waits = p.inner_text("#info-desc-images-ups")
    until(p, lambda: rows_of() == 0)
    text = area.input_value()
    check("twelve pictures when the site takes five for now: the rest wait where it can be seen, and all are sent", "takes a set number" in waits and text.count("[img]") == 12 and "Uploading" not in text, (waits[:300], text.count("[img]"), text[-200:]))
    sent.clear()
    area.fill("")
    answers[:] = ["full"] * 30
    files.set_input_files([small("q%d.png" % n, 10) for n in range(10)])
    until(p, lambda: "all for today" in p.inner_text("#info-desc-images-msg") and rows_of() == 0)
    check("when the day's megabytes are used up nothing more is sent", len(sent) <= 2 and "all for today" in p.inner_text("#info-desc-images-msg") and area.input_value().strip() == "", (len(sent), area.input_value()))
    check("no script of the search page broke", p.errors == [], p.errors)

    p = window(as_ann, "?action=search")
    p.wait_for_function("!!window.SiteLightbox")
    p.route("**/pic-*.png", lambda r: r.abort() if "pic-2" in r.request.url else r.fulfill(status=200, content_type="image/png", body=_lib.png(4, 200)))
    p.evaluate("base => SiteLightbox.show([1, 2, 3].map(n => ({ src: base + 'pic-' + n + '.png', href: base + 'pic-' + n + '.png' })), 0, null)", BASE)
    until(p, lambda: p.locator(".shout-lb-frame.is-loading").count() == 0)
    one = (p.inner_text(".shout-lb-count"), p.locator(".shout-lb-broken").is_visible())
    p.keyboard.press("ArrowRight")
    until(p, lambda: p.locator(".shout-lb-broken").is_visible())
    two = (p.inner_text(".shout-lb-count"), p.locator(".shout-lb-broken").is_visible(), p.locator(".shout-lb-orig").is_visible())
    p.keyboard.press("ArrowRight")
    until(p, lambda: p.locator(".shout-lb-frame.is-loading").count() == 0 and not p.locator(".shout-lb-broken").is_visible())
    three = (p.inner_text(".shout-lb-count"), p.locator(".shout-lb-broken").is_visible())
    check("the big view says which of how many, and of one that did not come that it did not", (one, two, three) == (("1 of 3", False), ("2 of 3", True, True), ("3 of 3", False)), (one, two, three))
    slow = []
    p.route("**/slow.png", lambda r: slow.append(r))
    p.evaluate("base => SiteLightbox.show([{ src: base + 'slow.png' }], 0, null)", BASE)
    check("… and while it is coming", p.locator(".shout-lb-frame.is-loading").count() == 1 and not p.locator(".shout-lb-count").is_visible())
    until(p, lambda: slow)
    slow[0].abort()
    check("no script broke", p.errors == [], p.errors)

    p = window(owner, "?action=admin-images")
    until(p, lambda: p.locator(".img-card").count() > 0)
    held = []
    p.route("**/api.php?endpoint=admin/images&*q=wide*", lambda r: held.append(r) if not held else r.continue_())
    p.fill("#img-f-q", "wide")
    until(p, lambda: held)
    p.fill("#img-f-q", "two.gif")
    until(p, lambda: p.locator(".img-card").count() == 1 and "two.gif" in p.inner_text("#img-grid"))
    held[0].continue_()
    p.wait_for_timeout(600)
    check("an older answer does not put other pictures under the filter", p.locator(".img-card").count() == 1 and "two.gif" in p.inner_text("#img-grid"), p.inner_text("#img-grid")[:200])
    check("no script of the panel broke", p.errors == [], p.errors)
finish()
