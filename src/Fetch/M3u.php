<?php

namespace XeTube\Fetch;

use XeTube\Categories;
use XeTube\Http;
use XeTube\Regions;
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
        // A country's playlist (iptv-org's countries/gb.m3u) says every stream's country.
        $url = (string)($config['url'] ?? '');
        $country = preg_match('~/countries/([a-z]{2})\.m3u8?$~i', $url, $m) ? $m[1] : '';
        $text = Http::Get($url);
        return ['items' => self::Parse($text, $country), 'name' => null, 'guide' => self::Guide($text)];
    }

    /** The programme guide (XMLTV) the playlist's header names (x-tvg-url or url-tvg; the first of a list), or ''. */
    public static function Guide(string $text): string
    {
        $head = strtok(preg_replace('~^\xEF\xBB\xBF~', '', $text), "\r\n");
        if ($head === false || stripos($head, '#EXTM3U') !== 0 || !preg_match('~(?:x-tvg-url|url-tvg)="([^"]+)"~i', $head, $m))
            return '';
        $url = trim(preg_split('~[,\s]+~', $m[1])[0]);
        return preg_match('~^https?://~i', $url) ? $url : '';
    }

    /**
     * Each entry with its address; play also carries `country` (tvg-country, the code in a tvg-id "Name.uk@HD", or the
     * playlist's), `geo` and `part` (iptv-org's "[Geo-blocked]" and "[Not 24/7]" after the name, taken off it).
     */
    public static function Parse(string $text, string $country = ''): array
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
            $flags = [];
            while (preg_match('~\s*\[((?:Geo-blocked|Not 24/7)(?:;(?:Geo-blocked|Not 24/7))*)\]\s*$~i', $title, $f))
            {
                array_push($flags, ...array_map('strtolower', explode(';', $f[1])));
                $title = substr($title, 0, -strlen($f[0]));
            }
            $title = $title !== '' ? $title : ($attrs['tvg-name'] ?? 'Channel');
            $code = Regions::Code(explode(';', (string)($attrs['tvg-country'] ?? ''))[0]);
            if ($code === '' && preg_match('~\.([a-z]{2})(?:@|$)~i', (string)($attrs['tvg-id'] ?? ''), $c))
                $code = Regions::Code($c[1]);
            $code = $code !== '' ? $code : Regions::Code($country);
            $group = (string)($attrs['group-title'] ?? '');
            $file = (bool)preg_match('~\.(mp4|webm|mkv|mov|m4v)(\?|$)~i', $line);
            $items[] = [
                'ext_id' => substr(sha1($line), 0, 20),
                'type' => $file ? 'video' : 'live',
                'title' => $title,
                'description' => $group,
                'thumb' => preg_match('~^https?://~i', $attrs['tvg-logo'] ?? '') ? $attrs['tvg-logo'] : '',
                'play' => ['kind' => preg_match('~\.m3u8(\?|$)~i', $line) || !$file ? 'hls' : 'file', 'url' => $line]
                    + array_filter(['country' => $code, 'epg' => trim((string)($attrs['tvg-id'] ?? '')), 'geo' => in_array('geo-blocked', $flags, true), 'part' => in_array('not 24/7', $flags, true)]),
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
