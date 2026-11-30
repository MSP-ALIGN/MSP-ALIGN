"""2.42.0 The reports say each thing once. Part 1, the QBR pack: the executive summary is the overview and the sections hold the detail.
Left out of the pack: the six-month table, the Need action now tile, the Where to focus line, the compliance tile when
the health headline shows that area, the assets Priorities table, the replacement chart while Roadmap or Budget is on,
and the roadmap's money tiles while Budget is on. Proposed projects point to Decisions needed; with an AI summary the
highlights become a one-line At a glance list. The standalone reports keep everything. Uses the seed's client 1;
everything it changes is put back.
Part 2, the other reports: the backup tables leave out what Needs attention lists, the asset report's Coming up (was
Priorities) leaves out what its tiles count, the roadmap timeline has no amounts, the security checks leave out passing
ones a tile shows, and the budget has no Average per month tile."""
from lib import *

tech = login("tech@example.com", TECH_PASSWORD)
C = 1


def pack(qs=""):
    r = tech.get(B + f"/clients/{C}/report/qbr" + qs)
    ok(r.status_code == 200 and not errs(r.text), f"pack{qs or ''} opens without errors")
    return r.text


def text(h):
    return re.sub(r"\s+", " ", H.unescape(re.sub(r"<[^>]+>", " ", h)))


def kpis(h):
    return re.findall(r'<div class="kpi-lbl">([^<]*)</div>', h.split("<h2>Executive summary</h2>", 1)[1].split("</section>")[0])


# ---- the default pack: costs on, every section on
h = pack()
t = text(h)
ok("Coming up in the next six months" not in t, "no six-month table in the summary (the roadmap timeline shows it)")
ok("Need action now" not in kpis(h) and "Devices healthy" in kpis(h), "no Need action now tile; Devices healthy stays")
ok("Where to focus" not in t, "no Where to focus line (the highlights say what to fix)")
ok("<h3>Priorities</h3>" not in h and "Replacement plan" not in t, "assets: no Priorities table and no replacement chart")
ok("Fleet at a glance" in t and "Devices needing attention" in t, "assets keep Fleet at a glance and Devices needing attention")
ok("Three-year plan" not in t and "Roadmap by quarter" in t and "Projects &amp; recommendations" in h, "roadmap: no money tiles (the budget has them), timeline and projects stay")
ok("Three-year outlook" in t and "Renewals and contract dates" in t, "the budget keeps the outlook and renewals")
num = re.search(r'<b>(\d\d)</b>Roadmap &amp; projects', h).group(1)
ok(f'<span class="sec-num">{num}</span><h2>Roadmap by quarter</h2>' in h, "the timeline carries the Roadmap section's number")
ok("<h3>Highlights</h3>" in h and "At a glance" not in t, "no AI summary: the highlights as cards")

# ---- the compliance tile only when the health headline doesn't show compliance
ok("Technology health" in t, "the seed's client has a health headline")
ok("Compliance" not in kpis(h) and "Active projects" in kpis(h), "with the headline showing compliance, no compliance tile; Active projects takes its place")
ok("Compliance" in kpis(pack("?s_health=0")), "without the headline, the compliance tile is back")
# an area the headline doesn't draw (weight 0) doesn't hide the tile either
oldw = q("select value from settings where name = 'health_weight_compliance'")
try:
    setting("health_weight_compliance", "0")
    ok("Compliance" in kpis(pack()), "compliance weighted 0 (no bar in the headline): the tile shows")
finally:
    if oldw:
        setting("health_weight_compliance", oldw[0]["value"])
    else:
        q("delete from settings where name = 'health_weight_compliance'")

# ---- money views come back when the section that repeats them is off
t = text(pack("?s_budget=0"))
ok("Three-year plan" in t and "Replacement plan" not in t, "Budget off: the roadmap's money tiles are back, the replacement chart still not (roadmap shows it)")
t = text(pack("?s_budget=0&s_roadmap=0"))
ok("Replacement plan" in t and "Coming up" not in t and "Priorities" not in t, "Budget and Roadmap off: the replacement chart is back; Coming up never in the pack")
t = text(pack("?costs=0"))
ok("Three-year plan" in t and "technology budget" not in t.lower().split("executive summary", 2)[-1], "costs off (no budget section): the roadmap's plan tiles show counts")

# ---- a proposed project points to Decisions needed instead of repeating its description
old = q("select status, description from roadmap_items where id = 30")[0]
LONG = "Zz242 why this firewall. " + "The current one is out of support and slows the office down. " * 6 + "Zz242 end."
q("update roadmap_items set status = 'proposed', description = %s where id = 30", LONG)
try:
    h = pack()
    t = text(h)
    dnum = re.search(r'<b>(\d\d)</b>Decisions &amp; next steps', h).group(1)
    proj = t.split("Projects & recommendations")[1].split("Decisions & next steps")[0]
    ok(f"Decision needed: see section {dnum}" in proj and "Zz242 why this firewall" not in proj, "roadmap: the proposed project points to Decisions needed, without its description")
    ok(t.count("Zz242 why this firewall") == 1 and "Zz242 end." in t.split("Decisions needed")[1], "...which is the one place its description shows, in full")
    r = tech.get(B + f"/clients/{C}/report/roadmap")
    ok("Decision needed: see section" not in r.text and "Zz242 why this firewall" in r.text, "the standalone roadmap report keeps the description")
finally:
    q("update roadmap_items set status = %s, description = %s where id = 30", old["status"], old["description"])

# ---- with an AI summary printed, the highlights become one line each
had = q("select body from qbr_summaries where client_id = %s", C)
q("replace into qbr_summaries (client_id, body, from_ai) values (%s, %s, 1)", C, "<p>Zz242 the quarter in short.</p>")
try:
    h = pack()
    t = text(h)
    ok("Zz242 the quarter in short." in t and "At a glance" in t and '<ul class="glance">' in h and "<h3>Highlights</h3>" not in h, "AI summary: highlights as an At a glance list")
    li = re.findall(r'<li class="t-(\w+)">', h.split('<ul class="glance">')[1].split("</ul>")[0])
    ok(0 < len(li) <= 8 and set(li) <= {"bad", "warn", "ok", "info"}, f"one line per highlight, with its tone ({len(li)})")
    h = pack("?ai_summary=0")
    ok("<h3>Highlights</h3>" in h and "At a glance" not in text(h), "summary switched off: the cards are back")
finally:
    if had:
        q("update qbr_summaries set body = %s where client_id = %s", had[0]["body"], C)
    else:
        q("delete from qbr_summaries where client_id = %s", C)

# ---- the client portal's pack: the money views follow what the user may see
PW = "Quartz-Lantern-Field-242"; SEC = "KRUGKIDROVUWG2ZAMJZG653OEBTG66BA"
def portal_user(email, **perms):
    q("delete from portal_users where email = %s", email)
    p = {"can_roadmap": 0, "can_budget": 0, "can_devices": 0, "can_documents": 0, "can_approve": 0, "can_contacts": 0, "can_submit": 0, **perms}
    php(f'Align\\DB::insert("portal_users", ["client_id"=>{C},"email"=>"{email}","name"=>"Pat Portal","password_hash"=>Align\\Security::hashPassword("{PW}"),"is_active"=>1,'
        + ",".join(f'"{k}"=>{v}' for k, v in p.items()) + f',"totp_enabled"=>1,"totp_secret_enc"=>Align\\Crypto::encrypt("{SEC}"),"password_changed_at"=>date("Y-m-d H:i:s")]);')
    ps = requests.Session()
    r = ps.post(B + "/portal/login", data={"_csrf": csrf(ps, "/portal/login"), "email": email, "password": PW})
    if r.url.endswith("/portal/login/2fa"):
        ps.post(B + "/portal/login/2fa", data={"_csrf": csrf(ps, "/portal/login/2fa"), "code": totp(SEC)})
    q("delete from login_attempts")
    return ps
try:
    r = portal_user("road@qbr242.example", can_roadmap=1).get(B + "/portal/report/qbr")
    t = text(r.text)
    ok(r.status_code == 200 and not errs(r.text) and "Roadmap by quarter" in t and "Three-year plan" in t, "portal, roadmap without budget: the three-year plan shows (no budget section repeats it)")
    r = portal_user("both@qbr242.example", can_roadmap=1, can_budget=1).get(B + "/portal/report/qbr")
    t = text(r.text)
    ok(r.status_code == 200 and "Three-year outlook" in t and "Three-year plan" not in t, "portal, roadmap and budget: the budget holds the money")
finally:
    q("delete from portal_users where email like '%%@qbr242.example'")

# ==== Part 2: the other reports
# ---- asset report: Coming up lists only what the tiles don't count
h = tech.get(B + f"/clients/{C}/report/assets").text
t = text(h)
ok("Replacement plan" in t and "Fleet at a glance" in t and "Priorities" not in t, "the asset report keeps its replacement plan; no Priorities table")
cu = text(h.split("<h3>Coming up</h3>")[1].split("</table>")[0]) if "<h3>Coming up</h3>" in h else ""
ok("Reach end of life within 12 months" in cu, "Coming up lists what reaches end of life within a year")
ok(cu and all(x not in cu for x in ("Past end of life", "Unsupported operating system", "Out of warranty", "Warranty expiring soon")), "...but none of what the tiles count")

# ---- roadmap report: the timeline says what and when; amounts are in the plan tiles and the projects table
t = text(tech.get(B + f"/clients/{C}/report/roadmap").text)
ok("Three-year plan" in t and "Roadmap by quarter" in t, "the roadmap report keeps its three-year plan and timeline")
tl = t.split("Roadmap by quarter")[1].split("Projects & recommendations")[0]
rh = tech.get(B + f"/clients/{C}/report/roadmap").text
ok("Replace " in tl and "$" not in tl and 'class="tl-c"' not in rh, "the timeline has no amounts")
ok("$" in t.split("Three-year plan")[1].split("Roadmap by quarter")[0] and "$" in t.split("Projects & recommendations")[1], "...the plan tiles and the projects table still do")

# ---- budget: no Average per month tile; the outlook's Per month row has it
t = text(tech.get(B + f"/clients/{C}/report/budget").text)
ok("Average per month" not in t and "Per month" in t and "Recurring monthly" in t, "budget: no Average per month tile, the outlook keeps Per month")

# ---- backup report: a job or machine under Needs attention isn't listed again in the tables below
h = tech.get(B + f"/clients/{C}/report/backup").text
names = lambda seg: set(H.unescape(x) for x in re.findall(r'<span class="name">([^<]+)</span>', seg))
na = h.split("<h3>Needs attention</h3>")[1].split("<h3>")[0] if "<h3>Needs attention</h3>" in h else ""
jobs = h.split("<h3>Backup jobs</h3>")[1].split("<h3>")[0] if "<h3>Backup jobs</h3>" in h else ""
mach = h.split("<h3>Protected machines</h3>")[1].split("<h3>")[0] if "<h3>Protected machines</h3>" in h else ""
ok(names(na) and names(jobs) and names(mach), f"the seed's backup report lists items under Needs attention ({len(names(na))}), jobs ({len(names(jobs))}) and machines ({len(names(mach))})")
ok(not (names(na) & (names(jobs) | names(mach))), "nothing under Needs attention is listed again below: " + ", ".join(sorted(names(na) & (names(jobs) | names(mach))))[:200])
ok("listed under Needs attention above" in text(jobs + mach), "...the tables say how many are above")
alljobs = set(json.loads(php("echo json_encode(array_column(Align\\Reports\\ReportData::backup(1)['jobs'], 'name'));").stdout or "[]"))
ok(alljobs and alljobs <= (names(na) | names(jobs)), f"every one of the client's {len(alljobs)} jobs is still in the report, once")
r = tech.get(B + f"/clients/{C}/report/backup?details=1&machines=1")
ok(r.status_code == 200 and not errs(r.text), "the backup report with every option opens")

# ---- security: a passing check its tile already shows gets no row; a failing one keeps its row
def security(training_ok, phishing_ok):
    code = (
        "$s = ['huntress' => null, 'dnsfilter' => null, 'incidents90' => [],"
        " 'training' => ['completed' => 18, 'learners' => 20], 'phishing' => ['clicked' => 1, 'sent' => 50],"
        " 'checks' => [Align\\Sat\\Sat::CHECKS['sat_training'] => ['" + ("pass" if training_ok else "fail") + "', 'Zz242 training detail'],"
        " Align\\Sat\\Sat::CHECKS['sat_phishing'] => ['" + ("pass" if phishing_ok else "fail") + "', 'Zz242 phishing detail'],"
        " 'Zz242 other check' => ['pass', 'Zz242 other detail']]];"
        " echo Align\\View::fetch('reports/sections/security', ['s' => $s, 'num' => '07']);")
    return php(code).stdout
t = text(security(True, False))
ok("Training completed" in t and "Phishing click rate" in t, "security: the training and phishing tiles show")
ok("Zz242 training detail" not in t and "Zz242 phishing detail" in t and "Zz242 other detail" in t, "a passing tiled check has no row; a failing one and an untiled one do")
ok("2 of 3 checks passing" in t, "the heading still counts every check")

done()
