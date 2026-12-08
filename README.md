# xe-tube

Your own on-demand TV. xe-tube takes the sources you give it (YouTube channels and playlists, Internet Archive
collections, IPTV playlists, PeerTube sites, video feeds, folders of your own videos), sorts everything they offer into
categories, and lets you browse it like a cable box or a streaming service: a home page of rows under the programme
you're on, a channel guide, Live TV, Browse, search, and a player. The arrow keys work like a remote: they move the
highlight, Enter picks. Real remotes work too: a USB IR receiver such as a Flirc, Bluetooth or "air mouse"
remotes and media keyboards send Channel +/−, Guide, Info, Exit, Last and the number keys, and headset or system media
buttons (next/previous track) change channel. It learns what you like from what you watch, like and hide. A [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop)
app: one file that brings its own PHP.

![Home](docs/screenshots/home.jpg)

| | |
|---|---|
| ![The guide](docs/screenshots/guide.jpg) | ![Browse](docs/screenshots/browse.jpg) |
| ![A show's page: every season and episode](docs/screenshots/show.jpg) | ![Watching, with the show's episodes beside it](docs/screenshots/watch.jpg) |
| ![Sources](docs/screenshots/sources.jpg) | |

## Out of the box

xe-tube starts with a lineup shaped like basic cable: free, official channels, one to three of their own per category,
plus a shelf of full-movie channels that feed **theme channels** (Action & Adventure, Horror, Crime & Thriller, Drama,
Sci-Fi & Fantasy, Romance, Westerns, Comedy Movies, Family Movies, Classic Movies) instead of taking a number each.

| Category | Channels |
|---|---|
| News (live around the clock) | DW News, Al Jazeera English, ABC News |
| Business | Bloomberg (live), CNBC |
| Sports | ESPN, Olympics |
| Movies | Internet Archive feature films and film noir, FilmRise (full movies); in the theme channels: Movie Central, Disaster Zone Movies, Watch Movies Now!, FREE MOVIES, Popcornflix, PizzaFlix, Timeless Classic Movies, Shout! Studios |
| Anime | Anime! on TMS, It's Anime (full episodes from the studios) |
| Classic TV, Animation | Internet Archive classic TV and cartoons, Cartoon Network |
| Comedy | SNL, The Tonight Show |
| Kids & Family | PBS KIDS, Sesame Street, Bluey |
| Documentaries, History | DW Documentary, Free Documentary, Standart, Timeline, Prelinger Archives |
| Science & Nature | NASA (live), BBC Earth, Kurzgesagt |
| Food, Home, Travel | Food Network, America's Test Kitchen, This Old House, HGTV, Expedia |
| Music, Tech & Gaming | NPR Music, Lofi Girl (live), Marques Brownlee, IGN |

Every one is the network's, distributor's or creator's own channel, or public-domain film from the Internet Archive.
A source in Movies has each film sorted into its genre (from its title: "… | Full Horror Movie"), and Browse → Movies
lists them all. **Sources → More
official channels** has about fifty more (CNN, Sky News, NFL, Nat Geo, Tasty, KEXP…), one click each. Remove any in
Sources; **Restore the default lineup** puts the defaults back, and **Start over…** removes every source, channel and
mix (and what you watched of them) and starts again from the defaults alone; settings stay. A new version of xe-tube adds the sources its lineup
gained and retires the ones it dropped (never one you added), and never brings back one you removed.

## YouTube

**▶ YouTube** (the top bar, or Sources → Find YouTube channels) searches YouTube for channels. **Subscribe** adds one,
in a category or sorted video by video, and says how it goes on the TV: **its own channel**, **in a pool** (one channel
made from several: a theme, a genre, your favourite creators), **in a new pool…**, or **no channel of its own** (its
videos are still in Browse, search and the home page). Your YouTube channels are listed below, each with that choice
to change. A channel is in one pool at a time; a pool left with nothing goes.

## Getting around

**← Back** (top left, and on anything that won't play) returns to where you were, as do **Esc**, **Backspace** (on the
TV it's the last channel), a remote's or mouse's back button, and Alt+←. Going back to a list (a source, a category,
search, Browse, Live, shows) puts you right where you were: the pages you'd loaded with **Show more**, how far down, and
the tile you were on.

## Classic TV

**TV guide** turns everything into numbered channels: each source is one (each entry of a small IPTV playlist too), and you
can make your own in **Channels**, mixing sources, categories and words ("westerns": Movies + *western, cowboy*). The
form lists sources by category with a find box, **Only the picked ones**, and a button per pool that ticks all of its
sources at once (start a channel from your favourite creators' pool, then add or untick a few). Every
channel gets a schedule made on your computer for the next day (Settings: 6 hours to a week), topped up as it runs
out, so tuning in starts whatever is on part-way through, like real TV. Old favourites come round again least recently
aired first; new videos premiere first.

Between programmes the screen shows what's **up next** with a countdown, then takes turns lighting each programme on
later, with its picture drifting behind and a soft tune playing (made by xe-tube itself, at the TV's volume; muting
mutes it too).

- **↑ / ↓** (or Page Up / Page Down) change channel (hold or press them quickly to flip: the number moves at once and the channel tunes in when you stop), **digits** (the number pad too) tune straight to one, **Enter**
  tunes at once, **Backspace** goes back to the last, **G** opens the guide, **I** shows what's on.
- **Watch on demand from the guide**: a programme that's a video (not live) can be watched from its start whenever you
  like: **W** on it, or Watch it now in the panel at the top. A library video's performers, studios and tags link to a
  search for them.
- **The guide while you watch** (**G**, the bar's guide button, a remote's Guide key): it opens over the TV like a
  cable box's. The channel keeps playing in the top corner, the lit programme is described beside it with the clock,
  and the grid starts on the channel you're watching (its row lit, ▶ by its number). The arrows move, OK tunes to that
  channel, the edges page by three hours, and **G**, Esc, Exit or Back close it. The **Guide** tab is the same grid as
  a page, for looking ahead without watching.
- **A network's channels share a row.** CBS News Boston, CBS News Chicago and the rest of a network's versions (its
  regions or languages, from a playlist) sit under one row with **+N**. Pick it (or press **+**) to open them, each
  shown by what sets it apart ("Boston"). The channel you're watching leads its network's row. **Networks: each on
  its own** in the guide's bar lists them all separately. They're grouped by name: channels in the same category whose
  names start with the same network name (one word only when it's a name, not "News" or a country).
- It plays like a broadcast: no pause, no seeking and no player controls on the picture (YouTube's are hidden; a media
  key or the system's controls can't pause it either). Clicking the picture shows what's on, a double-click switches TV
  mode, and the keys always stay with the TV. On-demand (Watch) keeps its full player.
- **← / →** (or + / −) turn the volume up and down with an on-screen bar, **M** mutes, or use 🔊 and the slider in the
  bar. The level is remembered. A live stream that comes in several qualities gets a **Quality** choice there (Auto by
  default).
- **TV mode** (**F** anywhere, 📺 in the top bar or ⛶ on a channel): the whole app becomes the TV, full screen and
  larger, to use from the couch with the arrow keys and Enter; it stays on as you go from Home to the guide to a channel.
  There the guide (the Guide tab, **G** or a remote's Guide key) is a cable box's: back on the channel you watched last,
  with the guide over the picture.
  On a channel it fills the screen like a television, the bar and the mouse pointer hide
  until you move, the number and what's on show in the corner on each change, and switching channel shows a burst of
  static. The bar becomes a cable box's banner across the bottom (the number in its box, what's on, the clock). **Esc**
  or a double-click leaves it.
- **Retro** (**R** or 📼 Retro): an old tube set, with scanlines, a curved dark-edged glass, a slight flicker and a
  rolling band, green on-screen digits, and a hiss under the static. It's remembered.
- **Ads.** YouTube can play an ad, and its video stops while it does. Each slot has room for that: a few minutes per
  hour of programme (Settings → TV → Room for ads), so the next programme still starts on time. When a programme falls
  behind anyway, xe-tube either **lets it run** into its break (and over, if it must; the next joins in progress) or
  **keeps to the clock** and skips ahead to where it should be.
- Lengths come from YouTube's Videos tab, the Internet Archive's runtimes and files (Archive films play from their MP4
  on the TV, so they can start part-way), your MP4 files' headers, and anything you've played.
- A channel that streams live shows its stream while it's on.

### Live streams from big playlists

A playlist of up to 40 streams puts each one on the TV by itself. A bigger one (thousands, say) adds none: it would
bury the guide. Its streams are in Live TV and search, and **Channels → Add live streams** lists every one that isn't a
channel yet, with a search box, a category and a playlist filter, **Tick all shown** and up to 500 at a time. A picked
stream becomes a channel after the last one; **Remove** takes it off again.

**What's on (programme guides).** A playlist can name an XMLTV programme guide in its header (iptv-org's do) and
each stream its channel in it. xe-tube reads that guide when the playlist is read (at most every 12 hours; big guides
are read piece by piece) and keeps the next day and a half for your streams. Where a stream has a match, its tile says
**Now: …** (hover for what's next), the TV bar shows the programme with its times, progress and what's next, and the
guide lays its programmes out like any other channel's. Guides are made by third parties and cover some countries far
better than others: a stream without a match shows "Live" as before.

The guide a playlist names often covers only some of its streams (iptv-org's names one US guide for every country).
**Sources → Programme guides** lists each guide with how its last read went and how many of your streams it covers,
and lets you **add guides of your own** (the address of any XMLTV file, .xml or .xml.gz, up to 12). Other guides use
their own channel ids, so streams are also matched by **name** (quality marks like "(1080p)" aside); a name two of a
guide's channels share matches neither, and names like "News" alone match nothing. Your guides go with you when you
move to another computer.

**Live TV** has a row per category with its first 24 channels and how many there are; **See all** (or **Every
channel**) opens the whole list as a grid, 60 at a time with Show more. The region, country, status and sort choice
at the top of the page applies to the rows, the full lists and the playlist pages alike, and is remembered.

**Sort every channel** (Channels) numbers them all again in one go: **by category** (then sources, your mixes and live
streams; the default), **by kind** (sources, then mixes, then live streams, each by category) or **by name**. Channels
that are switched off go last.

### Community live TV (iptv-org), optional

[iptv-org](https://github.com/iptv-org/iptv) is a community list of publicly available live streams from around the
world. It isn't part of xe-tube's lineup: nobody checks whether each stream may be shared, many are off the air or only
play in their own country. **Settings → Community live TV** turns it on (off by default); then **Sources → Community live
TV** adds its playlists by category (News, Sports, Kids…, put in our matching category) or by country (two letters),
one click each, and you pick the streams you want with **Add live streams**. Watch what you have the right to.

Sifting a big list: **Add live streams** filters by **region** and **country** (from each stream's entry, flag shown), by
category, playlist and name, and by **status**. Each stream shows what its list says (**Geo-blocked**, **Not 24/7**), and
**Check shown streams** asks every stream on show whether it answers from your computer, a few at a time: **Plays here**,
**Blocked here** (refused: kept to its country, or a login) or **Off the air**. Checks are kept for a day, by address,
so reading the list again keeps them; **Hide blocked and off-air** and **Only ones that played here** use them.

A playlist's own page and a category's live channels have the same bar: **region**, **country**, **status** and
**sort** (as listed, by country, or playing here first), plus **Check shown streams** for the tiles loaded. Each tile shows
its country and what's known about it. The choice stays for the next playlist page; **Show all** clears it.

Going through a playlist's page instead (Browse, or its source page): every stream has a **Guide** box on its tile. Tick
it and it's a channel after your last one; untick it and it's gone. Space or Enter ticks it from the keys.

## Shows

Found episode 1 of something? Its **show page** has every season and episode.

- **From titles.** After every read, xe-tube works out which show each video belongs to from how its source names them
  ("Wild Kratts FULL EPISODE | Mimic | PBS KIDS", "Kitchen Redo | Fixer to Fabulous | HGTV", "S14 E15", "2x03"). Two
  uploads of the same film aren't a show, and trailers aren't episodes. A video that's part of a show links to it, and
  its watch page has **Next: S1 E3 ›** and the show's other episodes beside it.
- **Internet Archive items that hold a whole show or season** ("Bonanza public domain episodes") become a list of
  episodes, each playing its own MP4: a few after each read (titles that suggest many episodes), and any item when you open it.
- **TVmaze** (Settings → Shows, on by default) fills a show page with its summary, artwork and every season and episode,
  marking which ones you can play here and which aren't in your sources. Only the show's name is sent to TVmaze
  (api.tvmaze.com, free, no account); a show matches when the names are the same and either its videos said they were
  episodes or TVmaze lists the source as its network. Show data from [TVmaze](https://www.tvmaze.com/) is CC BY-SA and
  credited on each page. Off = show pages from your own videos only.
- **Browse → Shows** lists every show; search finds shows before videos.

## The assistant

With [xe-agent](https://github.com/acidtumbleweed/xe-agent) running (your own AI gateway: your agents, budgets and
approvals), **✨ Assistant** organises channels and finds sources from your words: "make a channel of westerns and
noir", "find more official cooking channels". It looks things up itself (YouTube channels, Internet Archive
collections, what a source offers) and proposes changes; nothing changes until you press **Apply**. It only proposes
official, legal sources and never anything adult unless you turned adult content on.

## Moving to another computer

Settings → **Move to another computer** keeps everything xe-tube knows (settings, sources and what they listed,
channels and their mixes, live picks, what you watched, liked and hid, shows) in the encrypted **drive vault** on your
removable drive: the one vault all your xe apps share, kept by [xe-agent](https://github.com/acidtumbleweed/xe-agent).
**Save** sends the backup to xe-agent, which opens its own window: pick the drive and type the vault's password (or make
a vault there). On the other computer, plug the drive in and **Load**: it replaces what's there. xe-tube never sees the
password. Schedules, programme guides, stream checks and recent YouTube searches are made again on each computer;
folder sources point at the same paths, so they need those folders there too.

## On xe-widget's board

When **xe-widget** runs and you've allowed xe-tube there, xe-tube offers a **For you** widget: a slideshow of up to 8
videos it picked for you (the home page's For you row), with their pictures, turning every few seconds. Adult videos
never go there, whatever your setting. It's sent after xe-tube reads your sources (only when the picks changed, or every
half hour); a click on a slide opens xe-tube at that video (with xe-widget and phpxe-desktop 0.5.12 or newer;
before that it just opens xe-tube).

## Adding your own

Sources → Add a source. Anything you have the right to watch:

| Kind | What to type | What you get |
|---|---|---|
| YouTube | a channel address, `@handle`, channel id (`UC…`) or playlist address | its newest long-form videos (Shorts only when that's all it posts); tick **Live channel** for one that streams around the clock |
| Internet Archive | a collection (`feature_films`), its address, or a search | films and TV, most watched or newest first |
| IPTV playlist (M3U) | the playlist's address | its channels in Live TV; groups become categories; up to 40 go on the TV by themselves, pick from bigger ones in Channels → Add live streams |
| PeerTube | a site's address or a channel's (`…/c/name`), plus an optional search | that site's or channel's videos |
| Video feed | an RSS or Atom feed with video enclosures | its episodes |
| Folder | a folder on this computer | your video files, the folder names helping to sort them |
| Video library (18+) | built on its own page (Sources → Video library → Build it): the library's categories, tags, performers and studios, words, orientation, kind, length and order | an adult catalogue's videos in its own embedded player, a TV channel of its own; only offered while adult content is on |

Pick a category for the whole source, or leave **Sort each video** and xe-tube places each one by its genre labels,
title and tags.

**Adult content** is off. A source marked 18+, and anything a playlist or site marks as adult, stays hidden everywhere
(rows, categories, search, its own page) and there's no Adult category, until you turn it on in Settings and confirm
you're 18 or older. xe-tube's own lineup has none. After that first time, the **18+** button in the top bar shows and
hides it in one click (a red ring = shown), without asking again.

The **video library** kind is an adult catalogue reached through RapidAPI: sign up there, subscribe to the library's plan
(a free one exists) and give your RapidAPI key once, in Settings → Video library (or on the builder the first time). The
key is sent only as a header to that API, never shown on a page (Settings shows its last four characters), and travels
with a backup only inside the drive vault. A library source is made on the **builder** page: the library's own
categories (with their counts, a find box, up to 10), finders for tags, performers and studios that ask the library as
you type, words, orientation, kind (studio scenes or amateur), shortest and longest length and order; **Show what it
finds** previews the first matches, **Add it** reads it and gives it a TV channel. ✎ on its row in Sources opens it
again to change. You don't need a source to watch something: while adult content is on and a key is kept, the
**search box** searches the whole library too. Its matches show under your own results (most watched first, or newest,
longest…), a page at a time, and play at once without being added anywhere; **More like this** under a video asks for
similar ones, and **Make it a source…** carries the words to the builder. Settings → Video library → **Play search
results in my web browser** opens them there instead. Tick **Play its videos in my web browser** for a player that won't play inside xe-tube: picking one
opens it in your browser, and on the TV its channel shows a **Watch in browser** card. Its player
(another site's) starts with a click into it: its videos fill the whole window, with only a small Back / Open in
browser corner, and on the TV a click on the picture reaches it. The window lets such players keep their own cookies
(`window.thirdPartyCookies` in phpxe-desktop.json, phpxe-desktop 0.5.4 or later): without them it stops with a network
error once it starts. Its ad windows open in your web browser; if a video
still won't start here, **Open in browser** plays it there.

## How it learns

The first start asks what you like; those categories lead. After that, what you watch (and how far), like (👍), mark
**Not for me** (👎) or hide moves categories and channels up or down: the home page's rows, the order of channels in
each row and **For you** follow. Nothing leaves your computer. Settings → History forgets it.

Sources are read again every 3 hours while xe-tube is open (Settings changes it), a few at a time. YouTube is read
through its public feeds, the Archive through its search API: no accounts or keys.

## Working on it

```bash
composer install
```

```bash
composer build
```

```bash
XETUBE_DATA=/tmp/xetube PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8130 -t public public/index.php
```

```bash
composer test
```

Or run it as the app: `phpxe-desktop run .`. Behind a proxy, xe-tube's own requests use `HTTPS_PROXY` / `NO_PROXY` and
`SSL_CERT_FILE`.

| Where | What |
|---|---|
| `src/Sources.php` | adding, changing, removing and reading sources; `Store` (what a read keeps) |
| `src/Fetch/*.php` | one class per kind: `Resolve` (what was typed → a config) and `Fetch` (its items) |
| `src/Lineup.php` | the default lineup |
| `src/Categories.php` | the categories and how an item is sorted into one |
| `src/Taste.php` | marks (watched, progress, liked, hidden) and what you like from them |
| `src/Catalog.php` | what the page shows: home rows, categories, Live TV, search, an item |
| `src/Media.php` | playing files from folder sources (Range requests) |
| `src/Tv.php` | channels, their schedules, the guide and tuning in |
| `src/Networks.php` | which channels are one network's versions (folded into one guide row) |
| `src/Episodes.php` | reading show names, seasons and episodes from titles and file names |
| `src/Shows.php` | sorting a source's videos into shows, Archive items into episodes, asking TVmaze (`src/Fetch/TvMaze.php`) |
| `src/Duration.php` | running times from text and MP4 headers |
| `src/Widget.php` | the For you slideshow for xe-widget's board (pictures read once, cached, sent inside the slides) |
| `src/Backup.php` | moving to another computer: everything as one gzipped JSON file, kept in the drive vault through xe-agent |
| `src/Assistant.php` | the assistant: what it sees, its look-ups, checking and applying its proposals (`lib/XeAgent.php` = xe-agent's client) |
| `src/Views.php` | every screen drawn on the server: gathers the data and renders `pages/view/<name>` (GET /view/…) |
| `pages/view/*.html`, `components/*.html` | the screens and their parts as phpxe templates (`composer build` → build/) |
| `pages/index.html` | the shell, plus the small `<template data-tpl>` pieces the page fills in itself |
| `public/index.php` | the API and /view routes |
| `public/js/tube.js` | the page: puts views in place and wires them, the arrow-key remote (`spatial`), the players, the TV clock and channel keys, the assistant |

Releases: push a tag `v<version>` (the same as `phpxe-desktop.json`'s) and `.github/workflows/release.yml` builds and
signs one file per architecture (`bin/release.sh`).

## License

MIT. hls.js (public/vendor) is Apache-2.0.
