"""Whose pictures they are: who puts them up, sees them and takes them down.  python tests/run.py pictures"""
import re
import threading
import time
import urllib.error

import _lib
from _lib import check, change, settings, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, profiles_enabled=1, images_gallery_enabled=1, wl_allow_description=1, antispam_enabled=0, rate_limit_user_login=1000,
         users_require_email_verify=1)
BASE = _lib.site()
MEMBER = ["index.browse", "content.images", "content.submit", "content.view", "favourites.view_others", "images.public"]
ann, bob = _lib.account("pi_ann", MEMBER), _lib.account("pi_bob", MEMBER)
_lib.account("pi_none", ["index.browse"])
_lib.account("pi_mod", ["index.browse", "panel.access", "panel.images.view"])
as_ann, as_bob, as_none, as_mod = (_lib.Browser(BASE).member("pi_" + n) for n in ("ann", "bob", "none", "mod"))
owner, guest = _lib.Browser(BASE).sign_in(), _lib.Browser(BASE)
count = lambda: value("SELECT COUNT(*) FROM images")
there = lambda number: value("SELECT COUNT(*) FROM images WHERE id = ?", number) == 1

code, answer = as_none.upload("images", _lib.png(3))
check("a picture needs the right to pictures", code == 403 and answer.get("code") == "not_allowed" and count() == 0, (code, answer))
code, answer = as_ann.upload("images", _lib.png(3), csrf_token="")
check("… and the token", code == 403 and answer.get("code") == "csrf" and count() == 0, (code, answer))
code, answer = as_ann.upload("images", _lib.png(3))
check("with both it is kept", code == 200 and count() == 1, (code, answer))
first, address = answer["image"]["id"], answer["image"]["url"]

number, w, h, kind = re.search(r"i/(\d+)-(\d+)x(\d+)\.(\w+)$", address).groups()


def sees(browser):
    try:
        with browser.opener.open("%sapi.php?endpoint=image&id=%s&w=%s&h=%s&ext=%s" % (BASE, number, w, h, kind), timeout=30) as answer:
            return answer.headers.get("Content-Type", "").startswith("image/")
    except urllib.error.HTTPError as refused:
        return False if refused.code == 404 else refused.code


check("a picture nobody published is seen by its owner", sees(as_ann) is True, address)
check("… and by a moderator of pictures", sees(as_mod) is True)
check("… not by a stranger", sees(guest) is False, sees(guest))
check("… nor by another member", sees(as_bob) is False, sees(as_bob))

for endpoint in ("images", "user_images"):
    code, answer = as_bob.post(endpoint, {"op": "delete", "id": first})
    check("%s: another member's picture cannot be deleted" % endpoint, code == 404 and there(first), (code, answer))
    code, answer = as_ann.without_token(endpoint, {"op": "delete", "id": first})
    check("%s: deleting needs the token" % endpoint, code == 403 and there(first), (code, answer))
HASH = "a1" * 20
change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at) VALUES (?, 'In the index', 'done', NOW())", HASH)
code, answer = as_ann.post("content_submit", {"hash": HASH, "description": "Look: [img]%s[/img]" % address})
check("a description can show it", code == 200, (code, answer))
code, answer = owner.post("admin/wl_content", {"op": "approve", "kind": "idx", "id": value("SELECT id FROM hash_content WHERE info_hash = ?", HASH)})
check("… and be published", value("SELECT content_status FROM hash_content WHERE info_hash = ?", HASH) == "approved", (code, answer))
check("then everybody sees it", sees(guest) is True)
owner.post("admin/banned_add", {"input": HASH})
check("… until its torrent is banned, from that very moment", sees(guest) is False, sees(guest))
owner.post("admin/whitelist_unban", {"hash": HASH})
check("… and again when the ban is lifted", sees(guest) is True, sees(guest))
change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at) VALUES (?, 'In the index', 'done', NOW())", HASH)
code, answer = as_ann.post("images", {"op": "delete", "id": first})
check("a picture a published description shows is not deleted", code == 409 and answer.get("code") == "in_use" and there(first), (code, answer))
code, answer = as_ann.upload("images", _lib.png(5))
second = answer["image"]["id"]
code, answer = as_ann.post("images", {"op": "delete", "id": second})
check("one that nothing shows is", code == 200 and not there(second), (code, answer))
code, answer = owner.post("admin/image_action", {"op": "delete", "id": first})
check("the panel deletes any of them", code == 200 and not there(first), (code, answer))

code, answer = as_ann.upload("images", _lib.png(7))
third = answer["image"]["id"]
code, answer = as_bob.call("user_images&user=pi_ann")
check("a gallery its owner keeps private is not there for others", code == 404 and str(third) not in str(answer), (code, str(answer)[:200]))
change("UPDATE users SET images_public = 1 WHERE id = ?", ann)
code, answer = as_bob.call("user_images&user=pi_ann")
check("… once they share it, it is", code == 200 and answer.get("own") is False, (code, str(answer)[:200]))
code, answer = guest.call("user_images&user=pi_ann")
check("… for members", code == 404, (code, str(answer)[:200]))

_lib.account("pi_wl", ["index.browse", "panel.access", "panel.whitelist.view"])
_lib.account("pi_pm", ["index.browse", "panel.access", "panel.images.view", "panel.messages.view"])
as_wl, as_pm = _lib.Browser(BASE).member("pi_wl"), _lib.Browser(BASE).member("pi_pm")
change("DELETE FROM images")
settings(images_refs_built_at=1, images_swept_at=9999999999)
private = as_ann.upload("images", _lib.png(9))[1]["image"]
number, w, h, kind = re.search(r"i/(\d+)-(\d+)x(\d+)\.(\w+)$", private["url"]).groups()
check("a moderator of the whitelist does not open a picture nobody published", sees(as_wl) is False)
thread = change("INSERT INTO message_threads (u_low, u_high) VALUES (?, ?)", min(ann, bob), max(ann, bob))
message = change("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, ?, 'bbcode')", thread, ann, "[img]%s[/img]" % private["url"])
change("INSERT INTO image_refs (image_id, src, src_key) VALUES (?, 'pm', ?)", private["id"], message)
check("the person it was sent to sees it", sees(as_bob) is True)
check("a moderator of pictures does not", sees(as_mod) is False)
code, answer = as_mod.call("admin/images")
shown = answer["rows"][0]
check("… and the panel shows them an empty tile that says why", code == 200 and shown["locked"] and shown["url"] == shown["full_url"] == shown["name"] == "" and shown["bytes"] > 0, shown)
before = sees(as_pm)
change("INSERT INTO message_reports (message_id, thread_id, reporter_id, reported_user_id, reason, snapshot, snapshot_format) VALUES (?, ?, ?, ?, 'spam', ?, 'bbcode')", message, thread, bob, ann, "[img]%s[/img]" % private["url"])
check("who may read reported messages sees it once that message is reported", before is False and sees(as_pm) is True and as_pm.call("admin/images")[1]["rows"][0]["url"] == private["url"], before)
check("… and so does the owner of the site", sees(owner) is True)

OTHER = "a2" * 20
change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at) VALUES (?, 'Another', 'done', NOW())", OTHER)
code, answer = as_bob.post("content_submit", {"hash": OTHER, "description": "source: " + private["url"]})
check("a description that names it is refused when it is written", code == 400 and value("SELECT COUNT(*) FROM hash_content WHERE info_hash = ? AND description IS NOT NULL", OTHER) == 0, (code, answer))
change("DELETE FROM hash_content WHERE info_hash = ?", OTHER)
record = change("INSERT INTO hash_content (info_hash, description, description_format, content_status, content_user_id) VALUES (?, ?, 'bbcode', 'pending', ?)", OTHER, "source: " + private["url"], bob)
waiting = [r for r in owner.post("admin/wl_content", {"op": "list"})[1]["rows"] if r["id"] == record]
check("the queue says whose picture is in an older one", waiting and waiting[0]["strangers"] == ["pi_ann"] and "content_credits" not in waiting[0], waiting)
code, answer = owner.post("admin/wl_content", {"op": "approve", "kind": "idx", "id": record})
check("… and does not publish it", code == 409 and answer.get("code") == "private_picture" and "pi_ann" in answer["error"] and sees(guest) is False, (code, answer))

code, answer = owner.post("admin/save_settings", {"site_url": "ftp://pictures"})
check("the address of the site has to be one", code == 400, (code, answer))
code, answer = owner.post("admin/save_settings", {"site_url": "https://moved.example/t/", "confirm_password": _lib.ADMIN_PASS})
code, answer = owner.call("admin/images")
check("after another one is saved the Images page offers to change the texts", code == 200 and answer["readdress"] is True and BASE in value("SELECT value FROM settings WHERE `key` = 'images_bases_past'"), (code, answer))
code, answer = owner.post("admin/image_action", {"op": "readdress", "from": "pm:0"})
check("… and does", code == 200 and value("SELECT body FROM user_messages WHERE id = ?", message).startswith("[img]https://moved.example/t/i/"), (code, answer))
code, answer = as_mod.post("admin/image_action", {"op": "sweep"})
check("a clean-up is started only by who may delete pictures", code == 403, (code, answer))

try:
    guest.opener.open(BASE + "api.php?endpoint=image&id=999999&w=300&h=200&ext=webp", timeout=30)
    said = None
except urllib.error.HTTPError as refused:
    said = (refused.code, refused.headers.get("Content-Type"), refused.read().decode())
check("in the place of a deleted picture stands a sentence, not a broken one", said and said[0] == 404 and said[1].startswith("image/svg") and 'width="300"' in said[2], said)
code = 404
for tried in range(140):
    if code != 404:
        break
    try:
        guest.opener.open(BASE + "api.php?endpoint=image&id=%d&w=1&h=1&ext=webp" % (800000 + tried), timeout=30)
    except urllib.error.HTTPError as refused:
        code = refused.code
check("guessing addresses stops after a hundred and twenty tries a minute", code == 429 and tried > 100, (code, tried))
with guest.opener.open(BASE + "api.php?endpoint=user_avatar_default&l=A&c=1", timeout=30) as answer:
    check("an avatar is not for other sites to show", answer.headers.get("Cross-Origin-Resource-Policy") == "same-site")

change("DELETE FROM images WHERE user_id = ?", ann)
tabs = [as_ann] + [_lib.Browser(_lib.start_site()) for _ in range(2)]
for tab in tabs[1:]:
    tab.opener, tab.csrf = as_ann.opener, as_ann.csrf
done, pulse, here = [], [], value("SELECT DATABASE()")
change("LOCK TABLES image_blobs WRITE")
uploads = [threading.Thread(target=lambda i=i: done.append(tabs[i].upload("images", _lib.png(60 + i))[0]), daemon=True) for i in range(2)]
for one in uploads:
    one.start()
for _ in range(100):
    waiting = sum(1 for p in _lib.rows("SHOW FULL PROCESSLIST") if p["db"] == here and "image_blobs" in (p["Info"] or ""))
    if waiting == 2:
        break
    time.sleep(0.05)
session = _lib.php("foreach ($data as $id) { $f = @fopen((ini_get('session.save_path') ?: sys_get_temp_dir()) . '/sess_' . $id, 'r+');"
                   " if ($f) echo flock($f, LOCK_EX | LOCK_NB) ? 'free' : 'held'; }", [c.value for c in as_ann.cookies()])
asked = threading.Thread(target=lambda: pulse.append(tabs[2].call("user_pulse")), daemon=True)
asked.start()
asked.join(9)
meanwhile = list(pulse), list(done)
change("UNLOCK TABLES")
for one in uploads:
    one.join(60)
check("two pictures of one member are processed at the same time", waiting == 2, waiting)
check("… and do not hold this member's session meanwhile", session == "free", session)
check("… so the other pages they have open answer", meanwhile[0] and meanwhile[0][0][0] == 200 and meanwhile[0][0][1].get("success") is True and meanwhile[1] == [], meanwhile)
check("… and both are kept", done == [200, 200], done)

codes = [as_bob.upload("images", _lib.png(11 + n, 24))[0] for n in range(32)]
check("thirty pictures a minute pass and the next one waits", codes[:30] == [200] * 30 and 429 in codes[30:], codes)
_lib.finish()
