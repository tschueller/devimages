<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Controller\ApiController;
use Tschueller\DevImages\Tests\Support\ServerHarness;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Operator configuration and library changes take effect without any code change. */
final class ConfigDrivenTest extends TestCase
{
    /** @var list<ServerHarness> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $s) {
            $s->stop();
        }
    }

    private function server(array $config = [], bool $photos = true): ServerHarness
    {
        $s = new ServerHarness($config, $photos);
        $s->start();
        return $this->servers[] = $s;
    }

    public function testLimitsFromConfigApplyToApiAndMeta(): void
    {
        $s = $this->server(['limits' => ['max_size' => 500, 'max_pixels' => 100000, 'max_text_length' => 20]]);
        $this->assertSame(200, $s->request('/avatar/316')['status']);
        $this->assertSame(400, $s->request('/avatar/317')['status']);
        $this->assertSame(200, $s->request('/placeholder/500x200.png')['status']);
        $this->assertSame(400, $s->request('/placeholder/510x100.png')['status']);
        $this->assertSame(400, $s->request('/placeholder/500x300.png')['status'], 'pixel limit 100000');
        $this->assertSame(400, $s->request('/placeholder/100x100.png?text=' . str_repeat('x', 21))['status']);
        $meta = json_decode($s->request('/api/meta')['body'], true);
        $this->assertSame(500, $meta['limits']['max_size']);
        $this->assertSame(100000, $meta['limits']['max_pixels']);
        $this->assertSame(20, $meta['limits']['max_text_length']);
    }

    public function testInvalidConfigValuesFallBackSafely(): void
    {
        $s = $this->server(['limits' => ['max_size' => 'huge', 'max_pixels' => 999999999999], 'cache' => ['ttl_days' => -1]]);
        $meta = json_decode($s->request('/api/meta')['body'], true);
        $this->assertSame(2000, $meta['limits']['max_size']);
        $this->assertSame(4000000, $meta['limits']['max_pixels']);
        $this->assertSame(200, $s->request('/placeholder/100x100.png')['status']);
    }

    public function testDefaultsFromConfig(): void
    {
        $s = $this->server(['defaults' => ['placeholder_format' => 'webp', 'placeholder_bg' => '112233', 'photo_format' => 'png']]);
        $this->assertSame('image/webp', $s->request('/placeholder/100x100')['headers']['content-type']);
        $this->assertSame('image/png', $s->request('/photo/100x100?id=forest-a')['headers']['content-type']);
        $this->assertStringContainsString('fill="#112233"', $s->request('/placeholder/100x100.svg')['body']);
    }

    public function testGenerationRateLimitReturns429WithRetryAfterButCachedImagesStayFree(): void
    {
        $s = $this->server(['protection' => ['client_burst' => 3, 'rate_limit_per_minute' => 3]]);
        $statuses = [];
        for ($i = 0; $i < 6; $i++) {
            $statuses[] = $s->request("/placeholder/100x100.png?text=n$i")['status'];
        }
        $this->assertSame([200, 200, 200, 429, 429, 429], $statuses);
        $limited = $s->request('/placeholder/100x100.png?text=n9');
        $this->assertSame('rate_limited', json_decode($limited['body'], true)['error']['code']);
        $this->assertGreaterThan(0, (int) $limited['headers']['retry-after']);
        // Already generated images are served from the cache without consuming tokens.
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(200, $s->request('/placeholder/100x100.png?text=n0')['status']);
        }
        // SVG placeholders bypass disk caching and use the SVG budget, 4x larger by default (review finding M3).
        $svg = [];
        for ($i = 0; $i < 14; $i++) {
            $svg[] = $s->request("/placeholder/100x100.svg?text=s$i")['status'];
        }
        $this->assertSame(array_merge(array_fill(0, 12, 200), [429, 429]), $svg);
        $limited = $s->request('/placeholder/100x100.svg?text=s99');
        $this->assertGreaterThan(0, (int) $limited['headers']['retry-after']);
        // SVG limits are independent of the raster budget: the raster images above were already limited, SVG was served first.
    }

    public function testForwardedAddressCountsOnlyBehindATrustedProxy(): void
    {
        // The test server sees every request from 127.0.0.1, which plays the proxy here.
        foreach ([[[], [200, 429, 429]], [['127.0.0.1'], [200, 200, 429]]] as [$proxies, $expected]) {
            $s = $this->server(['protection' => ['client_burst' => 1, 'rate_limit_per_minute' => 1, 'trusted_proxies' => $proxies]]);
            $codes = [];
            foreach (['198.51.100.1', '198.51.100.2', '198.51.100.1'] as $i => $client) {
                $codes[] = $s->request("/placeholder/100x100.png?text=p$i", ['X-Forwarded-For' => $client])['status'];
            }
            $this->assertSame($expected, $codes);
        }
    }

    public function testPagesContainTheOperatorsNoticeAndLinksAsDelivered(): void
    {
        $plain = $this->server();
        $configured = $this->server(['site' => [
            'imprint_url' => 'https://example.com/legal?a=1&b=2', 'privacy_url' => '/privacy.html',
            'disclaimer_url' => 'https://example.com/disclaimer', 'disclaimer_notice' => 'Private <b>"test"</b> instance.',
        ]]);
        foreach (['/', '/docs/', '/credits/'] as $path) {
            $without = $plain->request($path);
            $this->assertSame(200, $without['status'], $path);
            $this->assertStringNotContainsString('site-notice', $without['body'], $path);
            $this->assertStringNotContainsString('Legal notice', $without['body'], $path);
            $this->assertStringContainsString('<a href="https://github.com/tschueller/devimages">GitHub</a>', $without['body'], $path);
            $this->assertStringContainsString("default-src 'self'", $without['headers']['content-security-policy'], $path);
            $this->assertSame(['no-cache', 'no-referrer', 'nosniff'], [$without['headers']['cache-control'], $without['headers']['referrer-policy'], $without['headers']['x-content-type-options']], $path);

            $body = $configured->request($path)['body'];
            foreach ([$without['body'], $body] as $html) {
                $footer = strstr($html, '<footer');
                $this->assertStringContainsString('</a> &middot; Version ' . ApiController::VERSION, (string) $footer, "$path shows the installed version");
            }
            $this->assertStringContainsString('<p>Private &lt;b&gt;&quot;test&quot;&lt;/b&gt; instance. <a href="https://example.com/disclaimer">Learn more</a></p>', $body, $path);
            $this->assertStringContainsString(' &middot; <a href="https://example.com/legal?a=1&amp;b=2">Legal notice</a> &middot; <a href="/privacy.html">Privacy policy</a> &middot; <a href="https://example.com/disclaimer">Disclaimer</a>', $body, $path);
        }
        $this->assertStringNotContainsString('GitHub</a>', $this->server(['site' => ['repository_url' => '']])->request('/')['body'], 'can be switched off');
        $redirect = $plain->request('/docs');
        $this->assertSame([301, '/docs/'], [$redirect['status'], $redirect['headers']['location']]);
    }

    public function testGlobalGenerationLimit(): void
    {
        $s = $this->server(['protection' => ['global_burst' => 2, 'global_limit_per_minute' => 2]]);
        $codes = [];
        for ($i = 0; $i < 4; $i++) {
            $codes[] = $s->request("/placeholder/100x100.png?text=g$i")['status'];
        }
        $this->assertSame([200, 200, 503, 503], $codes);
    }

    public function testFullCacheIsPrunedAtOnceAndKeepsStoring(): void
    {
        $s = $this->server(['cache' => ['max_size_mb' => 1]]);
        // A full cache: 1.1 MB of old data (limit 1 MB) although the last prune run was a minute ago.
        $old = $s->env['storage'] . '/cache/aa/' . str_repeat('a', 64) . '.png';
        mkdir(dirname($old), 0775, true);
        file_put_contents($old, str_repeat('x', 1100000));
        touch($old, time() - 3600);
        mkdir($s->env['storage'] . '/state', 0775, true);
        file_put_contents($s->env['storage'] . '/state/cache-usage', '1100000 1');
        touch($s->env['storage'] . '/state/last-prune', time() - 60);

        $r = $s->request('/placeholder/300x200.png?text=full-cache');
        $this->assertSame(200, $r['status']);
        $this->assertSame('MISS', $r['headers']['x-devimg-cache']);
        $this->assertNotFalse(imagecreatefromstring($r['body']));
        $this->assertSame('HIT', $s->request('/placeholder/300x200.png?text=full-cache')['headers']['x-devimg-cache'], 'stored again');
        $this->assertFileDoesNotExist($old, 'the oldest entry made room');
    }

    public function testDisabledServerCacheKeepsHttpCachingAndRateLimit(): void
    {
        $s = $this->server(['cache' => ['enabled' => false], 'protection' => ['client_burst' => 3, 'rate_limit_per_minute' => 1]]);
        $first = $s->request('/placeholder/300x200.png');
        $second = $s->request('/placeholder/300x200.png');
        $this->assertSame(['NONE', 'NONE'], [$first['headers']['x-devimg-cache'], $second['headers']['x-devimg-cache']]);
        $this->assertSame($first['body'], $second['body']);
        $this->assertStringContainsString('max-age=604800', $first['headers']['cache-control']);
        $this->assertSame(304, $s->request('/placeholder/300x200.png', ['If-None-Match' => $first['headers']['etag']])['status']);
        $this->assertDirectoryDoesNotExist($s->env['storage'] . '/cache');
        $this->assertSame([], glob($s->env['storage'] . '/locks/key-*') ?: [], 'no key locks without a cache');
        $this->assertSame(200, $s->request('/placeholder/300x200.png')['status']);
        $this->assertSame(429, $s->request('/placeholder/300x200.png')['status'], 'every request generates and pays');
    }

    public function testDisabledProtectionKeepsTheCacheAndWritesNoCounters(): void
    {
        $s = $this->server(['protection' => ['enabled' => false, 'client_burst' => 1, 'global_burst' => 1]]);
        foreach (['a', 'b', 'c'] as $text) {
            $this->assertSame(200, $s->request("/placeholder/100x100.png?text=$text")['status']);
            $this->assertSame(200, $s->request("/placeholder/100x100.svg?text=$text")['status']);
        }
        $this->assertSame('HIT', $s->request('/placeholder/100x100.png?text=a')['headers']['x-devimg-cache']);
        $this->assertDirectoryDoesNotExist($s->env['storage'] . '/ratelimit');
        $this->assertDirectoryDoesNotExist($s->env['storage'] . '/locks');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>, 2: list<string>}> */
    public static function singleSwitches(): array
    {
        return [
            'no client limit' => [['client_limit_enabled' => false], ['global', 's-global'], ['slot-0.lock']],
            'no global limit' => [['global_limit_enabled' => false], ['c-*', 's-c-*'], ['slot-0.lock']],
            'no SVG limit' => [['svg_limit_enabled' => false], ['c-*', 'global'], ['slot-0.lock']],
            'no concurrency limit' => [['concurrency_enabled' => false], ['c-*', 'global', 's-c-*', 's-global'], []],
        ];
    }

    #[DataProvider('singleSwitches')]
    public function testEachProtectionCanBeSwitchedOffAlone(array $switch, array $buckets, array $slots): void
    {
        $s = $this->server(['protection' => $switch]);
        $this->assertSame(200, $s->request('/placeholder/100x100.png')['status']);
        $this->assertSame(200, $s->request('/placeholder/100x100.svg')['status']);
        $names = array_map(
            static fn (string $f): string => preg_replace('/c-[0-9a-f]{24}$/', 'c-*', basename($f)),
            glob($s->env['storage'] . '/ratelimit/*') ?: [],
        );
        sort($names);
        $this->assertSame($buckets, $names);
        $this->assertSame($slots, array_map('basename', glob($s->env['storage'] . '/locks/slot-*') ?: []));
    }

    public function testNewPhotoAndCategoryWorkWithoutCodeChangeOrCacheFlush(): void
    {
        $s = $this->server();
        $before = json_decode($s->request('/api/meta')['body'], true);
        $this->assertSame(3, $before['photo']['count']);
        $this->assertSame(404, $s->request('/photo/200x200.jpg?id=harbour')['status']);

        // Operator action: copy an image file + its metadata sidecar into library/images/.
        TestEnv::addPhoto($s->env['library'], 'harbour', 1600, 900, ['city'], 'jpg', ['title' => 'Harbour at dawn', 'license' => 'CC0-1.0']);

        $after = json_decode($s->request('/api/meta')['body'], true);
        $this->assertSame(4, $after['photo']['count']);
        $this->assertContains('city', array_column($after['categories'], 'slug'));
        $r = $s->request('/photo/200x200.jpg?id=harbour');
        $this->assertSame(200, $r['status']);
        $this->assertSame('harbour', $r['headers']['x-devimg-id']);
        $this->assertSame('harbour', json_decode($s->request('/api/photos?category=city')['body'], true)['photos'][0]['id']);
        $this->assertStringContainsString('city', $s->request('/llms.txt')['body']);
        $this->assertStringContainsString('id=harbour', $s->request('/photo/100x100.jpg?category=city')['headers']['location']);
    }

    public function testReplacingAnImageInvalidatesDerivedCache(): void
    {
        $s = $this->server();
        $first = $s->request('/photo/200x200.png?id=forest-a');
        $this->assertSame('MISS', $first['headers']['x-devimg-cache']);
        $this->assertSame('HIT', $s->request('/photo/200x200.png?id=forest-a')['headers']['x-devimg-cache']);

        sleep(1); // ensure a different mtime on coarse file systems
        TestEnv::addPhoto($s->env['library'], 'forest-a', 1300, 900, ['nature', 'green'], 'jpg'); // same name, new content
        clearstatcache();
        $second = $s->request('/photo/200x200.png?id=forest-a');
        $this->assertSame('MISS', $second['headers']['x-devimg-cache'], 'new file => new cache key');
        $this->assertNotSame($first['headers']['etag'], $second['headers']['etag']);
    }

    public function testRemovingAnImageWorksImmediately(): void
    {
        $s = $this->server();
        $this->assertSame(200, $s->request('/photo/100x100.jpg?id=lake-b')['status']);
        unlink($s->env['library'] . '/images/lake-b.jpg');
        unlink($s->env['library'] . '/images/lake-b.json');
        $this->assertSame(404, $s->request('/photo/100x100.jpg?id=lake-b')['status']);
    }

    public function testEmptyLibraryIsHandledGracefully(): void
    {
        $s = $this->server([], false);
        $r = $s->request('/photo/100x100.jpg');
        $this->assertSame(404, $r['status']);
        $this->assertSame('no_images', json_decode($r['body'], true)['error']['code']);
        $this->assertSame(200, $s->request('/placeholder/100x100.png')['status']);
        $this->assertSame(0, json_decode($s->request('/api/meta')['body'], true)['photo']['count']);
    }

    public function testDiagnosticsEndpointRequiresTheConfiguredToken(): void
    {
        $token = 'a-long-random-token-1234';
        $s = $this->server(['diagnostics' => ['token' => $token]]);
        $this->assertSame(404, $s->request('/_diag')['status']);
        $this->assertSame(404, $s->request('/_diag?token=wrong')['status']);
        $this->assertSame($s->request('/nothing-here')['body'], $s->request('/_diag?token[]=x')['body'], 'like any unknown path');
        $r = $s->request('/_diag?token=' . $token);
        $this->assertSame(200, $r['status']);
        $report = json_decode($r['body'], true);
        $names = array_column($report['checks'], 'name');
        $this->assertContains('GD FreeType', $names);
        $this->assertContains('File locking (flock)', $names);
        foreach (['Render png', 'Render jpg', 'Render webp', 'Render svg'] as $render) {
            $this->assertContains($render, $names, 'diagnostics render every output format for real');
        }
        $this->assertStringNotContainsString(TestEnv::root(), $r['body']);
        $this->assertStringNotContainsString($token, $r['body']);
        $this->assertSame([], array_filter($report['checks'], fn ($c) => $c['status'] === 'fail'));
    }

    /** A warning in the operator's config file must not print server paths, whatever the hosting's php.ini says. */
    public function testPhpWarningsNeverReachTheResponse(): void
    {
        $s = new ServerHarness([], false, ['display_errors=1']);
        $this->servers[] = $s;
        $config = (string) file_get_contents($s->env['config']);
        file_put_contents($s->env['config'], str_replace('<?php ', '<?php $unused = $undefined; ', $config));
        $s->start();

        $body = $s->request('/api/meta')['body'];
        $this->assertStringNotContainsString('Warning', $body);
        $this->assertSame('DevImages', json_decode($body, true)['name'] ?? null);
    }

    /** Photos of the operator keep their own license wherever the service describes its photos. */
    public function testEveryPhotoIsDescribedWithItsOwnLicense(): void
    {
        $s = $this->server();
        TestEnv::addPhoto($s->env['library'], 'private-d', 400, 300, ['own'], 'jpg', ['license' => 'All rights reserved', 'license_url' => '']);

        $llms = $s->request('/llms.txt')['body'];
        $this->assertStringContainsString('- private-d [own] (license: All rights reserved)', $llms);
        $this->assertStringContainsString('- forest-a [nature,green] (license: CC0-1.0)', $llms);
        foreach (['/', '/docs/', '/llms.txt'] as $path) {
            $this->assertDoesNotMatchRegularExpression('/free(ly usable)? sample|photos are public domain|artworks that are public domain/i', $s->request($path)['body'], $path);
        }
    }

    public function testUnusableStorageStopsGenerationWithoutLeakingPaths(): void
    {
        $s = $this->server();
        TestEnv::removeDir($s->env['storage']);
        file_put_contents($s->env['storage'], 'not a directory');
        // Without its files the protection cannot work, so nothing is generated (no silent bypass, also not for SVG).
        foreach (['/placeholder/100x100.png', '/placeholder/100x100.svg', '/photo/100x100.jpg?id=forest-a'] as $url) {
            $r = $s->request($url);
            $this->assertSame(503, $r['status'], $url);
            $body = json_decode($r['body'], true);
            $this->assertSame('service_unavailable', $body['error']['code']);
            $this->assertSame('60', $r['headers']['retry-after']);
            $this->assertStringNotContainsString(TestEnv::root(), $r['body']);
            $this->assertStringNotContainsString('storage', strtolower($r['body']));
        }
        // What needs no generation keeps working.
        $this->assertSame(200, $s->request('/api/meta')['status']);
        $this->assertSame(200, $s->request('/api/photos')['status']);
        $this->assertSame(200, $s->request('/llms.txt')['status']);
        unlink($s->env['storage']);
        mkdir($s->env['storage']);
    }

    public function testUnusableStorageIsNoObstacleWithoutProtection(): void
    {
        $s = $this->server(['protection' => ['enabled' => false]]);
        TestEnv::removeDir($s->env['storage']);
        file_put_contents($s->env['storage'], 'not a directory');
        foreach (['/placeholder/100x100.png', '/placeholder/100x100.svg', '/photo/100x100.jpg?id=forest-a'] as $url) {
            $this->assertSame(200, $s->request($url)['status'], $url);
        }
        unlink($s->env['storage']);
        mkdir($s->env['storage']);
    }

    public function testChangedEncoderQualityInvalidatesCacheAndEtag(): void
    {
        // review finding M2: two instances with different JPEG quality share one storage directory
        $a = $this->server(['defaults' => ['jpeg_quality' => 30]]);
        $first = $a->request('/photo/800x600.jpg?id=forest-a');
        $this->assertSame('MISS', $first['headers']['x-devimg-cache']);

        $b = new ServerHarness(['defaults' => ['jpeg_quality' => 100], 'paths' => ['library' => $a->env['library'], 'storage' => $a->env['storage']]], false);
        $b->start();
        $this->servers[] = $b;
        $second = $b->request('/photo/800x600.jpg?id=forest-a');
        $this->assertSame('MISS', $second['headers']['x-devimg-cache'], 'new quality => new cache entry');
        $this->assertGreaterThan(strlen($first['body']) * 1.5, strlen($second['body']), 'quality 100 produces a larger file');
        $this->assertNotSame($first['headers']['etag'], $second['headers']['etag'], 'ETag changes with the representation');
        $stale = $b->request('/photo/800x600.jpg?id=forest-a', ['If-None-Match' => $first['headers']['etag']]);
        $this->assertSame(200, $stale['status'], 'a client holding the old representation must not get 304');

        // placeholders too
        $p1 = $a->request('/placeholder/400x300.webp?text=q');
        $p2 = $b->request('/placeholder/400x300.webp?text=q');
        $this->assertSame('MISS', $p1['headers']['x-devimg-cache']);
        $this->assertSame('HIT', $p2['headers']['x-devimg-cache'], 'unchanged webp quality keeps sharing the entry');
    }

    public function testLlmsTxtNamesTheConfiguredDefaultFormats(): void
    {
        // review finding M7
        $s = $this->server(['defaults' => ['placeholder_format' => 'png', 'photo_format' => 'webp']]);
        $txt = $s->request('/llms.txt')['body'];
        $this->assertStringContainsString('png (default)', $txt);
        $this->assertStringContainsString('webp (default)', $txt);
        $this->assertStringNotContainsString('svg (default)', $txt);
        $this->assertStringNotContainsString('jpg (default)', $txt);
        $this->assertSame('image/png', $s->request('/placeholder/100x100')['headers']['content-type']);
        $default = $this->server();
        $this->assertStringContainsString('png, jpg, webp, svg (default)', $default->request('/llms.txt')['body']);
    }

    public function testImpossibleLimitCombinationDoesNotBreakTheService(): void
    {
        // review finding M4
        $s = $this->server(['limits' => ['min_size' => 100, 'max_size' => 500, 'max_pixels' => 9000]]);
        $meta = json_decode($s->request('/api/meta')['body'], true);
        $this->assertSame(4000000, $meta['limits']['max_pixels']);
        $this->assertSame(200, $s->request('/placeholder/100x100.png')['status']);
        $this->assertSame(200, $s->request('/placeholder/500x500.png')['status']);
        $this->assertSame(400, $s->request('/placeholder/90x100.png')['status']);
    }

    public function testMetaPublishesTheUrlLengthLimit(): void
    {
        // review finding M6: the generator needs the limit to validate the encoded URL
        $s = $this->server(['limits' => ['max_url_length' => 300]]);
        $meta = json_decode($s->request('/api/meta')['body'], true);
        $this->assertSame(300, $meta['limits']['max_url_length']);
        $this->assertSame(414, $s->request('/placeholder/100x100.png?text=' . str_repeat('a', 300))['status']);
    }
}
