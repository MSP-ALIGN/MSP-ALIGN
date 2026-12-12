"""2.45.0 The managed-services estimate reads ITFlow's recurring invoices themselves (recurring_invoices/read.php, ITFlow
26.11+): each active, unarchived one counts as its amount divided by its months, so a quarterly one is a third of its
amount, a new one counts in full at once, and paused or archived ones drop out (a pause ending within a month still
counts, and so does one whose pause end has passed). Bad rows are left out. An ITFlow that refuses the read (403 or
404) falls back to working each one's frequency out from its invoices, which now knows quarters, and counts a draft a
recurring invoice made, and says which HTTP code it got; any other error fails the step and leaves the estimates as
they were. Only a PSA with the recurring_invoices capability is asked (a test server wraps every PSA in StagingPsa)."""
import json, subprocess, atexit, datetime
from lib import *

PHP = 'require "' + BOOTSTRAP + '"; '
def phpv(code, env=None): r = subprocess.run(["php", "-r", PHP + code], env=env or ENV, capture_output=True, text=True); return (r.stdout + r.stderr).strip()
def mock(path, body=None): return requests.post(M + path, json=body or {}).json()
def flags(v): return mock("/mock/itflow-flags", {"recurring_invoices": v})
def sync(): return phpv("echo Align\\Budget\\Billing::syncFromPsa(Align\\Providers\\Providers::psa());")
def billing(): return {r["client_id"]: r for r in q("select * from psa_billing")}
day = lambda n: (datetime.date.today() + datetime.timedelta(days=n)).isoformat()


def cleanup():
    flags(None)
    sync()  # psa_billing as every other suite expects it (worked out from invoices, as before)


atexit.register(cleanup)

def ri(i, client, freq, amount, status=1, paused=None, archived=None):
    return {"recurring_invoice_id": i, "recurring_invoice_client_id": client, "recurring_invoice_frequency": freq, "recurring_invoice_amount": amount,
            "recurring_invoice_status": status, "recurring_invoice_paused_until": paused, "recurring_invoice_archived_at": archived,
            "recurring_invoice_next_date": day(20), "recurring_invoice_currency_code": "USD", "recurring_invoice_prefix": "REC-", "recurring_invoice_number": i}

ROWS = [
    ri(12, 1, "month", "1850.00"),                         # client 1: the monthly one its invoices come from
    ri(13, 1, "quarter", "900.00"),                        # ...and a quarterly one: $300 a month
    ri(31, 3, "year", "6000.00"),                          # client 3: yearly, $500 a month
    ri(32, 3, "month", "300.00", status=0),                # paused, no end: left out
    ri(33, 3, "month", "400.00", archived="2026-01-02 10:00:00"),  # archived: left out
    ri(34, 3, "month", "250.00", status=0, paused=day(10)),  # paused, back in 10 days: counts
    ri(35, 3, "month", "700.00", status=0, paused=day(90)),  # paused for 3 months: left out
    ri(41, 4, "month", "2400.00"),                         # client 4: new (billed once), monthly in full
    ri(42, 4, "fortnight", "100.00"),                      # a frequency ITFlow doesn't have: monthly, as ITFlow bills it
    ri(43, 4, "month", "-50.00"),                          # a credit: not a charge
    ri(44, 4, "month", "1e999"),                           # not a real amount
    {**ri(45, 4, "month", "999.00"), "recurring_invoice_client_id": "4abc"},  # not a client id
    {**ri(46, 4, "month", "999.00"), "recurring_invoice_id": [46]},           # not an id
    ri(47, 99, "month", "999.00"),                         # a client Align doesn't have
    "not a row",
]

# ---- read from ITFlow
flags(ROWS)
out = sync()
b = billing()
ok("(12 recurring invoices read from ITFlow)" in out, "the sync log says the recurring invoices were read from ITFlow (the 3 that aren't rows with ids left out): " + out)
ok(b.get(1) and float(b[1]["monthly"]) == 2150.0 and b[1]["detail"] == "1 monthly, 1 quarterly" and b[1]["method"] == "recurring invoices",
   f"a quarterly recurring invoice counts as a third ($1,850 + $900 / 3 = $2,150), not in full: {b.get(1)}")
ok(b.get(3) and float(b[3]["monthly"]) == 750.0 and b[3]["detail"] == "1 monthly, 1 yearly",
   f"yearly as a twelfth; paused and archived left out; a pause ending within a month still counts: {b.get(3)}")
ok(b.get(4) and float(b[4]["monthly"]) == 2500.0 and b[4]["detail"] == "2 monthly",
   f"a new monthly one counts in full at once (not as yearly until it bills again); bad rows left out: {b.get(4)}")
ok(b.get(2) and float(b[2]["monthly"]) == 975.0 and b[2]["method"] == "all invoices", "a client without recurring invoices: its last 3 months of invoices averaged, as before")
t = login("tech@example.com", TECH_PASSWORD).get(B + "/clients/3/budget").text  # client 1 has its own Managed services line
ok("$750/mo estimated from ITFlow recurring invoices (1 monthly, 1 yearly)" in H.unescape(t) and not errs(t), "the budget says how often each one bills")

# a client whose recurring invoices are all paused: the invoices they made aren't averaged in as one-offs
flags([ri(12, 1, "month", "1850.00", status=0), ri(13, 1, "quarter", "900.00", archived="2026-02-01 00:00:00")])
sync()
b = billing()
ok(b.get(1) and b[1]["method"] == "all invoices" and float(b[1]["monthly"]) == 4200.0 and int(b[1]["invoices"]) == 1,
   f"all of a client's recurring invoices paused: only its other invoices are averaged (the one-off $4,200, not the $1,850 ones): {b.get(1)}")
ok(b.get(3) is None and b.get(4) is None, "clients with no recurring invoices listed and no other recent invoices have no estimate")

# none listed at all (an ITFlow with recurring invoices switched off): nothing comes from the invoices they made
flags([])
out = sync()
ok("0 recurring invoices read from ITFlow" in out, "an empty list is still a list: " + out)

# the pause boundary: back within 31 days counts, 32 doesn't; a pause end already past counts (ITFlow resumes it)
flags([ri(51, 3, "month", "100.00", status=0, paused=day(31)), ri(52, 3, "month", "200.00", status=0, paused=day(32)),
       ri(53, 3, "month", "400.00", status=0, paused=day(-5)), ri(54, 3, "month", "800.00", status="x"), ri(55, 3, "month", "1600.00", status=[1])])
sync()
b = billing()
ok(b.get(3) and float(b[3]["monthly"]) == 500.0 and b[3]["detail"] == "2 monthly",
   f"paused until day 31 and a pause already ended count ($100 + $400); day 32 and a status that isn't 1 don't: {b.get(3)}")

# ---- an ITFlow that refuses the read: worked out from invoices, as before, with the HTTP code in the log
for v, code in (("403", 403), (None, 404)):
    flags(v)
    out = sync()
    b = billing()
    ok(f"ITFlow answered HTTP {code} to recurring_invoices/read.php, so how often each one bills was worked out from its invoices" in out,
       f"HTTP {code}: the sync log says what ITFlow answered: {out}")
    ok(b.get(1) and float(b[1]["monthly"]) == 1850.0 and b[1]["detail"] == "1 monthly" and b.get(3) and float(b[3]["monthly"]) == 500.0,
       f"HTTP {code}: worked out from invoice history, as before ({b.get(1, {}).get('detail')}, {b.get(3, {}).get('detail')})")

# any other error stops the step: the estimates stay as they were rather than being worked out another way
before = billing()
flags("500")
out = sync()
ok("500" in out and "recurring invoices read" not in out and "worked out from its invoices" not in out, "a server error fails the step: " + out[-300:])
ok(billing() == before, "...and psa_billing is left as it was")

# a test server reads them the same way (StagingPsa passes the read through)
flags(ROWS)
out = phpv("echo Align\\Budget\\Billing::syncFromPsa(new Align\\Providers\\Psa\\StagingPsa(Align\\Providers\\Providers::psa()));")
ok("recurring invoices read from ITFlow" in out and float(billing()[1]["monthly"]) == 2150.0, "a test server reads ITFlow's recurring invoices too: " + out)

# ---- invoice history now knows quarters
cases = [
    ([["2026-03-01", 900], ["2026-06-01", 900], ["2026-09-01", 900]], "quarterly", 300),
    ([["2026-06-01", 500], ["2026-07-01", 500], ["2026-09-01", 500]], "monthly", 500),     # one month skipped: still monthly
    ([["2026-01-15", 900], ["2026-07-15", 900]], "quarterly", 300),                         # a quarter skipped: still quarterly
    ([["2025-01-31", 6000], ["2026-01-31", 6000]], "yearly", 500),
    ([["2026-04-01", 500], ["2026-05-01", 500], ["2026-08-01", 500], ["2026-09-01", 500]], "monthly", 500),  # two months cancelled: still monthly
    ([["2026-04-01", 500], ["2026-05-01", 500], ["2026-08-01", 500]], "monthly", 500),
]
for invs, label, per in cases:
    r = json.loads(phpv(f"echo json_encode(Align\\Budget\\Billing::schedule(json_decode({json.dumps(json.dumps(invs))}, true), '2026-09-30'));"))
    ok(r and r["label"] == label and round(r["amount"] / r["months"], 2) == per, f"schedule {[i[0] for i in invs]}: {label}, {per}/mo ({r})")
ok(phpv("var_dump(Align\\Budget\\Billing::schedule([['2026-02-01', 900], ['2026-05-01', 900]], '2026-09-30'));") == "NULL",
   "a quarterly schedule with nothing for 5 months has stopped")
ok(phpv("echo json_encode(Align\\Budget\\Billing::schedule([['2026-03-10', 900], ['2026-06-10', 900]], '2026-09-30'));") != "null",
   "...but one last billed 16 weeks ago is only weeks late, so it still counts")

# ---- invoice history: a draft a recurring invoice made counts; any other draft still doesn't
FAKE = r"""
$r = new ReflectionClass(Align\Providers\Psa\PsaProvider::class); $m = '';
foreach ($r->getMethods() as $f) {
    if (in_array($f->getName(), ['invoices', 'name', 'supports'], true)) continue;
    $ps = array_map(fn($p) => ($p->getType() ? $p->getType() . ' ' : '') . '$' . $p->getName() . ($p->isDefaultValueAvailable() ? ' = ' . var_export($p->getDefaultValue(), true) : ''), $f->getParameters());
    $m .= 'public function ' . $f->getName() . '(' . implode(', ', $ps) . ')' . ($f->getReturnType() ? ': ' . $f->getReturnType() : '') . ' { throw new Exception("not used"); }';
}
eval('$p = new class implements Align\Providers\Psa\PsaProvider { public function name(): string { return "Fake"; } public function invoices(): array { return json_decode(getenv("INV"), true); } public function supports(string $c): bool { return $c === "invoices"; } ' . $m . ' };');
echo Align\Budget\Billing::syncFromPsa(getenv("WRAP") ? new Align\Providers\Psa\StagingPsa($p) : $p);
"""
m1, m2 = day(-62), day(-31)
inv = [{"client_id": "3", "date": m1, "status": "Paid", "amount": 640, "recurring": True, "schedule": "77"},
       {"client_id": "3", "date": m2, "status": "Draft", "amount": 640, "recurring": True, "schedule": "77"},
       {"client_id": "2", "date": m2, "status": "Draft", "amount": 5000, "recurring": False, "schedule": None},
       {"client_id": "2", "date": m2, "status": "Paid", "amount": 300, "recurring": False, "schedule": None}]
out = phpv(FAKE, env={**ENV, "INV": json.dumps(inv)})
b = billing()
ok(b.get(3) and float(b[3]["monthly"]) == 640.0 and b[3]["detail"] == "1 monthly", f"a draft a recurring invoice made counts (ITFlow can leave one to check): {b.get(3)} {out}")
ok(b.get(2) and float(b[2]["monthly"]) == 300.0, f"a draft that isn't from a recurring invoice still isn't a charge: {b.get(2)}")
ok("didn't list" not in out and "worked out from its invoices" not in out, "a PSA that doesn't list recurring invoices at all (HaloPSA) gets no warning about it: " + out)
out = phpv(FAKE, env={**ENV, "INV": json.dumps(inv), "WRAP": "1"})
ok("didn't list" not in out and "worked out from its invoices" not in out and float(billing()[3]["monthly"]) == 640.0,
   "...nor on a test server, where StagingPsa wraps it (the capability is asked, not just the interface): " + out)

done()
