<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Tests\Support\ServerHarness;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/** Every example URL in the README must work against the real service with the shipped photo library. */
final class DocsExamplesTest extends TestCase
{
    private static ServerHarness $s;

    public static function setUpBeforeClass(): void
    {
        self::$s = new ServerHarness(['paths' => ['library' => TestEnv::root() . '/library']], false);
        self::$s->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$s->stop();
    }

    /** @return list<string> Paths of the "GET " lines in the ```url blocks of the README. */
    private function examples(): array
    {
        $md = str_replace("\r\n", "\n", (string) file_get_contents(TestEnv::root() . '/README.md')); // checkout may use CRLF (Windows)
        preg_match_all('/```url\n(.*?)```/s', $md, $blocks);
        $paths = [];
        foreach ($blocks[1] as $block) {
            foreach (explode("\n", trim($block)) as $line) {
                if (str_starts_with($line, 'GET ')) {
                    $paths[] = substr($line, 4);
                }
            }
        }
        return $paths;
    }

    public function testReadmeContainsExamples(): void
    {
        $this->assertGreaterThanOrEqual(6, count($this->examples()));
    }

    public function testEveryExampleWorks(): void
    {
        foreach ($this->examples() as $path) {
            $r = self::$s->request($path);
            $this->assertContains($r['status'], [200, 302], "$path -> {$r['status']}");
            if ($r['status'] === 302) {
                $follow = self::$s->request($r['headers']['location']);
                $this->assertSame(200, $follow['status'], "redirect target of $path");
            }
            $type = $r['headers']['content-type'] ?? '';
            if (str_starts_with($path, '/avatar') || str_starts_with($path, '/placeholder') || (str_starts_with($path, '/photo') && $r['status'] === 200)) {
                $this->assertMatchesRegularExpression('#^image/#', $type, $path);
            }
        }
    }

    public function testLandingPagesAndStaticAssetsAreServed(): void
    {
        foreach (['/' => 'Images for developers', '/docs/' => 'Documentation', '/credits/' => 'Credits and licenses'] as $path => $needle) {
            $r = self::$s->request($path);
            $this->assertSame(200, $r['status'], $path);
            $this->assertStringContainsString($needle, $r['body']);
        }
        foreach (['/assets/app.js' => 'javascript', '/assets/style.css' => 'css', '/assets/favicon.svg' => 'svg'] as $path => $type) {
            $r = self::$s->request($path);
            $this->assertSame(200, $r['status']);
            $this->assertStringContainsString($type, $r['headers']['content-type']);
        }
        $this->assertSame(404, self::$s->request('/assets/missing.js')['status']);
    }

    /**
     * Checks the photos that belong to the project, i.e. those committed to git. Photos an operator adds locally are
     * not shipped and therefore not checked, so adding one never requires a change here.
     */
    public function testShippedLibraryIsCompleteAndLicensed(): void
    {
        exec('git -C ' . escapeshellarg(TestEnv::root()) . ' ls-files library/images', $files, $code);
        if ($code !== 0 || $files === []) {
            $this->markTestSkipped('Needs a git checkout to tell shipped photos from local ones.');
        }
        $shipped = [];
        foreach ($files as $file) {
            if (preg_match('#([^/]+)\.(jpe?g|png|webp)$#i', $file, $m) === 1) {
                $shipped[] = $m[1];
            }
        }
        $photos = array_column(json_decode(self::$s->request('/api/photos')['body'], true)['photos'], null, 'id');
        $categories = [];
        foreach ($shipped as $id) {
            $this->assertArrayHasKey($id, $photos, "$id is committed but not served");
            $p = $photos[$id];
            $this->assertNotEmpty($p['author'], $id);
            $this->assertContains($p['license'], ['CC0-1.0', 'Public Domain'], $id);
            $this->assertStringStartsWith('https://', $p['source_url'], $id);
            $this->assertNotEmpty($p['alt'], $id);
            $this->assertLessThanOrEqual(2400, max($p['width'], $p['height']), $id);
            array_push($categories, ...$p['categories']);
        }
        $counts = array_count_values($categories);
        foreach (['animals', 'architecture', 'art', 'food', 'nature', 'space'] as $category) {
            $this->assertGreaterThanOrEqual(4, $counts[$category] ?? 0, "motif variety: $category");
        }
    }
}
