<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Image\Color;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ColorTest extends TestCase
{
    public function testParsesShortAndLongHexWithOptionalHash(): void
    {
        $this->assertSame('aabbcc', Color::parse('abc', 'bg')->hex());
        $this->assertSame('123456', Color::parse('#123456', 'bg')->hex());
        $this->assertSame('ff00ff', Color::parse('FF00FF', 'bg')->hex());
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalidColors(string $value): void
    {
        $this->expectException(ApiException::class);
        Color::parse($value, 'bg');
    }

    public static function invalid(): array
    {
        return [[''], ['xyz'], ['12345'], ['1234567'], ['red'], ['#'], ['ff ff ff'], ["ff00\n00"], ['rgb(0,0,0)']];
    }

    public function testAutoContrastMatchesSharedFixtures(): void
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/contrast.json'), true);
        foreach ($data['cases'] as [$bg, $fg]) {
            $this->assertSame($fg, Color::parse($bg, 'bg')->autoText()->hex(), "bg=$bg");
        }
    }

    public function testAutoContrastAlwaysReadableAcrossColorSpace(): void
    {
        $min = 21.0;
        for ($r = 0; $r < 256; $r += 15) {
            for ($g = 0; $g < 256; $g += 15) {
                for ($b = 0; $b < 256; $b += 15) {
                    $bg = new Color($r, $g, $b);
                    $min = min($min, $bg->contrastWith($bg->autoText()));
                }
            }
        }
        $this->assertGreaterThanOrEqual(4.5, $min);
    }

    public function testContrastRatioKnownValues(): void
    {
        $this->assertEqualsWithDelta(21.0, (new Color(0, 0, 0))->contrastWith(new Color(255, 255, 255)), 0.01);
        $this->assertEqualsWithDelta(1.0, (new Color(10, 10, 10))->contrastWith(new Color(10, 10, 10)), 0.001);
    }
}
