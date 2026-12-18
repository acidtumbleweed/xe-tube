<?php

/*
 * xe-tube's tests: the real database in a temp folder, the network answered by Http::$transport. php tests/run.php
 */

use XeTube\Catalog;
use XeTube\Categories;
use XeTube\Db;
use XeTube\Epg;
use XeTube\Fetch\Folder;
use XeTube\Fetch\Library;
use XeTube\Fetch\M3u;
use XeTube\Fetch\Rss;
use XeTube\Http;
use XeTube\Lineup;
use XeTube\Media;
use XeTube\Settings;
use XeTube\SourceError;
use XeTube\Sources;
use XeTube\Taste;
use XeTube\Duration;
use XeTube\Fetch\YouTube;
use XeTube\Tv;
use XeTube\Regions;
use XeTube\Assistant;
use XeTube\Backup;
use XeTube\AiError;
use XeTube\Views;
use XeTube\Episodes;
use XeTube\Shows;
use XeTube\Fetch\TvMaze;
use XeTube\Widget;

require __DIR__ . '/../vendor/autoload.php';

$tmp = sys_get_temp_dir() . '/xe-tube-test-' . getmypid();
@mkdir($tmp, 0700, true);
register_shutdown_function(fn() => exec('rm -rf ' . escapeshellarg($tmp)));

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try
    {
        $fn();
        $passed++;
        echo "ok   $name\n";
    }
    catch (\Throwable $e)
    {
        $failed++;
        echo "FAIL $name\n     " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function ok(bool $v, string $what = ''): void
{
    if (!$v)
        throw new \RuntimeException("not true: $what");
}
function same(mixed $want, mixed $got, string $what = ''): void
{
    if ($want !== $got)
        throw new \RuntimeException("$what\n     want " . json_encode($want) . "\n     got  " . json_encode($got));
}
function refused(callable $fn, string $contains = ''): void
{
    try
    {
        $fn();
    }
    catch (SourceError $e)
    {
        ok($contains === '' || str_contains($e->getMessage(), $contains), "message has \"$contains\": " . $e->getMessage());
        return;
    }
    throw new \RuntimeException('not refused');
}

/** A fresh database. */
function fresh(): Db
{
    global $tmp;
    static $n = 0;
    $n++;
    return new Db("$tmp/db$n/tube.sqlite");
}

// region fake network

$web = [];   // url prefix => body (or [status, body])
$asked = [];
Http::$transport = function (string $url, array $headers) use (&$web, &$asked) {
    $asked[] = $url;
    foreach ($web as $prefix => $body)
        if (str_starts_with($url, $prefix))
            return is_array($body) ? ['status' => $body[0], 'body' => $body[1]] : ['status' => 200, 'body' => $body];
    return ['status' => 404, 'body' => ''];
};

function ytFeed(string $title, array $videos): string
{
    $entries = '';
    foreach ($videos as $i => [$id, $name])
    {
        $link = str_starts_with($name, 'SHORT ') ? "https://www.youtube.com/shorts/$id" : "https://www.youtube.com/watch?v=$id";
        $date = gmdate('c', time() - $i * 3600);
        $entries .= "<entry><yt:videoId>$id</yt:videoId><title>" . htmlspecialchars($name) . "</title><link rel=\"alternate\" href=\"$link\"/>"
            . "<author><name>" . htmlspecialchars($title) . "</name></author><published>$date</published>"
            . "<media:group><media:description>About $name</media:description></media:group></entry>";
    }
    return '<?xml version="1.0"?><feed xmlns:yt="http://www.youtube.com/xml/schemas/2015" xmlns:media="http://search.yahoo.com/mrss/" xmlns="http://www.w3.org/2005/Atom">'
        . "<title>" . htmlspecialchars($title) . "</title>$entries</feed>";
}

const CH_NEWS = 'UCaaaaaaaaaaaaaaaaaaaaaa';
const CH_COOK = 'UCbbbbbbbbbbbbbbbbbbbbbb';

// endregion

test('categories: labels first, then words; adult never by words', function () {
    same('news', Categories::Classify(['News'], 'a cartoon'), 'a label wins');
    same('kids', Categories::Classify(['Kids;Animation'], ''), 'the first part of a label');
    same('food', Categories::Classify([], 'Easy pasta recipe for a weeknight dinner'), 'by words');
    same('science', Categories::Classify([], 'Black holes explained: the physics of space'), 'by words');
    same('more', Categories::Classify([], 'zxcv qwer'), 'nothing fits');
    ok(Categories::LooksAdult('XXX Channel'), 'adult group');
    ok(!Categories::LooksAdult('Sussex news'), 'a word inside another word is not a match');
    ok(!in_array('adult', array_column(Categories::List(false), 'slug'), true), 'no Adult category while it is off');
    ok(in_array('adult', array_column(Categories::List(true), 'slug'), true), 'Adult category while it is on');
});

test('the default lineup: legal sources, a category each, nothing adult', function () {
    $cats = [];
    foreach ([...Lineup::DEFAULTS, ...Lineup::MORE] as $key => $entry)
    {
        [$kind, $name, $config, $category] = $entry;
        $o = $entry[4] ?? [];
        ok(in_array($kind, ['youtube', 'archive'], true), "$key is an official channel or the Archive");
        ok(Categories::Exists($category) && $category !== Categories::ADULT, "$key has a category");
        if ($kind === 'youtube')
            ok(preg_match('~^UC[\w-]{22}$~', $config['channel'] ?? '') === 1, "$key has a channel id");
        if (isset(Lineup::DEFAULTS[$key]) && empty($o['pool']))
            $cats[$category] = ($cats[$category] ?? 0) + 1;
        if (!empty($o['pool']))
            ok(isset(Lineup::DEFAULTS[$key]) && $category === 'movies', "$key: pooled movie channels, in the lineup");
    }
    same([], array_keys(array_intersect_key(Lineup::DEFAULTS, Lineup::MORE)), 'a channel is in one list only');
    ok(max($cats) <= 3, 'one to three channels of their own per category: ' . json_encode($cats));
    foreach (Lineup::POOLS as $key => [$name, $rules])
    {
        foreach ($rules['categories'] ?? [] as $c)
            ok(Categories::Exists($c) && $c !== Categories::ADULT, "pool $key: category $c");
        foreach ($rules['builtins'] ?? [] as $b)
            ok(isset(Lineup::DEFAULTS[$b]), "pool $key: $b is in the lineup");
    }
    foreach (['news', 'sports', 'movies', 'classic-tv', 'comedy', 'kids', 'documentaries', 'science', 'food', 'music'] as $c)
        ok(isset($cats[$c]), "the lineup covers $c");
    $db = fresh();
    $s = new Sources($db);
    $s->InstallLineup();
    same(count(Lineup::DEFAULTS), (int)$db->Value('SELECT COUNT(*) FROM sources'), 'installed');
    $first = $s->All()[0];
    $s->Remove($first['id']);
    $s->InstallLineup();
    same(count(Lineup::DEFAULTS) - 1, (int)$db->Value('SELECT COUNT(*) FROM sources'), 'a removed one stays removed');
    same(1, $s->RestoreLineup(), 'restore puts it back');
    // An older version's lineup: one key it didn't have, one it had that's gone now.
    $keys = array_keys(Lineup::DEFAULTS);
    $db->Exec('DELETE FROM sources WHERE builtin = ?', [$keys[3]]);
    $db->Exec("INSERT INTO sources (kind, name, config, builtin, created_at) VALUES ('youtube', 'Old', '{}', 'yt-retired', 0)");
    $db->SetSetting('lineup_offered', array_values(array_diff([...$keys, 'yt-retired'], [$keys[3]])));
    $s->InstallLineup();
    ok($db->Value('SELECT id FROM sources WHERE builtin = ?', [$keys[3]]) !== null, 'a newly added default goes in');
    same(null, $db->Value("SELECT id FROM sources WHERE builtin = 'yt-retired'"), 'a dropped default goes');
    same(count(Lineup::DEFAULTS), (int)$db->Value('SELECT COUNT(*) FROM sources'), 'the whole lineup');
    // The extras: offered until added, kept by later starts, never twice.
    $more = array_key_first(Lineup::MORE);
    $cat = Lineup::MORE[$more][3];
    ok(in_array($more, array_column(($s->MoreOffered())[$cat], 'key'), true), 'an extra channel is offered');
    $added = $s->AddMore($more);
    same(Lineup::MORE[$more][1], $added['name'], 'added with one click');
    ok(!in_array($more, array_column($s->MoreOffered()[$cat] ?? [], 'key'), true), 'and no longer offered');
    $db->SetSetting('lineup_offered', []);
    $s->InstallLineup();
    ok($db->Value('SELECT id FROM sources WHERE builtin = ?', ['more:' . $more]) !== null, 'the lineup never retires it');
    refused(fn() => $s->AddMore($more), 'already on your list');
    refused(fn() => $s->AddMore('nope'), 'no such channel');
});

test('youtube: add by @handle, read the feed, live stream first, shorts left out', function () use (&$web, &$asked) {
    $db = fresh();
    $s = new Sources($db);
    $web = [
        'https://www.youtube.com/@newsdesk' => '<html><link rel="canonical" href="https://www.youtube.com/channel/' . CH_NEWS . '"><meta property="og:title" content="News &amp; Desk"></html>',
        'https://www.youtube.com/channel/' . CH_NEWS . '/live' => '<script>{"isLive":true,"currentVideoEndpoint":{"watchEndpoint":{"videoId":"LIVEvideo01"}},"playerOverlayVideoDetailsRenderer":{"title":{"simpleText":"Live: the news & more"}}}</script>',
        'https://www.youtube.com/feeds/videos.xml?channel_id=' . CH_NEWS => ytFeed('News & Desk', [['LIVEvideo01', 'Live: the news'], ['abcdefghij1', 'Election results tonight'], ['abcdefghij2', 'SHORT quick'], ['abcdefghij3', 'Storm update']]),
    ];
    $src = $s->Add('youtube', 'https://www.youtube.com/@newsdesk', ['category' => 'news', 'live' => true]);
    same('News & Desk', $src['name'], 'name from the page');
    same(['channel' => CH_NEWS, 'live' => true], $src['config'], 'config');
    refused(fn() => $s->Add('youtube', CH_NEWS), 'already');
    $src = $s->Refresh($src['id']);
    same(null, $src['error'], 'no error');
    same(3, $src['items'], 'live + 2 videos (the stream once, no short)');
    $rows = $db->All('SELECT ext_id, type, title, ord FROM items ORDER BY ord');
    same(['live', 'live', 'Live: the news & more'], [$rows[0]['ext_id'], $rows[0]['type'], $rows[0]['title']], 'live first');
    same(['abcdefghij1', 'abcdefghij3'], [$rows[1]['ext_id'], $rows[2]['ext_id']], 'videos in feed order');

    // Off the air: the stream goes; the videos stay.
    $web['https://www.youtube.com/channel/' . CH_NEWS . '/live'] = '<script>{"isLive":false}</script>';
    $s->Refresh($src['id']);
    same(0, (int)$db->Value("SELECT COUNT(*) FROM items WHERE type = 'live'"), 'the stream went');
    same(3, (int)$db->Value('SELECT COUNT(*) FROM items'), 'the videos stayed, and the finished stream is a video now');

    $web = [];
    $src = $s->Refresh($src['id']);
    ok(str_contains((string)$src['error'], '404'), 'a failure is kept: ' . $src['error']);
    same(3, (int)$db->Value('SELECT COUNT(*) FROM items'), 'nothing lost on a failure');
    refused(fn() => $s->Add('youtube', 'not a channel'), 'isn\'t a YouTube');
});

test('youtube: a channel reads its long-form playlist when it has one; only Shorts = keep them', function () use (&$web) {
    $db = fresh();
    $s = new Sources($db);
    $web = [
        'https://www.youtube.com/feeds/videos.xml?playlist_id=UULF' . substr(CH_COOK, 2) => ytFeed('Cooks', [['long0000001', 'A long one']]),
        'https://www.youtube.com/feeds/videos.xml?channel_id=' . CH_COOK => ytFeed('Cooks', [['short000001', 'SHORT a'], ['long0000001', 'A long one']]),
    ];
    $src = $s->Add('youtube', CH_COOK, ['category' => 'food']);
    $s->Refresh($src['id']);
    same(['long0000001'], array_column($db->All('SELECT ext_id FROM items'), 'ext_id'), 'from the playlist');
    unset($web['https://www.youtube.com/feeds/videos.xml?playlist_id=UULF' . substr(CH_COOK, 2)]);
    $web['https://www.youtube.com/feeds/videos.xml?channel_id=' . CH_COOK] = ytFeed('Cooks', [['short000001', 'SHORT a'], ['short000002', 'SHORT b']]);
    $s->Refresh($src['id']);
    same(['short000001', 'short000002'], array_column($db->All('SELECT ext_id FROM items WHERE ord < 1000 ORDER BY ord'), 'ext_id'), 'nothing but Shorts: kept');
});

test('youtube: videos no longer offered move back, marked ones are kept', function () use (&$web) {
    $db = fresh();
    $s = new Sources($db);
    $feed = 'https://www.youtube.com/feeds/videos.xml?channel_id=' . CH_COOK;
    $web = [$feed => ytFeed('Cooks', [['cook0000001', 'Bread'], ['cook0000002', 'Soup']])];
    $src = $s->Add('youtube', CH_COOK, ['category' => 'food']);
    $s->Refresh($src['id']);
    $web = [$feed => ytFeed('Cooks', [['cook0000003', 'Pie']])];
    $s->Refresh($src['id']);
    same(['cook0000003' => 0, 'cook0000001' => 1000, 'cook0000002' => 1001],
        array_column($db->All('SELECT ext_id, ord FROM items ORDER BY ord'), 'ord', 'ext_id'), 'older ones pushed back');
});

test('archive: a collection, sorted by its subjects when the source sorts each item', function () use (&$web) {
    $db = fresh();
    $s = new Sources($db);
    $web = [
        'https://archive.org/metadata/classic_tv' => json_encode(['result' => 'Classic TV']),
        'https://archive.org/advancedsearch.php' => json_encode(['response' => ['numFound' => 2, 'docs' => [
            ['identifier' => 'show-1', 'title' => 'The Show', 'year' => '1955', 'subject' => ['comedy', 'sitcom'], 'description' => '<b>Funny</b>'],
            ['identifier' => 'bad id!', 'title' => 'Skipped'],
            ['identifier' => 'western-2', 'title' => 'Range Riders', 'subject' => 'western'],
        ]]]),
    ];
    $src = $s->Add('archive', 'classic_tv');
    same('Classic TV', $src['name'], 'title from the metadata');
    $s->Refresh($src['id']);
    $rows = $db->All('SELECT ext_id, title, category, play, description FROM items ORDER BY ord');
    same(2, count($rows), 'a bad identifier is skipped');
    same(['show-1', 'The Show (1955)', 'comedy', 'Funny'], [$rows[0]['ext_id'], $rows[0]['title'], $rows[0]['category'], $rows[0]['description']], 'first');
    same(['kind' => 'iframe', 'url' => 'https://archive.org/embed/show-1'], json_decode($rows[0]['play'], true), 'played in the Archive\'s player');
});

test('m3u: channels, groups as categories, adult groups hidden, missing ones go', function () use (&$web) {
    $list = "#EXTM3U\n#EXTINF:-1 tvg-logo=\"https://logo/a.png\" group-title=\"News\",Channel A\nhttps://tv.example/a.m3u8\n"
        . "#EXTINF:-1 group-title=\"Kids, Family\",Channel, B\nhttps://tv.example/b.m3u8\n"
        . "#EXTINF:-1 group-title=\"XXX\",Late\nhttps://tv.example/x.m3u8\n"
        . "#EXTINF:-1,A film\nhttps://tv.example/film.mp4\n"
        . "#EXTINF:-1,Not http\nrtmp://tv.example/r\n";
    $items = M3u::Parse($list);
    same(4, count($items), 'four playable entries');
    same(['Channel A', 'live', 'hls', 'https://logo/a.png'], [$items[0]['title'], $items[0]['type'], $items[0]['play']['kind'], $items[0]['thumb']], 'a channel');
    same('Channel, B', $items[1]['title'], 'the title is everything after the attributes\' comma');
    ok($items[2]['adult'], 'an adult group');
    same(['video', 'file'], [$items[3]['type'], $items[3]['play']['kind']], 'a video file');

    $db = fresh();
    $s = new Sources($db);
    $web = ['https://tv.example/list.m3u' => $list];
    $src = $s->Add('m3u', 'https://tv.example/list.m3u');
    $s->Refresh($src['id']);
    $cats = array_column($db->All('SELECT title, category FROM items'), 'category', 'title');
    same('news', $cats['Channel A'], 'group News');
    same('kids', $cats['Channel, B'], 'group Kids');
    same('adult', $cats['Late'], 'adult group → Adult');

    $web = ['https://tv.example/list.m3u' => "#EXTM3U\n#EXTINF:-1 group-title=\"News\",Channel A\nhttps://tv.example/a.m3u8\n"];
    $s->Refresh($src['id']);
    same(1, (int)$db->Value('SELECT COUNT(*) FROM items'), 'channels no longer listed go');
});

test('rss and atom: video enclosures', function () {
    $rss = '<?xml version="1.0"?><rss xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd"><channel><title>Show</title><itunes:image href="https://img/show.jpg"/>'
        . '<item><title>Ep 1</title><guid>e1</guid><enclosure url="https://cdn/e1.mp4" type="video/mp4"/><itunes:duration>1:02:03</itunes:duration><pubDate>Sat, 05 Dec 2026 10:00:00 GMT</pubDate></item>'
        . '<item><title>Audio only</title><enclosure url="https://cdn/e2.mp3" type="audio/mpeg"/></item></channel></rss>';
    $r = Rss::Read($rss);
    same('Show', $r['name'], 'name');
    same(1, count($r['items']), 'video only');
    same(['Ep 1', 3723, 'https://cdn/e1.mp4'], [$r['items'][0]['title'], $r['items'][0]['duration'], $r['items'][0]['play']['url']], 'episode');
    $atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><title>A</title><entry><id>x1</id><title>Clip</title>'
        . '<link rel="enclosure" type="video/webm" href="https://cdn/c.webm"/><updated>2026-12-01T00:00:00Z</updated></entry></feed>';
    same('https://cdn/c.webm', Rss::Read($atom)['items'][0]['play']['url'] ?? null, 'atom enclosure');
});

test('peertube: an instance, nsfw marked adult', function () use (&$web) {
    $db = fresh();
    $s = new Sources($db);
    $web = [
        'https://tube.example/api/v1/config' => json_encode(['instance' => ['name' => 'Tube Example']]),
        'https://tube.example/api/v1/videos' => json_encode(['data' => [
            ['uuid' => 'uuid-0001', 'name' => 'Learning to code', 'category' => ['label' => 'Science & Technology'], 'nsfw' => false, 'duration' => 60, 'publishedAt' => '2026-12-01T00:00:00Z', 'thumbnailPath' => '/t/1.jpg'],
            ['uuid' => 'uuid-0002', 'name' => 'Night', 'category' => ['label' => 'Art'], 'nsfw' => true, 'duration' => 60, 'publishedAt' => '2026-12-01T00:00:00Z'],
        ]]),
    ];
    $src = $s->Add('peertube', 'https://tube.example');
    same('Tube Example', $src['name'], 'name');
    $s->Refresh($src['id']);
    $rows = array_column($db->All('SELECT ext_id, category, adult, play FROM items'), null, 'ext_id');
    same(2, count($rows), 'both stored');
    same(['science', 0], [$rows['uuid-0001']['category'], $rows['uuid-0001']['adult']], 'its category label');
    same(1, $rows['uuid-0002']['adult'], 'nsfw = adult');
    same('https://tube.example/videos/embed/uuid-0001', json_decode($rows['uuid-0001']['play'], true)['url'] ?? null, 'embedded player');
});

test('library (18+): adult only, key sent only as a header and never shown, videos adult with their own player', function () use (&$web) {
    $db = fresh();
    $s = new Sources($db);
    same(false, in_array('library', array_column(Sources::Kinds(false), 'kind'), true), 'not offered while adult is off');
    same(true, in_array('library', array_column(Sources::Kinds(true), 'kind'), true), 'offered while adult is on');
    $refused = '';
    try { $s->Add('library', 'beach', ['key' => str_repeat('k', 30)]); } catch (SourceError $e) { $refused = $e->getMessage(); }
    ok(str_contains($refused, 'adult only'), 'refused while adult is off');
    $db->SetSetting('adult', true);
    $host = 'https://' . Library::HOST . '/search?';
    $web = [$host => [403, json_encode(['message' => 'You are not subscribed to this API.'])]];
    $refused = '';
    try { $s->Add('library', 'beach', ['key' => str_repeat('k', 30)]); } catch (SourceError $e) { $refused = $e->getMessage(); }
    ok(str_contains($refused, 'subscribe'), 'says to subscribe: ' . $refused);
    $answer = json_encode(['results' => [
        ['id' => 7153684, 'title' => 'Sunset walk', 'duration' => '12:34', 'thumbnail' => 'https://img.example/1.jpg', 'tags' => [['name' => 'Outdoor', 'slug' => 'outdoor']],
            'performers' => ['Alex'], 'embed' => ['url' => 'https://player.example/e/7153684', 'iframe' => '<iframe></iframe>'], 'published_at' => '2026-11-30'],
        ['id' => 2, 'title' => 'No https player', 'embed' => ['url' => 'http://player.example/e/2']],
        ['id' => 3, 'title' => 'Seconds', 'duration' => 600, 'embed' => ['url' => 'https://player.example/e/3'], 'url' => 'https://site.example/v/3'],
    ]]);
    $web = [$host => $answer];
    $seen = [];
    $real = Http::$transport;
    Http::$transport = function (string $url, array $headers) use ($real, &$seen) { $seen[] = [$url, $headers]; return $real($url, $headers); };
    try
    {
        $src = $s->Add('library', 'Tag: Big Beach, sunset', ['key' => str_repeat('k', 30), 'sort' => 'popular']);
        same(true, $src['adult'], 'the source is adult');
        same(['tags' => 'big-beach,sunset', 'sort' => 'popular'], $src['config'], 'what it shows, the key left out of the view');
        ok(!str_contains($src['address'], 'kkkk'), 'no key in the address');
        ok(in_array('X-RapidAPI-Key: ' . str_repeat('k', 30), $seen[0][1], true) && in_array('X-RapidAPI-Host: ' . Library::HOST, $seen[0][1], true), 'key and host as headers');
        ok(!str_contains($seen[0][0], 'kkkk') && str_contains($seen[0][0], 'tags=big-beach%2Csunset') && str_contains($seen[0][0], 'sort=popular'), 'key never in the address: ' . $seen[0][0]);
        $s->Update($src['id'], ['adult' => false, 'name' => 'Beach']);
        same(true, $s->Get($src['id'])['adult'], 'stays adult');
        $s->Refresh($src['id']);
        same(null, $s->Get($src['id'])['error'], 'read with the key kept through the update');
        $rows = array_column($db->All('SELECT ext_id, title, adult, duration, thumb, tags, play, published FROM items'), null, 'ext_id');
        $ids = array_map('strval', array_keys($rows));
        sort($ids);
        same(['3', '7153684'], $ids, 'only https players');
        same([1, 754, 'https://img.example/1.jpg'], [(int)$rows['7153684']['adult'], (int)$rows['7153684']['duration'], $rows['7153684']['thumb']], 'adult, 12:34, thumbnail');
        ok(str_contains($rows['7153684']['tags'], 'Outdoor') && str_contains($rows['7153684']['tags'], 'Alex'), 'tags and performers as words');
        same(['kind' => 'iframe', 'url' => 'https://player.example/e/3', 'page' => 'https://site.example/v/3', 'browser' => true], json_decode($rows['3']['play'], true), 'its player, its page, used by clicking into it');
        $tv = new Tv($db, new Catalog($db, new Taste($db), true), true);
        $tv->Sync();
        same(1, (int)$db->Value('SELECT COUNT(*) FROM channels WHERE source_id = ?', [$src['id']]), 'a TV channel of its own (clicks reach its player there)');
        same('https://site.example/v/3', Views::External(json_decode($rows['3']['play'], true)), 'opens its page on the site');
        $db->Exec("UPDATE items SET play = '{\"kind\":\"iframe\",\"url\":\"https://player.example/e/3\"}' WHERE ext_id = '3'");
        $s->MarkClickIn();
        same(true, json_decode($db->Value("SELECT play FROM items WHERE ext_id = '3'"), true)['browser'] ?? null, 'one stored before the mark gets it at start');
        same(strtotime('2026-11-30'), (int)$rows['7153684']['published'], 'date');
        $seen = [];
        $second = $s->Add('library', 'performer: Alex', []);
        ok(in_array('X-RapidAPI-Key: ' . str_repeat('k', 30), $seen[0][1], true), 'the next library source uses the key already given');
        same('library', $second['kind'], 'added');
    }
    finally
    {
        Http::$transport = $real;
    }
});

test('library builder: one key in Settings, lists, structured search, preview, play in the web browser', function () use (&$web) {
    $db = fresh();
    $s = new Sources($db);
    $db->SetSetting('adult', true);
    $key = str_repeat('k', 30);
    // A key kept in an older source's config moves to Settings and leaves the config.
    $db->Exec("INSERT INTO sources (kind, name, config, category, adult, created_at) VALUES ('library', 'Old', ?, 'adult', 1, 0)", [json_encode(['key' => $key, 'tags' => 'beach'])]);
    $s->KeyToSettings();
    same($key, $s->LibraryKey(), 'the key is the setting now');
    same(['tags' => 'beach'], $s->Config((int)$db->Value('SELECT id FROM sources')), 'no key left in the config');
    same('••••kkkk', (new Settings($db, new Taste($db)))->All()['libraryKey'], 'Settings shows only its end');
    $base = 'https://' . Library::HOST . '/';
    $video = ['id' => 9, 'title' => 'Ocean', 'duration' => 900, 'thumbnail' => 'https://img.example/9.jpg', 'embed' => ['url' => 'https://player.example/e/9'], 'url' => 'https://site.example/v/9'];
    $web = [
        $base . 'categories?' => json_encode(['results' => [['name' => 'Outdoor', 'slug' => 'outdoor', 'count' => 1200], ['name' => 'No slug'], 'bare-slug']]),
        $base . 'tags?' => json_encode(['data' => [['title' => 'Sunset', 'slug' => 'sunset', 'video_count' => 40]]]),
        $base . 'search?' => json_encode(['results' => [$video], 'total' => 321]),
    ];
    $seen = [];
    $real = Http::$transport;
    Http::$transport = function (string $url, array $headers) use ($real, &$seen) { $seen[] = $url; return $real($url, $headers); };
    try
    {
        same([['slug' => 'outdoor', 'name' => 'Outdoor', 'count' => 1200], ['slug' => 'bare-slug', 'name' => 'bare slug', 'count' => 0]],
            $s->LibraryList('categories'), 'categories read loosely, entries without a slug left out');
        $calls = count($seen);
        $s->LibraryList('categories');
        same($calls, count($seen), 'the whole list is kept for a day');
        same([['slug' => 'sunset', 'name' => 'Sunset', 'count' => 40]], $s->LibraryList('tags', 'sun'), 'a finder asks with the words');
        ok(str_contains(end($seen), 'query=sun'), 'words sent as query');
        $o = ['query' => ' ocean ', 'categories' => ['outdoor', 'Bad Slug!'], 'tags' => ['sunset'], 'orientation' => 'straight', 'content_type' => 'amateur',
            'min_minutes' => 10, 'max_minutes' => 40, 'sort' => 'longest', 'outside' => true];
        same(['query' => 'ocean', 'categories' => 'outdoor', 'tags' => 'sunset', 'orientation' => 'straight', 'content_type' => 'amateur',
            'min_duration' => 600, 'max_duration' => 2400, 'sort' => 'longest', 'outside' => true], Library::Config($o), 'the builder\'s fields as a config');
        same($o['tags'], Library::Fields(Library::Config($o))['tags'], 'and back');
        $refused = '';
        try { Library::Config(['min_minutes' => 50, 'max_minutes' => 10]); } catch (SourceError $e) { $refused = $e->getMessage(); }
        ok($refused !== '', 'shortest longer than longest refused');
        $p = Library::Preview($o, $key);
        same([321, 'Ocean'], [$p['total'], $p['items'][0]['title']], 'preview: how many and the first ones');
        $seen = [];
        $src = $s->Add('library', '', ['options' => $o]);
        $url = $seen[0];
        foreach (['query=ocean', 'categories=outdoor', 'tags=sunset', 'orientation=straight', 'content_type=amateur', 'min_duration=600', 'max_duration=2400', 'sort=longest'] as $part)
            ok(str_contains($url, $part), "search carries $part");
        ok(!array_key_exists('key', $s->Config($src['id'])), 'a new source keeps no key of its own');
        $s->Refresh($src['id']);
        $play = json_decode($db->Value('SELECT play FROM items WHERE source_id = ?', [$src['id']]), true);
        same(true, $play['outside'] ?? null, 'its videos play in the web browser');
        $s->UpdateLibrary($src['id'], ['categories' => ['outdoor']], 'Outdoors');
        $play = json_decode($db->Value('SELECT play FROM items WHERE source_id = ?', [$src['id']]), true);
        same([null, 'Outdoors', ['categories' => 'outdoor']], [$play['outside'] ?? null, $s->Get($src['id'])['name'], $s->Config($src['id'])], 'changed: back in a frame, renamed, new search');
        $db->SetSetting('library_key', '');
        $refused = '';
        try { $s->Add('library', '', ['options' => ['tags' => ['x1']]]); } catch (SourceError $e) { $refused = $e->getMessage(); }
        ok(str_contains($refused, 'Settings'), 'no key: says where to give it');
    }
    finally
    {
        Http::$transport = $real;
    }
});

test('library search: the search box searches the whole library, a video plays without a source', function () use (&$web, $tmp) {
    $db = fresh();
    $s = new Sources($db);
    same(false, $s->LibrarySearchable(), 'not while adult is off and no key');
    $db->SetSetting('adult', true);
    $db->SetSetting('library_key', str_repeat('k', 30));
    same(true, $s->LibrarySearchable(), 'adult on and a key kept');
    $base = 'https://' . Library::HOST . '/';
    $v = fn($id, $t) => ['id' => $id, 'title' => $t, 'duration' => 300, 'embed' => ['url' => "https://player.example/e/$id"], 'tags' => ['beach']];
    $web = [
        $base . 'search?' => json_encode(['results' => [$v(11, 'Waves'), $v(12, 'Sand')], 'total' => 2]),
        $base . 'videos/99?' => json_encode($v(99, 'Asked for')),
        $base . 'videos/11/related?' => json_encode(['results' => [$v(13, 'Shells')]]),
    ];
    $seen = [];
    $real = Http::$transport;
    Http::$transport = function (string $url, array $headers) use ($real, &$seen) { $seen[] = $url; return $real($url, $headers); };
    try
    {
        $found = $s->LibrarySearch('beach waves', 1, 'longest');
        same([['Waves', 'Sand'], 2], [array_column($found['items'], 'title'), $found['total']], 'its matches and how many');
        ok(str_contains($seen[0], 'query=beach+waves') && str_contains($seen[0], 'sort=longest'), 'the words and order sent: ' . $seen[0]);
        $calls = count($seen);
        same('Waves', $s->LibraryVideo('11')['title'], 'a video found by a search');
        same($calls, count($seen), 'opened from what the search remembered, no call');
        same('Asked for', $s->LibraryVideo('99')['title'], 'one it never saw is asked for');
        same(['Shells'], array_column($s->LibraryRelated('11'), 'title'), 'more like it');
        same(0, (int)$db->Value('SELECT COUNT(*) FROM items'), 'nothing stored as items, no source made');
        same(null, $s->LibraryVideo('11')['play']['outside'] ?? null, 'plays here by default');
        $db->SetSetting('library_outside', true);
        same(true, $s->LibraryVideo('11')['play']['outside'] ?? null, 'or in the web browser when Settings says so');
        $v = views($db, true);
        $html = $v->Draw('library-results', ['q' => 'beach', 'page' => 1]);
        ok(str_contains($html, '#/lv/11') && str_contains($html, 'Waves') && str_contains($html, 'Make it a source'), 'results page: tiles that play, make it a source');
        $html = $v->Draw('library-watch/11', []);
        ok(str_contains($html, 'data-player-item') && str_contains($html, 'More like this'), 'a video page with its player');
        ok(str_contains($html, 'href="#/search/beach"'), 'its tags link to a search for them');
        ok(str_contains($v->Draw('search', ['q' => 'beach']), 'data-lib-search'), 'the search page searches the library too');
    }
    finally
    {
        Http::$transport = $real;
    }
});

test('folder: video files, titles cleaned, folder names sort them', function () use ($tmp) {
    $dir = "$tmp/videos";
    @mkdir("$dir/Cooking", 0700, true);
    @mkdir("$dir/.hidden", 0700, true);
    file_put_contents("$dir/Cooking/bread_basics.1080p.mp4", 'x');
    file_put_contents("$dir/Cooking/notes.txt", 'x');
    file_put_contents("$dir/.hidden/secret.mp4", 'x');
    file_put_contents("$dir/My.Holiday.2019.mkv", 'x');
    same('Bread Basics', Folder::Title('bread_basics.1080p.mp4'), 'a cleaned title');
    $db = fresh();
    $s = new Sources($db);
    $src = $s->Add('folder', $dir);
    $s->Refresh($src['id']);
    $rows = array_column($db->All('SELECT title, category, play FROM items'), null, 'title');
    same(2, count($rows), 'videos only, dot folders skipped: ' . implode(', ', array_keys($rows)));
    same('food', $rows['Bread Basics']['category'] ?? null, 'the folder name sorts it');
    same(['kind' => 'local', 'path' => 'Cooking/bread_basics.1080p.mp4'], json_decode($rows['Bread Basics']['play'], true), 'played from disk');

    $cat = new Catalog($db, new Taste($db));
    $id = (int)$db->Value("SELECT id FROM items WHERE title = 'Bread Basics'");
    same(realpath("$dir/Cooking/bread_basics.1080p.mp4"), $cat->LocalFile($id), 'the file');
    $db->Exec('UPDATE items SET play = ? WHERE id = ?', [json_encode(['kind' => 'local', 'path' => '../../etc/passwd']), $id]);
    same(null, $cat->LocalFile($id), 'never outside its folder');
    refused(fn() => $s->Add('folder', "$tmp/nope"));
});

test('media: ranges', function () {
    same(null, Media::Range(null, 100), 'no range');
    same([0, 99], Media::Range('bytes=0-', 100), 'open end');
    same([10, 19], Media::Range('bytes=10-19', 100), 'a range');
    same([90, 99], Media::Range('bytes=-10', 100), 'the last bytes');
    same([50, 99], Media::Range('bytes=50-500', 100), 'clipped');
    same(false, Media::Range('bytes=100-', 100), 'past the end');
});

/** A database with a few sources and items, for the catalog. */
function stocked(): array
{
    $db = fresh();
    $s = new Sources($db);
    $mk = function (string $name, string $category, array $items, bool $adult = false, string $kind = 'rss') use ($db, $s) {
        $id = $db->Exec('INSERT INTO sources (kind, name, config, category, adult, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$kind, $name, json_encode(['url' => "https://$name.example/feed"]), $category, $adult ? 1 : 0, time()]);
        $src = $s->Get($id);
        $s->Store($src, array_map(fn($it, $i) => $it + ['ext_id' => "$name-$i", 'type' => 'video', 'description' => '', 'thumb' => '',
            'play' => ['kind' => 'file', 'url' => "https://$name.example/$i.mp4"], 'duration' => 0, 'published' => time() - $i * 3600,
            'labels' => [], 'tags' => '', 'adult' => false], $items, array_keys($items)));
        return $id;
    };
    $ids = [
        'news' => $mk('newsy', 'news', [['title' => 'Headlines'], ['title' => 'Weather'], ['title' => 'LIVE', 'type' => 'live']]),
        'cook' => $mk('cooky', 'food', [['title' => 'Bread'], ['title' => 'Soup'], ['title' => 'Pie']]),
        'cook2' => $mk('chef', 'food', [['title' => 'Steak'], ['title' => 'Salad']]),
        'mixed' => $mk('mixed', '', [['title' => 'Space telescope finds a planet'], ['title' => 'Late show', 'adult' => true]]),
        'adult' => $mk('grownup', 'adult', [['title' => 'Grown-up film']], true),
    ];
    return [$db, $s, $ids];
}

test('adult content: hidden everywhere until it is on', function () {
    [$db, $s, $ids] = stocked();
    same(['adult', 1], array_values($db->One("SELECT category, adult FROM items WHERE title = 'Late show'")), 'an adult item of a sort-each source');
    $off = new Catalog($db, new Taste($db));
    $titles = fn(array $cards) => array_column($cards, 'title');
    $home = json_encode($off->Home());
    ok(!str_contains($home, 'Grown-up') && !str_contains($home, 'Late show'), 'not on the home page');
    same([], $off->Search('grown'), 'not in search');
    refused(fn() => $off->Category('adult'));
    refused(fn() => $off->Source($ids['adult']));
    refused(fn() => $off->Item((int)$db->Value("SELECT id FROM items WHERE title = 'Late show'")));
    ok(!in_array('adult', array_column($off->Categories(), 'slug'), true), 'no Adult category');

    $on = new Catalog($db, new Taste($db), true);
    same(['Grown-up film', 'Late show'], $titles($on->Category('adult')['items']), 'on: the Adult category has both (newest source first)');
    same(1, count($on->Search('grown')), 'on: in search');

    // Switching the mixed source's adult flag off doesn't show its adult item.
    $s->Update($ids['mixed'], ['adult' => false]);
    same(['adult', 1], array_values($db->One("SELECT category, adult FROM items WHERE title = 'Late show'")), 'stays adult until read again');
    // Taking the Adult category off a whole-adult source keeps its items adult (the source stays adult).
    $s->Update($ids['adult'], ['category' => 'movies']);
    same(1, (int)$db->Value("SELECT adult FROM items WHERE title = 'Grown-up film'"), 'the source is still adult');
    same([], $off->Search('grown'), 'still hidden');
    $s->Update($ids['adult'], ['adult' => false]);
    same([], $off->Search('grown'), 'not shown before the source is read again');
    same(null, $s->Get($ids['adult'])['refreshedAt'], 'due to be read again');
    $s->Store($s->Get($ids['adult']), [['ext_id' => 'grownup-0', 'type' => 'video', 'title' => 'Grown-up film', 'description' => '', 'thumb' => '',
        'play' => ['kind' => 'file', 'url' => 'https://grownup.example/0.mp4'], 'duration' => 0, 'published' => time(), 'labels' => [], 'tags' => '', 'adult' => false]]);
    same(1, count($off->Search('grown')), 'shown once read again as not adult');
});

test('home: rows, sources taking turns, taste reorders them', function () {
    [$db, $s, $ids] = stocked();
    $taste = new Taste($db);
    $cat = new Catalog($db, $taste);
    $home = $cat->Home();
    $keys = array_column($home['rows'], 'key');
    same(['live', 'foryou'], array_slice($keys, 0, 2), 'live now, then for you');
    $food = $home['rows'][array_search('c-food', $keys)];
    same(['Bread', 'Steak', 'Soup', 'Salad', 'Pie'], array_column($food['items'], 'title'), 'two sources take turns');

    // Liking soup: Food moves before News, its source goes first in the row.
    $soup = (int)$db->Value("SELECT id FROM items WHERE title = 'Soup'");
    $taste->Mark($soup, 'like');
    $keys = array_column($cat->Home()['rows'], 'key');
    ok(array_search('c-food', $keys) < array_search('c-news', $keys), 'liked category first: ' . implode(',', $keys));

    $steak = (int)$db->Value("SELECT id FROM items WHERE title = 'Steak'");
    $taste->Mark($steak, 'dislike');
    $food = array_values(array_filter($cat->Home()['rows'], fn($r) => $r['key'] === 'c-food'))[0];
    ok(!in_array('Steak', array_column($food['items'], 'title'), true), 'a disliked one leaves the rows');
    same('Steak', $cat->Item($steak)['title'], 'but can still be opened');

    $taste->Mark($soup, 'hide');
    same([], $cat->Search('soup'), 'hidden = gone from search too');
    $taste->Mark($soup, 'unhide');
    same(1, count($cat->Search('soup')), 'unhidden');

    // Hiding a category takes its row away; the category page still opens.
    $cat2 = new Catalog($db, $taste, false, ['news']);
    ok(!in_array('c-news', array_column($cat2->Home()['rows'], 'key'), true), 'hidden category: no row');
    same(['Headlines', 'Weather'], array_column($cat2->Category('news')['items'], 'title'), 'its page still works');
    same(['LIVE'], array_column($cat2->Category('news')['live'], 'title'), 'its live channels');
});

test('progress: continue watching, then done', function () {
    [$db] = stocked();
    $taste = new Taste($db);
    $cat = new Catalog($db, $taste);
    $bread = (int)$db->Value("SELECT id FROM items WHERE title = 'Bread'");
    $taste->Progress($bread, 300, 1200);
    $home = $cat->Home();
    same('continue', $home['rows'][0]['key'], 'continue watching first');
    same([$bread, 0.25], [$home['rows'][0]['items'][0]['id'], $home['rows'][0]['items'][0]['progress']], 'with how far');
    $taste->Progress($bread, 1190, 1200);
    ok($cat->Home()['rows'][0]['key'] !== 'continue', 'finished = not continued');
    same(['liked' => 0, 'hidden' => false, 'watched' => true, 'position' => 1190.0, 'length' => 1200.0], $taste->MarkOf($bread), 'mark');
    ok($taste->Known(), 'something to go on');
    $taste->Forget();
    ok(!$taste->Known(), 'forgotten');
});

test('favorites: picked categories lead', function () {
    [$db] = stocked();
    $taste = new Taste($db);
    $taste->SetFavorites(['science', 'nope', 'food']);
    same(['science', 'food'], $taste->Favorites(), 'unknown ones dropped');
    same(['food', 'science', 'news'], $taste->CategoryOrder(['news', 'food', 'science']), 'picked first; ties keep the given order');
    $keys = array_column((new Catalog($db, $taste))->Home()['rows'], 'key');
    ok(array_search('c-science', $keys) < array_search('c-news', $keys), 'science row before news');
});

test('the live guide groups live channels by category', function () {
    [$db] = stocked();
    $g = (new Catalog($db, new Taste($db)))->LiveGuide();
    same([['news', ['LIVE']]], array_map(fn($x) => [$x['slug'], array_column($x['items'], 'title')], $g['groups']), 'one group');
});

test('the guide folds a network\'s channels into one row, never different networks or mixes', function () {
    $ch = fn(string $name, string $cat = 'news', string $kind = 'live') => ['name' => $name, 'category' => $cat, 'kind' => $kind];
    $list = [$ch('CBS News', 'news', 'source'), $ch('Fox News'), $ch('CBS News Boston (720p)'), $ch('FOX 5 Atlanta'), $ch('CBS News 24/7 (720p)'),
        $ch('France 24 English (1080p)'), $ch('France 24 French'), $ch('Franceinfo'), $ch('Euronews English'), $ch('Euronews [Geo-blocked]'),
        $ch('CBS Sports HQ', 'sports'), $ch('CBS News mix', 'news', 'mix'), $ch('India News'), $ch('India Today'), $ch('Al Jazeera'), $ch('Al Arabiya')];
    $got = array_map(fn($g) => [$g['label'], array_map(fn($i) => $list[$i]['name'], $g['members'])], XeTube\Networks::Group($list));
    same([
        ['CBS News', ['CBS News', 'CBS News Boston (720p)', 'CBS News 24/7 (720p)']],
        ['France 24', ['France 24 English (1080p)', 'France 24 French']],
        ['Euronews', ['Euronews English', 'Euronews [Geo-blocked]']],
    ], $got, 'networks');
});

test('due sources: never read first, then the oldest', function () {
    $db = fresh();
    $s = new Sources($db);
    $a = $db->Exec("INSERT INTO sources (kind, name, config, created_at, refreshed_at) VALUES ('rss', 'a', '{}', 0, ?)", [time() - 5 * 3600]);
    $b = $db->Exec("INSERT INTO sources (kind, name, config, created_at) VALUES ('rss', 'b', '{}', 0)");
    $db->Exec("INSERT INTO sources (kind, name, config, created_at, refreshed_at) VALUES ('rss', 'c', '{}', 0, ?)", [time()]);
    $db->Exec("INSERT INTO sources (kind, name, config, created_at, enabled) VALUES ('rss', 'd', '{}', 0, 0)");
    same([$b, $a], $s->Due(), 'due');
    $db->SetSetting('refresh_hours', 6);
    same([$b], $s->Due(), 'a longer gap');
});

test('settings: adult needs the age confirmation; refresh from the list', function () {
    $db = fresh();
    $set = new Settings($db, new Taste($db));
    same(false, $set->All()['adult'], 'off at first');
    refused(fn() => $set->Save(['adult' => true]), '18');
    same(false, $set->Adult(), 'still off');
    same(true, $set->Save(['adult' => true, 'confirm_age' => true])['adult'], 'on with the confirmation');
    same(false, $set->Save(['adult' => false])['adult'], 'off again without asking');
    refused(fn() => $set->Save(['refresh_hours' => 2]));
    same(6, $set->Save(['refresh_hours' => 6])['refreshHours'], 'from the list');
    same(['news'], $set->Save(['hidden_categories' => ['news', 'nope']])['hiddenCategories'], 'unknown categories dropped');
    same(true, $set->Save(['onboarded' => true, 'favorites' => ['music']])['onboarded'], 'onboarded');
    same(['music'], $set->All()['favorites'], 'favorites');
});

// region TV

test('durations: clock text, words, ISO, and an MP4 file\'s own length', function () use ($tmp) {
    same(1233, Duration::Parse('20:33'), 'm:ss');
    same(4646, Duration::Parse('1:17:26'), 'h:mm:ss');
    same(5100, Duration::Parse('85 min'), 'minutes');
    same(3720, Duration::Parse('PT1H2M'), 'ISO');
    same(3118, Duration::Parse('3117.52'), 'seconds');
    same(0, Duration::Parse('soon'), 'nothing');
    $box = fn(string $type, string $body) => pack('N', 8 + strlen($body)) . $type . $body;
    $mvhd = $box('mvhd', "\0\0\0\0" . pack('NNNN', 0, 0, 1000, 125500) . str_repeat("\0", 80));
    file_put_contents("$tmp/clip.mp4", $box('ftyp', 'isom') . $box('free', str_repeat('x', 40)) . $box('moov', $mvhd));
    same(126, Duration::Mp4("$tmp/clip.mp4"), 'mvhd');
    file_put_contents("$tmp/bad.mp4", 'not a movie');
    same(0, Duration::Mp4("$tmp/bad.mp4"), 'not an mp4');
});

test('youtube: lengths from the Videos tab go on the feed\'s videos, and its other videos join', function () use (&$web) {
    $db = fresh();
    $s = new Sources($db);
    $lock = fn($id, $len, $title) => ['lockupViewModel' => ['contentId' => $id, 'contentType' => 'LOCKUP_CONTENT_TYPE_VIDEO',
        'contentImage' => ['thumbnailViewModel' => ['overlays' => [['thumbnailBadgeViewModel' => ['text' => $len]]]]],
        'metadata' => ['lockupMetadataViewModel' => ['title' => ['content' => $title]]]]];
    $data = ['contents' => [$lock('cook0000001', '12:30', 'Bread'), $lock('cook0000009', '1:02:03', 'Roast dinner'), $lock('cook0000008', 'LIVE', 'A stream')]];
    $web = [
        'https://www.youtube.com/feeds/videos.xml?channel_id=' . CH_COOK => ytFeed('Cooks', [['cook0000001', 'Bread'], ['cook0000002', 'Soup']]),
        'https://www.youtube.com/channel/' . CH_COOK . '/videos' => '<script>var ytInitialData = ' . json_encode($data) . ';</script>',
    ];
    $src = $s->Add('youtube', CH_COOK, ['category' => 'food']);
    $s->Refresh($src['id']);
    same(['cook0000001' => 750, 'cook0000002' => 0, 'cook0000009' => 3723], array_column($db->All('SELECT ext_id, duration FROM items ORDER BY ord'), 'duration', 'ext_id'),
        'lengths, then the page\'s other videos (not the one without a length)');
    unset($web['https://www.youtube.com/channel/' . CH_COOK . '/videos']);
    $s->Refresh($src['id']);
    same(750, (int)$db->Value("SELECT duration FROM items WHERE ext_id = 'cook0000001'"), 'a read without the page keeps the length');
    $web['https://www.youtube.com/results?search_query=bread'] = '<script>var ytInitialData = ' . json_encode(['x' => [['channelRenderer' => ['channelId' => CH_COOK,
        'title' => ['simpleText' => 'Cooks'], 'subscriberCountText' => ['simpleText' => '@cooks'], 'videoCountText' => ['simpleText' => '1M subscribers'],
        'descriptionSnippet' => ['runs' => [['text' => 'We '], ['text' => 'bake']]]]]]]) . ';</script>';
    same([['channel' => CH_COOK, 'name' => 'Cooks', 'handle' => '@cooks', 'subscribers' => '1M subscribers', 'about' => 'We bake', 'thumb' => '']], YouTube::SearchChannels('bread'), 'channel search');
});

/** A database with sources whose videos have lengths, and a TV at a fixed time (a quarter past ten). */
function tvStocked(bool $pools = false): array
{
    $db = fresh();
    // The lineup's theme channels only where a test is about them (they'd take numbers among these few sources).
    if (!$pools)
        $db->SetSetting('pools_offered', array_keys(Lineup::POOLS));
    $s = new Sources($db);
    $mk = function (string $name, string $category, array $items, bool $adult = false, string $kind = 'rss') use ($db, $s) {
        $id = $db->Exec('INSERT INTO sources (kind, name, config, category, adult, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$kind, $name, json_encode(['url' => "https://$name.example/feed"]), $category, $adult ? 1 : 0, time()]);
        $s->Store($s->Get($id), array_map(fn($it, $i) => $it + ['ext_id' => "$name-$i", 'type' => 'video', 'description' => '', 'thumb' => '',
            'play' => ['kind' => 'file', 'url' => "https://$name.example/$i.mp4"], 'published' => 1_700_000_000 - $i * 3600,
            'labels' => [], 'tags' => '', 'adult' => false], $items, array_keys($items)));
        return $id;
    };
    $ids = [
        'films' => $mk('films', 'movies', [['title' => 'Film A', 'duration' => 5400], ['title' => 'Film B', 'duration' => 4980], ['title' => 'Too long', 'duration' => 5 * 3600]]),
        'news' => $mk('news', 'news', [['title' => 'Clip 1', 'duration' => 150], ['title' => 'Clip 2', 'duration' => 200], ['title' => 'Show', 'duration' => 1700],
            ['title' => 'On now', 'type' => 'live', 'ext_id' => 'live', 'duration' => 0]], false, 'youtube'),
        'cook' => $mk('cook', 'food', [['title' => 'Bread', 'duration' => 1300], ['title' => 'Soup', 'duration' => 0], ['title' => 'Pie', 'duration' => 1500]]),
        'adult' => $mk('grownup', 'adult', [['title' => 'Grown-up film', 'duration' => 3000]], true),
    ];
    $db->Exec("UPDATE sources SET config = ? WHERE id = ?", [json_encode(['channel' => 'UCx', 'live' => true]), $ids['news']]);
    $now = 1_800_000_000 - 1_800_000_000 % 3600 + 900;
    $tv = fn(bool $adult = false, int $at = 0) => new Tv($db, new Catalog($db, new Taste($db), $adult), $adult, $at ?: $now);
    $tv()->Sync();
    return [$db, $ids, $tv, $now];
}

test('tv: a channel per source, numbered from 2 by category; adult ones only while it\'s on', function () {
    [$db, $ids, $tv] = tvStocked();
    $t = $tv();
    $t->Sync();
    same(['news' => 2, 'films' => 3, 'cook' => 4, 'grownup' => 5], array_column($db->All('SELECT c.number, s.name FROM channels c JOIN sources s ON s.id = c.source_id'), 'number', 'name'),
        'news, movies, food, then the rest');
    same([2, 3, 4], array_column($t->All(), 'number'), 'the adult one is left out');
    same([2, 3, 4, 5], array_column($tv(true)->All(), 'number'), 'shown while adult is on');
    $t->Sync();
    same(4, (int)$db->Value('SELECT COUNT(*) FROM channels'), 'once each');
    $t->Remove($db->Value('SELECT id FROM channels WHERE number = 4'));
    $t->Sync();
    same(0, (int)$db->Value('SELECT enabled FROM channels WHERE number = 4'), 'a source\'s channel taken off stays off');
    refused(fn() => $t->Tune(4), 'no channel');
});

test('tv: the schedule starts on the half hour, slots include room for ads, reruns come round least recently aired', function () {
    [$db, $ids, $tv, $now] = tvStocked();
    $db->SetSetting('tv_hours', 6);
    $t = $tv();
    $g = $t->Guide(null, 6);
    $films = array_values(array_filter($g['channels'], fn($c) => $c['name'] === 'films'))[0];
    same($now - 900, $films['slots'][0]['startsAt'], 'starts on the last half hour');
    // 5400 s + 4 min an hour of ads = 5760 s → 6000 (the 5-minute grid).
    same([['Film A', 6000], ['Film B', 5400], ['Film A', 6000], ['Film B', 5400]],
        array_map(fn($sl) => [$sl['title'], $sl['endsAt'] - $sl['startsAt']], array_slice($films['slots'], 0, 4)), 'too long left out; turns');
    same(5400, $films['slots'][0]['length'], 'its own length');
    foreach ($films['slots'] as $i => $sl)
        if ($i > 0)
            same($films['slots'][$i - 1]['endsAt'], $sl['startsAt'], 'back to back');
    $cook = array_values(array_filter($g['channels'], fn($c) => $c['name'] === 'cook'))[0];
    same(1500, $cook['slots'][1]['length'], 'an unknown length is guessed from the channel\'s others (the middle one)');
    $before = (int)$db->Value('SELECT COUNT(*) FROM schedule');
    $tv(false, $now + 600)->Plan();
    same($before, (int)$db->Value('SELECT COUNT(*) FROM schedule'), 'more than half the horizon left: nothing added');
    $tv(false, $now + 4 * 3600)->Plan();
    ok((int)$db->Value('SELECT MAX(ends_at) FROM schedule WHERE channel_id = ?', [$films['id']]) >= $now + 10 * 3600, 'topped up to the horizon from where it ended');
    $db->SetSetting('tv_ads', 0);
    same(120, $tv()->Slot(120), 'no ads: a short one to the minute');
    same(1200, $tv()->Slot(1000), 'a programme to the grid');
    same(5400, $tv()->Slot(5400), 'exactly on the grid');
});

test('tv: short videos run on the minute, a programme after them waits for the grid', function () {
    [$db, $ids, $tv, $now] = tvStocked();
    $g = $tv()->Guide();
    $news = array_values(array_filter($g['channels'], fn($c) => $c['name'] === 'news'))[0];
    same('On now', $news['live']['title'], 'the live stream is on');
    $slots = $db->All('SELECT i.title, sc.starts_at, sc.ends_at FROM schedule sc JOIN items i ON i.id = sc.item_id WHERE sc.channel_id = ? ORDER BY sc.starts_at LIMIT 3', [$news['id']]);
    same(['Clip 1', 180], [$slots[0]['title'], $slots[0]['ends_at'] - $slots[0]['starts_at']], 'to the minute (150 s + 30 s of ads)');
    same('Clip 2', $slots[1]['title'], 'then the next clip');
    ok($slots[1]['ends_at'] - $slots[1]['starts_at'] >= 240 && $slots[1]['ends_at'] - $slots[1]['starts_at'] < 240 + 300, 'its 4 minutes and the gap to the grid');
    same('Show', $slots[2]['title'], 'then the show');
    same(0, $slots[2]['starts_at'] % 300, 'on the grid');
    same($slots[1]['ends_at'], $slots[2]['starts_at'], 'the clip before it takes the gap');
});

test('tv: tuning in gives what is on and where, hidden things never come on, mixes and numbers', function () use (&$web) {
    [$db, $ids, $tv, $now] = tvStocked();
    $t = $tv();
    $films = (int)$db->Value('SELECT number FROM channels WHERE source_id = ?', [$ids['films']]);
    $d = $t->Tune($films);
    same('Film A', $d['now']['title'], 'on now');
    same($now - 900, $d['now']['startsAt'], 'started a quarter of an hour ago');
    same(['kind' => 'file', 'url' => 'https://films.example/0.mp4'], $d['now']['play'], 'how to play it');
    same('Film B', $d['next'][0]['title'], 'next');
    same('absorb', $d['mode'], 'ads run into the break by default');
    same(2, $tv()->Tune(2)['channel']['number'], 'the live one');
    ok($tv()->Tune(2)['live'] !== null, 'shows its stream');

    // Hidden after it was planned: its slots show as a break, and new ones never have it.
    $b = (int)$db->Value("SELECT id FROM items WHERE title = 'Film B'");
    (new Taste($db))->Mark($b, 'hide');
    ok(!in_array('Film B', array_column($tv()->Tune($films)['next'], 'title'), true), 'a hidden one is not shown');
    $tv()->Rebuild();
    $tv()->Plan();
    same(0, (int)$db->Value('SELECT COUNT(*) FROM schedule WHERE item_id = ? AND starts_at > ?', [$b, $now]), 'nor planned');

    // A mix: a category and words.
    $mix = $t->Create(['name' => 'Bakery', 'categories' => ['food'], 'words' => ['bread', 'pie', 'pie'], 'order' => 'newest'], 'agent');
    same(['sources' => [], 'categories' => ['food'], 'words' => ['bread', 'pie'], 'order' => 'newest'], $mix['rules'], 'rules cleaned');
    same('agent', $mix['madeBy'], 'who made it');
    $titles = array_unique(array_column($tv()->Tune($mix['number'])['next'], 'title'));
    sort($titles);
    same(['Bread', 'Pie'], $titles, 'only what the words say');
    refused(fn() => $t->Create(['name' => 'Empty']), 'Say what');
    refused(fn() => $t->Create(['name' => 'X', 'sources' => [9999]]), 'no source');
    refused(fn() => $t->Create(['name' => 'X', 'words' => ['a'], 'number' => $films]), 'taken');

    // Numbers swap; a mix's rules start its schedule again.
    $t->Update($mix['id'], ['number' => $films]);
    same($films, $t->Get($mix['id'])['number'], 'moved');
    same($mix['number'], (int)$db->Value('SELECT number FROM channels WHERE source_id = ?', [$ids['films']]), 'the other took the old number');
    $t->Update($mix['id'], ['words' => ['soup']]);
    same(0, (int)$db->Value('SELECT COUNT(*) FROM schedule WHERE channel_id = ? AND starts_at > ?', [$mix['id'], $now]), 'its future slots went');
    $t->Remove($mix['id']);
    same(null, $t->Get($mix['id']), 'a mix is removed');

    // The adult channel: only with adult on, and its slots never show otherwise.
    $adultNo = (int)$db->Value('SELECT number FROM channels WHERE source_id = ?', [$ids['adult']]);
    refused(fn() => $tv()->Tune($adultNo));
    same('Grown-up film', $tv(true)->Tune($adultNo)['now']['title'], 'with adult on');
    $mixAll = $tv(true)->Create(['name' => 'Films', 'words' => ['film']]);
    $tv(true)->Plan();
    ok(!in_array('Grown-up film', array_column($tv()->Tune($mixAll['number'])['next'], 'title'), true), 'planned while on, not shown once off');
});

test('tv: an Archive film plays from its MP4 (looked up once) and its length is corrected', function () use (&$web, &$asked) {
    [$db, $ids, $tv, $now] = tvStocked();
    $db->Exec("UPDATE sources SET kind = 'archive' WHERE id = ?", [$ids['films']]);
    $db->Exec("UPDATE items SET ext_id = 'film_a', play = ? WHERE title = 'Film A'", [json_encode(['kind' => 'iframe', 'url' => 'https://archive.org/embed/film_a'])]);
    $web = ['https://archive.org/metadata/film_a/files' => json_encode(['result' => [
        ['name' => 'film_a.ogv', 'format' => 'Ogg Video', 'length' => '5390'],
        ['name' => 'film_a_512kb.mp4', 'format' => '512Kb MPEG4', 'length' => '5390.1'],
        ['name' => 'film a.mp4', 'format' => 'h.264', 'length' => '5391.4']]])];
    $asked = [];
    $films = (int)$db->Value('SELECT number FROM channels WHERE source_id = ?', [$ids['films']]);
    $d = $tv()->Tune($films);
    same(['kind' => 'file', 'url' => 'https://archive.org/download/film_a/film%20a.mp4', 'fallback' => ['kind' => 'iframe', 'url' => 'https://archive.org/embed/film_a']], $d['now']['play'], 'the h.264 file');
    same(5391, (int)$db->Value("SELECT duration FROM items WHERE ext_id = 'film_a'"), 'its real length');
    $tv()->Tune($films);
    same(1, count(array_filter($asked, fn($u) => str_contains($u, 'film_a/files'))), 'asked once');
});

test('tv: a YouTube video that can\'t play here is checked ahead, taken out, and the channel carries on', function () use (&$web, &$asked) {
    [$db, $ids, $tv, $now] = tvStocked();
    $db->Exec("UPDATE sources SET kind = 'youtube' WHERE id = ?", [$ids['films']]);
    foreach (['Film A' => 'blockedAAA1', 'Film B' => 'playsBBBB2'] as $title => $vid)
        $db->Exec('UPDATE items SET play = ? WHERE title = ?', [json_encode(['kind' => 'youtube', 'id' => $vid]), $title]);
    $web = ['https://www.youtube.com/oembed?format=json&url=https%3A%2F%2Fwww.youtube.com%2Fwatch%3Fv%3DplaysBBBB2' => '{"title":"Film B"}',
        'https://www.youtube.com/oembed?format=json&url=https%3A%2F%2Fwww.youtube.com%2Fwatch%3Fv%3DblockedAAA1' => [401, 'Unauthorized']];
    $asked = [];
    $films = (int)$db->Value('SELECT number FROM channels WHERE source_id = ?', [$ids['films']]);
    $d = $tv()->Tune($films);
    same('Film B', $d['now']['title'], 'the one that plays is on instead');
    same($now - 900, $d['now']['startsAt'], 'from where the other was, so it joins in progress');
    same(0, (int)$db->Value("SELECT embed FROM items WHERE title = 'Film A'"), 'marked');
    same(1, (int)$db->Value("SELECT embed FROM items WHERE title = 'Film B'"), 'and the good one too');
    same(0, (int)$db->Value("SELECT COUNT(*) FROM schedule sc JOIN items i ON i.id = sc.item_id WHERE i.title = 'Film A'"), 'never planned again');
    $n = count($asked);
    $tv()->Tune($films);
    same($n, count($asked), 'each video is asked about once');

    // The player found one (a region lock oEmbed doesn't know about): the same.
    $bread = (int)$db->Value("SELECT id FROM items WHERE title = 'Bread'");
    $cook = (int)$db->Value('SELECT id FROM channels WHERE source_id = ?', [$ids['cook']]);
    $tv()->Plan();
    $at = (int)$db->Value('SELECT MIN(starts_at) FROM schedule WHERE item_id = ? AND ends_at > ?', [$bread, $now]);
    $tv()->Unplayable($bread);
    same(0, (int)$db->Value('SELECT COUNT(*) FROM schedule WHERE item_id = ?  AND ends_at > ?', [$bread, $now]), 'off the schedule');
    same(1, (int)$db->Value('SELECT COUNT(*) FROM schedule WHERE channel_id = ? AND starts_at = ?', [$cook, $at]), 'something else in its place');
    same(0, (int)$db->Value('SELECT COUNT(*) FROM schedule a JOIN schedule b ON a.channel_id = b.channel_id AND a.id < b.id AND a.starts_at < b.ends_at AND b.starts_at < a.ends_at WHERE a.channel_id = ?', [$cook]), 'no overlaps');

    // A source whose owner refuses every app (YouTube's error 152): after three, all of it comes off; one that played keeps it on.
    $news = (int)$db->Value('SELECT id FROM channels WHERE source_id = ?', [$ids['news']]);
    $clips = array_map('intval', array_column($db->All("SELECT id FROM items WHERE source_id = ? AND type = 'video' ORDER BY id", [$ids['news']]), 'id'));
    $tv()->Unplayable($clips[0]);
    $tv()->Unplayable($clips[1]);
    ok((int)$db->Value('SELECT COUNT(*) FROM schedule WHERE channel_id = ? AND ends_at > ?', [$news, $now]) > 0, 'two refused: the rest stays');
    $tv()->Unplayable($clips[2]);
    same(0, (int)$db->Value('SELECT COUNT(*) FROM schedule WHERE channel_id = ? AND ends_at > ?', [$news, $now]), 'three, none played: the source is off the TV');
    $tv()->Played($clips[2]);
    $tv()->Plan();
    ok((int)$db->Value('SELECT COUNT(*) FROM schedule WHERE channel_id = ? AND ends_at > ?', [$news, $now]) > 0, 'once one played here, the source is back (refused videos stay out)');
});

// The pages built once, into the temp folder: never the repository's own build/, which a fresh checkout (CI) doesn't have.
function builtPages(): string
{
    global $tmp;
    static $built = null;
    if ($built === null)
    {
        $built = "$tmp/build";
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../vendor/bin/phpxe') . ' build ' . escapeshellarg(__DIR__ . '/../pages') . ' '
            . escapeshellarg($built) . ' --config=' . escapeshellarg(__DIR__ . '/../phpxe.json') . ' --format=php 2>&1', $out, $code);
        if ($code !== 0)
            throw new RuntimeException('phpxe build failed: ' . implode("\n", $out));
    }
    return $built;
}

// The page's views are phpxe pages (pages/view/) built from components/: each one drawn from real data, so a missing
// variable or a broken component fails here, not in the browser.
function views(Db $db, bool $adult = false, int $now = 0, bool $tvmaze = true): Views
{
    $built = builtPages();
    $taste = new Taste($db);
    $settings = new Settings($db, $taste);
    if ($adult)
        $settings->Save(['adult' => true, 'confirm_age' => true]);
    $catalog = fn() => new Catalog($db, $taste, $settings->Adult(), $settings->HiddenCategories());
    if ($tvmaze === false)
        $settings->Save(['tvmaze' => false]);
    return new Views($built, $catalog, fn() => new Tv($db, $catalog(), $settings->Adult(), $now ?: null), new Sources($db), $settings, false, 'America/New_York', $now ?: null, new Shows($db));
}

test('views: every view draws from real data, escaped, with times in the person\'s zone', function () {
    [$db, $ids, $tv, $now] = tvStocked();
    $db->Exec("UPDATE items SET title = 'Bread <b>&</b> \"butter\"', thumb = 'https://img.example/a''b (1).jpg' WHERE title = 'Bread'");
    $v = views($db, false, $now);
    $films = (int)$db->Value('SELECT number FROM channels WHERE source_id = ?', [$ids['films']]);
    $bread = (int)$db->Value("SELECT id FROM items WHERE title LIKE 'Bread%'");
    $mix = $tv()->Create(['name' => 'Bakery', 'words' => ['bread']]);
    $html = [];
    foreach (['home', 'categories', 'category/food', 'category/food?page=1', 'live', "source/{$ids['cook']}", 'search?q=bread', "watch/$bread", "actions/$bread",
        'guide', "tv/$films", 'tv/2', 'channels', 'channel-form', "channel-form/{$mix['id']}", 'sources', "source-row/{$ids['cook']}", 'settings', 'onboarding'] as $view)
    {
        [$path, $query] = array_pad(explode('?', $view, 2), 2, '');
        parse_str($query, $q);
        $html[$view] = $v->Draw($path, $q);
        ok(trim($html[$view]) !== '' || $view === 'category/food?page=1', "$view draws");
    }
    ok(str_contains($html['search?q=bread'], 'Bread &lt;b&gt;&amp;&lt;/b&gt; &quot;butter&quot;'), 'titles escaped');
    ok(!str_contains($html['home'], "a'b (1)"), 'a picture address can\'t break out of the style attribute');
    ok(str_contains($html['guide'], 'Film A') && str_contains($html['guide'], 'style="left:'), 'the guide places its slots');
    ok((bool)preg_match('~data-watch="#/watch/\d+"~', $html['guide']), 'a programme in the guide can be watched on demand');
    $start = (new DateTimeImmutable('@' . ($now - 900)))->setTimezone(new DateTimeZone('America/New_York'))->format('g:i A');
    ok(str_contains($html["tv/$films"], $start), "times in the person's zone ($start)");
    ok(str_contains($html["tv/$films"], 'data-tune="{'), 'the tune data rides along');
    ok(str_contains($html["watch/$bread"], 'data-player-item="{'), 'and how to play it');
    ok(str_contains($html['channels'], 'Bakery') && str_contains($html['channels'], '“bread”'), 'a mix and what it shows');
    ok(str_contains($html["channel-form/{$mix['id']}"], 'Edit Bakery'), 'the form for a channel');
    refused(fn() => $v->Draw('category/adult', []), 'no such category');
    ok(!str_contains($html['sources'], 'grownup') && str_contains(views($db, true, $now)->Draw('sources', []), 'grownup'), 'adult sources only while it\'s on');
    refused(fn() => $v->Draw('nothing', []), 'No such thing');
});

test('settings: TV hours, ads and mode from their lists', function () {
    $db = fresh();
    $set = new Settings($db, new Taste($db));
    same(24, $set->All()['tvHours'], 'a day by default');
    refused(fn() => $set->Save(['tv_hours' => 5]));
    refused(fn() => $set->Save(['tv_ads' => 3]));
    refused(fn() => $set->Save(['tv_mode' => 'skip']));
    $all = $set->Save(['tv_hours' => 48, 'tv_ads' => 8, 'tv_mode' => 'strict']);
    same([48, 8, 'strict'], [$all['tvHours'], $all['tvAds'], $all['tvMode']], 'saved');
});

// endregion

// region the assistant

/** A stand-in for xe-agent: answers from a script, keeps what it was asked. */
final class FakeAgent
{
    public array $asked = [];

    public function __construct(public array $answers, public string $status = 'allowed')
    {
    }

    public function Status(): string
    {
        return $this->status;
    }

    public function Check(): array
    {
        return ['status' => $this->status];
    }

    public function Ask(string $task, string|array $prompt, array $opts = []): array
    {
        $this->asked[] = ['task' => $task, 'messages' => $prompt, 'opts' => $opts];
        $a = array_shift($this->answers) ?? ['reply' => 'Nothing more.', 'actions' => []];
        return is_array($a) && isset($a['stop']) ? $a : ['text' => json_encode($a), 'data' => $a, 'stop' => 'end', 'effort' => 'medium', 'agent' => 'Test agent', 'cost_usd' => 0.01];
    }
}

/** An action with every field (the format requires them all), $f over the blanks. */
function act(array $f): array
{
    return $f + ['id' => 0, 'query' => '', 'kind' => '', 'input' => '', 'name' => '', 'number' => 0, 'category' => '', 'live' => false,
        'enabled' => '', 'sources' => [], 'categories' => [], 'words' => [], 'order' => '', 'reason' => ''];
}

test('assistant: looks things up first, then proposes; changes wait to be applied', function () use (&$web) {
    [$db, $ids, $tv] = tvStocked();
    $web = [
        'https://www.youtube.com/results?search_query=baking' => '<script>var ytInitialData = ' . json_encode(['x' => [
            ['channelRenderer' => ['channelId' => CH_COOK, 'title' => ['simpleText' => 'Bakers'], 'subscriberCountText' => ['simpleText' => '@bakers'], 'videoCountText' => ['simpleText' => '2M subscribers']]],
            ['channelRenderer' => ['channelId' => CH_NEWS, 'title' => ['simpleText' => 'XXX bakes'], 'videoCountText' => ['simpleText' => '1 subscriber']]],
        ]]) . ';</script>',
    ];
    $agent = new FakeAgent([
        ['reply' => 'Let me look.', 'actions' => [act(['type' => 'search_youtube', 'query' => 'baking']), act(['type' => 'look_at_source', 'id' => $ids['cook']]), act(['type' => 'look_at_source', 'id' => $ids['adult']])]],
        ['reply' => 'Bakers is official. I also made a channel.', 'actions' => [
            act(['type' => 'add_source', 'kind' => 'youtube', 'input' => CH_COOK, 'name' => 'Bakers', 'category' => 'food', 'reason' => 'More baking']),
            act(['type' => 'create_channel', 'name' => 'Bake Off', 'categories' => ['food', 'adult'], 'words' => ['bread'], 'order' => 'newest']),
            act(['type' => 'add_source', 'kind' => 'folder', 'input' => '/etc']),
            act(['type' => 'update_channel', 'id' => 99999, 'name' => 'Nope']),
            act(['type' => 'add_source', 'kind' => 'archive', 'input' => 'x', 'category' => 'adult']),
        ]],
    ]);
    $as = new Assistant(fn() => $agent, $db, new Sources($db), $tv(), false);
    same(['running' => true, 'status' => 'allowed', 'message' => ''], $as->State(), 'ready');
    $r = $as->Ask('find me baking channels', [['ask' => 'hi', 'reply' => 'Hello']]);
    same(2, count($agent->asked), 'looked up, then answered');
    same('Bakers is official. I also made a channel.', $r['reply'], 'the last reply');
    same(['YouTube channels for “baking”', 'What cook offers'], $r['looked'], 'what it looked up (not the adult source)');
    $first = $agent->asked[0];
    same('tv-assistant', $first['task'], 'its task');
    ok(isset($first['opts']['schema'], $first['opts']['system']), 'a set format and instructions');
    same(['user', 'assistant', 'user'], array_column($first['messages'], 'role'), 'the earlier turn, then the state + the question');
    $state = $first['messages'][2]['content'];
    ok(str_contains($state, '"cook"') && !str_contains($state, 'grownup'), 'sources it sees, no adult one');
    $results = $agent->asked[1]['messages'][4]['content'];
    ok(str_contains($results, 'Bakers') && !str_contains($results, 'XXX'), 'search results without adult ones');
    ok(str_contains($results, 'Bread'), 'what the source offers');
    same(['add_source', 'create_channel', 'add_source'], array_column($r['proposals'], 'type'), 'only actions that can be done');
    same(['food'], $r['proposals'][1]['categories'], 'adult category dropped');
    same('', $r['proposals'][2]['category'], 'never adult');
    same('Add YouTube channel or playlist: Bakers (Food & Cooking)', $r['proposals'][0]['summary'], 'what the person reads');
    same(0, (int)$db->Value("SELECT COUNT(*) FROM channels WHERE name = 'Bake Off'"), 'nothing changed yet');

    $out = $as->Apply($r['proposals'][1]);
    same('agent', $out['channel']['madeBy'], 'made by the assistant');
    ok(str_contains($out['message'], 'Bake Off'), $out['message']);
    refused(fn() => $as->Apply(['type' => 'search_youtube', 'query' => 'x']), 'can\'t be made');
    refused(fn() => $as->Apply(act(['type' => 'remove_source', 'id' => $ids['adult']])), 'can\'t be made');
    $as->Apply(act(['type' => 'update_source', 'id' => $ids['news'], 'enabled' => 'off', 'category' => 'adult']));
    same([0, 'news', 0], array_values($db->One('SELECT enabled, category, adult FROM sources WHERE id = ?', [$ids['news']])), 'switched off, never made adult');
    $as->Apply(act(['type' => 'remove_channel', 'id' => $out['channel']['id']]));
    same(0, (int)$db->Value("SELECT COUNT(*) FROM channels WHERE name = 'Bake Off'"), 'removed');
});

test('assistant: stops looking after the last step; refusals, cut-off answers and xe-agent errors', function () {
    [$db, $ids, $tv] = tvStocked();
    $look = ['reply' => 'Looking', 'actions' => [act(['type' => 'look_at_source', 'id' => $ids['cook']])]];
    $agent = new FakeAgent([$look, $look, $look, $look, $look]);
    $as = new Assistant(fn() => $agent, $db, new Sources($db), $tv(), false);
    $r = $as->Ask('keep looking');
    same(Assistant::MAX_STEPS, count($agent->asked), 'no more than the steps');
    ok(str_contains(end($agent->asked[Assistant::MAX_STEPS - 1]['messages'])['content'], 'no more look-ups'), 'told to answer');
    same(0.04, $r['cost_usd'], 'cost added up');

    $as = new Assistant(fn() => new FakeAgent([['stop' => 'refusal', 'text' => '']]), $db, new Sources($db), $tv(), false);
    try { $as->Ask('x'); ok(false, 'refused'); } catch (AiError $e) { ok(str_contains($e->getMessage(), 'wouldn\'t'), $e->getMessage()); }
    $as = new Assistant(fn() => new FakeAgent([['stop' => 'max_tokens', 'text' => '{"rep']]), $db, new Sources($db), $tv(), false);
    try { $as->Ask('x'); ok(false, 'cut'); } catch (AiError $e) { same(502, $e->status, 'cut short'); }
    $as = new Assistant(fn() => null, $db, new Sources($db), $tv(), false);
    same(false, $as->State()['running'], 'xe-agent not running');
    try { $as->Ask('x'); ok(false, 'no agent'); } catch (AiError $e) { same(503, $e->status, 'needs xe-agent'); }
    $as = new Assistant(fn() => new FakeAgent([], 'pending'), $db, new Sources($db), $tv(), false);
    ok(str_contains($as->State()['message'], 'Allow xe-tube'), 'waiting to be allowed');
    $boom = new class {
        public function Status(): string { return 'allowed'; }
        public function Check(): array { return ['status' => 'allowed']; }
        public function Ask(string $t, string|array $p, array $o = []): array { throw new \XeAgent\Client\XeAgentError('rejected', 'No.'); }
    };
    $as = new Assistant(fn() => $boom, $db, new Sources($db), $tv(), false);
    try { $as->Ask('x'); ok(false, 'rejected'); } catch (AiError $e) { same([403, 'rejected'], [$e->status, $e->type], 'the person said no'); }
    try { (new Assistant(fn() => null, $db, new Sources($db), $tv(), false))->Ask('  '); ok(false, 'empty'); } catch (AiError $e) { same(422, $e->status, 'nothing asked'); }
});

test('assistant: every field of the format is required', function () {
    $walk = function (array $s, string $at) use (&$walk) {
        if (($s['type'] ?? '') === 'object')
        {
            same(array_keys($s['properties']), $s['required'], "$at: all required");
            same(false, $s['additionalProperties'], "$at: closed");
            foreach ($s['properties'] as $k => $p)
                $walk($p, "$at.$k");
        }
        if (($s['type'] ?? '') === 'array')
            $walk($s['items'], $at . '[]');
    };
    $walk(Assistant::Schema(), 'answer');
});

// endregion

test('sources: start over = only the default lineup, no channels or mixes, settings kept', function () {
    [$db, $s] = stocked();
    $db->Exec("INSERT INTO channels (number, name, kind, rules, made_by, created_at) VALUES (90, 'My mix', 'mix', '{}', 'person', 0)");
    $db->SetSetting('removed_builtins', ['x']);
    $db->SetSetting('tv_hours', 9);
    same(count(Lineup::DEFAULTS), $s->StartOver(), 'the defaults added');
    same(count(Lineup::DEFAULTS), (int)$db->Value('SELECT COUNT(*) FROM sources WHERE builtin IS NOT NULL'), 'only them');
    same(0, (int)$db->Value('SELECT COUNT(*) FROM sources WHERE builtin IS NULL'), 'none of mine');
    same([0, 0], [(int)$db->Value('SELECT COUNT(*) FROM items'), (int)$db->Value('SELECT COUNT(*) FROM channels')], 'no videos or channels left');
    same(9, (int)$db->Setting('tv_hours'), 'settings stay');
    $s->InstallLineup();
    same(count(Lineup::DEFAULTS), (int)$db->Value('SELECT COUNT(*) FROM sources'), 'the next start adds nothing more');
});

test('tv: a big playlist adds no channels by itself; picked streams do, shown live in the guide, removable', function () use (&$web) {
    [$db, $ids, $tv, $now] = tvStocked();
    $big = "#EXTM3U\n";
    for ($i = 0; $i < Tv::LIVE_AUTO + 5; $i++)
        $big .= "#EXTINF:-1 group-title=\"" . ($i % 2 ? 'Sports' : 'News') . "\",Stream $i\nhttps://tv.example/$i.m3u8\n";
    $big .= "#EXTINF:-1 group-title=\"XXX\",Late\nhttps://tv.example/x.m3u8\n";
    $small = "#EXTM3U\n#EXTINF:-1 group-title=\"Music\",Radio One\nhttps://tv.example/r.m3u8\n";
    $web = ['https://tv.example/big.m3u' => $big, 'https://tv.example/small.m3u' => $small];
    $s = new Sources($db);
    $bigId = $s->Add('m3u', 'https://tv.example/big.m3u')['id'];
    $s->Refresh($bigId);
    $s->Refresh($s->Add('m3u', 'https://tv.example/small.m3u')['id']);
    $db->Exec("INSERT INTO channels (number, name, kind, source_id, rules, made_by, created_at) VALUES (500, 'Stream 0', 'live', ?, ?, 'auto', 0)",
        [$bigId, json_encode(['ext' => 'https://tv.example/0.m3u8'])]);
    $t = $tv();
    $t->Sync();
    same(0, (int)$db->Value("SELECT COUNT(*) FROM channels WHERE source_id = ?", [$bigId]), 'none by itself (and the old automatic ones go)');
    same(1, (int)$db->Value("SELECT COUNT(*) FROM channels c JOIN sources s ON s.id = c.source_id WHERE s.name LIKE '%small%' OR c.name = 'Radio One'"), 'a small one: every stream');
    $choices = $t->LiveChoices();
    same(Tv::LIVE_AUTO + 5, count($choices), 'every stream of the big list, none adult');
    $pick = array_column(array_slice($choices, 0, 3), 'id');
    same(3, $t->AddLive([...$pick, ...$pick]), 'three added, once each');
    same(Tv::LIVE_AUTO + 2, count($t->LiveChoices()), 'no longer offered');
    $late = (int)$db->Value("SELECT id FROM items WHERE title = 'Late'");
    same(0, $t->AddLive([$late]), 'adult stays off while adult is off');
    $t->Sync();
    same(3, (int)$db->Value("SELECT COUNT(*) FROM channels WHERE source_id = ?", [$bigId]), 'picked ones stay');
    $g = $t->Guide();
    $mine = array_values(array_filter($g['channels'], fn($c) => $c['sourceId'] === $bigId));
    same(3, count($mine), 'in the guide');
    ok(str_starts_with($mine[0]['live']['title'], 'Stream'), 'each showing its own stream');
    same(count(array_unique(array_map(fn($c) => $c['live']['id'], $mine))), 3, 'not the same one');
    $t->Remove($mine[0]['id']);
    same(2, (int)$db->Value("SELECT COUNT(*) FROM channels WHERE source_id = ?", [$bigId]), 'a picked stream can be removed');
    refused(fn() => $t->AddLive([]), 'Pick');
});

test('playlists: country and region from tvg-id or the list, "[Geo-blocked]" and "[Not 24/7]" read as marks', function () {
    $m3u = "#EXTM3U\n"
        . "#EXTINF:-1 tvg-id=\"BBCNews.uk@HD\" group-title=\"News\",BBC News (720p) [Geo-blocked]\nhttps://tv.example/bbc.m3u8\n"
        . "#EXTINF:-1 tvg-id=\"Canal.fr\" group-title=\"News\",Canal Info [Not 24/7]\nhttps://tv.example/canal.m3u8\n"
        . "#EXTINF:-1 tvg-country=\"JP\" group-title=\"Anime\",Anime Box [Geo-blocked;Not 24/7]\nhttps://tv.example/ab.m3u8\n"
        . "#EXTINF:-1 group-title=\"Music\",No Place\nhttps://tv.example/np.m3u8\n";
    $items = array_column(M3u::Parse($m3u), null, 'title');
    same(['BBC News (720p)', 'Canal Info', 'Anime Box', 'No Place'], array_keys($items), 'the marks leave the names');
    same(['gb', true], [$items['BBC News (720p)']['play']['country'], $items['BBC News (720p)']['play']['geo'] ?? false], 'uk = gb, geo-blocked');
    same(['fr', true, false], [$items['Canal Info']['play']['country'], $items['Canal Info']['play']['part'] ?? false, $items['Canal Info']['play']['geo'] ?? false], 'not all day');
    same(['jp', true, true], [$items['Anime Box']['play']['country'], $items['Anime Box']['play']['geo'], $items['Anime Box']['play']['part']], 'both marks');
    ok(!isset($items['No Place']['play']['country']), 'none known');
    same('de', M3u::Parse("#EXTM3U\n#EXTINF:-1,Das Erste\nhttps://tv.example/de.m3u8\n", 'de')[0]['play']['country'], 'a country playlist names its own');
    same(['gb', 'United Kingdom', 'eu', '🇬🇧'], [Regions::Code('UK'), Regions::Name('uk'), Regions::Region('gb'), Regions::Flag('gb')], 'regions');
    same(['as', 'xx', 'ZZ'], [Regions::Region('jp'), Regions::Region('zz'), Regions::Name('zz')], 'unknown codes are elsewhere');
});

test('tv: streams checked from here (plays, blocked, off the air), kept by address; the guide box adds and removes', function () use (&$web) {
    [$db, $ids, $tv] = tvStocked();
    $big = "#EXTM3U\n";
    for ($i = 0; $i < Tv::LIVE_AUTO + 4; $i++)
        $big .= "#EXTINF:-1 tvg-id=\"S$i." . ($i % 2 ? 'us' : 'fr') . "\" group-title=\"News\",Stream $i" . ($i === 1 ? ' [Geo-blocked]' : '') . "\nhttps://tv.example/$i.m3u8\n";
    $web = ['https://tv.example/big.m3u' => $big, 'https://tv.example/0.m3u8' => "#EXTM3U\n#EXT-X-VERSION:3\n",
        'https://tv.example/1.m3u8' => [403, 'Forbidden'], 'https://tv.example/2.m3u8' => '<!doctype html><p>Gone</p>',
        'https://tv.example/3.m3u8' => "\x47\x40\x00\x10binary ts"];
    $s = new Sources($db);
    $sid = $s->Add('m3u', 'https://tv.example/big.m3u')['id'];
    $s->Refresh($sid);
    $t = $tv();
    $t->Sync();
    $byTitle = array_column($t->LiveChoices(), null, 'title');
    same(['fr', 'eu', false, ''], [$byTitle['Stream 0']['country'], $byTitle['Stream 0']['region'], $byTitle['Stream 0']['geo'], $byTitle['Stream 0']['status']], 'country, region, unchecked');
    same(['us', 'na', true], [$byTitle['Stream 1']['country'], $byTitle['Stream 1']['region'], $byTitle['Stream 1']['geo']], 'the list says geo-blocked');
    $id = fn($n) => $byTitle["Stream $n"]['id'];
    same([$id(0) => 'online', $id(1) => 'blocked', $id(2) => 'offline', $id(3) => 'online', $id(4) => 'offline'],
        $t->CheckStreams([$id(0), $id(1), $id(2), $id(3), $id(4)]), 'a playlist, 403, a web page, video data, nothing');
    same(Tv::CHECK_MAX, count($t->CheckStreams(array_column($byTitle, 'id'))), 'a few at a time');
    $s->Refresh($sid);
    same('blocked', array_column($tv()->LiveChoices(), null, 'title')['Stream 1']['status'], 'kept when the list is read again');
    $db->Exec('UPDATE stream_checks SET checked_at = 1');
    same('', array_column($tv()->LiveChoices(), null, 'title')['Stream 1']['status'], 'an old check is forgotten');

    $r = $t->LiveGuide($id(2), true);
    ok($r['on'] && $r['number'] > 0, 'on the guide');
    same($r, $t->LiveGuide($id(2), true), 'once');
    same([$sid . '|' . $db->Value('SELECT ext_id FROM items WHERE id = ?', [$id(2)]) => $r['number']], $t->LiveOnGuide([$sid]), 'read back');
    same(['on' => false, 'number' => null], $t->LiveGuide($id(2), false), 'off');
    same([], $t->LiveOnGuide([$sid]), 'one I added goes');
    refused(fn() => $t->LiveGuide(999999, true), 'playlist');
});

test('live filters: a playlist page by region, country and status, sorted by country or what plays here', function () use (&$web) {
    [$db, $ids, $tv] = tvStocked();
    $m3u = "#EXTM3U\n";
    foreach ([['Alpha', 'fr', ''], ['Bravo', 'us', ' [Geo-blocked]'], ['Charlie', 'uk', ''], ['Delta', 'jp', ''], ['Echo', '', '']] as $i => [$name, $cc, $mark])
        $m3u .= "#EXTINF:-1 tvg-id=\"$name" . ($cc ? ".$cc" : '') . "\" group-title=\"News\",$name$mark\nhttps://tv.example/$i.m3u8\n";
    $web = ['https://tv.example/list.m3u' => $m3u, 'https://tv.example/0.m3u8' => "#EXTM3U\n", 'https://tv.example/2.m3u8' => [403, '']];
    $s = new Sources($db);
    $sid = $s->Add('m3u', 'https://tv.example/list.m3u')['id'];
    $s->Refresh($sid);
    $cat = new Catalog($db, new Taste($db));
    $titles = fn(array $f) => array_column($cat->Source($sid, 0, $f)['items'], 'title');
    same(['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo'], $titles([]), 'all, as listed');
    same(['Alpha', 'Charlie'], $titles(['region' => 'eu']), 'Europe');
    same(['Charlie'], $titles(['country' => 'uk']), 'a country (uk = gb)');
    same(['Echo'], $titles(['region' => 'xx']), 'no country = elsewhere');
    $f = $cat->Source($sid)['facets'];
    ksort($f['regions']);
    same(['as' => 1, 'eu' => 2, 'na' => 1, 'xx' => 1], $f['regions'], 'regions counted');
    same(5, $f['total'], 'every stream');
    $items = array_column($cat->Source($sid)['items'], 'id', 'title');
    $tv()->CheckStreams([$items['Alpha'], $items['Charlie']]);
    same(['Alpha', 'Delta', 'Echo'], $titles(['status' => 'ok']), 'blocked and the list\'s geo-blocked left out');
    same(['Alpha'], $titles(['status' => 'online']), 'only what played');
    same(['Alpha', 'Delta', 'Echo', 'Bravo', 'Charlie'], $titles(['sort' => 'status']), 'plays here, unknown, geo-blocked, blocked');
    same(['Alpha', 'Charlie', 'Delta', 'Bravo', 'Echo'], $titles(['sort' => 'country']), 'fr, gb, jp, us, none');
    same(['region' => 'eu', 'country' => '', 'status' => '', 'sort' => ''], Catalog::LiveFilter(['region' => 'eu', 'country' => 'France', 'status' => 'nope', 'sort' => 'x; DROP']), 'unknown values dropped');
    $card = array_column($cat->Source($sid)['items'], null, 'title');
    same(['fr', 'online', false], [$card['Alpha']['country'], $card['Alpha']['checked'], $card['Alpha']['geo']], 'tiles carry them');
    ok($card['Bravo']['geo'], 'geo on its tile');
    // The Live page: rows of the first ROW with counts, through the same filter; the full list a page at a time.
    $g = array_column($cat->LiveGuide(['region' => 'eu'])['groups'], null, 'slug');
    same([2, ['Alpha', 'Charlie']], [$g['news']['count'], array_column($g['news']['items'], 'title')], 'a row through the filter');
    ok($cat->LiveGuide()['facets'] !== null, 'the Live page gets the bar');
    same(['Alpha', 'Charlie', 'Delta', 'Bravo', 'Echo', 'On now'], array_column($cat->LiveList('news', 0, ['sort' => 'country'])['items'], 'title'), 'a category\'s full list');
    same(['Alpha', 'Charlie'], array_column($cat->LiveList('all', 0, ['region' => 'eu'])['items'], 'title'), 'every channel, filtered');
    refused(fn() => $cat->LiveList('nope'), 'no such category');
});

test('programme guides: a playlist\'s XMLTV guide gives its streams now and next, on tiles, the TV and the guide', function () use (&$web, &$asked) {
    [$db, $ids, $tv] = tvStocked();
    $t0 = time() - time() % 1800;
    $at = fn(int $t) => gmdate('YmdHis', $t) . ' +0000';
    $xml = '<?xml version="1.0"?><tv><channel id="Alpha.fr"><display-name>Alpha</display-name></channel>'
        . '<programme channel="Alpha.fr" start="' . $at($t0 - 1800) . '" stop="' . $at($t0 + 1800) . '"><title>Morning News</title><sub-title>Part 1</sub-title><desc>The day so far.</desc></programme>'
        . '<programme channel="alpha.fr" start="' . gmdate('YmdHis', $t0 + 1800 + 3600) . ' +0100" stop="' . $at($t0 + 5400) . '"><title>Cooking</title></programme>'
        . '<programme channel="Other.us" start="' . $at($t0) . '" stop="' . $at($t0 + 3600) . '"><title>Not ours</title></programme>'
        . '<programme channel="Alpha.fr" start="' . $at($t0 - 86400) . '" stop="' . $at($t0 - 86400 + 3600) . '"><title>Yesterday</title></programme></tv>';
    $web = ['https://tv.example/list.m3u' => "#EXTM3U x-tvg-url=\"https://guide.example/epg.xml.gz\"\n#EXTINF:-1 tvg-id=\"Alpha.fr@SD\" group-title=\"News\",Alpha\nhttps://tv.example/a.m3u8\n#EXTINF:-1 group-title=\"News\",Bravo\nhttps://tv.example/b.m3u8\n",
        'https://guide.example/epg.xml.gz' => gzencode($xml)];
    $s = new Sources($db);
    $sid = $s->Add('m3u', 'https://tv.example/list.m3u')['id'];
    $s->Refresh($sid);
    same('https://guide.example/epg.xml.gz', $s->Get($sid)['config']['guide_url'], 'the guide the header names');
    same(['Cooking', 'Morning News'], array_column($db->All('SELECT title FROM epg ORDER BY title'), 'title'), 'only our channel, only around now (an hour ahead in +0100 = the same slot)');
    $nn = (new Epg($db))->NowNext(['Alpha.fr@SD']);
    same(['Morning News', 'Part 1', 'Cooking'], [$nn['alpha.fr']['now']['title'], $nn['alpha.fr']['now']['subtitle'], $nn['alpha.fr']['next']['title']], 'now and next');
    $asked = [];
    $s->Refresh($sid);
    ok(!in_array('https://guide.example/epg.xml.gz', $asked, true), 'not read again before it\'s due');
    $html = (new Views(builtPages(), fn() => new Catalog($db, new Taste($db)), fn() => new Tv($db, new Catalog($db, new Taste($db))), $s, new Settings($db, new Taste($db))))->Draw('source/' . $sid, []);
    ok(str_contains($html, 'Now: Morning News'), 'the tile says what\'s on');
    $item = (int)$db->Value("SELECT id FROM items WHERE title = 'Alpha'");
    $live = new Tv($db, new Catalog($db, new Taste($db)), false, time());
    $live->LiveGuide($item, true);
    $number = (int)$db->Value("SELECT number FROM channels WHERE name = 'Alpha'");
    same('Morning News', $live->Tune($number)['programme']['now']['title'], 'the TV knows the programme');
    $row = array_values(array_filter($live->Guide()['channels'], fn($c) => $c['number'] === $number))[0];
    same(['Morning News', 'Cooking'], array_column($row['programmes'], 'title'), 'the guide lays them out');
    // A guide of your own, with ids of its own: matched by display-name; a name two of its channels share matches neither.
    $mine = '<?xml version="1.0"?><tv><channel id="bravo-1"><display-name>Bravo HD</display-name></channel>'
        . '<channel id="x-1"><display-name>Alpha</display-name></channel><channel id="x-2"><display-name>Alpha</display-name></channel>'
        . '<programme channel="bravo-1" start="' . $at($t0 - 600) . '" stop="' . $at($t0 + 3000) . '"><title>Bravo Tonight</title></programme>'
        . '<programme channel="x-1" start="' . $at($t0 - 600) . '" stop="' . $at($t0 + 3000) . '"><title>Wrong Alpha</title></programme></tv>';
    $web['https://mine.example/guide.xml'] = $mine;
    $epg = new Epg($db);
    refused(fn() => $epg->Add('ftp://nope'), 'http:// or https://');
    same('', $epg->Add('https://mine.example/guide.xml'), 'added and read');
    same('name:bravo', Epg::Key((array_column($cat = (new Catalog($db, new Taste($db)))->Source($sid)['items'], 'epg', 'title'))['Bravo']), 'a stream without a tvg-id is keyed by its name');
    same('Bravo Tonight', $epg->NowNext(['name:bravo'])['name:bravo']['now']['title'], 'matched by name');
    same('Morning News', $epg->NowNext(['Alpha.fr'])['alpha.fr']['now']['title'], 'an ambiguous name leaves the right one alone');
    $list = array_column($epg->List($s->PlaylistGuides()), null, 'url');
    same([true, 1, ''], [$list['https://mine.example/guide.xml']['yours'], $list['https://mine.example/guide.xml']['channels'], $list['https://mine.example/guide.xml']['error']], 'listed as yours, one channel here');
    same([$s->Get($sid)['name']], [$list['https://guide.example/epg.xml.gz']['from']], 'the playlist\'s own, named by it');
    same('', Epg::NameKey('News HD'), 'too common a name');
    $epg->Remove('https://mine.example/guide.xml');
    same([[], 0], [$epg->Added(), (int)$db->Value("SELECT COUNT(*) FROM epg WHERE guide = 'https://mine.example/guide.xml'")], 'removed with its programmes');
    same(null, Epg::Time('nope'), 'a bad time');
    same(gmmktime(18, 30, 0, 12, 6, 2026), Epg::Time('20261206193000 +0100'), 'zones');
});

test('tv: renumber every channel by category, kind or name; off ones last', function () {
    [$db, $ids, $tv] = tvStocked();
    $t = $tv();
    $t->Create(['name' => 'Aaa mix', 'categories' => ['news']]);
    $db->Exec("UPDATE channels SET number = number + 50");
    $db->Exec('UPDATE channels SET enabled = 0 WHERE source_id = ?', [$ids['films']]);
    same(5, $t->Arrange('category'), 'every channel');
    $order = fn() => array_column($db->All('SELECT name, number FROM channels ORDER BY number'), 'name');
    same(['news', 'Aaa mix', 'cook', 'grownup', 'films'], $order(), 'category, sources before mixes, off last');
    same(2, (int)$db->Value('SELECT MIN(number) FROM channels'), 'from 2');
    $t->Arrange('kind');
    same(['news', 'cook', 'grownup', 'Aaa mix', 'films'], $order(), 'sources, then mixes');
    $t->Arrange('name');
    same(['Aaa mix', 'cook', 'grownup', 'news', 'films'], $order(), 'names');
    refused(fn() => $t->Arrange('colour'));
});

test('categories: films go into their genre; general sorting never guesses a genre without a film', function () {
    $g = fn(string $t) => Categories::For('movies', [], $t);
    same('action', $g('Retired Spy (Michael Caine) Returns For One Final Mission | Bullet To Beijing | Spy Action Movie'), 'genre before "Movie"');
    same('comedy', $g('Santa Accidentally Steals Our Family Dog | Santa Stole Our Dog | Full Family Christmas Comedy Movie'), 'the last genre before "Movie"');
    same('thriller', $g('Trapped On A Hot Air Balloon Out Of Control | SOS Survive Or Sacrifice | Full Survival Thriller Film'), 'film too');
    same('horror', $g('BEAST NO MORE 🎬 Full Horror Movie 🎬 English HD'), 'horror');
    same('romance', $g('Figure Skater Reunites With Her First Love | Mistletoe on Ice | Full 2026 Holiday Romance Movie'), 'romance');
    same('comedy', $g('A Birder\'s Guide To Everything | FULL MOVIE | Comedy | Kodi Smit-McPhee'), 'after "MOVIE": the first genre');
    same('thriller', $g('Woman on the Run (1950) [Film Noir] [Crime]'), 'noir');
    same('westerns', $g('🍕 The Silver Star (1955) Full HD Movie | Marie Windsor 🍕FRONTIER WESTERN'), 'western');
    same('scifi', $g('FARRAH BATTLES ROBOT! Saturn 3 | FULL MOVIE | Sci Fi Cult Classic'), 'two-word genre');
    same('movies', $g('Morvern Callar | Full Movie'), 'no genre: Movies');
    same('horror', Categories::For('movies', ['Horror'], 'Anything'), 'a genre label first');
    same('news', Categories::For('news', [], 'Full Horror Movie'), 'a source\'s own category wins');
    same('horror', Categories::For('', [], 'Zombie Rampage | Full Horror Movie'), 'sorting each: a film into its genre');
    same('news', Categories::For('', [], 'Murder trial: breaking news from the court'), 'a news story is not a thriller');
    same('anime', Categories::For('', [], 'Cardfight!! Vanguard - Ride 25 | English Dub HD Remaster anime'), 'anime');
    same(['movies', 'action', 'drama', 'horror', 'thriller', 'scifi', 'romance', 'westerns'], Categories::Members('movies'), 'Movies holds the film genres');
    same(['news'], Categories::Members('news'), 'others hold themselves');
});

test('categories: Movies lists every genre; rows show their own; sorted again once after an upgrade', function () {
    $db = fresh();
    $s = new Sources($db);
    $id = $db->Exec("INSERT INTO sources (kind, name, config, category, created_at) VALUES ('rss', 'Flix', '{}', 'movies', ?)", [time()]);
    $s->Store($s->Get($id), array_map(fn($t, $i) => ['ext_id' => "f$i", 'type' => 'video', 'title' => $t, 'description' => '', 'thumb' => '', 'tags' => '',
        'play' => ['kind' => 'file', 'url' => "https://x.example/$i.mp4"], 'duration' => 5000, 'published' => 1_700_000_000 - $i, 'labels' => [], 'adult' => false],
        ['Night | Full Horror Movie', 'Day | Full Western Movie', 'Plain | Full Movie'], [0, 1, 2]));
    same(['horror', 'movies', 'westerns'], array_column($db->All('SELECT category FROM items ORDER BY category'), 'category'), 'by genre');
    $c = new Catalog($db, new Taste($db));
    same(3, count($c->Category('movies')['items']), 'the Movies page has every genre');
    same(1, count($c->Category('horror')['items']), 'a genre page its own');
    $cats = array_column($c->Categories(), null, 'slug');
    same([3, 1], [$cats['movies']['count'], $cats['movies']['own']], 'the tile counts all, the row its own');
    // An older copy sorted everything into Movies: the first start after the upgrade sorts it again.
    $db->Exec("UPDATE items SET category = 'movies'");
    $db->SetSetting('categories_version', 1);
    $db->Exec('UPDATE sources SET refreshed_at = 123');
    $s->SortAgain();
    same(['horror', 'movies', 'westerns'], array_column($db->All('SELECT category FROM items ORDER BY category'), 'category'), 'sorted again');
    same(123, $s->Get($id)['refreshedAt'], 'no read needed');
    $db->Exec("UPDATE items SET category = 'movies'");
    $s->SortAgain();
    same('movies', $db->Value('SELECT category FROM items LIMIT 1'), 'only once');
});

test('tv: the lineup\'s theme channels; pooled movie channels have no number of their own', function () {
    $db = fresh();
    $s = new Sources($db);
    $s->InstallLineup();
    $t = new Tv($db, new Catalog($db, new Taste($db)));
    $t->Sync();
    $pools = array_column($db->All("SELECT builtin, name, rules, enabled FROM channels WHERE kind = 'mix'"), null, 'builtin');
    same(array_keys(Lineup::POOLS), array_values(array_intersect(array_keys(Lineup::POOLS), array_keys($pools))), 'every theme channel');
    same(['sources' => [], 'categories' => ['horror'], 'words' => [], 'order' => 'shuffle'], json_decode($pools['horror']['rules'], true), 'Horror = the horror category');
    $classic = json_decode($pools['classic-movies']['rules'], true)['sources'];
    same(3, count($classic), 'Classic Movies = three lineup sources');
    $own = fn(string $key) => $db->Value("SELECT c.enabled FROM channels c JOIN sources s ON s.id = c.source_id WHERE s.builtin = ? AND c.kind = 'source'", [$key]);
    same([0, 1], [(int)$own('yt-popcornflix'), (int)$own('yt-filmrise')], 'a pooled one starts off, the others on');
    $t->Remove((int)$db->Value("SELECT id FROM channels WHERE builtin = 'westerns'"));
    $t->Sync();
    same(null, $db->Value("SELECT id FROM channels WHERE builtin = 'westerns'"), 'a removed theme channel stays removed');
    $s->RestoreLineup();
    $t->Sync();
    ok($db->Value("SELECT id FROM channels WHERE builtin = 'westerns'") !== null, 'restoring the lineup brings it back');
    same(1, (int)$db->Value("SELECT COUNT(*) FROM channels WHERE builtin = 'horror'"), 'once each');
});

test('tv: a source on its own channel, in a pool, in a new pool or neither', function () {
    [$db, $ids, $tv] = tvStocked();
    $t = $tv();
    $t->Sync();
    $cook = $ids['cook'];
    same('own', $t->Placement($cook), 'its own channel to start');
    $msg = $t->Place($cook, 'new:Kitchen');
    ok(str_contains($msg, 'Kitchen'), $msg);
    $kitchen = (int)$db->Value("SELECT id FROM channels WHERE name = 'Kitchen'");
    same('pool:' . $kitchen, $t->Placement($cook), 'in the new pool');
    same(0, (int)$db->Value("SELECT enabled FROM channels WHERE source_id = ? AND kind = 'source'", [$cook]), 'its own channel off');
    $t->Place($ids['films'], 'pool:' . $kitchen);
    same([$cook, $ids['films']], $t->Get($kitchen)['rules']['sources'], 'two in the pool');
    $other = $t->Create(['name' => 'Other', 'categories' => ['news']]);
    $t->Place($cook, 'pool:' . $other['id']);
    same([$ids['films']], $t->Get($kitchen)['rules']['sources'], 'one pool at a time');
    same('pool:' . $other['id'], $t->Placement($cook), 'moved');
    $t->Place($ids['films'], 'own');
    same(null, $t->Get($kitchen), 'a pool left with nothing goes');
    same('own', $t->Placement($ids['films']), 'own channel on again');
    $t->Place($cook, 'off');
    same('off', $t->Placement($cook), 'neither');
    same([[], ['news']], [$t->Get($other['id'])['rules']['sources'], $t->Get($other['id'])['rules']['categories']], 'the pool keeps its categories');
    refused(fn() => $t->Place($cook, 'pool:99999'), 'no such pool');
    refused(fn() => $t->Place($cook, 'new: '), 'name');
    refused(fn() => $t->Place($cook, 'sideways'));
});

test('views: the YouTube page lists your channels with how each is on the TV, and finds channels', function () use (&$web) {
    [$db, $ids, $tv] = tvStocked();
    $db->Exec("UPDATE sources SET config = ? WHERE id = ?", [json_encode(['channel' => CH_COOK]), $ids['cook']]);
    $db->Exec("UPDATE sources SET kind = 'youtube' WHERE id = ?", [$ids['cook']]);
    $web = ['https://www.youtube.com/results?search_query=bread&sp=EgIQAg%3D%3D' => '<script>var ytInitialData = ' . json_encode(['x' => [
        ['channelRenderer' => ['channelId' => CH_COOK, 'title' => ['simpleText' => 'Cooks'], 'subscriberCountText' => ['simpleText' => '@cooks'],
            'thumbnail' => ['thumbnails' => [['url' => '//yt3.ggpht.com/a=s88']]]]],
        ['channelRenderer' => ['channelId' => 'UCcccccccccccccccccccccc', 'title' => ['simpleText' => 'Bakers'], 'thumbnail' => ['thumbnails' => [['url' => 'https://evil.example/x.png']]]]],
    ]]) . ';</script>'];
    $html = (new Views(builtPages(), fn() => new Catalog($db, new Taste($db)), $tv, new Sources($db), new Settings($db, new Taste($db))))->Draw('youtube', ['q' => 'bread']);
    ok(str_contains($html, 'Channels for “bread”'), 'results');
    ok(str_contains($html, '✓ Subscribed'), 'one is here already');
    ok(str_contains($html, 'data-subscribe'), 'one to subscribe to');
    ok(str_contains($html, 'https://yt3.ggpht.com/a=s88') && !str_contains($html, 'evil.example'), 'pictures only from YouTube');
    ok(str_contains($html, 'In a new pool…') && str_contains($html, '<option value="own" selected'), 'how it is on the TV');
    // Drawn again after a subscribe: the same results even when YouTube answers nothing this time.
    $web = ['https://www.youtube.com/results' => [500, '']];
    $again = (new Views(builtPages(), fn() => new Catalog($db, new Taste($db)), $tv, new Sources($db), new Settings($db, new Taste($db))))->Draw('youtube', ['q' => 'Bread ']);
    ok(str_contains($again, 'data-subscribe') && str_contains($again, 'Cooks'), 'the search is kept');
});

test('iptv-org: off by default; its category and country playlists, once each', function () use (&$web) {
    $db = fresh();
    $settings = new Settings($db, new Taste($db));
    same(false, $settings->IptvOrg(), 'off until turned on');
    $s = new Sources($db);
    $web = ['https://iptv-org.github.io/iptv/' => "#EXTM3U\n#EXTINF:-1 group-title=\"News\",A\nhttps://tv.example/a.m3u8\n"];
    $src = $s->AddIptvOrg('category', 'news');
    same(['iptv-org · News', 'news', 'https://iptv-org.github.io/iptv/categories/news.m3u'], [$src['name'], $src['category'], $src['config']['url']], 'news');
    same(true, array_column($s->IptvOrgOffered(), 'added', 'key')['news'], 'marked added');
    refused(fn() => $s->AddIptvOrg('category', 'news'), 'already');
    same('https://iptv-org.github.io/iptv/countries/gb.m3u', $s->AddIptvOrg('country', 'GB')['config']['url'], 'a country');
    refused(fn() => $s->AddIptvOrg('category', 'xxx'), 'no such');
    refused(fn() => $s->AddIptvOrg('country', '../x'), 'no such');
    foreach (Lineup::IPTV_ORG as [, $cat])
        ok($cat === '' || (Categories::Exists($cat) && $cat !== Categories::ADULT), "category $cat");
});

// region shows

test('episodes: show names and numbers from titles; films and trailers are not shows', function () {
    $t = Episodes::Tag([
        1 => 'Wild Kratts FULL EPISODE | Turkey Day (ASL) | PBS KIDS',
        2 => 'Wild Kratts FULL EPISODE | Mimic | PBS KIDS',
        3 => 'Odd Squad FULL EPISODE | Night Shift | PBS KIDS',
        4 => 'Peg + Cat Official Trailer | PBS KIDS',
    ], 'PBS KIDS');
    same(['Wild Kratts', 'Turkey Day'], [$t[1]['show'], $t[1]['title']], 'name before FULL EPISODE, the rest is its title');
    same(true, $t[1]['episodic'], 'said it was an episode');
    same($t[1]['key'], $t[2]['key'], 'one show');
    same(null, $t[4], 'a trailer is no episode');

    $t = Episodes::Tag([
        1 => 'Kitchen Redo | Fixer to Fabulous | HGTV',
        2 => 'A Farmhouse Gets a Fresh Start | Fixer to Fabulous | HGTV',
        3 => 'Big Backyard | Bargain Mansions | HGTV',
    ], 'HGTV');
    same('Fixer to Fabulous', $t[1]['show'], 'a piece repeated in the source');
    same('Kitchen Redo', $t[1]['title'], 'its own title');

    $t = Episodes::Tag([1 => 'Fixing a Leaky Faucet | ASK This Old House S14 E15', 2 => 'Painting Trim | ASK This Old House S14 E16'], 'This Old House');
    same([14, 15], [$t[1]['season'], $t[1]['episode']], 'S14 E15');

    $films = Episodes::Tag([1 => 'Detour (1945) | Full Movie', 2 => 'Detour (1945) | Full Movie | Film Noir'], 'Movies');
    ok(($films[1]['title'] ?? '') === ($films[2]['title'] ?? '') || $films[1] === null, 'two uploads of one film share no own title');

    same(['season' => 2, 'episode' => 2], Episodes::Numbers('BonanzaS02e02'), 'a code glued to the name');
    same(['season' => 1, 'episode' => 3], Episodes::Numbers('The_Show_1x03_Pilot'), '1x03');
    same(['season' => null, 'episode' => 5], Episodes::Numbers('Episode 05 - The Return'), 'Episode 05');
    same('Special Payback', Episodes::FileTitle('Forensic Files - Special   Payback', 'Forensic Files'), 'spaces collapsed, the show taken off');
    same(['show' => 'Bonanza', 'season' => 2], array_intersect_key(Episodes::Collection('Bonanza Season 2 (1960)'), ['show' => 1, 'season' => 1]), 'a collection\'s show and season');
    same(Episodes::Key('The Joy & Wonder'), Episodes::Key('joy and wonder!'), 'keys');
});

test('shows: a source sorted into shows; one film twice is not a show', function () {
    [$db, $s] = stocked();
    $id = $db->Exec('INSERT INTO sources (kind, name, config, category, adult, created_at) VALUES (?, ?, ?, ?, 0, ?)', ['rss', 'PBS KIDS', '{}', 'kids', time()]);
    $mk = fn(array $titles) => array_map(fn($t, $i) => ['ext_id' => "k$i", 'type' => 'video', 'title' => $t, 'description' => '', 'thumb' => '',
        'play' => ['kind' => 'file', 'url' => "https://k.example/$i.mp4"], 'duration' => 0, 'published' => time() - $i, 'labels' => [], 'tags' => '', 'adult' => false], $titles, array_keys($titles));
    $s->Store($s->Get($id), $mk(['Wild Kratts FULL EPISODE | Mimic | PBS KIDS', 'Wild Kratts FULL EPISODE | Bat Fit | PBS KIDS',
        'Detour (1945) | Classic', 'Detour (1945) | Classic']));
    (new Shows($db))->Retag($id);
    $rows = $db->All('SELECT i.title, i.ep_title, s.name FROM items i LEFT JOIN shows s ON s.id = i.show_id WHERE i.source_id = ? ORDER BY i.ord', [$id]);
    same(['Wild Kratts', 'Mimic'], [$rows[0]['name'], $rows[0]['ep_title']], 'an episode');
    same(null, $rows[2]['name'], 'a film uploaded twice');
    same(1, (int)$db->Value('SELECT COUNT(*) FROM shows'), 'one show');
});

test('shows: an Archive item holding a season becomes its episodes, which go with it', function () use (&$web) {
    $db = fresh();
    $s = new Sources($db);
    $web = [
        'https://archive.org/metadata/classic_tv/metadata/title' => json_encode(['result' => 'Classic TV']),
        'https://archive.org/advancedsearch.php' => json_encode(['response' => ['numFound' => 1, 'docs' => [
            ['identifier' => 'bonanza-s2', 'title' => 'Bonanza Season 2 Episodes', 'year' => '1960', 'subject' => 'western']]]]),
        'https://archive.org/metadata/bonanza-s2/files' => json_encode(['result' => [
            ['name' => 'BonanzaS02e02.mp4', 'format' => 'MPEG4', 'length' => '3000'],
            ['name' => 'BonanzaS02e02.ia.mp4', 'format' => 'h.264 IA', 'length' => '3000'],
            ['name' => 'BonanzaS02e01 The Blood Line.mp4', 'format' => 'h.264', 'length' => '2990'],
            ['name' => 'cover.jpg', 'format' => 'JPEG'],
        ]]),
    ];
    $src = $s->Add('archive', 'classic_tv');
    $s->Refresh($src['id']);
    $eps = $db->All("SELECT title, season, episode, play FROM items WHERE type = 'episode' ORDER BY episode");
    same(2, count($eps), 'one per video, the best copy');
    same(['Bonanza – S2 E1 · The Blood Line', 2, 1], [$eps[0]['title'], $eps[0]['season'], $eps[0]['episode']], 'numbered and titled');
    same('https://archive.org/download/bonanza-s2/BonanzaS02e02.ia.mp4', json_decode($eps[1]['play'], true)['url'], 'h.264 before MPEG4');
    same(2, (int)$db->Value("SELECT episodes FROM items WHERE ext_id = 'bonanza-s2'"), 'the item counts them');
    same(1, (int)$db->Value('SELECT item_count FROM sources WHERE id = ?', [$src['id']]), 'episodes are not counted as the source\'s videos');
    $web['https://archive.org/advancedsearch.php'] = json_encode(['response' => ['numFound' => 0, 'docs' => []]]);
    $db->Exec("DELETE FROM items WHERE ext_id = 'bonanza-s2'");
    (new Shows($db))->Retag($src['id']);
    same(0, (int)$db->Value("SELECT COUNT(*) FROM items WHERE type = 'episode'"), 'gone with their item');
    same(0, (int)$db->Value('SELECT COUNT(*) FROM shows'), 'and the show with them');
});

test('tvmaze: the same name, and episodes said so or the source is its network', function () use (&$web) {
    $show = fn(int $id, string $name, string $net) => ['show' => ['id' => $id, 'name' => $name, 'network' => ['name' => $net]]];
    $web = [
        'https://api.tvmaze.com/search/shows' => json_encode([$show(1, 'Fixer Upper', 'HGTV'), $show(2, 'Fixer to Fabulous', 'HGTV'), $show(3, 'Fixer to Fabulous', 'BBC')]),
        'https://api.tvmaze.com/shows/2/images' => json_encode([['type' => 'background', 'main' => true, 'resolutions' => ['original' => ['url' => 'https://static.tvmaze.com/b.jpg']]]]),
        'https://api.tvmaze.com/shows/2' => json_encode(['id' => 2, 'name' => 'Fixer to Fabulous', 'summary' => '<p>Old <b>homes</b>.</p>',
            'image' => ['medium' => 'https://evil.example/p.jpg'], 'network' => ['name' => 'HGTV'],
            '_embedded' => ['episodes' => [['season' => 1, 'number' => 1, 'name' => 'Kitchen Redo', 'summary' => ''], ['season' => 1, 'number' => null, 'name' => 'Special']],
                'seasons' => [['number' => 1]]]]),
        'https://api.tvmaze.com/shows/3' => json_encode(['id' => 3, 'name' => 'Fixer to Fabulous']),
    ];
    $f = TvMaze::Find('Fixer to Fabulous', false, ['HGTV']);
    same([2, 'Old homes.', '', 'https://static.tvmaze.com/b.jpg'], [$f['id'], $f['summary'], $f['poster'], $f['backdrop']], 'its network; images only from TVmaze');
    same(1, count($f['episodes']), 'numbered episodes only');
    same(null, TvMaze::Find('Fixer to Fabulous', false, ['Some Clips']), 'a clip channel\'s series name alone is not enough');
    same(2, TvMaze::Find('Fixer to Fabulous', true, ['Some Clips'])['id'], 'episodes: the first with that name');
    same(null, TvMaze::Find('Fixer', true, []), 'never another name');
});

test('views: a show page with seasons, what is here and what is not; TVmaze can be off', function () use (&$web) {
    $db = fresh();
    $s = new Sources($db);
    $id = $db->Exec('INSERT INTO sources (kind, name, config, category, adult, created_at) VALUES (?, ?, ?, ?, 0, ?)', ['rss', 'HGTV', '{}', 'home', time()]);
    $s->Store($s->Get($id), array_map(fn($t, $i) => ['ext_id' => "h$i", 'type' => 'video', 'title' => $t, 'description' => '', 'thumb' => '',
        'play' => ['kind' => 'file', 'url' => "https://h.example/$i.mp4"], 'duration' => 60, 'published' => time() - $i, 'labels' => [], 'tags' => '', 'adult' => false],
        ['Kitchen Redo | Fixer to Fabulous | HGTV', 'Porch <Party> | Fixer to Fabulous | HGTV'], [0, 1]));
    (new Shows($db))->Retag($id);
    $showId = (int)$db->Value('SELECT id FROM shows');
    $web = [
        'https://api.tvmaze.com/search/shows' => json_encode([['show' => ['id' => 2, 'name' => 'Fixer to Fabulous', 'network' => ['name' => 'HGTV']]]]),
        'https://api.tvmaze.com/shows/2/images' => '[]',
        'https://api.tvmaze.com/shows/2' => json_encode(['id' => 2, 'name' => 'Fixer to Fabulous', 'url' => 'https://www.tvmaze.com/shows/2', '_embedded' => [
            'episodes' => [['season' => 1, 'number' => 1, 'name' => 'Kitchen Redo'], ['season' => 1, 'number' => 2, 'name' => 'Lost Episode'],
                ['season' => 2, 'number' => 1, 'name' => 'Second Start']],
            'seasons' => [['number' => 1], ['number' => 2]]]]),
    ];
    $html = views($db)->Draw("show/$showId", []);
    ok(str_contains($html, 'Fixer to Fabulous'), 'the show');
    ok(str_contains($html, 'data-season'), 'season tabs');
    ok(str_contains($html, 'href="#/watch/'), 'an episode that is here plays');
    ok(str_contains($html, 'Not in your sources'), 'one that is not says so');
    ok(str_contains($html, 'Porch &lt;Party&gt;'), 'a video TVmaze doesn\'t list, escaped');
    ok(str_contains($html, 'TVmaze'), 'credited');
    ok(str_contains(views($db)->Draw("show/$showId", ['season' => 's2']), 'Second Start'), 'another season on its own');
    ok(str_contains(views($db)->Draw('shows', []), "#/show/$showId"), 'in the shows list');

    $db2 = fresh();
    $s2 = new Sources($db2);
    $id2 = $db2->Exec('INSERT INTO sources (kind, name, config, category, adult, created_at) VALUES (?, ?, ?, ?, 0, ?)', ['rss', 'HGTV', '{}', 'home', time()]);
    $s2->Store($s2->Get($id2), array_map(fn($t, $i) => ['ext_id' => "h$i", 'type' => 'video', 'title' => $t, 'description' => '', 'thumb' => '',
        'play' => ['kind' => 'file', 'url' => "https://h.example/$i.mp4"], 'duration' => 60, 'published' => time() - $i, 'labels' => [], 'tags' => '', 'adult' => false],
        ['Kitchen Redo | Fixer to Fabulous | HGTV', 'Porch | Fixer to Fabulous | HGTV'], [0, 1]));
    (new Shows($db2))->Retag($id2);
    $web = [];
    global $asked;
    $asked = [];
    $off = views($db2, false, 0, false)->Draw('show/' . (int)$db2->Value('SELECT id FROM shows'), []);
    ok(str_contains($off, 'Kitchen Redo') && !str_contains($off, 'Not in your sources'), 'without TVmaze: the videos here');
    same([], array_filter($asked, fn($u) => str_contains($u, 'tvmaze')), 'TVmaze not asked');
});

// endregion

/** xe-agent's drive vault, kept in memory: what the person would type in xe-agent's window is theirs to answer. */
final class FakeVault
{
    public array $items = [];
    public string $answer = 'yes';

    public function Status(): string { return 'allowed'; }
    public function Check(): array { return ['status' => 'allowed']; }
    public function VaultDrives(): array { return [['path' => '/run/media/you/STICK', 'name' => 'STICK', 'writable' => true, 'vault' => true]]; }
    public function VaultList(?string $drive = null): array
    {
        return array_map(fn($n) => ['drive' => '/run/media/you/STICK', 'drive_name' => 'STICK', 'name' => $n, 'label' => '', 'saved' => '2026-12-06T10:00:00Z', 'bytes' => strlen($this->items[$n]), 'locked' => false], array_keys($this->items));
    }
    public function VaultSave(string $name, string $data, array $opts = []): array
    {
        if ($this->answer !== 'yes')
            throw new \XeAgent\Client\XeAgentError($this->answer, 'no');
        $this->items[$name] = $data;
        return ['drive' => '/run/media/you/STICK', 'name' => $name, 'label' => $opts['label'] ?? '', 'saved' => '2026-12-06T10:00:00Z', 'bytes' => strlen($data), 'locked' => false];
    }
    public function VaultLoad(string $name, ?string $drive = null): array
    {
        if ($this->answer !== 'yes')
            throw new \XeAgent\Client\XeAgentError($this->answer, 'no');
        if (!isset($this->items[$name]))
            throw new \XeAgent\Client\XeAgentError('not_found', 'none');
        return ['data' => $this->items[$name], 'name' => $name, 'saved' => '2026-12-06T10:00:00Z', 'drive' => '/run/media/you/STICK'];
    }
}

test('moving to another computer: everything goes to the drive vault and comes back in place of what was there', function () {
    [$db, $ids, $tv, $now] = tvStocked();
    $t = $tv();
    $mix = $t->Create(['name' => 'Bakery', 'categories' => ['food'], 'words' => ['bread'], 'order' => 'newest'], 'person');
    $item = (int)$db->Value("SELECT id FROM items WHERE title = 'Film B'");
    (new Taste($db))->Mark($item, 'like');
    $db->SetSetting('tv_hours', 48);
    $db->SetSetting('yt_searches', ['q' => []]);
    $t->Plan();
    $vault = new FakeVault();
    same(['running' => true, 'status' => 'allowed', 'message' => '', 'drives' => (new FakeVault())->VaultDrives(), 'saved' => []], (new Backup($db, fn() => $vault))->State(), 'nothing saved yet');
    (new Backup($db, fn() => $vault))->Save();
    ok(str_starts_with($vault->items[Backup::NAME], "\x1f\x8b"), 'gzipped');
    same(1, count((new Backup($db, fn() => $vault))->State()['saved']), 'the page sees it');
    $want = fn(Db $d) => [$d->All('SELECT id, kind, name, config FROM sources ORDER BY id'), $d->All('SELECT id, number, name, rules, enabled FROM channels ORDER BY id'),
        $d->All('SELECT * FROM marks'), $d->Value('SELECT COUNT(*) FROM items'), $d->Setting('tv_hours')];

    // The other computer: its own things are replaced.
    $other = fresh();
    $other->Exec("INSERT INTO sources (kind, name, created_at) VALUES ('rss', 'Mine here', 1)");
    $other->SetSetting('yt_searches', ['kept' => 1]);
    $r = (new Backup($other, fn() => $vault))->Load();
    same((int)$db->Value('SELECT COUNT(*) FROM sources'), $r['sources'], 'what came in');
    same($want($db), $want($other), 'sources, channels (the mix too), marks, items and settings as they were');
    same(['kept' => 1], $other->Setting('yt_searches'), 'kept searches are each computer\'s own');
    same(0, (int)$other->Value('SELECT COUNT(*) FROM schedule'), 'schedules are planned again there');
    same('Bakery', (new Tv($other, new Catalog($other, new Taste($other)), false))->Get($mix['id'])['name'], 'the mix works there');

    // Refused: no to the password, a newer xe-tube's backup, not a backup.
    $vault->answer = 'rejected';
    refused(fn() => (new Backup($db, fn() => $vault))->Save(), 'You said no');
    refused(fn() => Backup::Read(gzencode(json_encode(['format' => Backup::FORMAT, 'version' => 1, 'db' => Db::VERSION + 1, 'tables' => []]))), 'newer');
    refused(fn() => Backup::Read('hello'), 'isn\'t an xe-tube backup');
    refused(fn() => (new Backup($db, fn() => null))->Save(), 'needs xe-agent');
});

test('the manifest offers xe-widget the same widgets the hello declares', function () {
    $m = json_decode(file_get_contents(__DIR__ . '/../phpxe-desktop.json'), true);
    same(Widget::DECLARED, $m['offers']['com.acidtumbleweed.xewidget']['widgets'] ?? null, 'phpxe-desktop.json offers');
});

test('the For you widget: slides with pictures inside, cached, sent when the picks change', function () use ($tmp) {
    $jpeg = "\xFF\xD8\xFF\xE0" . str_repeat('x', 100);
    $asked = [];
    Http::$transport = function ($url) use (&$asked, $jpeg) {
        $asked[] = $url;
        return match ($url) {
            'https://i.example/a.jpg' => ['status' => 200, 'body' => $jpeg],
            'https://i.example/html' => ['status' => 200, 'body' => '<html>'],
            'https://i.example/big.jpg' => ['status' => 200, 'body' => "\xFF\xD8\xFF" . str_repeat('x', Widget::MAX_PICTURE)],
            default => ['status' => 404, 'body' => ''],
        };
    };
    $cache = "$tmp/widget-cache";
    same('data:image/jpeg;base64,' . base64_encode($jpeg), Widget::Picture('https://i.example/a.jpg', $cache));
    same('data:image/jpeg;base64,' . base64_encode($jpeg), Widget::Picture('https://i.example/a.jpg', $cache), 'from the cache');
    same(1, count($asked), 'read once');
    same('', Widget::Picture('https://i.example/html', $cache), 'not a picture');
    same('', Widget::Picture('https://i.example/big.jpg', $cache), 'too big');
    same('', Widget::Picture('file:///etc/passwd', $cache), 'only http(s)');
    same('', Widget::Picture('https://i.example/gone', $cache), 'missing');
    same('1 h 20 min', Widget::Length(4800));
    same('45 min', Widget::Length(2700));

    $card = fn($id, $thumb) => ['id' => $id, 'title' => "Video $id", 'source' => 'Chan', 'duration' => 600, 'thumb' => $thumb];
    $cards = [$card(1, 'https://i.example/a.jpg'), $card(2, '')];
    $slides = Widget::Slides($cards, fn($u) => $u === '' ? '' : 'data:x');
    same(['title' => 'Video 1', 'text' => 'Chan · 10 min', 'image' => 'data:x', 'open' => '/#/watch/1'], $slides[0], 'a click opens that video');

    $board = new class { public array $sent = []; public function Send(string $n, array $c): void { $this->sent[] = [$n, $c]; } };
    $stamp = "$tmp/widget.stamp";
    same(false, Widget::Update($cards, $cache, $stamp, fn() => null), 'xe-widget not running');
    same(true, Widget::Update($cards, $cache, $stamp, fn() => $board));
    same(false, Widget::Update($cards, $cache, $stamp, fn() => $board), 'same picks: wait');
    same(true, Widget::Update(array_reverse($cards), $cache, $stamp, fn() => $board), 'new picks: sent');
    file_put_contents($stamp, sha1(json_encode(array_column(array_reverse($cards), 'id'))) . ' ' . time());
    same(true, Widget::Update(array_reverse($cards), $cache, $stamp, fn() => $board), 'slides from an older version: sent again');
    same('foryou', $board->sent[0][0]);
    same(2, count($board->sent[0][1]['slides']));
    same(false, Widget::Update([], $cache, $stamp, fn() => $board), 'nothing to show');
    same(false, Widget::Update($cards, $cache, "$tmp/other.stamp", fn() => throw new \RuntimeException('down')), 'never throws');
    Http::$transport = null;
});

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
