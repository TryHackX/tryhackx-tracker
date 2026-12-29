"""A tile gets a small picture, one that has not changed is not read again, and a private one stays private.  python tests/run.py picture_sizes"""
import re
import urllib.error
import urllib.request

import _lib
from _lib import change, check, php, settings, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, profiles_enabled=1, images_gallery_enabled=1, wl_allow_description=1, antispam_enabled=0, users_require_email_verify=1, user_avatars_enabled=1, avatars_enabled=1)
BASE = _lib.site()
MEMBER = ["index.browse", "content.images", "content.submit", "content.view", "favourites.view_others", "images.public", "profile.avatar"]
ANN = _lib.account("ps_ann", MEMBER)
_lib.account("ps_bob", MEMBER)
ann, bob, guest = _lib.Browser(BASE).member("ps_ann"), _lib.Browser(BASE).member("ps_bob"), _lib.Browser(BASE)
asked = _lib.count_questions()

DRAW = """
$draw = static function (int $w, int $h, string $as, int $seed = 1): string {
    mt_srand($seed);
    $im = imagecreatetruecolor($w, $h);
    for ($i = 0; $i < 300; $i++) imagefilledellipse($im, mt_rand(0, $w), mt_rand(0, $h), mt_rand(5, 120), mt_rand(5, 120), imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
    ob_start(); $as === 'gif' ? imagegif($im) : imagepng($im); return (string)ob_get_clean();
};
$animated = static function (int $w, int $h) use ($draw): string {
    $a = $draw($w, $h, 'gif', 2);
    $from = 13 + 3 * (2 << (ord($a[10]) & 7));
    $frame = "\\x21\\xF9\\x04\\x04\\x0A\\x00\\x00\\x00" . substr($a, strpos($a, "\\x2C", $from), -1);
    return 'GIF89a' . substr($a, 6, $from - 6) . "\\x21\\xFF\\x0BNETSCAPE2.0\\x03\\x01\\x00\\x00\\x00" . $frame . $frame . "\\x3B";
};
"""


def keep(call, name, source="upload"):
    """Puts a picture up for ann the way the site does; its row as the lists give it."""
    import json
    return json.loads(php("foreach (['richtext', 'content', 'usermedia', 'images', 'imagerefs', 'imageplaces'] as $f) if (is_file(\"includes/$f.php\")) require_once \"includes/$f.php\";" + DRAW + """
$r = imagesStore($db, $cfg, %d, %s, '%s', '%s');
echo json_encode(empty($r['ok']) ? $r : imagesRowOut(['site_url' => %s] + $cfg, $r['row']));""" % (ANN, call, name, source, json.dumps(BASE))))


def get(browser, address, etag=None):
    address = re.sub(r"i/(\d+)-(\d+)x(\d+)\.(\w+)$", r"api.php?endpoint=image&id=\1&w=\2&h=\3&ext=\4", address)
    ask = urllib.request.Request(address, headers={"If-None-Match": etag} if etag else {})
    try:
        with browser.opener.open(ask, timeout=30) as answer:
            return answer.status, dict(answer.headers), answer.read()
    except urllib.error.HTTPError as other:
        return other.code, dict(other.headers), other.read()


def size(webp):
    if webp[12:16] == b"VP8X":
        return int.from_bytes(webp[24:27], "little") + 1, int.from_bytes(webp[27:30], "little") + 1
    return (int.from_bytes(webp[26:28], "little") & 0x3fff, int.from_bytes(webp[28:30], "little") & 0x3fff) if webp[12:16] == b"VP8 " else None


of = lambda questions, words: [q for q in questions if words in q]

big = keep("$draw(1800, 1200, 'png')", "big")
check("a list gives a tile its own address", big["thumb_url"] != big["url"] and "small=1" in big["thumb_url"], big)
code, head, small = get(ann, big["thumb_url"])
_, _, page = get(ann, big["url"])
check("… where there is a small copy of the picture", code == 200 and head["Content-Type"] == "image/webp" and size(small) == (240, 160) and len(small) * 4 < len(page), (code, head, size(small), len(small), len(page)))

for name, address in (("the small copy", big["thumb_url"]), ("the one on the page", big["url"]), ("the full one", big["full_url"])):
    _, head, _ = get(ann, address)
    seen = {}
    got = asked(lambda: seen.update(a=get(ann, address, head["ETag"])))
    read = [q for q in got if re.search(r"SELECT (COALESCE\()?data_(page|full)", q)]
    check("%s: nothing is sent and the picture is not read" % name, seen["a"][0] == 304 and seen["a"][2] == b"" and not read, (seen["a"][0], read))
    check("… a private one is asked about each time and kept by nobody else", head["Cache-Control"] == "private, no-cache", head["Cache-Control"])
    check("… and a stranger who knows its mark learns nothing", get(guest, address, head["ETag"])[0] == 404 and get(bob, address, head["ETag"])[0] == 404)
    check("… nor does another mark hide a change", get(ann, address, '"something-else"')[0] == 200)

HASH = "a2" * 20
change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at) VALUES (?, 'In the index', 'done', NOW())", HASH)
settings(site_url=BASE)
code, answer = ann.post("content_submit", {"hash": HASH, "description": "Look: [img]%s[/img]" % big["url"]})
code, answer = _lib.Browser(BASE).sign_in().post("admin/wl_content", {"op": "approve", "kind": "idx", "id": value("SELECT id FROM hash_content WHERE info_hash = ?", HASH)})
_, head, _ = get(guest, big["thumb_url"])
seen = {}
got = asked(lambda: seen.update(a=get(guest, big["thumb_url"], head["ETag"])))
check("published, anybody sees it and keeps it for a day", head["Cache-Control"] == "public, max-age=86400" and seen["a"][0] == 304, (head, seen["a"][0], answer))

tiny = keep("$draw(200, 120, 'png', 5)", "tiny")
check("a picture smaller than a tile is its own small copy", tiny["thumb_url"] == tiny["url"] and value("SELECT data_thumb FROM image_blobs b JOIN images i ON i.blob_sha = b.sha256 WHERE i.id = ?", tiny["id"]) == "", tiny)
moving = keep("$animated(300, 200)", "moving")
code, head, still = get(ann, moving["thumb_url"])
check("an animation stands still in a tile", moving["animated"] and moving["url"].endswith(".gif") and head["Content-Type"] == "image/webp" and size(still) == (240, 160), (moving, head, size(still)))

change("UPDATE image_blobs SET data_thumb = NULL")
code, head, got = get(ann, big["thumb_url"])
check("until its turn comes an old picture is shown as it was", code == 200 and got == page and head["ETag"] == get(ann, big["url"])[1]["ETag"], (code, len(got), len(page)))
TICK = "foreach (['richtext', 'content', 'usermedia', 'images', 'imagerefs', 'imageplaces'] as $f) require_once \"includes/$f.php\";"
held = php(TICK + """
$cfg['media_decode_max'] = '1';
$h = fopen('config/media_decode_1.lock', 'c'); flock($h, LOCK_EX);
echo imagesTilesTick($db, $cfg), '|', getSettings($db, true)['images_tiles_at'] ?? '';""")
check("no place to decode: it waits for the next minute and marks nothing", held == "0|" and value("SELECT COUNT(*) FROM image_blobs WHERE data_thumb IS NOT NULL") == 0, held)
broken = keep("$draw(700, 500, 'png', 7)", "broken")
change("UPDATE image_blobs b JOIN images i ON i.blob_sha = b.sha256 SET b.data_thumb = NULL, b.data_page = 'nothing a decoder knows' WHERE i.id = ?", broken["id"])
steps = php(TICK + """
$made = [];
do { $made[] = imagesTilesTick($db, $cfg, 0.0); $cfg = getSettings($db, true); } while (($cfg['images_tiles_at'] ?? '') !== 'done' && count($made) < 20);
echo json_encode($made);""")
check("it can be stopped after any picture and goes on from there", steps == "[1,1,1,0]", steps)
_, head, got = get(ann, big["thumb_url"], '"%s"' % head["ETag"].strip('"'))
check("… and the tile gets its small copy", size(got) == (240, 160) and head["ETag"].endswith('-small"'), (size(got), head))
check("one that cannot be read is marked and does not stop the rest", value("SELECT data_thumb FROM image_blobs b JOIN images i ON i.blob_sha = b.sha256 WHERE i.id = ?", broken["id"]) == "")
check("done once, it asks nothing more", php(TICK + "echo imagesTilesTick($db, $cfg);") == "0" and value("SELECT value FROM settings WHERE `key` = 'images_tiles_at'") == "done")

php(TICK + DRAW + "userAvatarStore($db, $cfg, %d, $draw(400, 400, 'png', 9), 50, 50, 1);" % ANN)
address = BASE + "api.php?endpoint=user_media&h=%s&s=128" % value("SELECT avatar_sha FROM users WHERE id = ?", ANN)[:16]
code, head, body = get(guest, address)
seen = {}
got = asked(lambda: seen.update(a=get(guest, address, head.get("ETag"))))
check("a member's picture that has not changed is not read either", code == 200 and len(body) > 100 and seen["a"][0] == 304 and not of(got, "SELECT data FROM user_media"), (code, seen["a"][0], of(got, "user_media")))
_lib.finish()
