"""What the account page asks for by itself: the first message of an empty box comes in, a late answer is not drawn over a newer one, and nothing is asked once nobody is signed in.
python tests/run.py account_polls      Needs Playwright with its Chromium; without them the file is skipped."""
import _lib
from _lib import Browser, account, change, check, finish, settings, skip

_lib.guard()
settings(users_enabled=1, pm_enabled=1, pm_who="all", pm_live_seconds=5, friends_enabled=1, profiles_enabled=1, antispam_enabled=0, rate_limit_user_login=1000, rate_limit_pm=100000, pm_max_per_day=1000,
         recaptcha_enabled=0, sounds_enabled=0, shout_enabled=0, default_language="en")
BASE = _lib.site()
ids = {n: account(n, ["pm.send", "friends.use"]) for n in ("ap_ann", "ap_bob", "ap_cat")}
ann, bob = Browser(BASE).member("ap_ann"), Browser(BASE).member("ap_bob")
a, b = sorted((ids["ap_ann"], ids["ap_cat"]))
change("INSERT INTO user_friends (user_id, friend_id, status, accepted_at) VALUES (?, ?, 'accepted', NOW())", a, b)
page = _lib.window(ann)
if page is None:
    skip("the account page in a browser", "no Playwright here")
    finish()
until = lambda test: any(test() or page.wait_for_timeout(50) for _ in range(120))
asked, sent = [], []
page.on("request", lambda r: sent.append(r.url.split("endpoint=")[1]) if "endpoint=user_messages" in r.url else None)
page.on("response", lambda r: asked.append((r.url.split("endpoint=")[1], r.status)) if "endpoint=user_messages" in r.url else None)

held = []
page.route("**/*endpoint=user_people&view=incoming*", lambda r: held.append(r))
page.goto(BASE + "?action=account#people")
page.wait_for_selector("#pe-tab-friends")
until(lambda: "ap_cat" in page.inner_text("#pe-list"))
page.click("#pe-tab-incoming")
until(lambda: held)
page.click("#pe-tab-friends")
until(lambda: "ap_cat" in page.inner_text("#pe-list"))
with page.expect_response(lambda r: "view=incoming" in r.url):
    held[0].continue_()
page.wait_for_timeout(300)
check("the answer to a list left meanwhile is not drawn over the one that is open", "ap_cat" in page.inner_text("#pe-list") and "active" in page.get_attribute("#pe-tab-friends", "class"), page.inner_text("#pe-list")[:200])

leases = lambda: page.evaluate("Object.keys(localStorage).filter((k) => k.startsWith('thx_pulse'))")
page.evaluate("window.PulseTick()")
check("what the tabs of one browser share about news belongs to the account", until(lambda: leases() == ["thx_pulse:%d" % ids["ap_ann"]]), leases())
page.clock.install()
page.goto(BASE + "?action=account#messages")
until(lambda: any(q.startswith("user_messages&view=inbox") for q, _ in asked))
bob.post("user_messages", {"op": "send", "to": "ap_ann", "body": "The very first one", "format": "bbcode"})
page.clock.run_for(6000)
row = page.locator("#pm-th-ap_bob")
check("the first message of an empty box appears by itself", until(lambda: row.count() == 1) and "The very first one" in row.inner_text(), page.inner_text("#pm-threads")[:200])
row.click()
page.wait_for_selector(".pm-msg")
bob.post("user_messages", {"op": "send", "to": "ap_ann", "body": "And the second", "format": "bbcode"})
page.clock.run_for(6000)
check("… and the next one in the open conversation", until(lambda: "And the second" in page.inner_text("#pm-thread")), page.inner_text("#pm-thread")[-200:])


def left_alone(where):
    """The session ends; one more question is refused, and in the minute after it there is none."""
    change("UPDATE users SET sessions_valid_from = UNIX_TIMESTAMP() + 600 WHERE id = ?", ids["ap_ann"])
    asked.clear()
    page.clock.run_for(6000)
    until(lambda: [q for q, s in asked if s == 401])
    page.wait_for_timeout(200)
    refused = [q for q, s in asked if s == 401]
    sent.clear()
    for _ in range(4):
        page.clock.run_for(15000)
        page.wait_for_timeout(100)
    check("once nobody is signed in %s asks once more and then no more" % where, len(refused) == 1 and sent == [], (refused, sent[:4]))
    change("UPDATE users SET sessions_valid_from = 0 WHERE id = ?", ids["ap_ann"])


left_alone("an open conversation")
page.goto("about:blank")
page.goto(BASE + "?action=account#messages")
until(lambda: row.count() == 1)
page.clock.run_for(6000)
left_alone("the list of conversations")

leaving = _lib.window(bob)
leaving.goto(BASE + "?action=account")
leaving.evaluate("window.PulseTick()")
leaving.wait_for_function("Object.keys(localStorage).some((k) => k.startsWith('thx_pulse'))")
leaving.click("#account-logout")
leaving.wait_for_url(lambda u: "action=account" not in u)
check("whoever signs out leaves nothing about it behind", leaving.evaluate("Object.keys(localStorage).filter((k) => k.startsWith('thx_pulse:%d'))" % ids["ap_bob"]) == [])
finish()
