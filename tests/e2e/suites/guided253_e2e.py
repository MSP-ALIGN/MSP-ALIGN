"""2.53.0 Guided meetings. The stage a meeting opens on, by the clock and by hand; the suggested agenda (nothing internal
in it, nothing saved until Use); decisions made in the meeting (approve with a quarter, decline, later, undo, once, only
this client's, not after it's completed); action items written in it, on To do and in From last time; notes saved as you
type, never over someone else's; booking the next one; the summary; AI's action items; viewers, CSRF; nothing in the
portal; the page in a browser, two people at once, and on a phone; the migration run twice."""
import atexit, datetime, hashlib, json
from lib import *
from playwright.sync_api import sync_playwright

ADMIN = login("admin@example.com", "LongPassword123!"); TECH = login("tech@example.com", TECH_PASSWORD); VIEWER = login("viewer@example.com", "ViewerPassword123!")
uid = lambda e: q("select id from users where email=%s", e)[0]["id"]
AID, TID = uid("admin@example.com"), uid("tech@example.com")
NOW = datetime.datetime.fromisoformat(php("echo date('Y-m-d H:i:s');").stdout.strip())
at = lambda **k: (NOW + datetime.timedelta(**k)).strftime("%Y-%m-%d %H:%M:%S")
def cleanup():
    q("delete from action_items where title like 'Zg253%%'"); q("delete from meetings where title like 'Zg253%%' or client_id in (select id from clients where name like 'Zg253%%')"); q("delete from clients where name like 'Zg253%%'")
cleanup(); atexit.register(cleanup); LOG = q("select coalesce(max(id), 0) i from audit_log")[0]["i"]
def client(name): q("insert into clients (name, source, meeting_cadence) values (%s, 'manual', 'quarterly')", name); return q("select id from clients where name=%s", name)[0]["id"]
C1, C2 = client("Zg253 One"), client("Zg253 Two")
def meeting(title, start, end, cid=C1, typ="qbr", status="scheduled", **c):
    f = {"uid": hashlib.md5(title.encode()).hexdigest(), "client_id": cid, "title": "Zg253 " + title, "type": typ, "status": status, "starts_at": start, "ends_at": end, "owner_id": TID, **c}
    q("insert into meetings (" + ",".join(f) + ") values (" + ",".join(["%s"] * len(f)) + ")", *f.values()); return q("select id from meetings where title=%s", "Zg253 " + title)[0]["id"]
def project(title, cid=C1, **c):
    f = {"client_id": cid, "title": "Zg253 " + title, "category": "project", "status": "proposed", "status_seen": "proposed", "cost": 4321, **c}
    q("insert into roadmap_items (" + ",".join(f) + ") values (" + ",".join(["%s"] * len(f)) + ")", *f.values()); return q("select id from roadmap_items where title=%s", "Zg253 " + title)[0]["id"]
P = lambda i: q("select * from roadmap_items where id=%s", i)[0]
MD = lambda i, m=None: (q("select * from meeting_decisions where roadmap_item_id=%s and meeting_id=%s", i, m or live) or [None])[0]
M_ = lambda i: q("select * from meetings where id=%s", i)[0]
def page(s, i, qs=""): return s.get(B + f"/meetings/{i}{qs}").text
def post(s, path, **d): return s.post(B + path, data={"_csrf": csrf(s, "/"), **d})
def tab(t): m = re.search(r'data-stage="(\w+)" aria-current="page"', t); return m.group(1) if m else None
soon, live, over = meeting("soon", at(days=5), at(days=5, hours=1)), meeting("live", at(minutes=-10), at(minutes=50), attendees="pat@zg253.example", location="Main office"), meeting("over", at(days=-2), at(days=-2, hours=1))
early, inside = meeting("early", at(minutes=30), at(minutes=90)), meeting("inside", at(minutes=10), at(minutes=70))
done_m, gone = meeting("done", at(days=-90), at(days=-90, hours=1), status="completed", notes="Zg253 old note"), meeting("cancelled", at(days=3), at(days=3, hours=1), status="cancelled")
internal = meeting("internal", at(minutes=-5), at(minutes=25), None, "internal"); about = meeting("about", at(minutes=-5), at(minutes=25), typ="internal")
A_, B_, C_, D_, OTHER = project("Firewall", target_quarter=None), project("Wi-Fi"), project("Phones", description="Zg253 text the client reads"), project("Backup"), project("Not theirs", C2)

# ---- stages
for i, want in ((soon, "prepare"), (early, "prepare"), (inside, "run"), (live, "run"), (over, "wrap")):
    t = page(TECH, i); ok(tab(t) == want and not errs(t), f"meeting {i} opens on {want}: {tab(t)}")
for i in (done_m, gone):
    t = page(TECH, i, "?stage=run"); ok(tab(t) is None and "data-stage" not in t and "Reports</h3>" in t and "Zg253" in t and not errs(t), "one that's completed or cancelled is a summary, whatever the address says")
for st_ in ("prepare", "run", "wrap"):
    t = page(TECH, soon, f"?stage={st_}"); ok(tab(t) == st_ and not errs(t), f"any stage can be opened by hand: {st_}")
ok(tab(page(TECH, soon, "?stage=<x>")) == "prepare" and tab(page(TECH, soon, "?stage[]=run")) == "prepare", "an unknown stage is ignored")
t = page(TECH, live, "?stage=wrap"); ok("Mark completed" in t and "Mark completed" not in page(TECH, live), "Mark completed is on Wrap up")

# ---- the suggested agenda
q("insert into licenses (client_id, name, vendor, seats, unit_price, expire_date) values (%s, 'Zg253 Secret license', 'Acme', 5, 987.65, %s)", C1, at(days=20)[:10])
t = page(TECH, soon, "?stage=prepare&suggest=1"); a = H.unescape(re.search(r'<textarea name="agenda"[^>]*>(.*?)</textarea>', t, re.S).group(1)).strip()
ok(a.startswith("1. What we've done since we last met") and "Projects to decide on" in a and "- Zg253 Firewall" in a and "Contracts and renewals coming up" in a and "our next meeting" in a, "the agenda is made from what's coming up: " + a.replace("\n", " / ")[:160])
ok("Zg253 Secret license" in t and not re.search(r"\$|4,?321|987|Secret|Not theirs|gap|not met", a), "no prices, contract names, gaps or other clients' projects in it; those stay in the talking points")
ok([int(x) for x in re.findall(r"^(\d+)\.", a, re.M)] == list(range(1, len(re.findall(r"^\d+\.", a, re.M)) + 1)), "numbered in order")
ok(M_(soon)["agenda"] is None and "not saved yet" in t, "nothing is saved until Use")
r = post(TECH, f"/meetings/{soon}", action="agenda", stage="prepare", agenda=a); ok(M_(soon)["agenda"].replace("\r", "") == a and r.url.endswith("?stage=prepare"), "Use saves it, and stays on Prepare")
ok("data-suggest" not in page(TECH, internal, "?stage=prepare&suggest=1") and "data-suggest" not in page(TECH, about, "?stage=prepare&suggest=1"), "an internal meeting has none, with or without a client")
q("update meetings set invites_sent_at=now() where id=%s", soon); r = post(TECH, f"/meetings/{soon}", action="agenda", stage="prepare", agenda=a); ok("already sent has the old one" in flash(r.text), "with the invitation out, it says the attendees have the old one"); q("update meetings set invites_sent_at=null where id=%s", soon)

# ---- decisions
t = page(TECH, live); q("update roadmap_items set recurring_monthly=0 where id=%s", A_); ok("$0 a month" not in page(TECH, live), "a monthly cost of 0 isn't shown"); ok(all(f'data-waiting="{i}"' in t for i in (A_, B_, C_, D_)) and f'data-waiting="{OTHER}"' not in t, "Run lists this client's projects waiting for a decision")
QS = json.loads(php("echo json_encode(array_values(array_column(array_filter(Align\\Roadmap\\Plan::quarters(), fn($q) => !$q['past']), 'start')));").stdout)
r = post(TECH, f"/meetings/{live}/decide", stage="run", item=A_, decision="approve", quarter=QS[1]); p = P(A_)
ok(p["status"] == "approved" and str(p["target_quarter"]) == QS[1] and MD(A_)["decision"] == "approved" and p["decided_by_name"].endswith("(decided in meeting)") and p["decided_by_portal_user_id"] is None and p["status_seen"] == "approved", "approve, for a quarter, as decided in the meeting")
ok("Approved" in flash(r.text) and f'data-decided="{A_}"' in r.text and "?stage=run" in r.url, "it moves to the decisions made")
r = post(ADMIN, f"/meetings/{live}/decide", item=A_, decision="decline"); ok(P(A_)["status"] == "approved" and "any more" in flash(r.text), "a second decision on it changes nothing")
post(TECH, f"/meetings/{live}/decide", item=B_, decision="decline"); ok(P(B_)["status"] == "declined", "decline")
post(TECH, f"/meetings/{live}/decide", item=C_, decision="later"); post(TECH, f"/meetings/{live}/decide", item=C_, decision="later"); p = P(C_)
ok(p["status"] == "proposed" and p["description"].count("Deferred in a meeting on") == 1 and f'data-later="{C_}"' in page(TECH, live), "later keeps it proposed, with one dated line")
post(TECH, f"/meetings/{live}/decide", item=C_, decision="undo"); ok(P(C_)["description"] == "Zg253 text the client reads" and f'data-waiting="{C_}"' in page(TECH, live), "undo takes the line out again")
for bad in ({"item": OTHER, "decision": "approve"}, {"item": "x", "decision": "approve"}, {"item": D_, "decision": "maybe"}, {"decision": "approve"}):
    post(TECH, f"/meetings/{live}/decide", **bad)
ok(P(OTHER)["status"] == "proposed" and P(D_)["status"] == "proposed", "another client's project, or a made-up decision, changes nothing")
post(TECH, f"/meetings/{live}/decide", item=D_, decision="approve", quarter="1999-01-01"); ok(P(D_)["status"] == "approved" and P(D_)["target_quarter"] is None, "a made-up quarter is ignored")
r = post(TECH, f"/meetings/{over}/decide", item=D_, decision="undo"); ok(P(D_)["status"] == "approved" and "moved on" in flash(r.text), "another meeting can't take it back")
post(TECH, f"/meetings/{live}/decide", item=D_, decision="undo"); p = P(D_); ok(p["status"] == "proposed" and p["decided_by_name"] is None and p["decided_at"] is None and MD(D_) is None, "undo puts it back to waiting")
q("update roadmap_items set started_at=now() where id=%s", A_); r = post(TECH, f"/meetings/{live}/decide", item=A_, decision="undo"); ok(P(A_)["status"] == "approved" and "moved on" in flash(r.text), "not once work has started"); q("update roadmap_items set started_at=null where id=%s", A_)
r = post(TECH, f"/meetings/{internal}/decide", item=D_, decision="approve"); r2 = post(TECH, f"/meetings/{about}/decide", item=D_, decision="approve"); ok(P(D_)["status"] == "proposed" and "Decisions</h3>" not in page(TECH, internal) + page(TECH, about), "an internal meeting has no decisions")
ok(q("select count(*) n from audit_log where id > %s and detail like 'Zg253 One: Zg253 Firewall (approved in meeting%%'", LOG)[0]["n"] == 1 and q("select count(*) n from audit_log where id > %s and detail like '%%taken back)'", LOG)[0]["n"] >= 2, "each is in the audit log")

# undo puts the quarter back; what happens afterwards doesn't rewrite the meeting; Later doesn't hang on the words
q("update roadmap_items set target_quarter=%s, ticket_snooze_until='2030-01-01' where id=%s", QS[1], D_); post(TECH, f"/meetings/{live}/decide", item=D_, decision="approve", quarter=QS[3]); ok(str(P(D_)["target_quarter"]) == QS[3] and P(D_)["ticket_snooze_until"] is None, "a new quarter clears an old Not yet")
post(TECH, f"/meetings/{live}/decide", item=D_, decision="undo"); ok(str(P(D_)["target_quarter"]) == QS[1], "undo puts the quarter it had back")
post(TECH, f"/meetings/{live}/decide", item=D_, decision="approve"); q("update roadmap_items set status='declined' where id=%s", D_); t = page(TECH, live); li = re.search(rf'data-decided="{D_}".*?</li>', t, re.S).group(0); ok("Approved:" in li and "now declined" in li and "Undo" not in li, "declined on the roadmap later, the meeting still says approved, and what it is now")
q("update roadmap_items set status='proposed', target_quarter=null where id=%s", D_); q("delete from meeting_decisions where roadmap_item_id=%s", D_)
q("update roadmap_items set description=%s where id=%s", "x" * 9990, C_); post(TECH, f"/meetings/{live}/decide", item=C_, decision="later"); ok(P(C_)["description"] == "x" * 9990 and MD(C_)["decision"] == "later", "a full description isn't cut: Later is recorded without the line")
q("update meetings set starts_at=starts_at - interval 1 day where id=%s", live); t = page(TECH, live, "?stage=wrap"); ok(f'data-later="{C_}"' in t and "1 left for later" in t and "1 project still waiting" in t, "Later stays when the meeting is moved, and counts as dealt with"); q("update meetings set starts_at=starts_at + interval 1 day where id=%s", live)
post(TECH, f"/meetings/{live}/decide", item=C_, decision="undo"); q("update roadmap_items set description='Zg253 text the client reads' where id=%s", C_)

# ---- action items
q("insert into action_items (title, client_id, created_by) values ('Zg253 earlier', %s, %s)", C1, AID)
r = post(TECH, "/todo/items", back=f"/meetings/{live}?stage=run", meeting_id=live, client_id=C2, title="Zg253 Send quote", owner_id=AID, due_date=at(days=7)[:10]); i = q("select * from action_items where title='Zg253 Send quote'")[0]
ok(i["meeting_id"] == live and i["client_id"] == C1 and i["owner_id"] == AID and r.url.endswith(f"/meetings/{live}?stage=run") and f'data-item="{i["id"]}"' in r.text, "one written in the meeting is the meeting's client's, and you stay on the page")
ok("Zg253 Send quote" in ADMIN.get(B + "/todo?who=mine&limit=5000").text, "and it's on its owner's list")
ok(f'href="/meetings/{live}">' in TECH.get(B + f"/todo/items/{i['id']}/form").text, "which says where it's from")
t = page(TECH, soon); ok("From last time" in t and "Zg253 Send quote" in t and "Zg253 earlier" in t, "the client's next meeting starts with those still open")
post(TECH, f"/todo/items/{i['id']}/done", back=f"/meetings/{soon}"); ok("Zg253 Send quote" not in page(TECH, soon) and "Open again: Zg253 Send quote" in H.unescape(page(TECH, live)), "done, it leaves From last time and shows done where it was written")
post(TECH, "/todo/items", back="/", meeting_id=internal, title="Zg253 internal item"); i2 = q("select * from action_items where title='Zg253 internal item'")[0]; ok(i2["meeting_id"] == internal and i2["client_id"] is None, "an internal meeting's has no client")
q("update clients set is_archived=1 where id=%s", C1); post(TECH, "/todo/items", back="/", meeting_id=live, title="Zg253 archived"); ok(q("select client_id from action_items where title='Zg253 archived'")[0]["client_id"] == C1, "it works for a client archived meanwhile"); q("update clients set is_archived=0 where id=%s", C1)

# ---- notes
def save(s, i, notes, version): return s.post(B + f"/meetings/{i}/notes", data={"_csrf": csrf(s, "/"), "notes": notes, "version": version}, headers={"Accept": "application/json"})
ver = lambda i: re.search(r'name="version"[^>]* value="(\w+)"', page(TECH, i)).group(1); v0 = ver(live)
r = save(TECH, live, "Zg253 mine", v0); ok(r.status_code == 200 and r.json()["ok"] and M_(live)["notes"] == "Zg253 mine", "notes save as typed"); v1 = r.json()["version"]
r = save(ADMIN, live, "Zg253 theirs", v0); ok(r.status_code == 409 and r.json()["theirs"] == "Zg253 mine" and M_(live)["notes"] == "Zg253 mine", "never over someone else's: both versions come back")
r = save(TECH, live, "Zg253 mine", v0); ok(r.status_code == 200, "the same words again aren't a conflict")
r = save(TECH, live, "Zg253 mine\r\nmore ünï 🎉", v1); ok(r.json()["ok"] and M_(live)["notes"] == "Zg253 mine\nmore ünï 🎉", "the next save goes over the first")
n = q("select count(*) n from audit_log where id > %s and action='meeting.notes' and detail='Zg253 live'", LOG)[0]["n"]; ok(n == 1, f"typing is one line in the audit log, not one per save: {n}")
r = save(TECH, live, "🎉" * 50000, ver(live)); ok(r.status_code == 422 and "too long" in r.json()["error"] and M_(live)["notes"] == "Zg253 mine\nmore ünï 🎉", "too long is refused whole, not cut")
r = post(ADMIN, f"/meetings/{live}", action="notes", stage="run", version=v0, notes="Zg253 without JS"); ok("Zg253 without JS" in r.text and "Someone else saved" in flash(r.text) and "🎉" in M_(live)["notes"] and "Zg253 without JS" in page(ADMIN, live), "without JavaScript, what you typed is kept on the page too")
q("update meetings set notes='Zg253 mine' where id=%s", live); ok(save(TECH, 99999999, "x", v0).status_code == 404, "a deleted meeting: 404")

# ---- wrap up, next one, completed
t = page(TECH, over); ok("Book the next one" not in t and re.search(r'Next: <a href="/meetings/\d+">', t), "with one booked, it says which")
q("update meetings set status='cancelled' where id in (%s,%s,%s)", soon, early, inside); t = page(TECH, live, "?stage=wrap"); d = re.search(r'id="next-date"[^>]*value="([^"]*)"', t)
dd = datetime.date.fromisoformat(d.group(1)); ok(80 <= (dd - NOW.date()).days <= 96 and dd.weekday() < 5, f"the next one is suggested a quarter on, on a weekday: {dd}")
ok("2 projects still waiting" in t and "2 decisions made" in t, "it says what's left")
mails = q("select count(*) n from mail_queue")[0]["n"]
r = post(TECH, "/meetings", **{"return": f"/meetings/{live}?stage=wrap", "client_id": C1, "type": "qbr", "title": "Zg253 next", "date": str(dd), "time": "10:00", "duration": 60, "attendees": "pat@zg253.example", "owner_id": TID})
nx = q("select * from meetings where title='Zg253 next'")[0]; ok(nx["invites_sent_at"] is None and q("select count(*) n from mail_queue")[0]["n"] == mails and "Book the next one" not in r.text and "Zg253 next" in r.text, "booked, nobody emailed, and it's ticked off")
r = post(TECH, f"/meetings/{live}", action="complete"); t = r.text; ok(M_(live)["status"] == "completed" and "data-stage" not in t and f'data-decided="{A_}"' in t and "Zg253 mine" in t and "Zg253 Send quote" in t and "Mark completed" not in t, "completed, the page is a summary: decisions, action items, notes")
ok(q("select count(*) n from qbr_snapshots where meeting_id=%s", live)[0]["n"] == 1, "the figures for Since last QBR are saved")
r = post(TECH, f"/meetings/{live}/decide", item=D_, decision="approve"); ok(P(D_)["status"] == "proposed" and "Reopen it" in flash(r.text), "its decisions are closed until it's reopened")
q("update meetings set client_id=%s where id=%s", C2, live); ok("Zg253 Firewall" not in page(TECH, live), "moved to another client, it doesn't show the first one's projects"); q("update meetings set client_id=%s where id=%s", C1, live)

# ---- AI's action items: cleaned, ticked, applied to To do
php_ = lambda c: php("$_SESSION['user_id']=%d; " % TID + c)
res = {"action_items": [{"title": "Zg253 AI call vendor", "due": at(days=3)[:10], "quote": "call them"}, {"title": "zg253 ai CALL vendor"}, {"title": "Zg253 AI no date", "due": "2026-02-31"}, {"title": ""}, "x", {"title": ["a"]}]}
o = json.loads(php("echo json_encode(Align\\Ai\\Meetings\\Actions::clean(json_decode('%s', true), [], []));" % json.dumps(res)).stdout)["action_items"]
ok([x["title"] for x in o] == ["Zg253 AI call vendor", "Zg253 AI no date"] and o[1]["due"] is None, f"what AI lists is checked, once each: {o}")
q("insert into ai_meeting_actions (meeting_id, client_id, result, created_by, created_name) values (%s,%s,%s,%s,'Terry')", live, C1, json.dumps({"new_items": [], "decisions": [{"item": D_, "decision": "approved", "comment": None, "quote": "yes"}], "action_items": o, "follow_up": None}), TID); ai = q("select max(id) i from ai_meeting_actions")[0]["i"]
t = TECH.get(B + f"/meetings/{live}/ai-actions/{ai}").text; ok("Action items</h3>" in t and "Zg253 AI call vendor" in t and not errs(t), "they're offered with a tick box")
TECH.post(B + f"/meetings/{live}/ai-actions/{ai}", data={"_csrf": csrf(TECH, "/"), "action": "apply", "rows[]": ["a0", f"d{D_}"]}); i = q("select * from action_items where title like 'Zg253 AI%%'")
ok(len(i) == 1 and i[0]["meeting_id"] == live and i[0]["client_id"] == C1 and i[0]["owner_id"] is None and P(D_)["status"] == "approved" and MD(D_)["decision"] == "approved", "only what's ticked is added; AI's decisions are the meeting's too")

# ---- roles, CSRF, the portal, the migration
q("update meetings set status='scheduled' where id=%s", live)
for st_ in ("prepare", "run", "wrap"):
    t = page(VIEWER, live, f"?stage={st_}"); body = t[t.index("meeting-facts"):]; ok(not errs(t) and not re.search(r'<form[^>]*action="/(meetings|todo)', body) and "Zg253" in body, f"a viewer reads {st_} and has no buttons")
before = (P(C_)["status"], M_(live)["notes"]); r = [post(VIEWER, f"/meetings/{live}/decide", item=C_, decision="approve"), save(VIEWER, live, "x", ver(live))]
ok([x.status_code for x in r] == [403, 403] and before == (P(C_)["status"], M_(live)["notes"]), "and can't change anything")
r = [TECH.post(B + f"/meetings/{live}/decide", data={"item": C_, "decision": "approve"}), TECH.post(B + f"/meetings/{live}/notes", data={"notes": "x"})]; ok([x.status_code for x in r] == [419, 419], "CSRF")
src = "".join(open(p).read() for p in __import__("glob").glob(ROOT + "/src/Portal/*.php") + __import__("glob").glob(ROOT + "/views/portal/*.php")); ok("ActionItems" not in src and "Meetings\\Notes" not in src and "Decisions::" not in src, "nothing of it in the client portal")
x = meeting("xss <b>", at(minutes=-5), at(minutes=55), agenda="<script>1</script>", notes="</textarea><script>2</script>"); px = project("<img src=x onerror=alert(1)>"); t = "".join(page(TECH, x, f"?stage={s}&suggest=1") for s in ("prepare", "run", "wrap")); ok("<script>1" not in t and "<script>2" not in t and "<img src=x" not in t, "everything typed is escaped"); q("delete from roadmap_items where id=%s", px)
r = php("(require '" + ROOT + "/db/migrations/112_meeting_decisions.php')(); echo 'ok';"); ok(r.stdout == "ok", "the migration can run again: " + r.stderr[:200])

# ---- in a browser
q("update meetings set notes=null where id=%s", live); post(TECH, f"/meetings/{live}/decide", item=D_, decision="undo")
with sync_playwright() as pw:
    br = pw.chromium.launch()
    def ctx(s, w=1400, h=950):
        c = br.new_context(viewport={"width": w, "height": h}); c.add_cookies([{"name": k.name, "value": k.value, "url": B} for k in s.cookies]); p = c.new_page(); p.js = []; p.on("pageerror", lambda e: p.js.append(str(e))); return p
    def until(f, secs=8):
        end = time.time() + secs
        while time.time() < end:
            if f(): return True
            pg.wait_for_timeout(150)
        return False
    pg, p2 = ctx(TECH), ctx(ADMIN); url = B + f"/meetings/{live}?stage=run"; pg.goto(url); p2.goto(url); N = "[data-notes] textarea[name=notes]"
    pg.click(N); pg.keyboard.type("Zg253 typed here"); ok(until(lambda: M_(live)["notes"] == "Zg253 typed here") and until(lambda: pg.inner_text("[data-notes-state]") == "Saved"), "typing saves by itself, and says so")
    pg.keyboard.type(" and more"); pg.click(f"[data-waiting='{D_}'] button[value=approve]"); pg.wait_for_selector(f"[data-decided='{D_}']"); ok(M_(live)["notes"] == "Zg253 typed here and more" and pg.input_value(N) == "Zg253 typed here and more", "pressing Approve mid-sentence loses nothing")
    p2.click(N); p2.keyboard.type("Zg253 the other person"); p2.wait_for_selector("[data-notes-conflict]:not(.d-none)"); ok(M_(live)["notes"] == "Zg253 typed here and more" and p2.input_value("[data-notes-theirs]") == "Zg253 typed here and more" and p2.input_value(N) == "Zg253 the other person", "two people typing: neither is lost")
    p2.keyboard.type("!"); p2.wait_for_timeout(1500); ok("other" not in M_(live)["notes"], "and nothing saves until it's put together")
    p2.click("[data-notes-both]"); p2.click("[data-notes-merged]"); ok(until(lambda: M_(live)["notes"] == "Zg253 the other person!\n\nZg253 typed here and more"), "together, both are saved")
    pg.goto(url); pg.route("**/notes", lambda r: r.abort()); pg.click(N); pg.keyboard.press("Control+End"); pg.keyboard.type(" offline"); pg.wait_for_timeout(1500); ok("Not saved" in pg.inner_text("[data-notes-state]"), "offline, it says it isn't saved")
    asked = []; ASK = lambda d: (asked.append(d.type), d.dismiss()); pg.on("dialog", ASK); pg.evaluate("setTimeout(() => location.assign('/todo'), 50)"); pg.wait_for_timeout(800); ok(asked == ["beforeunload"] and "/meetings/" in pg.url, "and leaving asks first"); pg.unroute("**/notes"); pg.click(N); pg.keyboard.type("!"); ok(until(lambda: (M_(live)["notes"] or "").endswith(" offline!")), "back online, it saves")
    pg.remove_listener("dialog", ASK); pg.on("dialog", lambda d: d.accept())
    # the page is left while a save is refused: the words come back
    pg.click(N); pg.keyboard.press("Control+End"); pg.keyboard.type(" mine"); q("update meetings set notes='Zg253 changed meanwhile' where id=%s", live); pg.click("[data-stage=wrap]"); pg.wait_for_url("**stage=wrap"); pg.wait_for_selector("[data-notes-conflict]:not(.d-none)"); ok(pg.input_value(N).endswith(" offline! mine") and pg.input_value("[data-notes-theirs]") == "Zg253 changed meanwhile" and M_(live)["notes"] == "Zg253 changed meanwhile", "left mid-sentence as someone else saved: both come back on the next page")
    pg.click("[data-notes-merged]"); ok(until(lambda: M_(live)["notes"].endswith(" offline! mine")), "and save when you say so"); pg.goto(url); ok(pg.locator("[data-notes-conflict]").is_hidden(), "then nothing is left over")
    n = M_(live)["notes"]; pg.click(N); pg.keyboard.press("Control+End"); pg.evaluate("document.querySelector('[data-notes] [name=_csrf]').value = 'old'"); pg.keyboard.type(" back in"); ok(until(lambda: "signed out" in pg.inner_text("[data-notes-state]")) and M_(live)["notes"] == n, "with an old sign-in it says so, and stops")
    pg.reload(); ok(until(lambda: M_(live)["notes"].endswith(" back in")), "a reload brings the words back and saves them")
    pg.fill("input[name=title][aria-label='New action item']", "Zg253 by keyboard"); pg.keyboard.press("Enter"); pg.wait_for_selector("[data-item] >> text=Zg253 by keyboard"); ok(q("select owner_id o from action_items where title='Zg253 by keyboard'")[0]["o"] == TID, "Enter adds an action item, yours by default")
    pg.click("[data-item] a >> text=Zg253 by keyboard"); pg.wait_for_selector(".modal.show input[name=title]"); ok(pg.input_value(".modal.show input[name=title]") == "Zg253 by keyboard", "and its title opens it here")
    ok(not pg.js and not p2.js, f"no script errors: {pg.js + p2.js}")
    ph = ctx(TECH, 390, 844)
    for st_ in ("prepare", "run", "wrap"):
        ph.goto(B + f"/meetings/{live}?stage={st_}"); w = ph.evaluate("document.documentElement.scrollWidth - innerWidth"); ok(w <= 0, f"{st_} fits a phone: {w}")
    br.close()
t = TECH.get(B + "/help").text; ok("Guided meetings" in t and not errs(t), "Help")
ok("(2.53.0)" in open(ROOT + "/README.md").read() and tuple(map(int, open(ROOT + "/VERSION").read().strip().split("."))) >= (2, 53, 0), "README, and VERSION at 2.53.0 or later")
done()
