<?php

namespace XeTube\Fetch;

use XeTube\Http;
use XeTube\SourceError;

/**
 * An 18+ video library reached through RapidAPI (a catalogue with a search and a permanent embedded player per video;
 * the person brings their own RapidAPI key). Everything it lists is adult. Its player (another site's) starts with a
 * click into its own frame: `play.browser` = the watch page gives it the whole window and the TV lets clicks through.
 *
 * config: {host?: "…p.rapidapi.com", query?, tags?, categories?, performers?, studios? (slugs, comma-joined),
 *          orientation?, content_type?, min_duration?, max_duration? (seconds), sort?, outside?: true}
 * The key is the person's one RapidAPI key (setting `library_key`, `Sources::LibraryKey`), handed in as config `key`.
 * Sources are made with the builder (`Options`: the library's own lists of categories, tags, performers and studios,
 * `List`) or, as before, from typed words: `tag:x`, `category:x`, `performer:x`, `studio:x`, or `*`.
 * `outside` = its videos play in the person's web browser (`play.outside`), not in a frame here.
 */
final class Library
{
    public const HOST = 'porn-api8.p.rapidapi.com';
    public const FILTERS = ['tag' => 'tags', 'category' => 'categories', 'performer' => 'performers', 'studio' => 'studios'];
    public const SORTS = ['newest', 'popular', 'longest', 'oldest', 'shortest'];
    public const ORIENTATIONS = ['', 'straight', 'gay', 'trans', 'bi'];
    public const CONTENT_TYPES = ['', 'scene', 'amateur'];
    /** The library's lists (`List`): kind => the search parameter it fills. */
    public const LISTS = ['categories' => 'categories', 'tags' => 'tags', 'performers' => 'performers', 'studios' => 'studios'];
    /** Picks per list in one source. */
    public const MAX_PICKS = 10;
    public const KEY_PATTERN = '~^[\w\-]{16,100}$~';
    private const PER_PAGE = 50;

    /** @return array{config: array, name: string} */
    public static function Resolve(string $input, string $key, string $sort = 'newest'): array
    {
        $config = self::Filter($input);
        if (in_array($sort, self::SORTS, true) && $sort !== 'newest')
            $config['sort'] = $sort;
        return self::Check($config, $key);
    }

    /**
     * A source from the builder. $o: query, categories/tags/performers/studios (lists of slugs), orientation,
     * content_type, min_minutes, max_minutes, sort, outside. Reads it once to check the key and the search work.
     * @return array{config: array, name: string}
     */
    public static function Options(array $o, string $key): array
    {
        return self::Check(self::Config($o), $key);
    }

    /** The builder's fields as a config (checked, without the key). */
    public static function Config(array $o): array
    {
        $c = [];
        if (($q = mb_substr(trim((string)($o['query'] ?? '')), 0, 100)) !== '')
            $c['query'] = $q;
        foreach (self::LISTS as $list => $param)
        {
            $slugs = [];
            foreach (is_array($o[$list] ?? null) ? $o[$list] : explode(',', (string)($o[$list] ?? '')) as $slug)
                if (is_string($slug) && preg_match('~^[a-z0-9][a-z0-9\-_.]{0,79}$~', $slug = strtolower(trim($slug))))
                    $slugs[$slug] = true;
            if (count($slugs) > self::MAX_PICKS)
                throw new SourceError('Pick at most ' . self::MAX_PICKS . ' ' . $list . '.');
            if ($slugs !== [])
                $c[$param] = implode(',', array_keys($slugs));
        }
        foreach (['orientation' => self::ORIENTATIONS, 'content_type' => self::CONTENT_TYPES] as $k => $allowed)
        {
            $v = (string)($o[$k] ?? '');
            if (!in_array($v, $allowed, true))
                throw new SourceError('Pick from the list.');
            if ($v !== '')
                $c[$k] = $v;
        }
        $min = max(0, (int)($o['min_minutes'] ?? 0));
        $max = max(0, (int)($o['max_minutes'] ?? 0));
        if ($max > 0 && $min > $max)
            throw new SourceError('The shortest length is longer than the longest.');
        if ($min > 0)
            $c['min_duration'] = min($min, 600) * 60;
        if ($max > 0)
            $c['max_duration'] = min($max, 600) * 60;
        $sort = (string)($o['sort'] ?? 'newest');
        if (!in_array($sort, self::SORTS, true))
            throw new SourceError('Pick an order from the list.');
        if ($sort !== 'newest')
            $c['sort'] = $sort;
        if (!empty($o['outside']))
            $c['outside'] = true;
        return $c;
    }

    /** A config back as the builder's fields. */
    public static function Fields(array $c): array
    {
        $f = ['query' => (string)($c['query'] ?? ''), 'orientation' => (string)($c['orientation'] ?? ''),
            'content_type' => (string)($c['content_type'] ?? ''), 'sort' => (string)($c['sort'] ?? 'newest'),
            'min_minutes' => intdiv((int)($c['min_duration'] ?? 0), 60), 'max_minutes' => intdiv((int)($c['max_duration'] ?? 0), 60),
            'outside' => !empty($c['outside'])];
        foreach (self::LISTS as $list => $param)
            $f[$list] = array_values(array_filter(explode(',', (string)($c[$param] ?? ''))));
        return $f;
    }

    /** @return array{config: array, name: string} */
    private static function Check(array $config, string $key): array
    {
        self::Call(['key' => self::Key($key)] + $config, 'search', ['per_page' => 1]);
        return ['config' => $config, 'name' => self::Name($config)];
    }

    /** A key as typed, checked for shape. */
    public static function Key(string $key): string
    {
        $key = trim($key);
        if (!preg_match(self::KEY_PATTERN, $key))
            throw new SourceError('Give your RapidAPI key for the library first (Settings → Video library; from your RapidAPI account, Apps → Authorization).');
        return $key;
    }

    /** Whether the key works: one small search. */
    public static function Try(string $key): void
    {
        self::Call(['key' => self::Key($key)], 'search', ['per_page' => 1]);
    }

    /**
     * One of the library's lists ($kind in `LISTS`), a page at a time, optionally narrowed by words:
     * [{slug, name, count}] (fields read loosely: entries without a slug are left out).
     * @return list<array{slug: string, name: string, count: int}>
     */
    public static function List(string $key, string $kind, string $q = '', int $page = 1, int $per = 100): array
    {
        if (!isset(self::LISTS[$kind]))
            throw new SourceError('There\'s no such list.');
        $params = ['page' => max(1, $page), 'per_page' => max(1, min(100, $per))];
        if (($q = mb_substr(trim($q), 0, 60)) !== '')
            $params['query'] = $q;
        $data = self::Call(['key' => self::Key($key)], $kind, $params, false);
        $rows = $data['results'] ?? $data['data'] ?? $data[$kind] ?? $data['items'] ?? (array_is_list($data) ? $data : []);
        $out = [];
        foreach ((array)$rows as $r)
        {
            if (is_string($r))
                $r = ['slug' => $r];
            if (!is_array($r))
                continue;
            $slug = strtolower(trim((string)($r['slug'] ?? $r['id'] ?? '')));
            if (!preg_match('~^[a-z0-9][a-z0-9\-_.]{0,79}$~', $slug))
                continue;
            $name = trim((string)($r['name'] ?? $r['title'] ?? $r['label'] ?? ''));
            $out[] = ['slug' => $slug, 'name' => mb_substr($name !== '' ? $name : str_replace('-', ' ', $slug), 0, 80),
                'count' => (int)($r['count'] ?? $r['video_count'] ?? $r['videos_count'] ?? $r['videos'] ?? $r['total'] ?? 0)];
        }
        return $out;
    }

    /**
     * A search of the whole library (the app's search box, no source needed): {items, total|null}, a page at a time.
     * $sort in `SORTS`.
     */
    public static function Search(string $key, string $q, int $page = 1, string $sort = 'popular', int $per = 24): array
    {
        $c = ['key' => self::Key($key), 'sort' => in_array($sort, self::SORTS, true) ? $sort : 'popular'];
        if (($q = mb_substr(trim($q), 0, 100)) !== '')
            $c['query'] = $q;
        return self::Found(self::Call($c, 'search', ['page' => max(1, $page), 'per_page' => max(1, min(50, $per))]));
    }

    /** One video by its id (`/videos/{id}`), or null when the library doesn't know it. */
    public static function Video(string $key, string $id): ?array
    {
        if (!preg_match('~^[\w\-]{1,40}$~', $id))
            return null;
        $data = self::Call(['key' => self::Key($key)], 'videos/' . rawurlencode($id), [], false);
        $v = isset($data['id']) ? $data : ($data['result'] ?? $data['video'] ?? $data['data'] ?? null);
        return is_array($v) ? self::Item($v) : null;
    }

    /** Videos like one (`/videos/{id}/related`). */
    public static function Related(string $key, string $id, int $n = 12): array
    {
        if (!preg_match('~^[\w\-]{1,40}$~', $id))
            return [];
        return self::Found(self::Call(['key' => self::Key($key)], 'videos/' . rawurlencode($id) . '/related', ['limit' => max(1, min(24, $n))], false))['items'];
    }

    /** A search's answer as items + how many there are (when it says). */
    private static function Found(array $data): array
    {
        $items = [];
        foreach ((array)($data['results'] ?? $data['videos'] ?? $data['data'] ?? (array_is_list($data) ? $data : [])) as $v)
            if (is_array($v) && ($it = self::Item($v)) !== null)
                $items[] = $it;
        $total = $data['total'] ?? $data['total_results'] ?? $data['count'] ?? $data['meta']['total'] ?? null;
        return ['items' => $items, 'total' => is_numeric($total) ? (int)$total : null];
    }

    /** What a builder search finds now (a few, for the preview): {items, total|null}. */
    public static function Preview(array $o, string $key, int $n = 12): array
    {
        return self::Found(self::Call(['key' => self::Key($key)] + self::Config($o), 'search', ['per_page' => max(1, min(24, $n))]));
    }

    /** @return array{items: list<array>, name: ?string} */
    public static function Fetch(array $config): array
    {
        $data = self::Call($config, 'search', ['per_page' => self::PER_PAGE]);
        $items = [];
        foreach ((array)($data['results'] ?? $data['videos'] ?? $data['data'] ?? []) as $v)
            if (is_array($v) && ($it = self::Item($v, !empty($config['outside']))) !== null)
                $items[] = $it;
        return ['items' => $items, 'name' => null];
    }

    /** What the person typed, as search parameters. */
    public static function Filter(string $input): array
    {
        $input = trim($input);
        if ($input === '' || $input === '*')
            return [];
        if (preg_match('~^(' . implode('|', array_keys(self::FILTERS)) . ')s?\s*:\s*(.+)$~i', $input, $m))
        {
            $slugs = array_values(array_filter(array_map(fn($s) => trim(preg_replace('~[^a-z0-9]+~', '-', strtolower($s)), '-'), explode(',', $m[2]))));
            if ($slugs === [])
                throw new SourceError('Say which ' . strtolower($m[1]) . ' to show.');
            return [self::FILTERS[strtolower($m[1])] => implode(',', array_slice($slugs, 0, 10))];
        }
        return ['query' => mb_substr($input, 0, 100)];
    }

    /** For people: what it shows, never the key. */
    public static function Describe(array $c): string
    {
        $parts = [];
        if (!empty($c['query']))
            $parts[] = 'search: ' . $c['query'];
        foreach (self::FILTERS as $word => $param)
            if (!empty($c[$param]))
                $parts[] = "$word: " . str_replace(',', ', ', $c[$param]);
        return $parts === [] ? 'everything' : implode(' · ', $parts);
    }

    private static function Name(array $c): string
    {
        $what = self::Describe($c);
        $what = $what === 'everything' ? ($c['sort'] ?? 'newest') : preg_replace('~(^|· )(search|tag|category|performer|studio): ~', '$1', $what);
        return mb_substr('Library · ' . $what, 0, 120);
    }

    private static function Call(array $c, string $path, array $q, bool $search = true): array
    {
        $host = (string)($c['host'] ?? self::HOST);
        if (!preg_match('~^[a-z0-9\-]+\.p\.rapidapi\.com$~', $host))
            throw new SourceError('That library\'s address isn\'t a RapidAPI one.');
        if ($search)
        {
            foreach (['query', ...array_values(self::FILTERS), 'orientation', 'content_type', 'min_duration', 'max_duration'] as $k)
                if (!empty($c[$k]))
                    $q[$k] = $c[$k];
            $q['sort'] = in_array($c['sort'] ?? '', self::SORTS, true) ? $c['sort'] : 'newest';
        }
        $url = "https://$host/$path?" . http_build_query($q);
        $r = Http::Answer($url, false, 20, ['X-RapidAPI-Key: ' . ($c['key'] ?? ''), "X-RapidAPI-Host: $host", 'Accept: application/json']);
        $data = json_decode($r['body'], true);
        $said = is_array($data) ? (string)($data['error']['message'] ?? $data['message'] ?? '') : '';
        return match (true)
        {
            $r['status'] === 401 => throw new SourceError('RapidAPI refused the key: check it in your RapidAPI account.'),
            $r['status'] === 403 => throw new SourceError($said !== '' && stripos($said, 'subscribed') !== false
                ? 'Your RapidAPI key isn\'t subscribed to this library yet: subscribe to its plan (there\'s a free one) on RapidAPI, then try again.'
                : 'RapidAPI refused it' . ($said !== '' ? ": $said" : '.')),
            $r['status'] === 429 => throw new SourceError('The library\'s allowance for your key is used up for now: try again later.'),
            $r['status'] === 0 => throw new SourceError('The library didn\'t answer: check the connection.'),
            $r['status'] < 200 || $r['status'] >= 300 => throw new SourceError("The library answered {$r['status']}" . ($said !== '' ? ": $said" : '.')),
            !is_array($data) => throw new SourceError('The library didn\'t answer with JSON.'),
            default => $data,
        };
    }

    /** One video, from the library's answer (fields read loosely: only the id and an https embed are needed). */
    public static function Item(array $v, bool $outside = false): ?array
    {
        $id = (string)($v['id'] ?? '');
        $embed = $v['embed'] ?? [];
        $play = (string)(is_array($embed) ? ($embed['url'] ?? '') : $embed);
        if (!preg_match('~^[\w\-]{1,40}$~', $id) || !preg_match('~^https://[^/\s"\'<>]+/\S*$~', $play))
            return null;
        $thumb = '';
        foreach (['thumbnail', 'thumb', 'thumbnail_url', 'thumb_url', 'image', 'poster', 'preview', 'cover'] as $k)
        {
            $t = $v[$k] ?? null;
            $t = is_array($t) ? ($t['url'] ?? $t['large'] ?? $t['medium'] ?? $t['src'] ?? reset($t) ?: '') : $t;
            if (is_string($t) && preg_match('~^https://\S+$~', $t))
            {
                $thumb = $t;
                break;
            }
        }
        $words = $names = [];
        foreach (['performers', 'studios', 'studio', 'categories', 'tags'] as $k)
            foreach ((array)($v[$k] ?? []) as $w)
            {
                $w = trim(is_array($w) ? (string)($w['name'] ?? $w['title'] ?? $w['slug'] ?? '') : (string)$w);
                $words[] = $w;
                // What the video page links to a search for (each name once).
                if ($w !== '' && count($names) < 24 && mb_strlen($w) <= 60)
                    $names[mb_strtolower($w)] ??= $w;
            }
        $page = (string)($v['url'] ?? $v['page_url'] ?? '');
        $when = $v['published_at'] ?? $v['created_at'] ?? $v['added_at'] ?? $v['added'] ?? $v['date'] ?? $v['upload_date'] ?? '';
        return [
            'ext_id' => $id,
            'type' => 'video',
            'title' => mb_substr(trim((string)($v['title'] ?? '')), 0, 300),
            'description' => mb_substr(trim((string)($v['description'] ?? '')), 0, 2000),
            'thumb' => $thumb,
            'play' => ['kind' => 'iframe', 'url' => $play, 'page' => preg_match('~^https://\S+$~', $page) ? $page : $play, 'browser' => true] + ($outside ? ['outside' => true] : []),
            'duration' => self::Seconds($v['duration'] ?? $v['duration_seconds'] ?? $v['length'] ?? 0),
            'published' => is_numeric($when) ? (int)$when : (int)strtotime((string)$when),
            'labels' => [],
            'tags' => mb_substr(implode(' ', array_filter($words)), 0, 1000),
            'names' => array_values($names),
            'adult' => true,
        ];
    }

    /** 754, "754", "12:34" or "1:02:03" → seconds. */
    public static function Seconds(mixed $d): int
    {
        if (is_int($d) || is_float($d) || (is_string($d) && ctype_digit($d)))
            return max(0, (int)$d);
        if (is_string($d) && preg_match('~^(?:(\d+):)?(\d{1,2}):(\d{2})$~', trim($d), $m))
            return (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)$m[3];
        return 0;
    }
}
