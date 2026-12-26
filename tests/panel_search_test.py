"""What is typed into a search box of the panel is taken letter for letter, and an odd address is no error.  python tests/run.py panel_search"""
import _lib
from _lib import change, check, settings

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, pm_enabled=1, wl_allow_description=1, items_per_page=100, tags_enabled=1, comments_enabled=1)
BASE = _lib.site()
owner = _lib.Browser(BASE).sign_in()
for name in ("jan_k", "janek", "jan.k"):
    _lib.account(name)


def found(endpoint, word, key="username", rows="rows", **more):
    code, answer = owner.call("%s&search=%s%s" % (endpoint, word, "".join("&%s=%s" % one for one in more.items())))
    return sorted(str(one.get(key)) for one in answer.get(rows) or []) if code == 200 else (code, answer)


check("jan_k finds jan_k and not janek", found("admin/fetch_users", "jan_k") == ["jan_k"], found("admin/fetch_users", "jan_k"))
check("_ finds the names that have one", found("admin/fetch_users", "_") == ["jan_k"], found("admin/fetch_users", "_"))
check("% is a character too", found("admin/fetch_users", "%25") == [], found("admin/fetch_users", "%25"))

for n, name in enumerate(("100% real", "100 or so", "a_b", "axb")):
    hash_ = "%040x" % (n + 1)
    change("INSERT INTO whitelist (info_hash, name, source) VALUES (?, ?, 'admin')", hash_, name)
    change("INSERT INTO banned_hashes (info_hash, name, reason) VALUES (?, ?, ?)", "%040x" % (n + 101), name, name)
    change("INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash, ip, add_message) VALUES ('Jan', 'Jan', ?, 'a@example.org', ?, 'https://example.org', ?, '203.0.113.1', '')", name, name, hash_)
    change("INSERT INTO appeals (infoHash, name, email, message, ip) VALUES (?, ?, 'a@example.org', ?, '203.0.113.1')", hash_, name, name)
    change("INSERT INTO api_bans (ip, ip_bucket, reason, detail, key_id, endpoint, expires_at) VALUES ('203.0.113.9', ?, 'manual', '', ?, '', NOW() + INTERVAL 1 DAY)", "b%d" % n, name)
for endpoint, key in (("admin/fetch_whitelist", "name"), ("admin/fetch_banned", "name"), ("admin/fetch_reports", "objectTitle"), ("admin/fetch_appeals", "name"), ("admin/fetch_api_bans", "key_id")):
    code, answer = owner.call(endpoint)
    where = next((one for one in answer if isinstance(answer[one], list) and answer[one] and key in answer[one][0]), "rows")
    check("%s: a_b is not axb" % endpoint, found(endpoint, "a_b", key, where) == ["a_b"], found(endpoint, "a_b", key, where))
    if endpoint != "admin/fetch_whitelist":
        check("… and 100% is not every hundred", found(endpoint, "100%25", key, where) == ["100% real"], found(endpoint, "100%25", key, where))

for endpoint in ("fetch_users", "fetch_whitelist", "fetch_banned", "fetch_reports", "fetch_appeals", "fetch_api_bans", "fetch_index", "fetch_message_reports"):
    code, answer = owner.call("admin/%s&search[]=x&sort[]=y&status[]=z&page[]=2" % endpoint)
    check("%s answers its plain list when asked in an odd way" % endpoint, code == 200 and "error" not in answer, (code, str(answer)[:300]))

_lib.finish()
