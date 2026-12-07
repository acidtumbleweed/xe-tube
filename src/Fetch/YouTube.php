<?php

namespace XeTube\Fetch;

use XeTube\Duration;
use XeTube\Http;
use XeTube\SourceError;

/**
 * A YouTube channel or playlist, through its public feed (the newest 15 videos; no API key) and, for a channel marked
 * `live`, its /live page (the stream it's showing now, if any). Played in YouTube's own embedded player.
 *
 * config: {channel: "UC…"} or {playlist: "PL…"}, live: bool, shorts: bool (Shorts are left out unless true)
 */
final class YouTube
{
    /**
     * What a person typed (a channel id, @handle, channel/handle/playlist address) as a config + the channel's name.
     * @return array{config: array, name: string}
     */
    public static function Resolve(string $input): array
    {
        $input = trim($input);
        if (preg_match('~[?&]list=([\w-]{10,})~', $input, $m) || preg_match('~^(PL[\w-]{10,}|UU[\w-]{20,}|OL[\w-]{10,})$~', $input, $m))
        {
            $feed = self::Feed(['playlist' => $m[1]]);
            return ['config' => ['playlist' => $m[1]], 'name' => (string)$feed->title];
        }
        if (preg_match('~(?:^|/channel/)(UC[\w-]{22})(?:[/?#]|$)~', $input, $m))
        {
            $feed = self::Feed(['channel' => $m[1]]);
            return ['config' => ['channel' => $m[1]], 'name' => (string)$feed->title];
        }
        if (preg_match('~(?:^|youtube\.com/)(@[\w.\-]{2,})~i', $input, $m) || preg_match('~youtube\.com/(?:c|user)/([\w.\-]+)~i', $input, $m))
        {
            $path = str_starts_with($m[1], '@') ? $m[1] : 'c/' . $m[1];
            $html = Http::Get('https://www.youtube.com/' . $path, true);
            if (!preg_match('~<link rel="canonical" href="https://www\.youtube\.com/channel/(UC[\w-]{22})"~', $html, $c))
                throw new SourceError("YouTube didn't say which channel $m[1] is.");
            $name = preg_match('~<meta property="og:title" content="([^"]*)"~', $html, $t) ? html_entity_decode($t[1], ENT_QUOTES | ENT_HTML5) : $m[1];
            return ['config' => ['channel' => $c[1]], 'name' => $name];
        }
        throw new SourceError('That isn\'t a YouTube channel or playlist: give its address, @handle or id (UC…).');
    }

    /**
     * A channel is read from its long-form uploads playlist (UULF…: no Shorts) when YouTube has one, else from its own
     * feed with Shorts left out; a channel that posts nothing but Shorts lately keeps them (better than an empty one).
     * @return array{items: list<array>, name: ?string}
     */
    public static function Fetch(array $config): array
    {
        $feed = null;
        $name = null;
        if (!empty($config['channel']) && empty($config['shorts']))
        {
            try
            {
                $long = self::Feed(['playlist' => 'UULF' . substr($config['channel'], 2)]);
                if (count($long->entry) > 0)
                    $feed = $long;
            }
            catch (SourceError)
            {
            }
        }
        $feed ??= self::Feed($config);
        $live = null;
        if (!empty($config['live']) && !empty($config['channel']))
            $live = self::Live($config['channel']);
        $items = self::Entries($feed, $live, !empty($config['shorts']));
        if ($items === [] && empty($config['shorts']))
            $items = self::Entries($feed, $live, true);
        $items = self::WithLengths($config, $items, $live);
        if ($live !== null)
            array_unshift($items, $live);
        return ['items' => $items, 'name' => (string)$feed->title ?: $name];
    }

    private static function Entries(\SimpleXMLElement $feed, ?array $live, bool $shorts): array
    {
        $items = [];
        foreach ($feed->entry as $e)
        {
            $yt = $e->children('http://www.youtube.com/xml/schemas/2015');
            $id = (string)$yt->videoId;
            if (!preg_match('~^[\w-]{11}$~', $id) || ($live !== null && $id === $live['play']['id']))
                continue;
            $link = (string)($e->link['href'] ?? '');
            if (str_contains($link, '/shorts/') && !$shorts)
                continue;
            $media = $e->children('http://search.yahoo.com/mrss/')->group;
            $items[] = [
                'ext_id' => $id,
                'type' => 'video',
                'title' => (string)$e->title,
                'description' => (string)($media->description ?? ''),
                'thumb' => "https://i.ytimg.com/vi/$id/hqdefault.jpg",
                'play' => ['kind' => 'youtube', 'id' => $id],
                'duration' => 0,
                'published' => (int)strtotime((string)$e->published),
                'labels' => [],
                'tags' => (string)($e->author->name ?? ''),
                'adult' => false,
            ];
        }
        return $items;
    }

    /**
     * The feed says nothing about how long a video is, which a TV schedule needs: the channel's Videos tab (or the
     * playlist's page) does, for its first 30 or so. Those lengths go on the feed's videos and the page's other videos
     * join after them. Best effort: when the page can't be read, the feed's videos stay as they are.
     */
    private static function WithLengths(array $config, array $items, ?array $live): array
    {
        try
        {
            $page = self::Lengths($config);
        }
        catch (SourceError)
        {
            return $items;
        }
        $known = [];
        foreach ($items as $i => $it)
            $known[$it['ext_id']] = $i;
        foreach ($page as $v)
        {
            if (isset($known[$v['id']]))
            {
                $items[$known[$v['id']]]['duration'] = $v['seconds'];
                continue;
            }
            if ($v['seconds'] <= 0 || ($live !== null && $v['id'] === $live['play']['id']))
                continue;
            $known[$v['id']] = count($items);
            $items[] = [
                'ext_id' => $v['id'],
                'type' => 'video',
                'title' => $v['title'],
                'description' => '',
                'thumb' => "https://i.ytimg.com/vi/{$v['id']}/hqdefault.jpg",
                'play' => ['kind' => 'youtube', 'id' => $v['id']],
                'duration' => $v['seconds'],
                'published' => 0,
                'labels' => [],
                'tags' => '',
                'adult' => false,
            ];
        }
        return $items;
    }

    /**
     * The videos a channel's Videos tab or a playlist's page lists, with their lengths: [{id, seconds, title}] (seconds 0
     * = not said, e.g. a stream). Read from the page's ytInitialData (lockupViewModel entries).
     */
    public static function Lengths(array $config): array
    {
        $url = !empty($config['playlist']) ? 'https://www.youtube.com/playlist?list=' . rawurlencode($config['playlist'])
            : 'https://www.youtube.com/channel/' . rawurlencode((string)($config['channel'] ?? '')) . '/videos';
        $data = self::InitialData(Http::Get($url, true));
        $out = [];
        $walk = function ($n) use (&$walk, &$out) {
            if (!is_array($n))
                return;
            if (isset($n['lockupViewModel']['contentId']))
            {
                $l = $n['lockupViewModel'];
                if (($l['contentType'] ?? '') === 'LOCKUP_CONTENT_TYPE_VIDEO' && preg_match('~^[\w-]{11}$~', (string)$l['contentId']))
                {
                    $img = json_encode($l['contentImage'] ?? []);
                    $len = preg_match('~"text":"(\d{1,2}(?::\d{2}){1,2})"~', $img, $t) ? Duration::Parse($t[1]) : 0;
                    $out[] = ['id' => (string)$l['contentId'], 'seconds' => $len,
                        'title' => (string)($l['metadata']['lockupMetadataViewModel']['title']['content'] ?? '')];
                }
                return;
            }
            foreach ($n as $v)
                $walk($v);
        };
        $walk($data);
        return $out;
    }

    /**
     * Channels YouTube finds for words: [{channel, name, handle, subscribers, about, thumb}] (its results page, filtered
     * to channels; thumb = its picture on YouTube's image host, or '').
     */
    public static function SearchChannels(string $q, int $limit = 10): array
    {
        $data = self::InitialData(Http::Get('https://www.youtube.com/results?search_query=' . rawurlencode($q) . '&sp=EgIQAg%3D%3D', true));
        $out = [];
        $walk = function ($n) use (&$walk, &$out) {
            if (!is_array($n))
                return;
            if (isset($n['channelRenderer']['channelId']))
            {
                $c = $n['channelRenderer'];
                $text = fn($t) => is_array($t) ? (string)($t['simpleText'] ?? implode('', array_column($t['runs'] ?? [], 'text'))) : '';
                // YouTube puts the @handle where the subscriber count was, and the count where the video count was.
                $handle = $text($c['subscriberCountText'] ?? null);
                $subs = $text($c['videoCountText'] ?? null);
                if (!str_starts_with($handle, '@'))
                    [$handle, $subs] = ['', $handle];
                $thumbs = $c['thumbnail']['thumbnails'] ?? [];
                $thumb = (string)(end($thumbs)['url'] ?? '');
                if (str_starts_with($thumb, '//'))
                    $thumb = 'https:' . $thumb;
                if (!preg_match('~^https://yt\d\.(?:ggpht|googleusercontent)\.com/~', $thumb))
                    $thumb = '';
                $out[] = ['channel' => (string)$c['channelId'], 'name' => $text($c['title'] ?? null), 'handle' => $handle,
                    'subscribers' => $subs, 'about' => mb_substr($text($c['descriptionSnippet'] ?? null), 0, 200), 'thumb' => $thumb];
                return;
            }
            foreach ($n as $v)
                $walk($v);
        };
        $walk($data);
        return array_slice($out, 0, $limit);
    }

    private static function InitialData(string $html): array
    {
        if (!preg_match('~var ytInitialData = (\{.*?\});</script>~s', $html, $m) || !is_array($d = json_decode($m[1], true)))
            throw new SourceError('YouTube\'s page couldn\'t be read.');
        return $d;
    }

    /** The stream a channel shows now, or null when it isn't live. */
    public static function Live(string $channel): ?array
    {
        $html = Http::Get('https://www.youtube.com/channel/' . rawurlencode($channel) . '/live', true);
        if (!str_contains($html, '"isLive":true') || !preg_match('~"currentVideoEndpoint":\{.{0,400}?"videoId":"([\w-]{11})"~s', $html, $m))
            return null;
        $title = preg_match('~"playerOverlayVideoDetailsRenderer":\{"title":\{"simpleText":"((?:[^"\\\\]|\\\\.)*)"~', $html, $t)
            ? (string)json_decode('"' . $t[1] . '"') : 'Live';
        return [
            'ext_id' => 'live',
            'type' => 'live',
            'title' => $title,
            'description' => '',
            'thumb' => "https://i.ytimg.com/vi/$m[1]/hqdefault_live.jpg",
            'play' => ['kind' => 'youtube', 'id' => $m[1]],
            'duration' => 0,
            'published' => 0,
            'labels' => [],
            'tags' => 'live',
            'adult' => false,
        ];
    }

    private static function Feed(array $config): \SimpleXMLElement
    {
        $q = !empty($config['playlist']) ? 'playlist_id=' . rawurlencode($config['playlist']) : 'channel_id=' . rawurlencode((string)($config['channel'] ?? ''));
        $xml = @simplexml_load_string(Http::Get("https://www.youtube.com/feeds/videos.xml?$q"));
        if ($xml === false)
            throw new SourceError('YouTube\'s feed couldn\'t be read.');
        return $xml;
    }

    /**
     * Whether a video may play in another site's player, from YouTube's oEmbed: 200 = yes, 401/403 = its owner turned
     * embedding off, 404 = private or gone (neither plays here), anything else = not known (null).
     */
    public static function Embeddable(string $id, int $timeout = 8): ?bool
    {
        if (!preg_match('~^[\w-]{6,20}$~', $id))
            return null;
        try
        {
            $r = Http::Answer('https://www.youtube.com/oembed?format=json&url=' . rawurlencode('https://www.youtube.com/watch?v=' . $id), false, $timeout);
        }
        catch (SourceError)
        {
            return null;
        }
        return match (true) {
            $r['status'] >= 200 && $r['status'] < 300 => true,
            in_array($r['status'], [401, 403, 404], true) => false,
            default => null,
        };
    }
}
