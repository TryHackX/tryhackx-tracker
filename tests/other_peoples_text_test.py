"""What somebody else wrote cannot act for its reader or tell anybody who reads it.  python tests/run.py other_peoples"""
import json
import re
import urllib.error
import urllib.request

import _lib
from _lib import check, change, settings, value

_lib.guard()
BASE = _lib.site()
settings(users_enabled=1, index_enabled=1, wl_allow_description=1, wl_content_review=0, antispam_enabled=0, rate_limit_user_login=1000, shout_enabled=1, shout_placement="page",
         shout_format="bbcode", pm_enabled=1, pm_who="all", languages_enabled="en,pl", site_url=BASE, index_info_enabled=1, desc_max_chars=500000, comments_enabled=1)
MEMBER = ["index.browse", "index.view", "content.submit", "content.view", "shout.view", "shout.post", "pm.send"]
ann, bob = _lib.account("op_ann", MEMBER), _lib.account("op_bob", MEMBER)
as_ann, as_bob = (_lib.Browser(BASE).member("op_" + n) for n in ("ann", "bob"))
owner, guest = _lib.Browser(BASE).sign_in(), _lib.Browser(BASE)
HASH = "c4" * 20
change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at) VALUES (?, 'In the index', 'done', NOW())", HASH)
PICTURE = "[img]https://pics.example/a.svg[/img]"


def asked_as(kind, browser, address):
    """The answer to what a browser asks when a page tells it to show that address as a picture or a sound."""
    try:
        with browser.opener.open(urllib.request.Request(BASE + address, headers={"Sec-Fetch-Dest": kind, "Sec-Fetch-Mode": "no-cors"}), timeout=30) as answer:
            return answer.status, answer.headers
    except urllib.error.HTTPError as refused:
        return refused.code, refused.headers


code, answer = as_ann.post("shout_post", {"body": "look " + PICTURE, "format": "bbcode"})
check("a line with a picture of another site is said", code == 200, (code, answer))
code, answer = as_bob.call("shout_list")
line = next((r["html"] for r in answer.get("rows", []) if "look" in r["html"]), "")
check("the room shows it as a link", "<img" not in line and 'href="https://pics.example/a.svg"' in line, answer)
_, html = as_bob.page("?action=shoutbox")
check("… and so does the page", "pics.example/a.svg" in html and 'src="https://pics.example' not in html)
code, answer = as_ann.post("richtext_preview", {"for": "shout", "text": "look " + PICTURE, "format": "bbcode"})
check("… and its preview, which still counts it as a picture", code == 200 and "<img" not in answer["html"] and answer["images"]["used"] == 1, (code, answer))

code, answer = as_ann.post("user_messages", {"op": "send", "to": "op_bob", "body": PICTURE, "format": "bbcode"})
unread = lambda: value("SELECT COUNT(*) FROM user_messages WHERE read_at IS NULL AND sender_id = ?", ann)
check("a message with a picture of another site is sent", code == 200 and unread() == 1, (code, answer, unread()))

threads = "api.php?endpoint=user_messages&with=op_ann"
for kind in ("image", "audio", "video"):
    code, _ = asked_as(kind, as_bob, threads)
    check("asked for as %s, a conversation does not open and stays unread" % kind, code == 404 and unread() == 1, (code, unread()))
code, headers = asked_as("image", as_bob, "?lang=pl")
check("… a page does not change the reader's language", code == 404 and "lang=" not in str(headers.get("Set-Cookie", "")), (code, headers))
code, headers = asked_as("image", as_bob, "?action=bridge&token=abc")
check("… nor sign them in as somebody else", code == 404 and not headers.get("Set-Cookie"), (code, headers))
check("… while what is a picture still comes", asked_as("image", as_bob, "api.php?endpoint=user_avatar_default&l=A&c=1")[0] == 200)
code, answer = as_bob.call("user_messages&with=op_ann")
bodies = " ".join(m["html"] for m in answer.get("rows", []))
check("opened by the reader it is read, and its picture is a link", code == 200 and unread() == 0 and "pics.example" in bodies and "<img" not in bodies, (code, answer))
code, answer = as_ann.post("richtext_preview", {"for": "message", "text": PICTURE, "format": "bbcode"})
check("… in the preview too", code == 200 and "<img" not in answer["html"] and 'class="rt-img-link"' in answer["html"], answer)

code, answer = as_ann.post("content_submit", {"hash": HASH, "description": "Look: " + PICTURE, "format": "bbcode"})
check("a description with a picture of another site is saved", code == 200 and value("SELECT content_status FROM hash_content WHERE info_hash = ?", HASH) == "approved", (code, answer))
shown = lambda browser=guest: browser.call("index_info&hash=" + HASH)[1].get("description_html", "")
change("UPDATE user_groups SET permissions = JSON_SET(permissions, '$.\"index.browse\"', true, '$.\"content.view\"', true) WHERE slug = 'guest'")
check("the reader gets a button that says whose server it is", "<img" not in shown(as_bob) and 'class="rt-img-ask"' in shown(as_bob) and "pics.example</span>" in shown(as_bob), shown(as_bob))
code, answer = owner.post("admin/save_settings", {"rt_image_hosts": "https://Pics.example/x, .files.example bad\"host"})
check("Settings keep clean names of hosts", value("SELECT value FROM settings WHERE `key` = 'rt_image_hosts'") == "pics.example, files.example", (code, answer))
check("… and a listed site's picture is shown at once", '<img class="rt-img"' in shown(as_bob), shown(as_bob))

settings(rate_limit_preview=7, rt_image_hosts="")
code, answer = as_bob.post("richtext_preview", {"for": "description", "text": "a " * 45000, "format": "bbcode"})
check("a long text previews", code == 200 and answer["length"] == 90000, (code, str(answer)[:200]))
code, answer = as_bob.post("richtext_preview", {"for": "description", "text": "a", "format": "bbcode"})
check("… and counts as five short ones, beside the two before it", code == 429, (code, str(answer)[:200]))

info = lambda: guest.page("?action=info&lang=en")[1]
said = {"button": "only when you press its button", "at once": "loaded from wherever its author put it", "play": "from youtube-nocookie.com", "thumb": "thumbnail of a YouTube video",
        "file": "straight from the server that holds it"}
points = lambda: sorted(k for k, words in said.items() if words in info())
check("the Info page says that a picture of another site waits for a press", points() == ["button"], points())
settings(rt_youtube="click", rt_foreign_images="show")
check("… that it does not, and that a video asks Google when it is played", points() == ["at once", "play"], points())
settings(rt_youtube="thumb", rt_foreign_images="link", rt_video_files=1)
check("… and that a thumbnail asks before that", points() == ["file", "play", "thumb"], points())

_lib.finish()
