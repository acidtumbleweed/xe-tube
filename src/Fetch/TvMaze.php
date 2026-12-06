<?php

namespace XeTube\Fetch;

use XeTube\Episodes;
use XeTube\Http;
use XeTube\SourceError;

/**
 * TVmaze (api.tvmaze.com, free, no key; its data is CC BY-SA, so pages using it say where it's from): a show's
 * summary, artwork, seasons and every episode, found by the show's name. Only the name is sent.
 *
 * A match must have the same name (`Episodes::Key`), and either the titles said they were episodes ($episodic) or the
 * show's network or web channel is the source the videos came from ("Fixer to Fabulous" on HGTV): a clip channel's
 * series name alone is too often another show's.
 */
final class TvMaze
{
    public const API = 'https://api.tvmaze.com';

    /**
     * The show for a name, or null when TVmaze has none that fits.
     * @param list<string> $networks names of the sources its videos came from
     */
    public static function Find(string $name, bool $episodic, array $networks): ?array
    {
        $key = Episodes::Key($name);
        $nets = array_map([Episodes::class, 'Key'], $networks);
        $found = null;
        foreach (Http::Json(self::API . '/search/shows?q=' . rawurlencode($name)) as $r)
        {
            $s = $r['show'] ?? null;
            if (!is_array($s) || Episodes::Key((string)($s['name'] ?? '')) !== $key)
                continue;
            $net = Episodes::Key((string)($s['network']['name'] ?? $s['webChannel']['name'] ?? ''));
            $onSource = $net !== '' && array_filter($nets, fn($n) => $n !== '' && (str_contains($n, $net) || str_contains($net, $n)));
            if ($onSource)
                return self::Show((int)$s['id']);
            if ($episodic && $found === null)
                $found = (int)$s['id'];
        }
        return $found === null ? null : self::Show($found);
    }

    /** One show with its seasons and episodes, trimmed to what the show page uses. */
    public static function Show(int $id): array
    {
        $s = Http::Json(self::API . "/shows/$id?embed[]=episodes&embed[]=seasons");
        $backdrop = '';
        try
        {
            foreach (Http::Json(self::API . "/shows/$id/images") as $img)
                if (($img['type'] ?? '') === 'background')
                {
                    $backdrop = (string)($img['resolutions']['original']['url'] ?? '');
                    if (!empty($img['main']))
                        break;
                }
        }
        catch (SourceError)
        {
        }
        $episodes = [];
        foreach ($s['_embedded']['episodes'] ?? [] as $e)
            if (isset($e['season']) && is_int($e['number'] ?? null))
                $episodes[] = [
                    'season' => (int)$e['season'],
                    'number' => (int)$e['number'],
                    'name' => (string)($e['name'] ?? ''),
                    'airdate' => (string)($e['airdate'] ?? ''),
                    'runtime' => (int)($e['runtime'] ?? 0),
                    'summary' => self::Text((string)($e['summary'] ?? '')),
                    'image' => self::Image($e['image']['medium'] ?? ''),
                ];
        $seasons = [];
        foreach ($s['_embedded']['seasons'] ?? [] as $se)
            $seasons[] = ['number' => (int)($se['number'] ?? 0), 'name' => (string)($se['name'] ?? ''), 'premiered' => (string)($se['premiereDate'] ?? ''),
                'image' => self::Image($se['image']['medium'] ?? '')];
        return [
            'id' => $id,
            'name' => (string)($s['name'] ?? ''),
            'url' => (string)($s['url'] ?? ''),
            'premiered' => (string)($s['premiered'] ?? ''),
            'ended' => (string)($s['ended'] ?? ''),
            'status' => (string)($s['status'] ?? ''),
            'network' => (string)($s['network']['name'] ?? $s['webChannel']['name'] ?? ''),
            'genres' => array_values(array_map('strval', (array)($s['genres'] ?? []))),
            'summary' => self::Text((string)($s['summary'] ?? '')),
            'poster' => self::Image($s['image']['medium'] ?? ''),
            'backdrop' => self::Image($backdrop),
            'seasons' => $seasons,
            'episodes' => $episodes,
        ];
    }

    private static function Image(mixed $url): string
    {
        return is_string($url) && preg_match('~^https://static\.tvmaze\.com/~', $url) ? $url : '';
    }

    private static function Text(string $html): string
    {
        return trim(preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
    }
}
