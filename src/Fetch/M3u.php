<?php

namespace XeTube\Fetch;

use XeTube\Categories;
use XeTube\Http;
use XeTube\SourceError;

/**
 * An IPTV playlist (.m3u / .m3u8 with #EXTINF lines): each entry a live channel (or a video when it points at a
 * file), its logo, and its group-title as the genre. Streams play in the page (HLS through hls.js).
 *
 * config: {url: "https://…/playlist.m3u"}
 */
final class M3u
{
    public const MAX = 3000;

    /** @return array{config: array, name: string} */
    public static function Resolve(string $input): array
    {
        $url = trim($input);
        $items = self::Parse(Http::Get($url));
        if (!$items)
            throw new SourceError('That playlist has no channels (#EXTINF lines with an address).');
        $name = preg_replace('~\.(m3u8?|txt)$~i', '', basename((string)parse_url($url, PHP_URL_PATH))) ?: 'Playlist';
        return ['config' => ['url' => $url], 'name' => $name];
    }

    /** @return array{items: list<array>, name: ?string} */
    public static function Fetch(array $config): array
    {
        return ['items' => self::Parse(Http::Get((string)($config['url'] ?? ''))), 'name' => null];
    }

    /** @return list<array> */
    public static function Parse(string $text): array
    {
        $text = preg_replace('~^\xEF\xBB\xBF~', '', $text);
        $items = [];
        $info = null;
        $seen = [];
        foreach (preg_split('~\r\n|\r|\n~', $text) as $line)
        {
            $line = trim($line);
            if ($line === '')
                continue;
            if (stripos($line, '#EXTINF') === 0)
            {
                $info = $line;
                continue;
            }
            if ($line[0] === '#' || $info === null)
                continue;
            if (!preg_match('~^https?://~i', $line) || isset($seen[$line]))
            {
                $info = null;
                continue;
            }
            $seen[$line] = true;
            $attrs = [];
            preg_match_all('~([\w\-]+)="([^"]*)"~', $info, $am, PREG_SET_ORDER);
            foreach ($am as $a)
                $attrs[strtolower($a[1])] = $a[2];
            // The title follows the first comma outside the attributes' quotes (and may hold commas itself).
            $title = trim(preg_match('~^(?:[^,"]|"[^"]*")*,(.*)$~', $info, $t) ? $t[1] : '');
            $title = $title !== '' ? $title : ($attrs['tvg-name'] ?? 'Channel');
            $group = (string)($attrs['group-title'] ?? '');
            $file = (bool)preg_match('~\.(mp4|webm|mkv|mov|m4v)(\?|$)~i', $line);
            $items[] = [
                'ext_id' => substr(sha1($line), 0, 20),
                'type' => $file ? 'video' : 'live',
                'title' => $title,
                'description' => $group,
                'thumb' => preg_match('~^https?://~i', $attrs['tvg-logo'] ?? '') ? $attrs['tvg-logo'] : '',
                'play' => ['kind' => preg_match('~\.m3u8(\?|$)~i', $line) || !$file ? 'hls' : 'file', 'url' => $line],
                'duration' => 0,
                'published' => 0,
                'labels' => $group !== '' ? preg_split('~;~', $group) : [],
                'tags' => trim($group . ' ' . ($attrs['tvg-country'] ?? '')),
                'adult' => Categories::LooksAdult($group . ' ' . $title),
            ];
            $info = null;
            if (count($items) >= self::MAX)
                break;
        }
        return $items;
    }
}
