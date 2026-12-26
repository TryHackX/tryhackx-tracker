"""The shoutbox keeps to what its readers and its owner said: a block is a block, a pinned line stays, code is shown as code, nobody's address is kept and one sound is heard once.  python tests/run.py shout_rules"""
import json
import re

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, skip, value

_lib.guard()
settings(users_enabled=1, shout_enabled=1, shout_placement="home", shout_nav=1, shout_order="bottom", shout_live_seconds=120, shout_flood_seconds=0, shout_widget_rows=25, shout_format="bbcode", shout_edit_minutes=10,
         shout_keep_days=30, shout_keep_rows=100, shout_emotes_enabled=1, shout_stickers_enabled=1, shout_emote_approval=0, desc_max_images=3, antispam_enabled=0, antispam_new_days=0, rate_limit_user_login=1000, comments_enabled=1,
         recaptcha_enabled=0, default_language="en", site_timezone="UTC", profiles_enabled=1, friends_enabled=1, directory_enabled=1, sounds_enabled=1, stats_live_seconds=60, home_layout="stats,announce,description,shoutbox")
BASE = _lib.site()
WRITE = ["shout.view", "shout.post", "shout.edit_own", "shout.delete_own", "friends.use", "sounds.use", "comment.view", "comment.post"]
ids = {n: _lib.account(n, WRITE + (["shout.moderate", "shout.edit_any"] if n == "sr_mod" else [])) for n in ("sr_ann", "sr_bob", "sr_cat", "sr_mod")}
ann, bob, cat, mod = (Browser(BASE).member(n) for n in ids)
owner = Browser(BASE).sign_in()
guest = Browser(BASE)
guest.page("?action=home")
say = lambda one, words, form="bbcode": one.post("shout_post", {"body": words, "format": form})
html = lambda one, words, form="bbcode": (say(one, words, form)[1].get("row") or {}).get("html")
listed = lambda one: one.call("shout_list")[1]["rows"]
counts = lambda one: {k: v for k, v in one.call("user_pulse")[1].items() if k.startswith("unread_shout")}
people = lambda one, op, name, **more: one.post("user_people", {"op": op, "user": name, **more})
change("DELETE FROM shout_mentions")
change("DELETE FROM shouts")
change("UPDATE users SET created_at = NOW() - INTERVAL 1 YEAR WHERE id IN (?, ?, ?, ?)", *ids.values())

people(bob, "block", "sr_ann")
say(ann, "@sr_bob are you there? and @sr_cat")
line = listed(bob)[-1]
check("somebody I blocked calls me by name: no number, no sound, and the line is folded", counts(bob) == {"unread_shout": 0, "unread_shout_friend": 0, "unread_shout_mention": 0} and line["blocked"] is True and line["mentions_me"] is False, (counts(bob), line))
check("… while the others are called and see the line as any other", counts(cat)["unread_shout_mention"] == 1 and listed(cat)[-1]["mentions_me"] is True and listed(cat)[-1]["blocked"] is False, counts(cat))
say(bob, "@sr_ann I do not talk to you")
check("… nor do I call the one I blocked", counts(ann)["unread_shout_mention"] == 0 and counts(ann)["unread_shout"] == 1, counts(ann))
people(bob, "unblock", "sr_ann")
check("the block taken off, the line is there again and counts", counts(bob)["unread_shout"] == 1 and listed(bob)[0]["blocked"] is False, counts(bob))

png = _lib.png(5)
emote = lambda code, sticker: php("require_once 'includes/shout.php'; echo json_encode(shoutEmoteStore($db, $cfg, $data['code'], $data['code'], base64_decode($data['png']), 0, $data['sticker'])['ok'] ?? null);",
                                  {"code": code, "sticker": sticker, "png": __import__("base64").b64encode(_lib.png(7 if sticker else 5)).decode()})
made = [emote("sr_wave", False), emote("sr_party", True)]
drawn = {"[code]:sr_wave:[/code]": html(ann, "[code]:sr_wave:[/code]"), "`:sr_wave:`": html(ann, "`:sr_wave:`", "markdown"), "[code]@sr_bob[/code]": html(ann, "[code]@sr_bob[/code]"), "[code]:sr_party:[/code]": html(ann, "[code]:sr_party:[/code]")}
check("an emote, a sticker and a name inside code are shown as they were typed", made == ["true", "true"] and all("<img" not in h and "shout-mention" not in h for h in drawn.values()), (made, drawn))
check("… outside of it they are drawn", 'class="shout-emote"' in html(ann, "hi :sr_wave:") and 'class="shout-sticker"' in html(ann, ":sr_party:") and 'class="shout-mention"' in html(ann, "hi @sr_bob"))
link = html(ann, "[see `x` @sr_bob](https://example.org) and @sr_bob", "markdown")
check("a name in the words of a link stays words, one after it is a link", link.count("shout-mention") == 1 and link.count("<a ") == 2, link)

nothing = ["[b][/b]", "[i]", "\u200b", "\u200d\u200d\u200d", "\u202e \u2066", "\u3164", "[b]\u200b[/b]\n\n[i] [/i]", "\ufe0f"]
said = {repr(w): say(ann, w)[1].get("error") for w in nothing if w != "[i]"}
own = say(ann, "one word")[1]["row"]["id"]
check("an empty tag or marks nobody sees are not a line", set(said.values()) == {"empty"} and ann.post("shout_edit", {"id": own, "body": "[b][/b]"})[1].get("error") == "empty", said)
some = [":sr_wave:", ":sr_party:", "\U0001f468\u200d\U0001f469\u200d\U0001f467", "\U0001f44d", "!", "سلام"]
check("… one emote, one emoji or one mark is", all(say(ann, w)[0] == 200 for w in some))
turned = say(ann, "safe \u202egnp.exe\u202c words\t\tof mine\n\n\n\nend")[1]["row"]["id"]
check("… and marks that turn the direction of writing are not kept", value("SELECT body FROM shouts WHERE id = ?", turned) == "safe gnp.exe words        of mine\n\nend", value("SELECT body FROM shouts WHERE id = ?", turned))

change("DELETE FROM shouts")
crowd = " ".join("@nobody%03d" % n for n in range(45))
say(ann, crowd)
say(ann, "@aaa" + "." * 28 + " @bbb" + "." * 28 + " @ccc" + "." * 28)
say(ann, "hello @sr_bob... and @sr_cat.")
last = listed(cat)[-1]["html"]
check("a line full of invented names leaves the names in the other lines alone", last.count("shout-mention") - last.count("shout-mention-me") == 2 and ">@sr_bob</a>..." in last and ">@sr_cat</a>." in last, last)

change("DELETE FROM shouts")
for days in (0, 5, 21):
    change("INSERT INTO shouts (user_id, body, body_format, created_at) VALUES (?, ?, 'plain', NOW() - INTERVAL ? DAY)", ids["sr_ann"], "%d days ago" % days, days)
told = {r["html"]: (r["day"], r["dow"], r["time"], r["at"][:10]) for r in listed(bob)}
check("a line of this week says its day and hour", all(told[k][0] in ("Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun") and re.fullmatch(r"\d\d:\d\d", told[k][2]) for k in ("0 days ago", "5 days ago")), told)
check("… an older one its date", told["21 days ago"][:2] == ("", 0) and told["21 days ago"][2] == told["21 days ago"][3], told)

change("DELETE FROM shouts")
old = [change("INSERT INTO shouts (user_id, body, body_format, created_at) VALUES (?, ?, 'plain', NOW() - INTERVAL 40 DAY)", ids["sr_ann"], w) for w in ("the rules", "small talk", "deleted, still pinned")]
mod.post("shout_pin", {"id": old[2], "pin": True})
mod.post("shout_delete", {"id": old[2]})
mod.post("shout_pin", {"id": old[0], "pin": True})
change("UPDATE shouts SET pinned_at = NOW() WHERE id = ?", old[2])
sweep = lambda: php("require_once 'includes/shout.php'; shoutPrune($db, $cfg);")
left = lambda: [r["id"] for r in rows("SELECT id FROM shouts ORDER BY id")]
sweep()
check("the pinned line outlives the days a line is kept", left() == [old[0]], (left(), old))
change("INSERT INTO shouts (user_id, body, body_format) SELECT ?, CONCAT('n', seq), 'plain' FROM seq_1_to_150", ids["sr_ann"])
sweep()
check("… and the number of them", len(left()) == 101 and left()[0] == old[0], (len(left()), left()[:2]))
answer = bob.call("shout_list&after=%d&from=%d&since=%d&pin=%d" % (left()[-1], old[0], 1, old[0]))[1]
check("… and is not taken for the oldest line there is", answer["first"] == left()[1], answer["first"])
mod.post("shout_pin", {"id": old[0], "pin": False})
sweep()
check("taken down, it goes with the others", old[0] not in left())

change("DELETE FROM shouts")
change("INSERT INTO shouts (user_id, body, body_format, created_at) SELECT ?, CONCAT('n', seq), 'plain', NOW() - INTERVAL 9 DAY FROM seq_1_to_2500", ids["sr_ann"])
stop = left()[2200]
change("CREATE TRIGGER sr_stop BEFORE DELETE ON shouts FOR EACH ROW IF OLD.id = %d THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stopped here'; END IF" % stop)
purge = lambda days: owner.post("admin/shout_purge", {"password": _lib.ADMIN_PASS, "older_than_days": days})
code, answer = purge(5)
entry = json.loads(rows("SELECT detail FROM audit_log WHERE action = 'shout.purge' ORDER BY id DESC LIMIT 1")[0]["detail"])
check("a purge the database stopped says so, with the number that is gone", code == 500 and answer["deleted"] == 2500 - len(left()) == 2000 and "2000" in answer["error"] and entry["deleted"] == 2000 and entry.get("stopped") is True, (code, answer, len(left()), entry))
change("DROP TRIGGER sr_stop")
check("a number of days that is none is refused, and nothing goes", purge("30 dni")[0] == 400 and len(left()) == 500)
check("… and a number is one", purge(5) == (200, {"success": True, "deleted": 500, "message": "Lines cleared: 500."}))

names = lambda one, q, place="": one.call("shout_mentions&q=" + q + place)[1].get("names")
settings(shout_keep_rows=2000)
check("nobody is offered who did not agree to be found and wrote nothing", names(bob, "sr_") == [] and names(bob, "sr_", "&for=comment") == [], names(bob, "sr_"))
say(ann, "here I am")
change("INSERT INTO user_friends (user_id, friend_id, status, accepted_at) VALUES (?, ?, 'accepted', NOW())", ids["sr_cat"], ids["sr_bob"])
change("UPDATE users SET profile_listed = 1 WHERE id = ?", ids["sr_mod"])
check("who wrote in the room, a friend and who agreed are", names(bob, "sr_") == ["sr_ann", "sr_cat", "sr_mod"] and names(ann, "sr_") == ["sr_ann", "sr_mod"] and names(bob, "sr_", "&for=comment") == ["sr_cat", "sr_mod"],
      (names(bob, "sr_"), names(ann, "sr_"), names(bob, "sr_", "&for=comment")))
people(bob, "block", "sr_ann")
people(mod, "block", "sr_bob", hide_profile=1)
check("… but nobody I blocked, nor who hides from me", names(bob, "sr_") == ["sr_cat"], names(bob, "sr_"))
people(mod, "unblock", "sr_bob")
check("a name is found by how it begins, and by two letters at least", names(bob, "r_cat") == [] and names(bob, "s") == [] and names(bob, "SR_C") == ["sr_cat"], (names(bob, "r_cat"), names(bob, "s")))
check("a guest is asked to sign in", [guest.call("shout_mentions&q=sr" + x)[0] for x in ("", "&for=comment")] == [401, 401])

check("no address is kept with a line: there is no place for one", value("SELECT COUNT(*) FROM shouts") > 0
      and value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shouts' AND COLUMN_NAME LIKE '%ip%'") == 0)

wav = b"RIFF" + (36 + 8000).to_bytes(4, "little") + b"WAVEfmt " + b"\x10\0\0\0\x01\0\x01\0\x40\x1f\0\0\x80\x3e\0\0\x02\0\x10\0data" + (8000).to_bytes(4, "little") + bytes(8000)
sound = change("INSERT INTO sounds (name, mime, bytes, duration_ms, sha1, data) VALUES ('Bell', 'audio/wav', ?, 500, SHA1('bell'), UNHEX(?))", len(wav), wav.hex())
settings(sounds_enabled=0)
check("with the sounds off the owner still hears an uploaded one, a visitor gets nothing", owner.call("sound&id=%d" % sound)[0] == 200 and guest.call("sound&id=%d" % sound)[0] == 404)
settings(sounds_enabled=1)

bells = json.loads(php("require_once 'includes/sounds.php'; echo json_encode(array_keys(soundLibrary($db)));"))
check("a member switches the sounds on", bob.post("user_sound_prefs", {"prefs": {"on": 1, "vol": 50, "pre": 0, "pre_kind": "silence", "ev": {k: bells[0] for k in ("notification", "message", "message_friend", "shout", "shout_friend", "mention")}}})[0] == 200)
change("DELETE FROM shouts")
people(bob, "block", "sr_ann")
for words in ("hidden from the start", "[b]and[/b] another"):
    say(ann, words)
say(cat, "a line of somebody else")
page = _lib.window(bob, 390, 800)
if page is None:
    skip("the room and its sounds in a browser", "no Playwright here")
    finish()
until = lambda test: any(test() or page.wait_for_timeout(50) for _ in range(160))
page.goto(BASE + "?action=info")
page.click("#nav-menu-btn")
page.click(".main-nav a:has-text('Shoutbox')")
page.wait_for_function("window.Shout")
box = page.locator("#shoutbox").bounding_box()
check("the link in the menu leads to the room itself, where it is only a block of the front page", page.url.endswith("#shoutbox") and -5 <= box["y"] < 400 and page.evaluate("window.scrollY") > 100, (page.url, box))
first = page.locator("#shout-list .shout-row").first
folded = lambda row: (row.locator(".shout-fold").inner_text(), row.locator(".shout-body").is_visible())
check("a line of somebody I blocked is folded", folded(first) == ("Hidden: you blocked this member. Show", False), folded(first))
first.locator(".shout-show").click()
opened = first.locator(".shout-body").is_visible() and first.locator(".shout-body").inner_text() == "hidden from the start" and first.locator(".shout-show").inner_text() == "Hide"
first.locator(".shout-show").click()
check("… opens when asked to, and closes again", opened and folded(first)[1] is False)
say(ann, "[b]and[/b] another")
page.evaluate("Shout.tick()")
until(lambda: page.locator("#shout-list .shout-row").count() == 4)
page.reload()
page.wait_for_function("window.Shout")
twins = lambda who: who.evaluate("""async () => {
    const rows = [...document.querySelectorAll('#shout-list .shout-row')], j = await (await fetch(APP_API + 'shout_list')).json();
    const shape = (e) => [e.tagName, e.id, e.className, e.hidden, e.title, e.getAttribute('aria-expanded'), e.getAttribute('aria-pressed')].join('|') + '(' + [...e.children].filter((x) => !x.matches('img')).map(shape).join(' ') + ')' + (e.children.length ? '' : e.textContent.trim());
    return j.rows.map((r, i) => [shape(rows[i]), shape(Shout.render(r))]);
}""")
both = twins(page)
check("… drawn the same by the server and by the script", both[1][0] == both[1][1] and "shout-fold" in both[1][0], both[1])
check("a line of somebody blocked makes no sound", page.evaluate("Sounds.shoutKind([{blocked: true, mentions_me: true}])") is None and page.evaluate("Sounds.shoutKind([{blocked: false, mentions_me: true}])") == "mention")

change("DELETE FROM shouts")
settings(shout_system_lines=1)
own = [say(bob, words)[1]["row"]["id"] for words in ("mine", "mine, corrected", "mine, corrected by a moderator", "pinned @sr_cat [url=https://example.org]there[/url]")]
bob.post("shout_edit", {"id": own[1], "body": "mine, corrected once"})
mod.post("shout_edit", {"id": own[2], "body": "not what I wrote"})
mod.post("shout_pin", {"id": own[3], "pin": True})
say(cat, "hello @sr_bob")
php("require_once 'includes/shout.php'; shoutSystemPost($db, $cfg, 'The site says something');")
watch = _lib.window(mod, 1300, 900)
for who, seen in ((bob, page), (mod, watch)):
    seen.goto(BASE + "?action=home")
    seen.wait_for_function("window.Shout")
    pairs = twins(seen)
    marks = " ".join(server for server, _ in pairs)
    check("a line of every kind is drawn the same by the server and by the script, for %s" % ("a member" if who is bob else "a moderator"),
          len(pairs) == 6 and all(a == b for a, b in pairs) and all(m in marks for m in ("shout-edited-mod", "shout-row-system", "shout-mention", "shout-edit")) and ("shout-pin-on" in marks) == (who is mod),
          next((p for p in pairs if p[0] != p[1]), (len(pairs), [m for m in ("shout-edited-mod", "shout-row-system", "shout-mention", "shout-edit", "shout-pin-on") if m in marks])))
watch.close()

settings(shout_flood_seconds=30)
page.goto(BASE + "?action=home")
page.wait_for_function("window.Shout")
for words in ("the first of the day", "and the second"):
    page.fill("#shout-body", words)
    page.press("#shout-body", "Enter")
    until(lambda: page.input_value("#shout-body") == "" or page.get_attribute("#shout-send", "data-as-wait"))
left = page.get_attribute("#shout-send", "data-as-wait") or ""
check("whoever writes too quickly sees on the button how long to wait, and keeps the words", re.fullmatch(r"(0?0:)?(30|2\d)( ?s)?", left) and page.input_value("#shout-body") == "and the second", (left, page.input_value("#shout-body")))
settings(shout_flood_seconds=0)

page.goto(BASE + "?action=info")
second = page.context.new_page()
second.goto(BASE + "?action=info")
for one in (page, second):
    one.wait_for_function("window.Sounds && Sounds.last.unread !== undefined")
key = "thx_pulse:%d" % ids["sr_bob"]
ask = lambda one: one.evaluate("async key => { localStorage.removeItem(key); await PulseTick(); await new Promise(r => setTimeout(r, 400)); return Sounds.log.length; }", key)
heard = lambda one: one.evaluate("Sounds.log.length")
say(cat, "something new")
loud = ask(second)
until(lambda: page.evaluate("Sounds.last.unread_shout_other") == second.evaluate("Sounds.last.unread_shout_other"))
silent = heard(page)
second.close()
again = ask(page)
check("the tab that asked plays, the other one stays silent, also after the first is closed", (loud, silent, again) == (1, 0, 0), (loud, silent, again))
say(cat, "and something newer")
check("… and plays what comes next", ask(page) == 1)

quiet = page.context.new_page()
quiet.add_init_script("""
window.slept = [];
window.AudioContext = class {
    constructor() { this.state = 'running'; this.born = performance.now(); this.destination = {}; }
    get currentTime() { return (performance.now() - this.born) / 1000; }
    async resume() { this.state = 'running'; }
    async suspend() { this.state = 'suspended'; slept.push(performance.now()); }
    async decodeAudioData() { return {duration: window.long}; }
    createGain() { return {gain: {}, connect: (x) => x}; }
    createBufferSource() { return {connect: (x) => x, start() {}}; }
};""")
quiet.goto(BASE + "?action=info")
quiet.wait_for_function("window.Sounds")
slept = quiet.evaluate("""async () => {
    const wait = (ms) => new Promise((r) => setTimeout(r, ms)), at = performance.now();
    slept.length = 0;
    window.long = 1.2; await Sounds.play('a', {url: APP_BASE + 'assets/js/sounds.js?1', pre: 0});
    await wait(200);
    window.long = 0.1; await Sounds.play('b', {url: APP_BASE + 'assets/js/sounds.js?2', pre: 0});
    while (!slept.length) await wait(20);
    return slept[0] - at;
}""")
check("the device goes to sleep after the longer of two sounds, not after the last one", 2600 <= slept < 6000, slept)
check("no script broke", page.errors == [], page.errors)
finish()
