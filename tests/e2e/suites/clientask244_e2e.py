"""2.44.0 Answers for documents, sent to the client:
- the full form shows "Ask the client" only on the questions the client knows (Docs\\ClientFields::SENDABLE), never on
  a connection's ones (RMM, ticketing) and never on a template's or document's own form; viewers see no send panel;
- questions only go to one of the client's own contacts with an email; unknown and not-sendable keys are dropped;
- Send emails a private link (its email body wiped once sent); Create link only shows the link once; the request
  keeps only a hash of it; asked questions show "Asked the client";
- the client's page (no sign-in) shows each question with the value Align has now, to keep or correct; a select
  keeps only its options; another field's key and the request's other values are ignored; answered in part, the link
  stays open with the rest, and closes once everything is answered; unknown links show the expired page;
- the portal lists an open request for a portal user with the same email, without the link, and opens it on click;
- nothing changes until a tech accepts: answers wait on the form (escaped), on the client's Documents page and the
  To do list; accepting saves the answer like a typed one and updates a draft document; declining changes nothing;
  an answer is reviewed once; Accept all takes only the answers the page showed and leaves out a field changed
  since it was sent ("Changed since sent"); "Doesn't apply" removes the answer; a field out with the client can't be
  asked again; another client's answers and requests can't be touched; expired and cancelled links stop working;
  the page sends no Referer; viewers can't send or accept;
- migration 107 adds the tables and is safe to run again. Everything is made up."""
import re
from lib import *

C = 3  # Harbor Point Law Group LLP
ANS = f"/clients/{C}/document-answers"
EMAIL = "morgan244@hplg.example"
PW = "Quartz-Lantern-Field-44"
SEC = "ONSWG4TFORZWK3DPONSWG4TFORZWK3DP"
tech = login("tech@example.com", TECH_PASSWORD)
viewer = login("viewer@example.com", "ViewerPassword123!")


def post(path, data, who=None):
    who = who or tech
    return who.post(B + ANS + path, data={"_csrf": csrf(who, ANS), **data})
def stored(): return {r["fact"]: r["value"] for r in q("select fact, value from client_document_facts where client_id = %s", C)}
def link_of(r):
    m = re.search(r"(https?://\S+/portal/details/[A-Za-z0-9_-]+)", flash(r.text))
    return "/portal/details/" + m.group(1).split("/")[-1] if m else ""


def cleanup():
    q("delete from client_field_requests where client_id = %s", C)
    q("delete from client_document_facts where client_id = %s", C)
    q("delete from documents where client_id = %s and title like 'Incident Response%%'", C)
    q("delete from contacts where email in (%s, 'other244@else.example')", EMAIL)
    q("delete from portal_users where email = %s", EMAIL)
    q("delete from mail_queue where kind = 'client_fields'")
    q("delete from login_attempts")


cleanup()
try:
    ok(all(q("select count(*) n from information_schema.tables where table_schema = database() and table_name = %s", t)[0]["n"] == 1
           for t in ["client_field_requests", "client_field_answers"]), "migration 107 adds the tables")
    r = php('(require "' + ROOT + '/db/migrations/107_client_field_requests.php")(); echo "again-ok";')
    ok("again-ok" in r.stdout, "migration 107 is safe to run again: " + (r.stdout + r.stderr)[-200:])

    q("insert into contacts (client_id, name, email, title) values (%s, 'Morgan Ellis', %s, 'Office Manager')", C, EMAIL)
    contact = q("select id from contacts where email = %s", EMAIL)[0]["id"]
    q("insert into contacts (client_id, name, email) values (1, 'Other Client', 'other244@else.example')")
    other = q("select id from contacts where email = 'other244@else.example'")[0]["id"]
    q("insert into client_document_facts (client_id, fact, value, updated_at) values (%s, 'bank_fraud', 'Example Bank, 555-0100', now()), (%s, 'security_email', 'security@hplg.example', now())", C, C)

    # ---- the form: Ask the client on the client's questions only
    t = tech.get(B + ANS).text
    ok(not errs(t) and 'id="client-send"' in t and 'value="legal_counsel" id="askf-legal_counsel"' in t and 'value="cyber_insurance"' in t,
       "the form has Ask the client on the client's questions")
    ok('value="rmm_tools" id="askf' not in t and 'value="ticketing_system" id="askf' not in t and 'value="endpoints" id="askf' not in t,
       "...never on what the connections fill (RMM, ticketing, endpoints)")
    ir = q("select id from document_templates where slug = 'incident-response'")[0]["id"]
    ok('id="client-send"' not in tech.get(B + ANS + f"?template={ir}").text, "a template's own form has no send panel")
    vt = viewer.get(B + ANS).text
    ok('id="ask-form"' not in vt and 'askf-' not in vt, "viewers see no send form")

    # ---- sending
    r = post("/ask", {"contact_id": str(other), "fields[]": ["legal_counsel"], "action": "link"})
    ok("contacts" in flash(r.text) and not q("select 1 from client_field_requests where email = 'other244@else.example'"), "questions only go to the client's own contacts")
    r = post("/ask", {"contact_id": str(contact), "fields[]": ["rmm_tools", "bogus"], "action": "link"})
    ok("at least one" in flash(r.text) and not q("select 1 from client_field_requests where client_id = %s", C), "not-sendable and unknown keys are dropped (nothing to send)")
    r = post("/ask", {"contact_id": str(contact), "fields[]": ["legal_counsel"]}, who=viewer)
    ok(r.status_code == 403 or "permission" in r.text.lower(), "viewers can't send")
    r = post("/ask", {"contact_id": str(contact), "fields[]": ["cyber_insurance", "legal_counsel", "bank_fraud", "security_email", "mfa_scope", "rmm_tools"], "message": "Thanks <b>Morgan</b>", "action": "link"})
    path = link_of(r)
    ok(path, f"Create link only shows the link once: {flash(r.text)[:160]}")
    req = q("select * from client_field_requests where client_id = %s order by id desc limit 1", C)[0]
    fs = q("select * from client_field_answers where request_id = %s order by id", req["id"])
    ok(req["email"] == EMAIL and len(req["token_hash"] or "") == 64 and path.split("/")[-1] not in str(req), "the request keeps only a hash of the link")
    ok([f["field"] for f in fs] == ["legal_counsel", "cyber_insurance", "bank_fraud", "security_email", "mfa_scope"], f"the sendable fields, in the form's order: {[f['field'] for f in fs]}")
    ok(next(f for f in fs if f["field"] == "bank_fraud")["sent_value"] == "Example Bank, 555-0100", "the value Align has now goes with the question")
    ok("Asked the client" in tech.get(B + ANS).text, "asked questions show Asked the client")
    ok(not q("select 1 from audit_log where detail like %s", "%" + path.split("/")[-1] + "%"), "the link isn't in the audit log")

    # Send emails the link (the body wiped once sent)
    r = post("/ask", {"contact_id": str(contact), "fields[]": ["privacy_email"], "action": "send"})
    mq = q("select * from mail_queue where kind = 'client_fields' order by id desc limit 1")
    ok("Sent 1 question" in flash(r.text) and mq and mq[0]["subject"].startswith("A few details for your security policies, from "), f"Send emails the contact: {flash(r.text)[:120]}")
    q("update client_field_requests set status = 'cancelled' where client_id = %s and id <> %s", C, req["id"])

    # ---- the client's page
    anon = requests.Session()
    t = anon.get(B + path).text
    ok(not errs(t) and "A few details for your policies" in t and "Thanks &lt;b&gt;Morgan&lt;/b&gt;" in t, "the client's page shows the questions, the message escaped")
    ok('value="Example Bank, 555-0100"' in t and "Legal counsel" in t and "Cyber insurance" in t and "rmm_tools" not in t, "each question shows what Align has now")
    ok(anon.get(B + "/portal/details/" + "x" * 43).status_code == 404, "an unknown link shows the expired page")
    ok(anon.get(B + path).headers.get("Referrer-Policy") == "no-referrer", "the page sends no Referer")
    ok("This no longer applies" in t and 'type="email"' not in t, "each question can be marked as not applying; no email input can block sending")
    # the portal lists it for a portal user with the same email
    php(f'Align\\DB::insert("portal_users", ["client_id"=>{C},"email"=>"{EMAIL}","name"=>"Morgan Ellis","password_hash"=>Align\\Security::hashPassword("{PW}"),"is_active"=>1,"can_documents"=>1,'
        f'"totp_enabled"=>1,"totp_secret_enc"=>Align\\Crypto::encrypt("{SEC}"),"password_changed_at"=>date("Y-m-d H:i:s")]);')
    ps = requests.Session()
    rr = ps.post(B + "/portal/login", data={"_csrf": csrf(ps, "/portal/login"), "email": EMAIL, "password": PW})
    if rr.url.endswith("/portal/login/2fa"):
        ps.post(B + "/portal/login/2fa", data={"_csrf": csrf(ps, "/portal/login/2fa"), "code": totp(SEC)})
    home = ps.get(B + "/portal").text
    ok("Details for your policies" in home and path not in home and f"/portal/details-open/{req['id']}" in home, "the portal lists the request for that contact, without the link itself")
    rr = ps.get(B + f"/portal/details-open/{req['id']}", allow_redirects=False)
    ok(rr.status_code in (302, 303) and rr.headers.get("Location", "").endswith(path), "...and opens the link on click")
    ok(ps.get(B + "/portal/details-open/999999", allow_redirects=False).headers.get("Location", "").endswith("/portal"), "another request id doesn't open")

    # answers: in part first; a select keeps its options; other keys are ignored
    r = anon.post(B + path, data={"_csrf": csrf(anon, path), "v[legal_counsel]": "Avery Law <script>x</script>, 555-0142", "v[mfa_scope]": "whenever",
                                   "v[rmm_tools]": "Hacked RMM", "v[security_lead]": "Someone"})
    ok("Thank you" in r.text and "4 are still open" in r.text, "answers are saved; the thank-you page says what's still open: " + re.sub(r"<[^>]+>", " ", r.text)[-300:].strip()[:160])
    a = {x["field"]: x["answer"] for x in q("select field, answer from client_field_answers where request_id = %s", req["id"])}
    ok(a["legal_counsel"] == "Avery Law <script>x</script>, 555-0142" and a["mfa_scope"] is None, f"a select keeps only its options: {a}")
    ok("security_lead" not in a and "rmm_tools" not in a and not stored().get("legal_counsel"), "other keys are ignored, and nothing changes before staff accept")
    t = anon.get(B + path).text
    ok(q("select status from client_field_requests where id = %s", req["id"])[0]["status"] == "open" and "Cyber insurance" in t and "Legal counsel" not in t,
       "answered in part, the link stays open with the rest")
    r = anon.post(B + path, data={"_csrf": csrf(anon, path)})
    ok("at least one" in flash(r.text), "an empty send asks for at least one")
    r = post("/ask", {"contact_id": str(contact), "fields[]": ["cyber_insurance"], "action": "link"})
    ok("already waiting" in flash(r.text) and q("select count(*) n from client_field_answers where client_id = %s and field = 'cyber_insurance'", C)[0]["n"] == 1,
       "a question out with the client can't be asked again: " + flash(r.text)[:100])
    anon.post(B + path, data={"_csrf": csrf(anon, path), "v[cyber_insurance]": "Example Mutual, policy CY-244, hotline 800-555-0144",
                                "v[bank_fraud]": "Example Bank, 555-0100", "v[security_email]": "security@hplg.example", "c[security_email]": "1",
                                "v[mfa_scope]": "required for all access"})
    ok(q("select answer, cleared from client_field_answers where request_id = %s and field = 'security_email'", req["id"])[0] == {"answer": "", "cleared": 1},
       "Doesn't apply is kept as its own answer")
    ok(q("select status, token_enc from client_field_requests where id = %s", req["id"])[0] == {"status": "answered", "token_enc": None}
       and anon.get(B + path).status_code == 404, "the link closes once everything is answered")

    # ---- staff review
    t = tech.get(B + ANS).text
    ok('id="client-answers"' in t and "Avery Law &lt;script&gt;x&lt;/script&gt;, 555-0142" in t and "Same as now" in t and "Doesn't apply" in H.unescape(t),
       "the answers wait on the form, escaped (a confirmed one and a Doesn't apply marked)")
    ok("Client answer waiting above" in t, "a field with an answer waiting says so instead of Ask the client")
    ok("from Harbor Point" in tech.get(B + f"/clients/{C}/documents").text and "document answers" in tech.get(B + "/todo").text, "...on the Documents page and the To do list")
    ids = {x["field"]: x["id"] for x in q("select field, id from client_field_answers where request_id = %s", req["id"])}
    # a draft that uses legal_counsel updates when the answer is accepted
    tech.post(B + ANS, data={"_csrf": csrf(tech, ANS + f"?template={ir}"), "template": str(ir), "go": "create"})
    d = q("select * from documents where client_id = %s and title like 'Incident Response%%' order by id desc limit 1", C)[0]
    r = tech.post(B + "/clients/1/document-answers/review", data={"_csrf": csrf(tech, "/clients/1/document-answers"), "answer_id": str(ids["legal_counsel"]), "accept": "1"})
    ok("already reviewed" in flash(r.text) and not stored().get("legal_counsel"), "another client's page can't accept this client's answer")
    r = post("/review", {"answer_id": str(ids["legal_counsel"]), "accept": "1"}, who=viewer)
    ok(r.status_code == 403 or "permission" in r.text.lower(), "viewers can't accept")
    r = post("/review", {"answer_id": str(ids["legal_counsel"]), "accept": "1"})
    body = q("select body_html from documents where id = %s", d["id"])[0]["body_html"]
    ok("Accepted 1 answer" in flash(r.text) and stored().get("legal_counsel") == "Avery Law <script>x</script>, 555-0142", f"accepting saves the answer: {flash(r.text)[:120]}")
    ok("Avery Law &lt;script&gt;x&lt;/script&gt;, 555-0142" in body and "<script>x" not in body and "Updated 1 draft" in flash(r.text), "...and updates the draft, escaped")
    r = post("/review", {"answer_id": str(ids["legal_counsel"]), "accept": "1"})
    ok("already reviewed" in flash(r.text), "an answer is reviewed once")
    r = post("/review", {"answer_id": str(ids["cyber_insurance"])})
    ok("Declined 1" in flash(r.text) and not stored().get("cyber_insurance"), "declining changes nothing")
    # someone changes the bank's line after it was sent: the client's "confirm" is of an older value
    tech.post(B + ANS, data={"_csrf": csrf(tech, ANS), "answers[bank_fraud]": "Example Bank, 555-0199", "was[bank_fraud]": "Example Bank, 555-0100", "go": "save"})
    t = tech.get(B + ANS).text
    shown = re.findall(r'name="ids\[\]" value="(\d+)"', t)
    ok("Changed since sent" in t and "Accept all 2 unchanged" in t and str(ids["bank_fraud"]) not in shown, "a field changed since it was sent is marked, and left out of Accept all")
    r = post("/review", {"all": "1", "accept": "1", "ids[]": shown + ["999999"]})
    s = stored()
    ok("Accepted 2" in flash(r.text) and s.get("mfa_scope") == "required for all access" and "security_email" not in s and s.get("bank_fraud") == "Example Bank, 555-0199",
       f"Accept all takes the unchanged ones (Doesn't apply removes the answer) and keeps the newer value: {flash(r.text)[:100]}")
    r = post("/review", {"all": "1", "accept": "1"})
    ok("already reviewed" in flash(r.text), "Accept all with no ids from the page accepts nothing")
    post("/review", {"answer_id": str(ids["bank_fraud"])})
    ok(not q("select 1 from client_field_answers where client_id = %s and review = 'waiting' and answer is not null", C) and 'id="client-answers"' not in tech.get(B + ANS).text,
       "nothing left waiting")

    # ---- cancelling
    r = post("/ask", {"contact_id": str(contact), "fields[]": ["security_lead"], "action": "link"})
    p2 = link_of(r)
    rid = q("select id from client_field_requests where client_id = %s order by id desc limit 1", C)[0]["id"]
    ok(anon.get(B + p2).status_code == 200, "a new link works")
    r = post("/cancel", {"request_id": str(rid)})
    ok("Cancelled" in flash(r.text) and anon.get(B + p2).status_code == 404, "cancelling stops it working")
    ok("Cancelled" in tech.get(B + ANS).text, "the request shows as cancelled under Sent")
    r = post("/ask", {"contact_id": str(contact), "fields[]": ["security_lead"], "action": "link"})
    p3 = link_of(r)
    rid = q("select id from client_field_requests where client_id = %s order by id desc limit 1", C)[0]["id"]
    r = tech.post(B + "/clients/1/document-answers/cancel", data={"_csrf": csrf(tech, "/clients/1/document-answers"), "request_id": str(rid)})
    ok(anon.get(B + p3).status_code == 200, "another client's page can't cancel it")
    q("update client_field_requests set expires_at = now() - interval 1 minute where id = %s", rid)
    ok(anon.get(B + p3).status_code == 404 and anon.post(B + p3, data={"_csrf": csrf(anon, "/portal/login"), "v[security_lead]": "Late"}).status_code == 404
       and q("select answer from client_field_answers where request_id = %s", rid)[0]["answer"] is None, "an expired link shows the expired page and takes no answers")
finally:
    cleanup()
done()
