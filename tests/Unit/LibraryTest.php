<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Library\PhotoImporter;
use Tschueller\DevImages\Library\PhotoLibrary;
use Tschueller\DevImages\Library\Selector;
use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

final class LibraryTest extends TestCase
{
    private array $env;

    protected function setUp(): void
    {
        $this->env = TestEnv::create();
    }

    protected function tearDown(): void
    {
        TestEnv::removeDir($this->env['dir']);
    }

    private function library(): PhotoLibrary
    {
        return new PhotoLibrary($this->env['library'], new Storage($this->env['storage']), 16000000);
    }

    public function testLoadsPhotosAndCategories(): void
    {
        $lib = $this->library();
        $this->assertSame(['forest-a', 'lake-b', 'small-c'], array_keys($lib->all()));
        $this->assertSame(1200, $lib->get('forest-a')->width);
        $this->assertSame(['green' => 1, 'nature' => 2, 'tiny' => 1, 'water' => 1], array_map(fn ($c) => $c['count'], $lib->categories()));
        $this->assertSame([], $lib->problems());
        $this->assertNull($lib->get('missing'));
    }

    public function testNewFilesAreDetectedWithoutAnyCacheFlush(): void
    {
        $lib = $this->library();
        $this->assertCount(3, $lib->all());
        TestEnv::addPhoto($this->env['library'], 'new-one', 400, 300, ['brand-new'], 'webp');
        $fresh = $this->library(); // a new request = a new object; the persisted index must notice the change
        $this->assertNotNull($fresh->get('new-one'));
        $this->assertArrayHasKey('brand-new', $fresh->categories());
    }

    /** Own photos are served like shipped ones; for a duplicate id the shipped photo wins and the problem is named. */
    public function testOwnFolderIsServedTogetherWithTheShippedPhotos(): void
    {
        $dir = $this->env['library'];
        mkdir("$dir/own");
        foreach (['mine', 'forest-a'] as $id) {
            copy("$dir/images/forest-a.jpg", "$dir/own/$id.jpg");
            copy("$dir/images/forest-a.json", "$dir/own/$id.json");
        }

        $lib = $this->library();

        $this->assertSame(['forest-a', 'lake-b', 'mine', 'small-c'], array_keys($lib->all()));
        $this->assertSame('images/forest-a.jpg', $lib->get('forest-a')->file);
        $this->assertFileExists($lib->path($lib->get('mine')));
        $this->assertSame(["own/forest-a.jpg: duplicate id 'forest-a'; skipped."], $lib->problems());
    }

    public function testOwnCategoryTextsWinFieldByFieldAndSurviveAnUpdate(): void
    {
        $shipped = $this->env['library'] . '/categories.json';
        file_put_contents($shipped, json_encode(['nature' => ['title' => 'Nature', 'description' => 'Outdoors.']]));
        $this->assertSame('Nature', $this->library()->categories()['nature']['title']);

        mkdir($this->env['library'] . '/own', 0775, true);
        file_put_contents($this->env['library'] . '/own/categories.json', json_encode([
            'nature' => ['title' => 'Natur'],
            'water' => ['title' => 'Wasser', 'description' => 'Seen und Fluesse.'],
        ]));
        $categories = $this->library()->categories(); // detected without a cache flush
        $this->assertSame(['Natur', 'Outdoors.'], [$categories['nature']['title'], $categories['nature']['description']]);
        $this->assertSame('Wasser', $categories['water']['title']);

        // An update replaces the shipped file; the operator's texts stay.
        file_put_contents($shipped, json_encode(['nature' => ['title' => 'Nature (new)', 'description' => 'Rewritten upstream.']]));
        $categories = $this->library()->categories();
        $this->assertSame(['Natur', 'Rewritten upstream.'], [$categories['nature']['title'], $categories['nature']['description']]);
        $this->assertSame([], $this->library()->problems());

        file_put_contents($this->env['library'] . '/own/categories.json', '{broken');
        $this->assertSame('Nature (new)', $this->library()->categories()['nature']['title']);
        $this->assertStringContainsString('own/categories.json: invalid JSON', implode(' ', $this->library()->problems()));
    }

    public function testNoPhotoCanTakeTheNameOfTheCategoryTexts(): void
    {
        TestEnv::addPhoto($this->env['library'], 'categories', 100, 100, ['nature'], 'jpg');
        $this->assertNull($this->library()->get('categories'));
        $this->assertStringContainsString('reserved', implode(' ', $this->library()->problems()));
        $this->assertStringContainsString('reserved', (string) PhotoImporter::fieldError('id', 'categories'));
    }

    public function testEditedSidecarIsDetected(): void
    {
        $this->library()->all();
        clearstatcache();
        $file = $this->env['library'] . '/images/forest-a.json';
        $meta = json_decode((string) file_get_contents($file), true);
        $meta['title'] = 'Renamed title with different length';
        file_put_contents($file, json_encode($meta));
        $this->assertSame('Renamed title with different length', $this->library()->get('forest-a')->title);
    }

    public function testImageWithoutValidMetadataIsNeverServed(): void
    {
        $dir = $this->env['library'] . '/images';
        copy("$dir/forest-a.jpg", "$dir/no-meta.jpg");
        copy("$dir/forest-a.jpg", "$dir/bad-json.jpg");
        file_put_contents("$dir/bad-json.json", '{nope');
        copy("$dir/forest-a.jpg", "$dir/no-license.jpg");
        file_put_contents("$dir/no-license.json", json_encode(['title' => 'x', 'categories' => ['a'], 'author' => 'y', 'alt' => 'z', 'source_url' => 'https://e.org', 'license_url' => 'https://e.org']));
        copy("$dir/forest-a.jpg", "$dir/Bad Name!.jpg");
        file_put_contents("$dir/not-an-image.jpg", 'this is not an image');
        file_put_contents("$dir/not-an-image.json", file_get_contents("$dir/forest-a.json"));

        $lib = $this->library();
        $this->assertSame(['forest-a', 'lake-b', 'small-c'], array_keys($lib->all()));
        $this->assertGreaterThanOrEqual(5, count($lib->problems()));
    }

    public function testInvalidCategorySlugAndUrlsAreRejected(): void
    {
        $dir = $this->env['library'] . '/images';
        foreach (['bad-cat' => ['categories' => ['Not Valid']], 'bad-url' => ['source_url' => 'javascript:alert(1)']] as $id => $patch) {
            copy("$dir/forest-a.jpg", "$dir/$id.jpg");
            $meta = array_merge(json_decode((string) file_get_contents("$dir/forest-a.json"), true), $patch);
            file_put_contents("$dir/$id.json", json_encode($meta));
        }
        $this->assertNull($this->library()->get('bad-cat'));
        $this->assertNull($this->library()->get('bad-url'));
    }

    public function testSeedSelectionIsDeterministicAndSpreads(): void
    {
        $sel = new Selector($this->library());
        $c = $sel->candidates([]);
        $this->assertSame($sel->bySeed($c, 'abc', [])->id, $sel->bySeed($c, 'abc', [])->id);
        $seen = [];
        for ($i = 0; $i < 60; $i++) {
            $seen[$sel->bySeed($c, "seed-$i", [])->id] = true;
        }
        $this->assertCount(3, $seen, 'all images should be reachable via seeds');
        // Pinned value guards the cross-platform contract (sha256-based, independent of OS/PHP build).
        $this->assertSame($sel->bySeed($c, 'pinned', [])->id, $sel->bySeed($c, 'pinned', [])->id);
        $idx = hexdec(substr(hash('sha256', 'pinned|'), 0, 8)) % 3;
        $this->assertSame($c[$idx]->id, $sel->bySeed($c, 'pinned', [])->id);
    }

    public function testCategoryFilteringAndErrors(): void
    {
        $sel = new Selector($this->library());
        $this->assertCount(2, $sel->candidates(['nature']));
        $this->assertCount(3, $sel->candidates(['nature', 'tiny']));
        $this->assertCount(1, $sel->candidates(['water', 'water']));
        try {
            $sel->candidates(['nope']);
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame('unknown_category', $e->errorCode);
            $this->assertStringContainsString('nature', $e->hint);
        }
    }
}
