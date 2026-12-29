"""Every description is read once, and the tool that reads them all comes to an end.  python tests/run.py facts_reading"""
import subprocess

import _lib
from _lib import change, check, finish, php, settings, value

_lib.guard()
settings(facts_source="desc_name")
BOTH, ONE, BROKEN = "a1" * 20, "b2" * 20, "c3" * 20
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, description, content_status) VALUES (?, 'Both', 'admin', '', '', 'Typ: Gra', 'approved')", BOTH)
change("INSERT INTO hash_content (info_hash, description, description_format, content_status) VALUES (?, 'Typ: Film', 'bbcode', 'approved')", BOTH)
change("INSERT INTO hash_content (info_hash, description, description_format, content_status) VALUES (?, 'Typ: Album', 'bbcode', 'approved')", ONE)
tags = lambda one: value("SELECT tags FROM desc_facts WHERE info_hash = ?", one)


def tool():
    done = subprocess.run([_lib.PHP, _lib.ROOT + "/tools/facts.php"], capture_output=True, text=True, encoding="utf-8", timeout=60)
    return done.returncode, done.stdout


code, said = tool()
check("a torrent described in two places is read once, from the place the site shows", code == 0 and said.count("read ") == 1 and "read 2 descriptions" in said and tags(BOTH) == ",t:game," and tags(ONE) == ",t:music,", said)
left = php("foreach (['richtext', 'content', 'facts'] as $f) require_once 'includes/' . $f . '.php'; echo factsUnread($db), ' ', factsTick($db);")
check("… and nothing is left to read", left == "0 0", left)
change("INSERT INTO hash_content (info_hash, description, description_format, content_status) VALUES (?, 'Typ: Film', 'bbcode', 'approved')", BROKEN)
change("CREATE TRIGGER facts_refuse BEFORE INSERT ON desc_facts FOR EACH ROW BEGIN IF NEW.info_hash = '" + BROKEN + "' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END")
code, said = tool()
check("a description that cannot be stored does not keep the tool going for ever, and it says so", code == 0 and "1 could not be read" in said, said)
change("DROP TRIGGER facts_refuse")
code, said = tool()
check("… the next run reads it", code == 0 and "could not" not in said and tags(BROKEN) == ",t:movie,", said)
finish()
