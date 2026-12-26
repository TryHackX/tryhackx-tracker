"""Headings one can walk by: one of the first level on every page, no level jumped over, and a window's title starts its own.  python tests/run.py heading_levels      Needs Playwright with its Chromium."""
import _lib
from _lib import account, change, check, settings

_lib.guard()
_lib.keep_settings()
settings(users_enabled="1", default_language="en", users_registration_enabled="1", index_enabled="1", index_search_enabled="1", tags_enabled="1", profiles_enabled="1", directory_enabled="1", favourites_enabled="1", lists_enabled="1",
         pm_enabled="1", friends_enabled="1", comments_enabled="1", shout_enabled="1", shout_nav="1", sounds_enabled="1", images_enabled="1", whitelist_submit_mode="public", whitelist_public_enabled="1", tracker_stats_enabled="1",
         transparency_enabled="1", content_reports_enabled="1", api_enabled="1", profile_bio_enabled="1", emotes_page_enabled="1", user_2fa_enabled="1", rep_enabled="1")
site = _lib.site()
ann = account("hd_ann")
H = "4d" * 20
change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, last_seen, last_seeders) VALUES (?, 'Headings', 'done', NOW(), NOW(), 3)", H)
_lib.catalogue()

LEVELS = """() => {
    const window_ = '.modal, dialog, [role=dialog], .files-overlay', level = (h) => Number(h.getAttribute('aria-level') || h.tagName.slice(1)), bad = [];
    const name = (h) => h.tagName.toLowerCase() + ' "' + h.textContent.trim().replace(/\\s+/g, ' ').slice(0, 40) + '"';
    const all = [...document.querySelectorAll('h1, h2, h3, h4, h5, h6, [role=heading]')].filter((h) => !h.closest('.rt, .rt-body, .d-none, [data-no-right]'));
    const walk = (list, first, where) => list.reduce((was, h, i) => {
        const now = level(h);
        if (i ? now > was + 1 : now !== first) bad.push(where + (i ? ': after h' + was + ' ' : ': begins with ') + name(h));
        return now;
    }, 0);
    const page = all.filter((h) => !h.closest(window_)), one = page.filter((h) => level(h) === 1);
    if (one.length !== 1) bad.push(one.length + ' headings of the first level');
    walk(page, 1, 'the page');
    walk(page.filter((h) => h.checkVisibility()), 1, 'what is seen of it');
    new Set(all.map((h) => h.closest(window_)).filter(Boolean)).forEach((w) => walk(all.filter((h) => h.closest(window_) === w), 2, 'the window ' + (w.id || w.className)));
    return [all.length, bad];
}"""
SITE = ["home", "search", "search&hash=" + H, "stats", "whitelist", "report", "status", "tags", "transparency", "info", "tos", "apidocs", "shoutbox", "u&name=hd_ann", "members", "emotes", "nothing-like-this"]
PANEL = ["admin", "admin-whitelist", "admin-index", "admin-traffic", "admin-users", "admin-moderation", "admin-images", "admin-tags", "admin-backups", "admin-audit", "admin-state", "settings"]
told = 0
for who, words, pages in (("a visitor", _lib.Browser(site), SITE + ["login", "register", "reset", "unsubscribe", "verify"]), ("a member", _lib.Browser(site).member("hd_ann"), SITE + ["account"]), ("the owner", _lib.Browser(site).sign_in(), PANEL)):
    page = _lib.window(words)
    if page is None:
        _lib.skip("the headings in a browser", "Playwright is not installed")
        _lib.finish()
    wrong = {}
    for one in pages:
        page.goto(site + "?action=" + one)
        page.wait_for_timeout(500)
        count, bad = page.evaluate(LEVELS)
        told += count
        if bad:
            wrong[one] = bad[:4]
    check("%s: every page has one h1 and jumps over no level, its windows too" % who, wrong == {}, wrong)
    if who == "the owner":
        page.evaluate("AdminCommon.confirmAction('Sure?', 'A question'), AdminCommon.promptModal && AdminCommon.promptModal('A name', 'Type it'), 0")
        page.wait_for_timeout(500)
        check("… and the windows a script makes", page.evaluate(LEVELS)[1] == [], page.evaluate(LEVELS)[1])
    page.close()
check("there were headings to look at", told > 200, told)
_lib.finish()
