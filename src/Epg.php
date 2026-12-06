<?php

namespace XeTube;

/**
 * What IPTV channels are showing, from XMLTV guides (the "EPG"): a playlist names its guide in its header
 * (`x-tvg-url` / `url-tvg`) and each stream its guide channel (`tvg-id`, kept as play.epg). A guide is downloaded at
 * most every `EVERY` (shared by every playlist that names it), read one programme at a time (XMLReader, gzip or not),
 * and only programmes of channels some stream points at, from `BEHIND` ago to `AHEAD` on, are kept in `epg`.
 *
 * Guides are third-party and cover some countries far better than others: a stream without a match simply shows none.
 */
final class Epg
{
    public const EVERY = 12 * 3600;
    public const BEHIND = 3 * 3600;
    public const AHEAD = 36 * 3600;
    public const MAX_BYTES = 200 * 1024 * 1024;

    public function __construct(private Db $db, private ?int $now = null)
    {
    }

    /** A guide channel's key: tvg-ids like "Name.us@SD" match the guide's "Name.us" (and each other), case aside. */
    public static function Key(string $id): string
    {
        return strtolower(trim(explode('@', $id)[0]));
    }

    /**
     * Reads a guide again when it's due (or $force): '' = done or not due, else what went wrong (also kept in
     * epg_reads). Nothing happens while no stream names a guide channel.
     */
    public function Update(string $url, bool $force = false): string
    {
        if (!preg_match('~^https?://~i', $url))
            return '';
        $read = $this->db->One('SELECT read_at FROM epg_reads WHERE url = ?', [$url]);
        if (!$force && $read !== null && (int)$read['read_at'] > $this->Now() - self::EVERY)
            return '';
        $wanted = [];
        foreach ($this->db->All("SELECT DISTINCT json_extract(play, '$.epg') AS e FROM items WHERE type = 'live' AND json_extract(play, '$.epg') IS NOT NULL") as $r)
            $wanted[self::Key((string)$r['e'])] = true;
        unset($wanted['']);
        if (!$wanted)
            return '';
        $file = tempnam(sys_get_temp_dir(), 'xe-epg');
        $error = '';
        $rows = [];
        try
        {
            Http::Download($url, $file, self::MAX_BYTES, 90);
            $rows = self::Read($file, $wanted, $this->Now() - self::BEHIND, $this->Now() + self::AHEAD);
        }
        catch (\Throwable $e)
        {
            $error = $e instanceof SourceError ? $e->getMessage() : 'The guide couldn\'t be read: ' . $e->getMessage();
        }
        finally
        {
            @unlink($file);
        }
        $this->db->Write(function (Db $db) use ($url, $rows, $error) {
            if ($error === '')
            {
                $db->Exec('DELETE FROM epg WHERE guide = ?', [$url]);
                foreach ($rows as $p)
                    $db->Exec('INSERT OR REPLACE INTO epg (channel, starts_at, ends_at, title, subtitle, description, category, guide) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                        [$p['channel'], $p['start'], $p['stop'], $p['title'], $p['subtitle'], $p['description'], $p['category'], $url]);
            }
            $db->Exec('DELETE FROM epg WHERE ends_at < ?', [$this->Now() - self::BEHIND]);
            $db->Exec('INSERT OR REPLACE INTO epg_reads (url, read_at, programmes, error) VALUES (?, ?, ?, ?)', [$url, $this->Now(), count($rows), $error]);
        });
        return $error;
    }

    /**
     * Programmes of the $wanted channel keys between $from and $to, from an XMLTV file (gzip or plain), read one element
     * at a time so a big guide never sits in memory.
     */
    public static function Read(string $file, array $wanted, int $from, int $to): array
    {
        $head = (string)file_get_contents($file, false, null, 0, 2);
        $path = $head === "\x1f\x8b" ? 'compress.zlib://' . $file : $file;
        $x = new \XMLReader();
        if (!@$x->open($path, null, LIBXML_NONET | LIBXML_COMPACT))
            throw new SourceError('That guide isn\'t XMLTV.');
        $out = [];
        $ok = false;
        // next() already stands on the following node, so the loop reads only when it didn't move.
        $moved = false;
        while ($moved || @$x->read())
        {
            $moved = false;
            if ($x->nodeType !== \XMLReader::ELEMENT)
                continue;
            if ($x->name === 'tv')
            {
                $ok = true;
                continue;
            }
            if ($x->name !== 'programme')
            {
                if ($x->name === 'channel')
                    $moved = @$x->next();
                continue;
            }
            $key = self::Key((string)$x->getAttribute('channel'));
            $start = self::Time((string)$x->getAttribute('start'));
            $stop = self::Time((string)$x->getAttribute('stop'));
            if (!isset($wanted[$key]) || $start === null || $stop === null || $stop <= $from || $start >= $to || $stop <= $start)
            {
                $moved = @$x->next();
                continue;
            }
            $p = @simplexml_load_string($x->readOuterXml(), \SimpleXMLElement::class, LIBXML_NONET);
            $moved = @$x->next();
            if ($p === false)
                continue;
            $title = self::Text($p->title);
            if ($title === '')
                continue;
            $out[] = ['channel' => $key, 'start' => $start, 'stop' => $stop, 'title' => $title, 'subtitle' => self::Text($p->{'sub-title'}),
                'description' => mb_substr(self::Text($p->desc), 0, 600), 'category' => self::Text($p->category)];
        }
        $x->close();
        if (!$ok)
            throw new SourceError('That guide isn\'t XMLTV.');
        return $out;
    }

    /** "20261206193000 +0100" (the zone may be left out: UTC) as a timestamp. */
    public static function Time(string $s): ?int
    {
        if (!preg_match('~^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})?\s*([+-]\d{4})?~', trim($s), $m))
            return null;
        $t = gmmktime((int)$m[4], (int)$m[5], (int)($m[6] ?? 0), (int)$m[2], (int)$m[3], (int)$m[1]);
        if (!empty($m[7]))
            $t -= ($m[7][0] === '-' ? -1 : 1) * ((int)substr($m[7], 1, 2) * 3600 + (int)substr($m[7], 3, 2) * 60);
        return $t;
    }

    private static function Text(?\SimpleXMLElement $e): string
    {
        return $e === null ? '' : trim(preg_replace('~\s+~u', ' ', (string)($e[0] ?? '')));
    }

    /**
     * What's on now and next for each channel key: key => {now: ?programme, next: ?programme}; a programme =
     * {title, subtitle, description, category, startsAt, endsAt}. One query for a page of tiles.
     */
    public function NowNext(array $keys): array
    {
        $keys = array_values(array_unique(array_filter(array_map([self::class, 'Key'], $keys))));
        if (!$keys)
            return [];
        $out = [];
        $at = $this->Now();
        foreach ($this->db->All('SELECT * FROM epg WHERE channel IN (' . implode(',', array_fill(0, count($keys), '?')) . ') AND ends_at > ? AND starts_at < ? ORDER BY channel, starts_at',
            [...$keys, $at, $at + 12 * 3600]) as $r)
        {
            $p = self::View($r);
            $o = &$out[$r['channel']];
            $o ??= ['now' => null, 'next' => null];
            if ($p['startsAt'] <= $at && $o['now'] === null)
                $o['now'] = $p;
            elseif ($p['startsAt'] > $at && $o['next'] === null)
                $o['next'] = $p;
            unset($o);
        }
        return $out;
    }

    /** One channel's programmes between $from and $to. */
    public function Between(string $key, int $from, int $to): array
    {
        return array_map([self::class, 'View'], $this->db->All('SELECT * FROM epg WHERE channel = ? AND ends_at > ? AND starts_at < ? ORDER BY starts_at',
            [self::Key($key), $from, $to]));
    }

    /** How each guide read went: url => {readAt, programmes, error}. */
    public function Reads(): array
    {
        $out = [];
        foreach ($this->db->All('SELECT * FROM epg_reads') as $r)
            $out[$r['url']] = ['readAt' => (int)$r['read_at'], 'programmes' => (int)$r['programmes'], 'error' => (string)$r['error']];
        return $out;
    }

    private static function View(array $r): array
    {
        return ['title' => $r['title'], 'subtitle' => $r['subtitle'], 'description' => $r['description'], 'category' => $r['category'],
            'startsAt' => (int)$r['starts_at'], 'endsAt' => (int)$r['ends_at']];
    }

    private function Now(): int
    {
        return $this->now ?? time();
    }
}
