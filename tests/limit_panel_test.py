"""The Traffic page's requests about the limit, the lists and the probe, with a stand-in for the root program.  python tests/run.py limit_panel"""
import json
import os
import time

from _lib import ADMIN_PASS, ROOT, Browser, StandIn, account, check, finish, rows, settings, site, value

STATUS = {"ok": True, "nft": True, "mode": "limit", "table": True, "pps": 90000, "burst": 2000, "port": 6969, "version": 2, "cfg": "x", "cap": 0, "file_matches": True, "persistent": True,
          "counters": {}, "egress": {"table": False, "rules": 0}, "manual_rules": []}
helper = StandIn("limit", 'cat "$here/$1.json"\ngrep -q \'"ok": true\' "$here/$1.json"\n')
answers, asked = helper.says, helper.asked
PROBE, NET = os.path.join(ROOT, "config", "tuner_state.json"), os.path.join(ROOT, "config", "net_state.json")


def state(path, **values):
    with open(path, "w", encoding="utf-8") as f:
        json.dump(values, f)


def setting(key):
    return value("SELECT `value` FROM settings WHERE `key` = ?", key)


answers(status=STATUS, set={"ok": True, "applied": True, "mode": "replace", "saved": True, "persistent": True}, off={"ok": True, "table_deleted": True},
        monitor={"ok": True, "applied": True, "mode": "count"}, egress={"ok": True, "applied": True})
settings(net_limit_cmd=helper.command, net_limit_enabled="1", net_limit_pps="90000", net_limit_burst="2000", net_limit_ceiling="110000", tuner_enabled="1", users_enabled="1")
owner = Browser(site()).sign_in()


def send(endpoint, **body):
    return owner.post("admin/" + endpoint, {"password": ADMIN_PASS, **body})


def logged(action):
    return rows("SELECT ok FROM audit_log WHERE action LIKE ?", action)


code, answer = send("net_apply", op="apply", pps=120000, burst=2000, port=6969)
check("a limit over \"Never more than\" is refused, with both numbers", code == 400 and "120" in answer.get("error", "") and "110" in answer["error"] and not asked("set"), (code, answer))
code, answer = send("net_apply", op="apply", pps=100000, burst=2000, port=6969)
check("one below it is loaded and remembered", code == 200 and asked("set")[-1].startswith("set 100000 2000 6969") and setting("net_limit_pps") == "100000", (code, answer))
answers(set={"ok": False, "error": "nft rejected the generated ruleset"})
code, answer = send("net_apply", op="apply", pps=80000, burst=2000, port=6969)
check("a refused one is an error, and Settings keep the limit that is in force", code == 500 and setting("net_limit_pps") == "100000", (code, answer))
code, answer = owner.call("admin/net_status")
check("… the card has the refusal, the reason and who asked", "nft rejected" in answer["apply_error"]["text"] and answer["apply_error"]["words"] and answer["configured"]["ceiling"] == 110000, answer.get("apply_error"))
answers(set={"ok": True, "applied": True, "mode": "replace", "saved": True, "persistent": True})

code, answer = owner.post("admin/save_settings", {"net_limit_ceiling": "0"})
check("\"Never more than\" is not lifted without the password", code == 403 and answer.get("reauth_required") and "net_limit_ceiling" in answer.get("reauth_keys", []) and setting("net_limit_ceiling") == "110000", (code, answer))
for sent, kept in (("500", "1000"), ("-5", "0"), ("250000", "250000")):
    owner.post("admin/save_settings", {"net_limit_ceiling": sent, "confirm_password": ADMIN_PASS})
    check("… %s is saved as %s" % (sent, kept), setting("net_limit_ceiling") == kept, setting("net_limit_ceiling"))

def last_error(**more):
    now = int(time.time())
    state(NET, status=STATUS, status_at=now, last_error="nft went away once", last_error_at=now - 60, **more)
    return owner.call("admin/net_status")[1]["last_error"]


check("a reading that failed is on the card until a later one works", last_error(last_ok_at=0) == "nft went away once" and last_error(last_ok_at=int(time.time()) - 5) is None, last_error(last_ok_at=0))
os.remove(NET)

state(PROBE, running=True, phase="running", updated_at=int(time.time()), steps=[{"limit_pps": 80000}], what="inbound")
n = len(asked("set"))
refused = {op: send("net_apply", op=op, pps=70000)[0] for op in ("apply", "monitor", "off", "egress", "restore")}
check("while the probe runs nothing else moves the limit", set(refused.values()) == {409} and len(asked("set")) == n and not asked("off"), refused)
check("… nor the lists", send("ip_list_action", op="push", enabled=True)[0] == 409 and setting("net_lists_enabled") == "0")
code, answer = send("net_apply", op="panic")
with open(PROBE, encoding="utf-8") as f:
    probe = json.load(f)
check("\"Throttle hard\" works, and stops the probe", code == 200 and asked("set")[-1].startswith("set 10000 ") and probe.get("cancel"), (code, answer, probe))
code, answer = send("tuner", op="start", steps=4, dwell=30)
check("a probe is not started over a live one", code == 409, (code, answer))
state(PROBE)
code, answer = send("tuner", op="start", steps=4, dwell=30)
check("… nor while \"Throttle hard\" lasts", code == 409 and "Throttle hard" in answer.get("error", ""), (code, answer))
code, answer = send("net_apply", op="apply", pps=95000, burst=2000, port=6969)
check("a limit set in that time ends it and says so", code == 200 and "over" in answer["message"] and json.load(open(NET, encoding="utf-8"))["panic"]["until"] == 0, answer)

state(PROBE, running=False, phase="done", updated_at=int(time.time()), steps=[{"limit_pps": 80000}], what="inbound", report={"suggested_safe": 80000})
answers(set={"ok": False, "error": "busy"})
before = len(logged("%tuner%"))
code, answer = send("tuner", op="apply", pps=80000)
check("a value of the report the firewall refuses is an error", code == 500 and setting("net_limit_pps") == "95000", (code, answer))
answers(set={"ok": True, "applied": True, "mode": "replace", "saved": True, "persistent": True})
code, answer = send("tuner", op="apply", pps=80000)
check("… and one it takes is the limit of Settings too, so no later load brings the old one back", code == 200 and setting("net_limit_pps") == "80000" and setting("net_limit_enabled") == "1", (code, answer))
code, answer = send("tuner", op="status")
check("the card shows what a run would try before it is started", answer["plans"]["inbound"] == [72000, 90000] or answer["plans"]["ceiling"] == 250000, answer.get("plans"))

settings(net_limit_enabled="0")
code, answer = send("ip_list_action", op="push", enabled=True)
check("\"Push to firewall\" without a limit is refused and switches nothing on", code == 400 and setting("net_lists_enabled") == "0", (code, answer))
settings(net_limit_enabled="1", net_limit_trusted="192.0.2.77", net_limit_blocked="198.51.100.9")
code, made = owner.post("admin/ip_list_action", {"op": "create", "name": "Mine", "kind": "block", "mode": "hard", "source": "manual", "text": "192.0.2.0/24\n5.188.0.0/16"})
check("a list is made without a password, and only in the panel", code == 200 and setting("net_lists_dirty") == "1" and not os.path.exists(os.path.join(ROOT, "config", "net_sets.txt")), (code, made))
settings(net_lists_enabled="1")
code, answer = owner.call("admin/ip_lists")
check("the owner sees what waits, and which trusted address a list covers", answer["waiting"] is True and [c["manual"] for c in answer["conflicts"]] == ["192.0.2.77"], (answer.get("waiting"), answer.get("conflicts")))
account("watcher", ["panel.access", "panel.traffic.view"])
code, answer = Browser(owner.base).member("watcher").call("admin/ip_lists")
check("somebody who may only look gets the numbers, not the owner's addresses", code == 200 and "192.0.2.77" not in json.dumps(answer) and "198.51.100.9" not in json.dumps(answer)
      and answer["manual_count"] == 1 and answer["blocked_count"] == 1 and answer["conflicts_count"] == 1, (code, {k: v for k, v in answer.items() if k != "lists"}))
code, answer = send("ip_list_action", op="push", enabled=True)
check("a push hands the lists over and nothing waits any more", code == 200 and "--sets=" in asked("set")[-1] and setting("net_lists_dirty") == "0", (code, answer, asked("set")[-1]))
finish()
