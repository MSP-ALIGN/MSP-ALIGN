"""2.56.0 Answers you can trust. A document typed in and then sent keeps its approval block (editor, PDF, blanks, the list of
earlier signed PDFs); two people on one checklist never write over each other; checks that only support a control never
set Met; the setup asks before raising Not met; strict controls are asked on their own; matching answers need a close
match and never copy Not applicable; Met answers from before are labelled, not changed; 100% only when all is Met and one
average everywhere; prices with their billing; a "<" in notes; a template made from a client's document; the changed
rules; the migration run twice."""
import atexit, datetime, json
from lib import *
from playwright.sync_api import sync_playwright

ADMIN = login("admin@example.com", "LongPassword123!"); TECH = login("tech@example.com", TECH_PASSWORD); VIEWER = login("viewer@example.com", "ViewerPassword123!")
AID, TID = [q("select id from users where email=%s", e)[0]["id"] for e in ("admin@example.com", "tech@example.com")]
def cleanup():
    q("delete from documents where client_id in (select id from clients where name like 'Zt256%%')"); q("delete from clients where name like 'Zt256%%'"); q("delete from document_templates where name like 'Zt256%%'")
    q("delete from compliance_frameworks where slug like 'zt256%%'")
cleanup(); atexit.register(cleanup)
q("insert into clients (name, source, contact_name, contact_email, main_phone, address) values ('Zt256 Harbor Dental', 'manual', 'Pat Rowe', 'pat@zt256.example', '(555) 010-2560', '12 Zt256 Street')"); C = q("select id from clients where name like 'Zt256%%'")[0]["id"]
q("insert into contacts (client_id, source, name, email) values (%s, 'manual', 'Zoe Albright', 'zoe@zt256.example')", C); ZOE = q("select id from contacts where client_id=%s", C)[0]["id"]
FW = {r["slug"]: r["id"] for r in q("select id, slug from compliance_frameworks")}
ctl = lambda fw, ref: q("select id from compliance_controls where framework_id=%s and ref=%s", FW[fw], ref)[0]["id"]
def assign(fw): q("insert ignore into client_frameworks (client_id, framework_id) values (%s,%s)", C, FW[fw])
def put(cid, status, **k): q("replace into client_control_status (client_id, control_id, status, notes, evidence, owner, recheck, updated_by) values (%s,%s,%s,%s,%s,%s,%s,%s)", C, cid, status, k.get("notes"), k.get("evidence"), k.get("owner"), k.get("recheck"), AID)
S = lambda cid: (q("select * from client_control_status where client_id=%s and control_id=%s", C, cid) or [None])[0]
def P(code): r = php(code); return r.stdout + r.stderr[:300]
def post(s, path, **d): return s.post(B + path, data={"_csrf": csrf(s, "/"), **{k.replace("__", "[]"): v for k, v in d.items()}})
D = lambda i: q("select * from documents where id=%s", i)[0]

# ---- scores
f = lambda **k: json.loads(P("echo json_encode(Align\\Compliance\\Compliance::fromCounts(json_decode('%s', true)));" % json.dumps(k)))
a, b, c_, d_ = f(met=252, not_met=1), f(met=252, not_assessed=1), f(met=10, na=3), f(not_assessed=9)
ok(a["score"] == 99 and b["score"] == 99 and b["assessed"] == 99 and c_["score"] == 100, f"100% only when everything that applies is Met: {a['score']} {b['score']} {c_['score']}")
ok(d_["label"] == "Not started" and f(na=4)["label"] == "Nothing applies" and a["label"] == "99%", "not started and nothing applies say so")
ok(P("echo json_encode([Align\\Compliance\\Compliance::average([Align\\Compliance\\Compliance::fromCounts(['met'=>9,'not_met'=>1]), Align\\Compliance\\Compliance::fromCounts(['not_assessed'=>9])]), Align\\Compliance\\Compliance::average([])]);") == "[90,null]", "a framework nobody started doesn't count in the average")

# a control with a note but no status is still one that isn't assessed (its row and the missing ones are counted together)
assign("cis-v81-ig2"); G1, G2 = [r["id"] for r in q("select id from compliance_controls where framework_id=%s order by sort limit 2", FW["cis-v81-ig2"])]; put(G1, "met"); put(G2, "not_assessed", notes="Zt256 later")
sc = json.loads(P(f"echo json_encode([Align\\Compliance\\Compliance::score({C},{FW['cis-v81-ig2']}), Align\\Compliance\\Compliance::allScores()[{C}][{FW['cis-v81-ig2']}]]);")); n_ = q("select count(*) n from compliance_controls where framework_id=%s", FW["cis-v81-ig2"])[0]["n"]
ok(all(x["total"] == n_ and x["not_assessed"] == n_ - 1 and x["score"] == 1 for x in sc), f"a note without a status doesn't push the score up: {sc[0]['score']}% of {sc[0]['total']}")
q("delete from client_control_status where client_id=%s", C); q("delete from client_frameworks where client_id=%s", C)

# ---- the checklist: two people, the changed fields only
assign("hipaa-security"); H1, H2, H3 = [ctl("hipaa-security", r) for r in ("164.308(a)(1)(ii)(A)", "164.308(a)(1)(ii)(B)", "164.308(a)(2)")]
U = f"/clients/{C}/compliance/{FW['hipaa-security']}"
ok("Not started" in TECH.get(B + U).text, "the page says Not started")
with sync_playwright() as pw:
    br = pw.chromium.launch()
    def page(s, **k):
        c = br.new_context(viewport={"width": 1400, "height": 900}, **k); c.add_cookies([{"name": x.name, "value": x.value, "url": B} for x in s.cookies]); p = c.new_page(); p.js = []; p.on("pageerror", lambda e: p.js.append(str(e))); return p
    p = page(TECH)
    fld = lambda cid, n: p.locator(f'[name="c[{cid}][{n}]"]')
    def save():
        with p.expect_navigation(): p.locator(".sticky-save button.btn-primary").click()
        p.wait_for_load_state()
    q("update client_frameworks set next_review='2027-03-01' where client_id=%s", C); p.goto(B + U)
    put(H1, "met", notes="Zt256 theirs", evidence="Zt256 report"); ML = ctl("hipaa-security", "164.310(c)"); put(ML, "met", evidence="Zt256 one\nZt256 two"); q("update client_control_status set updated_at='2026-01-02 03:04:05' where control_id=%s and client_id=%s", ML, C); p.goto(B + U); q("update client_control_status set notes='Zt256 theirs', owner='Zt256 x' where control_id=%s and client_id=%s", H1, C); q("update client_frameworks set next_review='2027-09-09' where client_id=%s", C)
    fld(H1, "owner").click(); fld(H2, "owner").fill("Zt256 owner"); save()
    r = S(H1); ok(r["status"] == "met" and r["evidence"] == "Zt256 report" and r["notes"] == "Zt256 theirs", "clicking in a box writes nothing back over somebody else's answer")
    ok(S(ML)["evidence"] == "Zt256 one\nZt256 two" and str(S(ML)["updated_at"]) == "2026-01-02 03:04:05", "evidence on several lines isn't touched by saving something else")
    ok(S(H2)["owner"] == "Zt256 owner" and S(H2)["status"] == "not_assessed", "what was typed is saved")
    ok(str(q("select next_review d from client_frameworks where client_id=%s", C)[0]["d"]) == "2027-09-09", "a review date changed by somebody else stays")
    p.goto(B + U); put(H2, "partial", notes="Zt256 theirs", owner="Zt256 other"); fld(H2, "notes").fill("Zt256 mine"); fld(H3, "notes").fill("Zt256 also"); save()
    ok(S(H2)["notes"] == "Zt256 theirs" and S(H2)["status"] == "partial" and S(H3)["notes"] == "Zt256 also", "a control somebody changed meanwhile isn't overwritten; the others are saved")
    p.goto(B + U); fld(H2, "owner").fill("Zt256 y"); put(H2, "partial", notes="Zt256 theirs", owner="Zt256 other", evidence="Zt256 e"); save(); ok("Saved." not in p.inner_text("main") and "was not saved" in p.inner_text("main"), "it doesn't say Saved when nothing was")
    p.goto(B + U); fld(H2, "notes").fill("Zt256 mine"); put(H2, "partial", notes="Zt256 theirs", owner="Zt256 other"); save()
    box = p.locator(f'[data-conflict="{H2}"]'); ok(box.is_visible() and "Zt256 theirs" in box.inner_text() and "Zt256 mine" in box.inner_text(), "both versions are shown")
    with p.expect_navigation(): box.locator("button").click()
    ok(S(H2)["notes"] == "Zt256 mine" and S(H2)["status"] == "partial" and S(H2)["owner"] == "Zt256 other", "Use mine changes only that field")
    p.goto(B + U); ok(p.locator("#checklist-conflicts").count() == 0, "shown once")
    # an archived document stays linked
    q("insert into documents (client_id, title, category, kind, status, body_html, created_by) values (%s, 'Zt256 old proof', 'policy', 'page', 'archived', '<p>x</p>', 1)", C); arch = q("select id from documents where title='Zt256 old proof'")[0]["id"]; q("update client_control_status set document_id=%s where client_id=%s and control_id=%s", arch, C, H1)
    p.goto(B + U); fld(H1, "notes").fill("Zt256 edited"); save(); ok(S(H1)["document_id"] == arch and "Zt256 old proof (archived)" in p.content(), "an archived proof stays linked and says so")

    # ---- labels on earlier answers
    W = ctl("cmmc-l1", "SC.L1-b.1.x"); assign("cmmc-l1"); MF = ctl("hipaa-security", "164.312(d)"); OKC = ctl("hipaa-security", "164.310(c)")
    put(W, "met", notes="From the automatic check: Servers & network gear under warranty (0 of 5)."); put(MF, "met", notes="AI review (" + P("echo Align\\Fmt::date('2026-12-01');") + "): The policy says so."); put(OKC, "met", notes="Checked on site")
    before = {c: (S(c)["status"], S(c)["updated_at"]) for c in (W, MF, OKC)}
    ok(P("Align\\Compliance\\Recheck::mark(); echo 'ok';") == "ok" and [S(c)["recheck"] for c in (W, MF, OKC)] == ["check", "ai", None] and before == {c: (S(c)["status"], S(c)["updated_at"]) for c in before}, "answers from weak checks and AI reviews are labelled; nothing else changes")
    t = TECH.get(B + "/todo").text; ok("2 compliance answers to re-check" in t and "Zt256 Harbor Dental" in t, "one To do item for the client")
    p.goto(B + U + "?filter=recheck"); ok(p.locator("[data-row]").count() == 1 and p.locator("[data-recheck]").is_visible(), "the filter shows only those")
    p.locator("[data-recheck] input").check(); save(); ok(S(MF)["recheck"] is None and S(MF)["status"] == "met" and S(MF)["notes"].startswith("AI review"), "Still correct takes the label off")
    p.goto(B + f"/clients/{C}/compliance/{FW['cmmc-l1']}"); p.locator(f"#c{W} label", has_text="Partial").click(); save(); ok(S(W)["status"] == "partial" and S(W)["recheck"] is None, "so does another answer")

    # ---- typing in a document, then signing
    tid = q("select id from document_templates where slug='password-mfa-policy'")[0]["id"]
    post(TECH, "/documents", client_id=C, template_id=tid, title="Zt256 Password policy", category="policy"); doc = q("select id from documents where title='Zt256 Password policy'")[0]["id"]
    p.goto(B + f"/documents/{doc}"); p.wait_for_selector(".ql-editor p"); p.wait_for_timeout(300)
    lab = p.evaluate("[...document.querySelectorAll('#doc-blanks .doc-blank')].map(x => x.innerText)"); n = int(p.inner_text("#doc-blank-count"))
    ok(p.locator("[data-to-sign]").is_visible() and not any("Date approved" in x or "Approved by" in x for x in lab) and n == int(P(f"echo Align\\Docs\\Blanks::count(Align\\DB::value('select body_html from documents where id=?',[{doc}]));")), f"the approval block isn't in the blanks list, and says it's filled in when signed ({n})")
    p.locator(".ql-editor p").nth(1).click(); p.keyboard.press("End"); p.keyboard.type(" Zt256 typed."); [p.wait_for_timeout(300) for _ in range(40) if "Zt256 typed." not in D(doc)["body_html"]]
    h = D(doc)["body_html"]; ok("Zt256 typed." in h and re.search(r"<p>Approved by:[^<]*</p>\s*<p>Signature:", h), "the editor puts each line of the block in its own paragraph")
    bl = json.loads(P(f"$h=Align\\DB::value('select body_html from documents where id=?',[{doc}]); $b=Align\\Docs\\SignBlock::find($h); echo json_encode([$b['label'] ?? null, $b['split'] ?? null, substr_count(strip_tags($b['after'] ?? 'Signature'), 'Signature')]);"))
    ok(bl == ["Approved by", True, 0], f"it's still found, whole: {bl}")
    ok(int(P(f"echo Align\\Docs\\Blanks::count(Align\\DB::value('select body_html from documents where id=?',[{doc}]));")) == n, "the count is the same after editing")
    ok(not p.js, "no script errors: " + str(p.js)[:200])

    # ---- the setup asks first
    MS = "msp-baseline"; assign(MS); grp = json.loads(P(f"echo json_encode(Align\\Compliance\\Setup::groups({C}, {FW[MS]}));")); g = next(x for x in grp if len(x["controls"]) > 1 and not x["key"].startswith("control-")); ids = [x["id"] for x in g["controls"]]
    put(ids[0], "not_met", notes="From the automatic check: failed"); sp = f"/clients/{C}/compliance/{FW[MS]}/setup"; pgno = 1 + [x["key"] for x in grp].index(g["key"]) // 10
    r = post(TECH, sp + "/answer", page=pgno, go="next", **{f"a[{g['key']}]": "yes"})
    ok(S(ids[0])["status"] == "not_met" and all(S(i)["status"] == "met" for i in ids[1:]) and f'data-held="{g["key"]}"' in r.text, "a Yes fills the unanswered ones and asks about the Not met one")
    post(TECH, sp + "/replace", page=pgno, replace=""); ok(S(ids[0])["status"] == "not_met", "Keep leaves it")
    # a client's Yes: what it would replace is shown, and replaced only when ticked
    ap = P(f"$r=Align\\Compliance\\ClientQuestions::send({C}, Align\\DB::one('select * from compliance_frameworks where id=?',[{FW[MS]}]), ['{g['key']}'], 'Zoe Albright', 'zoe@zt256.example', '', true); echo is_array($r) ? 'ok' : $r;")
    q("update client_questions set answer='yes', answered_at=now(), review='waiting' where client_id=%s", C); qid = q("select id from client_questions where client_id=%s", C)[0]["id"]
    ok(ap == "ok" and "Align has a different answer for 1:" in TECH.get(B + sp + "?step=5").text, "a waiting client answer says what it disagrees with: " + ap[:120])
    post(TECH, sp + "/review", question_id=qid, accept=1); ok(S(ids[0])["status"] == "not_met", "accepting it doesn't replace a Not met")
    q("update client_questions set review='waiting' where id=%s", qid); post(TECH, sp + "/review", question_id=qid, accept=1, replace=1); ok(S(ids[0])["status"] == "met" and "Client answer (Zoe Albright" in S(ids[0])["notes"], "unless it's ticked")
    ok(post(VIEWER, sp + "/replace", page=1).status_code == 403, "a viewer can't")
    q("update client_questions set review='waiting', topic='zt256_gone' where id=%s", qid); r = post(TECH, sp + "/review", question_id=qid, accept=1); ok("asked one by one" in flash(r.text) and q("select review r from client_questions where id=%s", qid)[0]["r"] == "waiting", "an answer to a question that is now asked item by item stays waiting, and says why")
    br.close()

# ---- checks that only support a control; strict controls; matching answers
ind = "$i=['warranty'=>['label'=>'W','ok'=>true,'unknown'=>false,'text'=>'t','suggest'=>'met'],'os_supported'=>['label'=>'O','ok'=>true,'unknown'=>false,'text'=>'t','suggest'=>'met']];"
q("delete from client_control_status where client_id=%s", C); assign("cmmc-l2")
ok(P(f"{ind} echo Align\\Compliance\\Setup::useEvidence({C}, {FW['cmmc-l2']}, $i);") == "0" and not S(ctl("cmmc-l2", "SC.L2-3.13.1")), "a warranty or a supported OS never marks CMMC controls Met")
ok(P(f"{ind} echo Align\\Compliance\\Setup::useEvidence({C}, {FW['msp-baseline']}, $i);") == "1" and S(ctl("msp-baseline", "MSB-10"))["status"] == "met" and not S(ctl("msp-baseline", "MSB-17")), "a check that shows the control still does")
ok(P(f"$i=['os_supported'=>['label'=>'O','ok'=>false,'unknown'=>false,'text'=>'t','suggest'=>'not_met'],'warranty'=>['label'=>'W','ok'=>false,'unknown'=>false,'text'=>'t','suggest'=>'not_met']]; echo Align\\Compliance\\Setup::useEvidence({C}, {FW['cmmc-l2']}, $i);") == "1" and S(ctl("cmmc-l2", "SI.L2-3.14.1"))["status"] == "not_met", "a failing one still suggests Not met, but an old warranty says nothing about the boundary")
for fw, refs in (("cmmc-l2", ("CA.L2-3.12.4", "SC.L2-3.13.11")), ("pci-dss-4", ("3.7.6", "11.3.2", "12.3.1")), ("ccpa-cpra", ("§7121", "1798.140(d)(1)(A)"))):
    ks = json.loads(P(f"$o=[]; foreach (Align\\Compliance\\Setup::groups({C}, {FW[fw]}) as $g) foreach ($g['controls'] as $c) $o[$c['ref']]=[$g['key'], count($g['controls'])]; echo json_encode($o);"))
    ok(all(ks[r][0].startswith("control-") and ks[r][1] == 1 for r in refs), f"{fw}: strict controls are asked on their own")
ok(not json.loads(P("$m=[]; foreach (Align\\Compliance\\Compliance::SUPPORTS as $k=>$refs) foreach ($refs as $r) if (!Align\\DB::value('select 1 from compliance_controls where auto_check=? and ref=?',[$k,$r])) $m[]=\"$k $r\"; echo json_encode($m);")), "every control on the supports-only list exists")
q("insert into compliance_frameworks (slug, name, is_active) values ('zt256-a', 'Zt256 A', 1), ('zt256-b', 'Zt256 B', 1)"); FW.update({r["slug"]: r["id"] for r in q("select id, slug from compliance_frameworks where slug like 'zt256%%'")}); assign("zt256-a"); assign("zt256-b")
for ref, ta, tb, st in (("1", "zt_a,zt_b", "zt_a,zt_b", "met"), ("2", "zt_c", "zt_c", "met"), ("3", "zt_d,zt_e", "zt_d,zt_e", "na")):
    for s_, tg in (("a", ta), ("b", tb)): q("insert into compliance_controls (framework_id, ref, title, tags, sort) values (%s,%s,'Zt',%s,1)", FW["zt256-" + s_], ref, tg)
    put(ctl("zt256-b", ref), st)
x = json.loads(P(f"$c=Align\\DB::all('select id, ref, tags from compliance_controls where framework_id=? order by ref',[{FW['zt256-a']}]); $x=Align\\Compliance\\Compliance::crosswalk({C},{FW['zt256-a']},$c); echo json_encode(array_map(fn($r)=>$x[$r['id']]['suggest']['status'] ?? null,$c));"))
ok(P("echo json_encode([Align\\Compliance\\Setup::alone('3.7.6'), Align\\Compliance\\Setup::alone('SC.L2-3.13.11'), Align\\Compliance\\Setup::alone('8.4.2')]);") == "[true,true,false]", "by ref, so a copied framework follows")
ok(x == ["met", None, None], f"filling needs more than one shared tag, and never copies Not applicable: {x}")

# ---- signing: the PDF, the list of earlier ones
def req(d_, **k):
    f = {"client_id": C, "document_id": d_, "kind": "signature", "title": "Zt256", "sent_at": "2026-12-01 09:00:00", "status": "completed", "doc_version": 1, "source_file": "x.pdf", "source_name": "x.pdf", "source_hash": "0" * 64, "doc_content_hash": P(f"echo Align\\Docs\\Signing::contentHash(Align\\DB::one('select * from documents where id=?',[{d_}]));"), "sign_slots": "[]", "expires_at": "2027-06-01 00:00:00", **k}
    have = {r["Field"] for r in q("show columns from doc_sign_requests")}; f = {k2: v for k2, v in f.items() if k2 in have}
    q("insert into doc_sign_requests (" + ",".join(f) + ") values (" + ",".join(["%s"] * len(f)) + ")", *f.values()); return q("select max(id) i from doc_sign_requests")[0]["i"]
post(TECH, f"/documents/{doc}/publish", base_version=D(doc)["version"]); ok(D(doc)["status"] == "active", "published")
q("insert into documents (client_id, title, category, kind, status, body_html, published_html, published_version, created_by) values (%s, 'Zt256 whole', 'policy', 'page', 'active', %s, %s, 1, 1)", C, *["<p>x</p><p>Approved by: [name, title]<br>Signature: ____<br>Date approved: [date]</p>"] * 2); whole = q("select id from documents where title='Zt256 whole'")[0]["id"]
r1, r2 = req(doc), req(whole); ok(P("Align\\Docs\\Signing::markMissedBlocks(); echo 'ok';") == "ok", "the earlier requests are looked at")
ok(q("select block_missed b from doc_sign_requests where id=%s", r1)[0]["b"] == 1 and q("select block_missed b from doc_sign_requests where id=%s", r2)[0]["b"] == 0, "only the one whose block was split is marked")
t = TECH.get(B + "/documents").text; ok(f'data-missed="{r1}"' in t and f'data-missed="{r2}"' not in t and "missed-blocks" not in VIEWER.get(B + "/documents").text, "listed on Documents for techs")
ok(post(VIEWER, f"/documents/{doc}/signatures/{r1}/block-ok").status_code == 403 and f'data-missed="{r1}"' not in post(TECH, f"/documents/{doc}/signatures/{r1}/block-ok").text, "It's fine takes it off; not for viewers")
src = json.loads(P(f"$d=Align\\Docs\\Documents::load({doc}); $s=Align\\Docs\\Signing::source($d,[['who'=>0,'label'=>null,'name'=>'Zoe Albright']]); echo json_encode([count($s['slots']), Align\\Docs\\Files::path($s['file'])]);"))
txt = subprocess.run(["pdftotext", "-layout", src[1], "-"], capture_output=True, text=True).stdout if subprocess.run(["which", "pdftotext"], capture_output=True).returncode == 0 else None
ok(src[0] >= 1 and (txt is None or (txt.count("Signature:") == 1 and "Approval\n" not in txt)), f"the PDF has the document's own block once, no second one ({src[0]} slots, text {'read' if txt else 'not checked'})")

# ---- a template from a client's document
q("insert into client_document_facts (client_id, fact, value) values (%s, 'security_lead', 'Zt256 Vault'), (%s, 'email_platform', 'Microsoft 365')", C, C)
q("insert into documents (client_id, title, category, kind, status, body_html, published_html, published_version, created_by) values (%s, 'Zt256 source', 'policy', 'page', 'active', %s, %s, 1, 1)", C, "<p>draft only</p>",
  '<h1>Policy</h1><p>Zt256 Harbor Dental · Effective December 30, 2026</p><p>Call Pat Rowe (pat@zt256.example) or Zoe Albright. Lead: Zt256 Vault. 12 Zt256 Street. Microsoft 365 logs. <a href="mailto:pat@zt256.example">write to us</a> <a href="https://cisa.gov">CISA</a></p><p>Harbor view.</p>'); sd = q("select id from documents where title='Zt256 source'")[0]["id"]
r = post(ADMIN, "/documents/templates", from_document=sd, name="Zt256 template"); h = q("select body_html h from document_templates where name='Zt256 template'")[0]["h"]
ok(P("echo Align\\Docs\\Generalize::title('Zt256 Harbor Dental - Password policy', 'Zt256 Harbor Dental');") == "Password policy", "the client's name isn't in the template's name")
ok(not re.search(r"(?i)zt256|Pat Rowe|Albright", h) and all(x in h for x in ("{{client_name}}", "Effective {{today}}", "{{client_contact}}", "[name]", "{{field:security_lead}}", "Microsoft 365 logs", "write to us", "https://cisa.gov", "{{client_address}}", "Harbor view.")) and "draft only" not in h, "the client is taken out, the published text used: " + h[:300])
ok("Read it through before using it" in flash(r.text), "and it says to check it")

# ---- the block's odd cases: what counts as a blank is what signing leaves
for nm, h_, bl_, found in (("an empty paragraph between", "<p>Approved by: [n]</p><p><br></p><p>Signature: ___</p><p>Date: [d]</p>", 0, 1), ("in a list", "<ul><li>Approved by: [n]</li><li>Signature: ___</li></ul>", 1, 0), ("somebody else's name typed in", "<p>Approved by: Jo Doe</p><p>Signature: ___</p><p>Date: [d]</p>", 1, 0), ("no review date set", "<p>Approved by: [n]</p><p>Signature: ___</p><p>Next review date: [date]</p>", 0, 1)):
    r = json.loads(P("$h='%s'; $b=Align\\Docs\\SignBlock::find($h); echo json_encode([Align\\Docs\\Blanks::count($h), $b ? 1 : 0, implode($b['extra'] ?? [])]);" % h_.replace("'", "\\'"))); ok(r[:2] == [bl_, found] and "[" not in r[2], f"{nm}: {r}")
ok(P("echo json_encode(array_map(fn($a)=>Align\\Ai\\Compliance\\Review::policyOk(...$a),[['gov_policy',''],['gov_risk_assessment',''],['iam_mfa',''],['gov_policy','AC.L2-3.1.22']]));") == "[true,false,false,false]", "a policy is proof only for controls that ask for a policy")
q("delete from client_control_status where client_id=%s", C); t = TECH.get(B + f"/clients/{C}/report/qbr").text; ok("good shape" not in t and "Compliance not assessed yet" in t, "the QBR pack never says good shape when nothing was assessed")

# ---- AI: prices, notes
q("insert into licenses (client_id, name, vendor, source, billing_cycle) values (%s, 'Zt256 Suite', 'Zt256 Vendor', 'manual', 'monthly')", C)
def plan(kind="invoice", cur=None, cycle="annual", price=120, product="Zt256 Suite"):
    l = dict(vendor="Zt256 Vendor", product=product, sku=None, quantity=None, unit_price=price, billing_cycle=cycle, license_type=None, is_license=True, contract_start=None, contract_term_months=None, contract_end=None, auto_renew=None, notice_days=None, quote="q")
    return [r for r in json.loads(P(f"echo json_encode(Align\\Ai\\Documents\\Plan::rows({C}, json_decode('{json.dumps(dict(document=dict(kind=kind, currency=cur), vendors=[], lines=[l]))}', true)));")) if r["kind"].startswith("license")]
r = plan(); ok(len(r) == 1 and r[0]["checked"] and r[0]["also"] == {"billing_cycle": "annual"} and "Annual" in r[0]["value"], f"a price and its billing are one row: {r[0]['value']}")
r = plan(cycle=None); ok(not r[0]["checked"] and "Billing not stated" in r[0]["flag"], "billing not stated: unticked, and says so")
ok(not plan("quote", product="Zt256 New")[0]["checked"] and "From a quote" in plan("quote", product="Zt256 New")[0]["flag"] and "Priced in EUR" in plan(cur="EUR")[0]["flag"] and plan(product="Zt256 New")[0]["checked"], "a quote or another currency starts unticked")
ok(P("echo Align\\Ai\\Meetings\\Summary::clean('Stay <$5k. a <b>bold</b> <script>x</script> if 3 < 5 and y > 2');") == "Stay <$5k. a bold x if 3 < 5 and y > 2", "only real HTML tags are taken out of notes")

# ---- the rules that changed; the migration again
g_ = lambda fw, ref: q("select title, guidance from compliance_controls where id=%s", ctl(fw, ref))[0]
ok("$28,488,750" in g_("ccpa-cpra", "1798.140(d)(1)(A)")["title"] and "$114–$855" in g_("ccpa-cpra", "1798.150")["guidance"] and "February 1, 2027" in g_("m365-baseline", "M365-ID-03")["guidance"], "the 2027 figures and dates")
ds = {r["slug"]: r["description"] for r in q("select slug, description from compliance_frameworks")}
ok("Phase 2 began" not in ds["cmmc-l1"] and "dodcio.defense.gov/CMMC" in ds["cmmc-l2"] and "January 19, 2027" in ds["hipaa-security"], "CMMC points to the official status; HIPAA names the Privacy Rule change")
ok(P("echo json_encode([Align\\Compliance\\Tasks::interval('vuln_scan',['wisp-ftc']), Align\\Compliance\\Tasks::interval('phishing',['msp-baseline'])]);") == "[6,3]", "six-month scans for FTC Safeguards")
q("update client_control_status set recheck=null where client_id=%s", C); put(W, "met", notes="From the automatic check: again")
mig = "(require '" + ROOT + "/db/migrations/114_recheck.php')(); echo 'ok';"
snap = lambda: (q("select ref, title, guidance from compliance_controls order by id"), q("select slug, body_html from document_templates order by id"), q("select count(*) n from content_corrections")[0]["n"])
s0 = snap(); ok(P(mig) == "ok" and snap() == s0 and S(W)["recheck"] is None, "running the migration again changes nothing and brings no label back")
done()
