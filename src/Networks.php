<?php

namespace XeTube;

/**
 * The guide folds a network's versions into one row ("CBS News" for CBS News Boston, CBS News Chicago, … ; "Euronews"
 * for its languages): channels of the same category whose names start with the same words. The shortest start two or
 * more of them share decides (a single word only when it's a name, not a word like "News" or "The"); the label is
 * what all the members' names have in common. Countries count as common words ("France 24" folds on two). Mixes are never folded (their names are the person's).
 */
final class Networks
{
    /** Single words that don't make a network on their own. */
    public const LOOSE = ['the', 'tv', 'news', 'live', 'channel', 'canal', 'radio', 'al', 'el', 'la', 'le', 'les', 'los',
        'las', 'de', 'du', 'di', 'das', 'der', 'die', 'my', 'one', 'world', 'local', 'international', 'global', 'classic',
        'movie', 'movies', 'kids', 'free', 'best', 'top', 'tele', 'télé', 'plus', 'hd', 'first', 'media', 'channels', 'city',
        'new', 'star', 'big', 'sport', 'sports', 'music', 'nbc', 'abc', 'cbs', 'fox'];
    // US networks' single names are loose too: "FOX 5 Atlanta" and "Fox News" are different channels; "CBS News …"
    // still folds on its two words.

    /** The words of a name, lower-cased, without a stream's quality and notes ("(720p)", "[Geo-blocked]"). */
    public static function Words(string $name): array
    {
        $name = preg_replace(['~\(\d{3,4}[pi]\)~i', '~\[[^\]]*\]~', '~\b(?:hd|sd|fhd|uhd|4k)\b~i'], ' ', $name);
        $name = mb_strtolower((string)$name);
        $name = preg_replace('~[^\p{L}\p{N}+/]+~u', ' ', $name);
        return array_values(array_filter(explode(' ', trim((string)$name)), fn($w) => $w !== ''));
    }

    /**
     * @param list<array{name: string, category?: string, kind?: string}> $channels
     * @return list<array{label: string, members: list<int>}> groups of two or more, members = indexes into $channels in order
     */
    public static function Group(array $channels): array
    {
        $words = [];
        foreach ($channels as $i => $c)
            if (($c['kind'] ?? '') !== 'mix')
                $words[$i] = self::Words((string)$c['name']);
        $key = fn(int $i, int $k) => ($channels[$i]['category'] ?? '') . "\0" . implode(' ', array_slice($words[$i], 0, $k));
        $count = [];
        foreach ($words as $i => $w)
            for ($k = 1; $k <= count($w); $k++)
                $count[$key($i, $k)] = ($count[$key($i, $k)] ?? 0) + 1;
        $countries = array_flip(Regions::Countries());
        $groups = [];
        foreach ($words as $i => $w)
            for ($k = 1; $k <= count($w); $k++)
            {
                // A single word makes a network only when it's a name: not a common word, a number or a country.
                if ($k === 1 && (in_array($w[0], self::LOOSE, true) || mb_strlen($w[0]) < 2 || ctype_digit($w[0]) || isset($countries[$w[0]])))
                    continue;
                if (($count[$key($i, $k)] ?? 0) >= 2)
                {
                    $groups[$key($i, $k)][] = $i;
                    break;
                }
            }
        $out = [];
        foreach ($groups as $members)
            if (count($members) >= 2)
                $out[] = ['label' => self::Label(array_map(fn($i) => (string)$channels[$i]['name'], $members)), 'members' => $members];
        usort($out, fn($a, $b) => $a['members'][0] <=> $b['members'][0]);
        return $out;
    }

    /** What the names have in common, word by word, as the first one writes it ("CBS News"). */
    private static function Label(array $names): string
    {
        $all = array_map(fn($n) => self::Words($n), $names);
        $k = 0;
        while (true)
        {
            $w = $all[0][$k] ?? null;
            if ($w === null)
                break;
            foreach ($all as $x)
                if (($x[$k] ?? null) !== $w)
                    break 2;
            $k++;
        }
        // The first name's own spelling of those $k words.
        $clean = trim((string)preg_replace(['~\(\d{3,4}[pi]\)~i', '~\[[^\]]*\]~'], ' ', $names[0]));
        $parts = preg_split('~\s+~u', $clean) ?: [];
        $label = [];
        $seen = 0;
        foreach ($parts as $p)
        {
            if ($seen >= $k)
                break;
            $label[] = $p;
            $seen += count(self::Words($p));
        }
        return trim(implode(' ', $label), " -–:·(") ?: $names[0];
    }
}
