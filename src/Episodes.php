<?php

namespace XeTube;

/**
 * Which show a video belongs to, read from titles alone (no requests): season and episode codes ("S14 E15", "S01E02",
 * "1x02", "Season 2 Episode 3", "Episode 5", "Part II"), "FULL EPISODE" markers, and the pieces of a title that repeat
 * across a source's videos ("… | Fixer to Fabulous | HGTV"). `Tag` reads a whole source at once, since a piece only
 * counts as a show when it comes back, or sits next to an episode marker.
 *
 * A show is `episodic` when its titles say they're episodes (a code, "Episode N", "Season N", "FULL EPISODE"): only those
 * are looked up in TVmaze by name alone (clip channels' series names are too often another show's name).
 */
final class Episodes
{
    private const CODE = '~\b(?:S(?:eason)?\s?(\d{1,2})\s?[,.\-]?\s?E(?:p(?:isode)?)?\.?\s?(\d{1,3})|(\d{1,2})x(\d{2}))\b~i';
    private const SEASON = '~\bSeason\s+(\d{1,2})\b~i';
    private const EPISODE = '~\b(?:Episode|Ep\.?)\s*#?(\d{1,4})\b~i';
    private const PART = '~\bPart\s+([IVX]{1,5}|\d{1,3})\b~';
    private const FULL = '~\bfull\s+ep(?:isode)?s?\b(?:\s+recap)?~i';
    /** Pieces that are never a show's name. */
    private const GENERIC = '~^(?:full (?:movie|episodes?|ep)(?: recap)?|recap|highlights?(?: \+ more)?|compilation|trailer|official trailer|teaser|clip|clips|shorts?|live|new|preview|sneak peek|best of|bonus|extended|\d+ (?:hours?|minutes?|min|hrs?)(?: of)?\b.*|part [ivx\d]+|episode \d+|season \d+|s\d+ ?e\d+|full|\d+|minisodes?|hours?|mins?|minutes?|breaking(?: news)?|(?:4k|8k|uhd|hd)(?: uhd| hdr)?|film noir|movie|film|classic|public domain|music)$~i';
    private const SEP = '~\s+[|｜]\s+|\s+[–—-]\s+|[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}\x{2190}-\x{21FF}\x{2300}-\x{23FF}]+~u';

    /**
     * Every title of one source → for each (same keys): null or {show (its name as written), key, season, episode,
     * title (the episode's own title, '' when none), episodic}.
     * @param array<int|string, string> $titles
     * @return array<int|string, ?array>
     */
    public static function Tag(array $titles, string $sourceName): array
    {
        $source = self::Key($sourceName);
        $pieces = [];
        $counts = [];
        foreach ($titles as $k => $t)
        {
            $pieces[$k] = self::Pieces($t);
            $seen = [];
            foreach ($pieces[$k] as $p)
                foreach ($p['names'] as $n)
                    if (!isset($seen[$n['key']]))
                    {
                        $seen[$n['key']] = true;
                        $counts[$n['key']] = ($counts[$n['key']] ?? 0) + 1;
                    }
        }
        $out = [];
        foreach ($titles as $k => $t)
            $out[$k] = self::One($t, $pieces[$k], $counts, $source);
        return $out;
    }

    /** A show's name as a key: lower case, letters and digits only, no leading "the". */
    public static function Key(string $name): string
    {
        $k = mb_strtolower(str_replace(['’', '‘', '&'], ["'", "'", ' and '], $name));
        $k = trim(preg_replace('~[^\p{L}\p{N}]+~u', ' ', str_replace("'", '', $k)));
        return preg_replace('~^the ~', '', $k);
    }

    /**
     * The show an Internet Archive item that holds many episodes is ("Bonanza public domain episodes", "MTV's Downtown
     * Complete Season 1 (1999)", "Forensic Files All Episodes Collection") + its season when it says.
     * @return array{show: string, season: ?int}
     */
    public static function Collection(string $title): array
    {
        $season = preg_match(self::SEASON, $title, $m) ? (int)$m[1] : null;
        $t = preg_split('~\s+[|｜–—-]\s+~u', $title)[0];
        $t = preg_replace(['~\(\s*\d{4}\s*\)|\(\s*\d+\s+episodes?\s*\)~i', '~\bseason\s+\d+(?:\s*-\s*\d+)?\b.*$~i',
            '~\b(?:the\s+)?(?:complete|all|full)\b.*$~i', '~\b(?:public\s+domain|episodes?|collection|tv\s+series|series)\b~i', '~\b(?:19|20)\d{2}\b~'], '', $t);
        $t = trim(preg_replace('~\s{2,}~', ' ', $t), " \t-:,.");
        return ['show' => $t !== '' ? $t : trim($title), 'season' => $season];
    }

    /** Season and episode from one episode's own name or file name ("S02E05", "2x05", "Episode 5", "05 - …"). */
    public static function Numbers(string $name): array
    {
        $name = self::FileName($name);
        if (preg_match(self::CODE, $name, $m))
            return ['season' => (int)($m[1] !== '' ? $m[1] : $m[3]), 'episode' => (int)($m[2] !== '' ? $m[2] : $m[4])];
        $season = preg_match(self::SEASON, $name, $s) ? (int)$s[1] : null;
        if (preg_match(self::EPISODE, $name, $e) || preg_match('~(?:^|\D)[Ee]p?(\d{1,3})(?:\D|$)~', $name, $e) || preg_match('~^\s*(\d{1,3})\b(?!\s*(?:am|pm))~i', $name, $e))
            return ['season' => $season, 'episode' => (int)$e[1]];
        return ['season' => $season, 'episode' => null];
    }

    /** An episode's own title from its file name: "Forensic Files - Season 1, Episode 2 - The Magic Bullet" → "The Magic Bullet". */
    public static function FileTitle(string $name, string $show): string
    {
        $t = preg_replace([self::CODE, self::FULL, self::EPISODE, self::SEASON, '~\(\s*\d{4}\s*\)~'], ' ', self::FileName($name));
        $words = array_filter(preg_split('~[^\p{L}\p{N}]+~u', $show));
        if ($words)
            $t = preg_replace('~^\W*' . implode('\W+', array_map(fn($w) => preg_quote($w, '~'), $words)) . '\b~iu', '', trim($t));
        $t = trim(preg_replace(['~(?:\s*[-–,:.]\s*){2,}~u', '~\s{2,}~u'], [' - ', ' '], $t), " \t-–,:.");
        return preg_match('~\p{L}~u', $t) ? $t : '';
    }

    /** A file name as words: underscores and dots are spaces, a code glued to a name is apart ("BonanzaS02e02"). */
    private static function FileName(string $name): string
    {
        $name = str_replace(['_', '.'], ' ', $name);
        return preg_replace('~(?<=\p{L})(?=S\d{1,2}\s?E\d)~iu', ' ', $name);
    }

    // region inside

    /**
     * A title's pieces (split on " | ", spaced dashes and emoji), each with the show names it could hold: the piece
     * itself with markers taken off, and the part before a colon ("Chopped: Seitan, …").
     */
    private static function Pieces(string $title): array
    {
        $out = [];
        foreach (preg_split(self::SEP, str_replace("\u{FEFF}", '', $title)) as $raw)
        {
            $raw = trim($raw, " \t#");
            if ($raw === '')
                continue;
            $code = (bool)preg_match(self::CODE, $raw);
            $full = (bool)preg_match(self::FULL, $raw);
            $clean = self::Strip($raw);
            $names = [];
            $base = preg_replace('~^(?:two|three|four|five|six)\s+(?=\p{Lu})~iu', '', $clean);
            foreach (array_unique(array_filter([$base, str_contains($base, ': ') ? strstr($base, ': ', true) : ''])) as $n)
                if (self::CouldBeName($n))
                    $names[] = ['name' => $n, 'key' => self::Key($n)];
            $out[] = ['raw' => $raw, 'clean' => $clean, 'code' => $code, 'full' => $full, 'names' => $names];
        }
        return $out;
    }

    /** A piece without its markers: codes, FULL EPISODE, "(ASL)", a year in brackets, "Episode 5", "Part II". */
    private static function Strip(string $s): string
    {
        $s = preg_replace([self::CODE, self::FULL, self::EPISODE, self::PART, '~\((?:\s*\d{4}\s*|ASL|CC|HD|4K)\)~i', '~\(\s*\)~',
            '~\bfull\s+(?:movie|broadcast|show|special)\b~i', '~\b(?:the\s+)?complete\b~i'], ' ', $s);
        return trim(preg_replace('~\s{2,}~', ' ', $s), " \t-:,.!|/+[]");
    }

    private static function CouldBeName(string $n): bool
    {
        $words = count(preg_split('~\s+~u', $n));
        return $words <= 8 && mb_strlen($n) >= 2 && preg_match('~\p{L}~u', $n) && !preg_match(self::GENERIC, $n);
    }

    private static function One(string $title, array $pieces, array $counts, string $source): ?array
    {
        $season = preg_match(self::CODE, $title, $m) ? (int)($m[1] !== '' ? $m[1] : $m[3]) : (preg_match(self::SEASON, $title, $s) ? (int)$s[1] : null);
        $episode = $m ? (int)($m[2] !== '' ? $m[2] : $m[4]) : (preg_match(self::EPISODE, $title, $e) ? (int)$e[1] : null);
        $part = preg_match(self::PART, $title, $p) ? self::Roman($p[1]) : null;
        $full = (bool)preg_match(self::FULL, $title);
        $episodic = $m || $full || $episode !== null || $season !== null;
        if (preg_match('~\btrailer\b~i', $title))
            return null;

        $pick = null;
        // "Wild Kratts FULL EPISODE | Turkey Day": the name right before the marker (a piece with a code holds the
        // episode's own title instead: "Closet, Outdoor Lights (S14 E15) FULL EPISODE").
        foreach ($pieces as $i => $pc)
            if ($pc['full'] && !$pc['code'] && $pc['names'] && preg_match('~^(.*?)\s*' . substr(self::FULL, 1, -2) . '~i', $pc['raw'], $before) && trim($before[1]) !== ''
                && !preg_match('~(?:,|\band|&|\bof)\s*$~i', $before[1]))
            {
                $pick = [$i, $pc['names'][0]];
                break;
            }
        // A piece that comes back in the source's other titles (its own name only when the titles say "episode").
        if ($pick === null)
        {
            $best = 0;
            foreach ($pieces as $i => $pc)
            {
                if ($pc['code'])
                    continue;
                foreach ($pc['names'] as $n)
                {
                    $c = $counts[$n['key']] ?? 0;
                    if ($c < 2 || ($n['key'] === $source && !($m || $full)) || !self::HasOther($pieces, $i))
                        continue;
                    // More repeats win; the source's own name only when nothing else does; later pieces break ties.
                    $score = $c * 10 + $i - ($n['key'] === $source ? 1000 : 0);
                    if ($pick === null || $score > $best)
                    {
                        $pick = [$i, $n];
                        $best = $score;
                    }
                }
            }
        }
        // "BloodSpell Episode 1", "Red vs Blue season 1", "Personal Hygiene (Part I)": what comes before the marker.
        if ($pick === null && ($episodic || $part !== null))
            foreach ($pieces as $i => $pc)
                if (preg_match('~^(.+?)\s*[(\[,:-]?\s*(?:' . substr(self::CODE, 1, -2) . '|\bSeason\s+\d{1,2}(?:\s*-\s*\d+)?|\b(?:Episode|Ep\.?)\s*#?\d+|\bPart\s+(?:[IVX]{1,5}|\d+))\)?\s*(?:\(\s*\d{4}\s*\)\s*)*$~i', $pc['raw'], $before))
                {
                    $n = self::Strip($before[1]);
                    if (self::CouldBeName($n) && !preg_match('~\b(?:of|the|from|in|a|an|and|with|to|for|on)$~i', $n))
                    {
                        $pick = [$i, ['name' => $n, 'key' => self::Key($n)]];
                        break;
                    }
                }
        if ($pick === null || $pick[1]['key'] === '')
            return null;

        // The episode's own title: the piece with the code, else the first piece that isn't the show or the source.
        $own = '';
        foreach ($pieces as $i => $pc)
            if ($pc['code'] && $pc['clean'] !== '')
                $own = $pc['clean'];
        if ($own === '')
            foreach ($pieces as $i => $pc)
            {
                $k = self::Key($pc['clean']);
                if ($i !== $pick[0] && $k !== '' && $k !== $source && $k !== $pick[1]['key'] && !preg_match(self::GENERIC, $pc['clean']))
                {
                    $own = $pc['clean'];
                    break;
                }
            }
        if ($own !== '' && stripos($own, $pick[1]['name']) === 0)
            $own = trim(substr($own, strlen($pick[1]['name'])), " \t-:,.|");
        return ['show' => $pick[1]['name'], 'key' => $pick[1]['key'], 'season' => $season, 'episode' => $episode ?? $part,
            'title' => $own, 'episodic' => $episodic];
    }

    /** Whether a title has a real piece besides piece $i (so a repeated piece isn't just the same film uploaded twice). */
    private static function HasOther(array $pieces, int $i): bool
    {
        foreach ($pieces as $j => $pc)
            if ($j !== $i && $pc['clean'] !== '' && !preg_match(self::GENERIC, $pc['clean']))
                return true;
        return false;
    }

    private static function Roman(string $s): int
    {
        if (ctype_digit($s))
            return (int)$s;
        $v = ['I' => 1, 'V' => 5, 'X' => 10];
        $n = 0;
        $s = strtoupper($s);
        for ($i = 0; $i < strlen($s); $i++)
            $n += ($i + 1 < strlen($s) && $v[$s[$i]] < $v[$s[$i + 1]]) ? -$v[$s[$i]] : $v[$s[$i]];
        return $n;
    }

    // endregion
}
