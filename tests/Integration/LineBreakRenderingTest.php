<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Tests\Support\AppProbe;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for the explicit line break bug (see Unit\LineBreakTest for the cause): renders real requests in a
 * separate PHP process and checks the arrangement of the text, not only status codes and valid image files.
 * Independence from CRLF line endings is checked on the unpacked release package in PackagerTest.
 */
final class LineBreakRenderingTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function encodings(): array
    {
        return [
            'percent-encoded line feed' => ['ONE%0ATWO'],
            'percent-encoded CRLF' => ['ONE%0D%0ATWO'],
            'typed backslash-n' => ['ONE%5CnTWO'],
        ];
    }

    #[DataProvider('encodings')]
    public function testEveryLineBreakEncodingYieldsTwoLinesInSvgAndRaster(string $text): void
    {
        $svg = AppProbe::request(TestEnv::root(), "/placeholder/600x400.svg?text=$text");
        $this->assertSame(['ONE', 'TWO'], $svg['lines']);
        $this->assertGreaterThan($svg['baselines'][0], $svg['baselines'][1]);

        foreach (['png', 'jpg', 'webp'] as $format) {
            $raster = AppProbe::request(TestEnv::root(), "/placeholder/600x400.$format?bg=ffffff&fg=000000&text=$text");
            $this->assertSame(2, $raster['bands'], "$format: two separate rows of text pixels");
        }
    }

    public function testSingleLineTextStaysOneBand(): void
    {
        $this->assertSame(1, AppProbe::request(TestEnv::root(), '/placeholder/600x400.png?bg=ffffff&fg=000000&text=ONETWO')['bands']);
    }
}
