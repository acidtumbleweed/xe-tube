<?php

namespace XeTube;

/**
 * What IPTV channels are showing, from XMLTV guides (the "EPG"): a playlist names its guide in its header
 * (`x-tvg-url` / `url-tvg`) and each stream its guide channel (`tvg-id`, kept as play.epg). A guide is downloaded at
 * most every `EVERY` (shared by every playlist that names it), read one programme at a time (XMLReader, gzip or not),
 * and only programmes of channels some stream points at, from `BEHIND` ago to `AHEAD` on, are kept in `epg`.
 *
 * Guides are third-party and cover some countries far better than others: a stream without a match simply shows none.
 * Besides the playlists' own, the person may add guides of theirs (setting `ADDED`, ≤ `MAX_ADDED`), read the same way.
 * A stream matches a guide channel by id (tvg-id = <channel id>) or by name (`NameKey` of the stream's name = of one
 * of the channel's display-names, when only one channel in that guide has it): guides other than the playlist's use ids
 * of their own. A stream without a tvg-id is keyed by its name ("name:…", `ItemKey`).
 */
final class Epg
{
    public const EVERY = 12 * 3600;
    public const BEHIND = 3 * 3600;
    public const AHEAD = 36 * 3600;
    public const MAX_BYTES = 200 * 1024 * 1024;
    public const ADDED = 'epg_guides';
    public const MAX_ADDED = 12;
    /** Names made only of these words match nothing ("News", "Live TV"). */
    private const GENERIC = ['the', 'tv', 'news', 'live', 'channel', 'plus', 'one', 'world', 'music', 'sport', 'sports',
        'movies', 'kids', 'radio', 'local', 'international', 'en', 'english'];

    public function __construct(private Db $db, private ?int $now = null)
    {
    }

    /** A guide channel's key: tvg-ids like "Name.us@SD" match the guide's "Name.us" (and each other), case aside. */
    public static function Key(string $id): string
    {
        return strtolower(trim(explode('@', $id)[0]));
    }

    /** A name as guides are matched by it: "name:cbs news boston" ('' for a name too common to tell channels apart). */
    public static function NameKey(string $name): string
    {
        $w = Networks::Words($name);
        if (!$w || !array_diff($w, self::GENERIC) || (count($w) === 1 && (mb_strlen($w[0]) < 3 || ctype_digit($w[0]))))
            return '';
        return 'name:' . implode(' ', $w);
    }

    /** A stream's guide key: its tvg-id, else its name's. */
    public static function ItemKey(array $play, string $title): string
    {
        $id = trim((string)($play['epg'] ?? ''));
        return $id !== '' ? $id : self::NameKey($title);
    }

    /** What the streams here want: [ids (key => true), names (name key => [stream key => true])]. */
    private function Wanted(): array
    {
        $ids = $names = [];
        foreach ($this->db->All("SELECT title, json_extract(play, '$.epg') AS e FROM items WHERE type = 'live'") as $r)
        {
            $key = self::Key(self::ItemKey(['epg' => (string)$r['e']], (string)$r['title']));
            if ($key === '')
                continue;
            if (!str_starts_with($key, 'name:'))
                $ids[$key] = true;
            $n = self::NameKey((string)$r['title']);
            if ($n !== '')
                $names[$n][$key] = true;
        }
        return [$ids, $names];
    }

    /** The guides the person added. */
    public function Added(): array
    {
        return array_values(array_filter((array)$this->db->Setting(self::ADDED, []), fn($u) => is_string($u) && $u !== ''));
    }

    /** Adds a guide of the person's and reads it: '' or what went wrong reading it (it stays added). */
    public function Add(string $url): string
    {
        $url = trim($url);
        if (!preg_match('~^https?://[^\s"<>]+$~i', $url) || strlen($url) > 600)
            throw new SourceError('A guide is the address of an XMLTV file (http:// or https://, .xml or .xml.gz).');
        $added = $this->Added();
        if (!in_array($url, $added, true))
        {
            if (count($added) >= self::MAX_ADDED)
                throw new SourceError('That\'s ' . self::MAX_ADDED . ' guides already: remove one first.');
            $added[] = $url;
            $this->db->SetSetting(self::ADDED, $added);
        }
        return $this->Update($url, true);
    }

    /** Takes a guide of the person's away, with its programmes. */
    public function Remove(string $url): void
    {
        $this->db->SetSetting(self::ADDED, array_values(array_diff($this->Added(), [$url])) ?: null);
        $this->db->Exec('DELETE FROM epg WHERE guide = ?', [$url]);
        $this->db->Exec('DELETE FROM epg_reads WHERE url = ?', [$url]);
    }

    /** Reads the person's guides that are due (or all with $force). */
    public function UpdateAdded(bool $force = false): void
    {
        foreach ($this->Added() as $url)
            $this->Update($url, $force);
    }

    /**
     * Every guide for the Sources page: the person's and the playlists' ($guides = url => playlist names), each with how its
     * last read went and how many channels here it covers.
     */
    public function List(array $playlists): array
    {
        $reads = $this->Reads();
        $channels = array_column($this->db->All('SELECT guide, COUNT(DISTINCT channel) AS n FROM epg GROUP BY guide'), 'n', 'guide');
        $out = [];
        $row = fn(string $url, bool $yours, array $from) => ['url' => $url, 'yours' => $yours, 'from' => implode(', ', $from),
            'readAt' => $reads[$url]['readAt'] ?? 0, 'error' => $reads[$url]['error'] ?? '', 'channels' => (int)($channels[$url] ?? 0)];
        foreach ($this->Added() as $url)
            $out[] = $row($url, true, []);
        foreach ($playlists as $url => $names)
            if (!in_array($url, $this->Added(), true))
                $out[] = $row($url, false, $names);
        return $out;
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
        [$wanted, $names] = $this->Wanted();
        if (!$wanted && !$names)
            return '';
        $file = tempnam(sys_get_temp_dir(), 'xe-epg');
        $error = '';
        $rows = [];
        try
        {
            Http::Download($url, $file, self::MAX_BYTES, 90);
            $rows = self::Read($file, $wanted, $this->Now() - self::BEHIND, $this->Now() + self::AHEAD, $names);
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
     * at a time so a big guide never sits in memory. $names (name key => [stream key => true]) also matches channels by
     * their display-names (a name two of the guide's channels share matches neither); a programme is kept once for each
     * stream key its channel matches.
     */
    public static function Read(string $file, array $wanted, int $from, int $to, array $names = []): array
    {
        $byName = [];  // name key => [guide channel key => true]
        $map = null;   // guide channel key => [stream key => true], made at the first programme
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
                {
                    if ($names && $map === null && ($c = @simplexml_load_string($x->readOuterXml(), \SimpleXMLElement::class, LIBXML_NONET)) !== false)
                        foreach ($c->{'display-name'} as $dn)
                            if (isset($names[$n = self::NameKey((string)$dn)]))
                                $byName[$n][self::Key((string)$c['id'])] = true;
                    $moved = @$x->next();
                }
                continue;
            }
            if ($map === null)
            {
                $map = [];
                foreach ($byName as $n => $channels)
                    if (count($channels) === 1)
                        $map[array_key_first($channels)] = ($map[array_key_first($channels)] ?? []) + $names[$n];
                $byName = [];
            }
            $key = self::Key((string)$x->getAttribute('channel'));
            $targets = $map[$key] ?? [];
            if (isset($wanted[$key]))
                $targets[$key] = true;
            $start = self::Time((string)$x->getAttribute('start'));
            $stop = self::Time((string)$x->getAttribute('stop'));
            if (!$targets || $start === null || $stop === null || $stop <= $from || $start >= $to || $stop <= $start)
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
            foreach (array_keys($targets) as $target)
                $out[] = ['channel' => (string)$target, 'start' => $start, 'stop' => $stop, 'title' => $title, 'subtitle' => self::Text($p->{'sub-title'}),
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
