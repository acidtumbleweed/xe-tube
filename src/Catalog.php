<?php

namespace XeTube;

/**
 * Reading what's there to watch, as the page shows it: the home rows, a category, Live TV, a source's own page,
 * search, one item. Every query leaves out disabled sources, hidden items, and adult items unless adult content is on
 * (`$adult`); rows also leave out disliked items and categories you hid (`$hiddenCategories`).
 */
final class Catalog
{
    public const ROW = 24;
    public const PAGE = 60;

    public function __construct(private Db $db, private Taste $taste, private bool $adult = false, private array $hiddenCategories = [])
    {
    }

    /** The filter every query starts from (items i, sources s, marks m). $rows: no disliked items; $home: no hidden categories. */
    private function Where(bool $rows = false, bool $home = false): string
    {
        return self::Filter($this->adult, $home ? $this->hiddenCategories : [], $rows);
    }

    /** The same filter for other readers of items (the TV): adult only while it's on, never hidden, $rows = no disliked. */
    public static function Filter(bool $adult, array $hiddenCategories = [], bool $rows = false): string
    {
        $w = 's.enabled = 1 AND COALESCE(m.hidden, 0) = 0';
        if (!$adult)
            $w .= " AND i.adult = 0 AND i.category <> '" . Categories::ADULT . "'";
        if ($rows)
            $w .= ' AND COALESCE(m.liked, 0) >= 0';
        foreach ($hiddenCategories as $c)
            if (Categories::Exists($c))
                $w .= " AND i.category <> '$c'";
        return $w;
    }

    /** Live channels a category page lists. */
    public const LIVE_MAX = 300;
    public const FROM = 'FROM items i JOIN sources s ON s.id = i.source_id LEFT JOIN marks m ON m.item_id = i.id';

    // region live streams: filters

    /** Playlist streams with what was found when they were checked from here (`Tv::CheckStreams`); one ? = since when. */
    private const CHECKS = " LEFT JOIN stream_checks sc ON i.type = 'live' AND sc.url = json_extract(i.play, '$.url') AND sc.checked_at > ?";
    public const LIVE_STATUS = ['' => 'Any status', 'ok' => 'Hide blocked and off-air', 'online' => 'Only ones that played here'];
    public const LIVE_SORTS = ['' => 'As listed', 'country' => 'By country', 'status' => 'Playing here first'];

    /** A page's live filter from its query: region, country, status, sort (anything else = none). */
    public static function LiveFilter(array $q): array
    {
        $f = ['region' => (string)($q['region'] ?? ''), 'country' => Regions::Code((string)($q['country'] ?? '')),
            'status' => (string)($q['status'] ?? ''), 'sort' => (string)($q['sort'] ?? '')];
        if (!isset(Regions::NAMES[$f['region']]))
            $f['region'] = '';
        if (!isset(self::LIVE_STATUS[$f['status']]))
            $f['status'] = '';
        if (!isset(self::LIVE_SORTS[$f['sort']]))
            $f['sort'] = '';
        return $f;
    }

    /** [where (videos always pass), args, order] for a live filter. */
    private static function LiveSql(array $f): array
    {
        $country = "IFNULL(json_extract(i.play, '$.country'), '')";
        $w = [];
        $args = [];
        if ($f['country'] !== '')
        {
            $w[] = "$country = ?";
            $args[] = $f['country'];
        }
        elseif ($f['region'] !== '')
        {
            $known = $f['region'] === 'xx' ? array_merge(...array_map([Regions::class, 'Codes'], array_keys(Regions::NAMES))) : Regions::Codes($f['region']);
            $list = implode(',', array_map(fn($c) => "'$c'", $known)) ?: "''";
            $w[] = $f['region'] === 'xx' ? "$country NOT IN ($list)" : "$country IN ($list)";
        }
        if ($f['status'] === 'ok')
            $w[] = "NOT (IFNULL(sc.status, '') IN ('blocked', 'offline') OR (sc.status IS NULL AND IFNULL(json_extract(i.play, '$.geo'), 0)))";
        elseif ($f['status'] === 'online')
            $w[] = "sc.status = 'online'";
        $where = $w ? " AND (i.type <> 'live' OR (" . implode(' AND ', $w) . '))' : '';
        $order = match ($f['sort']) {
            'country' => "$country = '', $country, i.title COLLATE NOCASE, ",
            'status' => "CASE WHEN sc.status = 'online' THEN 0 WHEN sc.status IS NULL AND NOT IFNULL(json_extract(i.play, '$.geo'), 0) THEN 1 WHEN sc.status IS NULL THEN 2 WHEN sc.status = 'blocked' THEN 3 ELSE 4 END, ",
            default => '',
        };
        return [$where, $args, $order];
    }

    /** What a page's streams could be filtered by: regions and countries with how many each. */
    private function LiveFacets(string $scope, array $args): array
    {
        $countries = [];
        foreach ($this->db->All("SELECT IFNULL(json_extract(i.play, '$.country'), '') AS c, COUNT(*) AS n " . self::FROM . ' WHERE ' . $this->Where() . " AND i.type = 'live' AND $scope GROUP BY c", $args) as $r)
            $countries[$r['c']] = (int)$r['n'];
        $regions = [];
        foreach ($countries as $c => $n)
            $regions[$c === '' ? 'xx' : Regions::Region($c)] = ($regions[$c === '' ? 'xx' : Regions::Region($c)] ?? 0) + $n;
        unset($countries['']);
        return ['regions' => $regions, 'countries' => $countries, 'total' => array_sum($regions)];
    }

    private static function Fresh(): int
    {
        return time() - Tv::CHECK_FRESH;
    }

    // endregion

    public const COLS = 'i.*, s.name AS source_name, s.kind AS source_kind, m.position, m.length, m.liked, m.watched_at';
    private const COLS_CHECKED = self::COLS . ', sc.status AS check_status';

    /** The categories the page lists (adult only while it's on), with how many items each has. */
    public function Categories(): array
    {
        $counts = [];
        foreach ($this->db->All('SELECT i.category, COUNT(*) AS n ' . self::FROM . ' WHERE ' . $this->Where() . ' GROUP BY i.category') as $r)
            $counts[$r['category']] = (int)$r['n'];
        $out = [];
        foreach (Categories::List($this->adult) as $c)
            $out[] = $c + ['count' => array_sum(array_map(fn($m) => $counts[$m] ?? 0, Categories::Members($c['slug']))), 'own' => $counts[$c['slug']] ?? 0, 'hidden' => in_array($c['slug'], $this->hiddenCategories, true)];
        return $out;
    }

    /** The home page: continue watching, live now, for you, then each category (the ones you like first). */
    public function Home(): array
    {
        $affinity = $this->taste->Affinity();
        $rows = [];
        $continue = $this->Cards($this->db->All('SELECT ' . self::COLS . ' ' . self::FROM . ' WHERE ' . $this->Where()
            . ' AND m.length > 0 AND m.position > 30 AND m.position < m.length * 0.92 ORDER BY m.watched_at DESC LIMIT ' . self::ROW));
        if ($continue)
            $rows[] = ['key' => 'continue', 'title' => 'Continue watching', 'items' => $continue];
        $live = $this->Live($affinity, self::ROW, true);
        if ($live)
            $rows[] = ['key' => 'live', 'title' => 'Live now', 'link' => '#/live', 'items' => $live];
        $forYou = $this->ForYou($affinity, self::ROW);
        if ($forYou)
            $rows[] = ['key' => 'foryou', 'title' => $this->taste->Known() ? 'For you' : 'Something to start with', 'items' => $forYou];
        // Rows show a category's own items (the Movies row isn't every genre's again).
        $slugs = array_column(array_filter($this->Categories(), fn($c) => $c['own'] > 0 && !$c['hidden']), 'slug');
        foreach ($this->taste->CategoryOrder($slugs, $affinity) as $slug)
        {
            $items = $this->Mixed($slug, $affinity, self::ROW, 0, true);
            if ($items)
                $rows[] = ['key' => "c-$slug", 'title' => Categories::Label($slug), 'icon' => Categories::ALL[$slug][1], 'link' => "#/c/$slug", 'items' => $items];
        }
        return ['rows' => $rows, 'hero' => $forYou[0] ?? $rows[0]['items'][0] ?? null];
    }

    /** One category: its live channels, then its videos (sources taking turns), a page at a time. */
    public function Category(string $slug, int $page = 0, array $live = []): array
    {
        if (!Categories::Exists($slug) || ($slug === Categories::ADULT && !$this->adult))
            throw new SourceError('There\'s no such category.');
        $affinity = $this->taste->Affinity();
        $members = Categories::Members($slug);
        $in = 'i.category IN (' . implode(',', array_fill(0, count($members), '?')) . ')';
        $sources = [];
        foreach ($this->db->All('SELECT s.id, s.name, COUNT(*) AS n ' . self::FROM . ' WHERE ' . $this->Where() . " AND $in GROUP BY s.id ORDER BY s.name COLLATE NOCASE", $members) as $s)
            $sources[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'count' => (int)$s['n']];
        $videos = $this->Mixed($members, $affinity, self::PAGE + 1, $page * self::PAGE, false);
        $live = self::LiveFilter($live);
        [$lw, $la, $lo] = self::LiveSql($live);
        return [
            'slug' => $slug,
            'title' => Categories::Label($slug),
            'icon' => Categories::ALL[$slug][1],
            'live' => $page === 0 ? $this->Cards($this->db->All('SELECT ' . self::COLS_CHECKED . ' ' . self::FROM . self::CHECKS . ' WHERE ' . $this->Where()
                . " AND i.type = 'live' AND $in $lw ORDER BY $lo s.name COLLATE NOCASE, i.ord LIMIT " . self::LIVE_MAX, [self::Fresh(), ...$members, ...$la])) : [],
            'liveFilter' => $live,
            'facets' => $page === 0 && $this->db->Value("SELECT 1 FROM items i JOIN sources s ON s.id = i.source_id WHERE s.kind = 'm3u' AND i.type = 'live' AND $in LIMIT 1", $members) ? $this->LiveFacets($in, $members) : null,
            'items' => array_slice($videos, 0, self::PAGE),
            'more' => count($videos) > self::PAGE,
            'page' => $page,
            'sources' => $sources,
        ];
    }

    /**
     * The Live page: a row per category (the ones you like first), each its first `ROW` channels (sources you like
     * first) with how many there are, all through the live filter $q. The full lists are `LiveList`.
     */
    public function LiveGuide(array $q = []): array
    {
        $affinity = $this->taste->Affinity();
        $f = self::LiveFilter($q);
        [$lw, $la, $lo] = self::LiveSql($f);
        $base = self::FROM . self::CHECKS . ' WHERE ' . $this->Where(true) . " AND i.type = 'live' $lw";
        $counts = [];
        foreach ($this->db->All("SELECT i.category, COUNT(*) AS n $base GROUP BY i.category", [self::Fresh(), ...$la]) as $r)
            $counts[$r['category']] = (int)$r['n'];
        $liked = $this->LikedSources($affinity);
        $groups = [];
        foreach ($this->taste->CategoryOrder(array_keys($counts), $affinity) as $slug)
            $groups[] = ['slug' => $slug, 'title' => Categories::Label($slug), 'icon' => Categories::ALL[$slug][1] ?? '', 'count' => $counts[$slug],
                'items' => $this->Cards($this->db->All('SELECT ' . self::COLS_CHECKED . " $base AND i.category = ? ORDER BY $lo $liked s.name COLLATE NOCASE, i.ord LIMIT " . self::ROW,
                    [self::Fresh(), ...$la, $slug]))];
        return ['groups' => $groups, 'total' => array_sum($counts), 'live' => $f, 'facets' => $this->HasPlaylists('1 = 1', []) ? $this->LiveFacets('1 = 1', []) : null];
    }

    /** Every live channel in one category ('all' = every one), through the live filter, a page at a time. */
    public function LiveList(string $slug, int $page = 0, array $q = []): array
    {
        if ($slug !== 'all' && (!Categories::Exists($slug) || ($slug === Categories::ADULT && !$this->adult)))
            throw new SourceError('There\'s no such category.');
        $scope = $slug === 'all' ? ['1 = 1', []] : ['i.category = ?', [$slug]];
        $f = self::LiveFilter($q);
        [$lw, $la, $lo] = self::LiveSql($f);
        $liked = $this->LikedSources($this->taste->Affinity());
        $rows = $this->db->All('SELECT ' . self::COLS_CHECKED . ' ' . self::FROM . self::CHECKS . ' WHERE ' . $this->Where(true) . " AND i.type = 'live' AND {$scope[0]} $lw ORDER BY $lo $liked s.name COLLATE NOCASE, i.ord LIMIT ? OFFSET ?",
            [self::Fresh(), ...$scope[1], ...$la, self::PAGE + 1, $page * self::PAGE]);
        return ['slug' => $slug, 'title' => $slug === 'all' ? 'Every live channel' : Categories::Label($slug), 'icon' => $slug === 'all' ? '📡' : Categories::ALL[$slug][1],
            'items' => $this->Cards(array_slice($rows, 0, self::PAGE)), 'more' => count($rows) > self::PAGE, 'page' => $page, 'live' => $f,
            'facets' => $page === 0 && $this->HasPlaylists($scope[0], $scope[1]) ? $this->LiveFacets($scope[0], $scope[1]) : null];
    }

    /** An ORDER BY piece putting the sources you like first ('' when there are none); ids are ints. */
    private function LikedSources(array $affinity): string
    {
        $cases = '';
        foreach ($affinity['sources'] as $id => $score)
            if ($score > 0)
                $cases .= ' WHEN ' . (int)$id . ' THEN ' . -(float)$score;
        return $cases === '' ? '' : "CASE s.id$cases ELSE 0 END, ";
    }

    private function HasPlaylists(string $scope, array $args): bool
    {
        return (bool)$this->db->Value("SELECT 1 FROM items i JOIN sources s ON s.id = i.source_id WHERE s.kind = 'm3u' AND i.type = 'live' AND $scope LIMIT 1", $args);
    }

    /** One source's own page: everything it offers, in its order; a playlist's streams filtered and sorted by $live. */
    public function Source(int $id, int $page = 0, array $live = []): array
    {
        $s = $this->db->One('SELECT * FROM sources WHERE id = ?', [$id]);
        if ($s === null || (!$this->adult && (int)$s['adult'] === 1))
            throw new SourceError('There\'s no such source.');
        $live = self::LiveFilter($live);
        [$where, $args, $order] = self::LiveSql($live);
        $rows = $this->db->All('SELECT ' . self::COLS_CHECKED . ' ' . self::FROM . self::CHECKS . ' WHERE ' . $this->Where() . " AND s.id = ? AND i.type <> 'episode' $where ORDER BY i.type = 'live' DESC, $order i.ord, i.published DESC LIMIT ? OFFSET ?",
            [self::Fresh(), $id, ...$args, self::PAGE + 1, $page * self::PAGE]);
        return ['id' => $id, 'name' => $s['name'], 'kind' => $s['kind'], 'category' => $s['category'], 'address' => Sources::Address($s['kind'], json_decode($s['config'], true) ?: []),
            'items' => $this->Cards(array_slice($rows, 0, self::PAGE)), 'more' => count($rows) > self::PAGE, 'page' => $page,
            'live' => $live, 'facets' => $s['kind'] === 'm3u' && $page === 0 ? $this->LiveFacets('s.id = ?', [$id]) : null];
    }

    /** Items whose title, source or tags hold every word. */
    public function Search(string $q): array
    {
        $words = array_slice(array_filter(preg_split('~\s+~u', trim($q))), 0, 6);
        if (!$words)
            return [];
        $sql = 'SELECT ' . self::COLS . ' ' . self::FROM . ' WHERE ' . $this->Where();
        $args = [];
        foreach ($words as $w)
        {
            $sql .= " AND (i.title LIKE ? ESCAPE '!' OR i.tags LIKE ? ESCAPE '!' OR s.name LIKE ? ESCAPE '!')";
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $w) . '%';
            array_push($args, $like, $like, $like);
        }
        return $this->Cards($this->db->All($sql . " ORDER BY i.type = 'live' DESC, i.type = 'episode', i.published DESC LIMIT 120", $args));
    }

    /** One item to watch, with how to play it and what's next (more from its source, then its category). */
    public function Item(int $id): array
    {
        $row = $this->db->One('SELECT ' . self::COLS . ', s.config AS source_config ' . self::FROM . ' WHERE i.id = ? AND s.enabled = 1'
            . ($this->adult ? '' : " AND i.adult = 0 AND i.category <> '" . Categories::ADULT . "'"), [$id]);
        if ($row === null)
            throw new SourceError('That isn\'t there any more.');
        $card = $this->Card($row);
        $more = $this->Cards($this->db->All('SELECT ' . self::COLS . ' ' . self::FROM . ' WHERE ' . $this->Where(true) . " AND s.id = ? AND i.id <> ? AND i.type <> 'episode' ORDER BY i.ord, i.published DESC LIMIT 12", [$row['source_id'], $id]));
        $like = $this->Cards($this->db->All('SELECT ' . self::COLS . ' ' . self::FROM . ' WHERE ' . $this->Where(true) . " AND i.category = ? AND s.id <> ? AND i.id <> ? AND i.type <> 'episode' ORDER BY i.ord, i.published DESC LIMIT 60", [$row['category'], $row['source_id'], $id]));
        shuffle($like);
        $show = $row['show_id'] !== null ? $this->db->One('SELECT id, name FROM shows WHERE id = ?', [$row['show_id']]) : null;
        return $card + [
            'show' => $show === null ? null : ['id' => (int)$show['id'], 'name' => $show['name']],
            'episodes' => $row['episodes'] === null ? null : (int)$row['episodes'],
            'episodeList' => $show === null ? [] : $this->ShowItems((int)$show['id']),
            'description' => $row['description'],
            'play' => json_decode($row['play'], true),
            'sourceId' => (int)$row['source_id'],
            'mark' => $this->taste->MarkOf($id),
            'more' => $more,
            'similar' => array_slice($like, 0, 12),
        ];
    }

    // region shows

    /** A show's videos you may see, in order (season, episode, then oldest first), without Archive items that hold many. */
    public function ShowItems(int $showId): array
    {
        return $this->Cards($this->db->All('SELECT ' . self::COLS . ' ' . self::FROM . ' WHERE ' . $this->Where()
            . " AND i.show_id = ? AND i.type <> 'live' AND COALESCE(i.episodes, 0) < 2"
            . ' ORDER BY i.season IS NULL, i.season, i.episode IS NULL, i.episode, i.published, i.id LIMIT 1000', [$showId]));
    }

    /**
     * Every show with something you may see: name, how many videos, a picture (TVmaze's poster when it has one, else a
     * video's), newest first. $q = only names holding every word.
     */
    public function Shows(string $q = '', int $limit = 500): array
    {
        $sql = 'SELECT sh.id, sh.name, sh.tvmaze, COUNT(*) AS n, MAX(i.published) AS latest, MAX(i.thumb) AS thumb, MIN(i.category) AS category '
            . self::FROM . ' JOIN shows sh ON sh.id = i.show_id WHERE ' . $this->Where() . " AND i.type <> 'live'";
        $args = [];
        foreach (array_slice(array_filter(preg_split('~\s+~u', trim($q))), 0, 6) as $w)
        {
            $sql .= " AND sh.name LIKE ? ESCAPE '!'";
            $args[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $w) . '%';
        }
        $out = [];
        foreach ($this->db->All($sql . ' GROUP BY sh.id ORDER BY latest DESC LIMIT ' . (int)$limit, $args) as $r)
        {
            $tv = $r['tvmaze'] ? json_decode($r['tvmaze'], true) : null;
            $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'count' => (int)$r['n'], 'category' => $r['category'],
                'poster' => (string)($tv['poster'] ?? ''), 'thumb' => (string)$r['thumb']];
        }
        return $out;
    }

    // endregion

    /** Whether a local item may be played from disk: its file, resolved inside its folder source. */
    public function LocalFile(int $id): ?string
    {
        $row = $this->db->One("SELECT i.play, s.config, s.kind, i.adult FROM items i JOIN sources s ON s.id = i.source_id WHERE i.id = ? AND s.enabled = 1 AND s.kind = 'folder'", [$id]);
        if ($row === null || (!$this->adult && (int)$row['adult'] === 1))
            return null;
        $root = realpath((string)((json_decode($row['config'], true) ?: [])['path'] ?? ''));
        $rel = (string)((json_decode($row['play'], true) ?: [])['path'] ?? '');
        if ($root === false || $rel === '' || str_contains("/$rel/", '/../'))
            return null;
        $file = realpath("$root/$rel");
        return $file !== false && str_starts_with($file, "$root/") && is_file($file) ? $file : null;
    }

    // region rows

    /** Live channels, liked categories and sources first. */
    private function Live(array $affinity, int $limit, bool $home): array
    {
        $rows = $this->db->All('SELECT ' . self::COLS . ' ' . self::FROM . ' WHERE ' . $this->Where(true, $home) . " AND i.type = 'live' ORDER BY s.name COLLATE NOCASE, i.ord LIMIT 3000");
        $score = fn($r) => ($affinity['categories'][$r['category']] ?? 0) + 2 * ($affinity['sources'][(int)$r['source_id']] ?? 0);
        usort($rows, fn($a, $b) => $score($b) <=> $score($a));
        return $this->Cards(array_slice($rows, 0, $limit));
    }

    /**
     * A category's videos with its sources taking turns (so one busy channel doesn't fill the row), each in its own
     * order, sources you like more going first. $unwatched leaves out what you've seen (rows on the home page).
     */
    private function Mixed(string|array $slugs, array $affinity, int $limit, int $offset, bool $unwatched): array
    {
        $slugs = (array)$slugs;
        $rows = $this->db->All('SELECT ' . self::COLS . ' ' . self::FROM . ' WHERE ' . $this->Where(true, $unwatched)
            . " AND i.type = 'video' AND i.category IN (" . implode(',', array_fill(0, count($slugs), '?')) . ')' . ($unwatched ? ' AND m.watched_at IS NULL' : '')
            . ' ORDER BY i.source_id, i.ord, i.published DESC LIMIT 5000', $slugs);
        $by = [];
        foreach ($rows as $r)
            $by[(int)$r['source_id']][] = $r;
        uksort($by, function ($a, $b) use ($affinity, $by) {
            $x = [$affinity['sources'][$b] ?? 0, $by[$b][0]['published']];
            $y = [$affinity['sources'][$a] ?? 0, $by[$a][0]['published']];
            return $x <=> $y;
        });
        $out = [];
        $lists = array_values($by);
        for ($i = 0; count($out) < $offset + $limit; $i++)
        {
            $any = false;
            foreach ($lists as $list)
                if (isset($list[$i]))
                {
                    $out[] = $list[$i];
                    $any = true;
                }
            if (!$any)
                break;
        }
        return $this->Cards(array_slice($out, $offset, $limit));
    }

    /**
     * "For you": recent and top-of-source videos you haven't seen, scored by how much you like their category and
     * source, how new they are, and a daily shuffle (so it isn't the same row every day). With nothing to go on yet,
     * the newest of each category in turn.
     */
    /** For you, alone (xe-widget's slideshow): what Home() puts in its For you row. */
    public function Picks(int $limit): array
    {
        return $this->ForYou($this->taste->Affinity(), $limit);
    }

    private function ForYou(array $affinity, int $limit): array
    {
        $rows = $this->db->All('SELECT ' . self::COLS . ' ' . self::FROM . ' WHERE ' . $this->Where(true, true)
            . " AND i.type = 'video' AND m.watched_at IS NULL AND i.ord < 30 ORDER BY i.published DESC LIMIT 3000");
        $now = time();
        $day = date('Y-m-d');
        $score = function (array $r) use ($affinity, $now, $day) {
            $age = $r['published'] > 0 ? max(0, $now - (int)$r['published']) / 86400 : 365;
            $fresh = $age < 2 ? 3 : ($age < 7 ? 1.5 : ($age < 30 ? 0.5 : 0));
            return 2 * ($affinity['categories'][$r['category']] ?? 0) + 3 * ($affinity['sources'][(int)$r['source_id']] ?? 0)
                + $fresh + (crc32($day . $r['id']) % 1000) / 400 - 0.2 * (int)$r['ord'];
        };
        foreach ($rows as &$r)
            $r['score'] = $score($r);
        unset($r);
        usort($rows, fn($a, $b) => $b['score'] <=> $a['score']);
        // At most two from one source, three from one category: a mix, not one channel.
        $out = [];
        $perSource = [];
        $perCat = [];
        foreach ($rows as $r)
        {
            $s = (int)$r['source_id'];
            if (($perSource[$s] ?? 0) >= 2 || ($perCat[$r['category']] ?? 0) >= ($this->taste->Known() ? 6 : 2))
                continue;
            $perSource[$s] = ($perSource[$s] ?? 0) + 1;
            $perCat[$r['category']] = ($perCat[$r['category']] ?? 0) + 1;
            $out[] = $r;
            if (count($out) >= $limit)
                break;
        }
        return $this->Cards($out);
    }

    // endregion

    private function Cards(array $rows): array
    {
        return array_map([$this, 'Card'], $rows);
    }

    public function Card(array $r): array
    {
        return [
            'id' => (int)$r['id'],
            'type' => $r['type'],
            'title' => $r['title'],
            'thumb' => $r['thumb'],
            'source' => $r['source_name'],
            'sourceKind' => $r['source_kind'],
            'sourceId' => (int)$r['source_id'],
            'category' => $r['category'],
            'published' => (int)$r['published'],
            'duration' => (int)$r['duration'],
            'progress' => !empty($r['length']) ? round(min(1, (float)$r['position'] / (float)$r['length']), 3) : 0,
            'liked' => (int)($r['liked'] ?? 0),
            'watched' => !empty($r['watched_at']),
            'embed' => isset($r['embed']) ? (int)$r['embed'] : null,
            'showId' => isset($r['show_id']) ? (int)$r['show_id'] : null,
            'season' => isset($r['season']) ? (int)$r['season'] : null,
            'episode' => isset($r['episode']) ? (int)$r['episode'] : null,
            'epTitle' => (string)($r['ep_title'] ?? ''),
            'extId' => (string)($r['ext_id'] ?? ''),
            'country' => $r['type'] === 'live' ? (string)(json_decode((string)$r['play'], true)['country'] ?? '') : '',
            'geo' => $r['type'] === 'live' && !empty(json_decode((string)$r['play'], true)['geo']),
            'epg' => $r['type'] === 'live' ? Epg::ItemKey((array)json_decode((string)$r['play'], true), (string)$r['title']) : '',
            'checked' => (string)($r['check_status'] ?? ''),
        ];
    }
}
