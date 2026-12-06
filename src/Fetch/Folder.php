<?php

namespace XeTube\Fetch;

use XeTube\Duration;
use XeTube\SourceError;

/**
 * A folder of your own videos (and its sub-folders, `DEPTH` deep): each file an item, its folder's name as a genre
 * hint ("Movies/…", "Cartoons/…"). Played in the page from GET /media (`Media`), never from elsewhere.
 *
 * config: {path: "/home/you/Videos"}
 */
final class Folder
{
    public const EXTENSIONS = ['mp4', 'm4v', 'webm', 'mkv', 'mov', 'ogv', 'avi'];
    public const DEPTH = 4;
    public const MAX = 5000;

    /** @return array{config: array, name: string} */
    public static function Resolve(string $input): array
    {
        $path = rtrim(trim($input), '/');
        if (str_starts_with($path, '~/'))
            $path = rtrim((string)getenv('HOME'), '/') . substr($path, 1);
        $real = $path !== '' ? realpath($path) : false;
        if ($real === false || !is_dir($real))
            throw new SourceError('That folder isn\'t there.');
        if (!is_readable($real))
            throw new SourceError('xe-tube can\'t read that folder.');
        return ['config' => ['path' => $real], 'name' => basename($real)];
    }

    /** @return array{items: list<array>, name: ?string} */
    public static function Fetch(array $config): array
    {
        $root = realpath((string)($config['path'] ?? ''));
        if ($root === false || !is_dir($root))
            throw new SourceError('The folder ' . ($config['path'] ?? '') . ' isn\'t there any more.');
        $items = [];
        self::Walk($root, '', 0, $items);
        return ['items' => $items, 'name' => null];
    }

    private static function Walk(string $root, string $rel, int $depth, array &$items): void
    {
        $dir = $rel === '' ? $root : "$root/$rel";
        foreach (@scandir($dir) ?: [] as $name)
        {
            if ($name[0] === '.' || count($items) >= self::MAX)
                continue;
            $path = "$dir/$name";
            $r = $rel === '' ? $name : "$rel/$name";
            if (is_link($path))
                continue;
            if (is_dir($path))
            {
                if ($depth < self::DEPTH)
                    self::Walk($root, $r, $depth + 1, $items);
                continue;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, self::EXTENSIONS, true))
                continue;
            $folders = $rel === '' ? [] : explode('/', $rel);
            $items[] = [
                'ext_id' => substr(sha1($r), 0, 20),
                'type' => 'video',
                'title' => self::Title($name),
                'description' => $rel,
                'thumb' => '',
                'play' => ['kind' => 'local', 'path' => $r],
                'duration' => in_array($ext, ['mp4', 'm4v', 'mov'], true) ? Duration::Mp4($path) : 0,
                'published' => (int)@filemtime($path),
                'labels' => array_reverse($folders),
                'tags' => implode(' ', $folders),
                'adult' => false,
            ];
        }
    }

    /** "The.Great.Movie.1951.1080p.mp4" → "The Great Movie 1951". */
    public static function Title(string $file): string
    {
        $t = pathinfo($file, PATHINFO_FILENAME);
        $t = preg_replace('~[._]+~', ' ', $t);
        $t = preg_replace('~\b(480p|720p|1080p|2160p|4k|x264|x265|h264|h265|hevc|bluray|web-?dl|webrip|dvdrip|hdtv|aac|ac3)\b.*$~i', '', $t);
        $t = trim(preg_replace('~\s+~', ' ', $t));
        return $t === '' ? $file : ($t === mb_strtolower($t) ? mb_convert_case($t, MB_CASE_TITLE) : $t);
    }
}
