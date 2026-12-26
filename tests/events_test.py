"""The marks on the panel's traffic chart: what the janitor writes from one minute to the next, what is joined, who is named, and the chart with its list.
python tests/run.py events_test"""
import json
import os
import time

import _lib
from _lib import change, check, php, rows, settings

_lib.guard()
_lib.keep_settings()
FILE = os.path.join(_lib.ROOT, "config", "site_events.json")
KEPT = open(FILE, "rb").read() if os.path.exists(FILE) else None
settings(default_language="en", net_monitor_enabled=1, net_sample_seconds=60)
site = _lib.site()
now = int(time.time())
START = {"at": now - 7200, "version": "1.0.0", "mode": "whitelist", "limit": 95000, "applied": 0, "boot": now - 900000, "tracker": now - 800000, "silent": 0}
RUN = """require_once 'includes/siteevents.php'; @unlink(siteEventsFile()); $db->exec('DELETE FROM system_events');
foreach ($data as $is) siteEventsTick($db, $cfg, (int)$is['at'], $is);
echo json_encode(siteEvents($db, 0, time() + 10));"""


def run(*steps):
    out, was = [], dict(START)
    for s in steps:
        was = {**was, **s}
        out.append(was)
    return json.loads(php(RUN, out))


got = run({}, {"at": now - 7140}, {"at": now - 7080})
check("a quiet hour leaves no mark", got == [], got)
got = run({}, {"at": now - 7140, "tracker": now - 7150}, {"at": now - 7080, "tracker": now - 7152})
check("a restart of the tracker is one mark, at the moment it started", len(got) == 1 and got[0]["kind"] == "restart" and got[0]["ts"] == now - 7150, got)
got = run({}, {"at": now - 7140, "mode": "blacklist"})
check("a change of the mode names both, and the schedule when nobody pressed a button", len(got) == 1 and got[0]["text"] == "Mode of the list: whitelist → blacklist" and got[0]["who"] == "the schedule", got)
got = run({}, {"at": now - 7140, "limit": 80000, "applied": now - 7150}, {"at": now - 7080, "limit": 70000, "applied": now - 7090}, {"at": now - 7020, "limit": 60000, "applied": now - 7030}, {"at": now - 1000, "limit": 0, "applied": now - 1000})
check("changes of the limit within an hour are one, a later one stands alone", [e["text"] for e in got if e["kind"] == "limit"] == ["Packet limit: 95,000 → 60,000 (changes: 3)", "Packet limit: 60,000 → no limit"], got)
check("… and a hole of more than ten minutes in the measurements is a mark as well", [e["kind"] for e in got].count("gap") == 1 and "1 h" in [e for e in got if e["kind"] == "gap"][0]["text"], got)
got = run({}, {"at": now - 7140, "silent": now - 7170}, {"at": now - 7080, "silent": now - 7170})
check("a tracker that does not answer is told while it lasts", [e["text"] for e in got] == ["The tracker does not answer"], got)
got = run({}, {"at": now - 7140, "silent": now - 7170}, {"at": now - 7080, "silent": now - 7170}, {"at": now - 6900, "silent": 0})
check("… and afterwards for how long", len(got) == 1 and "did not answer for 4 min" in got[0]["text"], got)
change("DELETE FROM audit_log WHERE action = 'netlimit.apply'")
change("INSERT INTO audit_log (`at`, actor_type, actor_name, action, action_group, ok) VALUES (FROM_UNIXTIME(?), 'owner', 'panel', 'netlimit.apply', 'machine', 1)", now - 7145)
got = run({}, {"at": now - 7140, "limit": 80000, "applied": now - 7150}, {"at": now - 7080, "version": "1.0.1"})
check("who pressed the button is named", got[0]["who"] == "panel" and got[1]["text"] == "Version of the site: 1.0.0 → 1.0.1", got)
real = json.loads(php("require_once 'includes/siteevents.php'; @unlink(siteEventsFile()); siteEventsTick($db, $cfg); $a = json_decode(file_get_contents(siteEventsFile()), true); echo json_encode([siteEventsTick($db, $cfg), $a]);"))
check("the real minute is read without a mark of its own", real[0] == 0 and real[1]["version"] and real[1]["mode"] in ("whitelist", "blacklist"), real)

run({}, {"at": now - 7140, "limit": 80000, "applied": now - 7150}, {"at": now - 7080, "tracker": now - 7090}, {"at": now - 1000})
change("DELETE FROM net_samples")
for i in range(130):
    change("INSERT INTO net_samples (ts, span, pps_total, pps_passed, ping_x10) VALUES (?, 60, ?, ?, 4)", now - 7800 + i * 60, 40000 + i * 90, 39000 + i * 90)
owner = _lib.Browser(site).sign_in()
code, r = owner.call("admin/net_samples&range=6h")
check("the chart gets the marks of its time", code == 200 and [e["kind"] for e in r["events"]] == ["limit", "restart", "gap"], r.get("events"))
code, r = owner.call("admin/net_samples&range=1h")
check("… and only those", code == 200 and [e["kind"] for e in r["events"]] == [], r.get("events"))
code, _ = _lib.Browser(site).call("admin/net_samples&range=6h")
check("a visitor sees none", code in (401, 403, 404), code)

seen = _lib.window(owner, 1366, 900)
if seen is None:
    _lib.skip("the chart in a browser", "Playwright is not installed")
else:
    seen.goto(site + "?action=admin-traffic&lang=en")
    seen.click("#net-ranges button[data-range='6h']")
    seen.wait_for_selector("#net-events-list li")
    got = seen.evaluate("[...document.querySelectorAll('#net-events-list li')].map(l => l.textContent)")
    check("under the chart they stand in words, the newest first, with the number of the mark", len(got) == 3 and got[0].startswith("1") and "No measurements" in got[0] and got[2].startswith("3") and "80,000" in got[2], got)
    check("no script broke on the way", seen.errors == [], seen.errors[:3])
if KEPT is None:
    if os.path.exists(FILE):
        os.unlink(FILE)
else:
    open(FILE, "wb").write(KEPT)
_lib.finish()
