<?php

namespace XeTube;

/**
 * The app's SQLite database (tube.sqlite in its data folder), through the sqlite3 extension (the bundled PHP has no
 * pdo_sqlite). WAL + a busy timeout: several PHP workers answer at once. The schema is created and upgraded in place
 * by `VERSION` steps in Migrate().
 *
 *   sources  what you watch from (kind + config JSON, category '' = sorted item by item, adult, builtin = its key in
 *            the default lineup)
 *   items    what a source offered (type video | live, play = how to play it, category = where it's shown, ord = its
 *            place in the source's own order: newest, most popular, playlist order; 1000+ = no longer offered)
 *   marks    what you did with an item (watched, position, liked -1/0/1, hidden): your taste is read from these
 *   settings key → JSON
 *   channels the TV's channels: one per source (kind source; m3u entries kind live, rules {source, ext}) made by
 *            `Tv::Sync`, and mixes the person or the assistant made (kind mix, rules {sources, categories, words, order});
 *            enabled 0 = taken off the TV (an automatic one stays off)
 *   schedule what each channel shows when (starts_at → ends_at = the slot, length = the programme's own running time;
 *            the rest of the slot is its break)
 *   aired    when each channel last put each item on (reruns come round least recently aired first)
 *   shows    shows found in titles (`Shows`, `Episodes`): key = the name as a key, episodic = its titles said "episode",
 *            tvmaze = what TVmaze says about it (JSON, `Fetch\TvMaze::Show`), tvmaze_id 0 = TVmaze has none that fits,
 *            checked_at = when it was asked. Items carry show_id, season, episode, ep_title (the episode's own title);
 *            an Internet Archive item holding many episodes has episodes = how many (NULL = not looked at yet) and its
 *            episodes are items of type `episode` (ext_id <item>/<file>), never on the TV or in rows.
 */
final class Db
{
    public const VERSION = 7;
    private \SQLite3 $db;

    public function __construct(string $file)
    {
        @mkdir(dirname($file), 0700, true);
        $this->db = new \SQLite3($file);
        @chmod($file, 0600);
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(10000);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->Migrate();
    }

    private function Migrate(): void
    {
        $have = (int)$this->db->querySingle('PRAGMA user_version');
        if ($have >= self::VERSION)
            return;
        $this->db->exec('BEGIN IMMEDIATE');
        $have = (int)$this->db->querySingle('PRAGMA user_version');
        if ($have < 1)
        {
            $this->db->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS sources (
                    id INTEGER PRIMARY KEY,
                    kind TEXT NOT NULL,
                    name TEXT NOT NULL,
                    config TEXT NOT NULL DEFAULT '{}',
                    category TEXT NOT NULL DEFAULT '',
                    adult INTEGER NOT NULL DEFAULT 0,
                    enabled INTEGER NOT NULL DEFAULT 1,
                    builtin TEXT UNIQUE,
                    refreshed_at INTEGER,
                    error TEXT,
                    item_count INTEGER NOT NULL DEFAULT 0,
                    created_at INTEGER NOT NULL
                );
                CREATE TABLE IF NOT EXISTS items (
                    id INTEGER PRIMARY KEY,
                    source_id INTEGER NOT NULL REFERENCES sources(id) ON DELETE CASCADE,
                    ext_id TEXT NOT NULL,
                    type TEXT NOT NULL DEFAULT 'video',
                    title TEXT NOT NULL,
                    description TEXT NOT NULL DEFAULT '',
                    thumb TEXT NOT NULL DEFAULT '',
                    play TEXT NOT NULL,
                    duration INTEGER NOT NULL DEFAULT 0,
                    published INTEGER NOT NULL DEFAULT 0,
                    category TEXT NOT NULL,
                    tags TEXT NOT NULL DEFAULT '',
                    adult INTEGER NOT NULL DEFAULT 0,
                    ord INTEGER NOT NULL DEFAULT 0,
                    seen_at INTEGER NOT NULL,
                    UNIQUE (source_id, ext_id)
                );
                CREATE INDEX IF NOT EXISTS items_category ON items (category, published);
                CREATE INDEX IF NOT EXISTS items_type ON items (type);
                CREATE TABLE IF NOT EXISTS marks (
                    item_id INTEGER PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE,
                    watched_at INTEGER,
                    watches INTEGER NOT NULL DEFAULT 0,
                    position REAL NOT NULL DEFAULT 0,
                    length REAL NOT NULL DEFAULT 0,
                    liked INTEGER NOT NULL DEFAULT 0,
                    hidden INTEGER NOT NULL DEFAULT 0
                );
                CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
                SQL);
        }
        if ($have < 2)
        {
            $this->db->exec(<<<SQL
                ALTER TABLE items ADD COLUMN stream TEXT NOT NULL DEFAULT '';
                CREATE TABLE IF NOT EXISTS channels (
                    id INTEGER PRIMARY KEY,
                    number INTEGER NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    kind TEXT NOT NULL,
                    source_id INTEGER REFERENCES sources(id) ON DELETE CASCADE,
                    rules TEXT NOT NULL DEFAULT '{}',
                    enabled INTEGER NOT NULL DEFAULT 1,
                    made_by TEXT NOT NULL DEFAULT 'auto',
                    created_at INTEGER NOT NULL
                );
                CREATE INDEX IF NOT EXISTS channels_source ON channels (source_id);
                CREATE TABLE IF NOT EXISTS schedule (
                    id INTEGER PRIMARY KEY,
                    channel_id INTEGER NOT NULL REFERENCES channels(id) ON DELETE CASCADE,
                    item_id INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                    starts_at INTEGER NOT NULL,
                    ends_at INTEGER NOT NULL,
                    length INTEGER NOT NULL
                );
                CREATE INDEX IF NOT EXISTS schedule_channel ON schedule (channel_id, starts_at);
                CREATE INDEX IF NOT EXISTS schedule_item ON schedule (item_id);
                CREATE TABLE IF NOT EXISTS aired (
                    channel_id INTEGER NOT NULL REFERENCES channels(id) ON DELETE CASCADE,
                    item_id INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                    at INTEGER NOT NULL,
                    PRIMARY KEY (channel_id, item_id)
                );
                SQL);
        }
        if ($have < 3)
            // Whether a video plays inside xe-tube: NULL = not known yet, 1 = it does, 0 = only on its own site (YouTube
            // owners can turn embedding off, or keep a video to some countries).
            $this->db->exec('ALTER TABLE items ADD COLUMN embed INTEGER');
        if ($have < 4)
            $this->db->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS shows (
                    id INTEGER PRIMARY KEY,
                    key TEXT NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    episodic INTEGER NOT NULL DEFAULT 0,
                    tvmaze_id INTEGER,
                    tvmaze TEXT,
                    checked_at INTEGER
                );
                ALTER TABLE items ADD COLUMN show_id INTEGER;
                ALTER TABLE items ADD COLUMN season INTEGER;
                ALTER TABLE items ADD COLUMN episode INTEGER;
                ALTER TABLE items ADD COLUMN ep_title TEXT NOT NULL DEFAULT '';
                ALTER TABLE items ADD COLUMN episodes INTEGER;
                CREATE INDEX IF NOT EXISTS items_show ON items (show_id);
                SQL);
        if ($have < 5)
            // A theme channel the TV started with (`Lineup::POOLS` key).
            $this->db->exec(<<<SQL
                ALTER TABLE channels ADD COLUMN builtin TEXT;
                CREATE UNIQUE INDEX IF NOT EXISTS channels_builtin ON channels (builtin);
                SQL);
        if ($have < 6)
            // Whether a live stream answered when it was last checked from here (`Tv::CheckStreams`), by its address, so
            // a playlist read again keeps what's known.
            $this->db->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS stream_checks (
                    url TEXT PRIMARY KEY,
                    status TEXT NOT NULL,
                    checked_at INTEGER NOT NULL
                );
                SQL);
        if ($have < 7)
            // IPTV programme guides (`Epg`): programmes by guide channel key, and when each guide was read.
            $this->db->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS epg (
                    channel TEXT NOT NULL,
                    starts_at INTEGER NOT NULL,
                    ends_at INTEGER NOT NULL,
                    title TEXT NOT NULL,
                    subtitle TEXT NOT NULL DEFAULT '',
                    description TEXT NOT NULL DEFAULT '',
                    category TEXT NOT NULL DEFAULT '',
                    guide TEXT NOT NULL,
                    PRIMARY KEY (channel, starts_at)
                );
                CREATE INDEX IF NOT EXISTS epg_guide ON epg (guide);
                CREATE TABLE IF NOT EXISTS epg_reads (
                    url TEXT PRIMARY KEY,
                    read_at INTEGER NOT NULL,
                    programmes INTEGER NOT NULL DEFAULT 0,
                    error TEXT NOT NULL DEFAULT ''
                );
                SQL);
        $this->db->exec('PRAGMA user_version = ' . self::VERSION);
        $this->db->exec('COMMIT');
    }

    /** @return list<array<string, mixed>> */
    public function All(string $sql, array $args = []): array
    {
        $r = $this->Run($sql, $args);
        $rows = [];
        while (($row = $r->fetchArray(SQLITE3_ASSOC)) !== false)
            $rows[] = $row;
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function One(string $sql, array $args = []): ?array
    {
        $row = $this->Run($sql, $args)->fetchArray(SQLITE3_ASSOC);
        return $row === false ? null : $row;
    }

    public function Value(string $sql, array $args = []): mixed
    {
        $row = $this->Run($sql, $args)->fetchArray(SQLITE3_NUM);
        return $row === false ? null : $row[0];
    }

    /** Runs a change; returns the new row's id for an INSERT. */
    public function Exec(string $sql, array $args = []): int
    {
        $this->Run($sql, $args);
        return $this->db->lastInsertRowID();
    }

    public function Changes(): int
    {
        return $this->db->changes();
    }

    /** $fn inside BEGIN IMMEDIATE: a refresh writes a source's items as one change. */
    public function Write(callable $fn): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try
        {
            $out = $fn($this);
            $this->db->exec('COMMIT');
            return $out;
        }
        catch (\Throwable $e)
        {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function Setting(string $key, mixed $default = null): mixed
    {
        $v = $this->Value('SELECT value FROM settings WHERE key = ?', [$key]);
        return $v === null ? $default : json_decode($v, true);
    }

    public function SetSetting(string $key, mixed $value): void
    {
        if ($value === null)
            $this->Exec('DELETE FROM settings WHERE key = ?', [$key]);
        else
            $this->Exec('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value', [$key, json_encode($value)]);
    }

    private function Run(string $sql, array $args): \SQLite3Result
    {
        $st = $this->db->prepare($sql);
        foreach (array_values($args) as $i => $v)
            $st->bindValue($i + 1, $v, match (true) {
                is_int($v), is_bool($v) => SQLITE3_INTEGER,
                is_float($v) => SQLITE3_FLOAT,
                $v === null => SQLITE3_NULL,
                default => SQLITE3_TEXT,
            });
        return $st->execute();
    }
}
