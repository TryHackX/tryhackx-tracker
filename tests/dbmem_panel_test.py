"""The Database memory card's requests, with a stand-in for the root program.  python tests/run.py dbmem_panel"""
import json
import os

from _lib import ADMIN_PASS, ROOT, Browser, StandIn, check, finish, rows, settings, site

GIB = 1024 ** 3
STATUS = {"ok": True, "engine": "mariadb", "server_version": "11.8.9-MariaDB", "mem_total_kb": 12000000, "mem_available_kb": 3000000,
          "vars": {"innodb_buffer_pool_size": GIB, "max_connections": 151, "tmp_table_size": 16777216},
          "keys": {k: {"unit": u, "min": 10, "max": 11 * GIB, "dynamic": True, "supported": True} for k, u in
                   (("innodb_buffer_pool_size", "bytes"), ("max_connections", "count"), ("tmp_table_size", "bytes"))},
          "file_values": {"innodb_buffer_pool_size": GIB, "max_connections": 151}, "conflicts": [], "status": {}}
helper = StandIn("dbmem")
answers, asked = helper.says, helper.asked
answers(status=STATUS, restart={"ok": True, "seconds": 3},
        apply={"ok": True, "applied": {}, "persisted": True, "deferred": False, "vars": STATUS["vars"], "file_values": STATUS["file_values"]})
settings(dbmem_enabled="1", dbmem_cmd=helper.command)
owner = Browser(site()).sign_in()


def send(**body):
    return owner.post("admin/dbmem_apply", {"password": ADMIN_PASS, **body})


def logged(action):
    return rows("SELECT ok, summary FROM audit_log WHERE action = ?", action)


code, answer = send(op="apply", values={"max_connections": 200})
check("a change is made and answered", code == 200 and answer.get("ok") and asked() == ["apply max_connections=200"], (code, answer, asked()))
check("and written in the panel's log", logged("dbmem.apply") == [{"ok": 1, "summary": "max_connections=200"}] or [r["summary"] for r in logged("dbmem.apply")] == ["max_connections=200"], logged("dbmem.apply"))

code, answer = send(op="apply", values={"innodb_buffer_pool_size": 7 * GIB})
check("a pool that would take more than is free is not set without a second yes", code == 409 and answer.get("needs") == "ack_ram" and "6 GiB" in answer.get("error", "") and len(asked()) == 1, (code, answer, asked()))
code, answer = send(op="apply", values={"innodb_buffer_pool_size": 7 * GIB}, ack_ram=True)
check("with it, it is", code == 200 and asked()[-1] == "apply innodb_buffer_pool_size=%d" % (7 * GIB), (code, answer))
code, answer = send(op="apply", values={"innodb_buffer_pool_size": GIB + GIB // 2})
check("half a gigabyte more asks nothing", code == 200, (code, answer))

answers(apply={"ok": True, "applied": {}, "persisted": False, "deferred": True})
send(op="apply", values={"max_connections": 210})
send(op="apply", values={"tmp_table_size": 33554432})
send(op="apply", values={"max_connections": 220})
with open(os.path.join(ROOT, "config", "dbmem_state.json"), encoding="utf-8") as f:
    waiting = json.load(f)["pending"]
check("changes that wait for the janitor add up, the newest value counts", waiting == {"max_connections": 220, "tmp_table_size": 33554432}, waiting)

code, answer = send(op="restart")
check("a restart needs its own yes", code == 400 and not any(a.startswith("restart") for a in asked()), (code, answer))
code, answer = send(op="restart", ack=True)
check("then it is done, answered and in the log", code == 200 and answer.get("result", {}).get("seconds") == 3 and len(logged("dbmem.restart")) == 1, (code, answer, logged("dbmem.restart")))
finish()
