"""What a member keeps to themselves stays theirs: favourites, uploads, covers and lists.  python tests/run.py profile_privacy"""
import json
import os

import _lib
from _lib import check, change, rows, settings, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, profiles_enabled=1, fav_enabled=1, fav_public_enabled=1, wl_submitter_public=1, lists_enabled=1,
         lists_public_enabled=1, lists_max_items=10, covers_enabled=1, tracker_mode="whitelist", rate_limit_user_login=1000,
         whitelist_path=os.path.join(_lib.FILES, "whitelist").replace("\\", "/"))
BASE = _lib.site()
MAY = ["index.browse", "index.magnet", "whitelist.view", "favourites.use", "favourites.view_others", "favourites.public", "uploads.public", "lists.use", "lists.public", "profile.cover"]
ann = _lib.account("pp_ann", MAY)
bob = _lib.account("pp_bob", MAY)
sly = _lib.account("pp_sly", ["index.browse", "favourites.use", "lists.use"])
as_ann, as_bob, as_sly = (_lib.Browser(BASE).member("pp_" + n) for n in ("ann", "bob", "sly"))
HASHES = ["%02x" % n * 20 for n in range(1, 14)]
for one in HASHES:
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at) VALUES (?, ?, 'done', NOW())", one, "Torrent " + one[:2])
A, B = HASHES[0], HASHES[1]

stars = lambda user: value("SELECT COUNT(*) FROM user_favourites WHERE user_id = ?", user)
code, answer = as_ann.without_token("user_favourites", {"op": "add", "hash": A})
check("the star needs the token", code == 403 and stars(ann) == 0, (code, answer))
for browser in (as_ann, as_sly):
    code, answer = browser.post("user_favourites", {"op": "add", "hash": A})
check("… with it the torrent is kept", code == 200 and stars(ann) == 1 and stars(sly) == 1, (code, answer))
page = lambda name: as_bob.page("?action=u&name=" + name)[1]
code, answer = as_bob.call("user_favourites&user=pp_ann")
check("favourites nobody shared are not there for others", code == 404 and A not in json.dumps(answer), (code, answer))
check("… nor is their place on the profile", 'id="profile-fav"' not in page("pp_ann") and 'data-fav="0"' in page("pp_ann"))
change("UPDATE users SET fav_public = 1 WHERE id IN (?, ?)", ann, sly)
code, answer = as_bob.call("user_favourites&user=pp_ann")
check("shared, they are", code == 200 and [r["info_hash"] for r in answer["rows"]] == [A], (code, str(answer)[:200]))
check("… on the profile too", 'id="profile-fav"' in page("pp_ann"))
code, answer = as_bob.call("user_favourites&user=pp_sly")
check("the tick alone does not share them when the group may not", code == 404 and A not in json.dumps(answer), (code, answer))
check("… and the profile says the same", 'id="profile-fav"' not in page("pp_sly"))

for one, by, public in ((A, ann, 0), (B, ann, 1), (HASHES[2], sly, 1)):
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, submitter_id, submitter_public) VALUES (?, ?, 'web', '', '', ?, ?)", one, "Torrent " + one[:2], by, public)
signed = lambda one: value("SELECT submitter_public FROM whitelist WHERE info_hash = ?", one)
code, answer = as_bob.call("user_uploads&user=pp_ann")
check("a profile lists only what its owner signs", code == 200 and [r["info_hash"] for r in answer["rows"]] == [B], (code, str(answer)[:300]))
code, answer = as_bob.post("user_uploads", {"op": "visibility", "hash": A, "value": True})
check("nobody else can sign it for them", code == 404 and signed(A) == 0, (code, answer))
code, answer = as_ann.post("user_uploads", {"op": "visibility", "hash": A, "value": True})
check("… the owner can", code == 200 and signed(A) == 1, (code, answer))
code, answer = as_bob.call("user_uploads&user=pp_sly")
check("a group that may not sign shows nothing", code == 404 and HASHES[2] not in json.dumps(answer), (code, answer))

cover = lambda user: value("SELECT cover_sha FROM users WHERE id = ?", user)
code, answer = as_sly.upload("user_cover", _lib.png(3, 200), x="50", y="50", zoom="1")
check("a cover needs the right to one", code == 403 and answer.get("error") == "no_permission" and not cover(sly), (code, answer))
code, answer = as_ann.upload("user_cover", _lib.png(3, 200), x="50", y="50", zoom="1")
check("… with it the cover is kept", code == 200 and bool(cover(ann)), (code, str(answer)[:300]))

code, answer = as_ann.post("user_lists", {"op": "create", "name": "Mine"})
mine = value("SELECT id FROM user_lists WHERE user_id = ?", ann)
held = lambda: [r["info_hash"] for r in rows("SELECT info_hash FROM user_list_items WHERE list_id = ? ORDER BY id", mine)]
code, answer = as_bob.post("user_list_items", {"list": mine, "op": "add", "hash": A})
check("nobody else adds to a list", code == 404 and held() == [], (code, answer))
code, answer = as_ann.without_token("user_list_items", {"list": mine, "op": "add", "hash": A})
check("adding needs the token", code == 403 and held() == [], (code, answer))
change("INSERT INTO banned_hashes (info_hash, reason, source) VALUES (?, 'test', 'admin')", HASHES[12])
code, answer = as_ann.post("user_list_items", {"list": mine, "op": "add", "hash": HASHES[12]})
check("a banned torrent is not collected", code == 409 and answer.get("error") == "hash_blocked" and held() == [], (code, answer))
codes = [as_ann.post("user_list_items", {"list": mine, "op": "add", "hash": one})[0] for one in HASHES[:11]]
check("a list holds as many as the site allows and not one more", codes == [200] * 10 + [409] and held() == HASHES[:10], codes)
_lib.finish()
