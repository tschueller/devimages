<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Cache\FileCache;
use Tschueller\DevImages\Cache\GenerationPipeline;
use Tschueller\DevImages\Cache\Pruner;
use Tschueller\DevImages\Guard\ConcurrencyLimiter;
use Tschueller\DevImages\Guard\RateLimiter;
use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Http\Response;
use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Support\StorageException;
use Tschueller\DevImages\Tests\Support\FaultyFs;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/** Resource protection of the pipeline: budgets, slots, bookkeeping files, memory use of cache hits. */
final class ResourceGuardTest extends TestCase
{
    private string $dir;
    private Storage $storage;

    protected function setUp(): void
    {
        $this->dir = TestEnv::tempDir('guard');
        $this->storage = new Storage($this->dir);
    }

    protected function tearDown(): void
    {
        FaultyFs::reset();
        TestEnv::removeDir($this->dir);
    }

    /** A limiter with the same burst and rate, per client and for all clients. */
    private function limiter(int $perClient, int $global, ?Storage $storage = null): RateLimiter
    {
        return new RateLimiter(
            $storage ?? $this->storage,
            ['burst' => $perClient, 'perMinute' => $perClient],
            ['burst' => $global, 'perMinute' => $global],
            4,
        );
    }

    /** The pipeline with every mechanism active and a short wait. */
    private function pipeline(int $perClient, int $global, ?Storage $storage = null, int $slots = 4, int $waitMs = 100): GenerationPipeline
    {
        $storage ??= $this->storage;
        $cache = new FileCache($storage, 100000000, 1000, 86400);
        return new GenerationPipeline($storage, $cache, new Pruner($storage, $cache, 999999), $this->limiter($perClient, $global, $storage), new ConcurrencyLimiter($storage, $slots), true, $waitMs);
    }

    /** @return int HTTP status a generation would end with */
    private static function outcome(callable $request): int
    {
        try {
            $request();
            return 200;
        } catch (ApiException $e) {
            return $e->status;
        }
    }

    /** Status of one raster request; closes the handle of a cache hit. */
    private static function raster(GenerationPipeline $p, string $name, string $ip = '10.0.0.1'): int
    {
        return self::outcome(static function () use ($p, $name, $ip): void {
            $r = $p->fetch(hash('sha256', $name), 'png', static fn (): string => 'IMG', $ip);
            if ($r['handle'] !== null) {
                fclose($r['handle']);
            }
        });
    }

    /** Cacheable SVG uses the SVG budget. Its hits still work when both budgets are exhausted. */
    public function testCachedSvgUsesSeparateBudget(): void
    {
        $p = $this->pipeline(1, 10);
        $this->assertSame(200, self::raster($p, 'first'));
        $this->assertSame(429, self::raster($p, 'second'));
        $fetch = static fn (int $i): array => $p->fetch(hash('sha256', "svg-$i"), 'svg', static fn (): string => '<svg/>', '10.0.0.1');
        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($fetch($i)['hit']);
        }
        $this->assertSame(429, self::outcome(static fn () => $fetch(4)));
        $hit = $fetch(0);
        $this->assertTrue($hit['hit']);
        fclose($hit['handle']);
    }

    public function testBurstIsAvailableAtOnceAndRefillsAtTheRate(): void
    {
        $limiter = new RateLimiter($this->storage, ['burst' => 3, 'perMinute' => 60], null, 4);
        for ($i = 0; $i < 3; $i++) {
            $this->assertNull($limiter->take('10.0.0.1', false, true));
        }
        $this->assertSame(['global' => false, 'wait' => 1], $limiter->take('10.0.0.1', false, true), 'one token per second');

        $bucket = glob($this->dir . '/ratelimit/c-*')[0];
        file_put_contents($bucket, sprintf('0.000|%.3f', microtime(true) - 2)); // two seconds later
        $this->assertNull($limiter->take('10.0.0.1', false, true));
        $this->assertNull($limiter->take('10.0.0.1', false, true));
        $this->assertNotNull($limiter->take('10.0.0.1', false, true));

        file_put_contents($bucket, sprintf('0.000|%.3f', microtime(true) - 3600)); // long idle: full, not more
        for ($i = 0; $i < 3; $i++) {
            $this->assertNull($limiter->take('10.0.0.1', false, true));
        }
        $this->assertNotNull($limiter->take('10.0.0.1', false, true));
    }

    public function testSvgBudgetIsTheRasterBudgetTimesTheFactor(): void
    {
        $limiter = new RateLimiter($this->storage, ['burst' => 2, 'perMinute' => 1], null, 3);
        for ($i = 0; $i < 6; $i++) {
            $this->assertNull($limiter->take('10.0.0.1', true, true), "SVG $i");
        }
        $this->assertNotNull($limiter->take('10.0.0.1', true, true));
    }

    /** The stored time is rounded and can lie just after the next request; that must not cost a part of a token. */
    public function testBucketTimestampInTheFutureDoesNotCostTokens(): void
    {
        $limiter = new RateLimiter($this->storage, null, ['burst' => 2, 'perMinute' => 2], null);
        // one second ahead instead of less than a millisecond, so that the result does not depend on the machine
        file_put_contents($this->storage->dir('ratelimit') . '/global', sprintf('1.000|%.3f', microtime(true) + 1));
        $this->assertNull($limiter->take('10.0.0.1', false, true));
    }

    public function testCheckingTakesNothingAndWritesNoBucket(): void
    {
        $limiter = $this->limiter(1, 1);
        $this->assertNull($limiter->take('10.0.0.1', false, false));
        $this->assertNull($limiter->take('10.0.0.1', false, false));
        $this->assertSame([], glob($this->dir . '/ratelimit/*'));
    }

    public function testGlobalRejectionDoesNotCostTheClientAToken(): void
    {
        $limiter = new RateLimiter($this->storage, ['burst' => 1, 'perMinute' => 1], ['burst' => 1, 'perMinute' => 1], 4);
        $this->assertNull($limiter->take('10.0.0.1', false, true)); // empties the global budget
        $this->assertTrue($limiter->take('10.0.0.2', false, true)['global']);
        unlink($this->dir . '/ratelimit/global');
        $this->assertNull($limiter->take('10.0.0.2', false, true), 'the client token is still there');
    }

    public function testRequestWithoutSlotKeepsItsBudget(): void
    {
        $slots = new ConcurrencyLimiter($this->storage, 1);
        $held = $slots->acquire(0);
        $p = $this->pipeline(1, 1, slots: 1);
        $this->assertSame(503, self::raster($p, 'a'));
        $this->assertSame(503, self::outcome(static fn () => $p->generateUncached(static fn (): string => '<svg/>', '10.0.0.1')));
        $this->assertSame([], glob($this->dir . '/ratelimit/*'), 'nothing was taken');
        $slots->release($held);
        $this->assertSame(200, self::raster($p, 'a'));
    }

    public function testExhaustedBudgetIsRejectedWithoutQueuingForASlot(): void
    {
        $p = $this->pipeline(1, 100, slots: 1, waitMs: 3000);
        $this->assertSame(200, self::raster($p, 'a'));
        $held = (new ConcurrencyLimiter($this->storage, 1))->acquire(0);
        $start = microtime(true);
        $this->assertSame(429, self::raster($p, 'b'));
        $this->assertLessThan(1.5, microtime(true) - $start);
        (new ConcurrencyLimiter($this->storage, 1))->release($held);
    }

    public function testCacheHitsCostNoBudget(): void
    {
        $p = $this->pipeline(2, 100);
        $this->assertSame(200, self::raster($p, 'a'));
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(200, self::raster($p, 'a'));
        }
        $this->assertSame(200, self::raster($p, 'b'), 'the second token is still there');
        $this->assertSame(429, self::raster($p, 'c'));
    }

    public function testGlobalSvgBudgetLimitsAllClientsTogether(): void
    {
        $p = $this->pipeline(100, 1); // global raster budget 1 -> SVG budget 4
        $codes = [];
        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4', '10.0.0.5'] as $ip) {
            $codes[] = self::outcome(static fn () => $p->generateUncached(static fn (): string => '<svg/>', $ip));
        }
        $this->assertSame([200, 200, 200, 200, 503], $codes);
    }

    public function testSvgBudgetsAreIndependentOfTheRasterBudget(): void
    {
        $p = $this->pipeline(100, 1);
        $this->assertSame(200, self::raster($p, 'a'));
        $this->assertSame(503, self::raster($p, 'b'), 'raster budget exhausted');
        $this->assertSame('<svg/>', $p->generateUncached(static fn (): string => '<svg/>', '10.0.0.1'), 'SVG keeps working');
    }

    public function testIdleClientBucketsAreRemovedAfterTheyRefilled(): void
    {
        $dir = $this->storage->dir('ratelimit');
        // burst 100 at 100 per minute refills within a minute
        file_put_contents($dir . '/c-idle', '1.000|1.000');
        touch($dir . '/c-idle', time() - 90);
        file_put_contents($dir . '/c-busy', '1.000|1.000');
        touch($dir . '/c-busy', time() - 30);
        $this->pipeline(100, 100)->generateUncached(static fn (): string => '<svg/>', '10.0.0.1');
        $this->assertFileDoesNotExist($dir . '/c-idle', 'removed although no raster image was generated');
        $this->assertFileExists($dir . '/c-busy');
    }

    public function testUnusableStorageNeverBypassesTheProtection(): void
    {
        $file = $this->dir . '/not-a-directory';
        file_put_contents($file, 'x');
        $p = $this->pipeline(100, 100, new Storage($file));
        $generated = 0;
        $generate = static function () use (&$generated): string {
            $generated++;
            return 'IMG';
        };
        foreach ([fn () => $p->generateUncached($generate, '10.0.0.1'), fn () => $p->fetch(hash('sha256', 'a'), 'png', $generate, '10.0.0.1')] as $request) {
            try {
                $request();
                $this->fail('nothing may be generated unprotected');
            } catch (StorageException) {
            }
        }
        $this->assertSame(0, $generated);
    }

    public function testBucketThatCannotBeWrittenStopsGeneration(): void
    {
        $p = $this->pipeline(100, 100, new Storage(FaultyFs::wrap($this->dir)));
        FaultyFs::$diskFull = '#/ratelimit/#';
        $this->expectException(StorageException::class);
        $p->generateUncached(static fn (): string => '<svg/>', '10.0.0.1');
    }

    public function testSwitchedOffProtectionTouchesNoFiles(): void
    {
        $p = new GenerationPipeline($this->storage, null, null, null, null, false, 100);
        $this->assertSame('IMG', $p->fetch(hash('sha256', 'a'), 'png', static fn (): string => 'IMG', '10.0.0.1')['bytes']);
        $this->assertSame('<svg/>', $p->generateUncached(static fn (): string => '<svg/>', '10.0.0.1'));
        $this->assertSame(['.', '..'], scandir($this->dir));
    }

    public function testCacheHitDoesNotLoadTheFileIntoMemory(): void
    {
        $cache = new FileCache($this->storage, 100000000, 1000, 86400);
        $key = hash('sha256', 'big');
        $cache->store($key, 'png', str_repeat('x', 6000000));
        $p = $this->pipeline(100, 100);

        gc_collect_cycles();
        $before = memory_get_usage();
        $r = $p->fetch($key, 'png', static fn (): string => 'unused', '10.0.0.1');
        $held = memory_get_usage() - $before;
        $this->assertTrue($r['hit']);
        $this->assertSame(6000000, $r['size']);
        $this->assertLessThan(500000, $held, 'a hit holds a file handle, not the 6 MB body');

        // GET streams the complete body; HEAD sends none and still closes the handle
        $response = Response::stream($r['handle'], $r['size'], 'image/png');
        ob_start();
        $response->send();
        $this->assertSame(6000000, strlen((string) ob_get_clean()));
        $this->assertNull($response->stream);

        $again = $p->fetch($key, 'png', static fn (): string => 'unused', '10.0.0.1');
        $head = Response::stream($again['handle'], $again['size'], 'image/png');
        ob_start();
        $head->send(true);
        $this->assertSame('', ob_get_clean());
        $this->assertNull($head->stream);
        $this->assertSame('6000000', $head->headers['Content-Length']);
    }
}
