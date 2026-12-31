"""2.58.0 Simpler documents. Add document (template, file, blank; one the client has already; a document that counts as a
required one); one next step from draft to signed; the date and version filled in at publish; the full-review question,
sharing and replacing an open request; Keep mine keeps the other text; a new title isn't an unpublished change; blanks (keep, fill
all, on a phone); Status, filters and Mine; Ctrl K; To do for the owner; the last reminder; files and our own documents;
viewers, other clients; the migration twice."""
import atexit, datetime, json
from lib import *
from playwright.sync_api import sync_playwright

ADMIN = login("admin@example.com", "LongPassword123!"); TECH = login("tech@example.com", TECH_PASSWORD); VIEWER = login("viewer@example.com", "ViewerPassword123!")
TID = q("select id from users where email='tech@example.com'")[0]["id"]; AID = q("select id from users where email='admin@example.com'")[0]["id"]
def cleanup():
    q("delete from documents where title like 'Zd258%%' or client_id in (select id from clients where name like 'Zd258%%')"); q("delete from clients where name like 'Zd258%%'")
cleanup(); atexit.register(cleanup)
q("insert into clients (name, source) values ('Zd258 Dental', 'manual'), ('Zd258 Other', 'manual')"); C, O = [r["id"] for r in q("select id from clients where name like 'Zd258%%' order by id")]
FW = q("select id from compliance_frameworks where slug='hipaa-security'")[0]["id"]; q("insert into client_frameworks (client_id, framework_id) values (%s,%s)", C, FW)
q("insert into contacts (client_id, name, title, email, is_primary) values (%s,'Zed Signer','Owner','zed@zd258.example',1)", C); K = q("select id from contacts where client_id=%s", C)[0]["id"]
T = {r["slug"]: r["id"] for r in q("select id, slug from document_templates where slug is not null")}
D = lambda i: q("select * from documents where id=%s", i)[0]
def P(code): r = php(code); return r.stdout + r.stderr[:400]
def post(s, path, files=None, **d): return s.post(B + path, data={"_csrf": csrf(s, "/"), **d}, files=files, allow_redirects=False)
get = lambda s, path: s.get(B + path).text
def doc(title, body="<p>Text</p>", cl=C, **k):
    q("insert into documents (client_id, title, category, kind, status, body_html, published_html, published_version, review_due, owner_id, portal_shared, created_by, template_id) values (%s,%s,'policy','page',%s,%s,%s,%s,%s,%s,0,1,%s)", cl, title, k.get("status", "active"), k.get("draft", body), None if k.get("status") == "draft" else body, 0 if k.get("status") == "draft" else 1, k.get("due", "2099-01-01"), k.get("owner"), k.get("tpl"))
    return q("select max(id) i from documents where title=%s", title)[0]["i"]
def req(d, status, **k):
    q("insert into doc_sign_requests (document_id, client_id, kind, title, status, doc_version, doc_content_hash, source_file, source_name, source_hash, source_pages, resign_on_change, link_days, sent_at, expires_at, sent_by) values (%s,%s,'signature',%s,%s,1,%s,'x','x.pdf','x',1,1,30,%s,%s,1)", d, C, D(d)["title"], status, k.get("hash", P(f"echo Align\\Docs\\Signing::contentHash(Align\\Docs\\Documents::load({d}));")), k.get("sent", datetime.datetime.now()), k.get("until", datetime.datetime.now() + datetime.timedelta(days=20)))
    r = q("select max(id) i from doc_sign_requests where document_id=%s", d)[0]["i"]
    q("insert into doc_sign_signers (request_id, contact_id, name, email, status, sort) values (%s,%s,'Zed Signer','zed@zd258.example',%s,0)", r, K, "signed" if status in ("completed", "countersign") else "waiting"); return r
step = lambda d: re.search(r'id="doc-next" class="([^"]*)" data-step="([a-z]+)"', get(TECH, f"/documents/{d}"))

# ---- Add document
t = get(TECH, f"/documents/add?client={C}"); ok("From a template" in t and "Upload a file" in t and "Blank page" in t and t.index('data-template="hipaa-risk-analysis"') < t.index('data-template="wisp-ftc"') and "Required by HIPAA" in t, "one question, the documents the client still needs first")
ok("Who is it for?" in get(TECH, "/documents/add") and "Zd258 Dental" in get(TECH, "/documents/add"), "from Documents it asks who it's for")
ok('/documents/add' not in get(VIEWER, f"/clients/{C}/documents") and VIEWER.get(B + "/documents/add").status_code == 403 and post(VIEWER, f"/clients/{C}/required-documents", template_id=1, document_id=1).status_code == 403, "not for viewers")
ov = get(TECH, f"/clients/{C}/documents"); ck = get(TECH, f"/clients/{C}/compliance/{FW}")
ok(f'/documents/add?client={C}&amp;template={T["hipaa-risk-analysis"]}" data-start>Start' in ov and "data-start>Start" in ck and "Create from template" not in ck, "each missing one has a single Start, on the documents page and the checklist")
t = get(TECH, f"/documents/add?client={C}&template={T['incident-response']}"); ok("Answer its questions first" in t and "Make the draft now" in t and "Upload their own" in t and "Draft with AI" not in t, "how to start it (no AI while it's off)")
r = post(TECH, "/documents", client_id=C, template_id=T["incident-response"]); A = int(r.headers["location"].split("/")[-1]); d = D(A)
ok(d["status"] == "draft" and d["portal_shared"] == 0 and 'data-field="effective_date"' in d["body_html"] and "the day it's published" in d["body_html"] and str(datetime.date.today().year) + " ·" not in d["body_html"][:600], "the draft isn't shared, and says its date comes when it's published")
r = post(TECH, "/documents", client_id=C, template_id=T["incident-response"]); t = get(TECH, r.headers["location"]); ok("documents/add" in r.headers["location"] and "already has this document" in t and f"/documents/{A}" in t and "Make another" in t, "it has one already: says so and offers to open it")
r = post(TECH, "/documents", client_id=C, template_id=T["incident-response"], again=1); ok(D(int(r.headers["location"].split("/")[-1]))["template_id"] == T["incident-response"], "or to make another"); q("delete from documents where id=%s", int(r.headers["location"].split("/")[-1]))
PDF = b"%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF"
r = post(TECH, "/documents/upload", files={"file": ("Our own risk work.pdf", PDF, "application/pdf")}, client_id=C, counts_as=T["hipaa-risk-analysis"], category="assessment"); F = int(r.headers["location"].split("/")[-1])
ov = get(TECH, f"/clients/{C}/documents"); ok(f'data-required="hipaa-risk-analysis" data-action="ok"' in ov and "Our own risk work" in ov and "Counts as the" in ov and D(F)["portal_shared"] == 0, "the client's own PDF counts as the required one, whatever it's called")
post(TECH, f"/clients/{C}/required-documents", template_id=T["hipaa-risk-analysis"], document_id=0); ok('data-required="hipaa-risk-analysis" data-action="create"' in get(TECH, f"/clients/{C}/documents") and D(F), "Undo: missing again, the file stays")
X = doc("Zd258 theirs", cl=O); post(TECH, f"/clients/{C}/required-documents", template_id=T["hipaa-risk-analysis"], document_id=X); ok(not q("select 1 from client_required_documents where client_id=%s", C), "another client's document can't count")
post(TECH, f"/clients/{C}/required-documents", template_id=T["hipaa-risk-analysis"], document_id=F); q("update documents set status='archived' where id=%s", F); ok('data-required="hipaa-risk-analysis" data-action="create"' in get(TECH, f"/clients/{C}/documents"), "an archived one stops counting"); q("update documents set status='active' where id=%s", F)

# ---- publishing
def publish(d, **k): return post(TECH, f"/documents/{d}/publish", base_version=D(d)["version"], **k)
publish(A, share=1); d = D(A); today = P("echo Align\\Fmt::date(time(), 'long');")
ok(d["status"] == "active" and d["portal_shared"] == 1 and f">{today}</span>" in d["published_html"] and d["published_html"] == d["body_html"] and str(d["review_due"]) > str(datetime.date.today()), "publish: dated today, shared because it was ticked, its review a year on")
W = int(post(TECH, "/documents", client_id=C, template_id=T["wisp-ftc"]).headers["location"].split("/")[-1]); publish(W); ok('data-field="version" data-value="1">1<' in D(W)["published_html"] and D(W)["portal_shared"] == 0, "its version is 1, and it isn't shared unless asked")
q("update documents set body_html=concat(body_html,'<p>more</p>'), review_due='2026-02-02', version=version+1 where id=%s", W); publish(W, review=0); d = D(W); ok('data-value="2">2<' in d["published_html"] and str(d["review_due"]) == "2026-02-02", "a small change: version 2, and the review stays when it was")
q("update documents set body_html=concat(body_html,'<p>more</p>'), version=version+1 where id=%s", W); publish(W, review=1); ok(str(D(W)["review_due"]) > str(datetime.date.today()), "the full review moves it on")
q("update documents set body_html=replace(body_html,'data-value=\"3\">3<','data-value=\"3\">2026-B<'), version=version+1 where id=%s", W); publish(W); ok(">2026-B<" in D(W)["published_html"], "a version somebody wrote by hand is theirs")
q("update documents set body_html='<p>theirs</p>', version=version+1, updated_by=%s where id=%s", AID, W); r = post(TECH, f"/documents/{W}/save", base_version=1, body="<p>mine</p>", force=1)
ok(r.json()["ok"] and "mine" in D(W)["body_html"] and q("select body_html b from document_versions where document_id=%s and note like '%%Keep mine%%'", W)[0]["b"] == "<p>theirs</p>", "Keep mine keeps the other person's text in the history")
L = doc("Zd258 long", "<p>a</p>"); r = post(TECH, f"/documents/{L}/save", base_version=1, title="Zd258 longer", review_due="2098-01-01").json(); ok(r["ok"] and not r["pending"] and D(L)["title"] == "Zd258 longer", "a new title or review date isn't an unpublished change")

# ---- the next step
def is_(d, s, m): x = step(d); ok(x and x.group(2) == s, f"{m} ({x and x.group(2)})")
N = doc("Zd258 step", "<p>Backups [quarterly]</p>", status="draft"); is_(N, "blanks", "a draft with blanks: fill them"); q("update documents set body_html='<p>ok</p>' where id=%s", N); is_(N, "activate", "then publish")
publish(N); is_(N, "sign", "then send for signature"); post(TECH, f"/documents/{N}/no-sign", on=1); is_(N, "ok", "or say it doesn't need one: up to date"); post(TECH, f"/documents/{N}/no-sign", on=0)
R1 = req(N, "sent"); is_(N, "waiting", "waiting for the client"); q("update doc_sign_requests set status='countersign' where id=%s", R1); is_(N, "countersign", "then for us")
q("update doc_sign_requests set status='completed', completed_at=now() where id=%s", R1); is_(N, "ok", "signed: up to date"); q("update documents set published_html='<p>new</p>', body_html='<p>new</p>' where id=%s", N); is_(N, "resign", "a newer text than the one signed isn't up to date")
q("update documents set published_html='<p>[date]</p>', body_html='<p>[date]</p>' where id=%s", N); is_(N, "blanks", "nor is a published one with blanks")
U = doc("Zd258 out", "<p>v1</p>", draft="<p>v2</p>"); R2 = req(U, "sent"); t = get(TECH, f"/documents/{U}"); ok("data-publish-open" in t and 'id="modal-archive"' in t and "Was this the full review?" in t and "Share it in Zd258 Dental" in t, "publishing asks about the review, sharing, and the version still out for signature")
publish(U, replace=1); s = q("select id, status, doc_version v from doc_sign_requests where document_id=%s order by id", U); ok([x["status"] for x in s] == ["cancelled", "sent"] and s[1]["v"] == 2, f"replaced: the new version goes to the same people, the old links stop ({s})")
post(TECH, f"/documents/{U}/archive", archived=1, cancel_sign=1); ok(q("select status from doc_sign_requests where id=%s", s[1]["id"])[0]["status"] == "cancelled", "archiving can cancel the request too")
t = get(TECH, f"/documents/{N}"); ok("prints now (v1)" in t, "the send window names the published version")
post(TECH, f"/documents/{F}/owner", owner_id=TID, back="doc"); q("update documents set review_due='2026-01-01' where id=%s", F); r = post(TECH, f"/documents/{F}/reviewed", back="doc"); ok(D(F)["owner_id"] == TID and str(D(F)["review_due"]) > str(datetime.date.today()), "an uploaded file has an owner and can be marked reviewed")
I = doc("Zd258 ours", cl=None, due="2026-01-01"); post(TECH, f"/documents/{I}/owner", owner_id=TID, back="doc"); r = post(TECH, f"/documents/{I}/reviewed"); ok(D(I)["owner_id"] == TID and r.headers["location"] == f"/documents/{I}" and str(D(I)["review_due"]) > "2026-06-01", "so do our own")

# ---- what the review found
G = doc("Zd258 old draft", "<p>a</p>", status="draft"); q("update documents set portal_shared=1 where id=%s", G); t = get(TECH, f"/documents/{G}"); ok('name="ask_share"' in t and 'id="publish-share" checked' in t, "a draft that was set to share by itself: the question is asked, showing it")
publish(G, ask_share=1); ok(D(G)["portal_shared"] == 0, "and unticking it keeps it out of the portal")
LO = doc("Zd258 link", "<p>v1</p>", draft="<p>v2</p>"); r0 = req(LO, "sent"); q("update doc_sign_signers set link_only=1 where request_id=%s", r0); m0 = q("select coalesce(max(id),0) m from mail_queue")[0]["m"]; publish(LO, replace=1); s = q("select r.status, s.link_only l from doc_sign_requests r join doc_sign_signers s on s.request_id=r.id where r.document_id=%s order by r.id", LO)
ok([x["status"] for x in s] == ["cancelled", "sent"] and s[1]["l"] == 1 and not q("select 1 from mail_queue where id > %s and kind='docsign_sign'", m0) and "/portal/docsign/" in get(TECH, f"/documents/{LO}"), "someone who gets their link from us isn't emailed when the version is replaced")
q("insert into contacts (client_id, name, email) values (%s,'Gone Gary','gary@zd258.example')", C); GG = q("select max(id) i from contacts where client_id=%s", C)[0]["i"]; GO = doc("Zd258 gone", "<p>v1</p>", draft="<p>v2</p>"); r0 = req(GO, "sent"); q("insert into doc_sign_signers (request_id, contact_id, name, email, status, sort) values (%s,%s,'Gone Gary','gary@zd258.example','waiting',1)", r0, GG); q("update contacts set archived_at=now() where id=%s", GG)
publish(GO, replace=1); t = get(TECH, f"/documents/{GO}"); ok("Gone Gary is no longer a contact" in t and [x["status"] for x in q("select status from doc_sign_requests where document_id=%s", GO)] == ["sent"], "never quietly to fewer people: it says who is missing, and the old request stays")
q("delete from contacts where id=%s", GG); GD = doc("Zd258 gone too", "<p>v1</p>", draft="<p>v2</p>"); r0 = req(GD, "sent"); q("insert into doc_sign_signers (request_id, contact_id, name, email, status, sort) values (%s,null,'Gone Gary','gary@zd258.example','waiting',1)", r0); publish(GD, replace=1); ok([x["status"] for x in q("select status from doc_sign_requests where document_id=%s", GD)] == ["sent"], "nor when the contact was deleted"); q("delete from documents where id=%s", GD)
NS = doc("Zd258 declined"); r0 = req(NS, "declined"); is_(NS, "unsigned", "declined: not up to date"); post(TECH, f"/documents/{NS}/no-sign", on=1); is_(NS, "ok", "unless it doesn't need a signature")
CS = doc("Zd258 ours to sign", "<p>a</p>", draft="<p>[date]</p>"); req(CS, "countersign"); x = step(CS); ok(x and x.group(2) == "countersign" and "d-none" not in x.group(1), "our countersignature stays the main button, whatever is in the draft")
FW2 = doc("Zd258 file wait"); q("update documents set kind='file', file_type='pdf', file_name='x.pdf', file_orig='x.pdf', file_hash='x', file_size=1 where id=%s", FW2); req(FW2, "sent"); ok('href="#signatures"' in get(TECH, f"/documents/{FW2}"), "an uploaded file's button leads to its signatures")
t = get(TECH, f"/documents/add?client={C}&template={T['incident-response']}"); ok("data-stand-in" in t and "data-add-own" in t and "Make the draft now" not in t, "with a document there already, the client's own can still take over")
ok(P(r'''echo Align\Docs\Stamp::publish('<p><strong><span class="doc-field" data-field="effective_date" data-value="May 1, 2026">May</span></strong><span class="doc-field" data-field="effective_date" data-value="May 1, 2026"> 1, 2026</span></p>', 2);''').count("doc-field") == 1, "a date that formatting split in two is still updated")
SP = lambda t, k='version', v='10': f'<span class="doc-field" data-field="{k}" data-value="{v}">{t}</span>'
z = P("echo Align\\Docs\\Stamp::publish('<p>" + SP('1') + " and " + SP('10') + "</p><p>" + SP('1') + " (x) " + SP('0') + "</p>', 11);"); ok('>1</span> and' in z and z.count('data-value="11">11<') == 1 and '(x)' in z and z.count('doc-field') == 4, f"one shortened by hand doesn't stop the next, and pieces with words between them are left alone ({z})")
q("delete from documents where id in (%s,%s,%s,%s,%s,%s)", G, LO, GO, NS, CS, FW2)

# ---- Status, filters, Mine
q("update documents set review_due='2026-01-01', owner_id=%s where id=%s", AID, L); PN = doc("Zd258 pend", "<p>a</p>", draft="<p>b</p>"); WT = doc("Zd258 wait", "<p>a</p>"); req(WT, "sent"); DR = doc("Zd258 raw", "<p>[date]</p>", status="draft")
st = get(VIEWER, "/documents/status"); row = re.search(rf'<tr data-client="{C}">.*?</tr>', st, re.S).group(0); n = {k: int(v) for k, v in re.findall(r'data-n="([a-z]+)"[^>]*>(\d+)<', row)}
exp = {k: int(P(f"echo count(array_filter(Align\\Docs\\Status::documents('d.client_id = ?', [{C}]), fn($d) => Align\\Docs\\Status::shows($d, '{k}')));")) for k in ("draft", "blanks", "review", "waiting", "pending")}
ok(all(n.get(k, 0) == v for k, v in exp.items()) and n["missing"] >= 1 and exp["draft"] == 1 and exp["waiting"] == 1 and exp["review"] == 1, f"one row per client with what its documents need ({n})")
ok(all(len(re.findall(r'class="fw-bold"', re.search(r'id="doc-table".*?</table>', get(TECH, f"/documents?show={k}&scope={C}"), re.S).group(0))) == v for k, v in exp.items()), "each number opens those documents")
m = get(TECH, "/documents?show=mine"); ok("Our own risk work" in m and "Zd258 ours" in m and "Zd258 pend" not in m, "Mine: the documents I own")
f = TECH.get(B + "/search/quick?q=Zd258+pe", headers={"Accept": "application/json"}).text; ok("Zd258 pend" in f and f"/documents/{PN}" in f.replace("\\/", "/"), "Ctrl K finds a document by its name")

# ---- To do, and the last reminder
q("update doc_sign_requests set status='countersign' where document_id=%s", WT)
w = json.loads(P("echo json_encode(array_values(array_filter(Align\\Workflow\\WorkList::forUser(Align\\DB::one('SELECT * FROM users WHERE id = ?', [%d])), fn($i) => $i['category'] === 'documents')));" % AID))
rv = [i for i in w if i["client_id"] == C and i["key"].startswith("docreview")]; ok(len(rv) == 1 and rv[0]["owner_id"] == AID and "overdue" in rv[0]["title"] and rv[0]["link"] == f"/documents/{L}", f"To do: an overdue review, for the document's owner ({rv})")
q("insert into compliance_tasks (client_id, kind, every_months, next_due, active) values (%s,'policy_review',12,'2026-01-01',1) on duplicate key update next_due='2026-01-01', active=1", C)
ok(P("echo in_array('ctask-%d', array_column(Align\\Workflow\\Todo::found(), 'key'), true) ? 1 : 0;" % C) == "1", "a client's policy review stays listed while required documents are missing")
ok(any(i["title"] == "Countersign: Zd258 wait" for i in w), "and one waiting for our signature")
now = datetime.datetime.now(); LR = req(WT, "sent", sent=now - datetime.timedelta(days=27), until=now + datetime.timedelta(days=2)); q("update doc_sign_requests set reminder_count=9, last_reminder_at=%s where id=%s", now - datetime.timedelta(days=5), LR); P(f"$t = Align\\Contracts\\Contracts::token(); Align\\DB::run('UPDATE doc_sign_signers SET token_hash = ?, token_enc = ?, token_expires_at = ? WHERE request_id = ?', [hash('sha256', $t), Align\\Crypto::encrypt($t), date('Y-m-d H:i:s', time() + 172800), {LR}]);")
setting("contract_remind_days", "3"); setting("contract_max_reminders", "2")
P("Align\\Docs\\Signing::hourly();"); mail = q("select last_call_at from doc_sign_signers where request_id=%s", LR)[0]["last_call_at"]; ready = P("echo Align\\Mail\\Mail::ready() ? 1 : 0;")
ev = q("select detail from doc_sign_events where request_id=%s and event='reminder'", LR); ok(ready == "1" and (mail and len(ev) == 1 and ev[0]["detail"].startswith("Last reminder")), f"one last reminder before the links run out ({ready}, {ev})"); P("Align\\Docs\\Signing::hourly();")
ok(len(q("select 1 from doc_sign_events where request_id=%s and event='reminder'", LR)) == len(ev), "only once")

# ---- in the browser
BL = doc("Zd258 blanks", "<h2>1. Backups</h2><p>Tested [quarterly]. Lead: [name]. Deputy: [name]. Report to [name].</p>", status="draft")
with sync_playwright() as pw:
    b = pw.chromium.launch(); cx = b.new_context(viewport={"width": 1400, "height": 900}); cx.add_cookies([{"name": c.name, "value": c.value, "url": B} for c in TECH.cookies]); p = cx.new_page(); er = []; p.on("pageerror", lambda e: er.append(str(e)))
    p.goto(B + f"/documents/{BL}"); fb = p.locator("#doc-fill-btn"); ok(fb.inner_text().strip() == "Fill 4 blanks" and p.locator("#doc-publish-btn").is_visible() and p.locator("#doc-pane-finish").is_visible(), "the main button fills the blanks; Publish is still there")
    fb.click(); ok(p.evaluate("document.activeElement.closest('#doc-blanks') !== null"), "it goes to the first one")
    p.locator("[data-blank-keep]").click(); p.wait_for_timeout(200); ok("Tested quarterly." in p.locator(".ql-editor").inner_text() and fb.inner_text().strip() == "Fill 3 blanks" and p.locator("[data-blank-keep]").count() == 0, "a suggested value can stay as it is")
    p.locator("#doc-blanks input").first.fill("Ann Lee"); p.locator("[data-blank-all]").first.click(); p.wait_for_timeout(200); ok(p.locator(".ql-editor").inner_text().count("Ann Lee") == 3 and not fb.is_visible() and "btn-primary" in p.locator("#doc-publish-btn").get_attribute("class"), "one answer fills all the same; Publish is then the main button")
    p.locator("#doc-publish-btn").click(); p.locator("#modal-publish .btn-primary").click(); p.wait_for_url("**/documents/*"); p.locator('#doc-next[data-step="sign"] button').wait_for(); ok(D(BL)["status"] == "active" and "Ann Lee" in D(BL)["published_html"], "published; next: send for signature")
    p.locator("#doc-next button").click(); p.locator("#modal-send-sign").wait_for(); ok(True, "its window opens from the button"); p.wait_for_timeout(400); p.locator("#modal-send-sign .btn-close").click(); p.locator("#modal-send-sign").wait_for(state="hidden")
    p.locator("#doc-title").fill("Zd258 blanks renamed"); p.locator("#doc-title").blur()
    for _ in range(40):
        if D(BL)["title"].endswith("renamed"): break
        p.wait_for_timeout(100)
    ok(D(BL)["body_html"] == D(BL)["published_html"] and not p.locator("#doc-publish-btn").is_visible(), "a new title doesn't show unpublished changes")
    p.locator(".ql-editor").click(); p.keyboard.type("x"); p.locator("#doc-publish-btn").wait_for(); ok(not p.locator("#doc-next").is_visible(), "typing does: Publish changes is back")
    KM = doc("Zd258 keep", "<p>first</p>"); p.wait_for_timeout(1800); p.goto(B + f"/documents/{KM}"); p.locator("#doc-title").wait_for(); q("update documents set body_html='<p>Bobs text</p>', version=version+1, updated_by=%s where id=%s", AID, KM); p.locator("#doc-title").fill("Zd258 keep mine"); p.locator("#doc-keep-mine").wait_for(); p.locator("#doc-keep-mine").click()
    for _ in range(40):
        if D(KM)["title"] == "Zd258 keep mine": break
        p.wait_for_timeout(100)
    ok(D(KM)["title"] == "Zd258 keep mine" and "Bobs text" in D(KM)["body_html"], "Keep mine after changing only the title keeps the other person's text"); q("update documents set body_html='<p>Bobs text 2</p>', version=version+1, updated_by=%s where id=%s", AID, KM); p.locator("#doc-title").fill("Zd258 keep 2"); p.locator("#doc-keep-mine").wait_for(); p.evaluate("() => { const f = window.fetch; window.fetch = async (u, o) => { const r = await f(u, o); if (String(u).endsWith('/content')) await new Promise((x) => setTimeout(x, 1200)); return r; }; }"); p.locator("#doc-keep-mine").click(); p.locator(".ql-editor").click(); p.keyboard.type("Mine too"); p.wait_for_timeout(1500)
    ok("Mine too" in p.locator(".ql-editor").inner_text() and p.locator("#doc-keep-mine").is_visible(), "text typed while theirs loads stays, and it asks again")
    p.route("**/save", lambda r_: r_.abort()); p.locator("#doc-keep-mine").click(); p.wait_for_timeout(500); p.locator(".ql-editor").click(); p.keyboard.type("!"); p.unroute("**/save")
    for _ in range(80):
        if "Mine too" in D(KM)["body_html"]: break
        p.wait_for_timeout(100)
    ok("Mine too" in D(KM)["body_html"] and D(KM)["title"] == "Zd258 keep 2", "Keep mine still counts after a lost connection and more typing"); p.wait_for_timeout(1800)
    q("delete from documents where id=%s", KM); p.goto(B + f"/documents/{BL}")
    p.locator("#doc-tab-info").click(); ok(p.locator("#doc-owner").is_visible() and p.locator("#doc-history").is_visible(), "owner and history under Info"); p.wait_for_timeout(1800)
    p.goto(B + f"/documents/{WT}#signatures"); ok(p.locator("#signatures").is_visible(), "a link to the signatures opens their tab")
    p.goto(B + f"/documents/add?client={C}"); p.locator('[data-filter-table="add-templates"]').fill("encryption"); ok(p.locator("#add-templates a:visible").count() >= 1 and not p.locator('[data-template="wisp-ftc"]').is_visible(), "templates can be searched")
    ph = b.new_context(viewport={"width": 390, "height": 800}); ph.add_cookies([{"name": c.name, "value": c.value, "url": B} for c in TECH.cookies]); m = ph.new_page(); m.on("pageerror", lambda e: er.append(str(e)))
    m.goto(B + f"/documents/{DR}"); sb = m.locator("#doc-side-btn"); ok(sb.inner_text().strip() == "1 blank" and not m.locator("#doc-blanks").is_visible(), "on a phone a button says how many blanks"); sb.click(); m.locator("#doc-blanks input").wait_for(); m.wait_for_timeout(400)
    ok(m.locator("#doc-blanks input").bounding_box()["x"] >= 0 and m.evaluate("document.documentElement.scrollWidth <= innerWidth"), "and opens the list over the page"); m.locator("#doc-tab-sign").click(); m.locator('[data-bs-target="#modal-send-sign"]').first.click(); m.locator("#modal-send-sign").wait_for(); ok(True, "a window opened from the panel shows")
    for url in ("/documents/status", f"/documents/add?client={C}&template={T['wisp-ftc']}"): m.goto(B + url); ok(m.evaluate("document.documentElement.scrollWidth <= innerWidth"), f"{url.split('?')[0]} fits a phone")
    if os.environ.get("SHOTS"):
        for name, url in (("doc", f"/documents/{BL}"), ("draft", f"/documents/{DR}"), ("status", "/documents/status"), ("add", f"/documents/add?client={C}"), ("start", f"/documents/add?client={C}&template={T['encryption-policy']}"), ("client", f"/clients/{C}/documents")): p.goto(B + url); p.wait_for_timeout(400); p.screenshot(path=f"{os.environ['SHOTS']}/{name}.png")
        m.goto(B + f"/documents/{DR}"); m.locator("#doc-side-btn").click(); m.wait_for_timeout(500); m.screenshot(path=f"{os.environ['SHOTS']}/phone.png")
    ok(not er, f"no script errors {er[:3]}"); b.close()

# ---- the migration again
n = q("select count(*) n from documents")[0]["n"]; r = P("(require APP_ROOT . '/db/migrations/116_documents.php')(); echo 'fine';"); ok(r == "fine" and q("select count(*) n from documents")[0]["n"] == n, f"the migration can run twice ({r[:200]})")
ok(P("$x = 0; foreach (Align\\DB::all('SELECT slug, body_html FROM document_templates WHERE is_builtin = 1') as $t) { $x += (int) str_contains($t['body_html'], 'Effective {{today}}'); } echo $x;") == "0", "the built-in templates take their date at publish")
done()
