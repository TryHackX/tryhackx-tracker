"""tools/own-account.sh gives the site an account of its own as root on a real server; here only what it refuses before it touches anything."""
import pathlib
import shutil
import subprocess
import tempfile

import _lib
from _lib import BASH, ROOT, check, posix

if BASH is None:
    _lib.skip("the script of the account", "no bash here")
    _lib.finish()
SCRIPT = pathlib.Path(ROOT) / "tools/own-account.sh"
top = pathlib.Path(tempfile.mkdtemp(prefix="own_account_"))


def run(*args, root=False):
    """The script with these arguments; `root` makes it believe that root started it, on a machine where nothing answers."""
    fake = 'id() { echo 0; }; systemctl() { return 3; }; export -f id systemctl; ' if root else ""
    done = subprocess.run([BASH, "-c", fake + 'exec bash "$@"', "x", posix(SCRIPT), *args], capture_output=True, text=True, encoding="utf-8", errors="replace", stdin=subprocess.DEVNULL, timeout=60)
    return done.returncode, done.stdout + done.stderr


code = subprocess.run([BASH, "-n", posix(SCRIPT)], capture_output=True, text=True)
check("it can be read by bash", code.returncode == 0, code.stderr)
code, said = run("--help")
check("--help tells its three ways of use and changes nothing", code == 0 and all(x in said for x in ("--check", "--back", "--site DIR", "--name NAME")) and "#" not in said, said)
code, said = run("--remove")
check("a word it does not know stops it", code == 1 and "unknown: --remove" in said, said)
code, said = run("--site", posix(top))
check("a folder without a site stops it", code == 1 and "is not an installed site" in said, said)
(top / "config").mkdir()
(top / "config/database.php").write_text("<?php\n", "utf-8")
for name in ("Root", "a b", "x;id", "-u"):
    code, said = run("--site", posix(top), "--name", name)
    check(f"an account cannot be called {name}", code == 1 and "the name of the account" in said, said)
code, said = run("--site", posix(top))
check("only root may run it", code == 1 and "run it as root" in said, said)
code, said = run("--site", posix(top), "--check", root=True)
check("on a server without a running php-fpm it stops before the first change", code == 1 and "no running php-fpm" in said, said)
code, said = run("--site", posix(top), "--back", root=True)
check("--back without anything to go back to says so", code == 1 and "nothing to go back to" in said, said)
shutil.rmtree(top, ignore_errors=True)
_lib.finish()
