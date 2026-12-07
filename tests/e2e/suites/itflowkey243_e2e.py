"""2.43.0 The ITFlow API key goes in the X-API-Key header only. Current ITFlow refuses a key in the address (web
servers and proxies keep addresses in their access logs), and the mock does too: reads, writes and the connection
test all work with the header, the key never appears in an address or a request body, and a wrong key fails cleanly
without the key showing up on the page or in the audit log."""
import json, os
from lib import *

STATE = "/tmp/itflow-mock-state.json"


def elsewhere():
    """Requests where the mock saw the key outside the header (address or body)."""
    try:
        return json.load(open(STATE)).get("itflow_key_elsewhere", [])
    except (OSError, ValueError):
        return []


def set_state(**kw):
    try:
        st_ = json.load(open(STATE))
    except (OSError, ValueError):
        st_ = {}
    st_.update(kw)
    json.dump(st_, open(STATE, "w"))


def clear():
    set_state(itflow_key_elsewhere=[])


clear()
src = open(ROOT + "/src/Integrations/Itflow.php").read()
ok("'api_key'" not in src and "api_key=" not in src and "'X-API-Key' => $this->apiKey" in src,
   "the ITFlow client puts the key in the X-API-Key header and nowhere else")

admin = login("admin@example.com", "LongPassword123!")
r = admin.post(B + "/integrations/itflow/test", data={"_csrf": csrf(admin, "/integrations/itflow")})
ok("failed" not in flash(r.text).lower() and "ITFlow" in flash(r.text), "Test connection works with the key in the header: " + flash(r.text)[:100])

r = php('echo count(Align\\Integrations\\Itflow::fromSettings()->clients());')
ok(r.stdout.strip().isdigit() and int(r.stdout.strip()) > 0, "reads work (clients): " + (r.stdout + r.stderr)[-200:])
r = php('echo count(Align\\Integrations\\Itflow::fromSettings()->assets());')
ok(r.stdout.strip().isdigit(), "paged reads work (assets): " + (r.stdout + r.stderr)[-200:])

r = php('echo Align\\Integrations\\Itflow::fromSettings()->createTicket(1, "Header key test 243", "<p>made-up ticket</p>");')
ok(r.stdout.strip().isdigit(), "writes work (a ticket): " + (r.stdout + r.stderr)[-200:])
made = [t for t in json.load(open(STATE)).get("tickets_created", []) if t.get("ticket_subject") == "Header key test 243"]
ok(made and "api_key" not in made[-1] and made[-1].get("client_id") == 1, "the ticket's body carries no key: " + str(made[-1:] and sorted(made[-1])))

r = php('var_export(Align\\Integrations\\Itflow::fromSettings()->updateContact(1, 1, ["contact_title" => "Header key test"]));')
ok(r.stdout.strip() == "true", "a two-way write works (a contact update): " + (r.stdout + r.stderr)[-200:])
r = php('$i = Align\\Integrations\\Itflow::fromSettings(); echo $i->createAsset(1, ["asset_name" => "HDR-243", "asset_type" => "Desktop"]);')
ok(r.stdout.strip().isdigit(), "...and an asset create: " + (r.stdout + r.stderr)[-200:])
align("sync", "--quiet")
ok(elsewhere() == [], "a full sync, the test, reads and writes never sent the key in an address or a body: " + str(elsewhere()[:3]))

# a wrong key: refused and explained (ITFlow 26.12+), and the key isn't shown or logged even when the server repeats it
setting("itflow_api_key", "wrong-key-243-zz", secret=True)
set_state(itflow_echo_key=True)
r = admin.post(B + "/integrations/itflow/test", data={"_csrf": csrf(admin, "/integrations/itflow")})
ok("X-API-Key" in flash(r.text) and "26.12" in flash(r.text), "a wrong key fails the test, saying what to check: " + flash(r.text)[:200])
ok("wrong-key-243-zz" not in r.text, "...without the key on the page (the server repeated it)")
ok(not q("select 1 from audit_log where detail like %s", "%wrong-key-243-zz%"), "...or in the audit log")
r = php('try { Align\\Integrations\\Itflow::fromSettings()->createTicket(1, "x", "y"); } catch (Throwable $e) { echo $e->getMessage(); }')
ok("refused the API key" in r.stdout and "26.12" in r.stdout and "wrong-key-243-zz" not in r.stdout, "a refused write says the same, without the key: " + r.stdout[-200:])
set_state(itflow_echo_key=False)
setting("itflow_api_key", "itflow-key", secret=True)
r = admin.post(B + "/integrations/itflow/test", data={"_csrf": csrf(admin, "/integrations/itflow")})
ok("failed" not in flash(r.text).lower(), "the right key works again")
ok(elsewhere() == [], "still nothing outside the header")
done()
