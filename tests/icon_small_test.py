"""Small icon files: the program that cuts the characters the site draws out of a package's fonts, the background job that runs it, the addresses, and what a browser really downloads and draws.
python tests/run.py icon_small_test
The fonts are 300 boxes each, drawn for this test (tests/icon_fonts.json); no real icon is in them."""
import base64
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

import _lib
from _lib import check, php, settings

_lib.guard()
_lib.keep_settings()
TOOL = os.path.join(_lib.ROOT, "tools", "iconcut.py")
FONTS = {k: base64.b64decode(v) for k, v in json.load(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "icon_fonts.json"), encoding="utf-8")).items()}
WORK = tempfile.mkdtemp(prefix="icons-")
FAILED = os.path.join(_lib.ROOT, "config", "icon_small.json")


def cut(fonts, *flags):
    done = subprocess.run([sys.executable, "-I", "-B", *flags, TOOL], input=json.dumps({"fonts": fonts}), capture_output=True, text=True, timeout=60)
    return done.returncode, json.loads(done.stdout or "null")


for name, data in FONTS.items():
    open(os.path.join(WORK, name + ".woff2"), "wb").write(data)
open(os.path.join(WORK, "torn.woff2"), "wb").write(FONTS["boxes"][:900])
open(os.path.join(WORK, "other.woff2"), "wb").write(b"wOFF" + FONTS["boxes"][4:])
some = list(range(0xF000, 0xF12C, 7)) + [0x41]
code, said = cut([{"src": os.path.join(WORK, n + ".woff2"), "dst": os.path.join(WORK, n + "-small.woff2"), "codes": some} for n in ("boxes", "layers", "truetype", "packed", "torn", "other", "none")])
said = said["fonts"]
check("the program cuts outlines of both kinds and icons of two layers", code == 0 and all("bytes" in s for s in said[:3]), said)
check("… names only the characters the font has", all(s["codes"] == some[:-1] for s in said[:3]), said[0])
check("… and the files are smaller", all(s["bytes"] == os.path.getsize(os.path.join(WORK, n + "-small.woff2")) < len(FONTS[n]) * .6 for s, n in zip(said, ("boxes", "layers", "truetype"))), [s.get("bytes") for s in said])
check("a font it cannot read, a torn one, another format and a missing file are told apart from the rest and leave no file",
      all("error" in s for s in said[3:]) and not any(os.path.exists(os.path.join(WORK, n + "-small.woff2")) for n in ("packed", "torn", "other", "none")), said[3:])
code, said = cut([], "-S")
check("without the module that opens WOFF2 it says which one", code == 1 and said == {"error": "brotli"}, said)

NAMES = json.loads(php("echo json_encode(iconFaCandidateNames());"))
CODES = {n: 0xF000 + i for i, n in enumerate(NAMES)}
HEAD = "/*!\n * Font Awesome Pro 7.9.3 by @fontawesome - https://fontawesome.com\n * Boxes drawn for tests/icon_small_test.py\n */\n"


def style(family, key, name, weight, font, more=""):
    return (HEAD + ':host,:root{--fa-family-%s:"%s";--fa-font-%s:normal %d 1em/1 var(--fa-family-%s);--fa-style-family-%s:var(--fa-family-%s)}' % (family, name, key, weight, family, family, family)
            + '@font-face{font-family:"%s";font-style:normal;font-weight:%d;font-display:block;src:url(../webfonts/%s.woff2)}' % (name, weight, font) + more)


OWN = ["youtube", "steam", "vimeo-v", "github", "bitcoin", "paypal"]
rules = "".join(".fa-%s{--fa:\"\\%x\"}" % (n, c) for n, c in CODES.items())
pack = os.path.join(WORK, "Font Awesome 7.9.3")
sheets = {
    "fontawesome": HEAD + '.fa,.fa-brands,.fa-classic,.fa-duotone,.fa-regular,.fa-solid,.fab,.fad,.far,.fas{--_fa-family:var(--fa-family,var(--fa-style-family,"Font Awesome 7 Pro"));display:var(--fa-display,inline-block);'
                   'font-family:var(--_fa-family);font-weight:var(--fa-style,900);line-height:1;width:var(--fa-width,1.25em)}'
                   ':is(.fas,.far,.fab,.fad,.fa-solid,.fa-regular,.fa-duotone,.fa-brands,.fa-classic,.fa):before{content:var(--fa)/""}'
                   ':is(.fad,.fa-duotone):after{content:var(--fa)/"";font-feature-settings:"ss01"}' + rules,
    "solid": style("classic", "solid", "Font Awesome 7 Pro", 900, "fa-solid-900", ".fas{--fa-style:900}.fa-classic,.fas{--fa-family:var(--fa-family-classic)}.fa-solid{--fa-style:900}"),
    "regular": style("classic", "regular", "Font Awesome 7 Pro", 400, "fa-regular-400", ".far{--fa-style:400}.fa-classic,.far{--fa-family:var(--fa-family-classic)}.fa-regular{--fa-style:400}"),
    "brands": style("brands", "brands", "Font Awesome 7 Brands", 400, "fa-brands-400", ".fa-brands,.fab{--fa-family:var(--fa-family-brands);--fa-style:400}" + "".join(".fa-%s{--fa:\"\\%x\"}" % (n, CODES[n]) for n in OWN if n in CODES)),
    "duotone": style("duotone", "duotone", "Font Awesome 7 Duotone", 900, "fa-duotone-900", ".fa-duotone,.fad{--fa-family:var(--fa-family-duotone);--fa-style:900;position:relative}.fa-duotone:before,.fad:before{position:absolute}"),
}
for folder in ("css", "webfonts"):
    os.makedirs(os.path.join(pack, folder))
for name, css in sheets.items():
    open(os.path.join(pack, "css", name + ".css"), "w", encoding="utf-8", newline="").write(css)
open(os.path.join(pack, "css", "all.css"), "w", encoding="utf-8", newline="").write("".join(sheets[n] for n in ("fontawesome", "solid", "regular", "brands")))
for name, font in (("fa-solid-900", "boxes"), ("fa-regular-400", "truetype"), ("fa-brands-400", "packed"), ("fa-duotone-900", "layers")):
    open(os.path.join(pack, "webfonts", name + ".woff2"), "wb").write(FONTS[font])
got = json.loads(php("echo json_encode(iconpackImport($data, ['kind' => 'cli', 'by' => 'test']));", pack))
check("the package of boxes is taken in", got.get("ok"), got)
ID = got.get("id", "")
HOME = os.path.join(_lib.ROOT, "config", "iconpacks", ID)
TICK = "echo json_encode(iconSmallTick($cfg, %s));"


def link(address=""):
    m = re.search(r'<link href="([^"]*iconpack\.php[^"]*)"', _lib.Browser(site).page(address)[1])
    return m.group(1).replace("&amp;", "&") if m else ""


def fetch(address):
    try:
        with urllib.request.urlopen(urllib.parse.urljoin(site, address), timeout=30) as r:
            return r.status, r.headers, r.read()
    except urllib.error.HTTPError as r:
        return r.code, r.headers, r.read()


def panel():
    return owner.call("admin/iconpacks")[1].get("small", {})


site = _lib.site()
owner = _lib.Browser(site).sign_in()
if os.path.exists(FAILED):
    os.remove(FAILED)
try:
    settings(icon_library="fontawesome", fa_source="pack", fa_pack=ID, fa_pack_styles='["duotone"]', fa_style="solid", fa_small=1, default_language="en")
    before = link()
    check("before the small files are made a page links the package as it always did", "&k=" not in before and before.endswith("s=fontawesome,solid,regular,brands,duotone"), before)
    check("… and Settings says that they are on their way", panel() == {"is": "wait"}, panel())
    made = json.loads(php(TICK % "null"))
    check("the background job makes them: three fonts cut, the one it cannot cut left whole", made and made.get("files") == 3 and made["whole"] == ["Brands"] and made["bytes"] < made["instead_of"] * .8, made)
    check("… and has nothing to do the next minute", php(TICK % "null") == "null")
    now = link()
    KEY = now[-16:]
    check("a page now names them in the address of its one stylesheet", now[:-19] == before and now[-19:-16] == "&k=" and re.fullmatch("[0-9a-f]{16}", KEY), now)
    check("… and Settings says what a visitor is spared", panel().get("is") == "ready" and panel()["bytes"] == made["bytes"] and panel()["whole"] == ["Brands"], panel())

    code, head, css = fetch(now)
    css = css.decode()
    faces = re.findall(r'@font-face\{font-family:"([^"]+)";font-style:normal;font-weight:(\d+);font-display:block;src:url\("([^"]+)"\) format\("woff2"\);unicode-range:([U+0-9A-F,-]+)\}', css)
    check("the stylesheet is the package's own with one face more for each cut font", code == 200 and css.startswith(fetch(before)[2].decode()) 
          and sorted(f[:2] for f in faces) == [("Font Awesome 7 Duotone", "900"), ("Font Awesome 7 Pro", "400"), ("Font Awesome 7 Pro", "900")], [f[:2] for f in faces])
    check("… kept by browsers for a year", "immutable" in head["Cache-Control"], head["Cache-Control"])
    small = [fetch(f[2]) for f in faces]
    check("each file is a font of this site's own, kept for a year", all(c == 200 and h["Content-Type"] == "font/woff2" and "immutable" in h["Cache-Control"] and h["Cross-Origin-Resource-Policy"] == "same-origin" and b[:4] == b"wOF2" for c, h, b in small), [(s[0], s[1]["Content-Type"]) for s in small])
    base = before.split("&f=")[0]
    wrong = {a: fetch(base + "&f=" + a)[0] for a in ("small/%s-9.woff2" % KEY, "small/%s.css" % KEY, "small/%s.json" % KEY, "small/../manifest.json", "small/%s-0.woff2/x" % KEY, "small/")}
    check("no other file of that folder has an address", set(wrong.values()) == {404}, wrong)
    code, head, plain = fetch(before + "&k=" + "0" * 16)
    check("a page that still asks for files that are gone gets the package without them, and is not told to keep it", code == 200 and head["Cache-Control"] == "no-store" and plain.decode() == fetch(before)[2].decode(), (code, head["Cache-Control"]))
    check("… and a mark that is not one gets nothing", fetch(before + "&k=../../x")[0] == 404 and fetch(before + "&k=" + KEY + "x")[0] == 404)

    MAP = json.loads(php("echo json_encode(iconFaMap(iconSetup($cfg)));"))
    drawn = {c.split(" fa-")[-1] for c in MAP.values()}
    other = next(n for n in NAMES if n not in drawn)
    ICONS = """(rows) => { const box = document.createElement('div'); box.id = 'all-icons';
        box.style.cssText = 'position:fixed;inset:0;z-index:99999;background:#fff;color:#000;display:flex;flex-wrap:wrap;gap:4px;align-content:flex-start;font-size:30px;overflow:hidden';
        for (const [bi, fa] of rows) { const i = document.createElement('i'); i.className = 'bi bi-' + bi + ' ' + fa; i.style.setProperty('--fa-primary-color', '#c00'); i.style.setProperty('--fa-secondary-color', '#00c'); box.appendChild(i); }
        document.body.appendChild(box); }"""
    pictures, asked = [], []
    for whole in (False, True):
        page = _lib.window(_lib.Browser(site), 1366, 900)
        if page is None:
            break
        got = []
        page.on("response", lambda r, got=got: got.append(r.url.split("&f=")[1]) if ".woff2" in r.url else None)
        if whole:
            page.route(re.compile(r"bundle\.css"), lambda r: r.continue_(url=re.sub(r"&k=[0-9a-f]+", "", r.request.url)))
        page.goto(site)
        page.evaluate(ICONS, sorted(MAP.items()))
        page.wait_for_timeout(300)
        page.evaluate("document.fonts.ready")
        page.wait_for_timeout(700)
        asked.append(sorted(set(got)))
        pictures.append(page.screenshot())
        if not whole:
            page.evaluate("(n) => { const i = document.createElement('i'); i.className = 'fai fa-solid fa-' + n; document.getElementById('all-icons').prepend(i); }", other)
            page.wait_for_timeout(900)
            later = sorted(set(got) - set(asked[0]))
        page.context.close()
    if pictures:
        check("a browser that draws every icon of the site downloads the small files and the one that was left whole", len(asked[0]) == 4 and [a for a in asked[0] if not a.startswith("small/")] == ["webfonts/fa-brands-400.woff2"], asked[0])
        check("… every icon, both of its layers included, looks the same as from the whole files", len(asked[1]) == 4 and all(a.startswith("webfonts/") for a in asked[1]) and pictures[0] == pictures[1], (asked[1], len(pictures[0]), len(pictures[1])))
        check("… and an icon the site itself does not draw brings the whole file", later == ["webfonts/fa-solid-900.woff2"], later)
    else:
        print("  SKIP  no Chromium for Playwright here")

    settings(fa_style="regular")
    check("another style of the site's icons asks for other files, and until they are there the whole ones are used", "&k=" not in link() and panel() == {"is": "wait"}, link())
    again = json.loads(php(TICK % "null"))
    second = link()[-16:]
    check("… the job makes them within a minute", again and again["files"] >= 2 and second != KEY, (again, second))
    small_dir = os.path.join(HOME, "small")
    php(TICK % (int(time.time()) + 86400))
    check("the files of the earlier choice stay for pages that are still open", os.path.exists(os.path.join(small_dir, KEY + ".css")))
    php(TICK % (int(time.time()) + 3 * 86400))
    left = sorted(os.listdir(small_dir))
    check("… and go after two days", left and all(f.startswith(second) for f in left), left)

    solid = os.path.join(HOME, "webfonts", "fa-solid-900.woff2")
    for f in left:
        os.remove(os.path.join(small_dir, f))
    kept = {}
    for f in os.listdir(os.path.join(HOME, "webfonts")):
        p = os.path.join(HOME, "webfonts", f)
        kept[p] = open(p, "rb").read()
        open(p, "wb").write(b"wOF2" + b"\0" * 200)
    first = json.loads(php(TICK % "null"))
    check("fonts that cannot be cut are told once", "error" in (first or {}), first)
    check("… the site goes on with the whole files and Settings says why", "&k=" not in link() and panel().get("is") == "failed", panel())
    for p, data in kept.items():
        open(p, "wb").write(data)
    check("… it is not tried again every minute", php(TICK % "null") == "null" and "&k=" not in link())
    check("… but in an hour, and then it works", json.loads(php(TICK % (int(time.time()) + 3700)) or "null") and link()[-19:-16] == "&k=" and not os.path.exists(FAILED), link())
    r = owner.post("admin/save_settings", {"fa_small": "0"})[1]
    check("the switch in Settings turns them off at once", r.get("success") and "&k=" not in link() and panel() == {"is": "off"}, r)
    check("… and the job leaves them alone", php(TICK % "null") == "null")
    settings(fa_small=1, icon_library="bootstrap")
    check("with the other icon set there is nothing to cut", php(TICK % "null") == "null" and panel() == {"is": "none"}, panel())
finally:
    settings(icon_library="bootstrap", fa_source="cdn6", fa_pack="", fa_pack_styles="[]", fa_style="solid")
    if re.fullmatch(r"fa-pro-7\.9\.3-[0-9a-f]{8}", ID):
        shutil.rmtree(HOME, ignore_errors=True)
    shutil.rmtree(WORK, ignore_errors=True)
    if os.path.exists(FAILED):
        os.remove(FAILED)
_lib.finish()
