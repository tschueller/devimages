<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tschueller\DevImages\Tests\Support\ServerHarness;

/** Exercises avatar URLs, rendered pixels and cache behaviour over real HTTP. */
final class AvatarTest extends TestCase
{
    private static ServerHarness $server;

    /** Use isolated storage and no photo fixtures. */
    public static function setUpBeforeClass(): void
    {
        self::$server = new ServerHarness([], false);
        self::$server->start();
    }

    /** Release the test server and its cache. */
    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    /** Check the public reference and actual SVG defaults together. */
    public function testDiscoveryAndDefaults(): void
    {
        $meta = json_decode(self::$server->request('/api/meta')['body'], true)['avatar'];
        $this->assertSame(['svg', 'png', 'webp'], $meta['formats']);
        $this->assertSame(['circle', 'rounded', 'square'], $meta['shapes']);
        $this->assertSame(1, $meta['step']);
        foreach (['/docs/', '/llms.txt'] as $path) {
            $reference = self::$server->request($path)['body'];
            $this->assertStringContainsString('/avatar/{size}[.{format}]?initials=&shape=&weight=&fontsize=&seed=&bg=&fg=', html_entity_decode($reference));
            $this->assertStringContainsString('invalid_initials', $reference);
            $this->assertStringContainsString('invalid_shape', $reference);
        }
        $r = self::$server->request('/avatar/31');
        $this->assertStringStartsWith('image/svg+xml', $r['headers']['content-type']);
        $this->assertStringContainsString('rx="50" fill="#64748b"', $r['body']);
        $this->assertStringContainsString('<circle', $r['body']);
        $this->assertSame($r['body'], self::$server->request('/avatar/31?initials=')['body']);
        foreach (['öa' => 'ÖA', 'ωя' => 'ΩЯ', 'ß' => 'ẞ'] as $text => $upper) {
            $svg = self::$server->request('/avatar/31?initials=' . rawurlencode($text))['body'];
            $this->assertStringContainsString('>' . $upper . '</text>', $svg);
        }
    }

    /** Font options affect initials but leave guest icons and their cache entries alone. */
    public function testTypography(): void
    {
        $meta = json_decode(self::$server->request('/api/meta')['body'], true)['avatar'];
        $this->assertSame([16, 512, 600, 44], [$meta['min_size'], $meta['max_size'], $meta['default_weight'], $meta['default_fontsize']]);
        $this->assertSame([400, 500, 600, 700], array_keys($meta['weights']));
        $this->assertSame(200, self::$server->request('/avatar/16?initials=TS&fontsize=20')['status']);
        $this->assertSame(200, self::$server->request('/avatar/512?initials=TS&fontsize=70')['status']);
        $guest = self::$server->request('/avatar/48.png');
        $this->assertSame($guest['headers']['etag'], self::$server->request('/avatar/48.png?weight=400&fontsize=50')['headers']['etag']);
        foreach (['svg', 'png', 'webp'] as $format) {
            $url = "/avatar/96.$format?initials=TS";
            $default = self::$server->request($url);
            $this->assertSame($default['headers']['etag'], self::$server->request($url . '&weight=600&fontsize=44')['headers']['etag']);
            $images = $tags = [];
            foreach ([400, 500, 600, 700] as $weight) {
                $r = self::$server->request($url . "&weight=$weight");
                $this->assertSame(200, $r['status']);
                $images[] = $r['body'];
                $tags[] = $r['headers']['etag'];
                if ($format === 'svg') {
                    $this->assertStringContainsString('font-weight="' . $weight . '"', $r['body']);
                    $this->assertStringContainsString('font-size="44"', $r['body']);
                }
            }
            $this->assertCount(4, array_unique($images));
            $this->assertCount(4, array_unique($tags));
            $small = self::$server->request($url . '&fontsize=30');
            $this->assertNotSame($small['headers']['etag'], $default['headers']['etag']);
            $this->assertNotSame($small['body'], $default['body']);
        }
    }

    /** Different raw parameters may resolve to exactly the same image. */
    public function testColoursAndHttpCache(): void
    {
        $url = '/avatar/49.svg?initials=ts&seed=team-7';
        $first = self::$server->request($url);
        $this->assertSame('MISS', $first['headers']['x-devimg-cache']);
        $this->assertStringContainsString('font-weight="600"', $first['body']);
        $this->assertStringContainsString('font-family="Noto Sans, Segoe UI, Roboto, Helvetica, Arial, sans-serif"', $first['body']);
        $this->assertStringContainsString('sandbox', $first['headers']['content-security-policy']);
        preg_match('/fill="#([a-f0-9]{6})"/', $first['body'], $match);
        $same = self::$server->request('/avatar/49?initials=TS&bg=' . $match[1] . '&seed=ignored');
        $this->assertSame('HIT', $same['headers']['x-devimg-cache']);
        $this->assertSame($first['body'], $same['body']);
        $this->assertSame($first['headers']['etag'], $same['headers']['etag']);
        $this->assertSame(304, self::$server->request($url, ['If-None-Match' => $same['headers']['etag']])['status']);
        $this->assertStringContainsString($match[0], self::$server->request('/avatar/32?initials=B&seed=team-7')['body']);
        $this->assertStringContainsString('<g fill="#000000">', self::$server->request($url . '&bg=fff')['body']);
        $this->assertStringContainsString('<g fill="#ffffff">', self::$server->request($url . '&bg=000')['body']);
        $this->assertStringContainsString('<g fill="#abcdef">', self::$server->request($url . '&fg=abcdef')['body']);
    }

    /** Check corners, shape, transparency and the location of both letters on small canvases. */
    public function testShapesAndInk(): void
    {
        foreach (['circle' => 50, 'rounded' => 20, 'square' => 0] as $shape => $radius) {
            $query = "?shape=$shape&bg=000&fg=fff";
            $this->assertStringContainsString('rx="' . $radius . '"', self::$server->request('/avatar/32' . $query)['body']);
            foreach (['png', 'webp'] as $format) {
                $icon = imagecreatefromstring(self::$server->request("/avatar/64.$format$query")['body']);
                $this->assertGreaterThan(220, imagecolorat($icon, 32, 22) & 255);
                $this->assertGreaterThan(220, imagecolorat($icon, 32, 42) & 255);
                foreach ([24, 32, 48, 64, 128, 257] as $size) {
                    $url = "/avatar/$size.$format$query&initials=WW";
                    $r = self::$server->request($url);
                    $this->assertSame("image/$format", $r['headers']['content-type']);
                    $img = imagecreatefromstring($r['body']);
                    $this->assertSame([$size, $size], [imagesx($img), imagesy($img)]);
                    $this->assertSame($radius ? 127 : 0, imagecolorat($img, 0, 0) >> 24, $url);
                    $test = (int) round($size * 0.1);
                    $this->assertSame($radius === 50 ? 127 : 0, imagecolorat($img, $test, $test) >> 24, $url);
                    if ($radius > 0) {
                        $partial = false;
                        for ($x = 0; $x < $size; $x++) {
                            $alpha = imagecolorat($img, $x, 0) >> 24;
                            $partial = $partial || ($alpha > 0 && $alpha < 127);
                        }
                        $this->assertTrue($partial, "Antialiased edge: $url");
                    }
                    $xs = $ys = [];
                    for ($y = 0; $y < $size; $y++) {
                        for ($x = 0; $x < $size; $x++) {
                            $pixel = imagecolorat($img, $x, $y);
                            if (($pixel >> 24) === 0 && ($pixel & 255) > 100) {
                                $xs[] = $x;
                                $ys[] = $y;
                            }
                        }
                    }
                    $this->assertNotEmpty($xs, $url);
                    $this->assertGreaterThan($size * 0.55, max($xs) - min($xs), $url);
                    foreach ([$xs, $ys] as $coords) {
                        $this->assertEqualsWithDelta($size - 1, min($coords) + max($coords), max(2, $size * 0.07), $url);
                    }
                }
            }
        }
    }

    /** Disk caching can be disabled independently of HTTP validation. */
    public function testServerCacheDisabled(): void
    {
        $server = new ServerHarness(['cache' => ['enabled' => false]], false);
        $server->start();
        try {
            foreach (['svg', 'png', 'webp'] as $format) {
                $url = "/avatar/48.$format?initials=TS";
                $first = $server->request($url);
                $this->assertSame('NONE', $first['headers']['x-devimg-cache']);
                $this->assertSame('NONE', $server->request($url)['headers']['x-devimg-cache']);
                $this->assertSame(304, $server->request($url, ['If-None-Match' => $first['headers']['etag']])['status']);
            }
        } finally {
            $server->stop();
        }
    }

    /** Reject invalid inputs instead of silently truncating or rounding them. */
    public function testBadParameters(): void
    {
        foreach (['15', '513', '64?weight=450', '64?weight=bold', '64?fontsize=19', '64?fontsize=71', '64?fontsize=4.5', '9', '64x64', '2001', '64.jpg', '64?shape=star', '64?initials=ABC', '64?initials=1', '64?initials=%FF',
            '64?initials=%3C', '64?initials[]=a', '64?seed=', '64?seed=' . str_repeat('x', 101), '64?bg=z', '64?fg=xy'] as $bad) {
            $this->assertSame(400, self::$server->request('/avatar/' . $bad)['status'], $bad);
        }
    }

    /** SVG lettering remains available even if FreeType cannot measure it. */
    public function testSvgWithoutFreeType(): void
    {
        $server = new ServerHarness([], false, ['disable_functions=imagettfbbox,imagettftext']);
        $server->start();
        try {
            $this->assertStringContainsString('>WW</text>', $server->request('/avatar/32?initials=WW')['body']);
        } finally {
            $server->stop();
        }
    }
}
