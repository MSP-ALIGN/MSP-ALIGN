"""2.57.0 The checklist where each control saves itself. Short rows and details on demand; status, notes, owner and date saved
as they change, with Undo; two people at once; a lost connection; search, sections, filters and keys; several at once with
a question before raising a problem; proofs (upload, document, link, several, taken off) in the report, CSV, portal and API; a
gap on the roadmap, linked by its controls, and To do once it's done; the history and where each change came from;
matching answers with undo; viewers, other clients, CSRF; without JavaScript; a phone; 260 controls; the migration twice."""
import atexit, datetime, json, tempfile
from lib import *
from playwright.sync_api import sync_playwright

ADMIN = login("admin@example.com", "LongPassword123!"); TECH = login("tech@example.com", TECH_PASSWORD); VIEWER = login("viewer@example.com", "ViewerPassword123!")
TID = q("select id from users where email='tech@example.com'")[0]["id"]; TNAME = q("select name n from users where id=%s", TID)[0]["n"]
def cleanup():
    q("delete from roadmap_items where client_id in (select id from clients where name like 'Zk257%%')"); q("delete from documents where client_id in (select id from clients where name like 'Zk257%%')"); q("delete from clients where name like 'Zk257%%'")
cleanup(); atexit.register(cleanup)
q("insert into clients (name, source) values ('Zk257 Dental', 'manual'), ('Zk257 Other', 'manual')"); C, O = [r["id"] for r in q("select id from clients where name like 'Zk257%%' order by id")]
FW = {r["slug"]: r["id"] for r in q("select id, slug from compliance_frameworks")}; HP, PCI, L2 = FW["hipaa-security"], FW["pci-dss-4"], FW["cmmc-l2"]
ctl = lambda fw, ref: q("select id from compliance_controls where framework_id=%s and ref=%s", fw, ref)[0]["id"]
for f in (HP, PCI): q("insert into client_frameworks (client_id, framework_id) values (%s,%s)", C, f)
A1, A2, A3, A4 = [ctl(HP, r) for r in ("164.308(a)(1)(ii)(A)", "164.308(a)(1)(ii)(B)", "164.308(a)(1)(ii)(C)", "164.308(a)(2)")]
S = lambda c, cl=None: (q("select * from client_control_status where client_id=%s and control_id=%s", cl or C, c) or [{"status": "not_assessed", "notes": None, "owner": None, "evidence": None, "document_id": None, "due_date": None}])[0]
HI = lambda c: [dict(r, changes=json.loads(r["changes"])) for r in q("select * from client_control_history where client_id=%s and control_id=%s order by id", C, c)]
PR = lambda c: q("select * from control_proofs where client_id=%s and control_id=%s order by id", C, c)
BASE = f"/clients/{C}/compliance/{HP}"; CT = BASE + "/controls"
def P(code): r = php(code); return r.stdout + r.stderr[:300]
def post(s, path, files=None, **d): return s.post(B + path, data={"_csrf": csrf(s, "/"), **{k.replace("__", "[]"): v for k, v in d.items()}}, files=files, allow_redirects=False)
def base(c): r = S(c); return {f"base[{k}]": str(r[k] or "") for k in ("status", "notes", "evidence", "owner", "due_date")}
def doc(title, cl=C, **k): q("insert into documents (client_id, title, category, kind, status, body_html, published_html, published_version, portal_shared, created_by) values (%s,%s,'policy','page',%s,'<p>x</p>','<p>x</p>',1,%s,1)", cl, title, k.get("status", "active"), k.get("shared", 0)); return q("select max(id) i from documents")[0]["i"]
SHOT = os.environ.get("SHOTS")

# ---- the endpoints: one control
r = post(TECH, f"{CT}/{A1}", status="partial", notes="Zk257 plan", owner=TNAME, due_date="2026-01-05", **base(A1)); j = r.json()
ok(r.status_code == 200 and S(A1)["status"] == "partial" and S(A1)["notes"] == "Zk257 plan" and j["undo"] and "data-row" in j["rows"][str(A1)]["html"] and "Zk257 plan" in j["detail"] and j["summary"]["label"].endswith("%"), "a control saves by itself and answers with its row, details and the score")
h = HI(A1); ok(len(h) == 1 and h[0]["source"] == "person" and h[0]["user_name"] == TNAME and h[0]["changes"]["status"] == ["not_assessed", "partial"] and h[0]["framework"].startswith("HIPAA") and h[0]["ref"] == "164.308(a)(1)(ii)(A)", "the change is in its history, with who and what was there before")
ok(post(TECH, f"{CT}/{A1}", status="partial", **base(A1)).status_code == 200 and len(HI(A1)) == 1, "saving the same adds nothing")
old = base(A1); q("update client_control_status set notes='Zk257 theirs' where client_id=%s and control_id=%s", C, A1)
r = post(TECH, f"{CT}/{A1}", notes="Zk257 mine", **old); ok(r.status_code == 409 and S(A1)["notes"] == "Zk257 theirs" and "Zk257 theirs" in r.json()["conflict"] and "Zk257 mine" in r.json()["conflict"], "changed by somebody else meanwhile: refused, with both versions")
ok(post(TECH, f"{CT}/{A1}", owner=TNAME, status="not_met", **{**old, "base[notes]": "zz"}).status_code == 200 and S(A1)["status"] == "not_met" and S(A1)["notes"] == "Zk257 theirs", "somebody changed the notes, I change the status: no conflict, both stay"); post(TECH, f"{CT}/{A1}", status="partial", **base(A1))
ok(post(TECH, f"{CT}/{A1}", status="partial", notes="x").status_code == 409 and S(A1)["notes"] == "Zk257 theirs", "without what it started from nothing is written over")
for i in range(3): post(TECH, f"{CT}/{A1}", notes=f"Zk257 typing {i}", **base(A1))
h = HI(A1); ok(len(h) == 4 and h[-1]["changes"]["notes"] == ["Zk257 theirs", "Zk257 typing 2"], f"typing saved every few seconds is one entry in the history ({len(h)})")
u = post(TECH, f"{CT}/{A1}", status="met", **base(A1)).json()["undo"]; r = post(TECH, f"{CT}/undo", **{f"h[{A1}]": u[str(A1)]})
ok(r.status_code == 200 and S(A1)["status"] == "partial" and HI(A1)[-1]["source"] == "undo", "Undo puts the status back, and is recorded")
ok(post(TECH, f"{CT}/undo", **{f"h[{A1}]": u[str(A1)]}).status_code == 409, "a change can't be undone twice")
ok(post(TECH, f"{CT}/{A1}", status="zz", **base(A1)).status_code == 422 and post(TECH, f"{CT}/{A1}", due_date="2026-02-31", **base(A1)).status_code == 422, "a made-up status or date is refused")
ok([post(VIEWER, p, **d).status_code for p, d in ((f"{CT}/{A1}", {"status": "met"}), (f"{CT}/bulk", {"ids__": [A1]}), (f"{CT}/{A1}/proof", {"url": "https://a.example"}), (f"{CT}/project", {"ids__": [A1]}), (f"{CT}/undo", {}))] == [403] * 5 and VIEWER.get(B + f"{CT}/{A1}").status_code == 200, "viewers read, and change nothing")
ok(TECH.post(B + f"{CT}/{A1}", data={"status": "met"}).status_code == 419, "CSRF is checked")
pc = ctl(PCI, "1.1.1"); ok(post(TECH, f"{CT}/{pc}", status="met").status_code == 404 and post(TECH, f"/clients/{O}/compliance/{HP}/controls/{A1}", status="met").status_code == 404 and S(A1, O)["status"] == "not_assessed", "another framework's control, or a client without the framework: 404")

# ---- proofs
D1, D2, DX = doc("Zk257 Policy", shared=1), doc("Zk257 Draft", status="draft"), doc("Zk257 Theirs", O)
ok(post(TECH, f"{CT}/{A2}/proof", document_id=D1).status_code == 200 and S(A2)["document_id"] == D1 and len(PR(A2)) == 1, "a document as proof; the main document follows")
ok(post(TECH, f"{CT}/{A2}/proof", document_id=DX).status_code == 422 and post(TECH, f"{CT}/{A2}/proof", document_id=D1).status_code == 422 and post(TECH, f"{CT}/{A2}/proof", url="javascript:alert(1)").status_code == 422 and len(PR(A2)) == 1, "another client's document, the same one twice or a script address are refused")
post(TECH, f"{CT}/{A2}/proof", url="https://proof.example/a?b=1&c=2", label="Zk257 <b>Portal</b>")
pdf = open(ROOT + "/tests/e2e/fixtures/ai/invoice.pdf", "rb").read(); r = post(TECH, f"{CT}/{A2}/proof", files={"file": ("Zk257 scan report.pdf", pdf, "application/pdf")}); up = q("select * from documents where title='Zk257 scan report'")
ok(r.status_code == 200 and len(up) == 1 and up[0]["client_id"] == C and not up[0]["portal_shared"] and up[0]["status"] == "active" and len(PR(A2)) == 3 and S(A2)["document_id"] == D1, "an uploaded file becomes a client document, not shared, and a proof")
ok(post(TECH, f"{CT}/{A2}/proof", files={"file": ("x.exe", b"MZ123", "application/octet-stream")}).status_code == 422 and len(PR(A2)) == 3, "a file type Align doesn't take is refused")
post(TECH, f"{CT}/{A2}/proof", document_id=D2); t = TECH.get(B + f"{CT}/{A2}").text
ok("&lt;b&gt;Portal&lt;/b&gt;" in t and 'href="https://proof.example/a?b=1&amp;c=2" target="_blank" rel="noopener noreferrer"' in t and "shown to the client" in t and "· draft" in t, "listed, escaped, links safe")
post(TECH, f"{CT}/{A2}/proof/{PR(A2)[0]['id']}/remove"); ok(S(A2)["document_id"] == up[0]["id"] and len(PR(A2)) == 3 and D(D1)["status"] == "active" if (D := (lambda i: q("select * from documents where id=%s", i)[0])) else False, "taking the main one off: the next becomes the main one, the document stays")
post(TECH, f"{CT}/{A2}/proof", document_id=D1)
csvt = TECH.get(B + BASE + "/export").text; ok("Zk257 scan report; Zk257 Draft; Zk257 Policy" in csvt.replace("Zk257 <b>Portal</b> https://proof.example/a?b=1&c=2; ", ""), "the CSV lists every proof")
rep_ = TECH.get(B + f"/clients/{C}/report/compliance/{HP}").text; ok(all(x in rep_ for x in ("Zk257 scan report", "Zk257 Draft (draft)", "Zk257 Policy", "&lt;b&gt;Portal")), "so does the report")
pd = json.loads(P(f"echo json_encode(array_column(Align\\Reports\\ComplianceReport::data({C},{HP},true)['sections'] ?? [], null));")); ps = json.dumps(pd); ok("Zk257 Policy" in ps and "scan report" not in ps and "Draft" not in ps and "proof.example" not in ps and "Zk257 typing" not in ps, "the client's version names only the shared document")
post(ADMIN, f"/documents/{D2}/delete", confirm="DELETE"); ok(len(PR(A2)) == 3 and any(x["detail"] == "The document was deleted" for x in HI(A2)), "a deleted document is taken off, and the history says so")

# ---- the API
key = P("$k = Align\\Api\\Keys::create('Zk257 key', ['compliance:read','compliance:write'], null, null, 600, null, 1); foreach ($k as $v) if (is_string($v) && strlen($v) > 20) { echo $v; break; }"); api = lambda m, p_, **k: requests.request(m, B + "/api/v1" + p_, headers={"Authorization": "Bearer " + key}, **k)
r = api("GET", f"/clients/{C}/compliance/{HP}/controls?per_page=100"); a_ = next((x for x in (r.json().get("data") or []) if x["id"] == A2), {}); ok(len(a_.get("proofs", [])) == 3 and a_["document_id"] == up[0]["id"], f"the API lists the proofs ({r.status_code} {key[:12]})")
api("PATCH", f"/clients/{C}/compliance/{HP}/controls/{A2}", json={"owner": "Zk257 API"}); r = api("GET", f"/clients/{C}/compliance/{HP}/controls/{A2}/history"); h = r.json().get("data") or [{}]; ok(h[0].get("source") == "api" and h[0]["changes"][0] == {"field": "owner", "from": None, "to": "Zk257 API"}, f"and the history ({r.status_code})")
post(TECH, f"{CT}/{A2}", owner="", **base(A2))

for _ in range(2): api("PATCH", f"/clients/{C}/compliance/{HP}/controls/{A2}", json={"document_id": None})
ok(S(A2)["document_id"] is None and len(PR(A2)) == 2, "clearing document_id takes only that one off, however often it's sent"); api("PATCH", f"/clients/{C}/compliance/{HP}/controls/{A2}", json={"document_id": up[0]["id"]}); ok(S(A2)["document_id"] == up[0]["id"] and len(PR(A2)) == 3, "and setting it puts it back")
# two people answering untouched controls at the same moment
import threading
fresh = [r["id"] for r in q("select id from compliance_controls where framework_id=%s order by sort desc limit 24", HP)]; tk = csrf(TECH, "/"); ak = csrf(ADMIN, "/"); codes = []
def go(s, tk_, ids): codes.append(s.post(B + f"{CT}/bulk", data={"_csrf": tk_, "ids[]": ids, "set[]": ["owner"], "owner": "Zk257 T"}).status_code)
ts = [threading.Thread(target=go, args=(s, k, fresh[i::2])) for i, (s, k) in enumerate(((TECH, tk), (ADMIN, ak)))]; [t_.start() for t_ in ts]; [t_.join() for t_ in ts]; ok(codes == [200, 200] and q("select count(*) n from client_control_status where client_id=%s and owner='Zk257 T'", C)[0]["n"] == 24, f"two people changing untouched controls at once both succeed: {codes}"); q("delete from client_control_status where client_id=%s and owner='Zk257 T'", C)

# ---- several at once
post(TECH, f"{CT}/{A3}", status="not_met", **base(A3)); r = post(TECH, f"{CT}/bulk", **{"ids__": [A3, A4, pc], "set__": ["status", "owner"], "status": "met", "owner": "Zk257 Team"}); j = r.json()
ok(S(A3)["status"] == "not_met" and S(A3)["owner"] == "Zk257 Team" and S(A4)["status"] == "met" and j["raise"] == [A3] and "Not met" in j["raiseNames"][0] and S(pc)["status"] == "not_assessed", "several at once: a Not met is asked about, the rest changes, another framework's control is ignored")
post(TECH, f"{CT}/bulk", **{"ids__": [A3], "set__": ["status"], "status": "met", "replace": "1"}); ok(S(A3)["status"] == "met" and HI(A3)[-1]["source"] == "bulk", "and changed once confirmed")
post(TECH, f"{CT}/undo", **{f"h[{A3}]": HI(A3)[-1]["id"], f"h[{A4}]": HI(A4)[-1]["id"]}); ok(S(A3)["status"] == "not_met" and S(A4)["status"] == "not_assessed", "all undone together")

# ---- a gap on the roadmap
r = post(TECH, f"{CT}/project", **{"ids__": [A1, A3, A4]}); j = r.json(); pj = q("select r.* from roadmap_items r where client_id=%s", C)[0]
ok(r.status_code == 200 and "1 left out" in j["message"] and pj["status"] == "proposed" and len(q("select 1 from roadmap_item_controls where roadmap_item_id=%s", pj["id"])) == 2 and "Zk257" not in (pj["description"] or ""), "one project for the gaps ticked, without their notes; a control that isn't a gap is left out")
q("update roadmap_items set title='Zk257 renamed' where id=%s", pj["id"]); ok("Zk257 renamed" in TECH.get(B + f"{CT}/{A1}").text and "On the roadmap (Proposed)" in TECH.get(B + BASE + "/setup?step=6").text, "renamed, it's still linked, also in guided setup")
ok("Zk257 renamed" not in TECH.get(B + "/todo").text, "To do says nothing while it's open")
q("update roadmap_items set status='done', done_at=now() where id=%s", pj["id"]); t = H.unescape(TECH.get(B + "/todo").text); ok('Update 2 controls: "Zk257 renamed" is done' in t and f"?project={pj['id']}" in t, "done, To do asks to update its controls")
t = TECH.get(B + BASE + f"?project={pj['id']}").text; ok("Check each control below" in t and "They stay as they are" in t, "its link shows just those")
post(TECH, BASE + f"/projects/{pj['id']}/settle"); ok("Zk257 renamed" not in TECH.get(B + "/todo").text and S(A1)["status"] == "partial", "They stay as they are: To do stops, nothing changed")

# ---- where a change came from
q("insert ignore into client_frameworks (client_id, framework_id) values (%s,%s)", C, L2)
P(f"Align\\Compliance\\Setup::useEvidence({C},{FW['msp-baseline']},[]);"); g = json.loads(P(f"echo json_encode(Align\\Compliance\\Setup::groups({C},{L2})[0]);")); P(f"Align\\Compliance\\Setup::answer({C},{L2},'{g['key']}','yes','n');"); ok(HI(g["controls"][0]["id"])[-1]["source"] == "setup", "guided setup is named in the history")
P(f"Align\\Compliance\\Answers::write({C},{A4},['status'=>'met'],'api',['user'=>null]);"); ok("· API" in TECH.get(B + f"{CT}/{A4}").text or "API" in TECH.get(B + f"{CT}/{A4}").text, "so is the API")

# ---- the page
with sync_playwright() as pw:
    br = pw.chromium.launch()
    def page(s, w=1400, h_=900, **k):
        c = br.new_context(viewport={"width": w, "height": h_}, **k); c.add_cookies([{"name": x.name, "value": x.value, "url": B} for x in s.cookies]); p = c.new_page(); p.js = []; p.on("pageerror", lambda e: p.js.append(str(e))); return p
    p = page(TECH); row = lambda c, pg=None: (pg or p).locator(f"#c{c}"); it = lambda c, pg=None: (pg or p).locator(f".ck-item:has(#c{c})")
    def until(f, n=40):
        for _ in range(n):
            if f(): return True
            p.wait_for_timeout(100)
        return False
    p.goto(B + BASE); n = p.evaluate("[document.querySelectorAll('.ck-row').length, document.documentElement.scrollHeight, document.querySelectorAll('#checklist textarea').length]")
    ok(n[0] == 48 and n[2] == 0 and n[1] < 4200, f"48 short rows, no boxes until one is opened, {n[1]}px tall (9,179 before)")
    if SHOT: p.screenshot(path=SHOT + "/k1.png")
    row(A2).locator('[data-ck-status="met"]').click(); ok(until(lambda: S(A2)["status"] == "met") and until(lambda: "Saved" in row(A2).inner_text()), "a status saves when pressed, and says Saved")
    row(A2).get_by_text("Undo").click(); ok(until(lambda: S(A2)["status"] == "not_assessed") and until(lambda: row(A2).get_attribute("data-status") == "not_assessed"), "Undo right there")
    row(A2).locator("[data-ck-open]").click(); d = it(A2); d.locator("[data-ck-field=notes]").wait_for(); d.locator("[data-ck-field=notes]").fill("Zk257 typed here"); d.locator("[data-ck-field=owner]").focus()
    ok(until(lambda: S(A2)["notes"] == "Zk257 typed here"), "notes save when the box is left"); d.locator("[data-ck-field=owner]").type("Zk257 Me"); ok(until(lambda: S(A2)["owner"] == "Zk257 Me", 60) and d.locator("[data-ck-field=owner]").input_value() == "Zk257 Me", "and while typing, after a pause, without losing the box")
    if SHOT: d.locator("[data-ck-history] summary").click(); p.wait_for_timeout(300); p.screenshot(path=SHOT + "/k2.png")
    # two people
    p2 = page(ADMIN); p2.goto(B + BASE + f"?open={A2}"); p2.locator(f"#ck-notes-{A2}").fill("Zk257 admin says"); p2.locator(f"#ck-owner-{A2}").focus(); ok(until(lambda: S(A2)["notes"] == "Zk257 admin says"), "a second person saves the same control")
    d.locator("[data-ck-field=notes]").fill("Zk257 I say"); d.locator("[data-ck-field=owner]").focus(); cf = p.locator(f'[data-ck-conflict="{A2}"]'); cf.wait_for()
    ok("Zk257 admin says" in cf.inner_text() and "Zk257 I say" in cf.inner_text() and S(A2)["notes"] == "Zk257 admin says", "both versions show in the row; theirs is kept")
    if SHOT: p.screenshot(path=SHOT + "/k3.png")
    nt = d.locator("[data-ck-field=notes]"); ow = d.locator("[data-ck-field=owner]"); nt.fill("Zk257 I say more"); ow.focus(); p.wait_for_timeout(3200)
    ok(S(A2)["notes"] == "Zk257 admin says", "typing on doesn't get past the question"); cf.get_by_text("Use mine").click(); ok(until(lambda: S(A2)["notes"] == "Zk257 I say more") and until(lambda: cf.count() == 0), "Use mine saves what the box holds now")
    nt.press_sequentially(" x", delay=5); theirs = lambda v_: (q("update client_control_status set notes=%s where client_id=%s and control_id=%s", v_, C, A2)); theirs("Zk257 theirs 2"); p.wait_for_timeout(100); cf.wait_for(); nt.focus(); cf.get_by_text("Keep theirs").click(); p.wait_for_timeout(3000)
    ok(S(A2)["notes"] == "Zk257 theirs 2" and nt.input_value() == "Zk257 theirs 2" and cf.count() == 0, "Keep theirs keeps theirs, also when the cursor was still in the box")
    theirs("Zk257 theirs 3"); row(A2).locator('[data-ck-status="partial"]').click(); ok(until(lambda: S(A2)["status"] == "partial") and cf.count() == 0, "somebody changed the notes, I press a status: no question"); ok(until(lambda: nt.input_value() == "Zk257 theirs 3") and S(A2)["notes"] == "Zk257 theirs 3", "and the notes box shows theirs, so the next letter doesn't undo them")
    # a conflict about one thing leaves the rest alone; a file added meanwhile doesn't hide a change
    q("update client_control_status set status='na' where client_id=%s and control_id=%s", C, A2); nt.fill("Zk257 and a note"); row(A2).locator('[data-ck-status="met"]').click(); cf.wait_for(); ok("Zk257 and a note" not in cf.inner_text(), "the question names only what clashes"); cf.get_by_text("Keep theirs").click(); ok(until(lambda: S(A2)["notes"] == "Zk257 and a note") and S(A2)["status"] == "na", "Keep theirs for the status still saves my note")
    theirs("Zk257 theirs 4"); nt.fill("Zk257 mine 4"); d.locator("[data-ck-link]").click(); d.locator("[data-ck-url]").fill("https://four.example/z"); d.locator("[data-ck-addlink]").click(); cf.wait_for(); ok(S(A2)["notes"] == "Zk257 theirs 4", "adding a proof while typing doesn't write over a colleague's note"); cf.get_by_text("Use mine").click(); until(lambda: S(A2)["notes"] == "Zk257 mine 4")
    nt.fill("Zk257 hello "); p.wait_for_timeout(3400); nt.press_sequentially("world", delay=5); ok(nt.input_value() == "Zk257 hello world", "a pause after a space doesn't eat the space"); ow.focus(); until(lambda: S(A2)["notes"] == "Zk257 hello world")
    p.route("**/controls/*", lambda r_: (time.sleep(0.7), r_.continue_()) if r_.request.method == "GET" else r_.continue_()); row(A3).locator("[data-ck-open]").click(); row(A3).locator('[data-ck-status="partial"]').click(); ok(until(lambda: it(A3).locator("[data-ck-field=notes]").is_visible(), 60), "a status pressed before the details arrive: they still show"); p.unroute("**/controls/*"); row(A3).locator("[data-ck-open]").click()
    # Use this answer, then a status pressed after it: the last press counts, sent, waiting or failed
    m0 = ctl(HP, "164.312(d)"); mm = q("select c.id from compliance_controls c where c.framework_id=%s and c.ref='IA.L2-3.5.3'", L2)[0]["id"]; q("replace into client_control_status (client_id, control_id, status) values (%s,%s,'met')", C, mm); q("replace into client_control_status (client_id, control_id, status) values (%s,%s,'not_met')", C, m0)
    p.goto(B + BASE + f"?open={m0}"); us = it(m0).locator("[data-ck-use][data-status=met]").first; it(m0).locator("details.xw").evaluate("d => d.open = true"); mn = it(m0).locator("[data-ck-field=notes]")
    p.route("**/controls/**", lambda r_: (time.sleep(0.6), r_.continue_()) if r_.request.method == "POST" else r_.continue_())
    mn.fill("Zk257 before"); us.click(); row(m0).locator('[data-ck-status="not_met"]').click(); p.wait_for_timeout(3000); ok(S(m0)["status"] == "not_met" and S(m0)["notes"] == "Zk257 before" and p.locator(f'[data-ck-conflict="{m0}"]').count() == 0, "Use this answer taken back before it went: it doesn't go"); p.unroute("**/controls/**")
    p.route("**/controls/*", lambda r_: r_.abort() if r_.request.method == "POST" else r_.continue_()); it(m0).locator("details.xw").evaluate("d => d.open = true"); us.click(); row(m0).locator('[data-ck-status="partial"]').click(); until(lambda: "Not saved" in row(m0).inner_text()); p.unroute("**/controls/*"); row(m0).get_by_text("Try again").click(); ok(until(lambda: S(m0)["status"] == "partial") and not p.wait_for_timeout(700) and S(m0)["status"] == "partial", "nor after it failed: the status pressed since is saved")
    ok(us.get_attribute("aria-disabled") != "true", "and its button works again"); row(m0).locator('[data-ck-status="met"]').click(); row(m0).locator('[data-ck-status="na"]').click(); row(m0).locator('[data-ck-status="not_met"]').click(); ok(until(lambda: S(m0)["status"] == "not_met") and p.locator(f'[data-ck-conflict="{m0}"]').count() == 0, "three quick presses: no question about my own change")
    q("update client_control_status set owner='Bo\nSmith' where client_id=%s and control_id=%s", C, m0); p.goto(B + BASE + f"?open={m0}"); it(m0).locator("[data-ck-field=owner]").fill("Bo Jones"); it(m0).locator("[data-ck-field=notes]").focus(); ok(until(lambda: S(m0)["owner"] == "Bo Jones"), "an owner stored on two lines can be changed")
    p.goto(B + BASE + f"?open={A2}"); d = it(A2); nt = d.locator("[data-ck-field=notes]"); ow = d.locator("[data-ck-field=owner]"); nt.wait_for()
    # a slow server: quick changes, typing between
    slow = lambda r_: (time.sleep(0.6), r_.continue_()) if r_.request.method == "POST" else r_.continue_(); p.route("**/controls/**", slow)
    row(A2).locator('[data-ck-status="met"]').click(); row(A2).locator('[data-ck-status="not_met"]').click(); ok(until(lambda: S(A2)["status"] == "not_met", 60) and until(lambda: "Saved" in row(A2).inner_text(), 60) and S(A2)["status"] == "not_met" and row(A2).locator('[data-ck-status="not_met"]').get_attribute("aria-pressed") == "true", "a status corrected at once: the last one pressed is saved")
    row(A2).locator('[data-ck-status="met"]').click(); nt.fill("Zk257 one"); ow.focus(); nt.focus(); nt.press("End"); nt.press_sequentially(" two", delay=5); ok(until(lambda: S(A2)["notes"] == "Zk257 one two", 90) and S(A2)["status"] == "met", "text typed while saves are under way is saved too")
    nt.fill("Zk257 then a file"); d.locator("[data-ck-link]").click(); d.locator("[data-ck-url]").fill("https://three.example/y"); p.wait_for_timeout(1500); ok(d.locator("[data-ck-url]").is_visible() and d.locator("[data-ck-url]").input_value() == "https://three.example/y", "a save's answer doesn't close the link form being filled in"); h_f = d.locator("[data-ck-file]").element_handle()
    nt.fill("Zk257 then a file 2"); ow.focus(); p.wait_for_timeout(900); ok(h_f.evaluate("e => e.isConnected"), "or replace the file button while a file is being chosen"); d.locator("[data-ck-link]").click(); p.unroute("**/controls/**")
    # a lost connection
    p.route("**/controls/*", lambda r_: r_.abort() if r_.request.method == "POST" else r_.continue_()); d.locator("[data-ck-field=notes]").fill("Zk257 offline"); d.locator("[data-ck-field=owner]").focus()
    ok(until(lambda: "Not saved" in row(A2).inner_text()) and d.locator("[data-ck-field=notes]").input_value() == "Zk257 offline", "no connection: it says Not saved and keeps the text")
    row(A2).locator('[data-ck-status="na"]').click(); p.wait_for_timeout(500); ok("Not saved" in row(A2).inner_text() and p.evaluate("() => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; }"), "and leaving the page asks"); p.unroute("**/controls/*"); row(A2).get_by_text("Try again").click(); ok(until(lambda: S(A2)["notes"] == "Zk257 offline" and S(A2)["status"] == "na"), "Try again saves everything that waited")
    ok(until(lambda: not p.evaluate("() => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; }")), "then leaving doesn't ask")
    p.evaluate("document.getElementById('checklist').dataset.csrf = 'old'"); row(A2).locator('[data-ck-status="met"]').click(); ok(until(lambda: S(A2)["status"] == "met"), "signed in again in another tab: it fetches the new token and saves")
    # proofs on the page
    d.locator("[data-ck-link]").click(); d.locator("[data-ck-url]").fill("https://two.example/x"); d.locator("[data-ck-addlink]").click(); ok(until(lambda: d.locator('a[href="https://two.example/x"]').count() == 1), "a link is added on the control")
    with tempfile.TemporaryDirectory() as td:
        fp = td + "/Zk257 photo.pdf"; open(fp, "wb").write(pdf); d.locator("[data-ck-file]").set_input_files(fp); ok(until(lambda: d.get_by_text("Zk257 photo").count() >= 1), "a file is uploaded there")
    k_ = d.locator("[data-ck-unproof]").count(); d.locator("[data-ck-unproof]").first.click(); p.locator("[data-align-confirm-ok]").click(); ok(until(lambda: d.locator("[data-ck-unproof]").count() == k_ - 1), "and taken off again")
    # finding
    p.locator("[data-ck-search]").fill("risk analysis"); v = p.locator(".ck-item:not([hidden]) .ck-row"); ok(0 < v.count() < 5 and row(A1).is_visible(), f"search by words ({v.count()})"); p.locator("[data-ck-search]").fill("164.312(d)"); ok(v.count() == 1, "or by number")
    p.locator("[data-ck-search]").fill("zzzz"); ok(p.locator("[data-ck-none]").is_visible(), "nothing found says so"); p.locator("[data-ck-clear]").click(); ok(v.count() == 48, "and Show all brings them back")
    p.locator('[data-ck-filter="overdue"]').click(); ok(v.count() == 1 and row(A1).is_visible() and p.url.endswith("?filter=overdue"), "Overdue"); p.locator('[data-ck-filter="mine"]').click(); ok(v.count() == 1 and row(A1).is_visible(), "Mine: the ones I own")
    p.locator('[data-ck-filter="open"]').click(); c0 = v.count(); row(A1).locator('[data-ck-status="met"]').click(); ok(until(lambda: S(A1)["status"] == "met") and row(A1).is_visible() and v.count() == c0, "a control just answered stays until the filter changes"); p.locator('[data-ck-filter="noproof"]').click(); ok(row(A1).is_visible(), "Met without proof is under No proof"); p.locator('[data-ck-filter=""]').click()
    p.locator("[data-ck-section]").select_option(index=2); ok(p.locator("[data-ck-sec]:not([hidden])").count() == 1, "one section"); p.locator("[data-ck-section]").select_option("")
    # keys
    p.locator("body").click(position={"x": 5, "y": 5}); p.keyboard.press("/"); ok(p.evaluate("document.activeElement.matches('[data-ck-search]')"), "/ goes to the search"); p.keyboard.press("ArrowDown"); p.keyboard.press("ArrowDown"); p.keyboard.press("ArrowDown"); p.keyboard.press("ArrowDown"); at = p.evaluate("document.activeElement.closest('.ck-row').dataset.row"); p.keyboard.press("3")
    ok(until(lambda: S(int(at))["status"] == "partial") and until(lambda: p.evaluate("document.activeElement.closest('.ck-row')?.dataset.row") == at), "arrows move, 3 sets Partial, and the place is kept"); p.keyboard.press("Enter"); it(int(at)).locator("[data-ck-field=notes]").wait_for(); it(int(at)).locator("[data-ck-field=notes]").press_sequentially("Zk257 quick", delay=5); p.wait_for_timeout(900); ok(it(int(at)).locator("[data-ck-field=notes]").input_value() == "Zk257 quick", "typing right after opening isn't lost when the details arrive"); ok(until(lambda: it(int(at)).locator("[data-ck-field=notes]").count() == 1), "Enter opens it")
    it(int(at)).locator("[data-ck-field=notes]").focus(); p.keyboard.type("1 2"); ok(it(int(at)).locator("[data-ck-field=notes]").input_value().endswith("1 2") and S(int(at))["status"] == "partial", "numbers typed in a box are text")
    # several
    q("update client_control_status set status='not_met' where client_id=%s and control_id=%s", C, A3); p.goto(B + BASE)
    for c in (A3, A4): row(c).locator("[data-ck-tick]").check()
    p.locator("[data-ck-bstatus]").select_option("met"); p.locator("[data-ck-bapply]").click(); m = p.locator("[data-ck-msg]"); ok(until(lambda: "problem recorded" in m.inner_text()) and S(A3)["status"] == "not_met", "changing several asks about the one with a problem")
    if SHOT: p.screenshot(path=SHOT + "/k4.png")
    a4 = S(A4)["status"]; m.get_by_text("Change 1 too").click(); ok(until(lambda: S(A3)["status"] == "met") and until(lambda: "Undo" in m.inner_text()), "and changes it on a yes"); m.get_by_text("Undo").click(); ok(until(lambda: S(A3)["status"] == "not_met"), "Undo takes back both steps")
    # matching answers
    m1 = ctl(L2, "IA.L2-3.5.3"); q("replace into client_control_status (client_id, control_id, status, notes) values (%s,%s,'met','Zk257 matched')", C, m1); p.goto(B + f"/clients/{C}/compliance/{PCI}"); b = p.locator("#xw-fill-all"); w = int(b.get_attribute("data-count")); before = q("select count(*) n from client_control_status s join compliance_controls c on c.id=s.control_id where s.client_id=%s and c.framework_id=%s and s.status='met'", C, PCI)[0]["n"]
    ok(p.locator(".ck-row").count() == 260 and w > 0, f"PCI: 260 rows, {w} to fill"); b.click(); p.locator("[data-align-confirm-ok]").click(); cnt = lambda: q("select count(*) n from client_control_status s join compliance_controls c on c.id=s.control_id where s.client_id=%s and c.framework_id=%s and s.status<>'not_assessed'", C, PCI)[0]["n"]
    ok(until(lambda: cnt() >= before + w) and q("select count(*) n from client_control_history where client_id=%s and source='match' and framework like 'PCI%%'", C)[0]["n"] == w, "Fill answers them, named as matching answers"); p.locator("[data-ck-msg]").get_by_text("Undo").click(); ok(until(lambda: cnt() == 0), "and all of it can be undone")
    size = len(TECH.get(B + f"/clients/{C}/compliance/{PCI}").content); ok(size < 1_200_000, f"260 controls: {size // 1024} KB")
    ok(not p.js and not p2.js, "no script errors: " + str(p.js + p2.js)[:300])
    # viewer; no JavaScript; phone
    pv = page(VIEWER); pv.goto(B + BASE + f"?open={A2}"); ok(pv.locator("[data-ck-status]").first.is_disabled() and pv.locator(f"#ck-notes-{A2}").is_disabled() and pv.locator("[data-ck-tick], [data-ck-file]").count() == 0, "a viewer sees it all and can't change it")
    pn = page(TECH, java_script_enabled=False); pn.goto(B + BASE + "?filter=met"); a0 = pn.locator(".ck-row:visible").count(); ok(a0 == q("select count(*) n from client_control_status s join compliance_controls c on c.id=s.control_id where s.client_id=%s and c.framework_id=%s and s.status='met'", C, HP)[0]["n"], "without JavaScript the filters are links")
    pn.goto(B + BASE); row(A4, pn).locator("[data-ck-open]").click(); pn.locator(f"#ck-notes-{A4}").fill("Zk257 no script"); pn.locator("noscript select, select[name$='[status]']").first.select_option("partial"); pn.locator(".ck-body button.btn-primary").press("Enter"); pn.wait_for_load_state(); ok(S(A4)["notes"] == "Zk257 no script" and S(A4)["status"] == "partial", "and an opened control has a Save button")
    ph = page(TECH, 390, 844); ph.goto(B + BASE); o = ph.evaluate("document.documentElement.scrollWidth - innerWidth"); bb = row(A2, ph).locator('[data-ck-status="met"]').bounding_box(); ok(o <= 0 and bb["height"] >= 40, f"a phone: nothing runs off the side, buttons are big enough ({o}, {bb['height']})")
    row(A2, ph).locator("[data-ck-open]").click(); ph.locator(f"#ck-notes-{A2}").wait_for(); ok(ph.evaluate("document.documentElement.scrollWidth - innerWidth") <= 0, "also with a control open")
    if SHOT: ph.screenshot(path=SHOT + "/k5.png")
    br.close()

# ---- reviewed today moves the next review on; the migration again
q("update client_frameworks set next_review='2025-01-01' where client_id=%s and framework_id=%s", C, HP); post(TECH, BASE, mark_reviewed=1, next_review="2025-01-01", next_review_was="2025-01-01"); r = q("select * from client_frameworks where client_id=%s and framework_id=%s", C, HP)[0]; ok(r["last_reviewed"] == r["last_reviewed"] and r["next_review"] > datetime.date.today(), f"Mark reviewed today moves an overdue review on a year: {r['next_review']}")
n0 = (len(q("select 1 from control_proofs")), len(q("select 1 from client_control_history"))); mg = "(require '" + ROOT + "/db/migrations/115_checklist.php')(); echo 'ok';"; ok(P(mg) == "ok" and n0 == (len(q("select 1 from control_proofs")), len(q("select 1 from client_control_history"))), "the migration can run again")
q("delete from control_proofs where client_id=%s", C); q("update client_control_status set document_id=%s where client_id=%s and control_id=%s", D1, C, A2); P(mg); ok([x["document_id"] for x in PR(A2)] == [D1], "and brings today's linked documents over as the first proof")
done()
