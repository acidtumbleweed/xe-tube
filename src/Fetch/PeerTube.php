<?php

namespace XeTube\Fetch;

use XeTube\Http;
use XeTube\SourceError;

/**
 * A PeerTube instance's videos (its newest, a channel's, or a search), through its public API. Videos the instance
 * marks NSFW are adult. Played in the instance's own embedded player.
 *
 * config: {url: "https://instance", channel?: "name", search?: "words"}
 */
final class PeerTube
{
    /** @return array{config: array, name: string} */
    public static function Resolve(string $input, string $search = ''): array
    {
        $input = trim($input);
        if (!preg_match('~^(https?://[^/\s]+)(?:/(?:c|video-channels)/([\w.\-@]+))?~i', $input, $m))
            throw new SourceError('Give the PeerTube site\'s address (https://…), or a channel\'s (…/c/name).');
        $config = ['url' => strtolower($m[1])];
        if (!empty($m[2]))
            $config['channel'] = $m[2];
        if (trim($search) !== '')
            $config['search'] = trim($search);
        $config0 = Http::Json($config['url'] . '/api/v1/config');
        $site = (string)($config0['instance']['name'] ?? parse_url($config['url'], PHP_URL_HOST));
        $name = isset($config['channel']) ? $config['channel'] . ' · ' . $site : $site;
        return ['config' => $config, 'name' => $name];
    }

    /** @return array{items: list<array>, name: ?string} */
    public static function Fetch(array $config): array
    {
        $base = rtrim((string)($config['url'] ?? ''), '/');
        $q = ['count' => 50, 'sort' => '-publishedAt', 'nsfw' => 'both'];
        if (!empty($config['channel']))
            $url = "$base/api/v1/video-channels/" . rawurlencode($config['channel']) . '/videos?' . http_build_query($q);
        elseif (!empty($config['search']))
            $url = "$base/api/v1/search/videos?" . http_build_query($q + ['search' => $config['search']]);
        else
            $url = "$base/api/v1/videos?" . http_build_query($q);
        $items = [];
        foreach (Http::Json($url)['data'] ?? [] as $v)
        {
            $uuid = (string)($v['uuid'] ?? '');
            if (!preg_match('~^[\w-]{8,}$~', $uuid))
                continue;
            $thumb = (string)($v['thumbnailPath'] ?? $v['previewPath'] ?? '');
            $labels = array_filter([(string)($v['category']['label'] ?? '')]);
            $items[] = [
                'ext_id' => $uuid,
                'type' => !empty($v['isLive']) ? 'live' : 'video',
                'title' => (string)($v['name'] ?? ''),
                'description' => (string)($v['truncatedDescription'] ?? $v['description'] ?? ''),
                'thumb' => $thumb !== '' ? (str_starts_with($thumb, 'http') ? $thumb : $base . $thumb) : '',
                'play' => ['kind' => 'iframe', 'url' => "$base/videos/embed/$uuid"],
                'duration' => (int)($v['duration'] ?? 0),
                'published' => (int)strtotime((string)($v['publishedAt'] ?? '')),
                'labels' => array_values($labels),
                'tags' => trim(implode(' ', (array)($v['tags'] ?? [])) . ' ' . (string)($v['channel']['displayName'] ?? '')),
                'adult' => !empty($v['nsfw']),
            ];
        }
        return ['items' => $items, 'name' => null];
    }
}
