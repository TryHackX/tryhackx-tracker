"""The style sheets: no rule stands twice, none is for something that is not there, every colour name has a colour and every page has its sheets. The files are read, not run.  python tests/run.py stylesheets"""
import glob
import os
import re
from collections import Counter, defaultdict

from _lib import ROOT, check, finish


def read(name):
    with open(os.path.join(ROOT, name), encoding="utf-8") as f:
        return f.read()


def squeezed(text):
    return re.sub(r"\s+", " ", text).strip()


def cut(text, sign):
    """Split at a sign that stands outside brackets and quotes."""
    out, deep, quote, one = [], 0, "", ""
    for ch in text:
        if quote:
            quote = "" if ch == quote else quote
        elif ch in "\"'":
            quote = ch
        elif ch in "([{":
            deep += 1
        elif ch in ")]}":
            deep -= 1
        if ch == sign and not deep and not quote:
            out.append(one)
            one = ""
        else:
            one += ch
    return [squeezed(x) for x in out + [one] if squeezed(x)]


def rules(text, around=""):
    """[(the media query round it, its selectors, {property: value})]"""
    out, text = [], re.sub(r"/\*.*?\*/", "", text, flags=re.S)
    for head, body in re.findall(r"([^{}]+)\{((?:[^{}]|\{(?:[^{}]|\{[^{}]*\})*\})*)\}", text):
        head = squeezed(head)
        if re.match(r"@(media|supports|container)\b", head):
            out += rules(body, around + head)
        else:
            out.append((around, tuple(cut(head, ",")), {k.strip(): squeezed(v) for k, _, v in (d.partition(":") for d in cut(body, ";"))} if not head.startswith("@keyframes") else {"frames": squeezed(body)}))
    return out


sample = rules(".a, .b:not(.c, .d) { color: red; background: url(\"a;b\") }\n@media (max-width: 9px) { .a { color: blue; } }\n@keyframes k { 50% { opacity: 0; } }")
check("the sheets can be read", sample == [("", (".a", ".b:not(.c, .d)"), {"color": "red", "background": 'url("a;b")'}), ("@media (max-width: 9px)", (".a",), {"color": "blue"}), ("", ("@keyframes k",), {"frames": "50% { opacity: 0; }"})], sample)

names = sorted(os.path.basename(p) for p in glob.glob(os.path.join(ROOT, "assets", "css", "*.css")))
text = {n: read("assets/css/" + n) for n in names}
sheets = {n: rules(t) for n, t in text.items()}

where = defaultdict(set)
for name, all_of in sheets.items():
    for media, who, says in all_of:
        where[media, who, tuple(sorted(says.items()))].add(name)
twice = [(sorted(files), ", ".join(who)[:70]) for (_, who, _), files in where.items() if len(files) > 1]
check("no rule stands in two sheets: what the site and the panel share is in shared.css", not twice, twice[:6])
again = [(name, ", ".join(who)[:70]) for name, all_of in sheets.items() for (_, who), n in Counter((media, who) for media, who, _ in all_of).items() if n > 1 and who != (".profile-bio-input",)]
check("one sheet has one rule for one selector", not again, again[:6])
hides = [(name, s) for name, all_of in sheets.items() for _, who, says in all_of for s in who if s.endswith("[hidden]") and says.get("display", "").startswith("none")]
check("what is hidden is hidden by one rule for everything", hides == [("shared.css", "[hidden]")], hides[:6])

code = "\n".join(read(os.path.relpath(p, ROOT)) for d in ("templates", "includes", "assets/js", "api") for p in glob.glob(os.path.join(ROOT, d, "**", "*"), recursive=True) if p.endswith((".php", ".js"))) + read("install.php") + read("index.php")
words = set(re.findall(r"[A-Za-z_][\w-]*", code))
begun = tuple({b for b in re.findall(r"([A-Za-z][\w-]*)(?=['\"`]\s*[.+]|<\?|\$\{|['\"]\s*\?)", code) if b.endswith("-") and len(b) > 2} | {b for b in re.findall(r"([a-z][a-z-]*-[a-z])['\"]\s*\.", code)})
ends = tuple({e for e in re.findall(r"[.+]\s*['\"](-[a-z][\w-]*)", code) if not e.endswith("-")})
inside = [e for e in re.findall(r"[.+]\s*['\"](-[a-z][\w-]*-)['\"]", code)]
OTHERS = re.compile(r"^(u-|btn|modal|dropdown|table|form-|toast|badge|text-|bg-|alert|nav|tooltip|popover|fade|show|col|row|accordion|card|container|spinner|active|disabled|bi$|bi-|fa-|grecaptcha)")
unknown = []
for name, all_of in sheets.items():
    for _, who, _ in all_of:
        for one in who:
            for c in re.findall(r"[.#]([A-Za-z][\w-]*)", re.sub(r":not\([^)]*\)|\[[^\]]*\]", "", one)):
                if c not in words and not c.startswith(begun) and not c.endswith(ends) and not any(e in c for e in inside) and not OTHERS.match(c) and not one.startswith("@"):
                    unknown.append((name, one[:70]))
check("every rule is for something the site can show", not unknown, unknown[:8])

panel = {"admin.css"}
styled = {c for name in names if name not in panel for _, who, _ in sheets[name] for one in who for c in re.findall(r"\.([\w-]+)", one)}
public = [p for d in ("templates/pages", "templates/partials") for p in glob.glob(os.path.join(ROOT, d, "*.php"))] + glob.glob(os.path.join(ROOT, "templates", "*.php")) + [p for p in glob.glob(os.path.join(ROOT, "assets", "js", "*.js")) if not os.path.basename(p).startswith("admin")] + glob.glob(os.path.join(ROOT, "includes", "**", "*.php"), recursive=True)
notes = {(c, os.path.basename(p)) for p in public for c in re.findall(r"(?<![\w-])alert-[a-z]+(?!-)\b", " ".join(re.findall(r"class(?:Name)?\s*[:=][^>;]*", read(os.path.relpath(p, ROOT)))))}
check("every kind of note a public page shows has its frame: alert-success, alert-error, alert-warn, alert-info", len(notes) > 10 and not {n for n in notes if n[0] not in styled}, sorted(n for n in notes if n[0] not in styled))

own = lambda name: {k for _, who, says in sheets[name] if ":root" in who for k in says if k.startswith("--")}
SIZES = {"--info-w", "--info-h", "--dlg-w", "--dlg-h"}
given = lambda v: v.startswith(("--bs-", "--fa-", "--_fa")) or v in local | SIZES
local = {k for all_of in sheets.values() for _, who, says in all_of for k in says if k.startswith("--") and ":root" not in who} | {who[0].split()[-1] for all_of in sheets.values() for _, who, _ in all_of if who[0].startswith("@property")} | set(re.findall(r"['\" ;](--[\w-]+)\s*['\":]", code))
bare = {name: {v for v in re.findall(r"var\((--[\w-]+)\s*\)", t)} for name, t in text.items()}
for main, rest in (("style.css", names), ("admin.css", names)):
    asked = set().union(*(bare[n] for n in rest if n not in {"style.css", "admin.css"} - {main}))
    lost = sorted(v for v in asked - own(main) if not given(v))
    check("%s gives a colour to every name its pages use" % main, not lost, lost)
never = sorted({v for t in text.values() for v in re.findall(r"var\((--[\w-]+)", t) if v not in own("style.css") | own("admin.css") and not given(v)})
check("… and no rule waits for a name that nobody gives", not never, never)
fields = {v for _, who, says in sheets["shared.css"] if any(".pw-" in s for s in who) for value in says.values() for v in re.findall(r"var\((--[\w-]+)", value)}
check("the installer names the colours of its password fields", fields and fields <= set(re.findall(r"(--[\w-]+):", read("install.php"))), sorted(fields))
first = set(re.findall(r"(?<=[^-\w])#[0-9a-fA-F]{3,8}\b", " ".join(v for _, _, says in sheets["admin.css"] for k, v in says.items() if not k.startswith("--"))))
named = {says[k].lower() for _, who, says in sheets["admin.css"] if ":root" in who for k in says if says[k].startswith("#")}
check("a colour of the panel that has a name is written by its name", not named & {c.lower() for c in first} - {"#333"}, sorted(named & {c.lower() for c in first} - {"#333"}))

pages = [os.path.relpath(p, ROOT).replace("\\", "/") for p in glob.glob(os.path.join(ROOT, "templates", "**", "*.php"), recursive=True)]
order = {p: re.findall(r'<link rel="stylesheet" href="<\?= \$baseUrl \?>assets/(?:css|vendor/uplot)/([\w.-]+\.css)', read(p)) for p in pages}
heads = {p: o for p, o in order.items() if o}
wrong = [(p, o) for p, o in heads.items() if o[:2] not in (["shared.css", "style.css"], ["shared.css", "admin.css"]) or ("uPlot.min.css" in o) != ("chart.css" in o) or ("chart.css" in o and o.index("chart.css") != o.index("uPlot.min.css") + 1)]
check("every page loads the shared sheet, then its own, and the chart's beside the chart", len(heads) > 10 and not wrong, wrong)
conditional = re.search(r"<\?php if [^>]*\?>\s*<link[^>]*shared\.css", read("templates/layout.php"))
check("… on every address of the site", conditional is None)
finish()
