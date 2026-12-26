"""A change of the kernel's network buffers from the panel: looked at first, asked for with the password, one at a time, on trial until somebody says yes.  python tests/run.py sysctl_panel"""
import json
import os

from _lib import ADMIN_PASS, ROOT, Browser, StandIn, check, finish, php, settings, site

helper = StandIn("sysctl")
STATUS = {"ok": True, "values": {"rmem_max": "212992", "rmem_default": "212992", "udp_mem": "100 200 300"}, "mem_total_kb": 12000000, "page_size": 4096, "cpus": 4, "counters": {}, "baseline": {}, "conflicts": [], "files": [],
          "netns_shared": True, "systemd_run": True, "armed": None}
helper.says(status=STATUS, preview={"ok": True, "file": "/etc/sysctl.d/99-tracker-panel.conf", "content": "net.core.rmem_max = 8388608\n"},
            arm={"ok": True, "deadline": 4102444800, "watchdog": "systemd", "keys": ["rmem_max"], "all_landed": True}, confirm={"ok": True}, cancel={"ok": True}, revert={"ok": True})
settings(sysctl_cmd=helper.command, sysctl_enabled="1", net_limit_auto="0")
owner = Browser(site()).sign_in()


def send(op, password=ADMIN_PASS, **more):
    return owner.post("admin/sysctl_apply", {"op": op, "password": password, **more})


def state():
    path = os.path.join(ROOT, "config", "net_state.json")
    if not os.path.isfile(path):
        return {}
    with open(path, encoding="utf-8") as f:
        return json.load(f).get("sysctl") or {}


tick = lambda: json.loads(php("langInit([], 'en'); echo json_encode(sysctlTick($cfg));"))
BIG = {"values": {"rmem_max": "8388608"}}

code, answer = send("preview", "", **BIG)
check("a look at the file needs no password and changes nothing", code == 200 and "8388608" in answer["content"] and helper.asked() == ["preview rmem_max=8388608"] and not state().get("request"), (code, answer, helper.asked()))
refused = [send("arm", "", **BIG)[0], send("arm", "wrong", **BIG)[0], send("arm", values={})[0], send("arm", values={"rmem_max": "12"})[0], send("arm", values={"kernel.panic": "1"})[0], send("sideways")[0]]
check("without the password, without a value, with a wrong one or for another key nothing is asked for", refused == [403, 403, 400, 400, 400, 400] and not state().get("request"), refused)
code, answer = send("arm", values={"rmem_default": "8388608"})
check("a value every program on the machine gets wants a second yes", code == 409 and answer.get("need_ack") == ["rmem_default"], (code, answer))
helper.says(status={**STATUS, "systemd_run": False})
code, answer = send("arm", **BIG)
check("… and so does a machine where nobody would undo it by himself", code == 409 and answer.get("need_ack_no_watchdog") is True, (code, answer))
helper.says(status={**STATUS, "netns_shared": False})
check("where PHP sees a network of its own the panel says no", send("arm", **BIG)[0] == 409 and not state().get("request"))
helper.says(status=STATUS)

code, answer = send("arm", **BIG)
waiting = state().get("request", {})
check("with the password it waits for the background job", code == 200 and answer["queued"] and waiting.get("op") == "arm" and waiting.get("pairs") == ["rmem_max=8388608"] and waiting.get("nonce") == answer["nonce"], (code, answer, waiting))
check("… a second one waits its turn, and the first can be called off", send("arm", **BIG)[0] == 409 and send("cancel")[0] == 200 and not state().get("request") and send("cancel")[0] == 400 and send("confirm")[0] == 400)
nonce = send("arm", **BIG)[1]["nonce"]
done = tick()
seconds = helper.asked("arm")[-1].split()
check("the job starts the trial with the values, the time and the mark of the request", done["did"] == "arm" and done["ok"] and seconds[2:] == [nonce, "rmem_max=8388608"] and int(seconds[1]) >= 60 and state()["armed"]["nonce"] == nonce, (done, seconds))
check("keeping it takes the password", send("confirm", "wrong")[0] == 403 and not helper.asked("confirm"))
code, answer = send("confirm")
check("… and then the root program hears which trial is kept", code == 200 and helper.asked("confirm") == ["confirm " + nonce] and not state().get("armed"), (code, answer, helper.asked("confirm")))
send("arm", **BIG)
tick()
code, answer = send("cancel")
check("a trial is ended at once, without waiting for the job", code == 200 and helper.asked("cancel") == ["cancel"] and not state().get("armed"), (code, answer))
code, answer = send("revert")
check("everything is put back by the job", code == 200 and answer["queued"] and tick()["did"] == "revert" and helper.asked("revert") == ["revert"], (code, answer))
finish()
