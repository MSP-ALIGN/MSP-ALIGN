// Document editor: Quill + autosave + conflict protection + presence.
//
// Security assumptions: the page is a staff document page or a template editor (an admin's document or onboarding
// template, or the onboarding send form). The HTML handed to the editor (<template id="doc-initial">, /content)
// was cleaned by Docs\Html::clean when saved, and every save is cleaned again by the server, so nothing here is a
// security boundary for the stored HTML: this file only keeps the editor from producing what the server would drop
// (and loses no typing). Server text (names, errors) is only ever put on the page with textContent.

// The formats the server's cleaner keeps (Docs\Html::clean): Quill's own minus image, video and formula. A pasted
// or dropped picture would otherwise become a data: URL in the body, silently dropped when saved, and a large one
// would push the body past the server's 4 MB cut and lose the rest of the document. Shared with contracts.js.
// eslint-disable-next-line no-unused-vars
const alignQuillFormats = ['header', 'bold', 'italic', 'underline', 'strike', 'color', 'background', 'list', 'indent', 'align',
  'blockquote', 'code-block', 'link', 'code', 'script', 'size', 'font', 'direction'];

/**
 * Sets up the one editor on the page (#doc-editor). Template mode: the HTML goes into #template-body when the form
 * is posted. Document mode: autosaves to /documents/{id}/save with the page's CSRF token and the version it
 * started from (409 = someone saved meanwhile: shown, never overwritten without Keep mine), and polls presence.
 * Read-only for viewers (data-can-edit="0"); the server checks the role again on every save.
 */
/**
 * (2.41.0) A marked field value (Docs\Fields): <span class="doc-field" data-field="key" data-value="…">. Quill drops
 * markup it has no format for, so without this the marks would be lost on the first save. The format's value is
 * {key, value}: the field key and the text the value was filled with (the server compares it with the text to tell
 * an untouched value from one someone edited). Typing inside a value keeps the mark, so the edit shows as an edit.
 */
const alignRegisterField = () => {
  if (!window.Quill || window.alignFieldRegistered) return;
  const Inline = Quill.import('blots/inline');
  class FieldBlot extends Inline {
    static create(v) {
      const node = super.create();
      const key = v && typeof v === 'object' ? String(v.key || '') : '';
      if (/^[a-z_]{1,40}$/.test(key)) node.setAttribute('data-field', key);
      node.setAttribute('data-value', v && typeof v === 'object' ? String(v.value || '') : '');
      return node;
    }

    static formats(node) {
      return { key: node.getAttribute('data-field') || '', value: node.getAttribute('data-value') || '' };
    }

    // (2.41.0 review) Parchment merges neighbouring inline blots only when their format values are the same object,
    // never true for {key, value}: bold then un-bold inside a value would leave it in pieces, which the server reads
    // as edited by hand. Join a neighbour that is the same field filled with the same value.
    optimize(context) {
      super.optimize(context);
      const next = this.next;
      if (next instanceof FieldBlot && next.prev === this
        && next.domNode.getAttribute('data-field') === this.domNode.getAttribute('data-field')
        && next.domNode.getAttribute('data-value') === this.domNode.getAttribute('data-value')) {
        next.moveChildren(this);
        next.remove();
      }
    }
  }
  FieldBlot.blotName = 'docfield';
  FieldBlot.tagName = 'SPAN';
  FieldBlot.className = 'doc-field';
  Quill.register(FieldBlot, true);
  window.alignFieldRegistered = true;
};

document.addEventListener('DOMContentLoaded', () => {
  const host = document.getElementById('doc-editor');
  if (!host || !window.Quill) return;
  alignRegisterField();

  const app = document.getElementById('doc-app');
  const isTemplate = host.dataset.mode === 'template';
  const canEdit = isTemplate || (app && app.dataset.canEdit === '1');

  // (2.58.0) The side's windows go out to the page: one inside a hidden tab, or the panel of a small screen, couldn't open
  const side = document.getElementById('doc-side');
  if (side) {
    side.querySelectorAll('.modal').forEach((m) => document.body.appendChild(m));
    document.addEventListener('show.bs.modal', () => { const o = window.bootstrap.Offcanvas.getInstance(side); if (o) o.hide(); });
  }
  /** Shows the side's tab that holds the element with this id (and the panel, on a small screen), and brings it into view. */
  const showSide = (id) => {
    const el = document.getElementById(id);
    const pane = el && el.closest('.doc-side .tab-pane[aria-labelledby]');
    if (!pane || !window.bootstrap) return;
    window.bootstrap.Tab.getOrCreateInstance(document.getElementById(pane.getAttribute('aria-labelledby'))).show();
    if (window.innerWidth < 1200) window.bootstrap.Offcanvas.getOrCreateInstance(side).show();
    else el.scrollIntoView({ block: 'nearest' });
  };
  document.querySelectorAll('[data-doc-go]').forEach((b) => b.addEventListener('click', (e) => { e.preventDefault(); showSide(b.dataset.docGo); }));
  if (side && /^#[a-z-]+$/.test(window.location.hash)) showSide(window.location.hash.slice(1));

  const quill = new Quill(host, {
    theme: 'snow',
    readOnly: !canEdit,
    placeholder: canEdit ? 'Start writing…' : '',
    formats: alignQuillFormats.concat(['docfield']), // (2.41.0) marked field values
    modules: {
      toolbar: canEdit ? [
        [{ header: [1, 2, 3, false] }],
        ['bold', 'italic', 'underline', 'strike'],
        [{ color: [] }, { background: [] }],
        [{ list: 'ordered' }, { list: 'bullet' }, { list: 'check' }],
        [{ indent: '-1' }, { indent: '+1' }, { align: [] }],
        ['blockquote', 'code-block', 'link'],
        ['clean'],
      ] : false,
      history: { delay: 1000, maxStack: 200, userOnly: true },
    },
  });

  let loading = false;
  // (2.58.0) A pasted effective date or version is plain text: only the original follows the next publish
  quill.clipboard.addMatcher('.doc-field', (node, delta) => {
    if (!loading && ['effective_date', 'version'].includes(node.getAttribute('data-field'))) delta.ops.forEach((o) => { if (o.attributes) delete o.attributes.docfield; });
    return delta;
  });
  /** Replaces the editor's content without an undo step or a save (HTML from the server, already cleaned). */
  const setHtml = (html) => {
    loading = true;
    const delta = quill.clipboard.convert({ html: html || '' });
    loading = false;
    quill.setContents(delta, 'silent');
  };
  // getSemanticHTML gives clean <ul>/<ol> markup but turns every space into a non-breaking
  // space, which stops text wrapping in print, so convert those back.
  const getHtml = () => (quill.getLength() <= 1 ? '' : quill.getSemanticHTML().replace(/\u00a0/g, ' ').replace(/&nbsp;/g, ' '));
  const initial = document.getElementById('doc-initial');
  setHtml(initial ? initial.innerHTML : '');
  quill.history.clear();

  // ---- Template editor: plain form submit ------------------------------------
  if (isTemplate) {
    const form = document.getElementById('template-form');
    form.addEventListener('submit', () => { document.getElementById('template-body').value = getHtml(); });
    document.querySelectorAll('[data-insert]').forEach((b) => b.addEventListener('click', () => {
      const range = quill.getSelection(true);
      quill.insertText(range ? range.index : quill.getLength() - 1, b.dataset.insert, 'user');
    }));
    return;
  }
  if (!app) return;

  // ---- Document editor ---------------------------------------------------------
  // (2.46.0) A signed document opens on the signed text; Edit (or someone else changing the text) swaps in the editor
  const leaveSigned = (focus) => {
    const signed = document.getElementById('doc-signed');
    if (!signed || signed.classList.contains('d-none')) return;
    signed.classList.add('d-none');
    document.getElementById('doc-editor-wrap').classList.remove('d-none');
    const guide = document.getElementById('doc-guide');
    if (guide) guide.classList.remove('d-none');
    document.querySelectorAll('[data-signed-note]').forEach((n) => n.remove());
    if (focus) showSide('doc-guide');
    if (focus) quill.focus();
  };
  const editSigned = document.querySelector('[data-doc-edit]');
  if (editSigned) editSigned.addEventListener('click', () => leaveSigned(true));
  const id = app.dataset.id;
  const csrf = app.dataset.csrf;
  let version = parseInt(app.dataset.version, 10);
  let dirty = false;
  let typed = false; // (2.58.0) the text itself changed: only then is it sent, so a new title or review date isn't an unpublished change
  let saving = false;
  let queued = false;
  let timer = null;
  let lastTyped = 0;
  let conflictVersion = null;
  let forcing = false; // Keep mine was chosen: every save overwrites a newer version until one succeeds
  let blanks = []; // the blanks in the editor now (renderGuide)

  const $ = (sel) => document.getElementById(sel);
  const state = $('doc-state');
  const fields = { title: $('doc-title'), category: $('doc-category'), review_due: $('doc-review') }; // (2.47.0) status: Publish / Archive

  const known = {}; // the title, category and date as the server has them
  const remember = () => Object.keys(fields).forEach((k) => { known[k] = fields[k].value; });
  remember();

  /** The save state next to the title (text only; cls is one of our own text-* classes). */
  const setState = (text, cls) => {
    state.textContent = text;
    state.className = 'doc-save-state small me-3 ' + (cls || '');
  };
  const timeNow = () => new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

  /**
   * POSTs to one of this document's own same-site URLs with the page's CSRF token; resolves to {status, json}.
   * Throws 'signed-out' when the answer is the sign-in page (redirected, or a 200 that isn't JSON) or 419 (the
   * session that issued the token is gone: the server checks the token before it can redirect), and
   * 'HTTP <status>' (with .status) for any other answer that isn't JSON.
   */
  const post = async (url, data) => {
    const body = new URLSearchParams({ _csrf: csrf, ...data });
    const res = await fetch(url, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const type = res.headers.get('Content-Type') || '';
    if (!type.includes('application/json')) {
      const err = new Error(res.redirected || res.status === 200 || res.status === 419 ? 'signed-out' : 'HTTP ' + res.status);
      err.status = res.status;
      throw err;
    }
    return { status: res.status, json: await res.json() };
  };

  /** Shows "someone saved a newer version" (info: version, updated_by, updated_ago from the server; text only). */
  const showConflict = (info) => {
    conflictVersion = info.version;
    $('doc-conflict-text').textContent = (info.updated_by || 'Someone') + ' saved a newer version ' + (info.updated_ago || '') +
      '. Your latest changes are not saved yet.';
    $('doc-conflict').classList.remove('d-none');
    $('doc-conflict').classList.add('d-flex');
    setState('Not saved — newer version exists', 'text-danger');
  };
  /** Hides the conflict bar; saves run again. */
  const hideConflict = () => {
    conflictVersion = null;
    $('doc-conflict').classList.add('d-none');
    $('doc-conflict').classList.remove('d-flex');
  };

  /**
   * Saves the title, fields and body. One save at a time: a save asked for meanwhile runs after it. While
   * forcing (Keep mine) it overwrites a newer version; opts.checkpoint keeps a named version and reloads. Network trouble
   * and server errors (5xx) retry every 5 seconds; an answer that refuses the save (signed out, 4xx such as no
   * longer allowed, document deleted, too large) stops and says so, because retrying can't succeed.
   */
  const save = async (opts = {}) => {
    if (!canEdit) return;
    if (saving) { queued = true; return; }
    if (conflictVersion !== null && !forcing) return;
    saving = true;
    dirty = false;
    const text = typed;
    typed = false;
    setState('Saving…', 'text-muted');
    const data = {
      base_version: String(version),
      title: fields.title.value,
      category: fields.category.value,
      review_due: fields.review_due.value,
    };
    if (text || forcing) data.body = getHtml();
    if (forcing) data.force = '1';
    if (opts.checkpoint) { data.checkpoint = '1'; data.note = opts.note || ''; }
    try {
      const { status, json } = await post('/documents/' + id + '/save', data);
      if (status === 409) {
        dirty = true;
        typed = typed || text;
        showConflict(json);
      } else if (json.ok) {
        version = json.version;
        forcing = false;
        Object.keys(known).forEach((k) => { known[k] = data[k]; });
        if (typeof json.pending === 'boolean') setPending(json.pending, json.label);
        $('doc-updated').textContent = 'just now by you';
        hideConflict();
        $('doc-error').classList.add('d-none');
        setState(opts.checkpoint ? 'Version saved ' + timeNow() : 'Saved ' + timeNow(), 'text-success');
        if (opts.checkpoint) setTimeout(() => window.location.reload(), 600);
      } else {
        const err = new Error(json.error || 'Save failed');
        err.status = status;
        err.fromServer = true;
        throw err;
      }
    } catch (e) {
      dirty = true;
      typed = typed || text;
      if (e.message === 'signed-out') {
        $('doc-error').textContent = 'Your session ended, so changes can’t be saved. Copy your text, sign in again in another tab, then paste it back.';
        $('doc-error').classList.remove('d-none');
        setState('Not saved — signed out', 'text-danger');
      } else if (e.status >= 400 && e.status < 500) {
        // Refused, not offline (this used to retry every 5 seconds forever under "Offline — will retry")
        $('doc-error').textContent = 'Not saved: ' + (e.fromServer ? e.message : 'the server refused it (' + e.message + ')')
          + '. Copy your text, then reload the page.';
        $('doc-error').classList.remove('d-none');
        setState('Not saved', 'text-danger');
      } else {
        setState('Offline — will retry', 'text-warning');
        clearTimeout(timer);
        timer = setTimeout(() => save(), 5000);
      }
    } finally {
      saving = false;
      if (queued) { queued = false; if (dirty) schedule(300); }
    }
  };

  /** Marks the editor changed and saves after a pause in typing (ms). */
  const schedule = (ms = 1500) => {
    if (!canEdit) return;
    dirty = true;
    lastTyped = Date.now();
    if (conflictVersion === null) setState('Unsaved changes…', 'text-muted');
    clearTimeout(timer);
    timer = setTimeout(() => save(), ms);
  };

  quill.on('text-change', (delta, old, source) => { if (source === 'user') { typed = true; schedule(); } });
  fields.title.addEventListener('input', () => schedule());
  ['category', 'review_due'].forEach((k) => fields[k].addEventListener('change', () => schedule(200)));
  // ---- (2.47.0) Publishing: the status line, and Publish / Discard posting the version the person saw ----------
  const pubState = $('doc-pub-state');
  const publishBtn = $('doc-publish-btn');
  /** Shows whether the working draft differs from the published text (label: the server's status text). */
  const setPending = (pending, label) => {
    if (pubState && label) pubState.textContent = label;
    if (pubState) pubState.classList.toggle('text-bg-warning', !!pending);
    if (publishBtn && publishBtn.dataset.needsChanges === '1') { publishBtn.disabled = !pending; nextStep(); }
    document.querySelectorAll('[data-unpublished-note]').forEach((n) => { n.hidden = !pending; }); // the signing dialogs
  };
  /** (2.58.0) The main button: Fill while blanks are left, then Publish while something is unpublished, else what the server said. */
  const nextStep = () => {
    const fill = $('doc-fill-btn');
    if (!fill || !publishBtn) return;
    const n = guide ? blanks.length : 0;
    fill.classList.toggle('d-none', !n);
    fill.querySelector('[data-fill-n]').textContent = String(n);
    fill.querySelector('[data-fill-word]').textContent = n === 1 ? 'blank' : 'blanks';
    publishBtn.classList.toggle('d-none', publishBtn.disabled);
    publishBtn.classList.toggle('btn-primary', !n);
    publishBtn.classList.toggle('btn-default', !!n);
    const ours = $('doc-next').dataset.step === 'countersign'; // it waits for us: that stays the main button
    if (ours) [fill, publishBtn].forEach((x) => { x.classList.remove('btn-primary'); x.classList.add('btn-default'); });
    $('doc-next').classList.toggle('d-none', !ours && (!!n || !publishBtn.disabled));
  };
  if ($('doc-fill-btn')) {
    $('doc-fill-btn').addEventListener('click', () => {
      leaveSigned(false);
      showSide('doc-guide');
      const tab = document.querySelector('[data-bs-target="#doc-guide-blanks"]');
      if (tab) window.bootstrap.Tab.getOrCreateInstance(tab).show();
      const go = () => { const i = document.querySelector('#doc-blanks input'); if (i) i.focus(); };
      if (window.innerWidth < 1200) side.addEventListener('shown.bs.offcanvas', go, { once: true }); else go();
    });
  }
  // Publish and Discard first save what's typed, then send the version that save made (the server refuses an older one)
  document.querySelectorAll('form[data-doc-versioned]').forEach((form) => {
    form.addEventListener('submit', async (e) => {
      if (form.dataset.ready === '1') return;
      e.preventDefault();
      clearTimeout(timer);
      // Save until nothing is left (typing during a save queues another one); about 10 seconds at most
      for (let i = 0; (dirty || saving) && conflictVersion === null && i < 100; i++) {
        if (!saving) await save(); else await new Promise((r) => setTimeout(r, 100));
      }
      clearTimeout(timer);
      if (dirty || saving || conflictVersion !== null) return; // not saved: the state line or conflict bar says why
      form.querySelectorAll('input[name="base_version"]').forEach((i) => { i.value = String(version); });
      const n = guide ? scanCount() : 0;
      const blanks = form.querySelector('[data-publish-blanks]');
      if (blanks && n && !form.dataset.asked) { // (2.39.0) blanks left: say so once in the window, then publish on the next press
        blanks.textContent = n + (n === 1 ? ' blank is' : ' blanks are') + ' still left to fill (see Blanks). Press Publish again to publish anyway.';
        blanks.classList.remove('d-none');
        form.dataset.asked = '1';
        return;
      }
      form.dataset.ready = '1';
      if (e.submitter && e.submitter.name) { // keep which button was pressed (then=sign)
        const h = document.createElement('input');
        h.type = 'hidden'; h.name = e.submitter.name; h.value = e.submitter.value;
        form.appendChild(h);
      }
      form.submit();
    });
  });
  // Back from the browser's page cache: the forms must save and take the current version again
  window.addEventListener('pageshow', (ev) => {
    if (ev.persisted) document.querySelectorAll('form[data-doc-versioned]').forEach((f) => { delete f.dataset.ready; });
  });
  // Enter in "What changed?" publishes only (the first button in the window is "Publish and send for signature")
  const pubNote = $('publish-note');
  if (pubNote) {
    pubNote.addEventListener('keydown', (ev) => {
      if (ev.key !== 'Enter' || ev.isComposing) return;
      ev.preventDefault();
      const only = pubNote.form && pubNote.form.querySelector('button.btn-primary[type="submit"], button.btn-primary:not([type])');
      if (only) only.click();
    });
  }
  // Opened from "Publish and send for signature": the signing window, once published
  if (new URLSearchParams(window.location.search).get('sign') === '1' && window.bootstrap && document.getElementById('modal-send-sign')) {
    window.bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-send-sign')).show();
  }

  // Ctrl/Cmd+S saves immediately
  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); clearTimeout(timer); save(); }
  });


  /**
   * Replaces the editor with the saved version (/content). auto (the live refresh) never replaces typing: when
   * something was typed, or a save started, while it loaded, the conflict bar is shown instead and false returned.
   * Load theirs (auto false) is the person choosing to drop their changes. keep (Keep mine, with the text untouched): the
   * title, category and date I changed stay. Throws when it can't be loaded, before anything is replaced.
   */
  const loadLatest = async (auto = false, keep = false) => {
    const res = await fetch('/documents/' + id + '/content', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const j = res.ok && (res.headers.get('Content-Type') || '').includes('application/json') ? await res.json() : null;
    if (!j || !j.version) throw new Error(res.redirected || res.ok || res.status === 401 || res.status === 419 ? 'signed-out' : 'HTTP ' + res.status);
    if (keep && typed) { showConflict(j); return false; } // (2.58.0) text typed while it loaded: that is kept, and asked about again
    const mine = keep ? Object.entries(fields).filter(([k, f]) => f.value !== known[k]).map(([k, f]) => [k, f.value]) : [];
    // The heartbeat checked "nothing unsaved" before this request; keystrokes since then would be wiped otherwise
    if (auto && (dirty || saving)) {
      if (conflictVersion === null) showConflict(j);
      return false;
    }
    const sel = quill.getSelection();
    if (!j.signed) leaveSigned(false); // (2.46.0) changed since it was signed: the signed text is no longer current
    setHtml(j.body);
    typed = false;
    renderGuide(); // (2.39.0) a silent load fires no text-change
    if (sel) quill.setSelection(Math.min(sel.index, quill.getLength() - 1), 0, 'silent');
    fields.title.value = j.title;
    fields.category.value = j.category;
    if (typeof j.pending === 'boolean') setPending(j.pending, j.label); // (2.47.0)
    fields.review_due.value = j.review_due || '';
    remember();
    mine.forEach(([k, v]) => { fields[k].value = v; });
    forcing = false;
    version = j.version;
    $('doc-updated').textContent = j.updated_ago + (j.updated_by ? ' by ' + j.updated_by : '');
    dirty = false;
    hideConflict();
    setState('Updated to the latest version', 'text-info');
    return true;
  };
  /** A load the person asked for: true when it was done; otherwise what's on the page stays, and the state line says so. */
  const askedLoad = async (keep) => {
    try { return await loadLatest(false, keep); } catch (e) {
      if (e.message === 'signed-out') {
        $('doc-error').textContent = 'Your session ended. Sign in again in another tab, then try again here.';
        $('doc-error').classList.remove('d-none');
      }
      setState('Couldn’t load it. Nothing here was changed.', 'text-danger');
      return false;
    }
  };
  $('doc-load-theirs').addEventListener('click', () => askedLoad(false));
  // (2.58.0) Keep mine: only what I changed. With the text untouched, theirs is loaded and my title, category or date go on top.
  $('doc-keep-mine').addEventListener('click', async () => {
    if (typed) { forcing = true; save(); return; }
    if (await askedLoad(true)) schedule(0);
  });

  // ---- (2.39.0) Blanks to fill and the section outline -------------------------------
  // A blank is a bracketed prompt the templates leave, like "[name, title]" or "[date]": 1-120 characters with no
  // bracket or line break inside, except a plain number ("[1]" is a citation). Same rule as Docs\Blanks::PATTERN, so
  // the panel and the server's warnings count the same. Everything here is built from the editor's own text and
  // put on the page with textContent; filling a blank is an ordinary edit (undoable, autosaved like typing).
  const guide = $('doc-guide');
  const BLANK = /\[[^[\]\r\n]{1,120}\]/g;
  // (2.58.0) Blanks that hold a value to use as it is, not a prompt: a time ("quarterly", "30", "2 business days")
  const SUGGESTED = /^((about |within )?\d+(\.\d+)?( (minutes?|hours?|days?|business days?|weeks?|months?|years?))?|hourly|daily|weekly|monthly|quarterly|annually|yearly)$/i;
  const INLINE = ['bold', 'italic', 'underline', 'strike', 'color', 'background', 'link', 'code', 'script', 'size', 'font'];
  // (2.56.0) Not blanks for anyone to fill: the word in the templates' own instruction, and the last approval block's
  // name, date and next review date, which signing fills in. The same rules as Docs\Blanks::PROMPT and approval().
  const PROMPT = /^\[(bracketed|brackets?)\]$/i;
  const APPROVER = /(^|[^\p{L}\p{N}_])(approv[\p{L}\p{N}_]*|official|owner|administrator|affirm[\p{L}\p{N}_]*|accepted|signed|authori[sz]ed|responsible|manager|officer)(?![\p{L}\p{N}_])/iu;
  const NOT_APPROVER = ['name', 'prepared by', 'printed name', 'employee name'];
  const LINE = /^(?:signature|date|next review|re-review|last test date|board approval|reviewed with|prepared with|title|version)\b[^:]{0,60}:|^[^:]{1,60}:\s*(?:\[[^\]]{0,120}\]|_{3,})$/iu;
  /** The [start, end] offsets of the lines in text that signing fills in. plain(offset): an ordinary paragraph (not a list or heading). */
  const approval = (text, plain) => {
    const lines = [];
    let at = 0;
    text.split(/(\n|\s+[·—]\s+(?=[^:\n[\]]{1,60}:))/u).forEach((part, i) => {
      if (i % 2 === 0 && part.trim()) lines.push([at, at + part.length, part.trim(), plain(at)]);
      at += part.length;
    });
    for (let i = lines.length - 1; i >= 0; i--) {
      const name = /^([^:]{1,60}):\s*(\[[^\]]{0,120}\]|_{3,}|)$/u.exec(lines[i][2]);
      if (!name || !lines[i][3] || NOT_APPROVER.includes(name[1].trim().toLowerCase()) || !APPROVER.test(name[1])) continue;
      const out = [lines[i].slice(0, 2)];
      let signed = false;
      for (let j = i + 1; j < Math.min(lines.length, i + 12) && lines[j][3] && LINE.test(lines[j][2]); j++) {
        const sig = /^signature\s*:\s*(.*)$/iu.exec(lines[j][2]);
        const kind = /^(date|next review|re-review)\b/i.exec(lines[j][2]);
        if (sig) {
          if (signed || !/^(\[[^\]]*\]|_{3,}|)$/u.test(sig[1])) break;
          signed = true;
        } else if (kind) {
          const k = kind[1].toLowerCase() === 'date' ? 1 : 2; // one date and one review date, as on the server
          if (!out[k]) out[k] = lines[j].slice(0, 2);
        }
      }
      if (signed) return out.filter(Boolean);
    }
    return [];
  };
  let toSign = false; // an approval block is waiting to be signed
  /** The headings (h1-h3) and blanks in the editor now: {heads: [{index, level, text}], blanks: [{index, text, head, before}]}. */
  const scan = () => {
    const heads = [];
    quill.getLines().forEach((line) => {
      const level = line.formats().header;
      if (level && level <= 3) {
        const index = quill.getIndex(line);
        heads.push({ index, level, text: quill.getText(index, line.length() - 1).trim() || '(untitled section)' });
      }
    });
    const text = quill.getText();
    const found = [];
    const signed = approval(text, (i) => { const f = quill.getFormat(i); return !f.list && !f.header && !f.blockquote && !f['code-block']; });
    toSign = signed.length > 0;
    let m;
    BLANK.lastIndex = 0;
    while ((m = BLANK.exec(text)) !== null) {
      const pos = m.index;
      if (/^\[\d+\]$/.test(m[0]) || PROMPT.test(m[0]) || signed.some((r) => pos >= r[0] && pos < r[1])) continue;
      const lineStart = text.lastIndexOf('\n', m.index - 1) + 1;
      let head = -1;
      heads.forEach((h, i) => { if (h.index <= m.index) head = i; });
      found.push({ index: m.index, text: m[0], head, before: text.slice(Math.max(lineStart, m.index - 60), m.index) });
    }
    return { heads, blanks: found };
  };
  /** Selects text in the editor and brings it into view. */
  const goTo = (index, length) => {
    quill.setSelection(index, length, 'user');
    const b = quill.getBounds(index, length);
    if (b) window.scrollTo({ top: quill.root.getBoundingClientRect().top + window.scrollY + b.top - 120, behavior: 'smooth' });
  };
  /**
   * Puts value in place of the blank found at index (only if that blank is still there), keeping its inline
   * formatting (bold and so on), as a user edit so it autosaves and can be undone.
   */
  const fillBlank = (b, value) => {
    if (!canEdit || !value.trim() || quill.getText(b.index, b.text.length) !== b.text) return false;
    const fmt = quill.getFormat(b.index, b.text.length);
    const keep = {};
    INLINE.forEach((k) => { if (fmt[k] !== undefined) keep[k] = fmt[k]; });
    // (2.41.0 review) a form field's blank keeps its mark: the typed text then counts as edited in the document
    if (fmt.docfield && typeof fmt.docfield === 'object') keep.docfield = fmt.docfield;
    quill.deleteText(b.index, b.text.length, 'user');
    quill.insertText(b.index, value.trim(), keep, 'user');
    return true;
  };
  /** Redraws both lists and the count. focusAt: the position in the list whose input should get the focus. */
  const renderGuide = (focusAt = null) => {
    if (!guide) return;
    const { heads, blanks: found } = scan();
    blanks = found;
    $('doc-blank-count').textContent = String(found.length);
    $('doc-side-n').textContent = found.length ? found.length + (found.length === 1 ? ' blank' : ' blanks') : 'Details';
    nextStep();
    $('doc-blank-count').className = 'badge ms-1 ' + (found.length ? 'text-bg-warning' : 'text-bg-success');
    // (2.47.0) The warnings in the Send for signature and acknowledgment dialogs count the published text, which is
    // what they send (documents/_blank_warning): the editor's draft doesn't change them.
    const list = $('doc-blanks');
    list.replaceChildren();
    if (!found.length) {
      const p = document.createElement('p');
      p.className = 'text-muted px-3 py-2 mb-0';
      p.textContent = 'No blanks left to fill.';
      list.appendChild(p);
    }
    let lastHead = null;
    found.forEach((b, i) => {
      if (b.head !== lastHead) {
        lastHead = b.head;
        const h = document.createElement('div');
        h.className = 'doc-guide-head';
        h.textContent = b.head >= 0 ? heads[b.head].text : 'Start of the document';
        list.appendChild(h);
      }
      const row = document.createElement('div');
      row.className = 'doc-blank';
      row.dataset.blank = b.text;
      const ctx = document.createElement('a');
      ctx.href = '#';
      ctx.className = 'doc-blank-ctx';
      ctx.title = 'Show it in the document';
      ctx.append(document.createTextNode((b.before.length >= 60 ? '…' : '') + b.before));
      const mark = document.createElement('mark');
      mark.textContent = b.text;
      ctx.appendChild(mark);
      ctx.addEventListener('click', (e) => { e.preventDefault(); goTo(b.index, b.text.length); });
      row.appendChild(ctx);
      if (canEdit) {
        const form = document.createElement('form');
        form.className = 'input-group input-group-sm mt-1';
        const input = document.createElement('input');
        input.className = 'form-control';
        input.placeholder = b.text.slice(1, -1);
        input.setAttribute('aria-label', 'Fill ' + b.text);
        input.maxLength = 500;
        const btn = document.createElement('button');
        btn.className = 'btn btn-default';
        btn.textContent = 'Fill';
        form.append(input, btn);
        // (2.58.0) a suggested value ("[quarterly]") can stay as it is, and the same blank elsewhere can take the same answer
        const more = document.createElement('div');
        more.className = 'doc-blank-more';
        const act = (label, attr, fn) => {
          const a = document.createElement('button');
          a.type = 'button';
          a.className = 'btn btn-link btn-sm p-0 me-2';
          a.textContent = label;
          a.setAttribute(attr, '');
          a.addEventListener('click', () => { const done = fn(); clearTimeout(guideTimer); renderGuide(done ? i : null); });
          more.append(a);
        };
        if (SUGGESTED.test(b.text.slice(1, -1).trim())) act('Keep "' + b.text.slice(1, -1).trim() + '"', 'data-blank-keep', () => fillBlank(b, b.text.slice(1, -1)));
        const same = found.filter((x) => x.text === b.text);
        if (same.length > 1) {
          act('Fill all ' + same.length + ' the same', 'data-blank-all', () => {
            if (!input.value.trim()) { input.focus(); return false; }
            same.slice().reverse().forEach((x) => fillBlank(x, input.value)); // from the end, so the others stay where they are
            return true;
          });
        }
        form.addEventListener('submit', (e) => {
          e.preventDefault();
          const filled = fillBlank(blanks[i] && blanks[i].index === b.index ? blanks[i] : b, input.value);
          clearTimeout(guideTimer); // the fill's text-change would redraw again and take the focus away
          renderGuide(filled ? i : null);
        });
        row.appendChild(form);
        if (more.childElementCount) row.appendChild(more);
        if (focusAt === i) setTimeout(() => input.focus(), 0);
      }
      list.appendChild(row);
    });
    if (toSign) { // (2.56.0)
      const p = document.createElement('p');
      p.className = 'small text-muted px-3 py-2 mb-0';
      p.dataset.toSign = '';
      p.textContent = 'The approval block (name, signature and dates) is filled in when the document is signed.';
      list.appendChild(p);
    }
    // The outline: each heading, indented by level, with the blanks left under it
    const out = $('doc-outline');
    out.replaceChildren();
    if (!heads.length) {
      const p = document.createElement('p');
      p.className = 'text-muted px-3 py-2 mb-0';
      p.textContent = 'No headings yet. Headings (Heading 1-3 in the toolbar) show here.';
      out.appendChild(p);
    }
    heads.forEach((h, i) => {
      const a = document.createElement('a');
      a.href = '#';
      a.className = 'doc-outline-item level-' + h.level;
      a.textContent = h.text;
      const n = found.filter((b) => b.head === i).length;
      if (n) {
        const badge = document.createElement('span');
        badge.className = 'badge text-bg-warning ms-1';
        badge.textContent = String(n);
        badge.title = n + (n === 1 ? ' blank' : ' blanks') + ' to fill';
        a.appendChild(badge);
      }
      a.addEventListener('click', (e) => { e.preventDefault(); goTo(h.index, 0); });
      out.appendChild(a);
    });
  };
  /** Blanks left in the editor now. */
  const scanCount = () => scan().blanks.length;
  let guideTimer = null;
  if (guide) {
    quill.on('text-change', () => { clearTimeout(guideTimer); guideTimer = setTimeout(() => renderGuide(), 400); });
    renderGuide();
  }

  // Fill from client details: saves what's typed first, then the server fills the blanks the client's details answer
  // on that version and the editor loads the result
  const fillFacts = $('doc-fill-facts');
  if (fillFacts) fillFacts.addEventListener('click', async () => {
    fillFacts.disabled = true;
    try {
      clearTimeout(timer);
      if (dirty || saving) await save();
      for (let i = 0; saving && i < 50; i++) await new Promise((r) => setTimeout(r, 100));
      if (dirty || conflictVersion !== null) { setState('Save your changes first', 'text-warning'); return; }
      const { status, json } = await post('/documents/' + id + '/facts', { base_version: String(version) });
      if (status === 409) { showConflict(json); return; }
      if (!json.ok) throw new Error(json.error || 'Not filled');
      if (json.filled) {
        // loadLatest(true) never replaces typing done while the fill ran: it shows the conflict bar instead
        if (!(await loadLatest(true))) return;
        setState('Filled ' + json.filled + (json.filled === 1 ? ' blank' : ' blanks') + ' from the client answers', 'text-success');
      } else {
        setState(json.no_facts ? 'No client answers yet' : 'No blanks here match the client answers', 'text-muted');
      }
    } catch (e) {
      setState('Couldn’t fill from the client answers', 'text-danger');
    } finally {
      fillFacts.disabled = false;
    }
  });

  // ---- Presence + live refresh ---------------------------------------------------
  const presence = $('doc-presence');
  /**
   * Every 10 s (15 s read-only): says I'm here (and whether I'm typing), shows who else is, and pulls in a newer
   * saved version when I have nothing unsaved. Names come from the server and are set as text; avatar is the
   * server's own avatar_url() path, used only as an image source.
   */
  const heartbeat = async () => {
    try {
      const editing = canEdit && Date.now() - lastTyped < 30000 ? '1' : '0';
      const { json } = await post('/documents/' + id + '/presence', { editing });
      presence.innerHTML = '';
      (json.others || []).forEach((o) => {
        const s = document.createElement(o.avatar ? 'img' : 'span');
        s.className = 'presence-dot' + (o.editing ? ' is-editing' : '') + (o.avatar ? ' avatar-img' : '');
        s.title = o.name + (o.editing ? ' is editing' : ' is viewing');
        if (o.avatar) { s.src = o.avatar; s.alt = o.name; } else { s.textContent = o.initials; }
        presence.appendChild(s);
      });
      if ((json.others || []).length) {
        const t = document.createElement('span');
        t.className = 'small text-muted ms-1';
        const names = json.others.map((o) => o.name.split(' ')[0]);
        t.textContent = names.join(', ') + (json.others.some((o) => o.editing) ? ' editing' : ' here');
        presence.appendChild(t);
      }
      if (json.version > version) {
        if (!dirty && !saving) {
          // someone else saved: pull it in live (unless typing starts while it loads)
          if (await loadLatest(true)) setState('Updated with ' + (json.updated_by || 'another user') + '’s changes', 'text-info');
        } else if (conflictVersion === null) {
          showConflict(json);
        }
      }
    } catch (e) { /* offline: try again next tick */ }
  };
  heartbeat();
  setInterval(heartbeat, canEdit ? 10000 : 15000);

  window.addEventListener('beforeunload', (e) => {
    if (dirty || saving) { e.preventDefault(); e.returnValue = ''; }
  });
});
