"""2.46.0 Signatures go in the document's own approval block.
- PDF: a block whose name line was filled in by hand with the name of someone signing ("Approved by: Avery Zz,
  Managing Partner", sent to Avery Zz) is theirs: the name stays as written, only their signature and date are stamped,
  and other signers get their own blocks after it. A name that isn't anyone signing is still kept as it is, with
  Align's own block at the end (as 2.38.1).
- Align: once everyone has signed the current text, the document page opens on it with the signatures in the block
  (Edit shows the editor), and the printout shows them too; after the text changes, both go back to the blanks.
- What signers typed is escaped; a drawn signature is only shown as a PNG. The portal shows it with no addresses; a
  request sent before 2.46.0 shows where its PDF has the signatures; an acknowledgment never counts.
Everything is made up (Zz246, *.example addresses)."""
import json
from lib import *

C = 1
tech = login("tech@example.com", TECH_PASSWORD)


def local(u): return re.sub(r"^https?://[^/]+", B, u)
def mails(): return requests.get(M + "/mock/graph").json()["mail"]
def link(addr):
    msg = [m["message"] for m in mails() if "Please review and sign" in m["message"]["subject"] and any(r["emailAddress"]["address"] == addr for r in m["message"]["toRecipients"])][-1]
    return local(re.search(r'href="(https?://[^"]+/portal/docsign/[A-Za-z0-9_-]+)"', msg["body"]["content"]).group(1))
def pcsrf(s, url): return re.search(r'name="_csrf" value="([^"]+)"', s.get(url).text).group(1)
def last_request(doc): return q("select * from doc_sign_requests where document_id = %s order by id desc limit 1", doc)[0]


def pdf_text(b):
    import zlib
    out = []
    for m in re.finditer(rb"/Length (\d+)[^>]*>>\s*stream\r?\n", b):
        s = b[m.end():m.end() + int(m.group(1))]
        try: s = zlib.decompress(s)
        except Exception: pass
        out += [bytes.fromhex(h.decode()).decode("cp1252", "replace") for h in re.findall(rb"<([0-9a-f]+)> Tj", s)]
    return re.sub(r"\s+", " ", " ".join(out))


def add_doc(title, body):
    q("insert into documents (client_id, title, category, kind, status, body_html, review_due, created_by) values (%s, %s, 'policy', 'page', 'active', %s, '2027-11-19', 1)", C, title, body)
    return q("select id from documents where title = %s", title)[0]["id"]


def contact(name, email):
    q("insert into contacts (client_id, source, name, email, title) values (%s, 'manual', %s, %s, 'Manager')", C, name, email)
    return q("select id from contacts where email = %s", email)[0]["id"]


def send(doc, ids):
    return tech.post(B + f"/documents/{doc}/signatures", data={"_csrf": csrf(tech, f"/documents/{doc}"), "signers[]": [str(i) for i in ids], "days": "30", "message": ""})


def sign(addr, typed, title):
    s = requests.Session()
    u = link(addr)
    return s.post(u, data={"_csrf": pcsrf(s, u), "sig_kind": "type", "sig_typed": typed, "sig_name": typed, "sig_title": title, "consent": "1"})


def source(r): return open(UPLOADS + "/documents/" + r["source_file"], "rb").read()
def signed_area(t): return t.split('data-doc-signed', 1)[1].split('id="doc-editor-wrap"', 1)[0] if 'data-doc-signed' in t else ""


def cleanup():
    q("delete from documents where title like '%%Zz246%%'")
    q("delete from contacts where email like '%%@sign246.example'")


cleanup()
# ---- matching a filled-in name: before the comma, ignoring case, spaces and dots; never a "Name:" or "Prepared by:" line
res = php("$f = fn($h, $n) => ($b = Align\\Docs\\SignBlock::find($h, null, $n)) ? [$b['filled'], $b['signer']] : null; echo json_encode(["
          "$f('<p>Approved by: avery  zz., CEO<br>Signature: ____<br>Date approved: [date]</p>', ['Blake Zz', 'Avery Zz']),"
          "$f('<p>Approved by: Jordan Roe, CEO<br>Signature: ____<br>Date: [date]</p>', ['Avery Zz']),"
          "$f('<p>Prepared by: Avery Zz<br>Signature: ____<br>Date: [date]</p>', ['Avery Zz']),"
          "$f('<p>Approved by: [name, title]<br>Signature: ____<br>Date: [date]</p>', ['Avery Zz']),"
          "$f('<p>Risk owner: Avery Zz · Date: [date]</p>', ['Avery Zz']),"                                        # no signature line: not a block to sign
          "$f('<p>Approved by: Avery Zz<br>Signature: ____<br>Date approved: Jan 5, 2026</p>', ['Avery Zz']),"   # already dated by hand
          "$f('<p>Approved by: Zz, Avery<br>Signature: ____<br>Date: [date]</p>', ['Zz, Avery']),"                 # a contact named with a comma
          "$f('<p>Approved by: Zz, Director<br>Signature: ____<br>Date: [date]</p>', ['Zz, Avery']),"              # a surname alone isn't the person
          "$f('<p>Approved by: Avery Zz<br>Signature: ____<br>Date: [date]</p>', [3 => 'Avery Zz'])]);")          # the signer's position, not an index
m = json.loads(res.stdout or "[]")
ok(m == [["avery  zz., CEO", 1], None, None, [None, None], None, None, ["Zz, Avery", 0], None, ["Avery Zz", 3]],
   f"a filled-in name is matched to a signer (whole name, loosely) only in a block left to sign; other names and 'Prepared by' aren't: {m} {res.stderr[:200]}")

try:
    A = contact("Avery Zz", "avery@sign246.example")
    Bb = contact("Blake Zz", "blake@sign246.example")
    body = ("<h1>Zz246 Policy</h1><p>" + "Staff lock their screens. " * 15 + "</p><h2>Review and approval</h2>"
            "<p><b>Approved by:</b> Avery Zz, Managing Partner<br><b>Signature:</b> ______________________<br><b>Date approved:</b> [date]<br><b>Next review date:</b> [date]</p>"
            "<p>Questions go to the office manager.</p>")
    D = add_doc("Zz246 Filled policy", body)
    before = q("select body_html, version from documents where id = %s", D)[0]

    # ---- the PDF that is sent: Avery's own block (name as written), then Blake's
    send(D, [Bb, A])
    R = last_request(D)
    slots = json.loads(R["sign_slots"] or "[]")
    ok([s["who"] for s in slots] == [1, 0], f"the signer named in the block comes first, in it: {[s['who'] for s in slots]}")
    ok(slots and slots[0]["name"][2] == 0 and slots[1]["name"][2] > 0, "the name written in the document isn't stamped over; the other signer's name line is a blank")
    st = pdf_text(source(R))
    ok("Approved by: Avery Zz, Managing Partner" in st and st.count("Approved by:") == 2 and "Signed by:" not in st and "Approval" not in st.replace("approval", ""),
       "the block is used as written, with no extra Approval block at the end")
    ok("______________________" not in st and "Next review date: Nov 19, 2027" in st and "Questions go to the office manager." in st, "its blank lines become the signing blanks; the rest of the document follows")

    # ---- signed: the stamped PDF and Align's own pages
    sign("blake@sign246.example", "Blake Zz", "Office Manager")
    sign("avery@sign246.example", "Avery Zz", "Partner")
    R = last_request(D)
    ok(R["status"] == "completed", "completed")
    pt = pdf_text(tech.get(B + f"/documents/{D}/signatures/{R['id']}/pdf").content)
    doc_part = pt.split("Signatures and certificate", 1)[0]  # the certificate lists each signer as they signed
    ok("Blake Zz, Office Manager" in doc_part and "Avery Zz, Partner" not in doc_part and "Signatures and certificate" in pt, "Blake's name is stamped in his blank; Avery's stays as the document wrote it")
    t = tech.get(B + f"/documents/{D}").text
    area = signed_area(t)
    ok(area and not errs(t), "the document page opens on the signed text")
    ok("Signed by Blake Zz, Avery Zz" in H.unescape(area) and "data-doc-edit" in area and 'id="doc-editor-wrap" class="d-none"' in t,
       "it says who signed, with Edit; the editor is hidden until then")
    ok(area.count('class="doc-signed-block"') == 2 and area.count('class="doc-sig-typed"') == 2 and "Avery Zz, Managing Partner" in area and "Blake Zz, Office Manager" in area,
       "both signatures are in the document's own block, Avery's under the name as written")
    ok("______________________" not in area and "[date]" not in area and "Questions go to the office manager." in area, "no blank lines left; the rest of the document is there")
    p = tech.get(B + f"/documents/{D}/print").text
    ok('class="doc-sig-typed"' in p and "______________________" not in p and "Avery Zz, Managing Partner" in p, "the printout shows the signatures too")
    ok(q("select body_html, version from documents where id = %s", D)[0] == before, "the document itself isn't changed")

    # ---- in a browser: Edit swaps the signed text for the editor (screenshots kept with the logs)
    from playwright.sync_api import sync_playwright
    with sync_playwright() as pw:
        br = pw.chromium.launch(); pg = br.new_page(viewport={"width": 1440, "height": 900})
        errors = []; pg.on("pageerror", lambda e: errors.append(str(e)))
        pg.goto(B + "/login"); pg.fill("input[name=email]", "tech@example.com"); pg.fill("input[name=password]", TECH_PASSWORD); pg.click("button")
        __import__('sitecustomize').after_login(pg, "tech@example.com"); pg.wait_for_load_state()
        pg.goto(B + f"/documents/{D}"); pg.wait_for_selector("#doc-signed")
        pg.locator(".doc-signed-block").first.scroll_into_view_if_needed()
        pg.screenshot(path="/tmp/msp-align-tests/sign246_page.png")
        pg.click("[data-doc-edit]"); pg.wait_for_timeout(300)
        ok(pg.is_hidden("#doc-signed") and pg.is_visible("#doc-editor .ql-editor") and not errors, f"Edit shows the editor in place of the signed text ({errors})")
        pg.goto(B + f"/documents/{D}/print"); pg.wait_for_load_state()
        pg.locator(".doc-signed-block").first.scroll_into_view_if_needed()
        pg.screenshot(path="/tmp/msp-align-tests/sign246_print.png")
        # someone else changes the text while the signed view is open: the live refresh leaves it for the editor
        pg.goto(B + f"/documents/{D}"); pg.wait_for_selector("#doc-signed")
        q("update documents set body_html = concat(body_html, '<p>Zz246 later rule.</p>'), version = version + 1, updated_by = 1 where id = %s", D)
        try:
            pg.wait_for_selector("#doc-signed", state="hidden", timeout=25000)
        except Exception:
            pass
        ok(pg.is_hidden("#doc-signed") and pg.is_visible("#doc-editor .ql-editor") and "Zz246 later rule." in pg.inner_text("#doc-editor"), "after someone else changes the text, the page shows the editor with it")
        br.close()
    q("update documents set body_html = %s, version = %s where id = %s", before["body_html"], before["version"], D)

    # ---- what signers type is escaped; a drawn signature shows only as a real PNG
    res = php("$img = imagecreatetruecolor(60, 20); ob_start(); imagepng($img); $png = base64_encode(ob_get_clean());"
              "$h = '<p>Approved by: [name]<br>Signature: ____<br>Date: [date]</p>';"
              "echo json_encode([Align\\Docs\\SignBlock::signedHtml($h, [['who' => 0, 'label' => null, 'name' => 'Pat', 'sig' => ['kind' => 'drawn', 'name' => 'Pat <b>', 'title' => '', 'png' => $png, 'at' => '2026-12-01 10:00:00']]]),"
              "Align\\Docs\\SignBlock::signedHtml($h, [['who' => 0, 'label' => null, 'name' => 'Pat', 'sig' => ['kind' => 'drawn', 'name' => 'Pat', 'png' => 'AAAA\"><script>x</script>', 'at' => '2026-12-01']]])]);")
    h = json.loads(res.stdout or '["", ""]')
    ok('<img class="doc-sig-img" src="data:image/png;base64,' in h[0] and "Pat &lt;b&gt;" in h[0] and "<b>Pat <b>" not in h[0], f"a drawn signature is an image; names are escaped: {h[0][:160]}")
    ok("<script>" not in h[1] and "<img" not in h[1] and "doc-sig-typed" in h[1], "a signature that isn't a PNG isn't put in an image")

    # ---- a read-only user sees it without Edit
    vt = login("viewer@example.com", "ViewerPassword123!").get(B + f"/documents/{D}").text
    ok(signed_area(vt) and 'class="doc-sig-typed"' in signed_area(vt) and "data-doc-edit" not in vt, "a viewer sees the signed text, with no Edit")

    # ---- the client portal: the signatures, no signer addresses
    q("update documents set portal_shared = 1 where id = %s", D)
    php('Align\\DB::insert("portal_users", ["client_id"=>1,"email"=>"p246@sign246.example","name"=>"Zz246 Portal","password_hash"=>Align\\Security::hashPassword("PortalPassword246!"),"is_active"=>1,'
        '"can_documents"=>1,"totp_enabled"=>1,"totp_secret_enc"=>Align\\Crypto::encrypt("KRSXG5CTMVRXEZLUKRSXG5CTMVRXEZLU"),"password_changed_at"=>date("Y-m-d H:i:s")]);')
    ps = requests.Session()
    r = ps.post(B + "/portal/login", data={"_csrf": csrf(ps, "/portal/login"), "email": "p246@sign246.example", "password": "PortalPassword246!"})
    if r.url.endswith("/portal/login/2fa"):
        ps.post(B + "/portal/login/2fa", data={"_csrf": csrf(ps, "/portal/login/2fa"), "code": totp("KRSXG5CTMVRXEZLUKRSXG5CTMVRXEZLU")})
    pt2 = ps.get(B + f"/portal/documents/{D}").text
    ok(pt2.count('class="doc-sig-typed"') == 2 and "Avery Zz, Managing Partner" in pt2 and "______________________" not in pt2 and not errs(pt2), "the portal shows the signed text")
    ok("@sign246.example" not in pt2.replace("p246@sign246.example", ""), "...with no signer's email address")

    # ---- a request sent before 2.46.0 (its PDF didn't use the filled-in block): the page matches that PDF
    old = [dict(sl, name=[sl["name"][0], sl["name"][1], 200]) for sl in json.loads(R["sign_slots"])]
    q("update doc_sign_requests set sign_slots = %s where id = %s", json.dumps(old), R["id"])
    area = signed_area(tech.get(B + f"/documents/{D}").text)
    ok("<h2>Approval</h2>" in area and "______________________" in area and area.count('class="doc-signed-block"') == 2,
       "the block filled in by hand stays as it is and the signatures follow under Approval, as its PDF has them")
    q("update doc_sign_requests set sign_slots = %s where id = %s", R["sign_slots"], R["id"])
    # an acknowledgment is never shown as signatures
    q("update doc_sign_requests set kind = 'acknowledge' where id = %s", R["id"])
    ok("data-doc-signed" not in tech.get(B + f"/documents/{D}").text, "a completed acknowledgment doesn't open the signed view")
    q("update doc_sign_requests set kind = 'signature' where id = %s", R["id"])

    # ---- the text changes: back to the editor and the blanks
    q("update documents set body_html = concat(body_html, '<p>One more rule.</p>') where id = %s", D)
    t = tech.get(B + f"/documents/{D}").text
    ok("data-doc-signed" not in t and 'id="doc-editor-wrap" class=""' in t and 'id="doc-guide"' in t and 'doc-guide d-none' not in t, "once the text changes, the page opens in the editor")
    ok("______________________" in tech.get(B + f"/documents/{D}/print").text, "and the printout shows the blank lines again (it needs signing again)")

    # ---- a name that isn't anyone signing: kept as written, Align's block at the end (as before)
    F = add_doc("Zz246 Board policy", "<h1>Board</h1><p>" + "Rules apply. " * 15 + "</p><p>Approved by: Board of Directors<br>Signature: ____________<br>Date approved: [date]</p>")
    send(F, [A])
    ft = pdf_text(source(last_request(F)))
    ok("Approved by: Board of Directors" in ft and "Signed by:" in ft, "a block naming someone else stays; a new one is added for the signer")
    sign("avery@sign246.example", "Avery Zz", "Partner")
    area = signed_area(tech.get(B + f"/documents/{F}").text)
    ok("<h2>Approval</h2>" in area and "Avery Zz, Partner" in area and "Approved by:</b> Board of Directors" not in area, "Align's page adds the same Approval block with the signature")

    # ---- a countersignature: last, in the PDF and on the page
    G = add_doc("Zz246 Countersigned policy", "<h1>Counter</h1><p>" + "Rules apply. " * 15 + "</p><p>Approved by: [name, title]<br>Signature: ____<br>Date approved: [date]</p>")
    tech.post(B + f"/documents/{G}/signatures", data={"_csrf": csrf(tech, f"/documents/{G}"), "signers[]": [str(A)], "days": "30", "message": "", "countersign": "1"})
    RG = last_request(G)
    ok([sl["who"] for sl in json.loads(RG["sign_slots"])] == [0, "counter"], "the countersigner's blank comes last")
    sign("avery@sign246.example", "Avery Zz", "Partner")
    tech.post(B + f"/documents/{G}/signatures/{RG['id']}/countersign", data={"_csrf": csrf(tech, f"/documents/{G}"), "sig_kind": "type", "sig_typed": "Tess Tech", "sig_name": "Tess Tech", "sig_title": "vCIO", "consent": "1"})
    area = signed_area(tech.get(B + f"/documents/{G}").text)
    ok(last_request(G)["status"] == "completed" and "Countersigned by:</b> Tess Tech, vCIO" in area and area.index("Avery Zz, Partner") < area.index("Tess Tech"),
       "the page shows the countersignature after the signer's")
finally:
    q("delete from portal_users where email = 'p246@sign246.example'")
    cleanup()
done()
