"""Languages, the home page, icon packages and partners' descriptions: what the panel says it did, it did.  python tests/run.py panel_look"""
import http.server
import json
import os
import re
import threading

import _lib
from _lib import check, change, rows, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, admin_reauth_max_attempts=20)
BASE = _lib.site()
owner, guest = _lib.Browser(BASE).sign_in(), _lib.Browser(BASE)
setting = lambda name: value("SELECT value FROM settings WHERE `key` = ?", name)


def dictionary(code):
    path = os.path.join(_lib.ROOT, "lang", code + ".php")
    if not os.path.isfile(path):
        return ""
    with open(path, encoding="utf-8") as f:
        return f.read()


polish = dictionary("pl")
code, answer = owner.post("admin/languages", {"op": "upload", "code": "pl", "strings": {"nav.home": "Dom"}})
check("a file cannot replace a language that comes with the site", code == 400 and dictionary("pl") == polish, (code, str(answer)[:200]))
code, answer = owner.post("admin/languages", {"op": "upload", "code": "de", "strings": {"nav.home": "Startseite", "nav.info": "<img src=x onerror=alert(1)>"}})
check("a new one is kept, without the text that carries a script", code == 200 and answer.get("dropped") == ["nav.info"]
      and "Startseite" in dictionary("de") and "onerror" not in dictionary("de"), (code, answer))
ann = _lib.account("pl_ann")
as_ann = _lib.Browser(BASE).member("pl_ann")
language = lambda: value("SELECT language FROM users WHERE id = ?", ann)
code, answer = as_ann.post("user_language", {"language": "xx"})
check("an account cannot choose a language that is not there", code == 400 and language() is None, (code, answer))
owner.post("admin/languages", {"op": "toggle", "code": "de", "scope": "enabled", "enabled": True})
code, answer = as_ann.post("user_language", {"language": "de"})
check("… one that is there it can", code == 200 and language() == "de", (code, answer))
settings(default_language="de")
code, answer = owner.post("admin/languages", {"op": "delete", "code": "de"})
check("a deleted language is nobody's any more: not the site's, not an account's", code == 200 and setting("default_language") == "en" and language() is None
      and dictionary("de") == "", (code, answer, setting("default_language"), language()))
for lang in ("pl", "en"):
    page = owner.page("?action=admin-audit&lang=" + lang)[1]
    check("the Log says it is in %s" % lang, re.search(r'<html[^>]* lang="%s"' % lang, page) is not None, page[:120])

settings(site_name="A site of <b>mine</b>", default_language="en")
page = _lib.Browser(BASE).page("")[1]
check("the first heading is the site's name", "<h1>A site of &lt;b&gt;mine&lt;/b&gt;</h1>" in page, re.findall(r"<h1.*?</h1>", page)[:2])
keys = json.loads(_lib.php("require_once 'includes/homelayout.php'; echo json_encode(homeSectionKeys());"))
mark = lambda: owner.call("admin/home_layout")[1]["mark"]
wanted = {"op": "save", "order": keys[::-1] + ["custom_1"], "hidden": [], "headings": {}, "tagline": "A line of the owner", "custom": [{"key": "custom_1", "label": "My own part"}]}
code, answer = owner.post("admin/home_layout", {**wanted, "mark": mark()})
stored = json.loads(setting("home_layout") or "{}")
check("Save the layout saves it", code == 200 and stored.get("order") == wanted["order"] and stored.get("tagline") == "A line of the owner", (code, answer, stored))
code, answer = owner.post("admin/page_content", {"page": "home:custom_1", "lang": "en", "op": "save", "format": "markdown", "body": "Words of my own part", "enabled": True})
mine = lambda: value("SELECT COUNT(*) FROM page_content WHERE page = 'home:custom_1'")
check("a part of my own has its text", code == 200 and mine() == 1, (code, answer))
code, answer = owner.post("admin/home_layout", {**wanted, "mark": mark(), "tagline": "Another line"})
check("saving again keeps that text", code == 200 and mine() == 1 and "Words of my own part" in _lib.Browser(BASE).page("")[1], (code, answer))
code, answer = owner.post("admin/home_layout", {**wanted, "mark": mark(), "order": keys, "custom": [], "removed": ["custom_1"]})
check("… taking the part away takes the text", code == 200 and mine() == 0, (code, answer))

PACK = "fa-free-6.7.2-0123abcd"
folder = os.path.join(_lib.ROOT, "config", "iconpacks", PACK)
os.makedirs(folder)
with open(os.path.join(folder, "manifest.json"), "w", encoding="utf-8") as f:
    json.dump({"format": 1, "id": PACK, "edition": "free", "version": "6.7.2", "styles": {}, "files": {}}, f)
code, answer = owner.post("admin/iconpacks", {"op": "activate", "id": PACK, "confirm_password": "wrong"})
check("an icon package is not switched on without the password", code == 403 and setting("fa_pack") != PACK, (code, str(answer)[:200]))
code, answer = owner.post("admin/iconpacks", {"op": "delete", "id": PACK, "confirm_password": "wrong"})
check("… nor deleted", code == 403 and os.path.isdir(folder), (code, str(answer)[:200]))
code, answer = owner.post("admin/iconpacks", {"op": "delete", "id": PACK, "confirm_password": _lib.ADMIN_PASS})
check("… with it it goes", code == 200 and not os.path.isdir(folder), (code, str(answer)[:200]))

settings(api_enabled=1, wl_allow_description=1, tracker_mode="whitelist", whitelist_path=os.path.join(_lib.FILES, "whitelist").replace("\\", "/"))
keys = json.loads(_lib.php("$o = []; foreach (['whitelist', 'users'] as $s) { $c = apiClientCreate($db, 'pl-' . $s, $s); $o[$s] = $c['key_id'] . '.' . $c['secret']; }"
                           " $db->exec(\"UPDATE api_clients SET describe_mode = 'publish' WHERE label LIKE 'pl-%'\"); echo json_encode($o);"))
GOOD, BAD, LAST = "a1" * 20, "b2" * 20, "c3" * 20
for one in (GOOD, BAD, LAST):
    change("INSERT INTO whitelist (info_hash, name, source, api_client_id, ip, ip_bucket)"
           " SELECT ?, 'From the forum', 'api', id, '', '' FROM api_clients WHERE label = 'pl-whitelist'", one)
_lib.php("$db->exec(\"CREATE TRIGGER pl_bad BEFORE INSERT ON forum_descs FOR EACH ROW IF NEW.info_hash = '" + BAD + "' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'broken row'; END IF\");")
topics = [{"discussion_id": n, "post_id": n, "url": "https://forum.example.org/d/%d" % n, "author": {"id": "7", "name": "Writer"}, "content": "Words number %d" % n, "hashes": [one]}
          for n, one in enumerate((GOOD, BAD, LAST), 1)]
send = lambda key: guest.call("v1/whitelist/describe", "POST", {"topics": topics}, {"Authorization": "Bearer " + key})
code, answer = send(keys["users"])
check("a key for accounts sends no descriptions", code == 403 and value("SELECT COUNT(*) FROM forum_descs") == 0, (code, answer))
code, answer = send(keys["whitelist"])
kept = [r["info_hash"] for r in rows("SELECT info_hash FROM forum_descs ORDER BY info_hash")]
check("one torrent that fails does not stop the others", code == 200 and kept == [GOOD, LAST] and answer["summary"]["error"] == 1, (code, str(answer)[:600], kept))


class Elsewhere(http.server.BaseHTTPRequestHandler):
    asked = []

    def do_GET(self):
        self.asked.append(self.path)
        self.send_response(302 if self.path == "/moved.png" else 200)
        if self.path == "/moved.png":
            self.send_header("Location", "/secret.png")
        else:
            self.send_header("Content-Type", "image/png")
        self.end_headers()
        if self.path != "/moved.png":
            self.wfile.write(_lib.png(3))

    def log_message(self, *args):
        pass


server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Elsewhere)
threading.Thread(target=server.serve_forever, daemon=True).start()
port = server.server_address[1]
fetched = lambda path: json.loads(_lib.php("require_once 'includes/images.php'; $r = imagesRemoteGet('http://127.0.0.1:" + str(port) + path + "', '127.0.0.1', " + str(port) + ", '127.0.0.1', 100000);"
                                           " $r['bytes'] = strlen((string)($r['bytes'] ?? '')); echo json_encode($r);"))
here, moved = fetched("/plain.png"), fetched("/moved.png")
check("a picture is fetched from its own address", here["ok"] is True and here["bytes"] > 100, here)
check("… and never from where that address sends", moved["ok"] is False and "/secret.png" not in Elsewhere.asked, (moved, Elsewhere.asked))
server.shutdown()
_lib.finish()
