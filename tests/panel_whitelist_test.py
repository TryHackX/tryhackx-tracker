"""The panel's Whitelist page: long lists, the search among bans, the bans of API addresses, one line for one fault.  python tests/run.py panel_whitelist"""
import glob
import json
import os
import re
import shutil
import subprocess
import tempfile

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, site, skip, value

_lib.guard()
settings(tracker_mode="whitelist", whitelist_path=os.path.join(_lib.FILES, "no-such-folder", "whitelist").replace("\\", "/"), api_enabled=1, api_ban_exempt_ips="", default_language="pl")
BASE = site()
owner = Browser(BASE).sign_in()

A, B = "1234abcd" + "e" * 32, "5678" * 10
change("INSERT INTO banned_hashes (info_hash, reason, source, name) VALUES (?, 'zgłoszenie DMCA #987', 'admin', 'First')", A)
change("INSERT INTO banned_hashes (info_hash, reason, source, name) VALUES (?, 'case #1234, 100% sure', 'admin', 'Second')", B)
found = lambda text: {r["info_hash"] for r in owner.call("admin/fetch_banned&search=" + text.replace("%", "%25").replace("#", "%23"))[1]["rows"]}
check("a number is looked for in the reason as well as at the beginning of a hash", found("1234") == {A, B}, found("1234"))
check("… with the mark in front, in the reason", found("#1234") == {B})
check("… letters a hash may hold too", found("dmca") == {A} and found("First") == {A})
check("a whole hash finds that one", found(A.upper()) == {A} and found("f" * 40) == set())
check("a mark of the database's own language is a mark", found("100%") == {B} and found("1%4") == set())

ban = lambda ip, days, reason="": owner.post("admin/api_ban_add", {"ip": ip, "days": days, "reason": reason})[1]
active = lambda: [r["ip"] for r in owner.call("admin/fetch_api_bans&status=active")[1]["rows"]]
blocked = lambda ip: json.loads(php("echo json_encode(apiIsBanned($db, $cfg, $data));", ip))
first = ban("203.0.113.7", 30, "first")
again = ban("203.0.113.7", 90, "second")
check("a second ban of an address makes the first one last longer", again["extended"] and again["id"] == first["id"] and active() == ["203.0.113.7"] and again["expires_at"] > first["expires_at"], (first, again))
check("… never shorter", ban("203.0.113.7", 1)["expires_at"] == again["expires_at"])
for ip in ("2001:db8:0:1::5", "2001:db8:0:1::9"):
    change("INSERT INTO api_bans (ip, ip_bucket, reason, endpoint, expires_at) VALUES (?, ?, 'bad_key', 'x', NOW() + INTERVAL ? DAY)", ip, php("echo ipBucket($data);", ip), 5 if ip.endswith("5") else 9)
twin = value("SELECT id FROM api_bans WHERE ip = '2001:db8:0:1::5'")
check("two bans of one network, as two requests in the same second leave them", blocked("2001:db8:0:1::77"))
check("lifting one lets the whole network in", owner.post("admin/api_ban_lift", {"id": twin})[1]["lifted"] and active() == ["203.0.113.7"]
      and not blocked("2001:db8:0:1::77"), active())
change("UPDATE api_bans SET lifted_at = NULL, lifted_by = NULL WHERE ip LIKE '2001:%'")
php("require_once 'includes/schema/steps.php'; schemaApiBanTwins($db);")
left = rows("SELECT ip, TIMESTAMPDIFF(DAY, NOW(), expires_at) AS days FROM api_bans WHERE lifted_at IS NULL ORDER BY ip")
check("the upgrade leaves one ban of an address, with the latest end", [r["ip"] for r in left] == ["2001:db8:0:1::9", "203.0.113.7"] and left[0]["days"] >= 8, left)

state = owner.call("admin/whitelist_status")[1]
faults = [w for w in state["warnings"] if w.get("code") == "file_problem"]
check("a list that cannot be written is one warning, known by its code in every language", len(faults) == 1 and faults[0]["text"].startswith("Problem z plikiem") and not state["permissions"]["ok"], state["warnings"])
sentences = []
for path in glob.glob(os.path.join(_lib.ROOT, "assets", "js", "*.js")):
    text = open(path, encoding="utf-8").read()
    sentences += [os.path.basename(path) + ": " + m.group(0) for m in re.finditer(r"""(?:startsWith|endsWith|indexOf|includes)\((['"])[A-Z][^'"]* [^'"]*\1|\.(?:error|text|message) ?[!=]== ?(['"])[^'"]* [^'"]*\2""", text)]
check("no script compares a sentence: in another language it is another one", sentences == [], sentences)

page = _lib.scripts("admin-wl-core")
part = page[page.index("    const PACK = "):page.index("    document.addEventListener('DOMContentLoaded'")]
turns = page[page.index("    const turns = {};"):page.index("    const BAN_SRC = ")]
script = "const window = {};\n" + open(os.path.join(_lib.ROOT, "assets", "js", "hash-input.js"), encoding="utf-8").read() + """
const t = { key: (k, v) => k + JSON.stringify(v || {}), num: (n) => n };
class Event {}
const document = { activeElement: null, body: {} };
let refuse = 0; const asked = [];
const apiCall = async (endpoint, method, body) => { const n = body.input.split('\\n').length; asked.push(n); return asked.length === refuse ? { error: 'no' } : { success: true, n }; };
""" + turns + part + """
(async () => {
    const out = {}, run = async (count, stop) => {
        refuse = stop; asked.length = 0; let got = 0;
        const box = { value: Array.from({ length: count }, (_, i) => i.toString(16).padStart(40, '0')).join(', '), dispatchEvent() {} }, button = {}, status = {};
        const done = await sendPacks(box, button, status, 'x', {}, (r) => { got += r.n; });
        return { asked: asked.slice(), got, sent: done.sent, all: done.all, refused: !!done.refused, left: window.splitHashInput(box.value).length, button: button.disabled, said: partSent(done) };
    };
    out.all = await run(620, 0); out.stopped = await run(1200, 2); out.short = await run(3, 0);
    const one = turn('a'), other = turn('b'), two = turn('a');
    out.turns = [one(), other(), two()];
    process.stdout.write(JSON.stringify(out));
})();
"""
if not shutil.which("node"):
    skip("a long list goes in packs", "node is not here")
    finish()
with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8") as f:
    f.write(script)
done = subprocess.run(["node", f.name], capture_output=True, text=True, encoding="utf-8")
os.unlink(f.name)
got = json.loads(done.stdout) if done.returncode == 0 else {"all": done.stderr[:500], "stopped": {}, "short": {}, "turns": []}
check("620 hashes go in two packs and all are taken", got["all"] == {"asked": [500, 120], "got": 620, "sent": 620, "all": 620, "refused": False, "left": 0, "button": False, "said": ""}, got["all"])
check("a refused pack stops the sending, and what was not taken stays in the box", got["stopped"].get("asked") == [500, 500] and got["stopped"].get("left") == 700 and '"n":500,"all":1200' in got["stopped"].get("said", ""), got["stopped"])
check("a short one is one request", got["short"].get("asked") == [3] and got["short"].get("left") == 0, got["short"])
check("only the newest question of its kind is answered", got["turns"] == [False, True, True], got["turns"])
finish()
