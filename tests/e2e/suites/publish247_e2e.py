"""2.47.0 One document, one published text, one working draft (Docs\\Publishing).
- The editor saves to the draft; the client portal, printouts and signing use the published text, which only changes
  when someone presses Publish (v1, v2 …, with a note in the history, and the next review moved on).
- Unpublished changes show on the page and in the lists; Discard puts the draft back; Archive / Restore replace the
  status dropdown; autosave can no longer change the status.
- "Needs signing again" follows Publish, not typing. Documents from before keep their text as published v1.
Everything is made up (Zz247, *.example addresses)."""
import json
from lib import *

C = 1
tech = login("tech@example.com", TECH_PASSWORD)


def doc(i): return q("select * from documents where id = %s", i)[0]
def page(i, s=None): return (s or tech).get(B + f"/documents/{i}").text
def save(i, body, **extra):
    d = doc(i)
    r = tech.post(B + f"/documents/{i}/save", data={"_csrf": csrf(tech, f"/documents/{i}"), "base_version": str(d["version"]), "title": d["title"], "body": body, **extra})
    return r.json() if r.headers.get("content-type", "").startswith("application/json") else {"status": r.status_code}
def publish(i, note="", base=None, then=None):
    data = {"_csrf": csrf(tech, f"/documents/{i}"), "base_version": str(doc(i)["version"] if base is None else base), "note": note}
    if then:
        data["then"] = then
    return tech.post(B + f"/documents/{i}/publish", data=data)
def add_doc(title, body, status="draft"):
    q("insert into documents (client_id, title, category, kind, status, body_html, review_due, portal_shared, created_by) values (%s, %s, 'policy', 'page', %s, %s, '2026-01-01', 1, 1)", C, title, status, body)
    return q("select id from documents where title = %s", title)[0]["id"]


def cleanup():
    q("delete from documents where title like '%%Zz247%%'")
    q("delete from contacts where email like '%%@pub247.example'")
    q("delete from portal_users where email = 'p247@pub247.example'")


cleanup()
# ---- documents from before: Active and Archived pages became published v1 with their text; drafts and files didn't
# (the suites' own fixtures are added after the migration ran, so it runs again here: it is safe to repeat)
for st in ("active", "archived", "draft"):  # documents as they were before 2.47.0 (no published text)
    q("insert into documents (client_id, title, category, kind, status, body_html, created_by) values (%s, %s, 'policy', 'page', %s, %s, 1)", C, f"Zz247 Legacy {st}", st, f"<p>Zz247 legacy {st}</p>")
mig = php('$f = require APP_ROOT . "/db/migrations/108_document_publishing.php"; $f(); echo "ran";')
ok(mig.stdout.strip() == "ran", "the migration can run again: " + mig.stderr[:200])
# (a document whose earlier draft copy migration 109 folded in has that copy as its draft: checked further down)
rows = q("select id, title, kind, status, published_version, published_html is not null as has, published_html = body_html as same from documents d where (title not like '%%Zz247%%' or title like 'Zz247 Legacy %%')"
         " and not exists (select 1 from document_versions v where v.document_id = d.id and v.note like 'Before the draft copy%%')")
ok(all(r["published_version"] == 1 and r["has"] and r["same"] for r in rows if r["kind"] == "page" and r["status"] in ("active", "archived")) and rows,
   "existing Active and Archived written documents are published v1 with their current text")
ok(all(r["published_version"] == 0 and not r["has"] for r in rows if r["kind"] == "file" or r["status"] == "draft"), "drafts and uploaded files have no published text")

try:
    D = add_doc("Zz247 Backup policy", "<h1>Backup policy</h1><p>Backups run nightly. Zz247-one</p>")
    t = page(D)
    ok('id="doc-pub-state"' in t and ">Draft<" in t and 'id="doc-publish-btn"' in t and ">Publish<" in t.replace('<i class="fas fa-upload me-1"></i>', "") and 'id="doc-status"' not in t,
       "a new document is a Draft with a Publish button (no status dropdown)")
    ok("Not published yet." in t and "Save version" not in t, "its history says it isn't published yet; there's no Save version button")

    # ---- first publish
    r = publish(D, "First version, approved by the client")
    d = doc(D)
    v = q("select * from document_versions where document_id = %s and kind = 'publish' order by id desc limit 1", D)
    nxt = php("echo Align\\Docs\\Overview::nextReview(1);").stdout.strip()
    ok(d["status"] == "active" and d["published_version"] == 1 and d["published_html"] == d["body_html"] and str(d["review_due"]) == nxt,
       f"Publish makes it Published v1 with its text, and moves the next review on ({d['status']}, v{d['published_version']}, {d['review_due']} vs {nxt})")
    ok(v and v[0]["pub_version"] == 1 and v[0]["note"] == "Published v1: First version, approved by the client", "the history keeps 'Published v1' with the note")
    ok("Published v1." in flash(r.text) and q("select 1 from audit_log where action = 'document.publish' and detail like %s", f"#{D} %v1%"), "it says so, and it's audited")
    t = page(D)
    ok("Published v1" in t and 'data-needs-changes="1"' in t and 'id="doc-publish-btn"' in t and "Publish changes" in t and "data-hist-publish" in t,
       "the page shows Published v1, with Publish changes (until there are changes, it's disabled)")

    # ---- editing changes the draft only
    j = save(D, "<h1>Backup policy</h1><p>Backups run every hour. Zz247-two</p>", status="archived")
    d = doc(D)
    ok(j.get("pending") is True and j.get("label") == "Published v1 · unpublished changes", f"a save says there are unpublished changes: {j}")
    ok("Zz247-two" in d["body_html"] and "Zz247-one" in d["published_html"] and d["status"] == "active", "the draft changed; the published text didn't, and autosave can't change the status")
    t = page(D)
    ok("data-pending-banner" in t and "Unpublished changes." in t and "still use v1" in t and f"/documents/{D}/print?draft=1" in t and f"/documents/{D}/discard" in t,
       "the page says so, with Print the draft and Discard changes")
    lst = tech.get(B + f"/clients/{C}/documents").text
    ok("data-unpublished" in lst.split(f'href="/documents/{D}"', 1)[1].split("</tr>", 1)[0], "the client's document list shows Unpublished changes")
    p = tech.get(B + f"/documents/{D}/print").text
    pd = tech.get(B + f"/documents/{D}/print?draft=1").text
    ok("Zz247-one" in p and "Zz247-two" not in p and "Version 1" in p, "the printout is the published text")
    ok("Zz247-two" in pd and "doc-draft-mark" in pd, "Print the draft prints the draft, marked DRAFT")

    # ---- the portal shows the published text
    php('Align\\DB::insert("portal_users", ["client_id"=>1,"email"=>"p247@pub247.example","name"=>"Zz247 Portal","password_hash"=>Align\\Security::hashPassword("PortalPassword247!"),"is_active"=>1,'
        '"can_documents"=>1,"totp_enabled"=>1,"totp_secret_enc"=>Align\\Crypto::encrypt("KRSXG5CTMVRXEZLUKRSXG5CTMVRXEZLU"),"password_changed_at"=>date("Y-m-d H:i:s")]);')
    ps = requests.Session()
    r = ps.post(B + "/portal/login", data={"_csrf": csrf(ps, "/portal/login"), "email": "p247@pub247.example", "password": "PortalPassword247!"})
    if r.url.endswith("/portal/login/2fa"):
        ps.post(B + "/portal/login/2fa", data={"_csrf": csrf(ps, "/portal/login/2fa"), "code": totp("KRSXG5CTMVRXEZLUKRSXG5CTMVRXEZLU")})
    pt = ps.get(B + f"/portal/documents/{D}").text
    ok("Zz247-one" in pt and "Zz247-two" not in pt and "Version 1" in pt, "the client portal shows the published text, not the draft")
    pd = doc(D)
    q("update documents set published_at = '2026-02-03 10:00:00' where id = %s", D)
    pl = ps.get(B + "/portal/documents").text
    want = php('echo fmt_date("2026-02-03 10:00:00");').stdout.strip()
    ok("Zz247 Backup policy" in pl and "updated " + want in pl, "the portal's list dates a written document by when it was published, not its last draft save")
    q("update documents set published_at = %s where id = %s", pd["published_at"], D)
    t = page(D)
    m = re.search(r'<div[^>]*data-unpublished-note[^>]*>', t)
    ok(m and "hidden" not in m.group(0) and "This sends published v1" in t, "the signing dialogs say they send published v1 while there are unpublished changes")

    # ---- publishing what you haven't seen is refused; nothing to publish is said
    before = doc(D)
    r = publish(D, base=before["version"] - 1)
    ok("Someone changed this document" in flash(r.text) and doc(D)["published_version"] == 1, "a publish from an older version is refused")
    r = publish(D, "Hourly backups")
    d = doc(D)
    ok(d["published_version"] == 2 and "Zz247-two" in d["published_html"] and "Zz247-two" in ps.get(B + f"/portal/documents/{D}").text, "Publish changes makes v2, and the portal shows it")
    r = publish(D)
    ok("There are no changes to publish." in flash(r.text) and doc(D)["published_version"] == 2, "with no changes there's nothing to publish")

    # ---- discard
    save(D, "<h1>Backup policy</h1><p>Scratch Zz247-three</p>")
    r = tech.post(B + f"/documents/{D}/discard", data={"_csrf": csrf(tech, f"/documents/{D}"), "base_version": str(doc(D)["version"])})
    d = doc(D)
    ok(d["body_html"] == d["published_html"] and "Zz247-two" in d["body_html"], "Discard changes puts the draft back to the published text")
    ok(q("select 1 from document_versions where document_id = %s and note = 'Unpublished changes discarded (kept here)' and body_html like '%%Zz247-three%%'", D), "the discarded draft is kept in the history")

    # ---- restoring an old version goes into the draft
    v1 = q("select id from document_versions where document_id = %s and kind = 'publish' and pub_version = 1", D)[0]["id"]
    tech.post(B + f"/documents/{D}/versions/{v1}/restore", data={"_csrf": csrf(tech, f"/documents/{D}/versions/{v1}")})
    d = doc(D)
    ok("Zz247-one" in d["body_html"] and "Zz247-two" in d["published_html"] and d["published_version"] == 2, "restoring v1 puts its text in the draft; v2 stays published")
    tech.post(B + f"/documents/{D}/discard", data={"_csrf": csrf(tech, f"/documents/{D}"), "base_version": str(doc(D)["version"])})

    # ---- signing follows Publish
    q("insert into contacts (client_id, source, name, email, title) values (%s, 'manual', 'Avery Zz', 'avery@pub247.example', 'Manager')", C)
    A = q("select id from contacts where email = 'avery@pub247.example'")[0]["id"]
    tech.post(B + f"/documents/{D}/signatures", data={"_csrf": csrf(tech, f"/documents/{D}"), "signers[]": [str(A)], "days": "30", "message": "", "resign": "1"})
    R = q("select * from doc_sign_requests where document_id = %s order by id desc limit 1", D)[0]
    ok(R["doc_version"] == 2, f"a signature request records the published version (v{R['doc_version']})")
    msg = [m["message"] for m in requests.get(M + "/mock/graph").json()["mail"] if any(x["emailAddress"]["address"] == "avery@pub247.example" for x in m["message"]["toRecipients"])][-1]
    u = re.sub(r"^https?://[^/]+", B, re.search(r'href="(https?://[^"]+/portal/docsign/[A-Za-z0-9_-]+)"', msg["body"]["content"]).group(1))
    s = requests.Session()
    s.post(u, data={"_csrf": re.search(r'name="_csrf" value="([^"]+)"', s.get(u).text).group(1), "sig_kind": "type", "sig_typed": "Avery Zz", "sig_name": "Avery Zz", "sig_title": "Manager", "consent": "1"})
    ok(q("select status from doc_sign_requests where id = %s", R["id"])[0]["status"] == "completed" and "data-doc-signed" in page(D), "signed: the page opens on the signed text")
    save(D, "<h1>Backup policy</h1><p>Backups run every hour. Zz247-four</p>")
    t = page(D)
    ok("data-needs-resign" not in t and "data-doc-signed" not in t and "publishing these changes means signing it again" in t,
       "typing doesn't make it need signing again; the page opens in the editor and says publishing will")
    ok("v2 is signed. Publishing changes it" in t and 'name="then" value="sign"' in t, "the Publish window warns, and offers Publish and send for signature")
    r = publish(D, "Four", then="sign")
    ok(r.url.endswith(f"/documents/{D}?sign=1") and "data-needs-resign" in r.text, "after publishing it needs signing again, and the signing window opens")

    # ---- archive and restore
    tech.post(B + f"/documents/{D}/archive", data={"_csrf": csrf(tech, f"/documents/{D}"), "archived": "1"})
    ok(doc(D)["status"] == "archived" and ps.get(B + f"/portal/documents/{D}").status_code == 404, "Archive takes it out of the portal")
    ok('id="doc-publish-btn"' not in page(D) and "Restore from the archive" in page(D), "an archived document has no Publish, and offers Restore")
    tech.post(B + f"/documents/{D}/archive", data={"_csrf": csrf(tech, f"/documents/{D}"), "archived": "0"})
    ok(doc(D)["status"] == "active", "Restore makes it Published again")
    E = add_doc("Zz247 Never published", "<p>Draft only</p>")
    tech.post(B + f"/documents/{E}/archive", data={"_csrf": csrf(tech, f"/documents/{E}"), "archived": "1"})
    tech.post(B + f"/documents/{E}/archive", data={"_csrf": csrf(tech, f"/documents/{E}"), "archived": "0"})
    ok(doc(E)["status"] == "draft", "a document never published goes back to Draft")

    # ---- a document from before (Active, no published text yet) keeps its text as published when edited
    F = add_doc("Zz247 Old active", "<p>Old text Zz247-old</p>", status="active")
    save(F, "<p>New text Zz247-new</p>")
    f = doc(F)
    ok("Zz247-old" in f["published_html"] and "Zz247-new" in f["body_html"] and f["published_version"] == 1, "its text from before stays published (v1); the edit is a draft")

    # ---- Mark reviewed from the document; viewers see no Publish
    q("update documents set review_due = '2026-01-01' where id = %s", D)
    r = tech.post(B + f"/documents/{D}/reviewed", data={"_csrf": csrf(tech, f"/documents/{D}"), "back": "doc"})
    ok(str(doc(D)["review_due"]) == nxt and r.url.endswith(f"/documents/{D}"), "Mark reviewed on the document moves the next review on")
    vt = page(D, login("viewer@example.com", "ViewerPassword123!"))
    ok("Published v3" in vt and 'id="doc-publish-btn"' not in vt, "a viewer sees the status, with no Publish")

    # ---- the documents overview: a published document with unpublished changes says so
    act = lambda d: php("$m = new ReflectionMethod(Align\\Docs\\Overview::class, 'action'); $m->setAccessible(true); echo $m->invoke(null, json_decode('" + json.dumps(d) + "', true), '2026-06-01', '2026-07-01');").stdout.strip()
    base = {"status": "active", "stale": [], "blanks": 0, "review_due": "2027-01-01"}
    ok(act({**base, "pending": True}) == "publish" and act({**base, "pending": False}) == "ok" and act({**base, "pending": True, "stale": {"x": ["a", "b"]}}) == "update",
       "the overview's next step: Unpublished changes for a pending draft (after Update available)")

    # ---- the draft copies from before fold into their documents (migration 109)
    S1 = add_doc("Zz247 Fold source", "<p>Zz247 fold published</p>", "active")
    q("update documents set published_html = body_html, published_version = 2, version = 5 where id = %s", S1)
    q("insert into documents (client_id, title, category, kind, status, body_html, ai_source_id, created_by) values (%s, 'Zz247 Fold source (draft Jan 1, 2026)', 'policy', 'page', 'draft', '<p>Zz247 old copy</p>', %s, 1)", C, S1)
    OLDC = q("select max(id) id from documents where title like 'Zz247 Fold source (draft%%'")[0]["id"]
    q("insert into documents (client_id, title, category, kind, status, body_html, ai_source_id, created_by) values (%s, 'Zz247 Fold source (AI draft Feb 1, 2026)', 'policy', 'page', 'draft', '<p>Zz247 newest copy</p>', %s, 1)", C, S1)
    NEWC = q("select id from documents where title = 'Zz247 Fold source (AI draft Feb 1, 2026)'")[0]["id"]
    S2 = add_doc("Zz247 Busy source", "<p>Zz247 busy published</p>", "active")
    q("update documents set published_html = body_html, published_version = 1, body_html = '<p>Zz247 busy unpublished</p>' where id = %s", S2)
    q("insert into documents (client_id, title, category, kind, status, body_html, ai_source_id, created_by) values (%s, 'Zz247 Busy source (draft)', 'policy', 'page', 'draft', '<p>Zz247 busy copy</p>', %s, 1)", C, S2)
    BUSYC = q("select id from documents where title = 'Zz247 Busy source (draft)'")[0]["id"]
    # a never-published source (a Draft) with two copies: after the first fold, its older copy must not follow
    S3 = add_doc("Zz247 Draft source", "<p>Zz247 draft own</p>", "draft")
    for t3 in ("Zz247 Draft source (draft A)", "Zz247 Draft source (draft B)"):
        q("insert into documents (client_id, title, category, kind, status, body_html, ai_source_id, created_by) values (%s, %s, 'policy', 'page', 'draft', %s, %s, 1)", C, t3, "<p>" + t3 + "</p>", S3)
    for _ in range(2):  # safe to run again
        mig = php('$f = require APP_ROOT . "/db/migrations/109_fold_draft_copies.php"; $f(); echo "ran";')
        ok(mig.stdout.strip() == "ran", "migration 109 runs: " + mig.stderr[:200])
    s1, newc, oldc = doc(S1), doc(NEWC), doc(OLDC)
    ok(s1["body_html"] == "<p>Zz247 newest copy</p>" and s1["published_html"] == "<p>Zz247 fold published</p>" and s1["published_version"] == 2 and s1["status"] == "active" and s1["version"] == 6,
       "the newest copy's text becomes the document's draft; its published text and version stay")
    vs = q("select note, body_html from document_versions where document_id = %s order by id", S1)
    ok(vs[-2]["body_html"] == "<p>Zz247 fold published</p>" and vs[-2]["note"].startswith("Before the draft copy") and ("#%d" % NEWC) in vs[-1]["note"], "the history keeps the draft before and names the copy")
    ok(newc["status"] == "archived" and q("select 1 from document_versions where document_id = %s and note like 'Archived: its text is now the draft of #%s%%'", NEWC, S1) and oldc["status"] == "draft",
       "the copy is archived with a note; an older copy is left as it is")
    ok(doc(S2)["body_html"] == "<p>Zz247 busy unpublished</p>" and doc(BUSYC)["status"] == "draft", "a document with unpublished changes of its own keeps them and its copy")
    ok(doc(S3)["body_html"] == "<p>Zz247 Draft source (draft B)</p>" and q("select status from documents where title = 'Zz247 Draft source (draft A)'")[0]["status"] == "draft",
       "running it again doesn't fold an older copy over a document already folded")
    t = page(S1)
    ok("Published v2 · unpublished changes" in t and "data-pending-banner" in t, "the folded document shows its unpublished changes, ready to publish")

    # ---- in a browser: typing shows unpublished changes; Publish publishes what was typed
    from playwright.sync_api import sync_playwright
    with sync_playwright() as pw:
        br = pw.chromium.launch(); pg = br.new_page(viewport={"width": 1440, "height": 900})
        errors = []; pg.on("pageerror", lambda e: errors.append(str(e)))
        pg.goto(B + "/login"); pg.fill("input[name=email]", "tech@example.com"); pg.fill("input[name=password]", TECH_PASSWORD); pg.click("button")
        __import__('sitecustomize').after_login(pg, "tech@example.com"); pg.wait_for_load_state()
        G = add_doc("Zz247 Browser policy", "<h1>Browser</h1><p>First text.</p>")
        publish(G, "v1")
        pg.goto(B + f"/documents/{G}"); pg.wait_for_selector("#doc-editor .ql-editor")
        ok(pg.is_disabled("#doc-publish-btn"), "with nothing changed, Publish changes is disabled")
        pg.click("#doc-editor .ql-editor p"); pg.keyboard.press("End"); pg.keyboard.type(" Typed Zz247-five.")
        for _ in range(30):  # (the page's CSP refuses wait_for_function's eval: poll instead)
            if "unpublished" in pg.inner_text("#doc-pub-state"):
                break
            pg.wait_for_timeout(500)
        ok(pg.is_enabled("#doc-publish-btn"), "after typing, the status says unpublished changes and Publish is enabled")
        pg.screenshot(path="/tmp/msp-align-tests/publish247_page.png")
        pg.click("#doc-publish-btn"); pg.wait_for_selector("#modal-publish.show")
        pg.fill("#publish-note", "Typed in the browser"); pg.wait_for_timeout(400)  # let the fade finish
        pg.screenshot(path="/tmp/msp-align-tests/publish247_modal.png")
        pg.press("#publish-note", "Enter"); pg.wait_for_load_state(); pg.wait_for_selector("#doc-pub-state")  # Enter: Publish only
        g = doc(G)
        ok("sign=1" not in pg.url and not pg.locator("#modal-send-sign.show").count(), "Enter in the note publishes only (it doesn't open Send for signature)")
        ok(g["published_version"] == 2 and "Zz247-five" in g["published_html"] and "Published v2" in pg.inner_text("#doc-pub-state") and not errors,
           f"Publish in the browser saves what was typed and publishes it ({errors})")
        br.close()
finally:
    cleanup()
done()
