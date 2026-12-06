<?php

namespace XeTube;

/**
 * The categories everything is sorted into: a basic-cable lineup's genres. A source with a category puts all its items
 * there; a source without one ("sort each item") has each item sorted by `Classify()`: its own genre labels (an IPTV
 * group, a PeerTube category, Archive subjects) first, then words in its title and tags.
 */
final class Categories
{
    /** slug => [label, icon, words (whole words, lower case; a trailing * = any ending)] in the home page's default order. */
    public const ALL = [
        'news' => ['News', '📰', ['news', 'headlines', 'breaking', 'politics', 'election', 'weather', 'world report', 'press conference', 'live coverage']],
        'sports' => ['Sports', '🏟️', ['sport*', 'football', 'soccer', 'basketball', 'baseball', 'hockey', 'nfl', 'nba', 'mlb', 'nhl', 'fifa', 'olympic*', 'tennis', 'golf', 'boxing', 'ufc', 'mma', 'wrestling', 'cricket', 'rugby', 'racing', 'f1', 'highlights', 'match', 'game recap']],
        'movies' => ['Movies', '🎬', ['movie*', 'film', 'films', 'feature film', 'cinema', 'flick', 'flicks']],
        // Film genres: a movie's own category (`Genre`); the Movies page lists them all (`PARENT`).
        'action' => ['Action & Adventure', '💥', ['action', 'adventure', 'spy', 'martial arts', 'kung fu', 'disaster', 'survival', 'heist', 'shootout', 'commando', 'mercenary', 'mercenaries']],
        'drama' => ['Drama', '🎭', ['drama', 'dramas', 'dramatic', 'biopic', 'melodrama', 'coming of age', 'based on a true story']],
        'horror' => ['Horror', '👻', ['horror', 'slasher', 'zombie*', 'werewolf*', 'vampire*', 'paranormal', 'haunted', 'haunting', 'ghost', 'ghosts', 'creature feature', 'monster', 'monsters', 'supernatural', 'possession', 'exorcism', 'demon*', 'found footage']],
        'thriller' => ['Crime & Thriller', '🕵️', ['thriller*', 'crime', 'mystery', 'mysteries', 'suspense', 'noir', 'detective', 'gangster*', 'mafia', 'murder', 'serial killer', 'kidnapping', 'cartel']],
        'scifi' => ['Sci-Fi & Fantasy', '🚀', ['sci-fi', 'sci fi', 'scifi', 'science fiction', 'fantasy', 'alien', 'aliens', 'alien invasion', 'dystopian', 'time travel', 'superhero', 'cyberpunk', 'robot*']],
        'romance' => ['Romance', '💘', ['romance', 'romantic', 'love story', 'rom-com', 'romcom', 'romantic comedy']],
        'westerns' => ['Westerns', '🤠', ['western', 'westerns', 'cowboy*', 'frontier', 'outlaw*', 'gunslinger*', 'wild west']],
        'classic-tv' => ['Classic TV', '📺', ['classic tv', 'tv show', 'tv series', 'sitcom', 'episode', 'season', 'television']],
        'comedy' => ['Comedy', '😂', ['comedy', 'comedian', 'stand-up', 'standup', 'sketch', 'funny', 'late night', 'parody', 'snl', 'monologue']],
        'kids' => ['Kids & Family', '🧸', ['kids', 'children', 'child', 'nursery', 'preschool', 'family', 'toddler', 'cartoon*', 'lullaby', 'sesame']],
        'animation' => ['Animation', '🎨', ['animation', 'animated', 'cartoon', 'cartoons', 'short film']],
        'anime' => ['Anime', '🍥', ['anime', 'manga', 'english dub', 'english sub', 'kamen rider', 'tokusatsu', 'gundam', 'mecha']],
        'documentaries' => ['Documentaries', '🎞️', ['documentary', 'documentaries', 'docuseries', 'investigation', 'true story', 'real stories', 'frontline']],
        'science' => ['Science & Nature', '🔭', ['science', 'space', 'nasa', 'physics', 'biology', 'chemistry', 'nature', 'wildlife', 'animal*', 'ocean', 'planet', 'universe', 'astronomy', 'climate', 'earth']],
        'history' => ['History', '🏛️', ['history', 'historical', 'ancient', 'war', 'wwii', 'ww2', 'medieval', 'empire', 'civilization', 'archive footage']],
        'food' => ['Food & Cooking', '🍳', ['food', 'cook*', 'recipe*', 'chef', 'kitchen', 'baking', 'bake', 'restaurant', 'eat', 'eating', 'cuisine']],
        'home' => ['Home & Lifestyle', '🏡', ['home', 'house', 'diy', 'renovation', 'garden*', 'interior', 'design', 'lifestyle', 'fashion', 'beauty', 'makeover']],
        'travel' => ['Travel', '✈️', ['travel*', 'trip', 'tour', 'vacation', 'destination*', 'explore', 'adventure', 'road trip']],
        'music' => ['Music', '🎵', ['music', 'song', 'songs', 'concert', 'live session', 'album', 'band', 'lofi', 'radio', 'tiny desk', 'performance']],
        'tech' => ['Tech & Gaming', '💻', ['tech', 'technology', 'gadget*', 'smartphone', 'iphone', 'android', 'computer', 'review', 'gaming', 'video game*', 'game', 'games', 'playstation', 'xbox', 'nintendo', 'pc']],
        'business' => ['Business & Money', '📈', ['business', 'market*', 'economy', 'economics', 'finance', 'stock*', 'money', 'invest*']],
        'faith' => ['Faith', '🕊️', ['religion', 'religious', 'church', 'faith', 'gospel', 'bible', 'worship', 'islam', 'quran']],
        'adult' => ['Adult', '🔞', ['xxx', 'adult', 'nsfw', 'erotic*', 'porn*', 'hentai']],
        'more' => ['More', '✦', []],
    ];

    /** A movie goes into one of these by its genre (`Genre`); the film genres' parent is Movies (its page lists them all). */
    public const GENRES = ['action', 'comedy', 'drama', 'horror', 'thriller', 'scifi', 'romance', 'westerns', 'kids', 'anime', 'animation', 'documentaries'];
    public const PARENT = ['action' => 'movies', 'drama' => 'movies', 'horror' => 'movies', 'thriller' => 'movies', 'scifi' => 'movies',
        'romance' => 'movies', 'westerns' => 'movies'];
    /** Bump when the words or rules change: every source's items are sorted again once (`Sources::SortAgain`). */
    public const VERSION = 2;

    /** Only shown, and only sorted into, while adult content is switched on. */
    public const ADULT = 'adult';
    public const FALLBACK = 'more';

    public static function Exists(string $slug): bool
    {
        return isset(self::ALL[$slug]);
    }

    public static function Label(string $slug): string
    {
        return self::ALL[$slug][0] ?? $slug;
    }

    public static function Icon(string $slug): string
    {
        return self::ALL[$slug][1] ?? '';
    }

    /** For the page: [{slug, label, icon}] in order. */
    public static function List(bool $adult): array
    {
        $out = [];
        foreach (self::ALL as $slug => [$label, $icon])
            if ($adult || $slug !== self::ADULT)
                $out[] = ['slug' => $slug, 'label' => $label, 'icon' => $icon];
        return $out;
    }

    /** A category and the ones under it (Movies = movies + the film genres). */
    public static function Members(string $slug): array
    {
        return [$slug, ...array_keys(array_filter(self::PARENT, fn($p) => $p === $slug))];
    }

    /**
     * The category for one item of a source with category $source: that one, except Movies, where each film goes into
     * its genre (`Genre`); '' = sort each item (`Classify`).
     */
    public static function For(string $source, array $labels, string $title, string $rest = ''): string
    {
        return match ($source) {
            '' => self::Classify($labels, trim("$title $rest"), $title),
            'movies' => self::Genre($labels, $title, $rest) ?? 'movies',
            default => $source,
        };
    }

    /**
     * A film's genre, or null: its own genre labels first (Archive subjects, IPTV groups), then its title, then the rest
     * (tags, description). In a title, the genre word just before the last "movie"/"film" wins ("… | Spy Action Movie",
     * "Full Family Christmas Comedy Movie"), else the first one ("[Film Noir] [Drama] [Crime]", "FULL MOVIE | Comedy").
     */
    public static function Genre(array $labels, string $title, string $rest = ''): ?string
    {
        foreach ($labels as $label)
            if (($c = self::FromLabel((string)$label)) !== null && in_array($c, self::GENRES, true))
                return $c;
        foreach ([$title, $rest] as $text)
        {
            $words = self::Words($text);
            $hits = [];
            foreach (self::GENRES as $slug)
                foreach (self::ALL[$slug][2] as $k)
                    foreach (self::Positions($words, $k) as $at)
                        $hits[] = [$at, $slug];
            if (!$hits)
                continue;
            sort($hits);
            $film = array_merge(self::Positions($words, 'movie*'), self::Positions($words, 'film'), self::Positions($words, 'films'), self::Positions($words, 'flick'));
            if ($film)
            {
                $last = max($film);
                $before = array_filter($hits, fn($h) => $h[0] < $last);
                if ($before)
                    return end($before)[1];
            }
            return $hits[0][1];
        }
        return null;
    }

    /**
     * The category for one item of a "sort each item" source. $labels = genre names the source gave it (strongest
     * signal), $text = its title, tags and description start.
     */
    public static function Classify(array $labels, string $text, ?string $title = null): string
    {
        foreach ($labels as $label)
            if (($c = self::FromLabel((string)$label)) !== null)
                return $c === 'movies' ? self::Genre($labels, $title ?? $text, $text) ?? 'movies' : $c;
        $words = self::Words($text);
        $best = self::FALLBACK;
        $score = 0;
        foreach (self::ALL as $slug => [, , $keys])
        {
            // Film genres only for what says it's a film (then `Genre` below), or a news story about a murder is a thriller.
            if ($slug === self::ADULT || isset(self::PARENT[$slug]))
                continue;
            $n = 0;
            foreach ($keys as $k)
                $n += self::Count($words, $k);
            if ($n > $score)
            {
                $best = $slug;
                $score = $n;
            }
        }
        // A film: into its genre when it says one.
        if ($best === 'movies')
            return self::Genre([], $title ?? $text, $text) ?? $best;
        return $best;
    }

    /** A genre label ("News", "Kids;Animation", "Science & Technology", "comedy films") as a category, or null. */
    public static function FromLabel(string $label): ?string
    {
        $label = strtolower(trim($label));
        if ($label === '')
            return null;
        // Exact names and the usual IPTV / PeerTube / YouTube genre names first.
        $named = [
            'news' => 'news', 'news & politics' => 'news', 'weather' => 'news', 'sports' => 'sports', 'sport' => 'sports',
            'movies' => 'movies', 'movie' => 'movies', 'films' => 'movies', 'film' => 'movies', 'feature films' => 'movies',
            'film & animation' => 'movies', 'classic tv' => 'classic-tv', 'series' => 'classic-tv', 'entertainment' => 'classic-tv',
            'comedy' => 'comedy', 'humor' => 'comedy', 'humour' => 'comedy', 'kids' => 'kids', 'family' => 'kids', 'children' => 'kids',
            'animation' => 'animation', 'cartoons' => 'animation', 'anime' => 'anime', 'documentary' => 'documentaries',
            'documentaries' => 'documentaries', 'science' => 'science', 'science & technology' => 'science', 'nature' => 'science',
            'education' => 'science', 'history' => 'history', 'cooking' => 'food', 'food' => 'food', 'lifestyle' => 'home',
            'howto & style' => 'home', 'how to' => 'home', 'travel' => 'travel', 'travels' => 'travel', 'outdoor' => 'travel',
            'travel & events' => 'travel', 'music' => 'music', 'technology' => 'tech', 'gaming' => 'tech', 'games' => 'tech',
            'business' => 'business', 'religious' => 'faith', 'religion' => 'faith', 'xxx' => 'adult', 'adult' => 'adult',
            'shop' => 'home', 'auto' => 'home', 'culture' => 'documentaries', 'legislative' => 'news', 'general' => null,
            'action' => 'action', 'adventure' => 'action', 'action & adventure' => 'action', 'action/adventure' => 'action',
            'drama' => 'drama', 'horror' => 'horror', 'thriller' => 'thriller', 'crime' => 'thriller', 'mystery' => 'thriller',
            'suspense' => 'thriller', 'film noir' => 'thriller', 'noir' => 'thriller', 'sci-fi' => 'scifi', 'science fiction' => 'scifi',
            'scifi' => 'scifi', 'fantasy' => 'scifi', 'sci-fi & fantasy' => 'scifi', 'scifi_horror' => 'horror', 'romance' => 'romance',
            'western' => 'westerns', 'westerns' => 'westerns',
        ];
        foreach (preg_split('~[;|/,]~', $label) as $part)
        {
            $part = trim($part);
            if (array_key_exists($part, $named) && $named[$part] !== null)
                return $named[$part];
        }
        foreach (self::ALL as $slug => [$name])
            if ($label === strtolower($name))
                return $slug;
        return null;
    }

    /** Whether text says it's adult content (an IPTV group, a title): such items stay hidden unless adult is on. */
    public static function LooksAdult(string $text): bool
    {
        $words = self::Words($text);
        foreach (self::ALL[self::ADULT][2] as $k)
            if (self::Count($words, $k) > 0)
                return true;
        return false;
    }

    private static function Words(string $text): string
    {
        return ' ' . trim(preg_replace('~[^\p{L}\p{N}\-]+~u', ' ', mb_strtolower($text))) . ' ';
    }

    /** Where $key appears in $words (byte offsets). */
    private static function Positions(string $words, string $key): array
    {
        $re = str_ends_with($key, '*') ? '~(?<= )' . preg_quote(substr($key, 0, -1), '~') . '[\p{L}\-]*(?= )~u' : '~(?<= )' . preg_quote($key, '~') . '(?= )~u';
        preg_match_all($re, $words, $m, PREG_OFFSET_CAPTURE);
        return array_column($m[0], 1);
    }

    private static function Count(string $words, string $key): int
    {
        if (str_ends_with($key, '*'))
            return preg_match_all('~(?<= )' . preg_quote(substr($key, 0, -1), '~') . '[\p{L}\-]*(?= )~u', $words);
        return preg_match_all('~(?<= )' . preg_quote($key, '~') . '(?= )~u', $words);
    }
}
