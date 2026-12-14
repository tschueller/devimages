<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Library\ColorProfile;
use Tschueller\DevImages\Library\PhotoImporter;
use Tschueller\DevImages\Library\PhotoLibrary;
use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Tests\Support\FaultyFs;
use Tschueller\DevImages\Tests\Support\PhotoFixtures;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Adding own photos: image processing, metadata removal, and above all that nothing is overwritten or left half done. */
final class PhotoImporterTest extends TestCase
{
    private string $dir;
    private string $library;

    /** Creates an empty library in a temporary directory. */
    protected function setUp(): void
    {
        $this->dir = TestEnv::tempDir('import');
        $this->library = $this->dir . '/library';
        mkdir($this->library . '/images', 0775, true);
    }

    /** Removes the temporary directory. */
    protected function tearDown(): void
    {
        TestEnv::removeDir($this->dir);
    }

    /** An importer for the temporary library; the storage path can be redirected to provoke failures. */
    private function importer(int $maxSourcePixels = 8_000_000, ?string $storage = null): PhotoImporter
    {
        return new PhotoImporter($this->library, new Storage($storage ?? $this->dir . '/storage'), $maxSourcePixels);
    }

    /** Valid sidecar content; single fields can be overridden. */
    private static function meta(array $override = []): array
    {
        return $override + [
            'title' => 'Hafen am Morgen',
            'categories' => ['city'],
            'author' => 'Jane Doe',
            'license' => 'CC0-1.0',
            'license_url' => 'https://creativecommons.org/publicdomain/zero/1.0/',
            'source_url' => '',
            'alt' => 'Boats in a harbour.',
            'retrieved' => '2026-12-10',
        ];
    }

    /** @return list<string> every file in a photo folder, hidden ones included */
    private function files(string $folder = 'own'): array
    {
        return array_values(array_diff(@scandir($this->library . '/' . $folder) ?: [], ['.', '..']));
    }

    /** @return array{int, int, int} */
    private static function pixel(\GdImage $img, int $x, int $y): array
    {
        $c = imagecolorat($img, $x, $y);
        return [$c >> 16 & 255, $c >> 8 & 255, $c & 255];
    }

    /** EXIF orientation is applied, and neither EXIF nor GPS data reach the stored file. */
    public function testPhotoIsTurnedUprightAndLosesAllPrivateMetadata(): void
    {
        $input = $this->dir . '/urlaub.jpg';
        PhotoFixtures::jpeg($input, 600, 400, PhotoFixtures::exif(6)); // 6: rotate 90 degrees clockwise
        $this->assertStringContainsString(PhotoFixtures::PRIVATE_NOTE, (string) file_get_contents($input));
        $this->assertSame(6, (int) exif_read_data($input)['Orientation'], 'the fixture is valid EXIF');
        $this->assertArrayHasKey('GPSLatitude', exif_read_data($input), 'the fixture carries a position');

        $paths = $this->importer()->import($input, 'urlaub', self::meta());

        $bytes = (string) file_get_contents($paths['image']);
        $this->assertStringNotContainsString('Exif', $bytes);
        $this->assertStringNotContainsString(PhotoFixtures::PRIVATE_NOTE, $bytes);
        $img = imagecreatefromjpeg($paths['image']);
        $this->assertSame([400, 600], [imagesx($img), imagesy($img)]);
        [$top, $bottom] = [self::pixel($img, 200, 100), self::pixel($img, 200, 500)];
        $this->assertTrue($top[0] > 150 && $top[2] < 80, 'the left half (red) is now on top');
        $this->assertTrue($bottom[2] > 150 && $bottom[0] < 80, 'the right half (blue) is now at the bottom');
        $this->assertSame(self::meta(), json_decode((string) file_get_contents($paths['sidecar']), true));
    }

    /** The operator's own photo has no source page and is still accepted. */
    public function testStoredPhotoIsServedByTheLibraryWithoutASourceUrl(): void
    {
        PhotoFixtures::jpeg($this->dir . '/a.jpg', 300, 200);
        $this->importer()->import($this->dir . '/a.jpg', 'own-photo', self::meta());

        $photo = (new PhotoLibrary($this->library, new Storage($this->dir . '/storage'), 8_000_000))->get('own-photo');
        $this->assertNotNull($photo);
        $this->assertSame('', $photo->sourceUrl);
        $this->assertSame('own/own-photo.jpg', $photo->file);
        $this->assertSame([], $this->files('images'), 'the shipped folder is not touched');
        $this->assertSame([300, 200], [$photo->width, $photo->height]);
    }

    /** The longer side and the pixel limit bound the stored size; nothing is upscaled. */
    public function testLargePhotosAreScaledDownAndSmallOnesAreNotEnlarged(): void
    {
        PhotoFixtures::jpeg($this->dir . '/big.jpg', 3000, 2000);
        $this->assertSame([2400, 1600], array_values(array_intersect_key($this->importer()->inspect($this->dir . '/big.jpg'), ['outWidth' => 1, 'outHeight' => 1])));
        $this->assertSame(600, $this->importer()->inspect($this->dir . '/big.jpg', 600)['outWidth']);

        $paths = $this->importer(1_000_000)->import($this->dir . '/big.jpg', 'big', self::meta()); // the library limit wins
        [$w, $h] = getimagesize($paths['image']);
        $this->assertLessThanOrEqual(1_000_000, $w * $h);
        $this->assertEqualsWithDelta(1.5, $w / $h, 0.01);

        PhotoFixtures::jpeg($this->dir . '/small.jpg', 300, 200);
        $this->assertSame(300, $this->importer()->inspect($this->dir . '/small.jpg')['outWidth']);
    }

    /** The ways an input can be transparent. */
    public static function transparentInputs(): array
    {
        return ['PNG with alpha channel' => ['png'], 'palette PNG with a transparent colour' => ['palette'], 'WebP' => ['webp']];
    }

    /** JPEG has no transparency, so transparent areas must not turn black. */
    #[DataProvider('transparentInputs')]
    public function testTransparentAreasBecomeWhite(string $kind): void
    {
        if ($kind === 'palette') {
            $img = imagecreate(100, 100);
            imagecolortransparent($img, (int) imagecolorallocate($img, 255, 0, 255));
        } else {
            $img = imagecreatetruecolor(100, 100);
            imagealphablending($img, false);
            imagesavealpha($img, true);
            imagefill($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 0, 127));
        }
        $file = $this->dir . '/t.' . ($kind === 'webp' ? 'webp' : 'png');
        $kind === 'webp' ? imagewebp($img, $file) : imagepng($img, $file);

        $paths = $this->importer()->import($file, 'clear', self::meta());

        $this->assertSame([255, 255, 255], self::pixel(imagecreatefromjpeg($paths['image']), 50, 50));
    }

    /** Only profiles other than sRGB change colours and need a warning. */
    public function testForeignColourProfilesAreReportedAndSrgbIsNot(): void
    {
        PhotoFixtures::jpeg($this->dir . '/p3.jpg', 100, 100, PhotoFixtures::exif(1) . PhotoFixtures::icc('Display P3'));
        PhotoFixtures::jpeg($this->dir . '/srgb.jpg', 100, 100, PhotoFixtures::icc('sRGB IEC61966-2.1'));
        PhotoFixtures::jpeg($this->dir . '/none.jpg', 100, 100);

        $warnings = $this->importer()->inspect($this->dir . '/p3.jpg')['warnings'];
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('"Display P3"', $warnings[0]);
        $this->assertSame([], $this->importer()->inspect($this->dir . '/srgb.jpg')['warnings']);
        $this->assertSame([], $this->importer()->inspect($this->dir . '/none.jpg')['warnings']);
    }

    /** A PNG stores its profile compressed: a few kilobytes must not unpack into any amount of memory. */
    public function testOversizedPngColourProfileIsNotUnpacked(): void
    {
        PhotoFixtures::pngWithProfile($this->dir . '/p3.png', 'Display P3');
        $this->assertSame('Display P3', ColorProfile::name($this->dir . '/p3.png', 'png'));

        PhotoFixtures::pngWithProfile($this->dir . '/huge.png', 'Display P3', 8 * 1024 * 1024);
        $this->assertSame('unknown', ColorProfile::name($this->dir . '/huge.png', 'png'), 'present, but not unpacked');
    }

    /** Files that make an id unavailable. */
    public static function takenNames(): array
    {
        return [
            'same image name' => ['own', 'taken.jpg'],
            'other image format' => ['own', 'taken.png'],
            'metadata file without image' => ['own', 'taken.json'],
            'different letter case' => ['own', 'Taken.JPG'],
            'id of a shipped photo' => ['images', 'taken.jpg'],
        ];
    }

    /** A taken id is refused and the existing file stays untouched. */
    #[DataProvider('takenNames')]
    public function testExistingEntriesAreNeverOverwritten(string $folder, string $existing): void
    {
        @mkdir($this->library . '/own');
        file_put_contents("$this->library/$folder/$existing", 'original content');
        PhotoFixtures::jpeg($this->dir . '/new.jpg', 100, 100);

        try {
            $this->importer()->import($this->dir . '/new.jpg', 'taken', self::meta());
            $this->fail('an existing id must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("'taken' already exists", $e->getMessage());
        }
        $this->assertSame([$existing], $this->files($folder));
        $this->assertSame([], $this->files($folder === 'own' ? 'images' : 'own'));
        $this->assertSame('original content', file_get_contents("$this->library/$folder/$existing"));
    }

    /** File contents that must be refused, with a part of the expected message. */
    public static function unusableInputs(): array
    {
        $cmyk = "\xFF\xD8\xFF\xC0" . pack('nCnnC', 20, 8, 100, 100, 4) . str_repeat("\x01\x11\x00", 4) . "\xFF\xD9";
        $animated = 'RIFF' . pack('V', 22) . 'WEBPVP8X' . pack('V', 10) . "\x02\0\0\0" . "\x63\0\0\x63\0\0";
        return [
            'not an image' => ['text', 'Not a readable'],
            'GIF' => ["GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff;", 'Not a readable'],
            'CMYK JPEG' => [$cmyk, 'CMYK'],
            'animated WebP' => [$animated, 'Animated'],
        ];
    }

    /** Unsupported inputs are explained and nothing is written. */
    #[DataProvider('unusableInputs')]
    public function testUnusableInputsAreRefusedWithoutLeavingFiles(string $content, string $message): void
    {
        file_put_contents($this->dir . '/in', $content);
        try {
            $this->importer()->import($this->dir . '/in', 'x', self::meta());
            $this->fail('the input must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame([], $this->files());
    }

    /** Metadata the library would reject or that is unsafe. */
    public static function invalidMetadata(): array
    {
        return [
            'empty title' => [['title' => ' ']],
            'no category' => [['categories' => []]],
            'bad category' => [['categories' => ['Not Valid']]],
            'script URL as source' => [['source_url' => 'javascript:alert(1)']],
            'missing license URL' => [['license_url' => '']],
            'control character' => [['author' => "a\nb"]],
            'invalid UTF-8' => [['alt' => "caf\xE9"]],
        ];
    }

    /** Metadata is checked before any file is created. */
    #[DataProvider('invalidMetadata')]
    public function testInvalidMetadataIsRefusedWithoutLeavingFiles(array $override): void
    {
        PhotoFixtures::jpeg($this->dir . '/a.jpg', 100, 100);
        try {
            $this->importer()->import($this->dir . '/a.jpg', 'x', self::meta($override));
            $this->fail('the metadata must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('Invalid ', $e->getMessage());
        }
        $this->assertSame([], $this->files());
    }

    /** No half-finished entry stays behind when a late step fails. */
    public function testFailureAfterWritingRemovesTheNewFilesAgain(): void
    {
        PhotoFixtures::jpeg($this->dir . '/a.jpg', 100, 100);
        // The final library check reads the new metadata back and gets nothing; both files are written by then.
        $library = FaultyFs::wrap($this->library);
        FaultyFs::$emptyRead = '#/own/x\.json$#';
        try {
            (new PhotoImporter($library, new Storage($this->dir . '/storage'), 8_000_000))->import($this->dir . '/a.jpg', 'x', self::meta());
            $this->fail('the import must fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('does not accept', $e->getMessage());
        } finally {
            FaultyFs::reset();
        }
        $this->assertSame([], $this->files());
    }

    /** Umlauts, spaces and Windows paths turn into a valid id. */
    public function testIdIsSuggestedFromTheFileName(): void
    {
        $this->assertSame('hafen-am-morgen', PhotoImporter::suggestId('C:\\Bilder\\Hafen am Morgen.JPG'));
        $this->assertSame('muenchen-strasse', PhotoImporter::suggestId('/home/a/München_Straße.jpeg'));
        $this->assertSame('', PhotoImporter::suggestId('___.png'));
        $this->assertLessThanOrEqual(64, strlen(PhotoImporter::suggestId(str_repeat('abc ', 40) . '.jpg')));
    }
}
