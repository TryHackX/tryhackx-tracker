"""What .htaccess keeps away from the web, and that it keeps nothing the site needs.  python tests/run.py closed_files"""
import os
import re

from _lib import ROOT, check, finish

rules = open(os.path.join(ROOT, ".htaccess"), encoding="utf-8").read()
order = [line.strip() for line in rules.splitlines() if line.startswith("Rewrite")]
served = order.index("RewriteCond %{REQUEST_FILENAME} -f [OR]")
gone = [re.compile(line.split()[1]) for line in order[:served] if line.endswith("- [R=404,L]")]
denied = [re.compile(m.group(1)) for m in re.finditer(r'<FilesMatch "([^"]+)">\s*<IfModule mod_authz_core\.c>\s*Require all denied', rules)]
shut = [os.path.dirname(os.path.relpath(os.path.join(folder, ".htaccess"), ROOT)).replace("\\", "/") for folder, _, names in os.walk(ROOT) if ".htaccess" in names
        and folder != ROOT and re.search(r"^\s*Require all denied", open(os.path.join(folder, ".htaccess"), encoding="utf-8").read().split("<FilesMatch")[0], re.M)]


def closed(path):
    path = path.lstrip("/")
    return any(r.search(path) for r in gone) or any(r.search(os.path.basename(path)) for r in denied) or any(path == d or path.startswith(d + "/") for d in shut)


check("the rules are there to be read", gone and denied and sorted(shut) == ["api", "config", "includes", "templates", "tools"], (len(gone), len(denied), shut))
for path in ("/.git/config", "/.git/HEAD", "/tests/audit_test.php", "/worker/worker.py", "/worker", "/lang/pl.php", "/README.md", "/INSTALL.md", "/CHANGELOG.md", "/worker/README.md",
             "/index.php.bak", "/index.php.bak-20261224", "/index.php~", "/dump.sql", "/.htaccess", "/.env", "/config/database.php", "/api/user_me.php", "/tools/janitor.php", "/site.conf"):
    check("closed: " + path, closed(path))
wanted = ["/", "/index.php", "/api.php", "/i18n.php", "/iconpack.php", "/csp-report.php", "/panel", "/search", "/i/5-200x100.webp", "/tests-of-something", "/LICENSE"]
wanted += ["/" + os.path.relpath(os.path.join(folder, name), ROOT).replace("\\", "/") for folder, _, names in os.walk(os.path.join(ROOT, "assets")) for name in names
           if name != ".htaccess" and not name.endswith(".md")]
check("everything the site itself serves stays open (%d addresses)" % len(wanted), [w for w in wanted if closed(w)] == [], [w for w in wanted if closed(w)][:10])
finish()
