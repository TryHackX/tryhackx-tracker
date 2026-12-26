"""The queue of descriptions and those from the forum: one delete does what many do, a wrong password is tried once, the numbers are true, and the author reads what really happened.  python tests/run.py forum_queue
The page needs Playwright (pip install playwright, playwright install chromium); without it that part is skipped."""
import json

import _lib
from _lib import change, check, finish, rows, settings, skip, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, index_enabled=1, wl_allow_description=1, wl_content_review=1, profile_descriptions_enabled=1, antispam_enabled=0, rate_limit_user_login=1000, tags_enabled=1, tags_forum=0, default_language="en")
BASE = _lib.site()
ann = _lib.account("fq_ann", ["index.browse", "content.submit", "content.view", "whitelist.view"])
_lib.account("fq_mod", ["index.browse", "panel.access", "panel.moderation.view", "panel.whitelist.content", "content.delete_any"])
as_ann, as_mod, owner = _lib.Browser(BASE).member("fq_ann"), _lib.Browser(BASE).member("fq_mod"), _lib.Browser(BASE).sign_in()
H = lambda n: "%040x" % (0xf0f00000 + n)
change("INSERT INTO api_clients (label, key_id, secret_hash, enabled, scope, tags_import) VALUES ('One', 'fqone', ?, 1, 'whitelist', 1), ('Two', 'fqtwo', ?, 1, 'whitelist', 1)", "a" * 64, "b" * 64)
one, two = [r["id"] for r in rows("SELECT id FROM api_clients WHERE key_id IN ('fqone', 'fqtwo') ORDER BY id")]
LOAD = "foreach (['usermedia', 'images', 'imagerefs', 'imageplaces', 'content', 'people', 'reports', 'comments', 'richtext', 'facts', 'thumbs', 'tags', 'forumdescs', 'favourites', 'lists', 'profiledescs'] as $f) require_once 'includes/' . $f . '.php'; $cfg = getSettings($db, true);"


def described(n, words="A description", forum=True):
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, api_client_id, description, description_format, content_status, content_user_id) VALUES (?, ?, 'forum', '', '', ?, ?, 'bbcode', 'approved', ?)", H(n), "Torrent %d" % n, one, words, ann)
    if forum:
        change("INSERT INTO forum_descs (info_hash, client_id, discussion_id, post_id, state, import_sha, forum_sha) VALUES (?, ?, ?, 1, 'imported', SHA2(CONCAT('bbcode', CHAR(10), ?), 256), SHA2(CONCAT('bbcode', CHAR(10), ?), 256))", H(n), one, 1000 + n, words, words)
    return value("SELECT id FROM whitelist WHERE info_hash = ?", H(n))


send = lambda n: json.loads(_lib.php(LOAD + "$c = $db->query('SELECT * FROM api_clients WHERE id = %d')->fetch(); echo json_encode(forumDescImport($db, $cfg, $c, forumDescTopic($data), $data['hashes'][0], 100000));" % one,
                                     {"discussion_id": 1000 + n, "post_id": 1, "hashes": [H(n)], "content": "A description", "format": "bbcode", "visible": True}))["status"]
told = lambda: value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", ann)
ids = [described(n) for n in range(1, 5)]
for n in (1, 3):
    change("INSERT INTO wl_content_edits (whitelist_id, info_hash, description, description_format, kind, user_id, base_sha) VALUES (?, ?, 'Better words', 'bbcode', 'rewrite', NULL, '')", ids[n - 1], H(n))
seen = {}
for n, call in ((1, {"op": "clear", "kind": "wl", "id": ids[0]}), (2, {"op": "clear", "kind": "wl", "id": ids[1], "resend": 1, "tell": 1}),
                (3, {"op": "bulk", "action": "clear", "items": [{"kind": "wl", "id": ids[2]}]}), (4, {"op": "bulk", "action": "clear", "items": [{"kind": "wl", "id": ids[3]}], "resend": 1, "tell": 1})):
    before = told()
    code, answer = owner.post("admin/wl_content", {**call, "password": _lib.ADMIN_PASS})
    seen[n] = (code, value("SELECT description FROM whitelist WHERE info_hash = ?", H(n)), told() - before, send(n))
check("the bin and \"Delete the selected\" do the same: without the box the forum's next sending is refused, with it the text comes back, and the author is told when that is asked",
      seen == {1: (200, None, 0, "removed"), 2: (200, None, 1, "created"), 3: (200, None, 0, "removed"), 4: (200, None, 1, "created")} or
      [v[:3] + (v[3] == "removed",) for v in seen.values()] == [(200, None, 0, True), (200, None, 1, False), (200, None, 0, True), (200, None, 1, False)], seen)
check("the proposals about it are withdrawn with it", [r["note"] for r in rows("SELECT note FROM wl_content_edits WHERE status = 'rejected'")] == ["withdrawn: the description was deleted"] * 2, rows("SELECT status, note FROM wl_content_edits"))
change("DELETE FROM wl_content_edits")

asked = [b.post("admin/wl_content", {"op": "list"})[1].get("need_password") for b in (owner, as_mod)]
one_more = described(5)
code, answer = as_mod.post("admin/wl_content", {"op": "clear", "kind": "wl", "id": one_more})
two_more = described(6)
code2, answer2 = owner.post("admin/wl_content", {"op": "clear", "kind": "wl", "id": two_more})
check("a moderator who may delete is asked for no password, the owner is", asked == [True, False] and code == 200 and code2 != 200 and value("SELECT description FROM whitelist WHERE id = ?", two_more) is not None, (asked, code, answer, code2, answer2))

for n in range(60):
    change("INSERT INTO wl_content_edits (whitelist_id, info_hash, description, description_format, kind, user_id, base_sha, created_at) VALUES (?, ?, ?, 'bbcode', 'rewrite', ?, '', NOW() - INTERVAL ? MINUTE)", two_more, H(6), "Proposal %d" % n, ann, 100 - n)
pages = [owner.post("admin/wl_content", {"op": "edits", "page": p})[1] for p in (1, 3, 99)]
check("sixty proposals are sixty, on three pages", [(p["total"], p["pages"], p["page"], len(p["rows"]), p["edits_pending"]) for p in pages] == [(60, 3, 1, 25, 60), (60, 3, 3, 10, 60), (60, 3, 3, 10, 60)], [(p["total"], p["pages"], p["page"], len(p["rows"])) for p in pages])

notes = {"withdrawn": "withdrawn: the description was deleted", "superseded": "superseded by a newer version from the forum", "banned": "the hash was banned (the text was waiting)", "declined": "not good enough"}
change("DELETE FROM wl_content_edits")
for note in notes.values():
    change("INSERT INTO wl_content_edits (whitelist_id, info_hash, description, description_format, kind, user_id, base_sha, status, note, reviewed_at) VALUES (?, ?, 'x', 'bbcode', 'rewrite', ?, '', 'rejected', ?, NOW())", two_more, H(6), ann, note)
states = [r["status"] for r in as_ann.call("user_descriptions&per_page=100")[1]["rows"] if r["role"] == "rewrite"]
check("a proposal that a newer version replaced or a ban closed is not said to be turned down", sorted(states) == sorted(notes), states)

change("DELETE FROM wl_content_edits")
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, description, description_format, content_status, content_user_id) SELECT CONCAT('ee', LPAD(HEX(seq), 38, '0')), CONCAT('Long ', seq), 'web', '', '', CONCAT('Words of ', seq, ' ', REPEAT('lorem ipsum ', 2500)), 'bbcode', 'approved', ? FROM (SELECT a.n * 20 + b.n + 1 AS seq FROM (%s) a JOIN (%s) b) s"
       % (" UNION ALL ".join("SELECT %d AS n" % n for n in range(20)), " UNION ALL ".join("SELECT %d AS n" % n for n in range(20))), ann)
size = json.loads(_lib.php(LOAD + "$before = memory_get_peak_usage(); $r = profileDescsList($db, $cfg, %d, ['page' => 2, 'per_page' => 25, 'sort' => 'name', 'dir' => 'asc'], ['is_owner' => true, 'can_wl' => true, 'can_hash' => true]);"
                           " echo json_encode([(memory_get_peak_usage() - $before) >> 20, $r['total'], count($r['rows']), $r['rows'][0]['name'], $r['rows'][0]['excerpt']]);" % ann))
check("a page of somebody's four hundred long descriptions reads the texts of that page", size[0] < 5 and size[1] >= 400 and size[2] == 25 and size[4].startswith("Words of " + size[3].split(" ")[1]), size)

tag = value("SELECT MIN(tag) FROM hash_tags") or "g:drama"
for client in (one, two):
    change("INSERT INTO tag_forum_map (client_id, forum_slug, name, target, state, seen_at) VALUES (?, 'drama', 'Drama', ?, 'approved', NOW())", client, tag)
    change("INSERT INTO hash_forum_tags (info_hash, client_id, forum_slug) VALUES (?, ?, 'drama')", H(6), client)
_lib.php(LOAD + "tagsForumClear($db, %d, '%s');" % (one, H(6)))
off = value("SELECT COUNT(*) FROM hash_tags WHERE info_hash = ?", H(6))
settings(tags_forum=1)
_lib.php(LOAD + "tagsForumClear($db, %d, '%s');" % (one, H(6)))
check("a topic hidden on one forum adds no tag of the other while tags from the forum are off", off == 0 and value("SELECT COUNT(*) FROM hash_tags WHERE info_hash = ?", H(6)) == 1, (off, rows("SELECT * FROM hash_tags")))

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    skip("the page", "no Playwright here")
    finish()
until = lambda page, test: any(test() or page.wait_for_timeout(50) for _ in range(240))
with sync_playwright() as play:
    try:
        browser = play.chromium.launch()
    except Exception:
        skip("the page", "Chromium of Playwright's is not here")
        finish()

    def window(who):
        seen = browser.new_context(viewport={"width": 1400, "height": 1000}, reduced_motion="reduce")
        seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in who.cookies()])
        p = seen.new_page()
        p.set_default_timeout(15000)
        p.errors, p.sent = [], []
        p.on("pageerror", lambda e: p.errors.append(str(e)[:300]))
        p.on("request", lambda r: p.sent.append(json.loads(r.post_data)) if "admin/wl_content" in r.url and r.method == "POST" else None)
        p.goto(BASE + "?action=admin-moderation#descriptions")
        p.wait_for_function("!!window.ModReview")
        p.click("#rq-subtabs [data-sub='published']")
        until(p, lambda: p.locator("#rq-list .rq-row").count() > 0)
        return p

    p = window(owner)
    p.click("#rq-page-all + .search-check-box, label.rq-page-all")
    p.click("#rq-select-matching")
    until(p, lambda: "40" in p.inner_text("#rq-selected"))
    chosen = p.inner_text("#rq-selected")
    p.sent.clear()
    p.click("#rq-delete-sel")
    p.wait_for_selector("#commonConfirmModal.show")
    boxes = p.locator("#commonConfirm-checks label").all_inner_texts()
    p.locator("#commonConfirm-checks label").last.click()
    p.click("#commonConfirm-ok")
    p.wait_for_selector(".modal.show input[type=password]")
    p.fill(".modal.show input[type=password]", "not the password")
    p.keyboard.press("Enter")
    until(p, lambda: p.locator("#toast-container .toast").count() > 0 and not p.locator("#rq-delete-sel").is_disabled())
    said = p.inner_text("#toast-container")
    bulk = [b for b in p.sent if b.get("op") == "bulk"]
    check("a wrong password over hundreds: asked once, said, and they stay selected", len(bulk) == 1 and bulk[0]["tell"] is True and p.inner_text("#rq-selected") == chosen and "decided" not in said.lower(), (len(bulk), chosen, p.inner_text("#rq-selected"), said))
    check("the window asks whether the forum may send again only when something of the forum's is among them", len(boxes) == 2 and "forum" in boxes[0], boxes)
    check("no script broke", p.errors == [], p.errors)

    p = window(as_mod)
    first = p.locator("#rq-list .rq-row").first
    name = first.inner_text()[:40]
    first.locator(".rq-toggle").click()
    p.click("#rq-list .rq-detail .rq-dacts button:has(.bi-trash)")
    p.wait_for_selector("#commonConfirmModal.show")
    alone = p.locator("#commonConfirm-checks label").all_inner_texts()
    p.click("#commonConfirm-ok")
    until(p, lambda: p.locator("#toast-container .toast").count() > 0)
    check("a moderator deletes after one question, without a password", p.locator(".modal.show input[type=password]").count() == 0 and len(alone) == 1 and p.errors == [], (name, alone, p.errors, p.inner_text("#toast-container")))
finish()
