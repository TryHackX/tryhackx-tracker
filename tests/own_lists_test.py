"""Favourites, lists, likes and one's own torrents: a search finds what is there, a page is never past the last one, a list changed in another window is not written over, and a member can always take down what is theirs.  python tests/run.py own_lists
The part in a browser needs Playwright (pip install playwright, playwright install chromium); without it that part is skipped."""
import json
import os
import re
from urllib.parse import quote

import _lib
from _lib import change, check, finish, rows, settings, skip, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, profiles_enabled=1, fav_enabled=1, fav_public_enabled=1, fav_who_enabled=1, wl_submitter_public=1, lists_enabled=1, lists_public_enabled=1, lists_max_items=100, lists_max_per_user=20,
         wl_allow_description=1, rep_enabled=1, rep_mode="thumbs", rep_who_can_vote="users", rep_public_enabled=1, tracker_mode="whitelist", rate_limit_user_login=1000, rate_limit_index_search=100000, antispam_enabled=0, default_language="en",
         search_share_enabled=1, whitelist_path=os.path.join(_lib.FILES, "whitelist").replace("\\", "/"))
BASE = _lib.site()
MAY = ["index.view", "index.browse", "index.search", "index.magnet", "index.files", "whitelist.view", "favourites.use", "favourites.view_others", "favourites.public", "uploads.public", "lists.use", "lists.public", "rating.vote", "rating.public"]
ann, bob = _lib.account("ol_ann", MAY), _lib.account("ol_bob", MAY)
as_ann, as_bob = (_lib.Browser(BASE).member("ol_" + n) for n in ("ann", "bob"))
H = lambda n: "%040x" % (0xabc0000 + n)


def torrent(n, name, **more):
    change("INSERT INTO index_hashes (info_hash, name, total_size, last_seeders, last_leechers, meta_status, meta_fetched_at, last_seen) VALUES (?, ?, ?, ?, 2, 'done', NOW(), NOW())", H(n), name, more.get("size", 1000 + n), more.get("seeds", 7))
    return H(n)


def ask(browser, query):
    code, answer = browser.call(query)
    return answer if code == 200 else (code, answer)


NAMES = {1: "The.Matrix.1999.1080p.BluRay.x264", 2: "Łódź 2026", 3: "Świat według Garpa", 4: "Star Trek (2009) [720p]", 5: "Матрица 1999"}
for n, name in NAMES.items():
    torrent(n, name)
shelf = as_ann.post("user_lists", {"op": "create", "name": "Films"})[1]["id"]
for n in NAMES:
    as_ann.post("user_favourites", {"op": "add", "hash": H(n)})
    as_ann.post("user_list_items", {"op": "add", "list": shelf, "hash": H(n)})
    change("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale, weight) VALUES (?, 'user', ?, 1, 'thumbs', 100)", H(n), str(ann))
    change("INSERT INTO hash_content (info_hash, description, content_status, content_user_id) VALUES (?, 'Words', 'approved', ?)", H(n), ann)
FOUND = {"the matrix": {1}, "1999 matrix": {1}, "MATRIX 1080p": {1}, "star wars": set(), "swiat": {3}, "świat garpa": {3}, "lodz": {2}, "ŁÓDŹ": {2}, "star-trek 2009": {4}, "матрица": {5}, "1999": {1, 5}, "...": set(), H(4)[:36]: {1, 2, 3, 4, 5}, H(4): {4}}


def numbers(answer):
    return {int(r["info_hash"], 16) - 0xabc0000 for r in answer["rows"]} if isinstance(answer, dict) else answer


wrong = {}
for words, want in FOUND.items():
    for where in ("user_favourites&search=", "user_list_items&list=%d&search=" % shelf, "user_votes&search=", "user_descriptions&search="):
        got = numbers(ask(as_ann, where + quote(words)))
        if got != want:
            wrong[where + words] = got
change("DELETE FROM index_hashes")
for n, name in NAMES.items():
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, submitter_id, submitter_public, total_size) VALUES (?, ?, 'web', '', '', ?, 1, 5)", H(n), name, ann)
for words, want in FOUND.items():
    got = numbers(ask(as_ann, "user_uploads&search=" + quote(words)))
    if got != want:
        wrong["user_uploads " + words] = got
check("the words of a name in any order, without accents or dots, find it in favourites, on a list, in the likes, the descriptions and among one's own", wrong == {}, wrong)
fresh = {name: ask(as_ann, where)["rows"] for name, where in (("favourites", "user_favourites"), ("list", "user_list_items&list=%d" % shelf), ("uploads", "user_uploads"), ("likes", "user_votes"))}
check("a torrent nobody has asked yet has no swarm, instead of 0 / 0", all(r["seeders"] is None and r["leechers"] is None for r in sum(fresh.values(), [])), {k: v[:1] for k, v in fresh.items()})
change("DELETE FROM whitelist")
change("DELETE FROM user_favourites")
change("DELETE FROM user_list_items")
change("DELETE FROM hash_votes")
change("INSERT INTO index_hashes (info_hash, meta_status, last_seen) VALUES (?, 'pending', NOW())", H(1))
said = {r["info_hash"]: r["gone"] for r in ask(as_ann, "user_descriptions")["rows"]}
check("a described torrent whose name is not known yet is told from one that is gone", said[H(1)] is False and said[H(2)] is True, said)
change("DELETE FROM hash_content")

for n, name in {11: "Zebra", 12: "Łódź", 13: None, 14: "adam", 15: "Mama"}.items():
    torrent(n, name)
    as_ann.post("user_favourites", {"op": "add", "hash": H(n)})
    as_ann.post("user_list_items", {"op": "add", "list": shelf, "hash": H(n)})
    change("UPDATE user_favourites SET created_at = NOW() - INTERVAL ? MINUTE WHERE info_hash = ?", 60 - n, H(n))
order = {}
for sort in ("name:asc", "name:desc", "added:asc", "added:desc", "nonsense"):
    for where in ("user_favourites&sort=", "user_list_items&list=%d&sort=" % shelf):
        order[(where[:9], sort)] = [r["name"] for r in ask(as_ann, where + sort)["rows"]]
check("names in the order of the alphabet, one that is missing last either way", all(order[(w, "name:asc")] == ["adam", "Łódź", "Mama", "Zebra", None] and order[(w, "name:desc")] == ["Zebra", "Mama", "Łódź", "adam", None] for w in ("user_favo", "user_list")), order)
check("oldest first is newest first turned round", all(order[(w, "added:asc")] == order[(w, "added:desc")][::-1] and order[(w, "nonsense")] == order[(w, "added:desc")] for w in ("user_favo", "user_list")), order)

for n in range(100, 121):
    torrent(n, "Page %d" % n)
    as_ann.post("user_favourites", {"op": "add", "hash": H(n)})
second = ask(as_ann, "user_favourites&page=2")
as_ann.post("user_favourites", {"op": "remove", "hash": second["rows"][0]["info_hash"]})
again = ask(as_ann, "user_favourites&page=2")
huge = as_ann.call("user_favourites&page=9223372036854775807")
check("the last star of the second page taken away, the first page is what is left", len(second["rows"]) == 1 and (again["page"], again["pages"], len(again["rows"])) == (1, 1, 25) and huge[0] == 200 and huge[1]["page"] == 1, (again["page"], len(again["rows"]), huge[0]))
for n in range(200, 226):
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, submitter_id) VALUES (?, ?, 'web', '', '', ?)", H(n), "Mine %d" % n, ann)
mine = ask(as_ann, "user_uploads&page=99")
check("… the same among one's own torrents", (mine["page"], mine["pages"], len(mine["rows"])) == (2, 2, 1), (mine["page"], len(mine["rows"])))
change("DELETE FROM whitelist")

said = {}
for name, call in {"star on nothing": ("user_favourites", {"op": "add", "hash": "f" * 40}), "star op": ("user_favourites", {"op": "steal", "hash": H(11)}), "item op": ("user_list_items", {"op": "steal", "list": shelf, "hash": H(11)}),
                   "list op": ("user_lists", {"op": "steal"}), "bad hash": ("user_list_items", {"op": "add", "list": shelf, "hash": "xyz"}), "unknown": ("user_list_items", {"op": "add", "list": shelf, "hash": "e" * 40}),
                   "long": ("user_lists", {"op": "create", "name": "x" * 85}), "empty": ("user_lists", {"op": "create", "name": " \u200b\u2800 "}), "rename": ("user_lists", {"op": "rename", "id": shelf, "name": "\u3164"}), "gone": ("user_lists", {"op": "delete", "id": 999999})}.items():
    code, answer = as_ann.post(*call)
    said[name] = (code, answer.get("error"), len(str(answer.get("message", ""))) > 10)
check("every refusal has a sentence, and an action nobody knows does nothing", said == {"star on nothing": (404, "hash_unknown", True), "star op": (400, "unknown_op", True), "item op": (400, "unknown_op", True), "list op": (400, "unknown_op", True),
      "bad hash": (400, "invalid_hash", True), "unknown": (404, "hash_unknown", True), "long": (400, "name_too_long", True), "empty": (400, "name_required", True), "rename": (400, "name_required", True), "gone": (404, "not_found", True)}, said)
change("INSERT INTO banned_hashes (info_hash, reason, source) VALUES (?, 'test', 'admin')", H(300))
code, answer = as_ann.post("user_favourites", {"op": "add", "hash": H(300)})
check("a banned torrent gets no star", code == 409 and answer.get("error") == "hash_blocked", (code, answer))
code, answer = as_ann.post("user_list_items", {"op": "add", "list": shelf, "hash": H(11)})
check("one that is on the list already is said to be", code == 200 and answer.get("already") is True, (code, answer))
as_ann.post("user_lists", {"op": "create", "name": "Two\nlines\u202e and\u00a0 more"})
check("a list's name is one line without marks nobody sees", value("SELECT name FROM user_lists WHERE user_id = ? ORDER BY id DESC LIMIT 1", ann) == "Two lines and more", rows("SELECT name FROM user_lists"))
families = "\U0001F468\u200d\U0001F469\u200d\U0001F467 دوست"
as_ann.post("user_lists", {"op": "rename", "id": shelf, "name": families})
check("… and keeps what emoji and other alphabets need, and its address the one somebody may have been given", rows("SELECT name, slug FROM user_lists WHERE id = ?", shelf) == [{"name": families, "slug": "films"}])
_lib.php("@unlink(rateLimitFile('favtoggle')); rateLimitAllow('favtoggle', 'u' . $data, 240, 3600, 238);", bob)
codes = [as_bob.post("user_favourites", {"op": "add", "hash": H(11)})[0] for _ in range(4)]
check("240 changes an hour, and the limit is one of tries", codes[2:] == [429, 429] and 429 not in codes[:2], codes)
code, answer = as_ann.post("user_favourites", {"op": "add", "hash": H(11)})
check("… for each account by itself, also behind one address", code == 200, (code, answer))
_lib.php("@unlink(rateLimitFile('favtoggle'));")

shown = lambda: next(r for r in ask(as_ann, "user_lists")["lists"] if r["id"] == shelf)
old = shown()
code, answer = as_ann.post("user_lists", {"op": "edit", "id": shelf, "base": old["base"], "description": "A long description written on the computer", "format": "bbcode"})
kept = lambda: rows("SELECT name, description, visibility FROM user_lists WHERE id = ?", shelf)[0]
check("one thing changed leaves the rest", code == 200 and kept() == {"name": families, "description": "A long description written on the computer", "visibility": "private"}, (code, answer, kept()))
code, answer = as_ann.post("user_lists", {"op": "edit", "id": shelf, "base": old["base"], "visibility": "public"})
check("who sees it, changed in a window opened before, does not bring the old words back", code == 200 and kept()["visibility"] == "public" and kept()["description"].startswith("A long"), (code, answer, kept()))
code, answer = as_ann.post("user_lists", {"op": "edit", "id": shelf, "base": old["base"], "description": "Typed on the phone", "format": "bbcode"})
check("the words changed in both: nothing is saved, and the answer has the present ones", code == 409 and answer.get("error") == "changed" and answer["now"]["description"].startswith("A long") and kept()["description"].startswith("A long"), (code, answer))
code, answer = as_ann.post("user_lists", {"op": "edit", "id": shelf, "base": answer["now"]["base"] if "base" in answer["now"] else shown()["base"], "name": "Films", "description": "Typed on the phone", "format": "bbcode"})
check("… with which the next save goes through", code == 200 and kept()["description"] == "Typed on the phone" and answer["base"] == shown()["base"], (code, answer))

change("INSERT INTO index_hashes (info_hash, name, meta_status, last_seen) VALUES (?, NULL, 'pending', NOW())", H(400))
as_ann.post("user_list_items", {"op": "add", "list": shelf, "hash": H(400)})
change("UPDATE index_hashes SET name = 'Learned.Later.2026', meta_status = 'done' WHERE info_hash = ?", H(400))
got = ask(as_ann, "user_lists&items=1&search=learned%20later")
check("a name learned since the torrent was added finds the list", [r["id"] for r in got["lists"]] == [shelf], got["lists"])
ask(as_ann, "user_list_items&list=%d" % shelf)
change("DELETE FROM index_hashes WHERE info_hash = ?", H(400))
got = ask(as_ann, "user_list_items&list=%d&search=learned" % shelf)
check("… and is what the list keeps when the catalogue lets the torrent go", [r["name"] for r in got["rows"]] == ["Learned.Later.2026"] and got["rows"][0]["gone"], got["rows"])

as_ann.post("user_favourites", {"op": "add", "hash": H(11)})
code, answer = as_ann.post("rate_hash", {"hash": H(11), "vote": 1})
change("UPDATE users SET fav_public = 1, fav_listed = 1, lists_public = 1 WHERE id = ?", ann)
other = as_ann.post("user_lists", {"op": "create", "name": "Second"})[1]["id"]
group = value("SELECT g.id FROM user_groups g JOIN user_group_members m ON m.group_id = g.id WHERE m.user_id = ? AND g.permissions LIKE '%%lists.use%%' LIMIT 1", ann)
had = value("SELECT permissions FROM user_groups WHERE id = ?", group)
change("UPDATE user_groups SET permissions = ? WHERE id = ?", json.dumps({k: True for k in json.loads(had) if k not in ("lists.use", "favourites.use", "rating.vote", "index.browse")}), group)
no = {"new list": as_ann.post("user_lists", {"op": "create", "name": "More"})[0], "edit": as_ann.post("user_lists", {"op": "edit", "id": shelf, "name": "New"})[0], "public": as_ann.post("user_lists", {"op": "visibility", "id": shelf, "value": "public"})[0],
      "add": as_ann.post("user_list_items", {"op": "add", "list": shelf, "hash": H(12)})[0], "star": as_ann.post("user_favourites", {"op": "add", "hash": H(100)})[0], "vote": as_ann.post("rate_hash", {"hash": H(12), "vote": 1})[0]}
yes = {"off the list": as_ann.post("user_list_items", {"op": "remove", "list": shelf, "hash": H(11)})[0], "private": as_ann.post("user_lists", {"op": "visibility", "id": shelf, "value": "private"})[0], "delete": as_ann.post("user_lists", {"op": "delete", "id": other})[0],
       "star": as_ann.post("user_favourites", {"op": "remove", "hash": H(11)})[0], "toggle": as_ann.post("user_favourites", {"op": "toggle", "hash": H(12)})[0], "vote": as_ann.post("rate_hash", {"hash": H(11), "op": "remove"})[0]}
page = as_ann.page("?action=account")[1]
check("without the rights nothing new can be made", no == dict.fromkeys(no, 403), no)
left = (kept()["visibility"], value("SELECT COUNT(*) FROM hash_votes WHERE voter_key = ?", str(ann)), rows("SELECT info_hash FROM user_favourites WHERE user_id = ? AND info_hash IN (?, ?)", ann, H(11), H(12)))
check("… and everything of one's own can be taken down: the list, the star, the vote", yes == dict.fromkeys(yes, 200) and left == ("private", 0, []), (yes, left))
check("… and the switches that show them stay on the page while they are on", all('id="%s" checked' % one in page for one in ("acc-fav-public", "acc-fav-listed", "acc-lists-public")), re.findall(r'id="acc-[a-z-]+"[^>]*', page)[:12])
code, answer = as_bob.post("user_lists", {"op": "delete", "id": shelf})
check("nobody else's list goes that way", code == 404 and kept(), (code, answer))
change("UPDATE user_groups SET permissions = ? WHERE id = ?", had, group)

settings(fav_enabled=0, wl_submitter_public=0)
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, submitter_id) VALUES (?, 'My own torrent', 'web', '', '', ?)", H(500), ann)
page = as_ann.page("?action=account")[1]
check("one's own torrents have their tab also when the profile does not show them", 'data-pane="uploads"' in page and 'data-may-publish="0"' in page and 'id="account-fav"' not in page)

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    skip("the pages in a browser", "no Playwright here")
    finish()
until = lambda page, test: any(test() or page.wait_for_timeout(50) for _ in range(160))
with sync_playwright() as play:
    try:
        browser = play.chromium.launch()
    except Exception:
        skip("the pages in a browser", "Chromium of Playwright's is not here")
        finish()

    def window(who):
        seen = browser.new_context(viewport={"width": 1300, "height": 900}, reduced_motion="reduce")
        seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in who.cookies()])
        p = seen.new_page()
        p.set_default_timeout(15000)
        p.errors = []
        p.on("pageerror", lambda e: p.errors.append(str(e)[:300]))
        return p

    def at(p, address):
        p.goto("about:blank")
        p.goto(BASE + address)

    page = window(as_ann)
    at(page, "?action=account#uploads")
    until(page, lambda: "My own torrent" in page.inner_text("#au-list"))
    check("… and the tab is not empty without favourites", "My own torrent" in page.inner_text("#au-list"), page.inner_text("#au-list"))
    change("DELETE FROM whitelist")
    settings(fav_enabled=1, wl_submitter_public=1)
    change("DELETE FROM user_favourites")
    change("DELETE FROM user_list_items")
    change("UPDATE users SET lists_public = 0 WHERE id = ?", ann)
    for n in range(100, 121):
        as_ann.post("user_favourites", {"op": "add", "hash": H(n)})
        as_ann.post("user_list_items", {"op": "add", "list": shelf, "hash": H(n)})
    for n in range(121, 156):
        torrent(n, "Page %d" % n)
        as_ann.post("user_list_items", {"op": "add", "list": shelf, "hash": H(n)})

    at(page, "?action=account#favourites")
    until(page, lambda: page.locator("#af-list .pf-row").count() == 21)
    late = []
    page.route("**/*endpoint=user_favourites*search=Page*", lambda r: late.append(r) if not late else r.continue_())
    page.fill("#af-search", "Page")
    until(page, lambda: late)
    page.fill("#af-search", "110")
    until(page, lambda: page.locator("#af-list .pf-row").count() == 1)
    late[0].continue_()
    page.wait_for_timeout(500)
    check("an answer to an older search does not take the place of the newer one's", page.locator("#af-list .pf-row").count() == 1 and "Page 110" in page.inner_text("#af-list"), page.inner_text("#af-list")[:200])
    page.unroute("**/*endpoint=user_favourites*search=Page*")
    page.fill("#af-search", "nothing like it")
    until(page, lambda: page.locator("#af-list .nothing-found").count() == 1)
    words = page.inner_text("#af-list")
    page.click("#af-list .nothing-found button")
    until(page, lambda: page.locator("#af-list .pf-row").count() == 21)
    check("a search that finds nothing says so, and one press shows everything again", "Nothing matches" in words and page.locator("#af-list .pf-row").count() == 21 and page.input_value("#af-search") == "", words)

    at(page, "?action=account#lists")
    card = page.locator('.list-card[data-list-id="%d"]' % shelf)
    until(page, lambda: card.count() == 1)
    card.locator(".list-vis").click()
    page.click('#le-vis .vis-opt[data-vis="public"]')
    check("a list made public while the lists are hidden: the window says that nobody sees it", page.is_visible("#le-vis-hidden") and page.is_visible("#le-vis-show"))
    page.click("#le-save")
    until(page, lambda: not page.is_visible("#le-overlay"))
    until(page, lambda: card.locator(".list-vis-unseen").count() == 1)
    check("… and so does its card", kept()["visibility"] == "public" and card.locator(".list-vis-unseen").count() == 1, card.inner_text())
    card.locator(".list-share").click()
    asked = card.locator(".shout-confirm").inner_text()
    card.locator(".shout-yes").click()
    until(page, lambda: value("SELECT lists_public FROM users WHERE id = ?", ann) == 1 and page.locator(".list-vis-unseen").count() == 0)
    check("Share asks first, and one yes shows the lists on the profile", "nobody can open" in asked and value("SELECT lists_public FROM users WHERE id = ?", ann) == 1 and page.locator(".list-vis-unseen").count() == 0 and page.is_checked("#acc-lists-public"), asked)

    card.locator(".list-edit").click()
    page.fill("#le-desc", "Typed here")
    change("UPDATE user_lists SET description = 'Changed on another computer' WHERE id = ?", shelf)
    page.click("#le-save")
    until(page, lambda: page.is_visible("#le-reload"))
    words = (page.inner_text("#le-msg"), page.input_value("#le-desc"))
    page.click("#le-reload")
    loaded = page.input_value("#le-desc")
    page.press("#le-desc", "Control+z")
    check("words changed in another window: said, nothing typed is lost, and the new ones come at a press", "another window" in words[0] and words[1] == "Typed here" and loaded == "Changed on another computer" and page.input_value("#le-desc") == "Typed here"
          and kept()["description"] == "Changed on another computer", (words, loaded, page.input_value("#le-desc")))
    page.fill("#le-desc", loaded)
    page.keyboard.press("Escape")

    card.locator(".list-name").click()
    until(page, lambda: page.locator("#lo-body .list-remove").count() == 25)
    page.locator("#lo-body .trans-pagination button").last.click()
    until(page, lambda: "2" in page.inner_text("#lo-body .trans-pagination"))
    page.locator("#lo-body .trans-pagination button").last.click()
    until(page, lambda: page.locator("#lo-body .list-remove").count() == 6)
    held = lambda: value("SELECT COUNT(*) FROM user_list_items WHERE list_id = ?", shelf)
    first = page.locator("#lo-body .pf-name").nth(2).inner_text()
    page.locator("#lo-body .list-remove").nth(2).click()
    until(page, lambda: page.locator("#lo-body .list-remove").count() == 5)
    where = page.evaluate("[...document.querySelectorAll('#lo-body .list-remove')].indexOf(document.activeElement)")
    check("a torrent taken out of the third page leaves the third page, the keyboard on the next one", held() == 55 and "3" in page.inner_text("#lo-body .trans-pagination") and where == 2, (held(), where, page.inner_text("#lo-body .trans-pagination")))
    page.click(".site-toast-undo")
    until(page, lambda: held() == 56)
    check("… and Undo puts it back", held() == 56 and value("SELECT COUNT(*) FROM user_list_items i JOIN index_hashes h ON h.info_hash = i.info_hash WHERE h.name = ?", first) == 1, (held(), first))
    change("DELETE FROM index_hashes WHERE info_hash = ?", H(155))
    page.fill("#lo-body .profile-search >> nth=0", H(155)[:39] + H(155)[39])
    until(page, lambda: page.locator("#lo-body .list-remove").count() == 1)
    page.locator("#lo-body .list-remove").click()
    until(page, lambda: page.locator("#lo-body .shout-confirm").count() == 1)
    check("one that could not be put back is asked about first", held() == 56 and "cannot be put back" in page.locator("#lo-body .shout-confirm").inner_text(), held())
    page.locator("#lo-body .shout-yes").click()
    until(page, lambda: held() == 55)
    check("… and goes on a yes", held() == 55)
    page.keyboard.press("Escape")

    until(page, lambda: page.is_hidden("#list-overlay"))
    card.locator(".list-name").click()
    until(page, lambda: page.locator("#lo-body .list-add textarea").is_visible())
    page.route("**/*endpoint=user_list_items", lambda r: r.fulfill(status=429, content_type="application/json", body='{"error": "rate_limit", "retry_after": 1200}'))
    page.fill("#lo-body .list-add textarea", H(100))
    page.click("#lo-body .list-add button")
    until(page, lambda: "20 min" in page.inner_text("#lo-body .list-add-msg"))
    limited = page.inner_text("#lo-body .list-add-msg")
    page.unroute("**/*endpoint=user_list_items")
    page.route("**/*endpoint=user_list_items", lambda r: r.abort())
    page.click("#lo-body .list-add button")
    until(page, lambda: "20 min" not in page.inner_text("#lo-body .list-add-msg") and page.inner_text("#lo-body .list-add-msg"))
    offline = page.inner_text("#lo-body .list-add-msg")
    page.unroute("**/*endpoint=user_list_items")
    check("a limit and a lost connection are said to be that, not a wrong hash", "20 min" in limited and "info hash" not in offline and offline not in ("", limited), (limited, offline))
    page.keyboard.press("Escape")
    total = page.inner_text("#ul-total")
    card2 = page.locator(".list-card", has_text="Two lines")
    card2.locator(".list-del").click()
    card2.locator(".list-del").click()
    until(page, lambda: card2.count() == 0)
    check("the number of lists follows a list that is deleted", total != page.inner_text("#ul-total") and page.inner_text("#ul-total") == "1 list", (total, page.inner_text("#ul-total")))
    check("no script of the account page broke", page.errors == [], page.errors)

    as_ann.post("user_lists", {"op": "create", "name": "Films 2024"})
    as_ann.post("user_lists", {"op": "rename", "id": shelf, "name": "Shelf"})
    torrent(600, "For a new list")
    at(page, "?action=search")
    page.wait_for_function("!!window.openListPicker")
    page.evaluate("h => openListPicker(h, 'x')", H(600))
    until(page, lambda: page.locator(".lp-row").count() == 2)
    page.fill("#lp-new-name", "films")
    offered = page.is_visible("#lp-new-go") and page.locator(".lp-row").count() == 1
    page.press("#lp-new-name", "Enter")
    page.wait_for_timeout(300)
    made = value("SELECT COUNT(*) FROM user_lists WHERE user_id = ?", ann)
    page.fill("#lp-new-name", "FILMS 2024")
    check("a name that begins like another list's can still be a new one, the same name cannot, and Enter makes nothing while there is an answer", offered and made == 2 and page.is_hidden("#lp-new-go"), (offered, made))
    page.route("**/*endpoint=user_list_items", lambda r: r.fulfill(status=409, content_type="application/json", body='{"error": "hash_blocked", "message": "The tracker refuses that hash."}'))
    page.fill("#lp-new-name", "Films")
    page.click("#lp-new-go")
    until(page, lambda: page.inner_text("#lp-msg") != "")
    until(page, lambda: page.locator(".lp-row").count() == 3)
    check("a list made while the torrent was refused is not said to have it", "not on it" in page.inner_text("#lp-msg") and "refuses" in page.inner_text("#lp-msg") and page.locator(".lp-row input:checked").count() == 0, page.inner_text("#lp-msg"))
    page.unroute("**/*endpoint=user_list_items")

    for n in range(25):
        change("INSERT INTO users (username, email, pass_hash, status, fav_public, fav_listed, email_verified, created_at) VALUES (?, ?, '', 'active', 1, 1, 1, NOW())", "ol_fan%02d" % n, "ol_fan%02d@example.org" % n)
    change("INSERT INTO user_group_members (user_id, group_id, granted_at) SELECT id, ?, NOW() - INTERVAL 1 DAY FROM users WHERE username LIKE 'ol_fan%%'", group)
    change("INSERT INTO user_favourites (user_id, info_hash) SELECT id, ? FROM users WHERE username LIKE 'ol_fan%%'", H(600))
    page.evaluate("h => openWhoFavourited(h)", H(600))
    until(page, lambda: page.locator("#who-fav-body .who-name").count() == 20)
    page.route("**/*endpoint=hash_who*page=2*", lambda r: r.abort())
    page.click("#who-fav-more")
    until(page, lambda: page.locator("#who-fav-body .who-msg").count() == 1)
    stood = (page.locator("#who-fav-body .who-name").count(), page.is_visible("#who-fav-more"))
    page.unroute("**/*endpoint=hash_who*page=2*")
    page.click("#who-fav-more")
    until(page, lambda: page.locator("#who-fav-body .who-name").count() == 25)
    check("a page of names that did not come leaves the ones that are there, and the button tries again", stood == (20, True) and page.locator("#who-fav-body .who-name").count() == 25 and page.locator("#who-fav-body .who-msg").count() == 0, (stood, page.locator("#who-fav-body .who-name").count()))
    check("no script of the search page broke", page.errors == [], page.errors)

    page = window(as_bob)
    told = {}
    for name, slug in (("gone", "no-such-list"), ("private", "films-2024"), ("public", "films")):
        at(page, "?action=u&name=ol_ann#list:" + slug)
        until(page, lambda: page.locator(".site-toast").count() == 1 or page.is_visible("#list-overlay"))
        told[name] = (page.is_visible("#list-overlay"), page.locator(".site-toast-text").all_inner_texts())
    check("a link to a list that is gone and to one that is private say the same, a public one opens", told["gone"] == told["private"] and told["gone"][0] is False and "does not share" in str(told["gone"][1]) and told["public"][0] is True, told)
    check("no script of the profile broke", page.errors == [], page.errors)
finish()
