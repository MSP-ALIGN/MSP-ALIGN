"""2.54.0 Faster lists: Devices & assets (every client and one) and Projects. Sorting by any column over every row, blanks
last, both ways, in the CSV too, and Projects as one list with a Quarter column; saved views (filters, sort, columns, a
default, rename, update, delete, private, checked); the side panel (what it shows, what it saves, the same checks, audit and
PSA rules as before, someone else's change, viewers, CSRF); in a browser: open, arrows, Esc, new tab, save in place, unsaved
changes, totals, a row that no longer matches, a phone; the migration twice."""
import atexit, csv as _csv, io, json
from urllib.parse import parse_qs, urlencode, urlparse
from lib import *
from playwright.sync_api import sync_playwright

ADMIN = login("admin@example.com", "LongPassword123!"); TECH = login("tech@example.com", TECH_PASSWORD); VIEWER = login("viewer@example.com", "ViewerPassword123!")
uid = lambda e: q("select id from users where email=%s", e)[0]["id"]
TID, VID = uid("tech@example.com"), uid("viewer@example.com")
def cleanup(): q("delete from clients where name like 'Zl254%%'"); q("delete from list_views")
cleanup(); atexit.register(cleanup)
def client(n): q("insert into clients (name, source) values (%s, 'manual')", n); return q("select id from clients where name=%s", n)[0]["id"]
C1, C2 = client("Zl254 One"), client("Zl254 Two")
def device(name, bought=None, cid=C1, typ="Desktop", **c):
    f = {"client_id": cid, "source": "manual", "display_name": name, "device_type": typ, "device_class": "desktop", "serial": "S" + name, **c}
    q("insert into devices (" + ",".join(f) + ") values (" + ",".join(["%s"] * len(f)) + ")", *f.values()); i = q("select max(id) i from devices")[0]["i"]
    if bought: q("insert into device_overrides (device_id, purchase_date) values (%s,%s)", i, bought)
    return i
D2, D10, D3, DN = device("ZL-2", "2024-05-01", model="Beta"), device("ZL-10", "2020-01-01", model="alpha"), device("zl-3", "2025-02-01"), device("ZL-None")
QS = json.loads(php("echo json_encode(array_values(array_column(array_filter(Align\\Roadmap\\Plan::quarters(), fn($q) => !$q['past']), 'start')));").stdout)
def project(title, cid=C1, **c):
    f = {"client_id": cid, "title": title, "category": "project", "status": "proposed", "status_seen": "proposed", "priority": "medium", **c}
    q("insert into roadmap_items (" + ",".join(f) + ") values (" + ",".join(["%s"] * len(f)) + ")", *f.values()); return q("select max(id) i from roadmap_items")[0]["i"]
PA = project("Zl254 Apple", cost=300, target_quarter=QS[2], priority="low", description="Zl254 words"); PB = project("Zl254 Banana", cost=1000, target_quarter=QS[0], priority="critical"); PC = project("Zl254 Cherry", status="approved")
def get(s, path): return s.get(B + path).text
def rows(t): return [int(x) for x in re.findall(r'<tr[^>]*data-row="(\d+)"', t)]
def post(s, path, **d): return s.post(B + path, data={"_csrf": csrf(s, "/"), **d})
def jpost(s, path, **d): return s.post(B + path, data={"_csrf": csrf(s, "/"), **d}, headers={"Accept": "application/json"})
DL = f"/clients/{C1}/devices"

# ---- sorting
t = get(TECH, DL + "?sort=name"); ok(rows(t) == [D2, D3, D10, DN] and not errs(t) and 'aria-sort="ascending"' in t, f"by name, whatever the case, 2 before 10: {rows(t)}")
ok(rows(get(TECH, DL + "?sort=-name")) == [DN, D10, D3, D2], "and the other way")
ok(rows(get(TECH, DL + "?sort=start"))[:3] == [D10, D2, D3] and rows(get(TECH, DL + "?sort=-start")) == [D3, D2, D10, DN], "by date, with blanks last both ways")
ok(rows(get(TECH, DL + "?sort=model")) [:2] == [D10, D2], "text ignores capitals")
for bad in ("nope", "--name", "name'", "-", "client_id"): t = get(TECH, DL + "?" + urlencode({"sort": bad})); ok(len(rows(t)) == 4 and not errs(t) and "aria-sort" not in t, f"an unknown column is ignored: {bad}")
t = get(TECH, DL + "?sort[]=name"); ok(len(rows(t)) == 4 and not errs(t), "and so is a list of them")
for k in ("name", "client", "type", "user", "backup", "model", "serial", "os", "start", "warranty", "eol", "status", "cost"):
    a, b_ = get(TECH, f"/devices?limit=5000&sort={k}"), get(TECH, f"/devices?limit=5000&sort=-{k}"); ok(not errs(a + b_) and sorted(rows(a)) == sorted(rows(b_)) and len(rows(a)) > 20, f"every client's devices by {k}: the same rows both ways")
first = rows(get(TECH, "/devices?sort=-name"))[0]; every = rows(get(TECH, "/devices?sort=-name&limit=5000")); ok(first == every[0], "all rows are sorted, not only the ones drawn")
t = get(TECH, "/devices?q=zl-&filter=&sort=name"); ok(re.search(r'href="[^"]*filter=attention[^"]*sort=name|href="[^"]*sort=name[^"]*filter=attention', H.unescape(t)) and 'name="sort" value="name"' in t, "tabs, search and filters keep the sort")
r = TECH.get(B + f"/clients/{C1}/export?sort=-name"); ok([x[0] for x in list(_csv.reader(io.StringIO(r.text)))[1:]] == ["ZL-None", "ZL-10", "zl-3", "ZL-2"], "the client's CSV is in the same order")
r = TECH.get(B + "/devices/export?" + urlencode({"client": C1, "sort": "name"})); ok([x[1] for x in list(_csv.reader(io.StringIO(r.text)))[1:]] == ["ZL-2", "zl-3", "ZL-10", "ZL-None"], "and the all-clients one")
PL = f"/projects?client={C1}"
t = get(TECH, PL); ok(rows(t) == [PB, PA, PC] and "proj-quarter" in t and "Back to quarters" not in t, "Projects are by quarter until sorted")
t = get(TECH, PL + "&sort=title"); ok(rows(t) == [PA, PB, PC] and 'class="proj-quarter"' not in t and "Back to quarters" in t and ">Quarter<i" in t and not errs(t), "sorted, they're one list with a Quarter column")
ok(rows(get(TECH, PL + "&sort=-cost")) == [PB, PA, PC] and rows(get(TECH, PL + "&sort=priority")) == [PB, PC, PA] and rows(get(TECH, PL + "&sort=-quarter")) == [PA, PB, PC] and rows(get(TECH, PL + "&sort=cost")) == [PA, PB, PC], "by money, priority and quarter")
for k in ("client", "category", "status", "recurring", "ticket"): ok(not errs(get(TECH, "/projects?sort=" + k)), f"projects by {k}")
t = get(TECH, "/search?q=zl-"); ok("sort-link" not in t and "data-panel=" not in t and not errs(t), "search results keep plain headings and links")

ok("add=1" not in H.unescape(get(TECH, DL + "?add=1&filter=stale")).split("<thead", 1)[1].split("</thead", 1)[0], "sorting doesn't open the Add window again")

# ---- saved views
r = post(TECH, "/list-views", list="devices", name="  Zl254   mine ", query="client=1&filter=attention&sort=-eol&limit=900&evil=1&make=Dell&q=" + "x" * 300, cols="serial,cost,<b>", back="/devices?filter=attention"); v = q("select * from list_views")[0]; got = parse_qs(v["query"])
ok(v["user_id"] == TID and v["name"] == "Zl254 mine" and set(got) == {"client", "filter", "sort", "make", "q"} and len(got["q"][0]) == 190 and v["cols"] == "serial,cost" and f"view={v['id']}" in r.url, f"a view keeps the list's own filters, sort and columns only: {v['query'][:80]}")
t = get(TECH, f"/devices?filter=attention&view={v['id']}"); ok("Zl254 mine" in t and 'data-cols="serial,cost"' in t and "Changed since it was saved" in t and f'form="view-update"' in t and f"view={v['id']}" in t.split("view-tabs", 1)[1][:1500], "looking at it, changed filters offer to update it, and links stay on it")
post(TECH, f"/list-views/{v['id']}", action="update", query="filter=os&sort=name", back="/devices"); v = q("select * from list_views")[0]; ok(v["query"] == "filter=os&sort=name" and v["cols"] == "serial,cost", "update puts what's shown now in it; columns stay when not sent")
r = post(TECH, "/list-views", list="devices", name="zl254 MINE", query="", back="/devices"); ok("already have a view" in flash(r.text) and len(q("select id from list_views")) == 1, "two can't have one name")
r = post(TECH, "/list-views", list="devices", name=" ", query="", back="/devices"); ok("a name" in flash(r.text), "a name is needed"); post(TECH, "/list-views", list="nope", name="x", query="", back="/devices"); ok(len(q("select id from list_views")) == 1, "a made-up list saves nothing")
post(TECH, f"/list-views/{v['id']}", action="save", name="Zl254 <b>x</b>", default="1", back="/devices"); r = TECH.get(B + "/devices"); ok(f"view={v['id']}" in r.url and "filter=os" in r.url and "Zl254 <b>x</b>" not in r.text and not errs(r.text), "renamed (and escaped), as the default the list opens on it")
r = TECH.get(B + "/devices?view=0"); ok("filter=os" not in r.url and not errs(r.text), "Everything still shows everything"); t = r.text; ok(all("?" in h for h in re.findall(r'class="nav-link[^"]*" href="(/devices[^"]*)"', t.split("view-tabs", 1)[1])), "and so does the All tab")
ok("view=" not in TECH.get(B + "/devices?filter=stale").url and "view=" not in TECH.get(B + DL).url, "a link with filters, and the other lists, aren't changed by it")
o = VIEWER.get(B + "/devices").text; ok("Zl254" not in o.split('data-views-menu', 1)[1][:900], "nobody else sees it")
for a in ({"action": "delete"}, {"action": "save", "name": "stolen"}, {"action": "update", "query": ""}): post(VIEWER, f"/list-views/{v['id']}", back="/devices", **a)
ok(q("select name from list_views")[0]["name"] == "Zl254 <b>x</b>", "or can change or delete it")
post(VIEWER, "/list-views", list="projects", name="Viewer's", query="status=done&year=1&bad=2", default="1", back="/projects"); w = q("select * from list_views where user_id=%s", VID)[0]; ok(w["query"] == "status=done&year=1" and w["is_default"] == 1, "viewers can save views too")
post(TECH, "/list-views", list="client-devices", name="Zl254 c", query="client=5&sort=name", default="1", back=DL); r = TECH.get(B + f"/clients/{C2}/devices"); ok("sort=name" in r.url and "client=" not in r.url, "a client list's view works for any client")
r = TECH.post(B + "/list-views", data={"list": "devices", "name": "n"}); ok(r.status_code == 419, "CSRF"); r = post(TECH, "/list-views", list="devices", name="Zl254 back", query="", back="//evil.example/"); ok("evil" not in r.url, "back stays on this site")
post(TECH, f"/list-views/{v['id']}", action="delete", back="/devices"); ok(not q("select id from list_views where id=%s", v["id"]), "delete"); q("delete from list_views")
q("insert into list_views (user_id, list, name, query) select %s, 'devices', concat('n', seq), '' from seq_1_to_30", TID); r = post(TECH, "/list-views", list="devices", name="one more", query="", back="/devices"); ok("Delete one first" in flash(r.text), "30 at most"); q("delete from list_views")

# ---- the panel: devices
def base(t): return re.search(r'name="base" value="(\w+)"', t).group(1)
dv = lambda i: (q("select o.*, d.device_type dt from devices d left join device_overrides o on o.device_id = d.id where d.id=%s", i))[0]
r = TECH.get(B + f"/devices/{D10}/panel"); t = r.text; ok("<html" not in t and "ZL-10" in t and "SZL-10" in t and 'name="replace_on"' in t and "Open full page" in t and "no-store" in r.headers["cache-control"] and not errs(t), "a device's panel: its facts and a small form")
b0 = base(t); r = jpost(TECH, f"/devices/{D10}/panel", base=b0, list="client-devices", replace_on=QS[3], replace_note="Zl254 budget", device_type="Desktop"); j = r.json()
ok(r.status_code == 200 and j["ok"] and str(dv(D10)["replace_on"]) == QS[3] and dv(D10)["replace_note"] == "Zl254 budget" and "Replacement planned for" in j["message"] and f'data-row="{D10}"' in j["row"] and "data-bulk-item" in j["row"] and "Zl254 budget" in j["panel"], "saves the quarter and note, and answers with the row and the panel")
ok(str(dv(D10)["purchase_date"]) == "2020-01-01" and q("select count(*) n from audit_log where action='device.replacement' and detail like 'ZL-10: planned%%'")[0]["n"] >= 1, "nothing else on the device changes, and it's in the audit log")
r = jpost(ADMIN, f"/devices/{D10}/panel", base=b0, list="devices", replace_on="", device_type="Desktop"); ok(r.status_code == 409 and "Someone else" in r.json()["error"] and str(dv(D10)["replace_on"]) == QS[3] and "Zl254 budget" in r.json()["panel"], "over someone else's change: refused, and shown as it is now")
b1 = base(get(TECH, f"/devices/{D10}/panel")); r = jpost(TECH, f"/devices/{D10}/panel", base=b1, list="devices", replace_on=QS[3], replace_note="Zl254 budget", device_type="Laptop"); ok(r.json()["ok"] and dv(D10)["dt"] == "Laptop" and "Zl254 One" in r.json()["row"] and "Type set to Laptop" in r.json()["message"], "the type, with the all-clients row (it has the client)")
b1 = base(get(TECH, f"/devices/{D10}/panel")); r = jpost(TECH, f"/devices/{D10}/panel", base=b1, replace_on=QS[3], replace_note="Zl254 budget", device_type="Laptop"); ok(r.json()["changed"] is False, "saving nothing changes nothing")
for bad in ({"replace_on": "2031-02-31"}, {"replace_on": "x"}, {"device_type": "Toaster"}): r = jpost(TECH, f"/devices/{D10}/panel", **{"base": b1, "replace_on": QS[3], "device_type": "Laptop", **bad}); ok(r.status_code == 422 and str(dv(D10)["replace_on"]) == QS[3], f"refused: {bad}")
q("update device_overrides set replace_on='2021-01-01' where device_id=%s", D10); t = get(TECH, f"/devices/{D10}/panel"); ok('value="2021-01-01" selected' in t, "a quarter that has passed stays chosen"); r = jpost(TECH, f"/devices/{D10}/panel", base=base(t), replace_on="2021-01-01", replace_note="Zl254 later", device_type="Laptop"); ok(r.json()["ok"] and str(dv(D10)["replace_on"]) == "2021-01-01", "and is kept when something else is saved")
q("insert into roadmap_item_devices (roadmap_item_id, device_id) values (%s,%s)", PA, D2); t = get(TECH, f"/devices/{D2}/panel"); ok('name="replace_on"' not in t and "Its project sets" in t and "Zl254 Apple" in t, "a device in a project follows the project"); r = jpost(TECH, f"/devices/{D2}/panel", base=base(t), replace_on=QS[3], device_type="Desktop"); ok(r.json()["changed"] is False and dv(D2)["replace_on"] is None, "even when asked otherwise")
q("update devices set retired_at=now(), removed_at=now() where id=%s", D3); t = get(TECH, f"/devices/{D3}/panel"); ok("data-panel-form" not in t and jpost(TECH, f"/devices/{D3}/panel", base="x").status_code == 422, "a retired one is only shown"); q("update devices set retired_at=null, removed_at=null where id=%s", D3)
x = device("<script>zl</script>", model="<img src=x>"); t = get(TECH, f"/devices/{x}/panel"); ok("<script>zl" not in t and "<img src=x" not in t, "names from the RMM are escaped"); q("delete from devices where id=%s", x)

# ---- the panel: projects
t = get(TECH, f"/projects/{PA}/panel?back=/projects"); ok("Zl254 words" in t and "Everything else" in t and "ZL-2" in t and not errs(t), "a project's panel: its description, devices and a small form"); b0 = base(t)
F = {"base": b0, "title": "Zl254 Apple pie", "status": "approved", "priority": "high", "target_quarter": QS[1], "cost": "450.50", "recurring_monthly": "", "back": "/projects"}
r = jpost(TECH, f"/projects/{PA}/panel", **F); p = q("select * from roadmap_items where id=%s", PA)[0]; ok(r.json()["ok"] and p["title"] == "Zl254 Apple pie" and p["status"] == "approved" and str(p["target_quarter"]) == QS[1] and float(p["cost"]) == 450.5 and p["description"] == "Zl254 words" and p["category"] == "project" and p["status_seen"] == "approved" and "Zl254 Apple pie" in r.json()["row"], "saves its title, status, priority, quarter and costs, and leaves the rest")
ok(jpost(ADMIN, f"/projects/{PA}/panel", **{**F, "title": "over"}).status_code == 409 and q("select title from roadmap_items where id=%s", PA)[0]["title"] == "Zl254 Apple pie", "someone else's change isn't undone")
F["base"] = base(get(TECH, f"/projects/{PA}/panel"))
for bad in ({"title": " "}, {"cost": "-5"}, {"cost": "abc"}, {"cost": "99999999999999"}, {"status": "nope"}, {"priority": ""}, {"target_quarter": "2031-02-31"}): r = jpost(TECH, f"/projects/{PA}/panel", **{**F, **bad}); ok(r.status_code == 422 and r.json()["error"] and float(q("select cost from roadmap_items where id=%s", PA)[0]["cost"]) == 450.5, f"refused with a reason: {bad}")
PD = project("Zl254 Twin", status="approved"); q("insert into roadmap_item_devices (roadmap_item_id, device_id) values (%s,%s)", PD, D2); q("update roadmap_items set status='declined' where id=%s", PA); r = jpost(TECH, f"/projects/{PA}/panel", **{**F, "base": base(get(TECH, f"/projects/{PA}/panel"))}); ok(r.json()["tone"] == "warning" and q("select status from roadmap_items where id=%s", PA)[0]["status"] == "declined", "a project whose device went into another keeps its status, as in its window")
post(TECH, f"/clients/{C1}/roadmap/{PB}", action="save", title="Zl254 Banana", status="scheduled", priority="critical", target_quarter=QS[0], cost="1000", category="security", description="d"); p = q("select * from roadmap_items where id=%s", PB)[0]; ok(p["status"] == "scheduled" and p["category"] == "security", "the project's window still saves")
q("delete from roadmap_items where id=%s", PD); q("update roadmap_items set status='proposed' where id=%s", PA)

# ---- roles
t = get(VIEWER, f"/devices/{D10}/panel") + get(VIEWER, f"/projects/{PA}/panel"); ok("data-panel-form" not in t and "Open full page" in t and "Open the roadmap" in t and "$45" in t, "viewers read it, without a form")
ok(jpost(VIEWER, f"/devices/{D10}/panel", base="x").status_code == 403 and jpost(VIEWER, f"/projects/{PA}/panel", base="x").status_code == 403, "and can't save")
ok(TECH.post(B + f"/devices/{D10}/panel", data={"base": "x"}).status_code == 419 and TECH.get(B + "/devices/99999999/panel").status_code == 404 and TECH.get(B + "/projects/99999999/panel").status_code == 404 and jpost(TECH, "/devices/99999999/panel").status_code == 404, "CSRF, and ones that are gone")
r = requests.get(B + f"/devices/{D10}/panel", allow_redirects=False); ok(r.status_code in (302, 303, 401), "signed out: no")
r = php("(require '" + ROOT + "/db/migrations/113_list_views.php')(); echo 'ok';"); ok(r.stdout == "ok", "the migration can run again: " + r.stderr[:200])

# ---- in a browser
with sync_playwright() as pw:
    br = pw.chromium.launch()
    def ctx(s, w=1400, h=900, **k):
        c = br.new_context(viewport={"width": w, "height": h}, **k); c.add_cookies([{"name": x.name, "value": x.value, "url": B} for x in s.cookies]); p = c.new_page(); p.js = []; p.on("pageerror", lambda e: p.js.append(str(e))); return p
    pg = ctx(TECH); T = ".list-panel [data-panel-title]"; S_ = ".list-panel-said"
    pg.goto(B + DL + "?sort=name"); pg.click(f"tr[data-row='{D2}'] td:nth-child(5)"); pg.wait_for_selector(T); ok("ZL-2" in pg.inner_text(T) and pg.url.endswith("?sort=name") and pg.evaluate("document.activeElement.matches('[data-panel-title]')"), "a click anywhere on a row opens it, and the page stays")
    pg.keyboard.press("ArrowDown"); pg.wait_for_selector(f"{T}:has-text('zl-3')"); pg.keyboard.press("ArrowDown"); pg.wait_for_selector(f"{T}:has-text('ZL-10')"); pg.keyboard.press("ArrowUp"); pg.wait_for_selector(f"{T}:has-text('zl-3')"); ok(pg.locator("tr.is-open").count() == 1, "the arrows go through the rows")
    pg.keyboard.press("Escape"); ok(pg.locator(".list-panel").is_hidden() and pg.evaluate("document.activeElement.textContent") == "zl-3", "Esc closes it, back on the row")
    pg.keyboard.press("Enter"); pg.wait_for_selector(f"{T}:has-text('zl-3')"); ok(True, "Enter on a name opens it")
    pg.click(f"tr[data-row='{D2}'] [data-bulk-item]") if pg.locator(f"tr[data-row='{D2}'] [data-bulk-item]").count() else None; ok("zl-3" in pg.inner_text(T), "ticking a row's box doesn't open it")
    with pg.context.expect_page() as np: pg.click(f"tr[data-row='{D10}'] a[data-panel]", modifiers=["Control"])
    np.value.wait_for_load_state(); ok(np.value.url.endswith(f"/devices/{D10}"), "Ctrl-click opens the full page in a new tab"); np.value.close()
    pg.select_option("#pd-on", QS[2]); pg.click(f"tr[data-row='{DN}'] a[data-panel]"); pg.wait_for_selector("#align-confirm.show"); pg.wait_for_timeout(300); pg.click("#align-confirm .modal-footer button:has-text('Cancel')"); pg.wait_for_selector("#align-confirm", state="hidden"); ok("zl-3" in pg.inner_text(T) and pg.input_value("#pd-on") == QS[2], "leaving unsaved changes asks first")
    pg.click(".list-panel [data-panel-form] .btn-primary"); pg.wait_for_selector(S_); ok("planned for" in pg.inner_text(S_) and str(dv(D3)["replace_on"]) == QS[2] and pg.locator(f"tr[data-row='{D3}'] .fa-calendar-check").count() == 1 and pg.url.endswith("?sort=name"), "saving updates the row where it is, without a reload")
    pg.click("[data-panel-close]"); ok(pg.locator(".list-panel").is_hidden(), "and it closes without asking")
    pg.goto(B + PL + "&status=proposed"); n0 = pg.inner_text(".page-count"); pg.click(f"tr[data-row='{PA}'] a[data-panel]"); pg.wait_for_selector("#pp-status"); pg.select_option("#pp-status", "approved"); pg.fill("#pp-cost", "777"); pg.keyboard.press("Enter"); pg.wait_for_selector(".row-changed")
    ok(pg.locator(f"tr[data-row='{PA}']").count() == 1 and "$777" in pg.inner_text(f"tr[data-row='{PA}']") and pg.inner_text(".page-count") != n0, "one that no longer matches stays, marked, and the count is up to date")
    pg.goto(B + PL); pg.click(f"tr[data-row='{PA}'] a[data-panel]"); pg.wait_for_selector("#pp-q"); old = pg.inner_text(f"[data-live='q-{QS[1]}']"); pg.fill("#pp-cost", "888"); pg.click(".list-panel .btn-primary"); pg.wait_for_selector(S_); pg.wait_for_timeout(1500); ok("888" in pg.inner_text(f"[data-live='q-{QS[1]}']") and "888" not in old and pg.locator(".row-changed").count() == 0, "the quarter's total follows")
    pg.click(".list-panel a:has-text('Everything else')"); pg.wait_for_selector(f"#modal-roadmap-{PA}.show"); ok(pg.input_value(f"#modal-roadmap-{PA} [name=cost]").startswith("888"), "Everything else opens its window, as just saved"); pg.wait_for_timeout(400); pg.keyboard.press("Escape"); pg.wait_for_selector(f"#modal-roadmap-{PA}", state="hidden"); ok(pg.locator(".list-panel").is_visible(), "closing the window leaves the panel")
    # someone else's change, met in the panel
    pg.click(f"[data-panel-close]"); pg.click(f"tr[data-row='{PA}'] a[data-panel]"); pg.wait_for_selector("#pp-title"); pg.fill("#pp-title", "Zl254 mine"); q("update roadmap_items set cost=999, priority='low' where id=%s", PA); pg.click(".list-panel .btn-primary"); pg.wait_for_selector(S_ + ".alert-danger")
    ok("Someone else" in pg.inner_text(S_) and pg.input_value("#pp-title") == "Zl254 mine" and pg.locator("#pp-title.border-warning").count() == 1 and pg.input_value("#pp-cost").startswith("999") and pg.locator("#pp-cost.border-warning").count() == 0 and q("select title from roadmap_items where id=%s", PA)[0]["title"] != "Zl254 mine", "their values show, yours are marked, and nothing is saved")
    pg.click(".list-panel .btn-primary"); pg.wait_for_selector(S_ + ".alert-success"); p = q("select * from roadmap_items where id=%s", PA)[0]; ok(p["title"] == "Zl254 mine" and float(p["cost"]) == 999, "saving again keeps both"); q("update roadmap_items set title='Zl254 Apple pie' where id=%s", PA)
    # slow answers: the last row's form is out of reach while the next loads, and Esc waits for a save
    pg.goto(B + PL); pg.click(f"tr[data-row='{PA}'] a[data-panel]"); pg.wait_for_selector("#pp-title"); hold = []; pg.route(f"**/projects/{PB}/panel*", lambda r: hold.append(r)); pg.keyboard.press("Escape"); pg.click(f"tr[data-row='{PA}'] a[data-panel]"); pg.wait_for_selector("#pp-title"); pg.click(f"tr[data-row='{PB}'] a[data-panel]"); pg.wait_for_timeout(300); ok(pg.evaluate("document.querySelector('.list-panel').inert") is True, "while the next row loads, the last one's form can't be used"); hold[0].continue_(); pg.wait_for_selector(f"{T}:has-text('Banana')"); ok(sorted(int(x) for x in pg.evaluate("[...document.querySelectorAll('tr[data-row]')].map(r => r.dataset.row)")) == sorted([PA, PB, PC]), "every row is still there once"); pg.unroute(f"**/projects/{PB}/panel*")
    held = []; pg.route(f"**/projects/{PB}/panel", lambda r: held.append(r)); pg.fill("#pp-cost", "1234"); pg.click(".list-panel .btn-primary"); pg.wait_for_timeout(200); pg.keyboard.press("Escape"); pg.wait_for_timeout(200); ok(pg.locator(".list-panel").is_visible() and not pg.locator("#align-confirm.show").count(), "Esc waits for a save under way"); held[0].continue_(); pg.wait_for_selector(S_); ok("1,234" in pg.inner_text(f"tr[data-row='{PB}']"), "and the row is updated"); pg.unroute(f"**/projects/{PB}/panel")
    pg.select_option("#pp-q", QS[3]); pg.click(".list-panel .btn-primary"); pg.wait_for_selector(".row-changed"); ok("1,234" not in pg.inner_text(f"[data-live='q-{QS[0]}']"), "a quarter whose last project left has no old total")
    # columns go with a view, over the browser's own
    pg.goto(B + "/devices"); pg.click("button:has-text('Columns')"); pg.check("#col-serial"); pg.keyboard.press("Escape"); pg.click("[data-views-menu] button"); pg.click("[data-bs-target='#modal-views']"); pg.wait_for_selector("#modal-views.show"); pg.fill("#view-name", "Zl254 cols"); pg.keyboard.press("Enter"); pg.wait_for_url("**view=*"); ok(q("select cols from list_views where name='Zl254 cols'")[0]["cols"] == "serial", "a view keeps the columns ticked")
    pg.evaluate("localStorage.setItem('align-cols-device-table', '[]')"); pg.reload(); ok(pg.locator("#device-table.show-col-serial").count() == 1, "and shows them on any computer")
    pg.click("[data-views-menu] button"); ok(pg.locator("button[form=view-update]").is_hidden(), "Update isn't offered while nothing changed"); pg.keyboard.press("Escape"); pg.click("button:has-text('Columns')"); pg.check("#col-cost"); pg.keyboard.press("Escape"); pg.click("[data-sort=name]"); pg.wait_for_load_state(); ok(pg.locator("#device-table.show-col-cost").count() == 1, "a column ticked on a view stays while you sort"); pg.click("[data-views-menu] button"); pg.click("button[form=view-update]"); pg.wait_for_selector(".alert-success"); v = q("select * from list_views where name='Zl254 cols'")[0]; ok(v["cols"] == "serial,cost" and v["query"] == "sort=name", "and Update keeps it, with the sort")
    ok(not pg.js, f"no script errors: {pg.js}")
    v = ctx(VIEWER); v.goto(B + "/projects"); v.click("tr[data-row] a[data-panel]"); v.wait_for_selector(T); ok(v.locator("[data-panel-form]").count() == 0 and not v.js, "a viewer opens a project too")
    ph = ctx(TECH, 390, 844, has_touch=True)
    for path in (DL, "/devices", "/projects", "/projects?sort=title"):
        ph.goto(B + path); w = ph.evaluate("[document.documentElement.scrollWidth - innerWidth, Math.max(0, ...[...document.querySelectorAll('.list-cards tr[data-row] *')].filter(e => e.offsetWidth).map(e => e.getBoundingClientRect().right)) <= innerWidth + 1]"); ok(w == [0, True], f"{path}: cards that fit a phone: {w}")
    ph.goto(B + DL + "?sort=name"); ph.tap(f"tr[data-row='{D10}'] a[data-panel]"); ph.wait_for_selector(T); b_ = ph.locator(".list-panel").bounding_box(); ok(b_["width"] == 390 and b_["y"] == 0, "the panel fills a phone"); ph.go_back(); ph.wait_for_selector(".list-panel", state="hidden"); ok(ph.url.endswith("?sort=name"), "Back closes it, on the same list")
    ph.click(f"tr[data-row='{D10}'] [data-bulk-item]"); ok(ph.locator("#bulk-replace").is_visible() and ph.locator(".list-panel").is_hidden(), "a phone can tick devices for a bulk change")
    ok(ph.locator("button:has-text('Name')").is_visible() and not ph.js, "a phone sorts from a menu")
    br.close()
t = get(TECH, "/help"); ok("Faster lists" in t and not errs(t), "Help")
ok("(2.54.0)" in open(ROOT + "/README.md").read() and tuple(map(int, open(ROOT + "/VERSION").read().strip().split("."))) >= (2, 54, 0), "README, and VERSION at 2.54.0 or later")
done()
