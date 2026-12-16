"""2.48.0 Retired in the PSA, still in the RMM. An RMM device whose ITFlow asset is marked Retired, archived or deleted
is recorded (devices.psa_retired_at, psa_retired_why) and never pushed back to Deployed, keeps counting, and is listed
under the new tile and view on Devices & assets. Its page answers it: Retire in Align, Exclude, or It's still in use
(marks the asset Deployed again; only while linked and two-way sync is on). The asset made active in ITFlow clears it.
RMM devices can be retired from Edit: the asset is marked Retired, an RMM sync keeps the device retired while the RMM
still returns it (its page says Still in NinjaOne), Restore marks the asset Deployed, and ITFlow making the asset
active again restores it. A device saved before 2.48.0 with a retired asset (baseline Retired, nothing pending) is
recorded, not pushed. Align only clears it; viewers can't answer; the migration runs twice safely."""
import json, os, re, subprocess, datetime, atexit
from lib import *

ADMIN = login("admin@example.com", "LongPassword123!")
TECH = login("tech@example.com", TECH_PASSWORD)
VIEWER = login("viewer@example.com", "ViewerPassword123!")
LOG = "/tmp/itflow-updates.log"
STATE = "/tmp/itflow-mock-state.json"
now = lambda: datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")


def poll():
    return subprocess.run(["php", ALIGN, "psa:poll"], env=ENV, capture_output=True, text=True)


def mock_edit(aid, fields):
    requests.post(M + "/mock/itflow-edit", json={"asset_id": int(aid), "fields": fields, "at": now()})


def log_size():
    return os.path.getsize(LOG) if os.path.exists(LOG) else 0


def pushed(aid, since):
    """Statuses Align sent for one asset since a log position."""
    if not os.path.exists(LOG):
        return []
    with open(LOG) as f:
        f.seek(since)
        rows = [json.loads(l) for l in f if l.strip().startswith("{")]
    return [r.get("asset_status") for r in rows if str(r.get("asset_id")) == str(aid) and "asset_status" in r]


def dev(i):
    return q("select d.*, o.excluded from devices d left join device_overrides o on o.device_id=d.id where d.id=%s", i)[0]


def post(s, i, do):
    return s.post(B + f"/devices/{i}/psa-retired", data={"_csrf": csrf(s, f"/devices/{i}"), "do": do})


_names = ("psa_two_way",)
_saved = q("select * from settings where name in %s", _names)
setting("psa_two_way", "1")
poll(); poll()  # settle whatever earlier suites left

# RMM devices belong to a client through its RMM organization link (client_links), not devices.client_id
C = q("""select d.id, d.psa_asset_id aid, coalesce(d.client_id, cl.client_id) client_id, d.retired_at, d.removed_at, d.psa_sync, d.psa_asset_id, o.excluded, o.device_id o_row
    from devices d left join device_overrides o on o.device_id = d.id
    join client_links cl on cl.provider = d.rmm_provider and cl.external_id = d.rmm_org_id
    join clients c on c.id = cl.client_id and c.is_archived = 0 and c.planning_excluded = 0
    where d.source = 'rmm' and d.psa_asset_id is not null and d.removed_at is null and d.retired_at is null and d.psa_sync = 1
      and coalesce(o.excluded, 0) = 0 and coalesce(d.is_spare, 0) = 0 order by d.id limit 7""")
ok(len(C) == 7, f"seven linked RMM devices to work with ({len(C)})")
A, Bx, Cx, D, E, F, G = C
ids = [r["id"] for r in C]


def cleanup():
    st = json.load(open(STATE)) if os.path.exists(STATE) else {}
    for r in C:
        u = st.get("updates", {}).get(str(int(r["aid"])), {})
        for k in ("asset_status", "asset_archived_at"):
            u.pop(k, None)
        st["deleted"] = [x for x in st.get("deleted", []) if x != int(r["aid"])]
    if st:
        json.dump(st, open(STATE, "w"))
    for r in C:
        q("update devices set retired_at=null, removed_at=null, psa_retired_at=null, psa_retired_why=null, psa_asset_id=%s, psa_sync=1 where id=%s", r["psa_asset_id"], r["id"])
        q("delete from psa_sync_state where device_id=%s", r["id"])
        if r["o_row"]:
            q("update device_overrides set excluded=%s where device_id=%s", r["excluded"] or 0, r["id"])
        else:
            q("delete from device_overrides where device_id=%s", r["id"])
    q("delete from settings where name in %s", _names)
    for r in _saved:
        q("insert into settings (" + ",".join(r) + ") values (" + ",".join(["%s"] * len(r)) + ")", *r.values())
    poll()


atexit.register(cleanup)

# ---- migration
cols = {r["c"] for r in q("select column_name c from information_schema.columns where table_schema=database() and table_name='devices' and column_name like 'psa_retired%%'")}
ok(cols == {"psa_retired_at", "psa_retired_why"}, f"migration 110 adds psa_retired_at and psa_retired_why: {cols}")
r = php('(require "' + ROOT + '/db/migrations/110_psa_retired.php")(); echo "ok";')
ok(r.stdout.strip() == "ok" and not r.stderr, "migration 110 runs a second time without error: " + (r.stdout + r.stderr)[:200])
ok(not q("select id from devices where id in %s and psa_retired_at is not null", ids), "nothing is flagged before ITFlow changes anything")

# ---- ITFlow marks A's asset Retired: recorded, not retired here, never pushed back
n = log_size()
mock_edit(A["aid"], {"asset_status": "Retired"})
out = poll()
a = dev(A["id"])
ok(a["psa_retired_at"] and a["psa_retired_why"] == "retired" and not a["retired_at"] and not a["removed_at"], f"ITFlow retiring the asset records it on the device, which stays active: {a['psa_retired_at']} {a['psa_retired_why']} {out.stdout[-200:]}")
ok(pushed(A["aid"], n) == [], "Align doesn't push Deployed back to ITFlow: " + str(pushed(A["aid"], n)))
note = q("select note, direction from device_changes where device_id=%s and field='retired' order by id desc limit 1", A["id"])
ok(note and note[0]["direction"] == "from_psa" and "still has the device" in (note[0]["note"] or ""), f"its sync history says what happened: {note}")
poll()
ok(dev(A["id"])["psa_retired_at"] and pushed(A["aid"], n) == [] and not dev(A["id"])["retired_at"], "a second poll changes nothing and sends nothing")
t = TECH.get(B + f"/clients/{A['client_id']}/devices").text
ok(f'href="/devices/{A["id"]}"' in t and not errs(t), "it still counts: it's on the client's device list")

# ---- the pre-2.48.0 state: baseline Retired, nothing pending, no flag (an asset retired before the update)
n = log_size()
mock_edit(F["aid"], {"asset_status": "Retired"})
q("insert into psa_sync_state (device_id, field, base_value, pending) values (%s, 'retired', '1', 0) on duplicate key update base_value='1', pending=0, align_changed_at=null, last_error=null", F["id"])
poll()
f = dev(F["id"])
ok(f["psa_retired_at"] and not f["retired_at"] and pushed(F["aid"], n) == [], f"a device whose asset was already retired before the update is recorded, not pushed Deployed: {f['psa_retired_at']} {pushed(F['aid'], n)}")

# ---- archived (B) and deleted (D) assets
mock_edit(Bx["aid"], {"asset_archived_at": "2026-12-01 00:00:00"})
requests.post(M + "/mock/itflow-delete", json={"asset_id": int(D["aid"])})
poll()
b, d = dev(Bx["id"]), dev(D["id"])
ok(b["psa_retired_at"] and b["psa_retired_why"] == "retired", f"an archived asset counts as retired: {b['psa_retired_why']}")
ok(d["psa_retired_at"] and d["psa_retired_why"] == "gone" and d["psa_asset_id"] is None and not d["retired_at"], f"a deleted asset: the link drops but the device is remembered as 'gone': {d['psa_retired_why']} {d['psa_asset_id']}")
ok("no longer lists" in (q("select note from device_changes where device_id=%s and field='retired' order by id desc limit 1", D["id"])[0]["note"] or ""), "the history says the asset was archived or deleted")

# ---- the tile, the view and the device page
t = TECH.get(B + "/devices").text
ok("Retired in ITFlow, still in" in t and "filter=psaretired" in t and not errs(t), "Devices & assets shows the tile while something needs an answer")
t = TECH.get(B + "/devices").text
tile = re.search(r'href="[^"]*filter=psaretired[^"]*"[^>]*>\s*<span class="stat-label">[^<]*</span>\s*<span class="stat-value[^"]*">(\d+)<', t)
t = TECH.get(B + "/devices?filter=psaretired").text
listed = set(int(x) for x in re.findall(r'href="/devices/(\d+)"', t))
ok({A["id"], Bx["id"], D["id"], F["id"]} <= listed and not errs(t), f"the view lists them: {sorted(listed & set(ids))}")
ok(tile and int(tile.group(1)) == len(listed), f"the tile counts what the view lists: {tile and tile.group(1)} vs {len(listed)}")
ok(not ({Cx["id"], E["id"], G["id"]} & listed), "...and not devices ITFlow didn't retire")
t = TECH.get(B + f"/clients/{A['client_id']}/devices?filter=psaretired").text
ok(not errs(t) and "Retired in ITFlow, still in" in t, "the client's Devices page has the view under More too")
t = TECH.get(B + f"/devices/{A['id']}").text
ok('id="psa-retired"' in t and "ITFlow marked the asset Retired" in t and 'name="do" value="retire"' in t and 'name="do" value="exclude"' in t and 'name="do" value="inuse"' in t and not errs(t), "the device page explains it and offers the three answers")
t = TECH.get(B + f"/devices/{D['id']}").text
ok("was archived or deleted" in t and 'name="do" value="retire"' in t and 'name="do" value="inuse"' in t and "Nothing is sent" in t, "a deleted asset can still be kept in use (nothing is sent)")
t = VIEWER.get(B + f"/devices/{A['id']}").text
ok('id="psa-retired"' in t and 'name="do" value="retire"' not in t, "viewers see the note but no buttons")

# ---- viewers can't answer; a bad answer changes nothing
r = VIEWER.post(B + f"/devices/{A['id']}/psa-retired", data={"_csrf": csrf(VIEWER, f"/devices/{A['id']}"), "do": "retire"})
ok(not dev(A["id"])["retired_at"] and dev(A["id"])["psa_retired_at"], f"a viewer can't retire it ({r.status_code})")
r = post(TECH, A["id"], "zap")
ok(not dev(A["id"])["retired_at"] and dev(A["id"])["psa_retired_at"] and "Nothing to answer" in flash(r.text), "an unknown answer changes nothing: " + flash(r.text))

# ---- Exclude (B)
r = post(TECH, Bx["id"], "exclude")
b = dev(Bx["id"])
ok(b["excluded"] == 1 and not b["retired_at"] and "Excluded" in flash(r.text), "Exclude leaves it out of lifecycle and budget: " + flash(r.text))
t = TECH.get(B + "/devices?filter=psaretired").text
ok(f'href="/devices/{Bx["id"]}"' not in t, "an excluded device leaves the view")
t = TECH.get(B + f"/devices/{Bx['id']}").text
ok("excluded from lifecycle and budget" in t and 'name="do" value="exclude"' not in t, "its page says it's excluded and drops the Exclude button")

# ---- It's still in use (C): Deployed sent, cleared, not flagged again
mock_edit(Cx["aid"], {"asset_status": "Retired"})
poll()
ok(dev(Cx["id"])["psa_retired_at"], "C flagged")
setting("psa_two_way", "0")
t = TECH.get(B + f"/devices/{Cx['id']}").text
ok('name="do" value="inuse"' not in t, "with two-way sync off, It's still in use isn't offered")
r = post(TECH, Cx["id"], "inuse")
ok(dev(Cx["id"])["psa_retired_at"] and "can't mark" in flash(r.text), "...and is refused: " + flash(r.text))
setting("psa_two_way", "1")
n = log_size()
r = post(TECH, Cx["id"], "inuse")
c = dev(Cx["id"])
ok(not c["psa_retired_at"] and not c["retired_at"] and pushed(Cx["aid"], n) == ["Deployed"], f"It's still in use clears it and marks the asset Deployed: {pushed(Cx['aid'], n)} {flash(r.text)}")
poll()
ok(not dev(Cx["id"])["psa_retired_at"], "the next poll doesn't flag it again")
ok(any(a["action"] == "device.in_use" for a in q("select action from audit_log order by id desc limit 20")), "audited")

# ---- ITFlow makes F's asset active again: cleared by itself
mock_edit(F["aid"], {"asset_status": "Deployed"})
poll()
ok(not dev(F["id"])["psa_retired_at"], "the asset made active again in ITFlow clears it")

# ---- Retire in Align (A): already retired in ITFlow, nothing to send; the RMM still has it
n = log_size()
r = post(TECH, A["id"], "retire")
a = dev(A["id"])
ok(a["retired_at"] and a["removed_at"] and not a["psa_retired_at"] and "still has it" in flash(r.text), "Retire in Align retires it and clears the flag: " + flash(r.text))
ok(pushed(A["aid"], n) == [], "the asset was already Retired: nothing is sent")
before_sync = dev(A["id"])["synced_at"]
summary = sync_now()
a = dev(A["id"])
ok(any("ninja" in (k + str(v)).lower() for k, v in summary.items()) and a["synced_at"] and a["synced_at"] != before_sync, f"the sync ran the NinjaOne step and saw the device again: {list(summary)[:6]} {before_sync} -> {a['synced_at']}")
ok(a["retired_at"] and a["removed_at"], f"an RMM sync keeps it retired while the RMM still returns it (removed_at {a['removed_at']})")
t = TECH.get(B + f"/devices/{A['id']}").text
ok("Still in NinjaOne" in t and not errs(t), "its page says the RMM still has it")
t = TECH.get(B + f"/clients/{A['client_id']}/devices").text
ok(f'href="/devices/{A["id"]}"' not in t, "it's off the client's device list")

# ---- Retire an RMM device from Edit (E): Retired sent; ITFlow active again restores it; Restore sends Deployed
t = TECH.get(B + f"/devices/{E['id']}").text
ok(f'formaction="/devices/{E["id"]}/delete"' in t and "still has it: remove it there too" in t, "an RMM device's Edit window now has Retire")
n = log_size()
r = TECH.post(B + f"/devices/{E['id']}/delete", data={"_csrf": csrf(TECH, f"/devices/{E['id']}")})
e_ = dev(E["id"])
ok(e_["retired_at"] and e_["removed_at"] and pushed(E["aid"], n) == ["Retired"], f"retiring an RMM device marks its asset Retired: {pushed(E['aid'], n)} {flash(r.text)}")
poll()
ok(dev(E["id"])["retired_at"] and not dev(E["id"])["psa_retired_at"], "the next poll leaves it retired and unflagged")
mock_edit(E["aid"], {"asset_status": "Deployed"})
poll()
e_ = dev(E["id"])
ok(not e_["retired_at"] and not e_["psa_retired_at"], "ITFlow making the asset active again restores it, as for a PSA device")
n = log_size()
TECH.post(B + f"/devices/{E['id']}/delete", data={"_csrf": csrf(TECH, f"/devices/{E['id']}")})
TECH.post(B + f"/devices/{E['id']}/restore", data={"_csrf": csrf(TECH, f"/devices/{E['id']}")})
ok(not dev(E["id"])["retired_at"] and pushed(E["aid"], n) == ["Retired", "Deployed"], f"Restore marks the asset Deployed again: {pushed(E['aid'], n)}")

# ---- a deleted asset, kept in use (D): nothing to send, the warning clears
n = log_size()
r = post(TECH, D["id"], "inuse")
ok(not dev(D["id"])["psa_retired_at"] and pushed(D["aid"], n) == [] and "Kept" in flash(r.text), "It's still in use on a deleted asset clears it and sends nothing: " + flash(r.text))

# ---- two-way sync off: Retire in Align, then the asset made active again in ITFlow restores it (nothing stays pending)
setting("psa_two_way", "0")
mock_edit(Cx["aid"], {"asset_status": "Retired"})
poll()
ok(dev(Cx["id"])["psa_retired_at"], "C flagged again")
n = log_size()
post(TECH, Cx["id"], "retire")
poll()
pend = q("select pending from psa_sync_state where device_id=%s and field='retired'", Cx["id"])
ok(dev(Cx["id"])["retired_at"] and pend and pend[0]["pending"] == 0 and pushed(Cx["aid"], n) == [], f"with two-way off, retiring sends nothing and nothing stays pending: {pend}")
mock_edit(Cx["aid"], {"asset_status": "Deployed"})
poll()
ok(not dev(Cx["id"])["retired_at"], "...and ITFlow making the asset active again restores it")

# ---- two-way off: restoring a device whose asset is Retired flags it; turning two-way on later sends nothing
n = log_size()
TECH.post(B + f"/devices/{A['id']}/restore", data={"_csrf": csrf(TECH, f"/devices/{A['id']}")})
poll()
a = dev(A["id"])
ok(not a["retired_at"] and not a["removed_at"] and a["psa_retired_at"] and pushed(A["aid"], n) == [], f"restored with two-way off: flagged (the asset is still Retired), nothing sent: {pushed(A['aid'], n)}")
setting("psa_two_way", "1")
poll()
ok(dev(A["id"])["psa_retired_at"] and pushed(A["aid"], n) == [], "turning two-way sync on later sends nothing: " + str(pushed(A["aid"], n)))

# ---- turning sync back on for a retired device doesn't send Retired over a newer ITFlow status
TECH.post(B + f"/devices/{E['id']}/delete", data={"_csrf": csrf(TECH, f"/devices/{E['id']}")})
TECH.post(B + f"/devices/{E['id']}/psa-sync", data={"_csrf": csrf(TECH, f"/devices/{E['id']}"), "on": "0"})
mock_edit(E["aid"], {"asset_status": "Deployed"})
n = log_size()
TECH.post(B + f"/devices/{E['id']}/psa-sync", data={"_csrf": csrf(TECH, f"/devices/{E['id']}"), "on": "1"})
poll()
ok(dev(E["id"])["retired_at"] and pushed(E["aid"], n) == [], f"sync turned back on: Retired isn't sent unasked: {pushed(E['aid'], n)}")

# ---- restoring a device the RMM no longer returns keeps it removed
q("update devices set synced_at='2020-01-01 00:00:00' where id=%s", E["id"])
TECH.post(B + f"/devices/{E['id']}/restore", data={"_csrf": csrf(TECH, f"/devices/{E['id']}")})
e_ = dev(E["id"])
ok(not e_["retired_at"] and e_["removed_at"], f"restoring a device NinjaOne no longer has leaves it removed: {e_['removed_at']}")
ok(os.path.exists(LOG), "the ITFlow update log was read (the 'nothing sent' checks aren't empty by accident)")

# ---- Align only clears it (G)
mock_edit(G["aid"], {"asset_status": "Retired"})
poll()
ok(dev(G["id"])["psa_retired_at"], "G flagged")
TECH.post(B + f"/devices/{G['id']}/psa-sync", data={"_csrf": csrf(TECH, f"/devices/{G['id']}"), "on": "0"})
ok(not dev(G["id"])["psa_retired_at"], "setting a device to Align only clears it")

# ---- Help and README
t = TECH.get(B + "/help").text
ok("Forgot to retire?" in t and re.search(r"<b>Retire in [^<]*Align</b>", t) and not errs(t), "Help: What's new and the lifecycle guide")
ok("(2.48.0)" in open(ROOT + "/README.md").read() and tuple(map(int, open(ROOT + "/VERSION").read().strip().split("."))) >= (2, 48, 0), "README, and VERSION at 2.48.0 or later")

done()
