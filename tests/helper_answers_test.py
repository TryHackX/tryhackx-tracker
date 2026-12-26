"""The cards about the machine: one run of a root script for every open page, and never the state from before a change.  python tests/run.py helper_answers"""
import json
import os
import time

from _lib import ADMIN_PASS, FILES, ROOT, Browser, check, finish, php, posix, settings, site

GIB = 1024 ** 3
folder = os.path.join(FILES, "helpers")
os.makedirs(folder, exist_ok=True)


def helper(name, **answers):
    """A stand-in that writes down what it was asked and answers from a file; an `apply` puts its own file in place of the status."""
    for what, text in answers.items():
        with open(os.path.join(folder, "%s.%s.json" % (name, what)), "w", encoding="utf-8", newline="\n") as f:
            f.write(json.dumps(text) + "\n")
    with open(os.path.join(folder, name), "w", encoding="utf-8", newline="\n") as f:
        f.write('#!/bin/bash\nat="$0"\necho "$*" >>"$at.asked"\n[ ! -e "$at.$1.after.json" ] || cp "$at.$1.after.json" "$at.status.json"\ncat "$at.$1.json"\n')
    return "bash " + posix(os.path.join(folder, name))


def asked(name, what="status"):
    try:
        with open(os.path.join(folder, name + ".asked"), encoding="utf-8") as f:
            return sum(1 for line in f if line.split()[0] == what)
    except OSError:
        return 0


KERNEL = lambda rmem, armed=None: {"ok": True, "values": {"rmem_max": rmem}, "armed": armed, "mem_total_kb": 12000000, "page_size": 4096, "cpus": 4, "counters": {}, "baseline": {}, "conflicts": [], "files": []}
MEMORY = lambda most: {"ok": True, "engine": "mariadb", "server_version": "11.8", "mem_total_kb": 12000000, "mem_available_kb": 3000000, "vars": {"innodb_buffer_pool_size": GIB, "max_connections": most},
                       "keys": {"max_connections": {"unit": "count", "min": 10, "max": 100000, "dynamic": True, "supported": True}}, "file_values": {"max_connections": most}, "conflicts": [], "status": {}}
kernel = helper("kernel", status=KERNEL("212992"), confirm={"ok": True}, cancel={"ok": True}, **{"cancel.after": KERNEL("425984")})
memory = helper("memory", status=MEMORY(151), apply={"ok": True, "applied": {}, "persisted": True, "deferred": False}, **{"apply.after": MEMORY(200)})
settings(sysctl_enabled=1, sysctl_cmd=kernel, dbmem_enabled=1, dbmem_cmd=memory)
base = site()
one, two = Browser(base).sign_in(), Browser(base).sign_in()

said = [b.call("admin/sysctl_status")[1] for b in (one, two, one)]
check("three questions, one run of the script", asked("kernel") == 1 and all(s["status"]["values"]["rmem_max"] == "212992" for s in said), (asked("kernel"), said[0]))
php("foreach (['netlimit', 'opentracker', 'sysctl'] as $f) require_once \"includes/$f.php\"; sysctlRun($cfg, ['cancel']);")
said = two.call("admin/sysctl_status")[1]
check("after the script has changed something, whoever told it to, the next answer is the new state", said["status"]["values"]["rmem_max"] == "425984" and asked("kernel") == 2, (asked("kernel"), said["status"]["values"]))
php("""foreach (['netlimit', 'opentracker', 'sysctl'] as $f) require_once "includes/$f.php";
sysctlStateChange(function (array &$s) { $s['armed'] = ['nonce' => 'n', 'deadline' => time() + 600, 'watchdog' => 'systemd', 'keys' => [], 'all_landed' => true]; });""")
helper("kernel", status=KERNEL("425984", {"nonce": "n"}))
before = asked("kernel")
said = [one.call("admin/sysctl_status")[1] for _ in range(3)]
check("while a change is on trial every answer is fresh", asked("kernel") == before + 3 and all(s["armed"] and s["armed"]["deadline"] > 0 for s in said), (asked("kernel") - before, said[0]["armed"]))
helper("kernel", status=KERNEL("212992", None))
said = one.call("admin/sysctl_status")[1]
check("… and a change the machine has undone by itself is said at once", said["armed"] is None and said["last_revert_reason"] == "not_confirmed", (said["armed"], said.get("last_revert_reason")))
before = asked("kernel")
one.post("admin/sysctl_apply", {"op": "preview", "values": {"rmem_max": "300000"}})
check("a new value is measured against what is there now, not half a minute ago", asked("kernel") == before + 1, asked("kernel") - before)

said = [b.call("admin/dbmem_status")[1] for b in (one, two)]
check("the other card does the same", asked("memory") == 1 and said[1]["status"]["vars"]["max_connections"] == 151, (asked("memory"), said[1]))
code, answer = one.post("admin/dbmem_apply", {"op": "apply", "values": {"max_connections": 200}, "password": ADMIN_PASS})
said = [b.call("admin/dbmem_status")[1] for b in (one, two)]
check("and right after a change both pages see it", code == 200 and [s["status"]["vars"]["max_connections"] for s in said] == [200, 200] and asked("memory") == 3, (code, answer, asked("memory")))
kept = os.path.join(ROOT, "config", "dbmem_status_cache.json")
with open(kept, encoding="utf-8") as f:
    old = json.load(f)
old["at"] = int(time.time()) - 31
with open(kept, "w", encoding="utf-8") as f:
    json.dump(old, f)
one.call("admin/dbmem_status")
check("after half a minute it is asked again", asked("memory") == 4, asked("memory"))
finish()
