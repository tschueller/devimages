<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Cli\LibraryAdd;
use Tschueller\DevImages\Library\PhotoImporter;
use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Tests\Support\PhotoFixtures;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/** The dialogue of `library:add`: what is asked, what is filled in, and what happens without a terminal. */
final class LibraryAddTest extends TestCase
{
    private string $dir;

    /** Creates an empty library and one input photo. */
    protected function setUp(): void
    {
        $this->dir = TestEnv::tempDir('dialog');
        mkdir($this->dir . '/library/images', 0775, true);
        PhotoFixtures::jpeg($this->dir . '/Mein Foto.jpg', 300, 200);
    }

    /** Removes the temporary directory. */
    protected function tearDown(): void
    {
        TestEnv::removeDir($this->dir);
    }

    /**
     * Runs the command with the given arguments and typed answers.
     *
     * @return array{code: int, out: string, err: string}
     */
    private function command(array $args, string $answers = '', bool $interactive = false, string $knownAuthor = ''): array
    {
        [$in, $out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        fwrite($in, $answers);
        rewind($in);
        $importer = new PhotoImporter($this->dir . '/library', new Storage($this->dir . '/storage'), 8_000_000);
        $code = (new LibraryAdd($importer, ['nature', 'space'], $in, $out, $err, $interactive, $knownAuthor))->run($args);
        return ['code' => $code, 'out' => (string) stream_get_contents($out, -1, 0), 'err' => (string) stream_get_contents($err, -1, 0)];
    }

    /** The metadata file written for an id. */
    private function sidecar(string $id): array
    {
        return json_decode((string) file_get_contents($this->dir . "/library/own/$id.json"), true);
    }

    /** All files in the library, to prove that nothing was written. */
    private function images(): array
    {
        return array_values(array_diff(@scandir($this->dir . '/library/own') ?: [], ['.', '..']));
    }

    /** An own photo: id from the title, a confirmed category, and all rights kept by just pressing Enter. */
    public function testOwnPhotoKeepsAllRightsUnlessReleased(): void
    {
        $answers = implode("\n", [
            'Hafen am Morgen',
            '',                 // id: accept the suggestion from the title
            'Boote im Hafen',
            'citty',            // typo: a new category ...
            'n',                // ... which is not confirmed
            'city, nature',
            'y',
            '',                 // own photo: yes
            'Erika Müller',
            '',                 // license: keep all rights
        ]) . "\n";

        $r = $this->command([$this->dir . '/Mein Foto.jpg'], $answers, true);

        $this->assertSame('', $r['err']);
        $this->assertSame(0, $r['code']);
        $this->assertStringContainsString('ID (name in the image address) [hafen-am-morgen]: ', $r['out']);
        $this->assertStringContainsString('(existing: nature, space)', $r['out']);
        $this->assertStringContainsString('New category: citty. Create it? [y/N]: ', $r['out']);
        $this->assertStringContainsString('library/own/categories.json', $r['out']);
        $this->assertStringContainsString('License of your photo [All rights reserved]: ', $r['out']);
        $this->assertStringContainsString('not a protection', $r['out']);
        $this->assertStringNotContainsString('License URL', $r['out']);
        $this->assertStringNotContainsString('Source URL', $r['out']);
        $this->assertSame([
            'title' => 'Hafen am Morgen',
            'categories' => ['city', 'nature'],
            'author' => 'Erika Müller',
            'license' => 'All rights reserved',
            'license_url' => '',
            'source_url' => '',
            'alt' => 'Boote im Hafen',
            'retrieved' => date('Y-m-d'),
        ], $this->sidecar('hafen-am-morgen'));
    }

    /** CC0 has to be typed; "y" is not a license. The author of the last own photo is suggested. */
    public function testReleasingAsCc0AndSuggestedAuthor(): void
    {
        $answers = implode("\n", ['Sky', '', 'A sky', 'space', '', '', 'y', 'cc0']) . "\n";

        $r = $this->command([$this->dir . '/Mein Foto.jpg'], $answers, true, 'Jane Doe');

        $this->assertSame(0, $r['code'], $r['err']);
        $this->assertStringContainsString('Your name [Jane Doe]: ', $r['out']);
        $this->assertStringContainsString('Type a license name', $r['out']);
        $this->assertSame('Jane Doe', $this->sidecar('sky')['author']);
        $this->assertSame('CC0-1.0', $this->sidecar('sky')['license']);
        $this->assertSame('https://creativecommons.org/publicdomain/zero/1.0/', $this->sidecar('sky')['license_url']);
    }

    /** A photo by someone else needs license and source; wrong answers repeat the question. */
    public function testPhotoByOthersNeedsLicenseLinkAndSource(): void
    {
        $answers = implode("\n", [
            'Title', 'Not Valid', 'ok-id', 'Alt', 'space',
            'n',                                // not an own photo
            'A',
            'Own terms',
            'nope', 'https://example.org/terms',
            '', 'https://example.org/p',        // the source is required here
        ]) . "\n";

        $r = $this->command([$this->dir . '/Mein Foto.jpg'], $answers, true, 'Jane Doe');

        $this->assertSame(0, $r['code'], $r['err']);
        $this->assertStringContainsString("Use a-z, 0-9 and '-'", $r['out']);
        $this->assertStringNotContainsString('[Jane Doe]', $r['out']);
        $this->assertSame('https://example.org/terms', $this->sidecar('ok-id')['license_url']);
        $this->assertSame('https://example.org/p', $this->sidecar('ok-id')['source_url']);
        $this->assertStringContainsString('needs review', $r['out']);
    }

    /** Aborting the dialogue leaves the library unchanged. */
    public function testEndOfInputAddsNothing(): void
    {
        $r = $this->command([$this->dir . '/Mein Foto.jpg'], "Title\nid\n", true);

        $this->assertSame(1, $r['code']);
        $this->assertStringContainsString('Input ended', $r['err']);
        $this->assertSame([], $this->images());
    }

    /** Scripts get a list of what is missing instead of a question. */
    public function testWithoutATerminalTheMissingOptionsAreNamed(): void
    {
        $r = $this->command([$this->dir . '/Mein Foto.jpg', '--title=T']);

        $this->assertSame(1, $r['code']);
        $this->assertStringContainsString('Missing options: --alt, --category, --author, --license.', $r['err']);
        $this->assertSame([], $this->images());
    }

    /** The same rules as in the dialogue apply to options. */
    public function testWithoutATerminalOptionsAreEnoughButNewCategoriesNeedAFlag(): void
    {
        $args = [$this->dir . '/Mein Foto.jpg', '--title=T', '--alt=A', '--author=B', '--license=PDM-1.0', '--category=city'];

        $refused = $this->command($args);
        $this->assertSame(1, $refused['code']);
        $this->assertStringContainsString('--new-category', $refused['err']);
        $this->assertSame([], $this->images());

        $added = $this->command([...$args, '--new-category']);
        $this->assertSame(0, $added['code'], $added['err']);
        $this->assertSame('https://creativecommons.org/publicdomain/mark/1.0/', $this->sidecar('t')['license_url']);

        $again = $this->command([...$args, '--new-category']);
        $this->assertSame(1, $again['code']);
        $this->assertStringContainsString('already exists', $again['err']);
    }

    /** Without a terminal the own license is never assumed, and "All rights reserved" needs no link. */
    public function testReservedPhotoByOptions(): void
    {
        $r = $this->command([$this->dir . '/Mein Foto.jpg', '--title=Pier', '--alt=A', '--author=B', '--category=space', '--license=all rights reserved']);

        $this->assertSame(0, $r['code'], $r['err']);
        $this->assertSame(['All rights reserved', '', ''], [$this->sidecar('pier')['license'], $this->sidecar('pier')['license_url'], $this->sidecar('pier')['source_url']]);
    }

    /** Typos in options, missing files and the help text. */
    public function testMistakesInTheCommandLineAreExplained(): void
    {
        $this->assertStringContainsString("Unknown option '--titel=x'", $this->command(['a.jpg', '--titel=x'])['err']);
        $this->assertStringContainsString('exactly one image', $this->command([])['err']);
        $this->assertStringContainsString('File not found', $this->command([$this->dir . '/missing.jpg'])['err']);
        $this->assertStringContainsString('--max-edge', $this->command(['a.jpg', '--max-edge=big'])['err']);
        $help = $this->command(['--help']);
        $this->assertSame(0, $help['code']);
        $this->assertStringContainsString('--new-category', $help['out']);
    }
}
