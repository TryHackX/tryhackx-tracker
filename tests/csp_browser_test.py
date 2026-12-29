"""The Content-Security-Policy as a browser keeps it: every page under the strict one, and what Settings allow in all three modes.
python tests/run.py csp_browser      Needs Playwright with its Chromium; without them the file is skipped."""
import re

import _lib
from _lib import ROOT, account, check, settings

_lib.guard()
_lib.keep_settings()
ON = dict(csp_extra_hosts="https://widgets.example.org", csp_report_enabled="0", users_enabled="1", whitelist_enabled="1", index_enabled="1", search_enabled="1",
          comments_enabled="1", stats_enabled="1", shout_enabled="1", shout_placement="page", tags_enabled="1", member_directory_enabled="1", transparency_enabled="1",
          recaptcha_enabled="1", captcha_provider="recaptcha", recaptcha_site_key="site", recaptcha_secret="secret", rt_video_files="1", rt_youtube="click")
settings(csp_mode="enforce", **ON)
site = _lib.site()
owner = _lib.Browser(site).sign_in()
page = _lib.window(owner, policy=True)
if page is None:
    _lib.skip("the policy in a browser", "Playwright is not installed")
    _lib.finish()

GIVEN = {"https://widgets.example.org/w.js": ("text/javascript", "window.fromWidget = 1;"), "https://elsewhere.example.org/x.js": ("text/javascript", "window.fromElsewhere = 1;"),
         "https://www.gstatic.com/recaptcha/s.css": ("text/css", "body{--given:1}"), "https://files.example.org/v.mp4": ("video/mp4", "")}


def outside(route):
    kind, text = GIVEN.get(route.request.url, (None, ""))
    if kind:
        route.fulfill(status=200, content_type=kind, body=text)
    elif "google" in route.request.url or "recaptcha" in route.request.url:
        route.fulfill(status=200, content_type="text/javascript", body="")
    else:
        route.continue_()


def watch(seen):
    seen.context.route(re.compile("^https://"), outside)
    seen.add_init_script("window.__refused = []; document.addEventListener('securitypolicyviolation', e => window.__refused.push([e.disposition, e.effectiveDirective, e.blockedURI, e.sourceFile, e.lineNumber]));")
    return seen


def refused(seen, only="enforce"):
    return [r for r in seen.evaluate("window.__refused") if r[0] == only]


watch(page)
index = open(ROOT + "/index.php", encoding="utf-8").read()
panel = sorted(set(re.findall(r"\$action === '((?:admin|settings)[a-z-]*)'", index)))
public = [r for r in re.findall(r"^\s+'([a-z]+)'\s*=>\s*'templates/pages/", open(ROOT + "/includes/site.php", encoding="utf-8").read(), re.M)]
account("cb_member")
member = watch(_lib.window(_lib.Browser(site).member("cb_member"), policy=True))
bad, seen = [], []
for who, addresses in ((page, panel), (member, public)):
    for action in addresses:
        who.goto(site + "?action=" + action + ("&name=cb_member" if action == "u" else ""), wait_until="load")
        who.wait_for_timeout(250)
        seen.append(action)
        bad += [(action, *r[1:]) for r in refused(who)]
check("no page of the site or of the panel has anything the strict policy refuses", bad == [] and len(seen) > 25, bad[:6] or seen)
check("… and no script broke on any of them", page.errors + member.errors == [], page.errors + member.errors)

LOAD = """async () => {
    const wait = (el) => new Promise(r => { el.onload = () => r(true); el.onerror = () => r(false); document.head.appendChild(el); });
    const script = (src) => wait(Object.assign(document.createElement('script'), { src }));
    const inline = document.createElement('script'); inline.textContent = 'window.fromInline = 1;'; document.head.appendChild(inline);
    const out = { widget: await script('https://widgets.example.org/w.js'), elsewhere: await script('https://elsewhere.example.org/x.js'),
                  sheet: await wait(Object.assign(document.createElement('link'), { rel: 'stylesheet', href: 'https://www.gstatic.com/recaptcha/s.css' })), inline: !!window.fromInline };
    const video = document.createElement('video'); video.src = 'https://files.example.org/v.mp4'; document.body.appendChild(video); video.load();
    await new Promise(r => setTimeout(r, 300));
    out.video = !window.__refused.some(r => r[0] === 'enforce' && r[1] === 'media-src');
    return out;
}"""
for mode, inline in (("enforce", False), ("report", True), ("off", True)):
    settings(csp_mode=mode)
    member.goto(site + "?action=info")
    got = member.evaluate(LOAD)
    check("mode %s: the extra host, reCAPTCHA's stylesheet and a video load; a host nobody named does not" % mode,
          got["widget"] and got["sheet"] and got["video"] and not got["elsewhere"], got)
    check("mode %s: a script written into the page %s" % (mode, "runs" if inline else "does not run"), got["inline"] is inline, got)
    if mode == "report":
        check("… and the strict policy has it on record", any(r[1].startswith("script-src") and r[2] == "inline" for r in refused(member, "report")), member.evaluate("window.__refused"))
settings(csp_mode="off", rt_video_files="0")
member.goto(site + "?action=info")
check("a video from elsewhere is refused while the setting is off", member.evaluate(LOAD)["video"] is False)

settings(csp_mode="enforce")
member.goto(site + "api.php?endpoint=user_avatar_default&l=S&c=10")
check("a picture of the API opened by itself is still a picture", member.evaluate("document.documentElement.outerHTML.length") > 0 and "error" not in member.content()[:200].lower(), member.content()[:200])
_lib.finish()
