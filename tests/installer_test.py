"""The web installer on a database that already holds a tracker, on a new one, and when something is in its way.
python tests/installer_test.py"""
import atexit
import http.cookiejar
import json
import os
import re
import stat
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

import _lib
from _lib import ADMIN_PASS, PHP, ROOT, change, check, finish, php, rows, settings, site, value

BASE = site()
CONFIG = os.path.join(ROOT, "config")
LOCK = os.path.join(CONFIG, "installed.lock")
NEW_PASS = "Another-pass-7Q!"


class Stay(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *_args):
        return None


class Installer:
    def __init__(self, base):
        self.base = base
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), Stay())

    def step(self, query, fields=None):
        data = urllib.parse.urlencode(fields).encode() if fields is not None else None
        try:
            with self.opener.open(urllib.request.Request(self.base + "install.php?" + query, data=data), timeout=300) as answer:
                return answer.status, "", answer.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as answer:
            return answer.code, answer.headers.get("Location", ""), answer.read().decode("utf-8", "replace")


def words(html):
    return re.sub(r"<style.*?</style>|<[^>]+>|\s+", " ", html, flags=re.S)


def serve(*options):
    port = _lib.free_port()
    server = subprocess.Popen([PHP, *options, "-S", "127.0.0.1:%d" % port, "-t", ROOT], cwd=ROOT, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    atexit.register(server.kill)
    there = Installer("http://127.0.0.1:%d/" % port)
    for _ in range(100):
        try:
            there.step("step=1")
            return there
        except OSError:
            time.sleep(0.1)
    _lib.stop(1, "the server for the installer never answered")


where = json.loads(php("echo json_encode([$db->query('SELECT DATABASE()')->fetchColumn(), $db->query('SELECT @@port')->fetchColumn()]);"))
at = {"db_host": "127.0.0.1;port=%s" % where[1], "db_name": where[0], "db_user": os.environ.get("TRACKER_DB_USER", "root"), "db_pass": os.environ.get("TRACKER_DB_PASS", "")}
site_form = {"admin_user": "admin", "admin_pass": NEW_PASS, "admin_pass2": NEW_PASS, "site_name": "Second Tracker", "site_url": BASE.rstrip("/"),
             "site_email": "second@example.org", "mail_from_email": "", "announce_url": "", "announce_url_https": "", "captcha_provider": "recaptcha",
             "captcha_site_key": "", "captcha_secret": "", "blacklist_path": "/tmp/blacklist"}

stranger = Installer(BASE)
code, to, html = stranger.step("step=1")
check("an installed site refuses the installer", "Already Installed" in html and code == 200, html[:200])
stranger.step("step=4&cleanup=1", {})
check("a stranger cannot delete install.php", os.path.isfile(os.path.join(ROOT, "install.php")) and "Already Installed" in stranger.step("step=4")[2])

settings(tracker_mode="whitelist", index_max_rows="6000000", site_name="My Tracker", index_enabled="1", terms_text="Our own terms")
secret = value("SELECT `value` FROM settings WHERE `key` = 'hmac_secret'")
kept = rows("SELECT `key`, `value` FROM settings ORDER BY `key`")
owner = value("SELECT `value` FROM settings WHERE `key` = 'owner_user_id'")
os.remove(LOCK)
os.remove(os.path.join(CONFIG, "hash.txt"))
owner_way = Installer(BASE)
code, to, _ = owner_way.step("step=2", at)
code, _, html = owner_way.step("step=3")
check("the installer knows a database that already holds a tracker and offers only the files of config/",
      "already holds a tracker" in html and "My Tracker" in html and "site_url" not in html and "Use another database" in html, words(html)[:300])
code, to, html = owner_way.step("step=3", {"admin_pass": "short", "admin_pass2": "short"})
check("… it asks for a password that is good enough", "at least 10 characters" in html and not os.path.isfile(LOCK), words(html)[:300])
code, to, html = owner_way.step("step=3", {**site_form})
check("… and writes them", code in (302, 303) and "step=4" in to and os.path.isfile(LOCK) and os.path.isfile(os.path.join(CONFIG, "hash.txt")), "%s %s %s" % (code, to, words(html)[:300]))
now = rows("SELECT `key`, `value` FROM settings ORDER BY `key`")
check("no setting has changed, the secret of old links neither", now == kept and secret == value("SELECT `value` FROM settings WHERE `key` = 'hmac_secret'"),
      [a for a in now if a not in kept][:5])
fits = php("$h = $db->query('SELECT pass_hash FROM users WHERE id = %d')->fetchColumn(); echo (int)password_verify($data[0], $h), (int)password_verify($data[1], $h),"
           " (int)password_verify($data[0], trim(file_get_contents('config/hash.txt')));" % int(owner), [NEW_PASS, ADMIN_PASS])
check("the new password opens the panel and the owner's account, the old one does not", fits == "101", fits)

code, _, html = owner_way.step("step=4")
check("the last page says that it is done", code == 200 and "Installation Complete" in html and "Delete install.php" in html, words(html)[:200])
check("… to the one who did it, and to nobody else", "Already Installed" in Installer(BASE).step("step=4")[2])
if os.name != "nt":
    modes = {f: oct(stat.S_IMODE(os.stat(os.path.join(CONFIG, f)).st_mode)) for f in ("database.php", "hash.txt", "installed.lock")}
    check("only the site's account reads the files with passwords", set(modes.values()) == {"0o600"}, modes)

os.remove(LOCK)
fresh = at["db_name"] + "_install"
at_new = {**at, "db_name": fresh}
change("DROP DATABASE IF EXISTS `%s`" % fresh)
try:
    way = serve("-d", "date.timezone=Pacific/Honolulu")
    check("the settings are not shown before the database is known", way.step("step=3")[1].endswith("step=2"))
    check("the last page is not shown to somebody who has installed nothing", way.step("step=4")[1].endswith("step=1"))
    code, to, _ = way.step("step=2", at_new)
    check("step 2 makes the tables", code in (302, 303) and "step=3" in to, to)

    away = CONFIG + "-away"
    for name in ("database.php", "hash.txt"):
        os.remove(os.path.join(CONFIG, name))
        os.mkdir(os.path.join(CONFIG, name))
    code, to, html = way.step("step=3", site_form)
    check("a file that cannot be written stops the installation and is named", "step=4" not in to and "could not be written" in html and not os.path.isfile(LOCK), words(html)[:400])
    for name in ("database.php", "hash.txt"):
        os.rmdir(os.path.join(CONFIG, name))
    code, to, html = way.step("step=3", site_form)
    check("sent again it goes through", code in (302, 303) and "step=4" in to, words(html)[:400])
    seen = json.loads(php("$d = new PDO($data[0], $data[1], $data[2], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true]); $d->exec(\"SET time_zone = '-10:00'\");"
                          "$one = fn($q) => $d->query($q)->fetchColumn();"
                          "echo json_encode([$one('SELECT COUNT(*) FROM tags'), $one('SELECT COUNT(*) FROM tag_categories'), $one(\"SELECT `value` FROM settings WHERE `key` = 'site_name'\"),"
                          "$one(\"SELECT COUNT(*) FROM user_group_members m JOIN user_groups g ON g.id = m.group_id AND g.slug = 'admin' WHERE m.granted_at <= NOW()\")]);",
                          ["mysql:host=127.0.0.1;port=%s;dbname=%s" % (where[1], fresh), at["db_user"], at["db_pass"]]))
    check("a new site has its tags and their categories", int(seen[0]) >= 37 and int(seen[1]) >= 12 and seen[2] == "Second Tracker", seen)
    check("its owner is an administrator at once, also where PHP and the database live in different time zones", seen[3] == "1", seen)
finally:
    change("DROP DATABASE IF EXISTS `%s`" % fresh)

if os.path.isfile(LOCK):
    os.remove(LOCK)
listed = subprocess.run([PHP, "-n", "-m"], capture_output=True, text=True).stdout.lower().split()
if "curl" in listed:
    _lib.skip("the first page on a bare PHP", "curl is built into this PHP")
else:
    poor = serve("-n", "-d", "session.save_path=" + _lib.FILES.replace("\\", "/"))
    html = poor.step("step=1")[2]
    check("without curl and gd the first page names them and does not let anybody go on", "Missing: " in html and "curl" in html.split("Missing: ")[1] and "Start Installation" not in html, words(html)[:500])
    check("… not by the address either", poor.step("step=2")[1].endswith("step=1"))

finish()
