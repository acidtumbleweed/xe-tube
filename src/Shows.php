<?php

namespace XeTube;

use XeTube\Fetch\Archive;
use XeTube\Fetch\TvMaze;

/**
 * Shows: which show each video belongs to (rows in `shows`, items.show_id/season/episode/ep_title), worked out from a
 * source's titles by `Episodes::Tag` after every read, plus the episodes inside Internet Archive items that hold a whole
 * show or season (items of type `episode`), and what TVmaze says about a show (cached in the row).
 *
 * A group of titles becomes a show when they said they were episodes, or when at least two videos share it with
 * different titles of their own (two uploads of one film aren't a show).
 */
final class Shows
{
    /** Bump when the rules in `Episodes` change: every source is tagged again on the next start. */
    public const VERSION = 1;
    /** Archive items looked into per read (one request each); the rest wait for the next read or for being opened. */
    public const EXPAND_PER_READ = 12;
    /** Titles that suggest an Archive item holds many episodes. */
    public const MANY = '~\b(?:episodes|season|seasons|complete|collection|series|serials?|chapters|vol(?:ume)?\.?\s*\d)\b~i';
    public const TVMAZE_DAYS = 7;
    public const TVMAZE_NONE_DAYS = 30;

    public function __construct(private Db $db)
    {
    }

    /** Tags every source once after an upgrade (the rules' VERSION). */
    public function EnsureTagged(): void
    {
        if ((int)$this->db->Setting('shows_version', 0) >= self::VERSION)
            return;
        foreach ($this->db->All('SELECT id FROM sources') as $s)
            $this->Retag((int)$s['id']);
        $this->db->SetSetting('shows_version', self::VERSION);
    }

    /** One source's videos (not its Archive episodes, which keep what their item gave them) sorted into shows. */
    public function Retag(int $sourceId): void
    {
        $s = $this->db->One('SELECT id, name FROM sources WHERE id = ?', [$sourceId]);
        if ($s === null)
            return;
        $rows = $this->db->All("SELECT id, title, episodes FROM items WHERE source_id = ? AND type = 'video'", [$sourceId]);
        $titles = array_column($rows, 'title', 'id');
        $tags = Episodes::Tag($titles, $s['name']);
        // Archive items holding many episodes: the show they are, from their own title.
        foreach ($rows as $r)
            if ((int)($r['episodes'] ?? 0) > 1)
            {
                $c = Episodes::Collection($r['title']);
                $tags[$r['id']] = ['show' => $c['show'], 'key' => Episodes::Key($c['show']), 'season' => $c['season'], 'episode' => null, 'title' => '', 'episodic' => true];
            }
        $groups = [];
        foreach ($tags as $id => $t)
            if ($t !== null)
                $groups[$t['key']][$id] = $t;
        $this->db->Write(function (Db $db) use ($sourceId, $groups) {
            $db->Exec("UPDATE items SET show_id = NULL, season = NULL, episode = NULL, ep_title = '' WHERE source_id = ? AND type = 'video'", [$sourceId]);
            foreach ($groups as $key => $members)
            {
                $episodic = (bool)array_filter($members, fn($t) => $t['episodic']);
                $own = count(array_unique(array_filter(array_map(fn($t) => Episodes::Key($t['title']), $members))));
                if (!$episodic && (count($members) < 2 || $own < 2))
                    continue;
                $show = $this->ShowId($db, $key, reset($members)['show'], $episodic);
                foreach ($members as $id => $t)
                    $db->Exec('UPDATE items SET show_id = ?, season = ?, episode = ?, ep_title = ? WHERE id = ?',
                        [$show, $t['season'], $t['episode'], mb_substr($t['title'], 0, 300), $id]);
            }
            $this->Children($db, $sourceId);
            $db->Exec('DELETE FROM shows WHERE id NOT IN (SELECT show_id FROM items WHERE show_id IS NOT NULL)');
        });
    }

    /**
     * Looks inside an Archive item: with two or more videos, each becomes an episode (an item of type `episode` playing
     * its MP4) of the show the item is, and the item counts them. Returns how many it holds (0 = none playable).
     */
    public function Expand(int $itemId): int
    {
        $it = $this->db->One("SELECT i.*, s.kind, s.name AS source_name FROM items i JOIN sources s ON s.id = i.source_id WHERE i.id = ? AND i.type = 'video'", [$itemId]);
        if ($it === null || $it['kind'] !== 'archive')
            return 0;
        $files = Archive::Files((string)$it['ext_id']);
        $n = count($files);
        $this->db->Write(function (Db $db) use ($it, $files, $n) {
            $db->Exec('UPDATE items SET episodes = ? WHERE id = ?', [$n, $it['id']]);
            $db->Exec("DELETE FROM items WHERE source_id = ? AND type = 'episode' AND ext_id LIKE ? ESCAPE '!'",
                [$it['source_id'], str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $it['ext_id']) . '/%']);
            if ($n < 2)
                return;
            $c = Episodes::Collection($it['title']);
            $show = $this->ShowId($db, Episodes::Key($c['show']), $c['show'], true);
            $now = time();
            foreach ($files as $i => $f)
            {
                $season = $f['season'] ?? $c['season'];
                $own = Episodes::FileTitle($f['name'], $c['show']);
                $label = $f['episode'] !== null ? ($season !== null ? "S$season E{$f['episode']}" : "Episode {$f['episode']}") : '';
                $title = $c['show'] . ' – ' . ($own !== '' ? ($label !== '' ? "$label · $own" : $own) : ($label ?: $f['name']));
                $db->Exec(<<<SQL
                    INSERT INTO items (source_id, ext_id, type, title, description, thumb, play, duration, published, category, tags, adult, ord, seen_at,
                        show_id, season, episode, ep_title)
                    VALUES (?, ?, 'episode', ?, '', ?, ?, ?, ?, ?, '', ?, ?, ?, ?, ?, ?, ?)
                    ON CONFLICT (source_id, ext_id) DO NOTHING
                    SQL, [$it['source_id'], $it['ext_id'] . '/' . $f['name'], mb_substr($title, 0, 300), $it['thumb'],
                    json_encode(['kind' => 'file', 'url' => $f['url']], JSON_UNESCAPED_SLASHES), $f['seconds'], (int)$it['published'],
                    $it['category'], (int)$it['adult'], (int)$it['ord'], $now, $show, $season, $f['episode'], mb_substr($own, 0, 300)]);
            }
            $db->Exec('UPDATE items SET show_id = ?, season = ?, episode = NULL WHERE id = ?', [$show, $c['season'], $it['id']]);
        });
        return $n;
    }

    /** After an Archive source's read: looks into a few items whose titles suggest a whole show or season. */
    public function ExpandDue(int $sourceId, int $limit = self::EXPAND_PER_READ): void
    {
        $done = 0;
        foreach ($this->db->All("SELECT id, title FROM items WHERE source_id = ? AND type = 'video' AND episodes IS NULL ORDER BY ord", [$sourceId]) as $r)
        {
            if ($done >= $limit)
                break;
            if (!preg_match(self::MANY, $r['title']))
                continue;
            $done++;
            try
            {
                $this->Expand((int)$r['id']);
            }
            catch (SourceError)
            {
                // Not reachable now: it's tried again on the next read, or when it's opened.
            }
        }
        if ($done > 0)
            $this->Retag($sourceId);
    }

    /** A show's row, with what TVmaze said decoded (null when nothing). */
    public function Get(int $id): ?array
    {
        $r = $this->db->One('SELECT * FROM shows WHERE id = ?', [$id]);
        if ($r === null)
            return null;
        $r['tvmaze'] = $r['tvmaze'] ? json_decode($r['tvmaze'], true) : null;
        return $r;
    }

    /**
     * Asks TVmaze about a show when it's due (a week after a match, a month after none, a day after a failure). Never
     * throws: a show page works without it.
     */
    public function Lookup(int $id): void
    {
        $r = $this->db->One('SELECT * FROM shows WHERE id = ?', [$id]);
        if ($r === null)
            return;
        $age = time() - (int)$r['checked_at'];
        if ($r['checked_at'] !== null && $age < 86400 * ((int)$r['tvmaze_id'] > 0 ? self::TVMAZE_DAYS : self::TVMAZE_NONE_DAYS))
            return;
        $networks = array_column($this->db->All('SELECT DISTINCT s.name FROM items i JOIN sources s ON s.id = i.source_id WHERE i.show_id = ?', [$id]), 'name');
        try
        {
            $show = TvMaze::Find($r['name'], (bool)$r['episodic'], $networks);
            $this->db->Exec('UPDATE shows SET tvmaze_id = ?, tvmaze = ?, checked_at = ? WHERE id = ?',
                [$show['id'] ?? 0, $show === null ? null : json_encode($show, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), time(), $id]);
        }
        catch (SourceError)
        {
            // Asked again in a day; what it had stays.
            $days = (int)$r['tvmaze_id'] > 0 ? self::TVMAZE_DAYS : self::TVMAZE_NONE_DAYS;
            $this->db->Exec('UPDATE shows SET checked_at = ? WHERE id = ?', [time() - 86400 * ($days - 1), $id]);
        }
    }

    private function ShowId(Db $db, string $key, string $name, bool $episodic): int
    {
        $db->Exec('INSERT INTO shows (key, name, episodic) VALUES (?, ?, ?) ON CONFLICT (key) DO UPDATE SET episodic = MAX(shows.episodic, excluded.episodic)',
            [$key, mb_substr($name, 0, 200), $episodic ? 1 : 0]);
        return (int)$db->Value('SELECT id FROM shows WHERE key = ?', [$key]);
    }

    /** Archive episodes follow their item: its category and adult flag, and they go when it goes. */
    private function Children(Db $db, int $sourceId): void
    {
        $db->Exec(<<<SQL
            DELETE FROM items WHERE source_id = ? AND type = 'episode' AND substr(ext_id, 1, instr(ext_id, '/') - 1)
                NOT IN (SELECT ext_id FROM items WHERE source_id = ? AND type <> 'episode')
            SQL, [$sourceId, $sourceId]);
        $db->Exec(<<<SQL
            UPDATE items SET (category, adult) = (SELECT p.category, p.adult FROM items p WHERE p.source_id = items.source_id
                AND p.type <> 'episode' AND p.ext_id = substr(items.ext_id, 1, instr(items.ext_id, '/') - 1))
            WHERE source_id = ? AND type = 'episode'
            SQL, [$sourceId]);
    }
}
