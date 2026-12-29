import atexit
import email
import email.policy
import http.cookiejar
import json
import os
import re
import secrets
import shutil
import socket
import struct
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import zlib

for _stream in (sys.stdout, sys.stderr):
    _stream.reconfigure(encoding="utf-8", errors="replace")

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PHP = os.environ.get("PHP") or "php"
FILES = os.environ.get("TEST_FILES", "")
if not FILES:
    FILES = tempfile.mkdtemp(prefix="tracker-files-")
    atexit.register(shutil.rmtree, FILES, ignore_errors=True)
ADMIN_USER = os.environ.get("SMOKE_ADMIN_USER", "admin")
ADMIN_PASS = os.environ.get("SMOKE_ADMIN_PASS", "admin123")
MEMBER_PASS = "Member-" + secrets.token_hex(4) + "-7Q"
_seen = {"checks": 0, "failed": 0}


def stop(code, why):
    print(why, file=sys.stderr)
    sys.exit(code)


def check(name, ok, info=""):
    _seen["checks"] += 1
    _seen["failed"] += not ok
    print(("PASS " if ok else "FAIL ") + name + ("" if ok or info in ("", None) else "  -> " + str(info)[:400]))
    return bool(ok)


def skip(name, why):
    print("SKIP %s  -> %s" % (name, why))


def finish():
    print("\n%d checks, %d failed" % (_seen["checks"], _seen["failed"]))
    sys.exit(1 if _seen["failed"] else 0)


def free_port():
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        return probe.getsockname()[1]


def is_test_database(name):
    return re.search(r"(?:^|_)(?:test|lane)\d*(?:_|$)", name) is not None


def guard():
    config = os.path.join(ROOT, "config", "database.php")
    if not os.path.isfile(config):
        stop(77, "SKIP no config/database.php here: python tests/run.py makes a copy of the site with a database of its own")
    asked = subprocess.run([PHP, "-d", "display_errors=0", "-r",
                            "require 'config/database.php'; echo getDb()->query('SELECT DATABASE()')->fetchColumn();"],
                           cwd=ROOT, capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=60)
    name = asked.stdout.strip()
    if asked.returncode != 0 or not name:
        stop(77, "SKIP the database does not answer")
    if not is_test_database(name):
        stop(2, 'The database "%s" is not a test database (its name needs test or lane in it), so nothing runs here.' % name)
    return name


def start_site(root=ROOT, port=None, log=""):
    """A site of the test's own; with a file, what PHP has to say goes there."""
    port = port or free_port()
    server = subprocess.Popen([PHP, "-d", "display_errors=1", "-d", "opcache.revalidate_freq=0", *(["-d", "error_log=" + log] if log else []), "-S", "127.0.0.1:%d" % port, "-t", root], cwd=root,
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

    def close():
        server.terminate()
        try:
            server.wait(timeout=10)
        except subprocess.TimeoutExpired:
            server.kill()

    atexit.register(close)
    base = "http://127.0.0.1:%d/" % port
    for _ in range(100):
        if server.poll() is not None:
            stop(1, "the built-in PHP server stopped at once")
        try:
            urllib.request.urlopen(base + "robots.txt", timeout=2).close()
            return base
        except urllib.error.HTTPError:
            return base
        except OSError:
            time.sleep(0.1)
    stop(1, "the built-in PHP server never answered")


def site():
    given = os.environ.get("SMOKE_BASE", "")
    return given.rstrip("/") + "/" if given else start_site()


BOOT = ("if (getenv('TEST_TRACE')) require_once 'tests/_trace.php'; require 'includes/bootstrap.php'; siteLoad();"
        "function twofaCodeAt($secret, $at) { return twofaHotp(twofaBase32Decode($secret), intdiv($at, TWOFA_PERIOD)); }"
        "$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg); $data = json_decode((string)stream_get_contents(STDIN), true);")


def php(code, data=None):
    done = subprocess.run([PHP, "-d", "display_errors=1", "-d", "error_reporting=24575", "-r", BOOT + code], cwd=ROOT,
                          input=json.dumps(data), capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=120)
    if done.returncode != 0:
        stop(1, "php failed: " + (done.stderr or done.stdout)[:800])
    return done.stdout.strip()


def endpoints():
    """The table of the API's addresses (includes/endpoints.php), each with its file."""
    return json.loads(php("require_once 'includes/endpoints.php'; $o = []; foreach (API_ENDPOINTS as $e => $at) $o[$e] = $at + ['file' => apiFile($e)]; echo json_encode($o);"))


class _Database:
    """One PHP process for all the questions, on the connection the site itself uses."""
    SCRIPT = ("require 'config/database.php'; $db = getDb();"
              "while (($line = fgets(STDIN)) !== false) { $q = json_decode($line, true); $a = [];"
              " try { $st = $db->prepare($q['sql']); $st->execute($q['args']);"
              " $a = ['rows' => $st->columnCount() ? $st->fetchAll(PDO::FETCH_ASSOC) : [], 'changed' => $st->rowCount(), 'id' => (int)$db->lastInsertId()]; }"
              " catch (Throwable $e) { $a = ['error' => $e->getMessage()]; }"
              " echo json_encode($a, JSON_INVALID_UTF8_SUBSTITUTE), \"\\n\"; }")
    process = None

    def ask(self, sql, args):
        if self.process is None:
            self.process = subprocess.Popen([PHP, "-d", "display_errors=stderr", "-r", self.SCRIPT], cwd=ROOT, stdin=subprocess.PIPE,
                                            stdout=subprocess.PIPE, text=True, encoding="utf-8", bufsize=1)
            atexit.register(self.process.kill)
        self.process.stdin.write(json.dumps({"sql": sql, "args": list(args)}) + "\n")
        self.process.stdin.flush()
        answer = json.loads(self.process.stdout.readline() or '{"error": "the database helper stopped"}')
        if "error" in answer:
            stop(1, "%s: %s" % (sql[:200], answer["error"]))
        return answer


_database = _Database()


def rows(sql, *args):
    return _database.ask(sql, args)["rows"]


def value(sql, *args):
    found = rows(sql, *args)
    return next(iter(found[0].values())) if found else None


def change(sql, *args):
    answer = _database.ask(sql, args)
    return answer["id"] or answer["changed"]


def catalogue():
    """Rows written straight into index_hashes, taken over by the table the search reads, as the janitor does."""
    php("indexStateUpdate(function (array &$s) { $s['catalog_cursor'] = ''; return true; }); indexCatalogWalk($db, 60.0, PHP_INT_MAX);")


def connection():
    """For a program that brings its own connection (pymysql): the database this site uses, never one written into a test."""
    with open(os.path.join(ROOT, "config", "database.php"), encoding="utf-8") as f:
        dsn, user, password = (re.sub(r"\\(.)", r"\1", s) for s in re.search(r"new PDO\(\s*" + r",\s*".join([r"'((?:[^'\\]|\\.)*)'"] * 3), f.read()).groups())
    at = dict(part.split("=", 1) for part in dsn.partition(":")[2].split(";"))
    if not is_test_database(at["dbname"]):
        stop(2, 'The database "%s" is not a test database.' % at["dbname"])
    return {"host": at["host"], "port": int(at.get("port", 3306)), "user": user, "password": password, "database": at["dbname"], "charset": "utf8mb4", "autocommit": True, "connect_timeout": 10}


def count_questions():
    """From here on the site writes down what it asks the database. Returns asked(do): what it asked while `do` ran, statement by statement."""
    config, log = os.path.join(ROOT, "config", "database.php"), os.path.join(FILES, "questions.log")
    with open(config, encoding="utf-8") as f:
        text = f.read()
    said = "file_put_contents(%s, preg_replace('/\\s+/', ' ', trim($sql)) . \"\\n\", FILE_APPEND | LOCK_EX);" % json.dumps(log.replace("\\", "/"))
    counted = """
final class CountedStatement extends PDOStatement {
    protected function __construct() {}
    public function execute(?array $params = null): bool { countQuestion($this->queryString); return parent::execute($params); }
}
final class CountedPDO extends PDO {
    public function __construct(...$a) { parent::__construct(...$a); $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CountedStatement::class, []]); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false { countQuestion($query); return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$args); }
    public function exec(string $statement): int|false { countQuestion($statement); return parent::exec($statement); }
}
function countQuestion(string $sql): void { """ + said + " }\n"
    assert text.count("new PDO(") == 1
    with open(config, "w", encoding="utf-8") as f:
        f.write(text.replace("new PDO(", "new CountedPDO(") + counted)

    def asked(do):
        open(log, "w").close()
        do()
        with open(log, encoding="utf-8", errors="replace") as f:
            return [line.strip() for line in f if line.strip()]
    return asked


def settings(**values):
    php("setSettings($db, $data);", {k: str(v) for k, v in values.items()})


def scripts(*begins):
    """All the scripts whose names begin like these, as one text: a screen is in several files."""
    folder = os.path.join(ROOT, "assets", "js")
    return "\n".join(open(os.path.join(folder, f), encoding="utf-8").read() for f in sorted(os.listdir(folder)) if f.startswith(begins))


def group(slug, rights):
    return change("INSERT INTO user_groups (slug, name, description, color, priority, is_default, is_system, permissions) VALUES (?, ?, '', '', 2, 0, 0, ?)",
                  slug, slug, json.dumps({r: True for r in rights}))


def account(name, rights=None, **columns):
    """A verified member; with a list of rights, in no other group than one that gives exactly these."""
    made = json.loads(php("$u = userCreate($db, $cfg, $data['name'], $data['name'] . '@example.org', $data['password'], '127.0.0.1');"
                          "$id = (int)($u['user']['id'] ?? 0); if ($id) { $db->prepare('UPDATE users SET email_verified = 1 WHERE id = ?')->execute([$id]);"
                          " userSyncVerifiedGroup($db, $id); } echo json_encode(['id' => $id, 'error' => $u['error'] ?? null]);",
                          {"name": name, "password": MEMBER_PASS}))
    if not made["id"]:
        stop(1, "the account %s could not be made: %s" % (name, made["error"]))
    if rights is not None:
        change("DELETE FROM user_group_members WHERE user_id = ?", made["id"])
        change("INSERT INTO user_group_members (user_id, group_id, granted_at) VALUES (?, ?, NOW() - INTERVAL 1 DAY)", made["id"], group(name, rights))
    if columns:
        change("UPDATE users SET %s WHERE id = ?" % ", ".join("`%s` = ?" % c for c in columns), *columns.values(), made["id"])
    return made["id"]


def png(shade, size=48):
    """A small picture; another shade is another picture."""
    part = lambda kind, data: struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data))
    lines = b"".join(b"\0" + bytes((x * y * shade) % 256 for x in range(size * 3)) for y in range(size))
    return (b"\x89PNG\r\n\x1a\n" + part(b"IHDR", struct.pack(">IIBBBBB", size, size, 8, 2, 0, 0, 0)) + part(b"IDAT", zlib.compress(lines))
            + part(b"IEND", b""))


def solve_captcha():
    """From now on "solved" answers every CAPTCHA of this lane's site; run.py puts the file back after the test."""
    path = os.path.join(ROOT, "includes", "captcha.php")
    head = "function verifyCaptcha(string $token, array $cfg, ?string $expectedAction = null): bool {\n"
    with open(path, encoding="utf-8") as f:
        code = f.read()
    assert code.count(head) == 1
    with open(path, "w", encoding="utf-8", newline="") as f:
        f.write(code.replace(head, head + "    if ($token === 'solved') return true;\n"))
    settings(recaptcha_enabled=1, recaptcha_site_key="test-site-key", recaptcha_secret="test-secret-key")
    return {"captcha_token": "solved"}


def mails(to=None):
    """What the site has sent since this file began (tests/_mail.php), the oldest first; `link` is the first address in it."""
    box, found = os.path.join(FILES, "mail"), []
    for name in sorted(os.listdir(box)) if os.path.isdir(box) else []:
        if name.endswith(".eml"):
            with open(os.path.join(box, name), "rb") as f:
                raw = f.read()
            one = email.message_from_bytes(raw, policy=email.policy.default)
            text = one.get_body(("plain",)).get_content()
            link = re.search(r"https?://\S+", text)
            if to is None or one["To"] == to:
                found.append({"to": str(one["To"]), "subject": str(one["Subject"]), "text": text, "link": link.group(0) if link else "",
                              "from": one["From"].addresses, "head": raw.replace(b"\r\n", b"\n").split(b"\n\n")[0].decode("utf-8", "replace").split("\n")})
    return found


def refuse_mail(on=True):
    """The mail server says no until this is called with False."""
    path = os.path.join(FILES, "mail", "refuse")
    os.makedirs(os.path.dirname(path), exist_ok=True)
    if on:
        open(path, "w").close()
    elif os.path.isfile(path):
        os.remove(path)


def keep_settings():
    rows = json.loads(php("echo json_encode($db->query('SELECT `key`, `value`, updated_at FROM settings')->fetchAll(PDO::FETCH_NUM));"))
    atexit.register(lambda: php("$db->beginTransaction(); $db->exec('DELETE FROM settings');"
                                "$put = $db->prepare('INSERT INTO settings (`key`, `value`, updated_at) VALUES (?, ?, ?)');"
                                "foreach ($data as $row) $put->execute($row); $db->commit();", rows))


def start_script(script):
    port = free_port()
    server = subprocess.Popen([PHP, "-S", "127.0.0.1:%d" % port, os.path.join(ROOT, "tests", script)], cwd=ROOT,
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    atexit.register(server.kill)
    for _ in range(100):
        try:
            socket.create_connection(("127.0.0.1", port), timeout=1).close()
            return "http://127.0.0.1:%d" % port
        except OSError:
            time.sleep(0.1)
    stop(1, script + " never answered")


BASH = next((b for b in (r"C:\Program Files\Git\bin\bash.exe", r"C:\Program Files\Git\usr\bin\bash.exe", shutil.which("bash")) if b and os.path.isfile(b)), None)


def posix(path):
    r"""C:\a\b is /c/a/b to the bash of Git."""
    return re.sub(r"^([A-Za-z]):", lambda m: "/" + m[1].lower(), str(path).replace("\\", "/"))


class StandIn:
    """A bash program in the place of a root one. `command` goes into Settings; it writes down what it is asked and prints what says(word=…) left for its first word."""

    def __init__(self, name, ends='cat "$here/$1.json"\n'):
        self.folder = os.path.join(FILES, name)
        os.makedirs(self.folder, exist_ok=True)
        self.command = "bash " + posix(os.path.join(self.folder, "helper"))
        self.write("helper", '#!/bin/bash\nhere="$(dirname "$0")"\necho "$*" >> "$here/asked.txt"\n' + ends)

    def write(self, name, text):
        with open(os.path.join(self.folder, name), "w", encoding="utf-8", newline="\n") as f:
            f.write(text)

    def says(self, **answers):
        for word, answer in answers.items():
            self.write(word + ".json", json.dumps(answer) + "\n")

    def asked(self, word=None):
        """Everything it was asked with this first word, or everything but the status."""
        try:
            with open(os.path.join(self.folder, "asked.txt"), encoding="utf-8") as f:
                return [line for line in f.read().splitlines() if (line.split()[0] == word if word else line.split()[0] != "status")]
        except OSError:
            return []


_chromium = []


def window(browser, width=1500, height=900, policy=False, everyday=False):
    """A page of a real browser, signed in as `browser` is; None where Playwright or its Chromium is not installed."""
    if not _chromium:
        try:
            from playwright.sync_api import sync_playwright
            play = sync_playwright().start()
            atexit.register(play.stop)
            _chromium.append(play.chromium.launch())
        except Exception:
            _chromium.append(None)
    made = _chromium[0]
    if made is None:
        return None
    seen = made.new_context(viewport={"width": width, "height": height}, reduced_motion="reduce", bypass_csp=not policy)
    seen.add_cookies([{"name": c.name, "value": c.value, "url": browser.base} for c in browser.cookies()])
    page = seen.new_page()
    if not everyday:
        page.add_init_script("try { if (!localStorage.getItem('settings-mode')) localStorage.setItem('settings-mode', 'all'); } catch (e) { /* no storage here */ }")
    page.set_default_timeout(15000)
    page.errors = []
    page.on("pageerror", lambda e: page.errors.append(str(e)[:300]))
    return page


class Browser:
    def __init__(self, base):
        self.base, self.csrf = base, ""
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def page(self, address):
        with self.opener.open(self.base + address, timeout=60) as answer:
            html = answer.read().decode("utf-8", "replace")
            found = re.search(r'name="csrf-token" content="([a-f0-9]+)"|name="csrf_token" value="([a-f0-9]+)"', html)
            self.csrf = (found.group(1) or found.group(2)) if found else self.csrf
            return answer.status, html

    def call(self, endpoint, method="GET", body=None, headers=None):
        given = {"Accept": "application/json", "X-CSRF-Token": self.csrf, **(headers or {})}
        data = None
        if body is not None:
            data = json.dumps(body).encode()
            given["Content-Type"] = "application/json"
        return self.send(urllib.request.Request(self.base + "api.php?endpoint=" + endpoint, data=data, method=method, headers=given))

    def upload(self, endpoint, data, name="picture.png", **fields):
        """A file sent the way a form sends it."""
        edge = "--------" + secrets.token_hex(12)
        body = b"".join(('--%s\r\nContent-Disposition: form-data; name="%s"\r\n\r\n%s\r\n' % (edge, k, v)).encode()
                        for k, v in {"csrf_token": self.csrf, **fields}.items())
        body += ('--%s\r\nContent-Disposition: form-data; name="file"; filename="%s"\r\nContent-Type: image/png\r\n\r\n' % (edge, name)).encode()
        body += data + ("\r\n--%s--\r\n" % edge).encode()
        return self.send(urllib.request.Request(self.base + "api.php?endpoint=" + endpoint, data=body, method="POST",
                                                headers={"Accept": "application/json", "X-CSRF-Token": self.csrf, "Content-Type": "multipart/form-data; boundary=" + edge}))

    def send(self, request):
        try:
            with self.opener.open(request, timeout=60) as answer:
                code, text = answer.status, answer.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as refused:
            code, text = refused.code, refused.read().decode("utf-8", "replace")
        try:
            return code, json.loads(text or "{}")
        except ValueError:
            return code, {"text": text}

    def post(self, endpoint, body=None, **headers):
        """A POST the way the site's own pages send it: with the token in the body and in the header."""
        return self.call(endpoint, "POST", {"csrf_token": self.csrf, **(body or {})}, headers)

    def without_token(self, endpoint, body=None):
        return self.call(endpoint, "POST", body or {}, {"X-CSRF-Token": ""})

    def cookies(self):
        return next(h.cookiejar for h in self.opener.handlers if hasattr(h, "cookiejar"))

    def session(self, change_it=None):
        """What the server remembers about this browser; with a function, rewritten by it first."""
        folder = php("echo ini_get('session.save_path') ?: sys_get_temp_dir();")
        for one in self.cookies():
            path = os.path.join(folder, "sess_" + one.value)
            if re.fullmatch(r"[A-Za-z0-9,-]{20,}", one.value) and os.path.isfile(path):
                with open(path, encoding="utf-8", newline="") as f:
                    text = f.read()
                if change_it:
                    text = change_it(text)
                    with open(path, "w", encoding="utf-8", newline="") as f:
                        f.write(text)
                return text
        return ""

    def lose_session(self):
        """What a closed browser or the server's clean-up leaves: only the remembered cookie."""
        for one in list(self.cookies()):
            if one.name == "PHPSESSID":
                self.cookies().clear(one.domain, one.path, one.name)
        return self

    def member(self, name, **more):
        self.page("?action=login")
        code, answer = self.post("user_login", {"login": name, "password": MEMBER_PASS, **more})
        if code != 200 or not answer.get("success"):
            stop(1, "%s could not sign in: %s %s" % (name, code, answer))
        return self

    def sign_in(self):
        self.page("?action=admin")
        code, answer = self.call("admin/login", "POST", {"username": ADMIN_USER, "password": ADMIN_PASS, "csrf_token": self.csrf})
        if code != 200 or not answer.get("success"):
            stop(1, "the panel did not let the owner in: %s %s" % (code, answer))
        return self
