"""2.43.0 Sign in with Microsoft 365 (Settings → Sign-in): Align creates its sign-in app, an admin tests it, chooses a
break-glass admin and turns it on. Then staff sign in with Microsoft only (the id token is checked in full: signature,
tenant, issuer, app, times, nonce), password sign-in works only for the break-glass admin, and an account blocked,
deleted or with its sessions revoked in Microsoft 365 is signed out of Align within the 5-minute check (or by the
background sweep). Microsoft not answering: 30 minutes' grace. Everything is made up; the mock is tests/mock/entra_sso.php."""
import atexit, datetime, os, signal, sys
from urllib.parse import urlparse, parse_qs
from lib import *

DOM = "sso243.example"
CB = B + "/login/microsoft/callback"

# ---- base_url for this suite only (Microsoft must send people back to a fixed address); put back at the end
_orig = open(CONFIG).read()


def _write(content):
    before = os.stat(CONFIG).st_mtime
    open(CONFIG, "w").write(content)
    t = max(time.time(), before + 2)
    os.utime(CONFIG, (t, t))
    time.sleep(2.5)


def _restore():
    q("update settings set value = null where name in ('sso_enabled', 'sso_breakglass_id')")
    q("update users set m365_oid = null, m365_upn = null, m365_linked_at = null, m365_checked_at = null, m365_blocked_at = null, m365_block_reason = null where email not like %s", "%@" + DOM)
    _write(_orig)


if "'base_url'" not in _orig and '"base_url"' not in _orig:
    _write(_orig.rstrip().removesuffix("];") + ", \"base_url\" => " + json.dumps(B) + "];\n")
atexit.register(_restore)
signal.signal(signal.SIGTERM, lambda *_: sys.exit(1))


def mock(**kw):
    requests.post(M + "/mock/sso-set", json=kw)


def mstate():
    return requests.get(M + "/mock/sso-state").json()


def graph_calls(oid):
    return sum(1 for l in mstate()["log"] if l == f"GET /sso-graph/v1.0/users/{oid}")


AUDIT_START = q("select coalesce(max(id), 0) m from audit_log")[0]["m"]


def audits(action, like="%"):
    """Audit entries of this run (a reused database keeps an earlier run's)."""
    return q("select count(*) n from audit_log where action = %s and detail like %s and id > %s", action, like, AUDIT_START)[0]["n"]


def user(email):
    return q("select * from users where email = %s", email)[0]


def oid(n):
    return "0000%04d-0000-4000-8000-%012d" % (n, n)


def ms_login(s, who, next_path=None, follow=True):
    """Signs in with Microsoft as `who` ({oid, email, name}); returns the last response."""
    mock(user=who)
    url = B + "/login/microsoft" + ("?" + "next=" + requests.utils.quote(next_path, safe="") if next_path else "")
    return s.get(url, allow_redirects=follow)


def signed_in(s):
    r = s.get(B + "/session/ping")
    return r.status_code == 200 and '"signedIn":true' in r.text


def due(email, minutes=6):
    """Makes the person's next request ask Microsoft (last check `minutes` ago, no check running)."""
    q("update users set m365_checked_at = now() - interval %s minute, m365_check_tried_at = null where email = %s", minutes, email)


def page_flash(s):
    return flash(s.get(B + "/login").text)


# ---- a clean start: no app, our people re-made, the mock reset
q("delete from settings where name like 'sso\\_%%'")
q("update users set m365_oid = null, m365_upn = null, m365_linked_at = null, m365_checked_at = null, m365_check_tried_at = null, m365_blocked_at = null, m365_block_reason = null, m365_revoked_after = null")
q("delete from users where email like %s", "%@" + DOM)
GLASS_SECRET = "ONSWG4TFOQYTEMZUONSWG4TFOQYTEMZU"
php("""$add = function (string $email, string $name, string $role, ?string $totp, int $active = 1) {
    Align\\DB::insert('users', ['email' => $email, 'name' => $name, 'role' => $role, 'password_hash' => password_hash('SsoPassword243!', PASSWORD_DEFAULT),
        'totp_secret_enc' => $totp ? Align\\Crypto::encrypt($totp) : null, 'totp_enabled' => $totp ? 1 : 0, 'is_active' => $active, 'must_change_password' => 0]);
};
$add('glass@sso243.example', 'Glenn Glass', 'admin', '""" + GLASS_SECRET + """');
$add('pat@sso243.example', 'Pat Pine', 'tech', null);
$add('robin@sso243.example', 'Robin Reed', 'tech', null);
$add('sam@sso243.example', 'Sam Sage', 'viewer', null);
$add('gone@sso243.example', 'Gale Gone', 'tech', null, 0);
$add('mo@sso243.example', 'Mo Marsh', 'tech', null);
$add('ada@sso243.example', 'Ada Ash', 'admin', null);
""")
setting("sso_login_base", M + "/sso-login")
setting("sso_graph_base", M + "/sso-graph/v1.0")
mock(reset=True)
ADMIN = {"oid": oid(1), "email": "admin@example.com", "name": "Alex Admin"}
PAT = {"oid": oid(2), "email": "pat@" + DOM, "name": "Pat Pine"}
ROBIN = {"oid": oid(3), "email": "robin@" + DOM, "name": "Robin Reed"}
SAM = {"oid": oid(4), "email": "sam@" + DOM, "name": "Sam Sage"}
GLASS = {"oid": oid(5), "email": "glass@" + DOM, "name": "Glenn Glass"}
ADA = {"oid": oid(8), "email": "ada@" + DOM, "name": "Ada Ash"}
MO = {"oid": oid(9), "email": "mo.ms@" + DOM, "name": "Mo Marsh"}  # sign-in name differs from Align's email; mail matches
mock(directory={**{p["oid"]: {"enabled": True, "upn": p["email"]} for p in (ADMIN, PAT, ROBIN, SAM, GLASS, ADA)},
                MO["oid"]: {"enabled": True, "upn": MO["email"], "mail": "mo@" + DOM}})

admin = login("admin@example.com", "LongPassword123!")
tech_before = login("tech@example.com", TECH_PASSWORD)
ok(signed_in(admin) and signed_in(tech_before), "admin and tech signed in with passwords (before Microsoft sign-in)")

# ---------------------------------------------------------------- the settings page and Align's own app
t = admin.get(B + "/settings/sign-in").text
ok("Set up with Microsoft" in t and "Not set up" in t and not errs(t), "Settings → Sign-in offers to set up the app")
ok(tech_before.get(B + "/settings/sign-in").status_code == 403, "techs can't open it")
ok(tech_before.post(B + "/settings/sign-in", data={"_csrf": csrf(tech_before, "/clients"), "enabled": "1"}).status_code == 403, "...or change it")
ok("Sign in with Microsoft" not in requests.get(B + "/login").text, "the sign-in page has no Microsoft button until it's on")

admin.post(B + "/settings/sign-in/setup/start", data={"_csrf": csrf(admin, "/settings/sign-in")})
t = admin.get(B + "/settings/sign-in").text
ok("SSO-CODE" in t, "the setup sign-in shows its device code")
r = admin.post(B + "/settings/sign-in/setup/finish", data={"_csrf": csrf(admin, "/settings/sign-in")})
ok("Created" in flash(r.text), "Continue creates the app: " + flash(r.text))
app = mstate()["app"]
ra = app["body"]["requiredResourceAccess"][0]["resourceAccess"]
scopes = {x["id"] for x in ra if x["type"] == "Scope"}
roles = {x["id"] for x in ra if x["type"] == "Role"}
ok(app["body"]["signInAudience"] == "AzureADMyOrg" and app["body"]["web"]["redirectUris"] == [CB],
   "single-tenant app, redirect URI from base_url: " + str(app["body"]["web"]["redirectUris"]))
ok(scopes == {"37f7f235-527c-4136-accd-4a02d197296e", "14dad69e-099b-42c9-810b-d002981feec1", "64a6cdd6-aab1-4aaf-94b8-3cc8405e90d0"}
   and roles == {"df021288-bdef-4463-88db-98f22de89214", "18a4783c-866b-4cc7-a460-3d5e5662c884"},
   "it asks only for openid, profile, email (delegated) and User.Read.All + its own registration (application)")
ok(app["grants"] and app["grants"][0]["consentType"] == "AllPrincipals" and app["grants"][0]["scope"] == "openid profile email"
   and sorted(app["roles"]) == sorted(roles) and app["owners"], "granted for the whole organization (no consent screens), owns itself")
row = q("select value, is_secret from settings where name = 'sso_key_pem'")
ok(row and row[0]["is_secret"] == 1 and "BEGIN" not in (row[0]["value"] or ""), "its private key is stored encrypted")
ok(audits("sso.app_created") >= 1, "creating the app is audited")
r = php('echo Align\\Sso\\Sso::rotateIfDue(true);')
ok("new certificate added" in r.stdout, "the certificate can be replaced (rotation): " + (r.stdout + r.stderr)[-200:])

# ---------------------------------------------------------------- turning it on is guarded
G = user("glass@" + DOM)["id"]
r = admin.post(B + "/settings/sign-in", data={"_csrf": csrf(admin, "/settings/sign-in"), "breakglass_id": "0", "enabled": "1"})
ok("Choose the break-glass admin" in flash(r.text) and q("select value from settings where name='sso_enabled'") in ([], [{"value": None}]),
   "can't turn it on without a break-glass admin")
P = user("pat@" + DOM)["id"]
r = admin.post(B + "/settings/sign-in", data={"_csrf": csrf(admin, "/settings/sign-in"), "breakglass_id": str(P), "enabled": "0"})
ok("must be an active admin with two-factor" in flash(r.text), "the break-glass account must be an admin with two-factor sign-in")
r = admin.post(B + "/settings/sign-in", data={"_csrf": csrf(admin, "/settings/sign-in"), "breakglass_id": str(G), "enabled": "1"})
ok("Test sign-in" in flash(r.text), "an admin on a password session must test Microsoft sign-in first (or they'd lock themselves out): " + flash(r.text))

# Test sign-in: links the admin's own account and makes this session a Microsoft one
mock(user=SAM)
r = admin.post(B + "/settings/sign-in/test", data={"_csrf": csrf(admin, "/settings/sign-in")})
ok("isn't your own Align account" in flash(r.text) and user("admin@example.com")["m365_oid"] is None and user("sam@" + DOM)["m365_oid"] is None and signed_in(admin),
   "a test sign-in as another staff member is refused and links nobody (the admin stays signed in): " + flash(r.text))
mock(user=ADMIN)
r = admin.post(B + "/settings/sign-in/test", data={"_csrf": csrf(admin, "/settings/sign-in")})
ok("Microsoft sign-in works" in flash(r.text) and user("admin@example.com")["m365_oid"] == ADMIN["oid"], "Test sign-in links the admin's own account")
ok(audits("sso.linked", "admin@example.com%") >= 1, "...audited")
mock(graph_down=True)
r = admin.post(B + "/settings/sign-in", data={"_csrf": csrf(admin, "/settings/sign-in"), "breakglass_id": str(G), "enabled": "1"})
ok("can't read staff accounts" in flash(r.text) and q("select value from settings where name='sso_enabled'") in ([], [{"value": None}]),
   "it doesn't turn on while Align can't read staff accounts in Microsoft 365 (everyone would be signed out every 30 minutes): " + flash(r.text))
mock(graph_down=False)
r = admin.post(B + "/settings/sign-in", data={"_csrf": csrf(admin, "/settings/sign-in"), "breakglass_id": str(G), "enabled": "1"})
ok("is on" in flash(r.text) and q("select value from settings where name='sso_enabled'")[0]["value"] == "1", "now it turns on: " + flash(r.text))
ok(audits("sso.enabled") >= 1 and audits("sso.breakglass", "%glass@%") >= 1, "turning it on and choosing the break-glass admin are audited")
ok(signed_in(admin), "the admin who turned it on stays signed in (Microsoft session)")

# ---------------------------------------------------------------- sessions and passwords once it's on
ok(not signed_in(tech_before), "a password session from before is signed out at its next request")
ok("signs in with Microsoft 365" in page_flash(tech_before), "...with a message saying how to sign in")
t = requests.get(B + "/login").text
ok('id="ms-signin"' in t and "Break-glass sign-in" in t, "the sign-in page leads with Sign in with Microsoft; the password form is under Break-glass sign-in")
def pw_login(email, password):
    """A password sign-in that stops at Align's answer (the flash is read from the sign-in page it leads to)."""
    s = requests.Session()
    r = s.post(B + "/login", data={"_csrf": csrf(s, "/login"), "email": email, "password": password})
    return s, flash(r.text)


s, msg = pw_login("tech@example.com", TECH_PASSWORD)
ok(not signed_in(s) and "use Sign in with Microsoft" in msg, "a correct password doesn't sign a non-break-glass account in: " + msg)
ok(audits("login.password_refused") >= 1, "...audited")
s, msg2 = pw_login("tech@example.com", "wrong-password")
ok(not signed_in(s) and msg2 == msg, "a wrong password gets the very same answer, so the form doesn't confirm a guessed password")
q("delete from login_attempts where email = 'tech@example.com'")
s = requests.Session()
tok = csrf(s, "/login")
r = s.post(B + "/login", data={"_csrf": tok, "email": "glass@" + DOM, "password": "SsoPassword243!"})
r = s.post(B + "/login/2fa", data={"_csrf": csrf(s, "/login/2fa"), "code": totp(GLASS_SECRET), "remember": "1"})
ok(signed_in(s), "the break-glass admin signs in with password and code")
ok(audits("login.breakglass", "%glass@%") >= 1, "...audited as a break-glass sign-in (admins are alerted)")
s.post(B + "/logout", data={"_csrf": csrf(s, "/clients")})
r = s.post(B + "/login", data={"_csrf": csrf(s, "/login"), "email": "glass@" + DOM, "password": "SsoPassword243!"})
ok(r.url.endswith("/login/2fa") and not signed_in(s), "a remembered browser doesn't skip the break-glass admin's code: " + r.url)
s = requests.Session()
s.post(B + "/login", data={"_csrf": csrf(s, "/login"), "email": "glass@" + DOM, "password": "SsoPassword243!"})
php('Align\\DB::run("UPDATE users SET totp_last_step = NULL WHERE email = ?", ["glass@sso243.example"]);')
s.post(B + "/login/2fa", data={"_csrf": csrf(s, "/login/2fa"), "code": totp(GLASS_SECRET)})
glass_s = s
ok(signed_in(glass_s), "(break-glass session for later checks)")
for data, what in (({"action": "toggle"}, "disabled"), ({"action": "reset_2fa"}, "have its two-factor removed"), ({"action": "role", "role": "tech"}, "demoted")):
    r = admin.post(B + f"/users/{G}", data={"_csrf": csrf(admin, "/users"), **data})
    u = user("glass@" + DOM)
    ok("break-glass admin" in flash(r.text) and u["is_active"] == 1 and u["totp_enabled"] == 1 and u["role"] == "admin",
       f"while it's on, the break-glass admin can't be {what} (that would leave no way in): " + flash(r.text))

# ---------------------------------------------------------------- signing in with Microsoft
pat = requests.Session()
r = ms_login(pat, PAT)
ok(r.url.rstrip("/") == B and signed_in(pat), "Microsoft sign-in: a staff member is signed in (" + r.url + ")")
u = user("pat@" + DOM)
ok(u["m365_oid"] == PAT["oid"] and u["m365_upn"] == PAT["email"] and u["m365_checked_at"], "their account is linked at the first sign-in (by email)")
ok(audits("login.success", "Microsoft 365, account linked%") >= 1, "...audited")
r = pat.get(B + "/clients", allow_redirects=False)
ok(r.status_code == 200, "no Align two-factor setup is asked for (Microsoft's sign-in replaces it)")
r = ms_login(requests.Session(), PAT, "/clients")
ok(r.url == B + "/clients", "?next= is kept through the round trip")
r = ms_login(requests.Session(), PAT, "//evil.example/x")
ok(urlparse(r.url).netloc == urlparse(B).netloc, "...but only as a path on this site: " + r.url)

s = requests.Session()
r = ms_login(s, {"oid": oid(20), "email": "stranger@" + DOM, "name": "Stranger"})
ok(not signed_in(s) and "no active Align account for stranger@" + DOM in flash(r.text), "an account Align doesn't have is refused: " + flash(r.text))
ok(audits("login.microsoft_failed", "unknown: stranger@%") >= 1, "...audited with the email Microsoft named")
mock(directory={**mstate()["directory"], oid(6): {"enabled": True, "upn": "someone@" + DOM}})
s = requests.Session()
r = ms_login(s, {"oid": oid(6), "email": "sam@" + DOM, "name": "Sam Sage"})
ok(not signed_in(s) and "someone@" in flash(r.text) and user("sam@" + DOM)["m365_oid"] is None, "the Align account is matched on the directory's sign-in name, not on the name in the token: " + flash(r.text))
mock(directory={**mstate()["directory"], oid(7): {"enabled": True, "upn": "sam_x#EXT#@home.example", "mail": "sam@" + DOM, "type": "Guest"}})
s = requests.Session()
r = ms_login(s, {"oid": oid(7), "email": "sam@" + DOM, "name": "Sam Sage"})
ok(not signed_in(s) and "Guest accounts can't" in flash(r.text) and user("sam@" + DOM)["m365_oid"] is None, "a guest account with a staff member's email is refused: " + flash(r.text))
s = requests.Session()
r = ms_login(s, MO)
ok(signed_in(s) and user("mo@" + DOM)["m365_oid"] == MO["oid"], "an account whose directory mail address is the Align email links too")
ok(audits("sso.linked", "mo@%") >= 1, "...audited (admins alerted)")
s = requests.Session()
r = ms_login(s, ADA)
ok(not signed_in(s) and "administrator account" in flash(r.text) and user("ada@" + DOM)["m365_oid"] is None,
   "an admin account isn't linked by a sign-in alone: " + flash(r.text))
A = user("ada@" + DOM)["id"]
ok(pat.post(B + f"/settings/sign-in/link/{A}", data={"_csrf": csrf(pat, "/clients")}).status_code == 403, "...a tech gets 403")
r = admin.post(B + f"/settings/sign-in/link/{A}", data={"_csrf": csrf(admin, "/settings/sign-in")})
ok("Linked ada@" in flash(r.text) and user("ada@" + DOM)["m365_oid"] == ADA["oid"] and audits("sso.linked", "ada@% by admin@example.com") >= 1,
   "another admin links it on Settings → Sign-in (audited): " + flash(r.text))
s = requests.Session()
ms_login(s, ADA)
ok(signed_in(s), "...then the admin signs in with Microsoft")
r = admin.post(B + f"/settings/sign-in/link/{G}", data={"_csrf": csrf(admin, "/settings/sign-in")})
ok("can't be linked" in flash(r.text) and user("glass@" + DOM)["m365_oid"] is None, "the break-glass admin can't be linked")
s = requests.Session()
r = ms_login(s, {"oid": oid(21), "email": "gone@" + DOM, "name": "Gale Gone"})
ok(not signed_in(s) and "no active Align account" in flash(r.text), "a disabled Align account is refused")
s = requests.Session()
r = ms_login(s, GLASS)
ok(not signed_in(s) and "break-glass account" in flash(r.text) and user("glass@" + DOM)["m365_oid"] is None,
   "the break-glass account can't sign in with Microsoft (and isn't linked)")
q("update users set m365_oid = %s where email = %s", oid(30), "robin@" + DOM)
s = requests.Session()
r = ms_login(s, ROBIN)
ok(not signed_in(s) and "linked to a different Microsoft 365 account" in flash(r.text), "an Align account linked to another Microsoft account isn't taken over")
q("update users set m365_oid = null where email = %s", "robin@" + DOM)

for tamper, why in (("sig", "signature"), ("aud", "different app"), ("tid", "isn't from your organization"), ("iss", "unexpected issuer"),
                    ("expired", "expired"), ("nonce", "different sign-in"), ("kid", "signature"), ("oid", "which account")):
    mock(tamper=tamper)
    s = requests.Session()
    r = ms_login(s, SAM)
    ok(not signed_in(s) and why in flash(r.text), f"an id token with a bad {tamper} is refused: " + flash(r.text))
mock(tamper="")
ok(user("sam@" + DOM)["m365_oid"] is None, "...and none of them linked anything")

# state: used once, and only by the browser that started the sign-in
s = requests.Session()
mock(user=SAM)
r = s.get(B + "/login/microsoft", allow_redirects=False)
r = s.get(r.headers["Location"], allow_redirects=False)  # the mock's authorize page answers with the callback
cb = r.headers["Location"]
other = requests.Session()
r2 = other.get(cb)
ok(not signed_in(other) and "didn't start here" in flash(r2.text), "a callback from someone else's sign-in doesn't sign this browser in (login CSRF)")
s.get(cb)
ok(signed_in(s), "the browser that started it is signed in")
s.post(B + "/logout", data={"_csrf": csrf(s, "/clients")})
r = s.get(cb)
ok(not signed_in(s) and "already used" in flash(r.text), "a callback can't be used twice")
r = requests.get(CB + "?code=x&state=nope")
ok(r.status_code == 200 and not errs(r.text), "a made-up callback is refused cleanly")

mock(refuse="AADSTS50057: The user account is disabled.")
s = requests.Session()
r = ms_login(s, SAM)
ok(not signed_in(s) and "Microsoft didn't sign you in: AADSTS50057: The user account is disabled." in flash(r.text) and "Trace ID" not in r.text,
   "Microsoft's refusal is shown (cut, without its trace id): " + flash(r.text))
mock(refuse="")

# ---------------------------------------------------------------- blocked, deleted, revoked in Microsoft 365
before = graph_calls(PAT["oid"])
for _ in range(3):
    pat.get(B + "/session/ping")
ok(graph_calls(PAT["oid"]) == before, "within 5 minutes of the last check, requests don't ask Microsoft")
due(PAT["email"])
pat.get(B + "/session/ping")
pat.get(B + "/session/ping")
ok(graph_calls(PAT["oid"]) == before + 1 and signed_in(pat), "after 5 minutes one request asks Microsoft (once); still enabled, still signed in")

mock(directory={**mstate()["directory"], PAT["oid"]: {"enabled": False, "upn": PAT["email"]}})
due(PAT["email"])
sv = user("pat@" + DOM)["session_version"]
ok(not signed_in(pat), "blocked in Microsoft 365: signed out of Align at the next request after the 5-minute mark")
ok("blocked from signing in" in page_flash(pat), "...told why")
u = user("pat@" + DOM)
ok(u["m365_blocked_at"] and u["m365_block_reason"] == "blocked" and u["session_version"] == sv + 1, "marked blocked, and every session of theirs ended")
ok(audits("sso.blocked", "pat@%") == 1, "audited once (admins alerted)")
t = admin.get(B + "/users").text
ok("Unlink Microsoft" in t and ">blocked</span>" in t, "the Users page shows the block")
mock(refuse="AADSTS50057: The user account is disabled.")
s = requests.Session()
ms_login(s, PAT)
ok(not signed_in(s), "while blocked, Microsoft refuses the sign-in, so they can't get back in")
mock(refuse="")
mock(directory={**mstate()["directory"], PAT["oid"]: {"enabled": True, "upn": PAT["email"]}})
q("update users set m365_check_tried_at = null where email = %s", PAT["email"])
r = php('echo json_encode(Align\\Sso\\Status::check(Align\\DB::one("SELECT * FROM users WHERE email = ?", ["pat@sso243.example"])));')
ok(r.stdout.strip() == '"ok"' and user("pat@" + DOM)["m365_blocked_at"] is None and audits("sso.unblocked", "pat@%") >= 1,
   "allowed again in Microsoft 365: unmarked (audited), nothing to undo in Align")
pat = requests.Session()
ms_login(pat, PAT)
ok(signed_in(pat), "...and they sign in with Microsoft again")

d = mstate()["directory"]
d.pop(PAT["oid"])
mock(directory=d)
due(PAT["email"])
ok(not signed_in(pat) and "deleted" in page_flash(pat) and user("pat@" + DOM)["m365_block_reason"] == "deleted", "deleted in Microsoft 365: signed out, marked deleted")

robin = requests.Session()
ms_login(robin, ROBIN)
ok(signed_in(robin), "robin signs in")
time.sleep(1.2)
now_utc = datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
mock(directory={**mstate()["directory"], ROBIN["oid"]: {"enabled": True, "upn": ROBIN["email"], "revoked": now_utc}})
due(ROBIN["email"])
ok(not signed_in(robin) and "sessions were revoked" in page_flash(robin), "Revoke sessions in Entra: Align sessions from before it end")
robin = requests.Session()
ms_login(robin, ROBIN)
due(ROBIN["email"])
ok(signed_in(robin), "a sign-in after the revocation keeps working")

# Microsoft not answering: grace, then sign in again
mock(graph_down=True)
due(ROBIN["email"])
ok(signed_in(robin), "Microsoft not answering: the session keeps working within 30 minutes of the last good check")
ok(audits("sso.check_failed") >= 1 and q("select value from settings where name='sso_check_error'")[0]["value"], "the failure is audited and shown to admins")
before = sum(1 for l in mstate()["log"] if l.startswith("GET /sso-graph"))
q("update users set m365_checked_at = now() - interval 6 minute where email = %s", ROBIN["email"])  # due again, but tried just now
robin.get(B + "/session/ping")
robin.get(B + "/session/ping")
ok(sum(1 for l in mstate()["log"] if l.startswith("GET /sso-graph")) == before, "a failing Microsoft is asked at most once a minute per person")
due(ROBIN["email"], 31)
ok(not signed_in(robin) and "couldn't confirm" in page_flash(robin), "past 30 minutes without a good answer: signed out")
mock(graph_down=False)
ok(signed_in(glass_s), "the break-glass admin is never checked against Microsoft")

# the background sweep (the mail timer) signs out idle people too
sam = requests.Session()
ms_login(sam, SAM)
ok(signed_in(sam), "sam signs in")
mock(directory={**mstate()["directory"], SAM["oid"]: {"enabled": False, "upn": SAM["email"]}})
due(SAM["email"])
setting("sso_sweep_at", "0")
out = align("mail:run")
ok(user("sam@" + DOM)["m365_blocked_at"] is not None, "the mail timer's sweep finds an idle account blocked in Microsoft 365: " + out[-200:])
ok(not signed_in(sam), "...and their session is already over")

# ---------------------------------------------------------------- admin tools
mock(directory={**mstate()["directory"], ROBIN["oid"]: {"enabled": True, "upn": ROBIN["email"]}})
t = admin.get(B + "/settings/sign-in?check=1").text
ok(not errs(t) and "Enabled in Microsoft 365" in t and "No Microsoft 365 account with this email" in t and "Break-glass" in t,
   "Check with Microsoft 365 lists who can sign in, who can't, and the break-glass admin")
R = user("robin@" + DOM)["id"]
r = admin.post(B + f"/users/{R}/m365-unlink", data={"_csrf": csrf(admin, "/users")})
ok(user("robin@" + DOM)["m365_oid"] is None and audits("sso.unlinked", "robin@%") >= 1, "an admin can unlink an account (audited)")

r = admin.post(B + "/settings/sign-in/forget", data={"_csrf": csrf(admin, "/settings/sign-in")})
ok("Turn Microsoft sign-in off first" in flash(r.text), "the app can't be removed while sign-in is on")
late = requests.Session()
mock(user=SAM, directory={**mstate()["directory"], SAM["oid"]: {"enabled": True, "upn": SAM["email"]}})
r = late.get(B + "/login/microsoft", allow_redirects=False)
late_cb = late.get(r.headers["Location"], allow_redirects=False).headers["Location"]
r = admin.post(B + "/settings/sign-in", data={"_csrf": csrf(admin, "/settings/sign-in"), "breakglass_id": str(G)})
ok("is off" in flash(r.text) and audits("sso.disabled") >= 1, "turning it off is audited")
r = late.get(late_cb)
ok(not signed_in(late) and "is off" in flash(r.text), "a Microsoft sign-in started before it was turned off doesn't complete: " + flash(r.text))
ok("Sign in with Microsoft" not in requests.get(B + "/login").text and requests.get(B + "/login/microsoft", allow_redirects=False).headers.get("Location", "").endswith("/login"),
   "off: no Microsoft button, and /login/microsoft goes back to the sign-in page")
s = login("tech@example.com", TECH_PASSWORD)
ok(signed_in(s), "off: passwords and codes work again")

# ---------------------------------------------------------------- the MSP's own app (manual)
r = admin.post(B + "/settings/sign-in/forget", data={"_csrf": csrf(admin, "/settings/sign-in")})
ok("Removed" in flash(r.text) and not q("select 1 from settings where name='sso_mode' and value is not null"), "off, the app can be removed")
r = admin.post(B + "/settings/sign-in/manual", data={"_csrf": csrf(admin, "/settings/sign-in"), "app_id": "nope", "tenant": "x", "secret": "s", "expires": "2027-01-01"})
ok("GUIDs" in flash(r.text), "own app: ids must be GUIDs")
MAN = "bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb"
mock(manual_app=MAN, manual_secret="manual-secret-243")
r = admin.post(B + "/settings/sign-in/manual", data={"_csrf": csrf(admin, "/settings/sign-in"), "app_id": MAN, "tenant": "aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa",
                                                       "secret": "manual-secret-243", "expires": "2027-06-30"})
row = q("select value, is_secret from settings where name='sso_secret'")
ok("Saved" in flash(r.text) and row and row[0]["is_secret"] == 1 and "manual-secret-243" not in (row[0]["value"] or ""), "own app saved, its secret encrypted")
mock(user=ADMIN)
admin.post(B + "/settings/sign-in/test", data={"_csrf": csrf(admin, "/settings/sign-in")})
r = admin.post(B + "/settings/sign-in", data={"_csrf": csrf(admin, "/settings/sign-in"), "breakglass_id": str(G), "enabled": "1"})
ok("is on" in flash(r.text), "own app: test sign-in, then on")
s = requests.Session()
mock(directory={**mstate()["directory"], ROBIN["oid"]: {"enabled": True, "upn": ROBIN["email"]}})
ms_login(s, ROBIN)
ok(signed_in(s) and user("robin@" + DOM)["m365_oid"] == ROBIN["oid"], "own app: Microsoft sign-in works with its client secret")
admin.post(B + "/settings/sign-in", data={"_csrf": csrf(admin, "/settings/sign-in"), "breakglass_id": str(G)})

for p in ("/settings/sign-in", "/users", "/account", "/login"):
    t = (admin if p != "/login" else requests).get(B + p).text
    ok(not errs(t), f"{p} renders without PHP warnings")
done()
