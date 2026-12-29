"""Runs the tests, each lane on its own copy of the site, its own database and its own web server.
Every file starts on a site as it is right after the installation, whatever the file before it left.

  python tests/run.py --db 127.0.0.1:3306 --user root                    all of them
  python tests/run.py --db 127.0.0.1:3306 --user root shout release19    files with these words in the name
  python tests/run.py --db 127.0.0.1:3306 --user root --faults           breaks the site in the ways listed in faults.json, one at a
                                                                         time, and says which of them no test notices
  python tests/run.py --db 127.0.0.1:3306 --user root --functions        names the functions of includes/ that no test runs; the tests
                                                                         that read the source as text may fail in such a run
  python tests/run.py --db 127.0.0.1:3306 --user root --serve 8110       no tests: a site just installed, to look at; it follows the
                                                                         changes in this folder until it is stopped

The account needs the right to create and drop databases; its password comes from TRACKER_DB_PASS.
A test that could not run counts as skipped and fails the run unless --allow-skips is given.
A run of all the files also fails on a file of api/ that gave nobody an answer. The ones known to be like that are in
silent_routes.txt, and that list only gets shorter.
"""
import argparse
import http.cookiejar
import json
import os
import queue
import re
import secrets
import shutil
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from _lib import ROOT, free_port, is_test_database  # noqa: E402

TIMES = os.path.join(ROOT, "tests", ".times.json")
FAULTS = os.path.join(ROOT, "tests", "faults.json")
SILENT = os.path.join(ROOT, "tests", "silent_routes.txt")
ADMIN_PASS = "Suite-" + secrets.token_hex(6) + "-9x!"
SKIPPED = 77


class StayHere(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *_args):
        return None


def options():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("words", nargs="*", help="only files with one of these words in the name")
    parser.add_argument("--db", default=os.environ.get("TRACKER_TEST_DB", ""), help="HOST:PORT of a MariaDB server")
    parser.add_argument("--user", default=os.environ.get("TRACKER_DB_USER", "root"))
    parser.add_argument("--php", default=os.environ.get("PHP") or shutil.which("php") or "")
    parser.add_argument("--lanes", type=int, default=max(2, min(8, (os.cpu_count() or 4) // 2)))
    parser.add_argument("--logs", default="", help="folder for the output of every test")
    parser.add_argument("--keep", action="store_true", help="leave the copies and the databases")
    parser.add_argument("--allow-skips", action="store_true")
    parser.add_argument("--faults", action="store_true", help="check the tests: words pick faults by their id, file or test")
    parser.add_argument("--functions", action="store_true", help="also name the functions that nothing ran")
    parser.add_argument("--serve", type=int, metavar="PORT", help="a freshly installed site to look at instead of tests")
    given = parser.parse_args()
    if not given.db:
        parser.error("say which server to use: --db 127.0.0.1:3306")
    if not given.php:
        parser.error("no php found: --php /path/to/php")
    given.host, _, port = given.db.partition(":")
    given.port = port or "3306"
    given.password = os.environ.get("TRACKER_DB_PASS", "")
    return given


def versions(given):
    asked = subprocess.run([given.php, "-r", "echo PHP_VERSION; echo ', ', (new PDO('mysql:host=' . $argv[1] . ';port=' . $argv[2], $argv[3], getenv('TRACKER_DB_PASS') ?: ''))"
                                             "->query('SELECT VERSION()')->fetchColumn();", given.host, given.port, given.user], capture_output=True, text=True)
    return "PHP " + asked.stdout.split("PHP Fatal")[0].strip()


def chosen(words):
    names = sorted(f for f in os.listdir(os.path.join(ROOT, "tests")) if re.search(r"_test\.(php|py)$", f))
    return [n for n in names if not words or any(w.lower() in n.lower() for w in words)]


def tracked_files():
    listed = subprocess.run(["git", "ls-files", "-co", "--exclude-standard", "-z"], cwd=ROOT, capture_output=True)
    if listed.returncode == 0:
        return [f for f in listed.stdout.decode("utf-8").split("\0") if f and os.path.isfile(os.path.join(ROOT, f))]
    found = []
    for folder, folders, files in os.walk(ROOT):
        folders[:] = [d for d in folders if d != ".git"]
        found += [os.path.relpath(os.path.join(folder, f), ROOT) for f in files]
    return [f for f in found if not re.match(r"config[/\\](?!app\.php|\.htaccess|index)", f)]


class Lane(threading.Thread):
    def __init__(self, number, run, files):
        super().__init__(daemon=True)
        self.number, self.run_, self.files = number, run, files
        self.root = os.path.join(run.folder, "lane%d" % number)
        self.outside = os.path.join(run.folder, "files%d" % number)
        self.temporary = os.path.join(run.folder, "tmp%d" % number)
        self.database = "tracker_lane%d_%s" % (number, run.nonce)
        self.problem, self.used = "", False

    def database_tool(self, command, database="", **more):
        given = self.run_.options
        data = {"dsn": "mysql:host=%s;port=%s;charset=utf8mb4%s" % (given.host, given.port, ";dbname=" + database if database else ""),
                "user": given.user, "pass": given.password, **more}
        done = subprocess.run([given.php, *command], env=dict(self.env(), LANE_SQL=json.dumps(data)),
                              capture_output=True, text=True, encoding="utf-8", errors="replace")
        if done.returncode != 0:
            raise RuntimeError((done.stderr or done.stdout).strip()[:300])

    def sql(self, text):
        self.database_tool(["-r", "$d = json_decode(getenv('LANE_SQL'), true); $p = new PDO($d['dsn'], $d['user'], $d['pass'], "
                                  "[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $p->exec($d['sql']);"], sql=text)

    def state_tool(self, what):
        self.database_tool([os.path.join(ROOT, "tests", "_state.php"), what, os.path.join(self.run_.folder, "state%d.sql" % self.number)], self.database)

    def look(self):
        found = {}
        for folder, _, names in os.walk(self.root):
            for name in names:
                path = os.path.join(folder, name)
                about = os.stat(path)
                found[path] = (about.st_size, about.st_mtime_ns)
        return found

    def remember(self):
        self.state_tool("save")
        self.fresh = self.look()
        self.kept = self.root + "-fresh"
        for path in self.fresh:
            name = os.path.relpath(path, self.root)
            if not os.path.isfile(os.path.join(ROOT, name)) or name.startswith("config") or self.run_.options.functions and name.startswith("includes"):
                target = os.path.join(self.kept, name)
                os.makedirs(os.path.dirname(target), exist_ok=True)
                shutil.copy2(path, target)

    def start_afresh(self):
        self.state_tool("load")
        now = self.look()
        for path in now.keys() - self.fresh.keys():
            os.remove(path)
        for path, was in self.fresh.items():
            if now.get(path) != was:
                name = os.path.relpath(path, self.root)
                kept = os.path.join(self.kept, name)
                os.makedirs(os.path.dirname(path), exist_ok=True)
                shutil.copy2(kept if os.path.isfile(kept) else os.path.join(ROOT, name), path)
                self.fresh[path] = (os.stat(path).st_size, os.stat(path).st_mtime_ns)
        for folder in (self.outside, self.temporary):
            shutil.rmtree(folder, ignore_errors=True)
            os.makedirs(folder, exist_ok=True)

    def env(self):
        given = self.run_.options
        scan = os.environ.get("PHP_INI_SCAN_DIR", "")
        return dict(os.environ,
                    PATH=os.path.dirname(os.path.abspath(given.php)) + os.pathsep + os.environ.get("PATH", ""),
                    TMP=self.temporary, TEMP=self.temporary, TMPDIR=self.temporary,
                    PHP=given.php, PHP_INI_SCAN_DIR=scan + os.pathsep + self.run_.ini, XDEBUG_MODE="off", PYTHONIOENCODING="utf-8",
                    TRACKER_DB=self.database, TEST_FILES=self.outside, TEST_TRACE=self.run_.trace, SMOKE_BASE=getattr(self, "base", ""), SMOKE_ADMIN_USER="admin", SMOKE_ADMIN_PASS=ADMIN_PASS)

    def prepare(self):
        os.makedirs(self.outside)
        os.makedirs(self.temporary)
        for name in self.files:
            target = os.path.join(self.root, name)
            os.makedirs(os.path.dirname(target), exist_ok=True)
            shutil.copyfile(os.path.join(ROOT, name), target)
        if self.run_.options.functions:
            done = subprocess.run([self.run_.options.php, os.path.join(ROOT, "tests", "_trace.php"), os.path.join(self.root, "includes")], capture_output=True, text=True)
            self.run_.functions = set(done.stdout.split("\n")) - {""}
        assert is_test_database(self.database)
        self.sql("CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" % self.database)
        port = self.run_.options.serve or free_port()
        self.base = "http://127.0.0.1:%d/" % port
        self.server_log = open(os.path.join(self.run_.logs, "site%d.txt" % self.number), "wb")
        self.server = subprocess.Popen([self.run_.options.php, "-d", "display_errors=1", "-d", "opcache.revalidate_freq=0", "-S", "127.0.0.1:%d" % port, "-t", self.root],
                                       cwd=self.root, env=self.env(), stdout=self.server_log, stderr=self.server_log)
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), StayHere())

        def send(step, fields):
            data = urllib.parse.urlencode(fields).encode() if fields else None
            for attempt in range(100):
                try:
                    with opener.open(urllib.request.Request(self.base + "install.php?step=%d" % step, data=data), timeout=300) as answer:
                        return answer.status, "", answer.read().decode("utf-8", "replace")
                except urllib.error.HTTPError as answer:
                    return answer.code, answer.headers.get("Location", ""), answer.read().decode("utf-8", "replace")
                except OSError:
                    if attempt == 99 or self.server.poll() is not None:
                        raise
                    time.sleep(0.1)

        send(1, None)
        given = self.run_.options
        host = given.host if given.port == "3306" else "%s;port=%s" % (given.host, given.port)
        for step, fields in ((2, {"db_host": host, "db_name": self.database, "db_user": given.user, "db_pass": given.password}),
                             (3, {"admin_user": "admin", "admin_pass": ADMIN_PASS, "admin_pass2": ADMIN_PASS, "site_name": "Test Tracker",
                                  "site_url": self.base, "site_email": "tracker@example.org", "mail_from_email": "",
                                  "announce_url": "udp://tracker.example.org:6969/announce",
                                  "announce_url_https": "http://tracker.example.org:6969/announce", "captcha_provider": "recaptcha",
                                  "captcha_site_key": "", "captcha_secret": "", "blacklist_path": os.path.join(self.outside, "blacklist")})):
            status, where, body = send(step, fields)
            if status not in (301, 302, 303):
                raise RuntimeError("the installer stopped at step %d: %s" % (step, re.sub(r"<[^>]+>|\s+", " ", body)[-400:]))

    def run(self):
        try:
            self.prepare()
            self.remember()
        except Exception as error:
            self.problem = "lane %d could not start: %s" % (self.number, error)
            return
        while True:
            try:
                name, fault = self.run_.waiting.get_nowait()
            except queue.Empty:
                return
            if fault and self.run_.caught.get(fault["id"]):
                continue
            try:
                if self.used:
                    self.start_afresh()
                self.used = True
                if fault:
                    self.break_site(fault)
                result = self.one(name)
            except Exception as error:
                result = 0, 1, "FAIL the site could not be prepared  -> %s" % error
                if fault:
                    self.problem = "%s: %s" % (fault["id"], error)
            self.run_.note_fault(fault, name, *result) if fault else self.run_.note(name, *result)

    def break_site(self, fault):
        path = os.path.join(self.root, fault["file"])
        with open(path, encoding="utf-8", newline="") as f:
            text = f.read()
        if text.count(fault["old"]) != 1:
            raise RuntimeError("its text is in %s %d times" % (fault["file"], text.count(fault["old"])))
        with open(path, "w", encoding="utf-8", newline="") as f:
            f.write(text.replace(fault["old"], fault["new"]))

    def one(self, name):
        path = os.path.join("tests", name)
        command = [self.run_.options.php, path] if name.endswith(".php") else [sys.executable, path]
        started = time.time()
        try:
            done = subprocess.run(command, cwd=self.root, env=self.env(), capture_output=True, timeout=900)
            output, code = (done.stdout + done.stderr).decode("utf-8", "replace"), done.returncode
        except subprocess.TimeoutExpired as late:
            output, code = ((late.stdout or b"") + (late.stderr or b"")).decode("utf-8", "replace") + "\nTIMEOUT", -1
        return time.time() - started, code, output

    def close(self):
        if getattr(self, "server", None):
            self.server.terminate()
            try:
                self.server.wait(timeout=10)
            except subprocess.TimeoutExpired:
                self.server.kill()
            self.server_log.close()
        if self.run_.options.keep:
            return
        try:
            self.sql("DROP DATABASE IF EXISTS `%s`" % self.database)
        except RuntimeError as error:
            print("the database %s is still there: %s" % (self.database, error))
        for folder in (self.root, self.root + "-fresh", self.outside, self.temporary):
            shutil.rmtree(folder, ignore_errors=True)


class Run:
    def __init__(self, given):
        self.options, self.nonce = given, secrets.token_hex(3)
        self.folder = tempfile.mkdtemp(prefix="tracker-tests-")
        self.logs = os.path.abspath(given.logs) if given.logs else os.path.join(self.folder, "logs")
        self.ini = os.path.join(self.folder, "ini")
        self.trace = "" if given.faults or given.serve else os.path.join(self.logs, "trace")
        os.makedirs(self.logs, exist_ok=True)
        os.makedirs(self.ini)
        with open(os.path.join(self.ini, "tests.ini"), "w") as f:
            f.write("SMTP = 0.0.0.0\nsendmail_path = '\"%s\" -n \"%s\"'\n" % (given.php, os.path.join(ROOT, "tests", "_mail.php").replace("\\", "/")))
            f.write('log_errors = 1\nerror_log = "%s"\n' % os.path.join(self.logs, "php-errors.txt").replace("\\", "/"))
            f.write('session.save_path = "%s"\n' % os.path.join(self.folder, "sessions").replace("\\", "/"))
            if self.trace:
                if not given.words:
                    shutil.rmtree(self.trace, ignore_errors=True)
                os.makedirs(self.trace, exist_ok=True)
                f.write('auto_prepend_file = "%s"\n' % os.path.join(ROOT, "tests", "_trace.php").replace("\\", "/"))
        os.makedirs(os.path.join(self.folder, "sessions"))
        self.waiting, self.lock = queue.Queue(), threading.Lock()
        self.results, self.caught = {}, {}

    def note(self, name, seconds, code, output):
        rows = output.splitlines()
        passed, failed = sum(r.startswith("PASS") for r in rows), [r for r in rows if r.startswith("FAIL")]
        skipped = [r for r in rows if r.startswith("SKIP")]
        if code == SKIPPED and not skipped:
            skipped = ["SKIP " + name]
        if code not in (0, SKIPPED) and not failed:
            failed = ["FAIL %s stopped with code %d" % (name, code)] + ["     " + r for r in rows[-12:]]
        if code == 0 and not passed and not skipped:
            failed = ["FAIL %s checked nothing" % name]
        crash = re.search(r"^(Traceback \(most recent call last\)|(PHP )?(Fatal|Parse) error:)", output, re.M)
        if crash and passed + len(failed) > 1 and not any("stopped with code" in r for r in failed):
            failed = failed + ["FAIL %s stopped before its end" % name] + ["     " + r for r in output[crash.start():].splitlines()[:30][-6:]]
        with open(os.path.join(self.logs, name + ".txt"), "w", encoding="utf-8") as f:
            f.write(output)
        with self.lock:
            self.results[name] = (seconds, passed, failed, skipped)
            mark = "FAIL" if failed else ("skip" if skipped and not passed else "ok")
            print("%-4s %-34s %4d checks %6.1f s%s" % (mark, name, passed + sum(r.startswith("FAIL") for r in failed), seconds,
                                                        "  %d skipped" % len(skipped) if skipped else ""), flush=True)
            for row in failed[:40]:
                print("       " + row[:400], flush=True)

    def note_fault(self, fault, name, seconds, code, output):
        noticed = [r for r in output.splitlines() if r.startswith("FAIL")] or (["stopped with code %d" % code] if code not in (0, SKIPPED) else [])
        with open(os.path.join(self.logs, re.sub(r"\W", "-", fault["id"]) + "-" + name + ".txt"), "w", encoding="utf-8") as f:
            f.write(output)
        with self.lock:
            if noticed and not self.caught.get(fault["id"]):
                self.caught[fault["id"]] = name
                print("caught %-12s %-28s %5.1f s  %s" % (fault["id"], name, seconds, noticed[0][:150]), flush=True)
            elif not noticed:
                print("quiet  %-12s %-28s %5.1f s" % (fault["id"], name, seconds), flush=True)

    def traced(self, name):
        try:
            with open(os.path.join(self.trace, name + ".txt"), encoding="utf-8") as f:
                return set(f.read().splitlines())
        except FileNotFoundError:
            return set()

    def silent_routes(self):
        answered = {row[4:] for row in self.routes if row[:3] < "400"}
        there = {f.replace("\\", "/") for f in tracked_files() if re.match(r"api[/\\].+\.php$", f)}
        with open(SILENT, encoding="utf-8") as f:
            known = set(f.read().split())
        return (["FAIL no test gets an answer from " + f for f in sorted(there - answered - known)]
                + ["FAIL take %s off silent_routes.txt: a test gets an answer from it" % f for f in sorted(known & answered)]
                + ["FAIL take %s off silent_routes.txt: there is no such file" % f for f in sorted(known - there)])

    def serve(self):
        lane = Lane(1, self, tracked_files())
        about = os.path.join(self.folder, "site.json")
        try:
            lane.prepare()
            with open(about, "w", encoding="utf-8") as f:
                json.dump({"base": lane.base, "root": lane.root, "database": lane.database, "user": "admin", "pass": ADMIN_PASS}, f)
            print("%s  how to sign in: %s" % (lane.base, about), flush=True)
            seen = {n: os.stat(os.path.join(ROOT, n)).st_mtime_ns for n in lane.files}
            while lane.server.poll() is None:
                time.sleep(1)
                for name in tracked_files():
                    try:
                        changed = os.stat(os.path.join(ROOT, name)).st_mtime_ns
                        if seen.get(name) != changed:
                            os.makedirs(os.path.dirname(os.path.join(lane.root, name)), exist_ok=True)
                            shutil.copyfile(os.path.join(ROOT, name), os.path.join(lane.root, name))
                            seen[name] = changed
                    except FileNotFoundError:
                        continue
        except KeyboardInterrupt:
            pass
        finally:
            lane.close()
            shutil.rmtree(self.folder, ignore_errors=True)

    def go_faults(self, faults):
        for turn in range(max(len(f["tests"]) for f in faults)):
            for fault in faults:
                if turn < len(fault["tests"]):
                    self.waiting.put((fault["tests"][turn], fault))
        started = time.time()
        lanes = self.lanes(self.waiting.qsize())
        missed = [f for f in faults if not self.caught.get(f["id"])]
        for lane in lanes:
            if lane.problem:
                print(lane.problem)
        for fault in missed:
            print("MISSED %-12s %s: %s" % (fault["id"], fault["file"], fault["what"]))
        print("\n%d faults in %d s: %d caught, %d missed" % (len(faults), time.time() - started, len(faults) - len(missed), len(missed)))
        return 1 if missed or any(lane.problem for lane in lanes) else 0

    def lanes(self, jobs):
        files = tracked_files()
        lanes = [Lane(i + 1, self, files) for i in range(min(self.options.lanes, jobs))]
        try:
            for lane in lanes:
                lane.start()
            for lane in lanes:
                while lane.is_alive():
                    lane.join(1)
        finally:
            for lane in lanes:
                lane.close()
            self.routes, self.ran = self.traced("routes"), self.traced("functions")
            if not self.options.keep:
                shutil.rmtree(self.folder, ignore_errors=True)
        return lanes

    def go(self, names):
        times = {}
        if os.path.isfile(TIMES):
            with open(TIMES, encoding="utf-8") as f:
                times = json.load(f)
        for name in sorted(names, key=lambda n: -times.get(n, 30)):
            self.waiting.put((name, None))
        started = time.time()
        lanes = self.lanes(len(names))
        for lane in lanes:
            if lane.problem:
                print(lane.problem)
        times.update({name: round(result[0], 1) for name, result in self.results.items()})
        with open(TIMES, "w", encoding="utf-8") as f:
            json.dump(times, f, indent=0, sort_keys=True)
        missing = [n for n in names if n not in self.results]
        passed = sum(r[1] for r in self.results.values())
        failed = sum(sum(row.startswith("FAIL") for row in r[2]) for r in self.results.values())
        skipped = [row for r in self.results.values() for row in r[3]]
        for row in skipped:
            print(row[:300])
        silent = [] if self.options.words else self.silent_routes()
        for row in silent:
            print(row)
        if self.options.functions:
            print("%d functions of includes/ that nothing ran:" % len(self.functions - self.ran), *sorted(self.functions - self.ran), sep="\n  ")
        failed += len(silent)
        print("\n%d files in %d s: %d passed, %d failed, %d skipped%s" % (
            len(self.results), time.time() - started, passed, failed, len(skipped),
            ", %d never ran: %s" % (len(missing), ", ".join(missing[:10])) if missing else ""))
        return 1 if failed or missing or any(lane.problem for lane in lanes) or (skipped and not self.options.allow_skips) else 0


if __name__ == "__main__":
    given = options()
    if given.serve:
        sys.exit(Run(given).serve())
    if given.faults:
        with open(FAULTS, encoding="utf-8") as f:
            faults = [x for x in json.load(f) if not given.words or any(w in x["id"] or w in x["file"] or w in " ".join(x["tests"]) for w in given.words)]
        if not faults:
            sys.exit("no fault has such a name")
        print("%s, %d faults" % (versions(given), len(faults)), flush=True)
        sys.exit(Run(given).go_faults(faults))
    tests = chosen(given.words)
    if not tests:
        sys.exit("no test has such a name")
    print("%s, %d files, %d lanes" % (versions(given), len(tests), min(given.lanes, len(tests))), flush=True)
    sys.exit(Run(given).go(tests))
