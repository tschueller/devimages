<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\App;
use Tschueller\DevImages\Cache\FileCache;
use Tschueller\DevImages\Cache\GenerationPipeline;
use Tschueller\DevImages\Cache\Pruner;
use Tschueller\DevImages\Guard\RateLimiter;
use Tschueller\DevImages\Support\Logger;
use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Tests\Support\FaultyFs;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CacheTest extends TestCase
{
    private string $dir;
    private Storage $storage;

    protected function setUp(): void
    {
        $this->dir = TestEnv::tempDir('cache');
        $this->storage = new Storage($this->dir);
    }

    protected function tearDown(): void
    {
        TestEnv::removeDir($this->dir);
    }

    private static function key(int $i): string
    {
        return hash('sha256', "k$i");
    }

    public function testStoreAndFind(): void
    {
        $c = new FileCache($this->storage, 1000000, 100, 3600);
        $this->assertNull($c->find(self::key(1), 'png'));
        $path = $c->store(self::key(1), 'png', 'DATA');
        $this->assertSame($path, $c->find(self::key(1), 'png'));
        $this->assertSame('DATA', file_get_contents($path));
        $this->assertNull($c->find(self::key(1), 'jpg'), 'extension is part of the entry');
        $this->assertSame([], glob(dirname($path) . '/.tmp-*') ?: [], 'no temp files left behind');
    }

    public function testOverwriteKeepsCompleteContent(): void
    {
        $c = new FileCache($this->storage, 1000000, 100, 3600);
        $c->store(self::key(1), 'png', 'first');
        $path = $c->store(self::key(1), 'png', 'second-longer');
        $this->assertSame('second-longer', file_get_contents($path));
    }

    public function testExpiredEntriesAreMisses(): void
    {
        $c = new FileCache($this->storage, 1000000, 100, 3600);
        $path = $c->store(self::key(1), 'png', 'x');
        touch($path, time() - 7200);
        $this->assertNull($c->find(self::key(1), 'png'));
    }

    public function testSaturatedCacheRefusesToStore(): void
    {
        $c = new FileCache($this->storage, 1000, 100, 3600); // 1000 bytes (limit 1.2x for in-flight growth)
        $c->setUsage(0, 0); // counted, as after a prune run
        $this->assertNotNull($c->store(self::key(1), 'png', str_repeat('a', 900)));
        $this->assertNull($c->store(self::key(2), 'png', str_repeat('b', 900)), 'would exceed the hard limit');
    }

    public function testPruneRemovesExpiredThenOldestAboveLimit(): void
    {
        $c = new FileCache($this->storage, 10000, 100, 86400);
        $p = new Pruner($this->storage, $c, 3600);
        $paths = [];
        for ($i = 0; $i < 8; $i++) {
            $paths[$i] = $c->store(self::key($i), 'png', str_repeat('x', 1500));
            touch($paths[$i], time() - (100 * (8 - $i))); // key 0 is the oldest
        }
        touch($paths[7], time() - 10 * 86400); // expired by TTL
        $r = $p->run();
        $this->assertNotNull($r);
        $this->assertFileDoesNotExist($paths[7], 'expired file removed');
        $this->assertLessThanOrEqual(8000, $r['bytes'], 'pruned down to 80% of the limit');
        $this->assertFileDoesNotExist($paths[0], 'oldest file removed first');
        $this->assertFileExists($paths[6], 'newest survivors stay');
        $this->assertSame([$r['bytes'], $r['files']], $c->usage());
    }

    public function testClearAllAndStaleTempFiles(): void
    {
        $c = new FileCache($this->storage, 100000, 100, 86400);
        $p = new Pruner($this->storage, $c, 3600);
        $path = $c->store(self::key(1), 'png', 'x');
        file_put_contents(dirname($path) . '/.tmp-stale', 'half');
        touch(dirname($path) . '/.tmp-stale', time() - 3600);
        $p->run();
        $this->assertFileDoesNotExist(dirname($path) . '/.tmp-stale');
        $this->assertFileExists($path);
        $p->run(true);
        $this->assertFileDoesNotExist($path);
    }

    public function testRateLimiterTokenBucket(): void
    {
        $r = new RateLimiter($this->storage, ['burst' => 5, 'perMinute' => 5], null, 4);
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($r->take('10.0.0.1', false, true), "request $i allowed");
        }
        $rejected = $r->take('10.0.0.1', false, true);
        $this->assertFalse($rejected['global']);
        $this->assertGreaterThan(0, $rejected['wait']);
        $this->assertLessThanOrEqual(13, $rejected['wait']);
        $this->assertNull($r->take('10.0.0.2', false, true), 'buckets are independent');
    }

    public function testClientBucketHashesAddressesAndGroupsIpv6By64(): void
    {
        $a = RateLimiter::clientBucket('203.0.113.7', 'salt');
        $this->assertStringNotContainsString('203', $a);
        $this->assertNotSame($a, RateLimiter::clientBucket('203.0.113.7', 'other salt'), 'useless without the salt');
        $this->assertSame(RateLimiter::clientBucket('2001:db8:1:2::1', 's'), RateLimiter::clientBucket('2001:db8:1:2:ffff::9', 's'));
        $this->assertNotSame(RateLimiter::clientBucket('2001:db8:1:2::1', 's'), RateLimiter::clientBucket('2001:db8:1:3::1', 's'));
    }

    /** Servers listening on IPv6 may report IPv4 clients as "::ffff:a.b.c.d"; they must not share one budget. */
    public function testIpv4AddressesInIpv6NotationCountAsIpv4(): void
    {
        $a = RateLimiter::clientBucket('198.51.100.1', 's');
        $this->assertSame($a, RateLimiter::clientBucket('::ffff:198.51.100.1', 's'), 'same client');
        $this->assertSame($a, RateLimiter::clientBucket('::FFFF:c633:6401', 's'), 'hexadecimal notation');
        $this->assertNotSame($a, RateLimiter::clientBucket('::ffff:203.0.113.9', 's'), 'another client');
    }

    public function testTooManyFilesArePrunedToTheTarget(): void
    {
        $c = new FileCache($this->storage, 1000000, 10, 86400);
        $p = new Pruner($this->storage, $c, 3600, 50);
        $c->setUsage(0, 0);
        $paths = [];
        for ($i = 0; $i < 11; $i++) {
            $paths[$i] = $c->store(self::key($i), 'png', 'x');
            touch($paths[$i], time() - (100 * (11 - $i))); // key 0 is the oldest
        }
        $this->assertTrue($c->needsPrune());
        $r = $p->run();
        $this->assertSame([5, 6], [$r['files'], $r['removed']]);
        $this->assertFileDoesNotExist($paths[5]);
        $this->assertFileExists($paths[6]);
        $this->assertFalse($c->needsPrune());
    }

    public function testExceededLimitPrunesWithoutWaitingForTheInterval(): void
    {
        $c = new FileCache($this->storage, 1000, 100, 86400);
        $p = new Pruner($this->storage, $c, 3600);
        $stamp = $this->storage->dir('state') . '/last-prune';
        $c->setUsage(0, 0);
        $path = $c->store(self::key(1), 'png', str_repeat('a', 1100));
        touch($stamp, time());
        $p->maybeRun();
        $this->assertFileExists($path, 'a run a moment ago is not repeated at once');
        touch($stamp, time() - 60);
        $p->maybeRun();
        $this->assertFileDoesNotExist($path, 'pruned long before the interval of one hour');
    }

    public function testEmptyDirectoriesAndEntriesOfTheOldLayoutAreRemoved(): void
    {
        $c = new FileCache($this->storage, 100000, 100, 86400);
        $old = $c->dir() . '/ab/cd/' . self::key(1) . '.png'; // two directory levels, as written by earlier versions
        mkdir(dirname($old), 0775, true);
        file_put_contents($old, 'x');
        $r = (new Pruner($this->storage, $c, 3600))->run(true);
        $this->assertSame(1, $r['removed']);
        $this->assertDirectoryDoesNotExist($c->dir() . '/ab');
        $this->assertDirectoryExists($c->dir());
    }

    /** @return array<string, array{0: string}> */
    public static function writeFaults(): array
    {
        return ['no permission' => ['denyWrite'], 'disk full' => ['diskFull']];
    }

    #[DataProvider('writeFaults')]
    public function testGeneratedImageIsServedWhenTheCacheCannotBeWritten(string $fault): void
    {
        $storage = new Storage(FaultyFs::wrap($this->dir));
        $log = $this->dir . '/test.log';
        $cache = new FileCache($storage, 100000, 100, 86400, new Logger($log));
        $pipeline = new GenerationPipeline($storage, $cache, new Pruner($storage, $cache, 3600), null, null, false, 100);
        FaultyFs::$$fault = '#/\.tmp-#';
        set_error_handler(App::handleError(...)); // as while serving: warnings would become a 500
        try {
            $r = $pipeline->fetch(self::key(1), 'png', static fn (): string => 'IMAGE', '10.0.0.1');
        } finally {
            restore_error_handler();
            FaultyFs::reset();
        }
        $this->assertSame(['IMAGE', false], [$r['bytes'], $r['hit']]);
        $this->assertNull($cache->find(self::key(1), 'png'), 'nothing half-written is left');
        $this->assertStringContainsString('Image not cached', (string) file_get_contents($log));
    }
}
