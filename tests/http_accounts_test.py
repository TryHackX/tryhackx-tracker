import http.cookiejar
import json
import os
import re
import sys
import urllib.error
import urllib.request

import _lib
from _lib import php

_lib.guard()
_lib.keep_settings()
BASE = _lib.site()
FAILS = 0


def check(name, cond, info=""):
    global FAILS
    print(("PASS " if cond else "FAIL ") + name + ("" if cond else "  -> " + str(info)[:400]))
    if not cond:
        FAILS += 1


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """The bridge is a chain of redirects, and the interesting part is IN them"""
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Client:
    """One browser-ish session (cookie jar + CSRF scraped from a page)."""
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))
        self.raw = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect)
        self.csrf = None
        self.base = BASE

    def hop(self, url):
        """GET without following. Returns (status, Location or '')."""
        try:
            with self.raw.open(url, timeout=20) as r:
                return r.status, r.headers.get("Location", "")
        except urllib.error.HTTPError as e:
            return e.code, e.headers.get("Location", "")

    def page(self, action):
        with self.opener.open(self.base + "?action=" + action, timeout=20) as r:
            html = r.read().decode()
        m = re.search(r'name="csrf_token" value="([^"]+)"', html)
        if m:
            self.csrf = m.group(1)
        return r.status, html

    def api(self, endpoint, method="GET", body=None, bearer=None):
        url = self.base + "api.php?endpoint=" + endpoint
        data = json.dumps(body).encode() if body is not None else None
        h = {"Accept": "application/json"}
        if data is not None:
            h["Content-Type"] = "application/json"
        if bearer:
            h["Authorization"] = "Bearer " + bearer
        req = urllib.request.Request(url, data=data, method=method, headers=h)
        try:
            with self.opener.open(req, timeout=20) as r:
                return r.status, json.loads(r.read().decode() or "{}")
        except urllib.error.HTTPError as e:
            try:
                return e.code, json.loads(e.read().decode() or "{}")
            except Exception:
                return e.code, {}


def main():
    out = php(
        "setSettings($db, ['users_enabled' => '1', 'index_enabled' => '1', 'fed_enabled' => '1',"
        " 'fed_export_enabled' => '1', 'api_enabled' => '1', 'fed_node_name' => 'smoke-node',"
        " 'auth_bridge_enabled' => '0', 'auth_bridge_return_url' => '', 'auth_bridge_login_url' => '']);"
        "foreach (['users','user_group_members','user_notifications','user_tokens','user_identities','auth_handoffs'] as $t) $db->exec(\"TRUNCATE TABLE `$t`\");"
        "$db->exec(\"DELETE FROM user_groups WHERE is_system = 0\");"
        "$db->exec('TRUNCATE TABLE index_hashes'); $db->exec('TRUNCATE TABLE index_files');"
        "$db->exec(\"DELETE FROM api_clients WHERE label LIKE 'smoke%'\");"
        "$r = userCreate($db, getSettings($db), 'smokeuser', 'smoke@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');"
        "$db->exec(\"UPDATE users SET email_verified = 1 WHERE username = 'smokeuser'\");"
        "userSyncVerifiedGroup($db, (int)$r['user']['id']);"
        "$db->prepare(\"INSERT INTO user_groups (slug, name, priority, permissions) VALUES ('vip','VIP',10,?)\")"
        "   ->execute([json_encode(['index.view' => true, 'index.browse' => true, 'index.search' => true, 'index.files' => true, 'index.magnet' => true])]);"
        "$vip = userGroupBySlug($db, 'vip');"
        "userGrantGroup($db, (int)$r['user']['id'], (int)$vip['id'], null, 'smoke', 'smoke grant');"
        "$ins = $db->prepare(\"INSERT INTO index_hashes (info_hash, name, last_seeders, meta_status, meta_fetched_at, total_size, files_count)"
        " VALUES (?, ?, 9, 'done', NOW(), 12345, 1)\");"
        "$ins->execute([str_repeat('ab', 20), 'Smoke Test Torrent']); indexCatalogSync($db, [str_repeat('ab', 20)]);"
        "$db->prepare(\"INSERT INTO index_files (info_hash, path, size) VALUES (?, 'smoke/file.bin', 12345)\")->execute([str_repeat('ab', 20)]);"
        "$fed = apiClientCreate($db, 'smoke-fed', 'federation');"
        "$wl = apiClientCreate($db, 'smoke-wl', 'whitelist');"
        "$us = apiClientCreate($db, 'smoke-users', 'users');"
        "$other = apiClientCreate($db, 'smoke-other', 'users');"
        "echo json_encode(['fed' => $fed['key_id'] . '.' . $fed['secret'], 'wl' => $wl['key_id'] . '.' . $wl['secret'],"
        " 'us' => $us['key_id'] . '.' . $us['secret'], 'us_id' => (int)$us['id'],"
        " 'other' => $other['key_id'] . '.' . $other['secret']]);"
    )
    keys = json.loads(out)

    anon = Client()
    s, html = anon.page("login")
    check("login page renders", s == 200 and 'id="login-form"' in html)
    s, html = anon.page("register")
    check("register page renders (captcha unconfigured notice)", s == 200 and "closed" in html.lower() or "CAPTCHA" in html)
    s, j = anon.api("index_search&search=smoke")
    check("anonymous search → 403 login_required", s == 403 and j.get("error") == "login_required", (s, j))
    s, j = anon.api("user_me")
    check("anonymous user_me → 401", s == 401, (s, j))

    user = Client()
    user.page("login")
    s, j = user.api("user_login", "POST", {"csrf_token": user.csrf, "login": "smokeuser", "password": "wrong"})
    check("login rejects a wrong password", s == 401, (s, j))
    s, j = user.api("user_login", "POST", {"csrf_token": user.csrf, "login": "smokeuser", "password": "Kwiat-Lampa-7!", "remember": 1})
    check("login ok", s == 200 and j.get("success") and j["user"]["username"] == "smokeuser", (s, j))
    check("remember cookie issued", any(c.name == "thx_remember" for c in user.jar))
    s, j = user.api("user_me")
    check("user_me: groups + perms", s == 200 and {g["slug"] for g in j["groups"]} == {"member", "verified", "vip"}
          and "index.view" in j["permissions"], (s, j))
    check("user_me: unread > 0 (grant notification)", j.get("unread", 0) >= 1, j.get("unread"))
    s, j = user.api("user_notifications")
    check("notifications list", s == 200 and any(n["type"] == "group-granted" for n in j["notifications"]), (s, j))
    s, j = user.api("user_notifications", "POST", {"csrf_token": user.csrf, "all": 1})
    check("mark all read", s == 200 and j.get("marked", 0) >= 1, (s, j))
    s, j = user.api("user_update", "POST", {"csrf_token": user.csrf, "current_password": "nope", "new_password": "x" * 10})
    check("profile change rejects a wrong current password", s == 403, (s, j))

    s, j = user.api("index_search&search=smoke&search_files=1")
    check("member search finds the seeded row", s == 200 and j["total"] == 1 and j["rows"][0]["name"] == "Smoke Test Torrent", (s, j))
    check("search row carries hash + files (perms)", j["rows"][0].get("info_hash") == "ab" * 20 and j["rows"][0].get("files_count") == 1, j["rows"][0])
    s, html = user.page("search")
    check("search page renders for the member", s == 200 and 'id="search-form"' in html)

    php("$h = str_repeat('ab', 20);"
        "$ins = $db->prepare('INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, ?)');"
        "for ($i = 0; $i < 2100; $i++) $ins->execute([$h, sprintf('pack/%05d.bin', $i), 100 + $i]);"
        "$db->prepare('UPDATE index_hashes SET files_count = 2101 WHERE info_hash = ?')->execute([$h]);")
    php("$g = userGroupBySlug($db, 'verified');"
        "$p = json_decode($g['permissions'], true); unset($p['index.files_all']);"
        "$db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);")
    s, j = user.api("index_files&hash=" + "ab" * 20)
    check("file list: the first page arrives with index.files", s == 200 and len(j.get("files", [])) == 2000, (s, len(j.get("files", []))))
    check("file list: it says the list is cut and that this member may not ask for more",
          j.get("truncated") is True and j.get("can_more") is False, j)
    s, j = user.api("index_files&hash=" + "ab" * 20 + "&limit=50000")
    check("file list: a query string cannot ask for more than the configured batch",
          s == 200 and len(j.get("files", [])) == 2000 and j.get("limit") == 2000, (s, len(j.get("files", [])), j.get("limit")))
    s, j = user.api("index_files&hash=" + "ab" * 20 + "&limit=500")
    check("file list: it may ask for less, and gets exactly that",
          s == 200 and len(j.get("files", [])) == 500 and j.get("next") == 500 and j.get("truncated") is True, (s, len(j.get("files", []))))
    check("file list: a page well under the total is not capped", j.get("capped") is False, j)
    s, j = user.api("index_files&hash=" + "ab" * 20 + "&offset=2000")
    check("file list: the second page is refused without index.files_all", s == 403 and j.get("error") == "no_permission", (s, j))
    php("$g = userGroupBySlug($db, 'vip');"
        "$p = json_decode($g['permissions'], true); $p['index.files_all'] = true;"
        "$db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);")
    s, j = user.api("index_files&hash=" + "ab" * 20)
    check("file list: with the permission the reply invites the next page", s == 200 and j.get("can_more") is True, (s, j))
    s, j = user.api("index_files&hash=" + "ab" * 20 + "&offset=2000")
    check("file list: and the next page arrives, ending where the list ends",
          s == 200 and len(j.get("files", [])) == 101 and j.get("truncated") is False, (s, len(j.get("files", []))))
    check("file list: the reply carries the torrent's own count and how much was stored",
          j.get("files_count") == 2101 and j.get("stored_total") == 2101, j)
    check("file list: nothing is short when the store matches the torrent", j.get("stored_short") is False, j)
    php("$db->prepare('UPDATE index_hashes SET files_count = 18000 WHERE info_hash = ?')->execute([str_repeat('ab', 20)]);")
    s, j = user.api("index_files&hash=" + "ab" * 20 + "&offset=2000")
    check("file list: a store shorter than the torrent's count says so, on the page that ends it",
          s == 200 and j.get("stored_short") is True and j.get("stored_total") == 2101 and j.get("files_count") == 18000, j)
    s, j = user.api("index_files&hash=" + "ab" * 20 + "&offset=9000")
    check("file list: an offset past the end claims nothing about what was stored",
          s == 200 and j.get("files") == [] and j.get("stored_total") is None and j.get("stored_short") is False, j)
    php("$db->prepare('UPDATE index_hashes SET files_count = 2101 WHERE info_hash = ?')->execute([str_repeat('ab', 20)]);")
    php("$g = userGroupBySlug($db, 'vip');"
        "$p = json_decode($g['permissions'], true); unset($p['index.files_all']);"
        "$db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);"
        "$db->prepare('DELETE FROM index_files WHERE path LIKE ?')->execute(['pack/%']);"
        "$db->prepare('UPDATE index_hashes SET files_count = 1 WHERE info_hash = ?')->execute([str_repeat('ab', 20)]);")
    php("$g = userGroupBySlug($db, 'verified');"
        "$p = json_decode($g['permissions'], true); $p['index.files_all'] = true;"
        "$db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);")

    php("$g = userGroupBySlug($db, 'guest');"
        "$db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode(new stdClass()), (int)$g['id']]);")
    s, j = anon.api("tracker_stats&source=home&stale_ok=1")
    check("home stats blocked once guest loses home.stats", s == 403, (s, j))
    php("$g = userGroupBySlug($db, 'guest');"
        "$db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')"
        "   ->execute([json_encode(['whitelist.view' => true, 'stats.view' => true, 'stats.timeline' => true, 'home.stats' => true]), (int)$g['id']]);")


    WLH = "cd" * 20
    php("$db->prepare('DELETE FROM whitelist WHERE info_hash = ?')->execute(['%s']);"
        "$db->prepare(\"INSERT INTO whitelist (info_hash, name, total_size, files_count, source,"
        " created_at, banned, content_status) VALUES (?, 'Smoke WL Only', 999, 2, 'admin', NOW(), 0, 'none')\")"
        "   ->execute(['%s']);" % (WLH, WLH))

    php("foreach (['member','verified','vip'] as $slug) {"
        "  $g = userGroupBySlug($db, $slug); if (!$g) continue;"
        "  $p = json_decode((string)$g['permissions'], true) ?: []; unset($p['whitelist.view']);"
        "  $db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);"
        "}")
    s, j = user.api("index_info&hash=" + WLH)
    check("whitelist-only hash → 404 without whitelist.view", s == 404, (s, j))
    check("… and the 404 carries no name for it", "Smoke WL Only" not in json.dumps(j), j)
    s, j = user.api("index_files&hash=" + WLH)
    check("… the file list refuses it the same way", s in (403, 404), (s, j))
    s, j = user.api("index_search&search=" + urllib.parse.quote("Smoke WL Only"))
    check("… and the search does not list it",
          s == 200 and not any(r.get("name") == "Smoke WL Only" for r in j.get("rows") or []), (s, j))

    php("setSettings($db, ['search_allow_sl_refresh' => '1', 'search_sl_refresh_seconds' => '10']);")
    s, j = user.api("index_info&hash=" + WLH, "POST", {"op": "refresh", "csrf_token": user.csrf})
    check("… and it cannot be refreshed either (the POST arm is behind the same gate)", s == 404, (s, j))
    scraped = php("$r = $db->prepare('SELECT scraped_at FROM whitelist WHERE info_hash = ?');"
                  "$r->execute(['%s']); echo json_encode($r->fetchColumn());" % WLH)
    check("… and the refusal wrote nothing into the row", json.loads(scraped) in (None, False), scraped)

    php("foreach (['member','verified','vip'] as $slug) {"
        "  $g = userGroupBySlug($db, $slug); if (!$g) continue;"
        "  $p = json_decode((string)$g['permissions'], true) ?: []; $p['whitelist.view'] = true;"
        "  $db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);"
        "}")
    s, j = user.api("index_info&hash=" + WLH)
    check("with whitelist.view the very same hash answers 200", s == 200 and j.get("name") == "Smoke WL Only", (s, j))
    check("… and says it is whitelisted", j.get("whitelisted") is True, j)

    php("$db->prepare('UPDATE whitelist SET banned = 1 WHERE info_hash = ?')->execute(['%s']);" % WLH)
    s, j = user.api("index_info&hash=" + WLH)
    check("a banned whitelist row is a 404 even WITH whitelist.view", s == 404, (s, j))
    php("$db->prepare('DELETE FROM whitelist WHERE info_hash = ?')->execute(['%s']);" % WLH)
    php("setSettings($db, ['search_allow_sl_refresh' => '0']);")


    FAVH = "ab" * 20
    php("setSettings($db, ['fav_enabled' => '1', 'fav_public_enabled' => '1', 'fav_who_enabled' => '1',"
        " 'profiles_enabled' => '1', 'wl_submitter_public' => '1', 'fav_max_per_user' => '500']);"
        "$db->exec('TRUNCATE TABLE user_favourites');"
        "foreach (['member','verified','vip'] as $slug) {"
        "  $g = userGroupBySlug($db, $slug); if (!$g) continue;"
        "  $p = json_decode((string)$g['permissions'], true) ?: [];"
        "  foreach (['favourites.use','favourites.public','favourites.view_others','uploads.public','index.view','index.magnet'] as $perm) $p[$perm] = true;"
        "  $db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);"
        "}")

    s, j = user.api("user_favourites", "POST", {"csrf_token": user.csrf, "op": "add", "hash": FAVH})
    check("a member can favourite a hash", s == 200 and j.get("on") is True, (s, j))
    s, j = user.api("user_favourites", "POST", {"csrf_token": user.csrf, "op": "add", "hash": FAVH})
    check("… twice is idempotent, not an error", s == 200 and j.get("on") is True and j.get("count") == 1, (s, j))
    s, j = user.api("user_favourites")
    check("their own list has it", s == 200 and len(j.get("rows") or []) == 1 and j["own"] is True, (s, j))
    check("… with the name from the catalogue", (j["rows"][0].get("name") or "") == "Smoke Test Torrent", j.get("rows"))
    s, j = user.api("user_favourites&search=" + urllib.parse.quote("nothing like this"))
    check("searching the list filters it", s == 200 and not j.get("rows"), (s, j))
    s, j = user.api("user_favourites&search=" + urllib.parse.quote("smoke/file.bin"))
    check("searching a favourites list matches file names", s == 200 and len(j.get("rows") or []) == 1, (s, j))
    s, j = user.api("user_favourites&files=0&search=" + urllib.parse.quote("smoke/file.bin"))
    check("… and files=0 puts it back to names and hashes only", s == 200 and not j.get("rows"), (s, j))

    php("setSettings($db, ['pm_enabled' => '1', 'pm_live_seconds' => '5', 'pm_typing_enabled' => '1', 'pm_who' => 'all']);"
        "foreach (['member','verified','vip'] as $slug) {"
        "  $g = userGroupBySlug($db, $slug); if (!$g) continue;"
        "  $p = json_decode((string)$g['permissions'], true) ?: [];"
        "  $p['pm.send'] = true; $p['pm.report'] = true;"
        "  $db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);"
        "}"
        "$db->exec('DELETE FROM user_messages'); $db->exec('DELETE FROM message_threads'); $db->exec('DELETE FROM message_typing');"
        "if (!userFindByLogin($db, 'smokepeer')) {"
        "  userCreate($db, getSettings($db), 'smokepeer', 'peer@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');"
        "}"
        "$db->exec(\"UPDATE users SET email_verified = 1 WHERE username = 'smokepeer'\");"
        "userSyncVerifiedGroup($db, (int)$db->query(\"SELECT id FROM users WHERE username = 'smokepeer'\")->fetchColumn());")
    s, j = user.api("user_messages", "POST", {"csrf_token": user.csrf, "op": "send", "to": "smokepeer",
                                              "body": "first line", "format": "bbcode"})
    check("live: a message can be sent", s == 200 and j.get("success"), (s, j))
    s, j = user.api("user_messages&poll=1&with=smokepeer&after=0")
    check("live: the poll returns what is there", s == 200 and len(j.get("rows") or []) == 1, (s, str(j)[:140]))
    last = j["rows"][0]["id"]
    s, j = user.api("user_messages&poll=1&with=smokepeer&after=%d" % last)
    check("live: … and nothing the second time — new rows only", s == 200 and (j.get("rows") or []) == [], (s, str(j)[:140]))
    check("live: the poll carries the typing answer and the read mark", "typing" in j and "read_upto" in j, str(j)[:140])
    s, j = user.api("user_messages", "POST", {"csrf_token": user.csrf, "op": "typing", "with": "smokepeer"})
    check("live: saying you are writing is one cheap write", s == 200 and j.get("typing") is True, (s, j))
    s, j = user.api("user_messages&poll=1&with=smokepeer&after=%d" % last)
    check("live: … and the OTHER side is the one who sees it, not you", j.get("typing") is False, str(j)[:140])
    s, j = user.api("user_messages&poll=1")
    check("inbox poll: two facts and no rows", s == 200 and j.get("inbox") is True
          and "stamp" in j and "unread" in j and "rows" not in j, (s, str(j)[:160]))
    was = j.get("stamp")
    php("$db->exec(\"UPDATE message_threads SET last_message_at = NOW() + INTERVAL 5 MINUTE\");")
    s, j = user.api("user_messages&poll=1")
    check("inbox poll: … and the stamp moves when the newest line does",
          s == 200 and j.get("stamp") != was, (s, str(j)[:160]))
    left = php("echo (int)$db->query(\"SELECT COUNT(*) FROM user_notifications WHERE type = 'pm'\")->fetchColumn();")
    check("a message leaves no notification beside itself", left.strip() == "0", left[:120])
    php("$t = (int)$db->query('SELECT id FROM message_threads ORDER BY id DESC LIMIT 1')->fetchColumn();"
        "$p = (int)userFindByLogin($db, 'smokepeer')['id'];"
        "$db->prepare('INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?,?,?,?)')"
        "->execute([$t, $p, 'from the other side', 'bbcode']);")
    s, j = user.api("user_me")
    check("user_me counts waiting messages, separately from notifications",
          s == 200 and int(j.get("unread_pm") or 0) >= 1, (s, str(j)[:200]))
    notif_before = int(j.get("unread") or 0)
    s, _ = user.api("user_messages&with=smokepeer")
    s, j = user.api("user_me")
    check("… and reading the conversation is what clears it", int(j.get("unread_pm", -1)) == 0, str(j)[:200])
    check("… while the notifications are untouched by it", int(j.get("unread") or 0) == notif_before, str(j)[:200])

    php("setSettings($db, ['pm_live_seconds' => '0', 'pm_typing_enabled' => '0']);")
    s, j = user.api("user_messages&poll=1&with=smokepeer&after=0")
    check("live: with the refresh switched off the poll says so and does nothing", s == 200 and j.get("off") is True, (s, j))

    st, loc = user.hop(user.base + "?action=members")
    check("?action=members redirects to the account page's directory tab",
          st in (301, 302) and loc.endswith("?action=account#members"), (st, loc))

    s, j = user.api("index_search&search=" + urllib.parse.quote("Smoke Test Torrent"))
    row = next((r for r in (j.get("rows") or []) if r.get("info_hash") == FAVH), None)
    check("the search result is marked as a favourite", row is not None and row.get("fav") is True, (s, row))

    s, j = anon.api("user_favourites&user=smokeuser")
    check("anonymous asking for a list gets 404, the same as a nonexistent name", s == 404, (s, j))
    s, j = anon.api("user_favourites&user=" + urllib.parse.quote("nobodyatall"))
    check("… and so does a name nobody has", s == 404, (s, j))

    php("$db->exec(\"UPDATE users SET fav_public = 0, fav_listed = 0 WHERE username = 'smokeuser'\");")
    other = Client()
    other.page("login")
    php("$r = userCreate($db, getSettings($db), 'smokepeer', 'peer@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');"
        "$db->exec(\"UPDATE users SET email_verified = 1 WHERE username = 'smokepeer'\");"
        "userSyncVerifiedGroup($db, (int)$db->query(\"SELECT id FROM users WHERE username = 'smokepeer'\")->fetchColumn());")
    s, j = other.api("user_login", "POST", {"csrf_token": other.csrf, "login": "smokepeer", "password": "Kwiat-Lampa-7!"})
    check("a second member can sign in", s == 200 and j.get("success"), (s, j))
    s, j = other.api("user_favourites&user=smokeuser")
    check("a private list is 404 to somebody else", s == 404, (s, j))
    php("$db->exec(\"UPDATE users SET fav_public = 1 WHERE username = 'smokeuser'\");")
    s, j = other.api("user_favourites&user=smokeuser")
    check("… and 200 once it is public — so the check above was about the flag", s == 200 and len(j.get("rows") or []) == 1, (s, j))
    check("… and the reply says it is not theirs", j.get("own") is False, j)

    s, j = other.api("hash_favourites&hash=" + FAVH)
    check("who-has-this: fav_listed = 0 leaves them out of the rows", s == 200 and not j.get("rows"), (s, j))
    check("… AND out of the total", j.get("total") == 0, j)
    php("$db->exec(\"UPDATE users SET fav_listed = 1 WHERE username = 'smokeuser'\");")
    s, j = other.api("hash_favourites&hash=" + FAVH)
    check("… and both come back when they allow it", s == 200 and j.get("total") == 1
          and [r["username"] for r in j["rows"]] == ["smokeuser"], (s, j))
    check("… and no timestamp travels with a name", "created_at" not in json.dumps(j), j)

    php("foreach (['member','verified','vip'] as $slug) {"
        "  $g = userGroupBySlug($db, $slug); if (!$g) continue;"
        "  $p = json_decode((string)$g['permissions'], true) ?: []; unset($p['favourites.public']);"
        "  $db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);"
        "}")
    s, j = other.api("hash_favourites&hash=" + FAVH)
    check("losing favourites.public takes them off the list even with the checkbox still ticked",
          s == 200 and j.get("total") == 0, (s, j))
    s, j = other.api("user_favourites&user=smokeuser")
    check("… and their profile list turns back into a 404", s == 404, (s, j))
    php("foreach (['member','verified','vip'] as $slug) {"
        "  $g = userGroupBySlug($db, $slug); if (!$g) continue;"
        "  $p = json_decode((string)$g['permissions'], true) ?: []; $p['favourites.public'] = true;"
        "  $db->prepare('UPDATE user_groups SET permissions = ? WHERE id = ?')->execute([json_encode($p), (int)$g['id']]);"
        "}")

    php("setSettings($db, ['fav_enabled' => '0']);")
    s, j = user.api("user_favourites")
    check("with favourites off the endpoint is a 404", s == 404, (s, j))
    s, j = user.api("user_favourites", "POST", {"csrf_token": user.csrf, "op": "add", "hash": FAVH})
    check("… and so is the toggle", s == 404, (s, j))
    php("setSettings($db, ['fav_enabled' => '1']);")

    php("setSettings($db, ['fav_public_enabled' => '0']);")
    s, j = user.api("user_privacy")
    check("the flag is still remembered while the site setting is off", s == 200 and j.get("fav_public") is True, (s, j))
    check("… but the page is told it currently means nothing", j.get("may_publish") is False, j)
    php("setSettings($db, ['fav_public_enabled' => '1']);")
    s, j = user.api("user_privacy", "POST", {"csrf_token": user.csrf, "fav_public": 0})
    check("a member can turn their own list private", s == 200 and j.get("fav_public") is False, (s, j))

    php("setSettings($db, ['fav_enabled' => '0', 'fav_public_enabled' => '0', 'fav_who_enabled' => '0',"
        " 'profiles_enabled' => '0', 'wl_submitter_public' => '0']);"
        "$db->exec('TRUNCATE TABLE user_favourites');"
        "$db->exec(\"DELETE FROM users WHERE username = 'smokepeer'\");")


    s, j = user.api("user_logout", "POST", {"csrf_token": user.csrf})
    check("logout ok", s == 200 and j.get("success"), (s, j))
    s, j = user.api("user_me")
    check("user_me after logout → 401", s == 401, (s, j))

    api = Client()
    s, j = api.api("v1/users/lookup", "POST", {"login": "smokeuser"}, bearer=keys["us"])
    check("v1 lookup finds the user", s == 200 and j.get("found") and j["user"]["username"] == "smokeuser", (s, j))
    s, j = api.api("v1/users/grant", "POST", {"login": "smokeuser", "group": "vip", "duration": "7d", "note": "order #1"}, bearer=keys["us"])
    check("v1 grant keeps a permanent vip permanent", s == 200 and j.get("ok") and j["expires_at"] is None, (s, j))
    s, j = api.api("v1/users/grant", "POST", {"login": "smokeuser", "group": "vip", "until": "2027-01-01"}, bearer=keys["us"])
    check("v1 grant refuses to shorten a permanent membership without force",
          s == 409 and j.get("error") == "would_shorten_permanent", (s, j))
    s, j = api.api("v1/users/grant", "POST", {"login": "smokeuser", "group": "vip", "until": "2027-01-01", "force": True}, bearer=keys["us"])
    check("v1 grant with 'until' and force sets a timed expiry", s == 200 and j.get("ok") and j["expires_at"] == "2027-01-01 23:59:59", (s, j))
    s, j = api.api("v1/users/grant", "POST", {"login": "smokeuser", "group": "vip", "duration": "7d"}, bearer=keys["us"])
    check("v1 duration grant extends the timed expiry", s == 200 and j.get("ok") and j["expires_at"] and j["expires_at"].startswith("2027-01-08"), (s, j))
    s, j = api.api("v1/users/provision", "POST", {"username": "smokebuyer", "group": "vip", "duration": "1d"}, bearer=keys["us"])
    check("v1 provision creates a user + grant", s == 200 and j.get("ok") and j.get("password") and j["grant"]["group"] == "vip", (s, j))
    s, j = api.api("v1/users/revoke", "POST", {"login": "smokebuyer", "group": "vip"}, bearer=keys["us"])
    check("v1 revoke works", s == 200 and j.get("ok") and j.get("removed"), (s, j))
    s, j = api.api("v1/users/lookup", "POST", {"login": "x"}, bearer=keys["wl"])
    check("whitelist-scope key gets 403 on users endpoints (no ban)", s == 403, (s, j))

    s, j = api.api("v1/federation/ping", bearer=keys["fed"])
    check("federation ping", s == 200 and j.get("ok") and j["node"] == "smoke-node" and j["exportable_rows"] == 1, (s, j))
    s, j = api.api("v1/federation/export", "POST", {"since": 0, "limit": 10, "files": True, "gzip": False}, bearer=keys["fed"])
    check("federation export returns the row + files + cursor", s == 200 and j.get("ok") and len(j["rows"]) == 1
          and j["rows"][0]["h"] == "ab" * 20 and j["rows"][0]["files"][0][0] == "smoke/file.bin"
          and j["next"]["after"] == "ab" * 20 and j["has_more"] is False, (s, j))
    s, j = api.api("v1/federation/export", "POST", {"since": 0}, bearer=keys["wl"])
    check("whitelist-scope key gets 403 on federation export", s == 403, (s, j))
    s, j = api.api("v1/whitelist/ping", bearer=keys["fed"])
    check("federation-scope key gets 403 on whitelist endpoints", s == 403, (s, j))
    s, j = api.api("v1/whitelist/ping", bearer=keys["wl"])
    check("whitelist ping still works for the whitelist scope", s == 200 and j.get("ok"), (s, j))

    s, j = api.api("v1/auth/login", "POST", {"external_id": "1"}, bearer=keys["us"])
    check("the bridge answers 503 while it is switched off", s == 503 and j.get("error") == "bridge_disabled", (s, j))

    php("setSettings($db, ['auth_bridge_enabled' => '1', 'auth_bridge_create' => '1',"
        " 'auth_bridge_merge' => 'none', 'auth_bridge_ttl' => '120',"
        " 'auth_bridge_return_url' => 'https://forum.example.org/auth/tracker',"
        " 'auth_bridge_login_url' => 'https://forum.example.org/login']);")

    s, j = api.api("v1/auth/login", "POST", {"external_id": "forum-1", "username": "Smoke Forum"}, bearer=keys["us"])
    check("v1 auth login makes the account and mints a ticket",
          s == 200 and j.get("ok") and j.get("created") is True and j.get("handoff", {}).get("url"), (s, j))
    handoff = j.get("handoff", {}).get("url", "")
    bridged_name = j.get("user", {}).get("username", "")
    check("… and the ticket url points at ?action=bridge", "action=bridge" in handoff, handoff)

    s, j = api.api("v1/auth/login", "POST", {"external_id": "forum-2"}, bearer=keys["wl"])
    check("a whitelist-scope key cannot sign anybody in", s == 403, (s, j))

    bru = Client()
    bru.base = handoff.split("?", 1)[0]
    s, loc = bru.hop(handoff)
    check("following the ticket redirects", s in (301, 302) and loc, (s, loc))
    check("… and not back to the login page", "bridge=failed" not in loc, loc)
    s, j = bru.api("user_me")
    check("… and the visitor is now signed in as the bridged account",
          s == 200 and j.get("user", {}).get("username") == bridged_name, (s, j, bridged_name))

    two = Client()
    two.base = bru.base
    s, loc = two.hop(handoff)
    check("the same ticket cannot be spent a second time", "bridge=failed" in loc, (s, loc))

    s, j = api.api("v1/auth/status", "POST", {"external_id": "forum-1"}, bearer=keys["us"])
    check("v1 auth status reports the link", s == 200 and j.get("linked") is True
          and j.get("provider") == "smoke-users" and j.get("logged_out_at") is None, (s, j))

    s, loc = bru.hop(bru.base + "?action=bridge_out")
    check("continue-to-the-forum redirects to the configured address",
          s in (301, 302) and loc.startswith("https://forum.example.org/auth/tracker") and "thx_token=" in loc, (s, loc))
    out_token = loc.split("thx_token=", 1)[1].split("&")[0] if "thx_token=" in loc else ""
    s, j = api.api("v1/auth/verify", "POST", {"token": out_token}, bearer=keys["fed"])
    check("a key without that right cannot redeem that token", s == 403 and not j.get("ok"), (s, j))
    s, theirs = bru.hop(bru.base + "?action=bridge_out")
    s, j = api.api("v1/auth/verify", "POST", {"token": theirs.split("thx_token=", 1)[1].split("&")[0]}, bearer=keys["other"])
    check("another partner's key cannot either", s == 403 and j.get("error") == "invalid_token" and "user" not in j, (s, j))
    s, j = api.api("v1/auth/verify", "POST", {"token": out_token}, bearer=keys["us"])
    check("the forum's own key redeems it and learns who it is",
          s == 200 and j.get("ok") and j.get("user", {}).get("username") == bridged_name
          and j.get("external_id") == "forum-1", (s, j))
    s, j = api.api("v1/auth/verify", "POST", {"token": out_token}, bearer=keys["us"])
    check("… and not twice", s == 403 and j.get("error") == "invalid_token", (s, j))

    s, j = api.api("v1/auth/logout", "POST", {"external_id": "forum-1"}, bearer=keys["us"])
    check("v1 auth logout finds the link", s == 200 and j.get("ok") and j.get("found") is True, (s, j))
    s, j = bru.api("user_me")
    check("… and the bridged session here has ended", s == 401, (s, j))
    s, j = api.api("v1/auth/logout", "POST", {"external_id": "never-here"}, bearer=keys["us"])
    check("signing out somebody who never came is not an error", s == 200 and j.get("found") is False, (s, j))

    php("userCreate($db, getSettings($db), 'smokeplain', 'smokeplain@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');")
    s, j = api.api("v1/auth/merge", "POST", {"external_id": "forum-9"}, bearer=keys["us"])
    check("merge refuses to guess which account is meant", s == 422, (s, j))
    s, j = api.api("v1/auth/merge", "POST", {"external_id": "forum-9", "login": "smokeplain"}, bearer=keys["us"])
    check("merge links an existing account", s == 200 and j.get("linked") is True
          and j.get("user", {}).get("username") == "smokeplain", (s, j))
    s, j = api.api("v1/auth/merge", "POST", {"external_id": "forum-10", "login": "smokeplain"}, bearer=keys["us"])
    check("… and refuses a second forum user reaching for the same account",
          s == 409 and j.get("error") == "account_linked_elsewhere", (s, j))
    s, j = api.api("v1/auth/merge", "POST", {"external_id": "forum-9", "unlink": True}, bearer=keys["us"])
    check("unlinking works and leaves the account alone", s == 200 and j.get("linked") is False, (s, j))
    s, j = api.api("v1/users/lookup", "POST", {"login": "smokeplain"}, bearer=keys["us"])
    check("… the account really is still there", s == 200 and j.get("found") is True, (s, j))

    s, html = Client().page("login")
    check("the login page offers the forum", "forum.example.org/login" in html, html[:200])
    s, html = anon.page("login&bridge=failed")
    check("… and a spent ticket lands on a sentence about it", "expired" in html or "wygas" in html)

    php("setSettings($db, ['auth_bridge_enabled' => '0', 'auth_bridge_return_url' => '',"
        " 'auth_bridge_login_url' => '']);"
        "$db->exec('DELETE FROM user_identities'); $db->exec('DELETE FROM auth_handoffs');"
        "$db->exec(\"DELETE FROM users WHERE username LIKE 'SmokeForum%'\");")
    s, j = api.api("v1/auth/status", "POST", {"external_id": "forum-1"}, bearer=keys["us"])
    check("switching the bridge off closes every auth endpoint again", s == 503, (s, j))


    php("setSettings($db, ['user_2fa_enabled' => '1', 'user_2fa_required' => 'off']);"
        "$db->exec(\"DELETE FROM user_twofa WHERE user_id IN (SELECT id FROM users WHERE username = 'smokeuser')\");")
    tfa = Client()
    tfa.page("login")
    s, j = tfa.api("user_login", "POST", {"csrf_token": tfa.csrf, "login": "smokeuser", "password": "Kwiat-Lampa-7!"})
    check("2fa: a member with no second factor signs in with the password alone", s == 200 and j.get("success"), (s, j))
    s, j = tfa.api("user_2fa")
    check("2fa: the account reports it as off", s == 200 and j.get("enabled") is False and j.get("feature") is True, (s, j))
    s, j = tfa.api("user_2fa", "POST", {"csrf_token": tfa.csrf, "op": "begin", "current_password": "wrong"})
    check("2fa: setting one up costs the password", s == 403, (s, j))
    s, j = tfa.api("user_2fa", "POST", {"csrf_token": tfa.csrf, "op": "begin", "current_password": "Kwiat-Lampa-7!"})
    check("2fa: with the password it hands over a secret and a QR", s == 200 and j.get("secret") and j.get("qr"), (s, str(j)[:120]))
    secret = j["secret"]
    s, j = tfa.api("user_2fa", "POST", {"csrf_token": tfa.csrf, "op": "confirm", "code": "000000"})
    check("2fa: a wrong code does not confirm it", s == 400, (s, j))
    code = php("echo twofaCodeAt('%s', time());" % secret)
    s, j = tfa.api("user_2fa", "POST", {"csrf_token": tfa.csrf, "op": "confirm", "code": code})
    check("2fa: the right code turns it on and returns the recovery codes",
          s == 200 and len(j.get("recovery") or []) >= 8, (s, str(j)[:120]))
    recovery = j["recovery"]
    def fresh_code():
        php("$db->exec(\"UPDATE user_twofa SET last_step = NULL WHERE user_id IN"
            " (SELECT id FROM users WHERE username = 'smokeuser')\");")
        return php("echo twofaCodeAt('%s', time());" % secret)

    two = Client()
    two.page("login")
    s, j = two.api("user_login", "POST", {"csrf_token": two.csrf, "login": "smokeuser", "password": "Kwiat-Lampa-7!"})
    check("2fa: the password alone is no longer a sign-in", s == 401 and j.get("twofa") is True, (s, j))
    s, j = two.api("user_me")
    check("2fa: … and nothing was opened by that attempt", s == 401, (s, j))
    two.page("login")
    s, j = two.api("user_login", "POST", {"csrf_token": two.csrf, "login": "smokeuser", "password": "Kwiat-Lampa-7!", "code": "000000"})
    check("2fa: a wrong code is refused, and says it was the code", s == 401 and j.get("error") == "twofa_invalid", (s, j))
    two.page("login")
    code2 = fresh_code()
    s, j = two.api("user_login", "POST", {"csrf_token": two.csrf, "login": "smokeuser", "password": "Kwiat-Lampa-7!", "code": code2})
    check("2fa: the password and the code together sign in", s == 200 and j.get("success"), (s, j))
    three = Client()
    three.page("login")
    s, j = three.api("user_login", "POST", {"csrf_token": three.csrf, "login": "smokeuser", "password": "Kwiat-Lampa-7!", "code": code2})
    check("2fa: the same code cannot be used twice", s == 401 and j.get("error") == "twofa_invalid", (s, j))
    three.page("login")
    s, j = three.api("user_login", "POST", {"csrf_token": three.csrf, "login": "smokeuser", "password": "Kwiat-Lampa-7!", "code": recovery[0]})
    check("2fa: a recovery code signs in instead", s == 200 and j.get("success"), (s, j))

    s, j = three.api("user_sessions")
    check("sessions: the list is readable", s == 200 and isinstance(j.get("sessions"), list), (s, str(j)[:120]))
    before = j.get("count", 0)
    s, j = three.api("user_sessions", "POST", {"csrf_token": three.csrf, "op": "others", "current_password": "wrong"})
    check("sessions: ending them costs the password", s == 403, (s, j))
    s, j = three.api("user_sessions", "POST", {"csrf_token": three.csrf, "op": "others", "current_password": "Kwiat-Lampa-7!"})
    check("sessions: with the password, the others end", s == 200 and j.get("success"), (s, j))
    s, j = two.api("user_me")
    check("sessions: the other browser is signed out, cookie or no cookie", s == 401, (s, j))
    s, j = three.api("user_me")
    check("sessions: and the browser that asked for it is still signed in", s == 200 and j.get("success"), (s, j))

    four = Client()
    four.page("login")
    code3 = fresh_code()
    s, j = four.api("user_login", "POST", {"csrf_token": four.csrf, "login": "smokeuser", "password": "Kwiat-Lampa-7!", "code": code3})
    check("a second browser signs in again", s == 200 and j.get("success"), (s, j))
    s, j = four.api("user_update", "POST", {"csrf_token": four.csrf, "current_password": "Kwiat-Lampa-7!",
                                            "new_password": "Rower-Latarnia-5!"})
    check("the password can be changed", s == 200 and j.get("success"), (s, j))
    s, j = three.api("user_me")
    check("… and every other session ends with it", s == 401, (s, j))

    s, j = four.api("user_update", "POST", {"csrf_token": four.csrf, "current_password": "Rower-Latarnia-5!",
                                            "new_password": "Kwiat-Lampa-7!"})
    check("… and back again, so the rest of this file still knows the password", s == 200 and j.get("success"), (s, j))
    php("setSettings($db, ['user_2fa_enabled' => '0', 'user_2fa_required' => 'off']);"
        "$db->exec(\"DELETE FROM user_twofa WHERE user_id IN (SELECT id FROM users WHERE username = 'smokeuser')\");")
    s, j = four.api("user_2fa")
    check("2fa: with the feature switched off the endpoint answers as though it did not exist", s == 404, (s, j))

    php("setSettings($db, ['users_enabled' => '0']);")
    s, j = anon.api("index_search&search=smoke")
    check("users off → search endpoint disabled", s == 400, (s, j))
    s, j = anon.api("tracker_stats&source=home&stale_ok=1")
    check("users off → stats permission gate is gone (legacy)",
          j.get("error") != "Tracker statistics are not available for your account", (s, j))
    s, html = anon.page("login")
    check("users off → login action falls back to home", s == 200 and 'id="login-form"' not in html)

    php("setSettings($db, ['users_enabled' => '0', 'fed_enabled' => '0', 'fed_export_enabled' => '0', 'api_enabled' => '0', 'index_enabled' => '0']);"
        "$db->exec(\"DELETE FROM api_clients WHERE label LIKE 'smoke%'\");")

    return 1 if FAILS else 0


if __name__ == "__main__":
    sys.exit(main())
