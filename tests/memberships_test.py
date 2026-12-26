"""Every order and every refund counts once, also when several arrive at the same moment; a grant never ends access unasked.  python tests/run.py memberships"""
import json
import threading
import time
import urllib.error
import urllib.request

import _lib
from _lib import change, check, mails, rows, settings, value

_lib.guard()
settings(users_enabled=1, api_enabled=1, api_rate_limit_per_min=0, api_ban_exempt_ips="", users_require_email_verify=0, rate_limit_user_login=1000, items_per_page=100)
BASE = _lib.site()
settings(site_url=BASE)
owner = _lib.Browser(BASE).sign_in()
PASS = {"confirm_password": _lib.ADMIN_PASS}
KEY = owner.post("admin/api_client_create", {"label": "Shop", "scope": "shop", **PASS})[1]["bearer"]
DOORS = [BASE] + [_lib.start_site() for _ in range(3)]
buyer, other = _lib.account("mb_ala"), _lib.account("mb_ola")
CLUB, VIP = _lib.group("mb_club", []), _lib.group("mb_vip", [])


def call(endpoint, door=BASE, **body):
    request = urllib.request.Request(door + "api.php?endpoint=v1/users/" + endpoint, data=json.dumps(body).encode(), method="POST",
                                     headers={"Content-Type": "application/json", "Authorization": "Bearer " + KEY})
    try:
        with urllib.request.urlopen(request, timeout=60) as answer:
            code, text = answer.status, answer.read().decode()
    except urllib.error.HTTPError as refused:
        code, text = refused.code, refused.read().decode()
    return code, json.loads(text) if text.startswith("{") else {"text": text}


def at_once(*calls):
    out, gate = [None] * len(calls), threading.Barrier(len(calls))

    def one(n, endpoint, body):
        gate.wait()
        out[n] = call(endpoint, DOORS[n % len(DOORS)], **body)

    threads = [threading.Thread(target=one, args=(n, *each)) for n, each in enumerate(calls)]
    [t.start() for t in threads]
    [t.join() for t in threads]
    return out


until = lambda user=buyer, group="mb_club": value("SELECT m.expires_at FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.slug = ?", user, group)
days = lambda: value("SELECT TIMESTAMPDIFF(DAY, NOW(), m.expires_at) FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.slug = 'mb_club'", buyer)
clean = lambda: (change("DELETE FROM user_group_members WHERE group_id IN (?, ?)", CLUB, VIP), change("DELETE FROM user_group_orders"))
grant = lambda order, **more: ("grant", dict({"login": "mb_ala", "group": "mb_club", "duration": "7d", "order_id": order}, **more))
refund = lambda order: ("revoke", {"login": "mb_ala", "group": "mb_club", "order_id": order})

change("CREATE TRIGGER mb_slow BEFORE INSERT ON user_group_orders FOR EACH ROW SET @slow = SLEEP(0.3)")
bad = []
for n in range(3):
    clean()
    answers = at_once(grant("A%d" % n), grant("B%d" % n), grant("C%d" % n))
    if days() not in (20, 21) or [one[1].get("replayed") for one in answers] != [False] * 3:
        bad.append((days(), answers))
check("three orders of a week at once are three weeks", bad == [], bad[:2])
bad = []
for n in range(3):
    clean()
    answers = at_once(*[grant("SAME%d" % n)] * 3)
    if days() not in (6, 7) or sorted(one[1].get("replayed", "?") for one in answers) != [False, True, True] or len({one[1].get("expires_at") for one in answers}) != 1:
        bad.append((days(), answers))
check("one order sent three times at once is one week, and all three answers say the same day", bad == [], bad[:2])
change("DROP TRIGGER mb_slow")
bad = []
for n in range(10):
    clean()
    for order in "ABC":
        call("grant", **grant(order + str(n))[1])
    answers = at_once(*[refund("B%d" % n)] * 4)
    if days() not in (13, 14) or [one[1].get("replayed") for one in answers].count(False) != 1:
        bad.append((days(), answers))
check("one refund sent four times at once takes one week away", bad == [], bad[:2])
answers = at_once(refund("A9"), refund("C9"))
check("… and two different ones take two", days() is None and [one[1].get("replayed") for one in answers] == [False, False], (days(), answers))

clean()
change("CREATE TRIGGER mb_break BEFORE INSERT ON user_group_members FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'broken for the test'")
code, answer = call("grant", **grant("HALF")[1])
change("DROP TRIGGER mb_break")
check("a grant that failed is not written down as done", not answer.get("ok") and value("SELECT COUNT(*) FROM user_group_orders") == 0 and until() is None, (code, answer))
code, answer = call("grant", **grant("HALF")[1])
check("… and the shop's retry does it", code == 200 and answer.get("replayed") is False and days() in (6, 7), (code, answer))
change("CREATE TRIGGER mb_break BEFORE DELETE ON user_group_members FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'broken for the test'")
code, answer = call("revoke", **refund("HALF")[1])
change("DROP TRIGGER mb_break")
check("nor is a refund", not answer.get("ok") and value("SELECT action FROM user_group_orders WHERE order_id = 'HALF'") == "grant", (code, answer))
code, answer = call("revoke", **refund("HALF")[1])
check("… and its retry does it too", code == 200 and answer.get("replayed") is False and until() is None, (code, answer))

call("grant", **grant("Z1")[1])
code, answer = call("grant", **grant("Z1", group="mb_vip")[1])
check("the same number for another group is not a retry", code == 409 and answer.get("error") == "order_mismatch" and until(group="mb_vip") is None, (code, answer))
code, answer = call("grant", **grant("Z1", login="mb_ola")[1])
check("… nor for another customer, who learns nothing about the first", code == 409 and answer.get("error") == "order_mismatch" and "expires_at" not in answer and until(other) is None, (code, answer))
code, answer = call("grant", **grant("Z1")[1])
check("… a real one is", code == 200 and answer.get("replayed") is True, (code, answer))
answers = at_once(grant("Z2"), grant("Z2", login="mb_ola"))
check("two customers with one number at once: one of them is served", [bool(one[1].get("ok")) for one in answers].count(True) == 1 and value("SELECT COUNT(*) FROM user_group_orders WHERE order_id = 'Z2'") == 1, answers)

clean()
change("INSERT INTO user_group_members (user_id, group_id, granted_at, expires_at) VALUES (?, ?, NOW() - INTERVAL 9 DAY, NOW() - INTERVAL 1 MINUTE)", buyer, CLUB)
renewed = _lib.php("""class Renewing extends PDOStatement {
        protected function __construct(private PDO $db) {}
        public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
            $rows = parent::fetchAll($mode, ...$args);
            if (str_contains($this->queryString, 'm.expires_at < NOW() LIMIT 500')) $this->db->exec('UPDATE user_group_members SET expires_at = NOW() + INTERVAL 30 DAY WHERE expires_at < NOW()');
            return $rows;
        }
    }
    $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [Renewing::class, [$db]]);
    echo json_encode(usersTick($db, getSettings($db, true)));""")
check("a membership renewed while the expired ones are swept stays", days() in (29, 30) and json.loads(renewed)["expired"] == 0 and value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND type = 'group-expired'", buyer) == 0, renewed)
change("UPDATE user_group_members SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE user_id = ? AND group_id = ?", buyer, CLUB)
_lib.php("usersTick($db, getSettings($db, true));")
check("one that has really ended goes, and its owner is told", until() is None and value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND type = 'group-expired'", buyer) == 1)

settings(users_require_email_verify=1)
waits = _lib.account("mb_waits", email_verified=0)
_lib.php("userSyncVerifiedGroup($db, (int)$data);", waits)
code, answer = owner.post("admin/user_grant", {"id": waits, "group": "verified", "duration": "7d"})
check("the owner lets somebody in for a week", code == 200 and until(waits, "verified") is not None, (code, answer))
_lib.php("$db->exec('UPDATE users SET email_verified = 1 WHERE id = ' . (int)$data); userSyncVerifiedGroup($db, (int)$data);", waits)
check("once the address is confirmed it is for good", rows("SELECT expires_at, granted_by FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.slug = 'verified'", waits) == [{"expires_at": None, "granted_by": "system"}])
change("UPDATE user_group_members m JOIN user_groups g ON g.id = m.group_id SET m.expires_at = NOW() - INTERVAL 1 MINUTE WHERE m.user_id = ? AND g.slug = 'verified'", waits)
_lib.php("usersTick($db, getSettings($db, true));")
member = lambda: value("SELECT COUNT(*) FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.slug = 'verified' AND m.expires_at IS NULL", waits)
check("… also for those who have the week in the database already", member() == 1 and value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND type = 'group-expired'", waits) == 0)
change("UPDATE users SET email_verified = 0 WHERE id = ?", waits)
change("UPDATE user_group_members m JOIN user_groups g ON g.id = m.group_id SET m.expires_at = NOW() - INTERVAL 1 MINUTE WHERE m.user_id = ? AND g.slug = 'verified'", waits)
_lib.php("usersTick($db, getSettings($db, true));")
check("… and not for an address nobody confirmed", member() == 0)

clean()
soon, later = (time.strftime("%Y-%m-%d", time.localtime(time.time() + d * 86400)) for d in (30, 60))
owner.post("admin/user_grant", {"id": buyer, "group": "mb_club", "duration": "7d"})
was = until()
code, answer = owner.post("admin/user_grant", {"id": buyer, "group": "mb_club", "duration": "custom", "from": soon, "to": later})
check("a grant that starts later would end the one in force: the panel asks", code == 409 and answer.get("code") == "replace" and answer.get("until") == int(_lib.php("echo dbInstant($data);", str(was))) and until() == was, (code, answer))
code, answer = owner.post("admin/user_grant", {"id": buyer, "group": "mb_club", "duration": "custom", "from": soon, "to": later, "replace": 1})
check("… and does it when told so", code == 200 and str(until()).startswith(later), (code, answer))
code, answer = owner.post("admin/user_grant", {"id": buyer, "group": "mb_club", "duration": "custom", "to": soon + "T20:00"})
check("an earlier end can be set without a question", code == 200 and str(until()) == soon + " 20:00:00", (code, answer, until()))
code, answer = owner.post("admin/user_grant", {"id": other, "group": "mb_club", "duration": "custom", "from": soon, "to": later})
check("nor is anybody asked who does not have the group", code == 200, (code, answer))
for bad in ("2027-02-31", "2027-02-29 10:00", "2027-13-01", "2027-01-01 25:00", "tomorrow"):
    code, answer = owner.post("admin/user_grant", {"id": buyer, "group": "mb_club", "duration": "custom", "to": bad})
    check("%s is no date" % bad, code == 400 and str(until()) == soon + " 20:00:00", (code, answer))
mine = value("SELECT id FROM users WHERE username = ?", _lib.ADMIN_USER)
for how in ({"duration": "custom", "from": soon}, {"duration": "custom", "to": later}, {"duration": "7d"}):
    code, answer = owner.post("admin/user_grant", {"id": mine, "group": "admin", **PASS, **how})
    check("the owner's own Admin group has no dates (%s)" % list(how)[-1], code == 400 and value("SELECT expires_at IS NULL AND granted_at <= NOW() FROM user_group_members WHERE user_id = ? AND group_id = 1 OR user_id = ? AND group_id = (SELECT id FROM user_groups WHERE slug = 'admin') LIMIT 1", mine, mine) == 1, (code, answer))

START = _lib.group("mb_start", ["index.browse"])
settings(users_default_group="mb_start")
code, answer = owner.post("admin/group_delete", {"id": START})
check("the group new accounts start in cannot be deleted", code == 400 and value("SELECT COUNT(*) FROM user_groups WHERE id = ?", START) == 1, (code, answer))
change("UPDATE user_groups SET is_default = 1 WHERE slug = 'mb_vip'")
code, answer = owner.post("admin/group_delete", {"id": VIP})
check("… nor one that every new account gets", code == 400 and value("SELECT COUNT(*) FROM user_groups WHERE id = ?", VIP) == 1, (code, answer))
change("UPDATE user_groups SET is_default = 0 WHERE slug = 'mb_vip'")
code, answer = owner.post("admin/group_save", {"id": START, "slug": "mb_begin", "name": "Begin", "permissions": {"index.browse": True}})
check("… and with a new short name they go on getting it", code == 200 and value("SELECT value FROM settings WHERE `key` = 'users_default_group'") == "mb_begin" and until(_lib.account("mb_fresh"), "mb_begin") is None
      and value("SELECT COUNT(*) FROM user_group_members m JOIN users u ON u.id = m.user_id WHERE u.username = 'mb_fresh' AND m.group_id = ?", START) == 1, (code, answer))
settings(users_default_group="member")
code, answer = owner.post("admin/group_delete", {"id": START})
check("once another one is chosen it can", code == 200 and value("SELECT COUNT(*) FROM user_group_members WHERE group_id = ?", START) == 0, (code, answer))

_lib.finish()
