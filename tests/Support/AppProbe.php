<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Support;

/** Runs the application in a separate PHP process (tests/Support/render-probe.php) for any copy of its code. */
final class AppProbe
{
    /**
     * Requests $uri from the application copy at $root and returns the arrangement of the delivered image.
     * @return array<string, mixed>
     */
    public static function request(string $root, string $uri): array
    {
        // An argument array (no shell): on Windows escapeshellarg() would turn every "%" of the URI into a space.
        $proc = proc_open([PHP_BINARY, TestEnv::root() . '/tests/Support/render-probe.php', $root, $uri], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $json = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($proc);
        $data = json_decode((string) $json, true);
        if (!is_array($data)) {
            throw new \RuntimeException('probe failed: ' . $json);
        }
        return $data;
    }
}
