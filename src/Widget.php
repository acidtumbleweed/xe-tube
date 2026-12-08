<?php

namespace XeTube;

/**
 * xe-tube's widget on xe-widget's board (when xe-widget runs): "For you" = a slideshow of what the home page's For you
 * row would pick, each with its picture. The board never goes online, so pictures travel inside the slides (data:
 * URLs), read once through `Http` and kept in the cache folder. Never anything adult, whatever the setting: a board can
 * be seen by anyone at the computer. A click on a slide opens xe-tube at that video (#/watch/<id>). Sent by POST /api/widget, which the page calls in
 * the background after reading its sources: at most every `EVERY` seconds unless the picks changed.
 */
final class Widget
{
    public const DECLARED = [['name' => 'foryou', 'label' => 'For you', 'kind' => 'slides', 'sizes' => ['2x2', '3x2', '2x1', '4x2', '1x1'],
        'description' => 'A slideshow of videos xe-tube picked for you.']];
    public const SLIDES = 8;
    /** The most a picture may weigh before it's encoded (the board takes data: URLs up to 192 KB). */
    public const MAX_PICTURE = 140_000;
    public const EVERY = 1800;
    /** Bumped when the slides change shape (2 = each opens its video), so an update sends them again at once. */
    public const FORMAT = 2;

    /** The slides for these cards (Catalog::Card shape); $picture(url) = a data: URL or ''. */
    public static function Slides(array $cards, \Closure $picture): array
    {
        $out = [];
        foreach (array_slice($cards, 0, self::SLIDES) as $c)
        {
            $text = trim((string)$c['source'] . ($c['duration'] > 0 ? ' · ' . self::Length((int)$c['duration']) : ''));
            // A click opens xe-tube at that video (xe-widget passes the page on; older xe-widgets just open the app).
            $out[] = ['title' => (string)$c['title'], 'text' => $text, 'image' => $picture((string)$c['thumb']), 'open' => '/#/watch/' . (int)$c['id']];
        }
        return $out;
    }

    /** "45 min", "1 h 20 min". */
    public static function Length(int $seconds): string
    {
        $m = max(1, (int)round($seconds / 60));
        return $m < 60 ? "$m min" : intdiv($m, 60) . ' h' . ($m % 60 ? ' ' . $m % 60 . ' min' : '');
    }

    /** A picture as a data: URL, from the cache folder or read once ('' when it can't be had or is too big). */
    public static function Picture(string $url, string $cacheDir): string
    {
        if (!preg_match('~^https?://~i', $url))
            return '';
        $file = "$cacheDir/" . sha1($url);
        $data = @file_get_contents($file);
        if ($data === false)
        {
            try
            {
                $data = Http::Get($url, false, 6);
            }
            catch (\Throwable)
            {
                return '';
            }
            @mkdir($cacheDir, 0700, true);
            @file_put_contents($file, strlen($data) <= self::MAX_PICTURE ? $data : '');
        }
        $type = self::TypeOf($data);
        return $type !== null && strlen($data) <= self::MAX_PICTURE ? "data:$type;base64," . base64_encode($data) : '';
    }

    /** The picture's type by its first bytes (never by what a server says). */
    public static function TypeOf(string $data): ?string
    {
        return match (true) {
            str_starts_with($data, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($data, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($data, 'GIF87a'), str_starts_with($data, 'GIF89a') => 'image/gif',
            substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    /**
     * Sends the slideshow when the picks changed or `EVERY` passed ($stampFile keeps "<hash> <time>"). $connect returns
     * the xe-widget client or null when it isn't running. Never throws: false = nothing sent.
     */
    public static function Update(array $cards, string $cacheDir, string $stampFile, \Closure $connect): bool
    {
        try
        {
            if (!$cards)
                return false;
            $hash = sha1(self::FORMAT . json_encode(array_column(array_slice($cards, 0, self::SLIDES), 'id')));
            [$was, $at] = explode(' ', (string)@file_get_contents($stampFile) . ' 0');
            if ($was === $hash && time() - (int)$at < self::EVERY)
                return false;
            $board = $connect();
            if ($board === null)
                return false;
            $slides = self::Slides($cards, fn($u) => self::Picture($u, $cacheDir));
            $board->Send('foryou', ['slides' => $slides, 'interval' => 9]);
            @file_put_contents($stampFile, "$hash " . time());
            return true;
        }
        catch (\Throwable)
        {
            return false;
        }
    }
}
