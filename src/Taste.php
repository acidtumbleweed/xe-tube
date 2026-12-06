<?php

namespace XeTube;

/**
 * What you like, learned from what you do (marks: watched, how far, liked, disliked, hidden) plus the categories you
 * picked yourself (setting `favorites`). Affinity() scores categories and sources; the home page's row order and
 * "For you" come from it. Nothing leaves this computer.
 */
final class Taste
{
    public const PICKED = 6;      // a category you picked yourself
    public const WATCH = 1.0;     // each watch (up to 3 per item)
    public const FINISHED = 1.0;  // watched past half way
    public const LIKE = 4.0;
    public const DISLIKE = -4.0;
    public const HIDE = -3.0;

    public function __construct(private Db $db)
    {
    }

    /** $action: watch | like | dislike | clear (the like/dislike) | hide | unhide. Returns the item's mark. */
    public function Mark(int $item, string $action): array
    {
        if ($this->db->Value('SELECT id FROM items WHERE id = ?', [$item]) === null)
            throw new SourceError('That isn\'t there any more.');
        $this->db->Exec('INSERT INTO marks (item_id) VALUES (?) ON CONFLICT DO NOTHING', [$item]);
        match ($action)
        {
            'watch' => $this->db->Exec('UPDATE marks SET watched_at = ?, watches = watches + 1 WHERE item_id = ?', [time(), $item]),
            'like' => $this->db->Exec('UPDATE marks SET liked = 1 WHERE item_id = ?', [$item]),
            'dislike' => $this->db->Exec('UPDATE marks SET liked = -1 WHERE item_id = ?', [$item]),
            'clear' => $this->db->Exec('UPDATE marks SET liked = 0 WHERE item_id = ?', [$item]),
            'hide' => $this->db->Exec('UPDATE marks SET hidden = 1 WHERE item_id = ?', [$item]),
            'unhide' => $this->db->Exec('UPDATE marks SET hidden = 0 WHERE item_id = ?', [$item]),
            default => throw new SourceError('There\'s no such mark.'),
        };
        return $this->MarkOf($item);
    }

    /** Where playback got to (videos played in the page): for "Continue watching". */
    public function Progress(int $item, float $position, float $length): void
    {
        if ($this->db->Value('SELECT id FROM items WHERE id = ?', [$item]) === null)
            return;
        $this->db->Exec('INSERT INTO marks (item_id, watched_at, position, length) VALUES (?, ?, ?, ?)
            ON CONFLICT (item_id) DO UPDATE SET watched_at = excluded.watched_at, position = excluded.position, length = excluded.length',
            [$item, time(), max(0.0, $position), max(0.0, $length)]);
        // The player knows how long it really runs: the TV schedules it with that from now on.
        if ($length >= 30)
            $this->db->Exec("UPDATE items SET duration = ? WHERE id = ? AND type = 'video' AND ABS(duration - ?) > 5", [(int)round($length), $item, (int)round($length)]);
    }

    public function MarkOf(int $item): array
    {
        $m = $this->db->One('SELECT * FROM marks WHERE item_id = ?', [$item]);
        return ['liked' => (int)($m['liked'] ?? 0), 'hidden' => (bool)($m['hidden'] ?? 0), 'watched' => !empty($m['watched_at']),
            'position' => (float)($m['position'] ?? 0), 'length' => (float)($m['length'] ?? 0)];
    }

    /** The categories you picked (the first-start question, Settings). */
    public function Favorites(): array
    {
        return array_values(array_filter((array)$this->db->Setting('favorites', []), fn($c) => Categories::Exists((string)$c)));
    }

    public function SetFavorites(array $slugs): void
    {
        $this->db->SetSetting('favorites', array_values(array_unique(array_filter(array_map('strval', $slugs), [Categories::class, 'Exists']))));
    }

    /** @return array{categories: array<string, float>, sources: array<int, float>} */
    public function Affinity(): array
    {
        $cats = [];
        $sources = [];
        foreach ($this->Favorites() as $c)
            $cats[$c] = self::PICKED;
        $rows = $this->db->All('SELECT i.category, i.source_id, m.watches, m.position, m.length, m.liked, m.hidden FROM marks m JOIN items i ON i.id = m.item_id');
        foreach ($rows as $r)
        {
            $w = min(3, (int)$r['watches']) * self::WATCH
                + ((float)$r['length'] > 0 && (float)$r['position'] > (float)$r['length'] / 2 ? self::FINISHED : 0)
                + match ((int)$r['liked']) { 1 => self::LIKE, -1 => self::DISLIKE, default => 0 }
                + ((int)$r['hidden'] ? self::HIDE : 0);
            $cats[$r['category']] = ($cats[$r['category']] ?? 0) + $w;
            $sources[(int)$r['source_id']] = ($sources[(int)$r['source_id']] ?? 0) + $w;
        }
        return ['categories' => $cats, 'sources' => $sources];
    }

    /** Category slugs, best liked first; ties keep the lineup's order. */
    public function CategoryOrder(array $slugs, ?array $affinity = null): array
    {
        $a = ($affinity ?? $this->Affinity())['categories'];
        $pos = array_flip($slugs);
        usort($slugs, fn($x, $y) => [($a[$y] ?? 0), -$pos[$y]] <=> [($a[$x] ?? 0), -$pos[$x]]);
        return $slugs;
    }

    /** Whether there's anything to go on yet (picked categories or marks). */
    public function Known(): bool
    {
        return $this->Favorites() !== [] || (int)$this->db->Value('SELECT COUNT(*) FROM marks') > 0;
    }

    /** Forget what was watched, liked and hidden (the picked categories stay). */
    public function Forget(): void
    {
        $this->db->Exec('DELETE FROM marks');
    }
}
