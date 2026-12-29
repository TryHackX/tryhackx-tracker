"""What the public checks say is what the tracker does: is it registered, is it blocked, who asked for what.  python tests/run.py public_checks"""
import json
import os
import shutil
import subprocess
import tempfile

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, site, skip, value

_lib.guard()
LIST, BLACK = (os.path.join(_lib.FILES, name).replace("\\", "/") for name in ("whitelist", "blacklist"))
open(BLACK, "a").close()
settings(tracker_mode="whitelist", whitelist_path=LIST, blacklist_path=BLACK, blocks_joined_at=1, transparency_enabled=1, transparency_per_page=10, recaptcha_enabled=0, api_enabled=1, api_ban_exempt_ips="127.0.0.1",
         rate_limit_block_check=100000, rate_limit_status=100000, opentracker_service_name="", users_enabled=1, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1)
BASE = site()
owner, guest = Browser(BASE).sign_in(), Browser(BASE)
guest.page("?action=status")
STATES = {"live": ("none", "none", 0), "approved": ("approved", "passed", 0), "probing": ("none", "probing", 0), "review": ("pending", "none", 0), "rejected": ("rejected", "none", 0),
          "failed": ("none", "failed", 0), "banned": ("none", "none", 1)}
H = {name: "%040x" % (0xc0de0 + n) for n, name in enumerate(STATES)}
for name, (review, probe, banned) in STATES.items():
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, review_status, probe_status, banned) VALUES (?, ?, 'api', '', '', ?, ?, ?)", H[name], name, review, probe, banned)
change("INSERT INTO banned_hashes (info_hash, source) VALUES (?, 'admin')", H["banned"])
php("whitelistRegenerate($db, $cfg);")
served = set(open(LIST).read().split())
_, key = owner.post("admin/api_client_create", {"label": "Forum", "scope": "whitelist", "confirm_password": _lib.ADMIN_PASS})
partner = lambda endpoint, body=None: Browser(BASE).call(endpoint, "POST", body or {}, {"Authorization": "Bearer " + key["bearer"]})[1]
block = lambda one: guest.post("check_block", {"hash": one})[1]
look = lambda one: guest.call("whitelist_check&hash=" + one)[1]

said = {name: look(h) for name, h in H.items()}
check("the list the tracker reads has what it should", served == {H["live"], H["approved"], H["probing"]}, served)
check("the check of a registration says what the tracker serves", {n for n in H if said[n]["whitelisted"]} == {n for n in H if H[n] in served}, said)
check("… and why it does not serve the others", [said[n]["state"] for n in ("review", "rejected", "failed", "banned")] == ["review", "rejected", "failed", "banned"] and look("ab" * 20)["state"] is None)
check("the check of a block agrees", {n for n, h in H.items() if block(h)["whitelisted"]} == {n for n in H if H[n] in served})
check("… a blocked torrent is not registered as well", block(H["banned"])["blocked"] is True and block(H["banned"])["whitelisted"] is None)
answer = partner("v1/whitelist/status", {"items": list(H.values())})
told = {r["hash"]: r for r in answer["results"]}
check("a partner is told the same", {n for n in H if told[H[n]]["served"]} == {n for n in H if H[n] in served} and [told[H[n]]["status"] for n in STATES] == ["live", "live", "live", "pending", "rejected", "failed", "banned"], answer)
count = owner.call("admin/whitelist_status")[1]["counts"]["active"]
check("the counts are counts of what is served", count == len(served) and partner("v1/whitelist/ping")["whitelist_count"] == len(served), count)

A, B, C = "a1" * 20, "b2" * 20, "c3" * 20
put = lambda number, one, table="archives", **more: change("INSERT INTO `%s` (id, name, representative, company, email, objectTitle, link, infoHash, ip, add_message, checked, blocked, timestamp) VALUES (?, 'N', ?, ?, ?, 'Film', '', ?, '', '', 1, ?, NOW())"
                                                           % table, number, more.get("company", "Law"), more.get("company", "Law"), more.get("email", "n@example.org"), one, more.get("blocked", 1))
for mode in ("whitelist", "blacklist"):
    settings(tracker_mode=mode)
    owner.post("admin/banned_add", {"input": A, "reason": "x"})
    n = 100 if mode == "whitelist" else 200
    put(n, A)
    put(n + 1, A, company="Another")
    check(mode + ": a block with the name of who asked for it", block(A)["blocked"] is True and block(A)["company"] == "Law", block(A))
    owner.post("admin/whitelist_unban", {"hash": A})
    check(mode + ": the block is lifted on the Whitelist page and nobody says it is there", block(A)["blocked"] is False and "company" not in block(A) and value("SELECT COUNT(*) FROM archives WHERE infoHash = ? AND blocked = 1", A) == 0, block(A))
with open(BLACK, "a") as f:
    f.write(B + "\n")
check("open tracker: what only the file has is blocked as well", block(B)["blocked"] is True and block(B)["company"] is None, block(B))
with open(BLACK, "a") as f:
    f.write("not a hash\n")
owner.post("admin/banned_add", {"input": A, "reason": "x"})
code, answer = owner.post("admin/whitelist_import_blacklist", {})
check("… and one button takes what only the file has into the panel, once", code == 200 and answer["success"] and (answer["imported"], answer["invalid"]) == (1, 1) and answer["skipped"] >= 1
      and value("SELECT COUNT(*) FROM banned_hashes WHERE info_hash = ?", B) == 1 and owner.post("admin/whitelist_import_blacklist", {})[1]["imported"] == 0, (code, answer))
owner.post("admin/whitelist_unban", {"hash": A})

put(301, C, email="ann@example.org", blocked=0)
put(390, C, email="ann@example.org")
put(302, C, "reports", email="ann@example.org", blocked=0)
state = lambda query: guest.post("check_status", {"search_query": query, "email": "ann@example.org"})[1]
check("asked by the hash, the status page shows the newest report, wherever it is", state(C)["id"] == 390 and state(C)["archived"] is True, state(C))
check("… and whether the torrent is blocked now, not when the report was decided", state(C)["blocked"] is False)
owner.post("admin/banned_add", {"input": C, "reason": "x"})
check("… also when somebody blocked it later for another reason", state("301")["blocked"] is True)

change("DELETE FROM archives")
change("DELETE FROM reports")
for n in range(120):
    put(1000 + n, "%040x" % n, company="Company %03d" % ((n * 37) % 120), blocked=0)
seen = [r["company"] for page in range(1, 13) for r in guest.call("transparency&page=%d" % page)[1]["data"]]
check("a hundred and twenty companies with one request each: every one once", len(seen) == 120 and len(set(seen)) == 120, (len(seen), len(set(seen))))
settings(transparency_enabled=0)
check("the page that is switched off leads home", "trans-table" not in guest.page("?action=transparency")[1])

page = _lib.scripts("app")
cut = lambda head: page[page.index("\n    " + head):page.index("\n    }\n", page.index("\n    " + head)) + 7]
script = "const document = { activeElement: null, body: {} }; const t = { key: (k) => k };\n" + cut("function nextTransSort(") + cut("async function submitOnce(") + """
const start = [{ col: 'total', dir: 'desc' }], say = (s) => s.map(x => x.col + ':' + x.dir).join(',');
const one = nextTransSort(start, 'company', 'representative'), two = nextTransSort(one, 'company', 'representative'), three = nextTransSort(two, 'company', 'representative');
const out = { sort: [one, two, three, nextTransSort(one, 'total'), nextTransSort(one, 'blocked'), nextTransSort(one, 'representative', 'company')].map(say) };
const button = { disabled: false, set: {}, setAttribute(k, v) { this.set[k] = v; }, removeAttribute(k) { delete this.set[k]; }, classList: { add() {}, remove() {} }, focus() {} };
let sent = 0, during = null;
const work = () => new Promise(done => { sent++; during = { held: button.disabled, says: button.set['data-as-wait'] }; setTimeout(done, 30); });
Promise.all([submitOnce(button, work), submitOnce(button, work), submitOnce(button, work)]).then(() => { process.stdout.write(JSON.stringify(Object.assign(out, { sent, during, after: button.disabled, left: button.set }))); });
"""
if shutil.which("node"):
    with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8") as f:
        f.write(script)
    done = subprocess.run(["node", f.name], capture_output=True, text=True, encoding="utf-8")
    os.unlink(f.name)
    got = json.loads(done.stdout) if done.returncode == 0 else {"sort": done.stderr[:500]}
    check("a click on a column makes it the first key, a second turns it, a third takes it out", got["sort"] == ["company:asc,total:desc", "company:desc,total:desc", "total:desc", "total:desc,company:asc",
          "blocked:desc,company:asc,total:desc", "representative:asc,total:desc"], got["sort"])
    check("three clicks are one question, and the button says that it is looking", got.get("sent") == 1 and got["during"] == {"held": True, "says": "js.app.checking"} and got["after"] is False and got["left"] == {}, got)
else:
    skip("the order and the button of the public pages", "node is not here")
finish()
