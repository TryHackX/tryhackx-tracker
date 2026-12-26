"""A picture everybody may see becomes a file the web server sends itself, and stops being one the moment it is hidden, deleted or too much.  python tests/run.py picture_files"""
import os
import re
import urllib.error

import _lib
from _lib import change, check, finish, settings, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled=1, wl_allow_description=1, desc_max_images=10, wl_content_review=0, images_files_mb=200, images_refs_built_at=1, images_swept_at=9999999999, images_per_day=0, images_per_day_mb=0, images_quota_mb=0, antispam_enabled=0, rate_limit_user_login=1000)
BASE = _lib.site()
settings(site_url=BASE)
LOAD = "foreach (['usermedia', 'images', 'imagerefs', 'imageplaces', 'content', 'people', 'reports', 'comments', 'richtext', 'facts', 'thumbs'] as $f) require_once 'includes/' . $f . '.php'; $cfg = getSettings($db, true); "
ann = _lib.account("pf_ann", ["images.upload", "content.images", "content.submit", "content.view", "index.browse"])
as_ann, guest = _lib.Browser(BASE).member("pf_ann"), _lib.Browser(BASE)
folder = os.path.join(_lib.ROOT, "thumbs", "i")
kept = lambda: sorted(os.listdir(folder)) if os.path.isdir(folder) else []


def fetch(who, url, more=""):
    n, w, h, kind = re.search(r"i/(\d+)-(\d+)x(\d+)\.(\w+)$", url).groups()
    try:
        with who.opener.open(BASE + "api.php?endpoint=image&id=%s&w=%s&h=%s&ext=%s%s" % (n, w, h, kind, more)) as r:
            return r.status, r.read()
    except urllib.error.HTTPError as e:
        return e.code, b""


def described(n, *urls, status="approved"):
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, description, description_format, content_status, content_user_id) VALUES (?, 'T', 'web', '', '', ?, 'bbcode', ?, ?)", "%040x" % (0xf1000 + n), "".join("[img]%s[/img]" % u for u in urls), status, ann)
    row = value("SELECT id FROM whitelist WHERE info_hash = ?", "%040x" % (0xf1000 + n))
    _lib.php(LOAD + "imagesRefsTouch($db, $cfg, 'wl', '%d');" % row)
    return row


one, two, three = (as_ann.upload("images", _lib.png(20 + k, 1400), "p%d.png" % k)[1]["image"] for k in range(3))
name = lambda image, full=False: re.search(r"[^/]+$", image["full_url" if full else "url"]).group(0)
fetch(as_ann, one["url"])
fetch(guest, one["url"])
check("a picture nobody published has no file, whoever asks for it", kept() == [], kept())
row = described(1, one["url"], two["url"])
code, sent = fetch(guest, one["url"])
check("published and opened by a stranger, it is kept under the end of its address, byte for byte", code == 200 and kept() == [name(one)] and open(os.path.join(folder, name(one)), "rb").read() == sent, (code, kept()))
fetch(guest, two["url"], "&small=1")
fetch(guest, two["url"], "&full=1")
check("… a small copy and the original asked for under the other's address are not what the bare address gives", kept() == [name(one)], kept())
fetch(guest, two["full_url"])
check("… while the original has an address of its own", one["url"] == one["full_url"] or name(two, True) in kept(), (two, kept()))

change("UPDATE whitelist SET content_status = 'rejected' WHERE id = ?", row)
_lib.php(LOAD + "imagesRefsTouch($db, $cfg, 'wl', '%d');" % row)
check("the description turned down: the files go at once, and the site refuses the pictures", kept() == [] and fetch(guest, one["url"])[0] == 404 and kept() == [], kept())
change("UPDATE whitelist SET content_status = 'approved' WHERE id = ?", row)
_lib.php(LOAD + "imagesRefsTouch($db, $cfg, 'wl', '%d');" % row)
fetch(guest, one["url"])
back = kept()
_lib.php(LOAD + "imagesDelete($db, %d);" % one["id"])
check("published again it is a file again, deleted it is not", back == [name(one)] and kept() == [], (back, kept()))

fetch(guest, two["url"])
change("DELETE FROM whitelist WHERE id = ?", row)
change("UPDATE images SET checked_at = NOW() - INTERVAL 1 HOUR")
before = kept()
_lib.php(LOAD + "pictureFilesTick($db, $cfg);")
check("the janitor finds a file of a picture whose description is gone", before == [name(two)] and kept() == [], (before, kept()))
row = described(2, two["url"], three["url"])
fetch(guest, two["url"])
os.utime(os.path.join(folder, name(two)), (1, 1))
fetch(guest, three["url"])
open(os.path.join(folder, "5-1x1.webp.77.tmp"), "w").close()
os.utime(os.path.join(folder, "5-1x1.webp.77.tmp"), (1, 1))
with open(os.path.join(folder, name(three)), "ab") as f:
    f.truncate(1048576 - 10)
settings(images_files_mb=1)
_lib.php(LOAD + "pictureFilesTick($db, $cfg);")
check("past the space it is given the oldest goes, and what was left half written too", kept() == [name(three)], kept())
settings(images_files_mb=0)
_lib.php(LOAD + "pictureFilesTick($db, $cfg);")
fetch(guest, two["url"])
check("switched off, there are none and none is made", kept() == [], kept())
settings(images_files_mb=200)
change("UPDATE images SET public_at = NULL WHERE id = ?", two["id"])
_lib.php(LOAD + "pictureFileKeep($db, $cfg, %d, '%s', 'x');" % (two["id"], name(two)))
check("one hidden while its file was being written does not keep it", kept() == [], kept())

rules = [line.strip() for line in open(os.path.join(_lib.ROOT, ".htaccess"), encoding="utf-8") if line.startswith("Rewrite")]
at = next(k for k, line in enumerate(rules) if line.endswith("thumbs/i/$1 [L]"))
pattern = re.compile(rules[at].split()[1])
check("the rule gives the file only for the bare address, before the one that asks the site", rules[at - 3] == "RewriteCond %{QUERY_STRING} ^$" and rules[at - 1].endswith("thumbs/i/$1 -f") and pattern.match("i/" + name(two))
      and not pattern.match("i/../config/hash.txt") and any("endpoint=image" in line for line in rules[at + 1:]) and not any("endpoint=image" in line for line in rules[:at]), rules[at - 3:at + 1])
finish()
