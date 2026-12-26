"""The stability probe is a program of its own, and its card still speaks the reader's language.  python tests/run.py tuner_words"""
import json
import os
import re
import sys
import time

import _lib
from _lib import ROOT, change, check, php, settings, value

_lib.guard()
sys.dont_write_bytecode = True
sys.path.insert(0, os.path.join(ROOT, "tools"))
import tuner  # noqa: E402

words = {lang: json.loads(php("echo json_encode(require 'lang/' . $data . '.php');", lang)) for lang in ("en", "pl")}
off = [k for k, text in tuner.SAY.items() if words["en"].get("js.tuner.say_" + k) != text]
check("every sentence of the probe stands in the dictionary, word for word", off == [], off)
extra = [k for k in words["en"] if k.startswith("js.tuner.say_") and k[13:] not in tuner.SAY]
check("… and the dictionary has none that it never says", extra == [], extra)
with open(os.path.join(ROOT, "tools", "tuner.py"), encoding="utf-8") as f:
    program = f.read()
with open(os.path.join(ROOT, "includes", "tuner.php"), encoding="utf-8") as f:
    server = f.read()
used = set(re.findall(r"say\('([a-z_]+)'", program)) | set(re.findall(r"'(no_reading|unknown_share)'\)", program))
check("every sentence is one the program can come to", used == set(tuner.SAY), used ^ set(tuner.SAY))
phases = set(re.findall(r"phase='([a-z]+)'", program)) | set(re.findall(r"\['phase'\] = '([a-z]+)'", server))
check("every stage of a run has a word", {"requested", "baseline", "done"} <= phases and [p for p in phases if "js.tuner.phase_" + p not in words["pl"]] == [], phases)

one = tuner.say("stopped_at", pps=95000, why=tuner.say("harm_load", **{"from": 0.5, "to": 1.25, "add": 0.35}))
check("a sentence is written in English with its numbers, and its key and values beside it", one == "stopped at 95,000 pps: load rose from 0.5 to 1.25 per core, more than the 0.35 this run is allowed to add"
      and one.part == {"key": "stopped_at", "vars": {"pps": 95000, "why": {"key": "harm_load", "vars": {"from": 0.5, "to": 1.25, "add": 0.35}}}}, (one, one.part))
check("a word of the firewall that looks like a place in the sentence stays as it is", tuner.say("not_set", pps=5000, out="bad :pps") == "could not set 5,000 pps: bad :pps")

steps = [{"limit_pps": 60000, "ok": True, "harm": "", "harm_kind": "", "served_pps": 58000.0, "dropped_pps": 42000.0, "load_per_core": 0.5, "retrans_pct": 1.2, "ping_loss_pct": 0.0},
         {"limit_pps": 90000, "ok": False, "harm": tuner.say("harm_port", port="2302", n=1234), "harm_kind": "collateral", "served_pps": 80000.0, "dropped_pps": 20000.0, "load_per_core": 0.6,
          "retrans_pct": None, "ping_loss_pct": None}]
steps[1]["harm_part"] = steps[1]["harm"].part
report = tuner.summarise(steps, 100000, 70000, tuner.say("stopped_at", pps=90000, why=steps[1]["harm"]), baseline_outside={"retrans_pct": 1.5, "ping_loss_pct": None})
check("the report has the summary in English and by its keys", report["summary"].startswith("About 100,000 packets") and [p.get("key") for p in report["summary_parts"]]
      == ["arriving", "before", "refused_now", "safe", "ended"], report)

settings(tuner_enabled=1, net_limit_cmd="sudo -n /nowhere/helper.sh", default_language="pl")
STATE = os.path.join(ROOT, "config", "tuner_state.json")
owner = _lib.Browser(_lib.site()).sign_in()
page = _lib.window(owner)


def shown(**state):
    """What the card says in Polish with this in the probe's file."""
    with open(STATE, "w", encoding="utf-8") as f:
        json.dump({"running": False, "phase": "done", "updated_at": int(time.time()), "what": "inbound", **state}, f)
    page.goto(owner.base + "?action=admin-traffic&lang=pl")
    page.wait_for_function("() => document.querySelector('#tn-grid').textContent !== ''")
    return {k: re.sub(r"\s+", " ", page.inner_text("#tn-" + k)).lower() if page.is_visible("#tn-" + k) else "" for k in ("grid", "progress", "report", "note")}


if page:
    now = shown(steps=steps, report=report)
    check("the card says the stage, the step and the report in the reader's language", "zakończony" in now["grid"] and "na porcie 2302" in now["progress"] and "docierało około 100 000 pakietów" in now["report"]
          and "1,5 %" in now["report"] and "1234" in now["report"].replace("\u00a0", "").replace(" ", "") and not re.search(r"\b(the|was|were|packets)\b", now["report"]), now["report"])
    now = shown(phase="failed", error=str(tuner.say("throttled")), error_part=tuner.say("throttled").part, steps=[])
    check("… and why it did not start", "mocno zdław" in now["note"] and "nieudany" in now["grid"], now)
    old = shown(steps=[{**steps[1], "harm_part": None}], report={"summary": "About 5 packets a second were arriving.", "inconclusive": "", "suggested_safe": None, "suggested_minimum": None})
    check("a file from before the keys is shown as it was written", "about 5 packets a second" in old["report"] and "another service" in old["progress"], old)
    check("no script failed", page.errors == [], page.errors)
os.remove(STATE)
_lib.finish()
