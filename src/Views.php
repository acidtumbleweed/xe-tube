<?php

namespace XeTube;

use XeTube\Fetch\Library;

use XeTube\Fetch\YouTube;

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use Closure;

/**
 * The page's views, drawn on the server: phpxe pages in pages/view/ (built into build/view/) made of the components in
 * components/, fetched by js/tube.js as HTML (GET /view/<name>). This class gets each view's data ready for its template
 * (words, times in the person's time zone, links, percentages), so templates only place values; phpxe escapes them.
 * What the page needs to act on (how to play an item, where a channel is) rides along in a data-* attribute as JSON.
 */
final class Views
{
    private ?AssemblyLoader $loader = null;
    private \DateTimeZone $zone;

    /**
     * @param Closure(): Catalog $catalog
     * @param Closure(): Tv $tv
     */
    public function __construct(private string $build, private Closure $catalog, private Closure $tv, private Sources $sources,
        private Settings $settings, private bool $desktop = false, string $zone = '', private ?int $now = null, private ?Shows $shows = null)
    {
        $this->zone = new \DateTimeZone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : date_default_timezone_get());
    }

    /** A view by its address (/view/<name>[/<id>]) and query; SourceError when there's no such thing. */
    public function Draw(string $path, array $q): string
    {
        $page = max(0, (int)($q['page'] ?? 0));
        if (!preg_match('~^([a-z\-]+)(?:/([^/]+))?$~', $path, $m))
            throw new SourceError('No such thing.');
        $arg = $m[2] ?? '';
        return match ($m[1]) {
            'home' => $this->Render('view/home', $this->Home()),
            'categories' => $this->Render('view/categories', $this->Browse()),
            'category' => $page > 0 ? $this->Render('view/more', $this->CategoryMore($arg, $page)) : $this->Render('view/category', $this->Category($arg, $q)),
            'live' => $arg === '' ? $this->Render('view/live', $this->Live($q))
                : ($page > 0 ? $this->Render('view/more', $this->LiveMore($arg, $page, $q)) : $this->Render('view/live-list', $this->LiveList($arg, $q))),
            'source' => $page > 0 ? $this->Render('view/more', $this->SourceMore((int)$arg, $page, $q)) : $this->Render('view/source', $this->Source((int)$arg, $q)),
            'search' => $this->Render('view/search', $this->Search((string)($q['q'] ?? ''))),
            'watch' => $this->Render('view/watch', $this->Watch((int)$arg)),
            'show' => isset($q['season']) ? $this->Render('view/show-season', $this->ShowSeason((int)$arg, (string)$q['season']))
                : $this->Render('view/show', $this->Show((int)$arg)),
            'shows' => $this->Render('view/shows', $this->ShowList()),
            'actions' => $this->Render('view/actions', ['it' => $this->Actions(($this->catalog)()->Item((int)$arg))]),
            'guide' => $this->Render('view/guide', $this->Guide(isset($q['from']) && $q['from'] !== '' ? (int)$q['from'] : null, (int)($q['watching'] ?? 0))),
            'tv' => $this->Render('view/tv', $this->Tune((int)$arg)),
            'channels' => $this->Render('view/channels', $this->Channels()),
            'live-pick' => $this->Render('view/live-pick', $this->LivePick()),
            'channel-form' => $this->Render('view/channel-form', $this->ChannelForm($arg === '' ? null : (int)$arg)),
            'sources' => $this->Render('view/sources', $this->SourcesPage()),
            'library' => $this->Render('view/library', $this->LibraryPage($arg === '' ? null : (int)$arg)),
            'library-results' => $this->Render('view/library-results', $this->LibraryResults((string)($q['q'] ?? ''), max(1, (int)($q['page'] ?? 1)), (string)($q['sort'] ?? 'popular'))),
            'library-watch' => $this->Render('view/library-watch', $this->LibraryWatch($arg)),
            'library-related' => $this->Render('view/library-results', ['tiles' => array_map([$this, 'LibCard'], $this->sources->LibraryRelated($arg)),
                'q' => '', 'next' => 0, 'count' => '', 'sorts' => [], 'first' => false, 'empty' => 'Nothing like it found.']),
            'youtube' => $this->Render('view/youtube', $this->YouTubePage(trim((string)($q['q'] ?? '')))),
            'source-row' => $this->Render('view/source-row', ['s' => $this->SourceRow($this->sources->Get((int)$arg) ?? throw new SourceError('There\'s no such source.'), $this->SourceCategories())]),
            'settings' => $this->Render('view/settings', $this->SettingsPage()),
            'onboarding' => $this->Render('view/onboarding', ['categories' => array_values(array_filter(($this->catalog)()->Categories(), fn($c) => $c['slug'] !== Categories::ADULT))]),
            default => throw new SourceError('No such thing.'),
        };
    }

    public function Render(string $page, array $vars): string
    {
        $this->loader ??= new AssemblyLoader($this->build, new PhpImporter());
        $ctx = $this->loader->Context($page);
        foreach ($vars as $k => $v)
            $ctx->Set($k, $v);
        return $ctx->Render();
    }

    // region words and times

    public static function Plural(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }

    /** 1:02:03 or 4:05 ('' for nothing). */
    public static function Clock(int|float $sec): string
    {
        $sec = (int)round($sec);
        if ($sec <= 0)
            return '';
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        return ($h ? $h . ':' . str_pad((string)$m, 2, '0', STR_PAD_LEFT) : $m) . ':' . str_pad((string)($sec % 60), 2, '0', STR_PAD_LEFT);
    }

    public function Ago(int $ts): string
    {
        if ($ts <= 0)
            return '';
        $s = $this->Now() - $ts;
        if ($s < 0)
            return '';
        if ($s < 60)
            return 'just now';
        if ($s < 3600)
            return self::Plural(max(1, (int)round($s / 60)), 'minute', 'minutes') . ' ago';
        if ($s < 86400)
            return self::Plural((int)round($s / 3600), 'hour', 'hours') . ' ago';
        if ($s < 86400 * 30)
            return self::Plural((int)round($s / 86400), 'day', 'days') . ' ago';
        return $this->Date($ts, $s < 86400 * 365 ? 'M j' : 'Y');
    }

    /** 9:30 PM in the person's time zone. */
    public function Hm(int $ts): string
    {
        return $this->Date($ts, 'g:i A');
    }

    private function Date(int $ts, string $format): string
    {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone($this->zone)->format($format);
    }

    private function Now(): int
    {
        return $this->now ?? time();
    }

    /** A URL safe inside CSS url('…') in a style attribute: no quote, bracket, backslash or space survives. */
    private static function CssUrl(string $url): string
    {
        return str_replace(["'", '"', '(', ')', '\\', ' ', "\n", "\r"], ['%27', '%22', '%28', '%29', '%5C', '%20', '', ''], $url);
    }

    private static function Json(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    // endregion

    // region cards

    /** A catalogue card ready for item-card / item-mini / item-thumb. */
    public function Card(array $it): array
    {
        $live = $it['type'] === 'live';
        $when = $live ? 'Live now' : $this->Ago((int)$it['published']);
        return $it + [
            'live' => $live,
            'logo' => $live && $it['sourceKind'] === 'm3u',
            'ph' => $live ? '📺' : '▶',
            'dur' => $live ? '' : self::Clock((int)$it['duration']),
            'pct' => $it['progress'] > 0.02 ? (int)round($it['progress'] * 100) : 0,
            'faded' => $it['watched'] && $it['progress'] < 0.05,
            'when' => $when,
            'meta' => implode(' · ', array_filter([$it['source'], $when])),
            'onNow' => '',
            'place' => $live && ($it['country'] ?? '') !== '' ? ['flag' => Regions::Flag($it['country']), 'code' => strtoupper($it['country']), 'name' => Regions::Name($it['country'])] : null,
            'state' => $live ? self::StreamState($it) : null,
        ];
    }

    /** A stream's tag on its tile: what a check from here found, else what its list says. */
    private static function StreamState(array $it): ?array
    {
        if (($it['checked'] ?? '') !== '')
            return ['key' => $it['checked'], 'label' => Tv::STATUS[$it['checked']] ?? $it['checked']];
        return !empty($it['geo']) ? ['key' => 'geo', 'label' => 'Geo-blocked'] : null;
    }

    /**
     * Tiles; a playlist's stream also gets its box for the guide (`guide`: on, number), and what it's showing when its
     * programme guide says (`Epg`: "Now: …" in place of "Live now", the next one in `onNext`).
     */
    private function Cards(array $items): array
    {
        $cards = array_map([$this, 'Card'], $items);
        $keys = array_filter(array_map(fn($c) => $c['live'] ? (string)($c['epg'] ?? '') : '', $cards));
        if ($keys)
        {
            $nn = ($this->tv)()->Epg()->NowNext($keys);
            foreach ($cards as &$c)
            {
                $p = $c['live'] && ($c['epg'] ?? '') !== '' ? ($nn[Epg::Key($c['epg'])] ?? null) : null;
                if ($p === null || $p['now'] === null)
                    continue;
                $c['when'] = 'Now: ' . $p['now']['title'];
                $c['meta'] = implode(' · ', array_filter([$c['source'], $c['when']]));
                $c['onNow'] = $p['now']['title'] . ' (until ' . $this->Hm($p['now']['endsAt']) . ')' . ($p['next'] ? "\nNext: {$p['next']['title']} at " . $this->Hm($p['next']['startsAt']) : '');
            }
            unset($c);
        }
        $sids = array_unique(array_map(fn($c) => $c['sourceId'], array_filter($cards, fn($c) => $c['logo'])));
        if (!$sids)
            return $cards;
        $on = ($this->tv)()->LiveOnGuide($sids);
        foreach ($cards as &$c)
            if ($c['logo'])
            {
                $n = $on[$c['sourceId'] . '|' . $c['extId']] ?? 0;
                $c['guide'] = ['on' => $n > 0, 'title' => $n > 0 ? "On the guide as channel $n: click to take it off" : 'Put it on the guide as a channel'];
            }
        return $cards;
    }

    // endregion

    // region browsing

    private function NavCategories(): array
    {
        return array_values(array_filter(($this->catalog)()->Categories(), fn($c) => $c['count'] > 0));
    }

    /** Browse: a tile per category that has anything in it. */
    private function Browse(): array
    {
        $cats = array_map(fn($c) => $c + ['hue' => crc32($c['slug']) % 360, 'items' => self::Plural($c['count'], 'video', 'videos')], $this->NavCategories());
        return ['categories' => $cats, 'count' => self::Plural(count($cats), 'category', 'categories')];
    }

    private function Home(): array
    {
        $d = ($this->catalog)()->Home();
        $hero = $d['hero'] === null ? null : $this->Card($d['hero']);
        if ($hero !== null)
        {
            $hero['kicker'] = $hero['live'] ? '● Live now' : Categories::Label($hero['category']);
            $hero['heroMeta'] = $hero['source'] . ($hero['published'] ? ' · ' . $this->Ago($hero['published']) : '');
            $hero['bg'] = "background-image:url('" . self::CssUrl(str_replace('hqdefault', 'maxresdefault', $hero['thumb'])) . "'), url('" . self::CssUrl($hero['thumb']) . "')";
        }
        return [
            'hero' => $hero,
            'rows' => array_map(fn($r) => ['items' => $this->Cards($r['items']), 'icon' => $r['icon'] ?? '', 'link' => $r['link'] ?? ''] + $r, $d['rows']),
            'onboard' => !$this->settings->All()['onboarded'],
        ];
    }

    private function Category(string $slug, array $q = []): array
    {
        $d = ($this->catalog)()->Category($slug, 0, $q);
        return [
            'title' => $d['title'],
            'icon' => $d['icon'],
            'chips' => count($d['sources']) > 1 ? $d['sources'] : [],
            'live' => $this->Cards($d['live']),
            'bar' => $d['facets'] ? $this->LiveBar($d['facets'], $d['liveFilter']) : null,
            'items' => $this->Cards($d['items']),
            'next' => $d['more'] ? '/view/category/' . rawurlencode($slug) . '?page=1' : '',
        ];
    }

    private function CategoryMore(string $slug, int $page): array
    {
        $d = ($this->catalog)()->Category($slug, $page);
        return ['items' => $this->Cards($d['items']), 'next' => $d['more'] ? '/view/category/' . rawurlencode($slug) . '?page=' . ($page + 1) : ''];
    }

    private function Live(array $q = []): array
    {
        $d = ($this->catalog)()->LiveGuide($q);
        $groups = array_map(fn($g) => ['title' => $g['title'] . ' · ' . number_format($g['count']), 'icon' => $g['icon'], 'items' => $this->Cards($g['items']),
            'link' => $g['count'] > count($g['items']) ? '#/live/' . rawurlencode($g['slug']) : ''], $d['groups']);
        return ['groups' => $groups, 'count' => self::Plural($d['total'], 'channel', 'channels') . ' on now', 'all' => $d['total'] > Catalog::ROW,
            'bar' => $d['facets'] ? $this->LiveBar($d['facets'], $d['live']) : null];
    }

    private function LiveList(string $slug, array $q = []): array
    {
        $d = ($this->catalog)()->LiveList($slug, 0, $q);
        return ['title' => $d['title'], 'icon' => $d['icon'], 'items' => $this->Cards($d['items']),
            'next' => $d['more'] ? '/view/live/' . rawurlencode($slug) . '?' . http_build_query(['page' => 1] + array_filter($d['live'])) : '',
            'bar' => $d['facets'] ? $this->LiveBar($d['facets'], $d['live']) : null];
    }

    private function LiveMore(string $slug, int $page, array $q = []): array
    {
        $d = ($this->catalog)()->LiveList($slug, $page, $q);
        return ['items' => $this->Cards($d['items']), 'next' => $d['more'] ? '/view/live/' . rawurlencode($slug) . '?' . http_build_query(['page' => $page + 1] + array_filter($d['live'])) : ''];
    }

    private function Source(int $id, array $q = []): array
    {
        $d = ($this->catalog)()->Source($id, 0, $q);
        return [
            'name' => $d['name'],
            'category' => $d['category'] ? ['slug' => $d['category'], 'label' => Categories::Label($d['category'])] : null,
            'site' => preg_match('~^https?://~', $d['address']) ? $d['address'] : '',
            'items' => $this->Cards($d['items']),
            'next' => $d['more'] ? "/view/source/$id?" . http_build_query(['page' => 1] + array_filter($d['live'])) : '',
            'bar' => $d['facets'] ? $this->LiveBar($d['facets'], $d['live']) : null,
        ];
    }

    private function SourceMore(int $id, int $page, array $q = []): array
    {
        $d = ($this->catalog)()->Source($id, $page, $q);
        return ['items' => $this->Cards($d['items']), 'next' => $d['more'] ? "/view/source/$id?" . http_build_query(['page' => $page + 1] + array_filter($d['live'])) : ''];
    }

    /** The bar over a page of playlist streams: region, country, status, sort (the chosen ones selected), and Check. */
    private function LiveBar(array $facets, array $f): array
    {
        $regions = [];
        foreach (Regions::NAMES as $code => $name)
            if (isset($facets['regions'][$code]))
                $regions[] = ['code' => $code, 'label' => "$name ({$facets['regions'][$code]})", 'sel' => $f['region'] === $code];
        $names = [];
        foreach ($facets['countries'] as $c => $n)
            $names[$c] = Regions::Name($c);
        asort($names);
        $countries = [];
        foreach ($names as $c => $name)
            $countries[] = ['code' => $c, 'region' => Regions::Region($c), 'label' => Regions::Flag($c) . " $name ({$facets['countries'][$c]})", 'sel' => $f['country'] === $c,
                'hide' => $f['region'] !== '' && Regions::Region($c) !== $f['region']];
        $opts = fn(array $all, string $now) => array_map(fn($k, $v) => ['code' => $k, 'label' => $v, 'sel' => $k === $now], array_keys($all), $all);
        return ['regions' => $regions, 'countries' => $countries, 'statuses' => $opts(Catalog::LIVE_STATUS, $f['status']),
            'sorts' => $opts(Catalog::LIVE_SORTS, $f['sort']), 'any' => (bool)array_filter($f),
            'total' => self::Plural($facets['total'], 'stream', 'streams')];
    }

    private function Search(string $q): array
    {
        $items = $this->Cards(($this->catalog)()->Search($q));
        $shows = $q === '' ? [] : array_map([$this, 'ShowTile'], ($this->catalog)()->Shows($q, 24));
        // The video library is searched too (adult on, a key kept): its part loads on its own (`library-results`).
        return ['q' => $q, 'items' => $items, 'shows' => $shows, 'count' => self::Plural(count($items), 'result', 'results'),
            'library' => $q !== '' && $this->sources->LibrarySearchable()];
    }

    /** A page of the whole library's matches for the search box (tiles, how many, the next page, the order). */
    private function LibraryResults(string $q, int $page, string $sort): array
    {
        $sort = in_array($sort, Library::SORTS, true) ? $sort : 'popular';
        $found = $this->sources->LibrarySearch($q, $page, $sort);
        $per = 24;
        $more = count($found['items']) >= $per && ($found['total'] === null || $page * $per < $found['total']);
        $labels = ['newest' => 'Newest', 'popular' => 'Most watched', 'longest' => 'Longest', 'oldest' => 'Oldest', 'shortest' => 'Shortest'];
        return [
            'q' => $q,
            'tiles' => array_map([$this, 'LibCard'], $found['items']),
            'next' => $more ? $page + 1 : 0,
            'first' => $page === 1,
            'count' => $found['total'] !== null ? number_format($found['total']) . ' in the library' : '',
            'sorts' => array_map(fn($v) => ['value' => $v, 'label' => $labels[$v], 'selected' => $v === $sort], Library::SORTS),
            'empty' => 'Nothing in the library matches that.',
        ];
    }

    /** A library video's tile (opens #/lv/<id>: played without being added anywhere). */
    private function LibCard(array $it): array
    {
        return ['id' => $it['ext_id'], 'title' => $it['title'], 'thumb' => $it['thumb'], 'ph' => '▶', 'dur' => self::Clock($it['duration']),
            'logo' => false, 'live' => false, 'state' => null, 'place' => null, 'pct' => 0, 'guide' => null,
            'meta' => mb_strimwidth($it['tags'], 0, 70, '…')];
    }

    /** One library video, played from the search (no source: nothing is stored but the search's memory of it). */
    private function LibraryWatch(string $id): array
    {
        $it = $this->sources->LibraryVideo($id) ?? throw new SourceError('The library doesn\'t have that video any more.');
        return [
            'it' => $this->LibCard($it) + ['description' => $it['description'], 'when' => $it['published'] ? $this->Ago($it['published']) : ''],
            'player' => self::Json(['id' => 0, 'type' => 'video', 'title' => $it['title'], 'thumb' => $it['thumb'], 'play' => $it['play'], 'embed' => null,
                'resume' => 0, 'external' => self::External($it['play'])]),
            'tags' => ($it['names'] ?? []) ? '' : $it['tags'],
            'names' => array_map(fn($n) => ['name' => $n, 'href' => '#/search/' . rawurlencode($n)], $it['names'] ?? []),
        ];
    }

    // endregion

    // region watching

    private function Watch(int $id): array
    {
        $it = ($this->catalog)()->Item($id);
        $card = $this->Card($it);
        $m = $it['mark'];
        $resume = $m['length'] > 0 && $m['position'] > 30 && $m['position'] < $m['length'] * 0.92 ? (int)floor($m['position']) : 0;
        if ($it['type'] === 'video' && $it['sourceKind'] === 'archive' && $this->shows !== null && $it['episodes'] === null)
        {
            // An Archive item may hold a whole show or season: looked into once, the first time it's opened.
            try
            {
                if ($this->shows->Expand($id) > 1)
                {
                    $this->shows->Retag($it['sourceId']);
                    $it = ($this->catalog)()->Item($id);
                    $card = $this->Card($it);
                }
            }
            catch (SourceError)
            {
            }
        }
        $show = null;
        $episodes = [];
        if ($it['show'] !== null)
        {
            $episodes = $this->Cards($it['episodeList']);
            $at = array_search($id, array_column($episodes, 'id'), true);
            $next = $at === false ? null : ($episodes[$at + 1] ?? null);
            $show = $it['show'] + ['label' => $this->EpisodeLabel($it['season'], $it['episode'], true), 'count' => self::Plural(count($episodes), 'video', 'videos'),
                'nextId' => $next['id'] ?? 0, 'nextLabel' => $next === null ? '' : ($this->EpisodeLabel($next['season'], $next['episode']) ?: 'the next one')];
            foreach ($episodes as &$e)
            {
                $e['current'] = $e['id'] === $id;
                $e['when'] = $this->EpisodeLabel($e['season'], $e['episode']) ?: $e['when'];
                $e['title'] = $e['epTitle'] !== '' ? $e['epTitle'] : $e['title'];
            }
            unset($e);
            // The ones around this one, so a long show's list starts where you are.
            $from = $at === false ? 0 : max(0, $at - 3);
            $episodes = array_slice($episodes, $from, 40);
        }
        return [
            'it' => $card + ['categoryLabel' => Categories::Label($it['category']), 'description' => (string)$it['description']],
            'show' => $show,
            'episodes' => $episodes,
            'actions' => $this->Actions($it),
            'more' => $this->Cards($it['more']),
            'similar' => $this->Cards($it['similar']),
            'player' => self::Json(['id' => $it['id'], 'type' => $it['type'], 'title' => $it['title'], 'thumb' => (string)$it['thumb'], 'play' => $it['play'], 'embed' => $it['embed'],
                'resume' => $resume, 'external' => self::External($it['play'] ?? [])]),
        ];
    }

    /** "S14 E15", or with $long "Season 14 · Episode 15" ('' when it has no numbers). */
    private function EpisodeLabel(?int $season, ?int $episode, bool $long = false): string
    {
        if ($long)
            return implode(' · ', array_filter([$season !== null ? "Season $season" : '', $episode !== null ? "Episode $episode" : '']));
        return trim(($season !== null ? "S$season " : '') . ($episode !== null ? "E$episode" : ''));
    }

    // endregion

    // region shows

    /** A show tile: its picture (TVmaze's backdrop/poster, else a video's), name, how many videos. */
    private function ShowTile(array $sh): array
    {
        return $sh + ['image' => $sh['thumb'] ?: $sh['poster'], 'videos' => self::Plural($sh['count'], 'video', 'videos'),
            'icon' => Categories::ALL[$sh['category']][1] ?? '📺'];
    }

    private function ShowList(): array
    {
        $shows = array_map([$this, 'ShowTile'], ($this->catalog)()->Shows());
        return ['shows' => $shows, 'count' => self::Plural(count($shows), 'show', 'shows')];
    }

    /**
     * A show's page: what TVmaze says (when it's on and knows it) with every season and episode, each marked playable
     * when one of your videos is it (same season and episode, or the same title); your other videos of it after.
     * Without TVmaze, the seasons and episodes your videos say.
     */
    /** One season's episodes, for its tab (the page draws only the season it opens on). */
    private function ShowSeason(int $id, string $key): array
    {
        foreach ($this->Show($id, true)['tabs'] as $t)
            if ($t['key'] === $key)
                return ['t' => $t];
        throw new SourceError('There\'s no such season.');
    }

    private function Show(int $id, bool $allRows = false): array
    {
        if ($this->shows !== null && $this->settings->TvMaze())
            $this->shows->Lookup($id);
        $row = $this->shows?->Get($id);
        $items = $this->Cards(($this->catalog)()->ShowItems($id));
        if ($row === null || $items === [])
            throw new SourceError('There\'s no such show.');
        $tv = $this->settings->TvMaze() ? $row['tvmaze'] : null;

        $bySE = [];
        $byName = [];
        foreach ($items as $k => $it)
        {
            if ($it['season'] !== null && $it['episode'] !== null)
                $bySE[$it['season'] . ':' . $it['episode']] ??= $k;
            foreach (preg_split('~\s+/\s+~u', $it['epTitle']) as $part)
                if (strlen($n = Episodes::Key($part)) >= 4)
                    $byName[$n] ??= $k;
        }
        $used = [];
        $seasons = [];
        foreach ($tv['episodes'] ?? [] as $e)
        {
            $k = $bySE[$e['season'] . ':' . $e['number']] ?? null;
            if ($k === null || isset($used[$k]))
            {
                $n = Episodes::Key($e['name']);
                $k = strlen($n) >= 4 ? ($byName[$n] ?? null) : null;
                if ($k !== null && isset($used[$k]))
                    $k = null;
            }
            if ($k !== null)
                $used[$k] = true;
            $seasons[$e['season']][] = $this->EpisodeRow($k === null ? null : $items[$k], $e);
        }
        $extra = [];
        foreach ($items as $k => $it)
            if (!isset($used[$k]))
            {
                if ($it['season'] !== null || $it['episode'] !== null)
                    $seasons[$it['season'] ?? 0][] = $this->EpisodeRow($it, null);
                else
                    $extra[] = $it;
            }
        ksort($seasons);
        $next = null;
        $tabs = [];
        foreach ($seasons as $n => $rows)
        {
            usort($rows, fn($a, $b) => [$a['number'] ?? PHP_INT_MAX, $a['id'] ?? 0] <=> [$b['number'] ?? PHP_INT_MAX, $b['id'] ?? 0]);
            $here = count(array_filter($rows, fn($r) => $r['id'] !== null));
            foreach ($rows as $r)
                if ($r['id'] !== null && ($next === null || ($next['watched'] && !$r['watched'])))
                    $next = $r + ['season' => $n];
            $tabs[] = ['key' => "s$n", 'label' => $n > 0 ? "Season $n" : ($tv ? 'More episodes' : 'Episodes'), 'rows' => $rows,
                'count' => $tv ? self::Plural(count($rows), 'episode', 'episodes') . ($here ? " · $here here" : '') : self::Plural(count($rows), 'episode', 'episodes'),
                'here' => $here];
        }
        if ($next === null && $extra)
            $next = ['id' => $extra[0]['id'], 'label' => '', 'watched' => false, 'season' => null];
        $pick = $next !== null && $next['season'] !== null ? 's' . $next['season'] : ($tabs[0]['key'] ?? '');
        foreach ($tabs as &$t)
        {
            $t['on'] = $t['key'] === $pick;
            $t['off'] = !$t['on'];
            // Other seasons come when their tab is picked (a long show has thousands of episodes).
            $t['lazy'] = !$t['on'] && !$allRows;
            if ($t['lazy'])
                $t['rows'] = [];
        }
        unset($t);

        $first = $items[0];
        $backdrop = $tv['backdrop'] ?? '' ?: str_replace('hqdefault', 'maxresdefault', $first['thumb']);
        $years = '';
        if (!empty($tv['premiered']))
            $years = substr($tv['premiered'], 0, 4) . ($tv['ended'] ? '–' . substr($tv['ended'], 0, 4) : ($tv['status'] === 'Running' ? '–' : ''));
        $sources = array_values(array_unique(array_column($items, 'source')));
        return [
            'show' => [
                'id' => $id,
                'name' => $tv['name'] ?? $row['name'],
                'poster' => $tv['poster'] ?? '',
                'bg' => $backdrop !== '' ? "background-image:url('" . self::CssUrl($backdrop) . "'), url('" . self::CssUrl($first['thumb']) . "')" : '',
                'kicker' => $tv['network'] ?? '' ?: Categories::Label($first['category']),
                'meta' => implode(' · ', array_filter([$years, implode(', ', array_slice($tv['genres'] ?? [], 0, 3)),
                    count(array_filter(array_keys($seasons))) > 1 ? self::Plural(count(array_filter(array_keys($seasons))), 'season', 'seasons') : '',
                    self::Plural(count($items), 'video', 'videos') . ' here'])),
                'summary' => (string)($tv['summary'] ?? ''),
                'from' => 'From ' . implode(', ', array_slice($sources, 0, 3)),
                'credit' => (string)($tv['url'] ?? ''),
            ],
            'play' => $next === null ? null : ['id' => $next['id'], 'label' => trim((!$next['watched'] && $this->AnyWatched($items) ? '▶ Continue ' : '▶ Play ') . $next['label'])],
            'tabs' => $tabs,
            'many' => count($tabs) > 1,
            'extra' => $extra,
            'extraTitle' => $tabs ? 'More videos' : 'Videos',
            // Nothing in the seasons plays here: your own videos of it come first.
            'extraFirst' => $extra && !array_filter($tabs, fn($t) => $t['here'] > 0),
        ];
    }

    private function AnyWatched(array $items): bool
    {
        foreach ($items as $it)
            if ($it['watched'] || $it['pct'] > 0)
                return true;
        return false;
    }

    /** One episode on a show page: TVmaze's facts (when it has them), your video of it (when you have one). */
    private function EpisodeRow(?array $it, ?array $e): array
    {
        $season = $e['season'] ?? $it['season'] ?? null;
        $number = $e['number'] ?? $it['episode'] ?? null;
        $air = !empty($e['airdate']) ? (new \DateTimeImmutable($e['airdate']))->format('M j, Y') : '';
        $mins = !empty($e['runtime']) ? $e['runtime'] . ' min' : '';
        return [
            'id' => $it['id'] ?? null,
            'number' => $number,
            'num' => $number !== null ? (string)$number : '',
            'label' => $this->EpisodeLabel($season, $number),
            'name' => ($e['name'] ?? '') !== '' ? $e['name'] : (($it['epTitle'] ?? '') !== '' ? $it['epTitle'] : ($it['title'] ?? '')),
            'meta' => implode(' · ', array_filter([$air, $it !== null ? ($it['dur'] ?: $mins) : $mins, $it !== null && $e === null ? $it['source'] : ''])),
            'summary' => (string)($e['summary'] ?? ''),
            'image' => ($it['thumb'] ?? '') ?: ($e['image'] ?? ''),
            'pct' => $it['pct'] ?? 0,
            'watched' => (bool)($it['watched'] ?? false),
            'missing' => $it === null,
        ];
    }

    // endregion

    // region watching

    /** The Like / Not for me / Hide buttons' state, and where it can be opened outside. */
    private function Actions(array $it): array
    {
        $m = $it['mark'];
        return ['id' => $it['id'], 'liked' => $m['liked'], 'hidden' => $m['hidden'], 'external' => self::External($it['play'] ?? [])];
    }

    /** Where an item plays on its own site ('' when nowhere). */
    public static function External(array $p): string
    {
        return match ($p['kind'] ?? '') {
            'youtube' => 'https://www.youtube.com/watch?v=' . ($p['id'] ?? ''),
            'iframe' => isset($p['page']) ? (string)$p['page'] : str_replace(['/videos/embed/', '/embed/'], ['/w/', '/details/'], (string)($p['url'] ?? '')),
            'hls', 'file' => (string)($p['url'] ?? ''),
            default => '',
        };
    }

    // endregion

    // region TV

    /**
     * The guide: channels × three hours, each slot placed in % of the width; runs of short videos drawn as one block.
     * $watching = the channel on now (its row is lit). A network's versions (`Networks`) sit together: the lead (the one
     * being watched, else the first) where the first of them is, the others folded under it (`fold` on the lead).
     */
    private function Guide(?int $from, int $watching = 0): array
    {
        $d = ($this->tv)()->Guide($from, 3);
        $span = $d['to'] - $d['from'];
        $pct = fn(int $t) => max(0, min(100, ($t - $d['from']) / $span * 100));
        $now = $d['now'];
        $ticks = [];
        for ($t = $d['from']; $t < $d['to']; $t += 1800)
            $ticks[] = ['left' => round($pct($t), 3), 'label' => $this->Hm($t)];
        $channels = [];
        foreach ($d['channels'] as $c)
        {
            $blocks = [];
            if ($c['live'] !== null && $c['programmes'])
                // A live stream whose guide is known: its programmes, like a scheduled channel's slots.
                foreach ($c['programmes'] as $p)
                    $blocks[] = [
                        'kind' => 'slot', 'clips' => false,
                        'on' => $p['startsAt'] <= $now && $now < $p['endsAt'],
                        'past' => $p['endsAt'] <= $now,
                        'left' => round($pct($p['startsAt']), 3),
                        'width' => round($pct($p['endsAt']) - $pct($p['startsAt']), 3),
                        'title' => $p['title'],
                        'when' => $this->Hm($p['startsAt']),
                        'range' => $this->Hm($p['startsAt']) . ' – ' . $this->Hm($p['endsAt']),
                        'thumb' => (string)$c['live']['thumb'], 'watch' => '',
                        'info' => trim(implode("\n", array_filter([$p['subtitle'], $p['category'], $p['description']]))) ?: $c['live']['source'],
                    ];
            elseif ($c['live'] !== null)
                $blocks[] = ['kind' => 'live', 'title' => $c['live']['title'], 'range' => 'Live now', 'thumb' => (string)$c['live']['thumb'], 'info' => $c['live']['source']];
            elseif (!$c['slots'])
                $blocks[] = ['kind' => 'empty'];
            else
            {
                $groups = [];
                foreach ($c['slots'] as $sl)
                {
                    $narrow = $pct($sl['endsAt']) - $pct($sl['startsAt']) < 4.5;
                    $last = count($groups) - 1;
                    if ($narrow && $last >= 0 && $groups[$last]['narrow'] && $groups[$last]['endsAt'] === $sl['startsAt'])
                    {
                        $groups[$last]['items'][] = $sl;
                        $groups[$last]['endsAt'] = $sl['endsAt'];
                    }
                    else
                        $groups[] = ['narrow' => $narrow, 'startsAt' => $sl['startsAt'], 'endsAt' => $sl['endsAt'], 'items' => [$sl]];
                }
                foreach ($groups as $g)
                {
                    $one = count($g['items']) === 1 ? $g['items'][0] : null;
                    $blocks[] = [
                        'kind' => 'slot',
                        'clips' => $one === null,
                        'on' => $g['startsAt'] <= $now && $now < $g['endsAt'],
                        'past' => $g['endsAt'] <= $now,
                        'left' => round($pct($g['startsAt']), 3),
                        'width' => round($pct($g['endsAt']) - $pct($g['startsAt']), 3),
                        'title' => $one !== null ? $one['title'] : count($g['items']) . ' short videos',
                        'when' => $this->Hm($g['startsAt']) . ($one !== null && $one['duration'] ? ' · ' . self::Clock($one['length']) : ''),
                        'range' => $this->Hm($g['startsAt']) . ' – ' . $this->Hm($g['endsAt']) . ($one !== null && $one['duration'] ? ' · ' . self::Clock($one['length']) : ''),
                        'thumb' => (string)($one ?? $g['items'][0])['thumb'],
                        'watch' => $one !== null ? '#/watch/' . $one['id'] : '',
                        'info' => $one !== null ? $one['source'] . ($one['published'] ? ' · ' . $this->Ago($one['published']) : '')
                            : implode("\n", array_map(fn($x) => $this->Hm($x['startsAt']) . '  ' . $x['title'], $g['items'])),
                    ];
                }
            }
            // A stream's name without its playlist's notes ("(1080p)", "[Geo-blocked]").
            $name = trim((string)preg_replace(['~\s*\(\d{3,4}[pi]\)~i', '~\s*\[[^\]]*\]~'], '', $c['name'])) ?: $c['name'];
            $channels[] = ['number' => $c['number'], 'icon' => $c['icon'], 'name' => $name, 'full' => $name, 'blocks' => $blocks,
                'watching' => $c['number'] === $watching, 'group' => '', 'fold' => null, 'member' => false, 'category' => $c['category'], 'kind' => $c['kind']];
        }
        $channels = self::Fold($channels);
        return [
            'channels' => $channels,
            'count' => self::Plural(count($channels), 'channel', 'channels'),
            'day' => $this->Date($d['from'], 'D, M j'),
            'ticks' => $ticks,
            'from' => $d['from'], 'to' => $d['to'], 'now' => $now,
            'earlier' => $d['from'] - 3 * 3600, 'later' => $d['from'] + 3 * 3600,
            'watching' => $watching,
            'networks' => (bool)array_filter($channels, fn($c) => $c['fold'] !== null),
        ];
    }

    /** Puts each network's channels together under its lead (see `Guide`). */
    private static function Fold(array $channels): array
    {
        $groups = Networks::Group($channels);
        $in = [];
        foreach ($groups as $n => $g)
        {
            $lead = $g['members'][0];
            foreach ($g['members'] as $i)
                if ($channels[$i]['watching'])
                    $lead = $i;
            $id = 'n' . $n;
            foreach ($g['members'] as $i)
            {
                $in[$i] = $g['members'][0];
                $channels[$i]['group'] = $id;
                $channels[$i]['member'] = $i !== $lead;
                // Under the lead, what tells it apart: "Boston" for CBS News Boston.
                $rest = trim(mb_substr($channels[$i]['name'], mb_strlen($g['label'])), " -–:·");
                if ($i !== $lead && $rest !== '' && mb_stripos($channels[$i]['name'], $g['label']) === 0)
                    $channels[$i]['name'] = '· ' . $rest;
            }
            $channels[$lead]['fold'] = ['id' => $id, 'label' => $g['label'], 'more' => count($g['members']) - 1];
            $channels[$lead]['lead'] = true;
            $order[$g['members'][0]] = array_merge([$lead], array_values(array_diff($g['members'], [$lead])));
        }
        $out = [];
        foreach ($channels as $i => $c)
        {
            if (!isset($in[$i]))
                $out[] = $c;
            elseif ($in[$i] === $i)
                foreach ($order[$i] as $j)
                    $out[] = $channels[$j];
        }
        return $out;
    }

    /** Tuning in: the bar under the screen, what's later, the on-screen info, and the tune data the player runs from. */
    private function Tune(int $number): array
    {
        $d = ($this->tv)()->Tune($number);
        $on = $d['live'] ?? $d['now'];
        $p = $d['programme'];
        return [
            'c' => $d['channel'],
            'live' => $d['live'] !== null,
            'on' => $on,
            // A live stream's programme from its guide.
            'prog' => $p && $p['now'] ? ['title' => $p['now']['title'], 'sub' => $p['now']['subtitle'], 'when' => $this->Hm($p['now']['startsAt']) . '–' . $this->Hm($p['now']['endsAt'])] : null,
            'progNext' => $p && $p['next'] ? ['title' => $p['next']['title'], 'at' => $this->Hm($p['next']['startsAt'])] : null,
            'when' => $d['live'] ? '' : ($d['now'] ? $this->Hm($d['now']['startsAt']) . '–' . $this->Hm($d['now']['endsAt']) : ''),
            'next' => $d['live'] || !$d['next'] ? null : ['title' => $d['next'][0]['title'], 'at' => $this->Hm($d['next'][0]['startsAt'])],
            'later' => $d['live'] ? [] : array_map(fn($n) => ['id' => $n['id'], 'title' => $n['title'], 'at' => $this->Hm($n['startsAt']), 'length' => self::Clock($n['length'])], $d['next']),
            'down' => $d['prev'],
            'up' => $d['nextChannel'],
            'tune' => self::Json($d),
        ];
    }

    private function Channels(): array
    {
        $tv = ($this->tv)();
        $tv->Sync();
        $names = array_column($this->SourceList(), 'name', 'id');
        $rows = array_map(fn($c) => $c + [
            'kindLabel' => $c['kind'] === 'mix' ? ($c['madeBy'] === 'agent' ? 'Mix (assistant)' : 'Mix') : ($c['kind'] === 'live' ? 'Live stream' : 'Source'),
            'about' => $c['kind'] === 'mix' ? $this->MixSummary($c['rules'], $names) : (string)($c['source'] ?? ''),
            'mix' => $c['kind'] === 'mix',
            'removable' => $c['kind'] === 'mix' || ($c['kind'] === 'live' && $c['madeBy'] === 'person'),
        ], $tv->All());
        $waiting = count($tv->LiveChoices());
        return ['channels' => $rows, 'count' => self::Plural(count($rows), 'channel', 'channels'),
            'arrange' => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(Tv::ARRANGE), Tv::ARRANGE),
            'liveWaiting' => $waiting, 'liveLabel' => $waiting ? self::Plural($waiting, 'stream', 'streams') . ' not on the TV' : ''];
    }

    /** Playlist streams to put on the TV: grouped by source, filtered in the page. */
    private function LivePick(): array
    {
        $tv = ($this->tv)();
        $tv->Sync();
        $groups = [];
        $cats = [];
        $regions = [];
        $countries = [];
        $flagged = 0;
        foreach ($tv->LiveChoices() as $c)
        {
            $country = $c['country'] !== '' ? Regions::Name($c['country']) : '';
            $groups[$c['sourceId']]['name'] = $c['source'];
            $groups[$c['sourceId']]['id'] = $c['sourceId'];
            $groups[$c['sourceId']]['items'][] = $c + ['label' => Categories::Label($c['category']),
                'text' => mb_strtolower($c['title'] . ' ' . Categories::Label($c['category']) . ' ' . $country),
                'countryName' => $country, 'flag' => $c['country'] !== '' ? Regions::Flag($c['country']) : '',
                'listed' => $c['geo'] ? 'geo' : '', 'statusLabel' => Tv::STATUS[$c['status']] ?? ''];
            $cats[$c['category']] = Categories::Label($c['category']);
            $r = $c['region'] ?: 'xx';
            $regions[$r] = ($regions[$r] ?? 0) + 1;
            if ($c['country'] !== '')
                $countries[$c['country']] = ($countries[$c['country']] ?? 0) + 1;
            $flagged += ($c['geo'] || $c['status'] !== '') ? 1 : 0;
        }
        asort($cats);
        $names = array_map([Regions::class, 'Name'], array_combine(array_keys($countries), array_keys($countries)));
        asort($names);
        $total = array_sum(array_map(fn($g) => count($g['items']), $groups));
        return ['groups' => array_values($groups), 'sources' => array_map(fn($g) => ['id' => $g['id'], 'name' => $g['name'], 'count' => count($g['items'])], array_values($groups)),
            'categories' => array_map(fn($k, $v) => ['slug' => $k, 'label' => $v], array_keys($cats), $cats),
            'regions' => array_values(array_filter(array_map(fn($k, $v) => isset($regions[$k]) ? ['code' => $k, 'label' => "$v ({$regions[$k]})"] : null,
                array_keys(Regions::NAMES), Regions::NAMES))),
            'countries' => array_map(fn($k, $v) => ['code' => $k, 'region' => Regions::Region($k), 'label' => Regions::Flag($k) . " $v ({$countries[$k]})"], array_keys($names), $names),
            'hasPlaces' => count($countries) > 0, 'checkMax' => Tv::CHECK_MAX,
            'manySources' => count($groups) > 1, 'total' => $total, 'count' => self::Plural($total, 'stream', 'streams'), 'max' => Tv::LIVE_ADD_MAX];
    }

    private function MixSummary(array $r, array $names): string
    {
        $parts = [];
        if ($r['sources'])
            $parts[] = implode(', ', array_map(fn($id) => $names[$id] ?? '?', $r['sources']));
        if ($r['categories'])
            $parts[] = implode(', ', array_map([Categories::class, 'Label'], $r['categories']));
        if ($r['words'])
            $parts[] = '“' . implode('”, “', $r['words']) . '”';
        $parts[] = Tv::ORDERS[$r['order']] ?? $r['order'];
        return implode(' · ', $parts);
    }

    private function ChannelForm(?int $id): array
    {
        $c = $id === null ? null : (($this->tv)()->Get($id) ?? throw new SourceError('There\'s no such channel.'));
        $mix = $c === null || $c['kind'] === 'mix';
        $r = $c['rules'] ?? ['sources' => [], 'categories' => [], 'words' => [], 'order' => 'shuffle'];
        $order = $r['order'] ?? ($mix ? 'shuffle' : 'source');
        return [
            'c' => $c,
            'mix' => $mix,
            'orders' => array_map(fn($k, $v) => ['value' => $k, 'label' => $v, 'selected' => $k === $order], array_keys(Tv::ORDERS), Tv::ORDERS),
            'categories' => array_map(fn($x) => $x + ['on' => in_array($x['slug'], $r['categories'] ?? [], true)], Categories::List($this->settings->Adult())),
            'groups' => $this->SourceGroups($r['sources'] ?? []),
            // Pools (and other mixes) whose sources can be ticked in one go.
            'pools' => array_values(array_map(fn($p) => ['name' => $p['name'], 'ids' => implode(',', $p['sources']), 'count' => count($p['sources'])],
                array_filter(($this->tv)()->Pools(), fn($p) => $p['sources'] && $p['id'] !== ($c['id'] ?? 0)))),
            'picked' => count($r['sources'] ?? []),
            'words' => implode(', ', $r['words'] ?? []),
        ];
    }

    // endregion

    // region sources and settings

    /** Sources the person may see (adult ones only while adult is on): id and name. */
    private function SourceList(): array
    {
        $adult = $this->settings->Adult();
        return array_values(array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name']], array_filter($this->sources->All(), fn($s) => $adult || !$s['adult'])));
    }

    /** The channel form's sources by their category (sorted item by item = "Mixed"), names A–Z, ticked as in $on. */
    private function SourceGroups(array $on): array
    {
        $adult = $this->settings->Adult();
        $by = [];
        foreach ($this->sources->All() as $s)
            if ($adult || !$s['adult'])
                $by[(string)$s['category']][] = ['id' => $s['id'], 'name' => $s['name'], 'find' => mb_strtolower($s['name']), 'on' => in_array($s['id'], $on, true)];
        $out = [];
        foreach (array_merge(array_column(Categories::List($adult), 'slug'), ['']) as $slug)
            if (isset($by[$slug]))
            {
                usort($by[$slug], fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
                $out[] = ['label' => $slug === '' ? 'Mixed' : Categories::Label($slug), 'icon' => $slug === '' ? '🗂' : Categories::ALL[$slug][1], 'items' => $by[$slug]];
            }
        return $out;
    }

    private function SourceCategories(): array
    {
        return Categories::List($this->settings->Adult());
    }

    private function SourcesPage(): array
    {
        $adult = $this->settings->Adult();
        $all = $this->sources->All();
        $shown = array_values(array_filter($all, fn($s) => $adult || !$s['adult']));
        $cats = $this->SourceCategories();
        $hidden = count($all) - count($shown);
        return [
            'rows' => array_map(fn($s) => $this->SourceRow($s, $cats), $shown),
            'count' => self::Plural(count($shown), 'source', 'sources') . ($hidden ? " · $hidden adult hidden" : ''),
            'kinds' => Sources::Kinds($adult),
            'catOptions' => $this->CategoryOptions($cats, ''),
            'canPick' => $this->desktop,
            'adult' => $adult,
            'more' => array_map(fn($c, $list) => ['icon' => Categories::Icon($c), 'label' => Categories::Label($c), 'items' => $list],
                array_keys($m = $this->sources->MoreOffered()), $m),
            'iptv' => $this->settings->IptvOrg() ? $this->sources->IptvOrgOffered() : [],
            'guides' => $this->Guides(),
            'hasLive' => (bool)array_filter($all, fn($s) => $s['kind'] === 'm3u'),
        ];
    }

    /** The programme guides (`Epg::List`) as the Sources page shows them. */
    private function Guides(): array
    {
        return array_map(fn($g) => $g + [
            'host' => (string)parse_url($g['url'], PHP_URL_HOST),
            'note' => $g['from'] !== '' ? 'Named by ' . $g['from'] : 'Added by you',
            'status' => $g['error'] !== '' ? $g['error'] : ($g['readAt'] ? 'Read ' . $this->Ago($g['readAt']) . ' · ' . self::Plural($g['channels'], 'channel', 'channels') . ' here with programmes' : 'Not read yet'),
            'bad' => $g['error'] !== '' || ($g['readAt'] && !$g['channels']),
        ], ($this->tv)()->Epg()->List($this->sources->PlaylistGuides()));
    }

    /**
     * YouTube: search for channels, subscribe (a source) and say how each goes on the TV: its own channel, in a pool (a
     * mix channel made of several), or no channel of its own. Lists every YouTube channel already here.
     */
    private function YouTubePage(string $q): array
    {
        $adult = $this->settings->Adult();
        $tv = ($this->tv)();
        $tv->Sync();
        $pools = $tv->Pools();
        $cats = $this->SourceCategories();
        $mine = [];
        foreach ($this->sources->All() as $s)
            if ($s['kind'] === 'youtube' && !empty($s['config']['channel']) && ($adult || !$s['adult']))
                $mine[$s['config']['channel']] = $s;
        $place = function (string $now) use ($pools) {
            $opts = [['value' => 'own', 'label' => 'Its own channel', 'selected' => $now === 'own']];
            foreach ($pools as $p)
                $opts[] = ['value' => 'pool:' . $p['id'], 'label' => 'In the pool: ' . $p['name'], 'selected' => $now === 'pool:' . $p['id']];
            $opts[] = ['value' => 'new', 'label' => 'In a new pool…', 'selected' => false];
            $opts[] = ['value' => 'off', 'label' => 'No channel of its own', 'selected' => $now === 'off'];
            return $opts;
        };
        $results = [];
        $error = '';
        if ($q !== '')
        {
            try
            {
                foreach ($this->sources->SearchYouTube($q, 20) as $c)
                {
                    if (!$adult && Categories::LooksAdult($c['name'] . ' ' . $c['about']))
                        continue;
                    $s = $mine[$c['channel']] ?? null;
                    $results[] = $c + ['sourceId' => $s['id'] ?? 0, 'subscribed' => $s !== null,
                        'place' => $place($s ? $tv->Placement($s['id'], $pools) : 'own'), 'catOptions' => $this->CategoryOptions($cats, '')];
                }
            }
            catch (SourceError $e)
            {
                $error = $e->getMessage();
            }
        }
        usort($mine, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return [
            'q' => $q,
            'searched' => $q !== '',
            'error' => $error,
            'results' => $results,
            'none' => $q !== '' && $error === '' && !$results,
            'mine' => array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name'], 'category' => $s['category'] === '' ? 'Sorted by video' : Categories::Label($s['category']),
                'count' => self::Plural($s['items'], 'video', 'videos'), 'place' => $place($tv->Placement($s['id'], $pools)), 'text' => mb_strtolower($s['name'])], array_values($mine)),
            'count' => self::Plural(count($mine), 'channel', 'channels'),
        ];
    }

    /**
     * The library builder (a new library source, or the one $id): the library's own categories as chips, finders for
     * tags, performers and studios, the other filters, a preview, and whether its videos play in the web browser.
     */
    private function LibraryPage(?int $id): array
    {
        if (!$this->settings->Adult())
            throw new SourceError('The library is adult only: turn adult content on in Settings first.');
        $s = $id === null ? null : ($this->sources->Get($id) ?? throw new SourceError('There\'s no such source.'));
        if ($s !== null && $s['kind'] !== 'library')
            throw new SourceError('That isn\'t a library source.');
        $f = Library::Fields($s === null ? [] : $this->sources->Config($id));
        $hasKey = $this->sources->LibraryKey() !== '';
        $cats = [];
        $error = '';
        if ($hasKey)
            try { $cats = $this->sources->LibraryList('categories'); }
            catch (SourceError $e) { $error = $e->getMessage(); }
        $names = array_column($cats, 'name', 'slug');
        $opt = fn(array $values, array $labels, string $now) => array_map(fn($v, $l) => ['value' => $v, 'label' => $l, 'selected' => $v === $now], $values, $labels);
        $picked = [];
        foreach (['tags', 'performers', 'studios'] as $list)
            $picked[$list] = array_map(fn($slug) => ['slug' => $slug, 'name' => str_replace('-', ' ', $slug)], $f[$list]);
        return [
            'id' => $id ?? 0,
            'editing' => $s !== null,
            'name' => $s['name'] ?? '',
            'hasKey' => $hasKey,
            'keyMask' => \XeTube\Settings::Mask($this->sources->LibraryKey()),
            'error' => $error,
            'f' => ['min_minutes' => $f['min_minutes'] ?: '', 'max_minutes' => $f['max_minutes'] ?: ''] + $f,
            'fields' => json_encode($f, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'categories' => array_map(fn($c) => $c + ['on' => in_array($c['slug'], $f['categories'], true),
                'countText' => $c['count'] > 0 ? number_format($c['count']) : ''], $cats),
            // Picked categories the list didn't show (a narrower list, or renamed) stay pickable.
            'extraCats' => array_map(fn($slug) => ['slug' => $slug, 'name' => str_replace('-', ' ', $slug)],
                array_values(array_filter($f['categories'], fn($slug) => !isset($names[$slug])))),
            'picked' => $picked,
            'orientations' => $opt(Library::ORIENTATIONS, ['Any', 'Straight', 'Gay', 'Trans', 'Bi'], $f['orientation']),
            'contentTypes' => $opt(Library::CONTENT_TYPES, ['Any', 'Studio scenes', 'Amateur'], $f['content_type']),
            'sorts' => $opt(Library::SORTS, ['Newest', 'Most watched', 'Longest', 'Oldest', 'Shortest'], $f['sort']),
            'catOptions' => $this->CategoryOptions($this->SourceCategories(), (string)($s['category'] ?? Categories::ADULT)),
        ];
    }

    private function SourceRow(array $s, array $cats): array
    {
        return $s + [
            'isLibrary' => $s['kind'] === 'library',
            'catOptions' => $this->CategoryOptions($cats, (string)$s['category']),
            'canLive' => $s['kind'] === 'youtube' && !empty($s['config']['channel']),
            'kindLine' => $s['kindLabel'] . ($s['builtin'] ? ' · default lineup' : ''),
            'count' => self::Plural($s['items'], 'item', 'items'),
            'read' => $s['refreshedAt'] ? 'read ' . $this->Ago($s['refreshedAt']) : 'not read yet',
            'text' => mb_strtolower($s['name'] . ' ' . $s['kindLabel'] . ' ' . $s['address']),
            'error' => (string)($s['error'] ?? ''),
        ];
    }

    private function CategoryOptions(array $cats, string $selected): array
    {
        return [['value' => '', 'label' => 'Sort each video', 'selected' => $selected === ''],
            ...array_map(fn($c) => ['value' => $c['slug'], 'label' => $c['icon'] . ' ' . $c['label'], 'selected' => $c['slug'] === $selected], $cats)];
    }

    private function SettingsPage(): array
    {
        $s = $this->settings->All();
        $cats = array_values(array_filter(Categories::List(true), fn($c) => $c['slug'] !== Categories::ADULT || $s['adult']));
        $opt = fn(array $choices, $now, Closure $label) => array_map(fn($n) => ['value' => $n, 'label' => $label($n), 'selected' => $n === $now], $choices);
        return [
            's' => $s,
            'favorites' => array_map(fn($c) => $c + ['on' => in_array($c['slug'], $s['favorites'], true)], array_values(array_filter($cats, fn($c) => $c['slug'] !== Categories::ADULT))),
            'shown' => array_map(fn($c) => $c + ['on' => !in_array($c['slug'], $s['hiddenCategories'], true)], $cats),
            'refresh' => $opt($s['refreshChoices'], $s['refreshHours'], fn($n) => self::Plural($n, 'hour', 'hours')),
            'tvHours' => $opt($s['tvHoursChoices'], $s['tvHours'], fn($n) => $n >= 48 ? self::Plural(intdiv($n, 24), 'day', 'days') : self::Plural($n, 'hour', 'hours')),
            'tvAds' => $opt($s['tvAdsChoices'], $s['tvAds'], fn($n) => $n ? "$n min an hour" : 'None'),
            'tvMode' => $opt(['absorb', 'strict'], $s['tvMode'], fn($m) => $m === 'absorb' ? 'Let it run' : 'Keep to the clock'),
        ];
    }

    // endregion
}
