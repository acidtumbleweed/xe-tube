<?php

namespace XeTube;

use XeAgent\Client\XeAgent;
use XeAgent\Client\XeAgentError;

require_once __DIR__ . '/../lib/XeAgent.php';

/**
 * Moving xe-tube to another computer: everything it knows (settings, sources and what they listed, channels and their
 * mixes, live picks, what you watched/liked/hid, shows) as one gzipped JSON file, kept in the person's drive vault
 * through xe-agent (`Save`/`Load`: the person types the vault's password in xe-agent's window; xe-tube never sees it).
 *
 * `Export` takes whole rows (ids kept, so channels' rules, marks and shows still point at the right things); `Import`
 * replaces this computer's with them in one transaction, using only columns this version has. Things made on each
 * computer are left out and made again: schedules (planned on the next read), programme guides, stream checks, the
 * kept YouTube searches. A backup from a newer xe-tube is refused (update first).
 */
final class Backup
{
    public const FORMAT = 'xe-tube backup';
    public const VERSION = 1;
    public const NAME = 'everything';
    public const LABEL = 'xe-tube: settings, sources and channels';
    /** In the order they're written back (what's pointed at first). */
    public const TABLES = ['sources', 'shows', 'items', 'marks', 'channels', 'aired', 'settings'];
    /** Made on each computer: emptied on import. */
    public const REMADE = ['schedule', 'epg', 'epg_reads'];
    public const SKIP_SETTINGS = ['yt_searches', Tv::CHECK_PAUSE, 'library_lists', 'library_seen'];

    private ?object $agent = null;
    private bool $tried = false;

    /** $connect() returns xe-agent's client (or anything with Vault*), or null when xe-agent isn't running. */
    public function __construct(private Db $db, private ?\Closure $connect = null)
    {
    }

    public static function ForApp(string $dataDir, Db $db): self
    {
        return new self($db, fn() => XeAgent::Connect(Assistant::APP, 'xe-tube', Assistant::TASKS, $dataDir . '/xe-agent.key',
            'Organizes your channels and finds new sources.'));
    }

    // region the file

    /** Everything, as gzipped JSON. */
    public function Export(): string
    {
        $tables = [];
        foreach (self::TABLES as $t)
        {
            $rows = $this->db->All("SELECT * FROM $t");
            if ($t === 'settings')
                $rows = array_values(array_filter($rows, fn($r) => !in_array($r['key'], self::SKIP_SETTINGS, true)));
            $tables[$t] = $rows;
        }
        $json = json_encode(['format' => self::FORMAT, 'version' => self::VERSION, 'db' => Db::VERSION, 'made' => time(), 'tables' => $tables],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return gzencode($json, 9);
    }

    /** What a backup holds: {made, sources, channels, items, marks} (throws when it isn't one this xe-tube can read). */
    public static function Read(string $blob): array
    {
        $json = str_starts_with($blob, "\x1f\x8b") ? @gzdecode($blob, 400 * 1024 * 1024) : $blob;
        $d = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($d) || ($d['format'] ?? '') !== self::FORMAT || !is_array($d['tables'] ?? null))
            throw new SourceError('That isn\'t an xe-tube backup.');
        if ((int)($d['version'] ?? 0) > self::VERSION || (int)($d['db'] ?? 0) > Db::VERSION)
            throw new SourceError('That backup is from a newer xe-tube: update this one first.');
        foreach ($d['tables'] as $t => $rows)
            if (!in_array($t, self::TABLES, true) || !is_array($rows) || array_filter($rows, fn($r) => !is_array($r)))
                throw new SourceError('That backup is damaged.');
        return $d;
    }

    /** Replaces everything here with the backup's. @return array counts of what came in */
    public function Import(string $blob): array
    {
        $d = self::Read($blob);
        $columns = [];
        foreach (self::TABLES as $t)
            $columns[$t] = array_column($this->db->All("PRAGMA table_info($t)"), 'name');
        $this->db->Write(function (Db $db) use ($d, $columns) {
            foreach (self::REMADE as $t)
                $db->Exec("DELETE FROM $t");
            foreach (array_reverse(self::TABLES) as $t)
                $t === 'settings'
                    ? $db->Exec('DELETE FROM settings WHERE key NOT IN (' . implode(',', array_fill(0, count(self::SKIP_SETTINGS), '?')) . ')', self::SKIP_SETTINGS)
                    : $db->Exec("DELETE FROM $t");
            foreach (self::TABLES as $t)
                foreach ($d['tables'][$t] ?? [] as $row)
                {
                    $row = array_intersect_key($row, array_flip($columns[$t]));
                    if ($t === 'settings' && in_array($row['key'] ?? '', self::SKIP_SETTINGS, true))
                        continue;
                    if (!$row)
                        continue;
                    $db->Exec("INSERT INTO $t (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
                        array_values($row));
                }
        });
        return self::Counts($d) + ['made' => (int)($d['made'] ?? 0)];
    }

    private static function Counts(array $d): array
    {
        $n = fn($t) => count($d['tables'][$t] ?? []);
        return ['sources' => $n('sources'), 'channels' => $n('channels'), 'items' => $n('items'), 'marks' => $n('marks')];
    }

    // endregion

    // region the drive vault (through xe-agent)

    private function Agent(): ?object
    {
        if (!$this->tried)
        {
            $this->tried = true;
            try
            {
                $this->agent = $this->connect === null ? null : ($this->connect)();
            }
            catch (XeAgentError)
            {
                $this->agent = null;
            }
        }
        return $this->agent;
    }

    /**
     * For the Settings page: running, status (allowed | pending | blocked), message, drives (plugged in), saved (the
     * backups in the vaults plugged in: {drive, drive_name, saved, bytes, locked}).
     */
    public function State(): array
    {
        $a = $this->Agent();
        if ($a === null)
            return ['running' => false, 'status' => '', 'message' => 'Moving to another computer needs xe-agent (it keeps the drive vault): install it from xe-market and start it.', 'drives' => [], 'saved' => []];
        $status = $a->Status();
        $out = ['running' => true, 'status' => $status, 'message' => match ($status) {
            'allowed' => '',
            'pending' => 'Allow xe-tube in xe-agent first (it\'s waiting in its window).',
            default => 'xe-tube is blocked in xe-agent.',
        }, 'drives' => [], 'saved' => []];
        if ($status !== 'allowed')
            return $out;
        try
        {
            $out['drives'] = $a->VaultDrives();
            $out['saved'] = array_values(array_filter($a->VaultList(), fn($i) => $i['name'] === self::NAME));
        }
        catch (XeAgentError $e)
        {
            $out['message'] = $e->getMessage();
        }
        return $out;
    }

    /** Saves the backup to the vault on a drive (the person picks it and types the password in xe-agent). */
    public function Save(?string $drive = null): array
    {
        $a = $this->Ready();
        try
        {
            return $a->VaultSave(self::NAME, $this->Export(), ['label' => self::LABEL] + ($drive ? ['drive' => $drive] : []));
        }
        catch (XeAgentError $e)
        {
            throw new SourceError(self::Why($e));
        }
    }

    /** Loads the backup from a vault and puts it in place of what's here. */
    public function Load(?string $drive = null): array
    {
        $a = $this->Ready();
        try
        {
            $r = $a->VaultLoad(self::NAME, $drive ?: null);
        }
        catch (XeAgentError $e)
        {
            throw new SourceError(self::Why($e));
        }
        return $this->Import($r['data']) + ['saved' => $r['saved'], 'drive' => $r['drive']];
    }

    private function Ready(): object
    {
        $s = $this->State();
        if (!$s['running'] || $s['status'] !== 'allowed')
            throw new SourceError($s['message']);
        return $this->Agent();
    }

    private static function Why(XeAgentError $e): string
    {
        return match ($e->type) {
            'rejected' => 'You said no in xe-agent: nothing was done.',
            'not_confirmed' => 'Nobody opened the vault in xe-agent in time: nothing was done.',
            'not_found' => 'No vault plugged in has a backup of xe-tube. Plug in the drive you saved it to.',
            default => $e->getMessage(),
        };
    }

    // endregion
}
