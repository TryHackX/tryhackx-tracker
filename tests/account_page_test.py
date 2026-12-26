"""The account page: it says whether something was saved, what waits for a confirmed address, and "all" means what is on the screen.  python tests/account_page_test.py"""
import json
import re

import _lib
from _lib import change, check, php, rows, settings, value

BASE = _lib.site()
settings(users_enabled=1, users_require_email_verify=1, rate_limit_user_login=0, pm_enabled=1, friends_enabled=1, profiles_enabled=1, lists_enabled=1, lists_public_enabled=1,
         rep_enabled=1, user_avatars_enabled=1, users_require_captcha=0)
ANN, NEW, BARE, POOR = _lib.account("ap_ann"), _lib.account("ap_new", email_verified=0), _lib.account("ap_bare", email_verified=0, email=None), _lib.account("ap_poor", ["profile.view"])
for one in (NEW, BARE):
    php("userSyncVerifiedGroup($db, $data);", one)
told = lambda who, title, kind="admin", sender=None: change("INSERT INTO user_notifications (user_id, type, title, sender_id) VALUES (?, ?, ?, ?)", who, kind, title, sender)
unread = lambda who: [r["title"] for r in rows("SELECT title FROM user_notifications WHERE user_id = ? AND read_at IS NULL ORDER BY id", who)]
left = lambda who: [r["title"] for r in rows("SELECT title FROM user_notifications WHERE user_id = ? ORDER BY id", who)]
ann = _lib.Browser(BASE).member("ap_ann")

for title in ("one", "two", "three"):
    told(ANN, title)
_, seen = ann.call("user_notifications")
check("the list says up to where it goes", seen["newest"] == value("SELECT MAX(id) FROM user_notifications WHERE user_id = ?", ANN) and (seen["unread"], seen["read"], seen["total"]) == (3, 0, 3), seen)
told(ANN, "a warning that came meanwhile", "warning")
_, answer = ann.post("user_notifications", {"all": 1, "up_to": seen["newest"]})
check("“Mark all read” leaves what came since", answer["marked"] == 3 and unread(ANN) == ["a warning that came meanwhile"], (answer, unread(ANN)))
change("UPDATE user_notifications SET read_at = NOW() WHERE user_id = ?", ANN)
_, answer = ann.post("user_notifications", {"delete_read": 1, "up_to": seen["newest"]})
check("… and so does “Delete read”", answer["deleted"] == 3 and left(ANN) == ["a warning that came meanwhile"], (answer, left(ANN)))
told(ANN, "one more")
_, answer = ann.post("user_notifications", {"all": 1})
check("a page from before the upgrade marks them all, as it did", unread(ANN) == [], (answer, unread(ANN)))

for asks, op in (("ap_poor", "accept"), ("ap_new", "decline")):
    sender = value("SELECT id FROM users WHERE username = ?", asks)
    change("INSERT INTO user_friends (user_id, friend_id, status) VALUES (?, ?, 'pending')", sender, ANN)
    told(ANN, asks + " asks", "friend_request", sender)
    ann.post("user_people", {"op": op, "user": asks})
    check("after “%s” its notification is read" % op, asks + " asks" not in unread(ANN), unread(ANN))

door = {who: _lib.Browser(BASE).member(who) for who in ("ap_new", "ap_bare", "ap_poor")} | {"ap_ann": ann}
page = lambda who: door[who].page("?action=account")[1]
sentences = lambda html: [re.sub(r"<[^>]+>", "", s) for s in re.findall(r'<p class="acc-perm-warn">(.*?)</p>', html, re.S)]
new = page("ap_new")
check("a new member reads that it starts with the confirmed address, not that an administrator grants it",
      sentences(new) and all("once you confirm your e-mail address" in s for s in sentences(new)) and "data-verify-send" in new and 'href="#acc-card-profile"' in new, sentences(new))
check("… and sees nothing about votes, which they cannot give yet", 'data-pane="votes"' not in new and 'id="acc-votes-public"' not in new)
change("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote) VALUES (?, 'user', ?, 1)", "ab" * 20, str(NEW))
check("… unless they gave one before", 'data-pane="votes"' in page("ap_new"))
bare = page("ap_bare")
check("without an address the same sentence leads to its field", 'href="#acc-new-email"' in bare and "data-verify-send" not in bare, sentences(bare))
poor = page("ap_poor")
check("a confirmed member whose groups do not give it reads who does", any("An administrator grants it" in s for s in sentences(poor)) and not any("once you confirm" in s for s in sentences(poor)), sentences(poor))
change("UPDATE users SET email_verified = 1 WHERE id = ?", NEW)
php("userSyncVerifiedGroup($db, $data);", NEW)
check("after the confirmation the sentences are gone", not any("once you confirm" in s for s in sentences(page("ap_new"))))
settings(users_require_email_verify=0)
check("a site that confirms no addresses says nothing about them", not any("once you confirm" in s for s in sentences(page("ap_bare"))))
settings(users_require_email_verify=1)
mine = page("ap_ann")
order = [mine.index(piece) for piece in ('id="acc-pane-overview"', 'id="acc-security"', 'id="account-form"', 'id="acc-sessions"', 'id="acc-pane-notifications"')]
check("the password is changed in the Security card, and the notifications have a tab of their own", order == sorted(order) and 'data-pane="notifications"' in mine, order)

SWITCHES = "users pm friends directory fav fav_public fav_who profiles lists lists_public rep shout sounds comments user_avatars user_covers user_2fa account_export auth_bridge profile_votes profile_descriptions who_votes".split()
settings(**{name + "_enabled": 1 for name in SWITCHES}, wl_allow_description=1, whitelist_public_enabled=1, whitelist_submit_mode="users", tracker_mode="whitelist", wl_submitter_public=1, account_picture_side="left", account_cover_side="left", rep_mode="stars", default_language="en")
FULL = _lib.account("ap_full", language="en")
change("INSERT INTO user_warnings (user_id, reason, by_name, action) VALUES (?, 'Rude words of the full one', 'mod', 'warn')", FULL)
change("INSERT INTO user_identities (user_id, client_id, provider, external_id, external_name) VALUES (?, 1, 'Forum of the test', '77', 'full on the forum')", FULL)
door["ap_full"] = _lib.Browser(BASE).member("ap_full")
found = lambda pattern: re.findall(pattern, page("ap_full"))
TABS = ["overview", "notifications", "favourites", "votes", "descriptions", "images", "uploads", "lists", "messages", "people", "members", "sounds"]
check("with everything on there are twelve tabs in one order, and each has its pane", found(r'data-pane="(\w+)"') == TABS and sorted(found(r'id="acc-pane-(\w+)"')) == sorted(TABS), found(r'data-pane="(\w+)"'))
check("the overview comes first and is the one that is open", found(r'id="acc-pane-(\w+)"[^>]*tabpanel"[^>]*>')[0] == "overview" and len(found(r'id="acc-pane-\w+"[^>]* hidden>')) == len(TABS) - 1)
card = r'<section class="account-card[^"]*" id="acc-([\w-]+)"'
BEFORE, AFTER = ["card-standing", "card-profile"], ["card-mail", "card-groups", "card-lang", "tz", "privacy"]
check("the picture and the cover stand right under the profile, and the security after all other cards", found(card) == BEFORE + ["avatar", "cover"] + AFTER + ["bridge", "security"], found(card))
settings(account_picture_side="right", account_cover_side="right")
check("… or under the answers about privacy", found(card) == BEFORE + AFTER + ["avatar", "cover", "bridge", "security"], found(card))
check("what the editor of pictures needs is there once", len(found(r'id="acc-media-data"')) == 1)
answers = r'<input type="checkbox" id="acc-([\w-]+-(?:public|listed))"'
ANSWERS = ["fav-public", "fav-listed", "votes-public", "votes-listed", "descs-public", "images-public", "credit-public", "lists-public", "profile-listed"]
check("every question about privacy is asked, in one order", found(answers) == ANSWERS, found(answers))
named = lambda key: php("echo _h($data);", key) in page("ap_full")
check("votes are named by the way the site votes", named("account.tab_votes_stars") and named("account.votes_public_label_stars") and named("account.votes_listed_label_stars"))
check("the page says where the account signs in from", "Forum of the test" in page("ap_full") and "full on the forum" in page("ap_full"))
check("a warning is seen by the one who has it, whatever the address asks for", "Rude words of the full one" in page("ap_full")
      and "Rude words" not in door["ap_ann"].page("?action=account&id=%d&user=ap_full&user_id=%d" % (FULL, FULL))[1])
settings(who_votes_enabled=0, fav_who_enabled=0)
check("a question about a section that is off is not asked", found(answers) == [a for a in ANSWERS if a not in ("fav-listed", "votes-listed")], found(answers))
settings(lists_enabled=0, fav_enabled=0, pm_enabled=0, sounds_enabled=0, profiles_enabled=0, directory_enabled=0)
check("a feature that is off has neither a tab nor a pane", not {"lists", "favourites", "messages", "sounds", "members"} & set(found(r'data-pane="(\w+)"') + found(r'id="acc-pane-(\w+)"')), found(r'data-pane="(\w+)"'))
settings(lists_enabled=1, fav_enabled=1, pm_enabled=1, profiles_enabled=1, directory_enabled=1)

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    print("SKIP the half in a browser: no Playwright here")
    _lib.finish()

with sync_playwright() as play:
    chrome = play.chromium.launch()
    faults = []

    def window(who):
        seen = chrome.new_context(viewport={"width": 1300, "height": 900}, reduced_motion="reduce")
        seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in door[who].cookies()])
        one = seen.new_page()
        one.set_default_timeout(15000)
        one.on("pageerror", lambda x: faults.append(str(x)[:300]))
        one.goto(BASE + "?action=account")
        return one

    def until(one, script, arg=None):
        try:
            one.wait_for_function(script, arg=arg, timeout=6000)
            return True
        except Exception:
            return False

    me = window("ap_ann")
    said = lambda words: until(me, "(w) => [...document.querySelectorAll('.pub-tip, .site-toast')].some(x => x.innerText.includes(w))", words)
    quiet = lambda: me.evaluate("document.querySelectorAll('.pub-tip, .site-toast').forEach(x => x.remove())")
    refused = {"status": 429, "content_type": "application/json", "body": json.dumps({"error": "rate_limit", "retry_after": 1200})}
    box = lambda column: lambda: value("SELECT %s FROM users WHERE id = ?" % column, ANN)
    fields = [("#acc-votes-public", "user_privacy", box("votes_public")), ("#acc-lists-public", "user_privacy", box("lists_public")), ("#acc-bulk-pref", "user_email_prefs", box("bulk_optout")),
              ("#acc-mail-pref", "user_email_prefs", lambda: value("SELECT enabled FROM email_preferences WHERE email = 'ap_ann@example.org' AND type = 'account'"))]
    choices = [("#acc-pm-who", "user_privacy", "nobody", box("pm_who")), ("#acc-timezone", "user_update", "Asia/Tokyo", box("timezone"))]
    for selector, endpoint, stored in fields:
        address = re.compile("endpoint=" + endpoint)
        was = me.is_checked(selector)
        me.route(address, lambda route: route.fulfill(**refused))
        me.evaluate("(s) => document.querySelector(s).click()", selector)
        check("%s refused: it goes back and says why" % selector, said("20 min") and until(me, "([s, v]) => document.querySelector(s).checked === v", [selector, was]))
        me.unroute(address)
        quiet()
        me.context.set_offline(True)
        me.evaluate("(s) => document.querySelector(s).click()", selector)
        check("… without a connection too", said("No connection") and until(me, "([s, v]) => document.querySelector(s).checked === v", [selector, was]))
        me.context.set_offline(False)
        quiet()
        before = stored()
        me.evaluate("(s) => document.querySelector(s).click()", selector)
        check("… and saved, it says so", said("Saved") and me.is_checked(selector) != was and stored() != before, (before, stored()))
        quiet()
    for selector, endpoint, wanted, stored in choices:
        address = re.compile("endpoint=" + endpoint)
        was = me.input_value(selector)
        me.route(address, lambda route: route.fulfill(**refused))
        me.select_option(selector, wanted)
        check("%s refused: the old choice is back" % selector, said("20 min") and until(me, "([s, v]) => document.querySelector(s).value === v", [selector, was]))
        me.unroute(address)
        quiet()
        if selector == "#acc-timezone":
            with me.expect_navigation():
                me.select_option(selector, wanted)
            check("… and saved, the page comes in the new zone", stored() == wanted and me.input_value(selector) == wanted, stored())
            continue
        me.select_option(selector, wanted)
        check("… and saved, it says so", said("Saved") and stored() == wanted, stored())
        quiet()

    change("DELETE FROM user_notifications WHERE user_id = ?", ANN)
    told(ANN, "ap_poor asks", "friend_request", POOR)
    told(ANN, "news")
    me.goto(BASE + "?action=account#notifications")
    me.reload()
    me.wait_for_selector(".acc-notif")
    check("the tab counts the unread ones", me.inner_text("#acc-unread-badge") == "2")
    me.click(".acc-notif a[href='#people']")
    check("“Open friends” reads the notification as “Show” does", until(me, "() => document.querySelector('#acc-unread-badge').innerText === '1'") and unread(ANN) == ["news"], unread(ANN))
    me.click("[data-pane=notifications]")
    told(ANN, "came meanwhile")
    me.click("#acc-mark-all")
    check("“Mark all read” in the page leaves what it did not show", until(me, "() => [...document.querySelectorAll('.acc-notif:not(.acc-notif-read)')].map(x => x.innerText.includes('came meanwhile')).join() === 'true'") and unread(ANN) == ["came meanwhile"], unread(ANN))
    me.click("#acc-delete-read")
    asked = me.inner_text(".shout-confirm")
    check("“Delete read” asks first and says how many", "2" in asked and len(left(ANN)) == 3, asked)
    me.click(".shout-yes")
    check("… and then deletes those", until(me, "() => document.querySelectorAll('.acc-notif').length === 1") and left(ANN) == ["came meanwhile"], left(ANN))
    me.goto(BASE + "?action=account#acc-change")
    me.reload()
    check("an address kept from before still leads to the form", me.is_visible("#account-form") and me.is_visible("#acc-pane-overview") and me.is_hidden("#acc-pane-notifications"))

    _lib.Browser(BASE).member("ap_ann")
    me.reload()
    rows_of = "() => document.querySelectorAll('.acc-session').length"
    until(me, "() => document.querySelector('.acc-session button') !== null")
    before = me.evaluate(rows_of)
    me.click(".acc-session button")
    check("a device is not signed out before the password is typed, and the page says so", "password first" in me.inner_text("#acc-sessions-msg") and me.evaluate(rows_of) == before, me.inner_text("#acc-sessions-msg"))
    me.fill("#acc-sessions-pass", _lib.MEMBER_PASS)
    me.click(".acc-session button")
    check("… then it leaves the list", until(me, "() => document.querySelectorAll('.acc-session').length === %d" % (before - 1)) and "Signed out" in me.inner_text("#acc-sessions-msg"))

    change("UPDATE users SET email_verified = 0 WHERE id = ?", NEW)
    php("userSyncVerifiedGroup($db, $data);", NEW)
    other = window("ap_new")
    other.route(re.compile("endpoint=user_verify_send"), lambda route: route.fulfill(**refused))
    other.click("#acc-verify-send")
    check("why the link was not sent stands under the button, which can be pressed again",
          until(other, "() => (document.querySelector('.send-said[role=status]') || {innerText: ''}).innerText.includes('20 min')") and other.is_enabled("#acc-verify-send"))
    check("no error in the pages", faults == [], faults)
    chrome.close()
_lib.finish()
