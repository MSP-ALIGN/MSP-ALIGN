"""2.51.0 Getting around. Find anything (Ctrl K, /search/quick): clients, devices, contacts, licenses, the pages in the
menus and actions, by role, with every address it gives opening for that role; its own wildcards are literal, clients out
of planning stay out, contacts show no email and are audited once. In the browser: Ctrl K, arrows, Enter (also typed
faster than the answer), Esc, text carried over from the search box, an action's window, names set as text, and Ctrl K
left to the document editor; Enter pressed twice, or while an older answer is on its way, never opens an older line; the focus
goes back where it was. The client switcher opens the same page for another client. The top bar stays while
scrolling; the client card is on the overview only, its actions under the menu beside the name elsewhere. Roadmaps (and
the portal's) start at the current quarter."""
import atexit, json
from lib import *
from playwright.sync_api import sync_playwright

ADMIN = login("admin@example.com", "LongPassword123!"); TECH = login("tech@example.com", TECH_PASSWORD); VIEWER = login("viewer@example.com", "ViewerPassword123!")
XSS = "Zq251 <img src=x onerror=window.pwn=1> & Co"
PSEC = "MFRGGZDFMZTWQ2LKNNWG23TPMFRGGZDF"; PW = "Quartz-Lantern-Field-31"
def cleanup():
    q("delete from portal_users where email like 'zq251%%@portal.example'"); q("delete from devices where display_name like 'ZQ251%%'"); q("delete from documents where title='Zq251 policy'")
    q("delete from contacts where name like 'Zq251%%'"); q("delete from clients where name like 'Zq251%%'")
atexit.register(cleanup); cleanup()
q("insert into clients (name, source, industry) values (%s, 'manual', 'Zq trade')", XSS)
q("insert into clients (name, source) values ('Zq251 100% Pure', 'manual')")
q("insert into clients (name, source, planning_excluded) values ('Zq251 Hidden', 'manual', 1)")
q("insert into clients (name, source, is_archived) values ('Zq251 Archived', 'manual', 1)")
XID = q("select id from clients where name=%s", XSS)[0]["id"]; PID = q("select id from clients where name like 'Zq251 100%%'")[0]["id"]; HID = q("select id from clients where name='Zq251 Hidden'")[0]["id"]
q("insert into contacts (client_id, name, title, email, phone) values (%s, 'Zq251 Person', 'Owner', 'zq251@secret.example', '555-0151'), (%s, 'Zq251 Outsider', null, null, null)", XID, HID)

def find(s, text="", client=0, mode="", nav=""):
    r = s.get(B + "/search/quick", params={"q": text, "client": client, "mode": mode, "nav": nav}, headers={"Accept": "application/json"})
    return r, ({g["label"]: g["items"] for g in r.json()["groups"]} if "json" in r.headers.get("content-type", "") else None)
labels = lambda items: [i["label"] for i in items or []]

# ---- what it finds
r, g = find(ADMIN, "zq251")
ok(r.status_code == 200 and "no-store" in r.headers.get("cache-control", "") and sorted(labels(g["Clients"])) == sorted(["Zq251 100% Pure", XSS]), f"clients in planning by name, not one that's out of planning or archived: {labels(g['Clients'])}")
ok(labels(g["Contacts"]) == ["Zq251 Person"] and "Owner" in g["Contacts"][0]["sub"] and "secret.example" not in r.text and "555-0151" not in r.text, "contacts by name and client, without email or phone")
ok(g["Search"][0]["href"] == "/search?q=zq251" and list(g)[-1] == "Search", "the full results are always the last line")
_, g = find(ADMIN, "zq251 100%"); ok(labels(g.get("Clients")) == ["Zq251 100% Pure"], "a % typed is a %, not a wildcard")
_, g = find(ADMIN, "z"); ok("Clients" not in g and "Search" not in g, "one letter looks through pages only")
_, g = find(ADMIN, "secret.example"); ok(labels(g["Contacts"]) == ["Zq251 Person"], "a contact is found by email too")
for t in ("zq251 p", "zq251 pe", "zq251 per"): find(ADMIN, t)
n = q("select count(*) n from audit_log where action='view.contacts' and detail = %s and created_at > now() - interval 10 minute", f"find anything: #{XID}")[0]["n"]
ok(n == 1, f"contacts found are in the audit log once, not per letter: {n}")
d = q("select display_name n, serial s from devices where removed_at is null and serial is not null and length(serial) > 5 and client_id is null limit 1")[0]
_, g = find(TECH, d["s"]); ok(len(g.get("Devices", [])) >= 1 and re.fullmatch(r"/devices/\d+", g["Devices"][0]["href"]), f"a device by serial: {g.get('Devices')}")
r = requests.get(B + "/search/quick?q=zq251", allow_redirects=False); ok(r.status_code in (301, 302, 303, 401, 403) and "Zq251" not in r.text, f"signed out: nothing ({r.status_code})")

r = requests.get(B + "/search/quick?q=zq251", headers={"Accept": "application/json"}, allow_redirects=False); ok(r.status_code == 401 and r.json() == {"error": "Signed out"}, "a background request is told it's signed out, not sent to sign in")
# devices of clients out of planning don't crowd out the ones in it
for i in range(14): q("insert into devices (client_id, source, display_name) values (%s, 'manual', %s)", HID, f"ZQ251-A{i:02}")
q("insert into devices (client_id, source, display_name) values (%s, 'manual', 'ZQ251-Z')", XID)
_, g = find(TECH, "zq251-"); ok(labels(g.get("Devices")) == ["ZQ251-Z"], f"a device in planning is found behind 14 that aren't: {labels(g.get('Devices'))}")

# ---- by role: what's listed opens, and a role isn't offered what it can't do
for who, s in (("admin", ADMIN), ("tech", TECH), ("viewer", VIEWER)):
    seen = {}
    for cl in (0, 1):
        _, g = find(s, "", cl)
        for its in g.values():
            for i in its:
                if i.get("href"): seen[i["href"]] = i["label"]
    for w in ("e", "a", "s", "o"):
        _, g = find(s, w)
        for its in g.values():
            for i in its:
                if i.get("href"): seen[i["href"]] = i["label"]
    bad = [h for h in seen if s.get(B + h).status_code != 200]
    ok(len(seen) > 20 and not bad, f"{who}: all {len(seen)} addresses open: {bad}")
_, g = find(VIEWER, "", 1); al = labels(g.get("Actions"))
ok(al == ["Business review pack (QBR)"] and "Connectors" not in str(g), f"a viewer is offered the review pack, nothing that changes anything: {al}")
_, g = find(TECH, "", 1); ok({"Add project", "Add device", "Schedule meeting", "New client"} <= set(labels(g["Actions"])), "a tech gets the actions")
ok("Audit log" not in str(find(TECH, "audit")[1]) and "Audit log" in str(find(ADMIN, "audit")[1]) and "Branding" in str(find(ADMIN, "branding")[1]) and "Branding" not in str(find(TECH, "branding")[1]), "admin pages for admins only")

# ---- the switcher: the same page for another client
_, g = find(TECH, "", 1, "clients", "budget"); (lab, its), = g.items()
ok(lab == "Open Budget for" and all(re.fullmatch(r"/clients/\d+/budget", i["href"]) for i in its) and "/clients/1/budget" not in [i["href"] for i in its] and "Zq251 Hidden" not in labels(its), f"{lab}: {len(its)} other clients in planning")
_, g = find(TECH, "zq251 100", 1, "clients", "service"); ok(g[next(iter(g))][0]["href"] == f"/clients/{PID}", "a client without that page (service levels need the PSA) opens on its overview")
_, g = find(VIEWER, "zq251 100", 1, "clients", "connectors"); ok(g[next(iter(g))][0]["href"] == f"/clients/{PID}", "nor is a viewer sent to a page techs only")
_, g = find(TECH, "zq251 100", 1, "clients", "../../evil"); ok(g[next(iter(g))][0]["href"] == f"/clients/{PID}", "an unknown page is the overview")
ok(find(TECH, "nobody-by-this-name", 1, "clients", "budget")[1] == {}, "nothing matching: no groups")

# ---- pages: the card on the overview only, the actions elsewhere
t = ADMIN.get(B + "/clients/1").text
ok('class="card card-body client-header' in t and 'id="client-actions"' not in t and 'id="client-switch"' in t, "the overview has the client's card and the switcher")
t = ADMIN.get(B + "/clients/1/budget").text
ok("client-header" not in t and 'id="client-actions"' in t and all(f'id="{m}"' in t for m in ("modal-client", "modal-exclude", "modal-meeting")) and not errs(t), "other pages have no card, and its actions beside the name with their windows")
t = VIEWER.get(B + "/clients/1/budget").text
ok('id="client-actions"' in t and "#modal-client" not in t and "#modal-exclude" not in t and "Schedule meeting" not in t and "All reports" in t, "a viewer's actions are the reports")
ok("#modal-delete-client" not in ADMIN.get(B + "/clients/1/budget").text and 'data-bs-target="#modal-delete-client"' in ADMIN.get(B + f"/clients/{PID}/budget").text and 'data-bs-target="#modal-delete-client"' not in TECH.get(B + f"/clients/{PID}/budget").text, "Delete client is there for an admin, on a client added by hand")
q("update clients set contact_email='zq251@only.example' where id=%s", PID); t = TECH.get(B + f"/clients/{PID}/budget").text
ok("mailto:zq251@only.example" in t.split('id="client-contact"')[1][:900], "a contact with only an email shows")
q("update clients set contact_name='Zq Owner', contact_title='Chief', main_phone='555-0100', contact_phone='555-0100', contact_mobile='555-0102' where id=%s", PID); t = TECH.get(B + f"/clients/{PID}/budget").text.split('id="client-contact"')[1][:1500]
ok(all(x in t for x in ("Zq Owner", "Chief", "Office", "555-0100", "Mobile", "555-0102")) and "Direct" not in t, "the contact's title and each number, named, the same one once")
q("update clients set is_archived=1 where id=%s", PID); t = ADMIN.get(B + f"/clients/{PID}/budget").text; q("update clients set is_archived=0 where id=%s", PID)
ok(re.search(r"fa-box-archive me-2\"></i>Archived", t), "an archived client says so on every page")
for p, h in (("compliance", "Compliance"), ("documents", "Documents")):
    ok(re.search(rf'<h1 class="h4 mb-3">.*?</i>{h}</h1>', ADMIN.get(B + f"/clients/1/{p}").text), f"{h} has its title now the card is gone")

# ---- roadmaps from the current quarter
cur = json.loads(php("$r = Align\\Roadmap\\Plan::rows(Align\\Roadmap\\Plan::quarters()); echo json_encode([array_column($r['past'], 'label'), array_map(fn($x) => array_column($x, 'label'), $r['rows'])]);").stdout)
ok(sum(len(x) for x in cur[1]) + len(cur[0]) == 12 and all(len(x) == 4 for x in cur[1][:-1]), f"every quarter once, four to a row from the current one: {cur}")
fake = php("$q = array_map(fn($i) => ['past' => $i < 3, 'label' => $i], range(0, 11)); $r = Align\\Roadmap\\Plan::rows($q); echo count($r['past']), ':', implode(',', array_map('count', $r['rows'])), ' ', json_encode(Align\\Roadmap\\Plan::rows([])['rows']);").stdout
ok(fake == "3:4,4,1 []", f"three past: 3 folded, then rows of 4, 4 and 1: {fake}")
t = TECH.get(B + "/clients/1/roadmap").text
heads = re.findall(r'<h5 class="year-heading">([^<]+)', t)
ok(len(heads) == len(cur[1]) and heads[0].startswith(cur[1][0][0]) and t.count('class="card roadmap-q') == 12 and ('class="rm-earlier' in t) == bool(cur[0]) and t.count("<details") == t.count("</details>") and not errs(t), f"the roadmap: {heads}, earlier ones folded")

def until(p, js, ms=8000):
    """Waits for a condition (Playwright's own wait needs eval, which the pages' CSP refuses)."""
    end = time.time() + ms / 1000
    while not p.evaluate(js):
        if time.time() > end: raise RuntimeError("never true: " + js)
        p.wait_for_timeout(50)

# the client portal's roadmap, with and without costs
for em, bud in (("zq251a@portal.example", 1), ("zq251b@portal.example", 0)):
    php(f'Align\\DB::insert("portal_users", ["client_id"=>1,"email"=>"{em}","name"=>"Zq Portal","password_hash"=>Align\\Security::hashPassword("{PW}"),"is_active"=>1,"can_roadmap"=>1,"can_budget"=>{bud},"totp_enabled"=>1,"totp_secret_enc"=>Align\\Crypto::encrypt("{PSEC}"),"password_changed_at"=>date("Y-m-d H:i:s")]);')
    ps = requests.Session(); ps.post(B + "/portal/login", data={"_csrf": csrf(ps, "/portal/login"), "email": em, "password": PW}); ps.post(B + "/portal/login/2fa", data={"_csrf": csrf(ps, "/portal/login/2fa"), "code": totp(PSEC)})
    q("update portal_users set totp_last_step=null where email like 'zq251%%'")
    t = ps.get(B + "/portal/roadmap").text; heads = re.findall(r'<h5 class="year-heading">([^<]+)', t)
    ok(len(heads) == len(cur[1]) and heads[0].startswith(cur[1][0][0]) and ('class="rm-earlier' in t) == bool(cur[0]) and ('id="year-totals"' in t) == bool(bud) and t.count("<details") == t.count("</details>") and not errs(t),
       f"the portal's roadmap starts now too, {'with' if bud else 'without'} the years' totals: {heads[:1]}")

with sync_playwright() as pw:
    br = pw.chromium.launch()
    def page(s, w=1400, h=900):
        c = br.new_context(viewport={"width": w, "height": h}); c.add_cookies([{"name": k.name, "value": k.value, "url": B} for k in s.cookies])
        p = c.new_page(); p.js = []; p.on("pageerror", lambda e: p.js.append(str(e))); return p
    pg = page(TECH); pg.goto(B + "/clients/1/devices")
    pg.keyboard.press("Control+k"); pg.wait_for_selector("#modal-quick.show .quick-item")
    ok(pg.evaluate("document.activeElement.id") == "quick-input" and pg.locator(".quick-item[aria-selected=true]").count() == 1, "Ctrl K opens it with the cursor in the box and the first line picked")
    a = pg.get_attribute("#quick-input", "aria-activedescendant"); pg.keyboard.press("ArrowDown"); b = pg.get_attribute("#quick-input", "aria-activedescendant"); pg.keyboard.press("ArrowUp"); pg.keyboard.press("ArrowUp"); c = pg.get_attribute("#quick-input", "aria-activedescendant")
    ok(a == "quick-0" and b == "quick-1" and c == f"quick-{pg.locator('.quick-item').count() - 1}", f"arrows move and wrap: {a} {b} {c}")
    pg.keyboard.press("Escape"); pg.wait_for_selector("#modal-quick", state="hidden"); ok(True, "Esc closes it")
    # typed and entered before the answer
    pg.keyboard.press("Control+k"); pg.wait_for_selector("#modal-quick.show .quick-item"); pg.keyboard.type("zq251 100"); pg.keyboard.press("Enter"); pg.wait_for_url(f"**/clients/{PID}", timeout=8000)
    ok(True, "Enter straight after typing opens what was typed, not the line shown before")
    # Enter twice while the answer is slow, Enter then Esc, and an answer that arrives after another letter
    def slow(rt): time.sleep(0.5); rt.continue_()
    pg.goto(B + "/clients/1/budget"); pg.keyboard.press("Control+k"); pg.wait_for_selector("#modal-quick.show .quick-item"); pg.route("**/search/quick*", slow)
    pg.keyboard.type("zq251 100"); pg.keyboard.press("Enter"); pg.keyboard.press("Enter"); pg.wait_for_url(f"**/clients/{PID}", timeout=8000); ok(True, "Enter twice before the answer opens what was typed (not the first line from before)")
    pg.goto(B + "/clients/1/budget"); pg.keyboard.press("Control+k"); pg.wait_for_selector("#modal-quick.show .quick-item"); pg.keyboard.type("zq251 100"); pg.keyboard.press("Enter"); pg.keyboard.press("Escape"); pg.wait_for_timeout(1300)
    ok(pg.url.endswith("/clients/1/budget"), "Enter then Esc stays on the page")
    pg.unroute("**/search/quick*")
    # An answer for "har", held back until the text has changed
    pg.evaluate("""() => { const f = window.fetch; window.fetch = (u, o) => String(u).includes('q=har&') ? f(u, { ...o, signal: undefined }).then((r) => new Promise((ok) => { window.release = () => ok(r); })) : f(u, o); }""")
    pg.keyboard.press("Control+k"); pg.wait_for_selector("#modal-quick.show .quick-item"); pg.keyboard.type("har"); until(pg, "!!window.release")
    pg.evaluate("""() => { const i = document.getElementById('quick-input'); window.release(); return new Promise((ok) => setTimeout(() => { i.value = 'zq251 100'; i.dispatchEvent(new Event('input')); i.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true })); ok(); }, 20)); }""")
    pg.wait_for_url(f"**/clients/{PID}", timeout=8000); ok(True, "an older answer drawn just before Enter isn't what opens")
    # the focus goes back
    pg.goto(B + "/clients/1/budget"); pg.focus("#client-switch"); pg.keyboard.press("Enter"); pg.wait_for_selector("#modal-quick.show .quick-item")
    ok(pg.get_attribute("#quick-input", "aria-expanded") == "true" and re.fullmatch(r"\d+ results?", pg.text_content("[data-quick-status]")), "how many there are is read out")
    pg.keyboard.press("Escape"); pg.wait_for_selector("#modal-quick", state="hidden"); ok(pg.evaluate("document.activeElement.id") == "client-switch", "Esc puts the focus back on the client's name")
    pg.evaluate("document.body.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true }))")  # (as a browser's autofill does)
    # names are text
    pg.click(".app-search input"); pg.wait_for_selector("#modal-quick.show"); pg.keyboard.type("zq251 <img"); until(pg, "[...document.querySelectorAll('.quick-item')].some(e => e.textContent.includes('onerror'))")
    ok(pg.evaluate("!window.pwn && !document.querySelector('#quick-list img')"), "a name with HTML in it is shown as text")
    pg.keyboard.press("Escape"); pg.wait_for_selector("#modal-quick", state="hidden")
    # typing into the top box (reached with Tab) carries over
    pg.focus(".app-search input"); ok(pg.locator("#modal-quick.show").count() == 0, "tabbing into the search box opens nothing"); pg.keyboard.type("d"); pg.wait_for_selector("#modal-quick.show")
    ok(pg.input_value("#quick-input") == "d", "typing there opens it with what was typed"); pg.keyboard.press("Escape"); pg.wait_for_selector("#modal-quick", state="hidden")
    # an action's window
    pg.goto(B + "/clients/1/budget"); pg.keyboard.press("Control+k"); pg.wait_for_selector("#modal-quick.show .quick-item"); pg.keyboard.type("schedule"); until(pg, "document.querySelectorAll('.quick-item').length && document.querySelector('.quick-item').textContent.includes('Schedule meeting')"); pg.keyboard.press("Enter")
    pg.wait_for_selector("#modal-meeting.show"); ok(pg.locator("#modal-quick.show").count() == 0, "Schedule meeting opens its window, on its own")
    pg.keyboard.press("Control+k"); pg.wait_for_timeout(200); ok(pg.locator("#modal-quick.show").count() == 0, "Ctrl K doesn't open over another window")
    pg.goto(B + "/clients/1/roadmap?add=1"); pg.wait_for_selector("#modal-roadmap.show"); ok(True, "Add project opens the roadmap's form")
    # the switcher
    pg.goto(B + "/clients/1/budget"); pg.click("#client-switch"); pg.wait_for_selector("#modal-quick.show .quick-item"); ok("Open Budget for" in pg.inner_text("#quick-list"), "the client's name opens the switcher")
    pg.keyboard.type("zq251 100"); until(pg, "document.querySelectorAll('.quick-item').length === 1"); pg.click(".quick-item"); pg.wait_for_url(f"**/clients/{PID}/budget"); ok(True, "and picking a client opens the same page for it")
    # a failed answer says so
    pg.route("**/search/quick*", lambda r: r.fulfill(status=500, body="x")); pg.keyboard.press("Control+k"); until(pg, "document.querySelector('[data-quick-status]').textContent.includes('answer')"); ok(True, "a search that fails says so"); pg.unroute("**/search/quick*")
    # the bar stays, anchors land under it
    pg.goto(B + "/clients/1/devices"); pg.evaluate("scrollTo(0, 600)"); pg.wait_for_timeout(100)
    top = pg.evaluate("(() => { const h = document.querySelector('.app-header').getBoundingClientRect(); const e = document.elementFromPoint(700, h.top + 5); return [scrollY > 0, h.top, !!e.closest('.app-header')]; })()")
    ok(top == [True, 0, True], f"the top bar stays in view while scrolling, over the page: {top}")
    pg.goto(B + "/help#guide-search"); pg.wait_for_timeout(600); y = pg.evaluate("[document.querySelector('#guide-search').getBoundingClientRect().top, document.querySelector('.app-header').getBoundingClientRect().bottom]"); ok(y[0] >= y[1] - 1, f"an anchor lands below it: {y}")
    # the editor keeps Ctrl K
    q("insert into documents (client_id, title, category, kind, status, body_html, created_by) values (1, 'Zq251 policy', 'policy', 'page', 'draft', '<p>Some words</p>', 1)")
    pg.goto(B + f"/documents/{q('select max(id) i from documents')[0]['i']}"); pg.wait_for_selector(".ql-editor"); pg.click(".ql-editor"); pg.keyboard.press("Control+k"); pg.wait_for_timeout(200)
    ok(pg.locator("#modal-quick.show").count() == 0, "in the document editor Ctrl K is left to the editor")
    ok(not pg.js, f"no script errors: {pg.js}")
    for w in (1400, 1200, 1000, 800):
        pg.set_viewport_size({"width": w, "height": 800}); pg.goto(B + f"/clients/{XID}/budget")
        bar = pg.evaluate("(() => { const h = document.querySelector('.app-header').getBoundingClientRect(), kids = [...document.querySelectorAll('.app-header input, .app-header kbd, .app-header .user-menu, #client-switch, #client-actions')].map((e) => e.getBoundingClientRect()).filter((r) => r.width); return [h.height < 70, kids.every((r) => r.top >= 0 && r.bottom <= h.bottom + 1 && r.right <= innerWidth), document.documentElement.scrollWidth <= innerWidth]; })()")
        ok(bar == [True, True, True], f"the top bar is one line at {w}px, with a long client name: {bar}")
    # a phone
    pg = page(TECH, 390, 844); pg.goto(B + f"/clients/{XID}/budget")
    ok(pg.evaluate("document.documentElement.scrollWidth <= innerWidth") and pg.is_visible("#client-switch") and pg.is_visible(".app-header .user-menu"), "a phone's top bar fits, with a long client name")
    pg.click("a[data-quick-open='']"); pg.wait_for_selector("#modal-quick.show .quick-item"); ok("/search" not in pg.url, "the search icon opens it on a phone")
    br.close()

ms = min(ADMIN.get(B + "/search/quick?q=" + w).elapsed.total_seconds() for w in ("de", "la", "pc"))
ok(ms < 1, f"it answers quickly with over a thousand devices: {ms:.2f}s")
t = VIEWER.get(B + "/help").text
ok("Get around faster" in t and not errs(t), "Help: What's new")
ok("(2.51.0)" in open(ROOT + "/README.md").read() and tuple(map(int, open(ROOT + "/VERSION").read().strip().split("."))) >= (2, 51, 0), "README, and VERSION at 2.51.0 or later")
done()
