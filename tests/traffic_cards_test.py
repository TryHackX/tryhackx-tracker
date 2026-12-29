"""Every card of the Traffic page works by itself: its script comes with it, whatever else is on or off.  python tests/run.py traffic_cards"""
import json
import os
import time

import _lib
from _lib import ADMIN_PASS, ROOT, Browser, StandIn, check, finish, settings, site

helper = StandIn("cards")
answers, asked, HELPER = helper.says, helper.asked, helper.command
STATUS = {"ok": True, "unit": "opentracker", "active": True, "cpus": 6, "workers": 6, "workers_consistent": True, "nice": -2, "cpu_weight": 100, "cpu_affinity": "0 2-5", "limit_nofile": 65536,
          "running": {"pid": 9, "nice": -2, "limit_nofile": 65536, "cpu_affinity": "0,2-5", "workers": 4}, "threads": [], "confs": [], "other_dropins": [], "overridden": []}
answers(status=STATUS)
CARDS = {"net": ({"net_limit_cmd": HELPER}, "iplists-card", "admin-iplists.js"), "performance": ({"ot_perf_cmd": HELPER}, "ot-card", "admin-otperf.js"),
         "buffers": ({"sysctl_cmd": HELPER, "sysctl_enabled": "1"}, "sysctl-card", "admin-sysctl.js"), "memory": ({"dbmem_cmd": HELPER, "dbmem_enabled": "1"}, "dbmem-card", "admin-dbmem.js"),
         "instances": ({"ot_cluster_cmd": HELPER, "ot_cluster_enabled": "1"}, "cluster-card", "admin-cluster.js"), "synchronisation": ({"livesync_cmd": HELPER, "livesync_enabled": "1"}, "livesync-card", "admin-livesync.js"),
         "probe": ({"tuner_enabled": "1"}, "tn-card", "admin-tuner.js")}
OFF = {k: "" if k.endswith("_cmd") else "0" for values, _, _ in CARDS.values() for k in values}
base = site()
owner = Browser(base).sign_in()
for name, (values, card, script) in CARDS.items():
    settings(**{**OFF, **values})
    page = owner.page("?action=admin-traffic")[1]
    others = [s for n, (_, _, s) in CARDS.items() if n != name and "/" + s in page]
    drawn = 'id="%s"' % card in page
    check("the card alone: " + name, drawn and "/" + script in page and not others, (drawn, "/" + script in page, others))
settings(**OFF)
page = owner.page("?action=admin-traffic")[1]
check("with everything off there is neither a card nor a script", not [s for _, c, s in CARDS.values() if 'id="%s"' % c in page or "/" + s in page])

code, answer = owner.call("admin/tracker_service_status")
check("the dashboard hears whether the tracker's service is watched at all", code == 200 and isinstance(answer.get("enabled"), bool), (code, answer))

settings(ot_perf_cmd=HELPER, ot_cpu_affinity="0,2-5", ot_nice="-2", ot_cpu_weight="100", ot_limit_nofile="65536")
code, answer = owner.call("admin/ot_status&fresh=1")
check("cores written with a comma are the ones systemd writes with a space", answer.get("in_sync") is True, answer.get("in_sync"))
check("what runs is told apart from what will run after a restart", answer.get("after_restart") == [{"key": "workers", "now": 4, "next": 6}], answer.get("after_restart"))
with open(os.path.join(ROOT, "config", "net_state.json"), "w", encoding="utf-8") as f:
    json.dump({"ot_apply_pending": True}, f)
answers(reset={"ok": True, "removed": False, "deferred": True}, apply={"ok": True, "applied": False, "deferred": True, "file": "/x"})
code, answer = owner.post("admin/ot_apply", {"op": "reset", "password": ADMIN_PASS})
check("a file the panel cannot delete is not \"nothing to delete\"", code == 200 and answer.get("deferred") is True and "within a minute" in answer.get("message", ""), (code, answer))
code, answer = owner.call("admin/ot_status&fresh=1")
check("… the card says what waits, and the reset is what waits, not the apply before it", answer.get("pending") == "reset", answer.get("pending"))
owner.post("admin/ot_apply", {"op": "apply", "password": ADMIN_PASS})
check("… the later button counts", owner.call("admin/ot_status&fresh=1")[1].get("pending") == "apply")
answers(reset={"ok": True, "removed": True, "deferred": False})
owner.post("admin/ot_apply", {"op": "reset", "password": ADMIN_PASS})
check("… and a file that is gone leaves nothing waiting", owner.call("admin/ot_status&fresh=1")[1].get("pending") == "" and asked()[-1] == "reset", asked())

answers(workers={"ok": True, "files_changed": 2})
code, answer = owner.post("admin/ot_apply", {"op": "workers", "workers": 4, "password": ADMIN_PASS})
check("the number of threads goes to the root program and into Settings", code == 200 and asked()[-1].startswith("workers") and "4" in asked()[-1].split() and _lib.value("SELECT `value` FROM settings WHERE `key` = 'ot_udp_workers'") == "4", (code, answer, asked()[-1]))
check("… nonsense does not, nor anything without the password", [owner.post("admin/ot_apply", {"op": "workers", **bad})[0] for bad in ({"workers": 0, "password": ADMIN_PASS}, {"workers": 9999, "password": ADMIN_PASS}, {"workers": 2})] == [400, 400, 403])

settings(**{**OFF, "sysctl_cmd": HELPER, "sysctl_enabled": "1", "dbmem_cmd": HELPER, "dbmem_enabled": "1", "ot_cluster_cmd": HELPER, "ot_cluster_enabled": "1"})
answers(check={"ok": False, "error": "no"})
said = {}
for endpoint in ("sysctl_test", "dbmem_test", "ot_cluster_test"):
    said[endpoint] = json.dumps(owner.post("admin/" + endpoint, {})[1])
check("no advice holds the folder of somebody else's server", not [e for e, text in said.items() if "/var/www/" in text], said)
finish()
