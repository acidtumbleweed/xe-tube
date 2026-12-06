<?php

namespace XeTube\Fetch;

use XeTube\Http;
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
                'duration' => 0,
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
        $params = ['q' => $q, 'fl' => ['identifier', 'title', 'description', 'year', 'subject', 'publicdate'],
            'sort' => [($config['sort'] ?? 'popular') === 'newest' ? 'publicdate desc' : 'downloads desc'], 'rows' => $rows, 'page' => 1, 'output' => 'json'];
        return Http::Json(self::API . '?' . preg_replace('~%5B\d+%5D~', '%5B%5D', http_build_query($params)));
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
