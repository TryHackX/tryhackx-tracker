"""Merging and deleting tags, who may decide about them, their addresses and what they show.  python tests/run.py tags_rules"""
import json

import _lib
from _lib import Browser, account, change, check, finish, php, rows, settings, site, value

_lib.guard()
settings(tags_enabled=1, tags_review="open", tags_add_review="open", tags_create_per_day=100, tags_name_max=32, tags_forum=1, tags_forum_review="queue", tags_prune_unused=0,
         users_enabled=1, user_require_email_verify=0, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, facts_chips_info=1)
FILES = "foreach (['richtext', 'content', 'audit', 'lang', 'facts', 'tags'] as $f) require_once 'includes/' . $f . '.php'; langInit([], 'en');"
run = lambda code, data=None: json.loads(php(FILES + "echo json_encode((function () use ($db, $cfg, $data) { " + code + " })());", data))
H = ["%040x" % (0x7a65000 + n) for n in range(6)]
for h in H:
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket) VALUES (?, 'A film', 'admin', '', '')", h)


def tag(name, slug, **more):
    columns = {"status": "approved", "origin": "member", "created_at": "2026-01-01 00:00:00", **more, "name": name, "slug": slug}
    return change("INSERT INTO tags (%s) VALUES (%s)" % (", ".join("`%s`" % c for c in columns), ", ".join("?" * len(columns))), *columns.values())


on = lambda slug: {r["info_hash"] for r in rows("SELECT info_hash FROM hash_tags WHERE tag = ?", "x:" + slug)}
BASE = site()
owner = Browser(BASE).sign_in()
act = lambda who, op, **more: who.post("admin/tag_action", {"op": op, **more})

partner = change("INSERT INTO api_clients (label, key_id, secret_hash, tags_import) VALUES ('Forum', ?, ?, 1)", "k" * 16, "0" * 64)
comedies, comedy = tag("Komedie", "zz-komedie", origin="forum"), tag("Komedia", "zz-komedia")
fan = account("fan", rights=["tags.add", "tags.create", "tags.favourite", "index.view", "index.search", "index.browse", "whitelist.view"])
change("INSERT INTO tag_forum_map (client_id, forum_slug, name, target, state, seen_at) VALUES (?, 'komedie', 'Komedie', 'x:zz-komedie', 'approved', NOW())", partner)
for h in H[:3]:
    change("INSERT INTO hash_forum_tags (info_hash, client_id, forum_slug) VALUES (?, ?, 'komedie')", h, partner)
run("tagsForumReconcile($db, $cfg); return 1;")
change("INSERT INTO hash_tags (info_hash, tag, origin, added_by, created_at, pending) VALUES (?, 'x:zz-komedie', 1, ?, NOW(), 1)", H[3], fan)
change("INSERT INTO hash_tags (info_hash, tag, origin, added_by, created_at, pending) VALUES (?, 'x:zz-komedia', 1, ?, NOW(), 1)", H[0], fan)
change("INSERT INTO hash_tag_blocks (info_hash, tag, created_at) VALUES (?, 'x:zz-komedie', NOW())", H[4])
change("INSERT INTO tag_favourites (user_id, tag, created_at) VALUES (?, 'x:zz-komedie', NOW())", fan)
check("the forum's tag is on three torrents and a member's waits on the fourth", on("zz-komedie") == set(H[:4]))
gone = tag("Rejected", "zz-rejected", status="rejected")
hidden = tag("Hidden", "zz-hidden", hidden=1)
answers = [act(owner, "merge", ids=[comedies], into=into) for into in (gone, hidden, comedies, 999999)]
check("a tag is merged only into one that is approved and seen", [a[0] for a in answers] == [400] * 4 and all(a[1]["error"] == "target" for a in answers) and on("zz-komedie") == set(H[:4]), answers)
status, answer = act(owner, "merge", ids=[comedies], into=comedy)
check("merging moves the torrents", status == 200 and on("zz-komedia") == set(H[:4]) and on("zz-komedie") == set() and value("SELECT COUNT(*) FROM tags WHERE id = ?", comedies) == 0, answer)
kept = {r["info_hash"]: (r["origin"], r["pending"]) for r in rows("SELECT info_hash, origin, pending FROM hash_tags WHERE tag = 'x:zz-komedia'")}
check("… what waited still waits, and what the forum gave is the forum's", kept == {H[0]: (5, 0), H[1]: (4, 0), H[2]: (4, 0), H[3]: (1, 1)}, kept)
for _ in range(3):
    run("tagsForumReconcile($db, $cfg); return 1;")
check("… and three rounds of the janitor later the tag is still there", on("zz-komedia") == set(H[:4]), on("zz-komedia"))
check("… the forum's tag, the favourites and the blocks go along", value("SELECT target FROM tag_forum_map WHERE forum_slug = 'komedie'") == "x:zz-komedia"
      and [r["tag"] for r in rows("SELECT tag FROM tag_favourites WHERE user_id = ?", fan)] == ["x:zz-komedia"] and [r["tag"] for r in rows("SELECT tag FROM hash_tag_blocks WHERE info_hash = ?", H[4])] == ["x:zz-komedia"])
moved = {r["info_hash"] for r in rows("SELECT info_hash FROM hash_tag_log WHERE action = 'merge' AND tag = 'x:zz-komedie'")}
recent = owner.call("admin/tag_changes")[1]["recent"]
check("… and what was moved is written down, without flooding the panel's list", moved == set(H[:4]) and not [r for r in recent if r["action"] == "merge"])
act(owner, "delete", ids=[comedy])
run("tagsForumReconcile($db, $cfg); return 1;")
check("a deleted tag leaves nothing behind, and its forum tag is ignored", on("zz-komedia") == set() and value("SELECT state FROM tag_forum_map WHERE forum_slug = 'komedie'") == "ignored"
      and value("SELECT COUNT(*) FROM tag_favourites WHERE user_id = ?", fan) == 0)

for n, slug in enumerate(("a-one", "b-two", "c-three", "d-four")):
    change("INSERT INTO tag_forum_map (client_id, forum_slug, name, target, state, seen_at) VALUES (?, ?, ?, ?, 'proposed', NOW())", partner, slug, "Zz " + slug, "x:zz-" + slug)
    change("INSERT INTO hash_forum_tags (info_hash, client_id, forum_slug) VALUES (?, ?, ?)", H[n], partner, slug)
tag("Zz b-two", "zz-b-two", status="rejected")
status, answer = act(owner, "forum_all", client=partner)
check("a rejected one does not stop the rest, and the answer names it", status == 200 and answer["n"] == 3 and answer["skipped"] == ["Zz b-two"], answer)
check("… the approved are on their torrents at once", [on("zz-" + s) for s in ("a-one", "b-two", "c-three", "d-four")] == [{H[0]}, set(), {H[2]}, {H[3]}])
status, answer = act(owner, "forum_approve", client=partner, slug="b-two")
check("… and asked about that one alone, the answer says which it is", status == 400 and "Zz b-two" in answer["message"], answer)

account("helper", rights=["panel.access", "panel.tags.view"])
helper = Browser(BASE).member("helper")
helper.page("?action=admin-tags")
netflix, fresh = tag("Zz Netflix", "zz-netflix"), tag("Zz Fresh", "zz-fresh", status="pending")
old = tag("Zz Old", "zz-old", status="rejected")
change("INSERT INTO hash_tags (info_hash, tag, origin, created_at) VALUES (?, 'x:zz-netflix', 2, NOW())", H[1])
refused = [act(helper, op, ids=[one])[0] for op, one in (("reject", netflix), ("approve", old), ("delete", netflix), ("merge", netflix))]
check("somebody who may only look cannot take an approved tag off every torrent", refused == [403] * 4 and on("zz-netflix") == {H[1]}, refused)
status, _ = act(helper, "reject", ids=[fresh, netflix])
check("… decides about the ones that wait, and only about them", status == 200 and value("SELECT status FROM tags WHERE id = ?", fresh) == "rejected" and value("SELECT status FROM tags WHERE id = ?", netflix) == "approved")
status, _ = act(helper, "change_remove", items=[{"hash": H[1], "tag": "x:zz-netflix"}])
check("… nor takes an approved one off a torrent", status == 403 and on("zz-netflix") == {H[1]} and helper.call("admin/tag_changes")[1]["remove"] is False)
change("INSERT INTO hash_tags (info_hash, tag, origin, added_by, created_at, pending) VALUES (?, 'x:zz-netflix', 1, ?, NOW(), 1)", H[2], fan)
act(helper, "change_approve", items=[{"hash": H[2], "tag": "x:zz-netflix"}])
who = [r["who"] for r in owner.call("admin/tag_changes")[1]["recent"] if r["hash"] == H[2] and r["action"] == "approve"]
check("the history says who decided", who == ["helper"], who)

kind = change("INSERT INTO tag_categories (slug, name, color, sort, created_at) VALUES ('zz-kind', 'Zz kind', '#123456', 5, NOW())")
change("UPDATE tags SET category_id = ?, uses = 1, description = 'What it means' WHERE id = ?", kind, netflix)
listed = owner.call("admin/tags&cat=%d&per_page=200" % kind)[1]
none = owner.call("admin/tags&cat=none&per_page=200")[1]
check("the list of a category has its tags and no others", [r["id"] for r in listed["rows"]] == [netflix] and netflix not in [r["id"] for r in none["rows"]] and none["total"] > 0, listed["total"])

made = run("""$out = []; foreach (['Zz C++', 'Zz C#', 'Zz Pokémon', 'Zz Café', 'Zz Für Kinder', 'Аниме Zz', 'zz pokemon', 'ZZ C++'] as $n) { $r = tagsCreate($db, $cfg, $n, null, true); $out[$n] = $r['id'] ?? $r['error']; } return $out;""")
check("C++, C# and Pokémon are three tags with their own addresses", [made[n] for n in ("Zz C++", "Zz C#", "Zz Pokémon", "Zz Café", "Zz Für Kinder")] == ["x:zz-c-plus-plus", "x:zz-c-sharp", "x:zz-pokemon", "x:zz-cafe", "x:zz-fur-kinder"], made)
check("… another alphabet is written in plain letters, and the same name finds the same tag", made["Аниме Zz"] == "x:anime-zz" and made["zz pokemon"] == "x:zz-pokemon" and made["ZZ C++"] == "x:zz-c-plus-plus", made)
disney = value("SELECT id FROM tags WHERE slug = 'disney'") or tag("Disney+", "disney")
asked = run("return [tagsCreate($db, $cfg, 'Disney', null, true), tagsCreate($db, $cfg, 'Disney+', null, true), tagsCreate($db, $cfg, 'disney plus', null, true)];")
check("the address given before stays: Disney+ is found, and Disney is asked about", asked[0].get("error") == "similar" and asked[0]["similar"]["l"] == "Disney+" and asked[1]["id"] == asked[2]["id"] == "x:disney", asked)
member = Browser(BASE).member("fan")
member.page("?action=home")
status, answer = member.post("tag_add", {"hash": H[5], "name": "Disney"})
check("a member is asked whether they mean it", status == 409 and answer["message"] == "Do you mean “Disney+”?" and answer["similar"]["id"] == "x:disney" and on("disney") == set(), answer)
status, answer = member.post("tag_add", {"hash": H[5], "name": "Disney", "new": True})
check("… and their own tag is made when they do not", status == 200 and answer["tag"] == "x:disney-2" and value("SELECT name FROM tags WHERE slug = 'disney-2'") == "Disney", answer)
status, answer = member.post("tag_add", {"hash": H[5], "name": "x" * 33})
check("a name that is too long is refused with the limit that is set", status == 400 and "32" in answer["message"], answer)

change("INSERT INTO hash_tags (info_hash, tag, origin, created_at) VALUES (?, 'x:zz-netflix', 4, NOW())", H[4])
member.post("tag_add", {"hash": H[4], "tag": "x:zz-netflix"})
info = member.call("index_info&hash=" + H[4])[1]
chips = {c["id"]: c for c in (info.get("facts") or {}).get("tags", [])}
check("adding a tag the forum has put there does not make it one's own", "m" not in chips.get("x:zz-netflix", {"m": 1}), info)
status, answer = member.post("tag_remove", {"hash": H[4], "tag": "x:zz-netflix"})
check("… taking it back leaves the forum's, and says why", status == 200 and "forum" in answer["message"] and value("SELECT origin FROM hash_tags WHERE info_hash = ? AND tag = 'x:zz-netflix'", H[4]) == 4, answer)
member.post("tag_remove", {"hash": H[5], "tag": "x:disney-2"})
check("… and one's own goes", on("disney-2") == set())
check("the description and the colour of the category are on the tag", [chips.get("x:zz-netflix", {}).get(k) for k in "dc"] == ["What it means", "#123456"], chips)

said = run("""for ($n = 0; $n < 60; $n++) $db->prepare("INSERT IGNORE INTO tag_categories (slug, name, sort, created_at) VALUES (?, ?, 1, NOW())")->execute(["zz-$n", "Zz cat $n"]);
    for ($n = 0; $n < 20; $n++) $db->prepare("INSERT IGNORE INTO tag_cat_groups (slug, name, sort, created_at) VALUES (?, ?, 1, NOW())")->execute(["zz-$n", "Zz group $n"]);
    return array_map(fn($r) => [$r['error'], tagsMessage($r)], [tagsCatAction($db, 'cat_add', ['name' => 'One more'], null), tagsGroupAction($db, 'grp_add', ['name' => 'One more']), tagsGroupAction($db, 'grp_add', ['name' => 'zz GROUP 3']),
        tagsCatAction($db, 'cat_assign', ['ids' => [1], 'category' => 99999], null), tagsCatAction($db, 'cat_save', ['id' => 99999], null), tagsCatAction($db, 'sugg_accept', ['id' => 99999], null), tagsGroupAction($db, 'cat_group', ['id' => 1, 'group' => 99999])]);""")
check("each refusal has its own sentence, with the number", [r[0] for r in said] == ["cat_limit", "grp_limit", "grp_exists", "cat_gone", "cat_gone", "sugg_gone", "cat_gone"] and "60" in said[0][1] and "20" in said[1][1] and "torrent" not in " ".join(r[1] for r in said), said)
finish()
