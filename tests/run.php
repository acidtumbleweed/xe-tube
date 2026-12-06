<?php

/*
 * xe-tube's tests: the real database in a temp folder, the network answered by Http::$transport. php tests/run.php
 */

use XeTube\Catalog;
use XeTube\Categories;
use XeTube\Db;
use XeTube\Fetch\Folder;
use XeTube\Fetch\M3u;
use XeTube\Fetch\Rss;
use XeTube\Http;
use XeTube\Lineup;
use XeTube\Media;
use XeTube\Settings;
use XeTube\SourceError;
use XeTube\Sources;
use XeTube\Taste;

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
    ok(count(Lineup::DEFAULTS) >= 80, 'about a cable lineup: ' . count(Lineup::DEFAULTS));
    $cats = [];
    foreach (Lineup::DEFAULTS as $key => [$kind, $name, $config, $category])
    {
        ok(in_array($kind, ['youtube', 'archive'], true), "$key is an official channel or the Archive");
        ok(Categories::Exists($category) && $category !== Categories::ADULT, "$key has a category");
        if ($kind === 'youtube')
            ok(preg_match('~^UC[\w-]{22}$~', $config['channel'] ?? '') === 1, "$key has a channel id");
        $cats[$category] = true;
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

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
