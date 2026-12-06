<?php

namespace XeTube;

/** How long things run: "1:17:26", "85 min", "PT1H2M" → seconds, and an MP4/MOV file's own length (its mvhd box). */
final class Duration
{
    public static function Parse(mixed $v): int
    {
        if (is_array($v))
            $v = $v[0] ?? '';
        if (is_int($v) || is_float($v))
            return max(0, (int)round($v));
        $v = strtolower(trim((string)$v));
        if ($v === '')
            return 0;
        if (preg_match('~^\d+(?:\.\d+)?$~', $v))
            return (int)round((float)$v);
        if (preg_match('~^(\d{1,3}):(\d{1,2})(?::(\d{1,2}))?(?:\.\d+)?$~', $v, $m))
            return isset($m[3]) ? (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)$m[3] : (int)$m[1] * 60 + (int)$m[2];
        if (preg_match('~^pt(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$~', $v, $m))
            return (int)($m[1] ?? 0) * 3600 + (int)($m[2] ?? 0) * 60 + (int)($m[3] ?? 0);
        $s = 0;
        if (preg_match('~(\d+)\s*h~', $v, $m))
            $s += (int)$m[1] * 3600;
        if (preg_match('~(\d+)\s*(?:m\b|min)~', $v, $m))
            $s += (int)$m[1] * 60;
        if (preg_match('~(\d+)\s*s(?:ec)?\b~', $v, $m))
            $s += (int)$m[1];
        return $s;
    }

    /** An MP4/M4V/MOV file's length in seconds (0 when it can't tell): the top-level moov → mvhd box. */
    public static function Mp4(string $file): int
    {
        $h = @fopen($file, 'rb');
        if ($h === false)
            return 0;
        try
        {
            $size = (int)filesize($file);
            $moov = self::Find($h, 0, $size, 'moov');
            if ($moov === null)
                return 0;
            $mvhd = self::Find($h, $moov[0], $moov[1], 'mvhd');
            if ($mvhd === null)
                return 0;
            fseek($h, $mvhd[0]);
            $b = fread($h, 32);
            if (strlen($b) < 20)
                return 0;
            if (ord($b[0]) === 1)
            {
                if (strlen($b) < 32)
                    return 0;
                $scale = unpack('N', substr($b, 20, 4))[1];
                $dur = unpack('J', substr($b, 24, 8))[1];
            }
            else
            {
                $scale = unpack('N', substr($b, 12, 4))[1];
                $dur = unpack('N', substr($b, 16, 4))[1];
            }
            return $scale > 0 ? (int)round($dur / $scale) : 0;
        }
        finally
        {
            fclose($h);
        }
    }

    /** The first box of $type between $from and $to: [where its content starts, where it ends]. */
    private static function Find($h, int $from, int $to, string $type): ?array
    {
        $at = $from;
        for ($n = 0; $at + 8 <= $to && $n < 4096; $n++)
        {
            fseek($h, $at);
            $head = fread($h, 8);
            if (strlen($head) < 8)
                return null;
            $len = unpack('N', substr($head, 0, 4))[1];
            $start = $at + 8;
            if ($len === 1)
            {
                $big = fread($h, 8);
                if (strlen($big) < 8)
                    return null;
                $len = unpack('J', $big)[1];
                $start += 8;
            }
            elseif ($len === 0)
                $len = $to - $at;
            if ($len < 8)
                return null;
            if (substr($head, 4, 4) === $type)
                return [$start, min($to, $at + $len)];
            $at += $len;
        }
        return null;
    }
}
