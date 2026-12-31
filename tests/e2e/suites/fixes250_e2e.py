"""2.50.0 Fixes from the screen review: on a phone Needs attention names each client; the calendar shows the company's
times wherever the browser is (month view, the week view's "now" and headers, and an Outlook event's details); list
filters aren't a full row each on a computer; Since last QBR fits a phone; the compliance score sits beside its thin bar;
a completed meeting isn't "prepared for"; counts read as words ("1 change", not "1 change(s)"); the demo's prep meetings
come before the review they're for. (Readable yellow text: contrast_e2e, which now measures every word.)"""
import atexit, datetime, json, pymysql
from lib import *
from playwright.sync_api import sync_playwright

s = login("admin@example.com", "LongPassword123!")
tz = php("echo date_default_timezone_get();").stdout.strip()
day = php("echo date('Y-m-d', strtotime('+1 day'));").stdout.strip()  # (the month view shows the days around the month too)
q("insert into clients (name, source) values ('Fx250 Clinic', 'manual')")
CID = q("select id from clients where name='Fx250 Clinic'")[0]["id"]  # its own client: no other suite's events on the day
MADE = []
def cleanup():
    for i in MADE: q("delete from meetings where id=%s", i)
    q("delete from clients where id=%s", CID)
    if DEMO: php("Align\\Demo\\Demo::remove();", env=FENV)
    php("Align\\Settings::set('date_format', null);") if OLD_FMT is None else setting("date_format", OLD_FMT)
DEMO = False
FENV = dict(ENV, ALIGN_CONFIG=FRESH_CONFIG)
OLD_FMT = (q("select value from settings where name='date_format'") or [{"value": None}])[0]["value"]
atexit.register(cleanup)
def meeting(title, status, start, end):
    q("insert into meetings (uid, client_id, title, type, status, starts_at, ends_at) values (%s,%s,%s,'qbr',%s,%s,%s)", "fx250-" + title, CID, title, status, start, end)
    MADE.append(q("select id from meetings where uid=%s", "fx250-" + title)[0]["id"])
    return MADE[-1]
sched = meeting("Fx250 review", "scheduled", day + " 10:00:00", day + " 11:00:00")
done_m = meeting("Fx250 finished", "completed", "2026-01-06 10:00:00", "2026-01-06 11:00:00")

past_m = meeting("Fx250 past", "scheduled", "2026-01-05 10:00:00", "2026-01-05 11:00:00")
cancelled = meeting("Fx250 cancelled", "cancelled", day + " 15:00:00", day + " 16:00:00")

# ---- a finished meeting isn't prepared for, but keeps its reports
t = s.get(B + f"/meetings/{done_m}").text
ok("Prepare for this meeting" not in t and "Talking points" not in t and "/report/qbr" in t and "</i>Reports</h3>" in t and not errs(t), "a completed meeting has its reports, not Prepare for this meeting")
t = s.get(B + f"/meetings/{sched}").text
ok("Prepare for this meeting" in t and "Talking points" in t and "Bring these reports" in t, "one still to come has the preparation")

for i, what in ((past_m, "one that's over but still open"), (cancelled, "a cancelled one")):
    ok("Prepare for this meeting" not in s.get(B + f"/meetings/{i}").text, f"{what} isn't prepared for")

# ---- words
bad = [p for p in ("/", "/clients/1/roadmap", "/clients/2/roadmap", "/mapping", "/compliance", "/clients/1/compliance") if re.search(r"\b(client|item|device|change|control)\(s\)|\b1 (warranties|licenses|clients|devices|assets|controls)\b|\b1</?b?>? warranty expire<", s.get(B + p).text)]
ok(not bad, f"no client(s) or 1 warranties on the main pages: {bad}")
src = open(ROOT + "/views/roadmap/show.php").read()
ok("expire<?= count($q['warranty']) > 1 ? '' : 's' ?>" in src, "1 warranty expires, 2 warranties expire")

# ---- the compliance score is text beside the bar
t = s.get(B + "/clients/1").text
ok(not re.search(r'progress-bar[^>]*>\s*\d+%', t), "no percentage squeezed into a thin bar on the overview")

# ---- the demo: each prep is on a weekday before its review
DEMO = php("echo Align\\Demo\\Demo::loaded() ? 1 : 0;", env=FENV).stdout.strip() != "1"  # (the fresh install goes back to empty after)
r = php("if (!Align\\Demo\\Demo::loaded()) Align\\Demo\\Demo::load((int) Align\\DB::value('SELECT id FROM users ORDER BY id LIMIT 1'));", env=FENV)
fdb = pymysql.connect(unix_socket=SOCKET, user="root", database=DB_FRESH, autocommit=True, cursorclass=pymysql.cursors.DictCursor)
with fdb.cursor() as c:
    c.execute("select p.starts_at p, r.starts_at r from meetings p join meetings r on r.client_id=p.client_id and r.status='scheduled' and r.type<>'internal' join clients c on c.id=p.client_id and c.is_demo=1 where p.title like 'Prep:%'")
    rows = c.fetchall()
ok(len(rows) >= 4 and all(x["p"].date() < x["r"].date() and x["p"].weekday() < 5 for x in rows), f"demo prep meetings are on a weekday before the review: {[(str(x['p']), str(x['r'])) for x in rows]} {r.stderr[:200]}")

with sync_playwright() as pw:
    br = pw.chromium.launch()
    def ctx(w, h, zone):
        c = br.new_context(viewport={"width": w, "height": h}, timezone_id=zone)
        c.add_cookies([{"name": k.name, "value": k.value, "url": B} for k in s.cookies])
        return c.new_page()
    # ---- the calendar, from browsers on both sides of the company's time zone
    for zone in ("Asia/Tokyo", "America/New_York", "UTC"):
        pg = ctx(1400, 1000, zone); pg.goto(B + f"/calendar?client={CID}"); pg.wait_for_selector(".fc-event")
        ev = pg.locator(f".fc-daygrid-day[data-date='{day}'] .fc-event", has_text="Fx250 review")
        ok(ev.count() == 1 and "10:00am" in ev.inner_text().replace(" ", ""), f"{zone}: the 10:00 am meeting is on its day at 10:00 am: {ev.all_inner_texts()}")
        if zone == "Asia/Tokyo":
            ok(tz.replace("_", " ") in pg.inner_text("#calendar-timezone"), "the page names the time zone")
            pg.click(".fc-timeGridWeek-button"); pg.wait_for_selector(".fc-timegrid-now-indicator-arrow, .fc-timegrid-now-indicator-line", state="attached")
            now = php("echo date('Y-m-d');").stdout.strip()
            ok(pg.locator(f".fc-day-today[data-date='{now}']").count() >= 1, f"today is the company's today ({now}), not Tokyo's")
            # the now line is at the company's time: the slot it's drawn in, against the server's clock (an hour's leeway)
            at = pg.evaluate("(() => { const y = document.querySelector('.fc-timegrid-now-indicator-line').getBoundingClientRect().top; const s = [...document.querySelectorAll('.fc-timegrid-slot-lane[data-time]')].filter(e => e.getBoundingClientRect().top <= y + 1).pop(); return s.dataset.time; })()")
            hm = php("echo date('H:i');").stdout.strip(); mins = lambda x: int(x[:2]) * 60 + int(x[3:5])
            ok(abs(mins(at) - mins(hm)) <= 60 or abs(mins(at) - mins(hm)) >= 1380, f"the now line is at the company's time ({hm}): {at}")
            # an Outlook event's details use the same clock (its data comes with the event)
            pg.route("**/calendar/events*", lambda rt: rt.fulfill(json=[{"id": "o1", "title": "Ol", "start": now + "T09:30:00-08:00", "end": now + "T10:00:00-08:00", "extendedProps": {"outlook": {"subject": "Ol", "person": "P"}}}]))
            pg.reload(); pg.wait_for_selector(".fc-event"); pg.click(".fc-event"); pg.wait_for_selector("#modal-outlook-event.show")
            w = pg.inner_text("[data-oe=when]")
            ok("9:30" in w and "10:00" in w, f"an Outlook event's details show the same time as the calendar: {w}")
        pg.context.close()
    setting("date_format", "dmy")
    pg = ctx(1400, 1000, "Asia/Tokyo"); pg.goto(B + "/calendar"); pg.wait_for_selector(".fc-event"); pg.click(".fc-timeGridWeek-button"); pg.wait_for_selector(".fc-col-header-cell")
    heads = pg.evaluate("[...document.querySelectorAll('.fc-col-header-cell')].map(e => [e.dataset.date, e.innerText.trim()])")
    ok(all(int(h[1].split()[-1].split("/")[0]) == int(h[0][8:]) for h in heads if "/" in h[1]) and len(heads) == 7, f"day-first week headers name the right day: {heads[:2]}")
    # ---- widths
    pg.goto(B + "/documents")
    w = pg.evaluate("[...document.querySelectorAll('.list-toolbar form .form-select')].map(e => Math.round(e.getBoundingClientRect().width))")
    ok(len(w) == 4 and max(w) < 400, f"the Documents filters (four since 2.58.0) fit their choices: {w}")
    pg.goto(B + "/clients/1/compliance"); w = pg.evaluate("(document.querySelector('select[name=framework_id]') || {offsetWidth: 0}).offsetWidth")
    ok(w < 400, f"so does Add framework: {w}")
    pg.context.close()
    # ---- a phone
    pg = ctx(390, 844, "UTC"); pg.goto(B + "/")
    n = pg.evaluate("[...document.querySelectorAll('.att-client')].filter(e => e.innerText.trim() && e.closest('li').offsetHeight).map(e => { const r = e.getBoundingClientRect(), t = e.closest('li').querySelector('.att-title').getBoundingClientRect(); return [e.offsetHeight > 0, r.top >= t.bottom - 1, r.right <= innerWidth]; })")
    ok(len(n) > 0 and all(all(x) for x in n), f"on a phone Needs attention shows each client under the item ({len(n)})")
    for p in ("/", "/clients/1/changes", "/documents", "/calendar"):
        pg.goto(B + p); o = pg.evaluate("document.documentElement.scrollWidth - innerWidth"); ok(o <= 0, f"{p} fits a phone's width ({o})")
    br.close()

t = s.get(B + "/help").text
ok("Easier to read and to trust" in t and not errs(t), "Help: What's new")
ok("(2.50.0)" in open(ROOT + "/README.md").read() and tuple(map(int, open(ROOT + "/VERSION").read().strip().split("."))) >= (2, 50, 0), "README, and VERSION at 2.50.0 or later")
done()
