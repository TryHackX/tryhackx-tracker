"""A page left open longer than its session: what it sends is refused with the right token, and goes through the second time.  python tests/run.py stale_page"""
import json
import os
import re
import shutil
import subprocess
import tempfile

import _lib
from _lib import change, check, rows, settings, skip, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, rate_limit_report=100, comments_enabled=1, shout_enabled=1, pm_enabled=1, friends_enabled=1, tags_enabled=1, wl_req_enabled=1,
         antispam_enabled=0, tracker_mode="whitelist", whitelist_public_enabled=1, whitelist_submit_mode="users", confirm_mail_daily_cap=0, directory_enabled=1,
         profile_bio_enabled=1, avatars_enabled=1, covers_enabled=1, wl_allow_description=1, rep_mode="thumbs", index_enabled=1, user_2fa_enabled=1, fav_enabled=1, lists_enabled=1, search_allow_sl_refresh=1, rep_enabled=1, pm_who="all")
BASE = _lib.site()
ann = _lib.account("sp_ann")
_lib.account("sp_bob")
last = lambda: value("SELECT COALESCE(MAX(id), 0) FROM audit_log")


def lose(browser):
    """What the server's clean-up does to a page left open: its session is gone, whatever cookie the browser still has."""
    folder = _lib.php("echo ini_get('session.save_path') ?: sys_get_temp_dir();")
    for one in browser.cookies():
        path = os.path.join(folder, "sess_" + one.value)
        if one.name == "PHPSESSID" and os.path.isfile(path):
            os.remove(path)
    return browser


def again(browser, endpoint, body):
    """The same request once more with the token the refusal brought, as assets/js/net.js does."""
    first = browser.post(endpoint, body)
    if first[0] == 403 and first[1].get("code") == "csrf":
        browser.csrf = first[1]["csrf_token"]
        return first, browser.post(endpoint, body)
    return first, first


routes = {e: at["file"] for e, at in _lib.endpoints().items()}
body_of = lambda path: open(os.path.join(_lib.ROOT, path), encoding="utf-8").read()
asking = sorted(e for e, f in routes.items() if "requireCsrf(" in body_of(f) or e in ("comment_post", "comment_edit", "comment_delete", "comment_approve", "comment_prefs", "content_report", "profile_bio"))
change("INSERT INTO index_hashes (info_hash, name) VALUES (?, 'Film')", "ab" * 20)
member = _lib.Browser(BASE).member("sp_ann")
SHAPES = [{}, {"op": "add"}, {"op": "delete", "id": 1}, {"op": "save"}, {"op": "refresh"}, {"op": "create", "name": "x"}, {"op": "send", "to": "sp_bob", "body": "x"}, {"op": "follow", "name": "sp_bob"}]
answered, silent, foreign = [], [], []
for endpoint in asking:
    for shape in SHAPES:
        given = endpoint + ("&hash=" + "ab" * 20 if endpoint == "index_info" else "")
        code, answer = member.call(given, "POST", dict(shape, hash="ab" * 20, csrf_token="0" * 64))
        if answer.get("code") == "csrf":
            if code != 403 or not re.fullmatch("[0-9a-f]{64}", answer.get("csrf_token", "")) or "CSRF" in answer["error"]:
                foreign.append((endpoint, code, answer))
            answered.append(endpoint)
            break
    else:
        silent.append((endpoint, code, str(answer)[:80]))
check("every endpoint of the site that takes a token says the same: a code, a sentence and the right token", len(answered) > 40 and foreign == [], (len(answered), foreign[:3]))
check("… and none refuses without a word a script knows", silent == [], silent)
check("the token it brings is the session's own", member.call("user_logout", "POST", {"csrf_token": "0" * 64})[1]["csrf_token"] == member.csrf)
refused = subprocess.run([shutil.which("curl") or "curl", "-s", "-i", "-X", "POST", "-H", "Origin: https://elsewhere.example", "-H", "Content-Type: application/json", "-d", "{}",
                          BASE + "api.php?endpoint=user_login"], capture_output=True, text=True).stdout if shutil.which("curl") else ""
if refused:
    check("another site is not allowed to read it", "csrf_token" in refused and "access-control-allow-origin" not in refused.lower(), refused[:400])
else:
    skip("another site is not allowed to read it", "no curl here")

guest = _lib.Browser(BASE)
guest.page("?action=login")
lose(guest)
first, second = again(guest, "user_login", {"login": "sp_ann", "password": _lib.MEMBER_PASS, "session": "30d"})
check("signing in: refused once, in with the second", first[0] == 403 and second[0] == 200 and second[1].get("success"), (first, second))
guest = _lib.Browser(BASE)
guest.page("?action=report")
lose(guest)
form = {"name": "Jan", "representative": "Jan", "company": "Firma", "email": "jan@example.org", "objectTitle": "Film", "link": "https://example.org/film", "infoHash": "ab" * 20, "add_message": "x", "statement": "1"}
before = value("SELECT COUNT(*) FROM reports")
first, second = again(guest, "submit_report", form)
check("a report is sent, and once", first[0] == 403 and second[1].get("success") and value("SELECT COUNT(*) FROM reports") == before + 1, (first, second))

remembered = _lib.Browser(BASE)
remembered.page("?action=login")
remembered.post("user_login", {"login": "sp_ann", "password": _lib.MEMBER_PASS, "session": "30d"})
remembered.page("?action=account")
for what, endpoint, body in (("a star", "user_favourites", {"op": "add", "hash": "ab" * 20}), ("a message", "user_messages", {"op": "send", "to": "sp_bob", "body": "dzien dobry"})):
    lose(remembered)
    first, second = again(remembered, endpoint, body)
    check("%s from somebody remembered goes through" % what, first[1].get("code") == "csrf" and second[1].get("success"), (first, second))
check("… once each", value("SELECT COUNT(*) FROM user_favourites WHERE user_id = ?", ann) == 1 and value("SELECT COUNT(*) FROM user_messages WHERE sender_id = ?", ann) == 1)
lose(remembered)
first, second = again(remembered, "user_logout", {})
check("signing out from such a page signs out", first[0] == 403 and second[1].get("success") and remembered.call("user_me")[0] == 401, (first, second, remembered.call("user_me")))

forgotten = _lib.Browser(BASE).member("sp_ann", session="1h")
lose(forgotten)
first, second = again(forgotten, "user_favourites", {"op": "add", "hash": "ef" * 20})
check("somebody whose session has ended for good is told to sign in", second[0] == 401 and second[1].get("error") == "login_required", (first, second))

owner = _lib.Browser(BASE).sign_in()
right, before = owner.csrf, last()
owner.csrf = "0" * 64
code, answer = owner.call("admin/api_ban_add", "POST", {"ip": "203.0.113.9", "days": 1})
check("in the panel a stale token is refused the same way, with the right one", code == 403 and answer.get("code") == "csrf" and answer.get("csrf_token") == right and value("SELECT COUNT(*) FROM api_bans") == 0, (code, answer))
check("… and is no line in the log: it comes back in a moment", last() == before)
owner.csrf = right
lose(owner)
code, answer = owner.call("admin/api_ban_add", "POST", {"ip": "203.0.113.9", "days": 1})
check("a panel whose session has ended says that, and gives no token", code == 401 and "csrf_token" not in answer, (code, answer))
panel = _lib.Browser(BASE)
panel.page("?action=admin")
lose(panel)
first, second = again(panel, "admin/login", {"username": _lib.ADMIN_USER, "password": _lib.ADMIN_PASS})
check("the panel's own sign-in form too", first[0] == 403 and second[1].get("success"), (first, second))

SCRIPT = r"""
const fs = require('fs');
let answers = [], sent = [], said = [], now = 0;
const field = { value: 'old', name: 'csrf_token' }, meta = { content: 'old', setAttribute(k, v) { this[k] = v; } };
global.t = { key: (k) => k };
global.window = {};
global.CustomEvent = global.CustomEvent || class { constructor(type) { this.type = type; } };
global.document = { body: { dataset: {} }, querySelector: () => meta, querySelectorAll: () => [field], addEventListener() {}, dispatchEvent(e) { said.push(e.type); } };
const reply = (status, body) => new Response(typeof body === 'string' ? body : JSON.stringify(body), { status });
global.fetch = async (url, o) => { sent.push({ url, body: o.body, token: o.headers && o.headers['X-CSRF-Token'] }); const a = answers.shift(); return typeof a === 'function' ? a(o) : a; };
eval(fs.readFileSync(process.argv[2], 'utf8'));
const { siteFetch, siteAnswer } = window;
const post = (body, headers) => ({ method: 'POST', headers: headers || {}, body: JSON.stringify(body) });
const stale = () => reply(403, { code: 'csrf', csrf_token: 'new', error: 'x' });
const never = (o) => new Promise((_, no) => o.signal.addEventListener('abort', () => no(Object.assign(new Error('aborted'), { name: 'AbortError' }))));
const run = async (list, act) => { answers = list; sent = []; said = []; field.value = 'old'; meta.content = 'old'; document.body.dataset = {}; const r = await act(); return { r, sent, said, field: field.value, meta: meta.content }; };
(async () => {
    const out = {};
    out.again = await run([stale(), reply(200, { success: true })], () => siteAnswer('/a', post({ csrf_token: 'old', n: 1 }, { 'X-CSRF-Token': 'old' })));
    out.loop = await run([stale(), stale(), stale(), stale(), stale()], () => siteAnswer('/a', post({ csrf_token: 'old' })));
    out.other = await run([reply(403, { error: 'no_permission' }), reply(200, {})], () => siteAnswer('/a', post({ csrf_token: 'old' })));
    const form = new FormData(); form.append('csrf_token', 'old'); form.append('file', new Blob(['x']));
    out.form = await run([stale(), (o) => reply(200, { token: o.body.get('csrf_token'), file: o.body.get('file').size })], () => siteAnswer('/a', { method: 'POST', body: form }));
    out.late = await run([never], () => siteAnswer('/a', post({}), 0.05));
    out.slow_body = await run([(o) => new Response(new ReadableStream({ start(c) { o.signal.addEventListener('abort', () => c.error(new Error('cut'))); } }))], () => siteAnswer('/a', {}, 0.05));
    out.offline = await run([() => { throw new TypeError('Failed to fetch'); }], () => siteAnswer('/a', {}));
    out.html = await run([reply(500, '<html>')], () => siteAnswer('/a', {}));
    out.large = await run([reply(413, '<html>')], () => siteAnswer('/a', post({})));
    out.out = await run([reply(401, { error: 'login_required' })], () => siteAnswer('/a', post({})));
    const stop = new AbortController();
    out.given_up = await run([never], async () => { setTimeout(() => stop.abort(), 20); try { await siteFetch('/a', { signal: stop.signal }); return 'answered'; } catch (e) { return e.name; } });
    out.no_content = await run([new Response(null, { status: 204 })], async () => (await siteFetch('/a')).status);
    console.log(JSON.stringify(out));
})();
"""
if shutil.which("node"):
    folder = tempfile.mkdtemp()
    with open(os.path.join(folder, "run.js"), "w", encoding="utf-8") as f:
        f.write(SCRIPT)
    done = subprocess.run(["node", os.path.join(folder, "run.js"), os.path.join(_lib.ROOT, "assets", "js", "net.js")], capture_output=True, text=True, encoding="utf-8", timeout=60)
    shutil.rmtree(folder)
    try:
        out = json.loads(done.stdout)
    except ValueError:
        out = {}
        check("the script runs", False, done.stderr[:800])
    if out:
        one = out["again"]
        check("the page sends it again by itself, once, with the new token in the body and the header", one["r"] == {"success": True} and [json.loads(s["body"]) for s in one["sent"]] == [{"csrf_token": "old", "n": 1}, {"csrf_token": "new", "n": 1}]
              and [s["token"] for s in one["sent"]] == ["old", "new"], one)
        check("… and keeps the new one for the next request", (one["field"], one["meta"]) == ("new", "new"), one)
        check("a server that never accepts it is not asked for ever", len(out["loop"]["sent"]) == 3 and out["loop"]["r"]["code"] == "csrf", out["loop"])
        check("nothing else is ever sent twice", len(out["other"]["sent"]) == 1, out["other"])
        check("a form with a file too", out["form"]["r"] == {"token": "new", "file": 1}, out["form"])
        check("an answer that does not come ends with a sentence", out["late"]["r"]["code"] == "timeout" and out["late"]["r"]["error"] == "js.common.net_timeout" and out["late"]["r"]["lost"], out["late"])
        check("… also when it stops half way", out["slow_body"]["r"]["code"] == "timeout", out["slow_body"])
        check("no network, a broken answer and too much at once are three different sentences",
              [out[k]["r"]["error"] for k in ("offline", "html", "large")] == ["js.common.net_offline", "js.common.net_invalid", "js.common.net_too_large"], [out[k]["r"] for k in ("offline", "html", "large")])
        check("a session that has ended is told to the page", out["out"]["said"] == ["site:signedout"] and out["again"]["said"] == [], out["out"])
        check("a question the page itself gave up is no error of the network", out["given_up"]["r"] == "AbortError", out["given_up"])
        check("an answer without a body is an answer", out["no_content"]["r"] == 204, out["no_content"])
else:
    skip("the script of the pages", "Node is not installed here")

session_of = lambda browser: next((one.value for one in browser.cookies() if one.name == "PHPSESSID"), "")
late = _lib.Browser(BASE)
late.page("?action=login")
was = session_of(late)
lose(late)
codes = [late.call(asked, "GET")[0] for asked in ("user_me", "shout_list", "admin/state")]
check("a question asked in the background brings no session of its own, which could take the place of one that signing in has just made", was != "" and session_of(late) == was, (codes, was, session_of(late)))
first, second = again(late, "user_login", {"login": "sp_ann", "password": _lib.MEMBER_PASS})
check("… and one that needs a session gets it", first[1].get("code") == "csrf" and second[0] == 200 and session_of(late) not in ("", was), (first, second[0]))

_lib.finish()
