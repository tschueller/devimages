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

    /** Every accepted letter and digit covers the area that GD draws, or has no outline if the font lacks it. */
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
            $this->assertDrawnBox($outline['box'], $file, $letter);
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
        foreach (['TS', 'WW', 'ÖM', 'AV', 'LT', 'ΓΑ', 'ЖЩ', 'A7', '42', '11'] as $pair) {
            $this->assertDrawnBox($font->outline($pair)['box'], $file, $pair);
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

    /**
     * Draws the text with GD at 250 px per em, so that one pixel is four font units, and compares the inked area.
     * imagettfbbox() is no reference: depending on the GD build, its right edge is the advance width, not the ink.
     * @param array{int, int, int, int} $box Left, top, right, bottom of the outline in font units.
     */
    private function assertDrawnBox(array $box, string $file, string $text): void
    {
        // Search only the expected area plus a margin. Ink beyond it would touch the border and fail as well.
        $margin = 10;
        [$x, $y] = [$margin - (int) floor($box[0] / 4), $margin - (int) floor($box[1] / 4)];
        [$width, $height] = [$x + (int) ceil($box[2] / 4) + $margin, $y + (int) ceil($box[3] / 4) + $margin];
        $img = imagecreatetruecolor($width, $height);
        imagettftext($img, 187.5, 0, $x, $y, -0xffffff, $file, $text); // negative: no antialiasing
        // Cropping always keeps the marked corner, so the new size tells the distance to the opposite edges.
        imagesetpixel($img, 0, 0, 0xffffff);
        $toBottomRight = imagecropauto($img, IMG_CROP_BLACK);
        imagesetpixel($img, 0, 0, 0);
        imagesetpixel($img, $width - 1, $height - 1, 0xffffff);
        $toTopLeft = imagecropauto($img, IMG_CROP_BLACK);
        $drawn = [
            $width - imagesx($toTopLeft) - $x, $height - imagesy($toTopLeft) - $y,
            imagesx($toBottomRight) - $x, imagesy($toBottomRight) - $y,
        ];
        foreach ($drawn as $i => $edge) {
            // Two pixels for hinting and rounding; the kerning of AV would be larger.
            $this->assertEqualsWithDelta(4 * $edge, $box[$i], 8, basename($file) . " $text, edge $i");
        }
    }

    /** Path of a bundled face. */
    private static function font(string $face): string
    {
        return dirname(__DIR__, 2) . "/resources/fonts/NotoSans-$face.ttf";
    }

    /** @return list<string> Letters and digits after the validation and uppercase conversion in AvatarSpec. */
    private static function acceptedLetters(): array
    {
        $letters = array_fill_keys(range('0', '9'), true);
        for ($code = 0x41; $code < 0x20000; $code++) {
            $letter = $code >= 0xD800 && $code < 0xE000 ? '' : mb_chr($code, 'UTF-8');
            if (preg_match('/^(?=\p{L})[\p{Latin}\p{Greek}\p{Cyrillic}]$/uD', $letter)) {
                $letters[mb_convert_case(str_replace('ß', 'ẞ', $letter), MB_CASE_UPPER_SIMPLE, 'UTF-8')] = true;
            }
        }
        return array_map(strval(...), array_keys($letters));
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
