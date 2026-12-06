<?php

namespace XeTube;

use XeAgent\Client\XeAgent;
use XeAgent\Client\XeAgentError;
use XeTube\Fetch\Archive;
use XeTube\Fetch\YouTube;

// xe-agent's client, copied from xe-agent (one file, two classes): loaded here, so it never depends on the autoloader.
require_once __DIR__ . '/../lib/XeAgent.php';

/**
 * The assistant, through xe-agent (the person's own local AI gateway: their agents, budgets and approvals). It sees the
 * sources and channels, can look things up by itself (YouTube channel search, Internet Archive collections, what a
 * source offers: `READS`), and proposes changes (`CHANGES`: sources and channels) that the person applies one by one or
 * all at once. The agent answers only in `Schema()`; every action is checked here (`Clean`) and again when applied
 * (`Apply`, with the same functions the page uses). It never turns adult content on, never marks anything adult, and
 * leaves adult results out while adult content is off.
 */
final class Assistant
{
    public const APP = 'com.acidtumbleweed.xetube';
    public const TASK = 'tv-assistant';
    public const TASKS = [
        ['name' => self::TASK, 'label' => 'Organize channels and sources', 'effort' => 'medium', 'needs' => ['schema'],
         'description' => 'Reads your sources and channels, searches YouTube and the Internet Archive, and proposes channels and sources you apply.'],
    ];
    public const READS = ['search_youtube', 'search_archive', 'look_at_source'];
    public const CHANGES = ['add_source', 'update_source', 'remove_source', 'create_channel', 'update_channel', 'remove_channel'];
    public const KINDS = ['youtube', 'archive', 'peertube', 'rss', 'm3u'];
    public const MAX_STEPS = 4;
    public const MAX_PROMPT = 2000;
    public const MAX_ACTIONS = 24;
    public const RESULTS = 8;

    private ?object $agent = null;
    private bool $tried = false;

    /** $connect() returns the connection (an XeAgent, or anything with Ask/Status/Check) or null when xe-agent isn't running. */
    public function __construct(private \Closure $connect, private Db $db, private Sources $sources, private Tv $tv, private bool $adult)
    {
    }

    public static function ForApp(string $dataDir, Db $db, Sources $sources, Tv $tv, bool $adult): self
    {
        return new self(fn() => XeAgent::Connect(self::APP, 'xe-tube', self::TASKS, $dataDir . '/xe-agent.key',
            'Organizes your channels and finds new sources.'), $db, $sources, $tv, $adult);
    }

    private function Agent(): ?object
    {
        if (!$this->tried)
        {
            $this->tried = true;
            try
            {
                $this->agent = ($this->connect)();
            }
            catch (XeAgentError)
            {
                $this->agent = null;
            }
        }
        return $this->agent;
    }

    /** For the page: running (xe-agent answers), status (allowed | pending | blocked), message (what to do when it can't be used). */
    public function State(): array
    {
        $a = $this->Agent();
        if ($a === null)
            return ['running' => false, 'status' => '', 'message' => 'The assistant needs xe-agent: install it from xe-market, start it and add an agent.'];
        $status = $a->Status();
        if ($status === 'allowed')
        {
            try
            {
                $status = (string)($a->Check()['status'] ?? $status);
            }
            catch (XeAgentError)
            {
            }
        }
        return ['running' => true, 'status' => $status, 'message' => match ($status) {
            'allowed' => '',
            'pending' => 'Allow xe-tube in xe-agent first (it\'s waiting in its window).',
            default => 'xe-tube is blocked in xe-agent.',
        }];
    }

    /**
     * One request: the agent may look things up (up to `MAX_STEPS` rounds) before it answers. $history = earlier turns
     * [['ask' => …, 'reply' => …], …].
     * @return array reply, proposals (cleaned change actions, each with `summary`), looked (what it looked up), effort, agent, cost_usd
     */
    public function Ask(string $prompt, array $history = []): array
    {
        $prompt = mb_substr(trim($prompt), 0, self::MAX_PROMPT);
        if ($prompt === '')
            throw new AiError('Say what you\'d like.', 422);
        $a = $this->Agent() ?? throw new AiError('The assistant needs xe-agent: install it from xe-market and start it.', 503);
        $messages = [];
        foreach (array_slice($history, -6) as $turn)
        {
            $ask = mb_substr(trim((string)($turn['ask'] ?? '')), 0, self::MAX_PROMPT);
            $reply = mb_substr(trim((string)($turn['reply'] ?? '')), 0, self::MAX_PROMPT);
            if ($ask !== '' && $reply !== '')
                array_push($messages, ['role' => 'user', 'content' => $ask], ['role' => 'assistant', 'content' => $reply]);
        }
        $messages[] = ['role' => 'user', 'content' => "xe-tube now:\n" . json_encode($this->Context(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . "\n\nWhat the person asks: $prompt"];
        $proposals = [];
        $looked = [];
        $cost = 0.0;
        $r = [];
        for ($step = 1; $step <= self::MAX_STEPS; $step++)
        {
            try
            {
                $r = $a->Ask(self::TASK, $messages, [
                    'system' => self::System($this->adult),
                    'schema' => self::Schema(),
                    'max_tokens' => 8000,
                    'summary' => $step === 1 ? "Channels and sources: $prompt" : "Channels and sources (step $step): $prompt",
                ]);
            }
            catch (XeAgentError $e)
            {
                throw AiError::From($e);
            }
            $cost += (float)($r['cost_usd'] ?? 0);
            if (($r['stop'] ?? '') === 'refusal')
                throw new AiError('The agent wouldn\'t do that.', 422);
            if (!is_array($r['data'] ?? null))
                throw new AiError(($r['stop'] ?? '') === 'max_tokens' ? 'The answer was cut short: try a higher effort in xe-agent.' : 'The agent\'s answer wasn\'t in the expected form.', 502);
            $reads = [];
            foreach (array_slice((array)($r['data']['actions'] ?? []), 0, self::MAX_ACTIONS) as $raw)
            {
                $act = $this->Clean(is_array($raw) ? $raw : []);
                if ($act === null)
                    continue;
                if (in_array($act['type'], self::READS, true))
                    $reads[] = $act;
                else
                    $proposals[] = $act;
            }
            if (!$reads || $step === self::MAX_STEPS)
                break;
            $results = [];
            foreach (array_slice($reads, 0, 4) as $act)
            {
                $looked[] = $act['summary'];
                $results[] = ['looked' => $act['summary'], 'found' => $this->Read($act)];
            }
            $messages[] = ['role' => 'assistant', 'content' => json_encode($r['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            $messages[] = ['role' => 'user', 'content' => "What you looked up:\n" . json_encode($results, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                . ($step === self::MAX_STEPS - 1 ? "\n\nNow answer: no more look-ups." : '')];
        }
        $reply = trim((string)($r['data']['reply'] ?? ''));
        return [
            'reply' => mb_substr($reply, 0, 4000),
            'proposals' => array_values($proposals),
            'looked' => $looked,
            'effort' => (string)($r['effort'] ?? ''),
            'agent' => (string)($r['agent'] ?? ''),
            'cost_usd' => round($cost, 4),
        ];
    }

    /** What the agent sees: categories, sources, channels (compact). */
    public function Context(): array
    {
        $sources = [];
        foreach ($this->sources->All() as $s)
        {
            if ($s['adult'] && !$this->adult)
                continue;
            $sources[] = array_filter(['id' => $s['id'], 'name' => $s['name'], 'kind' => $s['kind'], 'category' => $s['category'] ?: 'each item sorted',
                'items' => $s['items'], 'off' => $s['enabled'] ? null : true, 'live' => $s['live'] ?: null, 'error' => $s['error']], fn($v) => $v !== null);
        }
        $this->tv->Sync();
        $channels = [];
        foreach ($this->tv->All() as $c)
            $channels[] = array_filter(['id' => $c['id'], 'number' => $c['number'], 'name' => $c['name'], 'kind' => $c['kind'],
                'source_id' => $c['sourceId'], 'rules' => $c['kind'] === 'mix' ? $c['rules'] : null, 'off' => $c['off'] ? true : null], fn($v) => $v !== null);
        $cats = [];
        foreach (Categories::List($this->adult) as $c)
            $cats[$c['slug']] = $c['label'];
        return ['categories' => $cats, 'sources' => $sources, 'channels' => $channels, 'channel_orders' => array_keys(Tv::ORDERS)];
    }

    // region actions

    /**
     * An action from the agent (or sent back by the page) checked and normalised, with a `summary` for the person; null
     * when it can't be done.
     */
    public function Clean(array $a): ?array
    {
        $type = (string)($a['type'] ?? '');
        $str = fn($k, $max = 200) => mb_substr(trim((string)($a[$k] ?? '')), 0, $max);
        $id = (int)($a['id'] ?? 0);
        $category = $str('category', 40);
        if ($category !== '' && (!Categories::Exists($category) || $category === Categories::ADULT))
            $category = '';
        $reason = $str('reason', 300);
        $out = ['type' => $type, 'reason' => $reason];
        switch ($type)
        {
            case 'search_youtube':
            case 'search_archive':
                $q = $str('query', 120);
                if ($q === '')
                    return null;
                return $out + ['query' => $q, 'summary' => ($type === 'search_youtube' ? 'YouTube channels' : 'Internet Archive collections') . " for “{$q}”"];
            case 'look_at_source':
                $s = $this->Source($id);
                return $s === null ? null : $out + ['id' => $id, 'summary' => "What {$s['name']} offers"];
            case 'add_source':
                $kind = (string)($a['kind'] ?? '');
                $input = $str('input', 500);
                if (!in_array($kind, self::KINDS, true) || $input === '')
                    return null;
                $name = $str('name', 120);
                return $out + ['kind' => $kind, 'input' => $input, 'name' => $name, 'category' => $category, 'live' => $kind === 'youtube' && !empty($a['live']),
                    'summary' => 'Add ' . (Sources::KINDS[$kind][0] ?? $kind) . ': ' . ($name !== '' ? $name : $input) . ($category !== '' ? ' (' . Categories::Label($category) . ')' : '')];
            case 'update_source':
                $s = $this->Source($id);
                if ($s === null)
                    return null;
                $f = [];
                if ($str('name', 120) !== '' && $str('name', 120) !== $s['name'])
                    $f['name'] = $str('name', 120);
                if (($a['category'] ?? '') !== '' && $category !== '' && $category !== $s['category'])
                    $f['category'] = $category;
                if (in_array($a['enabled'] ?? '', ['on', 'off'], true) && ($a['enabled'] === 'on') !== $s['enabled'])
                    $f['enabled'] = $a['enabled'] === 'on';
                if (!$f)
                    return null;
                $what = [];
                if (isset($f['name']))
                    $what[] = "rename to {$f['name']}";
                if (isset($f['category']))
                    $what[] = 'move to ' . Categories::Label($f['category']);
                if (isset($f['enabled']))
                    $what[] = $f['enabled'] ? 'switch on' : 'switch off';
                return $out + ['id' => $id] + $f + ['summary' => ucfirst("{$s['name']}: " . implode(', ', $what))];
            case 'remove_source':
                $s = $this->Source($id);
                return $s === null ? null : $out + ['id' => $id, 'summary' => "Remove the source {$s['name']}"];
            case 'create_channel':
            case 'update_channel':
                $rules = Tv::CleanRules(['sources' => array_filter((array)($a['sources'] ?? []), fn($v) => $this->Source((int)$v) !== null),
                    'categories' => array_diff((array)($a['categories'] ?? []), [Categories::ADULT]), 'words' => (array)($a['words'] ?? []), 'order' => (string)($a['order'] ?? 'shuffle')]);
                $number = max(0, min(9999, (int)($a['number'] ?? 0)));
                $name = $str('name', 120);
                if ($type === 'create_channel')
                {
                    if ($name === '' || (!$rules['sources'] && !$rules['categories'] && !$rules['words']))
                        return null;
                    return $out + ['name' => $name, 'number' => $number] + $rules + ['summary' => "New channel" . ($number ? " $number" : '') . ": $name"];
                }
                $c = $this->tv->Get($id);
                if ($c === null)
                    return null;
                $f = [];
                if ($name !== '' && $name !== $c['name'])
                    $f['name'] = $name;
                if ($number && $number !== $c['number'])
                    $f['number'] = $number;
                if (in_array($a['enabled'] ?? '', ['on', 'off'], true) && ($a['enabled'] === 'on') === $c['off'])
                    $f['enabled'] = $a['enabled'] === 'on';
                if ($c['kind'] === 'mix' && ($rules['sources'] || $rules['categories'] || $rules['words']) && $rules != $c['rules'])
                    $f += $rules;
                if (!$f)
                    return null;
                $what = [];
                if (isset($f['name']))
                    $what[] = "rename to {$f['name']}";
                if (isset($f['number']))
                    $what[] = "move to {$f['number']}";
                if (isset($f['enabled']))
                    $what[] = $f['enabled'] ? 'put on the TV' : 'take off the TV';
                if (isset($f['order']))
                    $what[] = 'change what it shows';
                return $out + ['id' => $id] + $f + ['summary' => "Channel {$c['number']} {$c['name']}: " . implode(', ', $what)];
            case 'remove_channel':
                $c = $this->tv->Get($id);
                if ($c === null)
                    return null;
                return $out + ['id' => $id, 'summary' => $c['kind'] === 'mix' ? "Remove channel {$c['number']} {$c['name']}" : "Take channel {$c['number']} {$c['name']} off the TV"];
        }
        return null;
    }

    /** Carries out a change the person applied (checked again first). Returns a message, and what it made or changed. */
    public function Apply(array $raw): array
    {
        $a = $this->Clean($raw);
        if ($a === null || !in_array($a['type'], self::CHANGES, true))
            throw new SourceError('That change can\'t be made (any more).');
        switch ($a['type'])
        {
            case 'add_source':
                $s = $this->sources->Add($a['kind'], $a['input'], ['name' => $a['name'], 'category' => $a['category'], 'live' => $a['live']]);
                $s = $this->sources->Refresh($s['id']);
                return ['message' => $s['error'] ? "Added {$s['name']}, but it couldn't be read yet: {$s['error']}" : "Added {$s['name']}: " . $s['items'] . ' items.', 'source' => $s];
            case 'update_source':
                $s = $this->sources->Update($a['id'], array_intersect_key($a, array_flip(['name', 'category', 'enabled'])));
                return ['message' => "Changed {$s['name']}.", 'source' => $s];
            case 'remove_source':
                $this->sources->Remove($a['id']);
                return ['message' => 'Removed.'];
            case 'create_channel':
                $c = $this->tv->Create($a, 'agent');
                return ['message' => "Channel {$c['number']} {$c['name']} is on the TV.", 'channel' => $c];
            case 'update_channel':
                $c = $this->tv->Update($a['id'], array_intersect_key($a, array_flip(['name', 'number', 'enabled', 'sources', 'categories', 'words', 'order'])));
                return ['message' => "Changed channel {$c['number']} {$c['name']}.", 'channel' => $c];
            case 'remove_channel':
                $this->tv->Remove($a['id']);
                return ['message' => 'Done.'];
        }
        throw new SourceError('That change can\'t be made.');
    }

    /** A look-up the agent asked for, run here: what it finds (adult results left out while adult content is off). */
    public function Read(array $a): array
    {
        try
        {
            switch ($a['type'])
            {
                case 'search_youtube':
                    $have = $this->Have('youtube', 'channel');
                    return array_values(array_map(fn($c) => $c + (isset($have[$c['channel']]) ? ['already_source_id' => $have[$c['channel']]] : []),
                        array_filter(YouTube::SearchChannels($a['query'], self::RESULTS), fn($c) => $this->adult || !Categories::LooksAdult($c['name'] . ' ' . $c['about']))));
                case 'search_archive':
                    $have = $this->Have('archive', 'collection');
                    return array_values(array_map(fn($c) => $c + (isset($have[$c['collection']]) ? ['already_source_id' => $have[$c['collection']]] : []),
                        array_filter(Archive::SearchCollections($a['query'], self::RESULTS), fn($c) => $this->adult || !Categories::LooksAdult($c['collection'] . ' ' . $c['name'] . ' ' . $c['about']))));
                case 'look_at_source':
                    $rows = $this->db->All('SELECT i.title, i.category, i.duration, i.type FROM items i JOIN sources s ON s.id = i.source_id LEFT JOIN marks m ON m.item_id = i.id WHERE '
                        . Catalog::Filter($this->adult) . ' AND i.source_id = ? ORDER BY i.ord LIMIT 20', [$a['id']]);
                    return array_map(fn($r) => ['title' => $r['title'], 'category' => $r['category'], 'minutes' => (int)round($r['duration'] / 60), 'live' => $r['type'] === 'live' ?: null], $rows);
            }
        }
        catch (SourceError $e)
        {
            return ['error' => $e->getMessage()];
        }
        return [];
    }

    /** config value (channel id, collection) => source id, for one kind. */
    private function Have(string $kind, string $key): array
    {
        $out = [];
        foreach ($this->db->All('SELECT id, config FROM sources WHERE kind = ?', [$kind]) as $s)
            if (isset(($c = json_decode($s['config'], true) ?: [])[$key]))
                $out[(string)$c[$key]] = (int)$s['id'];
        return $out;
    }

    private function Source(int $id): ?array
    {
        $s = $id > 0 ? $this->sources->Get($id) : null;
        return $s === null || ($s['adult'] && !$this->adult) ? null : $s;
    }

    // endregion

    // region the format

    /** Every field required ("" / 0 / [] when unused): optional fields make the format slow to compile. */
    public static function Schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'reply' => ['type' => 'string'],
                'actions' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => [...self::READS, ...self::CHANGES]],
                        'id' => ['type' => 'integer'],
                        'query' => ['type' => 'string'],
                        'kind' => ['type' => 'string', 'enum' => ['', ...self::KINDS]],
                        'input' => ['type' => 'string'],
                        'name' => ['type' => 'string'],
                        'number' => ['type' => 'integer'],
                        'category' => ['type' => 'string'],
                        'live' => ['type' => 'boolean'],
                        'enabled' => ['type' => 'string', 'enum' => ['', 'on', 'off']],
                        'sources' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'categories' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'words' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'order' => ['type' => 'string', 'enum' => ['', ...array_keys(Tv::ORDERS)]],
                        'reason' => ['type' => 'string'],
                    ],
                    'required' => ['type', 'id', 'query', 'kind', 'input', 'name', 'number', 'category', 'live', 'enabled', 'sources', 'categories', 'words', 'order', 'reason'],
                    'additionalProperties' => false,
                ]],
            ],
            'required' => ['reply', 'actions'],
            'additionalProperties' => false,
        ];
    }

    public static function System(bool $adult): string
    {
        return "You are the assistant in xe-tube, a TV app on the person's computer. It reads sources (YouTube channels and playlists, "
            . "Internet Archive collections, PeerTube sites, video feeds, IPTV playlists, folders) and shows them as categories and as "
            . "numbered TV channels with schedules: each source is a channel, and a mix channel shows what some sources, categories or "
            . "words have in common. You help organise channels, make new ones, and find and add sources.\n\n"
            . "Each message starts with xe-tube's state (categories, sources with ids, channels with ids and numbers). You answer with "
            . "`reply` (a few plain sentences to the person: what you found, what you propose and why) and `actions`. Every field of "
            . "an action is required: use \"\", 0, false or [] for the ones its type doesn't use.\n\n"
            . "Look-ups run at once and their results come back to you in the next message (then answer again):\n"
            . "- search_youtube {query}: YouTube channels (id UC…, name, handle, subscribers, about).\n"
            . "- search_archive {query}: Internet Archive film/TV collections (collection id, name, item count).\n"
            . "- look_at_source {id}: the first 20 things a source offers.\n"
            . "Changes are only proposals: the person applies each. Propose them only when you know enough:\n"
            . "- add_source {kind, input, name, category, live}: kind youtube (input = the channel id UC… or a playlist address; live "
            . "true only for a channel that streams around the clock), archive (input = the collection id), peertube (the site or "
            . "channel address), rss (a feed address), m3u (a playlist address the person gave you). category = one of the category "
            . "slugs, or \"\" to sort each video by itself.\n"
            . "- update_source {id, name, category, enabled on|off}, remove_source {id}.\n"
            . "- create_channel {name, number (0 = next free), sources (ids), categories (slugs), words, order}: it shows what any of "
            . "the sources or categories offer, narrowed to titles or tags with one of the words when there are words. Order: "
            . "shuffle, newest, oldest, or source.\n"
            . "- update_channel {id, name, number, enabled on|off, and for a mix sources/categories/words/order}; remove_channel {id} "
            . "(a source's own channel is only taken off the TV).\n\n"
            . "Rules: only propose sources that are official and legal to watch: a network's, studio's or creator's own channel, "
            . "public-domain collections on the Internet Archive, feeds the publisher offers. Never unofficial re-uploads, pirated "
            . "films or IPTV lists of unknown rights. Search before proposing a YouTube channel you don't have the id of; never "
            . "make up ids. Don't propose a source that is already there (results say already_source_id). "
            . ($adult ? 'The person has adult content on; still never add adult sources unless they ask for them by name.'
                : 'Adult content is off: never propose adult sources or channels.')
            . ' Keep proposals to what was asked; if you need to know more, ask in `reply` with no actions.';
    }

    // endregion
}
