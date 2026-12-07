<?php

namespace XeTube;

use XeTube\Fetch\Archive;

/**
 * Classic TV: numbered channels, each with a schedule made here, on this computer, for the next hours (setting
 * `tv_hours`), so tuning in starts whatever is "on" part-way through, like a real channel.
 *
 * Channels: one per source (`Sync`: kind source; each entry of an IPTV playlist its own kind live channel) plus mixes
 * made by the person or the assistant (kind mix: rules {sources, categories, words, order}). A source channel whose
 * source streams live (a YouTube channel marked live) shows the stream while it's on.
 *
 * The schedule (`Plan`, run whenever the TV is read): a channel whose schedule ends sooner than half the horizon gets
 * more, from where it ends. Programmes come round least recently aired first (new ones first of all), in the channel's
 * order. Each slot is the programme's length plus room for ads (`tv_ads` minutes per hour), rounded up to `GRID`:
 * what an ad takes comes out of that break, so the next programme still starts on time. Unknown lengths are guessed
 * from the channel's other programmes and corrected once something has played them (`Taste::Progress`).
 */
final class Tv
{
    public const HOURS = [6, 12, 24, 48, 72, 168];
    public const DEFAULT_HOURS = 24;
    /** Minutes of ads allowed for per hour of programme. */
    public const ADS = [0, 2, 4, 8, 12];
    public const DEFAULT_ADS = 4;
    /** absorb: ads eat into the break (a programme that runs over finishes, the next joins in progress); strict: always keep to the clock. */
    public const MODES = ['absorb', 'strict'];
    public const ORDERS = ['source' => 'The source\'s own order', 'newest' => 'Newest first', 'shuffle' => 'Shuffled', 'oldest' => 'Oldest first'];
    public const GRID = 300;
    /** Shorter than this, a video is a short one: its slot is rounded to the minute, not the grid. */
    public const SHORT = 900;
    public const MAX_LENGTH = 4 * 3600;
    public const GUESS = 1200;
    public const FIRST = 2;
    /**
     * A playlist with up to this many streams gets a channel for each by itself; a bigger one (iptv-org's thousands) gets
     * none: the person picks which on the channels page (`LiveChoices`, `AddLive`).
     */
    public const LIVE_AUTO = 40;
    /** Asking YouTube before tuning in (`CheckAhead`): its time limit, and how long to stop asking after no answer. */
    public const CHECK_SECONDS = 3;
    public const CHECK_PAUSE = 'embed_check_pause';
    public const CHECK_PAUSE_SECONDS = 600;
    /** Streams checked in one request (the page asks a few requests at a time). */
    public const CHECK_MAX = 8;
    /** A check is shown for this long. */
    public const CHECK_FRESH = 86400;
    public const STATUS = ['online' => 'Plays here', 'blocked' => 'Blocked here', 'offline' => 'Off the air'];
    /** Streams added as channels in one go. */
    public const LIVE_ADD_MAX = 500;
    public const MAX_WORDS = 8;
    /** A source with this many videos YouTube refused here and none that ever played: its videos stay off the TV. */
    public const REFUSED_SOURCE = 3;
    private const REFUSED_SQL = 'SELECT source_id FROM items WHERE embed IS NOT NULL GROUP BY source_id HAVING SUM(embed = 0) >= ' . self::REFUSED_SOURCE . ' AND SUM(embed = 2) = 0';
    /** Old slots kept (the guide can look back a little). */
    private const KEEP_PAST = 3 * 3600;

    private int $now;

    public function __construct(private Db $db, private Catalog $catalog, private bool $adult = false, ?int $now = null)
    {
        $this->now = $now ?? time();
    }

    // region channels

    /**
     * Gives every source its channel (and each IPTV entry one), numbered after the last: on the first start by
     * category, then name. A channel the person took off the TV stays off; a removed source takes its channel.
     */
    public function Sync(): void
    {
        $have = [];
        foreach ($this->db->All("SELECT source_id, rules, kind FROM channels WHERE source_id IS NOT NULL") as $c)
            $have[$c['kind'] === 'live' ? $c['source_id'] . ':' . ((json_decode($c['rules'], true) ?: [])['ext'] ?? '') : (string)$c['source_id']] = true;
        $new = [];
        $order = array_flip(array_keys(Categories::ALL));
        $builtins = [];
        foreach ($this->db->All('SELECT id, kind, name, category, builtin FROM sources') as $s)
        {
            // Its videos play only in a web browser (they wait for a tap the TV never passes on): no channel.
            if (in_array($s['kind'], Sources::BROWSER_KINDS, true))
                continue;
            if ($s['builtin'] !== null)
                $builtins[$s['builtin']] = (int)$s['id'];
            $cat = $s['category'] !== '' ? $s['category'] : 'more';
            if ($s['kind'] === 'm3u')
            {
                if ((int)$this->db->Value("SELECT COUNT(*) FROM items WHERE source_id = ? AND type = 'live'", [$s['id']]) > self::LIVE_AUTO)
                {
                    // Too many to put them all on: the ones put on by themselves go, the picked ones stay.
                    $this->db->Exec("DELETE FROM channels WHERE source_id = ? AND kind = 'live' AND made_by = 'auto'", [$s['id']]);
                    continue;
                }
                foreach ($this->db->All("SELECT ext_id, title, category FROM items WHERE source_id = ? AND type = 'live' ORDER BY ord", [$s['id']]) as $it)
                    if (!isset($have[$s['id'] . ':' . $it['ext_id']]))
                        $new[] = [$order[$it['category']] ?? 99, $it['title'], 'live', (int)$s['id'], ['ext' => $it['ext_id']], true, null];
            }
            elseif (!isset($have[(string)$s['id']]))
            {
                // A pooled lineup source is on the TV through the theme channels: its own starts off.
                $own = empty(Lineup::DEFAULTS[(string)$s['builtin']][4]['pool']);
                $new[] = [$order[$cat] ?? 99, $s['name'], 'source', (int)$s['id'], [], $own, null];
            }
        }
        // The theme channels the TV starts with, each once (one the person removed stays removed).
        $offered = (array)$this->db->Setting('pools_offered', []);
        $pools = array_diff(array_keys(Lineup::POOLS), $offered);
        foreach ($pools as $key)
        {
            if ($this->db->Value('SELECT id FROM channels WHERE builtin = ?', [$key]) !== null)
                continue;
            [$name, $r] = Lineup::POOLS[$key];
            $r['sources'] = array_values(array_filter(array_map(fn($b) => $builtins[$b] ?? 0, $r['builtins'] ?? [])));
            $rules = self::CleanRules($r);
            if ($rules['sources'] || $rules['categories'] || $rules['words'])
                $new[] = [$order[$rules['categories'][0] ?? 'movies'] ?? 99, $name, 'mix', null, $rules, true, $key];
        }
        if ($new)
        {
            usort($new, fn($a, $b) => [$a[0], mb_strtolower($a[1])] <=> [$b[0], mb_strtolower($b[1])]);
            $this->db->Write(function (Db $db) use ($new) {
                $n = max(self::FIRST - 1, (int)$db->Value('SELECT MAX(number) FROM channels'));
                foreach ($new as [, $name, $kind, $source, $rules, $on, $builtin])
                    $db->Exec('INSERT INTO channels (number, name, kind, source_id, rules, enabled, made_by, builtin, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [++$n, mb_substr($name, 0, 120), $kind, $source, json_encode($rules, JSON_UNESCAPED_SLASHES), $on ? 1 : 0, 'auto', $builtin, $this->now]);
            });
        }
        if ($pools)
            $this->db->SetSetting('pools_offered', array_keys(Lineup::POOLS));
    }

    /** Every channel (off ones too) for the channels page and the assistant: id, number, name, kind, rules, enabled. */
    public function All(): array
    {
        $out = [];
        foreach ($this->db->All('SELECT c.*, s.name AS source_name, s.adult AS source_adult, s.enabled AS source_enabled, s.kind AS source_kind, s.category AS source_category
            FROM channels c LEFT JOIN sources s ON s.id = c.source_id ORDER BY c.number') as $c)
        {
            if (!$this->adult && (int)$c['source_adult'] === 1)
                continue;
            $out[] = $this->View($c);
        }
        return $out;
    }

    public function Get(int $id): ?array
    {
        foreach ($this->All() as $c)
            if ($c['id'] === $id)
                return $c;
        return null;
    }

    private function View(array $c): array
    {
        $rules = json_decode($c['rules'], true) ?: [];
        $category = match ($c['kind']) {
            'mix' => (string)(($rules['categories'] ?? [])[0] ?? 'more'),
            default => (string)($c['source_category'] ?: 'more'),
        };
        return [
            'id' => (int)$c['id'],
            'number' => (int)$c['number'],
            'name' => $c['name'],
            'kind' => $c['kind'],
            'sourceId' => $c['source_id'] === null ? null : (int)$c['source_id'],
            'source' => $c['source_name'],
            'rules' => $c['kind'] === 'mix' ? self::CleanRules($rules) : $rules,
            'category' => $category,
            'icon' => Categories::ALL[$category][1] ?? '✦',
            'enabled' => (bool)$c['enabled'] && ($c['source_id'] === null || (bool)$c['source_enabled']),
            'off' => !(bool)$c['enabled'],
            'madeBy' => $c['made_by'],
        ];
    }

    /** A new mix channel. $f: name, number (0 = the next free), sources, categories, words, order; $by: person | agent. */
    public function Create(array $f, string $by = 'person'): array
    {
        $rules = self::CleanRules($f);
        if (!$rules['sources'] && !$rules['categories'] && !$rules['words'])
            throw new SourceError('Say what the channel shows: sources, categories or words.');
        foreach ($rules['sources'] as $sid)
            if ($this->db->Value('SELECT id FROM sources WHERE id = ?', [$sid]) === null)
                throw new SourceError("There's no source $sid.");
        $name = mb_substr(trim((string)($f['name'] ?? '')), 0, 120);
        if ($name === '')
            throw new SourceError('Give the channel a name.');
        $number = $this->FreeNumber((int)($f['number'] ?? 0));
        $id = $this->db->Exec('INSERT INTO channels (number, name, kind, rules, made_by, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$number, $name, 'mix', json_encode($rules, JSON_UNESCAPED_SLASHES), $by === 'agent' ? 'agent' : 'person', $this->now]);
        return $this->Get($id);
    }

    /** $f: name, number, enabled, and for a mix sources, categories, words, order. Its schedule starts again. */
    public function Update(int $id, array $f): array
    {
        $c = $this->Get($id) ?? throw new SourceError('There\'s no such channel.');
        $name = array_key_exists('name', $f) ? mb_substr(trim((string)$f['name']), 0, 120) : $c['name'];
        $number = $c['number'];
        if (array_key_exists('number', $f) && (int)$f['number'] !== $c['number'])
        {
            $want = (int)$f['number'];
            if ($want < 1 || $want > 9999)
                throw new SourceError('Channel numbers go from 1 to 9999.');
            // Taken: the two swap, like moving a channel on a remote.
            $other = $this->db->Value('SELECT id FROM channels WHERE number = ?', [$want]);
            $this->db->Write(function (Db $db) use ($id, $other, $want, $number) {
                if ($other !== null)
                    $db->Exec('UPDATE channels SET number = -1 WHERE id = ?', [$other]);
                $db->Exec('UPDATE channels SET number = ? WHERE id = ?', [$want, $id]);
                if ($other !== null)
                    $db->Exec('UPDATE channels SET number = ? WHERE id = ?', [$number, $other]);
            });
            $number = $want;
        }
        $rules = $c['rules'];
        $changed = false;
        if ($c['kind'] === 'mix' && array_intersect_key($f, array_flip(['sources', 'categories', 'words', 'order'])))
        {
            $rules = self::CleanRules($f + $c['rules']);
            if (!$rules['sources'] && !$rules['categories'] && !$rules['words'])
                throw new SourceError('Say what the channel shows: sources, categories or words.');
            $changed = $rules != $c['rules'];
        }
        elseif ($c['kind'] === 'source' && array_key_exists('order', $f))
        {
            $rules['order'] = isset(self::ORDERS[(string)$f['order']]) ? (string)$f['order'] : 'source';
            $changed = true;
        }
        $enabled = array_key_exists('enabled', $f) ? (bool)$f['enabled'] : !$c['off'];
        $this->db->Exec('UPDATE channels SET name = ?, rules = ?, enabled = ? WHERE id = ?',
            [$name !== '' ? $name : $c['name'], json_encode($rules, JSON_UNESCAPED_SLASHES), $enabled ? 1 : 0, $id]);
        if ($changed)
            $this->Rebuild($id);
        return $this->Get($id);
    }

    /**
     * The streams of playlists that can become channels: [{id, title, category, source, sourceId, thumb}] by category and
     * name, adult ones only when adult is on, none that's a channel already.
     */
    public function LiveChoices(): array
    {
        $out = [];
        foreach ($this->db->All('SELECT i.id, i.title, i.category, i.thumb, i.ext_id, i.play, s.id AS sid, s.name AS source_name, sc.status, sc.checked_at ' . Catalog::FROM
            . " LEFT JOIN stream_checks sc ON sc.url = json_extract(i.play, '$.url') AND sc.checked_at > ?"
            . ' WHERE ' . Catalog::Filter($this->adult) . " AND s.kind = 'm3u' AND i.type = 'live'
            AND NOT EXISTS (SELECT 1 FROM channels c WHERE c.source_id = s.id AND c.kind = 'live' AND json_extract(c.rules, '$.ext') = i.ext_id)
            ORDER BY s.name COLLATE NOCASE, i.category, i.title COLLATE NOCASE", [$this->now - self::CHECK_FRESH]) as $r)
        {
            $play = json_decode($r['play'], true) ?: [];
            $country = (string)($play['country'] ?? '');
            $out[] = ['id' => (int)$r['id'], 'title' => $r['title'], 'category' => $r['category'], 'source' => $r['source_name'],
                'sourceId' => (int)$r['sid'], 'thumb' => $r['thumb'], 'country' => $country, 'region' => $country !== '' ? Regions::Region($country) : '',
                'geo' => !empty($play['geo']), 'part' => !empty($play['part']), 'status' => (string)($r['status'] ?? '')];
        }
        return $out;
    }

    /**
     * Asks each stream whether it plays from here (at most `CHECK_MAX`): online (it answered with a stream), blocked
     * (refused: kept to its own country, or a login) or offline (no answer, gone). Kept by address. Returns id => status.
     */
    public function CheckStreams(array $itemIds): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $itemIds), fn($v) => $v > 0))), 0, self::CHECK_MAX);
        if (!$ids)
            return [];
        $out = [];
        foreach ($this->db->All("SELECT id, play FROM items WHERE type = 'live' AND id IN (" . implode(',', $ids) . ')') as $r)
        {
            $url = (string)((json_decode($r['play'], true) ?: [])['url'] ?? '');
            if ($url === '')
                continue;
            $status = self::Judge(Http::Probe($url));
            $this->db->Exec('INSERT INTO stream_checks (url, status, checked_at) VALUES (?, ?, ?) ON CONFLICT (url) DO UPDATE SET status = excluded.status, checked_at = excluded.checked_at',
                [$url, $status, $this->now]);
            $out[(int)$r['id']] = $status;
        }
        return $out;
    }

    /** What a stream's first answer says: a playlist, video data, or a refusal. */
    public static function Judge(array $r): string
    {
        $status = (int)$r['status'];
        if (in_array($status, [401, 403, 451], true))
            return 'blocked';
        if ($status < 200 || $status >= 300)
            return 'offline';
        $b = ltrim((string)$r['body']);
        if ($b === '' || preg_match('~^<(!doctype|html|\?xml(?!.*MPD))~i', substr($b, 0, 200)))
            return 'offline';
        return 'online';
    }

    /** Puts playlist streams on the TV, each its own channel after the last (by category, then name). Returns how many. */
    public function AddLive(array $itemIds): int
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $itemIds), fn($v) => $v > 0))), 0, self::LIVE_ADD_MAX);
        if (!$ids)
            throw new SourceError('Pick the streams to put on the TV.');
        $order = array_flip(array_keys(Categories::ALL));
        $add = [];
        foreach (array_chunk($ids, 200) as $chunk)
            foreach ($this->db->All('SELECT i.id, i.title, i.category, i.ext_id, i.adult, s.id AS sid, s.adult AS sadult FROM items i JOIN sources s ON s.id = i.source_id
                WHERE i.id IN (' . implode(',', $chunk) . ") AND i.type = 'live' AND s.kind = 'm3u'") as $r)
            {
                if (!$this->adult && ((int)$r['adult'] || (int)$r['sadult'] || $r['category'] === Categories::ADULT))
                    continue;
                $add[] = [$order[$r['category']] ?? 99, $r['title'], (int)$r['sid'], $r['ext_id']];
            }
        usort($add, fn($a, $b) => [$a[0], mb_strtolower($a[1])] <=> [$b[0], mb_strtolower($b[1])]);
        $n = 0;
        $this->db->Write(function (Db $db) use ($add, &$n) {
            $number = max(self::FIRST - 1, (int)$db->Value('SELECT MAX(number) FROM channels'));
            foreach ($add as [, $title, $sid, $ext])
            {
                if ($db->Value("SELECT id FROM channels WHERE source_id = ? AND kind = 'live' AND json_extract(rules, '$.ext') = ?", [$sid, $ext]) !== null)
                    continue;
                if (++$number > 9999)
                    throw new SourceError('Channel numbers go up to 9999.');
                $db->Exec('INSERT INTO channels (number, name, kind, source_id, rules, made_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$number, mb_substr($title, 0, 120), 'live', $sid, json_encode(['ext' => $ext], JSON_UNESCAPED_SLASHES), 'person', $this->now]);
                $n++;
            }
        });
        return $n;
    }

    /**
     * Whether playlist streams are on the guide: "<sourceId>|<extId>" => channel number (0 = a channel that's off),
     * for the given sources only.
     */
    public function LiveOnGuide(array $sourceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sourceIds), fn($v) => $v > 0)));
        if (!$ids)
            return [];
        $out = [];
        foreach ($this->db->All("SELECT source_id, json_extract(rules, '$.ext') AS ext, enabled, number FROM channels WHERE kind = 'live' AND source_id IN (" . implode(',', $ids) . ')') as $r)
            $out[$r['source_id'] . '|' . $r['ext']] = (int)$r['enabled'] ? (int)$r['number'] : 0;
        return $out;
    }

    /**
     * Puts one playlist stream on the guide or takes it off (the box on its tile): on = its channel switched on, or a new
     * one after the last number; off = `Remove` (one the person added goes, an automatic one is switched off).
     * Returns {on, number}.
     */
    public function LiveGuide(int $itemId, bool $on): array
    {
        $it = $this->db->One("SELECT i.id, i.ext_id, i.source_id FROM items i JOIN sources s ON s.id = i.source_id WHERE i.id = ? AND i.type = 'live' AND s.kind = 'm3u'", [$itemId])
            ?? throw new SourceError('That isn\'t a stream from a playlist.');
        $find = fn() => $this->db->One("SELECT id, enabled, number FROM channels WHERE source_id = ? AND kind = 'live' AND json_extract(rules, '$.ext') = ?", [(int)$it['source_id'], $it['ext_id']]);
        $c = $find();
        if (!$on)
        {
            if ($c !== null)
                $this->Remove((int)$c['id']);
            return ['on' => false, 'number' => null];
        }
        if ($c === null)
        {
            if ($this->AddLive([$itemId]) === 0)
                throw new SourceError('That stream can\'t go on the TV.');
        }
        elseif (!(int)$c['enabled'])
            $this->db->Exec('UPDATE channels SET enabled = 1 WHERE id = ?', [(int)$c['id']]);
        return ['on' => true, 'number' => (int)$find()['number']];
    }

    public const ARRANGE = [
        'category' => 'By category, then sources, mixes and live streams',
        'kind' => 'Sources, then mixes, then live streams (each by category)',
        'name' => 'By name',
    ];

    /**
     * Numbers every channel again from `FIRST`, in one go: by category (a live stream by its own entry's), kind or name;
     * channels that are off go last. Returns how many.
     */
    public function Arrange(string $by): int
    {
        if (!isset(self::ARRANGE[$by]))
            throw new SourceError('Sort channels by category, kind or name.');
        $order = array_flip(array_keys(Categories::ALL));
        $kinds = ['source' => 0, 'mix' => 1, 'live' => 2];
        $rows = [];
        foreach ($this->db->All("SELECT c.id, c.name, c.kind, c.enabled, c.rules, s.category AS scat, s.enabled AS senabled,
                (SELECT i.category FROM items i WHERE i.source_id = c.source_id AND i.ext_id = json_extract(c.rules, '$.ext')) AS icat
            FROM channels c LEFT JOIN sources s ON s.id = c.source_id") as $c)
        {
            $cat = match ($c['kind']) {
                'live' => (string)($c['icat'] ?: $c['scat']),
                'mix' => (string)(((json_decode($c['rules'], true) ?: [])['categories'] ?? [])[0] ?? ''),
                default => (string)$c['scat'],
            };
            $catKey = $order[$cat !== '' ? $cat : 'more'] ?? 99;
            $kind = $kinds[$c['kind']] ?? 3;
            $name = mb_strtolower($c['name']);
            $off = !(int)$c['enabled'] || ($c['senabled'] !== null && !(int)$c['senabled']) ? 1 : 0;
            $rows[] = [(int)$c['id'], match ($by) {
                'category' => [$off, $catKey, $kind, $name],
                'kind' => [$off, $kind, $catKey, $name],
                default => [$off, $name],
            }];
        }
        usort($rows, fn($a, $b) => $a[1] <=> $b[1]);
        $this->db->Write(function (Db $db) use ($rows) {
            $db->Exec('UPDATE channels SET number = -id');
            foreach ($rows as $i => [$id])
                $db->Exec('UPDATE channels SET number = ? WHERE id = ?', [self::FIRST + $i, $id]);
        });
        return count($rows);
    }

    /** A mix or a picked stream goes; a source's own channel is only taken off the TV (it would come back otherwise). */
    public function Remove(int $id): void
    {
        $c = $this->Get($id) ?? throw new SourceError('There\'s no such channel.');
        if ($c['kind'] === 'mix' || ($c['kind'] === 'live' && $c['madeBy'] === 'person'))
            $this->db->Exec('DELETE FROM channels WHERE id = ?', [$id]);
        else
            $this->db->Exec('UPDATE channels SET enabled = 0 WHERE id = ?', [$id]);
    }

    /** Every mix channel, for "put it in a pool": [{id, name, sources}] by name. */
    public function Pools(): array
    {
        $out = [];
        foreach ($this->db->All("SELECT id, name, rules FROM channels WHERE kind = 'mix' ORDER BY name COLLATE NOCASE") as $c)
            $out[] = ['id' => (int)$c['id'], 'name' => $c['name'], 'sources' => self::CleanRules(json_decode($c['rules'], true) ?: [])['sources']];
        return $out;
    }

    /**
     * How a source is on the TV: 'own' (its own channel is on), 'pool:<id>' (a mix lists it, its own is off) or 'off'
     * (neither: its videos are still in Browse, search and channels by category).
     */
    public function Placement(int $sourceId, ?array $pools = null): string
    {
        if ((int)$this->db->Value("SELECT enabled FROM channels WHERE source_id = ? AND kind = 'source'", [$sourceId]) === 1)
            return 'own';
        foreach ($pools ?? $this->Pools() as $p)
            if (in_array($sourceId, $p['sources'], true))
                return 'pool:' . $p['id'];
        return 'off';
    }

    /**
     * Puts a source on the TV: $how = own (its own channel, in no pool), pool:<mix id> (in that pool, its own channel
     * off), new:<name> (a new pool of it), off (neither). One place at a time; a pool left with nothing goes. Returns
     * what it did, in words.
     */
    public function Place(int $sourceId, string $how): string
    {
        $this->Sync();
        $own = $this->db->Value("SELECT id FROM channels WHERE source_id = ? AND kind = 'source'", [$sourceId]);
        if ($own === null)
            throw new SourceError('That source has no channel to place.');
        $target = null;
        if (str_starts_with($how, 'pool:'))
        {
            $target = (int)substr($how, 5);
            if ($this->db->Value("SELECT id FROM channels WHERE id = ? AND kind = 'mix'", [$target]) === null)
                throw new SourceError('There\'s no such pool.');
        }
        elseif (str_starts_with($how, 'new:'))
        {
            $name = trim(substr($how, 4));
            if ($name === '')
                throw new SourceError('Give the pool a name.');
        }
        elseif (!in_array($how, ['own', 'off'], true))
            throw new SourceError('Say how it goes on the TV.');
        $changed = [(int)$own];
        $this->db->Write(function (Db $db) use ($sourceId, $own, $how, $target, &$changed) {
            foreach ($this->Pools() as $p)
            {
                if ($p['id'] === $target || !in_array($sourceId, $p['sources'], true))
                    continue;
                $rules = self::CleanRules(json_decode((string)$db->Value('SELECT rules FROM channels WHERE id = ?', [$p['id']]), true) ?: []);
                $rules['sources'] = array_values(array_diff($rules['sources'], [$sourceId]));
                $changed[] = $p['id'];
                if (!$rules['sources'] && !$rules['categories'] && !$rules['words'])
                    $db->Exec('DELETE FROM channels WHERE id = ?', [$p['id']]);
                else
                    $db->Exec('UPDATE channels SET rules = ? WHERE id = ?', [json_encode($rules, JSON_UNESCAPED_SLASHES), $p['id']]);
            }
            $db->Exec('UPDATE channels SET enabled = ? WHERE id = ?', [$how === 'own' ? 1 : 0, $own]);
        });
        foreach ($changed as $id)
            $this->Rebuild($id);
        if ($target !== null)
        {
            $c = $this->Get($target);
            if (!in_array($sourceId, $c['rules']['sources'], true))
                $this->Update($target, ['sources' => [...$c['rules']['sources'], $sourceId]]);
            return "In the pool $c[name] (channel $c[number]).";
        }
        if (str_starts_with($how, 'new:'))
        {
            $c = $this->Create(['name' => trim(substr($how, 4)), 'sources' => [$sourceId], 'order' => 'shuffle']);
            return "In a new pool, $c[name] (channel $c[number]).";
        }
        return $how === 'own' ? 'On its own channel.' : 'No channel of its own.';
    }

    private function FreeNumber(int $want): int
    {
        if ($want > 0)
        {
            if ($want > 9999)
                throw new SourceError('Channel numbers go from 1 to 9999.');
            if ($this->db->Value('SELECT id FROM channels WHERE number = ?', [$want]) !== null)
                throw new SourceError("Channel $want is taken.");
            return $want;
        }
        return max(self::FIRST - 1, (int)$this->db->Value('SELECT MAX(number) FROM channels')) + 1;
    }

    /** A mix's rules, cleaned: sources (ids), categories (slugs), words, order. */
    public static function CleanRules(array $f): array
    {
        $words = [];
        foreach ((array)($f['words'] ?? []) as $w)
        {
            $w = mb_substr(trim((string)$w), 0, 40);
            if ($w !== '' && !in_array($w, $words, true))
                $words[] = $w;
        }
        $order = (string)($f['order'] ?? 'shuffle');
        return [
            'sources' => array_values(array_unique(array_filter(array_map('intval', (array)($f['sources'] ?? [])), fn($v) => $v > 0))),
            'categories' => array_values(array_unique(array_filter(array_map('strval', (array)($f['categories'] ?? [])), [Categories::class, 'Exists']))),
            'words' => array_slice($words, 0, self::MAX_WORDS),
            'order' => isset(self::ORDERS[$order]) ? $order : 'shuffle',
        ];
    }

    // endregion

    // region the schedule

    public function Hours(): int
    {
        $h = (int)$this->db->Setting('tv_hours', self::DEFAULT_HOURS);
        return in_array($h, self::HOURS, true) ? $h : self::DEFAULT_HOURS;
    }

    public function Ads(): int
    {
        $a = (int)$this->db->Setting('tv_ads', self::DEFAULT_ADS);
        return in_array($a, self::ADS, true) ? $a : self::DEFAULT_ADS;
    }

    public function Mode(): string
    {
        $m = (string)$this->db->Setting('tv_mode', 'absorb');
        return in_array($m, self::MODES, true) ? $m : 'absorb';
    }

    /**
     * How long a programme's slot is: its length + the ads allowance, rounded up to the grid (5 minutes) for a programme,
     * to the minute for a short video (`SHORT`): news clips run one after another instead of each sitting in its own
     * five minutes. A programme after short ones still starts on the grid (`Extend`).
     */
    public function Slot(int $length): int
    {
        $pad = $this->Ads() > 0 ? max(30, (int)ceil($length * $this->Ads() / 60)) : 0;
        $step = $length < self::SHORT ? 60 : self::GRID;
        return max($step, (int)ceil(($length + $pad) / $step) * $step);
    }

    /** Keeps every channel's schedule long enough, and forgets old slots. */
    public function Plan(): void
    {
        $this->Sync();
        $until = $this->now + $this->Hours() * 3600;
        $this->db->Exec('DELETE FROM schedule WHERE ends_at < ?', [$this->now - self::KEEP_PAST]);
        $ends = [];
        foreach ($this->db->All('SELECT channel_id, MAX(ends_at) AS e FROM schedule GROUP BY channel_id') as $r)
            $ends[(int)$r['channel_id']] = (int)$r['e'];
        $due = [];
        foreach ($this->db->All("SELECT c.* FROM channels c LEFT JOIN sources s ON s.id = c.source_id WHERE c.enabled = 1 AND c.kind <> 'live' AND (c.source_id IS NULL OR s.enabled = 1)") as $c)
            if (($ends[(int)$c['id']] ?? 0) < $this->now + $this->Hours() * 1800)
                $due[] = $c;
        if (!$due)
            return;
        $this->db->Write(function () use ($due, $ends, $until) {
            foreach ($due as $c)
                $this->Extend($c, $ends[(int)$c['id']] ?? 0, $until);
        });
    }

    /** Clears what hasn't started yet (one channel, or all): it's planned again on the next read. */
    public function Rebuild(?int $channel = null): void
    {
        if ($channel === null)
            $this->db->Exec('DELETE FROM schedule WHERE starts_at > ?', [$this->now]);
        else
            $this->db->Exec('DELETE FROM schedule WHERE channel_id = ? AND starts_at > ?', [$channel, $this->now]);
    }

    private function Extend(array $c, int $end, int $until, bool $exact = false): void
    {
        $queue = $this->Candidates($c);
        if (!$queue)
            return;
        // A channel with nothing planned starts on the last half hour, so something is already "on"; $exact carries on
        // where a programme was taken out (Unplayable), so what replaces it joins in progress.
        $at = $exact || $end > $this->now ? $end : intdiv($this->now, 1800) * 1800;
        $known = array_filter(array_column($queue, 'duration'), fn($d) => $d > 0);
        sort($known);
        $guess = $known ? $known[intdiv(count($known), 2)] : self::GUESS;
        for ($n = 0; $at < $until && $n < 2000; $n++)
        {
            $it = array_shift($queue);
            $length = $it['duration'] > 0 ? $it['duration'] : $guess;
            // A programme starts on the grid: after short videos the break before it is longer.
            if ($length >= self::SHORT && $at % self::GRID !== 0 && $n > 0)
            {
                $gap = self::GRID - $at % self::GRID;
                $this->db->Exec('UPDATE schedule SET ends_at = ends_at + ? WHERE channel_id = ? AND ends_at = ?', [$gap, $c['id'], $at]);
                $at += $gap;
            }
            $slot = $this->Slot($length);
            $this->db->Exec('INSERT INTO schedule (channel_id, item_id, starts_at, ends_at, length) VALUES (?, ?, ?, ?, ?)',
                [$c['id'], $it['id'], $at, $at + $slot, $length]);
            $this->db->Exec('INSERT INTO aired (channel_id, item_id, at) VALUES (?, ?, ?) ON CONFLICT (channel_id, item_id) DO UPDATE SET at = excluded.at',
                [$c['id'], $it['id'], $at]);
            $queue[] = $it;
            $at += $slot;
        }
    }

    /**
     * What a channel can show, in the order it comes round: never aired first (in the channel's order), then least
     * recently aired. Videos only, playable in the page, between 30 s and `MAX_LENGTH`, never hidden, disliked or (while
     * it's off) adult.
     */
    private function Candidates(array $c): array
    {
        $rules = json_decode($c['rules'], true) ?: [];
        $sql = 'SELECT i.id, i.source_id, i.published, i.ord, i.duration, a.at ' . Catalog::FROM . ' LEFT JOIN aired a ON a.channel_id = ? AND a.item_id = i.id WHERE '
            . Catalog::Filter($this->adult, [], true) . " AND i.type = 'video' AND (i.embed IS NULL OR i.embed > 0) AND json_extract(i.play, '$.browser') IS NULL AND i.source_id NOT IN (' . self::REFUSED_SQL . ') AND i.duration <= " . self::MAX_LENGTH . ' AND (i.duration = 0 OR i.duration >= 30)';
        $args = [$c['id']];
        if ($c['kind'] === 'source')
        {
            $sql .= ' AND i.source_id = ?';
            $args[] = $c['source_id'];
            $order = (string)($rules['order'] ?? 'source');
        }
        else
        {
            $rules = self::CleanRules($rules);
            $either = [];
            if ($rules['sources'])
            {
                $either[] = 'i.source_id IN (' . implode(',', $rules['sources']) . ')';
            }
            if ($rules['categories'])
            {
                $cats = array_values(array_unique(array_merge(...array_map([Categories::class, 'Members'], $rules['categories']))));
                $either[] = 'i.category IN (' . implode(',', array_fill(0, count($cats), '?')) . ')';
                array_push($args, ...$cats);
            }
            if ($either)
                $sql .= ' AND (' . implode(' OR ', $either) . ')';
            if ($rules['words'])
            {
                $any = [];
                foreach ($rules['words'] as $w)
                {
                    $any[] = "(i.title LIKE ? ESCAPE '!' OR i.tags LIKE ? ESCAPE '!' OR i.description LIKE ? ESCAPE '!')";
                    $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $w) . '%';
                    array_push($args, $like, $like, $like);
                }
                $sql .= ' AND (' . implode(' OR ', $any) . ')';
            }
            $order = $rules['order'];
        }
        $rows = $this->db->All($sql . ' LIMIT 5000', $args);
        $seed = (int)$c['id'];
        $key = match ($order) {
            'newest' => fn($r) => [-(int)$r['published'], (int)$r['id']],
            'oldest' => fn($r) => [(int)$r['published'], (int)$r['id']],
            'shuffle' => fn($r) => [crc32($seed . ':' . $r['id']), 0],
            default => fn($r) => [(int)$r['source_id'] === (int)($c['source_id'] ?? 0) ? 0 : 1, (int)$r['ord'], -(int)$r['published']],
        };
        usort($rows, function ($a, $b) use ($key) {
            $x = [$a['at'] === null ? 0 : 1, (int)$a['at']];
            $y = [$b['at'] === null ? 0 : 1, (int)$b['at']];
            return $x <=> $y ?: $key($a) <=> $key($b);
        });
        return array_map(fn($r) => ['id' => (int)$r['id'], 'duration' => (int)$r['duration']], $rows);
    }

    // endregion

    // region watching

    /**
     * The guide: every channel on the TV with its slots between $from and $from + $hours, and what's on now. Slots of
     * items that were hidden since (or are adult while it's off) aren't listed: the channel shows its break there.
     */
    public function Guide(?int $from = null, int $hours = 3): array
    {
        $this->Plan();
        $from ??= intdiv($this->now, 1800) * 1800;
        $to = $from + max(1, min(12, $hours)) * 3600;
        $channels = array_values(array_filter($this->All(), fn($c) => $c['enabled']));
        $slots = [];
        foreach ($this->db->All('SELECT sc.channel_id, sc.starts_at, sc.ends_at, sc.length AS slot_length, ' . Catalog::COLS . ' FROM schedule sc JOIN items i ON i.id = sc.item_id
            JOIN sources s ON s.id = i.source_id LEFT JOIN marks m ON m.item_id = i.id WHERE ' . Catalog::Filter($this->adult) . ' AND sc.ends_at > ? AND sc.starts_at < ? ORDER BY sc.starts_at',
            [$from, $to]) as $r)
            $slots[(int)$r['channel_id']][] = $this->SlotView($r);
        $live = $this->LiveItems();
        $epg = $this->Epg();
        $out = [];
        foreach ($channels as $c)
        {
            $l = $live[$c['id']] ?? null;
            if ($c['kind'] === 'live' && $l === null)
                continue;
            $out[] = $c + ['live' => $l, 'slots' => $l !== null && $c['kind'] === 'live' ? [] : ($slots[$c['id']] ?? []),
                'programmes' => $l !== null && ($l['epg'] ?? '') !== '' ? $epg->Between($l['epg'], $from, $to) : []];
        }
        return ['channels' => $out, 'from' => $from, 'to' => $to, 'now' => $this->now, 'hours' => $this->Hours()];
    }

    /**
     * Tuning in: the channel with what's on now (its play, and where it is: `startsAt`), the next few, and how to keep
     * to the clock (mode, ads). An Archive film is played from its MP4 when it has one (a <video> can start anywhere).
     */
    public function Epg(): Epg
    {
        return new Epg($this->db, $this->now);
    }

    public function Tune(int $number): array
    {
        $this->Plan();
        $this->CheckAhead($number);
        $row = $this->db->Value('SELECT id FROM channels WHERE number = ?', [$number]);
        $c = $row === null ? null : $this->Get((int)$row);
        if ($c === null || !$c['enabled'])
            throw new SourceError('There\'s no channel ' . $number . '.');
        $all = array_values(array_filter($this->All(), fn($x) => $x['enabled']));
        $numbers = array_column($all, 'number');
        $i = array_search($number, $numbers, true);
        $live = $this->LiveItems()[$c['id']] ?? null;
        $slots = [];
        if ($live === null)
            foreach ($this->db->All('SELECT sc.starts_at, sc.ends_at, sc.length AS slot_length, ' . Catalog::COLS . ', i.stream FROM schedule sc JOIN items i ON i.id = sc.item_id
                JOIN sources s ON s.id = i.source_id LEFT JOIN marks m ON m.item_id = i.id WHERE ' . Catalog::Filter($this->adult) . ' AND sc.channel_id = ? AND sc.ends_at > ? ORDER BY sc.starts_at LIMIT 6',
                [$c['id'], $this->now]) as $n => $r)
                $slots[] = $this->SlotView($r) + ($n < 2 ? ['play' => $this->Playable($r), 'description' => mb_substr($r['description'], 0, 600)] : []);
        $now = $slots && $slots[0]['startsAt'] <= $this->now ? array_shift($slots) : null;
        // A live stream's programme guide, when it has one: what's on now (it also drives the bar's progress) and next.
        $epg = $live !== null && ($live['epg'] ?? '') !== '' ? ($this->Epg()->NowNext([$live['epg']])[Epg::Key($live['epg'])] ?? null) : null;
        return [
            'channel' => $c,
            'live' => $live,
            'programme' => $epg,
            'now' => $now,
            'next' => $slots,
            'serverTime' => $this->now,
            'mode' => $this->Mode(),
            'ads' => $this->Ads(),
            'prev' => $i === false ? null : $numbers[($i - 1 + count($numbers)) % count($numbers)],
            'nextChannel' => $i === false ? null : $numbers[($i + 1) % count($numbers)],
            'numbers' => $numbers,
            // Every channel's name by number: the remote shows where it's going before the channel has loaded.
            'names' => array_column($all, 'name', 'number'),
        ];
    }

    /**
     * YouTube lets owners stop a video playing outside youtube.com (or outside some countries); the TV would show "This
     * video is unavailable" for a whole slot. Before tuning in, what's on is asked about once (oEmbed, kept in
     * items.embed) and any that can't play here are taken out (a few rounds: the replacement is checked too).
     */
    private function CheckAhead(int $number): void
    {
        // Tuning waits for this, so it stays short: only what's on now, a few seconds at most, and after an answer
        // that didn't come (offline, YouTube slow or refusing) no asking for a while. The player's own error catches
        // the rest (`Unplayable`).
        if ((int)$this->db->Setting(self::CHECK_PAUSE, 0) > time())
            return;
        for ($round = 0; $round < 3; $round++)
        {
            $r = $this->db->One("SELECT i.id, i.play FROM schedule sc JOIN channels c ON c.id = sc.channel_id JOIN items i ON i.id = sc.item_id
                JOIN sources s ON s.id = i.source_id WHERE c.number = ? AND sc.ends_at > ? AND s.kind = 'youtube' AND i.embed IS NULL ORDER BY sc.starts_at LIMIT 1",
                [$number, $this->now]);
            if ($r === null)
                return;
            $ok = Fetch\YouTube::Embeddable((string)((json_decode($r['play'], true) ?: [])['id'] ?? ''), self::CHECK_SECONDS);
            if ($ok === null)
            {
                $this->db->SetSetting(self::CHECK_PAUSE, time() + self::CHECK_PAUSE_SECONDS);
                return;
            }
            if ($ok)
            {
                $this->db->Exec('UPDATE items SET embed = 1 WHERE id = ?', [$r['id']]);
                return;
            }
            $this->Unplayable((int)$r['id']);
        }
    }

    /**
     * A video that doesn't play here (checked ahead, or the player said so): marked (items.embed 0; 1 = oEmbed allows
     * it, 2 = it played here) and taken off every schedule from where it was (what follows is planned again from that
     * point, so the channel keeps going).
     */
    public function Unplayable(int $item): void
    {
        $this->db->Exec('UPDATE items SET embed = 0 WHERE id = ?', [$item]);
        // Some owners refuse every app (YouTube's error 152): after a few, the whole source comes off.
        $source = (int)$this->db->Value('SELECT source_id FROM items WHERE id = ?', [$item]);
        $refused = (bool)$this->db->Value('SELECT 1 FROM (' . self::REFUSED_SQL . ') WHERE source_id = ?', [$source]);
        $from = $this->db->All('SELECT channel_id, MIN(starts_at) AS s FROM schedule WHERE ends_at > ? AND item_id IN ('
            . ($refused ? 'SELECT id FROM items WHERE source_id = ?' : '?') . ') GROUP BY channel_id', [$this->now, $refused ? $source : $item]);
        if (!$from)
            return;
        $until = $this->now + $this->Hours() * 3600;
        $this->db->Write(function () use ($from, $until) {
            foreach ($from as $f)
            {
                $this->db->Exec('DELETE FROM schedule WHERE channel_id = ? AND starts_at >= ?', [$f['channel_id'], $f['s']]);
                $c = $this->db->One('SELECT * FROM channels WHERE id = ?', [$f['channel_id']]);
                if ($c !== null)
                    $this->Extend($c, (int)$f['s'], $until, true);
            }
        });
    }

    /** It played here (the page saves where it got to): proof its source's videos can play in xe-tube. */
    public function Played(int $item): void
    {
        $this->db->Exec('UPDATE items SET embed = 2 WHERE id = ?', [$item]);
    }

    /** channel id => the live stream it shows now (a live source's stream, an IPTV entry), as a card with its play. */
    /** What each live channel shows now: a stream channel its entry, a source's channel its "live" item. */
    private function LiveItems(): array
    {
        $out = [];
        // Matched in SQL: joining every channel to all its playlist's streams was channels × streams rows (iptv-org's
        // lists ran the guide out of memory).
        foreach ($this->db->All('SELECT c.id AS channel_id, ' . Catalog::COLS . " FROM channels c JOIN items i ON i.source_id = c.source_id
            AND i.ext_id = CASE c.kind WHEN 'live' THEN json_extract(c.rules, '$.ext') ELSE 'live' END
            JOIN sources s ON s.id = i.source_id LEFT JOIN marks m ON m.item_id = i.id WHERE " . Catalog::Filter($this->adult) . " AND i.type = 'live' AND c.kind IN ('source', 'live')") as $r)
            $out[(int)$r['channel_id']] = $this->catalog->Card($r) + ['play' => json_decode($r['play'], true)];
        return $out;
    }

    private function SlotView(array $r): array
    {
        return $this->catalog->Card($r) + ['startsAt' => (int)$r['starts_at'], 'endsAt' => (int)$r['ends_at'], 'length' => (int)$r['slot_length'],
            'channelId' => isset($r['channel_id']) ? (int)$r['channel_id'] : null];
    }

    /** How the TV plays an item: as the catalogue would, except an Archive film from its MP4 (looked up once, kept in `stream`). */
    private function Playable(array $r): array
    {
        $play = json_decode($r['play'], true) ?: [];
        if ($r['source_kind'] !== 'archive')
            return $play;
        $stream = (string)($r['stream'] ?? '');
        if ($stream === '')
        {
            try
            {
                $f = Archive::File((string)$r['ext_id']);
            }
            catch (SourceError)
            {
                return $play;
            }
            $stream = $f['url'] ?? '-';
            $this->db->Exec('UPDATE items SET stream = ? WHERE id = ?', [$stream, $r['id']]);
            if ($f !== null && $f['seconds'] >= 30)
                $this->db->Exec('UPDATE items SET duration = ? WHERE id = ?', [$f['seconds'], $r['id']]);
        }
        return $stream !== '-' ? ['kind' => 'file', 'url' => $stream, 'fallback' => $play] : $play;
    }

    // endregion
}
