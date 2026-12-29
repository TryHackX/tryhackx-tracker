"""The 2FA sign-in flow, driven over real HTTP against the local server:
python tests/twofa_login_test.py"""
import base64, hashlib, hmac, http.cookiejar, json, os, re, struct, subprocess, sys, time, urllib.request

import _lib

_lib.guard()

BASE = _lib.site()
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
STATE = os.path.join(ROOT, "config", "admin_2fa.json")
USER, PASS = _lib.ADMIN_USER, _lib.ADMIN_PASS

for _f in ("login_attempts.json", "rate_limits.json", "rate_limits.json.lock"):
    try:
        os.unlink(os.path.join(ROOT, "config", _f))
    except OSError:
        pass


fails = 0
n = 0
skips = 0


def check(name, cond, info=""):
    global fails, n
    n += 1
    print(("PASS " if cond else "FAIL ") + name + ("" if cond or not info else "  -> " + str(info)[:300]))
    if not cond:
        fails += 1


def skip(name, why):
    global skips
    skips += 1
    print("SKIP " + name + "  -> " + why)


def totp(secret_b32, at=None, digits=6, period=30):
    """A second, independent implementation: if the panel and this agree, both are probably right."""
    pad = secret_b32 + "=" * (-len(secret_b32) % 8)
    key = base64.b32decode(pad, casefold=True)
    counter = int((at if at is not None else time.time()) // period)
    mac = hmac.new(key, struct.pack(">Q", counter), hashlib.sha1).digest()
    off = mac[-1] & 0x0F
    val = struct.unpack(">I", mac[off:off + 4])[0] & 0x7FFFFFFF
    return str(val % (10 ** digits)).zfill(digits)


class Session:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))
        self.csrf = None

    def open_login(self):
        with self.opener.open(BASE + "?action=admin") as r:
            html = r.read().decode("utf-8", "replace")
        m = re.search(r'name="csrf_token"[^>]*value="([^"]+)"', html) or re.search(r"CSRF\s*=\s*'([^']+)'", html)
        self.csrf = m.group(1) if m else None
        return html

    def post(self, endpoint, body, csrf_header=True):
        data = dict(body)
        if self.csrf and "csrf_token" not in data:
            data["csrf_token"] = self.csrf
        headers = {"Content-Type": "application/json"}
        if csrf_header and self.csrf:
            headers["X-CSRF-Token"] = self.csrf
        req = urllib.request.Request(BASE + "api.php?endpoint=" + endpoint,
                                     data=json.dumps(data).encode(), headers=headers, method="POST")
        try:
            with self.opener.open(req) as r:
                return r.status, json.loads(r.read().decode())
        except urllib.error.HTTPError as e:
            body = e.read().decode("utf-8", "replace")
            try:
                return e.code, json.loads(body)
            except ValueError:
                return e.code, {"raw": body[:200]}


def next_step():
    """As if the clock had moved on: the code of this moment is spent until then."""
    with open(STATE, encoding="utf-8") as f:
        state = json.load(f)
    state["last_step"] = int(state.get("last_step") or 0) - 3
    with open(STATE, "w", encoding="utf-8") as f:
        json.dump(state, f)


def cleanup():
    if os.path.exists(STATE):
        os.unlink(STATE)


cleanup()

s = Session()
s.open_login()
st, j = s.post("admin/login", {"username": USER, "password": PASS})
check("with 2FA off, the password alone signs in", j.get("success") is True, j)

st, j = s.post("admin/twofa", {"op": "status"})
check("status says it is off", j.get("success") is True and j.get("enabled") is False, j)

st, j = s.post("admin/twofa", {"op": "begin", "password": "wrong-password"})
check("setup refuses a wrong password", st == 403, (st, j))

st, begin = s.post("admin/twofa", {"op": "begin", "password": PASS})
check("setup hands back a secret, a URI and ten recovery codes",
      begin.get("success") is True and len(begin.get("recovery", [])) == 10 and begin.get("secret"), begin)
check("the server draws a QR and does not send the secret anywhere to do it",
      isinstance(begin.get("qr"), str) and begin["qr"].startswith("<svg")
      and "http" not in begin["qr"].replace("http://www.w3.org/2000/svg", ""),
      (begin.get("qr") or "")[:120])
try:
    import numpy as np, zxingcpp, re
    rects = re.findall(r'<rect x="(\d+)" y="(\d+)" width="(\d+)" height="(\d+)"', begin["qr"])
    dim = int(re.search(r'width="(\d+)"', begin["qr"]).group(1))
    img = np.ones((dim, dim), dtype=np.uint8) * 255
    for x, y, w, h in rects:
        x, y, w, h = int(x), int(y), int(w), int(h)
        img[y:y + h, x:x + w] = 0
    img = np.kron(img, np.ones((3, 3), dtype=np.uint8))
    res = zxingcpp.read_barcode(img)
    got = res.text if res else ""
    check("… and a real decoder reads that QR back as exactly the setup URI",
          got == begin.get("uri"), got[:120] or "the decoder found no symbol")
except ImportError:
    skip("reading the QR back with a real decoder", "pip install zxing-cpp numpy")

secret = begin["secret"]
recovery = begin["recovery"]

st, j = s.post("admin/twofa", {"op": "status"})
check("nothing is on yet — the secret is only pending",
      j.get("enabled") is False and j.get("pending") is True, j)

st, j = s.post("admin/twofa", {"op": "confirm", "code": "000000"})
check("a wrong confirmation code is refused", st == 400, (st, j))

st, j = s.post("admin/twofa", {"op": "confirm", "code": totp(secret)})
check("the right code turns it on", j.get("success") is True, j)
st, j = s.post("admin/twofa", {"op": "status"})
check("status now says on, with ten codes", j.get("enabled") is True and j.get("recovery_left") == 10, j)

s2 = Session()
s2.open_login()
st, j = s2.post("admin/login", {"username": USER, "password": PASS})
check("a correct password alone now grants NOTHING", j.get("success") is not True, j)
check("… and says a code is needed", j.get("needs_2fa") is True, j)

st, j = s2.post("admin/twofa", {"op": "status"})
check("… the half-finished session cannot reach an admin endpoint", st == 401, (st, j))

st, j = s2.post("admin/login_2fa", {"code": "000000"})
check("a wrong code is refused", st == 401, (st, j))

st, j = s2.post("admin/login_2fa", {"code": totp(secret)})
check("the code that switched it on does not also sign in", st == 401, (st, j))
next_step()
code = totp(secret)
st, j = s2.post("admin/login_2fa", {"code": code})
check("the right code completes the sign-in", j.get("success") is True, j)
st, j = s2.post("admin/twofa", {"op": "status"})
check("… and the session works now", j.get("success") is True, j)

s3 = Session()
s3.open_login()
s3.post("admin/login", {"username": USER, "password": PASS})
st, j = s3.post("admin/login_2fa", {"code": code})
check("the code that just signed someone in cannot be replayed", st == 401, (st, j))

s4 = Session()
s4.open_login()
s4.post("admin/login", {"username": USER, "password": PASS})
st, j = s4.post("admin/login_2fa", {"code": recovery[0]})
check("a recovery code signs in", j.get("success") is True, j)
check("… and says one was spent and how many remain",
      j.get("used_recovery") is True and j.get("recovery_left") == 9, j)

s5 = Session()
s5.open_login()
s5.post("admin/login", {"username": USER, "password": PASS})
st, j = s5.post("admin/login_2fa", {"code": recovery[0]})
check("the same recovery code does not work twice", st == 401, (st, j))

s6 = Session()
s6.open_login()
st, j = s6.post("admin/login_2fa", {"code": totp(secret)})
check("the code step alone, with no password, grants nothing", st == 401, (st, j))

st, j = s.post("admin/twofa", {"op": "regen", "password": PASS})
check("regeneration refuses without a code", st == 403, (st, j))
st, j = s.post("admin/twofa", {"op": "regen", "password": "nope", "code": totp(secret)})
check("regeneration refuses a wrong password", st == 403, (st, j))
next_step()
st, j = s.post("admin/twofa", {"op": "regen", "password": PASS, "code": totp(secret)})
check("regeneration with both hands back ten new codes", len(j.get("recovery", [])) == 10, j)
new_codes = j.get("recovery", []) or ["-"]
check("… and every old code stopped working",
      s5.post("admin/login_2fa", {"code": recovery[1]})[0] == 401)

st, j = s.post("admin/twofa", {"op": "disable", "password": PASS})
check("turning it off refuses the password alone", st == 403, (st, j))
check("… and says why", "somebody else has the password" in (j.get("error") or ""), j)
st, j = s.post("admin/twofa", {"op": "disable", "password": PASS, "code": new_codes[0]})
check("password plus a recovery code turns it off", j.get("success") is True, j)
st, j = s.post("admin/twofa", {"op": "status"})
check("… and it is off", j.get("enabled") is False, j)

s7 = Session()
s7.open_login()
st, j = s7.post("admin/login", {"username": USER, "password": PASS})
check("the password alone signs in again", j.get("success") is True, j)

out = subprocess.run([sys.executable and "php", os.path.join(ROOT, "tools", "twofa_cli.php"), "status"],
                     capture_output=True, text=True)
check("the CLI reports the state", "two-factor authentication: off" in out.stdout, out.stdout + out.stderr)

cleanup()
print("\n%d checks, %d failed%s" % (n, fails, ", %d skipped" % skips if skips else ""))
sys.exit(1 if fails else 0)
