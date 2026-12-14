<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Image\SizeSpec;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SizeSpecTest extends TestCase
{
    private Config $config;

    protected function setUp(): void
    {
        $this->config = Config::load(TestEnv::root(), TestEnv::root() . '/tests/.tmp/none.php');
    }

    public function testParsesSizeAndExtension(): void
    {
        $s = SizeSpec::parse('800x600.png', $this->config);
        $this->assertSame([800, 600, 'png'], [$s->width, $s->height, $s->ext]);
        $s = SizeSpec::parse('300', $this->config);
        $this->assertSame([300, 300, null], [$s->width, $s->height, $s->ext]);
        $s = SizeSpec::parse('10x2000', $this->config);
        $this->assertSame([10, 2000], [$s->width, $s->height]);
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalidSizes(string $segment): void
    {
        try {
            SizeSpec::parse($segment, $this->config);
            $this->fail("Expected rejection for $segment");
        } catch (ApiException $e) {
            $this->assertSame(400, $e->status);
            $this->assertSame('invalid_size', $e->errorCode);
        }
    }

    public static function invalid(): array
    {
        return [
            'not multiple of 10' => ['605x400'], 'height not multiple' => ['600x405'],
            'zero' => ['0x100'], 'too small' => ['5x100'], 'too large' => ['2010x100'],
            'too many pixels' => ['2000x2010'], 'garbage' => ['abc'], 'negative' => ['-100x100'],
            'float' => ['10.5x100'], 'empty height' => ['100x'], 'huge number' => ['99999999999x1'], 'upper X' => ['100X100'],
        ];
    }

    public function testPixelLimitIsEnforced(): void
    {
        SizeSpec::parse('2000x2000', $this->config); // exactly 4,000,000 px is allowed
        $this->expectException(ApiException::class);
        SizeSpec::parse('2000x2010', $this->config);
    }

    public function testHintSuggestsNearestValidSize(): void
    {
        try {
            SizeSpec::parse('605x400', $this->config);
        } catch (ApiException $e) {
            $this->assertStringContainsString('610', $e->hint);
        }
    }
}
