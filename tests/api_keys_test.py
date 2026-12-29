"""Keys of partners: a new secret, a deleted key, and what a shop's and a forum's key may learn and change.  python tests/run.py api_keys"""
import json
import urllib.error
import urllib.request

import _lib
from _lib import change, check, settings, value

_lib.guard()
settings(users_enabled=1, api_enabled=1, auth_bridge_enabled=1, auth_bridge_create=1, api_rate_limit_per_min=0, api_ban_exempt_ips="",
         users_require_email_verify=0, users_default_group="member")
BASE = _lib.site()
settings(site_url=BASE)
owner = _lib.Browser(BASE).sign_in()
PASS = {"confirm_password": _lib.ADMIN_PASS}


def key(label, scope):
    code, answer = owner.post("admin/api_client_create", {"label": label, "scope": scope, **PASS})
    return answer["id"], answer["bearer"]


def call(endpoint, body, bearer):
    request = urllib.request.Request(BASE + "api.php?endpoint=v1/" + endpoint, data=json.dumps(body).encode(), method="POST",
                                     headers={"Content-Type": "application/json", "Authorization": "Bearer " + bearer})
    try:
        with urllib.request.urlopen(request, timeout=60) as answer:
            return answer.status, json.loads(answer.read().decode())
    except urllib.error.HTTPError as refused:
        return refused.code, json.loads(refused.read().decode() or "{}")


def groups(user):
    return set(_lib.php("echo implode(' ', array_column(userGroups($db, (int)$data), 'slug'));", user).split())


bans = lambda: value("SELECT COUNT(*) FROM api_bans")
exists = lambda name: value("SELECT COUNT(*) FROM users WHERE username = ?", name) == 1

FORUM, bearer = key("Forum", "users")
code, answer = call("auth/login", {"external_id": "1", "username": "ania", "email": "ania@example.org"}, bearer)
ania = answer["user"]["id"]
check("somebody comes from the forum", code == 200 and answer.get("created") is True, (code, answer))
code, answer = owner.post("admin/api_client_rotate", {"id": FORUM})
check("a new secret of a key that opens accounts asks for the panel's password", code == 403 and "attempts_left" in answer and call("users/lookup", {"login": "ania"}, bearer)[0] == 200, code)
code, answer = owner.post("admin/api_client_rotate", {"id": FORUM, **PASS})
new = answer.get("bearer", "")
check("… and with it gives one, in the same row", code == 200 and new and new != bearer and value("SELECT id FROM api_clients WHERE key_id = ?", new.split(".")[0]) == FORUM, code)
code, answer = call("auth/login", {"external_id": "1", "username": "ania"}, new)
check("the same person comes back to the same account", code == 200 and answer["user"]["id"] == ania and answer.get("created") is False, (code, answer))
code, answer = call("auth/login", {"external_id": "1", "username": "ania"}, bearer)
check("the old secret is refused, and the forum is not banned for it", code == 403 and answer.get("error") == "key_replaced" and bans() == 0, (code, answer))
bearer = new
LIST, plain = key("List", "whitelist")
code, answer = owner.post("admin/api_client_rotate", {"id": LIST})
check("a key of another scope gets one without the password", code == 200 and answer.get("bearer"), code)

OTHER, other = key("Forum, the new one", "users")
call("auth/login", {"external_id": "2", "username": "bartek", "email": "bartek@example.org"}, bearer)
bartek = value("SELECT id FROM users WHERE username = 'bartek'")
change("INSERT INTO whitelist (info_hash, name, source, api_client_id, updated_at) VALUES (?, 'x', 'api', ?, '2020-01-01 00:00:00')", "ab" * 20, FORUM)
change("INSERT INTO user_identities (user_id, client_id, provider, external_id) VALUES (?, ?, 'x', '77')", bartek, OTHER)
code, answer = owner.post("admin/api_client_delete", {"id": FORUM})
check("deleting it stops and says what it carries", code == 409 and answer.get("uses") == {"accounts": 2, "torrents": 1}
      and [k["id"] for k in answer["heirs"]] == [OTHER] and value("SELECT COUNT(*) FROM api_clients WHERE id = ?", FORUM) == 1, (code, answer))
code, answer = owner.post("admin/api_client_delete", {"id": FORUM, "move_to": LIST})
check("a key of another scope cannot take it over", code == 400 and value("SELECT COUNT(*) FROM api_clients WHERE id = ?", FORUM) == 1, (code, answer))
code, answer = owner.post("admin/api_client_delete", {"id": FORUM, "move_to": OTHER})
check("another key takes it over, and says whom it knew already", code == 200 and answer.get("accounts_left") == 1, (code, answer))
code, answer = call("auth/login", {"external_id": "1", "username": "ania"}, other)
check("the same person comes in by the other key", code == 200 and answer["user"]["id"] == ania, (code, answer))
row = _lib.rows("SELECT api_client_id, updated_at FROM whitelist WHERE info_hash = ?", "ab" * 20)[0]
check("the torrent went with it, its date untouched", row["api_client_id"] == OTHER and str(row["updated_at"]).startswith("2020"), row)
code, answer = owner.post("admin/api_client_delete", {"id": OTHER, "force": True})
check("… or it is deleted all the same", code == 200 and value("SELECT COUNT(*) FROM api_clients WHERE id = ?", OTHER) == 0, (code, answer))
code, answer = owner.post("admin/api_client_delete", {"id": LIST})
check("a key nothing came through goes at once", code == 200 and value("SELECT COUNT(*) FROM api_clients WHERE id = ?", LIST) == 0, (code, answer))

FORUM, bearer = key("Forum", "users")
SHOP, shop = key("Shop", "shop")
for field, ask in (("external_id", {"external_id": {"id": 1}, "username": "x"}), ("external_id", {"external_id": ["1"]}), ("username", {"external_id": "9", "username": ["x"]})):
    code, answer = call("auth/login", ask, bearer)
    check("%s that is no text is refused (%s)" % (field, json.dumps(ask[field])), code == 422 and answer.get("error") == "invalid_" + field, (code, answer))
for endpoint, ask in (("auth/status", {"user_id": {"a": 1}}), ("auth/merge", {"external_id": "9", "user_id": ["x"]}), ("users/lookup", {"user_id": ["x"]}), ("users/grant", {"user_id": ["x"], "group": "premium"})):
    code, answer = call(endpoint, ask, bearer)
    check("%s: a list is not account number one" % endpoint, code == 422 and answer.get("error") == "invalid_user_id", (code, answer))
check("nobody was made out of the word Array", value("SELECT COUNT(*) FROM user_identities WHERE external_id = 'Array'") == 0 and not exists("x"))
code, answer = call("auth/login", {"external_id": 412, "username": "numer"}, bearer)
again = call("auth/login", {"external_id": "412", "username": "numer"}, bearer)[1]
check("a number and the same number as text are one person", code == 200 and answer["user"]["id"] == again["user"]["id"], (code, answer))
people = {call("auth/login", {"external_id": ext, "username": "litera"}, bearer)[1]["user"]["id"] for ext in ("aB3x", "Ab3X", "ąb3x")}
check("numbers that differ in the size of a letter are different people", len(people) == 3, people)

for table, column, size in (("user_identities", "external_id", 191), ("user_group_orders", "order_id", 64)):
    change("DELETE FROM %s WHERE BINARY %s <> LOWER(%s)" % (table, column, column))
    change("DELETE FROM %s WHERE %s = 'ąb3x'" % (table, column))
    change("ALTER TABLE %s MODIFY %s VARCHAR(%d) COLLATE utf8mb4_unicode_ci NOT NULL" % (table, column, size))
change("ALTER TABLE api_clients DROP COLUMN old_key_id")
links = value("SELECT COUNT(*) FROM user_identities")
mine = "array_values(array_filter(trackerSchemaGuardedStatements($db), fn($s) => preg_match('/utf8mb4_bin NOT NULL$|old_key_id/', $s)))"
done = json.loads(_lib.php("$mine = %s; foreach ($mine as $sql) $db->exec($sql); echo json_encode([count($mine), count(%s)]);" % (mine, mine)))
check("an older database learns to tell them apart, once, and loses no link", done == [3, 0] and value("SELECT COUNT(*) FROM user_identities") == links
      and value("SELECT GROUP_CONCAT(DISTINCT COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND"
                " CONCAT(TABLE_NAME, '.', COLUMN_NAME) IN ('user_identities.external_id', 'user_group_orders.order_id')") == "utf8mb4_bin", done)

buyer = _lib.account("ak_buyer")
stranger = _lib.account("ak_stranger")
code, answer = call("users/lookup", {"login": "ak_buyer"}, shop)
check("asked by name it does not get the address", code == 200 and answer["found"] and answer["user"]["email"] is None, (code, answer))
code, answer = call("users/lookup", {"login": "AK_buyer@example.org"}, shop)
check("asked by the address it does", code == 200 and answer["user"]["email"] == "ak_buyer@example.org", (code, answer))
found = [call("users/lookup", {"user_id": n}, shop)[1]["found"] for n in range(1, stranger + 1)]
check("counting the numbers gives it nobody", not any(found), found)
answers = [call("users/grant", {"login": "ak_buyer", "group": "premium", "duration": "1m", "order_id": one}, shop)[1] for one in ("pi_3Ab", "PI_3aB")]
check("orders that differ in the size of a letter are two orders", [a.get("replayed") for a in answers] == [False, False] and answers[0]["expires_at"] < answers[1]["expires_at"], answers)
code, answer = call("users/lookup", {"user_id": buyer}, shop)
check("its own customer it finds by number, without the address", code == 200 and answer["found"] and answer["user"]["email"] is None, (code, answer))
code, answer = call("users/lookup", {"user_id": buyer}, bearer)
check("a key of the forum gets both", code == 200 and answer["user"]["email"] == "ak_buyer@example.org", (code, answer))

_lib.group("ak_start", ["index.view"])
change("UPDATE user_groups SET is_default = 1 WHERE slug = 'ak_start'")
_lib.php("userGrantGroup($db, (int)$data, (int)userGroupBySlug($db, 'ak_start')['id'], null, 'test', '', false);", buyer)
before = groups(buyer)
for name, bearer_ in (("shop", shop), ("forum", bearer)):
    for group in ("member", "verified", "ak_start"):
        taken, given = call("users/revoke", {"login": "ak_buyer", "group": group}, bearer_), call("users/grant", {"login": "ak_stranger", "group": group, "duration": "1d"}, bearer_)
        check("the key of the %s neither takes nor gives %s" % (name, group), taken[0] == 403 and taken[1]["error"] == "group_not_revocable"
              and given[0] == 403 and given[1]["error"] == "group_not_grantable", (taken, given))
check("… and the account keeps them all", groups(buyer) == before and {"member", "verified", "ak_start"} <= before, (before, groups(buyer)))
change("INSERT INTO user_group_orders (client_id, order_id, user_id, group_id, action, prev_member, new_expires_at) VALUES (?, 'old-1', ?, ?, 'grant', 0, NULL)",
       SHOP, buyer, value("SELECT id FROM user_groups WHERE slug = 'ak_start'"))
code, answer = call("users/revoke", {"login": "ak_buyer", "group": "ak_start", "order_id": "old-1"}, shop)
check("an old order of such a group can still be refunded", code == 200 and answer.get("removed") is True, (code, answer))

new = {"username": "ak_made", "email": "ak_made@example.org"}
for body, code_, error in (({"group": "moderator"}, 403, "group_not_grantable"), ({"group": "premim"}, 404, "group_not_found"), ({"group": "guest"}, 422, "group_not_grantable"),
                           ({"group": "premium", "duration": "5w"}, 422, "invalid_duration"), ({"group": "member"}, 403, "group_not_grantable")):
    code, answer = call("users/provision", {**new, **body}, bearer)
    check("no account is left after %s" % body, (code, answer.get("error")) == (code_, error) and not exists("ak_made"), (code, answer))
code, answer = call("users/provision", {**new, "group": "premium", "duration": "1m"}, bearer)
check("a good request makes it with its group", code == 200 and answer["grant"]["group"] == "premium" and answer.get("password") and "premium" in groups(answer["user_id"]), code)
code, answer = call("users/provision", {**new, "username": "ak_made2"}, bearer)
check("an address somebody has makes none", code == 409 and answer.get("error") == "email_taken" and not exists("ak_made2"), (code, answer))
line = _lib.rows("SELECT actor_type, actor_id, actor_name FROM audit_log WHERE summary LIKE '%ak_made%' OR target_id = 'ak_made' ORDER BY id DESC LIMIT 1")
check("the audit log names the key that made it", line == [{"actor_type": "api", "actor_id": FORUM, "actor_name": "Forum"}], (line, _lib.rows("SELECT action, target_id, summary, actor_name FROM audit_log ORDER BY id DESC LIMIT 4")))

wrong = bearer.split(".")[0] + "." + "0" * 64
sent = {"username": "ak_made3", "password": "Tajne-haslo-1", "more": [{"api_secret": "Tajny-klucz-2", "note": "kept"}]}
settings(api_ban_exempt_ips="127.0.0.0/8")
check("an address of the list of exceptions is refused, not banned", call("users/provision", sent, wrong)[0] == 403 and bans() == 0)
settings(api_ban_exempt_ips="")
code, answer = call("users/provision", sent, wrong)
ban = _lib.rows("SELECT ip, reason, endpoint, request_snapshot FROM api_bans")
check("a wrong secret bans the address it came from", code == 403 and [(b["ip"], b["reason"], b["endpoint"]) for b in ban] == [("127.0.0.1", "bad_secret", "v1/users/provision")], (code, ban))
kept = ban[0]["request_snapshot"] if ban else ""
check("… what it sent is kept without its passwords and keys", kept and not any(word in kept for word in ("Tajne-haslo-1", "Tajny-klucz-2", wrong))
      and json.loads(json.loads(kept)["body"]) == {"username": "ak_made3", "password": "***", "more": [{"api_secret": "***", "note": "kept"}]}, kept)
check("… and a good key is refused from there too", call("users/lookup", {"login": "ak_buyer"}, shop)[0] == 403)
_lib.finish()
