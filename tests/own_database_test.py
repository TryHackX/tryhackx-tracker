"""Every test works on the database the runner made for it, and none has the address of another one.  python tests/run.py own_database"""
import glob
import os
import re

import _lib
from _lib import check, finish

given = _lib.guard()
MAY = {"run.py", "_lib.py", "_lib.php", "install_web_test.py", os.path.basename(__file__)}
found = []
for path in sorted(glob.glob(os.path.join(_lib.ROOT, "tests", "*"))):
    if os.path.basename(path) in MAY or not path.endswith((".py", ".php", ".js")):
        continue
    with open(path, encoding="utf-8") as f:
        for number, line in enumerate(f, 1):
            if re.search(r"\b330\d\b|\bdbname=\w|\bdatabase\s*=\s*[\"']|\btracker_test\b", line):
                found.append("%s:%d %s" % (os.path.basename(path), number, line.strip()[:120]))
check("no test names a database server or a database of its own", not found, found)
at = _lib.connection()
check("a test that needs a connection of its own gets the runner's", at["database"] == given and at["port"] == int(_lib.value("SELECT @@port")), (at["database"], at["port"], given))
finish()
