<?php

/*
 * xe-tube's front controller.
 *
 *   GET  /                                    the page's frame (pages/index.html); js/tube.js fills it with views:
 *   GET  /view/{name}[/{id}]?…                a view as HTML, drawn on the server from phpxe pages/view + components
 *        (src/Views.php: home, categories, category/{slug}?page=, live, source/{id}?page=, search?q=, watch/{id},
 *        show/{id} (a show's seasons and episodes; asks TVmaze when it's due), shows, actions/{id}, guide?from=, tv/{number}, channels, channel-form[/{id}], sources, source-row/{id}, settings,
 *        onboarding). Times are in the zone of the cookie `tz` (the page sets it).
 *   GET  /media/{item}                        a file from a folder source (Range requests, for seeking)
 *   GET  /api/home, /api/categories, /api/category/{slug}?page=, /api/live, /api/search?q=, /api/items/{id},
 *        /api/channel/{id}?page= (a source's own page), /api/sources, /api/due, /api/settings
 *   POST /api/sources/add {kind, input, name?, category?, adult?, live?, sort?, search?, key?},
 *        /api/sources/{id} {name?, category?, adult?, enabled?, live?}, /api/sources/{id}/remove,
 *        /api/sources/{id}/refresh, /api/sources/restore, /api/sources/start-over, /api/sources/iptv-org {kind: category|country, code}, /api/sources/more/{key}, /api/marks/{id} {action}, /api/progress/{id} {position, length}, /api/items/{id}/unplayable,
 *        /api/youtube/subscribe {channel, name, category, tv: own|pool:<id>|new:<name>|off}, /api/youtube/place {source, tv},
 *        /api/library/list {kind, q?}, /api/library/preview {options}, /api/library/add {options, name?, category?, channel?},
 *        /api/library/{id} {options, name?} (the library builder: `Library::Options` fields),
 *        /api/settings {…}, /api/forget, /api/pick-folder, /api/open {url}
 *   GET  /api/tv?from=&hours= (the guide), /api/tv/{number} (tuning in), /api/tv/channels
 *   POST /api/tv/channels/arrange {by: category|kind|name}, /api/tv/channels/live {items: [item ids]} (playlist streams as channels), /api/tv/live/check {items} (does each stream play from here: id => online|blocked|offline), /api/tv/live/guide {item, on} (a playlist stream's guide box), /api/tv/channels/add {name, number?, sources, categories, words, order}, /api/tv/channels/{id} {name?, number?,
 *        enabled?, sources?, categories?, words?, order?}, /api/tv/channels/{id}/remove, /api/tv/rebuild
 *   GET  /api/assistant (can xe-agent be used); POST /api/assistant {prompt, history} (src/Assistant.php: a reply and
 *        proposed changes), /api/assistant/apply {action} (one proposal, checked again and carried out)
 *   POST /api/widget (send the For you slideshow to xe-widget's board when it runs; src/Widget.php)
 *   POSTs need header X-Xe-Tube: 1 and a local Host. Answers are JSON; errors {error: message}.
 *
 * Outside phpxe-desktop (php -S, for working on the page), XETUBE_DATA picks the data folder.
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use Phpxe\Desktop\Desktop;
use XeTube\AiError;
use XeTube\Assistant;
use XeTube\Backup;
use XeTube\Catalog;
use XeTube\Categories;
use XeTube\Db;
use XeTube\Media;
use XeTube\Settings;
use XeTube\Shows;
use XeTube\SourceError;
use XeTube\Sources;
use XeTube\Taste;
use XeTube\Tv;
use XeTube\Views;
use XeTube\Widget;

// php -S (working on the page): files under public/ are served as they are.
if (PHP_SAPI === 'cli-server' && ($file = realpath(__DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) !== false
    && is_file($file) && str_starts_with($file, __DIR__ . '/') && !str_ends_with($file, '.php'))
    return false;

require __DIR__ . '/../vendor/autoload.php';

$desktop = Desktop::IsDesktop();
$dataDir = $desktop ? Desktop::DataDir() : (getenv('XETUBE_DATA') ?: __DIR__ . '/../storage/data');
@mkdir($dataDir, 0700, true);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$db = new Db("$dataDir/tube.sqlite");
$sources = new Sources($db);
$taste = new Taste($db);
$settings = new Settings($db, $taste);
$sources->InstallLineup();
$sources->SortAgain();
$sources->ReadPlaylistsAgain();
$sources->MarkClickIn();
$sources->KeyToSettings();
$shows = new Shows($db);
$shows->EnsureTagged();
$catalog = fn() => new Catalog($db, $taste, $settings->Adult(), $settings->HiddenCategories());
$tv = fn() => new Tv($db, $catalog(), $settings->Adult());
$assistant = fn() => Assistant::ForApp($dataDir, $db, $sources, $tv(), $settings->Adult());
$backup = fn() => Backup::ForApp($dataDir, $db);
$views = fn() => new Views(dirname(__DIR__) . '/build', $catalog, $tv, $sources, $settings, $desktop, (string)($_COOKIE['tz'] ?? ''), null, $shows);
$route = fn(string $re) => preg_match($re, $path, $m) ? $m[1] : null;

if ($method === 'GET' || $method === 'HEAD')
{
    try
    {
        switch (true)
        {
            case ($id = $route('~^/media/(\d+)$~')) !== null:
                $file = $catalog()->LocalFile((int)$id);
                if ($file === null)
                    json_out(['error' => 'That file isn\'t there.'], 404);
                session_write_close();
                Media::Serve($file, $_SERVER['HTTP_RANGE'] ?? null);
                exit;
            case ($view = $route('~^/view/([a-z\-]+(?:/[^/]+)?)$~')) !== null:
                if (!is_file(dirname(__DIR__) . '/build/view/home.php'))
                    json_out(['error' => 'Run composer build first.'], 500);
                if (str_starts_with($view, 'guide') || str_starts_with($view, 'tv/'))
                    session_write_close();
                $html = $views()->Draw(rawurldecode($view), $_GET);
                header('Content-Type: text/html; charset=utf-8');
                header('Cache-Control: no-store');
                echo $html;
                exit;
            case $path === '/api/home':
                json_out($catalog()->Home() + ['categories' => $catalog()->Categories(), 'settings' => $settings->All()]);
            case $path === '/api/categories':
                json_out(['categories' => $catalog()->Categories()]);
            case ($slug = $route('~^/api/category/([a-z\-]+)$~')) !== null:
                json_out($catalog()->Category($slug, max(0, (int)($_GET['page'] ?? 0))));
            case $path === '/api/live':
                json_out($catalog()->LiveGuide());
            case $path === '/api/search':
                json_out(['q' => (string)($_GET['q'] ?? ''), 'items' => $catalog()->Search((string)($_GET['q'] ?? ''))]);
            case ($id = $route('~^/api/items/(\d+)$~')) !== null:
                json_out($catalog()->Item((int)$id));
            case ($id = $route('~^/api/channel/(\d+)$~')) !== null:
                json_out($catalog()->Source((int)$id, max(0, (int)($_GET['page'] ?? 0))));
            case $path === '/api/sources':
                $adult = $settings->Adult();
                json_out([
                    'sources' => array_values(array_filter($sources->All(), fn($s) => $adult || !$s['adult'])),
                    'hiddenAdult' => $adult ? 0 : count(array_filter($sources->All(), fn($s) => $s['adult'])),
                    'kinds' => Sources::Kinds($adult),
                    'categories' => Categories::List($adult),
                    'canPickFolder' => $desktop,
                ]);
            case $path === '/api/due':
                json_out(['due' => $sources->Due()]);
            case $path === '/api/settings':
                json_out(['settings' => $settings->All(), 'categories' => Categories::List(true)]);
            case $path === '/api/backup':
                json_out($backup()->State());
            case $path === '/api/tv':
                session_write_close();
                json_out($tv()->Guide(isset($_GET['from']) ? (int)$_GET['from'] : null, (int)($_GET['hours'] ?? 3)));
            case $path === '/api/tv/channels':
                $t = $tv();
                $t->Sync();
                json_out(['channels' => $t->All(), 'orders' => Tv::ORDERS, 'categories' => Categories::List($settings->Adult()),
                    'sources' => array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name']], array_values(array_filter($sources->All(), fn($s) => $settings->Adult() || !$s['adult'])))]);
            case $path === '/api/assistant':
                session_write_close();
                json_out($assistant()->State());
            case ($n = $route('~^/api/tv/(\d+)$~')) !== null:
                session_write_close();
                json_out($tv()->Tune((int)$n));
        }
    }
    catch (SourceError $e)
    {
        json_out(['error' => $e->getMessage()], 404);
    }
    if (str_starts_with($path, '/api/'))
        json_out(['error' => 'No such thing.'], 404);
    if ($path !== '/')
        json_out(['error' => 'No such thing.'], 404);
    if (!is_file(dirname(__DIR__) . '/build/index.php'))
    {
        http_response_code(500);
        echo 'Run composer build first.';
        exit;
    }
    header('Cache-Control: no-store');
    (new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context('index')->Execute();
    exit;
}

if ($method === 'POST' && str_starts_with($path, '/api/'))
{
    $host = preg_replace('~:\d+$~', '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
    if (($_SERVER['HTTP_X_XE_TUBE'] ?? '') !== '1' || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))
        json_out(['error' => 'Not from xe-tube.'], 403);
    $text = (string)file_get_contents('php://input', false, null, 0, 100_001);
    if (strlen($text) > 100_000)
        json_out(['error' => 'The request is too big.'], 413);
    $b = json_decode($text, true);
    $b = is_array($b) ? $b : [];
    try
    {
        switch (true)
        {
            case $path === '/api/widget':
                // "For you" on xe-widget's board (when it runs): the page asks in the background after reading sources.
                session_write_close();
                $sent = $desktop && Widget::Update((new Catalog($db, $taste, false, $settings->HiddenCategories()))->Picks(Widget::SLIDES),
                    Desktop::CacheDir() . '/widget', Desktop::CacheDir() . '/widget.stamp', function () use ($dataDir) {
                        require_once dirname(__DIR__) . '/lib/XeWidget.php';
                        return \XeWidget\Client\XeWidget::Connect(Assistant::APP, 'xe-tube', Widget::DECLARED, "$dataDir/xe-widget.key",
                            'Shows videos picked for you.');
                    });
                json_out(['sent' => $sent]);
            case $path === '/api/sources/add':
                $s = $sources->Add((string)($b['kind'] ?? ''), (string)($b['input'] ?? ''), $b);
                json_out(['source' => $sources->Refresh($s['id'])]);
            case ($key = $route('~^/api/sources/more/([a-z0-9\-]+)$~')) !== null:
                $s = $sources->AddMore($key);
                json_out(['source' => $sources->Refresh($s['id'])]);
            case $path === '/api/youtube/subscribe':
                // A channel found on the YouTube page: added as a source, then put on the TV as asked.
                $channel = (string)($b['channel'] ?? '');
                if (!preg_match('~^UC[\w-]{22}$~', $channel))
                    throw new SourceError('That isn\'t a YouTube channel.');
                $s = $sources->Add('youtube', $channel, ['name' => (string)($b['name'] ?? ''), 'category' => (string)($b['category'] ?? '')]);
                session_write_close();
                $s = $sources->Refresh($s['id']);
                json_out(['source' => $s, 'placed' => $tv()->Place($s['id'], (string)($b['tv'] ?? 'own'))]);
            case $path === '/api/youtube/place':
                json_out(['placed' => $tv()->Place((int)($b['source'] ?? 0), (string)($b['tv'] ?? ''))]);
            case $path === '/api/sources/iptv-org':
                if (!$settings->IptvOrg())
                    throw new SourceError('Turn on community live TV in Settings first.');
                $s = $sources->AddIptvOrg((string)($b['kind'] ?? ''), (string)($b['code'] ?? ''));
                session_write_close();
                json_out(['source' => $sources->Refresh($s['id'])]);
            case $path === '/api/guides/add':
                // A programme guide of the person's: added, then read (a big guide takes a while).
                set_time_limit(300);
                session_write_close();
                json_out(['error' => $tv()->Epg()->Add((string)($b['url'] ?? ''))]);
            case $path === '/api/guides/remove':
                $tv()->Epg()->Remove((string)($b['url'] ?? ''));
                json_out(['ok' => true]);
            case $path === '/api/guides/read':
                set_time_limit(600);
                session_write_close();
                $epg = $tv()->Epg();
                foreach (array_keys($sources->PlaylistGuides()) as $url)
                    $epg->Update($url, true);
                $epg->UpdateAdded(true);
                json_out(['ok' => true]);
            case $path === '/api/tv/channels/arrange':
                json_out(['count' => $tv()->Arrange((string)($b['by'] ?? ''))]);
            case $path === '/api/sources/restore':
                json_out(['added' => $sources->RestoreLineup()]);
            case $path === '/api/sources/start-over':
                json_out(['added' => $sources->StartOver()]);
            case $path === '/api/library/list':
                json_out(['items' => $sources->LibraryList((string)($b['kind'] ?? ''), (string)($b['q'] ?? ''))]);
            case $path === '/api/library/preview':
                if (!$settings->Adult())
                    throw new SourceError('The library is adult only: turn adult content on first.');
                $found = \XeTube\Fetch\Library::Preview((array)($b['options'] ?? []), $sources->LibraryKey());
                json_out(['total' => $found['total'], 'items' => array_map(fn($it) => ['title' => $it['title'], 'thumb' => $it['thumb'],
                    'duration' => $it['duration'] ? \XeTube\Views::Clock($it['duration']) : ''], $found['items'])]);
            case $path === '/api/library/add':
                // A library source from the builder, with its own TV channel unless asked not to.
                $s = $sources->Add('library', '', ['options' => (array)($b['options'] ?? []), 'name' => (string)($b['name'] ?? ''), 'category' => (string)($b['category'] ?? '')]);
                session_write_close();
                $s = $sources->Refresh($s['id']);
                json_out(['source' => $s, 'placed' => $tv()->Place($s['id'], empty($b['channel']) ? 'off' : 'own')]);
            case ($id = $route('~^/api/library/(\d+)$~')) !== null:
                session_write_close();
                json_out(['source' => $sources->UpdateLibrary((int)$id, (array)($b['options'] ?? []), (string)($b['name'] ?? ''))]);
            case ($id = $route('~^/api/sources/(\d+)$~')) !== null:
                json_out(['source' => $sources->Update((int)$id, array_intersect_key($b, array_flip(['name', 'category', 'adult', 'enabled', 'live'])))]);
            case ($id = $route('~^/api/sources/(\d+)/remove$~')) !== null:
                $sources->Remove((int)$id);
                json_out(['ok' => true]);
            case ($id = $route('~^/api/sources/(\d+)/refresh$~')) !== null:
                session_write_close();
                json_out(['source' => $sources->Refresh((int)$id)]);
            case ($id = $route('~^/api/marks/(\d+)$~')) !== null:
                json_out(['mark' => $taste->Mark((int)$id, (string)($b['action'] ?? ''))]);
            case ($id = $route('~^/api/items/(\d+)/unplayable$~')) !== null:
                // The player said YouTube won't play it here (embedding off, a region lock, gone): the TV leaves it out.
                $tv()->Unplayable((int)$id);
                json_out(['ok' => true]);
            case ($id = $route('~^/api/progress/(\d+)$~')) !== null:
                $taste->Progress((int)$id, (float)($b['position'] ?? 0), (float)($b['length'] ?? 0));
                if ((float)($b['position'] ?? 0) > 0)
                    $tv()->Played((int)$id);
                json_out(['ok' => true]);
            case $path === '/api/settings':
                $out = $settings->Save($b);
                // What's planned follows: how far ahead, the breaks, and what may be shown.
                if (array_intersect_key($b, array_flip(['tv_hours', 'tv_ads', 'adult'])))
                    $tv()->Rebuild();
                json_out(['settings' => $out]);
            case $path === '/api/tv/channels/live':
                json_out(['added' => $tv()->AddLive((array)($b['items'] ?? []))]);
            case $path === '/api/tv/live/guide':
                json_out($tv()->LiveGuide((int)($b['item'] ?? 0), (bool)($b['on'] ?? true)));
            case $path === '/api/tv/live/check':
                json_out(['status' => $tv()->CheckStreams((array)($b['items'] ?? []))]);
            case $path === '/api/tv/channels/add':
                json_out(['channel' => $tv()->Create($b)]);
            case ($id = $route('~^/api/tv/channels/(\d+)$~')) !== null:
                json_out(['channel' => $tv()->Update((int)$id, array_intersect_key($b, array_flip(['name', 'number', 'enabled', 'sources', 'categories', 'words', 'order'])))]);
            case ($id = $route('~^/api/tv/channels/(\d+)/remove$~')) !== null:
                $tv()->Remove((int)$id);
                json_out(['ok' => true]);
            case $path === '/api/assistant':
                // xe-agent may wait for the person to approve the request (up to 5 minutes), and look-ups take a moment.
                set_time_limit(0);
                session_write_close();
                try
                {
                    json_out($assistant()->Ask((string)($b['prompt'] ?? ''), is_array($b['history'] ?? null) ? $b['history'] : []));
                }
                catch (AiError $e)
                {
                    json_out(['error' => $e->getMessage(), 'type' => $e->type], $e->status);
                }
            case $path === '/api/assistant/apply':
                set_time_limit(300);
                json_out($assistant()->Apply(is_array($b['action'] ?? null) ? $b['action'] : []));
            case $path === '/api/tv/rebuild':
                $tv()->Rebuild();
                json_out(['ok' => true]);
            case $path === '/api/backup/save':
                set_time_limit(0);
                json_out(['saved' => $backup()->Save(isset($b['drive']) ? (string)$b['drive'] : null)]);
            case $path === '/api/backup/load':
                set_time_limit(0);
                json_out($backup()->Load(isset($b['drive']) ? (string)$b['drive'] : null));
            case $path === '/api/forget':
                $taste->Forget();
                json_out(['ok' => true]);
            case $path === '/api/pick-folder':
                json_out(['path' => $desktop ? Desktop::OpenFolder(['title' => 'Pick a folder of videos']) : null]);
            case $path === '/api/open':
                $url = (string)($b['url'] ?? '');
                if (!preg_match('~^https?://[^\s]+$~i', $url))
                    json_out(['error' => 'Only web addresses open in the browser.'], 422);
                if ($desktop)
                    Desktop::OpenExternal($url);
                json_out(['ok' => $desktop]);
        }
    }
    catch (SourceError $e)
    {
        json_out(['error' => $e->getMessage()], 422);
    }
    json_out(['error' => 'No such thing.'], 404);
}

json_out(['error' => 'No such thing.'], 404);
