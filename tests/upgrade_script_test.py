"""tools/upgrade.sh on a small site of its own, with programs that only write down what they were asked: the way there, the way back, and a release that does not work.
python tests/run.py upgrade_script"""
import os
import pathlib
import shutil
import subprocess
import tempfile

import _lib
from _lib import BASH, check, posix

if BASH is None:
    _lib.skip("the upgrade", "no bash here")
    _lib.finish()
SCRIPT = pathlib.Path(_lib.ROOT) / "tools" / "upgrade.sh"
top = pathlib.Path(tempfile.mkdtemp(prefix="upgrade_"))


def write(path, text, mode=None):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(text, "utf-8", newline="\n")
    if mode:
        path.chmod(mode)


ASKED = top / "asked"
write(ASKED, "")
FAKE = {
    "mariadb": 'cat > /dev/null 2>&1 < /dev/null; case "$*" in *site_url*) echo http://site.test/;; esac',
    "mariadb-dump": 'echo "-- rows"; echo "-- Dump completed on now"',
    "systemctl": 'case "$1" in list-units) echo "php8.6-fpm.service loaded active running";; esac',
    "curl": 'for a; do u=$a; done; if grep -q broken "$SITE_DIR/templates/info.php" 2> /dev/null && [[ $u == *info* ]]; then printf "Fatal error\\n500"; else printf "fine\\n200"; fi',
    "flock": "true", "runuser": 'shift 3; "$@"', "pgrep": "exit 1", "pkill": "true",
    "php": 'case "$*" in *janitor.php*) echo "[schema] done";; *doctor.php*) echo "[warn] Backups: none";; *) "%s" "$@";; esac' % posix(_lib.PHP),
}
for name, does in FAKE.items():
    write(top / "bin" / name, '#!/bin/bash\necho "%s $*" >> "%s"\n%s\n' % (name, posix(ASKED), does), 0o755)

site, repo = top / "site", top / "repo"
GIT = ["git", "-c", "user.name=t", "-c", "user.email=t@example.org", "-c", "core.autocrlf=false", "-C", str(repo)]


def release(version, files):
    for old in ("tools", "templates", "assets", "worker"):
        shutil.rmtree(repo / old, ignore_errors=True)
    write(repo / "includes/functions.php", "<?php\nconst TRACKER_VERSION = '%s';\n" % version)
    write(repo / ".htaccess", "RewriteEngine On\nRewriteBase /tracker/\n")
    write(repo / "tests/some_test.py", "x")
    write(repo / "README.md", "x")
    write(repo / "index.php", "<?php // the site\n")
    write(repo / "tools/upgrade.sh", SCRIPT.read_text("utf-8"))
    write(repo / "tools/doctor.php", "<?php\n")
    for path, text in files.items():
        write(repo / path, text)
    subprocess.run(GIT + ["add", "-A"], check=True, capture_output=True)
    subprocess.run(GIT + ["commit", "-q", "-m", version], check=True, capture_output=True)
    subprocess.run(GIT + ["tag", "-f", "v" + version], check=True, capture_output=True)


repo.mkdir(parents=True)
subprocess.run(GIT + ["init", "-q"], check=True)
ONE = {"templates/info.php": "one", "assets/gone.js": "old", "worker/worker.py": "a = 1\n", "tools/opentracker/tracker-mode.sh": "#!/bin/bash\n# one\n", "tools/opentracker/egress-budget/rules.nft": "one", "tools/opentracker/bin/program": "one"}
TWO = {"templates/info.php": "two", "assets/new.js": "new", "worker/worker.py": "a = 2\n", "worker/more.py": "b = 1\n", "tools/opentracker/tracker-mode.sh": "#!/bin/bash\n# two\n", "tools/opentracker/unknown-here.sh": "x", "tools/opentracker/egress-budget/rules.nft": "two", "tools/opentracker/bin/program": "two"}
release("9.1.0", ONE)
for f in ("includes/functions.php", "index.php", "templates/info.php", "assets/gone.js", "tools/upgrade.sh", "tools/doctor.php", "tools/opentracker/tracker-mode.sh", "tools/opentracker/egress-budget/rules.nft", "tools/opentracker/bin/program"):
    write(site / f, (repo / f).read_text("utf-8"))
write(site / ".htaccess", "RewriteEngine On\nRewriteBase /\n")
write(site / "config/database.php", "<?php\n$user = getenv('DB_USER') ?: 'web';\n$pass = getenv('DB_PASS') ?: 'p\\'w';\nnew PDO('mysql:host=localhost;dbname=%s;charset=utf8mb4');\n" % "trk")
write(site / "config/kept.json", "mine")
write(top / "sbin/tracker-mode.sh", ONE["tools/opentracker/tracker-mode.sh"])
write(top / "worker/worker.py", ONE["worker/worker.py"])
write(top / "units/tracker-janitor.timer", "x")
release("9.2.0", TWO)
release("9.10.0", {**TWO, "templates/info.php": "broken"})
subprocess.run(GIT + ["tag", "-d", "v9.10.0"], check=True, capture_output=True)

ENV = {**os.environ, "UPGRADE_REPO": posix(repo), "UPGRADE_SOURCE": posix(top / "clone"), "UPGRADE_BACKUPS": posix(top / "copies"), "UPGRADE_SBIN": posix(top / "sbin"), "UPGRADE_UNITS": posix(top / "units"),
       "UPGRADE_WORKER": posix(top / "worker"), "UPGRADE_LOCK": posix(top / "lock"), "UPGRADE_ANYBODY": "1", "SITE_DIR": posix(site), "MSYS": "winsymlinks:nativestrict"}


def run(*args):
    write(ASKED, "")
    done = subprocess.run([BASH, "-c", 'export PATH="$1:/usr/bin:/mingw64/bin:$PATH"; shift; exec bash "$@"', "x", posix(top / "bin"), posix(SCRIPT), "--site", posix(site), *args], env=ENV, capture_output=True, text=True, encoding="utf-8", errors="replace", stdin=subprocess.DEVNULL, timeout=120)
    return done.returncode, done.stdout + done.stderr


tree = lambda: {str(p.relative_to(site)).replace("\\", "/"): p.read_text("utf-8") for p in site.rglob("*") if p.is_file()}
before = tree()
code, said = run("--check")
check("--check says what there is and changes nothing", code == 0 and "v9.1.0" in said and "v9.2.0" in said and tree() == before and not (top / "copies").exists(), said)
code, said = run()
check("without --yes and without anybody to ask it does nothing", code != 0 and "--yes" in said and tree() == before, said[-300:])
code, said = run("--yes")
now = tree()
check("the newest release is put in place", code == 0 and now["includes/functions.php"].count("9.2.0") == 1 and now["templates/info.php"] == "two" and now["assets/new.js"] == "new" and "assets/gone.js" not in now, said[-600:])
check("… its own folder, config/ and the address in .htaccess stay", now["config/kept.json"] == "mine" and "RewriteBase /\n" in now[".htaccess"] and "tests/some_test.py" not in now and "README.md" not in now and "worker/worker.py" not in now, sorted(now))
check("… with the helpers and the worker beside it", "two" in (top / "sbin/tracker-mode.sh").read_text() and (top / "worker/worker.py").read_text() == "a = 2\n" and (top / "worker/more.py").exists())
check("… and the copies of the helpers in the site, which the panel tells to install from: only those that were there, and no program", "two" in now["tools/opentracker/tracker-mode.sh"] and now["tools/opentracker/egress-budget/rules.nft"] == "two" and now["tools/opentracker/bin/program"] == "one" and "tools/opentracker/unknown-here.sh" not in now, sorted(now))
asked = ASKED.read_text("utf-8")
check("the jobs stood still meanwhile, the database was copied before it was upgraded", asked.index("mariadb-dump") < asked.index("systemctl stop tracker-janitor.timer") < asked.index("janitor.php --migrate") < asked.index("systemctl start tracker-janitor.timer"), asked[-900:])
check("opentracker and the firewall were not touched", "opentracker" not in asked.replace("tools/opentracker", "") and "nft" not in asked)
copies = sorted((top / "copies").iterdir())
check("the copy says what it is", len(copies) == 1 and (copies[0] / "what").read_text().startswith("v9.1.0 before v9.2.0") and (copies[0] / "database.sql.gz").exists() and (copies[0] / "config.tar.gz").exists())
write(site / "templates/info.php", "mine")
code, said = run("--yes", "v9.2.0")
check("a file changed by hand stops it, by its name", code != 0 and "templates/info.php" in said and tree()["templates/info.php"] == "mine", said[-300:])
write(site / "templates/info.php", "two")
subprocess.run(GIT + ["tag", "v9.10.0"], check=True, capture_output=True)
here = tree()
code, said = run("--yes")
check("9.10 comes after 9.2, and a release that does not work is taken back by itself", code == 1 and "v9.10.0" in said and "500" in said and tree() == here and "systemctl start tracker-janitor.timer" in ASKED.read_text("utf-8"), said[-500:])
code, said = run("--rollback", "--yes")
check("--rollback brings back what was before the last upgrade that stayed", code == 0 and tree() == before and "one" in (top / "sbin/tracker-mode.sh").read_text() and not (top / "worker/more.py").exists(), (said[-400:], sorted(set(tree().items()) ^ set(before.items()))[:3]))
check("… and leaves the database alone unless asked", "mariadb --defaults-extra-file" not in "\n".join(l for l in ASKED.read_text("utf-8").splitlines() if "-N -e" not in l), ASKED.read_text("utf-8")[-500:])
write(site / "config/database.php", "<?php\n$host = getenv('DB_HOST') ?: 'localhost';\n$name = getenv('DB_NAME') ?: 'older';\n$user = getenv('DB_USER') ?: 'web';\n$pass = getenv('DB_PASS') ?: 'x';\nnew PDO('mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4');\n")
code, said = run("--yes", "v9.2.0")
check("the database is found in a config an older installer has written as well", code == 0 and any(l.startswith("mariadb-dump ") and l.endswith(" older") for l in ASKED.read_text("utf-8").splitlines()), said[-400:])
shutil.rmtree(top, ignore_errors=True)
_lib.finish()
