<?php

namespace XeTube;

/**
 * Plays a file from a folder source: the browser's <video> asks GET /media/{item} with Range headers, so seeking works.
 * The file comes from `Catalog::LocalFile` (resolved inside its folder; nothing else on disk can be asked for).
 */
final class Media
{
    public const TYPES = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska',
        'mov' => 'video/quicktime', 'ogv' => 'video/ogg', 'avi' => 'video/x-msvideo'];
    private const CHUNK = 1024 * 1024;

    /** Parses a Range header against a size: [start, end] (inclusive), null = the whole file, false = can't be served. */
    public static function Range(?string $header, int $size): array|null|false
    {
        if ($header === null || $header === '' || $size === 0)
            return null;
        if (!preg_match('~^bytes=(\d*)-(\d*)$~', trim($header), $m) || ($m[1] === '' && $m[2] === ''))
            return null;
        if ($m[1] === '')
        {
            $start = max(0, $size - (int)$m[2]);
            $end = $size - 1;
        }
        else
        {
            $start = (int)$m[1];
            $end = $m[2] === '' ? $size - 1 : min((int)$m[2], $size - 1);
        }
        return $start > $end || $start >= $size ? false : [$start, $end];
    }

    public static function Serve(string $file, ?string $range): void
    {
        set_time_limit(0); // a whole film can take as long as it plays
        $size = (int)filesize($file);
        $type = self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        $r = self::Range($range, $size);
        header('Accept-Ranges: bytes');
        header("Content-Type: $type");
        header('Cache-Control: no-store');
        if ($r === false)
        {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            return;
        }
        [$start, $end] = $r ?? [0, $size - 1];
        if ($r !== null)
        {
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }
        header('Content-Length: ' . max(0, $end - $start + 1));
        if ($size === 0 || ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD')
            return;
        $h = fopen($file, 'rb');
        fseek($h, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($h) && !connection_aborted())
        {
            $chunk = fread($h, min(self::CHUNK, $left));
            if ($chunk === false || $chunk === '')
                break;
            echo $chunk;
            $left -= strlen($chunk);
            flush();
        }
        fclose($h);
    }
}
