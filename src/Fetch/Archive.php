<?php

namespace XeTube\Fetch;

use XeTube\Http;
use XeTube\Duration;
use XeTube\SourceError;

/**
 * The Internet Archive's films and TV (mediatype movies): a collection (feature_films, classic_tv, …) or any search,
 * most downloaded first (or newest). Played in the Archive's own embedded player.
 *
 * config: {collection: "feature_films"} or {query: "…"}, sort: popular | newest, rows: ≤ 200
 */
final class Archive
{
    public const API = 'https://archive.org/advancedsearch.php';

    /** @return array{config: array, name: string} */
    public static function Resolve(string $input, string $sort = 'popular'): array
    {
        $input = trim($input);
        if (preg_match('~archive\.org/details/([\w.\-]+)~', $input, $m))
            $input = $m[1];
        $config = preg_match('~^[\w.\-]+$~', $input) ? ['collection' => $input] : ['query' => $input];
        $config['sort'] = $sort === 'newest' ? 'newest' : 'popular';
        $r = self::Search($config, 1);
        if ((int)($r['response']['numFound'] ?? 0) === 0)
            throw new SourceError('The Internet Archive has no films or videos there.');
        return ['config' => $config, 'name' => isset($config['collection']) ? self::Title($config['collection']) : $input];
    }

    /** @return array{items: list<array>, name: ?string} */
    public static function Fetch(array $config): array
    {
        $r = self::Search($config, max(1, min(200, (int)($config['rows'] ?? 100))));
        $items = [];
        foreach ($r['response']['docs'] ?? [] as $d)
        {
            $id = (string)($d['identifier'] ?? '');
            if (!preg_match('~^[\w.\-]+$~', $id))
                continue;
            $subjects = is_array($d['subject'] ?? null) ? $d['subject'] : (isset($d['subject']) ? [(string)$d['subject']] : []);
            $description = is_array($d['description'] ?? null) ? implode("\n", $d['description']) : (string)($d['description'] ?? '');
            $year = (int)($d['year'] ?? 0);
            $items[] = [
                'ext_id' => $id,
                'type' => 'video',
                'title' => self::Text(is_array($d['title'] ?? null) ? $d['title'][0] : (string)($d['title'] ?? $id)) . ($year ? " ($year)" : ''),
                'description' => self::Text($description),
                'thumb' => "https://archive.org/services/img/$id",
                'play' => ['kind' => 'iframe', 'url' => "https://archive.org/embed/$id"],
                'duration' => Duration::Parse($d['runtime'] ?? ''),
                'published' => $year ? (int)gmmktime(0, 0, 0, 1, 1, $year) : (int)strtotime((string)($d['publicdate'] ?? '')),
                'labels' => array_map('strval', $subjects),
                'tags' => implode(' ', array_map('strval', array_slice($subjects, 0, 12))),
                'adult' => false,
            ];
        }
        return ['items' => $items, 'name' => null];
    }

    private static function Search(array $config, int $rows): array
    {
        $q = isset($config['collection']) ? 'collection:' . $config['collection'] : '(' . (string)($config['query'] ?? '') . ')';
        $q .= ' AND mediatype:movies';
        $params = ['q' => $q, 'fl' => ['identifier', 'title', 'description', 'year', 'subject', 'publicdate', 'runtime'],
            'sort' => [($config['sort'] ?? 'popular') === 'newest' ? 'publicdate desc' : 'downloads desc'], 'rows' => $rows, 'page' => 1, 'output' => 'json'];
        return Http::Json(self::API . '?' . preg_replace('~%5B\d+%5D~', '%5B%5D', http_build_query($params)));
    }

    /**
     * An item's playable file, for the TV (a <video> can start at any second and says where it is; the embed can't):
     * {url, seconds} of its best MP4 (h.264 first, then the 512 kb copy, then any .mp4), or null when it has none.
     */
    public static function File(string $id): ?array
    {
        if (!preg_match('~^[\w.\-]+$~', $id))
            return null;
        $files = Http::Json('https://archive.org/metadata/' . rawurlencode($id) . '/files')['result'] ?? [];
        $best = null;
        $rank = 0;
        foreach (is_array($files) ? $files : [] as $f)
        {
            $name = (string)($f['name'] ?? '');
            if (!str_ends_with(strtolower($name), '.mp4') || str_contains($name, '/'))
                continue;
            $r = match ((string)($f['format'] ?? '')) { 'h.264' => 3, 'MPEG4' => 2, '512Kb MPEG4' => 2, default => 1 };
            if ($r > $rank)
            {
                $rank = $r;
                $best = ['url' => 'https://archive.org/download/' . rawurlencode($id) . '/' . rawurlencode($name), 'seconds' => Duration::Parse($f['length'] ?? 0)];
            }
        }
        return $best;
    }

    /**
     * Every episode inside one item (a show or a season uploaded as one: "Bonanza public domain episodes"): one playable
     * MP4 per video (h.264 first, then MPEG4, then the 512 kb copy), files in folders too, with the season and episode
     * its name says, in order. At most `MAX_FILES`.
     * @return list<array{name: string, url: string, seconds: int, season: ?int, episode: ?int}>
     */
    public static function Files(string $id): array
    {
        if (!preg_match('~^[\w.\-]+$~', $id))
            return [];
        $files = Http::Json('https://archive.org/metadata/' . rawurlencode($id) . '/files')['result'] ?? [];
        $best = [];
        foreach (is_array($files) ? $files : [] as $f)
        {
            $name = (string)($f['name'] ?? '');
            if (!str_ends_with(strtolower($name), '.mp4') || str_contains("/$name/", '/../'))
                continue;
            $stem = preg_replace('~(?:\.ia|_512kb)?\.mp4$~i', '', $name);
            $rank = match ((string)($f['format'] ?? '')) { 'h.264' => 4, 'h.264 IA' => 3, 'MPEG4' => 2, '512Kb MPEG4' => 1, default => 0 };
            if (!isset($best[$stem]) || $rank > $best[$stem]['rank'])
                $best[$stem] = ['rank' => $rank, 'name' => $name, 'seconds' => Duration::Parse($f['length'] ?? 0)];
        }
        $out = [];
        foreach ($best as $stem => $f)
        {
            $n = \XeTube\Episodes::Numbers(basename($stem));
            $out[] = ['name' => basename($stem), 'url' => 'https://archive.org/download/' . rawurlencode($id) . '/' . implode('/', array_map('rawurlencode', explode('/', $f['name']))),
                'seconds' => $f['seconds'], 'season' => $n['season'], 'episode' => $n['episode']];
        }
        usort($out, fn($a, $b) => [$a['season'] ?? 0, $a['episode'] ?? 0] <=> [$b['season'] ?? 0, $b['episode'] ?? 0] ?: strnatcasecmp($a['name'], $b['name']));
        return array_slice($out, 0, self::MAX_FILES);
    }

    public const MAX_FILES = 500;

    /**
     * Film and TV collections the Archive finds for words: [{collection, name, items, about}], most downloaded first.
     */
    public static function SearchCollections(string $q, int $limit = 10): array
    {
        $params = ['q' => '(' . $q . ') AND mediatype:collection', 'fl' => ['identifier', 'title', 'description', 'item_count'],
            'sort' => ['downloads desc'], 'rows' => $limit, 'page' => 1, 'output' => 'json'];
        $r = Http::Json(self::API . '?' . preg_replace('~%5B\d+%5D~', '%5B%5D', http_build_query($params)));
        $out = [];
        foreach ($r['response']['docs'] ?? [] as $d)
        {
            $id = (string)($d['identifier'] ?? '');
            if (!preg_match('~^[\w.\-]+$~', $id))
                continue;
            $about = is_array($d['description'] ?? null) ? implode(' ', $d['description']) : (string)($d['description'] ?? '');
            $out[] = ['collection' => $id, 'name' => self::Text(is_array($d['title'] ?? null) ? $d['title'][0] : (string)($d['title'] ?? $id)),
                'items' => (int)($d['item_count'] ?? 0), 'about' => mb_substr(self::Text($about), 0, 200)];
        }
        return $out;
    }

    /** A collection's own title (its metadata), else its identifier. */
    private static function Title(string $collection): string
    {
        try
        {
            $m = Http::Json('https://archive.org/metadata/' . rawurlencode($collection) . '/metadata/title');
            return is_string($m['result'] ?? null) ? self::Text($m['result']) : $collection;
        }
        catch (SourceError)
        {
            return $collection;
        }
    }

    private static function Text(string $html): string
    {
        $t = html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>~i', "\n", $html)), ENT_QUOTES | ENT_HTML5);
        return trim(preg_replace("~\n{3,}~", "\n\n", preg_replace('~[ \t]+~', ' ', $t)));
    }
}
