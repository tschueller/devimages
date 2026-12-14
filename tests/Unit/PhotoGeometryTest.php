<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Image\PhotoRenderer;
use PHPUnit\Framework\TestCase;

final class PhotoGeometryTest extends TestCase
{
    public function testDownscalesWithCenteredCoverCrop(): void
    {
        // 1200x800 source -> 400x400: crop 800x800 from the horizontal centre.
        $g = PhotoRenderer::geometry(1200, 800, 400, 400);
        $this->assertSame([400, 400, 200, 0, 800, 800], [$g['outW'], $g['outH'], $g['cropX'], $g['cropY'], $g['cropW'], $g['cropH']]);
    }

    public function testExactSizeKeepsRequestedDimensions(): void
    {
        $g = PhotoRenderer::geometry(1200, 800, 600, 400);
        $this->assertSame([600, 400, 0, 0, 1200, 800], [$g['outW'], $g['outH'], $g['cropX'], $g['cropY'], $g['cropW'], $g['cropH']]);
    }

    public function testNeverUpscalesAndKeepsAspectRatio(): void
    {
        // 300x200 source, request 1000x600 (ratio 1.667): crop 300x180, output 300x180.
        $g = PhotoRenderer::geometry(300, 200, 1000, 600);
        $this->assertSame([300, 180], [$g['outW'], $g['outH']]);
        // Request larger than source with same ratio: whole image, no upscaling.
        $g = PhotoRenderer::geometry(300, 200, 600, 400);
        $this->assertSame([300, 200], [$g['outW'], $g['outH']]);
    }

    public function testExtremeAspectRatios(): void
    {
        $g = PhotoRenderer::geometry(1200, 800, 2000, 10);
        $this->assertSame(1200, $g['cropW']);
        $this->assertLessThanOrEqual(800, $g['cropH']);
        $this->assertGreaterThanOrEqual(1, $g['outH']);
        $g = PhotoRenderer::geometry(1200, 800, 10, 2000);
        $this->assertSame(800, $g['cropH']);
        $this->assertGreaterThanOrEqual(1, $g['outW']);
    }

    public function testOutputNeverExceedsSourceOrRequest(): void
    {
        foreach ([[1200, 800], [800, 1200], [300, 200], [4000, 1000]] as [$sw, $sh]) {
            foreach ([[10, 10], [200, 100], [1000, 1000], [2000, 500], [30, 2000]] as [$rw, $rh]) {
                $g = PhotoRenderer::geometry($sw, $sh, $rw, $rh);
                $this->assertLessThanOrEqual(min($sw, $rw), $g['outW']);
                $this->assertLessThanOrEqual(min($sh, $rh), $g['outH']);
                $this->assertGreaterThanOrEqual(0, $g['cropX']);
                $this->assertLessThanOrEqual($sw, $g['cropX'] + $g['cropW']);
                $this->assertLessThanOrEqual($sh, $g['cropY'] + $g['cropH']);
            }
        }
    }
}
