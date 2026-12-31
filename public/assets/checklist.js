// 2.57.0 The compliance checklist (views/compliance/checklist.php): search, filters and keys on the page; each control's
// details load when opened; every change saves by itself and the server answers with the control as it is now.
//
// Each control has one state (st): what still has to be sent (a status, a button's action, and whatever its boxes hold that
// differs from "was", the text the person started from), an open conflict and the last failure. Each value goes with what it
// started from (base), so the server refuses it only when somebody else changed that same thing since. Requests of one control go one after the other (line), and what is sent is worked out when it goes, so
// nothing typed meanwhile is lost or taken for saved. While a conflict is open nothing of that control is sent until the
// person chooses. The row and the details are updated in place, never the box, file button or link form being used.
// The HTML put in the page is this site's own, escaped by the server; messages are set with textContent.
(() => {
  const root = document.getElementById('checklist');
  if (!root) return;
  const base = root.dataset.base, edit = root.hasAttribute('data-edit');
  const $ = (s, el = root) => el.querySelector(s), $$ = (s, el = root) => Array.from(el.querySelectorAll(s));
  root.classList.add('js');
  let filter = root.dataset.filter;
  const project = root.dataset.project;
  const row = (id) => document.getElementById('c' + id);
  const item = (el) => el.closest('.ck-item');
  const idOf = (el) => $('.ck-row', item(el)).dataset.row;
  const states = {};
  const st = (id) => (states[id] ??= { status: null, base: null, acts: [], conflict: null, failed: false, sending: false, current: null, saves: 0, line: Promise.resolve(), timer: null });
  const isOpen = (id) => item(row(id)).classList.contains('open');
  const boxes = (id) => $$('[data-ck-field]', item(row(id)));
  const plain = (v) => (v || '').replace(/\r\n/g, '\n').trim(); // as the server keeps it: a space or line just typed isn't a change yet
  const dirty = (f) => f.dataset.was !== undefined && plain(f.value) !== plain(f.dataset.was);
  /** Marks a button as busy (not "disabled": that would drop the keyboard's place). False when it already was. */
  const busy = (b, on = true) => { if (!b) return true; if (on && b.dataset.busy) return false; on ? (b.dataset.busy = '1') : delete b.dataset.busy; b.setAttribute('aria-disabled', String(on)); return true; };
  const unsent = (id) => { const s = st(id); return s.status !== null || s.acts.length > 0 || boxes(id).some((f) => dirty(f) || f.validity.badInput); };
  /** Runs fn once everything asked for this control before it has finished. */
  const inLine = (id, fn) => { const s = st(id); s.line = s.line.then(fn, fn); return s.line; };

  // ---- Talking to the server
  const post = async (path, data) => {
    const body = new FormData();
    Object.entries(data).forEach(([k, v]) => (Array.isArray(v) ? v : [v]).forEach((x) => body.append(k, x)));
    body.append('_csrf', root.dataset.csrf);
    let r;
    try { r = await fetch(base + path, { method: 'POST', body, headers: { Accept: 'application/json' } }); } catch (e) { return { ok: false, message: 'No connection.' }; }
    if (r.status === 413) return { ok: false, message: 'The file is larger than the server accepts.' };
    try { if (!r.redirected) return { ...(await r.json()), code: r.status }; } catch (e) { /* not an answer of ours: below */ }
    return { ok: false, code: r.redirected ? 419 : r.status, message: 'The server didn’t answer as expected.' };
  };
  /** Posts; when the session's token changed (its person signed in again in another tab), once more with the new one. */
  const send = async (path, data) => {
    let j = await post(path, data);
    if (j.code !== 419) return j;
    try { const r = await fetch(base + '/token', { headers: { Accept: 'application/json' } }); if (r.redirected || !r.ok) throw new Error(); root.dataset.csrf = (await r.json()).csrf; } catch (e) { return { ok: false, message: 'You were signed out. Sign in again in another tab, then come back here.' }; }
    j = await post(path, data);
    return j;
  };
  /** A message in the bar, with buttons [[label, fn]]. tone: success, warning, danger. */
  const say = (text, tone = 'success', buttons = [], list = []) => {
    const m = $('[data-ck-msg]');
    m.className = 'ck-msg alert alert-' + tone + ' py-2 mb-0' + (text ? '' : ' d-none');
    m.textContent = text;
    if (list.length) { const ul = document.createElement('ul'); ul.className = 'mb-1 mt-1 small'; list.slice(0, 12).concat(list.length > 12 ? ['…and ' + (list.length - 12) + ' more'] : []).forEach((t) => { const li = document.createElement('li'); li.textContent = t; ul.append(li); }); m.append(ul); }
    buttons.forEach(([label, fn]) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-xs btn-default ms-2'; b.textContent = label; b.addEventListener('click', () => { if (busy(b)) fn(); }); m.append(b); });
  };
  /** A few words in a control's row, also for screen readers (from one place that stays, so they are read out). */
  const said = (id, text, tone = 'muted', button = null) => {
    const s = $('[data-ck-said]', row(id)), had = s.contains(document.activeElement);
    s.className = 'ck-said text-' + tone;
    s.textContent = text;
    if (button) { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-link btn-sm p-0 ms-1'; b.textContent = button[0]; b.addEventListener('click', button[1]); s.append(b); }
    if (had) $('[data-ck-open]', row(id)).focus({ preventScroll: true });
    if (text && text !== 'Saving…') $('[data-ck-live]').textContent = ($('.ck-ref', row(id)).textContent + ': ' + text).trim();
  };
  addEventListener('beforeunload', (e) => { if (Object.keys(states).some((id) => row(id) && (states[id].sending || states[id].conflict || unsent(id)))) e.preventDefault(); });

  // ---- Search, section and filters
  const shows = (r) => {
    const words = ($('[data-ck-search]').value || '').toLowerCase().split(/\s+/).filter(Boolean);
    const sec = $('[data-ck-section]').value;
    return words.every((w) => r.dataset.text.includes(w)) && (sec === '' || r.closest('[data-ck-sec]').dataset.ckSec === sec)
      && (filter === '' || (filter === 'project' ? r.dataset.projects.split(' ').includes(project) : r.dataset.is.split(' ').includes(filter)));
  };
  /** Shows what matches. A control being worked on stays where it is until the filter changes (keep). */
  const apply = (keep = true) => {
    let any = false;
    $$('[data-ck-sec]').forEach((s) => {
      let some = false;
      $$('.ck-item', s).forEach((i) => {
        const on = shows($('.ck-row', i)) || (keep && !i.hidden && i.dataset.touched === '1');
        i.hidden = !on;
        if (!on) { const t = $('[data-ck-tick]', i); if (t) t.checked = false; }
        some = some || on;
      });
      s.hidden = !some;
      any = any || some;
    });
    $('[data-ck-none]').classList.toggle('d-none', any);
    ticks();
  };
  const counts = () => {
    const rows = $$('.ck-row');
    $$('[data-ck-filter]').forEach((a) => { const f = a.dataset.ckFilter; $('.ck-n', a).textContent = String(f === '' ? rows.length : rows.filter((r) => r.dataset.is.split(' ').includes(f)).length); });
    const rv = document.getElementById('ck-review'); // 2.60.0 the open review's numbers
    if (rv) {
      const left = rows.filter((r) => r.dataset.is.split(' ').includes('review')).length, f = rv.querySelector('[data-ck-rvfinish]');
      rv.querySelector('[data-ck-rvdone]').textContent = String(rows.length - left);
      f.textContent = left ? 'About this review' : 'Finish the review';
      f.classList.toggle('btn-primary', !left);
      f.classList.toggle('btn-default', !!left);
    }
    const b = document.getElementById('xw-fill-all');
    if (b) { const n = rows.filter((r) => r.dataset.ckFill === '1').length; b.hidden = !n; b.lastChild.textContent = 'Fill ' + n + ' from matching answers'; }
  };
  const setFilter = (f) => {
    filter = f;
    $$('.ck-item').forEach((i) => { delete i.dataset.touched; });
    $$('[data-ck-filter]').forEach((a) => { const on = a.dataset.ckFilter === f; a.classList.toggle('btn-primary', on); a.classList.toggle('btn-default', !on); on ? a.setAttribute('aria-current', 'true') : a.removeAttribute('aria-current'); });
    history.replaceState(null, '', location.pathname + (f ? '?filter=' + f : ''));
    apply(false);
  };
  $('[data-ck-search]').addEventListener('input', () => apply(false));
  $('[data-ck-section]').addEventListener('change', () => apply(false));

  // ---- Putting the server's answer in the page
  /** The row's status buttons: what was asked for last, else what is saved. */
  const buttons = (id) => {
    const now = st(id).status ?? row(id).dataset.status;
    $$('[data-ck-status]', row(id)).forEach((b) => { const on = b.dataset.ckStatus === now; b.classList.toggle('active', on); b.setAttribute('aria-pressed', String(on)); });
  };
  /** Updates a control's row in place from its HTML, so the button or tick in use stays. */
  const freshRow = (id, html) => {
    const t = document.createElement('div'), r = row(id);
    t.innerHTML = html;
    const n = t.querySelector('.ck-row');
    ['is', 'status', 'projects', 'ckFill', 'text'].forEach((k) => { r.dataset[k] = n.dataset[k]; });
    $('[data-ck-marks]', r).innerHTML = $('[data-ck-marks]', n).innerHTML;
    buttons(id);
  };
  /**
   * mine: this person's own change of status. What is still waiting and started from the status before it then starts from the
   * new one; after anybody else's change it doesn't, so that is asked about.
   */
  const paint = (j, mine = false) => {
    Object.entries(j.rows || {}).forEach(([id, r]) => { if (row(id)) {
      const before = row(id).dataset.status;
      if (mine) [st(id), ...st(id).acts].forEach((x) => { if (x.base === before) x.base = r.status; });
      freshRow(id, r.html); st(id).saves++; item(row(id)).dataset.touched = '1'; } });
    if (j.summary) {
      const s = $('[data-ck-score]', document);
      s.textContent = j.summary.label;
      s.className = 'badge text-bg-' + j.summary.tone + ' align-middle';
      $$('[data-ck-sec]').forEach((x) => { if (j.summary.sections[x.dataset.name] !== undefined) $('[data-ck-met]', x).textContent = j.summary.sections[x.dataset.name]; });
    }
    counts();
    apply();
  };
  /**
   * Puts a control's details in place. The first time all of it; after that each part that only shows something, and the boxes
   * without unsaved text. One with unsaved text keeps it, and what it started from. give: boxes (by name) that take the
   * server's text whatever they hold; rebase: boxes that keep theirs but now start from the server's (Use mine).
   */
  const details = (id, html, give = [], rebase = []) => {
    const i = item(row(id));
    let b = $('.ck-body', i);
    const t = document.createElement('div');
    t.innerHTML = html;
    t.querySelector('[data-ck-fresh]')?.remove();
    if (!b) {
      b = document.createElement('div');
      b.className = 'ck-body';
      b.append(...t.childNodes);
      b.hidden = !isOpen(id);
      i.append(b);
      boxes(id).forEach((f) => { f.dataset.was = f.value; });
      return;
    }
    const open = $$('[data-ck-part] details', b).filter((d) => d.open).map((d) => d.closest('[data-ck-part]').dataset.ckPart), inside = document.activeElement;
    $$('[data-ck-part]', b).forEach((part) => {
      const n = t.querySelector('[data-ck-part="' + part.dataset.ckPart + '"]');
      if (!n || (part.contains(inside) && inside.matches('select'))) return; // (a quarter being picked)
      const had = part.contains(inside);
      part.innerHTML = n.innerHTML;
      if (open.includes(part.dataset.ckPart)) $$('details', part).forEach((d) => { d.open = true; });
      if (had) $('[data-ck-open]', row(id)).focus({ preventScroll: true });
    });
    boxes(id).forEach((f) => {
      const n = t.querySelector('[data-ck-field="' + f.dataset.ckField + '"]');
      if (!n) return;
      const k = f.dataset.ckField;
      if (rebase.includes(k)) { f.dataset.was = n.value; return; }
      if (!give.includes(k) && (dirty(f) || f.validity.badInput)) return;
      if (plain(f.value) !== plain(n.value)) f.value = n.value;
      f.dataset.was = n.value;
    });
    const docs = $('[data-ck-doc]', b), nd = t.querySelector('[data-ck-doc]');
    if (docs && nd && docs !== inside) docs.innerHTML = nd.innerHTML;
  };

  // ---- Saving one control
  /** Sends what a control has to send, one request at a time, until nothing is left. */
  const pump = (id) => inLine(id, async () => {
    const s = st(id);
    for (;;) {
      if (s.conflict) return;
      clearTimeout(s.timer);
      const typed = boxes(id).filter((f) => dirty(f) && f.checkValidity());
      const data = Object.fromEntries(typed.map((f) => [f.dataset.ckField, f.value]));
      const from = Object.fromEntries(typed.map((f) => ['base[' + f.dataset.ckField + ']', f.dataset.was]));
      if (s.status !== null) { data.status = s.status; from['base[status]'] = s.base; }
      const act = Object.keys(data).length ? null : s.acts[0];
      if (!Object.keys(data).length && !act) break;
      s.sending = true;
      s.current = act;
      said(id, 'Saving…');
      const j = await send('/' + id, act ? { ...act.data, 'base[status]': act.base } : { ...data, ...from });
      s.sending = false;
      s.current = null;
      if (!j.ok && act?.replaced) drop(id, (a) => a === act); // another status was pressed since: that one counts
      if (j.code === 409 && act?.replaced) { paint(j); continue; }
      if (j.code === 409 && j.conflict) { conflict(id, j, act); return; }
      if (!j.ok) {
        s.failed = true;
        said(id, (j.message || '') + ' Not saved.', 'danger', ['Try again', () => pump(id)]);
        return;
      }
      s.failed = false;
      typed.forEach((f) => { f.dataset.was = data[f.dataset.ckField]; }); // what was sent, whatever the box holds by now
      if (act) s.acts = s.acts.filter((a) => a !== act); else if (s.status === data.status) s.status = null;
      paint(j, !!(act?.data.status || data.status));
      if (isOpen(id) || $('.ck-body', item(row(id)))) details(id, j.detail);
      s.undo = j.undo || (act || data.status ? null : s.undo);
      if (boxes(id).some((f) => dirty(f)) && s.status === null && !s.acts.length && boxes(id).includes(document.activeElement)) { later(id); return; } // still typing: at the next pause
    }
    if (boxes(id).some((f) => f.validity.badInput)) said(id, 'Finish the date to save it.', 'danger');
    else if (!s.failed && $('[data-ck-said]', row(id)).textContent.startsWith('Saving')) said(id, 'Saved', 'success', s.undo ? ['Undo', () => { const u = s.undo; s.undo = null; undo(u); }] : null);
  });
  const later = (id) => { const s = st(id); clearTimeout(s.timer); s.timer = setTimeout(() => pump(id), 2500); };
  /** Somebody else changed the control: both versions, and a choice. Nothing is sent before it. */
  const conflict = (id, j, was) => {
    const s = st(id), i = item(row(id)), f = j.fields;
    s.conflict = j;
    paint(j);
    const n = s.saves;
    if (isOpen(id) || $('.ck-body', i)) details(id, j.detail);
    said(id, 'Not saved: choose below', 'danger');
    $('[data-ck-conflict]', i)?.remove();
    const d = document.createElement('div'), p = document.createElement('p'), v = document.createElement('div'), mine = document.createElement('button'), theirs = document.createElement('button');
    d.className = 'ck-conflict callout callout-warning';
    d.dataset.ckConflict = id;
    p.className = 'small mb-1 fw-semibold';
    p.textContent = j.message + ' Theirs is saved.';
    v.innerHTML = j.conflict;
    [mine, theirs].forEach((b) => { b.type = 'button'; });
    mine.className = 'btn btn-xs btn-warning mt-2';
    mine.textContent = 'Use mine';
    theirs.className = 'btn btn-xs btn-default mt-2 ms-1';
    theirs.textContent = 'Keep theirs';
    const done = () => { d.remove(); s.conflict = null; $('[data-ck-open]', row(id)).focus({ preventScroll: true }); };
    // Either way only what the box names is decided; anything else typed goes on to be saved
    mine.addEventListener('click', () => { if (was) was.base = j.rows[id].status; else if (f.includes('status')) s.base = j.rows[id].status; if ($('.ck-body', i)) details(id, j.detail, [], f); done(); pump(id); });
    theirs.addEventListener('click', () => { if (was) drop(id, (a) => a === was); else if (f.includes('status')) s.status = null; if ($('.ck-body', i)) details(id, j.detail, f); s.failed = false; done(); buttons(id); said(id, 'Kept theirs'); if (unsent(id)) pump(id); else if (n !== s.saves && isOpen(id)) load(id); });
    d.append(p, v, mine, theirs);
    row(id).after(d);
  };
  const status = (id, to) => {
    const s = st(id);
    if ((s.status ?? row(id).dataset.status) === to && !s.acts.length) {
      // 2.60.0 during a review, pressing the status it already has says it's still correct
      if (s.status === null && !s.sending && to !== 'not_assessed' && row(id).dataset.is.split(' ').includes('review')) act(id, { ok: '1' });
      return;
    }
    if (s.current?.data.status) s.current.replaced = true; // on its way: this one comes after it
    drop(id, (a) => a.data.status && a !== s.current); // not sent yet: this one is newer
    if (s.status === null) s.base = row(id).dataset.status;
    s.status = to === row(id).dataset.status && !s.sending ? null : to; // back to what is saved, before anything went: nothing to send
    buttons(id);
    if (s.status === null && !unsent(id)) { s.failed = false; said(id, ''); return; }
    pump(id);
  };
  /** Drops waiting actions, and lets their buttons be pressed again. */
  const drop = (id, which) => { const s = st(id); s.acts = s.acts.filter((a) => !which(a)); $$('[data-ck-use], [data-ck-ok]', item(row(id))).forEach((b) => busy(b, false)); };
  const act = (id, data) => { st(id).acts.push({ data, base: row(id).dataset.status }); return pump(id); };
  /** Something else done to a control (a proof, a project), in line with its saves. */
  const task = (id, button, fn) => {
    if (!busy(button)) return undefined;
    pump(id);
    return inLine(id, async () => { try { await fn(); } finally { busy(button, false); } });
  };
  /** Takes changes back: maps of control => history entry, oldest first; undone newest first. */
  const undo = async (...steps) => {
    const ids = [...new Set(steps.flatMap(Object.keys))].filter((id) => row(id));
    const left = [...steps].reverse(), done = new Set();
    let lost = '';
    await together(ids, async () => {
      while (left.length) {
        const j = await send('/undo', Object.fromEntries(Object.entries(left[0]).map(([k, v]) => ['h[' + k + ']', v])));
        if (!j.rows) { lost = (j.message || '') + ' Not undone.'; return; } // no answer: the rest can be tried again
        paint(j, true);
        j.done.forEach((id) => done.add(String(id)));
        left.shift();
      }
    });
    const text = lost || (done.size === ids.length ? 'Undone.' : done.size ? 'Undid ' + done.size + ' of ' + ids.length + ': the others changed since.' : 'It changed since, so it can’t be undone.'), tone = !lost && done.size ? 'success' : 'danger';
    ids.forEach((id) => { if (isOpen(id)) load(id); });
    if (ids.length === 1) { say(''); said(ids[0], text, tone, lost ? ['Try again', () => undo(...left.reverse())] : null); } else say(text, tone, lost ? [['Try again', () => undo(...left.reverse())]] : []);
  };
  /** Runs fn for several controls once their saves are done, and holds theirs back until it is. */
  const together = async (ids, fn) => {
    ids.forEach((id) => pump(id));
    let go;
    const hold = new Promise((r) => { go = r; });
    await Promise.all(ids.map((id) => new Promise((ready) => { inLine(id, () => { ready(); return hold; }); })));
    try { return await fn(); } finally { go(); }
  };

  // ---- Opening
  const load = async (id) => {
    const n = st(id).saves;
    let html;
    try { const r = await fetch(base + '/' + id); if (!r.ok || r.redirected) throw new Error(); html = await r.text(); } catch (e) { said(id, 'Couldn’t load the details.', 'danger', ['Try again', () => load(id)]); return; }
    const s = st(id);
    if (!isOpen(id) || (n !== s.saves && $('.ck-body', item(row(id))))) return; // saved meanwhile: that answer is newer
    const t = document.createElement('div');
    t.innerHTML = html;
    const fresh = t.querySelector('[data-ck-fresh]');
    if (fresh && n === s.saves && !s.sending && !s.conflict) freshRow(id, fresh.innerHTML);
    details(id, html);
  };
  const toggle = async (id, on = null) => {
    const i = item(row(id)), open = on === null ? !isOpen(id) : on;
    i.classList.toggle('open', open);
    i.dataset.touched = '1';
    $('[data-ck-open]', i).setAttribute('aria-expanded', String(open));
    const b = $('.ck-body', i);
    if (b) b.hidden = !open;
    if (!open) pump(id);
    else await load(id);
  };
  if (edit) {
    root.addEventListener('input', (e) => { if (e.target.matches('[data-ck-field]')) later(idOf(e.target)); });
    root.addEventListener('focusout', (e) => { if (e.target.matches('[data-ck-field]') && unsent(idOf(e.target))) pump(idOf(e.target)); });
  }

  // ---- Buttons
  const proof = (id, data, button = null, then = null) => task(id, button, async () => {
    said(id, 'Adding…');
    const j = await send('/' + id + '/proof', data);
    if (!j.ok) { said(id, j.message || 'Not added.', 'danger'); return; }
    paint(j); details(id, j.detail); said(id, j.message, 'success'); if (then) then();
  });
  root.addEventListener('click', async (e) => {
    const t = e.target.closest('a, button');
    if (!t || !root.contains(t)) return;
    if (t.matches('[data-ck-open]')) { if (e.ctrlKey || e.metaKey || e.shiftKey) return; e.preventDefault(); toggle(idOf(t)); return; }
    if (t.matches('[data-ck-filter]')) { if (e.ctrlKey || e.metaKey) return; e.preventDefault(); setFilter(t.dataset.ckFilter); return; }
    if (t.matches('[data-ck-clear]')) { e.preventDefault(); $('[data-ck-search]').value = ''; $('[data-ck-section]').value = ''; setFilter(''); return; }
    if (!edit) return;
    const id = item(t) ? idOf(t) : null;
    if (t.matches('[data-ck-status]')) status(id, t.dataset.ckStatus);
    else if (t.matches('[data-ck-ok]')) { if (busy(t)) act(id, { ok: '1' }); }
    else if (t.matches('[data-ck-current]')) proof(id, { action: 'current' }, t);
    else if (t.matches('[data-ck-bok]')) { const ids = ticked(); await bulk({ action: 'ok', 'ids[]': ids }, t); untick(); }
    else if (t.matches('[data-ck-use]')) { if (!busy(t)) return; if (!st(id).sending) st(id).status = null; act(id, { status: t.dataset.status, from: t.dataset.from, detail: t.dataset.detail, fill: '1', ...(t.dataset.from === 'match' ? { notes: t.dataset.notes, evidence: t.dataset.evidence, document_id: t.dataset.doc } : {}) }); }
    else if (t.matches('[data-ck-link]')) { const f = $('[data-ck-linkform]', item(t)); f.classList.toggle('d-none'); if (!f.classList.contains('d-none')) $('[data-ck-url]', f).focus(); }
    else if (t.matches('[data-ck-addlink]')) {
      const f = t.closest('[data-ck-linkform]'), u = $('[data-ck-url]', f), n = $('[data-ck-urlname]', f);
      proof(id, { url: u.value, label: n.value }, t, () => { u.value = ''; n.value = ''; f.classList.add('d-none'); $('[data-ck-link]', item(f)).focus(); });
    } else if (t.matches('[data-ck-unproof]')) {
      if (!(await alignConfirm({ title: 'Take this proof off the control?', text: 'The document itself is kept.', ok: 'Take off' }))) return;
      task(id, t, async () => {
        const j = await send('/' + id + '/proof/' + t.dataset.ckUnproof + '/remove', {});
        if (j.ok) { paint(j); details(id, j.detail); }
        said(id, j.message || 'Not done.', j.ok ? 'success' : 'danger');
        $('[data-ck-open]', row(id)).focus({ preventScroll: true });
      });
    } else if (t.matches('[data-ck-project]')) {
      const quarter = $('[data-ck-quarter]', item(t)).value;
      task(id, t, async () => {
        const j = await send('/project', { 'ids[]': [id], quarter });
        if (j.ok) { paint(j); if (j.detail) details(id, j.detail); }
        said(id, j.ok ? 'Added to the roadmap' : j.message, j.ok ? 'success' : 'danger');
      });
    } else if (t.id === 'xw-fill-all') {
      const ids = $$('.ck-row[data-ck-fill="1"]').map((r) => r.dataset.row);
      if (await alignConfirm({ title: 'Fill ' + ids.length + ' from matching answers?', text: 'Each gets the answer, notes and proof its closest match has in another framework. You can undo it right after.', ok: 'Fill them' })) bulk({ action: 'fill', 'ids[]': ids }, t);
    } else if (t.matches('[data-ck-bnone]')) untick();
    else if (t.matches('[data-ck-bapply]')) {
      const s = $('[data-ck-bstatus]').value, o = $('[data-ck-bowner]').value.trim(), d = $('[data-ck-bdue]').value;
      bulk({ 'ids[]': ticked(), 'set[]': [s && 'status', o && 'owner', d && 'due_date'].filter(Boolean), status: s, owner: o, due_date: d }, t);
    } else if (t.matches('[data-ck-bproject]')) {
      if (!busy(t)) return;
      const j = await together(ticked(), () => send('/project', { 'ids[]': ticked() }));
      busy(t, false);
      if (j.ok) { paint(j); Object.keys(j.rows).forEach((x) => { if (isOpen(x)) load(x); }); untick(); }
      say(j.message || 'Not added.', j.ok ? 'success' : 'danger');
    }
  });
  root.addEventListener('change', (e) => {
    const t = e.target;
    if (t.matches('[data-ck-file]') && t.files[0]) { const f = t.files[0]; proof(idOf(t), { file: f }); t.value = ''; }
    else if (t.matches('[data-ck-doc]') && t.value) { proof(idOf(t), { document_id: t.value }); t.value = ''; }
    else if (t.matches('[data-ck-tickall]')) { $$('.ck-item:not([hidden]) [data-ck-tick]', t.closest('[data-ck-sec]')).forEach((c) => { c.checked = t.checked; }); ticks(); }
    else if (t.matches('[data-ck-tick]')) ticks();
  });
  root.addEventListener('submit', (e) => e.preventDefault()); // Enter in a box of a control opened by the address: it saves itself
  // Dropping files: on an open control, or anywhere on its row
  const zone = (e) => edit && e.dataTransfer && Array.from(e.dataTransfer.types).includes('Files') && e.target.closest && e.target.closest('.ck-item');
  root.addEventListener('dragover', (e) => { const i = zone(e); if (i) { e.preventDefault(); $$('.ck-item.drop').forEach((x) => x !== i && x.classList.remove('drop')); i.classList.add('drop'); } });
  root.addEventListener('dragleave', (e) => { const i = zone(e); if (i && !i.contains(e.relatedTarget)) i.classList.remove('drop'); });
  root.addEventListener('drop', async (e) => {
    const i = zone(e);
    if (!i) return;
    e.preventDefault();
    i.classList.remove('drop');
    const id = $('.ck-row', i).dataset.row, files = Array.from(e.dataTransfer.files);
    if (!isOpen(id)) await toggle(id, true);
    files.forEach((file) => proof(id, { file })); // one after the other
  });

  // ---- Several at once
  const ticked = () => $$('[data-ck-tick]:checked').map((c) => c.value);
  const untick = () => { $$('[data-ck-tick], [data-ck-tickall]').forEach((c) => { c.checked = false; }); ticks(); };
  function ticks() {
    const b = $('[data-ck-bulk]');
    if (!b) return;
    const n = ticked().length;
    b.classList.toggle('d-none', !n);
    $('[data-ck-ticked]', b).textContent = String(n);
  }
  /** back: what the earlier steps of the same change can undo, so Undo takes all of it back. */
  const bulk = async (data, button = null, back = []) => {
    if (!busy(button)) return;
    say('Saving…', 'info');
    const j = await together(data['ids[]'], () => send('/bulk', data));
    busy(button, false);
    const all = j.undo ? [...back, j.undo] : back, take = all.length ? [['Undo', () => undo(...all)]] : [];
    if (!j.ok) { say((j.message || '') + ' Nothing was changed.', 'danger', take); return; }
    paint(j, data.action === 'fill' || (data['set[]'] || []).includes('status'));
    data['ids[]'].forEach((id) => { if (isOpen(id)) load(id); });
    if (j.raise && j.raise.length) say((j.message ? j.message + ' ' : '') + 'These have a problem recorded. Change them too?', 'warning', [['Change ' + j.raise.length + ' too', () => bulk({ ...data, 'ids[]': j.raise.map(String), replace: '1' }, null, all)], ['Leave them', () => say('')], ...take], j.raiseNames);
    else { say(j.message, 'success', take); if (!data.action) { ['[data-ck-bstatus]', '[data-ck-bowner]', '[data-ck-bdue]'].forEach((s) => { $(s).value = ''; }); untick(); } }
  };

  // ---- Keys
  const KEYS = ['not_assessed', 'met', 'partial', 'not_met', 'na'];
  document.addEventListener('keydown', (e) => {
    if (e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented || document.querySelector('.modal.show')) return;
    const a = document.activeElement, typing = a && a.matches('input:not([type=checkbox]), textarea, select');
    if (e.key === '/' && !typing) { e.preventDefault(); $('[data-ck-search]').focus(); return; }
    if (e.key === 'Escape' && a === $('[data-ck-search]')) { a.value = ''; apply(false); return; }
    if (typing && !(a === $('[data-ck-search]') && e.key === 'ArrowDown')) return;
    const at = a && a.closest && a.closest('.ck-row');
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      if (!at && a !== $('[data-ck-search]')) return;
      const vis = $$('.ck-item:not([hidden]) > .ck-row'), n = at ? vis.indexOf(at) + (e.key === 'ArrowDown' ? 1 : -1) : 0;
      if (vis[n]) { e.preventDefault(); $('[data-ck-open]', vis[n]).focus(); }
    } else if (at && edit && /^[1-5]$/.test(e.key)) { e.preventDefault(); status(at.dataset.row, KEYS[Number(e.key) - 1]); }
  });

  // ---- A control opened by the address
  $$('.ck-body').forEach((b) => { $$('[data-ck-field]', b).forEach((f) => { f.dataset.was = f.defaultValue; }); });
  if (root.dataset.open !== '0') { const i = item(row(root.dataset.open)); i.dataset.touched = '1'; i.scrollIntoView({ block: 'center' }); }
})();
