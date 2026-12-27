"""2.55.0 Shorter menus. A client's six areas: the pages in each, the one you're in open, badges on a closed one, roles,
every page still reachable and marked; Settings' side list in four groups, on every Settings page; Search settings: every
entry leads to a field that's there; Find anything lists them (admins only); in a browser: opening one area at a time,
the keyboard, searching, the mark, the same page, a phone."""
import atexit, json
from lib import *
from playwright.sync_api import sync_playwright

ADMIN = login("admin@example.com", "LongPassword123!"); TECH = login("tech@example.com", TECH_PASSWORD); VIEWER = login("viewer@example.com", "ViewerPassword123!")
get = lambda s, p: s.get(B + p).text
side = lambda t: t.split('class="app-sidebar')[1].split("</aside>")[0]
C = 1

# ---- a client's menu
def areas(t):
    out = {}
    for m in re.finditer(r'<li class="nav-item nav-area([^"]*)" data-area="(\w+)">(.*?)</ul>', side(t), re.S): out[m[2]] = (m[1], re.findall(r'<a href="([^"]+)" class="nav-link', m[3]), m[3])
    return out
t = get(ADMIN, f"/clients/{C}"); a = areas(t); ok(list(a) == ["it", "plan", "compliance", "meetings", "setup"] and not errs(t), f"five areas that open, after Overview: {list(a)}")
ok(not any("menu-open" in v[0] for v in a.values()) and re.search(r'href="/clients/1" class="nav-link active" aria-current="page"', side(t)), "on the Overview none is open, and Overview is the current one")
p = lambda x: f"/clients/{C}/{x}"
ok(a["it"][1][:5] == [p(x) for x in ("contacts", "devices", "licenses", "vendors", "closet")] and a["plan"][1] == [p(x) for x in ("roadmap", "budget", "alignment")] and a["compliance"][1] == [p("compliance"), p("documents")] and a["meetings"][1] == [p(x) for x in ("meetings", "changes", "reports")] and a["setup"][1] == [p(x) for x in ("connectors", "portal", "onboarding")], "each has its pages")
every = [h for v in a.values() for h in v[1]]; ok(len(every) == len(set(every)) >= 15, f"every page once: {len(every)}")
for name, v in a.items():
    for h in v[1]:
        r = ADMIN.get(B + h); x = areas(r.text); opened = [k for k in x if "menu-open" in x[k][0]]
        ok(r.status_code == 200 and opened == [name] and f'<a href="{h}" class="nav-link active" aria-current="page">' in side(r.text) and side(r.text).count('aria-expanded="true"') == 1, f"{h}: its area is open and it's the current page")
v = areas(get(VIEWER, f"/clients/{C}")); ok(list(v) == ["it", "plan", "compliance", "meetings"], "viewers have no Setup")
was = q("select * from client_onboardings where client_id=%s", C)
if not was:
    q("insert into client_onboardings (client_id) values (%s)", C); atexit.register(lambda: q("delete from client_onboardings where client_id=%s", C))
else:
    q("update client_onboardings set completed_at=null where client_id=%s", C); atexit.register(lambda: q("update client_onboardings set completed_at=%s where client_id=%s", was[0]["completed_at"], C))
t = get(TECH, f"/clients/{C}"); s_ = areas(t)["setup"][2]; ok("nav-area-badge" in s_.split("</button>")[0] and "onboarding under way" in s_.split("</button>")[0], "an onboarding under way shows on Setup while it's closed")
t = side(get(VIEWER, f"/clients/{C}")); ok(f'href="/clients/{C}/onboarding"' in t.split('data-area="it"')[0], "and viewers still get it on its own")
ok("nav-area" not in side(get(ADMIN, "/")) and 'class="nav-header">CLIENTS' in side(get(ADMIN, "/")), "the main menu is as it was")

# ---- Settings' side list
PAGES = json.loads(php("echo json_encode(array_map(fn($s) => $s[0], Align\\Workflow\\Menu::SETTINGS));").stdout); G = json.loads(php("echo json_encode(Align\\Workflow\\Menu::SETTINGS_GROUPS);").stdout)
ok(sorted(k for g in G.values() for k in g) == sorted(PAGES), "every Settings page is in one group")
html = {}
for k, h in PAGES.items():
    r = ADMIN.get(B + h); html[k] = r.text; nav = r.text.split('class="settings-nav"')[1].split("</nav>")[0]
    ok(r.status_code == 200 and not errs(r.text) and all(f'href="{x}"' in nav for x in PAGES.values()) and re.findall(r'class="nav-link active" href="([^"]+)" aria-current="page"', nav) == [h], f"{h}: the side list, with it as the current page")
ok("settings-nav" in get(ADMIN, "/settings/notifications/log") and all(s.get(B + "/settings", allow_redirects=False).status_code == 403 for s in (TECH, VIEWER)), "sub-pages have it too; it's for admins")

# ---- every entry of the search is really there
ALL = json.loads(php("echo json_encode(Align\\Workflow\\SettingsFind::all());").stdout); MAY = {"restore", "key", "mail_teams_links", "mail_meeting_mode", "mail_meeting_organizer", "sso-enabled", "sso-bg"}  # depend on what's set up
gone = [(pg_, f) for pg_, f, *_ in ALL if f'name="{f}"' not in html[pg_] and f'id="{f}"' not in html[pg_]]
ok([g for g in gone if g[1] not in MAY] == [], f"every setting listed is on its page: {gone}")
ok(len(ALL) > 70 and len({(x[0], x[1]) for x in ALL}) == len(ALL) and all(x[4] == PAGES[x[0]] + "#find=" + x[1] for x in ALL), f"{len(ALL)} settings, each once, with its page's address")
known = {x[1] for x in ALL}
fields = {n for k in ("general", "planning", "checks", "branding", "notifications") for n in re.findall(r'name="([a-z0-9_]+)"', html[k].split('class="app-content"')[1].split('class="app-footer')[0]) if not n.startswith("_") and not n.endswith("_present")}
skip = {"feedback_enabled", "class", "icon", "name", "is_virtual"} | {n for n in fields if n in ("action", "favicon_url")}
modal = set(re.findall(r'name="([a-z0-9_]+)"', html["general"].split('id="modal-meeting"')[1].split("</form>")[0])) if 'id="modal-meeting"' in html["general"] else set()
ok(fields - known - skip - modal == set(), f"no setting on General, Planning or Health & checks or Branding or Notifications is missing from the search: {sorted(fields - known - skip - modal)}")
fnd = lambda s, w: [(g["label"], i["label"], i.get("href")) for g in s.get(B + "/search/quick", params={"q": w}, headers={"Accept": "application/json"}).json()["groups"] for i in g["items"]]
ok(("Settings", "Time zone", "/settings#find=timezone") in fnd(ADMIN, "time zone") and any(x[1] == "Phishing click rate limit" for x in fnd(ADMIN, "phishing")), "Find anything finds single settings")
ok(not any(x[0] == "Settings" for s in (TECH, VIEWER) for x in fnd(s, "time zone")), "for admins only")
ok(any(x[2] == f"/clients/{C}/budget" for g in [ADMIN.get(B + "/search/quick", params={"q": "budget", "client": C}, headers={"Accept": "application/json"}).json()["groups"]] for y in g for x in [(0, 0, i.get("href")) for i in y["items"]]), "and a client's pages, as before")

# ---- in a browser
with sync_playwright() as pw:
    br = pw.chromium.launch()
    def ctx(s, w=1400, h=900):
        c = br.new_context(viewport={"width": w, "height": h}); c.add_cookies([{"name": x.name, "value": x.value, "url": B} for x in s.cookies]); p = c.new_page(); p.js = []; p.on("pageerror", lambda e: p.js.append(str(e))); return p
    pg = ctx(ADMIN); A = lambda k: pg.locator(f"[data-area={k}] > ul"); BT = lambda k: pg.locator(f"[data-area={k}] > button")
    pg.goto(B + f"/clients/{C}/devices"); ok(A("it").is_visible() and A("plan").is_hidden(), "only the area you're in is open")
    BT("plan").click(); pg.wait_for_timeout(500); ok(A("plan").is_visible() and A("it").is_hidden() and BT("plan").get_attribute("aria-expanded") == "true" and BT("it").get_attribute("aria-expanded") == "false", "opening another closes it")
    BT("plan").click(); pg.wait_for_timeout(500); ok(A("plan").is_hidden(), "and pressing it again closes it"); BT("meetings").focus(); pg.keyboard.press("Enter"); pg.wait_for_timeout(500); ok(A("meetings").is_visible(), "Enter opens one"); pg.keyboard.press("Tab"); pg.keyboard.press("Tab"); pg.keyboard.press("Tab"); pg.keyboard.press("Enter"); pg.wait_for_url("**/reports"); ok(A("meetings").is_visible(), "Tab and Enter go to a page in it")
    cut = pg.evaluate("[...document.querySelectorAll('.nav-area > button')].filter(b => { const r = document.createRange(); r.selectNodeContents(b.querySelector('p').firstChild); return r.getBoundingClientRect().right > b.querySelector('.nav-arrow').getBoundingClientRect().left || b.scrollWidth > b.clientWidth; }).map(b => b.textContent.trim())"); ok(cut == [], f"no area's name is cut off or under its arrow: {cut}"); ok(BT("setup").locator(".nav-area-badge").is_visible(), "the badge on a closed area"); BT("setup").click(); pg.wait_for_timeout(500); ok(BT("setup").locator(".nav-area-badge").is_hidden(), "is on the page itself once it's open")
    h = pg.evaluate("document.querySelector('.sidebar-menu').scrollHeight"); ok(h < 700, f"the whole menu fits a laptop: {h}px")
    pg.goto(B + "/settings"); I = ".settings-find input"; pg.fill(I, "PHISH click"); ok(pg.locator("#settings-found li:visible").count() == 1 and pg.inner_text("[data-settings-count]") == "1 setting", "typing narrows the settings, any order, any case")
    pg.keyboard.press("Enter"); pg.wait_for_url("**/settings/checks#find=sat_click_max"); pg.wait_for_selector(".found-setting"); ok(pg.evaluate("document.activeElement.name") == "sat_click_max" and pg.evaluate("(() => { const r = document.activeElement.getBoundingClientRect(); return r.top > 50 && r.bottom < innerHeight; })()"), "Enter opens its page, on the field, in view")
    pg.fill(I, "healthy"); pg.keyboard.press("ArrowDown"); pg.keyboard.press("Enter"); pg.wait_for_timeout(300); ok(pg.evaluate("document.activeElement.name") == "health_good" and pg.locator("#settings-found").is_hidden() and pg.locator(".found-setting").count() == 1, "one on the same page is found without a reload")
    pg.fill(I, "zzz"); ok(pg.locator("[data-settings-none]").is_visible(), "nothing by that name says so"); pg.keyboard.press("Escape"); ok(pg.input_value(I) == "" and pg.locator("#settings-found").is_hidden(), "Esc clears it")
    pg.keyboard.press("Control+k"); pg.wait_for_selector("#modal-quick.show"); pg.wait_for_timeout(300); pg.keyboard.type("backup overdue after"); pg.wait_for_timeout(600); pg.keyboard.press("Enter"); pg.wait_for_selector("#modal-quick", state="hidden"); pg.wait_for_timeout(600); ok(pg.evaluate("document.activeElement.name") == "backup_stale_hours", "from Ctrl K on the same page, the window closes and it's there")
    pg.goto(B + "/settings#find=nothing-like-it"); ok(pg.locator(".found-setting").count() == 0, "an unknown name does nothing"); pg.goto(B + "/settings/notifications#find=on-backup_failed"); pg.wait_for_selector(".found-setting"); ok(True, "an email by its name")
    pg.goto(B + "/settings/planning#find=asset-types"); pg.wait_for_selector("#asset-types.found-setting"); ok(True, "a card by its id")
    nav, body = pg.locator(".settings-nav").bounding_box(), pg.locator("#asset-types").bounding_box(); ok(nav["x"] + nav["width"] <= body["x"], "the list is beside the page")
    for k, h in PAGES.items():
        pg.goto(B + h); w = pg.evaluate("document.documentElement.scrollWidth - innerWidth"); ok(w <= 0, f"{h} fits a 1400px window: {w}")
    pg.goto(B + "/settings/planning"); pg.mouse.wheel(0, 700); pg.wait_for_timeout(400); y = pg.locator(".settings-nav").bounding_box()["y"]; ok(50 < y < 110, f"the list stays in view as you scroll: {y}")
    # a message printed by a page stays beside the list
    y0 = pg.evaluate("(() => { scrollTo(0, 0); const n = document.querySelector('.settings-nav'), a = document.createElement('div'); a.className = 'alert alert-warning'; a.textContent = 'x'; n.after(a); return [a.getBoundingClientRect().top - n.getBoundingClientRect().top, a.getBoundingClientRect().left - n.getBoundingClientRect().right]; })()"); ok(y0[0] < 60 and y0[1] > 0, f"a page's own message is beside the list, not under it: {y0}")
    pg.goto(B + "/settings/branding#find=brand_sidebar"); pg.wait_for_selector(".found-setting"); b_ = pg.locator(".found-setting").bounding_box(); ok(b_["width"] > 100, "a choice of pictures is marked as a whole"); pg.fill(".settings-find input", "lifespan server"); ok(pg.locator("#settings-found li:visible").count() == 1, "each kind of device has its own")
    pg.evaluate("document.querySelector('#logo-only').closest('.form-check').classList.add('d-none')"); pg.evaluate("location.hash = '#find=brand_logo_only'"); pg.wait_for_timeout(300); ok("isn’t used" in pg.inner_text("[data-settings-count]"), "one that's hidden just now says why")
    pg.set_viewport_size({"width": 1200, "height": 800})
    for k, h in PAGES.items():
        pg.goto(B + h); w = pg.evaluate("document.documentElement.scrollWidth - innerWidth"); ok(w <= 0, f"{h} fits 1200px: {w}")
    ok(not pg.js, f"no script errors: {pg.js}")
    pg = ctx(ADMIN, 390, 844)
    for h in ("/settings", "/settings/notifications", "/settings/system"): pg.goto(B + h); w = pg.evaluate("document.documentElement.scrollWidth - innerWidth"); ok(w <= 0, f"{h} fits a phone: {w}")
    ok(pg.locator("#settings-pages").is_hidden(), "on a phone the list is folded"); pg.click("[data-bs-target='#settings-pages']"); pg.wait_for_timeout(500); pg.click("#settings-pages a[href='/settings/branding']"); pg.wait_for_url("**/branding"); ok(True, "and opens as a menu")
    pg.goto(B + f"/clients/{C}/budget"); pg.click("[data-lte-toggle=sidebar]"); pg.wait_for_timeout(500); ok(A("plan").is_visible() and A("it").is_hidden(), "a client's menu is the same on a phone"); BT("it").click(); pg.wait_for_timeout(500); pg.click(f".app-sidebar a[href='/clients/{C}/licenses']"); pg.wait_for_url("**/licenses"); ok(not pg.js, "and works there")
    br.close()
t = get(TECH, "/help"); ok("Shorter menus" in t and not errs(t), "Help")
ok("(2.55.0)" in open(ROOT + "/README.md").read() and tuple(map(int, open(ROOT + "/VERSION").read().strip().split("."))) >= (2, 55, 0), "README, and VERSION at 2.55.0 or later")
done()
