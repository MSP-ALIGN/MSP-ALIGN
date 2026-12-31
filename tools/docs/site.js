// mspalign.org: search, copy buttons, the open section in "On this page", release notes opened by their address. Everything
// runs in the visitor's browser; nothing is sent anywhere. The pages read fine without it.
(() => {
  const $ = (s, el = document) => el.querySelector(s), $$ = (s, el = document) => [...el.querySelectorAll(s)];

  // ---- the menu on a phone
  const menu = $('.menu');
  const fold = (open) => { document.body.classList.toggle('open', open); menu.setAttribute('aria-expanded', String(open)); };
  menu?.addEventListener('click', () => fold(!document.body.classList.contains('open')));
  addEventListener('keydown', (ev) => { if (ev.key === 'Escape' && document.body.classList.contains('open')) { fold(false); menu.focus(); } });
  matchMedia('(min-width: 961px)').addEventListener('change', () => fold(false));

  // ---- Copy, on every command and example
  $$('pre').forEach((pre) => {
    const box = document.createElement('div'), b = document.createElement('button');
    box.className = 'pre' + (pre.textContent.trim().includes('\n') ? '' : ' short');
    b.type = 'button'; b.className = 'copy'; b.textContent = 'Copy';
    pre.replaceWith(box); box.append(pre, b);
    b.addEventListener('click', async () => {
      try { await navigator.clipboard.writeText(pre.textContent.trimEnd()); b.textContent = 'Copied'; } catch (e) { getSelection().selectAllChildren(pre); b.textContent = 'Press Ctrl C'; }
      setTimeout(() => { b.textContent = 'Copy'; }, 2000);
    });
  });

  // ---- "On this page" follows the reader
  const toc = $$('nav.toc a'), heads = toc.map((a) => document.getElementById(decodeURIComponent(a.hash.slice(1))));
  if (toc.length) {
    const mark = () => { let i = heads.findLastIndex((h) => h && h.getBoundingClientRect().top < 140); if (i < 0) i = 0; toc.forEach((a, k) => a.classList.toggle('on', k === i)); };
    addEventListener('scroll', mark, { passive: true }); mark();
  }

  // ---- releases.html#2.55.0 opens that release
  const openHash = () => { let id = ''; try { id = decodeURIComponent(location.hash.slice(1)); } catch (e) { return; } const d = document.getElementById(id); if (d?.matches('details')) { d.open = true; d.scrollIntoView(); } };
  addEventListener('hashchange', openHash); openHash();
  let shut = []; // printing shows every release in full, then folds them again
  addEventListener('beforeprint', () => { shut = $$('details:not([open])'); shut.forEach((d) => { d.open = true; }); });
  addEventListener('afterprint', () => shut.forEach((d) => { d.open = false; }));

  // ---- the tour starts by itself, unless the visitor asked for less motion
  const v = $('#tour');
  if (v && matchMedia('(prefers-reduced-motion: no-preference)').matches) v.play()?.catch(() => {});

  // ---- search: search.json is read the first time it's opened
  const box = $('dialog.find'), input = $('input', box), list = $('ul', box), say = $('.say', box);
  let index = null, broken = false;
  const plain = (t) => t.toLowerCase().replace(/[‘’']/g, ''); // what's, what’s and whats are one word
  const load = async () => {
    if (index) return;
    try { index = (await (await fetch(box.dataset.index)).json()).map((r) => ({ ...r, low: plain(r.h + ' ' + r.p + ' ' + r.t), head: plain(r.h) })); broken = false; } catch (e) { broken = true; say.textContent = 'Search couldn’t load. Check your connection and try again.'; }
  };
  const start = 'Type to search every page, such as “backup key” or “Docker”.';
  const show = async () => { if (!box.open) box.showModal(); input.select(); say.textContent = start; say.hidden = false; await load(); if (input.value) search(); };
  const snippet = (r, words) => {
    const low = r.t.toLowerCase(), at = Math.max(0, Math.min(...words.map((w) => { const i = low.indexOf(w); return i < 0 ? 1e9 : i; })));
    const from = at > 1e8 ? 0 : Math.max(0, at - 50), s = (from ? '…' : '') + r.t.slice(from, from + 150) + (r.t.length > from + 150 ? '…' : '');
    const out = document.createElement('small'), re = new RegExp('(' + words.map((w) => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|') + ')', 'gi');
    s.split(re).forEach((part, i) => { if (i % 2) { const m = document.createElement('mark'); m.textContent = part; out.append(m); } else out.append(part); });
    return out;
  };
  const search = () => {
    const words = plain(input.value.trim()).split(/\s+/).filter(Boolean);
    if (broken) return;
    list.replaceChildren(); say.hidden = false;
    if (!words.length || !index) { say.textContent = start; return; }
    const all = words.join(' ');
    const score = (r) => words.reduce((n, w) => n + (r.head.includes(w) ? 12 : 0), 0) + (r.head === all ? 40 : 0) + (r.head.startsWith(all) ? 15 : 0) + (r.low.includes(all) ? 8 : 0) - (r.v ? 6 : 0);
    const hits = index.filter((r) => words.every((w) => r.low.includes(w))).map((r) => [score(r), r]).sort((a, b) => b[0] - a[0]);
    say.textContent = hits.length ? (hits.length > 12 ? 'The best 12 of ' + hits.length + ' results' : hits.length + (hits.length === 1 ? ' result' : ' results')) : 'Nothing found. Try fewer or other words.';
    hits.slice(0, 12).forEach(([, r]) => {
      const li = document.createElement('li'), a = document.createElement('a'), b = document.createElement('b'), where = document.createElement('small');
      a.href = r.u; b.textContent = r.h; where.textContent = r.p === r.h ? '' : r.p;
      a.append(b, where, snippet(r, words)); li.append(a); list.append(li);
    });
  };
  input.addEventListener('input', search);
  $$('[data-find]').forEach((b) => b.addEventListener('click', show));
  $('form', box).addEventListener('submit', (ev) => { ev.preventDefault(); $('a', list)?.click(); }); // Enter: the best result
  $('[data-find-close]', box).addEventListener('click', () => box.close());
  list.addEventListener('click', (ev) => { if (ev.target.closest('a')) box.close(); });
  box.addEventListener('click', (ev) => { if (ev.target === box) box.close(); });
  box.addEventListener('keydown', (ev) => {
    if (ev.key !== 'ArrowDown' && ev.key !== 'ArrowUp') return;
    const links = $$('a', list), i = links.indexOf(document.activeElement) + (ev.key === 'ArrowDown' ? 1 : -1);
    ev.preventDefault(); (links[i] || (i < 0 ? input : links[links.length - 1]))?.focus();
  });
  addEventListener('keydown', (ev) => {
    const typing = ev.target.closest?.('input, textarea, select, [contenteditable]');
    if ((ev.key.toLowerCase() === 'k' && (ev.ctrlKey || ev.metaKey)) || (ev.key === '/' && !typing)) { ev.preventDefault(); show(); }
  });
  if (/Mac|iPhone|iPad/.test(navigator.platform)) $$('.find-open kbd').forEach((k) => { k.textContent = '⌘ K'; });
})();
