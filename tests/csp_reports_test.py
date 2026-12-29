"""What browsers tell about blocked addresses: kept once each with a count, only about this site, as many as the setting says.  python tests/run.py csp_reports"""
import json
import urllib.error
import urllib.parse
import urllib.request

import _lib
from _lib import check, finish, rows, settings

_lib.guard()
settings(csp_mode="report", csp_report_enabled="1", csp_report_keep_rows="3")
site = _lib.site()
owner = _lib.Browser(site).sign_in()


def told(blocked, scope="", doc=None, kind="application/csp-report", raw=None):
    """One report the way a browser sends it; the code of the answer."""
    body = raw if raw is not None else json.dumps({"csp-report": {"document-uri": doc or site + "?action=search", "effective-directive": "img-src", "blocked-uri": blocked}})
    try:
        with urllib.request.urlopen(urllib.request.Request(site + "csp-report.php" + scope, data=body.encode(), headers={"Content-Type": kind}), timeout=30) as answer:
            return answer.status
    except urllib.error.HTTPError as refused:
        return refused.code


kept = lambda: [(r["scope"], r["directive"], r["blocked"], r["hits"]) for r in rows("SELECT scope, directive, blocked, hits FROM csp_reports ORDER BY first_seen, scope DESC, blocked")]
codes = [told("https://pictures.example/one.png?secret=1"), told("https://pictures.example/two.png"), told("https://pictures.example/one.png", "?s=panel")]
check("the same site blocked twice is one line that counts, the panel has lines of its own", codes == [204, 204, 204] and [k[0::3] for k in kept()] == [("public", 2), ("panel", 1)], (codes, kept()))
check("… and only the site is kept, not the whole address", all("secret" not in k[2] and "one.png" not in k[2] and "pictures.example" in k[2] for k in kept()), kept())
told("https://pictures.example/x.png", doc="https://somebody.example/")
told("https://pictures.example/x.png", kind="text/plain")
told("", raw="{")
told("https://pictures.example/x.png", raw="x" * 200000)
check("a report about another site, of another kind, broken or too long changes nothing", [k[3] for k in kept()] == [2, 1], kept())
for n in range(4):
    told("https://n%d.example/x.js" % n)
check("no more lines than the setting says", len(kept()) == 3, kept())
settings(csp_report_enabled="0")
before = kept()
told("https://pictures.example/three.png")
check("switched off, nothing is written", kept() == before, kept())
answer = owner.call("admin/csp_reports")[1]
check("the panel shows them", answer["total"] == 3 and answer["reporting"] is False and {r["scope"] for r in answer["rows"]} == {"public", "panel"}, answer)
code, answer = owner.post("admin/csp_reports", {"op": "clear"})
check("… and empties the list", code == 200 and answer["deleted"] == 3 and kept() == [], (code, answer))
finish()
