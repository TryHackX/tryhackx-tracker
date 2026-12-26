"""What the metadata worker and the importer may read of the settings: the view from worker/README.md.  python tests/run.py worker_view"""
import importlib.util
import os
import re
import sys
import types

from _lib import ROOT, change, check, finish, rows, settings, value

for name in ("libtorrent", "pymysql"):
    sys.modules.setdefault(name, types.SimpleNamespace(__version__="0.0-stub", err=types.SimpleNamespace(OperationalError=OSError, InterfaceError=OSError),
                                                       cursors=types.SimpleNamespace(DictCursor=None)))


def program(name):
    spec = importlib.util.spec_from_file_location(name, os.path.join(ROOT, "worker", name + ".py"))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def read(*path):
    with open(os.path.join(ROOT, *path), encoding="utf-8") as f:
        return f.read()


sys.path.insert(0, os.path.join(ROOT, "worker"))
W, F = program("worker"), program("federation")
asked = []


def query(sql, args=None, fetch=False):
    asked.append(sql)
    if gone and re.search(r"FROM settings\b", sql):
        raise RuntimeError("SELECT command denied")
    return rows(re.sub("%s", "?", sql), *(args or []))


gone = False
db = W.Db({})
db.query = query
settings(meta_worker_concurrency="7", meta_max_files="1234", fed_enabled="1", fed_pull_minutes="45", index_keep_files="0", index_max_rows="4321", hmac_secret="keep-this-inside")

check("without the view the worker reads the table, as before", db.settings(["meta_worker_concurrency"]) == {"meta_worker_concurrency": "7"} and db.settings_from == "settings")
before = F.load_settings(db)

guide = read("worker", "README.md")
view = re.search(r"CREATE OR REPLACE SQL SECURITY DEFINER VIEW .*?;", guide, re.S).group(0).replace("tracker.", "`%s`." % value("SELECT DATABASE()"))
change(view.rstrip(";"))
shown = {r["key"] for r in rows("SELECT `key` FROM settings_worker")}
check("the view from the guide can be made and has rows", len(shown) > 20, shown)
check("none of the site's secrets is in it", not [k for k in shown if re.search(r"secret|pass|token|key|hmac|smtp|bearer", k)], sorted(shown))

gone = True
try:
    db.settings(["meta_worker_concurrency"])
    denied = False
except RuntimeError:
    denied = True
check("when the table is taken away, a running worker finds the view a minute later", denied and db.settings(["meta_worker_concurrency", "meta_max_files"]) == {"meta_worker_concurrency": "7", "meta_max_files": "1234"}
      and db.settings_from == "settings_worker")

used = set(re.findall(r"""cfg(?:\.get\(|, |\), )"((?:fed|index)_[a-z_]+)\"""", read("worker", "federation.py")))
after = F.load_settings(db)
check("the importer finds everything it asks for", len(used) >= 9 and all(after.get(k) == before.get(k) and k in after for k in used), sorted(k for k in used if after.get(k) != before.get(k)))
check("and nothing in it reads the table by its name", not re.search(r"FROM settings\b", re.sub(r'"settings"', "", "".join(read("worker", name) for name in ("federation.py", "worker.py", "common.py")))))

for unit in ("tracker-metadata.service", "tracker-federation.service"):
    text = read("worker", unit)
    folder = re.search(r"^ExecStart=/usr/bin/python3 (\S+)/\w+\.py", text, re.M).group(1)
    writes = re.findall(r"^ReadWritePaths=(\S+)", text, re.M)
    check("%s runs a program it cannot write to" % unit, folder == "/opt/tracker-metadata" and all(not (folder + "/").startswith(w + "/") for w in writes), (folder, writes))
change("DROP VIEW settings_worker")
finish()
