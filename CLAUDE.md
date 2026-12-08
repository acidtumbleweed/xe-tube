# xe-tube: notes for Claude

A phpxe-desktop app (README.md has what it does and the map of the code): sources you choose → items sorted into
categories → a streaming-style page that learns what you like. PHP 8.2+, phpxe templates (pages/, components/ → build/
by `composer build`), one plain JS module (public/js/tube.js), SQLite through the `sqlite3` extension (`Db`; the bundled
static PHP has no pdo_sqlite). No Composer packages beyond phpxe + phpxe-desktop; hls.js is vendored in public/vendor.

- **Only legal, official sources in the default lineup** (`Lineup::DEFAULTS`): networks' and creators' own YouTube
  channels, Internet Archive public-domain collections. Never IPTV lists of unknown rights, never anything adult. Check
  each YouTube id against its feed (`https://www.youtube.com/feeds/videos.xml?channel_id=…`) and that it's the real
  channel before adding it. `Sources::InstallLineup` adds new keys and retires dropped ones on every start
  (setting `lineup_offered`); a key the person removed never comes back unless they restore the lineup.
- **Adult content is hidden unless setting `adult` is on** (`Settings::Save` refuses to turn it on without
  `confirm_age` the first time; then `age_confirmed` is kept and the top bar's 18+ button (`data-adult-top`, tube.js
  `drawAdult`, only shown once confirmed) flips it in one click, redrawing the page and dropping kept pages). Every `Catalog` query goes through `Where()`; a new query must too. An item is adult when its source
  is or the source says so (`LooksAdult`, PeerTube nsfw, every `library` video); `Recategorize` never clears an item's
  own adult flag (the next read does). Categories never guess Adult from words (`Classify` skips it).
- **A new kind of source** = a class in src/Fetch with `Resolve(input): {config, name}` and `Fetch(config): {items,
  name}` (item shape in `Sources::Store`), a `KINDS` entry, both `match`es in `Sources`, `Address`, and a test with
  fixtures through `Http::$transport`. Every request goes through `Http::Get`/`Answer` (http(s) only, size cap, proxy env;
  `$extra` headers = a key, and such a request never follows a redirect). **Adult-only kinds** (`Sources::ADULT_KINDS`:
  `library` = `Fetch\Library`, an 18+ catalogue on RapidAPI) are left out of the add form by `Sources::Kinds($adult)`,
  refused by `Add` while adult is off and always adult. **The library's key** is the one setting `library_key`
  (Settings → Video library, tried before it's kept, shown only as `Settings::Mask`; `Sources::LibraryKey`, handed to
  `Library` as config `key` at call time; `KeyToSettings` moves keys older configs held, at start); never in a source's
  config. **The builder** (#/library[/id], `Views::LibraryPage`, view library, tube.js `libraryView`): `Library::Config`
  = its fields → a config (lists of slugs ≤ `MAX_PICKS`, orientation, content_type, minutes → seconds, sort, outside),
  `Fields` = back; the library's lists through `Sources::LibraryList` (unnarrowed ones kept `LIST_KEEP` in setting
  `library_lists`, left out of backups; finders ask with words after a pause: every call counts on the person's plan);
  POST /api/library/list|preview|add|{id}. Config `outside` = its videos play in the web browser (`play.outside`, set
  on stored items at once by `UpdateLibrary`): the watch page opens them there, the TV shows a Watch in browser card
  (never opens by itself). **Library search** (no source): the search page's `data-lib-search` part (only while
  `Sources::LibrarySearchable`: adult on + a key) loads view `library-results` (`Sources::LibrarySearch` →
  `Library::Search`, pages of 24, sort), tiles `lib-card` → #/lv/<id> (view `library-watch`, tube.js `libraryWatchView`:
  played by `play()` like any item, no marks/progress; More like this = view `library-related`, on asking). Videos
  seen are remembered in setting `library_seen` (≤ `SEEN_KEEP`, not backed up) so opening one costs no call; nothing
  becomes an item. Setting `library_outside` = they play in the web browser. Secrets in a config never reach a page: `View` drops `key`, code that needs a config reads
  `Sources::Config($id)`. **Click-in players**
  (`play.browser`: another site's player that starts with a click into its own frame): the watch page gives it the
  whole window (`html.frame-full`, only the `frame-bar` corner: Back, Open in browser; keys typed into its frame never
  reach the page); the TV's one exception to its glass is `.tv-screen.touch` for them (clicks go into the player); the manifest's `window.thirdPartyCookies` (phpxe-desktop ≥ 0.5.4) lets their frames keep
  cookies (WebKitGTK refuses them otherwise: a network error once the video starts). Keep the wording generic (no
  explicit words in labels, messages or docs).
- **Store rules**: `ord` = the source's own order; items a read didn't list are found with `UNSEEN` (not the clock):
  live ones and m3u/folder entries go, other videos move behind (ord + 1000) and only `KEEP` stay, marked ones always.
- **Taste** (`Taste::Affinity`) = picked categories + marks; rows and For you are ordered by it. Keep it local.
- **Local files** are only served through `Catalog::LocalFile` (resolved inside the folder source) + `Media::Serve`.
- **TV** (`Tv`): channels (`Sync`: one per source, m3u entries kind live; mixes = rules {sources, categories, words,
  order}; a source's own channel is switched off, never deleted), `schedule` planned by `Plan` on every read (extend
  when less than half of `tv_hours` is left, least recently `aired` first; `Slot` = length + `tv_ads` per hour, rounded
  to `GRID`, short videos to the minute). Its queries use `Catalog::Filter` (adult, hidden, disliked) like Catalog's.
  Settings that change what's planned call `Rebuild()`. Lengths: `YouTube::Lengths` (Videos tab), Archive `runtime` +
  `Archive::File` (MP4, kept in items.stream), `Duration::Mp4`, `Taste::Progress`. The page keeps to the server's clock
  (`tv.skew`); modes absorb | strict. **Videos that won't play here** (`items.embed`: NULL unknown, 0 refused, 1 oEmbed
  allows, 2 played here): `Tv::CheckAhead` asks oEmbed about what's on now, at most one unknown video, `CHECK_SECONDS` each, while tuning in (an unanswered check pauses the checks for `CHECK_PAUSE_SECONDS`, setting `CHECK_PAUSE`: a slow network must never hold up tuning, or tunes pile up on the PHP server's few workers and the app freezes); the player reports any
  YouTube error (`youTubeTalk` onError → POST /api/items/{id}/unplayable → `Tv::Unplayable`: off every schedule, the
  channel re-planned from that point); a source with `REFUSED_SOURCE` refused and none played (owners who refuse every
  app: error 152) stays off the TV. Never pretend to be another site to get round an owner's choice.
  **Live channels**: an m3u source with ≤ `LIVE_AUTO` entries gets one auto channel each; a bigger one gets none (its
  auto ones are removed) and the person picks with `LiveChoices`/`AddLive` (≤ `LIVE_ADD_MAX`, made_by person, after the
  last number; Remove deletes those). `Arrange(category|kind|name)` renumbers every channel (`ARRANGE`; off ones last).
  `LiveItems` matches a channel's stream in SQL (`json_extract(rules,'$.ext')`): never join channels × every stream in
  PHP (a 10,000-entry playlist ran the guide out of memory).
- **Assistant** (`Assistant`, xe-agent through lib/XeAgent.php, copied from xe-agent): one schema (every field
  required), look-ups (`READS`) run by xe-tube for up to `MAX_STEPS` rounds, changes (`CHANGES`) returned as proposals
  and re-checked by `Clean` in `Apply`. Never adult (category, flag, results) unless adult is on. A new power = an
  enum entry + `Clean` + `Apply`/`Read` + the system prompt + a test with `FakeAgent`.
- **Moving to another computer** (`Backup`, Settings → Move to another computer, GET /api/backup, POST
  /api/backup/save|load): `Export` = whole rows of `TABLES` (ids kept) gzipped, minus `SKIP_SETTINGS`; `Import`
  replaces them in one `Db::Write` with only columns this version has, empties `REMADE` (schedule, guides), refuses a
  newer backup. Kept as item `everything` in the drive vault through xe-agent's `Vault*` client calls (the password is
  typed in xe-agent's window, never here). A new table that's the person's own = a `TABLES` entry (in dependency
  order); one made on each computer = `REMADE`. Keep the moving test green.
- **Screens are phpxe components** (prefer them always; other ways only when needed): `Views` gathers the data and
  renders pages/view/<name> built from components/ (GET /view/…, times in the `tz` cookie's zone); tube.js inserts
  the HTML and wires events. JS builds markup only for players, the TV clock/remote, and small `<template data-tpl>`
  pieces in pages/index.html filled with textContent (`tpl()`). Data the JS needs rides in data attributes as JSON.
  A bool attribute on a plain element prints "true"/"false": use `x-option`/`x-checkbox` (`{...rest}`).
- **It looks and works like a cable box / on-demand service**, not a website: a top bar (tabs, search, icons, clock) over
  the page, the home page's featured programme stays at the top and follows the tile you're on, rows of tiles, Browse =
  category tiles, a guide with an info panel and a lit cell. The arrow keys move a highlight over anything you can pick
  (`spatial` in tube.js: sideways stays in its row; the guide pages by three hours at its edges; the TV page keeps ↑/↓
  for channels, ←/→ for volume; real remotes' keys = `REMOTE_UP`/`REMOTE_DOWN`, Guide, Info, Exit, MediaLast, and the Media
  Session's next/previous track; their volume keys stay the system's); Enter picks. A new screen must work with the keys alone and show focus clearly (`--focus`).
- **The TV plays like a broadcast**: no pause or seek, no player controls (`videoEl(true)` undoes any pause;
  `youTubeSrc(..., true)` = controls=0/disablekb + `keepYouTubePlaying`; the Media Session's pause is ignored there).
  Only volume (🔊 + slider, `drawVolumeControl`) and, for HLS with several levels, Quality (`qualityChoice`, hls.js
  levels) in the bar. The bar's buttons are 40px `.tv-ico` inline-SVG icons with a tooltip each (no text labels). A `.tv-glass` covers the picture always (hidden only under a `.ph-msg` so its buttons work), so a
  click never gives the keys to YouTube's iframe; bar inputs blur after use so ↑/↓ stay channels.
- **Changing channel** (tube.js): ↑/↓, the ⌃⌄ buttons and media keys call `flip(±1)` (next/previous in `tv.data.numbers`
  from `tv.target`, the channel being gone to), which shows the number + name at once (`switching`: the old player stops,
  the request in flight is aborted) and tunes after `FLIP_MS` of quiet (`goTo`); `tune()` ignores any answer but the
  latest (`tv.tuneSeq`). Never tune on every key press.
- **TV mode** (tube.js `tvMode`): class `tv-mode` on `<html>` + fullscreen on `<html>` (so re-rendering on a channel
  change keeps it). It's the whole app's: F (or the top bar's 📺 `data-tvmode-top`) on any page, it stays on while you
  move between pages (`route` only sets `html.on-channel`), the top bar hides only on a channel page; other pages get
  the 10-foot look under `html.tv-mode:not(.on-channel)` (zoomed, banner top bar, thick focus); in TV mode #/tv (Guide
  tab, G, Guide) becomes `#/tv/<lastChannel()>` with `tv.openGuide` (the guide over the picture; localStorage
  `xe-tube-channel`; the plain guide page only before any channel). Volume = YouTube postMessage /
  `video.volume`, localStorage `xe-tube-volume`; retro = `html.retro` (CSS only + a WebAudio hiss; soft scanlines, never colour stripes: crossed they read as tiles), `xe-tube-retro`;
  changing channel = `.tv-screen.switching` (picture softened) + the `tune-card` number, then `.tuned` fades the new one in;
  static (the `[data-static]` canvas, drawn at half the screen size, never stretched from a tiny one) is kept for no
  signal (`noSignal`: a channel that doesn't exist or a programme/stream that can't play on the TV, with its hiss) and
  for the retro look's changes. Respect reduced motion.
- **Default lineup ≤ 3 channels of their own per category** (`Lineup::DEFAULTS`); more sources in a category (the
  full-movie channels) carry option `pool` => true: their own channel starts off and they reach the TV through the
  theme channels `Lineup::POOLS` (mixes with a `builtin` key on `channels`, rules by category/words or `builtins` =
  lineup keys; added once by `Tv::Sync`, setting `pools_offered`; Restore/Start over bring them back). The other checked
  official channels sit in `Lineup::MORE`, offered in Sources → More official channels and added with builtin
  `more:<key>` (never retired). Distributors' own full-movie channels count as official; check what a channel posts.
- **Categories** (`Categories::ALL`): film genres (action, drama, horror, thriller, scifi, romance, westerns) have
  `PARENT` movies: a source in Movies has each film sorted by `Genre()` (labels, then the genre word before the last
  "movie/film" in the title), `Members('movies')` = the Movies page/tile and mixes by category; home rows show a
  category's own items. General sorting (`Classify`) never picks a film genre unless the item reads as a film. Changing
  words or rules = bump `Categories::VERSION` (every source sorted again once at start, `Sources::SortAgain`).
- **The guide** (`Views::Guide`, view guide + components guide-row/guide-block; tube.js `wireGuide` for both places):
  the Guide page (#/tv) and, on the TV page, **the guide over the picture** (`openTvGuide`/`closeTvGuide`, `.tv.guiding`
  + `[data-tv-guide]`; the playing `.tv-screen` is only resized by CSS to the top corner, never moved in the DOM: a
  moved iframe reloads). While it's open the TV's keys go to `guideKeys` (`spatial(dir, scope)` inside it). `?watching=`
  lights the channel on now (`watching`). **Anything on demand has a link to it**: a single video's slot carries `data-watch`
  (#/watch/<id>), shown in the info panel as Watch it now and taken by the W key (Enter/OK tunes in); a library video's
  names (`names`: performers, studios, categories, tags) link to a search for them. A new place that shows a video must link it. **Networks** (`Networks::Group`: same category, the shortest shared start of
  the names; one word only when not `LOOSE`, a number or a country from `Regions::Countries`; mixes never) are folded by
  `Views::Fold`: the lead (watched, else first) where the first member is, the others after it as `member` rows with
  only what sets them apart; `.fold` (+N) opens them (localStorage `xe-tube-guide-open`), `xe-tube-networks` = each on
  its own. Cable-box look = the `.tv-guide` rules and `html.tv-mode .tv-bar` (banner) in app.css. Keep the networks test green.
- **Channel form** (view `channel-form`, tube.js `channelForm`): sources grouped by category (`Views::SourceGroups`),
  a find box, only-picked, Untick all, and pool chips (`Tv::Pools` sources) that tick a pool's sources. Never name a
  class `top` (it's the top bar's).
- **YouTube page** (#/youtube, `Views::YouTubePage`, searches through `Sources::SearchYouTube` (kept `SEARCH_KEEP`,
  a failed or empty search falls back to the kept one: the page is redrawn after every subscribe/move, `redrawYouTube`
  keeps the scroll), `YouTube::SearchChannels` (pictures only from yt3.ggpht/
  googleusercontent)): subscribe = POST /api/youtube/subscribe (`Sources::Add` + `Tv::Place`), placing = POST
  /api/youtube/place. `Tv::Place(source, own|pool:<id>|new:<name>|off)`: one pool at a time, own channel off while
  pooled, an emptied pool deleted; `Placement()` reads it back.
- **Back** (tube.js `goBack`/`trail`): the top bar's ←, `[data-back]` anywhere (player messages, failed pages), Esc,
  Backspace (the TV keeps it for the last channel: its handler calls preventDefault first), BrowserBack, mouse button 4.
  List pages (`KEEP_PAGES`) are kept as left (`keepPage`: their nodes, scroll and focus, ≤ `KEEP_MAX`) and put back on a
  step back (`restorePage`); a visit anew draws fresh. Players, the guide and editors are never kept: wire list pages
  with handlers that survive being detached (delegation on `main`, or properties on their own elements).
- **iptv-org** (community streams of unknown rights) is never in the lineup: only behind setting `iptv_org` (default
  off; Settings → Community live TV), its playlists (`Lineup::IPTV_ORG` categories → ours, or a country code) added by
  `Sources::AddIptvOrg` as ordinary m3u sources, with the rights caveat shown wherever it's offered. Entries carry
  `play.country` (tvg-country, the tvg-id's ".xx@", or a country playlist's; `Regions::Code`: uk = gb) and
  `play.geo`/`play.part` (its "[Geo-blocked]"/"[Not 24/7]", taken off the name). The picker filters by `Regions`
  region/country/status; **Check shown streams** = POST /api/tv/live/check (`Tv::CheckStreams`, ≤ `CHECK_MAX` a request
  through `Http::Probe` (reads only the start), `Judge`: 401/403/451 blocked, a stream online, else offline; table
  `stream_checks` by URL, shown `CHECK_FRESH`, stamped with the Tv's clock). Playlist stream tiles get a **Guide** box
  (`Views::Cards` → `Tv::LiveOnGuide`, one query per page; POST /api/tv/live/guide = `Tv::LiveGuide`: on = switch on or
  `AddLive`, off = `Remove`). Its attribute is `data-guide-box` (the guide grid is `[data-guide]`: never reuse it). Source and
  category pages filter/sort streams on the server (`Catalog::LiveFilter`/`LiveSql`/`LiveFacets`, query region, country,
  status, sort; `components/live-bar.html`; tube.js `livePage`/`wireLiveBar`, kept in localStorage `xe-tube-live`;
  `checkStreams` is shared with the picker). The Live page (`Catalog::LiveGuide($q)`: a row per category, its first `ROW`
  + count, sources you like first via `LikedSources`; never every stream in one row) links each to #/live/<slug|all>
  (`Catalog::LiveList`, a paged grid, view `live-list`); both take the same filter. Changing the filter drops kept
  live/s/c pages, so Back never shows a list drawn with the old one. Playlists read before marks existed are read again once
  (`Sources::ReadPlaylistsAgain`, setting `playlists_version`).
- **Programme guides** (`Epg`, tables `epg`/`epg_reads`): an m3u's header guide (`M3u::Guide`: x-tvg-url/url-tvg; kept
  as config `guide_url`, a `guide` in config wins) read in `Sources::Refresh` by `Epg::Update` (due every `EVERY`, per
  URL, `Http::Download` to a temp file ≤ `MAX_BYTES`, `Read` = XMLReader one element at a time, gzip or not, only keys
  some stream wants (play.epg = tvg-id; `Key` drops "@feed", lowercases), `BEHIND`..`AHEAD`). Shown by `Views::Cards`
  (one `NowNext` per page: "Now: …"), `Tv::Tune` `programme` (bar + tube.js `liveProgramme`) and `Tv::Guide`
  `programmes` (blocks). A failing guide never fails the playlist. **The person's own guides** = setting `Epg::ADDED`
  (≤ `MAX_ADDED`; `Add`/`Remove`/`UpdateAdded`, read with the playlists in `Sources::ReadGuide`; POST /api/guides/add|
  remove|read; Sources → Programme guides = `Views::Guides` over `Epg::List` + `Sources::PlaylistGuides`, tube.js
  `wireGuides`). **Matching**: by id (`Key`) or by name (`NameKey`: `Networks::Words`, '' when only `GENERIC` words;
  `Read` maps a guide's `<channel>` display-names to streams, a name two channels share matches neither); a stream
  without a tvg-id is keyed `name:…` (`ItemKey`, used by `Catalog::Card`'s `epg`). Keep the guide test green.
- **Shows** (`Episodes` = parsing titles/file names, `Shows`, `Fetch\TvMaze`; table `shows`, items.show_id/season/
  episode/ep_title/episodes): `Shows::Retag` after every read and `Recategorize` (videos only; a group is a show when
  episodic or ≥2 videos with different own titles; bump `Shows::VERSION` when the rules change: all re-tagged on start).
  Archive items holding many videos → items of type `episode` (ext_id `<item>/<file>`, play kind file), by `ExpandDue`
  after a read and `Views::Watch` when `episodes` is NULL; they follow their item (category, adult, deleted with it)
  and never appear on the TV, in rows or the source page (type 'video' only there; search lists them after videos).
  TVmaze (setting `tvmaze`, default on): only the name is sent, a match needs the same `Key` + episodic or its network =
  a source; images only from static.tvmaze.com; credit it (CC BY-SA) wherever its data shows. Show pages render the
  picked season, others lazily (`?season=`). Keep the shows tests green.
- **Sound and players must be let go of completely**: the shared AudioContext is taken with `sound()` and suspended by
  `rest()` once nothing sounds; every WebAudio node a sound made is disconnected when it ends (a feedback loop such as
  the break's echo otherwise runs on the audio thread for good, one per break, and the window freezes after a while);
  player frames go through `unload()` (blanked, then removed). Sources are read again 2 at a time (`refreshDue`
  PARALLEL), never as many as the PHP server has workers.
- **Breaks** (tube.js `bumper`, template `bumper`/`bumper-row`): a moving screen whose spotlight takes turns (`SPOT_MS`)
  between up next and each later slot, with a tune made in WebAudio (`breakMusic`: chords + pentatonic bells + echo, no
  recordings). It's the channel's sound: same volume and mute (`applyVolume` → `musicVolume`), no switch of its own;
  stop() fades it and runs whenever the player stops. Reduced motion = no animation.
- **Smooth in the desktop window**: WebKitGTK redraws CSS `filter` (blur above all), `backdrop-filter` and
  `mix-blend-mode` on the CPU every frame when anything under or in them moves, at full screen: the picture and the
  break's tune stutter. On the TV (players, breaks, channel changes, the bar) animate only `opacity`/`transform`; soft
  lights are radial gradients, the break's pictures are drawn into a canvas at their own size (`[data-bg]`, ≤ 640 wide; a tiny one made them unreadable), and
  the snow is `SNOW_FRAMES` frames made once per size (`snowFrames`), shown in turn.
- **Streams in a <video>** go through `attachStream` (tube.js): HLS by hls.js whenever Media Source exists, the browser's
  own HLS only without it (the desktop window's WebKitGTK/GStreamer HLS can hang the whole page on a dead stream), a
  `STREAM_WAIT` limit for live ones, and its stop() cuts the connection. Never set `video.src` to a stream directly.
  fail(why) gets the reason in words (`streamWhy`: hls.js's status); when the page can't see one (`NO_ANSWER`: a server
  without cross-origin headers looks silent even when it refuses), `play()` asks the server (`askWhy` → POST
  /api/tv/live/check, which follows redirects and sees real statuses) and says online-but-own-site-only / refused / off air.
- POSTs need header `X-Xe-Tube: 1` and a local Host. Text from sources is shown with `h()` / textContent only.
- Tests (must stay green): `composer test`. Browser checks with Playwright against
  `XETUBE_DATA=… php -S 127.0.0.1:8130 -t public public/index.php`; the real lineup can be read with a short script
  over `Sources::Refresh` (about a minute).
- **Widget** = `Widget` (For you slides on xe-widget's board; client = lib/XeWidget.php, copied from xe-widget's
  client/, keep it in step): POST /api/widget (tube.js after `refreshDue`), desktop mode only; picks from a Catalog with
  adult OFF whatever the setting; pictures through `Http` only, type by their bytes, ≤ `MAX_PICTURE`, cached in the
  cache folder; sent when the picks change or every `EVERY`; never throws. Each slide's `open` = `/#/watch/<id>` (xe-widget opens
  xe-tube there with --phpxe-page).
