"""The website (mspalign.org, tools/docs): it builds, a broken link or picture stops the build, every page is in the menu and
the search, each release has its address, and in a browser: search, Copy, the menu on a phone, a release opened by its
address, pictures that load, and pages that fit a phone, in light and dark."""
import functools, glob, http.server, json, shutil, tempfile, threading
from lib import *
from playwright.sync_api import sync_playwright

SITE = tempfile.mkdtemp(prefix="msp-align-site-")
build = lambda out: subprocess.run(["python3", ROOT + "/tools/docs/build.py", out], capture_output=True, text=True)
b = build(SITE); ok(b.returncode == 0, "it builds: " + (b.stdout + b.stderr)[-300:])
R = lambda f: open(SITE + "/" + f, encoding="utf-8").read()
pages = sorted(os.path.basename(f) for f in glob.glob(SITE + "/*.html")); docs = [p for p in pages if p not in ("index.html", "404.html")]
nav = R("install.html").split('<nav class="side"')[1].split("</nav>")[0]
ok(sorted(re.findall(r'href="([^"]+)"', nav)) == docs and nav.count("<b>") == 4, f"every page is in the menu once, in four groups: {len(docs)}")
idx = json.loads(R("search.json")); ok({r["u"].split("#")[0] for r in idx} == set(docs) and all(r["h"] and r["p"] for r in idx) and len(idx) > 200, f"every page is in the search: {len(idx)} entries")
rel = R("releases.html"); V = open(ROOT + "/VERSION").read().strip(); ids = re.findall(r'<details class="rel" id="([^"]+)"', rel)
heads = re.findall(r"<summary>(.*?)</summary>", rel, re.S); readme = open(ROOT + "/README.md").read().split("## What's new", 1)[1].split("\n## ", 1)[0]
ok(len(re.findall(r"^- ", readme, re.M)) == len(re.findall(r'class="rel"', rel)) and max(len(re.sub("<[^>]+>", "", h)) for h in heads) < 140 and not re.search(r"<p>[^<]*\n- ", rel), f"every entry is there once, with a short headline and real lists: {len(heads)}")
ok("<small>beta</small>" in rel and rel.index('id="parts"') > rel.index('id="version-1"'), "beta is kept, and the parts of the app come last")
ok(ids[0] == V and len(ids) == len(set(ids)) and "2.54.0" in ids and "1.27" in ids, f"each release has its own address, newest first: {ids[:3]}")
home = R("index.html"); ok(len(re.findall(r"<h1\b", home)) == 1 and not re.search(r"https?://(?!github\.com|mspalign\.org|schema\.org|www\.gnu\.org|raw\.githubusercontent\.com)", home), "the home page loads and links to nothing it shouldn't")
ok(all(not re.search(r'<(?:script|link|img|iframe)[^>]+(?:src|href)="https?://(?!mspalign\.org)', R(p)) for p in pages), "no page loads anything from another site")
# a broken link stops the build (in a copy, so the repository isn't touched)
cp = tempfile.mkdtemp(prefix="msp-align-site-src-")
for d in ("tools", "docs", "src", "public", "db", "config.example.php", "README.md", "CONTRIBUTING.md", "VERSION", "LICENSE"):
    (shutil.copytree if os.path.isdir(f"{ROOT}/{d}") else shutil.copy)(f"{ROOT}/{d}", f"{cp}/{d}")
open(cp + "/docs/FAQ.md", "a").write("\n\nSee [nowhere](SECURITY.md#no-such-heading).\n")
r = subprocess.run(["python3", cp + "/tools/docs/build.py", cp + "/out"], capture_output=True, text=True); ok(r.returncode != 0 and "security.html#no-such-heading" in r.stderr, "a link that leads nowhere stops the build: " + r.stderr[-120:])
shutil.rmtree(cp, ignore_errors=True)

class Quiet(http.server.SimpleHTTPRequestHandler):
    def log_message(self, *a): pass
srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), functools.partial(Quiet, directory=SITE)); threading.Thread(target=srv.serve_forever, daemon=True).start(); W = f"http://127.0.0.1:{srv.server_port}"
with sync_playwright() as pw:
    br = pw.chromium.launch()
    def ctx(w=1400, h=900, **k):
        c = br.new_context(viewport={"width": w, "height": h}, reduced_motion="reduce", **k); p = c.new_page(); p.js = []; p.on("pageerror", lambda e: p.js.append(str(e))); p.on("response", lambda r: r.status >= 400 and p.js.append(f"{r.status} {r.url}")); return p
    pg = ctx(permissions=["clipboard-read", "clipboard-write"]); pg.goto(W + "/index.html"); pg.evaluate("document.querySelectorAll('img').forEach(i => { i.loading = 'eager'; })"); pg.wait_for_load_state("networkidle")
    ok(pg.evaluate("[...document.images].filter(i => i.offsetWidth && !i.naturalWidth).map(i => i.src)") == [], "every picture on the home page loads"); pg.click(".copy"); ok(pg.evaluate("navigator.clipboard.readText()").startswith("curl -fsSL https://raw.githubusercontent.com/MSP-ALIGN/") and pg.inner_text(".copy") == "Copied", "Copy takes the whole install command")
    pg.keyboard.press("Control+k"); pg.wait_for_selector("dialog.find[open]"); pg.keyboard.type("backup key"); pg.wait_for_selector(".find li a"); ok("ackup" in pg.inner_text(".find li a >> nth=0") and pg.locator(".find mark").count() > 0, "Ctrl K searches, and marks what it found"); href = pg.get_attribute(".find li a >> nth=0", "href"); pg.keyboard.press("Enter"); pg.wait_for_url("**/" + href); ok(True, "Enter goes to the best one: " + href)
    pg.keyboard.press("/"); pg.wait_for_selector("dialog.find[open]"); pg.keyboard.type("docker backup"); pg.wait_for_selector(".find li:nth-child(2) a"); href = pg.get_attribute(".find li:nth-child(2) a", "href"); pg.keyboard.press("ArrowDown"); pg.keyboard.press("ArrowDown"); pg.keyboard.press("Enter"); pg.wait_for_url("**/" + href); ok(True, "the arrows choose another: " + href)
    pg.wait_for_load_state(); pg.keyboard.press("/"); pg.wait_for_selector("dialog.find[open]"); pg.keyboard.type("zzqqxx"); pg.wait_for_timeout(300); ok("Nothing found" in pg.inner_text(".find .say"), "nothing found says so"); pg.keyboard.press("Escape"); pg.keyboard.press("Escape"); ok(pg.locator("dialog.find").is_hidden(), "Esc closes it")
    pg.goto(W + "/releases.html#2.53.0"); pg.wait_for_timeout(300); ok(pg.evaluate("document.getElementById('2.53.0').open && document.getElementById('2.53.0').getBoundingClientRect().top < 200"), "a release's address opens it")
    pg.goto(W + "/security.html"); pg.evaluate("document.getElementById('core-controls').scrollIntoView()"); pg.wait_for_timeout(300); ok(pg.inner_text("nav.toc a.on") == "Core controls", "On this page follows the reader")
    over = [p for p in pages for p2 in [pg] if (p2.goto(f"{W}/{p}"), p2.evaluate("document.querySelectorAll('h1').length !== 1 || document.documentElement.scrollWidth > innerWidth"))[1]]; ok(over == [], f"every page has one heading and fits: {over}"); ok(not pg.js, f"no script errors or missing files: {pg.js}")
    for scheme in ("light", "dark"):
        ph = ctx(390, 844, color_scheme=scheme); over = [p for p in pages if (ph.goto(f"{W}/{p}"), ph.evaluate("document.documentElement.scrollWidth > innerWidth"))[1]]; ok(over == [] and not ph.js, f"every page fits a phone ({scheme}): {over} {ph.js}")
    ph.goto(W + "/faq.html"); ok(ph.locator("nav.side").is_hidden(), "on a phone the menu is folded"); ph.evaluate("scrollTo(0, 2500)"); ph.click(".menu"); ph.wait_for_timeout(200); ok(ph.evaluate("(() => { const r = document.querySelector('nav.side b').getBoundingClientRect(); return r.top > 60 && r.bottom < innerHeight; })()"), "opened from far down the page, it's in view"); ph.keyboard.press("Escape"); ok(ph.locator("nav.side").is_hidden(), "Esc folds it"); ph.click(".menu"); ph.click("nav.side a[href='docker.html']"); ph.wait_for_url("**/docker.html"); ok(True, "and opens")
    ph.goto(W + "/index.html"); ph.click(".menu"); ok(ph.locator("nav.side").is_visible(), "on the home page too")
    nojs = br.new_context(viewport={"width": 390, "height": 844}, java_script_enabled=False).new_page(); nojs.goto(W + "/faq.html"); ok(nojs.locator("nav.side a").first.is_visible() and nojs.locator(".menu").is_hidden() and nojs.locator(".find-open").is_hidden(), "without JavaScript the menu is simply there")
    for w_, u in (("whats new", "releases.html"), ("what’s new", "releases.html"), ("changelog", "releases.html")): pg.goto(W + "/faq.html"); pg.keyboard.press("/"); pg.wait_for_selector("dialog.find[open]"); pg.keyboard.insert_text(w_); pg.wait_for_selector(".find li a"); ok(pg.get_attribute(".find li a >> nth=0", "href") == u, f"searching for {w_}")
    pg.js.clear(); pg.goto(W + "/faq.html#%E0"); pg.keyboard.press("/"); ok(pg.locator("dialog.find").is_visible() and not pg.js, "an address that can't be read breaks nothing")
    pg.goto(W + "/releases.html"); pg.evaluate("dispatchEvent(new Event('beforeprint'))"); ok(pg.locator("details:not([open])").count() == 0, "printing shows every release"); pg.evaluate("dispatchEvent(new Event('afterprint'))"); ok(pg.locator("details[open]").count() == 1, "and folds them after")
    # words that can be read: text and its background, in both
    C = """() => { const L = c => { const v = c.map(x => { x /= 255; return x <= .03928 ? x / 12.92 : ((x + .055) / 1.055) ** 2.4; }); return .2126 * v[0] + .7152 * v[1] + .0722 * v[2]; }, P = s => { const m = s.match(/[\\d.]+/g).map(Number); return s.startsWith('color(') ? [m[0] * 255, m[1] * 255, m[2] * 255, m[3] ?? 1] : [m[0], m[1], m[2], m[3] ?? 1]; };
      const out = []; for (const e of document.querySelectorAll('main *, header *, footer *')) { if (!e.offsetWidth || e.closest('video, .on-dark, .on-light, h1 span') || ![...e.childNodes].some(n => n.nodeType === 3 && n.nodeValue.trim())) continue; const cs = getComputedStyle(e); let b = null; for (let x = e; x; x = x.parentElement) { const c = P(getComputedStyle(x).backgroundColor); if (c[3] > .8) { b = c; break; } } b = b || [255, 255, 255];
        const f = P(cs.color), a = L(f.slice(0, 3)), z = L(b.slice(0, 3)), r = (Math.max(a, z) + .05) / (Math.min(a, z) + .05); if (r < 4.5) out.push(r.toFixed(1) + ' ' + e.textContent.trim().slice(0, 30)); } return out.slice(0, 6); }"""
    for scheme in ("light", "dark"):
        p = ctx(color_scheme=scheme); low = {}
        for f in ("index.html", "releases.html", "api.html", "security.html"): p.goto(f"{W}/{f}"); x = p.evaluate(C); low.update({f: x} if x else {})
        ok(low == {}, f"every word stands out from its background ({scheme}): {low}")
    br.close()
srv.shutdown(); shutil.rmtree(SITE, ignore_errors=True)
done()
