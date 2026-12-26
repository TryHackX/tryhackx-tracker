"""Saving Settings: only what was changed, never over somebody else's change, and with the truth about the result.  python tests/run.py settings_save"""
import json
import re

import _lib
from _lib import change, check, rows, settings, value
from _settings_form import Form

_lib.guard()
_lib.keep_settings()
owner = _lib.Browser(_lib.site()).sign_in()
stored = lambda name: value("SELECT value FROM settings WHERE `key` = ?", name)
table = lambda: {r["key"]: r["value"] for r in rows("SELECT `key`, `value` FROM settings")}


page = owner.page("?action=settings")[1]
marks = json.loads(re.search(r'id="settings-marks"[^>]*>(.*?)</script>', page, re.S).group(1))
form = Form(page).fields
save = lambda body, **more: owner.post("admin/save_settings", {**body, **more})
check("the page carries its fields and a mark of each stored value", len(form) > 400 and len(marks) > 400, (len(form), len(marks)))
secret = [k for k in marks if re.search(r"secret|password|_key$|token", k)]
check("a secret has no mark: a mark would let somebody check a guess", secret == [] and not [k for k, f in form.items() if f["secret"] and k in marks], secret)

before = table()
code, answer = save({k: f["value"] or "" for k, f in form.items() if not f["secret"] and k in marks}, seen=marks)
moved = {k: (before.get(k), v) for k, v in table().items() if before.get(k) != v}
check("the whole page saved as it came changes nothing, and nobody is asked for a password", code == 200 and answer.get("success") and moved == {}, (code, str(answer)[:300], dict(list(moved.items())[:6])))
code, answer = save({"site_name": before["site_name"]})
check("a value that is stored already is no change", code == 200 and answer.get("unchanged") is True, (code, answer))
code, answer = save({"no_such_setting": "1"})
check("… and a name the panel does not know is no setting", code == 400, (code, answer))

settings(net_limit_pps="77000")
code, answer = save({"site_name": "Another name"}, seen=marks)
check("a page opened earlier does not put back what was changed elsewhere since", code == 200 and stored("net_limit_pps") == "77000" and stored("site_name") == "Another name", (code, answer))
code, answer = save({"site_name": "Mine", "items_per_page": "30"}, seen=marks)
check("the same setting changed in both: a question with the present value, and nothing is saved", code == 409 and answer.get("code") == "changed"
      and answer.get("changed") == {"site_name": "Another name"} and stored("items_per_page") != "30", (code, answer))
code, answer = save({"site_name": "Mine", "items_per_page": "30"}, seen=marks, overwrite=True)
check("… answered with yes, it is saved, and the page gets the new marks", code == 200 and stored("site_name") == "Mine" and stored("items_per_page") == "30"
      and set(answer.get("seen", {})) == {"site_name", "items_per_page"} and answer["seen"]["site_name"] != marks["site_name"], (code, answer))
code, answer = save({"site_name": "Mine again"}, seen={"site_name": answer["seen"]["site_name"]})
check("… with which the next save goes through", code == 200 and stored("site_name") == "Mine again", (code, answer))
change("DELETE FROM settings WHERE `key` = 'index_block_minor'")
code, answer = save({"index_block_minor": "one\ntwo"}, seen={})
check("a setting that had no row yet is saved without a question", code == 200 and stored("index_block_minor") == "one\ntwo", (code, answer))
code, answer = save({"index_block_minor": "three"}, seen={})
check("… and asked about when somebody has given it one since", code == 409 and stored("index_block_minor") == "one\ntwo", (code, answer))

before = table()
WRONG = {"site_url": "javascript:alert(1)", "announce_url": "tracker.example.org", "announce_url_https": "udp://a.example.org/announce", "tracker_stats_url": "ftp://a/b", "github_url": "javascript:1",
         "csp_extra_hosts": "not a host!", "users_email_allow": "@@@", "tracker_mode": "open", "captcha_provider": "none-of-them", "trusted_proxy_ips": "10.0.0.0/2", "site_timezone": "Mars/Base",
         "client_proto_header": "a b", "admin_login_path": "x" * 65, "tuner_loss_targets": "http://a b|c", "index_block_words": "\n".join("word%04d" % i for i in range(500)),
         "index_files_skip_words": " ".join("word%04d" % i for i in range(500)), "backup_schedule": "[1", "users_default_group": "999999", "whitelist_submit_mode": "some"}
wrong = {}
for name, given in WRONG.items():
    code, answer = save({"footer_start_year": "2011", name: given})
    if code != 400 or answer.get("field") != name or not answer.get("error"):
        wrong[name] = (code, answer)
check("each refused value names its field", wrong == {}, wrong)
check("… and nothing sent with it is saved", table() == before, {k: v for k, v in table().items() if before.get(k) != v})

EMPTY_IS_AN_ANSWER = {"wl_probe_max_batch", "meta_worker_concurrency", "meta_max_files", "ot_udp_workers", "ot_nice", "ot_cpu_weight", "ot_limit_nofile", "ot_cluster_port_base", "api_rate_limit_bytes_day"}
numbers = {k: f for k, f in form.items() if f["type"] == "number"}
odd, names = {}, list(numbers)
groups = [names[i:i + 25] for i in range(0, len(names), 25)]
while groups:
    group = groups.pop()
    code, answer = save({name: "" for name in group}, confirm_password=_lib.ADMIN_PASS)
    if code != 200 and len(group) > 1:
        groups += [[name] for name in group]
        continue
    now = table()
    for name in group:
        f, v = numbers[name], now.get(name)
        fits = re.fullmatch(r"-?\d+(\.\d+)?", v or "") and (f["min"] is None or float(v) >= float(f["min"])) and (f["max"] is None or float(v) <= float(f["max"]))
        if not (fits or (code == 400 and answer.get("field")) or (v in ("", None) and name in EMPTY_IS_AN_ANSWER)):
            odd[name] = (code, v, f["min"], f["max"])
check("every one of the %d number fields left empty is stored as a number within its limits, or refused with its name" % len(numbers), len(numbers) > 200 and odd == {}, '\n'.join('%s %s' % x for x in odd.items()))

code, answer = save({"captcha_threshold": "0", "users_reserved_names": "root\nżółw!!\nstaff\nx"})
given = answer.get("adjusted", {})
check("the answer says what was stored otherwise than typed", code == 200 and given.get("captcha_threshold", {}).get("value") == stored("captcha_threshold") == "1", (code, answer))
check("… and which entries of a list were left out", given.get("users_reserved_names") == {"value": "root\nstaff", "left_out": ["żółw!!", "x"]} and stored("users_reserved_names") == "root\nstaff", given)
code, answer = save({"captcha_threshold": "6"})
check("… and says nothing of the kind when all went in as typed", code == 200 and "adjusted" not in answer, answer)
settings(site_url="https://old.example.org", mail_from_email="noreply@old.example.org", site_email="contact@old.example.org")
code, answer = save({"site_url": "https://new.example.com"}, confirm_password=_lib.ADMIN_PASS)
check("a new address of the site is saved with the old sender, and the answer warns about it", code == 200 and stored("site_url") == "https://new.example.com"
      and "noreply@old.example.org" in answer.get("warning", ""), (code, answer))

settings(meta_order_mode="mix", meta_order_mix_newest="40", meta_order_mix_seeders="30", meta_order_mix_oldest="20", meta_order_mix_random="10")
shares = lambda: {k: v for k, v in table().items() if k.startswith("meta_order_mix_")}
was = shares()
one = next(iter(was))
code, answer = save({one: str(int(was[one]) + 5)})
now = {k: int(v) for k, v in shares().items()}
check("one share of the queue changed alone keeps the others", code == 200 and now[one] > int(was[one]) and sum(now.values()) == 100 and all(abs(now[k] - int(v)) <= 5 for k, v in was.items()), (was, now, answer))

settings(trusted_proxy_ips="10.0.0.1")
code, answer = save({"trusted_proxy_ips": " 10.0.0.1 "})
check("a password is not asked for over a space", code == 200 and not answer.get("reauth_required"), (code, answer))
code, answer = save({"trusted_proxy_ips": "10.0.0.2", "site_name": "With a proxy"})
check("… but over a proxy it is, and until then nothing is saved", code == 403 and answer.get("reauth_required") and answer.get("reauth_keys") == ["trusted_proxy_ips"]
      and stored("site_name") != "With a proxy", (code, answer))
code, answer = save({"trusted_proxy_ips": "10.0.0.2", "site_name": "With a proxy"}, confirm_password=_lib.ADMIN_PASS)
check("… after which all of it is", code == 200 and stored("trusted_proxy_ips") == "10.0.0.2" and stored("site_name") == "With a proxy", (code, answer))

settings(footer_start_year="2020", site_name="Before")
change("DROP TRIGGER IF EXISTS refuse_one")
change("CREATE TRIGGER refuse_one BEFORE UPDATE ON settings FOR EACH ROW BEGIN IF NEW.`key` = 'footer_start_year' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'the disk is full'; END IF; END")
code, answer = save({"site_name": "Half", "items_per_page": "77", "footer_start_year": "2012"})
change("DROP TRIGGER refuse_one")
check("a save that breaks in the middle leaves none of its settings behind", not answer.get("success") and stored("site_name") == "Before" and stored("items_per_page") != "77", (code, answer, stored("site_name")))

check("the three limits of deleting a report are gone", not [k for k in table() if k.startswith(("delete_captcha", "delete_lockout"))] and "delete_lockout" not in page)
code, answer = owner.post("admin/delete_permanently", {"id": 1})
check("… and the deletion itself still asks for the password", code == 400 and "password" in answer.get("error", ""), (code, answer))

settings(items_per_page="0")
codes = [owner.call("admin/" + name)[0] for name in ("fetch_reports", "fetch_appeals")]
check("nought rows on a page, stored by hand, does not break the lists of reports and appeals", codes == [200, 200], codes)
_lib.finish()
