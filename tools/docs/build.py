#!/usr/bin/env python3
"""Builds the MSP Align docs site (mspalign.org) from README.md and docs/*.md.

    python3 tools/docs/build.py [OUT_DIR]      # default: _site

Nothing is written by hand twice: pages are README sections (by their "## " heading) or whole files in docs/.
Links between them are rewritten to the site's pages; links to code go to the file on GitHub. site.css and site.js style
every page and run its search (search.json, made here); a link or picture that leads nowhere fails the build (2.55.0). The REST API page
and openapi.json come from the API's own route table (tools/docs/api.php). Needs python3-markdown and php-cli. GitHub Actions (.github/workflows/docs.yml) runs this and publishes on each push to main.
"""
import html
import json
import os
import re
import shutil
import subprocess
import sys

import markdown

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.abspath(sys.argv[1] if len(sys.argv) > 1 else os.path.join(ROOT, "_site"))
REPO = "https://github.com/MSP-ALIGN/MSP-ALIGN"
SITE = "https://mspalign.org"   # 2.7.8: the one address search engines are told about (canonical links, sitemap)
# 2.7.8: the home page's title and description in search results: what it is, in the words people search for
HOME_TITLE = "MSP Align: free, self-hosted vCIO software for MSPs"
HOME_DESCRIPTION = ("Free, open-source vCIO software for MSPs: hardware lifecycle, technology roadmaps, IT budgets, QBR reports, "
                    "compliance, a client portal and optional AI, self-hosted.")
SUGGEST = REPO + "/issues/new?template=feature_request.yml"   # the Feature request form (.github/ISSUE_TEMPLATE)

# slug, nav title, source: ("readme", [section headings]) or ("file", path), one-line summary for the home page
PAGES = [
    ("install", "Install & set up", ("readme", ["Install (fresh Debian 13 VM)", "First-time setup", "Updating", "Operations"]),
     "Install on a Debian 13 VM, connect your tools, and keep it updated and backed up."),
    ("screenshots", "Screenshots", ("file", "docs/SCREENSHOTS.md"),
     "A tour of the app and the client portal, in pictures."),
    ("docker", "Install with Docker", ("file", "docs/DOCKER.md"),
     "Run it as a container with Docker Compose: settings, HTTPS, backups and updates."),
    ("troubleshooting", "Troubleshooting", ("file", "docs/TROUBLESHOOTING.md"),
     "The messages you might see, what they mean and what to do: installing, sign-in, integrations, updates, backups."),
    ("faq", "FAQ", ("file", "docs/FAQ.md"),
     "Cost, requirements, supported tools, where your data lives, backups, updates and the license."),
    ("lifecycle", "How lifecycle works", ("readme", ["How lifecycle is calculated"]),
     "Where in-service dates, end of life, warranty and the replacement forecast come from."),
    ("providers", "Connecting tools", ("file", "docs/PROVIDERS.md"),
     "How PSA, RMM and backup products plug in, and how to write a connector for another one."),
    ("connectors", "Writing a connector", ("file", "docs/CONNECTORS.md"),
     "Add a connector for your RMM, PSA, backup or security tool: a command writes a working starting point, with its tests."),
    ("connector-review", "Connector review", ("file", "docs/CONNECTOR_REVIEW.md"),
     "The checklist every connector pull request goes through: credentials, untrusted data, deletions, checks and tests."),
    ("api", "REST API", ("file", "docs/API.md"),
     "Automate with n8n, Zapier, Power Automate, scripts or AI agents: every endpoint, field and permission."),
    ("test-server", "Test server", ("file", "docs/TEST-SERVER.md"),
     "Try the next version on a copy of your data, with nothing reaching clients or your tools."),
    ("security", "Security", ("file", "docs/SECURITY.md"),
     "How client data is protected, how the app and server are hardened, the security audits, and how to report a vulnerability."),
    ("releasing", "Signed releases", ("file", "docs/RELEASING.md"),
     "How updates are signed and checked, and how to check a release yourself."),
    ("releases", "What's new", ("readme", ["What's new"]),
     "Release notes, newest first."),
    ("development", "Development", ("readme", ["Development"]),
     "Run it locally, run the tests, add an integration."),
    ("contributing", "Contributing", ("file", "CONTRIBUTING.md"),
     "Questions, bug reports, ideas and code: where each goes, and how to send a change."),
    ("license", "License", ("readme", ["License"]),
     "Free software under the AGPL-3.0-or-later."),
]
# 2.55.0: the docs menu, in groups: heading, the pages in it
GROUPS = [
    ("Get started", ["install", "docker", "screenshots", "faq"]),
    ("Use it", ["providers", "lifecycle", "releases"]),
    ("Keep it running", ["troubleshooting", "test-server", "security", "releasing"]),
    ("Build on it", ["api", "connectors", "connector-review", "development", "contributing", "license"]),
]
if sorted(s for _, g in GROUPS for s in g) != sorted(p[0] for p in PAGES):
    sys.exit("docs: every page needs a place in one of GROUPS")
SOURCE_PAGE = {src[1]: slug for slug, _, src, _ in PAGES if src[0] == "file"}
SOURCE_PAGE["README.md"] = "index"


def anchor(heading):
    """The id python-markdown's toc gives a heading ("What's new" -> "whats-new")."""
    return re.sub(r"[-\s]+", "-", re.sub(r"[^\w\s-]", "", heading).strip().lower())


# README.md#<section> links go to the page that section is on
README_ANCHOR = {anchor(h): slug for slug, _, src, _ in PAGES if src[0] == "readme" for h in src[1]}


def read(rel):
    with open(os.path.join(ROOT, rel), encoding="utf-8") as f:
        return f.read()


def readme_sections():
    """README split by '## ' headings: {heading: markdown (without the heading)}, plus the intro before the first."""
    parts = re.split(r"^## (.+)$", read("README.md"), flags=re.M)
    out = {"": parts[0]}
    for i in range(1, len(parts), 2):
        out[parts[i].strip()] = parts[i + 1]
    return out


SHOTS = "docs/screenshots"   # copied to the site as screenshots/


def rewrite_links(md, src_dir):
    """Relative links: other docs become site pages, anything else in the repo opens on GitHub.
    Images from docs/screenshots point at the site's copy."""
    def img(m):
        alt, target = m.group(1), m.group(2)
        if re.match(r"^[a-z]+:|^/", target):
            return m.group(0)
        rel = os.path.normpath(os.path.join(src_dir, target)).replace(os.sep, "/")
        if rel.startswith(SHOTS + "/"):
            return f"![{alt}]({rel[len('docs/'):]})"
        return f"![{alt}]({REPO}/raw/main/{rel})"
    md = re.sub(r"!\[([^\]]*)\]\(([^)\s]+)\)", img, md)

    def fix(m):
        text, target = m.group(1), m.group(2)
        if re.match(r"^[a-z]+:|^#|^/", target):
            return m.group(0)
        path, _, frag = target.partition("#")
        rel = os.path.normpath(os.path.join(src_dir, path)).replace(os.sep, "/")
        if rel == "README.md" and frag in README_ANCHOR:
            url, frag = README_ANCHOR[frag] + ".html", ""
        elif rel in SOURCE_PAGE:
            url = SOURCE_PAGE[rel] + ".html"
        elif rel.startswith(".."):
            return text
        else:
            kind = "tree" if os.path.isdir(os.path.join(ROOT, rel)) else "blob"
            url = f"{REPO}/{kind}/main/{rel}"
        return f"[{text}]({url}{'#' + frag if frag else ''})"
    return re.sub(r"(?<!!)\[([^\]]+)\]\(([^)\s]+)\)", fix, md)


def render(md):
    return markdown.markdown(md, extensions=["tables", "fenced_code", "toc", "sane_lists"],
                             extension_configs={"toc": {"permalink": False}})


def version():
    try:
        return read("VERSION").strip()
    except OSError:
        return ""


CURRENT = ' aria-current="page"'

API_MARK = "<!-- api-reference -->"
METHOD_CLASS = {"GET": "get", "POST": "post", "PATCH": "patch", "PUT": "put", "DELETE": "delete"}


def api_data():
    """The API's OpenAPI description, scopes and errors, from the code itself (tools/docs/api.php)."""
    php = shutil.which("php")
    if not php:
        sys.exit("docs: the REST API page needs php (php-cli) to read the API's own description")
    out = subprocess.run([php, os.path.join(HERE, "api.php")], capture_output=True, text=True, cwd=ROOT,
                         env={"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "ALIGN_CONFIG": "/nonexistent"})
    if out.returncode != 0:
        sys.exit("docs: tools/docs/api.php failed: " + (out.stderr or out.stdout)[-500:])
    return json.loads(out.stdout)


def type_name(s):
    t = s.get("type", "object")
    if isinstance(t, list):
        t = next((x for x in t if x != "null"), "null")
    if t == "array":
        items = s.get("items", {})
        return "array of " + (items["$ref"].rsplit("/", 1)[-1] if "$ref" in items else type_name(items))
    return s.get("format", t)


def inline(text):
    """A description: **bold** and `code`, as in the app's own reference."""
    return render(text)[3:-4] if text else ""


def field_rows(props, required=()):
    rows = []
    for name, s in props.items():
        extra = []
        if "enum" in s:
            extra.append("One of: " + ", ".join(f"<code>{html.escape(str(v))}</code>" for v in s["enum"]) + ".")
        if "maxLength" in s:
            extra.append(f"Max {s['maxLength']} characters.")
        if "minimum" in s and "maximum" in s:
            extra.append(f"From {s['minimum']:,} to {s['maximum']:,}.")
        elif "minimum" in s and s["minimum"] != 1:
            extra.append(f"At least {s['minimum']:,}.")
        elif "maximum" in s:
            extra.append(f"At most {s['maximum']:,}.")
        req = ' <span class="req" title="required">required</span>' if name in required else ""
        rows.append(f"<tr><td><code>{html.escape(name)}</code>{req}</td><td>{html.escape(type_name(s))}</td>"
                    f"<td>{inline(s.get('description', ''))} {' '.join(extra)}</td></tr>")
    return "".join(rows)


def schema_props(spec, s):
    if "$ref" in s:
        s = spec["components"]["schemas"][s["$ref"].rsplit("/", 1)[-1]]
    if "allOf" in s:
        props = {}
        for part in s["allOf"]:
            props.update(schema_props(spec, part)[0])
        return props, s["allOf"][-1].get("description", "")
    return s.get("properties", {}), s.get("description", "")


def sample(name, s):
    t = type_name(s)
    if "enum" in s:
        return s["enum"][0]
    if "examples" in s:
        return s["examples"][0]
    return {"integer": 12 if name == "client_id" else 1, "number": 1500, "boolean": True, "date": "2026-11-01",
            "date-time": "2026-11-04T09:00:00-08:00", "array of string": ["jane@client.example"],
            "array of integer": [101], "array of object": [{"id": 101, "status": "met"}]}.get(t, "text")


def api_reference(data):
    spec = data["openapi"]
    base = "https://align.example.com"
    out = ['<h2 id="scopes">Permissions (scopes)</h2><p>Each key has read or write access per area; '
           'write includes read.</p><table><thead><tr><th>Area</th><th>Read (<code>area:read</code>)</th>'
           '<th>Write (<code>area:write</code>)</th></tr></thead><tbody>']
    for a in data["areas"]:
        out.append(f"<tr><td><b>{html.escape(a['label'])}</b><br><code>{html.escape(a['area'])}</code></td>"
                   f"<td>{html.escape(a['read'])}</td><td>{html.escape(a['write']) if a['write'] else '<i>read only</i>'}</td></tr>")
    out.append('</tbody></table><h2 id="errors">Errors</h2><table><thead><tr><th>Status</th><th><code>error.code</code></th>'
               '<th>Meaning</th></tr></thead><tbody>')
    for e in data["errors"]:
        out.append(f"<tr><td>{e['status']}</td><td><code>{html.escape(e['codes'])}</code></td><td>{html.escape(e['meaning'])}</td></tr>")
    out.append('</tbody></table><pre><code>{"error": {"code": "validation_failed", "message": "Some fields are not valid.", '
               '"fields": {"cost": "Must be a number."}}, "request_id": "9f2c41d0a7b3e815"}</code></pre>')

    by_tag = {}
    for path, ops in spec["paths"].items():
        for method, op in ops.items():
            by_tag.setdefault(op["tags"][0], []).append((method.upper(), path, op))
    out.append('<h2 id="endpoints">Endpoints</h2><div class="api-index">')
    for tag, ops in by_tag.items():
        out.append(f'<div><a href="#tag-{anchor(tag)}"><b>{html.escape(tag)}</b></a>')
        out.extend(f'<a href="#{op["operationId"]}"><span class="m m-{METHOD_CLASS[m]}">{m}</span> {html.escape(p[7:] or "/")}</a>'
                   for m, p, op in ops)
        out.append("</div>")
    out.append("</div>")
    for tag, ops in by_tag.items():
        out.append(f'<h3 id="tag-{anchor(tag)}">{html.escape(tag)}</h3>')
        for m, path, op in ops:
            scope = (op.get("security") or [{}])[0].get("bearer", [])
            desc = re.sub(r"\n*Requires the `[^`]+` scope\.$", "", op.get("description", "")).strip()
            out.append(f'<div class="op" id="{op["operationId"]}"><div class="op-head"><span class="m m-{METHOD_CLASS[m]}">{m}</span>'
                       f'<code>{html.escape(path)}</code>'
                       + (f'<span class="scope">{html.escape(scope[0])}</span>' if scope else "") + "</div>"
                       f'<p><b>{html.escape(op["summary"])}</b></p>' + (render(desc) if desc else ""))
            query = [p for p in op.get("parameters", []) if p["in"] in ("query", "header")]
            if query:
                out.append("<table><thead><tr><th>Parameter</th><th>Type</th><th></th></tr></thead><tbody>"
                           + "".join(f"<tr><td><code>{html.escape(p['name'])}</code>{' (header)' if p['in'] == 'header' else ''}</td>"
                                     f"<td>{html.escape(type_name(p['schema']))}</td><td>{inline(p.get('description', ''))}</td></tr>" for p in query)
                           + "</tbody></table>")
            body = op.get("requestBody", {}).get("content", {}).get("application/json", {}).get("schema")
            if body:
                req = body.get("required", [])
                out.append(f'<p class="sub">Body (JSON){"" if m == "POST" else ": send only what changes"}</p>'
                           f'<table><thead><tr><th>Field</th><th>Type</th><th></th></tr></thead><tbody>{field_rows(body["properties"], req)}</tbody></table>')
            ok = next((r for c, r in op["responses"].items() if c.startswith("2")), {})
            rs = ok.get("content", {}).get("application/json", {}).get("schema")
            if rs:
                data_s = rs["properties"]["data"]
                is_list = data_s.get("type") == "array"
                ref = data_s["items"] if is_list else data_s
                if "$ref" in ref:
                    name = ref["$ref"].rsplit("/", 1)[-1]
                    props, what = schema_props(spec, ref)
                    out.append(f'<details><summary>Response: {"a list of " if is_list else ""}{html.escape(name)}</summary>'
                               f'<p>{html.escape(what)}</p><table><thead><tr><th>Field</th><th>Type</th><th></th></tr></thead>'
                               f'<tbody>{field_rows(props)}</tbody></table></details>')
            elif "204" in op["responses"]:
                out.append("<p>Returns 204 No Content.</p>")
            cmd = "curl -s" + (f" -X {m}" if m != "GET" else "") + ' -H "Authorization: Bearer $ALIGN_KEY"'
            if body:
                keys = [k for k in body["properties"] if k in body.get("required", [])] or list(body["properties"])[:2]
                example = {k: sample(k, body["properties"][k]) for k in keys}
                cmd += (' -H "Content-Type: application/json"' + (' -H "Idempotency-Key: $(uuidgen)"' if m == "POST" else "")
                        + " \\\n  -d '" + json.dumps(example) + "'")
            cmd += " \\\n  " + base + re.sub(r"\{(\w+)\}", r"<\1>", path)
            out.append(f"<pre><code>{html.escape(cmd)}</code></pre></div>")
    return "".join(out)



def url_of(slug):
    """A page's public address (the home page is the site's root)."""
    return SITE + "/" if slug == "index" else f"{SITE}/{slug}.html"


def seo(slug, description):
    """2.7.8: what search engines read in the head: the page's one address (canonical), its share card details, and
    on the home page a description of the software (schema.org SoftwareApplication). The 404 page isn't indexed."""
    esc = html.escape
    if slug == "404":
        return '<meta name="robots" content="noindex">\n'
    out = (f'<link rel="canonical" href="{esc(url_of(slug))}">\n<meta property="og:url" content="{esc(url_of(slug))}">\n'
           f'<meta property="og:type" content="website">\n<meta property="og:site_name" content="MSP Align">\n')
    if slug == "index":
        app = {"@context": "https://schema.org", "@type": "SoftwareApplication", "name": "MSP Align", "url": SITE + "/",
               "description": description, "applicationCategory": "BusinessApplication", "operatingSystem": "Linux (Debian 13), Docker",
               "softwareVersion": version(), "license": "https://www.gnu.org/licenses/agpl-3.0.html", "isAccessibleForFree": True,
               "offers": {"@type": "Offer", "price": "0", "priceCurrency": "USD"}, "downloadUrl": REPO, "codeRepository": REPO,
               "image": SITE + "/brand/social.png", "screenshot": SITE + "/screenshots/dashboard.png"}
        # in a <script>: every "<" is written as its JSON escape \u003c, so nothing in it ("</script>", "<!--") can end
        # or change the script block; JSON readers decode it back to "<"
        out += '<script type="application/ld+json">' + json.dumps(app, ensure_ascii=False).replace("<", "\\u003c") + "</script>\n"
    return out


def sitemap(slugs):
    """2.7.8: sitemap.xml (every page, the home page first) and robots.txt pointing to it. No lastmod: the build
    can't tell when a page last changed (the build date would mark every page changed on every deploy, and search
    engines stop trusting a lastmod that is always new)."""
    rows = "".join(f"  <url><loc>{html.escape(url_of(s))}</loc></url>\n" for s in slugs)
    with open(os.path.join(OUT, "sitemap.xml"), "w", encoding="utf-8") as f:
        f.write('<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n' + rows + "</urlset>\n")
    with open(os.path.join(OUT, "robots.txt"), "w", encoding="utf-8") as f:
        f.write(f"User-agent: *\nAllow: /\n\nSitemap: {SITE}/sitemap.xml\n")


def contents(body):
    """"On this page": the page's second-level headings, when there are enough to be worth it."""
    heads = re.findall(r'<h2 id="([^"]+)">(.*?)</h2>', body)
    if len(heads) < 3:
        return ""
    return '<nav class="toc" aria-label="On this page"><b>On this page</b>' + "".join(f'<a href="#{i}">{re.sub(r"<[^>]+>", "", t)}</a>' for i, t in heads) + "</nav>"


RELEASE = re.compile(r"\*\*((?:(?!\*\*).)+?)\*\*[:.]?\s*(.*)", re.S)   # an entry's bold headline and its text
# "(2.14.0, beta)", "(redesigned in 1.7)", "(Veeam Service Provider Console, 1.8)" at the end of a headline
STAMP = re.compile(r"^(.*?)\s*\(([^()]*?)(\d+\.\d+(?:\.\d+)?)([^()]*)\)\s*[:.]*$", re.S)


def note(t):
    """A release note's text as HTML: its lists are indented by two under the entry, where Markdown wants a blank line first
    and four for the next level."""
    lines, was = [], False
    for ln in re.sub(r"^  ", "", t, flags=re.M).strip().split("\n"):
        item = re.match(r"( *)- ", ln)
        if item and not was:
            lines.append("")
        lines.append(" " * len(item[1]) + ln if item else ln)
        was = bool(item) or (was and ln.startswith(" "))
    return render(rewrite_links("\n".join(lines), "."))


def releases(md):
    """2.55.0 What's new: README's list as one line per release (version and headline) that opens for its text, under a
    heading per major version. The list ends with entries that describe a part of the app (from the first one without a
    version on); they come last. Each opens from its address, releases.html#2.55.0."""
    entries = [e for e in re.split(r"^- ", md, flags=re.M)[1:] if e.strip()]
    out, seen, parts, major = [], {}, [], None
    row = lambda rid, ver, title, label, body, is_open=False: (
        f'<details class="rel" id="{rid}"{" open" if is_open else ""}><summary>{f"""<span class="v">{ver}</span>""" if ver else ""}<span>{html.escape(title)}'
        + (f' <small>{html.escape(label)}</small>' if label else "") + f'</span></summary><div class="b{"" if ver else " wide"}">{body}</div></details>')
    for e in entries:
        m = RELEASE.match(e)
        if not m:
            sys.exit(f"docs: an entry under What's new doesn't start with a **headline**: {e[:80]!r}")
        head = re.sub(r"[`*\n]+", lambda x: " " if "\n" in x[0] else "", m[1]).strip()
        v = STAMP.match(head)
        title = (v[1] if v else head).rstrip(":. ")
        label = re.sub(r"^[\s,]+|[\s,]+$", "", re.sub(r"^(redesigned )?in $", "", v[2]) + (v[4] if v else "")) if v else ""
        body = note(m[2])
        if body.startswith("<p>") and body[3:4].isalpha():
            body = body[:3] + body[3].upper() + body[4:]   # it followed "Headline:"
        if len(title) > 120 or re.search(r"\n- ", body):
            sys.exit(f"docs: What's new: {title[:80]!r}: the headline is too long, or its list didn't come out as one")
        if parts or not v:   # a part of the app
            parts.append(row(f"part-{len(parts) + 1}", "", title, (v[2] + v[3] + v[4]).strip() if v else "", body))
            continue
        ver = v[3]
        if ver.split(".")[0] != major:
            major = ver.split(".")[0]
            out.append(f'<h2 id="version-{major}">Version {major}</h2>')
        seen[ver] = seen.get(ver, 0) + 1
        out.append(row(ver if seen[ver] == 1 else f"{ver}-{seen[ver]}", ver, title, label, body, len(seen) == 1 and seen[ver] == 1))
    if len(seen) < 50 or not parts:
        sys.exit(f"docs: {len(seen)} releases and {len(parts)} parts found under What's new: is each entry \"- **Headline (version):** text\"?")
    return "".join(out) + '<h2 id="parts">Each part of the app</h2><p>What each area does, with the version that brought it where it\'s noted.</p>' + "".join(parts)


def plain(h):
    """The words of some HTML."""
    return re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", h))).strip()


def index_entries(slug, title, body):
    """What search looks through (search.json) for one page: each section by its heading, each release on its own."""
    out = []
    if slug == "releases":
        out.append({"u": "releases.html", "p": title, "h": title, "t": "Release notes and changelog: every version, newest first."})
        for rid, summary, text in re.findall(r'<details class="rel" id="([^"]+)"[^>]*><summary>(.*?)</summary><div class="b"[^>]*>(.*?)</div></details>', body, re.S):
            out.append({"u": f"releases.html#{rid}", "p": title, "h": plain(summary), "t": plain(text), "v": 1})
        return out
    bits = re.split(r'<h[23] id="([^"]+)">(.*?)</h[23]>', body)
    out.append({"u": f"{slug}.html", "p": title, "h": title, "t": plain(bits[0])[len(title):].strip()})
    for i in range(1, len(bits), 3):
        out.append({"u": f"{slug}.html#{bits[i]}", "p": title, "h": plain(bits[i + 1]), "t": plain(bits[i + 2])})
    return out


def check_site():
    """2.55.0 Every link between the site's pages, and every picture, leads somewhere: a build that breaks one fails."""
    pages, bad = {}, []
    for f in os.listdir(OUT):
        if f.endswith(".html"):
            with open(os.path.join(OUT, f), encoding="utf-8") as fh:
                pages[f] = fh.read()
    ids = {f: set(re.findall(r'\bid="([^"]+)"', t)) for f, t in pages.items()}
    for f, t in pages.items():
        for u in re.findall(r'\b(?:href|src|srcset|poster)="([^"]+)"', t):
            u = html.unescape(u)
            if re.match(r"[a-z]+:|/$", u):
                continue
            path, _, frag = u.partition("#")
            path = path.partition("?")[0] or f
            if not os.path.exists(os.path.join(OUT, path)) or (frag and path in ids and frag not in ids[path]):
                bad.append(f"{f}: {u}")
        bad += [f"{f}: a picture without a description" for i in re.findall(r"<img\b[^>]*>", t) if 'alt="' not in i]
    if bad:
        sys.exit("docs: broken links or pictures:\n  " + "\n  ".join(sorted(set(bad))[:40]))


def page(slug, title, body, description):
    """One page of the site: the template filled with the page's title, description, search details (seo()), the
    menu with this page marked, and its body."""
    with open(os.path.join(HERE, "template.html"), encoding="utf-8") as f:
        tpl = f.read()
    titles = {s: t for s, t, _, _ in PAGES}
    nav = "".join(f"<b>{html.escape(g)}</b>" + "".join(f'<a href="{s}.html"{CURRENT if s == slug else ""}>{html.escape(titles[s])}</a>' for s in slugs)
                  for g, slugs in GROUPS)
    toc = "" if slug in ("index", "404", "api") else contents(body)
    if slug != "index":
        body = f"<article>{body}</article>"
    full_title = HOME_TITLE if slug == "index" else f"{title} · MSP Align"
    return (tpl.replace("{{title}}", html.escape(full_title))
               .replace("{{description}}", html.escape(description))
               .replace("{{seo}}", seo(slug, description))
               .replace("{{nav}}", nav)
               .replace("{{home_current}}", ' aria-current="page"' if slug == "index" else "")
               .replace("{{here}}", "404.html" if slug == "404" else "")
               .replace("{{body_class}}", "home" if slug == "index" else "doc" + (" has-toc" if toc else ""))
               .replace("{{wrap}}", "" if slug == "index" else "wrap")
               .replace("{{toc}}", toc)
               .replace("{{version}}", html.escape(version()))
               .replace("{{repo}}", REPO)
               .replace("{{suggest}}", SUGGEST)
               .replace("{{edit}}", html.escape(edit_url(slug)))
               .replace("{{base}}", '<base href="/">\n' if slug == "404" else "")
               .replace("{{body}}", body))  # last, so text in a page can't fill the other placeholders


# ---- the home page (2.2.2, rebuilt in 2.55.0): a landing page; the details live on the other pages
# Small line icons (24x24, stroke = currentColor), drawn for this page
ICONS = {
    "lifecycle": '<path d="M21 12a9 9 0 1 1-3-6.7"/><path d="M21 4v5h-5"/><path d="M12 7v5l3 2"/>',
    "target": '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.5"/>',
    "roadmap": '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4M7 13h4M7 17h8"/>',
    "report": '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 18v-3M12 18v-6M16 18v-4"/>',
    "portal": '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18.5 20a6.5 6.5 0 0 0-3-5.5"/>',
    "shield": '<path d="M12 2l8 3v6c0 5-3.4 9.3-8 11-4.6-1.7-8-6-8-11V5z"/><path d="M8.5 12l2.5 2.5 4.5-5"/>',
    "pen": '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
    # 2.32.1 (docs) AI: a sparkle
    "spark": '<path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/>',
    "key": '<circle cx="7.5" cy="15.5" r="4.5"/><path d="M10.7 12.3L21 2M17 6l3 3M14.5 8.5l2 2"/>',
    "plug": '<path d="M9 2v6M15 2v6M6 8h12v3a6 6 0 0 1-12 0zM12 17v5"/>',
    "server": '<rect x="3" y="3" width="18" height="7" rx="2"/><rect x="3" y="14" width="18" height="7" rx="2"/><path d="M7 6.5h.01M7 17.5h.01"/>',
    "lock": '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
    "pulse": '<path d="M3 12h4l2.5-6 4 12 2.5-6H21"/>',
    "box": '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
    "search": '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
    "check": '<path d="M12 2l2.4 2.2 3.2-.4.9 3.1 2.8 1.6-1.2 3 1.2 3-2.8 1.6-.9 3.1-3.2-.4L12 22l-2.4-2.2-3.2.4-.9-3.1-2.8-1.6 1.2-3-1.2-3 2.8-1.6.9-3.1 3.2.4z"/><path d="M8.5 12l2.5 2.5 4.5-5"/>',
}


def icon(name):
    return (f'<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" '
            f'stroke-linejoin="round" aria-hidden="true">{ICONS[name]}</svg>')


# 2.55.0 The home page follows the work: find, plan, meet, report. (picture in docs/screenshots, its description, heading,
# text, points, link). Plain claims only, each one true of the current release.
STEPS = [
    ("home-attention", "The To do page: everything waiting on the team, each item with an owner, a snooze and a button to the fix", "Find", "See what needs attention",
     "Align reads your PSA, RMM, backup and security tools every hour and puts what it finds in one list, next to your team's own action items.",
     ["Failed backups, missed service levels, renewals and devices past end of life", "An owner for each item, and a snooze that ends early when something Align found gets worse", "One health score for every client, worst first"], ("lifecycle.html", "How lifecycle dates work")),
    ("home-plan", "A client's roadmap: projects and device replacements by quarter, with each year's budget above", "Plan", "Plan it, and know the cost",
     "Projects, hardware replacements and support dates land on a three-year roadmap. The budget follows by itself.",
     ["Drag a project or a device to another quarter, and the budget moves with it", "Licensing, contracts and running costs beside one-time work", "Gaps against your own standards become projects in a click"], ("screenshots.html", "See every screen")),
    ("home-meeting", "A quarterly business review being run: the agenda and notes beside the projects waiting for a decision and the action items", "Meet", "Run the review from one page",
     "Prepare, run and wrap up a client meeting in three steps, with the numbers already there.",
     ["An agenda suggested from what's coming up", "Decisions and action items recorded as you talk, and notes that save as you type", "The next meeting booked before you leave"], ("releases.html#2.53.0", "About guided meetings")),
    ("home-portal", "The client portal: the plan as the client sees it, with two proposed projects to approve or decline", "Report", "Give clients a plan they understand",
     "A business review pack in one click, and a portal where clients follow the plan and approve it.",
     ["The pack starts with a summary and what changed since the last review", "Clients approve projects, sign documents, and see their devices, budget and (with ITFlow) tickets", "Your logo and colors on all of it"], ("faq.html#what-do-clients-see", "What clients see")),
]
FEATURES = [
    ("target", "Alignment reviews", "Score every client against your own standards, and follow the score over time."),
    ("shield", "Compliance and policies", "CIS, NIST CSF, CMMC, PCI DSS, SOC 2, ISO 27001 and more, with 30 policy templates."),
    ("pen", "Contracts and e-signatures", "Send agreements and documents to sign online, countersign, and keep the certificate."),
    ("pulse", "Security checks", "Huntress, DNSFilter, awareness training, Microsoft 365 and Google Workspace, checked by itself."),
    ("key", "Licensing and renewals", "Every license and contract with its cost and dates, so nothing renews unnoticed."),
    ("box", "Tech closet", "Spare parts, loaners and spare computers, checked out to people."),
    ("spark", "Optional AI", "Reads vendor invoices, checks policies and drafts review summaries. Nothing changes until you accept it."),
    ("search", "Quick to get around", "Ctrl K finds any client, device, page or setting. Lists sort, save your views and work on a phone."),
    ("plug", "API and automation", "A REST API for n8n, Zapier, Power Automate and your own scripts."),
]
# what it connects to, by kind; "beta" ones only read (docs/PROVIDERS.md)
TOOLS = [
    ("PSA", ["ITFlow", "HaloPSA (beta)"]),
    ("RMM", ["NinjaOne", "Tactical RMM (beta)", "Datto RMM (beta)"]),
    ("Backup", ["Veeam Service Provider Console"]),
    ("Microsoft and Google", ["Microsoft 365", "Google Workspace"]),
    ("Security and training", ["Huntress", "DNSFilter", "Huntress SAT", "KnowBe4 (beta)"]),
    ("Warranties", ["Dell", "Lenovo"]),
    ("Email", ["Microsoft 365", "Google Workspace", "SMTP"]),
    ("AI, if you want it", ["Claude", "OpenAI", "Grok", "Gemini", "Ollama"]),
]
TRUST = [
    ("server", "Your server, your data", "Runs on your own Debian VM or in Docker. No telemetry, no cloud account."),
    ("lock", "Locked down", "Two-factor sign-in (or your Microsoft 365 sign-in), a tamper-evident audit log, and encrypted secrets and backups."),
    ("check", "Safe updates", "A Debian server updates with one click, and installs only releases signed with the project's key."),
]
# questions from docs/FAQ.md shown on the home page, by their exact words
ASK = ["What does it cost?", "Do I need a PSA?", "Does it change anything in my PSA or RMM?", "Does it send anything to the developers?", "Can I try a new version on my real data first?"]


def faq_answers():
    """ASK with their answers from docs/FAQ.md, so the home page never says something else."""
    md = read("docs/FAQ.md")
    out = []
    for q in ASK:
        m = re.search(r"^\*\*" + re.escape(q) + r"\*\*\n(.+?)(?=\n\n|\Z)", md, re.S | re.M)
        if not m:
            sys.exit(f"docs: docs/FAQ.md has no question {q!r} (shown on the home page)")
        out.append((q, render(rewrite_links(m[1], "docs"))))
    return out


def home_body(install):
    """The home page (2.55.0): the tour, the four steps with a picture each, the rest in short, tools, safety, how to install."""
    esc = html.escape
    grid = lambda rows: "".join(f"<div>{icon(i)}<h3>{esc(t)}</h3><p>{esc(d)}</p></div>" for i, t, d in rows)
    steps = "".join(
        f'<div class="step"><div class="words"><p class="n">{k}. {esc(n)}</p><h3>{esc(h)}</h3><p>{esc(t)}</p><ul>{"".join(f"<li>{esc(x)}</li>" for x in pts)}</ul>'
        f'<p style="margin:18px 0 0"><a href="{u}">{esc(l)} →</a></p></div><a href="screenshots.html" tabindex="-1" aria-hidden="true"><img src="screenshots/{pic}.webp" alt="{esc(alt)}" width="2360" height="1480" loading="lazy" decoding="async"></a></div>'
        for k, (pic, alt, n, h, t, pts, (u, l)) in enumerate(STEPS, 1))
    beta = lambda t: esc(t).replace(" (beta)", " <small>beta</small>")
    tools = "".join(f"<div><dt>{esc(k)}</dt><dd>{', '.join(beta(t) for t in v)}</dd></div>" for k, v in TOOLS)
    titles = {s: t for s, t, _, _ in PAGES}
    docs = "".join(f'<div><h3>{esc(g)}</h3>{"".join(f"""<a href="{s}.html">{esc(titles[s])}</a>""" for s in slugs)}</div>' for g, slugs in GROUPS)
    qa = "".join(f"<details><summary>{esc(q)}</summary><div>{a}</div></details>" for q, a in faq_answers())
    return (
        '<section class="hero"><div class="in"><div>'
        '<p class="eyebrow">Free, open-source vCIO software for MSPs</p>'
        '<h1>Every client\'s IT plan, <span>in one place.</span></h1>'
        '<p class="sub">MSP Align brings in your clients, devices and backups, shows what needs replacing and what it will cost, '
        'and turns it into roadmaps, budgets and business reviews your clients understand.</p>'
        '<p class="cta"><a class="button" href="install.html">Install it free</a><a class="button secondary" href="screenshots.html">See screenshots</a></p>'
        '<ul class="facts"><li>Runs on your own server</li><li>No license keys or user limits</li><li>Demo clients included</li></ul></div>'
        # 2.7.3: a short muted video tour (tools/docs/screenshots.py video), looping, with controls to pause it; it
        # only starts by itself for visitors who haven't asked for less motion (site.js; not without JavaScript)
        '<figure class="tour"><video id="tour" muted loop playsinline controls preload="metadata" width="1280" height="800" '
        'poster="screenshots/tour-poster.jpg" aria-label="A one-minute tour of MSP Align: the dashboard, the work list, Ctrl K search, a client\'s health and '
        'security, editing a device beside the list, the roadmap, the budget, a business review being run, the QBR pack and dark mode">'
        '<source src="screenshots/tour.mp4" type="video/mp4"><source src="screenshots/tour.webm" type="video/webm"></video>'
        '<figcaption>A one-minute tour, with made-up demo clients</figcaption></figure></div></section>'
        '<section class="sec" id="what"><div class="in"><h2>The vCIO work, start to finish</h2>'
        f'<p class="lead">From the first warning to the signed-off plan, without the spreadsheets.</p>{steps}</div></section>'
        f'<section class="sec alt"><div class="in"><h2>And the rest of the job</h2><p class="lead">All included, and what you don\'t use stays out of the way.</p><div class="more">{grid(FEATURES)}</div></div></section>'
        '<section class="sec"><div class="in"><h2>Works with your tools</h2>'
        '<p class="lead">Connect the ones you have. Clients can also come from a CSV file or be added by hand, so you can start with none.</p>'
        f'<dl class="tools">{tools}</dl><p style="margin:26px 0 0"><a href="providers.html">How connections work →</a></p></div></section>'
        f'<section class="sec safe"><div class="in"><h2>Your clients\' data stays with you</h2><p class="lead">It lives on your server. Nothing is sent to the developers.</p><div class="more">{grid(TRUST)}</div>'
        '<p style="margin:32px 0 0"><a href="security.html">How client data is protected →</a></p></div></section>'
        '<section class="sec" id="install"><div class="in start"><div><h2>Up and running in minutes</h2><p class="lead" style="margin-bottom:22px">On a fresh Debian 13 VM, run this one command. It asks a few questions and does the rest.</p></div>'
        f'<div><pre><code>{esc(install)}</code></pre><p class="after">Needs 2 CPUs, 4 GB of memory and 20 GB of disk. '
        '<a href="install.html">Install guide</a> · <a href="docker.html">Use Docker instead</a> · <a href="test-server.html">Set up a test server</a></p></div></div></section>'
        f'<section class="sec alt"><div class="in start"><div><h2>Questions</h2><p class="lead"><a href="faq.html">All questions →</a></p></div><div class="qa">{qa}</div></div></section>'
        f'<section class="sec"><div class="in"><h2>Documentation</h2><p class="lead">Everything from the first install to writing your own connector.</p><div class="docs-list">{docs}</div></div></section>'
        '<section class="sec alt" id="ideas"><div class="in"><h2>Have an idea?</h2>'
        '<p class="lead">Tell us what you\'re trying to do and how you do it today. It needs a free GitHub account; leave out client names and data.</p>'
        f'<p class="cta"><a class="button" href="{SUGGEST}">Suggest a feature</a><a class="button secondary" href="{REPO}/discussions">Talk it through first</a></p>'
        f'<p class="after" style="color:var(--muted)">Found a bug? <a href="{REPO}/issues/new/choose">Report it</a>. A security problem? Report it '
        f'<a href="{REPO}/security/advisories/new">privately</a>.</p></div></section>')


def edit_url(slug):
    for s, _, src, _ in PAGES:
        if s == slug:
            return f"{REPO}/blob/main/{src[1] if src[0] == 'file' else 'README.md'}"
    return f"{REPO}/blob/main/README.md"


def main():
    sec = readme_sections()
    if os.path.isdir(OUT):
        shutil.rmtree(OUT)
    os.makedirs(OUT)
    found = []   # search.json

    for slug, title, (kind, what), summary in PAGES:
        if kind == "readme":
            missing = [h for h in what if h not in sec]
            if missing:
                sys.exit(f"docs: README.md has no section {missing[0]!r} (needed for {slug}.html)")
            md = f"# {title}\n\n" + "\n\n".join((f"## {h}\n" if len(what) > 1 else "") + sec[h] for h in what)
            src_dir = "."
        else:
            md = read(what)
            src_dir = os.path.dirname(what)
            if slug == "faq":   # 2.55.0: each question is a heading, so search and links can lead to it
                md = re.sub(r"^\*\*(.+?\?)\*\*\n", r"### \1\n\n", md, flags=re.M)
        body = render(rewrite_links(md, src_dir)) if slug != "releases" else f"<h1 id=\"whats-new\">{html.escape(title)}</h1><p>Newest first. Open one for the details.</p>" + releases(sec[what[0]])
        if API_MARK in body:
            api = api_data()
            body = body.replace(API_MARK, api_reference(api))
            with open(os.path.join(OUT, "openapi.json"), "w", encoding="utf-8") as f:
                json.dump(api["openapi"], f, indent=2, ensure_ascii=False)
        found += index_entries(slug, title, body)
        with open(os.path.join(OUT, slug + ".html"), "w", encoding="utf-8") as f:
            f.write(page(slug, title, body, summary))

    # Home (2.2.2: its own landing page, home_body); the README must still have an intro and the install command
    # (HTML blocks, like the logo at the top of the README, aren't the intro)
    intro = next((p for p in sec[""].split("\n\n") if p.strip() and not p.startswith(("#", ">", "<"))), None)
    install = re.search(r"```bash\n(curl [^\n]+install\.sh[^\n]*)\n```", sec["Install (fresh Debian 13 VM)"])
    if not intro or not install:
        sys.exit("docs: README.md needs an intro paragraph and a ```bash curl ... install.sh``` block under Install")
    install = install.group(1)
    body = home_body(install)
    with open(os.path.join(OUT, "index.html"), "w", encoding="utf-8") as f:
        f.write(page("index", "MSP Align", body, HOME_DESCRIPTION))

    # 2.55.0 the pages' style, script and search, and the app's own font
    for f in ("site.css", "site.js"):
        shutil.copy(os.path.join(HERE, f), os.path.join(OUT, f))
    shutil.copy(os.path.join(ROOT, "public/vendor/inter/inter-latin-wght-normal.woff2"), os.path.join(OUT, "inter-latin.woff2"))
    shutil.copy(os.path.join(ROOT, "public/vendor/inter/LICENSE"), os.path.join(OUT, "inter-license.txt"))
    with open(os.path.join(OUT, "search.json"), "w", encoding="utf-8") as f:
        json.dump(found, f, ensure_ascii=False, separators=(",", ":"))

    # 2.2.2 brand: the app's own icon and logos, plus docs/brand (the logo with its tagline, the link-preview image)
    for f in ("icon.png", "apple-touch-icon.png", "logo.png", "logo-dark.png"):
        shutil.copy(os.path.join(ROOT, "public/assets", f), os.path.join(OUT, f))
    shutil.copytree(os.path.join(ROOT, "docs/brand"), os.path.join(OUT, "brand"))
    if os.path.isdir(os.path.join(ROOT, SHOTS)):
        shutil.copytree(os.path.join(ROOT, SHOTS), os.path.join(OUT, "screenshots"))
    with open(os.path.join(OUT, "404.html"), "w", encoding="utf-8") as f:
        f.write(page("404", "Not found", '<h1>Page not found</h1><p><a href="index.html">Back to the documentation</a></p>',
                     "Page not found"))
    sitemap(["index"] + [slug for slug, _, _, _ in PAGES])
    # Latest release, for servers with 'update_check_url' => 'https://mspalign.org/updates' (see scripts/agent.php)
    os.makedirs(os.path.join(OUT, "updates"))
    with open(os.path.join(OUT, "updates", "main.json"), "w") as f:
        json.dump({"version": version()}, f)
    check_site()
    print(f"docs: {len(PAGES) + 2} pages in {OUT}")


if __name__ == "__main__":
    main()
