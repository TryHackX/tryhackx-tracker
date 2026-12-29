"""Private messages: what was written to somebody stays theirs to read and report, and a phone shows one thing at a time.  python tests/run.py messages_test"""
import json
import os
import threading
import time
import urllib.error

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, skip, value

_lib.guard()
settings(users_enabled=1, pm_enabled=1, pm_who="all", pm_live_seconds=5, pm_hidden_days=30, friends_enabled=1, profiles_enabled=1, directory_enabled=1, antispam_enabled=1, antispam_staff_exempt=0, antispam_new_days=0,
         antispam_pm_new_hour=0, antispam_pm_new_day=0, rate_limit_user_login=1000, rate_limit_pm=100000, pm_max_per_day=1000, pm_max_chars=4000, recaptcha_enabled=0, default_language="en", fav_enabled=0, lists_enabled=0,
         sounds_enabled=0, profile_votes_enabled=0, wl_allow_description=0, shout_enabled=0)
BASE = _lib.site()
RIGHTS = ["pm.send", "pm.report", "friends.use", "directory.view", "favourites.view_others"]
ids = {n: _lib.account(n, RIGHTS) for n in ("ms_ann", "ms_bob", "ms_cat", "ms_dan", "ms_eve")}
who = {n: Browser(BASE).member(n) for n in ids}
ann, bob, cat = who["ms_ann"], who["ms_bob"], who["ms_cat"]
send = lambda one, to, words, **more: one.post("user_messages", {"op": "send", "to": to, "body": words, "format": "bbcode", **more})
inbox = lambda one, view="inbox": one.call("user_messages&view=" + view)[1]
talk = lambda one, name: one.call("user_messages&with=" + name)
listed = lambda one, view="inbox": {t["with"]: t for t in inbox(one, view)["threads"]}
people = lambda one, op, name, **more: one.post("user_people", {"op": op, "user": name, **more})


def profile(one, name):
    try:
        return one.page("?action=u&name=" + name)[1]
    except urllib.error.HTTPError as refused:
        return str(refused.code)


send(ann, "ms_bob", "I know where you live")
people(ann, "block", "ms_bob", hide_profile=1)
box, (code, conversation) = inbox(bob), talk(bob, "ms_ann")
check("who hides after writing does not take the message along: it is on the list and counted", listed(bob).get("ms_ann", {}).get("preview") == "I know where you live" and box["counts"]["inbox"] == 1, box)
check("… it can be read and reported, not answered, and leads to no profile", code == 200 and conversation["can_write"] is False and conversation["reason"] == "hidden" and conversation["may_report"] and conversation["profile"] is False
      and conversation["hidden_until"] and len(conversation["rows"]) == 1, (code, conversation))
check("… a report of it is taken", bob.post("user_messages", {"op": "report", "message": conversation["rows"][0]["id"], "reason": "threat"})[1].get("reported") == conversation["rows"][0]["id"])
check("… while the profile and an answer meet nobody", profile(bob, "ms_ann") == "404" and "profile-top" in profile(bob, "ms_cat") and send(bob, "ms_ann", "Why?") == (404, {"error": "not_found"}))
check("… the poll says the same as the conversation", bob.call("user_messages&poll=1&with=ms_ann&after=0")[1].get("success") is True)
found = bob.call("user_messages&view=inbox&deep=1&search=where")[1]["threads"]
check("… and the search finds it", [t["with"] for t in found] == ["ms_ann"], found)
change("UPDATE user_messages SET read_at = NOW() - INTERVAL 31 DAY, created_at = NOW() - INTERVAL 40 DAY WHERE sender_id = ?", ids["ms_ann"])
box = inbox(bob)
check("a month after it was read it goes from everywhere at once", box["threads"] == [] and box["counts"]["inbox"] == 0 and box["stamp"] == "" and talk(bob, "ms_ann")[0] == 404
      and bob.call("user_messages&poll=1&with=ms_ann&after=0")[0] == 404 and bob.call("user_messages&view=inbox&deep=1&search=where")[1]["threads"] == [], box)
settings(pm_hidden_days=60)
check("… how long is a setting", "ms_ann" in listed(bob) and talk(bob, "ms_ann")[0] == 200)
settings(pm_hidden_days=30)
change("UPDATE user_messages SET read_at = NULL WHERE sender_id = ?", ids["ms_ann"])
check("a message nobody has read yet waits, however old", inbox(bob)["unread"] == 1 and "ms_ann" in listed(bob))
bob.post("user_messages", {"op": "trash", "with": "ms_ann"})
check("… and it can be thrown away and brought back", "ms_ann" not in listed(bob) and "ms_ann" in listed(bob, "trash"), listed(bob, "trash"))
bob.post("user_messages", {"op": "purge", "with": "ms_ann"})
check("… thrown away for good, there is nobody of that name again", talk(bob, "ms_ann")[0] == 404)
people(ann, "block", "ms_dan", hide_profile=1)
check("who never wrote is nowhere", talk(who["ms_dan"], "ms_ann")[0] == 404 and inbox(who["ms_dan"])["threads"] == [])

send(cat, "ms_bob", "See you on Friday")
send(bob, "ms_cat", "Fine")
people(cat, "follow", "ms_bob")
people(who["ms_dan"], "follow", "ms_bob")
people(bob, "accept", "ms_dan")
people(bob, "block", "ms_eve")
before = bob.call("user_people&view=friends")[1]
change("UPDATE users SET status = 'banned', banned_until = NOW() + INTERVAL 7 DAY WHERE id IN (?, ?, ?)", ids["ms_cat"], ids["ms_dan"], ids["ms_eve"])
row, (code, conversation) = listed(bob).get("ms_cat"), talk(bob, "ms_cat")
check("a conversation with somebody suspended stays, and says so", row and row["suspended"] is True and code == 200 and conversation["suspended"] is True and conversation["reason"] == "suspended" and len(conversation["rows"]) == 2
      and conversation["may_report"], (row, conversation))
check("… it can be thrown away as any other", bob.post("user_messages", {"op": "trash", "with": "ms_cat"})[1].get("changed") is True and bob.post("user_messages", {"op": "restore", "with": "ms_cat"})[1].get("changed") is True)
tabs = {v: bob.call("user_people&view=" + v)[1] for v in ("friends", "incoming", "pending", "blocks")}
check("the numbers on the tabs of people are the numbers of the lists", before["counts"] == {"friends": 1, "pending": 0, "incoming": 1, "blocks": 1}
      and tabs["friends"]["counts"] == {v: len(tabs[v]["rows"]) for v in tabs} == {"friends": 0, "incoming": 0, "pending": 0, "blocks": 1}, (before["counts"], tabs["friends"]["counts"]))
check("a block can be taken off somebody suspended, who is on that list with a word about it", tabs["blocks"]["rows"][0]["suspended"] is True and people(bob, "unblock", "ms_eve")[1].get("success") is True
      and people(bob, "decline", "ms_cat")[0] == 200 and people(bob, "follow", "ms_cat")[0] == 404)
change("UPDATE users SET status = 'active', banned_until = NULL WHERE id IN (?, ?, ?)", ids["ms_cat"], ids["ms_dan"], ids["ms_eve"])

line = lambda words, form="bbcode": php("foreach (['richtext', 'lists', 'people'] as $f) require_once 'includes/' . $f . '.php'; echo pmPreview($data[0], $data[1]);", [words, form])
wanted = {"[list][*]first point[*]second[/list]": "first point - second", "[b]Hello[/b] [i]you[/i]": "Hello you", "[quote=Bob]old [quote]older[/quote] words[/quote]the answer": "the answer", "[quote]only this[/quote]": "only this",
          "I <3 you and that is all": "I <3 you and that is all", "Film [2024] is out": "Film [2024] is out", "[url=https://example.org/x]the page[/url]": "the page", "look: [hide]a secret[/hide] ok": "look: […] ok",
          "[spoiler=End]he dies[/spoiler]": "[…]", "[img]https://example.org/a.png[/img]": "", "one\n\ntwo": "one two", "word " * 60: ("word " * 28)[:139].rstrip() + "…"}
marked = {"**Hi** [the page](https://example.org) ~~x~~": "Hi the page x", "> said before\nthe answer": "the answer", "-5 degrees": "-5 degrees", "- one\n- two": "one - two", "||he dies|| or not": "[…] or not", "I <3 you": "I <3 you"}
got = {**{k: line(k) for k in wanted}, **{k: line(k, "markdown") for k in marked}}
check("the list shows what was said, not how it is marked", got == {**wanted, **marked}, {k: v for k, v in got.items() if v != {**wanted, **marked}[k]})
send(cat, "ms_bob", "[list][*]first[*]second[/list]")
check("… in the inbox too", listed(bob)["ms_cat"]["preview"] == "first - second", listed(bob)["ms_cat"])

said = [send(bob, "ms_cat", words)[0] for words in ("Thank you!", "Thank you!", "Thank you!", "See you on Friday at the station", "See you on Friday at the station", "See you on Friday at the station")]
check("a courtesy may be said again, a long sentence the third time is a repeat", said == [200] * 5 + [409], said)

began = time.time()
code, answer = send(bob, "ms_cat", "ab " * 1700000)
check("five megabytes are too long, said quickly", (code, answer.get("error")) == (400, "too_long") and time.time() - began < 3, (code, answer, time.time() - began))
hold = """require_once 'includes/antispam.php'; require_once 'includes/people.php';
$cfg = ['captcha_provider' => 'turnstile', 'turnstile_site_key' => 's', 'turnstile_secret' => 's', 'recaptcha_enabled' => '1', 'antispam_enabled' => '1'] + $cfg;
$db->exec("INSERT INTO antispam_state (context, subject, captcha, last_at, updated_at) VALUES ('message', 'u:1', 1, UNIX_TIMESTAMP() - 100, UNIX_TIMESTAMP()), ('message', 'u:2', 0, 0, UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE captcha = VALUES(captcha), last_at = VALUES(last_at)");
putenv('CAPTCHA_VERIFY_URL=http://127.0.0.1:9/');
$t = str_repeat('x', 40); $u = fn($n) => ['key' => 'u:' . $n, 'uid' => $n, 'guest' => false, 'user' => ['id' => $n]];
$out = [antispamCaptchaAhead($db, $cfg, 'message', $u(1), ['captcha_token' => $t]), antispamCaptchaAhead($db, $cfg, 'message', $u(2), ['captcha_token' => $t]), antispamCaptchaAhead($db, $cfg, 'message', $u(1), [])];
$cfg['antispam_message_steps'] = '';
foreach ([true, false, null] as $c) { $r = antispamCheck($db, $cfg, 'message', $u(1), 'Hello there, nice to meet you ' . json_encode($c), ['target' => 'u:9', 'new' => true, 'captcha' => $c]); $out[] = $r['ok'] ? 'ok' : $r['body']['error'];
  $db->exec("UPDATE antispam_state SET captcha = 1 WHERE subject = 'u:1' AND context = 'message'"); }
$db->exec("DELETE FROM antispam_state WHERE subject IN ('u:1', 'u:2')");
echo json_encode($out);"""
got = json.loads(php(hold))
check("the provider is asked before the account is locked, and only when an answer is due", got == [False, None, None, "ok", "captcha_failed", "captcha_required"], got)
kept = json.loads(php("""require_once 'includes/antispam.php';
$put = $db->prepare("INSERT INTO antispam_state (context, subject, updated_at) VALUES ('description', ?, UNIX_TIMESTAMP() - ?)");
foreach ([['old', 345600], ['mid', 216000], ['new', 10]] as $r) $put->execute($r);
$left = fn() => $db->query("SELECT GROUP_CONCAT(subject ORDER BY subject) FROM antispam_state WHERE subject IN ('old', 'mid', 'new')")->fetchColumn();
antispamPrune($db, ['antispam_description_reset' => '259200', 'antispam_new_factor' => '1'] + $cfg); $a = $left();
antispamPrune($db, ['antispam_description_reset' => '3600'] + $cfg); $b = $left();
$db->exec("DELETE FROM antispam_state WHERE subject IN ('old', 'mid', 'new')"); echo json_encode([$a, $b]);"""))
check("a pause of three days in Settings is remembered for three days", kept == ["mid,new", "new"], kept)

low, high = sorted((ids["ms_dan"], ids["ms_eve"]))
held = os.path.join(_lib.FILES, "held").replace("\\", "/")
first = threading.Thread(target=php, args=("""$db->beginTransaction(); $db->prepare('INSERT INTO message_threads (u_low, u_high) VALUES (?, ?)')->execute($data['pair']);
touch($data['held']); usleep(1500000); $db->commit();""", {"pair": [low, high], "held": held}))
first.start()
while not os.path.exists(held):
    time.sleep(0.02)
code, answer = send(who["ms_dan"], "ms_eve", "Hello, I am second and I waited")
first.join()
check("the second of two first messages takes the conversation the first has just made", code == 200 and value("SELECT COUNT(*) FROM user_messages m JOIN message_threads t ON t.id = m.thread_id WHERE t.u_low = ? AND t.u_high = ?", low, high) == 1, (code, answer))
change("DELETE FROM user_messages WHERE sender_id = ?", ids["ms_dan"])
change("DELETE FROM message_threads WHERE u_low = ? AND u_high = ?", low, high)
answers = []
both = [threading.Thread(target=lambda one=one, to=to: answers.append(send(who[one], to, "Hello, I am " + one + " and I write first")[0])) for one, to in (("ms_dan", "ms_eve"), ("ms_eve", "ms_dan"))]
[t.start() for t in both]
[t.join() for t in both]
check("… both are there, in one conversation", answers == [200, 200] and value("SELECT COUNT(*) FROM user_messages m JOIN message_threads t ON t.id = m.thread_id WHERE t.u_low = ? AND t.u_high = ?", low, high) == 2, answers)

for n in range(12):
    name = "ms_p%02d" % n
    ids[name] = _lib.account(name, RIGHTS, profile_listed=1)
    a, b = sorted((ids[name], ids["ms_bob"]))
    thread = change("INSERT INTO message_threads (u_low, u_high, last_message_at) VALUES (?, ?, NOW() - INTERVAL ? MINUTE)", a, b, n + 1)
    change("INSERT INTO user_messages (thread_id, sender_id, body) VALUES (?, ?, ?), (?, ?, 'and a second line')", thread, ids[name], "hello from " + name, thread, ids[name])
change("INSERT INTO user_friends (user_id, friend_id, status, accepted_at) VALUES (?, ?, 'accepted', NOW())", ids["ms_bob"], ids["ms_p03"])
page = _lib.window(bob, 375, 812)
if page is None:
    skip("the messages in a browser", "no Playwright here")
else:
    questions = []
    page.on("request", lambda r: questions.append(r.url.split("endpoint=")[1]) if "endpoint=user_messages" in r.url and "poll=1" not in r.url else None)
    until = lambda test: any(test() or page.wait_for_timeout(50) for _ in range(120))
    page.goto(BASE + "?action=account#votes")
    check("an address of a tab this page does not have opens the overview", page.is_visible("#acc-pane-overview") and page.locator("#acc-tabs .rt-tab.active").get_attribute("data-pane") == "overview")
    page.click('#acc-tabs .rt-tab[data-pane="messages"]')
    row = page.locator("#pm-th-ms_p09")
    row.wait_for()
    row.scroll_into_view_if_needed()
    stood = page.evaluate("window.scrollY")
    row.click()
    page.wait_for_selector(".pm-msg")
    head = page.locator(".pm-head-name").bounding_box()
    check("on a phone a conversation takes the place of the list, from its beginning", stood > 200 and not page.is_visible(".pm-left") and 0 <= head["y"] < 200 and page.evaluate("document.activeElement.classList.contains('pm-head')"), (stood, head))
    page.click(".pm-back")
    page.wait_for_timeout(500)
    check("… and the way back leads to the same place of the list, read and with the keyboard on the row", page.is_visible(".pm-left") and abs(page.evaluate("window.scrollY") - stood) < 5
          and page.evaluate("document.activeElement.id") == "pm-th-ms_p09" and row.locator(".pm-count").count() == 0, (page.evaluate("window.scrollY"), stood, page.evaluate("document.activeElement.id")))
    page.route("**/*endpoint=user_messages&with=*", lambda r: r.abort())
    row.click()
    page.wait_for_selector(".pm-retry")
    check("what could not be loaded can be asked for again, or left", page.is_visible(".pm-back") and "could not be loaded" in page.inner_text("#pm-thread"))
    page.unroute("**/*endpoint=user_messages&with=*")
    page.click(".pm-retry")
    page.wait_for_selector(".pm-msg")
    check("… and is there the next time", page.locator(".pm-msg").count() == 2)

    page.set_viewport_size({"width": 1300, "height": 900})
    page.goto("about:blank")
    page.goto(BASE + "?action=account#messages:ms_p05")
    page.wait_for_selector("#pm-th-ms_p05")
    until(lambda: page.locator(".pm-msg").count() == 2)
    check("opened by its address, a conversation is read in the list beside it too", page.locator("#pm-th-ms_p05.pm-row-open").count() == 1 and page.locator("#pm-th-ms_p05 .pm-count").count() == 0
          and page.locator("#pm-th-ms_p06 .pm-count").inner_text() == "2" and page.is_visible(".pm-left"))
    page.click('#acc-tabs .rt-tab[data-pane="people"]')
    page.wait_for_selector("#pe-row-ms_p03")
    questions.clear()
    page.locator("#pe-row-ms_p03 a", has_text="Message").click()
    until(lambda: page.locator(".pm-head-name", has_text="ms_p03").count() == 1 and page.locator(".pm-msg").count() == 2)
    page.wait_for_timeout(300)
    check("the Message button opens a conversation once", [q for q in questions if "with=" in q] == ["user_messages&with=ms_p03"], questions)
    until(lambda: page.locator("#pm-th-ms_p03.pm-row-open").count() == 1)
    check("… and its row says that it was read", page.locator("#pm-th-ms_p03 .pm-count").count() == 0)
    send(Browser(BASE).member("ms_p03"), "ms_bob", "a line that has come meanwhile")
    settings(pm_live_seconds=0)
    page.click('#acc-tabs .rt-tab[data-pane="people"]')
    page.click('#acc-tabs .rt-tab[data-pane="messages"]')
    until(lambda: page.locator(".pm-msg").count() == 3)
    check("coming back to the tab shows what has come, also where nothing refreshes by itself", page.locator(".pm-msg").count() == 3 and "meanwhile" in page.locator("#pm-th-ms_p03 .pm-preview").inner_text())
    settings(pm_live_seconds=5)

    page.click('#acc-tabs .rt-tab[data-pane="members"]')
    page.wait_for_selector("#dir-list .pe-row")
    count = page.inner_text("#dir-total")
    page.fill("#dir-search", "zzz")
    until(lambda: page.locator("#dir-list .pf-empty").count() == 1)
    check("a search of the members without a hit says so, and leaves no number and no pages of another search", "Nothing matches this search" in page.inner_text("#dir-list") and page.inner_text("#dir-total") == "" and count != ""
          and page.locator("#dir-pager button").count() == 0, (count, page.inner_text("#dir-list")))
    check("no script of these pages broke", page.errors == [], page.errors)
finish()
