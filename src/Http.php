<?php

namespace XeTube;

/**
 * GETs for the sources: http(s) only, a size cap, redirects followed, a short timeout. `browser` sends an ordinary
 * browser's User-Agent (YouTube's channel pages answer it with the data we read; feeds and APIs get xe-tube's own).
 * Tests set `$transport` (fn(string $url, array $headers): array{status: int, body: string}).
 */
final class Http
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const AGENT = 'xe-tube/0.1 (+https://github.com/acidtumbleweed/xe-tube)';
    public const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

    /** @var (callable(string, array): array{status: int, body: string})|null */
    public static $transport = null;

    /**
     * The body of a 2xx answer; anything else throws SourceError with a message for the person. $extra = more headers
     * (an API key): a request carrying them never follows a redirect, so they only go to the host named.
     */
    public static function Get(string $url, bool $browser = false, int $timeout = 20, array $extra = []): string
    {
        if (!preg_match('~^https?://[^/\s]+~i', $url))
            throw new SourceError('Only http:// and https:// addresses can be read.');
        $r = self::Answer($url, $browser, $timeout, $extra);
        if ($r['status'] === 404)
            throw new SourceError('Not found (404): ' . self::Short($url));
        if ($r['status'] < 200 || $r['status'] >= 300)
            throw new SourceError(($r['status'] ? "The server answered {$r['status']}" : 'No answer') . ': ' . self::Short($url));
        return $r['body'];
    }

    /** A GET's status and body, whatever the status (0 = no answer). */
    public static function Answer(string $url, bool $browser = false, int $timeout = 20, array $extra = []): array
    {
        if (!preg_match('~^https?://[^/\s]+~i', $url))
            throw new SourceError('Only http:// and https:// addresses can be read.');
        $headers = ['User-Agent: ' . ($browser ? self::BROWSER : self::AGENT), 'Accept-Language: en'];
        if ($browser)
            $headers[] = 'Cookie: CONSENT=YES+1';
        foreach ($extra as $line)
            $headers[] = str_replace(["\r", "\n"], '', (string)$line);
        return self::$transport !== null ? (self::$transport)($url, $headers) : self::Fetch($url, $headers, $timeout, $extra === []);
    }

    /**
     * Whether a stream answers, reading only its start (a live stream never ends): status and up to $bytes of the body,
     * within $timeout seconds. Tests: `$transport` too.
     */
    public static function Probe(string $url, int $timeout = 6, int $bytes = 16384): array
    {
        if (!preg_match('~^https?://[^/\s]+~i', $url))
            return ['status' => 0, 'body' => ''];
        $headers = ['User-Agent: ' . self::BROWSER, 'Accept: */*'];
        if (self::$transport !== null)
        {
            $r = (self::$transport)($url, $headers);
            return ['status' => $r['status'], 'body' => substr($r['body'], 0, $bytes)];
        }
        $http = ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => $timeout, 'ignore_errors' => true,
            'follow_location' => 1, 'max_redirects' => 5, 'protocol_version' => 1.1];
        if (($proxy = self::Proxy($url)) !== null)
            $http += ['proxy' => $proxy, 'request_fulluri' => str_starts_with(strtolower($url), 'http:')];
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        if (is_file((string)getenv('SSL_CERT_FILE')))
            $ssl['cafile'] = getenv('SSL_CERT_FILE');
        $was = ini_set('default_socket_timeout', (string)$timeout);
        $h = @fopen($url, 'r', false, stream_context_create(['http' => $http, 'ssl' => $ssl]));
        if ($was !== false)
            ini_set('default_socket_timeout', $was);
        if ($h === false)
            return ['status' => 0, 'body' => ''];
        stream_set_timeout($h, $timeout);
        $body = (string)fread($h, $bytes);
        $meta = stream_get_meta_data($h);
        fclose($h);
        $status = 0;
        foreach ($meta['wrapper_data'] ?? [] as $line)
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string)$line, $m))
                $status = (int)$m[1];
        return ['status' => $status, 'body' => $body];
    }

    /**
     * A GET saved to $file (for big answers, like a programme guide): 2xx only, at most $max bytes, else SourceError.
     * Tests: `$transport` too.
     */
    public static function Download(string $url, string $file, int $max, int $timeout = 60): void
    {
        if (!preg_match('~^https?://[^/\s]+~i', $url))
            throw new SourceError('Only http:// and https:// addresses can be read.');
        $headers = ['User-Agent: ' . self::AGENT];
        if (self::$transport !== null)
        {
            $r = (self::$transport)($url, $headers);
            if ($r['status'] < 200 || $r['status'] >= 300)
                throw new SourceError(($r['status'] ? "The server answered {$r['status']}" : 'No answer') . ': ' . self::Short($url));
            file_put_contents($file, $r['body']);
            return;
        }
        $http = ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => $timeout, 'ignore_errors' => true,
            'follow_location' => 1, 'max_redirects' => 5, 'protocol_version' => 1.1];
        if (($proxy = self::Proxy($url)) !== null)
            $http += ['proxy' => $proxy, 'request_fulluri' => str_starts_with(strtolower($url), 'http:')];
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        if (is_file((string)getenv('SSL_CERT_FILE')))
            $ssl['cafile'] = getenv('SSL_CERT_FILE');
        $h = @fopen($url, 'r', false, stream_context_create(['http' => $http, 'ssl' => $ssl]));
        if ($h === false)
            throw new SourceError('No answer: ' . self::Short($url));
        $status = 0;
        foreach (stream_get_meta_data($h)['wrapper_data'] ?? [] as $line)
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string)$line, $m))
                $status = (int)$m[1];
        if ($status < 200 || $status >= 300)
        {
            fclose($h);
            throw new SourceError(($status ? "The server answered $status" : 'No answer') . ': ' . self::Short($url));
        }
        $out = fopen($file, 'w');
        $n = stream_copy_to_stream($h, $out, $max + 1);
        fclose($h);
        fclose($out);
        if ($n === false || $n > $max)
            throw new SourceError('That answer is too big to read: ' . self::Short($url));
    }

    /** JSON from a GET, as an array. */
    public static function Json(string $url, array $extra = []): array
    {
        $data = json_decode(self::Get($url, false, 20, $extra), true);
        if (!is_array($data))
            throw new SourceError('That didn\'t answer with JSON: ' . self::Short($url));
        return $data;
    }

    private static function Fetch(string $url, array $headers, int $timeout, bool $follow = true): array
    {
        $http = ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => $timeout, 'ignore_errors' => true,
            'follow_location' => $follow ? 1 : 0, 'max_redirects' => 5, 'protocol_version' => 1.1];
        if (($proxy = self::Proxy($url)) !== null)
            $http += ['proxy' => $proxy, 'request_fulluri' => str_starts_with(strtolower($url), 'http:')];
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        if (is_file((string)getenv('SSL_CERT_FILE')))
            $ssl['cafile'] = getenv('SSL_CERT_FILE');
        $ctx = stream_context_create(['http' => $http, 'ssl' => $ssl]);
        $h = @fopen($url, 'r', false, $ctx);
        if ($h === false)
            return ['status' => 0, 'body' => ''];
        $body = (string)stream_get_contents($h, self::MAX_BYTES + 1);
        $meta = stream_get_meta_data($h);
        fclose($h);
        if (strlen($body) > self::MAX_BYTES)
            throw new SourceError('That answer is too big to read: ' . self::Short($url));
        // The last status line (after redirects) is the answer's.
        $status = 0;
        foreach ($meta['wrapper_data'] ?? [] as $line)
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string)$line, $m))
                $status = (int)$m[1];
        return ['status' => $status, 'body' => $body];
    }

    /** The proxy the environment names for this address (HTTPS_PROXY / HTTP_PROXY, minus NO_PROXY), as tcp://host:port. */
    private static function Proxy(string $url): ?string
    {
        $https = str_starts_with(strtolower($url), 'https:');
        $p = (string)($https ? (getenv('HTTPS_PROXY') ?: getenv('https_proxy')) : (getenv('HTTP_PROXY') ?: getenv('http_proxy')));
        if ($p === '' || !preg_match('~^(?:https?://)?([^/:@\s]+):(\d+)/?$~i', $p, $m))
            return null;
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        foreach (explode(',', (string)(getenv('NO_PROXY') ?: getenv('no_proxy'))) as $skip)
        {
            $skip = ltrim(strtolower(trim($skip)), '.');
            if ($skip !== '' && ($skip === '*' || $host === $skip || str_ends_with($host, ".$skip")))
                return null;
        }
        return "tcp://$m[1]:$m[2]";
    }

    public static function Short(string $url): string
    {
        $url = preg_replace('~[?#].*$~', '', $url);
        return strlen($url) > 80 ? substr($url, 0, 77) . '…' : $url;
    }
}
