<?php

namespace XeTube\Fetch;

use XeTube\Http;
use XeTube\SourceError;

/**
 * A video feed (RSS 2.0 or Atom: video podcasts, a site's video feed): entries with a video enclosure or media:content.
 * Played in the page (a file, or HLS for .m3u8).
 *
 * config: {url: "https://…/feed.xml"}
 */
final class Rss
{
    /** @return array{config: array, name: string} */
    public static function Resolve(string $input): array
    {
        $url = trim($input);
        $r = self::Read(Http::Get($url));
        if (!$r['items'])
            throw new SourceError('That feed has no videos (enclosures or media:content of type video).');
        return ['config' => ['url' => $url], 'name' => $r['name'] ?: 'Feed'];
    }

    /** @return array{items: list<array>, name: ?string} */
    public static function Fetch(array $config): array
    {
        return self::Read(Http::Get((string)($config['url'] ?? '')));
    }

    /** @return array{items: list<array>, name: string} */
    public static function Read(string $text): array
    {
        $xml = @simplexml_load_string($text, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        if ($xml === false)
            throw new SourceError('That isn\'t an RSS or Atom feed.');
        $atom = $xml->getName() === 'feed';
        $entries = $atom ? $xml->entry : $xml->channel->item;
        $feedImage = $atom ? '' : ((string)($xml->channel->image->url ?? '') ?: (string)($xml->channel->children('http://www.itunes.com/dtds/podcast-1.0.dtd')->image['href'] ?? ''));
        $items = [];
        foreach ($entries as $e)
        {
            $media = $e->children('http://search.yahoo.com/mrss/');
            $itunes = $e->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
            $url = '';
            foreach ($e->enclosure as $enc)
                if (self::IsVideo((string)$enc['type'], (string)$enc['url']))
                    $url = (string)$enc['url'];
            if ($atom)
                foreach ($e->link as $l)
                    if ((string)$l['rel'] === 'enclosure' && self::IsVideo((string)$l['type'], (string)$l['href']))
                        $url = (string)$l['href'];
            $contents = [...iterator_to_array($media->content ?? [], false), ...iterator_to_array($media->group->content ?? [], false)];
            foreach ($contents as $c)
                if ($url === '' && self::IsVideo((string)$c['type'] . ' ' . (string)$c['medium'], (string)$c['url']))
                    $url = (string)$c['url'];
            if (!preg_match('~^https?://~i', $url))
                continue;
            $thumb = (string)($media->thumbnail['url'] ?? $media->group->thumbnail['url'] ?? '') ?: (string)($itunes->image['href'] ?? '') ?: $feedImage;
            $desc = (string)($e->description ?? $e->summary ?? $media->description ?? $itunes->summary ?? '');
            $labels = [];
            foreach ($e->category as $c)
                $labels[] = (string)($c['term'] ?? $c);
            $items[] = [
                'ext_id' => substr(sha1((string)($e->guid ?? $e->id ?? '') ?: $url), 0, 20),
                'type' => 'video',
                'title' => trim((string)$e->title) ?: 'Video',
                'description' => trim(html_entity_decode(strip_tags($desc), ENT_QUOTES | ENT_HTML5)),
                'thumb' => preg_match('~^https?://~i', $thumb) ? $thumb : '',
                'play' => ['kind' => preg_match('~\.m3u8(\?|$)~i', $url) ? 'hls' : 'file', 'url' => $url],
                'duration' => self::Seconds((string)($itunes->duration ?? '')),
                'published' => (int)strtotime((string)($e->pubDate ?? $e->published ?? $e->updated ?? '')),
                'labels' => $labels,
                'tags' => implode(' ', $labels),
                'adult' => false,   // a podcast's "explicit" means language, not adult content
            ];
        }
        $name = trim((string)($atom ? $xml->title : $xml->channel->title));
        return ['items' => $items, 'name' => $name];
    }

    private static function IsVideo(string $type, string $url): bool
    {
        return str_contains(strtolower($type), 'video') || str_contains($type, 'mpegurl') || (bool)preg_match('~\.(mp4|m4v|webm|mov|m3u8)(\?|$)~i', $url);
    }

    private static function Seconds(string $d): int
    {
        if (preg_match('~^(?:(\d+):)?(\d+):(\d+)$~', trim($d), $m))
            return (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)$m[3];
        return (int)$d;
    }
}
