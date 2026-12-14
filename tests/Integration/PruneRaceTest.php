<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Cache\FileCache;
use Tschueller\DevImages\Cache\GenerationPipeline;
use Tschueller\DevImages\Cache\Pruner;
use Tschueller\DevImages\Guard\ConcurrencyLimiter;
use Tschueller\DevImages\Guard\RateLimiter;
use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/** Regression test (review finding M1): a prune run must never invalidate an image that is being served. */
final class PruneRaceTest extends TestCase
{
    public function testResponsesStayCompleteWhileTheCacheIsPrunedContinuously(): void
    {
        $dir = TestEnv::tempDir('race');
        $stop = $dir . '/stop';
        $proc = proc_open([PHP_BINARY, __DIR__ . '/../Support/prune-loop.php', $dir . '/storage', $stop], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        $storage = new Storage($dir . '/storage');
        $cache = new FileCache($storage, 100000000, 1000, 86400);
        $budget = ['burst' => 100000, 'perMinute' => 100000];
        $pipeline = new GenerationPipeline(
            $storage, $cache, new Pruner($storage, $cache, 999999), new RateLimiter($storage, $budget, $budget, 4),
            new ConcurrencyLimiter($storage, 4), true, 10000,
        );
        $payload = str_repeat('IMAGEDATA', 5000);
        $key = hash('sha256', 'race');
        $hits = 0;
        $generated = 0;
        $deadline = microtime(true) + 2.5;
        while (microtime(true) < $deadline) {
            $r = $pipeline->fetch($key, 'png', static fn (): string => $payload, '127.0.0.1');
            $body = $r['bytes'] ?? stream_get_contents($r['handle']);
            if ($r['handle'] !== null) {
                fclose($r['handle']);
            }
            $this->assertSame($payload, $body, 'every response carries the complete image');
            $this->assertSame(strlen($payload), $r['size']);
            $r['hit'] ? $hits++ : $generated++;
        }
        touch($stop);
        $runs = (int) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);
        TestEnv::removeDir($dir);

        $this->assertGreaterThan(20, $runs, 'the pruner really ran concurrently');
        $this->assertGreaterThan(10, $generated, 'entries were removed under the reader and regenerated');
        $this->assertGreaterThan(0, $hits);
    }

    public function testOpenReturnsNullForMissingOrRemovedFiles(): void
    {
        $dir = TestEnv::tempDir('read');
        $cache = new FileCache(new Storage($dir), 1000000, 1000, 3600);
        $key = hash('sha256', 'x');
        $this->assertNull($cache->open($key, 'png'));
        $path = $cache->store($key, 'png', 'DATA');
        $open = $cache->open($key, 'png');
        $this->assertSame(4, $open['size']);
        $this->assertSame('DATA', stream_get_contents($open['handle']));
        fclose($open['handle']);
        unlink($path);
        $this->assertNull($cache->open($key, 'png'), 'a removed file is a miss, not an error');
        TestEnv::removeDir($dir);
    }

    public function testOpenHandleSurvivesRemovalOfTheFile(): void
    {
        $dir = TestEnv::tempDir('open');
        $cache = new FileCache(new Storage($dir), 1000000, 1000, 3600);
        $key = hash('sha256', 'y');
        $path = $cache->store($key, 'png', str_repeat('Z', 5000));
        $open = $cache->open($key, 'png');
        @unlink($path); // POSIX: removed, Windows: refused while open; the open handle must work in both cases
        $this->assertSame(str_repeat('Z', 5000), stream_get_contents($open['handle']));
        fclose($open['handle']);
        TestEnv::removeDir($dir);
    }
}
