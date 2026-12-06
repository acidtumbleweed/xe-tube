// xe-tube's page: home rows, categories, Live TV, the watch page (YouTube / Archive / PeerTube players, <video> with
// hls.js for streams and files), search, a source's own page, Sources and Settings. Everything comes from /api (see
// public/index.php). Routes are in the hash: #/, #/live, #/c/<slug>, #/watch/<id>, #/s/<source id>, #/search/<q>,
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
  if (p.kind === 'youtube') {
    const params = new URLSearchParams({ autoplay: '1', rel: '0', modestbranding: '1', playsinline: '1', enablejsapi: '1', origin: location.origin });
    if (resume) params.set('start', String(resume));
    box.innerHTML = `<iframe src="https://www.youtube-nocookie.com/embed/${encodeURIComponent(p.id)}?${params}" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin" title="${h(it.title)}"></iframe>`;
    if (it.type !== 'live') youTubeProgress(box.querySelector('iframe'), it.id);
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

// YouTube's embedded player says where it is (postMessage "infoDelivery") once asked to ("listening"); saved every 15 s.
function youTubeProgress(frame, id) {
  let pos = 0, len = 0, saved = 0;
  const onMessage = (e) => {
    if (e.source !== frame.contentWindow || typeof e.data !== 'string') return;
    let d;
    try { d = JSON.parse(e.data); } catch { return; }
    const info = d?.info;
    if (!info) return;
    if (typeof info.currentTime === 'number') pos = info.currentTime;
    if (typeof info.duration === 'number' && info.duration > 0) len = info.duration;
    if (len && Date.now() - saved > 15000) { saved = Date.now(); post(`/api/progress/${id}`, { position: pos, length: len }).catch(() => {}); }
  };
  window.addEventListener('message', onMessage);
  const listen = () => frame.contentWindow?.postMessage(JSON.stringify({ event: 'listening', id: 'xt', channel: 'widget' }), '*');
  frame.addEventListener('load', () => { listen(); setTimeout(listen, 1500); });
  stopPlayer = () => {
    window.removeEventListener('message', onMessage);
    if (len) post(`/api/progress/${id}`, { position: pos, length: len }).catch(() => {});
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
        ${s.error ? `<div class="err">${h(s.error)}</div>` : ''}</td>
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
refreshDue();
setInterval(() => refreshDue(), 15 * 60 * 1000);

// endregion
