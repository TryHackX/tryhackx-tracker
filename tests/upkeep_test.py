"""What the background jobs tidy up, and that visitors do not do it for them.  python tests/run.py upkeep"""
import json
import os
import subprocess
import time

import _lib
from _lib import Browser, change, check, php, rows, settings, value

BASE = _lib.site()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, auto_archive_days=90, auto_archive_appeal_days=90, sent_emails_retention_days=30)
STATE = os.path.join(_lib.ROOT, "config", "janitor_state.json")


def old(number):
    change("INSERT INTO reports (id, name, representative, company, email, objectTitle, link, infoHash, ip, add_message, checked, blocked, timestamp) VALUES (?, 'Jan', 'R', 'C', 'jan@example.org', 'O', '', ?, '192.0.2.7', '', 1, 0, NOW() - INTERVAL 200 DAY)",
           number, ("%02x" % number) * 20)
    change("INSERT INTO appeals (id, infoHash, name, email, message, appeal_type, ip, status, timestamp) VALUES (?, ?, 'Ann', 'ann@example.org', 'M', 'unblock', '192.0.2.8', 'rejected', NOW() - INTERVAL 200 DAY)", number, ("%02x" % number) * 20)
    change("INSERT INTO sent_emails (report_id, to_email, subject, message, timestamp) VALUES (?, 'jan@example.org', 'S', 'M', NOW() - INTERVAL 200 DAY)", number)


left = lambda: (value("SELECT COUNT(*) FROM reports"), value("SELECT COUNT(*) FROM appeals"), value("SELECT COUNT(*) FROM sent_emails"))
janitor = lambda: subprocess.run([_lib.PHP, "tools/janitor.php"], cwd=_lib.ROOT, capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=300)


def ran(**ago):
    with open(STATE, "w") as f:
        json.dump({part: {"at": int(time.time()) - seconds, "failed": {}} for part, seconds in ago.items()}, f)


guest = Browser(BASE)
old(21)
ran(tick=60)
guest.page("")
guest.call("transparency")
check("a visitor does not tidy up where the janitor runs", left() == (1, 1, 1), left())
ran(tick=3 * 86400)
guest.page("")
check("… and does where it has not run for days", left() == (0, 0, 0), left())
old(22)
guest.page("")
check("… once a day", left() == (1, 1, 1), left())
with open(STATE) as f:
    kept = json.load(f)
check("… and the panel still says that the janitor does not run", kept["tick"]["at"] < time.time() - 86400 and kept["visits"]["at"] > time.time() - 600
      and "ago" in php("require_once 'includes/jobs.php'; langInit([], 'en'); echo implode(' ', jobsProblems());"), php("require_once 'includes/jobs.php'; langInit([], 'en'); echo implode(' ', jobsProblems());"))
os.unlink(STATE)
done = janitor()
with open(STATE) as f:
    failed = {job for part in json.load(f).values() for job in part["failed"]}
check("the janitor does it every time", left() == (0, 0, 0) and not failed & {"retention", "richtext"}, (left(), failed, done.stderr[-300:]))

names = php("""require_once 'includes/facts.php';
mt_srand(7);
$db->exec('DELETE FROM name_facts');
$put = $db->prepare('INSERT INTO name_facts (info_hash, nf_kind, nf_res, nf_year, nf_bits) VALUES (?, ?, ?, ?, ?)');
$want = [];
for ($i = 0; $i < 600; $i++) {
    [$kind, $res, $bits] = [mt_rand(0, 9), mt_rand(0, 6), 0];
    foreach (array_rand(FACTS_NAME_BITS, 5) as $b) $bits |= 1 << $b;
    if ($i % 50 === 0) $bits |= 1 << (count(FACTS_NAME_BITS) - 1);
    $put->execute([sha1("n$i"), $kind, $res, 1990 + $i % 40, $bits]);
    foreach (array_filter([array_search($kind, FACTS_KINDS, true), array_search($res, FACTS_NAME_RES, true)]) as $id) $want[$id] = ($want[$id] ?? 0) + 1;
    foreach (FACTS_NAME_BITS as $b => $id) if ($bits >> $b & 1) $want[$id] = ($want[$id] ?? 0) + 1;
}
$got = factsCounts($db, ['facts_source' => 'desc_name'] + $cfg)['n'];
ksort($got); ksort($want);
echo json_encode([$got === $want, count($want), array_diff_assoc($got, $want)]);""")
same, kinds, other = json.loads(names)
check("the tags are counted as they are on the names", same and kinds > 50, (kinds, other))

_lib.account("up_ann")
ann = Browser(BASE).member("up_ann")
here, white, unknown = "c1" * 20, "c2" * 20, "c3" * 20
change("INSERT INTO index_hashes (info_hash, name) VALUES (?, 'In the index')", here)
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket) VALUES (?, 'On the whitelist', 'admin', '', '')", white)
said = {h: ann.post("magnet_click", {"h": h}) for h in (here, white, unknown, here)}
counted = {r["info_hash"]: int(r["clicks"]) for r in rows("SELECT info_hash, clicks FROM magnet_clicks")}
check("a magnet the site knows is counted once a day for each person, another one leaves nothing", counted == {here: 1, white: 1} and value("SELECT COUNT(*) FROM magnet_click_log") == 2 and all(code == 200 for code, _ in said.values()), (counted, said))
for h, clicks, days in (("d1" * 20, 5, 40), ("d2" * 20, 7, 3), (here, 9, 40)):
    change("REPLACE INTO magnet_clicks (info_hash, clicks, last_at) VALUES (?, ?, NOW() - INTERVAL ? DAY)", h, clicks, days)
change("DELETE FROM settings WHERE `key` = 'magnet_clicks_swept'")
sweep = lambda: php("require_once 'includes/richtext.php'; richtextMagnetClicksPrune($db, getSettings($db, true));")
sweep()
check("the counter of a torrent away for a month goes, one away for days stays", {r["info_hash"][:2] for r in rows("SELECT info_hash FROM magnet_clicks")} == {"c1", "c2", "d2"}, rows("SELECT * FROM magnet_clicks"))
change("REPLACE INTO magnet_clicks (info_hash, clicks, last_at) VALUES (?, 5, NOW() - INTERVAL 40 DAY)", "d1" * 20)
sweep()
check("… looked for once a day", value("SELECT COUNT(*) FROM magnet_clicks WHERE info_hash = ?", "d1" * 20) == 1)
_lib.finish()
