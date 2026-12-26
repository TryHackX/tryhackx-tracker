import json
import _lib
from _lib import Browser, account, change, check, finish, php, settings, value

_lib.guard()
KEYS = ["header", "stats", "shoutbox", "announce", "about", "features", "donations", "contact"]
settings(users_enabled=1, index_enabled=1, tracker_stats_enabled=1, shout_enabled=1, shout_guests_view=1, lists_enabled=1, friends_enabled=1, profiles_enabled=1, wl_allow_description=1,
         default_language="en", languages_enabled="en,pl", contact_visible=1, donations_enabled=0, announce_url="udp://tracker.example:6969/announce")
base = _lib.site()
me = account("q_me")
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket) VALUES (?, 'Film 2024 1080p', 'admin', '', '')", "ab" * 20)
for n in range(40):
    change("INSERT INTO tags (slug, name, status, origin, created_at) VALUES (?, ?, 'approved', 'member', NOW())", "tag-%d" % n, "Tag %d" % n)
    change("INSERT INTO tag_favourites (user_id, tag, created_at) VALUES (?, ?, NOW())", me, "x:tag-%d" % n)


def text(page, lang, body, enabled=1):
    change("REPLACE INTO page_content (page, lang, format, body, enabled, updated_at) VALUES (?, ?, 'markdown', ?, ?, NOW())", page, lang, body, enabled)


def layout(hidden=(), custom=()):
    settings(home_layout=json.dumps({"order": KEYS + [c["key"] for c in custom], "hidden": list(hidden), "custom": list(custom)}))


guest = Browser(base)
polish = Browser(base)
member = Browser(base).member("q_me")
guest.page("")
polish.page("?lang=pl")
asked = _lib.count_questions()


def of(questions, words):
    return [q for q in questions if words in q]


seen = {}
got = asked(lambda: seen.update(a=guest.page("")[1]))
check("the front page asks once for the texts of its sections", len(of(got, "page_content")) == 1 and len(got) <= 6, len(got))
check("… and shows them all", all(w in seen["a"] for w in ("udp://tracker.example:6969/announce", 'class="feature-list"', "contact-report-cta", "shout")), "")
shown = asked(lambda: member.page(""))
layout(hidden=["shoutbox", "about", "contact"])
got = asked(lambda: seen.update(b=member.page("")[1]))
check("a hidden section asks nothing and is not in the page", of(shown, "s.body") and not of(got, "s.body") and "contact-report-cta" not in seen["b"] and 'class="feature-list"' in seen["b"], (len(shown), of(shown, "s.body"), of(got, "s.body")))

text("home:features", "en", "Mine: {{block:contact}} and {{site_name}}")
got = asked(lambda: seen.update(c=guest.page("")[1]))
check("an own text may paste a hidden section", "contact-report-cta" in seen["c"] and "Mine:" in seen["c"] and 'class="feature-list"' not in seen["c"], "")
check("… and only the ones that have a text are read", len(of(got, "page_content")) == 2, of(got, "page_content"))

rows = {}
for name, stored, want_en, want_pl in (
        ("all languages", {"en": "In English", "pl": "Po polsku", "de": "Auf Deutsch"}, "In English", "Po polsku"),
        ("Polish missing", {"en": "In English", "de": "Auf Deutsch"}, "In English", "In English"),
        ("only German", {"de": "Auf Deutsch"}, "Auf Deutsch", "Auf Deutsch"),
        ("an empty Polish one", {"en": "In English", "pl": " \n\t "}, "In English", "In English"),
        ("a Polish draft", {"en": "In English", "pl": ("Po polsku", 0)}, "In English", "In English"),
        ("nothing", {}, 'class="feature-list"', 'class="feature-list"')):
    change("DELETE FROM page_content")
    for lang, body in stored.items():
        text("home:features", lang, *(body if isinstance(body, tuple) else (body,)))
    rows[name] = (want_en in guest.page("")[1], want_pl in polish.page("")[1])
check("the text in the visitor's language, or the nearest there is", all(a and b for a, b in rows.values()), rows)
out = php("""
foreach (['richtext', 'content', 'pagecontent'] as $f) require_once "includes/$f.php";
langInit($cfg, 'en');
$has = fn() => (string)(pageContentActive($db, 'info', $cfg, 'en')['body'] ?? '');
$seen = [$has()];
pageContentSave($db, $cfg, 'info', 'en', 'markdown', 'New words', true, 'me');
$seen[] = $has();
pageContentReset($db, 'info', 'en');
$seen[] = $has();
echo json_encode($seen);""")
check("a text saved or removed counts at once", json.loads(out) == ["", "New words", ""], out)

got = asked(lambda: seen.update(s=member.page("?action=search")[1]))
check("the search page asks once for all the favourite tags", len(of(got, "WHERE t.slug IN (")) == 1 and seen["s"].count("x:tag-") >= 40, (seen["s"].count("x:tag-"), of(got, "tags t")))
got = asked(lambda: seen.update(t=member.page("?action=tags")[1]))
check("… the page of tags too", len(of(got, "WHERE t.slug IN (")) == 1 and "Tag 39" in seen["t"], of(got, "tags t"))
check("no page asks how the tables are built", not [q for q in got if "SHOW " in q or "information_schema" in q], got)
got = asked(lambda: seen.update(i=member.call("index_info&hash=" + "ab" * 20)[1]))
check("… and neither does the Info window", seen["i"].get("success") and not [q for q in got if "SHOW " in q or "information_schema" in q], [q for q in got if "SHOW " in q or "information_schema" in q])

other = account("q_other")
for name, address, most in (("the account", "?action=account", 30), ("a profile", "?action=u&name=q_other", 30), ("the search", "?action=search", 16), ("the front page", "", 14)):
    got = asked(lambda: seen.update({name: member.page(address)[1]}))
    again = {q: got.count(q) for q in got if ("user_group" in q or "FROM users " in q) and got.count(q) > 2}
    print("     %s: %d" % (name, len(got)))
    check("%s takes at most %d questions, and none about rights more than twice" % (name, most), len(got) <= most and not again and "q_me" in seen[name], (len(got), again))
out = php("""
require_once 'includes/favourites.php';
$cfg['users_require_email_verify'] = '1';
$id = %d;
$group = (int)$db->query("SELECT id FROM user_groups WHERE slug = 'verified'")->fetchColumn();
$was = (string)$db->query("SELECT permissions FROM user_groups WHERE id = $group")->fetchColumn();
$ask = fn() => [userIsEmailTrusted($db, $id), !empty(userEffectivePermissions($db, $id, $cfg)['tags.add']), userIdHasGrantedPermission($db, $cfg, $id, 'tags.add'), in_array($group, userGroupIdsWithPermission($db, 'tags.add'), true)];
$db->exec("UPDATE users SET email = 'q@example.org', email_verified = 0 WHERE id = $id");
userSyncVerifiedGroup($db, $id, $cfg);
$seen = [$ask()];
$db->exec("UPDATE users SET email_verified = 1 WHERE id = $id");
userSyncVerifiedGroup($db, $id, $cfg);
$seen[] = $ask();
$db->exec("UPDATE user_groups SET permissions = '{}'");
userPermissionsForget();
$seen[] = $ask();
$db->exec("UPDATE user_groups SET permissions = " . $db->quote($was) . " WHERE id = $group");
userPermissionsForget($id);
$seen[] = $ask();
echo json_encode($seen);""" % other)
check("an address confirmed and a group changed in the middle of a request count at once",
      json.loads(out) == [[False, False, False, True], [True, True, True, True], [True, False, False, False], [True, True, True, True]], out)

now = value("SELECT value FROM settings WHERE `key` = 'schema_version'")
out = php("""
$db->exec("UPDATE settings SET value = '107' WHERE `key` = 'schema_version'");
$cfg = getSettings($db, true);
foreach (['richtext', 'content', 'images', 'facts', 'tags', 'thumbs'] as $f) require_once "includes/$f.php";
$h = str_repeat('ab', 20);
echo json_encode([schemaReady($db), tagsRow($db, 'x:tag-1'), tagsCatalog($db), tagsFavList($db, %d), thumbsFor($db, $cfg, [$h], true), factsChipsFor($db, [$h])]);
$db->exec("UPDATE settings SET value = '%s' WHERE `key` = 'schema_version'");""" % (me, now))
check("on the structure of an older site the new parts say nothing", json.loads(out) == [False, None, [], [], [], []], out)
parts = json.loads(php("echo json_encode(array_values(array_intersect(array_map('basename', get_included_files()), ['probe.php', 'run.php', 'tables.php', 'alters.php', 'steps.php'])));"))
check("a site that is up to date does not read what only an upgrade needs", sorted(parts) == ["probe.php", "run.php"], parts)
finish()
