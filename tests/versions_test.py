"""The other torrents of a title in the Info window: found by the title and the year in the names, only those the reader may see, and one click away."""
import json

import _lib
from _lib import account, change, check, php, settings, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, tracker_mode="blacklist", facts_source="desc_name", index_block_on=1, index_block_words="unshowable",
         comments_enabled=1, info_versions=1, info_versions_max=10)
BASE = _lib.site()
H = ["c9" * 19 + "%02x" % n for n in range(40)]
FILMS = [(0, "Example.Film.1999.1080p.BluRay.x264-AA", 0, 8), (1, "The Example Film (1999) 2160p WEB-DL x265", 23, 40), (2, "Example Film 1999 PL DVDRip XviD", 4, 1), (3, "Example.Film.1999.720p.unshowable.BluRay", 90, 1),
         (4, "Example.Film.2015.1080p.BluRay.x264", 70, 8), (5, "Example.Film.1080p.WEB-DL", 6, 8), (6, "Other.Film.1999.1080p.BluRay", 60, 8), (7, "Example.Show.S01E02.1080p.WEB-DL", 2, 3),
         (8, "Example Show 1x02 720p HDTV", 5, 1), (9, "Example.Show.S01E03.1080p.WEB-DL", 50, 3), (10, "Lonely.Film.2001.1080p.WEB-DL", 1, 1)]
for n, name, seeders, gib in FILMS:
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seeders, last_leechers, total_size) VALUES (?, ?, 'done', NOW(), ?, 1, ?)", H[n], name, seeders, gib << 30)
for n, name, seeders in ((20, "Example Film 1999 MULTi 1080p WEBRip", 11), (21, "Example Film 1999 REMUX 2160p", 80)):
    change("INSERT INTO whitelist (info_hash, name, source, scrape_seeders, total_size) VALUES (?, ?, 'admin', ?, 1073741824)", H[n], name, seeders)
READ = "require_once 'includes/facts.php'; require_once 'includes/tags.php'; $db->exec(\"REPLACE INTO settings (`key`, `value`) VALUES ('name_facts_cursor', '')\"); schemaHeavyAllowed(true); indexCatalogSync($db, $data, false); do { $r = factsNameTick($db, getSettings($db, true)); } while (!$r['done']);"
php(READ, H)
change("UPDATE whitelist SET banned = 1 WHERE info_hash = ?", H[21])

account("vr_all", ["index.view", "index.browse", "index.search", "index.magnet", "whitelist.view", "comment.view", "comment.post"])
account("vr_part", ["index.view", "index.browse", "index.search"])
one, two = (_lib.Browser(BASE).member(n) for n in ("vr_all", "vr_part"))
kind = lambda n, who=one: who.call("index_info&hash=" + H[n])[1].get("versions")
found = lambda n, who=one: [(H.index(r["info_hash"]) if r["info_hash"] else r["name"]) for r in who.call("index_versions&hash=" + H[n])[1]["rows"]]

check("the other versions of a film: its year, the most seeders first, the whitelist too", found(0) == [1, 20, 2] and kind(0) == "same", found(0))
check("… and what tells them apart", (lambda r: (r["size"], r["seeders"], r["leechers"], [t["id"] for t in r["facts"]["tags"]][:2]))(one.call("index_versions&hash=" + H[0])[1]["rows"][0]) == (40 << 30, 23, 1, ["q:2160p", "v:h265"]))
check("without the right to the whitelist its torrents are not there, and without the one to hashes nothing can be opened",
      found(0, two) == ["The Example Film (1999) 2160p WEB-DL x265", "Example Film 1999 PL DVDRip XviD"], found(0, two))
check("a name without a year finds them all, and says that they are only similar", kind(5) == "similar" and set(found(5)) == {0, 1, 2, 4, 20}, found(5))
check("an episode is another thing than the next one, and needs no year", kind(7) == "same" and found(7) == [8], (kind(7), found(7)))
check("a title with one torrent has no such part", kind(10) is None and found(10) == [])
settings(info_versions_max=1)
check("as many as the owner wants", found(0) == [1])
settings(info_versions_max=10, info_versions=0)
check("switched off, there is none", kind(0) is None and found(0) == [])
settings(info_versions=1, facts_source="desc")
check("nor where names are not read", kind(0) is None)
settings(facts_source="desc_name")
check("what may not be seen has no versions either", one.call("index_versions&hash=" + H[3])[0] == 404 and one.call("index_versions&hash=" + H[21])[0] == 404 and one.call("index_versions&hash=zz")[0] == 400)
settings(index_search_enabled=0)
check("nor does a site without a search", one.call("index_versions&hash=" + H[0])[0] == 404)
settings(index_search_enabled=1)

had = value("SELECT nf_title FROM name_facts WHERE info_hash = ?", H[0])
change("ALTER TABLE name_facts DROP INDEX idx_nf_title")
check("until the janitor has built the index there is no such part, and no error", kind(0) is None and found(0) == [])
change("ALTER TABLE name_facts DROP COLUMN nf_title")
light = json.loads(php("$db->exec('DROP INDEX IF EXISTS idx_nf_year ON name_facts'); schemaHeavyAllowed(false); schemaDeferHeavy(null, true); schemaApplyGuarded($db); echo json_encode([schemaColumnExists($db, 'name_facts', 'nf_title'), schemaIndexExists($db, 'name_facts', 'idx_nf_title'), schemaDeferHeavy()]);"))
check("an upgrade adds the column at once and leaves the indexes to the janitor", light[:2] == [True, False] and any("idx_nf_title" in s for s in light[2]) and any("idx_nf_year" in s for s in light[2]), light)
php("schemaHeavyAllowed(true); schemaApplyGuarded($db);")
settings(name_facts_ver="4", name_facts_cursor="done")
php(READ.replace("REPLACE INTO settings (`key`, `value`) VALUES ('name_facts_cursor', '')", "DO 1"), H)
check("… and the names are read again", value("SELECT nf_title FROM name_facts WHERE info_hash = ?", H[0]) == had and had > 0 and found(0) == [1, 20, 2])

me = _lib.window(one, 1300)
if me is None:
    _lib.skip("the window", "no Playwright here")
    _lib.finish()
title = lambda: me.inner_text("#info-title")
me.goto(BASE + "?action=search&hash=" + H[0])
me.wait_for_selector(".info-versions")
asked = []
me.on("request", lambda r: asked.append(r.url) if "index_versions" in r.url else None)
me.wait_for_timeout(300)
check("the part is folded, and asks nothing until it is opened", me.inner_text(".info-versions summary").strip() == "Other versions" and not me.evaluate("document.querySelector('.info-versions').open") and asked == [])
me.click(".info-versions summary")
me.wait_for_selector(".info-version")
check("… then it shows them", me.locator(".info-version-name").all_inner_texts() == [FILMS[1][1], "Example Film 1999 MULTi 1080p WEBRip", FILMS[2][1]] and me.locator(".info-version.is-alive, .info-version-swarm.is-alive").count() == 3 and len(asked) == 1)
me.click(".info-version >> nth=0")
me.wait_for_function("(name) => document.getElementById('info-title').textContent.includes(name)", arg=FILMS[1][1])
check("a click opens that one, with an address of its own", "hash=" + H[1] in me.url)
me.go_back()
me.wait_for_selector("#info-overlay", state="hidden")
check("… and Back closes the window, as from any torrent looked at in it", "hash=" not in me.url and "action=search" in me.url, me.url)
me.goto(BASE + "?action=search&hash=" + H[5])
me.wait_for_selector(".info-versions")
check("without a year they are similar titles", me.inner_text(".info-versions summary").strip() == "Similar titles")
check("nothing broke on the way", me.errors == [], me.errors)
_lib.finish()
