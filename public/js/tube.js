// xe-tube's page: home rows, categories, Live TV, the watch page (YouTube / Archive / PeerTube players, <video> with
// hls.js for streams and files), search, a source's own page, Sources and Settings. Everything comes from /api (see
// public/index.php). Routes are in the hash: #/, #/live, #/tv (the guide), #/tv/<number>, #/channels, #/c/<slug>, #/watch/<id>, #/s/<source id>, #/search/<q>,
// #/sources, #/settings. Sources that are due are read again from here, a few at a time (refreshDue).

const qs = (sel, root = document) => root.querySelector(sel);
const qsa = (sel, root = document) => [...root.querySelectorAll(sel)];
const h = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const main = qs('[data-main]');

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
function ago(ts) {
  if (!ts) return '';
  const s = Date.now() / 1000 - ts;
  if (s < 0) return '';
  if (s < 3600) return plural(Math.max(1, Math.round(s / 60)), 'minute', 'minutes') + ' ago';
  if (s < 86400) return plural(Math.round(s / 3600), 'hour', 'hours') + ' ago';
  if (s < 86400 * 30) return plural(Math.round(s / 86400), 'day', 'days') + ' ago';
  const d = new Date(ts * 1000);
  return s < 86400 * 365 ? d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) : String(d.getFullYear());
}
function clock(sec) {
  sec = Math.round(sec);
  if (!sec) return '';
  const hh = Math.floor(sec / 3600), mm = Math.floor((sec % 3600) / 60), ss = sec % 60;
  return (hh ? hh + ':' + String(mm).padStart(2, '0') : mm) + ':' + String(ss).padStart(2, '0');
}

// region app state

const state = { categories: [], settings: null, view: '', lastHash: '' };

async function loadCategories() {
  const d = await get('/api/categories');
  state.categories = d.categories;
  drawCategories();
}

function drawCategories() {
  qs('[data-cats]').innerHTML = state.categories
    .filter((c) => c.count > 0)
    .map((c) => `<a href="#/c/${h(c.slug)}" data-nav-key="c-${h(c.slug)}"><span class="ic">${h(c.icon)}</span> ${h(c.label)}</a>`)
    .join('') || '<span class="small muted" style="padding:6px 10px">Reading your sources…</span>';
  markNav();
}

function markNav() {
  qsa('.side a[data-nav-key]').forEach((a) => a.classList.toggle('on', a.dataset.navKey === state.view));
}

// endregion

// region cards and rows

function thumbHtml(it, big = false) {
  const live = it.type === 'live';
  const logo = live && it.sourceKind === 'm3u';
  const img = it.thumb ? `<img src="${h(it.thumb)}" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">` : '';
  return `<div class="thumb${logo ? ' logo' : ''}">
      <div class="ph">${live ? '📺' : '▶'}</div>${img}
      ${live ? '<span class="badge">LIVE</span>' : ''}
      ${!live && it.duration ? `<span class="dur">${clock(it.duration)}</span>` : ''}
      ${it.progress > 0.02 ? `<span class="bar"><i style="width:${Math.round(it.progress * 100)}%"></i></span>` : ''}
    </div>` + (big ? '' : '');
}

function cardHtml(it) {
  const meta = [it.source, it.type === 'live' ? 'Live now' : ago(it.published)].filter(Boolean).join(' · ');
  return `<a class="card${it.watched && it.progress < 0.05 ? ' watched' : ''}" href="#/watch/${it.id}" title="${h(it.title)}">
      ${thumbHtml(it)}
      <div class="card-title">${h(it.title)}</div>
      <div class="card-meta">${h(meta)}</div>
    </a>`;
}

function miniHtml(it) {
  return `<a class="mini" href="#/watch/${it.id}" title="${h(it.title)}">
      ${thumbHtml(it)}
      <div><div class="card-title">${h(it.title)}</div><div class="card-meta">${h(it.source)}</div><div class="card-meta">${h(it.type === 'live' ? 'Live now' : ago(it.published))}</div></div>
    </a>`;
}

function rowHtml(row) {
  return `<section class="row">
      <div class="row-head"><h2 class="row-title">${row.icon ? h(row.icon) + ' ' : ''}${h(row.title)}</h2>${row.link ? `<a class="more" href="${h(row.link)}">See all ›</a>` : ''}</div>
      <div class="strip-wrap">
        <button type="button" class="scroll-btn left" data-scroll="-1" aria-label="Back">‹</button>
        <div class="strip">${row.items.map(cardHtml).join('')}</div>
        <button type="button" class="scroll-btn right" data-scroll="1" aria-label="More">›</button>
      </div>
    </section>`;
}

main.addEventListener('click', (e) => {
  const b = e.target.closest('[data-scroll]');
  if (!b) return;
  const strip = b.parentElement.querySelector('.strip');
  strip.scrollBy({ left: Number(b.dataset.scroll) * strip.clientWidth * 0.85, behavior: 'smooth' });
});

function loading() {
  main.innerHTML = '<div class="loading"><span class="spinner"></span> Loading…</div>';
}
function failed(err) {
  main.innerHTML = `<div class="empty"><h2>That didn't load</h2><p>${h(err.message)}</p><p><a class="btn" href="#/">Home</a></p></div>`;
}

// endregion

// region views

async function homeView() {
  const d = await get('/api/home');
  state.categories = d.categories;
  state.settings = d.settings;
  drawCategories();
  if (!d.rows.length) {
    main.innerHTML = `<div class="empty"><h2>Getting your channels ready</h2>
      <p>xe-tube is reading your sources for the first time. Rows appear here as they arrive.</p><p><span class="spinner"></span></p></div>`;
    return;
  }
  const hero = d.hero;
  const heroHtml = hero ? `<section class="hero" style="background-image:url('${h(hero.thumb.replace('hqdefault', 'maxresdefault'))}'), url('${h(hero.thumb)}')">
      <div class="hero-body">
        <div class="hero-kicker">${hero.type === 'live' ? '● Live now' : h(catLabel(hero.category))}</div>
        <h1>${h(hero.title)}</h1>
        <div class="meta">${h(hero.source)}${hero.published ? ' · ' + h(ago(hero.published)) : ''}</div>
        <a class="btn primary" href="#/watch/${hero.id}">▶ Play</a>
        <a class="btn" href="#/s/${hero.sourceId}">More from ${h(hero.source)}</a>
      </div>
    </section>` : '';
  main.innerHTML = heroHtml + `<div class="rows">${d.rows.map(rowHtml).join('')}</div>`;
  if (!d.settings.onboarded) onboarding();
}

function catLabel(slug) {
  return state.categories.find((c) => c.slug === slug)?.label || slug;
}

async function categoryView(slug, page = 0) {
  const d = await get(`/api/category/${encodeURIComponent(slug)}?page=${page}`);
  if (page > 0) {
    qs('[data-grid]').insertAdjacentHTML('beforeend', d.items.map(cardHtml).join(''));
    qs('[data-more]').hidden = !d.more;
    qs('[data-more]').dataset.page = page;
    return;
  }
  main.innerHTML = `<div class="page">
      <div class="page-head"><span class="big-ic">${h(d.icon)}</span><h1>${h(d.title)}</h1></div>
      ${d.sources.length > 1 ? `<div class="chips" style="margin-bottom:20px">${d.sources.map((s) => `<a class="chip" href="#/s/${s.id}">${h(s.name)} <span class="muted">${s.count}</span></a>`).join('')}</div>` : ''}
      ${d.live.length ? `<h2 class="row-title" style="margin-bottom:12px">Live channels</h2><div class="grid" style="margin-bottom:30px">${d.live.map(cardHtml).join('')}</div>` : ''}
      ${d.items.length ? `${d.live.length ? '<h2 class="row-title" style="margin-bottom:12px">On demand</h2>' : ''}<div class="grid" data-grid>${d.items.map(cardHtml).join('')}</div>` : (d.live.length ? '' : '<div class="empty">Nothing here yet.</div>')}
      <p style="text-align:center;margin-top:26px"><button type="button" class="btn" data-more data-page="0" ${d.more ? '' : 'hidden'}>Show more</button></p>
    </div>`;
  qs('[data-more]').onclick = (e) => categoryView(slug, Number(e.currentTarget.dataset.page) + 1).catch((err) => toast(err.message, true));
}

async function liveView() {
  const d = await get('/api/live');
  main.innerHTML = `<div class="page">
      <div class="page-head"><h1>Live TV</h1><span class="muted">${plural(d.groups.reduce((n, g) => n + g.items.length, 0), 'channel', 'channels')} on now</span></div>
      ${d.groups.map((g) => `<h2 class="row-title" style="margin:8px 0 12px">${h(g.icon)} ${h(g.title)}</h2><div class="grid" style="margin-bottom:30px">${g.items.map(cardHtml).join('')}</div>`).join('')
        || `<div class="empty"><h2>Nothing live right now</h2><p>Channels that stream around the clock show here (mark a YouTube channel as live in Sources, or add an IPTV playlist).</p></div>`}
    </div>`;
}

async function channelView(id, page = 0) {
  const d = await get(`/api/channel/${id}?page=${page}`);
  if (page > 0) {
    qs('[data-grid]').insertAdjacentHTML('beforeend', d.items.map(cardHtml).join(''));
    qs('[data-more]').hidden = !d.more;
    qs('[data-more]').dataset.page = page;
    return;
  }
  main.innerHTML = `<div class="page">
      <div class="page-head"><h1>${h(d.name)}</h1>${d.category ? `<a class="chip" href="#/c/${h(d.category)}">${h(catLabel(d.category))}</a>` : ''}<span class="grow"></span>
        ${/^https?:/.test(d.address) ? `<button type="button" class="btn small" data-open="${h(d.address)}">Open its site ↗</button>` : ''}</div>
      ${d.items.length ? `<div class="grid" data-grid>${d.items.map(cardHtml).join('')}</div>` : '<div class="empty">Nothing from it yet.</div>'}
      <p style="text-align:center;margin-top:26px"><button type="button" class="btn" data-more data-page="0" ${d.more ? '' : 'hidden'}>Show more</button></p>
    </div>`;
  qs('[data-more]').onclick = (e) => channelView(id, Number(e.currentTarget.dataset.page) + 1).catch((err) => toast(err.message, true));
}

async function searchView(q) {
  const d = await get('/api/search?q=' + encodeURIComponent(q));
  qs('[data-search] input').value = q;
  main.innerHTML = `<div class="page">
      <div class="page-head"><h1>“${h(q)}”</h1><span class="muted">${plural(d.items.length, 'result', 'results')}</span></div>
      ${d.items.length ? `<div class="grid">${d.items.map(cardHtml).join('')}</div>` : '<div class="empty">Nothing matches. Searches look at titles, tags and channel names.</div>'}
    </div>`;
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
  const it = await get('/api/items/' + id);
  const resume = it.mark.length > 0 && it.mark.position > 30 && it.mark.position < it.mark.length * 0.92 ? Math.floor(it.mark.position) : 0;
  const meta = [`<a href="#/s/${it.sourceId}">${h(it.source)}</a>`, `<a href="#/c/${h(it.category)}">${h(catLabel(it.category))}</a>`,
    it.type === 'live' ? '<span class="good-text">● Live</span>' : h(ago(it.published)), it.duration ? h(clock(it.duration)) : ''].filter(Boolean).join(' · ');
  main.innerHTML = `<div class="watch">
      <div>
        <div class="player" data-player></div>
        <h1>${h(it.title)}</h1>
        <div class="meta">${meta}</div>
        <div class="actions" data-actions></div>
        ${it.description ? `<div class="desc" data-desc>${h(it.description)}</div><button type="button" class="link small" data-desc-more hidden>Show more</button>` : ''}
        ${it.similar.length ? `<div class="related-row"><h3 class="row-title" style="margin-bottom:12px">More like this</h3><div class="grid">${it.similar.map(cardHtml).join('')}</div></div>` : ''}
      </div>
      <aside class="side-list">
        ${it.more.length ? `<h3>More from ${h(it.source)}</h3>${it.more.map(miniHtml).join('')}` : ''}
      </aside>
    </div>`;
  const desc = qs('[data-desc]');
  if (desc && desc.scrollHeight > desc.clientHeight + 4) {
    const more = qs('[data-desc-more]');
    more.hidden = false;
    more.onclick = () => { desc.classList.toggle('open'); more.textContent = desc.classList.contains('open') ? 'Show less' : 'Show more'; };
  }
  drawActions(it);
  play(it, resume);
  post(`/api/marks/${it.id}`, { action: 'watch' }).catch(() => {});
}

function externalUrl(it) {
  const p = it.play;
  if (p.kind === 'youtube') return 'https://www.youtube.com/watch?v=' + p.id;
  if (p.kind === 'iframe') return p.url.replace('/embed/', '/details/').replace('/videos/embed/', '/w/');
  if (p.kind === 'hls' || p.kind === 'file') return p.url;
  return '';
}

function drawActions(it) {
  const el = qs('[data-actions]');
  const m = it.mark;
  const ext = externalUrl(it);
  el.innerHTML = `
      <button type="button" class="btn${m.liked === 1 ? ' on' : ''}" data-mark="${m.liked === 1 ? 'clear' : 'like'}" title="More like this on your home page">👍 ${m.liked === 1 ? 'Liked' : 'Like'}</button>
      <button type="button" class="btn${m.liked === -1 ? ' on' : ''}" data-mark="${m.liked === -1 ? 'clear' : 'dislike'}" title="Less like this">👎 ${m.liked === -1 ? 'Not for me' : 'Not for me'}</button>
      <button type="button" class="btn" data-mark="${m.hidden ? 'unhide' : 'hide'}" title="Take it off your rows and searches">${m.hidden ? 'Show it again' : 'Hide'}</button>
      ${ext ? `<button type="button" class="btn" data-open="${h(ext)}">Open in browser ↗</button>` : ''}`;
  qsa('[data-mark]', el).forEach((b) => b.onclick = async () => {
    try {
      it.mark = (await post(`/api/marks/${it.id}`, { action: b.dataset.mark })).mark;
      drawActions(it);
      if (b.dataset.mark === 'hide') toast('Hidden. It won\'t show in your rows or searches.');
    } catch (err) { toast(err.message, true); }
  });
}

document.addEventListener('click', async (e) => {
  const b = e.target.closest('[data-open]');
  if (!b) return;
  e.preventDefault();
  try {
    const r = await post('/api/open', { url: b.dataset.open });
    if (!r.ok) window.open(b.dataset.open, '_blank', 'noopener');
  } catch (err) { toast(err.message, true); }
});

function play(it, resume) {
  stopPlayer();
  stopPlayer = () => {};
  const box = qs('[data-player]');
  const p = it.play;
  if (p.kind === 'youtube' && it.embed === 0) {
    playerMessage(box, 'Its owner doesn\'t let it play outside YouTube (or not where you are).', it);
  } else if (p.kind === 'youtube') {
    const params = new URLSearchParams({ autoplay: '1', rel: '0', modestbranding: '1', playsinline: '1', enablejsapi: '1', origin: location.origin });
    if (resume) params.set('start', String(resume));
    box.innerHTML = `<iframe src="https://www.youtube-nocookie.com/embed/${encodeURIComponent(p.id)}?${params}" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin" title="${h(it.title)}"></iframe>`;
    if (it.type !== 'live') youTubeProgress(box.querySelector('iframe'), it);
    else stopPlayer = youTubeTalk(box.querySelector('iframe'), null, (code) => playerMessage(box, ytBlocked(code), it));
  } else if (p.kind === 'iframe') {
    box.innerHTML = `<iframe src="${h(p.url)}" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen title="${h(it.title)}"></iframe>`;
  } else {
    box.innerHTML = '<video controls autoplay playsinline></video>';
    const v = box.querySelector('video');
    const src = p.kind === 'local' ? '/media/' + it.id : p.url;
    if (p.kind === 'hls' && !v.canPlayType('application/vnd.apple.mpegurl')) {
      loadHls().then((Hls) => {
        if (!Hls.isSupported()) { v.src = src; return; }
        const hls = new Hls({ maxBufferLength: 30 });
        hls.loadSource(src);
        hls.attachMedia(v);
        hls.on(Hls.Events.ERROR, (_, data) => { if (data.fatal) playerMessage(box, 'This stream isn\'t playing. It may be off the air, or only work in its own region.', it); });
        stopPlayer = () => hls.destroy();
      }).catch(() => playerMessage(box, 'The stream player couldn\'t load.', it));
    } else {
      v.src = src;
      v.addEventListener('error', () => playerMessage(box, 'This video can\'t be played here.', it));
    }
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

function playerMessage(box, text, it) {
  const ext = externalUrl(it);
  box.innerHTML = `<div class="ph-msg"><div><p>${h(text)}</p>${ext ? `<button type="button" class="btn" data-open="${h(ext)}">Open in browser ↗</button>` : ''}</div></div>`;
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
function youTubeTalk(frame, onInfo, onError) {
  const onMessage = (e) => {
    if (e.source !== frame.contentWindow || typeof e.data !== 'string') return;
    let m;
    try { m = JSON.parse(e.data); } catch { return; }
    if (m?.event === 'onError') onError?.(Number(m.info));
    else if (m?.info && typeof m.info === 'object') onInfo?.(m.info);
  };
  window.addEventListener('message', onMessage);
  const say = (o) => frame.contentWindow?.postMessage(JSON.stringify({ ...o, id: 'xt', channel: 'widget' }), '*');
  const listen = () => { say({ event: 'listening' }); say({ event: 'command', func: 'addEventListener', args: ['onError'] }); };
  frame.addEventListener('load', () => { listen(); setTimeout(listen, 1500); });
  return () => window.removeEventListener('message', onMessage);
}

const ytBlocked = (code) => code === 101 || code === 150 || code === 100
  ? 'Its owner doesn\'t let it play outside YouTube (or not where you are).' : 'YouTube can\'t play it here.';

// YouTube's embedded player says where it is (postMessage "infoDelivery") once asked to ("listening"); saved every 15 s.
function youTubeProgress(frame, it) {
  let pos = 0, len = 0, saved = 0;
  const stop = youTubeTalk(frame, (info) => {
    if (typeof info.currentTime === 'number') pos = info.currentTime;
    if (typeof info.duration === 'number' && info.duration > 0) len = info.duration;
    if (len && Date.now() - saved > 15000) { saved = Date.now(); post(`/api/progress/${it.id}`, { position: pos, length: len }).catch(() => {}); }
  }, (code) => {
    post(`/api/items/${it.id}/unplayable`).catch(() => {});
    playerMessage(frame.parentElement, ytBlocked(code), it);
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

const tv = { skew: 0, last: null, number: null, digits: '', digitTimer: 0, osdTimer: 0, data: null };
const serverNow = () => Date.now() / 1000 + tv.skew;
const hm = (ts) => new Date(ts * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

async function guideView(from = null) {
  const d = await get('/api/tv?hours=3' + (from ? `&from=${from}` : ''));
  tv.skew = d.now - Date.now() / 1000;
  const span = d.to - d.from;
  const pct = (t) => Math.max(0, Math.min(100, (t - d.from) / span * 100));
  const ticks = [];
  for (let t = d.from; t < d.to; t += 1800) ticks.push(t);
  const now = serverNow();
  const blocks = (c) => {
    if (c.live) {
      return `<a class="slot live" href="#/tv/${c.number}" style="left:0;width:100%"><b><span class="live-dot"></span> ${h(c.live.title)}</b><span>Live</span></a>`;
    }
    if (!c.slots.length) return '<span class="slot empty-slot" style="left:0;width:100%"><span>Nothing to show yet</span></span>';
    // Short videos one after another (each too narrow to read) are drawn as one block.
    const groups = [];
    for (const sl of c.slots) {
      const narrow = pct(sl.endsAt) - pct(sl.startsAt) < 4.5;
      const g = groups[groups.length - 1];
      if (narrow && g?.narrow && g.endsAt === sl.startsAt) { g.items.push(sl); g.endsAt = sl.endsAt; }
      else groups.push({ narrow, startsAt: sl.startsAt, endsAt: sl.endsAt, items: [sl] });
    }
    return groups.map((g) => {
      if (g.items.length === 1) return slotHtml(g.items[0], c);
      const on = g.startsAt <= now && now < g.endsAt;
      return `<a class="slot clips${on ? ' on' : ''}${g.endsAt <= now ? ' past' : ''}" href="#/tv/${c.number}" style="left:${pct(g.startsAt)}%;width:${pct(g.endsAt) - pct(g.startsAt)}%"
        title="${h(g.items.map((x) => hm(x.startsAt) + '  ' + x.title).join('\n'))}"><b>${g.items.length} short videos</b><span>${hm(g.startsAt)}</span></a>`;
    }).join('');
  };
  const slotHtml = (sl, c) => {
    const on = sl.startsAt <= now && now < sl.endsAt;
    return `<a class="slot${on ? ' on' : ''}${sl.endsAt <= now ? ' past' : ''}" href="#/tv/${c.number}" style="left:${pct(sl.startsAt)}%;width:${pct(sl.endsAt) - pct(sl.startsAt)}%"
      title="${h(sl.title)} · ${hm(sl.startsAt)}–${hm(sl.endsAt)}"><b>${h(sl.title)}</b><span>${hm(sl.startsAt)}${sl.duration ? ' · ' + h(clock(sl.length)) : ''}</span></a>`;
  };
  main.innerHTML = `<div class="page guide-page">
      <div class="page-head"><h1>TV guide</h1><span class="muted">${plural(d.channels.length, 'channel', 'channels')}</span><span class="grow"></span>
        <button type="button" class="btn small" data-shift="-1">◀ Earlier</button>
        <button type="button" class="btn small" data-shift="0">Now</button>
        <button type="button" class="btn small" data-shift="1">Later ▶</button>
        <a class="btn small" href="#/channels">Channels</a></div>
      ${d.channels.length ? `<div class="guide" data-guide>
        <div class="guide-row guide-times"><div class="guide-ch muted small">${new Date(d.from * 1000).toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' })}</div>
          <div class="guide-track">${ticks.map((t) => `<span class="tick" style="left:${pct(t)}%">${hm(t)}</span>`).join('')}</div></div>
        ${d.channels.map((c) => `<div class="guide-row"><a class="guide-ch" href="#/tv/${c.number}"><span class="num">${c.number}</span><span class="ic">${h(c.icon)}</span><span class="nm">${h(c.name)}</span></a>
          <div class="guide-track">${blocks(c)}</div></div>`).join('')}
        <div class="guide-now" data-now hidden></div>
      </div>` : '<div class="empty"><h2>No channels yet</h2><p>Every source becomes a channel once it has been read.</p></div>'}
    </div>`;
  const line = qs('[data-now]');
  const place = () => {
    const t = serverNow();
    if (!line) return;
    line.hidden = t < d.from || t >= d.to;
    line.style.setProperty('--at', ((t - d.from) / span).toFixed(4));
  };
  place();
  const timer = setInterval(place, 30000);
  stopPlayer = () => clearInterval(timer);
  qsa('[data-shift]').forEach((b) => b.onclick = () => {
    const n = Number(b.dataset.shift);
    guideView(n === 0 ? null : d.from + n * 3 * 3600).catch(failed);
  });
}

async function tvView(number) {
  main.innerHTML = `<div class="tv">
      <div class="tv-screen"><div class="player" data-player></div><div class="osd" data-osd hidden></div></div>
      <div class="tv-bar" data-tv-bar></div>
      <div class="tv-later" data-tv-later></div>
    </div>`;
  await tune(number);
}

// Tunes to a channel (the hash follows without a new page) and starts what's on.
async function tune(number) {
  let d;
  try {
    d = await get('/api/tv/' + number);
  } catch (err) {
    osd(`<div class="osd-num">${h(String(number))}</div><div>${h(err.message)}</div>`);
    tv.digits = '';
    return;
  }
  tv.skew = d.serverTime - Date.now() / 1000;
  if (tv.number !== null && tv.number !== d.channel.number) tv.last = tv.number;
  tv.number = d.channel.number;
  tv.data = d;
  if (location.hash !== '#/tv/' + tv.number) {
    history.replaceState(null, '', '#/tv/' + tv.number);
    state.lastHash = location.hash;
  }
  runChannel(d);
  osdInfo(d);
}

function osd(html, ms = 4000) {
  const el = qs('[data-osd]');
  if (!el) return;
  el.innerHTML = html;
  el.hidden = false;
  clearTimeout(tv.osdTimer);
  tv.osdTimer = setTimeout(() => { el.hidden = true; }, ms);
}

function osdInfo(d) {
  const c = d.channel;
  const now = d.live ? `<span class="good-text">● Live</span> ${h(d.live.title)}` : d.now ? `${h(d.now.title)} <span class="muted">${hm(d.now.startsAt)}–${hm(d.now.endsAt)}</span>` : '<span class="muted">Between programmes</span>';
  const next = !d.live && d.next[0] ? `<div class="muted small">Next: ${h(d.next[0].title)} at ${hm(d.next[0].startsAt)}</div>` : '';
  osd(`<div class="osd-num">${c.number}</div><div><div class="osd-name">${h(c.icon)} ${h(c.name)}</div><div>${now}</div>${next}</div>`);
}

// Plays what the channel has on now, keeps it to the clock, and moves on when its slot is over.
function runChannel(d) {
  stopPlayer();
  stopPlayer = () => {};
  const box = qs('[data-player]');
  if (!box) return;
  drawTvBar(d);
  if (d.live) {
    play({ ...d.live, type: 'live' }, 0);
    return;
  }
  const slot = d.now;
  const upcoming = slot ? d.next[0] : d.next[0];
  let ctl = null;
  let breakShown = false;
  const showBreak = () => {
    if (breakShown) return;
    breakShown = true;
    ctl?.stop();
    ctl = null;
    bumper(box, d.channel, upcoming);
  };
  if (!slot) {
    if (!upcoming) { box.innerHTML = '<div class="ph-msg"><p>Nothing is planned on this channel. Its source may have nothing that can be played here.</p></div>'; return; }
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
  stopPlayer = () => { clearInterval(timer); ctl?.stop(); };
}

function bumper(box, channel, next) {
  box.innerHTML = `<div class="bumper">${next?.thumb ? `<img src="${h(next.thumb)}" alt="" loading="lazy">` : ''}
      <div class="bumper-body"><div class="hero-kicker">${h(channel.name)} · up next</div>
        <h2>${h(next?.title ?? 'More soon')}</h2><p data-count class="muted"></p></div></div>`;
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
    const params = new URLSearchParams({ autoplay: '1', rel: '0', modestbranding: '1', playsinline: '1', enablejsapi: '1', origin: location.origin, start: String(start) });
    box.innerHTML = `<iframe src="https://www.youtube-nocookie.com/embed/${encodeURIComponent(p.id)}?${params}" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin" title="${h(slot.title)}"></iframe>`;
    const frame = box.querySelector('iframe');
    const send = (func, args = []) => frame.contentWindow?.postMessage(JSON.stringify({ event: 'command', func, args, id: 'xt', channel: 'widget' }), '*');
    const stop = youTubeTalk(frame, (info) => {
      if (typeof info.currentTime === 'number') s.pos = info.currentTime;
      if (typeof info.duration === 'number' && info.duration > 0) s.len = info.duration;
      if (typeof info.playerState === 'number') { s.playing = info.playerState === 1 || info.playerState === 3; s.ended = info.playerState === 0; }
      if (s.len && Date.now() - s.saved > 30000) { s.saved = Date.now(); save(); }
    }, (code) => {
      // It won't play here: xe-tube takes it off the schedule, and the channel carries on with what replaced it.
      stop();
      s.failed = true;
      box.innerHTML = `<div class="ph-msg"><p>${h(ytBlocked(code))} Finding what's on instead…</p></div>`;
      post(`/api/items/${slot.id}/unplayable`).catch(() => {}).finally(() => setTimeout(() => { if (tv.number === d.channel.number && qs('[data-player]') === box) tune(d.channel.number); }, 1500));
    });
    return { pos: () => s.pos, playing: () => s.playing, ended: () => s.ended, seek: (t) => send('seekTo', [t, true]),
      stop: () => { stop(); save(); } };
  }
  if (p.kind === 'iframe') {
    // PeerTube's embed takes a start; the Archive's doesn't (those play from their MP4 when they have one).
    const url = /\/videos\/embed\//.test(p.url) ? p.url + (p.url.includes('?') ? '&' : '?') + 'start=' + start + '&autoplay=1' : p.url;
    box.innerHTML = `<iframe src="${h(url)}" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen title="${h(slot.title)}"></iframe>`;
    if (!/\/videos\/embed\//.test(p.url)) tvNote('This one plays from its beginning: its player can\'t start part-way through.');
    return { pos: () => null, playing: () => false, ended: () => false, seek: () => {}, stop: () => {} };
  }
  box.innerHTML = '<video autoplay playsinline controls></video>';
  const v = box.querySelector('video');
  const src = p.kind === 'local' ? '/media/' + slot.id : p.url;
  let hls = null;
  const fail = () => {
    if (p.fallback) { tvNote('Its file didn\'t play, so this is the Archive\'s own player, from the beginning.'); box.innerHTML = `<iframe src="${h(p.fallback.url)}" allow="autoplay; fullscreen" allowfullscreen title="${h(slot.title)}"></iframe>`; }
    else box.innerHTML = '<div class="ph-msg"><p>This programme can\'t be played here. The next one starts on time.</p></div>';
  };
  if (p.kind === 'hls' && !v.canPlayType('application/vnd.apple.mpegurl')) {
    loadHls().then((Hls) => {
      if (!Hls.isSupported()) { v.src = src; return; }
      hls = new Hls({ maxBufferLength: 30 });
      hls.loadSource(src);
      hls.attachMedia(v);
      hls.on(Hls.Events.ERROR, (_, x) => { if (x.fatal) fail(); });
    }).catch(fail);
  } else {
    v.src = src;
    v.addEventListener('error', fail);
  }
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
    stop: () => { save(); hls?.destroy(); v.removeAttribute('src'); v.load(); } };
}

function tvNote(text) {
  const el = qs('[data-tv-note]');
  if (el) { el.textContent = text; el.hidden = false; }
}

function drawTvBar(d) {
  const bar = qs('[data-tv-bar]');
  if (!bar) return;
  const c = d.channel;
  const it = d.live || d.now;
  bar.innerHTML = `<div class="tv-ch"><span class="num">${c.number}</span><div><div class="osd-name">${h(c.icon)} ${h(c.name)}</div>
        <div class="muted small">${d.live ? '<span class="good-text">● Live</span>' : d.now ? `${hm(d.now.startsAt)}–${hm(d.now.endsAt)}` : 'Between programmes'}</div></div></div>
      <div class="tv-now">${it ? `<a href="#/watch/${it.id}" class="tv-title" title="Watch it from the start">${h(it.title)}</a>` : '<span class="muted">Up next soon</span>'}
        ${d.now ? '<div class="tv-prog"><span data-tv-prog></span></div>' : ''}
        <div class="small muted" data-tv-drift></div><div class="small muted" data-tv-note hidden></div></div>
      <div class="tv-btns">
        <button type="button" class="btn small" data-ch="${d.prevChannel ?? d.prev}" title="Channel down (↓)">▼</button>
        <button type="button" class="btn small" data-ch="${d.nextChannel}" title="Channel up (↑)">▲</button>
        <a class="btn small" href="#/tv" title="Guide (G)">Guide</a></div>`;
  qsa('[data-ch]', bar).forEach((b) => b.onclick = () => tune(Number(b.dataset.ch)));
  const later = qs('[data-tv-later]');
  if (later) later.innerHTML = d.live || !d.next.length ? '' : `<h2 class="row-title">Later on ${h(c.name)}</h2>
      <div class="later-list">${d.next.map((n) => `<a class="later" href="#/watch/${n.id}"><span class="t">${hm(n.startsAt)}</span><span class="nm">${h(n.title)}</span><span class="muted small">${h(clock(n.length))}</span></a>`).join('')}</div>`;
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

// The remote: ↑/↓ (or PageUp/PageDown) change channel, digits + Enter (or a pause) tune, Backspace = the last one,
// G = the guide, I = what's on.
document.addEventListener('keydown', (e) => {
  if (state.view !== 'tv' || !qs('[data-player]') || /INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName || '') || !qs('[data-modal]').hidden) return;
  const d = tv.data;
  if (!d) return;
  const k = e.key;
  if (k === 'ArrowUp' || k === 'PageUp') { e.preventDefault(); tune(d.nextChannel); }
  else if (k === 'ArrowDown' || k === 'PageDown') { e.preventDefault(); tune(d.prev); }
  else if (/^[0-9]$/.test(k)) {
    tv.digits = (tv.digits + k).slice(-4);
    osd(`<div class="osd-num">${h(tv.digits)}<span class="blink">_</span></div>`, 2500);
    clearTimeout(tv.digitTimer);
    tv.digitTimer = setTimeout(() => { const n = Number(tv.digits); tv.digits = ''; if (n) tune(n); }, 1500);
  } else if (k === 'Enter' && tv.digits) { clearTimeout(tv.digitTimer); const n = Number(tv.digits); tv.digits = ''; if (n) tune(n); }
  else if (k === 'Backspace' && tv.last !== null) { e.preventDefault(); tune(tv.last); }
  else if (k === 'g' || k === 'G') location.hash = '#/tv';
  else if (k === 'i' || k === 'I') osdInfo(d);
});

// The channels page: numbers, names, on/off, and mixes of your own (sources, categories, words).
async function channelsView() {
  const d = await get('/api/tv/channels');
  const kindLabel = (c) => c.kind === 'mix' ? (c.madeBy === 'agent' ? 'Mix (assistant)' : 'Mix') : c.kind === 'live' ? 'Live stream' : 'Source';
  main.innerHTML = `<div class="page" style="max-width:1000px">
      <div class="page-head"><h1>Channels</h1><span class="muted">${plural(d.channels.length, 'channel', 'channels')}</span><span class="grow"></span>
        <button type="button" class="btn accent" data-new>New channel</button><a class="btn" href="#/tv">Guide</a></div>
      <p class="muted small">Every source is a channel. A channel of your own mixes sources, categories or words. Change a number and the
        channel that had it takes the old one.</p>
      <div class="table-wrap"><table class="list"><thead><tr><th style="width:80px">No.</th><th>Name</th><th>Kind</th><th>On the TV</th><th></th></tr></thead><tbody>
        ${d.channels.map((c) => `<tr data-id="${c.id}"><td><input type="number" min="1" max="9999" value="${c.number}" class="num-in" data-number></td>
          <td>${h(c.icon)} ${h(c.name)}${c.kind === 'mix' ? `<div class="small muted">${h(mixSummary(c.rules, d))}</div>` : c.source ? `<div class="small muted">${h(c.source)}</div>` : ''}</td>
          <td class="kind">${kindLabel(c)}</td>
          <td><button type="button" class="btn small${c.off ? '' : ' on'}" data-toggle>${c.off ? 'Off' : 'On'}</button></td>
          <td style="text-align:right;white-space:nowrap"><a class="btn small" href="#/tv/${c.number}">Watch</a> <button type="button" class="btn small" data-edit>Edit</button>
            ${c.kind === 'mix' ? '<button type="button" class="btn small danger" data-remove>Remove</button>' : ''}</td></tr>`).join('')}
      </tbody></table></div>
    </div>`;
  const byId = (el) => d.channels.find((c) => c.id === Number(el.closest('[data-id]').dataset.id));
  const save = async (c, f, note) => {
    try { await post(`/api/tv/channels/${c.id}`, f); if (note) toast(note); channelsView(); } catch (err) { toast(err.message, true); channelsView(); }
  };
  qsa('[data-number]').forEach((i) => i.onchange = () => save(byId(i), { number: Number(i.value) }, 'Renumbered.'));
  qsa('[data-toggle]').forEach((b) => b.onclick = () => { const c = byId(b); save(c, { enabled: c.off }); });
  qsa('[data-edit]').forEach((b) => b.onclick = () => channelForm(d, byId(b)));
  qsa('[data-remove]').forEach((b) => b.onclick = async () => {
    const c = byId(b);
    if (!await confirmBox(`Remove ${c.name}?`, 'The channel and its schedule go. Its programmes stay.', 'Remove')) return;
    try { await post(`/api/tv/channels/${c.id}/remove`); channelsView(); } catch (err) { toast(err.message, true); }
  });
  qs('[data-new]').onclick = () => channelForm(d, null);
}

function mixSummary(r, d) {
  const parts = [];
  if (r.sources?.length) parts.push(r.sources.map((id) => d.sources.find((s) => s.id === id)?.name ?? '?').join(', '));
  if (r.categories?.length) parts.push(r.categories.map(catLabel).join(', '));
  if (r.words?.length) parts.push('“' + r.words.join('”, “') + '”');
  return parts.join(' · ') + ' · ' + (d.orders[r.order] ?? r.order);
}

function channelForm(d, c) {
  const mix = !c || c.kind === 'mix';
  const r = c?.rules ?? { sources: [], categories: [], words: [], order: 'shuffle' };
  const box = dialog(`<h2>${c ? 'Edit ' + h(c.name) : 'New channel'}</h2>
      <div class="form-grid"><label class="field">Name<input data-f-name value="${h(c?.name ?? '')}" maxlength="120"></label>
        <label class="field">Number<input type="number" min="0" max="9999" data-f-number value="${c?.number ?? ''}" placeholder="Next free"></label>
        <label class="field">Order<select data-f-order>${Object.entries(d.orders).filter(([k]) => mix || k !== 'shuffle' || true).map(([k, v]) => `<option value="${k}" ${k === (r.order ?? (mix ? 'shuffle' : 'source')) ? 'selected' : ''}>${h(v)}</option>`).join('')}</select></label></div>
      ${mix ? `<p class="muted small">It shows what any of the sources or categories offer; words (if any) narrow that to titles, tags or descriptions with one of them.</p>
      <h3 class="small">Categories</h3><div class="chips" data-f-cats>${d.categories.map((x) => `<button type="button" class="chip${r.categories.includes(x.slug) ? ' on' : ''}" data-slug="${h(x.slug)}">${h(x.icon)} ${h(x.label)}</button>`).join('')}</div>
      <h3 class="small">Sources</h3><div class="pick-list" data-f-sources>${d.sources.map((x) => `<label class="check"><input type="checkbox" value="${x.id}" ${r.sources.includes(x.id) ? 'checked' : ''}> ${h(x.name)}</label>`).join('')}</div>
      <label class="field" style="margin-top:12px">Words<input data-f-words value="${h(r.words.join(', '))}" placeholder="e.g. western, cowboy"></label>` : ''}
      <footer><button type="button" class="btn" data-no>Cancel</button><button type="button" class="btn accent" data-yes>${c ? 'Save' : 'Make it'}</button></footer>`, true);
  if (mix) box.box.querySelector('[data-f-cats]').onclick = (e) => e.target.closest('.chip')?.classList.toggle('on');
  box.box.querySelector('[data-no]').onclick = box.close;
  box.box.querySelector('[data-yes]').onclick = async () => {
    const f = { name: box.box.querySelector('[data-f-name]').value, order: box.box.querySelector('[data-f-order]').value };
    const n = Number(box.box.querySelector('[data-f-number]').value);
    if (n) f.number = n;
    if (mix) {
      f.categories = qsa('[data-f-cats] .on', box.box).map((x) => x.dataset.slug);
      f.sources = qsa('[data-f-sources] input:checked', box.box).map((x) => Number(x.value));
      f.words = box.box.querySelector('[data-f-words]').value.split(',').map((w) => w.trim()).filter(Boolean);
    }
    try {
      await post(c ? `/api/tv/channels/${c.id}` : '/api/tv/channels/add', f);
      box.close();
      toast(c ? 'Saved. Its schedule starts again.' : 'Made. It\'s on the TV.');
      channelsView();
    } catch (err) { toast(err.message, true); }
  };
}

// endregion

// region sources

async function sourcesView() {
  const d = await get('/api/sources');
  const catOptions = (sel) => `<option value="" ${sel === '' ? 'selected' : ''}>Sort each video</option>` +
    d.categories.map((c) => `<option value="${h(c.slug)}" ${sel === c.slug ? 'selected' : ''}>${h(c.icon)} ${h(c.label)}</option>`).join('');
  const row = (s) => `<tr class="${s.enabled ? '' : 'off'}" data-id="${s.id}" data-text="${h((s.name + ' ' + s.kindLabel + ' ' + s.address).toLowerCase())}">
      <td><input type="checkbox" data-f="enabled" ${s.enabled ? 'checked' : ''} title="On"></td>
      <td class="name"><a href="#/s/${s.id}">${h(s.name)}</a><div class="kind">${h(s.kindLabel)}${s.builtin ? ' · default lineup' : ''}</div>
        ${s.error ? `<div class="err">${h(s.error)}</div>` : ''}${s.onlyOnSite ? '<div class="small muted">YouTube won\'t play its videos in other apps: they\'re left off the TV.</div>' : ''}</td>
      <td><select data-f="category">${catOptions(s.category)}</select></td>
      <td>${s.kind === 'youtube' && s.config.channel ? `<label class="field check small"><input type="checkbox" data-f="live" ${s.live ? 'checked' : ''}> Live</label>` : ''}</td>
      <td><label class="field check small" title="Hidden unless adult content is on"><input type="checkbox" data-f="adult" ${s.adult ? 'checked' : ''}> 18+</label></td>
      <td class="small muted">${plural(s.items, 'item', 'items')}<br>${s.refreshedAt ? 'read ' + h(ago(s.refreshedAt)) : 'not read yet'}</td>
      <td style="white-space:nowrap"><button type="button" class="btn small" data-refresh title="Read it again">↻</button>
        <button type="button" class="btn small danger" data-remove title="Remove">✕</button></td>
    </tr>`;
  main.innerHTML = `<div class="page">
      <div class="page-head"><h1>Sources</h1><span class="muted">${plural(d.sources.length, 'source', 'sources')}${d.hiddenAdult ? ` · ${d.hiddenAdult} adult hidden` : ''}</span></div>
      <form class="panel" data-add>
        <h2>Add a source</h2>
        <p class="muted small">Anything you have the right to watch: channels, collections, playlists and feeds, or video files on this computer.</p>
        <div class="form-grid">
          <label class="field">Kind <select name="kind" data-kind>${d.kinds.map((k) => `<option value="${h(k.kind)}">${h(k.label)}</option>`).join('')}</select></label>
          <label class="field wide"><span data-input-label></span>
            <span class="input-row"><input name="input" required autocomplete="off" spellcheck="false"><button type="button" class="btn" data-pick hidden>Choose…</button></span>
            <span class="help" data-about></span></label>
          <label class="field">Name <input name="name" placeholder="Its own name" maxlength="120"></label>
          <label class="field">Category <select name="category">${catOptions('')}</select></label>
          <label class="field" data-only="archive">Order <select name="sort"><option value="popular">Most watched</option><option value="newest">Newest</option></select></label>
          <label class="field" data-only="peertube">Search on the site <input name="search" placeholder="Optional"></label>
          <label class="field check" data-only="youtube"><input type="checkbox" name="live"> Live channel (streams around the clock)</label>
          <label class="field check"><input type="checkbox" name="adult"> Adult content (18+)</label>
        </div>
        <div class="form-foot"><button type="submit" class="btn accent">Add and read it</button><span class="small" data-add-msg></span></div>
      </form>
      <div class="toolbar">
        <input type="search" placeholder="Filter sources" data-filter>
        <span style="flex:1"></span>
        <button type="button" class="btn small" data-refresh-all>↻ Read all again</button>
        <button type="button" class="btn small" data-restore title="Put back default sources you removed">Restore the default lineup</button>
      </div>
      <div class="panel table-wrap" style="padding:6px 10px">
        <table class="list"><thead><tr><th></th><th>Source</th><th>Category</th><th></th><th></th><th>Items</th><th></th></tr></thead>
          <tbody data-rows>${d.sources.map(row).join('')}</tbody></table>
      </div>
    </div>`;

  const form = qs('[data-add]');
  const kindInfo = () => {
    const k = d.kinds.find((x) => x.kind === form.kind.value);
    qs('[data-input-label]').textContent = k.input;
    qs('[data-about]').textContent = k.about;
    qsa('[data-only]', form).forEach((el) => { el.hidden = el.dataset.only !== k.kind; });
    qs('[data-pick]').hidden = !(k.kind === 'folder' && d.canPickFolder);
  };
  form.kind.onchange = kindInfo;
  kindInfo();
  qs('[data-pick]').onclick = async () => {
    try {
      const r = await post('/api/pick-folder');
      if (r.path) form.input.value = r.path;
    } catch (err) { toast(err.message, true); }
  };
  form.onsubmit = async (e) => {
    e.preventDefault();
    const btn = form.querySelector('[type=submit]');
    const msg = qs('[data-add-msg]');
    btn.disabled = true;
    msg.className = 'small muted';
    msg.innerHTML = '<span class="spinner"></span> Reading it…';
    const f = Object.fromEntries(new FormData(form));
    try {
      const r = await post('/api/sources/add', { ...f, live: !!f.live, adult: !!f.adult });
      if (r.source.error) toast(`Added ${r.source.name}, but: ${r.source.error}`, true);
      else toast(`Added ${r.source.name}: ${plural(r.source.items, 'item', 'items')}.`);
      await loadCategories();
      sourcesView();
    } catch (err) {
      msg.className = 'small bad-text';
      msg.textContent = err.message;
      btn.disabled = false;
    }
  };

  qs('[data-filter]').oninput = (e) => {
    const q = e.target.value.trim().toLowerCase();
    qsa('[data-rows] tr').forEach((tr) => { tr.hidden = q !== '' && !tr.dataset.text.includes(q); });
  };
  qs('[data-rows]').addEventListener('change', async (e) => {
    const el = e.target.closest('[data-f]');
    if (!el) return;
    const tr = el.closest('tr');
    const value = el.type === 'checkbox' ? el.checked : el.value;
    try {
      const r = await post(`/api/sources/${tr.dataset.id}`, { [el.dataset.f]: value });
      tr.outerHTML = row(r.source);
      loadCategories();
      if (el.dataset.f === 'adult' && value && !state.settings?.adult) toast(`${r.source.name} is now hidden: turn adult content on in Settings to see it.`);
    } catch (err) { toast(err.message, true); el.type === 'checkbox' ? (el.checked = !value) : null; }
  });
  qs('[data-rows]').addEventListener('click', async (e) => {
    const tr = e.target.closest('tr');
    if (!tr) return;
    if (e.target.closest('[data-refresh]')) {
      const b = e.target.closest('[data-refresh]');
      b.innerHTML = '<span class="spinner"></span>';
      try {
        const r = await post(`/api/sources/${tr.dataset.id}/refresh`);
        tr.outerHTML = row(r.source);
        r.source.error ? toast(r.source.error, true) : toast(`${r.source.name}: ${plural(r.source.items, 'item', 'items')}.`);
        loadCategories();
      } catch (err) { toast(err.message, true); b.textContent = '↻'; }
    } else if (e.target.closest('[data-remove]')) {
      const name = tr.querySelector('.name a').textContent;
      if (!await confirmBox(`Remove ${name}?`, 'Its videos leave your rows. A default source can be put back with “Restore the default lineup”.', 'Remove')) return;
      try {
        await post(`/api/sources/${tr.dataset.id}/remove`);
        tr.remove();
        loadCategories();
      } catch (err) { toast(err.message, true); }
    }
  });
  qs('[data-restore]').onclick = async () => {
    try {
      const r = await post('/api/sources/restore');
      toast(r.added ? `Put back ${plural(r.added, 'source', 'sources')}.` : 'Every default source is already there.');
      if (r.added) { sourcesView(); refreshDue(); }
    } catch (err) { toast(err.message, true); }
  };
  qs('[data-refresh-all]').onclick = () => refreshDue(true);
}

// endregion

// region settings

async function settingsView() {
  const d = await get('/api/settings');
  const s = d.settings;
  state.settings = s;
  const cats = d.categories.filter((c) => c.slug !== 'adult' || s.adult);
  main.innerHTML = `<div class="page" style="max-width:900px">
      <div class="page-head"><h1>Settings</h1></div>
      <section class="panel">
        <h2>What you like</h2>
        <p class="muted small">Picked categories come first on your home page and in “For you”. What you watch, like and hide counts too.</p>
        <div class="chips" data-favs>${cats.filter((c) => c.slug !== 'adult').map((c) => `<button type="button" class="chip${s.favorites.includes(c.slug) ? ' on' : ''}" data-slug="${h(c.slug)}">${h(c.icon)} ${h(c.label)}</button>`).join('')}</div>
      </section>
      <section class="panel">
        <h2>Categories on the home page</h2>
        <p class="muted small">A hidden category has no row on the home page; it stays in the side bar.</p>
        <div class="chips" data-hidden>${cats.map((c) => `<button type="button" class="chip${s.hiddenCategories.includes(c.slug) ? '' : ' on'}" data-slug="${h(c.slug)}">${h(c.icon)} ${h(c.label)}</button>`).join('')}</div>
      </section>
      <section class="panel">
        <h2>Keeping up to date</h2>
        <div class="switch-row"><div class="grow">Read sources again every<div class="small muted">While xe-tube is open. Each source is read on its own; nothing is downloaded but the lists.</div></div>
          <select data-refresh-hours>${s.refreshChoices.map((n) => `<option value="${n}" ${n === s.refreshHours ? 'selected' : ''}>${plural(n, 'hour', 'hours')}</option>`).join('')}</select></div>
      </section>
      <section class="panel">
        <h2>TV</h2>
        <div class="switch-row"><div class="grow">Plan schedules ahead for<div class="small muted">Each channel's schedule is made on this computer and topped up as it runs out.</div></div>
          <select data-tv-hours>${s.tvHoursChoices.map((n) => `<option value="${n}" ${n === s.tvHours ? 'selected' : ''}>${n >= 48 ? plural(n / 24, 'day', 'days') : plural(n, 'hour', 'hours')}</option>`).join('')}</select></div>
        <div class="switch-row"><div class="grow">Room for ads<div class="small muted">Added after each programme, per hour of it. An ad YouTube plays takes from this break, so the next programme still starts on time.</div></div>
          <select data-tv-ads>${s.tvAdsChoices.map((n) => `<option value="${n}" ${n === s.tvAds ? 'selected' : ''}>${n ? n + ' min an hour' : 'None'}</option>`).join('')}</select></div>
        <div class="switch-row"><div class="grow">When ads put a programme behind<div class="small muted">Let it run: it finishes in its break (and runs over if it must; the next one joins in progress). Keep to the clock: it skips ahead to where it should be.</div></div>
          <select data-tv-mode><option value="absorb" ${s.tvMode === 'absorb' ? 'selected' : ''}>Let it run</option><option value="strict" ${s.tvMode === 'strict' ? 'selected' : ''}>Keep to the clock</option></select></div>
      </section>
      <section class="panel">
        <h2>Adult content</h2>
        <div class="switch-row"><div class="grow">Show adult content<div class="small muted">Off: sources marked 18+ and anything they or a playlist mark as adult stay hidden everywhere, and there's no Adult category. xe-tube's own lineup has none; it only comes from sources you add.</div></div>
          <button type="button" class="btn${s.adult ? ' on' : ''}" data-adult>${s.adult ? 'On' : 'Off'}</button></div>
      </section>
      <section class="panel">
        <h2>History</h2>
        <div class="switch-row"><div class="grow">Forget what you watched, liked and hid<div class="small muted">Everything xe-tube learned stays on this computer. Your picked categories stay.</div></div>
          <button type="button" class="btn danger" data-forget>Forget</button></div>
      </section>
    </div>`;

  const save = async (f, note) => {
    try {
      state.settings = (await post('/api/settings', f)).settings;
      if (note) toast(note);
      return true;
    } catch (err) { toast(err.message, true); return false; }
  };
  qs('[data-favs]').onclick = async (e) => {
    const b = e.target.closest('[data-slug]');
    if (!b) return;
    b.classList.toggle('on');
    await save({ favorites: qsa('[data-favs] .on').map((x) => x.dataset.slug) });
  };
  qs('[data-hidden]').onclick = async (e) => {
    const b = e.target.closest('[data-slug]');
    if (!b) return;
    b.classList.toggle('on');
    await save({ hidden_categories: qsa('[data-hidden] .chip:not(.on)').map((x) => x.dataset.slug) });
  };
  qs('[data-refresh-hours]').onchange = (e) => save({ refresh_hours: Number(e.target.value) }, 'Saved.');
  qs('[data-tv-hours]').onchange = (e) => save({ tv_hours: Number(e.target.value) }, 'Saved. Schedules are planned again.');
  qs('[data-tv-ads]').onchange = (e) => save({ tv_ads: Number(e.target.value) }, 'Saved. Schedules are planned again.');
  qs('[data-tv-mode]').onchange = (e) => save({ tv_mode: e.target.value }, 'Saved.');
  qs('[data-adult]').onclick = async () => {
    if (state.settings.adult) {
      if (await save({ adult: false }, 'Adult content is hidden.')) { loadCategories(); settingsView(); }
      return;
    }
    if (!await ageBox()) return;
    if (await save({ adult: true, confirm_age: true }, 'Adult content is shown.')) { loadCategories(); settingsView(); }
  };
  qs('[data-forget]').onclick = async () => {
    if (!await confirmBox('Forget your history?', 'Continue watching, likes, dislikes and hidden videos are cleared. This can\'t be undone.', 'Forget')) return;
    try { await post('/api/forget'); toast('Forgotten.'); } catch (err) { toast(err.message, true); }
  };
}

// endregion

// region dialogs

function dialog(html, wide = false) {
  const modal = qs('[data-modal]');
  const box = qs('[data-dialog]');
  box.className = 'dialog' + (wide ? ' wide' : '');
  box.innerHTML = html;
  modal.hidden = false;
  return { box, close: () => { modal.hidden = true; box.innerHTML = ''; } };
}

function confirmBox(title, text, yes) {
  return new Promise((resolve) => {
    const d = dialog(`<h2>${h(title)}</h2><p class="muted">${h(text)}</p>
      <footer><button type="button" class="btn" data-no>Cancel</button><button type="button" class="btn accent" data-yes>${h(yes)}</button></footer>`);
    d.box.querySelector('[data-no]').onclick = () => { d.close(); resolve(false); };
    d.box.querySelector('[data-yes]').onclick = () => { d.close(); resolve(true); };
    d.box.querySelector('[data-yes]').focus();
  });
}

function ageBox() {
  return new Promise((resolve) => {
    const d = dialog(`<h2>Show adult content?</h2>
      <p class="muted">Adult content is only for adults, and only comes from sources you add yourself. Make sure you have the right to watch it where you are.</p>
      <label class="field check"><input type="checkbox" data-age> I am 18 or older</label>
      <footer><button type="button" class="btn" data-no>Cancel</button><button type="button" class="btn accent" data-yes disabled>Show it</button></footer>`);
    const age = d.box.querySelector('[data-age]');
    const yes = d.box.querySelector('[data-yes]');
    age.onchange = () => { yes.disabled = !age.checked; };
    d.box.querySelector('[data-no]').onclick = () => { d.close(); resolve(false); };
    yes.onclick = () => { d.close(); resolve(age.checked); };
  });
}

// The first start: what do you like? (saved as favourites; Skip saves nothing but stops asking).
function onboarding() {
  if (qs('[data-modal]').hidden === false) return;
  const cats = state.categories.filter((c) => c.slug !== 'adult');
  const d = dialog(`<h2>What do you like to watch?</h2>
      <p class="muted">Pick a few: they lead your home page. You can change them in Settings, and xe-tube learns from what you watch.</p>
      <div class="pick-grid">${cats.map((c) => `<button type="button" class="pick" data-slug="${h(c.slug)}"><span class="big">${h(c.icon)}</span>${h(c.label)}</button>`).join('')}</div>
      <footer><button type="button" class="btn" data-skip>Skip</button><button type="button" class="btn accent" data-go>Start watching</button></footer>`, true);
  d.box.querySelector('.pick-grid').onclick = (e) => e.target.closest('.pick')?.classList.toggle('on');
  const finish = async (favorites) => {
    d.close();
    try {
      await post('/api/settings', { onboarded: true, ...(favorites ? { favorites } : {}) });
      if (favorites?.length) route();
    } catch (err) { toast(err.message, true); }
  };
  d.box.querySelector('[data-skip]').onclick = () => finish(null);
  d.box.querySelector('[data-go]').onclick = () => finish(qsa('.pick.on', d.box).map((x) => x.dataset.slug));
}

// endregion

// region reading sources again

let refreshing = false;

// Reads every due source (or all with `all`), PARALLEL at a time; the side bar says how far it got. The home page is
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
    const show = () => { note.innerHTML = `<span class="spinner"></span> Updating ${done} of ${total}…`; };
    show();
    const PARALLEL = 4;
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
    await loadCategories();
    if (state.view === 'home' && main.scrollTop < 50) homeView().catch(() => {});
    if (state.view === 'sources') sourcesView().catch(() => {});
  } catch (err) {
    toast(err.message, true);
  } finally {
    refreshing = false;
    note.hidden = true;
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
  const st = assist.state;
  const note = st && st.message ? `<div class="assist-note">${h(st.message)}</div>` : '';
  const intro = assist.turns.length ? '' : `<div class="assist-intro"><p>Ask for channels and sources in your own words. It can look things up on YouTube and the
      Internet Archive; changes wait for you to apply them.</p><div class="chips">${['Make a channel of westerns and noir', 'Find more official cooking channels', 'Put my news channels first', 'What could I add for kids?']
      .map((t) => `<button type="button" class="chip" data-assist-try>${h(t)}</button>`).join('')}</div></div>`;
  log.innerHTML = intro + assist.turns.map((t, ti) => `
      <div class="msg me">${h(t.ask)}</div>
      ${t.error ? `<div class="msg bad">${h(t.error)}</div>` : t.reply === undefined ? '<div class="msg them"><span class="spinner"></span> Thinking… (xe-agent may ask you to allow it first)</div>' : `
      ${t.looked?.length ? `<div class="looked small muted">Looked up: ${t.looked.map(h).join(' · ')}</div>` : ''}
      <div class="msg them">${h(t.reply || 'Done.')}</div>
      ${t.proposals?.length ? `<div class="proposals">${t.proposals.map((p, pi) => `<div class="proposal${p.done ? ' done' : ''}">
          <div><b>${h(p.summary)}</b>${p.reason ? `<div class="small muted">${h(p.reason)}</div>` : ''}${p.result ? `<div class="small ${p.failed ? 'bad-text' : 'good-text'}">${h(p.result)}</div>` : ''}</div>
          ${p.done ? '' : `<button type="button" class="btn small accent" data-apply="${ti}:${pi}">Apply</button>`}</div>`).join('')}
        ${t.proposals.filter((p) => !p.done).length > 1 ? `<button type="button" class="btn small" data-apply-all="${ti}">Apply all</button>` : ''}</div>` : ''}
      ${t.agent ? `<div class="small muted">${h(t.agent)}${t.effort ? ' · ' + h(t.effort) : ''}${t.cost_usd ? ' · $' + t.cost_usd.toFixed(3) : ''}</div>` : ''}`}`).join('') + note;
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
  loadCategories().catch(() => {});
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

// endregion

// region routing

async function route() {
  const hash = location.hash || '#/';
  if (hash === state.lastHash && state.view !== '') return;
  state.lastHash = hash;
  stopPlayer();
  stopPlayer = () => {};
  const [, page = '', arg = ''] = hash.match(/^#\/([^/]*)\/?(.*)$/) || [];
  state.view = page === '' ? 'home' : page === 'c' ? 'c-' + arg : page;
  markNav();
  main.scrollTop = 0;
  loading();
  try {
    if (page === '') await homeView();
    else if (page === 'live') await liveView();
    else if (page === 'tv' && arg) await tvView(Number(arg));
    else if (page === 'tv') await guideView();
    else if (page === 'channels') await channelsView();
    else if (page === 'c') await categoryView(decodeURIComponent(arg));
    else if (page === 'watch') await watchView(Number(arg));
    else if (page === 's') await channelView(Number(arg));
    else if (page === 'search') await searchView(decodeURIComponent(arg));
    else if (page === 'sources') await sourcesView();
    else if (page === 'settings') await settingsView();
    else main.innerHTML = '<div class="empty"><h2>There\'s no such page</h2></div>';
  } catch (err) {
    failed(err);
  }
}

window.addEventListener('hashchange', () => { state.lastHash = ''; route(); });
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && !qs('[data-modal]').hidden) qs('[data-no], [data-skip]', qs('[data-dialog]'))?.click();
  if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName || '')) { e.preventDefault(); qs('[data-search] input').focus(); }
});
window.addEventListener('pagehide', () => stopPlayer());

route();
if (!state.categories.length) loadCategories().catch(() => {});
refreshDue();
setInterval(() => refreshDue(), 15 * 60 * 1000);

// endregion
