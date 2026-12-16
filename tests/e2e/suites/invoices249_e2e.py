"""2.49.0 The managed-services estimate can be switched off on the PSA's integration page (budget_msp_estimate, a setting
from 1.45.1 that had no switch), for an MSP that doesn't bill from its PSA. Off: the sync reads no invoices, the stored
estimates go at once (on save) and any left are removed by the next sync, and the budget page stops mentioning PSA
invoices. On, a PSA that refuses the invoice read (ITFlow answers 403 with Invoicing and accounting switched off) is a
skipped step with ITFlow's reason, not an error: the integration stays Connected, its card says why and how to turn
the estimate off, and the last estimates are kept. Any other failure (a 500) is still an error."""
import json, subprocess, atexit, html as H
from lib import *

STATE = "/tmp/itflow-mock-state.json"
STEP = "Managed-services estimate (ITFlow invoices)"
REASON = "Invoicing and accounting are switched off - an admin switches them on in Admin > Settings > Modules"
PHP = 'require "' + BOOTSTRAP + '"; '
def phpv(code): r = subprocess.run(["php", "-r", PHP + code], env=ENV, capture_output=True, text=True); return (r.stdout + r.stderr).strip()
def flags(v): return requests.post(M + "/mock/itflow-flags", json={"invoices_off": v}).json()
def calls(): return json.load(open(STATE)).get("invoice_calls", 0)
def billing(): return {r["client_id"]: r for r in q("select * from psa_billing")}
def est_setting(): return (q("select value from settings where name='budget_msp_estimate'") or [{"value": None}])[0]["value"]
ADMIN = login("admin@example.com", "LongPassword123!")
TECH = login("tech@example.com", TECH_PASSWORD)
before_setting = est_setting()
before_run = (q("select max(id) m from sync_runs") or [{"m": 0}])[0]["m"] or 0


def cleanup():
    flags(None)
    if before_setting is None:
        q("delete from settings where name='budget_msp_estimate'")
    else:
        setting("budget_msp_estimate", before_setting)
    phpv("echo Align\\Budget\\Billing::syncFromPsa(Align\\Providers\\Providers::psa());")  # psa_billing as other suites expect it
    # this suite's syncs (a 500 one among them) must not leave ITFlow showing Error for the suites after it
    q("delete from sync_runs where id > %s", before_run)


atexit.register(cleanup)

def save(on):
    data = {"_csrf": csrf(ADMIN, "/integrations/itflow"), "budget_msp_estimate_present": "1"}
    if on:
        data["budget_msp_estimate"] = "1"
    return ADMIN.post(B + "/integrations/itflow", data=data)

# ---- the switch on the integration page
setting("budget_msp_estimate", "1")
flags(None)
phpv("echo Align\\Budget\\Billing::syncFromPsa(Align\\Providers\\Providers::psa());")
base = billing()
ok(len(base) >= 2, f"estimates worked out from the mock ITFlow's invoices to start with: {len(base)}")
t = ADMIN.get(B + "/integrations/itflow").text
ok("Managed-services estimate: read invoices from ITFlow" in H.unescape(t) and re.search(r'id="f-budget_msp_estimate"[^>]*checked', t) and not errs(t),
   "ITFlow's page has the switch, on by default")
ok("Invoicing and accounting switched off in ITFlow" in H.unescape(t) and "Invoices are optional (2.49.0)" in H.unescape(t),
   "the switch's help and the setup steps say when to turn it off")
halo = phpv("$c = Align\\Integrations\\Registry::get('halopsa'); $f = array_column($c->fields(), null, 'name'); "
            "echo json_encode(['shown' => isset($f['budget_msp_estimate']), 'should' => !$c->configured() || $c->inUse(), 'help' => $f['budget_msp_estimate']['help'] ?? '']);")
halo = json.loads(halo)
ok(halo["shown"] == halo["should"] and (not halo["shown"] or "recurring invoices" not in halo["help"]),
   f"HaloPSA has it only while it isn't a second PSA beside the one in use (one setting per install): {halo}")

# ---- ITFlow refuses: a skipped step, not an error, and the estimates stay
flags("403")
out = phpv("echo Align\\Budget\\Billing::syncFromPsa(Align\\Providers\\Providers::psa());")
ok(out.startswith("skipped: ITFlow refused the invoices. Not billing from ITFlow? Turn off \"Managed-services estimate\" on Integrations → ITFlow.")
   and out.endswith("ITFlow said: " + REASON + ".") and "read failed" not in out, "the step's result gives ITFlow's reason and how to turn the estimate off: " + out)
ok(billing() == base, "the last estimates are kept (a permission slip doesn't empty every budget)")
s = sync_now()
ok(s.get(STEP, "").startswith("skipped: ITFlow refused the invoices"), f"a full sync records the step as skipped: {s.get(STEP)}")
run = q("select status, log from sync_runs order by id desc limit 1")[0]
ok(STEP + " FAILED" not in run["log"] and STEP + ": skipped" in run["log"], "the sync log says skipped, not FAILED")
t = H.unescape(ADMIN.get(B + "/integrations/itflow").text)
ok(">Error<" not in t and ">Connected<" in t and STEP + " skipped: ITFlow refused the invoices. Not billing from ITFlow?" in t,
   "ITFlow stays Connected and its page says why the estimate was skipped")
t = H.unescape(ADMIN.get(B + "/integrations").text)
card = t.split(">ITFlow<", 1)[1].split("</a>", 1)[0] if ">ITFlow<" in t else ""
ok(">Connected<" in card and "ITFlow refused the invoices" in card and ">Error<" not in card, "and so does its card on Integrations")

# ---- any other failure is still an error
flags("500")
s = sync_now()
ok(s.get(STEP, "").startswith("ERROR:"), f"a server error still fails the step: {s.get(STEP)}")
ok(">Error<" in ADMIN.get(B + "/integrations/itflow").text, "and shows Error")
ok(billing() == base, "and leaves the estimates as they were")

# ---- switched off
flags("403")
r = TECH.post(B + "/integrations/itflow", data={"_csrf": csrf(TECH, "/clients"), "budget_msp_estimate_present": "1"})
ok(est_setting() == "1" and billing() == base, "a tech can't switch it off (admin only)")
r = save(False)
ok("ITFlow saved." in flash(r.text) and est_setting() == "0", "an admin switches it off: " + flash(r.text))
ok(billing() == {}, "the stored estimates go at once, not at the next sync")
a = q("select detail from audit_log where action='integration.save' order by id desc limit 1")
ok(a and "budget_msp_estimate" in a[0]["detail"], "the change is in the audit log")
t = H.unescape(TECH.get(B + "/clients/3/budget").text)
ok("managed services (add a Managed services line)" in t and "no ITFlow invoices found" not in t and not errs(t),
   "the budget page's hint no longer mentions ITFlow invoices")
n = calls()
s = sync_now()
ok(calls() == n and STEP not in s and not any(k.startswith("Managed-services") for k in s), f"a sync reads no invoices and has no estimate step: {list(s)}")
t = H.unescape(ADMIN.get(B + "/integrations/itflow").text)
ok(">Connected<" in t and "refused the invoices" not in t and not re.search(r'id="f-budget_msp_estimate"[^>]*checked', t), "ITFlow is Connected, the switch shows off")
# an estimate left from before (written while it was on) is removed by the next sync, which says so
cid = q("select id from clients where psa_id is not null order by id limit 1")[0]["id"]
q("insert into psa_billing (client_id, monthly, method, months, invoices, computed_at) values (%s, 100, 'all invoices', 3, 1, now())", cid)
sync_now()
run = q("select log from sync_runs order by id desc limit 1")[0]
ok(billing() == {} and "Managed-services estimate is off: 1 stored estimate removed" in run["log"], "a stray estimate is removed by the next sync")

# ---- back on
flags(None)
r = save(True)
ok(est_setting() == "1" and "ITFlow saved." in flash(r.text), "switched back on")
s = sync_now()
ok("clients with a managed-services estimate" in s.get(STEP, "") and billing().keys() == base.keys(), f"the next sync works the estimates out again: {s.get(STEP)}")

# ---- Help and README
t = H.unescape(ADMIN.get(B + "/help").text)
ok("Not billing from your PSA?" in t and not errs(t), "Help: What's new")
ok("(2.49.0)" in open(ROOT + "/README.md").read() and tuple(map(int, open(ROOT + "/VERSION").read().strip().split("."))) >= (2, 49, 0), "README, and VERSION at 2.49.0 or later")
done()
