<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Tests\Support\ServerHarness;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Black-box tests against the real, started application (PHP built-in server + dev/router.php). */
final class ServiceTest extends TestCase
{
    private static ServerHarness $s;

    public static function setUpBeforeClass(): void
    {
        self::$s = new ServerHarness();
        self::$s->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$s->stop();
    }

    private function get(string $path, array $headers = [], string $method = 'GET'): array
    {
        return self::$s->request($path, $headers, $method);
    }

    private function json(array $res): array
    {
        $this->assertStringStartsWith('application/json', $res['headers']['content-type'] ?? '');
        return json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    // ---------------------------------------------------------------- placeholder: formats

    #[DataProvider('rasterFormats')]
    public function testPlaceholderDeliversValidImagesInEveryFormat(string $ext, string $mime, string $magic): void
    {
        $r = $this->get("/placeholder/600x400.$ext");
        $this->assertSame(200, $r['status']);
        $this->assertSame($mime, $r['headers']['content-type']);
        $this->assertSame((string) strlen($r['body']), $r['headers']['content-length']);
        $this->assertStringStartsWith($magic, $r['body']);
        $info = getimagesizefromstring($r['body']);
        $this->assertSame([600, 400], [$info[0], $info[1]]);
        $this->assertNotFalse(imagecreatefromstring($r['body']), 'image must decode completely');
    }

    public static function rasterFormats(): array
    {
        return [['png', 'image/png', "\x89PNG"], ['jpg', 'image/jpeg', "\xFF\xD8\xFF"], ['jpeg', 'image/jpeg', "\xFF\xD8\xFF"], ['webp', 'image/webp', 'RIFF']];
    }

    public function testPlaceholderSvgIsValidXml(): void
    {
        $r = $this->get('/placeholder/800x200.svg?bg=1e293b&text=Hello%20%26%20welcome');
        $this->assertSame(200, $r['status']);
        $this->assertSame('image/svg+xml', $r['headers']['content-type']);
        $this->assertStringContainsString("default-src 'none'", $r['headers']['content-security-policy']);
        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($r['body']));
        $this->assertSame('800', $dom->documentElement->getAttribute('width'));
        $this->assertStringContainsString('Hello &amp; welcome', $r['body']);
    }

    public function testDefaultFormatsAreSvgForPlaceholdersAndJpegForPhotosWithSquareShorthand(): void
    {
        $r = $this->get('/placeholder/300');
        $this->assertSame('image/svg+xml', $r['headers']['content-type']);
        $this->assertStringContainsString('width="300" height="300"', $r['body']);
        $this->assertSame('image/jpeg', $this->get('/photo/300?id=forest-a')['headers']['content-type']);
    }

    public function testUnicodeAndMultilineTextRender(): void
    {
        $r = $this->get('/placeholder/600x300.png?text=' . rawurlencode("Grüße Ω Привет\nZweite Zeile"));
        $this->assertSame(200, $r['status']);
        $this->assertNotFalse(imagecreatefromstring($r['body']));
    }

    // ---------------------------------------------------------------- placeholder: auto contrast (preview == delivered)

    /** Returns [lightest, darkest] luminance-ish values (0-255) found in the image. */
    private function extremes(string $png): array
    {
        $img = imagecreatefromstring($png);
        $min = 255;
        $max = 0;
        for ($y = 0; $y < imagesy($img); $y += 2) {
            for ($x = 0; $x < imagesx($img); $x += 2) {
                $c = imagecolorat($img, $x, $y);
                $v = (int) ((($c >> 16 & 255) + ($c >> 8 & 255) + ($c & 255)) / 3);
                $min = min($min, $v);
                $max = max($max, $v);
            }
        }
        return [$min, $max];
    }

    public function testAutoContrastTextColourInDeliveredImages(): void
    {
        // Dark background -> text must be light; light background -> text must be dark (auto is the default).
        [$min, $max] = $this->extremes($this->get('/placeholder/400x200.png?bg=000000&text=Contrast')['body']);
        $this->assertSame(0, $min);
        $this->assertGreaterThan(200, $max, 'white text on black');
        [$min, $max] = $this->extremes($this->get('/placeholder/400x200.png?bg=ffffff&text=Contrast')['body']);
        $this->assertSame(255, $max);
        $this->assertLessThan(60, $min, 'black text on white');
        // Explicit "auto" equals the default.
        $this->assertSame($this->get('/placeholder/400x200.png?bg=000000&fg=auto&text=A')['body'], $this->get('/placeholder/400x200.png?bg=000000&text=A')['body']);
    }

    public function testManualTextColourOverridesAuto(): void
    {
        [$min, $max] = $this->extremes($this->get('/placeholder/400x200.png?bg=ffffff&fg=ff0000&text=Red')['body']);
        $img = imagecreatefromstring($this->get('/placeholder/400x200.png?bg=ffffff&fg=ff0000&text=Red')['body']);
        $foundRed = false;
        for ($y = 0; $y < 200 && !$foundRed; $y++) {
            for ($x = 0; $x < 400; $x++) {
                $c = imagecolorat($img, $x, $y);
                if (($c >> 16 & 255) > 240 && ($c >> 8 & 255) < 20 && ($c & 255) < 20) {
                    $foundRed = true;
                    break;
                }
            }
        }
        $this->assertTrue($foundRed, 'text drawn in the requested red');
    }

    public function testSvgAutoContrastMatchesRaster(): void
    {
        $svg = $this->get('/placeholder/100x100.svg?bg=3b82f6')['body'];
        $this->assertStringContainsString('fill="#000000"', $svg);
        $svg = $this->get('/placeholder/100x100.svg?bg=1e293b')['body'];
        $this->assertStringContainsString('fill="#ffffff"', $svg);
    }

    // ---------------------------------------------------------------- errors

    #[DataProvider('badRequests')]
    public function testInvalidRequestsReturnJsonErrors(string $path, int $status, string $code): void
    {
        $r = $this->get($path);
        $this->assertSame($status, $r['status'], $path);
        $body = $this->json($r);
        $this->assertSame($code, $body['error']['code']);
        $this->assertSame($status, $body['error']['status']);
        $this->assertNotEmpty($body['error']['message']);
        $this->assertSame('no-store', $r['headers']['cache-control']);
        $this->assertStringNotContainsString(TestEnv::root(), $r['body'], 'no server paths in errors');
    }

    public static function badRequests(): array
    {
        return [
            'size not multiple of 10' => ['/placeholder/605x400.png', 400, 'invalid_size'],
            'too large' => ['/placeholder/2010x100.png', 400, 'invalid_size'],
            'too many pixels' => ['/placeholder/2000x2010.png', 400, 'invalid_size'],
            'too small' => ['/placeholder/0x100.png', 400, 'invalid_size'],
            'garbage size' => ['/placeholder/abc.png', 400, 'invalid_size'],
            'bad format' => ['/placeholder/100x100.gif', 400, 'unsupported_format'],
            'bad bg' => ['/placeholder/100x100.png?bg=nothex', 400, 'invalid_color'],
            'bad fg' => ['/placeholder/100x100.png?fg=12', 400, 'invalid_color'],
            'long text' => ['/placeholder/100x100.png?text=' . '' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 400, 'invalid_text'],
            'control chars' => ['/placeholder/100x100.png?text=a%07b', 400, 'invalid_text'],
            'invalid utf8' => ['/placeholder/100x100.png?text=%ff%fe', 400, 'invalid_text'],
            'array param' => ['/placeholder/100x100.png?bg[]=1', 400, 'invalid_parameter'],
            'unknown route' => ['/nothing', 404, 'not_found'],
            'photo svg' => ['/photo/100x100.svg', 400, 'unsupported_format'],
            'photo bad size' => ['/photo/105x100.jpg', 400, 'invalid_size'],
            'unknown image' => ['/photo/100x100.jpg?id=nope', 404, 'unknown_image'],
            'unknown category' => ['/photo/100x100.jpg?category=nope', 400, 'unknown_category'],
            'id+seed' => ['/photo/100x100.jpg?id=forest-a&seed=1', 400, 'conflicting_parameters'],
            'id+category' => ['/photo/100x100.jpg?id=forest-a&category=nature', 400, 'conflicting_parameters'],
            'bad seed' => ['/photo/100x100.jpg?seed=', 400, 'invalid_seed'],
        ];
    }

    public function testUrlTooLongAndMethodNotAllowed(): void
    {
        $r = $this->get('/placeholder/100x100.png?x=' . str_repeat('a', 2100));
        $this->assertSame(414, $r['status']);
        $r = $this->get('/placeholder/100x100.png', [], 'POST');
        $this->assertSame(405, $r['status']);
        $this->assertSame('GET, HEAD', $r['headers']['allow']);
    }

    public function testHeadRequestHasHeadersButNoBody(): void
    {
        $r = $this->get('/placeholder/100x100.png', [], 'HEAD');
        $this->assertSame(200, $r['status']);
        $this->assertSame('image/png', $r['headers']['content-type']);
        $this->assertSame('', $r['body']);
    }

    public function testCacheHitStreamsTheSameBytesAndHeadReportsTheirLength(): void
    {
        $url = '/placeholder/320x120.png?text=stream';
        $miss = $this->get($url);
        $hit = $this->get($url);
        $head = $this->get($url, [], 'HEAD');
        $this->assertSame('MISS', $miss['headers']['x-devimg-cache']);
        $this->assertSame('HIT', $hit['headers']['x-devimg-cache']);
        $this->assertSame($miss['body'], $hit['body'], 'streamed hit equals the generated bytes');
        $this->assertSame((string) strlen($hit['body']), $hit['headers']['content-length']);
        $this->assertSame($hit['headers']['content-length'], $head['headers']['content-length']);
        $this->assertSame($hit['headers']['etag'], $head['headers']['etag']);
        $this->assertSame('', $head['body']);
    }

    // ---------------------------------------------------------------- caching

    public function testServerSideCacheMissThenHit(): void
    {
        $path = '/placeholder/330x220.png?text=cache-test-' . bin2hex(random_bytes(3));
        $a = $this->get($path);
        $b = $this->get($path);
        $this->assertSame('MISS', $a['headers']['x-devimg-cache']);
        $this->assertSame('HIT', $b['headers']['x-devimg-cache']);
        $this->assertSame($a['body'], $b['body']);
        $files = glob(self::$s->env['storage'] . '/cache/*/*.png');
        $this->assertNotEmpty($files);
    }

    public function testEquivalentUrlsShareOneCacheEntry(): void
    {
        $t = bin2hex(random_bytes(3));
        $a = $this->get("/placeholder/340x220.jpg?bg=FFF&text=$t");
        $b = $this->get("/placeholder/340x220.jpeg?bg=%23ffffff&fg=auto&text=$t");
        $this->assertSame('MISS', $a['headers']['x-devimg-cache']);
        $this->assertSame('HIT', $b['headers']['x-devimg-cache']);
        $this->assertSame($a['headers']['etag'], $b['headers']['etag']);
    }

    public function testHttpCacheHeadersAndConditionalRequests(): void
    {
        $r = $this->get('/placeholder/350x220.png');
        $this->assertStringContainsString('public', $r['headers']['cache-control']);
        $this->assertStringContainsString('max-age=604800', $r['headers']['cache-control']);
        $this->assertSame('nosniff', $r['headers']['x-content-type-options']);
        $this->assertArrayHasKey('etag', $r['headers']);
        $c = $this->get('/placeholder/350x220.png', ['If-None-Match' => $r['headers']['etag']]);
        $this->assertSame(304, $c['status']);
        $this->assertSame('', $c['body']);
        $this->assertSame($r['headers']['etag'], $c['headers']['etag']);
        $other = $this->get('/placeholder/350x220.png', ['If-None-Match' => '"something-else"']);
        $this->assertSame(200, $other['status']);
    }

    public function testCorsHeadersAllowEmbedding(): void
    {
        $r = $this->get('/placeholder/100x100.png');
        $this->assertSame('*', $r['headers']['access-control-allow-origin']);
        $this->assertSame('cross-origin', $r['headers']['cross-origin-resource-policy']);
        $e = $this->get('/placeholder/105x100.png');
        $this->assertSame('*', $e['headers']['access-control-allow-origin'], 'errors are readable by fetch() too');
    }

    // ---------------------------------------------------------------- photos

    public function testPhotoByIdDeliversRequestedSizeAndFormats(): void
    {
        foreach (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'] as $ext => $mime) {
            $r = $this->get("/photo/400x300.$ext?id=forest-a");
            $this->assertSame(200, $r['status'], $ext);
            $this->assertSame($mime, $r['headers']['content-type']);
            $this->assertSame('forest-a', $r['headers']['x-devimg-id']);
            $this->assertSame('400x300', $r['headers']['x-devimg-size']);
            $info = getimagesizefromstring($r['body']);
            $this->assertSame([400, 300], [$info[0], $info[1]]);
        }
        $r = $this->get('/photo/400x300?id=forest-a');
        $this->assertSame('image/jpeg', $r['headers']['content-type'], 'jpg is the default photo format');
    }

    public function testPhotoIsCroppedNotDistorted(): void
    {
        // forest-a is 1200x800; a 400x400 request must crop the centre, not squeeze.
        $r = $this->get('/photo/400x400.png?id=forest-a');
        $out = imagecreatefromstring($r['body']);
        $this->assertSame([400, 400], [imagesx($out), imagesy($out)]);
        // The source gradient is horizontal-constant: top and bottom rows differ (vertical gradient preserved).
        $top = imagecolorat($out, 200, 5);
        $bottom = imagecolorat($out, 200, 394);
        $this->assertNotSame($top, $bottom);
    }

    public function testPhotosAreNeverUpscaled(): void
    {
        // small-c is 300x200.
        $r = $this->get('/photo/1000x600.png?id=small-c');
        $this->assertSame(200, $r['status']);
        $info = getimagesizefromstring($r['body']);
        $this->assertSame([300, 180], [$info[0], $info[1]]);
        $this->assertSame('300x180', $r['headers']['x-devimg-size']);
        $this->assertSame('1000x600', $r['headers']['x-devimg-requested']);
        $r = $this->get('/photo/2000x2000.jpg?id=small-c');
        $info = getimagesizefromstring($r['body']);
        $this->assertSame([200, 200], [$info[0], $info[1]], 'square request from a 300x200 source');
        $r = $this->get('/photo/300x200.png?id=small-c');
        $this->assertSame([300, 200], array_slice(getimagesizefromstring($r['body']), 0, 2));
        $this->assertArrayNotHasKey('x-devimg-requested', $r['headers']);
    }

    public function testSeedIsReproducibleAndSpreads(): void
    {
        $ids = [];
        for ($i = 0; $i < 30; $i++) {
            $a = $this->get("/photo/100x100.jpg?seed=s$i", [], 'HEAD');
            $b = $this->get("/photo/200x200.png?seed=s$i", [], 'HEAD');
            $this->assertSame($a['headers']['x-devimg-id'], $b['headers']['x-devimg-id'], 'same seed, same image regardless of size/format');
            $ids[$a['headers']['x-devimg-id']] = true;
        }
        $this->assertCount(3, $ids);
        $c = $this->get('/photo/100x100.jpg?seed=s1&category=nature', [], 'HEAD');
        $this->assertContains($c['headers']['x-devimg-id'], ['forest-a', 'lake-b'], 'seed + category stays within the category');
    }

    public function testSeedResponsesAreCacheableAndRandomRedirectsAreNot(): void
    {
        $seeded = $this->get('/photo/100x100.jpg?seed=abc');
        $this->assertStringContainsString('max-age=604800', $seeded['headers']['cache-control']);

        $seen = [];
        for ($i = 0; $i < 25; $i++) {
            $r = $this->get('/photo/120x120.jpg');
            $this->assertSame(302, $r['status']);
            $this->assertSame('no-store', $r['headers']['cache-control']);
            $this->assertMatchesRegularExpression('#^/photo/120x120\.jpg\?id=[a-z0-9-]+$#', $r['headers']['location']);
            $seen[$r['headers']['location']] = true;
            $target = $this->get($r['headers']['location']);
            $this->assertSame(200, $target['status']);
            $this->assertStringContainsString('max-age', $target['headers']['cache-control'], 'the redirect target is cacheable');
        }
        $this->assertGreaterThan(1, count($seen), 'random selection varies');
    }

    public function testCategoryRandomStaysInCategory(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $r = $this->get('/photo/100x100.jpg?category=tiny');
            $this->assertStringContainsString('id=small-c', $r['headers']['location']);
        }
        $r = $this->get('/photo/100x100.jpg?category=water,tiny');
        $this->assertSame(302, $r['status']);
    }

    // ---------------------------------------------------------------- JSON API & docs

    public function testMetaEndpointExposesLimitsAndCategories(): void
    {
        $r = $this->get('/api/meta');
        $m = $this->json($r);
        $this->assertSame(10, $m['limits']['min_size']);
        $this->assertSame(2000, $m['limits']['max_size']);
        $this->assertSame(10, $m['limits']['step']);
        $this->assertSame(2000, $m['limits']['max_url_length']);
        $this->assertSame(3, $m['photo']['count']);
        $slugs = array_column($m['categories'], 'slug');
        $this->assertSame(['green', 'nature', 'tiny', 'water'], $slugs);
        $this->assertSame(['png', 'jpg', 'webp', 'svg'], $m['placeholder']['formats']);
    }

    public function testPhotosEndpointListsLicenseInformationWithoutServerPaths(): void
    {
        $r = $this->get('/api/photos');
        $list = $this->json($r);
        $this->assertSame(3, $list['count']);
        $first = $list['photos'][0];
        foreach (['id', 'title', 'categories', 'alt', 'author', 'license', 'license_url', 'source_url', 'width', 'height'] as $k) {
            $this->assertArrayHasKey($k, $first);
        }
        $this->assertStringNotContainsString(TestEnv::root(), $r['body']);
        $this->assertSame(2, $this->json($this->get('/api/photos?category=nature'))['count']);
        $this->assertSame(400, $this->get('/api/photos?category=nope')['status']);
    }

    public function testLlmsTxtDescribesTheLiveService(): void
    {
        $r = $this->get('/llms.txt');
        $this->assertSame(200, $r['status']);
        $this->assertStringStartsWith('text/plain', $r['headers']['content-type']);
        $this->assertStringContainsString('/placeholder/{width}x{height}', $r['body']);
        $this->assertStringContainsString('forest-a', $r['body']);
        $this->assertStringContainsString('nature (2 images)', $r['body']);
        $this->assertStringContainsString('multiples of 10', $r['body']);
        $this->assertStringContainsString('Base URL: ' . self::$s->base, $r['body']);
    }

    // ---------------------------------------------------------------- security: file exposure & injection

    #[DataProvider('forbiddenPaths')]
    public function testInternalFilesAreNotReachable(string $path): void
    {
        $r = $this->get($path);
        $this->assertContains($r['status'], [403, 404, 400], $path);
        $this->assertStringNotContainsString('<?php', $r['body']);
        $this->assertStringNotContainsString('license_url', $r['body']);
        $this->assertStringNotContainsString('limits', $r['body']);
    }

    public static function forbiddenPaths(): array
    {
        return [
            ['/config/config.defaults.php'], ['/../config/config.defaults.php'], ['/%2e%2e/config/config.defaults.php'],
            ['/library/images/forest-a.json'], ['/storage/state/library-index.php'], ['/src/App.php'], ['/composer.json'],
            ['/.htaccess'], ['/.git/config'], ['/index.php/../../src/App.php'], ['/placeholder/..%2f..%2fsrc%2fApp.php'],
            ['/photo/100x100.jpg?id=../../config/config.defaults'], ['/photo/100x100.jpg?id=..%2f..%2fetc%2fpasswd'],
            ['/photo/100x100.jpg?id=forest-a%00.jpg'], ['/_diag'], ['/_diag?token=guess'],
        ];
    }

    public function testDiagIsDisabledWithoutToken(): void
    {
        $unknown = $this->get('/nothing-here');
        foreach (['/_diag', '/_diag?token=', '/_diag?token=guess', '/_diag?token[]=x'] as $path) {
            $r = $this->get($path);
            $this->assertSame([404, $unknown['body']], [$r['status'], $r['body']], "$path looks like an unknown path");
        }
    }

    public function testScriptInjectionInTextIsNeutralised(): void
    {
        $payload = rawurlencode('"><script>alert(1)</script><svg/onload=alert(2)>');
        $r = $this->get("/placeholder/600x200.svg?text=$payload");
        $this->assertSame(200, $r['status']);
        $this->assertStringNotContainsString('<script', $r['body']);
        $this->assertStringNotContainsString('<svg/onload', $r['body']);
        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($r['body']));
        $this->assertSame(0, $dom->getElementsByTagName('script')->length);
        // Raster output with the same text must also be fine.
        $this->assertSame(200, $this->get("/placeholder/600x200.png?text=$payload")['status']);
    }

    public function testHtmlEntitiesInTextAreDrawnLiterally(): void
    {
        // GD would turn "&#65;" into "A"; DevImages must neutralise that so users see what they typed.
        $a = $this->get('/placeholder/300x100.png?text=' . rawurlencode('&#65;&#65;'))['body'];
        $b = $this->get('/placeholder/300x100.png?text=AA')['body'];
        $this->assertNotSame($a, $b);
    }
}
