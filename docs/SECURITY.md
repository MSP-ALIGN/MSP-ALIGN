# MSP Align security

This document describes how MSP Align protects the client information it holds, how the app and its server are
hardened, what the security audits found, and what the operator (the MSP running it) is responsible for outside the
application.

MSP Align holds a lot about your clients: who they are, what they run, what it costs and what's planned. It is
built on a few principles: every account signs in with two-factor, each person sees only what their role or client
allows, everything that matters is in a tamper-evident audit log, secrets and backups are encrypted, and updates
are installed only when they're signed with the project's release key.

## What Align stores

- Client names, addresses and contacts
- Device inventory
- Licensing and budgets
- Meeting agendas and notes
- Compliance assessments and policy documents
- Contracts (2.2): the agreements you upload, the contracts made from them and their signed PDFs, and for each
  signature the signer's name, title and email, their drawn or typed signature, and the time, IP address and browser
  they signed from

It isn't designed to hold regulated personal data such as health records, payment card numbers or government
IDs. Keep that kind of information out of notes, meeting notes and documents.

## Core controls

| Area | How Align handles it |
|---|---|
| **Individual accounts** | Every staff and client-portal user has an individual account. There are no shared logins. |
| **Access control** | Staff roles: viewer < tech < admin. Client-portal users are scoped to one client and to the sections ticked for them. They have a separate session cookie and user table, and every portal query uses the signed-in user's own client ID, never an ID from the URL. |
| **Emergency access** | `sudo align user:reset-password --email=… --clear-2fa` on the server. It issues a one-time password that must be changed at next sign-in, is written to the audit log and raises a security alert (2.2.1). |
| **Automatic sign-out** | Idle timeout defaults to 15 minutes (Settings → General, 5–60 minutes). Absolute session limit defaults to 12 hours. The browser warns one minute before sign-out and signs the page out itself, so nothing stays on screen. The tabs of one sign-in share the idle clock: working in one tab keeps the others signed in, and signing out in one signs out the others. The server enforces both limits independently. |
| **Encryption** | **At rest:** MariaDB tables, the redo log, temp files and Aria tables are encrypted with a key file readable only by `mysql`. API keys (the AI provider's (2.29.0), NinjaOne, Tactical RMM, the Datto RMM secret key, each client's KnowBe4 token, ITFlow, the HaloPSA client secret, Veeam, Dell, Lenovo), the Microsoft 365 client secret, certificate key and refresh token, the Google service-account key, OAuth client secret and refresh token, the SMTP password, and 2FA secrets are also encrypted in the application with libsodium, using `app_key`. **Backups:** encrypted with age to a public key; the private key is kept offline. |
| **Audit log** | Everything is logged: sign-ins, failures and timeouts; every change; exports and reports; client-portal actions. So are views of client records: overview, contacts, devices (including unassigned hardware), documents and document lists, contracts, meetings, compliance, client-portal users and portal pages, and every view of an onboarding page, each logged once per 15 minutes per session. An audit entry for a change made inside a database transaction is kept only if the change is kept (2.2.1). Each entry is sealed with an HMAC over its contents and the previous entry's hash, and the log's start and end markers have a seal of their own (1.45), so edits, insertions and deletions are detected, including entries cut off either end (Administration → Audit log, `align audit:verify`, and the nightly job). The nightly job also keeps the newest entry it saw outside the database, in the root agent's own folder, and checks it is still there the next night, so an old copy of the log written back is caught too. Entries are kept 6 years. The audit page checks every entry added since the last full check each time it opens; the whole chain is checked nightly and on demand (**Check the whole log**). Entries can be filtered by person, kind of action and text. |
| **Integrity** | The hash-chained audit log, CSRF tokens on every form, and a strict allowlist HTML sanitizer for documents. Document versions are kept with full history. |
| **Sign-in and two-factor** | Two-factor sign-in (TOTP) is **required** for every staff and portal account; no data is shown until it's set up. Each code works only once. Passwords must be at least 12 characters (counted as characters, not bytes) and aren't allowed to be common passwords or contain the user's name, any part of it, or their email. Authenticator keys are at least 128 bits. They're hashed with Argon2id. After 5 failed attempts an account is locked for 15 minutes (10 from one IP address, across accounts; an IPv6 client counts per /64, since 2.2.1), and fail2ban bans repeat offenders at the firewall. Wrong codes after a correct password are counted per account (2.2.1): admins get a security alert at 5 in a row and every 25 after, and at 50 the password is replaced with a random one and every session ended, since someone is guessing codes with a known password. Attempts are counted before the password is checked, so parallel guesses can't get past the limit, and the password check when changing your password is counted the same way. Changing a password or resetting 2FA ends every other session. Moving 2FA to a new phone needs a code from the current one. After the code, a browser can be remembered for up to 30 days (14 by default; Settings → General → Security, 0 turns it off): on it the password is still asked for, only the code is skipped. Only a hash of its random 256-bit cookie (`HttpOnly`, `Secure`, `SameSite=Strict`) is stored, and it stops working when the person changes their password or authenticator, signs out everywhere, has 2FA reset or is disabled. Each person sees and can forget their remembered browsers on their Account page; sign-ins that skipped the code say so in the audit log (with the browser's number from that list). Setting the days to 0 forgets every remembered browser at once. Confirming a restore always asks for the code. On a remembered browser a sign-in is the password plus that browser's cookie until the days run out; if your own policy or your cyber insurance requires a code at every sign-in, set it to 0. When an admin removes someone's 2FA, their password is replaced by a one-time password too, so whoever knew the old password can't set up their own authenticator. For client-portal users the password is cleared and a new link issued. |
| **Sign in with Microsoft 365 (2.43.0)** | Optional, admin-only (Settings → Sign-in). Staff sign in through a single-tenant Entra app Align creates in your tenant (OpenID Connect authorization code with PKCE, state and nonce; the id token's signature, issuer, tenant, audience, lifetime and nonce are all checked). Only existing Align users can sign in. At the first sign-in an account is linked when the directory's sign-in name or mail address for that Microsoft account (looked up in Graph, not taken from the token) is its Align email, then by the Microsoft object id; guest accounts are refused, administrator accounts are linked only by Test sign-in or by another admin, and every link raises a security alert. The break-glass admin can't be demoted, disabled or have its 2FA removed while sign-in is on. While it's on, passwords are refused for everyone except one break-glass admin (password plus 2FA; every use is audited and raises a security alert), and Microsoft's MFA takes the place of Align's 2FA. Each signed-in account is checked with Microsoft Graph at least every 5 minutes, and a background check covers idle sessions: an account blocked or deleted in Microsoft 365, or whose sessions were revoked in Entra, is signed out of Align, audited and reported to admins. If Microsoft can't be reached, sessions keep working for 30 minutes after the last good answer, then have to sign in again. |
| **Connections** | TLS 1.2 or 1.3 only, with forward-secret AEAD ciphers. HSTS is on. Cookies are `Secure`, `HttpOnly` and `SameSite=Lax`, and carry the `__Host-`/`__Secure-` prefix. The ITFlow and Veeam connections must use `https://`; the ITFlow key goes in the `X-API-Key` header, never in an address (where access logs would keep it) or a request body (2.43.0; needs ITFlow 26.12 or later). Email goes to Microsoft 365 over HTTPS through Microsoft Graph with OAuth 2.0 (client credentials with a secret or certificate, or authorization code with PKCE); With Google Workspace, mail goes over HTTPS through the Gmail API and invitations through the Google Calendar API, using a service account with domain-wide delegation (signed JWT) or authorization code with PKCE. With an SMTP server, mail goes over STARTTLS or TLS; its password, if any, is encrypted with `app_key` and never sent without encryption. Email bodies are cleared after the retention period set on Integrations → Email (30 days by default) and one-time invite/reset links are wiped as soon as they are sent. In proxy mode Apache and the firewall accept connections only from the proxy. |

## Application hardening

**Headers**

- Content Security Policy: no inline scripts, `object-src 'none'`, `frame-ancestors 'none'`
- `X-Frame-Options: DENY` and `nosniff`
- `Referrer-Policy: same-origin`, and `no-referrer` on secret-link pages (invites, onboarding, signing, calendar feeds; 2.2.1; document acknowledgments, compliance questions and (2.44.0) document details sent to the client). Those links are also kept out of the web server's access log.
- `Permissions-Policy`
- COOP and CORP set to `same-origin`
- `Cache-Control: no-store` on every page, so client data isn't cached by browsers or proxies

**Input and output**

- All SQL uses bound parameters.
- All output is escaped.
- Redirect targets are same-site paths only.
- CSV exports neutralize spreadsheet formulas.

**Uploads**

- Uploaded images (pictures and the brand logo) are checked, re-encoded and served with a sandbox CSP.
- SVG is refused.
- Contract PDFs (2.2) are up to 25 MB, must start as a PDF, are never stored under a name from the upload, and are
  served with a sandbox CSP (see Contracts below).
- Feedback (2.27.0) is off until an admin turns it on (2.27.1, Settings → General); while off, its pages answer
  404 (admins are sent to the setting). Screenshots are PNG or JPEG only, up to 5 MB, checked by their content,
  re-encoded under a random name, shown only to signed-in staff and served with nosniff and a sandbox CSP. Reports
  are visible to all staff, changed only by admins, limited to 20 an hour per person, and the page a report was
  sent from is kept only when it's a path on this site.
- AI (2.29.0) is off until an admin chooses a provider and switches it on (Integrations → AI), and always off on a
  test server. What a feature sends goes to that provider under its terms; Align stores only each request's token
  counts, feature and who asked, never the text. A key belongs to the provider it was entered for: switching
  providers needs the new provider's key, so a key is never sent to another company. A monthly token limit is a
  hard stop for everyone (tokens are reserved before each request goes out), with emails to admins at 80% and when
  it stops. Answers are treated as untrusted text. A self-hosted Ollama may use plain http:// only to an address
  on a private network (checked when saved and again on the address connected to); a public address needs https.
- Yearly compliance reviews (2.60.0): a finished review is a copy with a SHA-256 fingerprint; the app has no way to change it, and says so when the
  database was changed behind its back (somebody who can write to the database could also change the fingerprint: the audit package's
  "Read me" has it too). The portal gets only statuses and the score of reviews staff shared.
- Audit packages (2.60.0, techs and admins): a ZIP with a random name outside the web folder, made as the person who asked, served only through a
  page that checks the role and the client, audited per download, and deleted after 7 days. Documents are read with the client's id, file
  names in the ZIP are cleaned, CSV cells can't run as formulas, links are listed and never fetched, and internal notes are left out unless
  ticked. It holds the client's proof files: send it to the auditor over something you trust.
- AI work in the background (2.59.0): started only by a tech or admin, after the same checks as before, and done as that person
  by a worker process (`align ai:run`, as the web user); if their account was disabled or is no longer a tech or admin by
  then, it's refused. A job holds ids and choices, never a document's text, and every id is looked up again with the
  client's when it runs. Finished jobs are deleted after 30 days. Techs and admins see everyone's jobs.
- What a model answers is still untrusted when it follows a format: every field is checked as before. A request that broke off
  after it was sent counts toward the monthly limit, because the provider may have charged for it.
- AI document reading (2.29.0, techs and admins): uploads are at most 5 files of 10 MB, checked by their content,
  kept under random names only until the review is applied or discarded (14 days at most). Word and Excel files are
  read with ZIP-bomb and XML-entity limits, emails with depth and attachment limits. The documents are sent to the AI
  provider as data between random-boundary markers, with instructions never to follow instructions in them; AI's
  answer is only taken as a fixed set of fields, each type-checked and cut to size, and nothing changes until a person
  ticks it. Only the rows Align offers can be applied (a PSA vendor only with two-way sync), and every change is
  audited as the edit forms audit it.
- AI compliance review (2.30.0, techs and admins): only the client's own active documents can be picked; uploads have
  the same limits and checks as document reading and are kept in their own folder under random names only until the
  review is applied or discarded (14 days at most). Documents go to the AI provider between random-boundary markers
  with the never-follow-instructions rule; so do the facts AI read in them when they are compared with the controls.
  AI's answers are taken only as fixed fields (statuses from a fixed list, cited facts that exist, sizes cut), an
  answer that cites nothing is dropped, and nothing changes until a person ticks it. (2.56.0) Words AI quotes are looked
  up in the document's text; ones that aren't there are never shown or saved as a quote, and a written policy alone never
  marks a technical control Met. Only the rows Align offers can be
  applied, with the checklist's own rules, and every change is audited, marked "from AI review". An answer the
  provider cut off at its length limit is refused, never half-used. The facts AI read are cleared when a review is
  discarded, and 90 days after it was applied (what was applied stays in the checklist).
- Starting and publishing documents (2.58.0): only techs and admins can add a document, publish it, choose which document
  counts as a required one, or say that one needs no signature; the document must belong to the client in the address. A
  new document is never shared in the client portal until somebody says so. Replacing a version that is out for signature
  goes only to the same people, never by email to somebody who was given their link in person, and stops when one of them
  is no longer a contact.
- The compliance checklist (2.57.0) saves each control by itself: every request checks the role (viewers read only), that
  the framework is assigned to the client and that the control is in it. A control's history (who, when, before and
  after) and its notes, evidence text and links are for staff; the client portal and its report name only published
  documents shared there. Files dropped on a control go through the same checks as any uploaded document and start
  unshared; links must be http or https and open without a referrer.
- AI drafting (2.30.0, techs and admins): a template is filled, or a client document updated, with one AI request. It carries
  the client's name, address, phone, website and main contact, and all its client answers (roles with contact details,
  lawyer, insurer and policy number, bank fraud line, tools).
  The source document must be the client's own and the review the client's own (both looked up with the client's id
  from the URL). The source document and the review's facts go to the AI provider between random-boundary markers
  with the never-follow-instructions rule. AI's answer is stored only after the same HTML allowlist as the editor (no
  scripts, event attributes or javascript: links) and is refused when little text is left. A draft is a Draft,
  not shared in the portal. 2.38.1: an update of a Draft page is saved into it as a new version (the text before is
  kept in its history); an Active document or an uploaded file is never changed (its update goes into one Draft copy),
  and a draft edited while AI was writing is not replaced (AI's version becomes a new draft). Audited.
- AI QBR summaries and meeting prep (2.31.0, techs and admins): AI is sent a digest of the client built from
  numbers and short labels (scores, counts, totals, product and project names, dates), never contacts' names,
  email addresses, phone numbers, device names or serial numbers. Titles staff type (projects, renewals, budget lines) are sent as
  written. The digest, the previous meeting's notes and the
  notes being turned into actions go between random-boundary markers with the never-follow-instructions rule. AI's
  text is kept as plain text and escaped wherever it is shown; the QBR summary is printed only in the staff QBR pack,
  never in the client portal's. Actions from notes are taken only as fixed fields (categories, priorities, quarters
  and decisions from Align's own lists, amounts within the columns' limits, real dates, decisions only for the
  client's own open projects that were sent, and from 2.53.0 action items: a title and a real date), nothing changes until a person ticks it, a review is applied once, and
  a follow-up meeting is scheduled without sending invitations. Every change is audited, marked "from meeting notes".
- AI alignment write-ups (2.32.0, techs and admins, finished reviews only): AI is sent the review's score and counts and the standards not met (title, priority, why, how, usual fix, linked roadmap projects with neutral device titles), never the notes on answers, contacts' names, contact details, device names or serials (project titles go as staff typed them). The text is kept as plain text, escaped wherever it is shown, audited, and printed only in the staff QBR pack, never in the client portal.

**Links and tokens**

- The calendar feed is tech/admin only, and carries titles and times only (no agendas or attendees).
- Microsoft 365 email and calendars (2.23.0): the app Align can create for you is single tenant, has a certificate whose key never leaves Align, and only delegated permissions (it can act only as someone who signed in to it). Each person connects only their own Outlook calendar (the account must match their Align email and your tenant); refresh tokens are encrypted, and private Outlook events are kept as times only. Outlook events of connected staff are visible to all staff on Align's calendar.
- The contact review report (2.24.0) shows a client portal user with access to Documents, contacts & meetings their own organization's contacts, which of them can sign in to the portal (active, invited or invite expired), and portal users who aren't in the contact list, so the client can check who has access. Licenses are shown only to users who can see Budget & licensing, and Align's and the PSA's internal contact notes are never included.
- Authenticator setup QR codes (2.24.0) are drawn by Align itself as an inline SVG on the setup page the signed-in person already sees the key on; the key is never sent to an outside service, emailed, logged or put in a URL.
- Invite, reset and calendar tokens are 256-bit, and only their SHA-256 hash is stored. A password change or 2FA reset voids any link still out. A password change, 2FA change, admin reset or "sign out everywhere" also turns off the person's calendar feed link (2.2.1): a new one is made on the Meetings page. A reset link on an account with two-factor asks for the code on the same form before anything changes.
- Onboarding links stop working 7 days after onboarding is complete. Requests sent from one say the name and email were typed, not verified. A link can save contacts 30 times a day, and a client can send 25 requests a day; these limits are counted so parallel posts can't get past them (2.2.1).
- Emailed links use the configured address (`base_url`), never the Host header of an unauthenticated request.
- Secret URLs (calendar feeds, portal invites, onboarding and contract signing links) are kept out of the web
  server's access log (2.2.0 added the last two).

**Errors**

- With `debug => false`, errors only go to the server log. Database and PHP errors from an integration test, a sync step or an invitation are shown and audited as "an internal error"; the details go to the server log.
- A saved API key or SMTP password is only sent to the server it was entered for: changing the address to another server (or turning off SMTP encryption or its certificate check) needs it typed again, and raises a security alert. The email settings form is checked as a whole before anything is saved, and the alert is sent through the mail settings in use before the change (2.2.1). Switching security alerts off sends one last alert.
- Integrations use `https://` only and never connect to loopback, link-local or cloud metadata addresses (private ranges are allowed, for servers on your network); the address is checked again on the connection itself, redirects aren't followed, and a POST isn't retried after a server error (2.2.1). A connector on the same machine needs `allow_local_integrations` in `config.php`.
- Responses from integrations are limited to 128 MB.

## Contracts and e-signatures (2.2)

- **Who can do what.** Techs and admins make, send, countersign and cancel contracts; only admins change templates,
  see a template's PDF or delete a signed contract (typing its number; the audit log keeps a note with the PDF's
  fingerprint). A contract the client signed counts as signed even after it is cancelled (2.2.1). Viewers and client-portal users don't see contracts.
- **Signing links.** Each link is 256 random bits. It is looked up by its SHA-256 hash, and also kept encrypted with
  `app_key` so a reminder can send the same link again: someone with both the database and `app_key` could read a
  live link. Links expire (30 days by default, set per template), stop working when the contract is cancelled, sent
  again or its client deleted, and after signing open only the signer's copy, for 30 days. Signing links are kept
  out of the access log.
- **Emailed code (optional, on by default).** A 6-digit code, valid for 15 minutes, 5 tries per code (counted before
  checking), at most 10 codes a day, 45 seconds apart. Opening the contract, signing, declining and downloading the
  signed copy all need it, tied to the current link.
- **What's signed is fixed.** A contract keeps its own copy of the template. When it's sent, the client's and your
  company's details are frozen with it, so later changes to the client or to Settings don't change what was signed.
  Every status change (send, sign, decline, countersign, cancel) happens only from the state it was checked in, so
  parallel requests can't sign twice or sign a cancelled contract.
- **Signatures.** A drawn signature must be a PNG of at most 2000 x 1000 pixels with some ink, and is re-encoded; a
  typed one is plain text. The signer ticks consent to sign electronically; the time, IP address and browser are kept,
  and printed on the signature certificate with a SHA-256 fingerprint of the content. The certificate says the emailed
  code was entered only when it was entered for the link the signature came through (2.2.1). The signed PDF's own SHA-256 is
  kept, so **Check a signed PDF** tells whether a copy is exactly the signed one.
- **Your PDF.** An uploaded agreement is read by Align's own parser, which refuses encrypted files and has limits
  against malformed or hostile ones (decompressed size, objects, pages, nesting and parsing work). The signed copy is
  your original file byte for byte with an incremental update added: the values and signatures, drawn so the original
  page content can't clip or move them, and the certificate pages. Annotations other than plain links, forms,
  document scripts, automatic actions and attached files are left out of the update, so they can't cover the
  signatures or run in a reader. In the browser the pages are drawn with PDF.js (no scripts, no forms, no eval).
- **Client documents signed in Align (2.38.1).** A written document's approval block is printed with a blank for each
  signer; the signed copy is the PDF that was sent, byte for byte, with an incremental update that writes each
  signer's name, signature and date into those blanks (the same isolated drawing as above) and adds the certificate,
  so the fingerprint of the PDF that was sent still matches. Where the blanks are is decided by Align when it prints
  the PDF; the numbers are stored with the request and kept within the page when stamped.
- **Audited before release.** Five reviewers read every file of 2.2.0 against the same six areas as the 1.45 audit,
  and an independent review checked the fixes. Found and fixed before release: a signed contract could be moved to
  another client, signed details could follow later changes to the client or Settings, the signing link was written
  to the access log, crafted PDFs could slow the server or hide the stamp (clipping, covering annotations), and
  a few smaller races and missing audit entries. `tests/e2e/suites/contracts_e2e.py` checks each fix.
- **Legal.** E-signatures are valid for most business contracts in the US under the ESIGN Act and state UETA laws,
  and Align records the consent and signing trail they rely on. It isn't legal advice: have your attorney review your
  contract wording and signing process.

## REST API (1.27)

- **Off by default.** An admin turns it on under Settings → API; while it's off every request gets 404.
- **Keys, not sessions.** `/api/*` never starts a session or reads cookies, so a browser can't be tricked into making API calls (no CSRF exposure), and no CORS headers are sent. Keys are `msa_<prefix>_<secret>` (32 random characters), shown once and stored only as a SHA-256 hash; the prefix finds the row and the hash is compared in constant time.
- **Least privilege.** Each key has read / write scopes per area and can be limited to specific clients; anything outside them answers 404 so ids can't be probed. Only admins create, change or revoke keys, and those actions are audited.
- **Expiry, revocation, rate limits.** Keys can expire (the dashboard warns admins two weeks ahead) and be revoked instantly; each has a per-minute limit (429 with Retry-After). Failed key attempts are written to the same log fail2ban watches, and an address with more than 30 failed requests in a minute gets 429 without further logging (an IPv6 address counts per /64). A key stops working when the admin who created it is disabled or is no longer an admin. Requests answered before a key is checked (the API description, unknown versions, the API turned off) count against the same per-address limit.
- **Client-limited keys** see only their clients' data (other ids answer 404, including archived clients), and can't send meeting invitations, set a meeting owner, change a meeting after invitations went out (who's invited, what they see, cancelling or deleting it), or see hosted-backup jobs shared with other clients. Budget amounts from licensing or projects are shown without names or terms unless the key can also read that area.
- **Accountability.** Every change made through the API is written to the hash-chained audit log with the key's name. Every request (key, method, path, status, IP, request id; never the key or the body) is kept in the API request log for 30 days. Idempotency records (for safe retries) are kept 24 hours.
- **Input.** JSON only, 1 MB limit, strict validation: unknown fields are refused, enums, lengths and date ranges are checked, control characters are stripped, and fields ITFlow owns stay read-only. Retries with an Idempotency-Key are reserved before the change runs, so parallel retries create one record.

## Server hardening (install.sh / msp-align-update)

Docker installs (1.44) get the app's own controls, the database encrypted at rest and the backup encryption; the host's firewall, fail2ban and OS updates, and TLS at your proxy or the Caddy add-on, are yours to run (see [Install with Docker](DOCKER.md)). The rest of this section is the dedicated install.

**Operating system**

- Automatic security updates
- NTP time sync, for accurate audit timestamps and 2FA codes
- ufw firewall: SSH rate-limited; 80/443 open, or 80 from the proxy only
- fail2ban jail for Align sign-in failures (not in proxy mode; ban at your WAF instead)

**Apache**

- `ServerTokens Prod`, `TraceEnable Off`
- TLS policy and HSTS as above
- Request size and time limits
- `mod_reqtimeout`

**PHP**

- Errors are never displayed.
- `allow_url_fopen` and `allow_url_include` are off.
- Shell functions are disabled, except `exec`, which the background sync needs.
- Strict, cookie-only sessions.

**MariaDB**

- Listens on localhost only.
- `local-infile` off.
- Encryption at rest.

**Backups**

- Downloaded through the browser by an admin and never kept on the server. Each backup is built on request and encrypted with age to the server's public key. Only encrypted data is written to disk. It is deleted after one download, or after an hour.
- Contains the database, uploaded files and `app_key`, so it restores on new hardware.
- Restoring needs the offline private key (pasted once, held in RAM, never saved or logged), the admin's current two-factor code and typing RESTORE. A safety copy is made first and put back automatically on failure. Everyone is signed out afterwards. Every download, upload, test and restore is in the audit log, and a restore also raises a security alert.
- **Signed releases (2.0).** A dedicated server updates only to a release tag signed with the MSP Align release key, checked against the key file it already has (`deploy/release-signers`); the private key is never stored on GitHub or a build machine. A tag that isn't signed with it is refused and raises a security alert, so a stolen GitHub account alone can't reach a dedicated server on 2.x. This protects a server from its first update to 2.x on (the update from 1.x itself still trusts GitHub, as 1.x did), and a new install trusts the key file it downloads. Docker images are built on GitHub: the publish workflow checks the tag's signature (which catches mistakes, not an attacker: someone who controls the repository could change the workflow) and signs the image (Sigstore), which proves the image came from this repository's workflow. For the strongest guarantee, use the dedicated install. See [Signed releases](RELEASING.md).
- The web server can't run programs. A root service runs a fixed set of jobs from validated requests. Imports use the app's database user in sandbox mode, and files are extracted as `www-data`. Since 1.45 the root service never creates, changes, reads or deletes anything inside the web server's data folder itself: those steps run as `www-data`, so nothing the web server could plant there (such as a symlink) can reach root. Since 2.2.1 the database dump also runs as `www-data`, backup contents are listed as `www-data` (root only decrypts), and requests are moved into a folder only root can write before they're read.
- Admins are reminded by email when no backup has been downloaded for 7 days (adjustable).
- Nightly: the audit chain is verified and its head hash recorded in the system journal, then retention pruning runs.

## Security audit (1.45)

Before 2.0 every file of the app, installer, backup agent and Docker setup was reviewed line by line (340 files) against six areas:

1. Data taken in from ITFlow, HaloPSA, NinjaOne, Tactical RMM, Datto RMM, KnowBe4, Microsoft 365, Google, backup tools and warranty lookups
2. Database queries and isolation between clients
3. Stored secrets
4. Running programs
5. The audit trail
6. Dependencies

Each finding was then checked against a test server, including attempts to break in. Findings and their fixes:

- **Fixed (high):** with code already running as the web user, the root backup agent, the installer and the Docker entrypoint could be tricked by a symlink in the data folder into handing a root-owned folder to `www-data`. They now work in that folder only as `www-data`.
- **Fixed (medium):**
  - The portal QBR showed key contacts to users without the contacts permission.
  - A client-limited API key could reword a meeting whose invitations had gone out and trigger cancellation emails.
  - An admin removing 2FA left the old password working.
  - Entries could be cut off either end of the audit log without detection.
  - The installer stopped on servers without sshd.
- **Fixed (low):** missing audit entries (scheduled syncs, PSA polls, document autosaves, views of device lists, compliance and contacts), race conditions in the lockout and one-time codes, one-time link emails kept after failing, detailed error text, the brand logo not being re-encoded, and more.
- **Checked and sound:**
  - All SQL uses bound parameters; table and column names are now also checked.
  - Every view escapes its output.
  - CSRF is checked on every form, and every route checks roles.
  - The portal and client-limited API keys are isolated to their own client.
  - Secrets are encrypted with libsodium, and TLS is verified.
  - The HTML sanitizer survived about 80 bypass attempts.
- **Dependencies:** MSP Align has no Composer (PHP) dependencies. The browser libraries (AdminLTE, Bootstrap, Quill, FullCalendar, Font Awesome) are included in the repository. GitHub Actions are pinned to exact commits, and Dependabot proposes updates for them and the Docker images.
- **Known and accepted:**
  - A restore trusts any backup that opens with your key, so only restore backups you made.
  - The 2 GB upload limit for restores applies before sign-in can be checked; put a body limit at your proxy or WAF on a public server.
  - API reads are kept in the API request log (30 days), not the hash-chained audit log; API changes are in both.

`tests/e2e/suites/sec145_e2e.py` checks each fix.

## Security audit (2.2.1)

2.2.1 is a code-quality and security release. Every file of the app, installer, backup agent, Docker setup, command
line and workflows (480 files, about 70,000 lines) was reviewed twice:

1. **Line-by-line review in five batches:** core, sign-in and REST API; the client portal, signing, contracts, PDFs
   and uploads; integrations, sync and mail; the root agent, installer, Docker, CLI and CI; then the remaining
   controllers, views and browser scripts. Each batch's changes were checked by an independent reviewer.
2. **A separate whole-program audit** against the same six areas as the 1.45 audit, with a written result for every
   file. Its findings were fixed and checked again.

Every class and function now documents what it does, what it takes and what it assumes about security. Findings
and their fixes:

- **Fixed (high):**
  - With code already running as the web user, the database dump the root agent runs could be given extra options
    through a login file the web user could change. The dump now runs as the web user, with a login file only root
    can change, and request files are moved into a root-only folder before they're read.
  - A crafted contract template PDF of under 1 MB could make the server build gigabytes of page content, at upload or
    when stamping. Page content now has a size limit.
- **Fixed (medium):**
  - Audit entries written inside a database transaction could be lost, and the audit check could report removed
    entries while people were working.
  - A refused email settings form could leave an earlier field saved: a new SMTP server could keep the saved
    password, with no audit entry or alert.
  - A crafted contract template could hide the stamp on the signed PDF, and a crafted document attribute made the
    document cleaner loop forever.
  - Any word could be posted as an onboarding status, and a tech could remove an onboarding.
  - The fail2ban filter matched anywhere in the log line, so a crafted Referer could get any address banned.
- **Fixed (low):**
  - A code step started before a password reset or "sign out everywhere" could still finish signing in.
  - Wrong two-factor codes after a correct password were limited only by the lockout. They're now counted per
    account, with alerts, and the password is replaced at 50.
  - Per-address limits counted each IPv6 address separately, and some limits (password resets, portal requests and
    suggestions, onboarding saves) could be passed by parallel requests.
  - Integrations could be pointed at loopback or cloud metadata addresses, and followed redirects.
  - Other crafted PDFs could use all memory or keep a worker busy.
  - A contract the client had signed could be deleted by a tech after cancelling it, and the certificate could claim
    an emailed code for a link that didn't need one.
  - Untrusted PSA, RMM, backup and warranty data could file records under the wrong client or stop a sync. An
    unreadable list could empty every client's protected machines.
  - Missing audit entries: list views, onboarding pages, PSA polls that changed only contacts or licenses, "Sync now"
    on a device, and imports that didn't name the records they changed.
  - The calendar feed link survived a password reset.
  - Smaller races, impossible dates, unbounded inputs and error text.

  Every fix has a check in the test suites added in 2.2.1 (`tests/e2e/suites/*_q_e2e.py` and the `core_`/`api_`
  suites).
- **Checked and sound:**
  - All SQL uses bound parameters, and every name built into SQL comes from code.
  - Every view escapes its output.
  - CSRF is checked on every form, and every route checks roles.
  - Portal users, onboarding and signing links, and client-limited API keys only reach their own client.
  - Secrets are encrypted with libsodium, tokens are 256-bit and stored as hashes, and TLS is verified.
  - The hash-chained audit log detects edits, insertions, deletions and cut-off ends.
- **Dependencies:** there are still no Composer (PHP) dependencies. The browser libraries (AdminLTE, Bootstrap, Quill,
  FullCalendar, Font Awesome, PDF.js) are included in the repository. GitHub Actions are pinned to exact commits.
- **Known and accepted:**
  - Integrations may reach private network addresses, so on-premises ITFlow or Veeam servers work.
  - The Docker base image is referenced by tag, not digest, so a rebuild picks up its security updates.
  - The 1.45 accepted risks still apply.

## Operator responsibilities (outside the app)

1. **Store the backup private key offline.**
   - The installer prints it once and leaves a copy at `/root/msp-align-backup-key.txt`.
   - Put it in your password manager, then `sudo shred -u` that file.
   - Test a restore at least yearly: Settings → Updates & backups → upload a backup → **Test this backup** opens and checks it without changing anything.
2. **Download backups regularly and store them off the server,** away from the private key (for example on your file server, with the key in your password manager).
   - `config.php` holds `app_key`, which is needed to decrypt stored secrets and to verify the audit chain. Backups include it, encrypted.
3. **Harden SSH.**
   - Use keys only (`PasswordAuthentication no`).
   - No root login.
   - Limit SSH to your management network or VPN.
4. **Use a real certificate** (Let's Encrypt, or proxy mode behind BunkerWeb) for a public server. Don't use self-signed.
5. **Review regularly.**
   - Review the audit log and user list (staff and portal) at least quarterly.
   - Disable accounts promptly when someone leaves.
6. **Your own security program.**
   - Include the Align server in your risk assessment, staff security training and incident response plan.
   - Align's own policy, WISP and incident response templates can document these for your company too.
7. **Watch for alerts.** Watch for `ALERT: audit log verification failed` in `journalctl -u msp-align-nightly`, and keep the Updates and Security alerts email notifications on.

## Reporting a vulnerability

Please report security issues **privately** through GitHub: on
[github.com/MSP-ALIGN/MSP-ALIGN](https://github.com/MSP-ALIGN/MSP-ALIGN) open the **Security** tab and choose
**Report a vulnerability**. Don't open a public issue. Include the version (Settings → Updates & backups), what
you found and how to reproduce it. You'll get a reply within a few days; fixes ship as a normal release, and the
advisory is published once installs have had time to update. Only the latest release is supported.
