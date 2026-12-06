<?php

namespace XeTube;

/**
 * What xe-tube starts with: roughly a basic-cable package, from free and official sources only. Networks' and
 * creators' own YouTube channels (news channels with `live` show their 24/7 stream in Live TV), and the Internet
 * Archive's public-domain films, classic TV and cartoons. Nothing adult. Keys are stable: a source the person removed
 * stays removed (setting `removed_builtins`) until "Restore the default lineup".
 *
 * A new entry = a channel id checked against its feed (https://www.youtube.com/feeds/videos.xml?channel_id=…).
 */
final class Lineup
{
    /**
     * key => [kind, name, config, category, options]: 1 to 3 channels of their own per category, like a basic-cable
     * package. options `pool` => true: no channel of its own (it starts off); its videos are on the TV through the theme
     * channels (`POOLS`), so a dozen movie channels make a Horror channel, a Westerns channel… instead of a dozen numbers.
     * A source in Movies has each film sorted into its genre (`Categories::Genre`).
     */
    public const DEFAULTS = [
        // News (live = their round-the-clock stream in Live TV)
        'yt-dw-news' => ['youtube', 'DW News', ['channel' => 'UCknLrEdhRCp1aegoMqRaCZg', 'live' => true], 'news'],
        'yt-aljazeera' => ['youtube', 'Al Jazeera English', ['channel' => 'UCNye-wNBqNL5ZzHSJj3l8Bg', 'live' => true], 'news'],
        'yt-abc-news' => ['youtube', 'ABC News', ['channel' => 'UCBi2mrWuNuyYy4gbM6fU18Q', 'live' => true], 'news'],
        // Business
        'yt-bloomberg' => ['youtube', 'Bloomberg Television', ['channel' => 'UCIALMKvObZNtJ6AmdCLP7Lg', 'live' => true], 'business'],
        'yt-cnbc' => ['youtube', 'CNBC', ['channel' => 'UCvJJ_dzjViJCoLf5uKUTwoA'], 'business'],
        // Sports
        'yt-espn' => ['youtube', 'ESPN', ['channel' => 'UCiWLfSweyRNmLpgEHekhoAg'], 'sports'],
        'yt-olympics' => ['youtube', 'Olympics', ['channel' => 'UCTl3QQTvqHFjurroKxexy2Q'], 'sports'],
        // Movies, classic TV and cartoons: the Internet Archive's public-domain collections
        'ia-feature-films' => ['archive', 'Feature Films', ['collection' => 'feature_films', 'sort' => 'popular'], 'movies'],
        'ia-film-noir' => ['archive', 'Film Noir', ['collection' => 'Film_Noir', 'sort' => 'popular'], 'movies'],
        'ia-classic-tv' => ['archive', 'Classic TV', ['collection' => 'classic_tv', 'sort' => 'popular'], 'classic-tv'],
        'ia-cartoons' => ['archive', 'Animation & Cartoons', ['collection' => 'animationandcartoons', 'sort' => 'popular'], 'animation'],
        'ia-prelinger' => ['archive', 'Prelinger Archives', ['collection' => 'prelinger', 'sort' => 'popular'], 'history'],
        'yt-filmrise' => ['youtube', 'FilmRise Movies', ['channel' => 'UC8IHAQMuiJdY6ALuhG7iU8Q'], 'movies'],
        // Full movies from their distributors and libraries (licensed or public domain), pooled into the theme channels
        'yt-movie-central' => ['youtube', 'Movie Central', ['channel' => 'UCGBzBkV-MinlBvHBzZawfLQ'], 'movies', ['pool' => true]],
        'yt-disaster-zone' => ['youtube', 'Disaster Zone Movies', ['channel' => 'UC_MyK1SmeN2Sji4uBEckYaA'], 'movies', ['pool' => true]],
        'yt-watch-movies-now' => ['youtube', 'Watch Movies Now!', ['channel' => 'UC4ZqZ6V67OWNUxBHLLv7yAA'], 'movies', ['pool' => true]],
        'yt-free-movies' => ['youtube', 'FREE MOVIES', ['channel' => 'UCX1nchEcBshItKBeJvH-YMw'], 'movies', ['pool' => true]],
        'yt-popcornflix' => ['youtube', 'Popcornflix', ['channel' => 'UCVFYikepF-avelvuIaQ_lHA'], 'movies', ['pool' => true]],
        'yt-pizzaflix' => ['youtube', 'PizzaFlix', ['channel' => 'UCE34fwgW7kWr7tc7YiOWtRw'], 'movies', ['pool' => true]],
        'yt-timeless-classics' => ['youtube', 'Timeless Classic Movies', ['channel' => 'UCOg0aMAXmF3o5m243PxhE5g'], 'movies', ['pool' => true]],
        'yt-shout-studios' => ['youtube', 'Shout! Studios', ['channel' => 'UCpHaAKu74UHvcYCi2g_PvBQ'], 'movies', ['pool' => true]],
        // Comedy and late night
        'yt-snl' => ['youtube', 'Saturday Night Live', ['channel' => 'UCqFzWxSCi39LnW1JKFR3efg'], 'comedy'],
        'yt-tonight-show' => ['youtube', 'The Tonight Show', ['channel' => 'UC8-Th83bH_thdKZDJCrn88g'], 'comedy'],
        // Kids & family, animation
        'yt-pbs-kids' => ['youtube', 'PBS KIDS', ['channel' => 'UCrNnk0wFBnCS1awGjq_ijGQ'], 'kids'],
        'yt-sesame-street' => ['youtube', 'Sesame Street', ['channel' => 'UCoookXUzPciGrEZEXmh4Jjg'], 'kids'],
        'yt-bluey' => ['youtube', 'Bluey', ['channel' => 'UCVzLLZkDuFGAE2BGdBuBNBg'], 'kids'],
        'yt-cartoon-network' => ['youtube', 'Cartoon Network', ['channel' => 'UCMsgXPD3wzzt8RxHJmXH7hQ'], 'animation'],
        // Anime: studios' own channels with full episodes
        'yt-tms-anime' => ['youtube', 'Anime! on TMS', ['channel' => 'UCzGf0DdUJVrsbcWL3e_tK1Q'], 'anime'],
        'yt-its-anime' => ['youtube', 'It\'s Anime', ['channel' => 'UCsj_CYajUSQ2ca8bYCMan9g'], 'anime'],
        // Documentaries
        'yt-dw-documentary' => ['youtube', 'DW Documentary', ['channel' => 'UCW39zufHfsuGgpLviKh297Q'], 'documentaries'],
        'yt-free-documentary' => ['youtube', 'Free Documentary', ['channel' => 'UCijcd0GR0fkxCAZwkiuWqtQ'], 'documentaries'],
        'yt-standart' => ['youtube', 'Standart', ['channel' => 'UCZUkQij64MCMH-3b1ycUGjg'], 'documentaries'],
        // Science & nature
        'yt-nasa' => ['youtube', 'NASA', ['channel' => 'UCLA_DiR1FfKNvjuUpBHmylQ', 'live' => true], 'science'],
        'yt-bbc-earth' => ['youtube', 'BBC Earth', ['channel' => 'UCwmZiChSryoWQCZMIQezgTg'], 'science'],
        'yt-kurzgesagt' => ['youtube', 'Kurzgesagt', ['channel' => 'UCsXVk37bltHxD1rDPwtNM8Q'], 'science'],
        // History
        'yt-timeline' => ['youtube', 'Timeline', ['channel' => 'UC88lvyJe7aHZmcvzvubDFRg'], 'history'],
        // Food
        'yt-food-network' => ['youtube', 'Food Network', ['channel' => 'UC8Y-jrV8oR3s2Ix4viDkZtA'], 'food'],
        'yt-test-kitchen' => ['youtube', 'America\'s Test Kitchen', ['channel' => 'UCxAS_aK7sS2x_bqnlJHDSHw'], 'food'],
        // Home & lifestyle
        'yt-hgtv' => ['youtube', 'HGTV', ['channel' => 'UCBiuljj5uaUVHbnTAzfvutg'], 'home'],
        'yt-this-old-house' => ['youtube', 'This Old House', ['channel' => 'UCUtWNBWbFL9We-cdXkiAuJA'], 'home'],
        // Travel
        'yt-expedia' => ['youtube', 'Expedia', ['channel' => 'UCGaOvAFinZ7BCN_FDmw74fQ'], 'travel'],
        // Music
        'yt-npr-music' => ['youtube', 'NPR Music', ['channel' => 'UC4eYXhJI4-7wSWc8UNRwD4A'], 'music'],
        'yt-lofi-girl' => ['youtube', 'Lofi Girl', ['channel' => 'UCSJ4gkVC6NrvII8umztf0Ow', 'live' => true], 'music'],
        // Tech & gaming
        'yt-mkbhd' => ['youtube', 'Marques Brownlee', ['channel' => 'UCBJycsmduvYEL83R_U4JriQ'], 'tech'],
        'yt-ign' => ['youtube', 'IGN', ['channel' => 'UCKy1dAqELo0zrOtPkf0eTMw'], 'tech'],
    ];

    /** More official channels, same shape: offered in Sources to add with one click (stored as builtin "more:<key>", so the
     * lineup never retires them). */
    public const MORE = [
        // News (live = their round-the-clock stream in Live TV)
        'yt-france24' => ['youtube', 'FRANCE 24 English', ['channel' => 'UCQfwfsi5VrQ8yKZ-UWmAEFg', 'live' => true], 'news'],
        'yt-sky-news' => ['youtube', 'Sky News', ['channel' => 'UCoMdktPbSTixAyNGwb-UYkQ', 'live' => true], 'news'],
        'yt-nbc-news' => ['youtube', 'NBC News', ['channel' => 'UCeY0bbntWzzVIaj2z3QigXg', 'live' => true], 'news'],
        'yt-cbs-news' => ['youtube', 'CBS News', ['channel' => 'UC8p1vwvWtl6T73JiExfWs1g', 'live' => true], 'news'],
        'yt-cnn' => ['youtube', 'CNN', ['channel' => 'UCupvZG-5ko_eiXAupbDfxWw'], 'news'],
        'yt-fox-news' => ['youtube', 'Fox News', ['channel' => 'UCXIJgqnII2ZOINSWNOGFThA'], 'news'],
        'yt-pbs-newshour' => ['youtube', 'PBS NewsHour', ['channel' => 'UC6ZFN9Tx6xh-skXCuRHCDpQ'], 'news'],
        'yt-reuters' => ['youtube', 'Reuters', ['channel' => 'UChqUTb7kYRX8-EiaN3XFrSQ'], 'news'],
        'yt-nhk-world' => ['youtube', 'NHK WORLD-JAPAN', ['channel' => 'UCSPEjw8F2nQDtmUKPFNF7_A'], 'news'],
        // Business
        'yt-economist' => ['youtube', 'The Economist', ['channel' => 'UC0p5jTq6Xx_DosDFxVXnWaQ'], 'business'],
        'yt-economics-explained' => ['youtube', 'Economics Explained', ['channel' => 'UCZ4AMrDcNrfy3X6nsU8-rPg'], 'business'],
        // Sports
        'yt-nfl' => ['youtube', 'NFL', ['channel' => 'UCDVYQ4Zhbm3S2dlz7P1GBDg'], 'sports'],
        'yt-mlb' => ['youtube', 'MLB', ['channel' => 'UCoLrcjPV5PbUrUyXq5mjc_A'], 'sports'],
        'yt-nhl' => ['youtube', 'NHL', ['channel' => 'UCqFMzb-4AUf6WAIbl132QKA'], 'sports'],
        'yt-fifa' => ['youtube', 'FIFA', ['channel' => 'UCpcTrCXblq78GZrTUTLWeBw'], 'sports'],
        // Movies, classic TV and cartoons: the Internet Archive's public-domain collections
        'ia-scifi-horror' => ['archive', 'Sci-Fi & Horror', ['collection' => 'SciFi_Horror', 'sort' => 'popular'], 'movies'],
        'ia-silent-films' => ['archive', 'Silent Films', ['collection' => 'silent_films', 'sort' => 'popular'], 'movies'],
        'yt-movieclips' => ['youtube', 'Movieclips', ['channel' => 'UC3gNmTGu-TTbFPpfSs5kNkg'], 'movies'],
        'yt-rt-trailers' => ['youtube', 'Rotten Tomatoes Trailers', ['channel' => 'UCi8e0iOVk1fEOogdfu4YgfA'], 'movies'],
        // Anime (Muse Asia and Ani-One play their full episodes in South and Southeast Asia only)
        'yt-gundam' => ['youtube', 'GUNDAM CHANNEL INTL', ['channel' => 'UCejtUitnpnf8Be-v5NuDSLw'], 'anime'],
        'yt-toei-tokusatsu' => ['youtube', 'Toei Tokusatsu World (Kamen Rider)', ['channel' => 'UC7pddu3yyzkzFEiXfQLex3w'], 'anime'],
        'yt-crunchyroll' => ['youtube', 'Crunchyroll', ['channel' => 'UC6pGDc4bFGD1_36IKv3FnYg'], 'anime'],
        'yt-toho-animation' => ['youtube', 'TOHO animation', ['channel' => 'UC14Yc2Qv92DMuyNRlHvpo2Q'], 'anime'],
        'yt-muse-asia' => ['youtube', 'Muse Asia', ['channel' => 'UCGbshtvS9t-8CW11W7TooQg'], 'anime'],
        'yt-ani-one' => ['youtube', 'Ani-One Asia', ['channel' => 'UC0wNSTMWIL3qaorLx0jie6A'], 'anime'],
        // Comedy and late night
        'yt-comedy-central' => ['youtube', 'Comedy Central', ['channel' => 'UCUsN5ZwHx2kILm84-jPDeXw'], 'comedy'],
        'yt-kimmel' => ['youtube', 'Jimmy Kimmel Live', ['channel' => 'UCa6vGFO9ty8v5KZJXQxdhaw'], 'comedy'],
        'yt-late-night' => ['youtube', 'Late Night with Seth Meyers', ['channel' => 'UCVTyTA7-g9nopHeHbeuvpRA'], 'comedy'],
        'yt-team-coco' => ['youtube', 'Team Coco', ['channel' => 'UCi7GJNg51C3jgmYTUwqoUXA'], 'comedy'],
        // Kids & family, animation
        'yt-peppa-pig' => ['youtube', 'Peppa Pig', ['channel' => 'UCAOtE1V7Ots4DjM8JLlrYgg'], 'kids'],
        'yt-cocomelon' => ['youtube', 'CoComelon', ['channel' => 'UCbCmjCuTUZos6Inko4u57UQ'], 'kids'],
        'yt-nickelodeon' => ['youtube', 'Nickelodeon', ['channel' => 'UC5M_h2S8Ldoc9M6f7B-_m6A'], 'kids'],
        'yt-super-simple' => ['youtube', 'Super Simple Songs', ['channel' => 'UCLsooMJoIpl_7ux2jvdPB-Q'], 'kids'],
        'yt-blippi' => ['youtube', 'Blippi', ['channel' => 'UC5PYHgAzJ1wLEidB58SK6Xw'], 'kids'],
        // Documentaries
        'yt-frontline' => ['youtube', 'FRONTLINE PBS', ['channel' => 'UC3ScyryU9Oy9Wse3a8OAmYQ'], 'documentaries'],
        'yt-real-stories' => ['youtube', 'Real Stories', ['channel' => 'UCu4XcDBdnZkV6-5z2f16M0g'], 'documentaries'],
        'yt-pbs' => ['youtube', 'PBS', ['channel' => 'UCgyeJxD05YnoDquRMNBfBqw'], 'documentaries'],
        'yt-vox' => ['youtube', 'Vox', ['channel' => 'UCLXo7UDZvByw2ixzpQCufnA'], 'documentaries'],
        // Science & nature
        'yt-nat-geo' => ['youtube', 'National Geographic', ['channel' => 'UCpVm7bg6pXKo1Pr6k5kxG9A'], 'science'],
        'yt-discovery' => ['youtube', 'Discovery', ['channel' => 'UCqOoboPm3uhY_YXhvhmL-WA'], 'science'],
        'yt-animal-planet' => ['youtube', 'Animal Planet', ['channel' => 'UCkEBDbzLyH-LbB2FgMoSMaQ'], 'science'],
        'yt-smithsonian' => ['youtube', 'Smithsonian Channel', ['channel' => 'UCWqPRUsJlZaDp-PVbqEch9g'], 'science'],
        'yt-veritasium' => ['youtube', 'Veritasium', ['channel' => 'UCHnyfMqiRRG1u-2MsSQLbXA'], 'science'],
        'yt-scishow' => ['youtube', 'SciShow', ['channel' => 'UCZYTClx2T1of7BRZ86-8fow'], 'science'],
        'yt-space-time' => ['youtube', 'PBS Space Time', ['channel' => 'UC7_gcs09iThXybpVgjHZ_7g'], 'science'],
        // History
        'yt-history' => ['youtube', 'HISTORY', ['channel' => 'UC9MAhZQQd9egwWCxrwSIsJQ'], 'history'],
        'yt-kings-generals' => ['youtube', 'Kings and Generals', ['channel' => 'UCMmaBzfCCwZ2KqaBJjkj0fw'], 'history'],
        // Food
        'yt-bon-appetit' => ['youtube', 'Bon Appétit', ['channel' => 'UCbpMy0Fg74eXXkvxJrtEn3w'], 'food'],
        'yt-tasty' => ['youtube', 'Tasty', ['channel' => 'UCJFp8uSYCjXOMnkUyb3CQ3Q'], 'food'],
        'yt-babish' => ['youtube', 'Binging with Babish', ['channel' => 'UCJHA_jMfCvEnv-3kRjTCQXw'], 'food'],
        'yt-weissman' => ['youtube', 'Joshua Weissman', ['channel' => 'UChBEbMKI1eCcejTtmI32UEw'], 'food'],
        // Home & lifestyle
        'yt-tlc' => ['youtube', 'TLC', ['channel' => 'UCqf2gzmKtH3PaAbt-qgFFsw'], 'home'],
        'yt-ad' => ['youtube', 'Architectural Digest', ['channel' => 'UC0k238zFx-Z8xFH0sxCrPJg'], 'home'],
        // Music
        'yt-colors' => ['youtube', 'COLORS', ['channel' => 'UC2Qw1dzXDBAZPwS7zm37g8g'], 'music'],
        'yt-kexp' => ['youtube', 'KEXP', ['channel' => 'UC3I2GFN_F8WudD_2jUZbojA'], 'music'],
        // Tech & gaming
        'yt-ltt' => ['youtube', 'Linus Tech Tips', ['channel' => 'UCXuqSBlHAE6Xw-yeJA0Tunw'], 'tech'],
        'yt-verge' => ['youtube', 'The Verge', ['channel' => 'UCddiUEpeqJcYeBxX1IVBKvQ'], 'tech'],
        'yt-gamespot' => ['youtube', 'GameSpot', ['channel' => 'UCbu2SsF-Or3Rsn3NxqODImw'], 'tech'],
    ];

    /**
     * Theme channels the TV starts with: key => [name, rules]. Mix rules (`Tv::CleanRules`: categories, words, order)
     * plus `builtins` = lineup keys (their sources). A pooled source (`pool`) is on the TV only through these.
     */
    public const POOLS = [
        'action' => ['Action & Adventure', ['categories' => ['action']]],
        'horror' => ['Horror', ['categories' => ['horror']]],
        'thriller' => ['Crime & Thriller', ['categories' => ['thriller']]],
        'drama' => ['Drama', ['categories' => ['drama']]],
        'scifi' => ['Sci-Fi & Fantasy', ['categories' => ['scifi']]],
        'romance' => ['Romance', ['categories' => ['romance']]],
        'westerns' => ['Westerns', ['categories' => ['westerns']]],
        'comedy-movies' => ['Comedy Movies', ['categories' => ['comedy'], 'words' => ['movie', 'film']]],
        'family-movies' => ['Family Movies', ['categories' => ['kids'], 'words' => ['movie', 'film']]],
        'classic-movies' => ['Classic Movies', ['builtins' => ['ia-feature-films', 'yt-timeless-classics', 'yt-pizzaflix']]],
    ];

    /**
     * iptv-org (github.com/iptv-org/iptv): a community index of publicly listed live streams, offered only while setting
     * `iptv_org` is on (off by default) and never in the default lineup: the rights to each stream aren't known. Its
     * category playlists: slug => [label, our category ('' = sort each)]. Its adult streams are in other files, never these.
     */
    public const IPTV_ORG_URL = 'https://iptv-org.github.io/iptv/';
    public const IPTV_ORG = [
        'news' => ['News', 'news'], 'sports' => ['Sports', 'sports'], 'movies' => ['Movies', 'movies'], 'series' => ['Series', 'classic-tv'],
        'classic' => ['Classic', 'classic-tv'], 'comedy' => ['Comedy', 'comedy'], 'kids' => ['Kids', 'kids'], 'family' => ['Family', 'kids'],
        'animation' => ['Animation', 'animation'], 'documentary' => ['Documentary', 'documentaries'], 'science' => ['Science', 'science'],
        'education' => ['Education', 'science'], 'culture' => ['Culture', 'history'], 'cooking' => ['Cooking', 'food'],
        'lifestyle' => ['Lifestyle', 'home'], 'travel' => ['Travel', 'travel'], 'outdoor' => ['Outdoor', 'travel'], 'music' => ['Music', 'music'],
        'business' => ['Business', 'business'], 'weather' => ['Weather', 'news'], 'religious' => ['Religious', 'faith'],
        'entertainment' => ['Entertainment', ''], 'general' => ['General', ''],
    ];
}
