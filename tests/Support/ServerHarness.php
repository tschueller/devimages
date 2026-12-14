<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Support;

/** Starts PHP's built-in web server with the real router script and talks to it over HTTP. */
final class ServerHarness
{
    /** @var resource|null */
    private $proc = null;
    public string $base = '';
    public array $env = [];

    /** @param list<string> $phpSettings php.ini settings of the server, e.g. "display_errors=1". */
    public function __construct(array $configOverride = [], bool $withPhotos = true, private array $phpSettings = [])
    {
        $this->env = TestEnv::create($configOverride, $withPhotos);
    }

    public function start(): void
    {
        $root = TestEnv::root();
        // Find a free port by binding port 0 and releasing it.
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $port = (int) explode(':', (string) stream_socket_get_name($sock, false))[1];
        fclose($sock);

        $cmd = [PHP_BINARY];
        foreach ($this->phpSettings as $setting) {
            array_push($cmd, '-d', $setting);
        }
        array_push($cmd, '-S', "127.0.0.1:$port", '-t', $root . '/public', $root . '/dev/router.php');
        $env = array_merge(getenv(), ['DEVIMG_CONFIG' => $this->env['config']]);
        $this->proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $this->env['dir'] . '/server.log', 'a'], 2 => ['file', $this->env['dir'] . '/server.log', 'a']], $pipes, $root, $env);
        if (!is_resource($this->proc)) {
            throw new \RuntimeException('Cannot start PHP built-in server');
        }
        $this->base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 100; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $e, $s, 0.1);
            if ($c !== false) {
                fclose($c);
                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('Server did not start');
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            proc_close($this->proc);
            $this->proc = null;
        }
        TestEnv::removeDir($this->env['dir']);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function request(string $path, array $headers = [], string $method = 'GET'): array
    {
        $ch = curl_init($this->base . $path);
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = "$k: $v";
        }
        $resHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$resHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $resHeaders[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            throw new \RuntimeException('HTTP request failed: ' . curl_error($ch));
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'headers' => $resHeaders, 'body' => (string) $body];
    }
}
