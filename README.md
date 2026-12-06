# xe-tube

Your own on-demand TV. xe-tube takes the sources you give it (YouTube channels and playlists, Internet Archive
collections, IPTV playlists, PeerTube sites, video feeds, folders of your own videos), sorts everything they offer into
categories, and lets you browse it like a cable box or a streaming service: a home page of rows under the programme
you're on, a channel guide, Live TV, Browse, search, and a player. The arrow keys work like a remote: they move the
highlight, Enter picks. It learns what you like from what you watch, like and hide. A [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop)
app: one file that brings its own PHP.

![Home](docs/screenshots/home.jpg)

| | |
|---|---|
| ![The guide](docs/screenshots/guide.jpg) | ![Browse](docs/screenshots/browse.jpg) |
| ![Live TV](docs/screenshots/live.jpg) | ![Sources](docs/screenshots/sources.png) |

## Out of the box

xe-tube starts with a lineup shaped like basic cable: about 90 free, official sources in 16 categories.

| Category | From |
|---|---|
| News (several live around the clock) | ABC News, CBS News, NBC News, Sky News, DW, France 24, Al Jazeera, CNN, Fox News, PBS NewsHour, Reuters, NHK World |
| Business | Bloomberg (live), CNBC, The Economist, Economics Explained |
| Sports | ESPN, NFL, NBA, MLB, NHL, FIFA, Olympics |
| Movies | Internet Archive feature films, film noir, sci-fi & horror and silent films; FilmRise (full movies), Movieclips, trailers |
| Classic TV, Animation | Internet Archive classic TV and cartoons, Cartoon Network |
| Comedy | SNL, Comedy Central, The Tonight Show, Jimmy Kimmel Live, Late Night, Team Coco |
| Kids & Family | PBS KIDS, Sesame Street, Bluey, Peppa Pig, CoComelon, Nickelodeon, Super Simple Songs, Blippi |
| Documentaries, History | DW Documentary, FRONTLINE, Real Stories, Free Documentary, PBS, Vox, HISTORY, Timeline, Kings and Generals, Prelinger Archives |
| Science & Nature | NASA (live), Nat Geo, BBC Earth, Discovery, Animal Planet, Smithsonian, Kurzgesagt, Veritasium, SciShow, PBS Space Time |
| Food, Home, Travel | Food Network, Bon Appétit, Tasty, America's Test Kitchen, Babish, Joshua Weissman, HGTV, TLC, This Old House, Architectural Digest, Expedia |
| Music, Tech & Gaming | NPR Music, COLORS, KEXP, Lofi Girl (live), MKBHD, Linus Tech Tips, The Verge, IGN, GameSpot |

Every one is the network's or creator's own channel, or public-domain film from the Internet Archive. Remove any of them
in Sources; **Restore the default lineup** puts them back. A new version of xe-tube adds the sources its lineup gained
and retires the ones it dropped, and never brings back one you removed.

## Classic TV

**TV guide** turns everything into numbered channels: each source is one (each entry of an IPTV playlist too), and you
can make your own in **Channels**, mixing sources, categories and words ("westerns": Movies + *western, cowboy*). Every
channel gets a schedule made on your computer for the next day (Settings: 6 hours to a week), topped up as it runs
out, so tuning in starts whatever is on part-way through, like real TV. Old favourites come round again least recently
aired first; new videos premiere first.

- **↑ / ↓** (or Page Up / Page Down) change channel, **digits** tune straight to one, **Backspace** goes back to the
  last, **G** opens the guide, **I** shows what's on.
- **Ads.** YouTube can play an ad, and its video stops while it does. Each slot has room for that: a few minutes per
  hour of programme (Settings → TV → Room for ads), so the next programme still starts on time. When a programme falls
  behind anyway, xe-tube either **lets it run** into its break (and over, if it must; the next joins in progress) or
  **keeps to the clock** and skips ahead to where it should be.
- Lengths come from YouTube's Videos tab, the Internet Archive's runtimes and files (Archive films play from their MP4
  on the TV, so they can start part-way), your MP4 files' headers, and anything you've played.
- A channel that streams live shows its stream while it's on.

## The assistant

With [xe-agent](https://github.com/acidtumbleweed/xe-agent) running (your own AI gateway: your agents, budgets and
approvals), **✨ Assistant** organises channels and finds sources from your words: "make a channel of westerns and
noir", "find more official cooking channels". It looks things up itself (YouTube channels, Internet Archive
collections, what a source offers) and proposes changes; nothing changes until you press **Apply**. It only proposes
official, legal sources and never anything adult unless you turned adult content on.

## Adding your own

Sources → Add a source. Anything you have the right to watch:

| Kind | What to type | What you get |
|---|---|---|
| YouTube | a channel address, `@handle`, channel id (`UC…`) or playlist address | its newest long-form videos (Shorts only when that's all it posts); tick **Live channel** for one that streams around the clock |
| Internet Archive | a collection (`feature_films`), its address, or a search | films and TV, most watched or newest first |
| IPTV playlist (M3U) | the playlist's address | its channels in Live TV; groups become categories |
| PeerTube | a site's address or a channel's (`…/c/name`), plus an optional search | that site's or channel's videos |
| Video feed | an RSS or Atom feed with video enclosures | its episodes |
| Folder | a folder on this computer | your video files, the folder names helping to sort them |

Pick a category for the whole source, or leave **Sort each video** and xe-tube places each one by its genre labels,
title and tags.

**Adult content** is off. A source marked 18+, and anything a playlist or site marks as adult, stays hidden everywhere
(rows, categories, search, its own page) and there's no Adult category, until you turn it on in Settings and confirm
you're 18 or older. xe-tube's own lineup has none.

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
| `src/Duration.php` | running times from text and MP4 headers |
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
