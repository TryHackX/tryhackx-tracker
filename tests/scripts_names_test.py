"""No script uses a name that nobody has declared, and none keeps a function that nobody calls. The files are read, not run.  python tests/run.py scripts_names"""
import json
import os
import re
import shutil
import subprocess
from collections import Counter

from _lib import FILES, ROOT, check, finish, skip

NODE = shutil.which("node")
if NODE is None:
    skip("the names in the scripts", "no node here")
    finish()


def read(files):
    asked = subprocess.run([NODE, "--expose-internals", os.path.join(ROOT, "tests", "_names.js"), *files], cwd=ROOT, capture_output=True, text=True, encoding="utf-8")
    return json.loads(asked.stdout) if asked.returncode == 0 else {"error": asked.stderr[-600:]}


sample = os.path.join(FILES, "sample.js")
with open(sample, "w", encoding="utf-8") as f:
    f.write("function shown(id) { return id + 1; }\nconst late = (row) => { for (const part of row) shown(part); return id; };\nlet { a, b: c = a } = late([]); try { c(); } catch (e) { e; } var o = { nowhere: 1, a }; o.nowhere; label: for (;;) break label;\n")
got = read([sample])
check("a name that only another function has is seen, and nothing else", [m[0] for m in got.get("missing", [])] == ["id"] and [f[0] for f in got["functions"]] == ["shown", "late"], got)
os.remove(sample)

scripts = sorted("assets/js/" + f for f in os.listdir(os.path.join(ROOT, "assets", "js")) if f.endswith(".js"))
got = read(scripts)
check("every script can be read", "missing" in got and len(scripts) > 40, got.get("error"))
said = Counter()
pages = set()
for place in ("templates", "includes", "assets/js"):
    for folder, _, names in os.walk(os.path.join(ROOT, place)):
        for name in names:
            with open(os.path.join(folder, name), encoding="utf-8", errors="replace") as f:
                text = f.read()
            said.update(re.findall(r"[A-Za-z_$][\w$]*", text))
            if name.endswith(".php"):
                pages.update(re.findall(r"(?:\b(?:var|let|const)\s|window\.)\s*([A-Za-z_$][\w$]*)\s*=", text) + re.findall(r"^\s*(?:async )?function ([A-Za-z_$][\w$]*)\(", text, re.M))
try:
    from playwright.sync_api import sync_playwright
    with sync_playwright() as play:
        browser = play.chromium.launch()
        page = browser.new_page()
        names = sorted({m[0] for m in got["missing"]} - pages)
        known = set(page.evaluate("(names) => names.filter((n) => { try { return n in window || typeof eval(n) !== 'undefined' || n === 'undefined'; } catch (e) { return false; } })", names))
        browser.close()
except ImportError:
    skip("which names the browser itself has", "no Playwright here")
    finish()
LIBRARIES = {"bootstrap", "uPlot", "grecaptcha", "hcaptcha", "turnstile", "YT"}
lost = ["%s in %s:%d" % tuple(m) for m in got["missing"] if m[0] not in known | pages | LIBRARIES]
check("no script uses a name nobody has declared", lost == [], lost[:20])
idle = ["%s in %s:%d" % tuple(f) for f in got["functions"] if said[f[0]] < 2]
check("… and none keeps a function nobody calls", idle == [], idle[:20])
finish()
