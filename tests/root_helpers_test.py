"""How the panel runs a root script and reads its answer, one way for all of them.  python tests/run.py root_helpers"""
import glob
import json
import os
import re

from _lib import FILES, ROOT, check, finish, php, posix

folder = os.path.join(FILES, "helpers")
os.makedirs(folder, exist_ok=True)


def run(says, code=0, card="rootHelperRun($data, ['status'], 'there is none')"):
    """What the panel makes of a script that prints these bytes and ends with this code."""
    said = os.path.join(folder, "said")
    with open(said, "wb") as f:
        f.write(says)
    script = os.path.join(folder, "script")
    with open(script, "w", encoding="utf-8", newline="\n") as f:
        f.write('#!/bin/bash\ncat "%s"\nexit %d\n' % (posix(said), code))
    return ask(card, "bash " + posix(script))


def ask(card, data=""):
    return json.loads(php("foreach (['netlimit', 'livesync', 'backup', 'schedule'] as $f) require_once \"includes/$f.php\"; langInit($cfg, 'en'); echo json_encode(%s);" % card, data))


good = run(b'sudo: unable to resolve host tracker\n{"ok":true,"n":1}\n')
check("a warning before the answer does not spoil it", good["ok"] and good["json"] == {"ok": True, "n": 1} and good["error"] is None, good)
peers = run(b'sudo: unable to resolve host tracker\n{"ok":true,"armed":false}\n', card="livesyncRun(['livesync_cmd' => $data] + $cfg, ['status'])")
check("… also on the card of live peer sync", peers["ok"] and peers["json"]["armed"] is False, peers)
odd = run(b'{"ok":false,"error":"no such file: caf\xe9"}\n', 1)
check("a letter that is not UTF-8 leaves the answer readable", not odd["ok"] and odd["error"].startswith("no such file: caf"), odd)
check("an answer that says yes and a script that ended badly are not a yes", (lambda r: not r["ok"] and r["error"] == "Helper exited with code 3")(run(b'{"ok":true}\n', 3)))
check("words without an answer are quoted, silence is said", ["Segmentation fault" in run(b"Segmentation fault\n", 139)["error"], "139" in run(b"", 139)["error"]] == [True, True])
bad = ["sudo -n /x.sh; id", "sudo -n /x.sh\nid", "/x.sh | tee /etc/passwd", "`id`", "$(id)", "a" * 256]
check("a command with more than words in it is never started", [ask("rootHelperRun($data, ['status'], '')", c)["code"] for c in bad] == [None] * len(bad))
check("… and none at all says what is missing", ask("rootHelperRun(' ', ['status'], 'there is none')")["error"] == "there is none")

copies = {}
for path in glob.glob(os.path.join(ROOT, "tools", "opentracker", "tracker-*.sh")):
    with open(path, encoding="utf-8") as f:
        text = f.read()
    for name in ("jesc", "is_uint", "num_or_zero"):
        found = re.search(r"^%s\(\) (?:\{[^\n]*\}|\{\n.*?\n\})[^\n]*$" % name, text, re.S | re.M)
        if found:
            copies.setdefault(name, {}).setdefault(re.sub(r"\s+#[^\n]*", "", found.group(0)).strip(), []).append(os.path.basename(path))
check("the copies are the same everywhere: what is mended in one is mended in all", len(copies) == 3 and all(len(c) == 1 for c in copies.values()), {n: list(c.values()) for n, c in copies.items()})
finish()
