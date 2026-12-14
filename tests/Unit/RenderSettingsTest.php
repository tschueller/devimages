<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Image\Color;
use Tschueller\DevImages\Image\Formats;
use Tschueller\DevImages\Image\PlaceholderSpec;
use Tschueller\DevImages\Image\TextLayout;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/** Regression tests (review finding M2): settings that change the output must change cache keys and ETags. */
final class RenderSettingsTest extends TestCase
{
    private function config(array $override): Config
    {
        $dir = TestEnv::tempDir('rs');
        file_put_contents($dir . '/c.php', '<?php return ' . var_export($override, true) . ';');
        $c = Config::load(TestEnv::root(), $dir . '/c.php');
        TestEnv::removeDir($dir);
        return $c;
    }

    public function testEncoderSettingsChangeTheFingerprint(): void
    {
        $base = $this->config([]);
        foreach ([
            ['jpg', ['defaults' => ['jpeg_quality' => 50]]],
            ['webp', ['defaults' => ['webp_quality' => 50]]],
            ['png', ['defaults' => ['png_compression' => 1]]],
        ] as [$format, $override]) {
            $this->assertNotSame(Formats::settingsFingerprint($base, $format), Formats::settingsFingerprint($this->config($override), $format), $format);
        }
        $other = $this->config(['defaults' => ['jpeg_quality' => 50]]);
        $this->assertSame(Formats::settingsFingerprint($base, 'svg'), Formats::settingsFingerprint($other, 'svg'));
        $this->assertSame(Formats::settingsFingerprint($base, 'png'), Formats::settingsFingerprint($other, 'png'), 'unrelated settings keep the key');
    }

    public function testPlaceholderKeyDependsOnRenderSettings(): void
    {
        $spec = new PlaceholderSpec(100, 100, 'jpg', new Color(1, 2, 3), new Color(255, 255, 255), 'x');
        $this->assertNotSame($spec->cacheKey('jpg-q85|font-a'), $spec->cacheKey('jpg-q30|font-a'));
        $this->assertNotSame($spec->cacheKey('jpg-q85|font-a'), $spec->cacheKey('jpg-q85|font-b'));
        $this->assertSame($spec->cacheKey('same'), $spec->cacheKey('same'));
    }

    public function testFontFingerprintChangesWhenTheFontFileIsReplaced(): void
    {
        $dir = TestEnv::tempDir('font');
        $font = $dir . '/f.ttf';
        copy(TestEnv::root() . '/resources/fonts/NotoSans-Bold.ttf', $font);
        $before = (new TextLayout($font))->fingerprint();
        touch($font, time() + 100);
        clearstatcache();
        $after = (new TextLayout($font))->fingerprint();
        $this->assertSame($before, $after, 'a changed timestamp alone is not a different font');
        $this->assertStringContainsString('f.ttf', $before);

        // Same name, same length, same mtime, different glyph data: the fingerprint must still differ.
        $data = (string) file_get_contents($font);
        $mtime = filemtime($font);
        $changed = $data;
        $changed[strlen($changed) - 1] = $changed[strlen($changed) - 1] === 'A' ? 'B' : 'A';
        file_put_contents($font, $changed);
        touch($font, $mtime);
        clearstatcache();
        $this->assertSame(strlen($data), filesize($font));
        $other = (new TextLayout($font))->fingerprint();
        TestEnv::removeDir($dir);
        $this->assertNotSame($before, $other);
    }
}
