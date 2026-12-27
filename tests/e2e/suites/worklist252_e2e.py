"""2.52.0 One work list. Everything Needs attention and To do showed, once each, with stable keys; owners (given, the
client's vCIO when nobody is, nobody's; an owner whose account is off doesn't count); views remembered per person; the menu
number and the dashboard's five; snooze (days, a date, its limits), coming back early when worse and not when better,
forgotten a day after the item is gone but kept when it only blinks; action items (add, edit, done, open again, delete,
their checks, a client's going with it); roles, CSRF and made-up keys; the weekday email, off until turned on; the
audit log; nothing of it in the client portal; the page in a browser and on a phone; the migration run twice."""
import atexit, datetime, json
from lib import *
from playwright.sync_api import sync_playwright

ADMIN = login("admin@example.com", "LongPassword123!"); TECH = login("tech@example.com", TECH_PASSWORD); VIEWER = login("viewer@example.com", "ViewerPassword123!")
uid = lambda e: q("select id from users where email=%s", e)[0]["id"]
AID, TID, VID = uid("admin@example.com"), uid("tech@example.com"), uid("viewer@example.com")
D = lambda n: (datetime.date.fromisoformat(php("echo date('Y-m-d');").stdout.strip()) + datetime.timedelta(days=n)).isoformat()
def cleanup():
    q("delete from clients where name like 'Zw252%%'"); q("delete from action_items where title like 'Zw252%%'"); q("delete from api_keys where prefix='zw252key'"); q("delete from work_states")
    q("update users set work_view=null, is_active=1 where id in (%s,%s)", AID, TID); q("delete from user_notification_prefs where notif_key='work_today'")
atexit.register(cleanup); q("delete from work_states")
def client(name, vcio=None):
    q("insert into clients (name, source, vcio_user_id) values (%s, 'manual', %s)", name, vcio); return q("select id from clients where name=%s", name)[0]["id"]
C1 = client("Zw252 One", TID); C2 = client("Zw252 Two"); C3 = client("Zw252 <b>Three</b>")
def eol(cid, n):  # n devices past end of life at a client: one item, "n devices past end of life"
    q("delete from devices where client_id=%s", cid)
    for i in range(n): q("insert into devices (client_id, source, display_name, device_type, serial) values (%s,'manual',%s,'WINDOWS_WORKSTATION',%s)", cid, f"ZW-{cid}-{i}", f"ZW{cid}{i}"); q("insert into device_overrides (device_id, purchase_date) values (last_insert_id(), '2012-01-01')")
eol(C1, 2); eol(C2, 1)
def page(s, qs="who=all"): return s.get(B + "/todo?limit=5000&" + qs).text
def row(t, key): m = re.search(rf'<li [^>]*data-todo="{re.escape(key)}".*?</li>', t, re.S); return H.unescape(m.group(0)) if m else None
def post(s, path, **d): return s.post(B + path, data={"_csrf": csrf(s, "/todo"), "back": "/todo?who=all&limit=5000", **d})
def state(k): r = q("select * from work_states where item_key=%s", k); return r[0] if r else None
def item(t): return q("select * from action_items where title=%s", t)[0]
K1, K2 = f"eol-{C1}", f"eol-{C2}"

# ---- one list
q("insert into api_keys (name, prefix, token_hash, scopes, created_by, expires_at) values ('Zw252 key','zw252key',%s,'[]',%s, now() + interval 2 day)", "0" * 64, AID)
t = page(ADMIN)
keys = re.findall(r'data-todo="([^"]+)"', t)
ok(len(keys) == len(set(keys)) and len(keys) > 20 and not errs(t), f"every item once: {len(keys)}")
cats = set(re.findall(r'data-cat="([^"]+)"', t)); ok({"hardware", "integrations", "backup", "service"} <= cats, f"both lists are in it: {sorted(cats)}")
ok("2 devices past end of life" in row(t, K1) and "Zw252 One" in row(t, K1), "an item says what and where")
heads = re.findall(r'data-todo-head="(\w+)"', t); ok(heads == [h for h in ("urgent", "overdue", "soon", "projects", "rest") if h in heads] and heads[0] == "urgent", f"sections, most pressing first: {heads}")
again = re.findall(r'data-todo="([^"]+)"', page(ADMIN)); ok(again == keys, "the same keys in the same order the next time")
tk = set(re.findall(r'data-todo="([^"]+)"', page(TECH))); extra = set(keys) - tk
ok(all(k.startswith(("int-", "apikey-", "m365-app")) for k in extra) and any(k.startswith("apikey-") for k in extra) and tk <= set(keys), f"a tech's list leaves out only what's an admin's: {sorted(extra)}")

# ---- owners
ok("Terry Tech (vCIO)" in row(t, K1) and ">Unassigned<" in row(t, K2), "with nobody, it's the client's vCIO's, or unassigned")
mine = page(TECH, "who=mine"); ok(row(mine, K1) and not row(mine, K2), "Mine has my clients' work in it, unasked")
none = page(TECH, "who=none"); ok(row(none, K2) and not row(none, K1), "Unassigned is what nobody has")
r = post(TECH, "/todo/assign", key=K2, owner=AID); ok("Assigned to" in flash(r.text) and state(K2)["owner_id"] == AID and state(K2)["owner_by"] == TID and row(page(ADMIN, "who=mine"), K2), "given to someone, it's on their list")
r = post(TECH, "/todo/assign", key=K1, owner=AID); ok(not row(page(TECH, "who=mine"), K1), "and off the vCIO's")
r = post(TECH, "/todo/assign", key=K1, owner=""); ok(state(K1)["owner_id"] is None and row(page(TECH, "who=mine"), K1), "with nobody again, it's the vCIO's again")
q("update users set is_active=0 where id=%s", AID); ok(">Unassigned<" in row(page(TECH), K2), "an owner whose account is off counts as nobody"); q("update users set is_active=1 where id=%s", AID); ADMIN = login("admin@example.com", "LongPassword123!")
r = post(TECH, "/todo/assign", key=K2, owner=VID); ok("can't have it" in H.unescape(flash(r.text)) and state(K2)["owner_id"] == AID, "a viewer can't be given work")
r = post(TECH, "/todo/assign", key="eol-999999", owner=TID); ok(state("eol-999999") is None and "isn't on the list" in H.unescape(flash(r.text)), "a made-up key stores nothing")
ak = next(k for k in extra)
post(TECH, "/todo/assign", key=ak, owner=TID); ok(state(ak) is None, f"nor one only admins see ({ak})")
ok(q("select count(*) n from audit_log where action='work.assign' and detail like 'Zw252 Two: %%'")[0]["n"] >= 1, "in the audit log")

# ---- views are remembered; the menu's number and the dashboard
ADMIN.get(B + "/todo?who=all"); TECH.get(B + "/todo?who=mine"); t = TECH.get(B + "/todo").text; ok(re.search(r'btn-primary"[^>]*aria-current="true">Mine', t), "To do opens on the view last used")
ok(q("select work_view v from users where id=%s", AID)[0]["v"] in (None, "all"), "each person's own")
n = page(TECH, "who=mine").count('data-todo="'); b = re.search(r'href="/todo"[^>]*>.*?badge[^"]*">(\d+)<', TECH.get(B + "/clients").text, re.S)
ok(b and int(b.group(1)) == n, f"the menu's number is my own work: {n}")
d = TECH.get(B + "/").text.split('id="dash-work"')[1][:9000]; ok(">Mine<" in d and 1 <= d.count("data-work=") <= 5, "the dashboard shows the first five of that view")
post(TECH, "/todo/assign", key=K2, owner=TID); b2 = re.search(r'href="/todo"[^>]*>.*?badge[^"]*">(\d+)<', TECH.get(B + "/clients").text, re.S); ok(int(b2.group(1)) == n + 1, "the number follows at once when I take something on")
dv = VIEWER.get(B + "/").text; ok('id="dash-work"' not in dv and 'data-att-cat=' in dv and "Zw252 One" in dv, "a viewer's dashboard is as it was")
c = page(ADMIN, f"who=all&client={C1}"); ok(set(re.findall(r'data-todo="([^"]+)"', c)) >= {K1} and K2 not in c and "Zw252 Two" not in "".join(re.findall(r"<li.*?</li>", c, re.S)), "one client's")
ok(K1 in page(ADMIN, "who=all&show=hardware") and K1 not in page(ADMIN, "who=all&show=backup") and not errs(page(ADMIN, "who=zz&show=zz&state=zz&client=zz")), "one kind; nonsense in the address is ignored")

# ---- found in review
ak = next(k for k in extra)
r = post(ADMIN, "/todo/assign", key=ak, owner=TID); ok(state(ak) is None and "can't have it" in H.unescape(flash(r.text)), "an admin's item can't be given to a tech, who wouldn't see it")
post(ADMIN, "/todo/assign", key=ak, owner=AID); ok(state(ak)["owner_id"] == AID and 'data-options="work-owners-admin"' in row(page(ADMIN), ak) and f'<option value="{TID}">' not in page(ADMIN).split('id="work-owners-admin"')[1].split("</template>")[0], "to an admin it can, and only admins are offered")
q("update users set role='tech' where id=%s", AID); ow = php(f"foreach (Align\\Workflow\\WorkList::forUser(['id' => 0, 'role' => 'admin']) as $i) if ($i['key'] === '{ak}') echo json_encode($i['owner_id']);").stdout; q("update users set role='admin' where id=%s", AID); ok(ow == "null", f"an owner who's no longer an admin doesn't keep it: {ow}"); ADMIN = login("admin@example.com", "LongPassword123!")
for v in ("A", "B"): q("insert into budget_lines (client_id, name, vendor, category, amount, frequency, contract_end) values (%s,'Zw252 Internet',%s,'other',10,'monthly',%s)", C2, "V" + v, D(10))
ok(len(re.findall(r'data-todo="renewal-line\d+-contract_end-', page(ADMIN, f"who=all&client={C2}"))) == 2, "two lines with one name, ending the same day, are two items")
q("delete from budget_lines where client_id=%s", C2)
lab = php("echo implode(',', array_map(fn($g) => $g, array_keys(Align\\Workflow\\WorkList::GROUPS)));").stdout; g = [i["group"] for i in json.loads(php("echo json_encode(array_map(fn($i) => ['group' => $i['group']], Align\\Workflow\\WorkList::forUser(['id' => 0, 'role' => 'admin'])));").stdout)]
ok(g == sorted(g, key=lab.split(",").index), "the list is in the order of the page's sections, so a first page leaves none out from the middle")
run = q("select id, status from sync_runs order by id desc limit 1")[0]; q("update sync_runs set status='failed' where id=%s", run["id"]); post(ADMIN, "/todo/assign", key="sync", owner=AID); q("insert into sync_runs (started_at, status, triggered_by) values (now(), 'running', 'zw252')")
ok("sync" in page(ADMIN) and state("sync")["gone_at"] is None and row(page(ADMIN), "sync"), "a sync under way doesn't take away how the last one went"); q("delete from sync_runs where triggered_by='zw252'"); q("update sync_runs set status=%s where id=%s", run["status"], run["id"])

# ---- snooze
r = post(TECH, "/todo/snooze", key=K1, **{"for": "day"}); s1 = state(K1)
ok(str(s1["snooze_until"]) == D(1) and s1["snooze_count"] == 2 and s1["snoozed_by"] == TID and not row(page(TECH), K1), "snoozed until tomorrow, it's off the list")
sn = row(page(TECH, "who=all&state=snoozed"), K1); ok(sn and "Snoozed until" in sn and "Terry Tech" in sn and "/todo/wake" in sn, "Snoozed says until when and who")
eol(C1, 1); ok(not row(page(TECH), K1) and state(K1)["snooze_until"], "better: it stays snoozed")
eol(C1, 3); ok("3 devices" in (row(page(TECH), K1) or "") and state(K1)["snooze_until"] is None, "worse than when snoozed: back early, and the snooze is over")
post(TECH, "/todo/snooze", key=K1, **{"for": "week"}); w = datetime.date.fromisoformat(str(state(K1)["snooze_until"])); ok(w.weekday() == 0 and w.isoformat() > D(0), f"next week is its Monday: {w}")
r = post(TECH, "/todo/wake", key=K1); ok(row(page(TECH), K1) and "back on the list" in flash(r.text), "back on the list by hand")
for bad in (D(0), D(-1), D(400), "2026-02-31", "soon", ""):
    r = post(TECH, "/todo/snooze", key=K1, until=bad, **{"for": "date"}); 
    if "Pick a day" not in flash(r.text) or state(K1)["snooze_until"]: ok(False, f"snooze until {bad!r} was taken"); break
else: ok(True, "a snooze needs a real day, from tomorrow to a year away")
post(TECH, "/todo/snooze", key=K1, until=D(9), **{"for": "date"}); q("update work_states set snooze_until=%s where item_key=%s", D(0), K1); ok(row(page(TECH), K1) and state(K1)["snooze_until"] is None, "on its day it's back")
pv = php("$w = fn($t, $n, $st, $sc) => (int) Align\\Workflow\\WorkList::worse(['tone' => $t, 'n' => $n], ['snooze_tone' => $st, 'snooze_count' => $sc]); echo $w('bad',1,'warn',5), $w('warn',9,'bad',1), $w('bad',2,'bad',1), $w('bad',1,'bad',1), $w('info',3,'info',2), $w('bad',9,null,null);").stdout
ok(pv == "101010", f"worse: more urgent, or as urgent and more of it: {pv}")

q("update work_states set snooze_until=%s, snooze_tone='warn', snooze_count=99 where item_key=%s", D(0), K1) if state(K1) else post(TECH, "/todo/snooze", key=K1, **{"for": "day"})
php(f"(new ReflectionMethod('Align\\Workflow\\WorkList', 'clearSnooze'))->invoke(null, ['key' => '{K1}'], '2020-01-01');"); ok(state(K1)["snooze_until"] is not None, "a page opened before a new snooze doesn't take it off"); q("delete from work_states where item_key=%s", K1)

# ---- gone and back
post(TECH, "/todo/assign", key=K1, owner=AID); post(TECH, "/todo/snooze", key=K1, until=D(20), **{"for": "date"})
eol(C1, 0); page(TECH); ok(state(K1)["gone_at"] is not None, "fixed: noted as gone")
eol(C1, 3); page(TECH); ok(state(K1)["gone_at"] is None and state(K1)["owner_id"] == AID and state(K1)["snooze_until"], "back within the day: its owner and snooze are kept")
eol(C1, 0); page(TECH); q("update work_states set gone_at = now() - interval 25 hour where item_key=%s", K1); eol(C1, 3); t = page(TECH); ok(row(t, K1) and state(K1) is None and "(vCIO)" in row(t, K1), "back after more than a day: it starts fresh")

# ---- projects keep Not yet
q("insert into roadmap_items (client_id, title, category, status, target_quarter) values (%s,'Zw252 project','security','approved',%s)", C2, php("echo Align\\Roadmap\\Plan::quarters()[Align\\Roadmap\\Plan::currentIndex()]['start'];").stdout.strip()); PK = f"project-{q('select max(id) i from roadmap_items')[0]['i']}"
t = row(page(TECH), PK); ok("Not yet" in t and "Ready to start" in t and "/todo/snooze" not in t, "a project has Not yet and Ready to start, not Snooze")
r = post(TECH, "/todo/snooze", key=PK, **{"for": "day"}); ok("Use Not yet" in flash(r.text) and state(PK) is None, "and can't be snoozed around it"); post(TECH, "/todo/assign", key=PK, owner=TID); ok(row(page(TECH, "who=mine"), PK), "but it can be someone's")
q("update roadmap_items set ticket_snooze_until=%s where id=%s", D(40), PK[8:]); page(TECH); q("update work_states set gone_at = null, updated_at=now() where item_key=%s", PK); page(TECH); ok(state(PK)["gone_at"] is None and state(PK)["owner_id"] == TID, "and keeps its owner through Not yet")
q("update roadmap_items set ticket_snooze_until=null where id=%s", PK[8:]); post(TECH, "/todo/assign", key=PK, owner="")

# ---- action items
r = post(TECH, "/todo/items", title="  Zw252   call\n them ", client_id=C2, owner_id=AID, due_date=D(-2), notes="First\nSecond <i>x</i>"); a = item("Zw252 call them")
ok(a["client_id"] == C2 and a["owner_id"] == AID and a["owner_by"] == TID and a["created_by"] == TID and "Added" in flash(r.text), "added, with its client, owner, due date and notes")
AK = f"action-{a['id']}"; t = page(ADMIN); ok("Was due" in row(t, AK) and t.index('data-todo-head="overdue"') < t.index(f'data-todo="{AK}"') and "<i>x</i>" in row(t, AK) and "Second <i>" not in t, "late, it's under Overdue; notes are text")
for d, why in (({"title": " "}, "Say what"), ({"title": "x" * 256}, "255"), ({"title": "Zw252 z", "client_id": 999999}, "client"), ({"title": "Zw252 z", "owner_id": VID}, "owner"), ({"title": "Zw252 z", "due_date": "2026-02-30"}, "real date"), ({"title": "Zw252 z", "notes": "n" * 5001}, "5,000")):
    r = post(TECH, "/todo/items", **d)
    if why not in H.unescape(flash(r.text)) or q("select 1 from action_items where title='Zw252 z'"): ok(False, f"taken: {why}"); break
else: ok(True, "an empty or long title, a made-up client, a viewer as owner, no real date and long notes are refused")
f = TECH.get(B + f"/todo/items/{a['id']}/form?back=/todo").text; ok("Zw252 call them" in f and "&lt;i&gt;x" in f and 'data-unsaved' in f and TECH.get(B + "/todo/items/999999/form").status_code == 404, "its window")
at = item("Zw252 call them")["owner_at"]
post(TECH, f"/todo/items/{a['id']}", title="Zw252 call them", client_id=C2, owner_id=AID, due_date=D(5), notes=""); a2 = item("Zw252 call them"); ok(str(a2["due_date"]) == D(5) and a2["notes"] is None and a2["owner_at"] == at, "edited; the same owner isn't newly given it")
post(TECH, "/todo/snooze", key=AK, until=D(3), **{"for": "date"}); ok(not row(page(ADMIN), AK) and row(page(ADMIN, "who=all&state=snoozed"), AK), "snoozed like the rest")
r = post(TECH, f"/todo/items/{a['id']}/done"); a3 = item("Zw252 call them"); ok(a3["done_at"] and a3["done_by"] == TID and a3["snooze_until"] is None and not row(page(ADMIN, "who=all&state=snoozed"), AK), "done, it leaves the list")
first = a3["done_at"]; post(ADMIN, f"/todo/items/{a['id']}/done"); ok(item("Zw252 call them")["done_by"] == TID and item("Zw252 call them")["done_at"] == first, "done twice is done once")
dn = page(ADMIN, "who=all&state=done"); ok(f'data-done="{a["id"]}"' in dn and "by Terry Tech" in dn, "Done lists it, and by whom")
q("update action_items set done_at = now() - interval 91 day where id=%s", a["id"]); ok(f'data-done="{a["id"]}"' not in page(ADMIN, "who=all&state=done"), "for 90 days")
post(ADMIN, f"/todo/items/{a['id']}/reopen"); ok(row(page(ADMIN), AK), "opened again")
r = post(ADMIN, f"/todo/items/{a['id']}/delete"); ok(not q("select 1 from action_items where id=%s", a["id"]) and "Deleted" in flash(r.text) and "deleted" in flash(post(TECH, f"/todo/items/{a['id']}/done").text), "deleted; acting on it after says so")
acts = {r["action"] for r in q("select distinct action from audit_log where action like 'action.%%' or action like 'work.%%'")}; ok({"action.add", "action.edit", "action.done", "action.reopen", "action.delete", "work.assign", "work.snooze", "work.unsnooze"} <= acts, f"all of it is audited: {sorted(acts)}")
post(TECH, "/todo/items", title="Zw252 goes too", client_id=C3); t = page(TECH); ok("Zw252 &lt;b&gt;Three" in t and "Zw252 <b>Three" not in t, "a client's name is text")
q("delete from clients where id=%s", C3); ok(not q("select 1 from action_items where title='Zw252 goes too'"), "a client's action items go with it")
post(TECH, "/todo/items", title="Zw252 no client", owner_id="", due_date=D(0)); t = row(page(TECH, "who=none"), f"action-{item('Zw252 no client')['id']}"); ok(t and "Due today" in t, "one without a client or owner is nobody's")

# ---- who may
for path, d in (("/todo/assign", {"key": K1, "owner": VID}), ("/todo/snooze", {"key": K1, "for": "day"}), ("/todo/wake", {"key": K1}), ("/todo/items", {"title": "Zw252 v"}), (f"/todo/items/{item('Zw252 no client')['id']}/done", {}), (f"/todo/items/{item('Zw252 no client')['id']}/delete", {})):
    r = VIEWER.post(B + path, data={"_csrf": csrf(VIEWER, "/account"), **d}, allow_redirects=False)
    if r.status_code != 403: ok(False, f"viewer {path}: {r.status_code}"); break
else: ok(VIEWER.get(B + "/todo").status_code == 403 and VIEWER.get(B + f"/todo/items/{item('Zw252 no client')['id']}/form").status_code == 403, "viewers can't open or change any of it")
ok(TECH.post(B + "/todo/items", data={"title": "Zw252 csrf"}).status_code in (403, 419) and not q("select 1 from action_items where title='Zw252 csrf'"), "nor can a form without its token")
r = post(TECH, "/todo/wake", key=K1, back="https://evil.example/"); ok(r.url.startswith(B), "back stays on this site")

# ---- the email
q("update action_items set owner_id=%s, owner_by=%s, owner_at=now() where title='Zw252 no client'", TID, AID)
ok(php("echo count(array_filter(Align\\Mail\\Notifications::subscribers('work_today'), fn($s) => true));").stdout == "0", "nobody gets Your work today until they turn it on")
q("insert into user_notification_prefs (user_id, notif_key, enabled) values (%s,'work_today',1)", TID)
m = json.loads(php(f"$m = Align\\Mail\\Notify::workDigest(Align\\DB::one('SELECT * FROM users WHERE id = {TID}')); echo json_encode($m ? [$m[0], implode('', array_map('strval', $m[2]))] : null);").stdout or "null")
ok(m and "Zw252 no client" in m[1] and "1 due" in m[0] and "who=mine" in m[1], f"it has what's due today, and links to Mine: {m and m[0]}")
ok("Zw252 Two" not in m[1] or "past end of life" not in m[1], "not everything that's yours: only what's pressing or new")
sent = q("select k, v from notify_state where k like 'sent:%%'"); sch = php("$k = 'sent:work_today'; Align\\Mail\\Notifications::setState($k, null); $sat = Align\\Mail\\Notify::scheduled('2027-01-02 12:00:00'); $a = Align\\Mail\\Notifications::state($k); $mon = Align\\Mail\\Notify::scheduled('2027-01-04 12:00:00'); echo json_encode([$a, Align\\Mail\\Notifications::state($k), $mon]);").stdout
sch = json.loads(sch); ok(sch[0] is None and sch[1] == "2027-01-04" and any(x.startswith("work_today: ") for x in sch[2]), f"weekdays only: {sch}")
q("delete from notify_state where k like 'sent:%%'"); [q("insert into notify_state (k, v) values (%s, %s)", x["k"], x["v"]) for x in sent]
t = ADMIN.get(B + "/settings/notifications").text; ok("Your work today" in t and 'name="extra[work_today]"' not in t and "Weekday mornings" in t, "Settings lists it, without a shared inbox")
ok("Your work today" in TECH.get(B + "/account").text and ADMIN.get(B + "/settings/notifications/preview/work_today").status_code == 200, "each person's choice is under Account; admins can preview theirs")

q("update roadmap_items set target_quarter=date_sub(target_quarter, interval 3 month) where id=%s", PK[8:]); post(TECH, "/todo/assign", key=PK, owner=TID)
m = json.loads(php(f"$m = Align\\Mail\\Notify::workDigest(Align\\DB::one('SELECT * FROM users WHERE id = {TID}')); echo json_encode([$m[0], implode('', array_map('strval', $m[2]))]);").stdout); ok("1 overdue" in m[0] and "Zw252 project" in m[1], f"a project past its quarter is overdue in the email: {m[0]}")
ok("Your work today" not in VIEWER.get(B + "/account").text, "viewers, who have no work of their own, aren't offered it")
q("update clients set is_archived=1 where id=%s", C2); post(TECH, "/todo/items", title="Zw252 no", client_id=C2); ok(not q("select 1 from action_items where title='Zw252 no'"), "no new one for an archived client"); q("update clients set is_archived=0 where id=%s", C2); post(TECH, "/todo/items", title="Zw252 kept", client_id=C2); q("update clients set is_archived=1 where id=%s", C2); ok("Zw252 Two (archived)" in page(TECH), "one it had stays, and says so"); q("update clients set is_archived=0 where id=%s", C2)
n0 = q("select count(*) n from audit_log where action='action.delete'")[0]["n"]; k = item("Zw252 kept")["id"]; php(f"Align\\Workflow\\ActionItems::delete({k}); Align\\Workflow\\ActionItems::delete({k});"); ok(q("select count(*) n from audit_log where action='action.delete'")[0]["n"] == n0 + 1, "deleted twice is logged once")
c = php("echo Align\\Workflow\\WorkList::sweep();"); ok(int(c.stdout or 0) > 20, f"the hourly housekeeping runs without anyone signed in: {c.stdout} {c.stderr[:150]}")

# ---- not in the portal, migration twice
src = "".join(open(p).read() for p in __import__("glob").glob(ROOT + "/src/Portal/*.php") + __import__("glob").glob(ROOT + "/src/Controllers/Portal*.php")); ok("action_items" not in src and "ActionItems" not in src and "WorkList" not in src, "nothing in the client portal reads it")
r = php("(require '" + ROOT + "/db/migrations/111_work_list.php')(); echo 'ok';"); ok(r.stdout == "ok", "the migration can run again: " + r.stderr[:200])

with sync_playwright() as pw:
    br = pw.chromium.launch()
    def ctx(w, h):
        c = br.new_context(viewport={"width": w, "height": h}); c.add_cookies([{"name": k.name, "value": k.value, "url": B} for k in TECH.cookies]); p = c.new_page(); p.js = []; p.on("pageerror", lambda e: p.js.append(str(e))); return p
    pg = ctx(1400, 900); pg.goto(B + f"/clients/{C2}/budget"); pg.keyboard.press("Control+k"); pg.wait_for_selector("#modal-quick.show .quick-item"); pg.keyboard.type("action item"); pg.wait_for_timeout(500); pg.keyboard.press("Enter")
    pg.wait_for_selector("#modal-work-new.show"); ok(pg.input_value("#w-client-new") == str(C2) and pg.input_value("#w-owner-new") == str(TID), "Ctrl K adds one for the client you're on, yours by default")
    pg.fill("#w-title-new", "Zw252 typed"); pg.keyboard.press("Enter"); pg.wait_for_selector(".alert-success"); ok("Added to your list" in pg.inner_text(".alert-success") and item("Zw252 typed")["client_id"] == C2, "Enter saves it")
    pg.goto(B + "/todo?who=all&limit=5000"); I = f"action-{item('Zw252 typed')['id']}"; li = pg.locator(f"[data-todo='{I}']")
    li.locator("select[name=owner]").focus(); ok(li.locator("select[name=owner] option").count() >= 3, "the owner box lists the staff when opened")
    li.locator("select[name=owner]").select_option(str(AID)); pg.wait_for_load_state(); pg.wait_for_selector(".alert"); ok(item("Zw252 typed")["owner_id"] == AID, "choosing someone saves it")
    # with the keyboard: arrows choose, and only Enter or leaving sends (a closed list fires a change per arrow in some browsers)
    pg.evaluate("""(k) => { const s = document.querySelector(`[data-todo='${k}'] select[name=owner]`); s.focus(); const key = (x) => s.dispatchEvent(new KeyboardEvent('keydown', { key: x, bubbles: true, cancelable: true })); key('ArrowDown'); s.selectedIndex = 1; s.dispatchEvent(new Event('change', { bubbles: true })); window.stayed = true; key('ArrowDown'); s.selectedIndex = [...s.options].findIndex((o) => o.value === '%s'); s.dispatchEvent(new Event('change', { bubbles: true })); }""" % TID, I); pg.wait_for_timeout(500)
    ok(pg.evaluate("window.stayed === true") and item("Zw252 typed")["owner_id"] == AID, "arrow keys don't send each name on the way"); pg.evaluate("document.activeElement.blur()"); pg.wait_for_selector(".alert"); ok(item("Zw252 typed")["owner_id"] == TID, "leaving the list sends the one chosen")
    li = pg.locator(f"[data-todo='{I}']"); li.locator("text=Zw252 typed").first.click(); pg.wait_for_selector(f"#modal-work-{item('Zw252 typed')['id']}.show"); ok("/todo" in pg.url, "its title opens its window"); pg.wait_for_timeout(500); pg.keyboard.press("Escape"); pg.wait_for_selector(f"#modal-work-{item('Zw252 typed')['id']}", state="hidden")
    li.locator("button", has_text="Snooze").click(); li.locator("input[name=until]").fill(D(4)); li.locator("input[name=until]").press("Enter"); pg.wait_for_selector(".alert"); ok(str(item("Zw252 typed")["snooze_until"]) == D(4), "Enter on a day picked snoozes until that day, not tomorrow")
    pg.goto(B + f"/todo?open={item('Zw252 typed')['id']}"); pg.wait_for_selector(".modal.show"); ok("Zw252 typed" == pg.input_value(".modal.show input[name=title]"), "a link to one opens it")
    ok(not pg.js, f"no script errors: {pg.js}")
    pg = ctx(390, 844); pg.goto(B + "/todo?who=all"); o = pg.evaluate("[document.documentElement.scrollWidth - innerWidth, Math.max(...[...document.querySelectorAll('.todo-list .btn, .todo-list select')].filter(e => e.offsetWidth).map(e => e.getBoundingClientRect().right)) <= innerWidth]"); ok(o == [0, True], f"it fits a phone: {o}")
    br.close()
t0 = time.time(); TECH.get(B + "/todo?who=all"); ok(time.time() - t0 < 3, f"the page answers in {time.time() - t0:.2f}s")
t = TECH.get(B + "/help").text; ok("One list of work, with owners" in t and not errs(t), "Help: What's new")
ok("(2.52.0)" in open(ROOT + "/README.md").read() and tuple(map(int, open(ROOT + "/VERSION").read().strip().split("."))) >= (2, 52, 0), "README, and VERSION at 2.52.0 or later")
done()
