"""A profile: a guest is shown the way in and comes back to the same address, its owner is told who sees each part and can look at it as others do, and what is switched off is shown to nobody.  python tests/run.py profile_view
The part in a browser needs Playwright (pip install playwright, playwright install chromium); without it that part is skipped."""
import json
import os
import re
import urllib.error

import _lib
from _lib import change, check, finish, rows, settings, skip, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, profiles_enabled=1, fav_enabled=1, fav_public_enabled=1, fav_who_enabled=1, wl_submitter_public=1, lists_enabled=1, lists_public_enabled=1, friends_enabled=1, wl_allow_description=1,
         rep_enabled=1, rep_mode="thumbs", rep_who_can_vote="users", profile_votes_enabled=1, tracker_mode="whitelist", rate_limit_user_login=1000, rate_limit_index_search=100000, antispam_enabled=1, antispam_new_days=3,
         antispam_new_links=1, search_share_enabled=1, images_gallery_enabled=1, profile_bio_enabled=1, images_in_bio=3, default_language="en", whitelist_path=os.path.join(_lib.FILES, "whitelist").replace("\\", "/"))
BASE = _lib.site()
MAY = ["index.view", "index.browse", "index.search", "index.magnet", "whitelist.view", "favourites.use", "favourites.view_others", "favourites.public", "uploads.public", "lists.use", "lists.public", "rating.vote", "rating.public", "content.view", "content.public",
       "images.upload", "images.public", "profile.bio", "friends.use"]
ann, bob = _lib.account("pv_ann", MAY), _lib.account("pv_bob", MAY)
as_ann, as_bob, guest = _lib.Browser(BASE).member("pv_ann"), _lib.Browser(BASE).member("pv_bob"), _lib.Browser(BASE)
H = lambda n: "%040x" % (0xdef0000 + n)
for n in range(1, 6):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, last_seen) VALUES (?, ?, 'done', NOW())", H(n), "Torrent %d" % n)
as_ann.post("user_favourites", {"op": "add", "hash": H(1)})
as_ann.post("rate_hash", {"hash": H(1), "vote": 1})
change("INSERT INTO hash_content (info_hash, description, content_status, content_user_id) VALUES (?, 'Words', 'approved', ?), (?, 'Waiting', 'pending', ?)", H(1), ann, H(2), ann)
for n, public, banned in ((11, 1, 0), (12, 0, 0), (13, 1, 1)):
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, submitter_id, submitter_public, banned) VALUES (?, ?, 'web', '', '', ?, ?, ?)", H(n), "Mine %d" % n, ann, public, banned)
lists = {seen: as_ann.post("user_lists", {"op": "create", "name": "For " + seen})[1]["id"] for seen in ("private", "friends", "public")}
for seen, one in lists.items():
    change("UPDATE user_lists SET visibility = ? WHERE id = ?", seen, one)
change("INSERT INTO images (user_id, blob_sha, name, source) VALUES (?, ?, 'one', 'upload')", ann, "e" * 64)
PARTS = ("fav", "votes", "descs", "images", "uploads", "lists")
parts = lambda page: {p for p in PARTS if 'id="profile-%s"' % p in page}
page = lambda who, more="": who.page("?action=u&name=pv_ann" + more)[1]


def door(who, name):
    try:
        return who.page("?action=u&name=" + name)
    except urllib.error.HTTPError as refused:
        return refused.code, refused.read().decode("utf-8", "replace")


badge = lambda text: dict(re.findall(r'id="profile-(\w+)">\s*<h2>.*?profile-seen-(\w+)"', text, re.S))

code, there = door(guest, "pv_ann")
gone = door(guest, "pv_nobody")
strip = lambda text: re.sub(r"pv_\w+|nonce=\"[^\"]*\"|value=\"[0-9a-f]{32,}\"|\?v=[\w.]+", "", text)
main = lambda text: strip(text[text.index("<main"):text.index("</main>")])
check("a guest is told to sign in, in the same words for a name that is there and one that is not", code == gone[0] == 200 and main(there) == main(gone[1]) and "Sign in to check" in there and "action=login&amp;next=" in there, (code, gone[0]))
code, _ = door(as_bob, "pv_nobody")
check("a profile that is not there is a 404 for a member", code == 404 and door(as_bob, "pv_ann")[0] == 200, code)

text = page(as_ann)
check("one's own profile has every part, and says of each that nobody else sees it", parts(text) == set(PARTS) and badge(text) == {**dict.fromkeys(PARTS, "no"), "uploads": "some"}, (parts(text), badge(text)))
agree = {}
flags = {"fav": "fav_public", "votes": "votes_public", "descs": "descriptions_public", "images": "images_public", "lists": "lists_public"}
for part, flag in flags.items():
    change("UPDATE users SET fav_public = 0, votes_public = 0, descriptions_public = 0, images_public = 0, lists_public = 0 WHERE id = ?", ann)
    change("UPDATE users SET `%s` = 1 WHERE id = ?" % flag, ann)
    mine, others, preview = page(as_ann), page(as_bob), page(as_ann, "&preview=1")
    agree[part] = (parts(others) == parts(preview) == {part, "uploads"}, {k for k, v in badge(mine).items() if v != "no"} == {part, "uploads"}, "profile-seen" not in preview and "profile-seen" not in others)
check("switched on one at a time: the mark, the look as others see it and what somebody else sees are the same", all(v == (True, True, True) for v in agree.values()), agree)
change("UPDATE users SET fav_public = 1, votes_public = 1, descriptions_public = 1, images_public = 1, lists_public = 1 WHERE id = ?", ann)


def seen_by(who, more=""):
    out = {}
    for name, query, what in (("uploads", "user_uploads&user=pv_ann", "name"), ("descs", "user_descriptions&user=pv_ann", "name"), ("fav", "user_favourites&user=pv_ann", "name"), ("votes", "user_votes&user=pv_ann", "name")):
        code, answer = who.call(query + more)
        out[name] = [r[what] for r in answer["rows"]] if code == 200 else code
    code, answer = who.call("user_lists&user=pv_ann" + more)
    out["lists"] = [r["name"] for r in answer["lists"]] if code == 200 else code
    out["items"] = {k: who.call("user_list_items&list=%d%s" % (one, more))[0] for k, one in lists.items()}
    return out


others, preview, mine = seen_by(as_bob), seen_by(as_ann, "&public=1"), seen_by(as_ann)
check("the rows shown as others see them are the rows others get", others == preview and others == {"uploads": ["Mine 11"], "descs": ["Torrent 1"], "fav": ["Torrent 1"], "votes": ["Torrent 1"], "lists": ["For public"], "items": {"private": 404, "friends": 404, "public": 200}}, (others, preview))
check("… and one's own are still all there", set(mine["uploads"]) == {"Mine 11", "Mine 12", "Mine 13"} and len(mine["descs"]) == 2 and len(mine["lists"]) == 3 and set(mine["items"].values()) == {200}, mine)
change("INSERT INTO user_friends (user_id, friend_id, status) VALUES (?, ?, 'accepted')", ann, bob)
friend = seen_by(as_bob)
check("a friend sees the friends' list too; the look as others see it stays a stranger's", friend["lists"] == ["For public", "For friends"] or set(friend["lists"]) == {"For public", "For friends"}, friend["lists"])
check("… with nothing but that list shared the owner is told so", seen_by(as_ann, "&public=1")["lists"] == ["For public"])
group = value("SELECT group_id FROM user_group_members WHERE user_id = ? LIMIT 1", ann)
had = value("SELECT permissions FROM user_groups WHERE id = ?", group)
change("UPDATE user_groups SET permissions = ? WHERE id = ?", json.dumps({k: True for k in json.loads(had) if k != "lists.public"}), group)
told = badge(page(as_ann)).get("lists"), "lists" in parts(page(as_bob))
change("DELETE FROM user_friends")
check("an owner who may share with friends only: the section is there for a friend, not for a stranger, and says so", told == ("friends", True) and "lists" not in parts(page(as_bob)), told)
change("UPDATE user_groups SET permissions = ? WHERE id = ?", had, group)
code, answer = as_bob.call("user_favourites&user=pv_ann&public=1")
check("asking as others changes nothing for somebody else", code == 200 and answer["own"] is False and len(answer["rows"]) == 1)
change("INSERT INTO user_blocks (user_id, blocked_id, hide_profile) VALUES (?, ?, 1)", ann, bob)
hidden = seen_by(as_bob)
check("somebody the profile is hidden from gets a 404 everywhere", door(as_bob, "pv_ann")[0] == 404 and set(hidden.pop("items").values()) == {404} and set(hidden.values()) == {404}, hidden)
change("DELETE FROM user_blocks")

row = next(r for r in as_ann.call("user_uploads&status=blocked")[1]["rows"])
found = [r["name"] for r in as_ann.call("user_uploads&search=" + H(13))[1]["rows"]]
check("the one who added a torrent that is blocked has its hash, to ask why", row["info_hash"] == H(13) and row["banned"] is True and found == ["Mine 13"], (row, found))
check("… and the page that answers has it in the box", 'value="%s"' % H(13) in guest.page("?action=status&hash=" + H(13))[1] and 'id="block_query"' in guest.page("?action=status&hash=" + H(13))[1])
check("… but nothing else from the address", re.search(r'id="block_query"[^>]* value=""', guest.page('?action=status&hash=%22%20onmouseover%3D%22x')[1]))

change("UPDATE users SET fav_listed = 1 WHERE id = ?", ann)
who = lambda: {s: as_bob.call("hash_who&section=%s&hash=%s" % (s, H(1)))[0] for s in ("fav", "votes", "lists")}
on = (who(), as_bob.call("hash_favourites&hash=" + H(1))[0])
settings(profiles_enabled=0)
off = (who(), as_bob.call("hash_favourites&hash=" + H(1))[0])
account = as_ann.page("?action=account")[1]
code = door(guest, "pv_ann")[0]
settings(profiles_enabled=1)
check("without profiles nobody is named beside a torrent", on == ({"fav": 200, "votes": 200, "lists": 200}, 200) and off == ({"fav": 404, "votes": 404, "lists": 404}, 404), (on, off))
check("… and the account has no button that leads to one", "js-profile-share" not in account and re.findall(r'<[^>]*action=u&amp;name=pv_ann[^>]*>', account) == [] and code == 404, (code, re.findall(r'<[^>]*action=u&amp;name=pv_ann[^>]*>', account)))
settings(fav_enabled=0, lists_enabled=0, rep_enabled=0, wl_allow_description=0, wl_allow_source_url=0, pm_enabled=0, friends_enabled=0, directory_enabled=0)
account = as_ann.page("?action=account")[1]
settings(fav_enabled=1, lists_enabled=1, rep_enabled=1, wl_allow_description=1, friends_enabled=1)
check("with pictures alone there is still a place to show or hide them", 'id="acc-images-public"' in account and 'data-pane="images"' in account, re.findall(r'data-pane="(\w+)"', account))
change("DELETE FROM images")
card = as_ann.page("?action=account")[1]
check("the two switches of favourites stand together", 0 < card.index('id="acc-fav-listed"') - card.index('id="acc-fav-public"') < card.index('id="acc-votes-public"') - card.index('id="acc-fav-public"') and "It needs the switch above as well" in card)

change("UPDATE users SET created_at = NOW() - INTERVAL 1 DAY WHERE id = ?", ann)
code, answer = as_ann.post("user_lists", {"op": "edit", "id": lists["public"], "description": "See [url=https://example.org/x]this[/url]", "format": "bbcode"})
link = lambda: "<a " in as_bob.call("user_list_items&list=%d" % lists["public"])[1]["list"]["description_html"]
first = link()
change("UPDATE users SET created_at = NOW() - INTERVAL 40 DAY WHERE id = ?", ann)
change("UPDATE user_lists SET desc_updated_at = NOW() - INTERVAL 39 DAY, created_at = NOW() - INTERVAL 39 DAY, updated_at = NOW() - INTERVAL 39 DAY WHERE id = ?", lists["public"])
later = link()
moved = [as_ann.post("user_list_items", {"op": "add", "list": lists["public"], "hash": H(3)}), as_ann.post("user_lists", {"op": "visibility", "id": lists["public"], "value": "friends"}), as_ann.post("user_lists", {"op": "visibility", "id": lists["public"], "value": "public"})]
touched = link()
change("DELETE FROM antispam_state")
code, answer = as_ann.post("user_lists", {"op": "edit", "id": lists["public"], "description": "See [url=https://example.org/x]this[/url] now", "format": "bbcode"})
check("an address a new account wrote on a list stays words when a torrent is added, and is a link once written again", [m[0] for m in moved] == [200] * 3 and (first, later, touched, link()) == (False, False, False, True), (moved, first, later, touched, link(), code, answer))

own = BASE + "i/%d-120x80.webp"
bio = "Hi [img]%s[/img] there [img]%s[/img]" % (own % 1, own % 2)
change("UPDATE users SET bio = ?, bio_updated_at = NOW() WHERE id = ?", bio, ann)
drawn = lambda: page(as_bob).count('class="rt-img')
shown = {}
for most in (3, 1, 0):
    settings(images_in_bio=most)
    shown[most] = drawn()
settings(images_in_bio=3)
check("pictures on profiles switched off are off in the descriptions written before", shown == {3: 2, 1: 1, 0: 0} and "Hi" in page(as_bob), shown)

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    skip("the pages in a browser", "no Playwright here")
    finish()
until = lambda page, test: any(test() or page.wait_for_timeout(50) for _ in range(200))
with sync_playwright() as play:
    try:
        browser = play.chromium.launch()
    except Exception:
        skip("the pages in a browser", "Chromium of Playwright's is not here")
        finish()

    def window(who=None):
        seen = browser.new_context(viewport={"width": 1300, "height": 900}, reduced_motion="reduce")
        if who:
            seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in who.cookies()])
        p = seen.new_page()
        p.set_default_timeout(15000)
        p.errors = []
        p.on("pageerror", lambda e: p.errors.append(str(e)[:300]))
        return p

    texts = ["Hi there", bio, "x [img]https://elsewhere.example/a.png[/img] y", "x [img]%s y" % (own % 1), "[url=https://example.org]a [img]%s[/img][/url]" % (own % 3), "[b][img]%s[/img][/b]" % (own % 4), "[img][/img]", "[img]%s[/img]" % (BASE + "i/0-1x1.webp"),
             "[img]%s[/img]" % (BASE + "i/5-0x9.webp"), "[IMG]%s[/IMG]" % (own % 6).replace("http://", "HTTPS://"), "[img]\"%s\"[/img]" % (own % 7), "[img]%s[/img]" % (own % 8).replace("i/", "x/"), "🙂 [img] [url=https://example.org][/url]"]
    counted = json.loads(_lib.php("foreach (['images', 'imageplaces', 'richtext', 'profilebio'] as $f) require_once 'includes/' . $f . '.php'; $cfg = ['base_url' => %s] + $cfg;"
                                  "echo json_encode(array_map(fn($t) => profileBioParse(profileBioClean($t), $cfg)['chars'], $data));" % json.dumps(BASE), texts))
    p = window(as_ann)
    p.goto(BASE + "?action=u&name=pv_ann")
    typed = p.evaluate("t => t.map(x => ProfileBio.measure(x).chars)", texts)
    check("the counter under the description says what the server will say, pictures too", typed == counted, [(t[:60], a, b) for t, a, b in zip(texts, typed, counted) if a != b])

    p.click("#profile-as-others")
    until(p, lambda: p.locator("#pf-up-list .pf-row").count() == 1)
    until(p, lambda: p.locator("#pl-cards .list-card").count() == 1)
    look = (p.locator("#pf-up-list .pf-row").count(), p.locator("#pl-cards .list-card").count(), p.locator(".pf-vis, .list-edit, .list-vis, .profile-seen, #profile-people").count(), p.is_visible("#profile-preview"))
    check("the look as others see it has their rows and none of one's own controls", look == (1, 1, 0, True), look)
    p.click("#profile-preview a")
    until(p, lambda: p.locator("#pf-up-list .pf-row").count() == 3)
    check("… and one press leads back", p.locator("#pf-up-list .pf-row").count() == 3 and p.locator(".profile-seen").count() >= 5)
    why = p.locator("#pf-up-list .pf-row", has_text="Mine 13").locator(".pf-why")
    magnets = p.locator("#pf-up-list .pf-row", has_text="Mine 13").locator(".pf-magnet").count()
    why.click()
    until(p, lambda: "action=status" in p.url)
    check("from the blocked torrent to the question why, and no magnet to it", p.input_value("#block_query") == H(13) and magnets == 0, (p.url, magnets))
    check("no script broke", p.errors == [], p.errors)

    p = window()
    p.goto(BASE + "?action=u&name=pv_ann#list:for-public")
    p.click('main a[href*="action=login"]')
    p.fill("#login-login", "pv_bob")
    p.fill("#login-password", _lib.MEMBER_PASS)
    p.click("#login-submit")
    until(p, lambda: "#list:for-public" in p.url and p.locator("#list-overlay").count() == 1 and p.is_visible("#list-overlay"))
    check("a guest who follows a link to a list signs in and is at the list", p.is_visible("#list-overlay") and "For public" in p.inner_text("#list-overlay"), p.url)
    check("no script broke on the way", p.errors == [], p.errors)
finish()
