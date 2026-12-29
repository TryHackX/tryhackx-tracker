"""The Backups page: what it asks the root helper, a download that is one, and a panel that works meanwhile.  python tests/run.py backup_page"""
import json
import os
import re
import threading
import time
import urllib.error
import urllib.request

from _lib import ADMIN_PASS, FILES, ROOT, Browser, check, endpoints, finish, posix, settings, site, start_site

folder = os.path.join(FILES, "copies")
os.makedirs(folder, exist_ok=True)
ID = "backup-tryhackx-20261224-010203"


def write(name, text):
    with open(os.path.join(folder, name), "w", encoding="utf-8", newline="\n") as f:
        f.write(text)


def asked():
    try:
        with open(os.path.join(folder, "asked.txt"), encoding="utf-8") as f:
            words = [line.split()[0] for line in f.read().splitlines()]
    except OSError:
        words = []
    write("asked.txt", "")
    return words


write("helper", """#!/bin/bash
here="$(dirname "$0")"
[ "$1" = --script ] && shift 2
echo "$*" >> "$here/asked.txt"
if [ "$1" = cat ] && [ ! -e "$here/refuse" ]; then
    printf '\\037\\213'
    for i in 1 2 3 4 5 6 7 8; do printf '%0100d' "$i"; sleep "$(cat "$here/pace")"; done
    exit 0
fi
cat "$here/$1.json"
[ "$1" != cat ]
""")
SIZE = 802
write("pace", "0")
write("check.json", json.dumps({"ok": True, "root": True, "mariadb_dump": True, "mode": "builtin"}) + "\n")
write("status.json", json.dumps({"state": "done", "running": False, "finished_at": 1000}) + "\n")
write("list.json", json.dumps({"ok": True, "archives": [{"id": ID, "file": "backup-one.tar.gz", "size": SIZE, "sha256": "ab" * 32, "ts": 1000}]}) + "\n")
write("delete.json", json.dumps({"ok": True}) + "\n")
write("cat.json", json.dumps({"ok": False, "error": "the archive cannot be read"}) + "\n")
settings(backup_cmd="bash " + posix(os.path.join(folder, "helper")), backup_enabled="0", backup_script_path="")
base = site()
owner = Browser(base).sign_in()

asked()
first = owner.call("admin/backup_status")[1]
check("the page has what it needs", [a["id"] for a in first["archives"]] == [ID] and first["check"]["root"] is True and first["status"]["state"] == "done", first)
check("… and asked for it once each", sorted(asked()) == ["check", "list", "status"])
time.sleep(3.2)
again = owner.call("admin/backup_status")[1]
check("the next question runs one program and not three", asked() == ["status"] and again["archives"] == first["archives"])
write("status.json", json.dumps({"state": "done", "running": False, "finished_at": int(time.time()) + 1}) + "\n")
time.sleep(3.2)
owner.call("admin/backup_status")
check("… and the list is read again when a run has ended", "list" in asked())
write("status.json", json.dumps({"state": "done", "running": False, "finished_at": 1000}) + "\n")
code, answer = owner.post("admin/backup_action", {"op": "delete", "id": ID, "password": ADMIN_PASS})
asked()
owner.call("admin/backup_status")
check("… and after every action", code == 200 and "list" in asked(), (code, answer))


def link():
    status, said = owner.post("admin/backup_action", {"op": "token", "id": ID, "password": ADMIN_PASS})
    assert status == 200, (status, said)
    return said


def fetch(address):
    try:
        with owner.opener.open(base.rstrip("/") + address, timeout=30) as r:
            return r.status, dict(r.headers), r.read()
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers), e.read()


one = link()
check("the link comes with the sum to compare", one["sha256"] == "ab" * 32 and one["file"] == "backup-one.tar.gz", one)
code, head, body = fetch(one["url"])
check("the file is the archive, with its name and size", code == 200 and body[:2] == b"\x1f\x8b" and len(body) == SIZE and "backup-one.tar.gz" in head.get("Content-Disposition", ""), (code, head, body[:80]))
write("refuse", "")
code, head, body = fetch(link()["url"])
check("a refusal of the helper is a sentence and no file", code == 500 and "Content-Disposition" not in head and body.decode().strip() == "the archive cannot be read", (code, head, body[:200]))
os.remove(os.path.join(folder, "refuse"))
late = link()
write("list.json", json.dumps({"ok": True, "archives": []}) + "\n")
code, head, body = fetch(late["url"])
check("so is a copy that has gone between the click and the download", code == 404 and "Content-Disposition" not in head and "not there any more" in body.decode(), (code, head, body[:200]))
write("list.json", json.dumps({"ok": True, "archives": [{"id": ID, "file": "backup-one.tar.gz", "size": SIZE, "sha256": "ab" * 32, "ts": 1000}]}) + "\n")

write("pace", "0.7")
slow, times = link(), {}
done = []
t = threading.Thread(target=lambda: done.append(fetch(slow["url"])))
t.start()
other = Browser(start_site())
other.opener = owner.opener
time.sleep(1.2)
for name, ask in {"a page of the panel": lambda: other.page("?action=admin-users"), "a list": lambda: other.call("admin/fetch_users"), "the public site": lambda: other.page("")}.items():
    started = time.time()
    ask()
    times[name] = round(time.time() - started, 2)
still = t.is_alive()
t.join()
check("while a copy is being downloaded the same browser goes on working", still and max(times.values()) < 3 and done[0][0] == 200, (still, times, done and done[0][0]))

kept = [e for e, at in endpoints().items() if at.get("keeps_session")]
check("only the reads that write to the session keep it", sorted(kept) == ["admin/logout", "admin/twofa"], kept)
keep = [f for f in os.listdir(os.path.join(ROOT, "api", "admin")) if re.search(r"requireAdminReauth\([^;]*\);", text := open(os.path.join(ROOT, "api", "admin", f), encoding="utf-8").read())
        and re.search(r"\$_SESSION\[[^]]+\]\s*=[^=]", text) and "$cfg, true)" not in text]
check("… and whoever writes to it after the password has said so", keep == [], keep)

finish()
