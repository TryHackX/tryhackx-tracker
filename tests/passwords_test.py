"""New passwords: the browser and the server say the same, the eye, the settings.  python tests/run.py passwords"""
import json
import os
import re
import shutil
import subprocess

import _lib
from _lib import MEMBER_PASS, ROOT, account, change, check, php, settings, value

_lib.guard()
_lib.keep_settings()
settings(users_enabled="1", users_registration_enabled="1", users_require_email_verify="0", user_2fa_enabled="1", default_language="pl", rate_limit_user_register="0",
         rate_limit_user_register_try="0", password_min_length="8", password_rules="lower,upper,digit,special,guessable")
site = _lib.site()

SAMPLES = [("Zk7!mota-lwica", "bob", ""), ("short1!A", "bob", ""), ("Sh1!", "bob", ""), ("Password1!", "bob", ""), ("P4ssw0rd!2026", "bob", ""), ("QWErty123!", "bob", ""), ("!!Dragon!!77", "bob", ""),
           ("Kasia1990!x", "kasia", ""), ("xX_K4sia_Xx9", "kasia", ""), ("Nowak-77-Zz", "ola", "nowak@example.org"), ("Bob!2026aaA", "bob", ""), ("b0b!Zz", "bob", ""), ("alllower1!", "bob", ""), ("ALLUPPER1!", "bob", ""),
           ("NoDigits!!", "bob", ""), ("NoSpecial11", "bob", ""), ("Zażółć-gęślą1", "bob", ""), ("ąąąąA1!", "bob", ""), ("😀😀😀😀A1!z", "bob", ""), (" Aa1 padded ", "bob", ""), ("A1!" + "x" * 197, "bob", ""), ("A1!" + "x" * 198, "bob", ""),
           ("", "bob", ""), ("Iloveyou!1", "", ""), ("Sunsh1ne-Sunsh1ne", "bob", ""), ("Trustno1!!", "bob", ""), ("Mój-Dom-1", "mój", "")]
server = json.loads(php("require_once 'includes/passwords.php'; echo json_encode(array_map(fn($s) => passwordIssues($s[0], [], [$s[1], $s[2]]), $data));", SAMPLES))
check("popular ones, dressed up ones and ones with the name are told apart", server[0] == [] and server[3] == ["common"] and server[4] == ["common"] and server[7] == ["name"]
      and server[8] == ["name"] and server[9] == ["name"] and server[2] == ["length"], server)
if shutil.which("node"):
    script = """
const fs = require('fs'); globalThis.window = {}; const nothing = () => {};
globalThis.document = { readyState: 'complete', querySelectorAll: () => [], addEventListener: nothing }; window.addEventListener = nothing;
eval(fs.readFileSync(process.argv[2], 'utf8'));
const list = new Set(fs.readFileSync(process.argv[3], 'utf8').split('\\n').filter(Boolean)), { hasName, isPopular } = window.Passwords.judge;
process.stdout.write(JSON.stringify(JSON.parse(fs.readFileSync(0, 'utf8')).map(([p, name, mail]) => [p !== '' && hasName(p, [name, mail]), isPopular(p, list)])));"""
    done = subprocess.run(["node", "-e", script, "-", os.path.join(ROOT, "assets", "js", "passwords.js"), os.path.join(ROOT, "assets", "common-passwords.txt")], input=json.dumps(SAMPLES), capture_output=True, text=True, encoding="utf-8")
    said = json.loads(done.stdout) if done.returncode == 0 else done.stderr[:400]
    want = [["name" in s and p != "", "common" in s and p != ""] for s, (p, _, _) in zip(server, SAMPLES)]
    check("the browser judges the same passwords the same way", said == want, [x for x in zip(SAMPLES, said, want) if x[1] != x[2]][:4] if isinstance(said, list) else said)
else:
    _lib.skip("the browser judges the same passwords the same way", "node is not here")

_lib.solve_captcha()
guest = _lib.Browser(site)
guest.page("?action=register")
sent = {"username": "pw_new", "email": "", "terms_accepted": 1, "captcha_token": "solved"}
code, answer = guest.post("user_register", {**sent, "password": "Password1!"})
check("signing up with a popular password is refused, in Polish on a Polish site", code == 400 and answer.get("code") == "weak_password" and answer["error"] == "To hasło nie spełnia warunków: nie z listy popularnych.", (code, answer))
code, answer = guest.post("user_register", {**sent, "password": "abc"})
check("… and everything that is missing is named at once", answer.get("error") == "To hasło nie spełnia warunków: co najmniej 8 znaków, wielka litera, cyfra, znak specjalny.", answer)
owner = _lib.Browser(site).sign_in()
owner.page("?action=admin-users")
code, answer = owner.post("admin/user_create", {"username": "pw_mirek", "password": "Mirek-1990-xx", "verify": "none", "email": "", "status": "active"})
code2, answer2 = owner.post("admin/user_create", {"username": "pw_mirek", "password": "Pw_mirek-1990", "verify": "none", "email": "", "status": "active"})
check("the panel holds a new account to the same rules", code == 200 and code2 == 400 and "bez nazwy konta" in answer2.get("error", ""), (answer, answer2))
uid = account("pw_member")
member = _lib.Browser(site).member("pw_member")
member.page("?action=account")
code, answer = member.post("user_update", {"current_password": MEMBER_PASS, "new_password": "Iloveyou!1"})
check("so does the account page", code == 400 and "popularnych" in answer.get("error", ""), (code, answer))
code, answer = owner.post("admin/change_password", {"current_password": _lib.ADMIN_PASS, "new_password": "Zk7!motaa"})
check("the panel's own password has ten characters, whatever members need", code == 400 and "co najmniej 10 znaków" in answer.get("error", ""), (code, answer))
settings(password_rules="lower", password_min_length="12")
rules = json.loads(php("echo json_encode([passwordPolicy($cfg), passwordIssues('Password1!', $cfg, ['bob']), passwordIssues('passwordpassword', $cfg, ['bob']), passwordPolicy(['password_rules' => 'x,digit', 'password_min_length' => '2']), passwordPolicy($cfg, true)['min']]);"))
check("what is asked for is what Settings say", rules == [{"min": 12, "rules": ["length", "lower"]}, ["length"], [], {"min": 8, "rules": ["length", "digit"]}, 12], rules)
owner.page("?action=settings")
code, answer = owner.post("admin/save_settings", {"password_rules": "digit,,rubbish,guessable,<b>", "password_min_length": "4"})
stored = [value("SELECT value FROM settings WHERE `key` = ?", k) for k in ("password_rules", "password_min_length")]
check("Settings keep only the rules there are and a length that makes sense", code == 200 and stored == ["digit,guessable", "8"], (code, answer, stored))
settings(password_rules="lower,upper,digit,special,guessable")

tags = []
for folder, _, files in os.walk(os.path.join(ROOT, "templates")):
    for name in files:
        text = open(os.path.join(folder, name), encoding="utf-8").read() if name.endswith(".php") else ""
        fields = len(re.findall(r'<input(?:(?!<input)[\s\S])*?type="password"', text))
        if fields != text.count("passwordEye()"):
            tags.append((name, fields, text.count("passwordEye()")))
check("no password field of a page is without its eye", tags == [], tags)
made = [name for name in os.listdir(os.path.join(ROOT, "assets", "js")) if name.endswith(".js")
        and re.search(r"type: ?(?:o\.password \? )?'password'", open(os.path.join(ROOT, "assets", "js", name), encoding="utf-8").read())
        and "Passwords.field(" not in open(os.path.join(ROOT, "assets", "js", name), encoding="utf-8").read()]
check("… nor one that a script makes", made == [], made)

page = _lib.window(guest)
if page is None:
    _lib.skip("the fields in a browser", "Playwright is not installed")
    _lib.finish()
asked = []
page.on("request", lambda r: asked.append(r.url) if "common-passwords" in r.url else None)
page.goto(site + "?action=register")
page.wait_for_selector("#reg-password")
page.wait_for_timeout(300)
check("the list of popular passwords is not asked for by opening the page", asked == [], asked)
ticked = lambda sel="#reg-password-check": page.locator(sel + " .pw-req.ok").evaluate_all("els => els.map(e => e.dataset.rule)")
page.fill("#reg-username", "kasia_wro")
page.click("#reg-password")
page.keyboard.type("Password1!")
page.wait_for_function("document.querySelector('#reg-password-check').dataset.met !== ''")
page.wait_for_timeout(400)
check("it is once, when somebody steps into the field", len(asked) == 1, asked)
check("a popular password has every tick but one", ticked() == ["length", "lower", "upper", "digit", "special", "name"], ticked())
page.fill("#reg-password", "Kasia_wro-2026")
check("the name of the account counts too, as it stands in its own field", ticked() == ["length", "lower", "upper", "digit", "special", "common"], ticked())
page.fill("#reg-password", "Zk7!mota-lwica")
check("a good one has them all and a full bar", len(ticked()) == 7 and page.get_attribute("#reg-password-check", "data-met") == "all"
      and page.locator("#reg-password-check .pw-bar span").evaluate("e => e.style.width") == "100%", ticked())
eye = page.locator("#reg-password + .pw-eye")
kind = lambda sel: page.get_attribute(sel, "type")
check("the eye is off at first and says what it does", kind("#reg-password") == "password" and eye.get_attribute("aria-pressed") == "false" and eye.get_attribute("aria-label") == "Pokaż hasło", eye.get_attribute("aria-label"))
eye.click()
check("one press shows what was typed, without a spelling check of it", kind("#reg-password") == "text" and eye.get_attribute("aria-pressed") == "true" and page.get_attribute("#reg-password", "spellcheck") == "false"
      and page.evaluate("document.activeElement.id") == "reg-password" and kind("#reg-password2") == "password")
inside = page.evaluate("""() => { const f = document.querySelector('#reg-password').getBoundingClientRect(), e = document.querySelector('#reg-password + .pw-eye').getBoundingClientRect();
    return e.right <= f.right && e.top >= f.top && e.bottom <= f.bottom && e.width > 30; }""")
check("it stands inside the field", inside)
page.fill("#reg-password2", "Zk7!mota-lwicA")
page.locator("#reg-username").focus()
note = lambda: page.get_attribute("#reg-password2 >> xpath=ancestor::div[contains(@class,'form-group')] >> css=.pw-match", "data-is")
check("a repeat that differs is told once the field was left", note() == "other" and page.locator("#reg-password2-error").is_visible())
page.fill("#reg-password2", "Zk7!mota-lwica")
check("… and one that is the same at once", note() == "same" and page.locator(".pw-match .pw-yes").first.is_visible() and not page.locator("#reg-password2-error").is_visible())
page.click("#register-submit")
page.wait_for_timeout(300)
check("sending the form hides the password again", kind("#reg-password") == "password")

mine = _lib.window(owner)
mine.goto(site + "?action=settings")
mine.wait_for_function("window.SettingsSave")
mine.evaluate("document.getElementById('section-passwords').scrollIntoView()")
mine.click("label[for=pw-rule-special]")
check("a rule taken off in Settings is in the field that is saved", mine.input_value("#set-password_rules") == "lower,upper,digit,guessable")
mine.fill("#set-new_password", "abc")
check("the owner's new password has its list, with ten characters", mine.locator("#set-new_password-check").is_visible() and "10" in mine.inner_text("#set-new_password-check [data-rule=length]"))
mine.goto(site + "?action=admin-users")
mine.wait_for_selector("#us-table tbody tr td")
mine.evaluate("""() => { window.asked = AdminCommon.promptPassword ? AdminCommon.promptPassword('T', 'B', 'OK') : AdminCommon.promptModal({ title: 'T', password: true }); }""")
mine.wait_for_selector("#commonPrompt-input")
mine.fill("#commonPrompt-input", "secret")
mine.click(".pw-field:has(#commonPrompt-input) .pw-eye")
shown = mine.get_attribute("#commonPrompt-input", "type")
mine.click("#commonPrompt-cancel")
mine.wait_for_timeout(600)
check("the panel's window for a password has the eye, and closing it hides what was typed", shown == "text" and mine.get_attribute("#commonPrompt-input", "type") == "password", shown)
check("no script broke on the way", page.errors + mine.errors == [], page.errors + mine.errors)
_lib.finish()
