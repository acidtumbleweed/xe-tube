<?php

namespace XeTube\Fetch;

use XeTube\Http;
use XeTube\SourceError;

/**
 * An 18+ video library reached through RapidAPI (a catalogue with a search and a permanent embedded player per video;
 * the person brings their own RapidAPI key). Everything it lists is adult. Its player (another site's, inside it) waits
 * for a tap and opens ad windows, which the desktop window can't give it: `play.browser` = it plays in the person's web
 * browser (the watch page offers that first, trying it here second), and it never goes on the TV.
 *
 * config: {key: "RapidAPI key", host?: "…p.rapidapi.com", query?, tags?, categories?, performers?, studios?,
 *          sort?: newest | popular | longest}
 * What the person types: words to search for, or `tag:x`, `category:x`, `performer:x`, `studio:x` (slugs, several
 * with commas), or `*` for everything newest first.
 */
final class Library
{
    public const HOST = 'porn-api8.p.rapidapi.com';
    public const FILTERS = ['tag' => 'tags', 'category' => 'categories', 'performer' => 'performers', 'studio' => 'studios'];
    public const SORTS = ['newest', 'popular', 'longest'];
    private const PER_PAGE = 50;

    /** @return array{config: array, name: string} */
    public static function Resolve(string $input, string $key, string $sort = 'newest'): array
    {
        $key = trim($key);
        if (!preg_match('~^[\w\-]{16,100}$~', $key))
            throw new SourceError('Give your RapidAPI key for the library (from your RapidAPI account, Apps → Authorization).');
        $config = ['key' => $key] + self::Filter($input);
        if (in_array($sort, self::SORTS, true) && $sort !== 'newest')
            $config['sort'] = $sort;
        self::Call($config, 'search', ['per_page' => 1]);
        return ['config' => $config, 'name' => self::Name($config)];
    }

    /** @return array{items: list<array>, name: ?string} */
    public static function Fetch(array $config): array
    {
        $data = self::Call($config, 'search', ['per_page' => self::PER_PAGE]);
        $items = [];
        foreach ((array)($data['results'] ?? $data['videos'] ?? $data['data'] ?? []) as $v)
            if (is_array($v) && ($it = self::Item($v)) !== null)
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
        foreach (self::FILTERS as $word => $param)
            if (!empty($c[$param]))
                return "$word: " . $c[$param];
        return !empty($c['query']) ? 'search: ' . $c['query'] : 'everything';
    }

    private static function Name(array $c): string
    {
        $what = self::Describe($c);
        return 'Library · ' . ($what === 'everything' ? 'newest' : preg_replace('~^search: ~', '', $what));
    }

    private static function Call(array $c, string $path, array $q): array
    {
        $host = (string)($c['host'] ?? self::HOST);
        if (!preg_match('~^[a-z0-9\-]+\.p\.rapidapi\.com$~', $host))
            throw new SourceError('That library\'s address isn\'t a RapidAPI one.');
        foreach (['query', ...array_values(self::FILTERS)] as $k)
            if (!empty($c[$k]))
                $q[$k] = $c[$k];
        $q['sort'] = in_array($c['sort'] ?? '', self::SORTS, true) ? $c['sort'] : 'newest';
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
    public static function Item(array $v): ?array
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
        $words = [];
        foreach (['tags', 'categories', 'performers', 'studios', 'studio'] as $k)
            foreach ((array)($v[$k] ?? []) as $w)
                $words[] = is_array($w) ? (string)($w['name'] ?? $w['title'] ?? $w['slug'] ?? '') : (string)$w;
        $page = (string)($v['url'] ?? $v['page_url'] ?? '');
        $when = $v['published_at'] ?? $v['created_at'] ?? $v['added_at'] ?? $v['added'] ?? $v['date'] ?? $v['upload_date'] ?? '';
        return [
            'ext_id' => $id,
            'type' => 'video',
            'title' => mb_substr(trim((string)($v['title'] ?? '')), 0, 300),
            'description' => mb_substr(trim((string)($v['description'] ?? '')), 0, 2000),
            'thumb' => $thumb,
            'play' => ['kind' => 'iframe', 'url' => $play, 'page' => preg_match('~^https://\S+$~', $page) ? $page : $play, 'browser' => true],
            'duration' => self::Seconds($v['duration'] ?? $v['duration_seconds'] ?? $v['length'] ?? 0),
            'published' => is_numeric($when) ? (int)$when : (int)strtotime((string)$when),
            'labels' => [],
            'tags' => mb_substr(implode(' ', array_filter(array_map('trim', $words))), 0, 1000),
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
