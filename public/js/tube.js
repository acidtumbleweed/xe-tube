// xe-tube's page. The views are drawn on the server from phpxe components (GET /view/…: pages/view/ + components/,
// src/Views.php) and put in place here; this script routes, wires what's on screen, and runs what has to live in the
// page: the players, the TV's clock and remote, and the assistant drawer. Small pieces it builds itself come from the
// <template data-tpl> elements in pages/index.html (filled with text only). Data goes through /api (public/index.php).
// Routes are in the hash: #/, #/live, #/browse, #/tv (the guide), #/tv/<number>, #/channels, #/c/<slug>, #/watch/<id>,
// #/show/<id>, #/shows, #/s/<source id>, #/search/<q>, #/sources, #/youtube[/<q>], #/settings. It works like a cable box: the arrow keys move a highlight
// over whatever can be picked (`spatial`), Enter picks it. Sources that are due are read again from here (refreshDue).

const qs = (sel, root = document) => root.querySelector(sel);
const qsa = (sel, root = document) => [...root.querySelectorAll(sel)];
const main = qs('[data-main]');

// The server writes times in the person's own zone.
try { document.cookie = 'tz=' + encodeURIComponent(Intl.DateTimeFormat().resolvedOptions().timeZone) + '; path=/; SameSite=Strict'; } catch { /* the server's zone, then */ }

async function get(url) {
  return answer(await fetch(url, { headers: { Accept: 'application/json' } }));
}
async function post(url, body) {
  return answer(await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Xe-Tube': '1' }, body: JSON.stringify(body ?? {}) }));
}
async function answer(res) {
  let data = null;
  try { data = await res.json(); } catch { /* not JSON */ }
  if (!res.ok || data?.error) throw new Error(data?.error || `${res.status} ${res.statusText}`);
  return data;
}

/** A view's HTML from the server (errors come back as JSON {error}). */
async function view(url, signal = undefined) {
  const res = await fetch(url, { headers: { Accept: 'text/html' }, signal });
  if (!res.ok || (res.headers.get('Content-Type') || '').includes('json')) {
    let msg = '';
    try { msg = (await res.json()).error; } catch { /* not JSON */ }
    throw new Error(msg || `${res.status} ${res.statusText}`);
  }
  return res.text();
}
/** HTML → a fragment (a <template> parses table rows on their own too). */
function frag(html) {
  const t = document.createElement('template');
  t.innerHTML = html;
  return t.content;
}
/** Puts a view in the main area, unless the person has gone somewhere else meanwhile; returns its first element. */
async function draw(url) {
  const seq = state.seq;
  const html = await view(url);
  if (seq !== state.seq) return null;
  main.replaceChildren(frag(html));
  return main.firstElementChild;
}

/** A piece from pages/index.html: its [data-slot]s get text; an empty [data-optional] one is taken out. */
function tpl(name, slots = {}) {
  const el = qs(`template[data-tpl="${name}"]`).content.firstElementChild.cloneNode(true);
  for (const s of [el, ...qsa('[data-slot]', el)]) {
    if (!s.dataset.slot) continue;
    const v = slots[s.dataset.slot];
    if ((v ?? '') === '' && s.hasAttribute('data-optional')) s.remove();
    else s.textContent = v ?? '';
  }
  return el;
}

let toastTimer = 0;
function toast(text, bad = false) {
  const el = qs('[data-toast]');
  el.textContent = text;
  el.className = 'toast' + (bad ? ' bad' : '');
  el.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.hidden = true; }, bad ? 7000 : 3000);
}

const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
function clock(sec) {
  sec = Math.round(sec);
  if (!sec) return '';
  const hh = Math.floor(sec / 3600), mm = Math.floor((sec % 3600) / 60), ss = sec % 60;
  return (hh ? hh + ':' + String(mm).padStart(2, '0') : mm) + ':' + String(ss).padStart(2, '0');
}

// region app state

const state = { view: '', lastHash: '', seq: 0, shown: '' };

// The top bar: which tab is lit, the clock, and solid once the page scrolls under it.
const TAB = { home: 'home', tv: 'tv', channels: 'tv', live: 'live', browse: 'browse', s: 'browse', shows: 'browse', show: 'browse', sources: 'sources', settings: 'settings' };
function markNav() {
  const key = state.view.startsWith('c-') ? 'browse' : TAB[state.view] ?? '';
  qsa('.top [data-nav-key]').forEach((a) => a.classList.toggle('on', a.dataset.navKey === key));
}
const top = qs('[data-top]');
const solidTop = () => top.classList.toggle('solid', main.scrollTop > 8 || !!qs('.page, .watch', main));
main.addEventListener('scroll', solidTop, { passive: true });
function tick() {
  const t = new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  qs('[data-clock]').textContent = t;
  const banner = qs('[data-tv-clock]');
  if (banner) banner.textContent = t;
}
tick();
setInterval(tick, 5000);

function loading() {
  main.replaceChildren(tpl('loading'));
}
function failed(err) {
  main.replaceChildren(tpl('failed', { text: err.message }));
}

// Rows scroll sideways; "Show more" fetches the next page of a grid and puts it in place.
main.addEventListener('click', async (e) => {
  const b = e.target.closest('[data-scroll]');
  if (b) {
    const strip = b.parentElement.querySelector('.strip');
    strip.scrollBy({ left: Number(b.dataset.scroll) * strip.clientWidth * 0.85, behavior: 'smooth' });
    return;
  }
  const box = e.target.closest('[data-guide-box]');
  if (box) {
    e.preventDefault();
    e.stopPropagation();
    toggleGuide(box);
    return;
  }
  const more = e.target.closest('[data-more]');
  if (more) {
    more.disabled = true;
    try {
      const f = frag(await view(more.dataset.more));
      const wrap = more.closest('[data-more-wrap]');
      wrap.previousElementSibling.append(...qs('[data-grid]', f).children);
      wrap.replaceWith(qs('[data-more-wrap]', f));
    } catch (err) { toast(err.message, true); more.disabled = false; }
  }
});

// Asks streams whether they answer from here: six requests at a time, each about a few streams (`Tv::CheckStreams`).
// $list() = [{id, tag (gets data-state/-lp-state + its label), done(status)}]; the button stops it while it runs.
const STREAM_STATUS = { online: 'Plays here', blocked: 'Blocked here', offline: 'Off the air' };
let checking = null;
async function checkStreams(btn, progress, list, after = () => {}) {
  if (checking) { checking.stop = true; return; }
  const todo = list();
  if (!todo.length) return;
  const run = checking = { stop: false };
  const label = btn.textContent;
  const batches = [];
  for (let i = 0; i < todo.length; i += 8) batches.push(todo.slice(i, i + 8));
  let done = 0;
  const tally = { online: 0, blocked: 0, offline: 0 };
  const mark = (t, st, text) => { if ('lpState' in t.dataset) t.dataset.lpState = st; else t.dataset.state = st; t.textContent = text; };
  btn.textContent = 'Stop checking';
  progress.hidden = false;
  const show = () => { progress.textContent = `Checked ${done} of ${todo.length}: ${tally.online} play here, ${tally.blocked} blocked, ${tally.offline} off the air.`; };
  show();
  const worker = async () => {
    while (batches.length && !run.stop && btn.isConnected) {
      const batch = batches.shift();
      batch.forEach((x) => mark(x.tag, 'checking', 'Checking…'));
      let r = {};
      try { r = (await post('/api/tv/live/check', { items: batch.map((x) => Number(x.id)) })).status || {}; }
      catch (err) { run.stop = true; toast(err.message, true); }
      for (const x of batch) {
        const st = r[x.id] || '';
        mark(x.tag, st, STREAM_STATUS[st] || '');
        x.done(st);
        if (st) { tally[st]++; done++; }
      }
      show();
    }
  };
  await Promise.all(Array.from({ length: 6 }, worker));
  checking = null;
  btn.textContent = label;
  after();
}

// Pages of playlist streams (a source, a category): the live bar filters and sorts on the server; the choice is kept
// (localStorage `xe-tube-live`) for the next such page.
const LIVE_KEYS = ['region', 'country', 'status', 'sort'];
function liveQuery() {
  let f = {};
  try { f = JSON.parse(localStorage.getItem('xe-tube-live') || '{}') || {}; } catch { f = {}; }
  const q = new URLSearchParams();
  for (const k of LIVE_KEYS) if (f[k]) q.set(k, f[k]);
  return q.toString() ? '?' + q : '';
}
async function livePage(url) {
  const el = await draw(url + liveQuery());
  if (el) wireLiveBar(el, url);
}
function wireLiveBar(el, url) {
  const bar = qs('[data-live-bar]', el);
  if (!bar) return;
  const pick = (k) => qs(`[data-lb="${k}"]`, bar);
  // The filter is shared by every live list, so pages kept for Back (drawn with the old one) are dropped.
  const save = (f) => {
    try { localStorage.setItem('xe-tube-live', JSON.stringify(f)); } catch {}
    for (const h of [...kept.keys()]) if (['live', 's', 'c'].includes(pageOf(h))) kept.delete(h);
  };
  const redraw = async (focusKey) => {
    const top = main.scrollTop;
    const el2 = await draw(url + liveQuery());
    if (!el2) return;
    wireLiveBar(el2, url);
    main.scrollTop = Math.min(top, main.scrollHeight);
    if (focusKey) qs(`[data-lb="${focusKey}"]`, el2)?.focus();
  };
  for (const k of LIVE_KEYS) pick(k).onchange = () => {
    const f = Object.fromEntries(LIVE_KEYS.map((x) => [x, pick(x).value]));
    if (k === 'region' && f.country && pick('country').selectedOptions[0]?.dataset.region !== f.region && f.region) f.country = '';
    if (k === 'country' && f.country) f.region = '';
    save(f);
    redraw(k).catch((err) => toast(err.message, true));
  };
  const clear = qs('[data-lb-clear]', bar);
  if (clear) clear.onclick = () => { save({}); redraw().catch((err) => toast(err.message, true)); };
  const btn = qs('[data-lb-check]', bar);
  btn.onclick = () => checkStreams(btn, qs('[data-lb-progress]', bar), () => qsa('[data-guide-box]', main)
    .filter((b) => b.closest('.card').getClientRects().length)
    .map((b) => ({ id: b.dataset.guideBox, tag: qs('.stream-state', b.closest('.card')), done: () => {} })));
}

// A playlist stream's guide box: on puts it on the guide as a channel (after the last number), off takes it away. Space
// or Enter on the box does the same, so a long list can be gone through with the keys.
async function toggleGuide(box) {
  const on = !box.classList.contains('on');
  box.classList.add('busy');
  try {
    const r = await post('/api/tv/live/guide', { item: Number(box.dataset.guideBox), on });
    box.classList.toggle('on', r.on);
    box.setAttribute('aria-checked', String(r.on));
    box.title = r.on ? `On the guide as channel ${r.number}: click to take it off` : 'Put it on the guide as a channel';
    toast(r.on ? `On the guide as channel ${r.number}.` : 'Taken off the guide.');
  } catch (err) { toast(err.message, true); }
  box.classList.remove('busy');
}
main.addEventListener('keydown', (e) => {
  const box = e.target.closest?.('[data-guide-box]');
  if (box && (e.key === ' ' || e.key === 'Enter')) { e.preventDefault(); e.stopPropagation(); toggleGuide(box); }
});

// endregion

// region views

async function homeView() {
  const el = await draw('/view/home');
  if (!el) return;
  if (el.dataset.onboard === 'true') onboarding().catch(() => {});
  const hero = qs('[data-hero]', el);
  if (!hero) return;
  // The picture and words at the top follow the tile you're on (at once with the keys, after a moment with the mouse).
  let timer = 0;
  const show = (card) => {
    const title = qs('.card-title', card)?.textContent ?? '';
    if (qs('[data-hero-title]', hero).textContent === title) return;
    const pic = card.dataset.thumb || '';
    hero.style.backgroundImage = pic ? [pic.replace('hqdefault', 'maxresdefault'), pic].map((u) => `url(${JSON.stringify(u)})`).join(', ') : 'none';
    qs('[data-hero-kicker]', hero).textContent = qs('.row-title', card.closest('.row'))?.textContent.trim() ?? '';
    qs('[data-hero-title]', hero).textContent = title;
    qs('[data-hero-meta]', hero).textContent = qs('.card-meta', card)?.textContent ?? '';
    qs('[data-hero-play]', hero).href = card.getAttribute('href');
    qs('[data-hero-more]', hero).href = '#/s/' + card.dataset.src;
    qs('[data-hero-source]', hero).textContent = 'More from ' + (card.dataset.srcName || '');
  };
  el.addEventListener('focusin', (e) => { const c = e.target.closest('.rows .card:not(.see-all)'); if (c) { clearTimeout(timer); show(c); } });
  el.addEventListener('mouseover', (e) => {
    const c = e.target.closest('.rows .card:not(.see-all)');
    clearTimeout(timer);
    if (c) timer = setTimeout(() => show(c), 450);
  });
}

async function searchView(q) {
  const el = await draw('/view/search?q=' + encodeURIComponent(q));
  qs('[data-search] input').value = q;
  const lib = el && qs('[data-lib-search]', el);
  if (lib) librarySearch(lib, q);
}

/**
 * The search page's video library part (adult on, a key kept): the library's own matches, a page at a time, in the
 * order picked; a tile plays at #/lv/<id> without adding anything. Handlers live on its own elements (kept pages).
 */
function librarySearch(box, q) {
  let sort = 'popular';
  const load = async (page) => {
    const seq = state.seq;
    const html = await view(`/view/library-results?q=${encodeURIComponent(q)}&page=${page}&sort=${sort}`);
    if (seq !== state.seq) return;
    const got = frag(html).firstElementChild;
    if (page === 1) { box.replaceChildren(got); return; }
    const grid = qs('[data-lib-grid]', box);
    const more = qs('[data-lib-grid]', got);
    if (grid && more) grid.append(...more.children);
    qs('[data-lib-next]', box)?.remove();
    const next = qs('[data-lib-next]', got);
    if (next) box.firstElementChild.append(next);
  };
  box.onclick = async (e) => {
    const b = e.target.closest('[data-lib-next]');
    if (b) {
      b.disabled = true;
      try { await load(Number(b.dataset.libNext)); } catch (err) { b.disabled = false; toast(err.message, true); }
      return;
    }
    const src = e.target.closest('[data-lib-query]');
    if (src) state.libQuery = src.dataset.libQuery;
  };
  box.onchange = (e) => {
    if (!e.target.matches('[data-lib-sort]')) return;
    sort = e.target.value;
    load(1).catch((err) => toast(err.message, true));
  };
  load(1).catch((err) => {
    const p = document.createElement('p');
    p.className = 'small bad-text';
    p.textContent = 'The video library: ' + err.message;
    box.replaceChildren(p);
  });
}

/** One library video from the search (#/lv/<id>): played like any, More like this on asking (each ask counts on the plan). */
async function libraryWatchView(id) {
  const el = await draw('/view/library-watch/' + encodeURIComponent(id));
  if (!el) return;
  const it = JSON.parse(el.dataset.playerItem);
  const b = qs('[data-lib-related]', el);
  b.onclick = async () => {
    b.disabled = true;
    try {
      qs('[data-lib-related-box]', el).replaceChildren(frag(await view('/view/library-related/' + encodeURIComponent(id))));
      b.remove();
    } catch (err) { b.disabled = false; toast(err.message, true); }
  };
  play(it, 0);
}

qs('[data-search]').addEventListener('submit', (e) => {
  e.preventDefault();
  const q = e.target.q.value.trim();
  if (q) location.hash = '#/search/' + encodeURIComponent(q);
});

// endregion

// region watching

let stopPlayer = () => {};

async function watchView(id) {
  const el = await draw('/view/watch/' + id);
  if (!el) return;
  const it = JSON.parse(el.dataset.playerItem);
  const desc = qs('[data-desc]');
  if (desc && desc.scrollHeight > desc.clientHeight + 4) {
    const more = qs('[data-desc-more]');
    more.hidden = false;
    more.onclick = () => { desc.classList.toggle('open'); more.textContent = desc.classList.contains('open') ? 'Show less' : 'Show more'; };
  }
  qs('[data-actions]').addEventListener('click', async (e) => {
    const b = e.target.closest('[data-mark]');
    if (!b) return;
    try {
      await post(`/api/marks/${id}`, { action: b.dataset.mark });
      qs('[data-actions]').replaceChildren(frag(await view('/view/actions/' + id)));
      if (b.dataset.mark === 'hide') toast('Hidden. It won\'t show in your rows or searches.');
    } catch (err) { toast(err.message, true); }
  });
  play(it, it.resume);
  post(`/api/marks/${id}`, { action: 'watch' }).catch(() => {});
}

/** A show's page: the season tabs switch which season's episodes show (Enter or a click). */
async function showView(id) {
  const el = await draw('/view/show/' + id);
  if (!el) return;
  el.addEventListener('click', (e) => {
    const b = e.target.closest('[data-season]');
    if (!b) return;
    qsa('[data-season]', el).forEach((x) => { x.classList.toggle('on', x === b); x.setAttribute('aria-selected', String(x === b)); });
    qsa('[data-season-panel]', el).forEach((p) => p.classList.toggle('off', p.dataset.seasonPanel !== b.dataset.season));
    const panel = qs(`[data-season-panel="${b.dataset.season}"]`, el);
    if (panel?.dataset.lazy === 'true') {
      panel.dataset.lazy = 'false';
      view(`/view/show/${id}?season=${encodeURIComponent(b.dataset.season)}`)
        .then((html) => panel.replaceChildren(frag(html)))
        .catch((err) => { panel.dataset.lazy = 'true'; toast(err.message, true); });
    }
  });
}

/** Where it plays on its own site (the server says for the watch page; live channels on the TV work it out here). */
function externalUrl(it) {
  if (it.external !== undefined) return it.external;
  const p = it.play || {};
  if (p.kind === 'youtube') return 'https://www.youtube.com/watch?v=' + p.id;
  if (p.kind === 'iframe') return p.page || p.url.replace('/videos/embed/', '/w/').replace('/embed/', '/details/');
  if (p.kind === 'hls' || p.kind === 'file') return p.url;
  return '';
}

document.addEventListener('click', async (e) => {
  const b = e.target.closest('[data-open]');
  if (!b || !b.dataset.open) return;
  e.preventDefault();
  try {
    const r = await post('/api/open', { url: b.dataset.open });
    if (!r.ok) window.open(b.dataset.open, '_blank', 'noopener');
  } catch (err) { toast(err.message, true); }
});

/** An embedded player (YouTube's, or another site's embed address). */
/** Lets a player frame go at once (the desktop window's WebKit frees a blanked frame's media sooner than a detached one's). */
function unload(f) {
  try { f.src = 'about:blank'; } catch {}
  f.remove();
}

function frame(src, title, youtube = false) {
  const f = document.createElement('iframe');
  f.src = src;
  f.title = title;
  f.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
  f.allowFullscreen = true;
  if (youtube) {
    f.referrerPolicy = 'strict-origin-when-cross-origin';
    // The volume you chose (YouTube takes commands once its player is up).
    f.addEventListener('load', () => { setTimeout(applyVolume, 700); setTimeout(applyVolume, 2500); });
  }
  return f;
}
/** YouTube's embed address. On the TV (`tv`) it has no controls of its own: it plays like a broadcast. */
function youTubeSrc(id, start, tv = false) {
  const params = new URLSearchParams({ autoplay: '1', rel: '0', modestbranding: '1', playsinline: '1', enablejsapi: '1', origin: location.origin });
  if (tv) { params.set('controls', '0'); params.set('disablekb', '1'); params.set('fs', '0'); params.set('iv_load_policy', '3'); }
  if (start) params.set('start', String(start));
  return `https://www.youtube-nocookie.com/embed/${encodeURIComponent(id)}?${params}`;
}
/** A <video>. On the TV (`tv`) it has no controls and can't be paused: anything that pauses it (a media key, the
 *  system's media controls) is undone, so it plays like a broadcast. */
function videoEl(tv = false) {
  const v = document.createElement('video');
  v.controls = !tv;
  if (tv) {
    v.disablePictureInPicture = true;
    v.addEventListener('contextmenu', (e) => e.preventDefault());
    v.addEventListener('pause', () => setTimeout(() => {
      if (v.paused && !v.ended && v.isConnected && v.getAttribute('src')) v.play().catch(() => {});
    }, 0));
  }
  v.autoplay = true;
  v.playsInline = true;
  v.volume = vol.level / 100;
  v.muted = vol.muted;
  return v;
}

function play(it, resume, tvLook = false) {
  stopPlayer();
  stopPlayer = () => {};
  const box = qs('[data-player]');
  const p = it.play || {};
  if (p.kind === 'youtube' && it.embed === 0) {
    playerMessage(box, 'Its owner doesn\'t let it play outside YouTube (or not where you are).', it);
  } else if (p.kind === 'youtube') {
    const f = frame(youTubeSrc(p.id, resume, tvLook), it.title, true);
    box.replaceChildren(f);
    if (it.type !== 'live') youTubeProgress(f, it);
    else {
      const quiet = youTubeTalk(f, tvLook ? keepYouTubePlaying(f) : null, (code) => playerMessage(box, ytBlocked(code), it));
      stopPlayer = () => { quiet(); unload(f); };
    }
  } else if (p.outside) {
    // Its source plays its videos in the web browser (the library builder's "Play its videos in my web browser"): it
    // opens there at once, and this page says so (with Open in browser again).
    const url = externalUrl(it) || p.page || p.url;
    playerMessage(box, 'It\'s playing in your web browser.', it);
    post('/api/open', { url }).then((r) => { if (!r.ok) window.open(url, '_blank', 'noopener'); }).catch((err) => toast(err.message, true));
  } else if (p.kind === 'iframe' && p.browser) {
    // Another site's player that's used by clicking into it (`play.browser`): it fills the window with nothing of ours
    // over it but a small Back / Open in browser corner (keys typed into its frame never reach this page).
    const f = frame(p.url, it.title);
    const bar = tpl('frame-bar');
    qs('[data-open]', bar).dataset.open = externalUrl(it) || p.url;
    box.replaceChildren(f, bar);
    document.documentElement.classList.add('frame-full');
    stopPlayer = () => { document.documentElement.classList.remove('frame-full'); unload(f); };
  } else if (p.kind === 'iframe') {
    const f = frame(p.url, it.title);
    box.replaceChildren(f);
    stopPlayer = () => unload(f);
  } else {
    const v = videoEl(tvLook);
    box.replaceChildren(v);
    const src = p.kind === 'local' ? '/media/' + it.id : p.url;
    const live = it.type === 'live' || p.kind === 'hls';
    stopPlayer = attachStream(v, src, p.kind, (why) => {
      const say = (w) => playerMessage(box, (live ? 'This stream isn\'t playing. ' + (w || 'It may be off the air, or only work in its own region.')
        : 'This video can\'t be played here. ' + w).trim(), it);
      say(why === NO_ANSWER && live ? 'Finding out why…' : why);
      if (why === NO_ANSWER && live) askWhy(it.id).then((w) => { if (box.isConnected && box.contains(qs('.ph-msg', box))) say(w); });
    }, live ? STREAM_WAIT : 0, tvLook ? qualityChoice : null);
    if (resume) v.addEventListener('loadedmetadata', () => { v.currentTime = resume; }, { once: true });
    if (it.type !== 'live') {
      let last = 0;
      const save = () => {
        if (v.duration && isFinite(v.duration)) post(`/api/progress/${it.id}`, { position: v.currentTime, length: v.duration }).catch(() => {});
      };
      v.addEventListener('timeupdate', () => { if (Date.now() - last > 15000) { last = Date.now(); save(); } });
      v.addEventListener('pause', save);
      v.addEventListener('ended', save);
      const prev = stopPlayer;
      stopPlayer = () => { save(); prev(); };
    }
  }
}

/** A message in place of the player (with Open in browser when it plays somewhere else). */
function playerMessage(box, text, it = null) {
  // On the TV, a channel that can't be played gets a moment of static, like a set with no signal.
  if (box.closest('[data-screen]')) noSignal();
  const m = tpl('player-msg', { text });
  const ext = it ? externalUrl(it) : '';
  const b = qs('[data-open]', m);
  if (ext) b.dataset.open = ext;
  else b.remove();
  box.replaceChildren(m);
}

/**
 * Plays an address in a <video>. HLS goes through hls.js whenever the page can (Media Source), the browser's own player
 * only when it can't: the desktop window's own HLS (WebKitGTK's GStreamer) can hang the whole page on a dead or odd
 * stream, so nothing on the page could be clicked. $wait (ms, 0 = none): no picture by then = give up. Returns stop(),
 * which also cuts the connection.
 */
const STREAM_WAIT = 25000;
const NO_ANSWER = 'Its server didn\'t answer, or doesn\'t let other apps play it.';
/**
 * The page can't see why a stream failed when its server sends no cross-origin headers (a refusal looks like silence),
 * so xe-tube's server asks too (`Tv::CheckStreams`, which sees real answers) and says what it found.
 */
async function askWhy(itemId) {
  try {
    const st = (await post('/api/tv/live/check', { items: [itemId] })).status?.[itemId];
    return {
      online: 'Its server answers this computer, but only lets its own website or app play it (no cross-origin access).',
      blocked: 'Its server refused it here: it may only play in its own country, or for its own app.',
      offline: 'It\'s off the air, or its address no longer works.',
    }[st] || NO_ANSWER;
  } catch { return NO_ANSWER; }
}
/** Why hls.js gave up, in words (fail() gets it): refused (often a region lock), gone, or no answer / no cross-origin access. */
function streamWhy(x) {
  const code = x?.response?.code ?? x?.networkDetails?.status;
  if ([401, 403, 451].includes(code)) return `Its server refused it here (${code}): many streams only play in their own country.`;
  if ([404, 410].includes(code)) return `Its server says it isn't there any more (${code}).`;
  if (code === 0 || code === undefined && /LoadError|LoadTimeOut/.test(x?.details || '')) return NO_ANSWER;
  if (code >= 500) return `Its server had a problem (${code}).`;
  return /media|buffer|codec/i.test(x?.details || '') ? 'Its picture couldn\'t be played here.' : '';
}
function attachStream(v, src, kind, fail, wait = 0, onHls = null) {
  let hls = null;
  let over = false;
  let timer = 0;
  const stop = () => {
    over = true;
    clearTimeout(timer);
    try { hls?.destroy(); } catch {}
    hls = null;
    v.removeAttribute('src');
    try { v.load(); } catch {}
  };
  const giveUp = (why = '') => { if (over) return; stop(); fail(typeof why === 'string' ? why : ''); };
  if (wait) {
    timer = setTimeout(() => giveUp(`No picture came within ${wait / 1000} seconds.`), wait);
    v.addEventListener('loadeddata', () => clearTimeout(timer), { once: true });
  }
  const native = () => {
    if (over) return;
    v.addEventListener('error', giveUp, { once: true });
    v.src = src;
  };
  if (kind !== 'hls') native();
  else loadHls().then((Hls) => {
    if (over) return;
    if (!Hls.isSupported()) return v.canPlayType('application/vnd.apple.mpegurl') ? native() : giveUp();
    hls = new Hls({ maxBufferLength: 30, manifestLoadingTimeOut: 15000, manifestLoadingMaxRetry: 1, levelLoadingMaxRetry: 2, fragLoadingMaxRetry: 2 });
    hls.on(Hls.Events.ERROR, (_, x) => { if (x.fatal) giveUp(streamWhy(x)); });
    onHls?.(hls, Hls);
    hls.loadSource(src);
    hls.attachMedia(v);
  }).catch(() => (v.canPlayType('application/vnd.apple.mpegurl') ? native() : giveUp()));
  return stop;
}

/** YouTube on the TV: a pause (state 2) that didn't come from xe-tube is undone. Returns the info handler to call. */
function keepYouTubePlaying(f) {
  return (info) => {
    if (info?.playerState === 2) f.contentWindow?.postMessage(JSON.stringify({ event: 'command', func: 'playVideo', args: [], id: 'xt', channel: 'widget' }), '*');
  };
}

/** The TV bar's Quality choice for a stream that offers more than one (hls.js levels): Auto or a height. */
function qualityChoice(hls, Hls) {
  const sel = qs('[data-quality]');
  if (!sel) return;
  sel.hidden = true;
  sel.onchange = null;
  hls.on(Hls.Events.MANIFEST_PARSED, () => {
    if (!sel.isConnected) return;
    const seen = new Set();
    const opts = [['-1', 'Auto']];
    hls.levels.map((l, i) => [i, l.height]).filter(([, h]) => h).sort((a, b) => b[1] - a[1])
      .forEach(([i, h]) => { if (!seen.has(h)) { seen.add(h); opts.push([String(i), h + 'p']); } });
    if (opts.length < 3) return;
    sel.replaceChildren(...opts.map(([v, t]) => new Option(t, v)));
    sel.value = '-1';
    sel.hidden = false;
    sel.onchange = () => { hls.currentLevel = Number(sel.value); sel.blur(); };
  });
}

let hlsPromise = null;
function loadHls() {
  if (window.Hls) return Promise.resolve(window.Hls);
  hlsPromise ??= new Promise((resolve, reject) => {
    const s = document.createElement('script');
    s.src = '/vendor/hls.min.js';
    s.onload = () => resolve(window.Hls);
    s.onerror = reject;
    document.head.append(s);
  });
  return hlsPromise;
}

// YouTube's embedded player talks by postMessage once asked to ("listening"): infoDelivery (where it is, its state) and,
// once registered, onError (100 = gone, 101/150 = its owner doesn't allow other sites, 2/5 = can't play). Returns a stop.
function youTubeTalk(f, onInfo, onError) {
  const onMessage = (e) => {
    if (e.source !== f.contentWindow || typeof e.data !== 'string') return;
    let m;
    try { m = JSON.parse(e.data); } catch { return; }
    if (m?.event === 'onError') onError?.(Number(m.info));
    else if (m?.info && typeof m.info === 'object') onInfo?.(m.info);
  };
  window.addEventListener('message', onMessage);
  const say = (o) => f.contentWindow?.postMessage(JSON.stringify({ ...o, id: 'xt', channel: 'widget' }), '*');
  const listen = () => { say({ event: 'listening' }); say({ event: 'command', func: 'addEventListener', args: ['onError'] }); };
  f.addEventListener('load', () => { listen(); setTimeout(listen, 1500); });
  return () => window.removeEventListener('message', onMessage);
}

const ytBlocked = (code) => code === 101 || code === 150 || code === 100
  ? 'Its owner doesn\'t let it play outside YouTube (or not where you are).' : 'YouTube can\'t play it here.';

// Where the watch page's YouTube player got to, saved every 15 s; an error takes it off the TV and offers YouTube.
function youTubeProgress(f, it) {
  let pos = 0, len = 0, saved = 0;
  const stop = youTubeTalk(f, (info) => {
    if (typeof info.currentTime === 'number') pos = info.currentTime;
    if (typeof info.duration === 'number' && info.duration > 0) len = info.duration;
    if (len && Date.now() - saved > 15000) { saved = Date.now(); post(`/api/progress/${it.id}`, { position: pos, length: len }).catch(() => {}); }
  }, (code) => {
    post(`/api/items/${it.id}/unplayable`).catch(() => {});
    playerMessage(f.parentElement, ytBlocked(code), it);
  });
  stopPlayer = () => {
    stop();
    if (len) post(`/api/progress/${it.id}`, { position: pos, length: len }).catch(() => {});
  };
}

// endregion

// region TV

// Classic TV: #/tv = the guide (channels × time, a "now" line), #/tv/<number> = a channel, started where its schedule
// is now. The clock is the server's (`skew`). A programme that runs behind (YouTube's ads stop its clock) either uses its
// break (absorb: it finishes, running over if it must) or skips ahead to where it should be (strict).

const tv = { skew: 0, last: null, number: null, digits: '', digitTimer: 0, osdTimer: 0, data: null, target: null, tuneSeq: 0, flipTimer: 0, abort: null, openGuide: false };
const LAST_CHANNEL = 'xe-tube-channel';
/** The channel watched last (this visit, else the last one), or null. */
function lastChannel() {
  if (tv.number) return tv.number;
  try { return Number(localStorage.getItem(LAST_CHANNEL)) || null; } catch { return null; }
}
const serverNow = () => Date.now() / 1000 + tv.skew;
const hm = (ts) => new Date(ts * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

const guideUrl = (from) => '/view/guide?' + new URLSearchParams({ ...(from ? { from } : {}), ...(tv.number ? { watching: tv.number } : {}) });

async function guideView(from = null) {
  const el = await draw(guideUrl(from));
  if (!el) return;
  stopPlayer = wireGuide(el, { shift: (f) => guideView(f).catch(failed) });
}

// A network's channels folded under one row: which ones are open (by the lead's group id), and whether they're folded at all.
const GUIDE_OPEN = 'xe-tube-guide-open', NETWORKS = 'xe-tube-networks';
const guideOpen = new Set((() => { try { return JSON.parse(localStorage.getItem(GUIDE_OPEN) || '[]'); } catch { return []; } })());

/**
 * Wires a drawn guide (the page, or the one over the picture in TV mode): the now line and clock, paging, the info
 * panel that follows the lit cell, a network's folded channels, and where it starts (the channel being watched).
 * opts.shift(from) draws another three hours; opts.tune(number), when given, is used instead of following links.
 * Returns what stops it.
 */
function wireGuide(el, opts) {
  const start = Number(el.dataset.guideFrom), end = Number(el.dataset.guideTo);
  tv.skew = Number(el.dataset.guideNow) - Date.now() / 1000;
  const line = qs('[data-now]', el), clockEl = qs('[data-gi-clock]', el);
  const place = () => {
    if (!el.isConnected) return clearInterval(timer);
    const t = serverNow();
    if (clockEl) clockEl.textContent = hm(t);
    if (!line) return;
    line.hidden = t < start || t >= end;
    line.style.setProperty('--at', ((t - start) / (end - start)).toFixed(4));
  };
  place();
  const timer = setInterval(place, 15000);
  qsa('[data-shift]', el).forEach((b) => b.onclick = () => opts.shift(b.dataset.shift ? Number(b.dataset.shift) : null));

  // The panel at the top describes the lit cell; the mouse and the arrow keys both light one.
  const info = qs('[data-guide-info]', el);
  const pick = (slot) => {
    if (!slot?.dataset.what) return;
    qsa('.slot.sel', el).forEach((x) => x !== slot && x.classList.remove('sel'));
    slot.classList.add('sel');
    qs('[data-gi-ch]', info).textContent = slot.closest('.guide-row')?.dataset.chan ?? '';
    qs('[data-gi-what]', info).textContent = slot.dataset.what;
    qs('[data-gi-when]', info).textContent = slot.dataset.range;
    qs('[data-gi-info]', info).textContent = slot.dataset.info;
    // A programme from the library can be watched on demand, from its start, whatever the channel is at.
    const watch = qs('[data-gi-watch]', info);
    if (watch) { watch.hidden = !slot.dataset.watch; if (slot.dataset.watch) watch.href = slot.dataset.watch; }
    const pic = qs('[data-gi-pic]', info);
    if (slot.dataset.thumb) pic.style.backgroundImage = `url(${JSON.stringify(slot.dataset.thumb)})`;
    else pic.removeAttribute('style');
  };
  el.addEventListener('focusin', (e) => pick(e.target.closest('.slot')));
  el.addEventListener('mouseover', (e) => pick(e.target.closest('.slot')));
  el.addEventListener('keydown', (e) => {
    if (e.key !== 'w' && e.key !== 'W') return;
    const watch = e.target.closest?.('.slot')?.dataset.watch;
    if (watch) { e.preventDefault(); e.stopPropagation(); location.hash = watch; }
  });

  // A network's other channels open under its row (+N); "Networks: each" shows every channel on its own.
  const grid = qs('[data-guide]', el);
  const drawFolds = () => {
    qsa('.fold', el).forEach((b) => {
      const open = guideOpen.has(b.dataset.fold);
      b.setAttribute('aria-expanded', String(open));
      b.textContent = open ? '−' : '+' + b.title.match(/(\d+) more/)?.[1];
      qsa(`.guide-row.member[data-group="${b.dataset.fold}"]`, el).forEach((r) => r.classList.toggle('open', open));
    });
  };
  const flat = () => { try { return localStorage.getItem(NETWORKS) === 'each'; } catch { return false; } };
  const drawFlat = () => {
    grid?.classList.toggle('flat', flat());
    const b = qs('[data-networks]', el);
    if (b) b.textContent = flat() ? 'Networks: each on its own' : 'Networks: together';
  };
  drawFolds();
  drawFlat();
  el.addEventListener('click', (e) => {
    const f = e.target.closest('.fold');
    if (f) {
      guideOpen.has(f.dataset.fold) ? guideOpen.delete(f.dataset.fold) : guideOpen.add(f.dataset.fold);
      try { localStorage.setItem(GUIDE_OPEN, JSON.stringify([...guideOpen].slice(-50))); } catch {}
      drawFolds();
      return;
    }
    if (e.target.closest('[data-networks]')) {
      try { localStorage.setItem(NETWORKS, flat() ? 'together' : 'each'); } catch {}
      drawFlat();
      return;
    }
    const a = opts.tune && e.target.closest('a[href^="#/tv/"]');
    if (a) { e.preventDefault(); opts.tune(Number(a.getAttribute('href').slice(5))); }
  });

  // Start on what's on now on the channel being watched (else the first; the row asked for when the keys paged the grid).
  const rows = qsa('.guide-row:not(.guide-times)', el).filter((r) => r.getClientRects().length);
  const row = tv.guideRow !== undefined ? rows[Math.min(tv.guideRow, rows.length - 1)] : (qs('.guide-row.watching', el) || rows[0]);
  const first = row && (qs('.slot.on, .slot.live', row) || qs(tv.guideEdge === 'end' ? '.slot:last-child' : '.slot', row) || qs('.ch-link', row));
  if (first) {
    pick(first);
    if (tv.guideRow !== undefined || opts.tune || row.classList.contains('watching')) first.focus({ preventScroll: true });
    row.scrollIntoView({ block: 'center' });
  }
  tv.guideRow = undefined;
  tv.guideEdge = undefined;
  return () => clearInterval(timer);
}

/** At the edge of the guide the arrow keys page it by three hours, staying on the same channel. */
function guidePage(dir) {
  const slot = document.activeElement?.closest?.('.slot');
  const b = qs(dir > 0 ? '[data-shift]:last-of-type' : '[data-shift]:first-of-type');
  if (!slot || !b || !b.dataset.shift) return false;
  tv.guideRow = qsa('.guide-row:not(.guide-times)').filter((r) => r.getClientRects().length).indexOf(slot.closest('.guide-row'));
  tv.guideEdge = dir > 0 ? 'start' : 'end';
  b.click();
  return true;
}

// The guide in TV mode: over the channel, which keeps playing in the corner, like a cable box's. Enter on a programme
// tunes to its channel; G, Guide, Esc, Exit or Back close it.
const tvGuideOpen = () => !!qs('.tv.guiding');
async function openTvGuide(from = null) {
  const box = qs('[data-tv-guide]'), host = qs('.tv');
  if (!box || !host) return;
  const html = await view(guideUrl(from));
  if (!qs('[data-tv-guide]')) return;
  tv.guideStop?.();
  box.replaceChildren(frag(html));
  box.hidden = false;
  host.classList.add('guiding');
  const el = box.firstElementChild;
  qs('[data-guide-channels]', el)?.remove();
  tv.guideStop = wireGuide(el, {
    shift: (f) => openTvGuide(f).catch(failed),
    tune: (n) => { closeTvGuide(); if (n !== tv.number) tune(n); },
  });
}
function closeTvGuide() {
  tv.guideStop?.();
  tv.guideStop = null;
  const box = qs('[data-tv-guide]');
  if (box) { box.hidden = true; box.replaceChildren(); }
  qs('.tv')?.classList.remove('guiding');
  document.activeElement?.blur?.();
}
function guideKeys(e) {
  const k = e.key;
  const dir = { ArrowLeft: 'left', ArrowRight: 'right', ArrowUp: 'up', ArrowDown: 'down' }[k];
  if (dir) {
    e.preventDefault();
    if (!spatial(dir, qs('[data-tv-guide]')) && (dir === 'left' || dir === 'right')) guidePage(dir === 'right' ? 1 : -1);
  } else if (['g', 'G', 'Guide', 'Escape', 'Exit', 'Backspace', 'BrowserBack'].includes(k)) { e.preventDefault(); closeTvGuide(); }
  else if (k === 'PageUp' || k === 'PageDown' || REMOTE_UP.has(k) || REMOTE_DOWN.has(k)) {
    e.preventDefault();
    qs('[data-guide]', qs('[data-tv-guide]'))?.scrollBy({ top: (k === 'PageUp' || REMOTE_UP.has(k) ? -1 : 1) * 400 });
  } else if (k === '+' || k === '-') {
    e.preventDefault();
    qs('.fold', document.activeElement?.closest('.guide-row') ?? document)?.click();
  } else if (k === 'm' || k === 'M') toggleMute();
}

async function tvView(number) {
  tv.number = null;
  await tune(number);
}

// Flipping like a real set: every press moves the number at once (the channel's number and name on screen, the
// picture switched off), and the channel loads only once the presses stop (`FLIP_MS`). Only the last one is asked for;
// one still loading when another starts is called off (`tv.abort`), so presses never pile up on the server.
const FLIP_MS = 450;
function flip(dir) {
  const d = tv.data;
  const nums = d?.numbers;
  if (!nums?.length) return;
  let i = nums.indexOf(tv.target ?? tv.number);
  if (i < 0) i = dir > 0 ? -1 : 0;
  goTo(nums[(i + dir + nums.length) % nums.length]);
}
/** Heads for a channel: shown at once, loaded after a pause (digits, Last, the guide and the bar's buttons too). */
function goTo(number, wait = FLIP_MS) {
  if (!number) return;
  tv.target = number;
  switching(number);
  clearTimeout(tv.flipTimer);
  tv.flipTimer = setTimeout(() => tune(number), wait);
}
/** The picture goes while it changes: the player stops (no stream left running), a clean fade with the number. */
function switching(number) {
  stopPlayer();
  stopPlayer = () => {};
  tv.abort?.abort();
  const name = tv.data?.names?.[number] ?? '';
  const screen = qs('[data-screen]');
  if (screen) {
    if (retro()) tvStatic(900, true);
    else {
      screen.classList.remove('tuned');
      screen.classList.add('switching');
      qs('[data-tune-card]', screen)?.remove();
      screen.append(tpl('tune-card', { number: String(number) }));
    }
  }
  osd(tpl('osd-going', { number: String(number), name }), 2500);
}

// Tunes to a channel (the hash follows without a new page) and starts what's on.
async function tune(number) {
  const seq = state.seq;
  const mine = ++tv.tuneSeq;
  clearTimeout(tv.flipTimer);
  if (!qs('[data-screen]')?.classList.contains('switching')) switching(number);
  tv.abort?.abort();
  const ac = new AbortController();
  tv.abort = ac;
  let html;
  try {
    html = await view('/view/tv/' + number, ac.signal);
  } catch (err) {
    if (mine !== tv.tuneSeq) return; // a newer press took over
    tv.digits = '';
    tv.target = null;
    const screen = qs('[data-screen]');
    if (screen?.isConnected) { screen.classList.remove('switching'); qs('[data-tune-card]', screen)?.remove(); }
    if (qs('[data-osd]')) { noSignal(); osd(tpl('osd-error', { number: String(number), text: err.message })); }
    else failed(err);
    return;
  }
  if (mine !== tv.tuneSeq) return;
  tv.target = null;
  if (seq !== state.seq) return;
  stopPlayer();
  stopPlayer = () => {};
  main.replaceChildren(frag(html));
  const el = main.firstElementChild;
  const d = JSON.parse(el.dataset.tune);
  tv.skew = d.serverTime - Date.now() / 1000;
  if (tv.number !== null && tv.number !== d.channel.number) tv.last = tv.number;
  tv.number = d.channel.number;
  tv.data = d;
  try { localStorage.setItem(LAST_CHANNEL, String(tv.number)); } catch {}
  if (location.hash !== '#/tv/' + tv.number) {
    history.replaceState(null, '', '#/tv/' + tv.number);
    state.lastHash = location.hash;
  }
  qsa('[data-ch]', el).forEach((b) => b.onclick = () => flip(Number(b.dataset.ch) === d.nextChannel ? 1 : -1));
  qs('[data-tvmode]', el).onclick = () => tvMode(!document.documentElement.classList.contains('tv-mode'));
  qs('[data-retro]', el).onclick = () => setRetro(!retro());
  qs('[data-retro]', el).classList.toggle('on', retro());
  qs('[data-open-guide]', el).onclick = () => openTvGuide().catch(failed);
  if (tv.openGuide) { tv.openGuide = false; openTvGuide().catch(failed); }
  const glass = qs('[data-glass]', el);
  glass.onclick = () => { if (tvGuideOpen()) return closeTvGuide(); osdInfo(); wake(); };
  glass.ondblclick = () => tvMode(!document.documentElement.classList.contains('tv-mode'));
  qs('[data-mute]', el).onclick = toggleMute;
  const range = qs('[data-vol-range]', el);
  range.oninput = () => { vol.level = Number(range.value); vol.muted = false; keepVolume(); applyVolume(); showVolume(); };
  // Let go of the slider once it's set, so ↑/↓ change channel again (the TV's keys skip inputs).
  range.onchange = () => range.blur();
  range.onpointerup = () => range.blur();
  drawVolumeControl();
  tick();
  if (retro()) tvStatic(550);
  else qs('[data-screen]', el)?.classList.add('tuned');
  runChannel(d);
  osdInfo();
}

function osd(node, ms = 4000) {
  const el = qs('[data-osd]');
  if (!el) return;
  el.replaceChildren(...(node instanceof DocumentFragment ? node.childNodes : [node]));
  el.hidden = false;
  clearTimeout(tv.osdTimer);
  tv.osdTimer = setTimeout(() => { el.hidden = true; }, ms);
}

/** The channel's on-screen info (drawn with the channel by the server). */
function osdInfo() {
  const t = qs('template[data-osd-info]');
  if (t) osd(t.content.cloneNode(true));
}

// Plays what the channel has on now, keeps it to the clock, and moves on when its slot is over.
function runChannel(d) {
  stopPlayer();
  stopPlayer = () => {};
  const box = qs('[data-player]');
  if (!box) return;
  if (d.live) {
    play({ ...d.live, type: 'live' }, 0, true);
    if (d.programme?.now) liveProgramme(d);
    return;
  }
  const slot = d.now;
  const upcoming = d.next[0];
  let ctl = null;
  let breakShown = false;
  let stopBreak = () => {};
  const showBreak = () => {
    if (breakShown) return;
    breakShown = true;
    ctl?.stop();
    ctl = null;
    stopBreak = bumper(box, d.channel, d.next);
  };
  if (!slot) {
    if (!upcoming) { playerMessage(box, 'Nothing is planned on this channel. Its source may have nothing that can be played here.'); return; }
    showBreak();
  } else {
    const offset = serverNow() - slot.startsAt;
    if (offset >= slot.length - 3) showBreak();
    else ctl = playAt(box, slot, offset, d);
  }
  let ticks = 0;
  const timer = setInterval(() => {
    const t = serverNow();
    ticks++;
    const end = slot ? slot.endsAt : upcoming?.startsAt ?? t + 60;
    if (t >= end) {
      // Absorb: a programme that ads made late may finish (up to 10 minutes over); the next one then joins in progress.
      if (ctl && d.mode === 'absorb' && ctl.playing() && !ctl.ended() && t < end + 600) { drawTvProgress(d, ctl); return; }
      clearInterval(timer);
      ctl?.stop();
      ctl = null;
      stopBreak();
      tune(d.channel.number);
      return;
    }
    if (ctl && ctl.ended() && slot) showBreak();
    if (ctl && slot && d.mode === 'strict' && ticks % 5 === 0 && ctl.playing()) {
      const want = t - slot.startsAt;
      const pos = ctl.pos();
      if (pos !== null && want < slot.length - 5 && Math.abs(want - pos) > 8) ctl.seek(want);
    }
    if (breakShown) drawCountdown(box, end);
    drawTvProgress(d, ctl);
  }, 1000);
  stopPlayer = () => { clearInterval(timer); ctl?.stop(); stopBreak(); };
}

/**
 * The break before the next programme: a slowly moving screen that takes turns showing what's up next and what's on
 * later (its picture behind, its line lit in the list), with a soft tune (`breakMusic`). Returns stop().
 */
const SPOT_MS = 5000;
function bumper(box, channel, next) {
  const b = tpl('bumper', { channel: channel.name, number: String(channel.number).padStart(2, '0') });
  const items = (next || []).slice(0, 5);
  const list = qs('[data-later]', b);
  const rows = items.map((x) => {
    const li = tpl('bumper-row', { at: hm(x.startsAt), title: x.title });
    list.append(li);
    return li;
  });
  if (items.length < 2) list.remove();
  const bgs = qsa('[data-bg]', b);
  const spot = qs('[data-spot]', b);
  const kicker = qs('[data-kicker]', b);
  const title = qs('[data-spot-title]', b);
  const count = qs('[data-count]', b);
  let i = -1;
  let front = 0;
  const show = () => {
    i = items.length ? (i + 1) % items.length : 0;
    const x = items[i];
    spot.classList.remove('in');
    void spot.offsetWidth;
    spot.classList.add('in');
    kicker.textContent = i === 0 ? 'up next' : `later · ${hm(x.startsAt)}`;
    title.textContent = x?.title ?? 'More soon';
    count.hidden = i !== 0;
    rows.forEach((r, n) => r.classList.toggle('on', n === i));
    // Two pictures take turns, so one fades in over the other.
    // Each is drawn into a canvas at the picture's own size (up to 16:9 of 640 wide), never through a blur filter (which
    // the desktop window redraws on the CPU every frame while the picture drifts).
    const cv = bgs[front ^= 1];
    if (x?.thumb) {
      const pic = new Image();
      pic.onload = () => {
        cv.width = Math.min(640, pic.width);
        cv.height = Math.round(cv.width * 9 / 16);
        const g = cv.getContext('2d'), k = Math.max(cv.width / pic.width, cv.height / pic.height);
        g.drawImage(pic, (cv.width - pic.width * k) / 2, (cv.height - pic.height * k) / 2, pic.width * k, pic.height * k);
        cv.classList.add('on');
        bgs[front ^ 1].classList.remove('on');
      };
      pic.src = x.thumb;
    } else bgs.forEach((g) => g.classList.remove('on'));
  };
  show();
  box.replaceChildren(b);
  const timer = items.length > 1 ? setInterval(show, SPOT_MS) : 0;
  const stopMusic = breakMusic(qs('[data-note]', b));
  return () => { clearInterval(timer); stopMusic(); };
}

/**
 * A soft tune for breaks, made here (no recording): warm chords that change every bar and a few bell notes from the
 * same scale over them, through a gentle echo. It's the channel's sound for the break: the same volume and mute as
 * everything else (`applyVolume` calls `musicVolume`). Returns stop(), which fades it out.
 */
let musicStop = null;
let musicVolume = () => {};
function breakMusic(note) {
  musicStop?.();
  const ctx = sound();
  if (!ctx) return () => {};
  const master = ctx.createGain();
  master.gain.value = 0;
  const level = () => (vol.muted ? 0 : 0.11 * vol.level / 100);
  master.gain.linearRampToValueAtTime(level(), ctx.currentTime + 2.5);
  const tone = ctx.createBiquadFilter();
  tone.type = 'lowpass';
  tone.frequency.value = 1800;
  const echo = ctx.createDelay(1);
  echo.delayTime.value = 0.42;
  const back = ctx.createGain();
  back.gain.value = 0.32;
  echo.connect(back).connect(echo);
  tone.connect(master);
  echo.connect(master);
  master.connect(ctx.destination);
  const hz = (m) => 440 * 2 ** ((m - 69) / 12);
  // Cmaj7, Am7, Fmaj7, G6 (MIDI notes); the bells pick from C major's pentatonic notes above them.
  const chords = [[48, 55, 64, 71], [45, 52, 60, 67], [41, 53, 57, 64], [43, 50, 59, 64]];
  const bells = [72, 74, 76, 79, 81, 84, 86, 88];
  const beat = 60 / 66;
  let bar = 0;
  let at = ctx.currentTime + 0.2;
  let step = 3;
  const voice = (type, f, start, len, peak, out) => {
    const o = ctx.createOscillator();
    const g = ctx.createGain();
    o.type = type;
    o.frequency.value = f;
    g.gain.setValueAtTime(0, start);
    g.gain.linearRampToValueAtTime(peak, start + Math.min(len / 3, 1.2));
    g.gain.exponentialRampToValueAtTime(0.0001, start + len);
    o.connect(g).connect(out);
    o.start(start);
    o.stop(start + len + 0.05);
  };
  const playBar = () => {
    const chord = chords[bar % chords.length];
    chord.forEach((m, n) => voice('sine', hz(m), at, beat * 4.6, n === 0 ? 0.18 : 0.1, tone));
    for (let k = 0; k < 4; k++) {
      if (Math.random() < 0.3) continue;
      step = Math.max(0, Math.min(bells.length - 1, step + [-2, -1, 1, 2][Math.floor(Math.random() * 4)]));
      const t = at + k * beat + (Math.random() < 0.3 ? beat / 2 : 0);
      voice('triangle', hz(bells[step]), t, beat * 2.2, 0.07, tone);
      voice('sine', hz(bells[step]), t, beat * 1.6, 0.05, echo);
    }
    bar++;
    at += beat * 4;
  };
  // Bars are planned a little ahead; the volume is read again each time.
  musicVolume = () => master.gain.setTargetAtTime(level(), ctx.currentTime, 0.08);
  const timer = setInterval(() => {
    while (at < ctx.currentTime + beat * 6) playBar();
  }, 500);
  while (at < ctx.currentTime + beat * 6) playBar();
  note?.classList.add('playing');
  const stop = () => {
    if (musicStop !== stop) return;
    musicStop = null;
    musicVolume = () => {};
    clearInterval(timer);
    note?.classList.remove('playing');
    master.gain.cancelScheduledValues(ctx.currentTime);
    master.gain.setTargetAtTime(0, ctx.currentTime, 0.25);
    // Every node goes: the echo is a loop (echo → back → echo) that would otherwise keep running on the audio thread
    // for good, one more each break, until the window can't keep up.
    setTimeout(() => {
      for (const n of [master, tone, echo, back]) { try { n.disconnect(); } catch {} }
      rest();
    }, 1500);
  };
  musicStop = stop;
  return stop;
}

function drawCountdown(box, at) {
  const el = box.querySelector('[data-count]');
  if (el) el.textContent = `At ${hm(at)} · in ${clock(Math.max(1, at - serverNow())) || '0:01'}`;
}

/**
 * Starts a programme $offset seconds in. Returns {pos, playing, ended, seek, stop}: pos = where it is (null when the
 * player doesn't say), so the clock can be kept.
 */
function playAt(box, slot, offset, d) {
  const p = slot.play || {};
  const s = { pos: null, playing: false, ended: false, len: 0, saved: 0 };
  const save = () => { if (s.len && s.pos !== null) post(`/api/progress/${slot.id}`, { position: s.pos, length: s.len }).catch(() => {}); };
  const start = Math.max(0, Math.floor(offset));
  if (p.kind === 'youtube') {
    const f = frame(youTubeSrc(p.id, start, true), slot.title, true);
    box.replaceChildren(f);
    const keep = keepYouTubePlaying(f);
    const send = (func, args = []) => f.contentWindow?.postMessage(JSON.stringify({ event: 'command', func, args, id: 'xt', channel: 'widget' }), '*');
    const stop = youTubeTalk(f, (info) => {
      keep(info);
      if (typeof info.currentTime === 'number') s.pos = info.currentTime;
      if (typeof info.duration === 'number' && info.duration > 0) s.len = info.duration;
      if (typeof info.playerState === 'number') { s.playing = info.playerState === 1 || info.playerState === 3; s.ended = info.playerState === 0; }
      if (s.len && Date.now() - s.saved > 30000) { s.saved = Date.now(); save(); }
    }, (code) => {
      // It won't play here: xe-tube takes it off the schedule, and the channel carries on with what replaced it.
      stop();
      playerMessage(box, ytBlocked(code) + ' Finding what\'s on instead…');
      post(`/api/items/${slot.id}/unplayable`).catch(() => {}).finally(() => setTimeout(() => { if (tv.number === d.channel.number && qs('[data-player]') === box) tune(d.channel.number); }, 1500));
    });
    return { pos: () => s.pos, playing: () => s.playing, ended: () => s.ended, seek: (t) => send('seekTo', [t, true]),
      stop: () => { stop(); save(); unload(f); } };
  }
  if (p.outside) {
    // Played in the web browser (its source says so): a card with the programme and Watch in browser, never opened by
    // itself (flipping past it mustn't open tabs).
    const m = tpl('player-msg', { text: `${slot.title}: this channel's videos play in your web browser.` });
    const b = qs('[data-open]', m);
    b.dataset.open = externalUrl({ play: p }) || p.url;
    b.textContent = 'Watch in browser ↗';
    box.replaceChildren(m);
    return { pos: () => null, playing: () => false, ended: () => false, seek: () => {}, stop: () => {} };
  }
  if (p.kind === 'iframe' && p.browser) {
    // The exception to the TV's glass: a player that starts with a click into its own frame gets the clicks.
    const screen = box.closest('.tv-screen');
    const f = frame(p.url, slot.title);
    box.replaceChildren(f);
    screen?.classList.add('touch');
    tvNote('Click the picture to start it. Click outside it (or the bar) for the channel keys again.');
    return { pos: () => null, playing: () => false, ended: () => false, seek: () => {},
      stop: () => { screen?.classList.remove('touch'); unload(f); } };
  }
  if (p.kind === 'iframe') {
    // PeerTube's embed takes a start; the Archive's doesn't (those play from their MP4 when they have one).
    const peertube = /\/videos\/embed\//.test(p.url);
    const f = frame(peertube ? p.url + (p.url.includes('?') ? '&' : '?') + 'start=' + start + '&autoplay=1' : p.url, slot.title);
    box.replaceChildren(f);
    if (!peertube) tvNote('This one plays from its beginning: its player can\'t start part-way through.');
    return { pos: () => null, playing: () => false, ended: () => false, seek: () => {}, stop: () => unload(f) };
  }
  const v = videoEl(true);
  box.replaceChildren(v);
  const src = p.kind === 'local' ? '/media/' + slot.id : p.url;
  const fail = () => {
    if (p.fallback) {
      tvNote('Its file didn\'t play, so this is the Archive\'s own player, from the beginning.');
      box.replaceChildren(frame(p.fallback.url, slot.title));
    } else playerMessage(box, 'This programme can\'t be played here. The next one starts on time.');
  };
  const stopStream = attachStream(v, src, p.kind, fail, p.kind === 'hls' ? STREAM_WAIT : 0, qualityChoice);
  v.addEventListener('loadedmetadata', () => {
    // Where it should be by now (loading took a moment).
    const at = Math.max(0, serverNow() - slot.startsAt);
    if (isFinite(v.duration)) s.len = v.duration;
    if (at < (s.len || Infinity) - 2) v.currentTime = at;
  }, { once: true });
  v.addEventListener('timeupdate', () => { s.pos = v.currentTime; if (Date.now() - s.saved > 30000) { s.saved = Date.now(); save(); } });
  v.addEventListener('playing', () => { s.playing = true; });
  v.addEventListener('pause', () => { s.playing = false; });
  v.addEventListener('ended', () => { s.ended = true; s.playing = false; save(); });
  return { pos: () => s.pos, playing: () => s.playing, ended: () => s.ended, seek: (t) => { v.currentTime = t; },
    stop: () => { save(); stopStream(); } };
}

function tvNote(text) {
  const el = qs('[data-tv-note]');
  if (el) { el.textContent = text; el.hidden = false; }
}

/** A live stream with a programme guide: the bar's progress follows the programme, and moves on to the next one. */
function liveProgramme(d) {
  let p = d.programme.now;
  let next = d.programme.next;
  const draw = () => {
    const t = serverNow();
    if (t >= p.endsAt && next) {
      p = next;
      next = null;
      const title = qs('[data-prog-title]');
      if (title) title.textContent = p.title;
      const when = qs('[data-prog-when]');
      if (when) when.textContent = hm(p.startsAt) + '–' + hm(p.endsAt);
      const nx = qs('[data-prog-next]');
      if (nx) nx.textContent = '';
    }
    const bar = qs('[data-tv-prog]');
    if (bar) bar.style.width = Math.max(0, Math.min(100, (t - p.startsAt) / (p.endsAt - p.startsAt) * 100)).toFixed(2) + '%';
  };
  draw();
  const timer = setInterval(draw, 15000);
  const prev = stopPlayer;
  stopPlayer = () => { clearInterval(timer); prev(); };
}

function drawTvProgress(d, ctl) {
  const slot = d.now;
  if (!slot) return;
  const t = serverNow();
  const bar = qs('[data-tv-prog]');
  if (bar) bar.style.width = Math.min(100, (t - slot.startsAt) / (slot.endsAt - slot.startsAt) * 100).toFixed(2) + '%';
  const drift = qs('[data-tv-drift]');
  const pos = ctl?.pos();
  if (!drift) return;
  if (pos === null || pos === undefined || !ctl.playing()) { drift.textContent = ''; return; }
  const behind = Math.round(t - slot.startsAt - pos);
  const room = slot.endsAt - slot.startsAt - slot.length;
  drift.textContent = behind > 5
    ? (t >= slot.endsAt ? `Running ${clock(behind)} over: the next programme joins in progress.` : `${clock(behind)} behind (ads)${d.mode === 'absorb' ? ` · its break has ${clock(Math.max(0, room))}` : ''}`)
    : '';
}

// The remote: ↑/↓ (or PageUp/PageDown) change channel; ←/→ (or + and −) change the volume, M mutes; digits (the number pad's too, Num Lock or not) + Enter (or a pause) tune; Backspace =
// the last channel; G = the guide, I = what's on, F = TV mode, R = the retro look, Esc leaves TV mode (then goes back, `goBack`).
// Real remotes (a Flirc or other USB IR receiver, Bluetooth and "air mouse" remotes, media keyboards) send keys like these;
// their volume keys are left to the system. Headset and OS media buttons arrive through the Media Session below.
const REMOTE_UP = new Set(['ChannelUp', 'MediaTrackNext', 'MediaFastForward']);
const REMOTE_DOWN = new Set(['ChannelDown', 'MediaTrackPrevious', 'MediaRewind']);
const NUMPAD = { Numpad0: '0', Numpad1: '1', Numpad2: '2', Numpad3: '3', Numpad4: '4', Numpad5: '5', Numpad6: '6', Numpad7: '7', Numpad8: '8', Numpad9: '9' };
document.addEventListener('keydown', (e) => {
  if (state.view !== 'tv' || !qs('[data-player]') || /INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName || '') || !qs('[data-modal]').hidden) return;
  const d = tv.data;
  if (!d || e.ctrlKey || e.metaKey || e.altKey) return;
  if (tvGuideOpen()) return guideKeys(e);
  const k = e.key;
  const digit = NUMPAD[e.code] ?? (/^[0-9]$/.test(k) ? k : null);
  if (digit !== null) {
    e.preventDefault();
    tv.digits = (tv.digits + digit).slice(-4);
    osd(tpl('osd-digits', { digits: tv.digits }), 2500);
    clearTimeout(tv.digitTimer);
    tv.digitTimer = setTimeout(() => { const n = Number(tv.digits); tv.digits = ''; if (n) tune(n); }, 1500);
  } else if (k === 'ArrowUp' || k === 'PageUp' || REMOTE_UP.has(k)) { e.preventDefault(); flip(1); }
  else if (k === 'ArrowDown' || k === 'PageDown' || REMOTE_DOWN.has(k)) { e.preventDefault(); flip(-1); }
  else if (k === 'MediaLast' && tv.last !== null) { e.preventDefault(); goTo(tv.last, 0); }
  else if (k === 'Guide') { e.preventDefault(); openTvGuide().catch(failed); }
  else if (k === 'Info') { e.preventDefault(); osdInfo(); }
  else if (k === 'Exit' && document.documentElement.classList.contains('tv-mode')) { e.preventDefault(); tvMode(false); }
  else if (k === 'ArrowRight' || k === '+' || k === '=' || e.code === 'NumpadAdd') { e.preventDefault(); changeVolume(5); }
  else if (k === 'ArrowLeft' || k === '-' || e.code === 'NumpadSubtract') { e.preventDefault(); changeVolume(-5); }
  else if (k === 'Enter' && tv.digits) { e.preventDefault(); clearTimeout(tv.digitTimer); const n = Number(tv.digits); tv.digits = ''; if (n) tune(n); }
  else if (k === 'Backspace' && tv.last !== null) { e.preventDefault(); goTo(tv.last, 0); }
  else if (k === 'm' || k === 'M') toggleMute();
  else if (k === 'f' || k === 'F') tvMode(!document.documentElement.classList.contains('tv-mode'));
  else if (k === 'r' || k === 'R') setRetro(!retro());
  else if (k === 'Escape' && document.documentElement.classList.contains('tv-mode')) { e.preventDefault(); tvMode(false); }
  else if (k === 'g' || k === 'G') openTvGuide().catch(failed);
  else if (k === 'i' || k === 'I') osdInfo();
});

// The Media Session: next/previous track buttons (headsets, the system's media controls, remotes that speak MPRIS) change channel.
if ('mediaSession' in navigator) {
  const onTv = (fn) => () => { if (state.view === 'tv' && tv.data) fn(tv.data); };
  try {
    navigator.mediaSession.setActionHandler('nexttrack', onTv(() => flip(1)));
    navigator.mediaSession.setActionHandler('previoustrack', onTv(() => flip(-1)));
    // The TV can't be paused; on-demand videos can.
    navigator.mediaSession.setActionHandler('pause', () => { if (state.view !== 'tv') qs('[data-player] video')?.pause(); });
    navigator.mediaSession.setActionHandler('play', () => { qs('[data-player] video')?.play().catch(() => {}); });
  } catch { /* not supported here */ }
}

// region TV mode: the whole screen, static between channels, the volume, an old set's look

const vol = { level: 80, muted: false };
try {
  const v = JSON.parse(localStorage.getItem('xe-tube-volume') || 'null');
  if (v) { vol.level = Math.max(0, Math.min(100, Number(v.level) || 0)); vol.muted = !!v.muted; }
} catch { /* the defaults */ }

/** Sets what's playing to the chosen volume: a video element, or YouTube's player by message. Others keep their own. */
function applyVolume() {
  const box = qs('[data-player]');
  if (!box) return;
  const v = qs('video', box);
  if (v) { v.volume = vol.level / 100; v.muted = vol.muted; }
  musicVolume();
  const f = qs('iframe', box);
  if (f && /youtube/.test(f.src)) {
    const say = (func, args = []) => f.contentWindow?.postMessage(JSON.stringify({ event: 'command', func, args, id: 'xt', channel: 'widget' }), '*');
    say('setVolume', [vol.level]);
    say(vol.muted || vol.level === 0 ? 'mute' : 'unMute');
  }
}
function keepVolume() {
  try { localStorage.setItem('xe-tube-volume', JSON.stringify(vol)); } catch { /* private window */ }
}
function changeVolume(by) {
  vol.level = Math.max(0, Math.min(100, vol.level + by));
  vol.muted = false;
  keepVolume();
  applyVolume();
  showVolume();
}
function toggleMute() {
  vol.muted = !vol.muted;
  keepVolume();
  applyVolume();
  showVolume();
}
let volTimer = 0;
/** The TV bar's volume: the mute button and the slider follow the volume however it was changed. */
function drawVolumeControl() {
  const off = vol.muted || vol.level === 0;
  const b = qs('[data-mute]');
  if (b) { b.classList.toggle('muted', off); b.title = (off ? 'Sound on' : 'Mute') + ' (M)'; b.setAttribute('aria-label', off ? 'Sound on' : 'Mute'); }
  const r = qs('[data-vol-range]');
  if (r) r.value = String(vol.level);
}
function showVolume() {
  drawVolumeControl();
  const el = qs('[data-vol]');
  if (!el) return;
  const off = vol.muted || vol.level === 0;
  const v = tpl('volume', { label: off ? 'MUTE' : 'VOLUME', n: off ? '' : String(vol.level) });
  const bars = qs('[data-bars]', v);
  for (let i = 0; i < 25; i++) {
    const b = document.createElement('i');
    if (!off && i < Math.round(vol.level / 4)) b.className = 'on';
    bars.append(b);
  }
  el.replaceChildren(v);
  el.hidden = false;
  clearTimeout(volTimer);
  volTimer = setTimeout(() => { el.hidden = true; }, 2200);
}

/** Static on the screen for $ms (longer when asked again); with the retro look, a moment of hiss too. */
const noise = { raf: 0, until: 0, n: 0, size: '', frames: [] };
const SNOW_FRAMES = 6;
/** The snow's frames for this size, made over the first frames (each dot carried a little into the next: sideways streaks). */
function snowFrames(g, w, hgt) {
  if (noise.size !== `${w}x${hgt}`) { noise.frames = []; noise.size = `${w}x${hgt}`; }
  // One new frame each time until there are enough: no hitch when the snow starts.
  if (noise.frames.length < SNOW_FRAMES) {
    const img = g.createImageData(w, hgt);
    const px = new Uint32Array(img.data.buffer);
    for (let y = 0, i = 0; y < hgt; y++) {
      const row = 0.85 + Math.random() * 0.3;
      let prev = 128;
      for (let x = 0; x < w; x++, i++) {
        prev = prev * 0.35 + Math.random() * 255 * 0.65;
        const n = Math.min(255, prev * row) | 0;
        px[i] = 0xff000000 | (n << 16) | (n << 8) | n;
      }
    }
    noise.frames.push(img);
  }
  return noise.frames;
}
function tvStatic(ms, sound = false) {
  noise.until = Math.max(noise.until, performance.now() + ms);
  if (sound) hiss(Math.min(ms, 500));
  if (noise.raf) return;
  const frame = () => {
    const c = qs('[data-static]');
    if (!c || performance.now() > noise.until) {
      if (c) c.hidden = true;
      noise.raf = 0;
      return;
    }
    c.hidden = false;
    // Drawn at half the screen's own size (not stretched up from a tiny canvas, which looks like tiles), each dot
    // carried a little into the next so the snow streaks sideways like a real set's. The snow is made once per size
    // (`SNOW_FRAMES` frames) and shown in turn from a random line, so a frame costs one copy, not a million random numbers.
    const w = Math.min(960, Math.max(160, Math.round(c.clientWidth / 2))), hgt = Math.round(w * 9 / 16);
    if (c.width !== w) { c.width = w; c.height = hgt; }
    const g = c.getContext('2d');
    const snow = snowFrames(g, w, hgt);
    const img = snow[(noise.n = (noise.n + 1 + Math.floor(Math.random() * Math.max(1, snow.length - 1))) % snow.length)];
    const from = Math.floor(Math.random() * hgt);
    g.putImageData(img, 0, -from);
    g.putImageData(img, 0, hgt - from);
    // The brighter band that rolls through a weak signal.
    const band = Math.random() * hgt, reach = hgt / 18;
    const grad = g.createLinearGradient(0, band - reach, 0, band + reach);
    grad.addColorStop(0, 'rgb(255 255 255 / 0)');
    grad.addColorStop(0.5, 'rgb(255 255 255 / .22)');
    grad.addColorStop(1, 'rgb(255 255 255 / 0)');
    g.fillStyle = grad;
    g.fillRect(0, band - reach, w, reach * 2);
    noise.raf = requestAnimationFrame(frame);
  };
  noise.raf = requestAnimationFrame(frame);
}
let audio = null;
let restTimer = 0;
/** The one AudioContext, running (null when there's no sound here). */
function sound() {
  clearTimeout(restTimer);
  try { audio ??= new AudioContext(); audio.resume?.().catch(() => {}); return audio; } catch { return null; }
}
/** Suspends the AudioContext a moment after the last sound, so an idle TV costs the audio thread nothing. */
function rest(after = 3000) {
  clearTimeout(restTimer);
  restTimer = setTimeout(() => { if (audio && !musicStop) audio.suspend?.().catch(() => {}); }, after);
}
/** No signal: snow for a moment, and its hiss (at the TV's volume). */
function noSignal() {
  tvStatic(1400);
  hiss(600, true);
}

/** A moment of hiss: with the retro look, or always ($always) for a channel with no signal. */
function hiss(ms, always = false) {
  if ((!retro() && !always) || vol.muted || vol.level === 0) return;
  try {
    if (!sound()) return;
    const n = Math.floor(audio.sampleRate * ms / 1000);
    const buf = audio.createBuffer(1, n, audio.sampleRate);
    const ch = buf.getChannelData(0);
    for (let i = 0; i < n; i++) ch[i] = (Math.random() * 2 - 1) * (1 - i / n);
    const src = audio.createBufferSource();
    const gain = audio.createGain();
    gain.gain.value = 0.05 * vol.level / 100;
    src.buffer = buf;
    src.connect(gain).connect(audio.destination);
    src.onended = () => { src.disconnect(); gain.disconnect(); };
    src.start();
    rest(ms + 3000);
  } catch { /* no sound, then */ }
}

const retro = () => document.documentElement.classList.contains('retro');
function setRetro(on) {
  document.documentElement.classList.toggle('retro', on);
  qs('[data-retro]')?.classList.toggle('on', on);
  try { localStorage.setItem('xe-tube-retro', on ? '1' : '0'); } catch { /* private window */ }
}
try { if (localStorage.getItem('xe-tube-retro') === '1') document.documentElement.classList.add('retro'); } catch { /* off */ }

/** TV mode: the page goes full screen with only the picture (the page itself, so changing channel keeps it). */
function tvMode(on) {
  const html = document.documentElement;
  if (on === html.classList.contains('tv-mode')) return;
  const screen = qs('[data-screen]');
  if (on) {
    html.classList.add('tv-mode', 'idle');
    if (!document.fullscreenElement) html.requestFullscreen?.().catch(() => {});
    screen?.classList.remove('power-on');
    void screen?.offsetWidth;
    screen?.classList.add('power-on');
    hiss(250);
    if (qs('[data-player]')) setTimeout(osdInfo, 500);
    return;
  }
  const done = () => {
    html.classList.remove('tv-mode', 'idle', 'powering-off');
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
  };
  if (!screen || matchMedia('(prefers-reduced-motion: reduce)').matches) return done();
  html.classList.add('powering-off');
  setTimeout(done, 380);
}
document.addEventListener('fullscreenchange', () => {
  if (!document.fullscreenElement) document.documentElement.classList.remove('tv-mode', 'idle', 'powering-off');
});
// In TV mode the pointer and the bar show while the mouse moves, and hide when it rests.
let idleTimer = 0;
function wake() {
  const html = document.documentElement;
  if (!html.classList.contains('tv-mode')) return;
  html.classList.remove('idle');
  clearTimeout(idleTimer);
  idleTimer = setTimeout(() => html.classList.add('idle'), 2500);
}
document.addEventListener('mousemove', wake, { passive: true });

// endregion

// The channels page: numbers, names, on/off, and mixes of your own (sources, categories, words).
async function channelsView() {
  const el = await draw('/view/channels');
  if (!el) return;
  const row = (x) => x.closest('tr').dataset;
  const save = async (id, f, note) => {
    try { await post(`/api/tv/channels/${id}`, f); if (note) toast(note); } catch (err) { toast(err.message, true); }
    channelsView();
  };
  qsa('[data-number]', el).forEach((i) => i.onchange = () => save(row(i).id, { number: Number(i.value) }, 'Renumbered.'));
  qsa('[data-toggle]', el).forEach((b) => b.onclick = () => save(row(b).id, { enabled: row(b).off === 'true' }));
  qsa('[data-edit]', el).forEach((b) => b.onclick = () => channelForm(Number(row(b).id)).catch((err) => toast(err.message, true)));
  qsa('[data-remove]', el).forEach((b) => b.onclick = async () => {
    const r = row(b);
    if (!await confirmBox(`Remove ${r.name}?`, 'The channel and its schedule go. Its programmes stay.', 'Remove')) return;
    try { await post(`/api/tv/channels/${r.id}/remove`); channelsView(); } catch (err) { toast(err.message, true); }
  });
  qs('[data-new]', el).onclick = () => channelForm(null).catch((err) => toast(err.message, true));
  qs('[data-arrange-go]', el).onclick = async () => {
    const sel = qs('[data-arrange]', el);
    if (!await confirmBox('Renumber every channel?', `${sel.selectedOptions[0].textContent}, from channel 2; channels that are off go last. Numbers you set yourself change too.`, 'Renumber')) return;
    try { const r = await post('/api/tv/channels/arrange', { by: sel.value }); toast(`Renumbered ${plural(r.count, 'channel', 'channels')}.`); channelsView(); }
    catch (err) { toast(err.message, true); }
  };
  const live = qs('[data-live]', el);
  if (live) live.onclick = () => livePick().catch((err) => toast(err.message, true));
}

// Streams from big playlists (iptv-org's thousands) to put on the TV: filtered here, added in one go.
async function livePick() {
  const box = dialog(frag(await view('/view/live-pick')), true);
  const f = (sel) => qs(sel, box.box);
  f('[data-no]').onclick = box.close;
  const yes = f('[data-yes]');
  if (!yes) return;
  const opts = qsa('.live-opt', box.box);
  const shown = () => opts.filter((o) => !o.hidden);
  const count = () => {
    const n = opts.filter((o) => o.querySelector('input').checked).length;
    f('[data-lp-count]').textContent = n ? `${plural(n, 'stream', 'streams')} ticked` : `${plural(shown().length, 'stream', 'streams')} shown`;
    yes.disabled = !n;
    yes.textContent = n ? `Add ${plural(n, 'channel', 'channels')}` : 'Add channels';
  };
  // Status: what a check from here found, else the playlist's own "Geo-blocked" mark.
  const bad = (o) => ['blocked', 'offline'].includes(o.dataset.status) || (!o.dataset.status && o.dataset.listed === 'geo');
  const filter = () => {
    const q = f('[data-lp-q]').value.trim().toLowerCase();
    const cat = f('[data-lp-cat]').value;
    const src = f('[data-lp-source]')?.value || '';
    const region = f('[data-lp-region]')?.value || '';
    const country = f('[data-lp-country]')?.value || '';
    const status = f('[data-lp-status]').value;
    for (const o of opts)
      o.hidden = (q && !o.dataset.text.includes(q)) || (cat && o.dataset.cat !== cat) || (src && o.dataset.source !== src)
        || (region && (o.dataset.region || 'xx') !== region) || (country && o.dataset.country !== country)
        || (status === 'ok' && bad(o)) || (status === 'online' && o.dataset.status !== 'online');
    f('[data-lp-none-shown]').hidden = shown().length > 0;
    count();
  };
  f('[data-lp-q]').oninput = filter;
  f('[data-lp-cat]').onchange = filter;
  f('[data-lp-status]').onchange = filter;
  if (f('[data-lp-source]')) f('[data-lp-source]').onchange = filter;
  const regionSel = f('[data-lp-region]');
  const countrySel = f('[data-lp-country]');
  if (regionSel) regionSel.onchange = () => {
    // The country list keeps to the region picked.
    for (const o of qsa('option[data-region]', countrySel)) o.hidden = !!regionSel.value && o.dataset.region !== regionSel.value;
    if (countrySel.selectedOptions[0]?.hidden) countrySel.value = '';
    filter();
  };
  if (countrySel) countrySel.onchange = filter;
  const checkBtn = f('[data-lp-check]');
  checkBtn.onclick = () => checkStreams(checkBtn, f('[data-lp-progress]'), () => shown().map((o) => ({
    id: o.querySelector('input').value, tag: qs('[data-lp-state]', o),
    done: (st) => { o.dataset.status = st; },
  })), () => { if (f('[data-lp-status]').value) filter(); });
  f('[data-lp-list]').onchange = count;
  f('[data-lp-all]').onclick = () => { shown().slice(0, 500).forEach((o) => { o.querySelector('input').checked = true; }); count(); };
  f('[data-lp-none]').onclick = () => { opts.forEach((o) => { o.querySelector('input').checked = false; }); count(); };
  yes.onclick = async () => {
    const items = opts.filter((o) => o.querySelector('input').checked).map((o) => Number(o.querySelector('input').value));
    yes.disabled = true;
    try {
      const r = await post('/api/tv/channels/live', { items });
      box.close();
      toast(`Added ${plural(r.added, 'channel', 'channels')}. They're in the guide.`);
      channelsView();
    } catch (err) { toast(err.message, true); yes.disabled = false; }
  };
  count();
  f('[data-lp-q]').focus();
}

async function channelForm(id) {
  const box = dialog(frag(await view('/view/channel-form' + (id ? '/' + id : ''))), true);
  const f = (sel) => qs(sel, box.box);
  const cats = f('[data-f-cats]');
  if (cats) cats.onclick = (e) => e.target.closest('.chip')?.classList.toggle('on');
  const list = f('[data-f-sources]');
  if (list) {
    // Sources by category, a find box, only the picked ones, and a pool's sources ticked in one go.
    const boxes = () => qsa('input[type=checkbox]', list);
    const show = () => {
      const w = f('[data-f-find]').value.trim().toLowerCase();
      const only = f('[data-f-only]').checked;
      let any = false;
      qsa('[data-pick-group]', list).forEach((g) => {
        let shown = 0;
        qsa('label[data-find]', g).forEach((l) => {
          const on = (!w || l.dataset.find.includes(w)) && (!only || qs('input', l).checked);
          l.hidden = !on;
          shown += on;
        });
        g.hidden = !shown;
        any ||= shown > 0;
      });
      f('[data-f-none]').hidden = any;
      f('[data-f-picked]').textContent = boxes().filter((b) => b.checked).length + ' picked';
    };
    list.onchange = show;
    f('[data-f-find]').oninput = show;
    f('[data-f-only]').onchange = show;
    f('[data-f-clear]').onclick = () => { boxes().forEach((b) => { b.checked = false; }); show(); };
    qsa('[data-f-pool]', box.box).forEach((b) => b.onclick = () => {
      const ids = new Set(b.dataset.fPool.split(',').filter(Boolean));
      boxes().forEach((x) => { if (ids.has(x.value)) x.checked = true; });
      show();
      toast(`Ticked ${plural(ids.size, 'source', 'sources')} from ${b.textContent.replace(/^＋\s*/, '').replace(/\s*\d+$/, '')}.`);
    });
    show();
  }
  f('[data-no]').onclick = box.close;
  f('[data-yes]').onclick = async () => {
    const out = { name: f('[data-f-name]').value, order: f('[data-f-order]').value };
    const n = Number(f('[data-f-number]').value);
    if (n) out.number = n;
    if (cats) {
      out.categories = qsa('.on', cats).map((x) => x.dataset.slug);
      out.sources = qsa('[data-f-sources] input:checked', box.box).map((x) => Number(x.value));
      out.words = f('[data-f-words]').value.split(',').map((w) => w.trim()).filter(Boolean);
    }
    try {
      await post(id ? `/api/tv/channels/${id}` : '/api/tv/channels/add', out);
      box.close();
      toast(id ? 'Saved. Its schedule starts again.' : 'Made. It\'s on the TV.');
      channelsView();
    } catch (err) { toast(err.message, true); }
  };
}

// endregion

// region sources

/** Sources → Programme guides: add, remove, read them all now. The panel stays open when the page is drawn again. */
function wireGuides(el) {
  const box = qs('[data-guides]', el);
  if (!box) return;
  const form = qs('[data-guide-add]', box);
  const msg = qs('[data-guide-msg]', box);
  const again = async () => { await sourcesView(); qs('[data-guides]')?.setAttribute('open', ''); };
  const busy = (text) => { msg.className = 'small muted'; msg.replaceChildren(tpl('updating', { text })); qsa('button', box).forEach((b) => { b.disabled = true; }); };
  form.onsubmit = async (e) => {
    e.preventDefault();
    busy('Reading the guide (a big one takes a minute)…');
    try {
      const r = await post('/api/guides/add', { url: form.url.value });
      r.error ? toast(`Added, but it didn't read: ${r.error}`, true) : toast('Guide added.');
      await again();
    } catch (err) { msg.className = 'small bad-text'; msg.textContent = err.message; qsa('button', box).forEach((b) => { b.disabled = false; }); }
  };
  qs('[data-guides-read]', box).onclick = async () => {
    busy('Reading every guide…');
    try { await post('/api/guides/read'); toast('Guides read.'); } catch (err) { toast(err.message, true); }
    await again();
  };
  qsa('[data-guide-remove]', box).forEach((b) => b.onclick = async () => {
    if (!await confirmBox('Remove this guide?', b.dataset.guideRemove, 'Remove')) return;
    try { await post('/api/guides/remove', { url: b.dataset.guideRemove }); await again(); } catch (err) { toast(err.message, true); }
  });
}

async function sourcesView() {
  const el = await draw('/view/sources');
  if (!el) return;
  const form = qs('[data-add]', el);
  const kindInfo = () => {
    const o = form.kind.selectedOptions[0];
    qs('[data-input-label]', form).textContent = o.dataset.input;
    qs('[data-about]', form).textContent = o.dataset.about;
    qsa('[data-only]', form).forEach((x) => { x.hidden = !x.dataset.only.split(' ').includes(o.value); });
    qsa('[data-not]', form).forEach((x) => { x.hidden = x.dataset.not.split(' ').includes(o.value); });
    qs('[data-pick]', form).hidden = !(o.value === 'folder' && form.dataset.canPick === 'true');
  };
  form.kind.onchange = kindInfo;
  kindInfo();
  qs('[data-pick]', form).onclick = async () => {
    try {
      const r = await post('/api/pick-folder');
      if (r.path) form.input.value = r.path;
    } catch (err) { toast(err.message, true); }
  };
  form.onsubmit = async (e) => {
    e.preventDefault();
    const btn = form.querySelector('[type=submit]');
    const msg = qs('[data-add-msg]', form);
    btn.disabled = true;
    msg.className = 'small muted';
    msg.replaceChildren(tpl('updating', { text: 'Reading it…' }));
    const f = Object.fromEntries(new FormData(form));
    try {
      const r = await post('/api/sources/add', { ...f, live: !!f.live, adult: !!f.adult });
      if (r.source.error) toast(`Added ${r.source.name}, but: ${r.source.error}`, true);
      else toast(`Added ${r.source.name}: ${plural(r.source.items, 'item', 'items')}.`);
      sourcesView();
    } catch (err) {
      msg.className = 'small bad-text';
      msg.textContent = err.message;
      btn.disabled = false;
    }
  };

  wireGuides(el);
  const rows = qs('[data-rows]', el);
  const redraw = async (tr) => tr.replaceWith(frag(await view('/view/source-row/' + tr.dataset.id)));
  qs('[data-filter]', el).oninput = (e) => {
    const q = e.target.value.trim().toLowerCase();
    qsa('tr', rows).forEach((tr) => { tr.hidden = q !== '' && !tr.dataset.text.includes(q); });
  };
  rows.addEventListener('change', async (e) => {
    const f = e.target.closest('[data-f]');
    if (!f) return;
    const tr = f.closest('tr');
    const value = f.type === 'checkbox' ? f.checked : f.value;
    try {
      const r = await post(`/api/sources/${tr.dataset.id}`, { [f.dataset.f]: value });
      await redraw(tr);
      if (f.dataset.f === 'adult' && value && el.dataset.adult !== 'true') toast(`${r.source.name} is now hidden: turn adult content on in Settings to see it.`);
    } catch (err) { toast(err.message, true); if (f.type === 'checkbox') f.checked = !value; }
  });
  rows.addEventListener('click', async (e) => {
    const tr = e.target.closest('tr');
    if (!tr) return;
    const refresh = e.target.closest('[data-refresh]');
    if (refresh) {
      refresh.replaceChildren(tpl('spinner'));
      try {
        const r = await post(`/api/sources/${tr.dataset.id}/refresh`);
        await redraw(tr);
        r.source.error ? toast(r.source.error, true) : toast(`${r.source.name}: ${plural(r.source.items, 'item', 'items')}.`);
      } catch (err) { toast(err.message, true); refresh.textContent = '↻'; }
    } else if (e.target.closest('[data-remove]')) {
      if (!await confirmBox(`Remove ${tr.dataset.name}?`, 'Its videos leave your rows. A default source can be put back with “Restore the default lineup”.', 'Remove')) return;
      try {
        await post(`/api/sources/${tr.dataset.id}/remove`);
        tr.remove();
      } catch (err) { toast(err.message, true); }
    }
  });
  qs('[data-restore]', el).onclick = async () => {
    try {
      const r = await post('/api/sources/restore');
      toast(r.added ? `Put back ${plural(r.added, 'source', 'sources')}.` : 'Every default source is already there.');
      if (r.added) { sourcesView(); refreshDue(); }
    } catch (err) { toast(err.message, true); }
  };
  qs('[data-start-over]', el).onclick = async () => {
    if (!await confirmBox('Start over with the default lineup?', 'Every source goes, with its videos, what you watched and liked of them, and every TV channel and mix. Only the default lineup comes back. Your settings and favourite categories stay.', 'Start over')) return;
    try {
      const r = await post('/api/sources/start-over');
      toast(`Starting again with ${plural(r.added, 'source', 'sources')}.`);
      await sourcesView();
      refreshDue();
    } catch (err) { toast(err.message, true); }
  };
  const iptvAdd = async (kind, code, b) => {
    if (b) b.disabled = true;
    toast('Reading iptv-org\'s playlist…');
    try {
      const r = await post('/api/sources/iptv-org', { kind, code });
      toast(r.source.error ? `Added ${r.source.name}, but: ${r.source.error}` : `Added ${r.source.name}: ${plural(r.source.items, 'stream', 'streams')}. Pick them in Channels → Add live streams.`, !!r.source.error);
      await sourcesView();
      qs('.iptv-org', main)?.setAttribute('open', '');
    } catch (err) { toast(err.message, true); if (b) b.disabled = false; }
  };
  qsa('[data-iptv]', el).forEach((b) => b.onclick = () => iptvAdd('category', b.dataset.iptv, b));
  const country = qs('[data-iptv-country-add]', el);
  if (country) country.onclick = () => iptvAdd('country', qs('[data-iptv-country]', el).value, country);
  qs('[data-refresh-all]', el).onclick = () => refreshDue(true);
  qsa('[data-more-add]', el).forEach((b) => b.onclick = async () => {
    b.disabled = true;
    b.textContent = '… ' + b.textContent.slice(2);
    try {
      const r = await post('/api/sources/more/' + b.dataset.moreAdd);
      toast(r.source.error ? `Added ${r.source.name}, but: ${r.source.error}` : `Added ${r.source.name}: ${plural(r.source.items, 'item', 'items')}.`, !!r.source.error);
      const open = qs('.more-channels', el)?.open;
      await sourcesView();
      if (open) qs('.more-channels', main)?.setAttribute('open', '');
    } catch (err) { toast(err.message, true); b.disabled = false; }
  });
}

// endregion

// region YouTube

// The YouTube page (#/youtube[/<words>]): search for channels, subscribe, and say how each goes on the TV.
/** The YouTube page drawn again in place (after a subscribe or a move): the same search (kept on the server), the same scroll. */
async function redrawYouTube(q) {
  const top = main.scrollTop;
  await youtubeView(q, true);
  main.scrollTop = Math.min(top, main.scrollHeight);
}
async function youtubeView(q, again = false) {
  const el = await draw('/view/youtube' + (q ? '?q=' + encodeURIComponent(q) : ''));
  if (!el) return;
  const form = qs('[data-yt-search]', el);
  form.onsubmit = (e) => {
    e.preventDefault();
    const words = form.q.value.trim();
    location.hash = '#/youtube' + (words ? '/' + encodeURIComponent(words) : '');
  };
  if (!q && !again) form.q.focus();
  // "In a new pool…" asks for its name; null = they changed their mind.
  const how = (select) => {
    if (select.value !== 'new') return select.value;
    const name = prompt('Name the new pool (a channel made of several):', '');
    return name && name.trim() ? 'new:' + name.trim() : null;
  };
  const place = async (select, source) => {
    const tv = how(select);
    if (tv === null) { redrawYouTube(q); return; }
    try {
      const r = await post('/api/youtube/place', { source: Number(source), tv });
      toast(r.placed);
    } catch (err) { toast(err.message, true); }
    // Pools may have come or gone: draw it again, keeping the filter and the place on the page.
    const words = qs('[data-yt-filter]', el).value;
    await redrawYouTube(q);
    const f = qs('[data-yt-filter]', main);
    if (f && words) { f.value = words; f.oninput(); }
  };
  el.addEventListener('change', (e) => {
    const sel = e.target.closest('[data-place]');
    if (!sel) return;
    const row = sel.closest('[data-source]');
    place(sel, row.dataset.source);
  });
  qsa('[data-subscribe]', el).forEach((b) => b.onclick = async () => {
    const card = b.closest('.yt-channel');
    const tv = how(qs('[data-place-new]', card));
    if (tv === null) return;
    b.disabled = true;
    b.textContent = 'Reading it…';
    try {
      const r = await post('/api/youtube/subscribe', { channel: card.dataset.channel, name: card.dataset.name, category: qs('[data-category]', card).value, tv });
      toast(r.source.error ? `Added ${r.source.name}, but: ${r.source.error}` : `Subscribed to ${r.source.name}: ${plural(r.source.items, 'video', 'videos')}. ${r.placed}`, !!r.source.error);
      await redrawYouTube(q);
    } catch (err) { toast(err.message, true); b.disabled = false; b.textContent = 'Subscribe'; }
  });
  const filter = qs('[data-yt-filter]', el);
  filter.oninput = () => {
    const w = filter.value.trim().toLowerCase();
    qsa('[data-yt-mine] tr', el).forEach((tr) => { tr.hidden = w !== '' && !tr.dataset.text.includes(w); });
  };
}

// endregion

// region settings

async function settingsView() {
  const el = await draw('/view/settings');
  if (!el) return;
  const save = async (f, note) => {
    try {
      const r = await post('/api/settings', f);
      if (r.settings) drawAdult(r.settings);
      if (note) toast(note);
      return true;
    } catch (err) { toast(err.message, true); return false; }
  };
  qs('[data-favs]', el).onclick = async (e) => {
    const b = e.target.closest('[data-slug]');
    if (!b) return;
    b.classList.toggle('on');
    await save({ favorites: qsa('[data-favs] .on', el).map((x) => x.dataset.slug) });
  };
  qs('[data-hidden]', el).onclick = async (e) => {
    const b = e.target.closest('[data-slug]');
    if (!b) return;
    b.classList.toggle('on');
    await save({ hidden_categories: qsa('[data-hidden] .chip:not(.on)', el).map((x) => x.dataset.slug) });
  };
  qsa('select[data-setting]', el).forEach((s) => s.onchange = () =>
    save({ [s.dataset.setting]: s.hasAttribute('data-number') ? Number(s.value) : s.value }, s.dataset.note));
  qs('[data-adult]', el).onclick = async () => {
    if (el.dataset.adult === 'true') {
      if (await save({ adult: false }, 'Adult content is hidden.')) { settingsView(); }
      return;
    }
    if (!await ageBox()) return;
    if (await save({ adult: true, confirm_age: true }, 'Adult content is shown.')) { settingsView(); }
  };
  qs('[data-iptv-org]', el).onclick = async (e) => {
    const on = !e.currentTarget.classList.contains('on');
    if (await save({ iptv_org: on }, on ? 'Sources offers iptv-org\'s playlists.' : 'iptv-org is no longer offered. Playlists you added stay.')) settingsView();
  };
  qs('[data-tvmaze]', el).onclick = async (e) => {
    const on = !e.currentTarget.classList.contains('on');
    if (await save({ tvmaze: on }, on ? 'Show pages ask TVmaze.' : 'Show pages list only what your sources have.')) settingsView();
  };
  moveBox(el);
  const lib = qs('[data-lib-settings]', el);
  if (lib) {
    libraryKeyForm(lib, () => settingsView());
    qs('[data-lib-outside]', lib).onclick = async (e) => {
      const on = !e.currentTarget.classList.contains('on');
      if (await save({ library_outside: on }, on ? 'Library search results open in your browser.' : 'Library search results play here.')) settingsView();
    };
  }
  qs('[data-forget]', el).onclick = async () => {
    if (!await confirmBox('Forget your history?', 'Continue watching, likes, dislikes and hidden videos are cleared. This can\'t be undone.', 'Forget')) return;
    try { await post('/api/forget'); toast('Forgotten.'); } catch (err) { toast(err.message, true); }
  };
}

/**
 * The RapidAPI key form (Settings → Video library, and the library builder before there's a key): tried by the server
 * before it's kept. `after` redraws the page.
 */
function libraryKeyForm(el, after) {
  const form = qs('[data-lib-key]', el);
  const msg = qs('[data-lib-key-msg]', el);
  form.onsubmit = async (e) => {
    e.preventDefault();
    const key = form.key.value.trim();
    if (!key) return;
    msg.className = 'small muted';
    msg.replaceChildren(tpl('updating', { text: 'Trying it…' }));
    try {
      await post('/api/settings', { library_key: key });
      toast('Your RapidAPI key is kept.');
      after();
    } catch (err) { msg.className = 'small bad-text'; msg.textContent = err.message; }
  };
  const forget = qs('[data-lib-key-forget]', el);
  if (forget) forget.onclick = async () => {
    if (!await confirmBox('Forget the RapidAPI key?', 'Library sources stop being read until you give a key again.', 'Forget')) return;
    try { await post('/api/settings', { library_key: '' }); toast('Forgotten.'); after(); } catch (err) { toast(err.message, true); }
  };
}

/**
 * The library builder (#/library = a new library source, #/library/<id> = change one): the library's categories as
 * chips (with a filter), finders that ask the library for tags, performers and studios as you type (a pause first:
 * every call counts against the person's plan), the other filters, a preview, and Add / Save.
 */
async function libraryView(id) {
  const el = await draw('/view/library' + (id ? '/' + id : ''));
  if (!el) return;
  if (!qs('[data-lib-form]', el)) { libraryKeyForm(el, () => libraryView(id)); return; }
  const form = qs('[data-lib-form]', el);
  if (state.libQuery && !id && !form.query.value) form.query.value = state.libQuery;
  state.libQuery = '';
  const f0 = JSON.parse(el.dataset.fields || '{}');
  const picks = { tags: new Set(f0.tags || []), performers: new Set(f0.performers || []), studios: new Set(f0.studios || []) };
  const cats = qs('[data-cats]', el);
  const countCats = () => {
    const n = qsa('.chip.on', cats).length;
    qs('[data-cat-count]', el).textContent = n ? plural(n, 'picked', 'picked') : '';
  };
  countCats();
  cats.onclick = (e) => {
    const b = e.target.closest('[data-slug]');
    if (!b) return;
    if (!b.classList.contains('on') && qsa('.chip.on', cats).length >= 10) { toast('Pick at most 10 categories.', true); return; }
    b.classList.toggle('on');
    countCats();
  };
  qs('[data-cat-filter]', el).oninput = (e) => {
    const q = e.target.value.trim().toLowerCase();
    qsa('[data-slug]', cats).forEach((b) => { b.hidden = q !== '' && !b.dataset.name.toLowerCase().includes(q) && !b.dataset.slug.includes(q); });
  };
  for (const box of qsa('[data-finder]', el)) {
    const kind = box.dataset.finder;
    const input = qs('[data-find]', box);
    const found = qs('[data-found]', box);
    const picked = qs('[data-picked]', box);
    let timer = 0;
    let seq = 0;
    const pick = (slug, name) => {
      if (picks[kind].has(slug)) return;
      if (picks[kind].size >= 10) { toast('Pick at most 10.', true); return; }
      picks[kind].add(slug);
      const c = tpl('lib-chip', { name: name + ' ✕' });
      c.classList.add('on');
      c.dataset.slug = slug;
      c.title = 'Take it off';
      picked.append(c);
    };
    picked.onclick = (e) => {
      const b = e.target.closest('[data-slug]');
      if (!b) return;
      picks[kind].delete(b.dataset.slug);
      b.remove();
    };
    found.onclick = (e) => {
      const b = e.target.closest('[data-slug]');
      if (b) pick(b.dataset.slug, b.dataset.name);
    };
    input.oninput = () => {
      clearTimeout(timer);
      const q = input.value.trim();
      if (q.length < 2) { found.replaceChildren(); return; }
      timer = setTimeout(async () => {
        const mine = ++seq;
        try {
          const r = await post('/api/library/list', { kind, q });
          if (mine !== seq) return;
          found.replaceChildren(...r.items.map((x) => {
            const c = tpl('lib-chip', { name: x.name, count: x.count ? x.count.toLocaleString() : '' });
            c.dataset.slug = x.slug;
            c.dataset.name = x.name;
            return c;
          }));
          if (!r.items.length) found.replaceChildren(tpl('lib-chip', { name: 'Nothing by that name' }));
        } catch (err) { if (mine === seq) toast(err.message, true); }
      }, 450);
    };
  }
  const options = () => {
    const d = Object.fromEntries(new FormData(form));
    return {
      query: d.query || '', orientation: d.orientation || '', content_type: d.content_type || '', sort: d.sort || 'newest',
      min_minutes: Number(d.min_minutes) || 0, max_minutes: Number(d.max_minutes) || 0, outside: !!d.outside,
      categories: qsa('.chip.on', cats).map((b) => b.dataset.slug),
      tags: [...picks.tags], performers: [...picks.performers], studios: [...picks.studios],
    };
  };
  const msg = qs('[data-lib-msg]', el);
  const busy = (text) => { msg.className = 'small muted'; msg.replaceChildren(tpl('updating', { text })); };
  const bad = (err) => { msg.className = 'small bad-text'; msg.textContent = err.message; };
  const results = qs('[data-lib-results]', el);
  qs('[data-lib-preview]', el).onclick = async () => {
    busy('Asking the library…');
    try {
      const r = await post('/api/library/preview', { options: options() });
      msg.className = 'small muted';
      msg.textContent = r.items.length ? (r.total ? `About ${r.total.toLocaleString()} videos match. The first few:` : 'The first few it finds:') : 'Nothing matches all of that: take something off.';
      results.hidden = !r.items.length;
      results.replaceChildren(...r.items.map((x) => {
        const t = tpl('lib-hit', { title: x.title, duration: x.duration });
        const img = qs('[data-img]', t);
        if (/^https:\/\//.test(x.thumb)) img.src = x.thumb; else img.remove();
        return t;
      }));
    } catch (err) { bad(err); }
  };
  form.onsubmit = async (e) => {
    e.preventDefault();
    const btn = form.querySelector('[type=submit]');
    btn.disabled = true;
    busy('Reading it…');
    const d = Object.fromEntries(new FormData(form));
    try {
      const r = id
        ? await post(`/api/library/${id}`, { options: options(), name: d.name || '' })
        : await post('/api/library/add', { options: options(), name: d.name || '', category: d.category || '', channel: !!d.channel });
      if (r.source.error) toast(`Saved ${r.source.name}, but: ${r.source.error}`, true);
      else toast(`${id ? 'Saved' : 'Added'} ${r.source.name}: ${plural(r.source.items, 'video', 'videos')}.`);
      location.hash = '#/s/' + r.source.id;
    } catch (err) { bad(err); btn.disabled = false; }
  };
}

/**
 * Settings → Move to another computer: the backup goes to (or comes from) the drive vault through xe-agent, which asks
 * for the password in its own window, so these calls wait for the person.
 */
async function moveBox(el) {
  const box = qs('[data-move]', el);
  const line = qs('[data-move-state]', box);
  const saveBtn = qs('[data-move-save]', box);
  const loadBtn = qs('[data-move-load]', box);
  const when = (t) => new Date(t).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
  const show = async () => {
    let s;
    try { s = await get('/api/backup'); } catch (err) { line.textContent = err.message; return; }
    if (!box.isConnected) return;
    const ok = s.running && s.status === 'allowed';
    saveBtn.disabled = !ok;
    loadBtn.disabled = !ok || !s.saved.length;
    if (!ok) { line.textContent = s.message; return; }
    const vaults = s.drives.filter((d) => d.vault).length;
    line.textContent = s.saved.length
      ? s.saved.map((b) => `Saved on ${b.drive_name}: ${when(b.saved)}${b.locked ? ' (with a password of its own)' : ''}.`).join(' ')
      : !s.drives.length ? 'No drive is plugged in.' : vaults ? 'No backup of xe-tube on the drives plugged in yet.' : 'No vault on the drives plugged in yet: saving makes one (xe-agent asks for a new password).';
  };
  const busy = (on, text) => {
    saveBtn.disabled = loadBtn.disabled = on;
    if (text) line.textContent = text;
  };
  saveBtn.onclick = async () => {
    busy(true, 'Type the vault\'s password in xe-agent\'s window…');
    try {
      const r = await post('/api/backup/save');
      toast(`Saved to the vault on ${r.saved.drive.split('/').pop()}.`);
    } catch (err) { toast(err.message, true); }
    show();
  };
  loadBtn.onclick = async () => {
    if (!await confirmBox('Load from your drive?', 'Everything xe-tube has on this computer is replaced by the backup: settings, sources, channels and history.', 'Load')) return;
    busy(true, 'Type the vault\'s password in xe-agent\'s window…');
    try {
      const r = await post('/api/backup/load');
      toast(`Loaded: ${r.sources} sources, ${r.channels} channels.`);
      setTimeout(() => location.reload(), 900);
    } catch (err) { toast(err.message, true); show(); }
  };
  show();
}

// endregion

// region dialogs

function dialog(content, wide = false) {
  const modal = qs('[data-modal]');
  const box = qs('[data-dialog]');
  box.className = 'dialog' + (wide ? ' wide' : '');
  box.replaceChildren(content);
  modal.hidden = false;
  return { box, close: () => { modal.hidden = true; box.replaceChildren(); } };
}

function confirmBox(title, text, yes) {
  return new Promise((resolve) => {
    const d = dialog(tpl('confirm', { title, text, yes }));
    qs('[data-no]', d.box).onclick = () => { d.close(); resolve(false); };
    qs('[data-yes]', d.box).onclick = () => { d.close(); resolve(true); };
    qs('[data-yes]', d.box).focus();
  });
}

function ageBox() {
  return new Promise((resolve) => {
    const d = dialog(tpl('age'));
    const age = qs('[data-age]', d.box);
    const yes = qs('[data-yes]', d.box);
    age.onchange = () => { yes.disabled = !age.checked; };
    qs('[data-no]', d.box).onclick = () => { d.close(); resolve(false); };
    yes.onclick = () => { d.close(); resolve(age.checked); };
  });
}

// The first start: what do you like? (saved as favourites; Skip saves nothing but stops asking).
async function onboarding() {
  if (qs('[data-modal]').hidden === false) return;
  const d = dialog(frag(await view('/view/onboarding')), true);
  qs('.pick-grid', d.box).onclick = (e) => e.target.closest('.pick')?.classList.toggle('on');
  const finish = async (favorites) => {
    d.close();
    try {
      await post('/api/settings', { onboarded: true, ...(favorites ? { favorites } : {}) });
      if (favorites?.length) { state.lastHash = ''; route(); }
    } catch (err) { toast(err.message, true); }
  };
  qs('[data-skip]', d.box).onclick = () => finish(null);
  qs('[data-go]', d.box).onclick = () => finish(qsa('.pick.on', d.box).map((x) => x.dataset.slug));
}

// endregion

// region reading sources again

let refreshing = false;

// Reads every due source (or all with `all`), PARALLEL at a time; the top bar says how far it got. The home page is
// drawn again when it was empty, and once at the end if it's still the page on screen.
async function refreshDue(all = false) {
  if (refreshing) return;
  refreshing = true;
  const note = qs('[data-updating]');
  try {
    let ids = (await get('/api/due')).due;
    if (all) ids = (await get('/api/sources')).sources.filter((s) => s.enabled).map((s) => s.id);
    if (!ids.length) return;
    const total = ids.length;
    let done = 0;
    note.hidden = false;
    const show = () => note.replaceChildren(tpl('updating', { text: `Updating ${done} of ${total}…` }));
    show();
    // Two at a time: the PHP server has a few workers (php.workers) and the TV, the guide and pages need theirs.
    const PARALLEL = 2;
    let redrawn = 0;
    const worker = async () => {
      while (ids.length) {
        const id = ids.shift();
        try { await post(`/api/sources/${id}/refresh`); } catch { /* kept in the source's error */ }
        done++;
        show();
        // The first start: draw the home page as soon as something arrives, then now and then while it's empty-ish.
        if (state.view === 'home' && main.scrollTop < 50 && (done === 3 || done === 12) && redrawn < 2) {
          redrawn++;
          homeView().catch(() => {});
        }
      }
    };
    await Promise.all(Array.from({ length: PARALLEL }, worker));
    if (state.view === 'home' && main.scrollTop < 50) homeView().catch(() => {});
    if (state.view === 'sources') sourcesView().catch(() => {});
  } catch (err) {
    toast(err.message, true);
  } finally {
    refreshing = false;
    note.hidden = true;
    // The For you slideshow on xe-widget's board, if it runs (the server decides whether anything changed).
    post('/api/widget').catch(() => {});
  }
}

// endregion

// region the assistant

// The assistant (xe-agent): a drawer on the right. What it proposes waits for Apply; the conversation is kept in this
// window (localStorage) so it survives a reload, and the last turns go with each request.

const assist = { turns: [], busy: false, state: null };
const ASSIST_KEY = 'xe-tube-assistant';
try { assist.turns = JSON.parse(localStorage.getItem(ASSIST_KEY) || '[]'); } catch { assist.turns = []; }
const keepTurns = () => { try { localStorage.setItem(ASSIST_KEY, JSON.stringify(assist.turns.slice(-20))); } catch { /* private window */ } };

async function openAssistant() {
  const panel = qs('[data-assist]');
  panel.hidden = false;
  drawAssistant();
  qs('[data-assist-form] textarea').focus();
  try { assist.state = await get('/api/assistant'); } catch (err) { assist.state = { running: false, message: err.message }; }
  drawAssistant();
}

function drawAssistant() {
  const log = qs('[data-assist-log]');
  const parts = assist.turns.length ? [] : [tpl('assist-intro')];
  assist.turns.forEach((t, ti) => {
    parts.push(tpl('assist-me', { text: t.ask }));
    if (t.error) { parts.push(tpl('assist-error', { text: t.error })); return; }
    if (t.reply === undefined) { parts.push(tpl('assist-wait')); return; }
    if (t.looked?.length) parts.push(tpl('assist-looked', { text: t.looked.join(' · ') }));
    parts.push(tpl('assist-reply', { text: t.reply || 'Done.' }));
    if (t.proposals?.length) {
      const box = tpl('assist-proposals');
      const all = qs('[data-apply-all]', box);
      t.proposals.forEach((p, pi) => {
        const el = tpl('assist-proposal', { summary: p.summary, reason: p.reason, result: p.result });
        qs('[data-slot="result"]', el)?.classList.add(p.failed ? 'bad-text' : 'good-text');
        if (p.done) { el.classList.add('done'); qs('[data-apply]', el).remove(); }
        else qs('[data-apply]', el).dataset.apply = `${ti}:${pi}`;
        box.insertBefore(el, all);
      });
      if (t.proposals.filter((p) => !p.done).length > 1) all.dataset.applyAll = ti;
      else all.remove();
      parts.push(box);
    }
    if (t.agent) parts.push(tpl('assist-meta', { text: [t.agent, t.effort, t.cost_usd ? '$' + t.cost_usd.toFixed(3) : ''].filter(Boolean).join(' · ') }));
  });
  if (assist.state?.message) parts.push(tpl('assist-note', { text: assist.state.message }));
  log.replaceChildren(...parts);
  log.scrollTop = log.scrollHeight;
}

async function askAssistant(prompt) {
  if (assist.busy || !prompt.trim()) return;
  assist.busy = true;
  const history = assist.turns.filter((t) => t.reply).slice(-6).map((t) => ({ ask: t.ask, reply: t.reply + (t.proposals?.length ? '\n(Proposed: ' + t.proposals.map((p) => p.summary + (p.done ? ' [applied]' : '')).join('; ') + ')' : '') }));
  const turn = { ask: prompt.trim() };
  assist.turns.push(turn);
  drawAssistant();
  try {
    Object.assign(turn, await post('/api/assistant', { prompt: turn.ask, history }));
  } catch (err) {
    turn.error = err.message;
  }
  assist.busy = false;
  keepTurns();
  drawAssistant();
}

async function applyProposal(ti, pi) {
  const p = assist.turns[ti]?.proposals?.[pi];
  if (!p || p.done) return;
  p.done = true;
  p.result = 'Applying…';
  drawAssistant();
  try {
    p.result = (await post('/api/assistant/apply', { action: p })).message;
  } catch (err) {
    p.result = err.message;
    p.failed = true;
  }
  keepTurns();
  drawAssistant();
  // The page behind follows when it shows what changed.
  if (['channels', 'sources', 'tv-guide'].includes(state.view === 'tv' && !qs('.tv') ? 'tv-guide' : state.view)) { state.lastHash = ''; route(); }
}

qs('[data-assist-open]').onclick = () => (qs('[data-assist]').hidden ? openAssistant() : (qs('[data-assist]').hidden = true));
qs('[data-assist-close]').onclick = () => { qs('[data-assist]').hidden = true; };
qs('[data-assist-clear]').onclick = () => { assist.turns = []; keepTurns(); drawAssistant(); };
qs('[data-assist-form]').onsubmit = (e) => {
  e.preventDefault();
  const ta = e.currentTarget.querySelector('textarea');
  const text = ta.value;
  ta.value = '';
  askAssistant(text);
};
qs('[data-assist-form] textarea').addEventListener('keydown', (e) => {
  if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); qs('[data-assist-form]').requestSubmit(); }
});
qs('[data-assist-log]').addEventListener('click', async (e) => {
  const t = e.target.closest('[data-assist-try]');
  if (t) return askAssistant(t.textContent);
  const a = e.target.closest('[data-apply]');
  if (a) { const [ti, pi] = a.dataset.apply.split(':').map(Number); return applyProposal(ti, pi); }
  const all = e.target.closest('[data-apply-all]');
  if (all) {
    const ti = Number(all.dataset.applyAll);
    for (let pi = 0; pi < assist.turns[ti].proposals.length; pi++) await applyProposal(ti, pi);
  }
});

// region the remote: arrow keys move the highlight

const PICKABLE = 'a[href], button:not([disabled]), select, input, textarea, [tabindex="0"]';
/** Moves focus to the nearest thing in that direction (on screen or just off it in a row); false when there is none. */
function spatial(dir, within = null) {
  const scope = within ?? (qs('[data-modal]').hidden ? document : qs('[data-dialog]'));
  const all = qsa(PICKABLE, scope).filter((x) => x.tabIndex >= 0 && !x.closest('[hidden], .assist') && x.getClientRects().length);
  const cur = document.activeElement;
  if (!all.includes(cur)) {
    const root = scope === document ? main : scope;
    const start = ['.slot.sel', '.rows .card', '.card', '.cat-tile', '.slot', 'a[href]', 'button'].map((q) => all.find((x) => root.contains(x) && x.matches(q))).find(Boolean);
    start?.focus({ preventScroll: true });
    start?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    return !!start;
  }
  const r = cur.getBoundingClientRect();
  const across = dir === 'left' || dir === 'right';
  let best = null, bestScore = Infinity;
  for (const x of all) {
    if (x === cur || x.contains(cur) || cur.contains(x)) continue;
    const c = x.getBoundingClientRect();
    // How far along the way it goes (edge to edge), and how far off to the side.
    const ahead = { right: c.left - r.right, left: r.left - c.right, down: c.top - r.bottom, up: r.top - c.bottom }[dir];
    const centre = across ? (c.left + c.right - r.left - r.right) / 2 : (c.top + c.bottom - r.top - r.bottom) / 2;
    if (ahead < -Math.min(r.width, r.height, c.width, c.height) / 2 || (dir === 'right' || dir === 'down' ? centre <= 1 : centre >= -1)) continue;
    const side = across ? Math.max(0, c.top - r.bottom, r.top - c.bottom) : Math.max(0, c.left - r.right, r.left - c.right);
    if (across && side > 0) continue; // sideways stays in its row: at the end of one, nothing (the guide pages instead)
    const off = across ? Math.abs((c.top + c.bottom - r.top - r.bottom) / 2) : Math.abs((c.left + c.right - r.left - r.right) / 2);
    const score = Math.max(0, ahead) + side * 6 + off * (across ? 0.5 : 0.25);
    if (score < bestScore) { best = x; bestScore = score; }
  }
  if (!best) return false;
  best.focus({ preventScroll: true });
  best.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  return true;
}

document.addEventListener('keydown', (e) => {
  const dir = { ArrowLeft: 'left', ArrowRight: 'right', ArrowUp: 'up', ArrowDown: 'down' }[e.key];
  if (!dir || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
  const a = document.activeElement;
  if (/TEXTAREA|SELECT/.test(a?.tagName || '') || (a?.tagName === 'INPUT' && !/checkbox|radio|button/.test(a.type) && (dir === 'left' || dir === 'right'))) return;
  if (state.view === 'tv' && qs('[data-player]')) return; // the TV's own remote: ↑/↓ change channel
  if (spatial(dir)) { e.preventDefault(); return; }
  if (state.view === 'tv' && (dir === 'left' || dir === 'right') && guidePage(dir === 'right' ? 1 : -1)) e.preventDefault();
});

// endregion

// region routing

// Going back: the pages visited in this app (`trail`), so ← Back (the top bar's, a failed player's, Esc, Backspace, a
// remote's or mouse's back button) returns to where you were, and to Home when there's nowhere before.
const trail = [];
function goBack() {
  if (trail.length > 1) history.back();
  else if ((location.hash || '#/') !== '#/') location.hash = '#/';
}
/** Notes a page in the trail; true when it's a step back (the page before the current one). */
function noteTrail(hash) {
  let back = false;
  if (trail.length > 1 && trail[trail.length - 2] === hash) { trail.pop(); back = true; }
  else if (trail[trail.length - 1] !== hash) trail.push(hash);
  if (trail.length > 100) trail.splice(0, trail.length - 100);
  const b = qs('[data-top] [data-back]');
  if (b) b.hidden = hash === '#/' && trail.length <= 1;
  return back;
}

// Lists kept as they were left (pages already shown with "Show more", where it was scrolled to, the tile picked), so
// going back to one lands right there instead of at the top. Only list pages: players, the guide and the editors are
// drawn fresh. A list visited anew is drawn fresh too.
const KEEP_PAGES = new Set(['s', 'c', 'search', 'live', 'browse', 'shows', 'show', 'youtube']);
const KEEP_MAX = 8;
const kept = new Map();
const pageOf = (hash) => (hash.match(/^#\/([^/]*)/) || [])[1] ?? '';
function keepPage(hash) {
  if (!hash || !KEEP_PAGES.has(pageOf(hash)) || qs('.loading', main) || main.firstElementChild?.matches('.empty')) return;
  const focus = document.activeElement && main.contains(document.activeElement) ? document.activeElement : null;
  kept.delete(hash);
  kept.set(hash, { nodes: [...main.childNodes], scroll: main.scrollTop, focus });
  while (kept.size > KEEP_MAX) kept.delete(kept.keys().next().value);
}
function restorePage(hash) {
  const k = kept.get(hash);
  if (!k) return false;
  kept.delete(hash);
  main.replaceChildren(...k.nodes);
  main.scrollTop = k.scroll;
  if (k.focus?.isConnected) k.focus.focus({ preventScroll: true });
  return true;
}
document.addEventListener('click', (e) => {
  if (e.target.closest('[data-back]')) { e.preventDefault(); goBack(); }
});
document.addEventListener('mouseup', (e) => {
  if (e.button === 3) { e.preventDefault(); goBack(); }
});

async function route() {
  // In TV mode the guide is the cable box's: back on the channel (the last one watched) with the guide over the picture.
  if ((location.hash === '#/tv' || location.hash === '#/tv/') && document.documentElement.classList.contains('tv-mode')) {
    const n = lastChannel();
    if (n) {
      tv.openGuide = true;
      history.replaceState(null, '', '#/tv/' + n);
      if (state.lastHash === location.hash && tv.data) { tv.openGuide = false; return openTvGuide().catch(failed); }
    }
  }
  const hash = location.hash || '#/';
  if (hash === state.lastHash && state.view !== '') return;
  state.lastHash = hash;
  keepPage(state.shown);
  const back = noteTrail(hash);
  state.shown = hash;
  state.seq++;
  stopPlayer();
  stopPlayer = () => {};
  const [, page = '', arg = ''] = hash.match(/^#\/([^/]*)\/?(.*)$/) || [];
  state.view = page === '' ? 'home' : page === 'c' ? 'c-' + arg : page;
  // TV mode stays on from page to page (the whole app is the TV); only the channel page hides the top bar.
  document.documentElement.classList.toggle('on-channel', page === 'tv' && !!arg);
  markNav();
  if (back && restorePage(hash)) { solidTop(); return; }
  kept.delete(hash);
  main.scrollTop = 0;
  loading();
  try {
    if (page === '') await homeView();
    else if (page === 'live') await livePage('/view/live' + (arg ? '/' + encodeURIComponent(decodeURIComponent(arg)) : ''));
    else if (page === 'browse') await draw('/view/categories');
    else if (page === 'tv' && arg) await tvView(Number(arg));
    else if (page === 'tv') await guideView();
    else if (page === 'channels') await channelsView();
    else if (page === 'c') await livePage('/view/category/' + encodeURIComponent(decodeURIComponent(arg)));
    else if (page === 'watch') await watchView(Number(arg));
    else if (page === 'show') await showView(Number(arg));
    else if (page === 'shows') await draw('/view/shows');
    else if (page === 's') await livePage('/view/source/' + Number(arg));
    else if (page === 'search') await searchView(decodeURIComponent(arg));
    else if (page === 'sources') await sourcesView();
    else if (page === 'youtube') await youtubeView(decodeURIComponent(arg));
    else if (page === 'library') await libraryView(Number(arg) || 0);
    else if (page === 'lv') await libraryWatchView(decodeURIComponent(arg));
    else if (page === 'settings') await settingsView();
    else main.replaceChildren(tpl('no-page'));
  } catch (err) {
    failed(err);
  }
  solidTop();
}

window.addEventListener('hashchange', () => { state.lastHash = ''; route(); });
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && !qs('[data-modal]').hidden) { qs('[data-no], [data-skip]', qs('[data-dialog]'))?.click(); return; }
  if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
  const typing = /INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName || '');
  if (e.key === 'Escape' && typing) { document.activeElement.blur(); return; }
  if (e.key === 'BrowserBack' || e.key === 'GoBack' || (!typing && qs('[data-modal]').hidden && (e.key === 'Escape' || e.key === 'Backspace'))) {
    e.preventDefault();
    goBack();
    return;
  }
  if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName || '')) { e.preventDefault(); qs('[data-search] input').focus(); }
  // F = TV mode on any page (the channel page's remote handles its own F); Exit leaves it.
  if (!typing && qs('[data-modal]').hidden && !(state.view === 'tv' && qs('[data-player]'))) {
    if (e.key === 'f' || e.key === 'F') { e.preventDefault(); tvMode(!document.documentElement.classList.contains('tv-mode')); }
    else if (e.key === 'Exit' && document.documentElement.classList.contains('tv-mode')) { e.preventDefault(); tvMode(false); }
    // G / Guide: the guide (in TV mode over the last channel, see `route`).
    else if (e.key === 'Guide' || ((e.key === 'g' || e.key === 'G') && document.documentElement.classList.contains('tv-mode'))) { e.preventDefault(); location.hash = '#/tv'; }
  }
});
qs('[data-top] [data-tvmode-top]').onclick = () => tvMode(!document.documentElement.classList.contains('tv-mode'));

/**
 * The top bar's 18+ button: shows or hides adult content in one click. It appears only once the person has confirmed
 * their age in Settings (turning adult content on there); until then there's nothing to switch.
 */
const adultBtn = qs('[data-top] [data-adult-top]');
function drawAdult(s) {
  adultBtn.hidden = !s.ageConfirmed;
  adultBtn.classList.toggle('on', !!s.adult);
  adultBtn.setAttribute('aria-pressed', String(!!s.adult));
  adultBtn.title = s.adult ? '18+ content is shown: click to hide it' : '18+ content is hidden: click to show it';
  adultBtn.setAttribute('aria-label', '18+ content ' + (s.adult ? 'shown' : 'hidden'));
}
adultBtn.onclick = async () => {
  if (adultBtn.disabled) return;
  const on = !adultBtn.classList.contains('on');
  drawAdult({ ageConfirmed: true, adult: on });
  adultBtn.disabled = true;
  try {
    drawAdult((await post('/api/settings', { adult: on })).settings);
    toast(on ? '18+ content is shown.' : '18+ content is hidden.');
    // Every page drawn so far was drawn with the other setting.
    kept.clear();
    state.lastHash = '';
    route();
  } catch (err) {
    drawAdult({ ageConfirmed: true, adult: !on });
    toast(err.message, true);
  } finally { adultBtn.disabled = false; }
};
get('/api/settings').then((r) => drawAdult(r.settings)).catch(() => {});
window.addEventListener('pagehide', () => stopPlayer());

route();
refreshDue();
setInterval(() => refreshDue(), 15 * 60 * 1000);

// endregion
