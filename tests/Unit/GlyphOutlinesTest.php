<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tschueller\DevImages\Image\GlyphOutlines;

/** Compares the outlines read from the bundled fonts with FreeType, which draws the raster avatars. */
final class GlyphOutlinesTest extends TestCase
{
    /** @return array<string, array{string}> All bundled faces. */
    public static function faces(): array
    {
        return ['Regular' => ['Regular'], 'Medium' => ['Medium'], 'SemiBold' => ['SemiBold'], 'Bold' => ['Bold']];
    }

    /** Every accepted letter has the FreeType box, or no outline if the font lacks it. */
    #[DataProvider('faces')]
    public function testLettersMatchFreeType(string $face): void
    {
        $file = self::font($face);
        $font = new GlyphOutlines($file);
        $covered = 0;
        foreach (self::acceptedLetters() as $letter) {
            $outline = $font->outline($letter);
            if ($outline === null) {
                // Everyday Latin, Greek and Cyrillic must be there; only rare letters may be missing.
                $this->assertGreaterThan(0x4FF, mb_ord($letter, 'UTF-8'), "$face $letter");
                continue;
            }
            $covered++;
            $this->assertMatchesRegularExpression('/^(?:M-?[\d.]+ -?[\d.]+(?:l-?[\d.]+ -?[\d.]+|q-?[\d.]+ -?[\d.]+ -?[\d.]+ -?[\d.]+)+z)+$/D', $outline['path'], "$face $letter");
            $this->assertSameBox(self::freeTypeBox($file, $letter), $outline['box'], "$face $letter");
        }
        // 1216 with PHP 8.4. The exact number depends on the Unicode version of PHP.
        $this->assertGreaterThan(1200, $covered);
    }

    /** Pairs are spaced like in the raster output, which applies no kerning. */
    #[DataProvider('faces')]
    public function testPairsAreSpacedLikeFreeType(string $face): void
    {
        $file = self::font($face);
        $font = new GlyphOutlines($file);
        foreach (['TS', 'WW', 'ÖM', 'AV', 'LT', 'ΓΑ', 'ЖЩ'] as $pair) {
            $this->assertSameBox(self::freeTypeBox($file, $pair), $font->outline($pair)['box'], "$face $pair");
        }
    }

    /** Boxes alone would not notice wrong curves or a filled counter, so compare the filled shapes as well. */
    #[DataProvider('faces')]
    public function testShapesMatchFreeType(string $face): void
    {
        $file = self::font($face);
        $font = new GlyphOutlines($file);
        foreach (['S', 'O', 'B', 'Ö', 'Å', 'Ω', 'Θ', 'Ж', 'Ф', 'Ǻ'] as $letter) {
            $outline = $font->outline($letter);
            // 1200 px canvas, one pixel per font unit, baseline at y = 1000.
            $expected = imagecreatetruecolor(1200, 1300);
            imagettftext($expected, 750, 0, 50, 1000, -0xffffff, $file, $letter); // negative: no antialiasing
            $different = 0;
            $ink = 0;
            for ($y = 5; $y < 1300; $y += 10) {
                $crossings = self::crossings($outline['path'], $y - 1000 + 0.5);
                for ($x = 5; $x < 1200; $x += 10) {
                    $winding = 0;
                    foreach ($crossings as [$at, $direction]) {
                        $winding += $at < $x - 50 + 0.5 ? $direction : 0;
                    }
                    $drawn = (imagecolorat($expected, $x, $y) & 255) > 127;
                    $ink += $drawn ? 1 : 0;
                    $different += $drawn !== ($winding !== 0) ? 1 : 0;
                }
            }
            $this->assertGreaterThan(500, $ink, "$face $letter");
            // Only single samples exactly on an edge may differ.
            $this->assertLessThanOrEqual($ink * 0.01, $different, "$face $letter");
        }
    }

    /** One missing letter is enough to leave the whole text to the caller. */
    public function testMissingLetter(): void
    {
        $font = new GlyphOutlines(self::font('Bold'));
        $this->assertNull($font->outline('Ａ'));
        $this->assertNull($font->outline('TＡ'));
        $this->assertNull($font->outline("\u{10780}"));
    }

    /** A damaged installation must not produce empty avatars. */
    public function testMissingFontFile(): void
    {
        $this->expectException(\RuntimeException::class);
        new GlyphOutlines(self::font('Missing'));
    }

    /** Compares two boxes. Other FreeType builds may round differently, so allow two of 1000 units. */
    private function assertSameBox(array $expected, array $actual, string $message): void
    {
        foreach ($expected as $i => $edge) {
            $this->assertEqualsWithDelta($edge, $actual[$i], 2, $message);
        }
    }

    /** Path of a bundled face. */
    private static function font(string $face): string
    {
        return dirname(__DIR__, 2) . "/resources/fonts/NotoSans-$face.ttf";
    }

    /** @return list<string> Letters after the validation and uppercase conversion in AvatarSpec. */
    private static function acceptedLetters(): array
    {
        $letters = [];
        for ($code = 0x41; $code < 0x20000; $code++) {
            $letter = $code >= 0xD800 && $code < 0xE000 ? '' : mb_chr($code, 'UTF-8');
            if (preg_match('/^(?=\p{L})[\p{Latin}\p{Greek}\p{Cyrillic}]$/uD', $letter)) {
                $letters[mb_convert_case(str_replace('ß', 'ẞ', $letter), MB_CASE_UPPER_SIMPLE, 'UTF-8')] = true;
            }
        }
        return array_map(strval(...), array_keys($letters));
    }

    /**
     * Measures with GD at 1000 px per em, so that one pixel is one font unit.
     * @return array{int, int, int, int} Left, top, right, bottom.
     */
    private static function freeTypeBox(string $file, string $text): array
    {
        $box = imagettfbbox(750, 0, $file, $text);
        return [$box[0], $box[7], $box[2], $box[1]];
    }

    /**
     * Intersects a path with a horizontal line, flattening each curve into short lines.
     * @return list<array{float, int}> X position and direction of each crossing.
     */
    private static function crossings(string $path, float $y): array
    {
        $crossings = [];
        $x0 = $y0 = 0.0;
        $line = function (float $x1, float $y1) use (&$x0, &$y0, &$crossings, $y): void {
            if (($y0 <= $y) !== ($y1 <= $y)) {
                $crossings[] = [$x0 + ($y - $y0) * ($x1 - $x0) / ($y1 - $y0), $y1 > $y0 ? 1 : -1];
            }
            [$x0, $y0] = [$x1, $y1];
        };
        preg_match_all('/([Mlqz])([^Mlqz]*)/', $path, $commands, PREG_SET_ORDER);
        foreach ($commands as [, $command, $arguments]) {
            $n = array_map(floatval(...), explode(' ', $arguments));
            if ($command === 'M') {
                [$x0, $y0] = $n;
            } elseif ($command === 'l') {
                $line($x0 + $n[0], $y0 + $n[1]);
            } elseif ($command === 'q') {
                [$x, $top] = [$x0, $y0];
                for ($i = 1; $i <= 8; $i++) {
                    $t = $i / 8;
                    $line($x + 2 * $t * (1 - $t) * $n[0] + $t * $t * $n[2], $top + 2 * $t * (1 - $t) * $n[1] + $t * $t * $n[3]);
                }
            }
        }
        return $crossings;
    }
}
