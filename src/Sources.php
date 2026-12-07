<?php

namespace XeTube;

use XeTube\Fetch\Archive;
use XeTube\Fetch\Folder;
use XeTube\Fetch\Library;
use XeTube\Fetch\M3u;
use XeTube\Fetch\PeerTube;
use XeTube\Fetch\Rss;
use XeTube\Fetch\YouTube;

/**
 * Where content comes from: adding (each kind's `Resolve` turns what the person typed into a config), changing,
 * removing, and refreshing (each kind's `Fetch`, then `Store` the items as one change). The default lineup
 * (`Lineup::DEFAULTS`) is put in on the first start and can be restored.
 */
final class Sources
{
    /** kind => [label, what to type, about] (the add form). */
    public const KINDS = [
        'youtube' => ['YouTube channel or playlist', 'Channel address, @handle, channel id (UC…) or playlist address',
            'Its newest videos, from its public feed. Tick "Live channel" for a channel with a round-the-clock stream: it shows in Live TV.'],
        'archive' => ['Internet Archive', 'Collection name (feature_films, classic_tv, …), its address, or a search',
            'Films and TV from archive.org: public-domain movies, classic shows, cartoons, newsreels.'],
        'm3u' => ['IPTV playlist (M3U)', 'Playlist address (https://…/playlist.m3u)',
            'Live channels from a playlist you have the right to watch (your TV provider\'s, a tuner\'s, a free service\'s). Groups become categories.'],
        'peertube' => ['PeerTube', 'The site\'s address, or a channel\'s (https://…/c/name)',
            'Videos from a PeerTube site: its newest, one channel\'s, or a search.'],
        'rss' => ['Video feed (RSS / Atom)', 'Feed address',
            'A video podcast or any feed with video enclosures.'],
        'folder' => ['Folder on this computer', 'Folder path (~/Videos)',
            'Your own video files, and the folders inside (their names help sort them).'],
        'library' => ['Video library (18+, RapidAPI)', 'What to show',
            'An adult video catalogue with its own embedded player, through RapidAPI. Build a source from its categories, tags, performers and studios; your RapidAPI key is kept once, in Settings. Always adult: only offered while adult content is on.'],
    ];

    /** Kinds offered only while adult content is on (everything they list is adult). */
    public const ADULT_KINDS = ['library'];

    /** The add form's kinds: [{kind, label, input, about}], without the adult-only ones while adult content is off. */
    public static function Kinds(bool $adult): array
    {
        $kinds = array_filter(self::KINDS, fn($k) => $adult || !in_array($k, self::ADULT_KINDS, true), ARRAY_FILTER_USE_KEY);
        return array_map(fn($k, $v) => ['kind' => $k, 'label' => $v[0], 'input' => $v[1], 'about' => $v[2]], array_keys($kinds), $kinds);
    }

    /** Videos kept per source beyond what it offers now (what you marked is always kept). */
    public const KEEP = 300;
    public const REFRESH_HOURS = 3;
    /** Added to ord while a read is being stored: items still that high afterwards weren't offered. */
    private const UNSEEN = 1_000_000;

    private Shows $shows;

    public function __construct(private Db $db)
    {
        $this->shows = new Shows($db);
    }

    // region the default lineup

    /**
     * On every start: default sources this copy hasn't offered yet go in (all of them on the first start; later, the
     * ones a new version added), and default sources a new version dropped go. Ones the person removed stay removed.
     */
    public function InstallLineup(): void
    {
        $offered = (array)$this->db->Setting('lineup_offered', []);
        $keys = array_keys(Lineup::DEFAULTS);
        if ($offered !== [] && array_diff($keys, $offered) === [] && $this->RetiredCount() === 0)
            return;
        $this->db->Write(function () use ($offered, $keys) {
            foreach (Lineup::DEFAULTS as $key => [$kind, $name, $config, $category])
                if (!in_array($key, $offered, true) && $this->db->Value('SELECT id FROM sources WHERE builtin = ?', [$key]) === null)
                    $this->Insert($kind, $name, $config, $category, false, $key);
            $this->db->Exec('DELETE FROM sources WHERE builtin IS NOT NULL AND builtin NOT LIKE \'more:%\' AND builtin NOT IN (' . implode(',', array_fill(0, count($keys), '?')) . ')', $keys);
            $this->db->SetSetting('lineup_offered', $keys);
        });
    }

    private function RetiredCount(): int
    {
        $keys = array_keys(Lineup::DEFAULTS);
        return (int)$this->db->Value('SELECT COUNT(*) FROM sources WHERE builtin IS NOT NULL AND builtin NOT LIKE \'more:%\' AND builtin NOT IN (' . implode(',', array_fill(0, count($keys), '?')) . ')', $keys);
    }

    /** The extra official channels (`Lineup::MORE`) not on the list yet, by category: [category => [[key, name], …]]. */
    public function MoreOffered(): array
    {
        $have = [];
        foreach ($this->db->All('SELECT kind, config FROM sources') as $r)
            $have[] = [$r['kind'], json_decode($r['config'], true) ?: []];
        $out = [];
        foreach (Lineup::MORE as $key => [$kind, $name, $config, $category])
        {
            foreach ($have as [$k, $c])
                if ($k === $kind && self::Same($c, $config))
                    continue 2;
            $out[$category][] = ['key' => $key, 'name' => $name];
        }
        return $out;
    }

    /** iptv-org's category playlists, each with whether it's on the list already: [{key, label, added}]. */
    public function IptvOrgOffered(): array
    {
        $have = array_map(fn($r) => (json_decode($r['config'], true) ?: [])['url'] ?? '', $this->db->All("SELECT config FROM sources WHERE kind = 'm3u'"));
        $out = [];
        foreach (Lineup::IPTV_ORG as $key => [$label])
            $out[] = ['key' => $key, 'label' => $label, 'added' => in_array(Lineup::IPTV_ORG_URL . "categories/$key.m3u", $have, true)];
        return $out;
    }

    /** Adds one of iptv-org's playlists: a category (`Lineup::IPTV_ORG`) or a country (its two-letter code). */
    public function AddIptvOrg(string $kind, string $code): array
    {
        $code = strtolower(trim($code));
        if ($kind === 'category' && isset(Lineup::IPTV_ORG[$code]))
            [$path, $name, $category] = ["categories/$code.m3u", 'iptv-org · ' . Lineup::IPTV_ORG[$code][0], Lineup::IPTV_ORG[$code][1]];
        elseif ($kind === 'country' && preg_match('~^[a-z]{2}$~', $code))
            [$path, $name, $category] = ["countries/$code.m3u", 'iptv-org · ' . strtoupper($code), ''];
        else
            throw new SourceError('iptv-org has no such playlist.');
        return $this->Add('m3u', Lineup::IPTV_ORG_URL . $path, ['name' => $name, 'category' => $category]);
    }

    /** Adds one of `Lineup::MORE`; it's read with the rest of what's due. */
    public function AddMore(string $key): array
    {
        [$kind, $name, $config, $category] = Lineup::MORE[$key] ?? throw new SourceError('There\'s no such channel to add.');
        foreach ($this->db->All('SELECT config FROM sources WHERE kind = ?', [$kind]) as $s)
            if (self::Same(json_decode($s['config'], true) ?: [], $config))
                throw new SourceError('That source is already on your list.');
        return $this->Get($this->Insert($kind, $name, $config, $category, false, 'more:' . $key));
    }

    /** Puts back every default source that isn't there (removed ones included). Returns how many came back. */
    public function RestoreLineup(): int
    {
        $this->db->SetSetting('removed_builtins', null);
        // The theme channels too (`Tv::Sync` adds back the missing ones).
        $this->db->SetSetting('pools_offered', null);
        return $this->AddMissingBuiltins();
    }

    /**
     * Starts over: every source goes (with its videos, what you watched of them and its TV channel), every channel and
     * mix too, and only the default lineup comes back, to be read like a first start. Settings stay. Returns how many
     * sources it added.
     */
    public function StartOver(): int
    {
        $keys = array_keys(Lineup::DEFAULTS);
        $this->db->Write(function (Db $db) use ($keys) {
            $db->Exec('DELETE FROM channels');
            $db->Exec('DELETE FROM sources');
            $db->Exec('DELETE FROM shows');
            $db->SetSetting('removed_builtins', null);
            $db->SetSetting('pools_offered', null);
            foreach (Lineup::DEFAULTS as $key => [$kind, $name, $config, $category])
                $this->Insert($kind, $name, $config, $category, false, $key);
            $db->SetSetting('lineup_offered', $keys);
        });
        return count($keys);
    }

    private function AddMissingBuiltins(): int
    {
        $removed = (array)$this->db->Setting('removed_builtins', []);
        $n = 0;
        foreach (Lineup::DEFAULTS as $key => [$kind, $name, $config, $category])
        {
            if (in_array($key, $removed, true) || $this->db->Value('SELECT id FROM sources WHERE builtin = ?', [$key]) !== null)
                continue;
            $this->Insert($kind, $name, $config, $category, false, $key);
            $n++;
        }
        return $n;
    }

    // endregion

    // region reading

    /** A source's row, and how many of its videos YouTube refused here / played here (Tv::Unplayable, Tv::Played). */
    private const VIEW_COLS = '*, (SELECT COUNT(*) FROM items i WHERE i.source_id = sources.id AND i.embed = 0) AS refused_n,
        (SELECT COUNT(*) FROM items i WHERE i.source_id = sources.id AND i.embed = 2) AS played_n';

    public function All(): array
    {
        return array_map([$this, 'View'], $this->db->All('SELECT ' . self::VIEW_COLS . ' FROM sources ORDER BY builtin IS NOT NULL, name COLLATE NOCASE'));
    }

    public function Get(int $id): ?array
    {
        $row = $this->db->One('SELECT ' . self::VIEW_COLS . ' FROM sources WHERE id = ?', [$id]);
        return $row === null ? null : $this->View($row);
    }

    /** Sources due a refresh: enabled, never read or read longer ago than the setting says. */
    public function Due(): array
    {
        $hours = max(1, (int)$this->db->Setting('refresh_hours', self::REFRESH_HOURS));
        return array_map('intval', array_column($this->db->All('SELECT id FROM sources WHERE enabled = 1 AND (refreshed_at IS NULL OR refreshed_at < ?) ORDER BY refreshed_at IS NOT NULL, refreshed_at',
            [time() - $hours * 3600]), 'id'));
    }

    private function View(array $row): array
    {
        $config = json_decode($row['config'], true) ?: [];
        return [
            'id' => (int)$row['id'],
            'kind' => $row['kind'],
            'kindLabel' => self::KINDS[$row['kind']][0] ?? $row['kind'],
            'name' => $row['name'],
            'config' => array_diff_key($config, ['key' => 1]),
            'address' => self::Address($row['kind'], $config),
            'live' => !empty($config['live']),
            'category' => $row['category'],
            'adult' => (bool)$row['adult'],
            'enabled' => (bool)$row['enabled'],
            'builtin' => $row['builtin'] !== null,
            'refreshedAt' => $row['refreshed_at'] === null ? null : (int)$row['refreshed_at'],
            'error' => $row['error'],
            'items' => (int)$row['item_count'],
            'onlyOnSite' => (int)($row['refused_n'] ?? 0) >= Tv::REFUSED_SOURCE && (int)($row['played_n'] ?? 0) === 0,
        ];
    }

    /** Where it reads from, for people (a link where there is one). */
    public static function Address(string $kind, array $c): string
    {
        return match ($kind)
        {
            'youtube' => isset($c['playlist']) ? 'https://www.youtube.com/playlist?list=' . $c['playlist'] : 'https://www.youtube.com/channel/' . ($c['channel'] ?? ''),
            'archive' => isset($c['collection']) ? 'https://archive.org/details/' . $c['collection'] : 'https://archive.org/search?query=' . rawurlencode((string)($c['query'] ?? '')),
            'peertube' => ($c['url'] ?? '') . (isset($c['channel']) ? '/c/' . $c['channel'] : ''),
            'folder' => (string)($c['path'] ?? ''),
            'library' => 'Video library · ' . Library::Describe($c),
            default => (string)($c['url'] ?? ''),
        };
    }

    // endregion

    // region changing

    /**
     * A new source from what the person typed. $o: name (else the source's own), category ('' = sort each item),
     * adult, live (YouTube), sort (Archive: popular | newest; library: newest | popular | longest), search (PeerTube),
     * key (library: a RapidAPI key, kept as the one for every library source; empty = the one kept), options (library:
     * the builder's fields, `Library::Options`; then $input may be empty). Reads it once to check it works.
     */
    public function Add(string $kind, string $input, array $o = []): array
    {
        if (!isset(self::KINDS[$kind]))
            throw new SourceError('There\'s no such kind of source.');
        $built = $kind === 'library' && is_array($o['options'] ?? null);
        if (trim($input) === '' && !$built)
            throw new SourceError('Say where to read it from.');
        if (in_array($kind, self::ADULT_KINDS, true) && !(bool)$this->db->Setting('adult', false))
            throw new SourceError('That kind of source is adult only: turn adult content on in Settings first.');
        $r = match ($kind)
        {
            'youtube' => YouTube::Resolve($input),
            'archive' => Archive::Resolve($input, (string)($o['sort'] ?? 'popular')),
            'm3u' => M3u::Resolve($input),
            'peertube' => PeerTube::Resolve($input, (string)($o['search'] ?? '')),
            'rss' => Rss::Resolve($input),
            'folder' => Folder::Resolve($input),
            'library' => $built ? Library::Options($o['options'], $this->KeyFrom($o)) : Library::Resolve($input, $this->KeyFrom($o), (string)($o['sort'] ?? 'newest')),
        };
        if ($kind === 'library' && trim((string)($o['key'] ?? '')) !== '')
            $this->db->SetSetting('library_key', Library::Key((string)$o['key']));
        $config = $r['config'];
        if ($kind === 'youtube' && !empty($o['live']) && isset($config['channel']))
            $config['live'] = true;
        foreach ($this->db->All('SELECT id, config FROM sources WHERE kind = ?', [$kind]) as $s)
            if (self::Same(json_decode($s['config'], true) ?: [], $config))
                throw new SourceError('That source is already on your list.');
        $category = (string)($o['category'] ?? '');
        if ($category !== '' && !Categories::Exists($category))
            throw new SourceError('There\'s no such category.');
        $name = trim((string)($o['name'] ?? '')) ?: $r['name'];
        $adult = !empty($o['adult']) || $category === Categories::ADULT || in_array($kind, self::ADULT_KINDS, true);
        $id = $this->Insert($kind, mb_substr($name, 0, 120), $config, $category, $adult, null);
        return $this->Get($id);
    }

    /** $f: name, category, adult, enabled, live (YouTube channels). */
    public function Update(int $id, array $f): array
    {
        $s = $this->Get($id) ?? throw new SourceError('There\'s no such source.');
        $name = array_key_exists('name', $f) ? mb_substr(trim((string)$f['name']), 0, 120) : $s['name'];
        $category = array_key_exists('category', $f) ? (string)$f['category'] : $s['category'];
        if ($category !== '' && !Categories::Exists($category))
            throw new SourceError('There\'s no such category.');
        $config = $this->Config($id);
        if (array_key_exists('live', $f) && $s['kind'] === 'youtube' && isset($config['channel']))
        {
            if ($f['live'])
                $config['live'] = true;
            else
                unset($config['live']);
        }
        $adult = (array_key_exists('adult', $f) ? (bool)$f['adult'] : $s['adult']) || in_array($s['kind'], self::ADULT_KINDS, true);
        $this->db->Exec('UPDATE sources SET name = ?, category = ?, adult = ?, enabled = ?, config = ? WHERE id = ?', [
            $name !== '' ? $name : $s['name'], $category, $adult || $category === Categories::ADULT ? 1 : 0,
            array_key_exists('enabled', $f) ? ($f['enabled'] ? 1 : 0) : ($s['enabled'] ? 1 : 0), json_encode($config, JSON_UNESCAPED_SLASHES), $id]);
        // Its items follow at once: the category and adult flag are the source's.
        if ($category !== $s['category'] || $adult !== $s['adult'])
            $this->Recategorize($id);
        if (array_key_exists('live', $f) && !$f['live'])
            $this->db->Exec("DELETE FROM items WHERE source_id = ? AND type = 'live' AND ext_id = 'live'", [$id]);
        return $this->Get($id);
    }

    public function Remove(int $id): void
    {
        $s = $this->db->One('SELECT builtin FROM sources WHERE id = ?', [$id]);
        if ($s === null)
            return;
        if ($s['builtin'] !== null)
            $this->db->SetSetting('removed_builtins', array_values(array_unique([...(array)$this->db->Setting('removed_builtins', []), $s['builtin']])));
        $this->db->Exec('DELETE FROM sources WHERE id = ?', [$id]);
    }

    /** A source's whole config (the view leaves secrets such as a library key out). */
    public function Config(int $id): array
    {
        return json_decode((string)$this->db->Value('SELECT config FROM sources WHERE id = ?', [$id]), true) ?: [];
    }

    /** The person's one RapidAPI key for library sources (setting `library_key`, Settings → Video library), or ''. */
    public function LibraryKey(): string
    {
        return (string)$this->db->Setting('library_key', '');
    }

    /** How long the library's unnarrowed lists are kept (they change slowly; the free plan's calls are few). */
    public const LIST_KEEP = 86400;

    /**
     * One of the library's lists for the builder (`Library::LISTS`): narrowed by words = asked now; without words =
     * kept for `LIST_KEEP` in setting `library_lists` (categories whole, up to 5 pages; the others their first page).
     * @return list<array{slug: string, name: string, count: int}>
     */
    public function LibraryList(string $kind, string $q = ''): array
    {
        if (!(bool)$this->db->Setting('adult', false))
            throw new SourceError('The library is adult only: turn adult content on first.');
        $key = $this->LibraryKey();
        if (trim($q) !== '')
            return Library::List($key, $kind, $q, 1, 30);
        $kept = (array)$this->db->Setting('library_lists', []);
        if (isset($kept[$kind]['at'], $kept[$kind]['items']) && time() - (int)$kept[$kind]['at'] < self::LIST_KEEP)
            return $kept[$kind]['items'];
        $items = [];
        for ($page = 1; $page <= ($kind === 'categories' ? 5 : 1); $page++)
        {
            $got = Library::List($key, $kind, '', $page, 100);
            $items = [...$items, ...$got];
            if (count($got) < 100)
                break;
        }
        $kept[$kind] = ['at' => time(), 'items' => $items];
        $this->db->SetSetting('library_lists', $kept);
        return $items;
    }

    /** Library videos remembered from searches (so opening one needs no call), newest last. */
    public const SEEN_KEEP = 300;

    /**
     * The whole library searched from the app's search box (adult on, a key kept): {items, total}. Every video found is
     * remembered in setting `library_seen` for `LibraryVideo`. Played in the web browser while setting `library_outside`.
     */
    public function LibrarySearch(string $q, int $page = 1, string $sort = 'popular'): array
    {
        $this->LibraryOpen();
        $found = Library::Search($this->LibraryKey(), $q, $page, $sort);
        $this->Remember($found['items']);
        $found['items'] = array_map([$this, 'LibraryPlay'], $found['items']);
        return $found;
    }

    /** One library video (remembered from a search, else asked for), or null. */
    public function LibraryVideo(string $id): ?array
    {
        $this->LibraryOpen();
        $it = ((array)$this->db->Setting('library_seen', []))[$id] ?? null;
        if (!is_array($it))
        {
            $it = Library::Video($this->LibraryKey(), $id);
            if ($it !== null)
                $this->Remember([$it]);
        }
        return $it === null ? null : $this->LibraryPlay($it);
    }

    public function LibraryRelated(string $id): array
    {
        $this->LibraryOpen();
        $items = Library::Related($this->LibraryKey(), $id);
        $this->Remember($items);
        return array_map([$this, 'LibraryPlay'], $items);
    }

    /** Whether the app's search also searches the library: adult content on and a key kept. */
    public function LibrarySearchable(): bool
    {
        return (bool)$this->db->Setting('adult', false) && $this->LibraryKey() !== '';
    }

    private function LibraryOpen(): void
    {
        if (!(bool)$this->db->Setting('adult', false))
            throw new SourceError('The library is adult only: turn adult content on first.');
        if ($this->LibraryKey() === '')
            throw new SourceError('Give your RapidAPI key in Settings → Video library first.');
    }

    private function LibraryPlay(array $it): array
    {
        if ((bool)$this->db->Setting('library_outside', false))
            $it['play']['outside'] = true;
        return $it;
    }

    private function Remember(array $items): void
    {
        if ($items === [])
            return;
        $seen = (array)$this->db->Setting('library_seen', []);
        foreach ($items as $it)
        {
            unset($seen[$it['ext_id']]);
            $seen[$it['ext_id']] = $it;
        }
        $this->db->SetSetting('library_seen', array_slice($seen, -self::SEEN_KEEP, null, true));
    }

    /** The key a request brings, else the one kept. */
    private function KeyFrom(array $o): string
    {
        return trim((string)($o['key'] ?? '')) ?: $this->LibraryKey();
    }

    /**
     * Changes a library source to the builder's fields ($o, `Library::Options`; name optional): read once to check,
     * then read again. Whether its videos play in the web browser follows at once, also for those already stored.
     */
    public function UpdateLibrary(int $id, array $o, string $name = ''): array
    {
        $s = $this->Get($id) ?? throw new SourceError('There\'s no such source.');
        if ($s['kind'] !== 'library')
            throw new SourceError('That isn\'t a library source.');
        $r = Library::Options($o, $this->LibraryKey());
        $name = mb_substr(trim($name), 0, 120);
        $this->db->Exec('UPDATE sources SET config = ?, name = ? WHERE id = ?', [json_encode($r['config'], JSON_UNESCAPED_SLASHES), $name !== '' ? $name : $s['name'], $id]);
        $this->Outside($id, !empty($r['config']['outside']));
        return $this->Refresh($id);
    }

    /** Marks a library source's stored videos as played in the web browser (`play.outside`), or not. */
    private function Outside(int $id, bool $on): void
    {
        $this->db->Exec($on
            ? "UPDATE items SET play = json_set(play, '$.outside', json('true')) WHERE source_id = ? AND json_extract(play, '$.kind') = 'iframe'"
            : "UPDATE items SET play = json_remove(play, '$.outside') WHERE source_id = ?", [$id]);
    }

    private function Insert(string $kind, string $name, array $config, string $category, bool $adult, ?string $builtin): int
    {
        return $this->db->Exec('INSERT INTO sources (kind, name, config, category, adult, builtin, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$kind, $name, json_encode($config, JSON_UNESCAPED_SLASHES), $category, $adult ? 1 : 0, $builtin, time()]);
    }

    private static function Same(array $a, array $b): bool
    {
        unset($a['live'], $b['live'], $a['sort'], $b['sort'], $a['key'], $b['key'], $a['outside'], $b['outside']);
        ksort($a);
        ksort($b);
        return $a == $b;
    }

    // endregion

    // region refreshing

    /** Reads a source again and stores what it offers. Returns the source; a failure is kept in its `error`. */
    public function Refresh(int $id): array
    {
        $s = $this->Get($id) ?? throw new SourceError('There\'s no such source.');
        try
        {
            $r = match ($s['kind'])
            {
                'youtube' => YouTube::Fetch($s['config']),
                'archive' => Archive::Fetch($s['config']),
                'm3u' => M3u::Fetch($s['config']),
                'peertube' => PeerTube::Fetch($s['config']),
                'rss' => Rss::Fetch($s['config']),
                'folder' => Folder::Fetch($s['config']),
                'library' => Library::Fetch(['key' => $this->LibraryKey()] + $this->Config($id)),
            };
            $this->Store($s, $r['items']);
            if ($s['kind'] === 'm3u')
                $this->ReadGuide($id, (string)($s['config']['guide'] ?? '') ?: (string)($r['guide'] ?? ''));
            $this->shows->Retag($id);
            if ($s['kind'] === 'archive')
                $this->shows->ExpandDue($id);
        }
        catch (SourceError $e)
        {
            $this->db->Exec('UPDATE sources SET refreshed_at = ?, error = ? WHERE id = ?', [time(), $e->getMessage(), $id]);
        }
        catch (\Throwable $e)
        {
            $this->db->Exec('UPDATE sources SET refreshed_at = ?, error = ? WHERE id = ?', [time(), 'It couldn\'t be read: ' . $e->getMessage(), $id]);
        }
        return $this->Get($id);
    }

    /**
     * YouTube's channel search, kept for `SEARCH_KEEP` (the last few queries, setting `yt_searches`): the page is drawn
     * again after each subscribe or move, and a fresh search can come back short or fail, which emptied the results.
     * A failed search falls back to what was found before.
     */
    public const SEARCH_KEEP = 1800;
    public function SearchYouTube(string $q, int $limit = 20): array
    {
        $key = mb_strtolower(trim($q));
        $kept = $this->db->Setting('yt_searches', []);
        $kept = is_array($kept) ? $kept : [];
        $hit = $kept[$key] ?? null;
        if ($hit && $hit['at'] > time() - self::SEARCH_KEEP && $hit['results'])
            return $hit['results'];
        try
        {
            $results = YouTube::SearchChannels($q, $limit);
        }
        catch (SourceError $e)
        {
            if ($hit && $hit['results'])
                return $hit['results'];
            throw $e;
        }
        if (!$results && $hit && $hit['results'])
            return $hit['results'];
        unset($kept[$key]);
        $kept[$key] = ['at' => time(), 'results' => $results];
        $this->db->SetSetting('yt_searches', array_slice($kept, -8, null, true));
        return $results;
    }

    /**
     * A playlist's programme guide (`Epg`): the one it names, read when due; where it is is kept in its config
     * (`guide_url`) for the Sources page. A guide that fails never fails the playlist.
     */
    private function ReadGuide(int $id, string $url): void
    {
        $s = $this->Get($id);
        if ($url !== '' && ($s['config']['guide_url'] ?? '') !== $url)
            $this->db->Exec('UPDATE sources SET config = ? WHERE id = ?', [json_encode(['guide_url' => $url] + $s['config'], JSON_UNESCAPED_SLASHES), $id]);
        $epg = new Epg($this->db);
        if ($url !== '')
            $epg->Update($url);
        $epg->UpdateAdded();
    }

    /** The playlists' own guides: url => the playlists' names. */
    public function PlaylistGuides(): array
    {
        $out = [];
        foreach ($this->All() as $s)
            if ($s['kind'] === 'm3u' && ($u = (string)($s['config']['guide'] ?? '') ?: (string)($s['config']['guide_url'] ?? '')) !== '')
                $out[$u][] = $s['name'];
        return $out;
    }

    /**
     * A source's items as one change: new ones added, known ones updated, in the source's order (`ord`). Live streams
     * it no longer shows go; a playlist's or folder's missing entries go; other videos stay (pushed back) up to `KEEP`.
     */
    public function Store(array $s, array $items): void
    {
        $now = time();
        $this->db->Write(function (Db $db) use ($s, $items, $now) {
            $sid = $s['id'];
            // Everything is "not offered" (ord + UNSEEN) until this read lists it again (ord = its place now).
            // (An Archive item's episodes aren't in its read: they follow their item, `Shows`.)
            $db->Exec("UPDATE items SET ord = ord + ? WHERE source_id = ? AND type <> 'episode'", [self::UNSEEN, $sid]);
            $seen = [];
            foreach (array_values($items) as $ord => $it)
            {
                $ext = (string)$it['ext_id'];
                if ($ext === '' || isset($seen[$ext]))
                    continue;
                $seen[$ext] = true;
                $adult = $s['adult'] || !empty($it['adult']);
                $category = Categories::For($s['category'], $it['labels'] ?? [], (string)$it['title'], $it['tags'] . ' ' . mb_substr((string)$it['description'], 0, 300));
                if ($adult && $s['category'] === '' && !empty($it['adult']))
                    $category = Categories::ADULT;
                if (!$adult && $category === Categories::ADULT)
                    $category = Categories::FALLBACK;
                $db->Exec(<<<SQL
                    INSERT INTO items (source_id, ext_id, type, title, description, thumb, play, duration, published, category, tags, adult, ord, seen_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON CONFLICT (source_id, ext_id) DO UPDATE SET type = excluded.type, title = excluded.title,
                        description = excluded.description, thumb = excluded.thumb, play = excluded.play,
                        duration = CASE WHEN excluded.duration > 0 THEN excluded.duration ELSE items.duration END,
                        published = CASE WHEN excluded.published > 0 THEN excluded.published ELSE items.published END,
                        category = excluded.category, tags = excluded.tags, adult = excluded.adult, ord = excluded.ord, seen_at = excluded.seen_at
                    SQL, [$s['id'], $ext, $it['type'] === 'live' ? 'live' : 'video', mb_substr(trim((string)$it['title']), 0, 300) ?: 'Untitled',
                    mb_substr((string)$it['description'], 0, 4000), (string)$it['thumb'], json_encode($it['play'], JSON_UNESCAPED_SLASHES),
                    (int)$it['duration'], (int)$it['published'], $category, mb_substr((string)$it['tags'], 0, 1000), $adult ? 1 : 0, $ord, $now]);
            }
            $unseen = 'source_id = ? AND ord >= ' . self::UNSEEN;
            $db->Exec("DELETE FROM items WHERE $unseen AND type = 'live'", [$sid]);
            if (in_array($s['kind'], ['m3u', 'folder'], true))
                $db->Exec("DELETE FROM items WHERE $unseen", [$sid]);
            else
            {
                $db->Exec(<<<SQL
                    DELETE FROM items WHERE id IN (
                        SELECT i.id FROM items i LEFT JOIN marks m ON m.item_id = i.id
                        WHERE i.source_id = ? AND i.ord >= ? AND m.item_id IS NULL
                            AND i.id NOT IN (SELECT item_id FROM schedule WHERE ends_at > ?)
                        ORDER BY i.published DESC, i.id DESC LIMIT -1 OFFSET ?)
                    SQL, [$sid, self::UNSEEN, $now, self::KEEP]);
                // What's left of them goes behind what's offered now, in its old order.
                $db->Exec('UPDATE items SET ord = ord - ? + CASE WHEN ord - ? < 1000 THEN 1000 ELSE 0 END WHERE source_id = ? AND ord >= ?',
                    [self::UNSEEN, self::UNSEEN, $sid, self::UNSEEN]);
            }
            $count = (int)$db->Value("SELECT COUNT(*) FROM items WHERE source_id = ? AND type <> 'episode'", [$sid]);
            $db->Exec('UPDATE sources SET refreshed_at = ?, error = NULL, item_count = ? WHERE id = ?', [$now, $count, $sid]);
        });
    }

    /**
     * After a source's category or adult flag changed: its items move with it at once, and the source is read again
     * soon (refreshed_at cleared), which sorts each item with everything its source says. Switching adult off never
     * shows an item early: one that's adult stays so until that refresh says otherwise.
     */
    private function Recategorize(int $id, bool $readAgain = true): void
    {
        $s = $this->Get($id);
        $this->db->Write(function (Db $db) use ($s, $readAgain) {
            foreach ($db->All("SELECT id, title, tags, description, adult, category FROM items WHERE source_id = ? AND type <> 'episode'", [$s['id']]) as $it)
            {
                $adult = $s['adult'] || (int)$it['adult'] === 1;
                $category = Categories::For($s['category'], [], $it['title'], $it['tags'] . ' ' . mb_substr($it['description'], 0, 300));
                if ($adult && $s['category'] === '' && $it['category'] === Categories::ADULT)
                    $category = Categories::ADULT;
                if (!$adult && $category === Categories::ADULT)
                    $category = Categories::FALLBACK;
                $db->Exec('UPDATE items SET category = ?, adult = ? WHERE id = ?', [$category, $adult ? 1 : 0, $it['id']]);
            }
            if ($readAgain)
                $db->Exec('UPDATE sources SET refreshed_at = NULL WHERE id = ?', [$s['id']]);
        });
        $this->shows->Retag($s['id']);
    }

    /** Once after the categories changed (`Categories::VERSION`): every source's items are sorted again, from what's stored. */
    /** Playlists read before entries carried their country, marks and guide channel (v3): read again once (soon, by `Due`). */
    public const PLAYLISTS_VERSION = 3;

    public function ReadPlaylistsAgain(): void
    {
        if ((int)$this->db->Setting('playlists_version', 1) >= self::PLAYLISTS_VERSION)
            return;
        $this->db->Exec("UPDATE sources SET refreshed_at = NULL WHERE kind = 'm3u'");
        $this->db->SetSetting('playlists_version', self::PLAYLISTS_VERSION);
    }

    /**
     * On every start: a RapidAPI key kept in a library source's config (before there was one in Settings) becomes the
     * setting `library_key`, and leaves every config.
     */
    public function KeyToSettings(): void
    {
        $rows = $this->db->All("SELECT id, config FROM sources WHERE kind = 'library' ORDER BY id DESC");
        foreach ($rows as $s)
        {
            $c = json_decode($s['config'], true) ?: [];
            if (!isset($c['key']))
                continue;
            if ($this->LibraryKey() === '' && preg_match(Library::KEY_PATTERN, (string)$c['key']))
                $this->db->SetSetting('library_key', (string)$c['key']);
            unset($c['key']);
            $this->db->Exec('UPDATE sources SET config = ? WHERE id = ?', [json_encode($c, JSON_UNESCAPED_SLASHES), $s['id']]);
        }
    }

    /**
     * On every start: library videos stored before their player was marked click-in (`play.browser`) get the mark, so
     * the watch page and the TV hand them the clicks without waiting for the source's next read. Matches nothing after.
     */
    public function MarkClickIn(): void
    {
        $this->db->Exec("UPDATE items SET play = json_set(play, '$.browser', json('true')) WHERE json_extract(play, '$.kind') = 'iframe'
            AND json_extract(play, '$.browser') IS NULL AND source_id IN (SELECT id FROM sources WHERE kind = 'library')");
    }

    public function SortAgain(): void
    {
        if ((int)$this->db->Setting('categories_version', 1) >= Categories::VERSION)
            return;
        foreach ($this->db->All('SELECT id FROM sources') as $s)
            $this->Recategorize((int)$s['id'], false);
        $this->db->SetSetting('categories_version', Categories::VERSION);
    }

    // endregion
}
