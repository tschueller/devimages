<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Image\PlaceholderSpec;
use Tschueller\DevImages\Image\SvgPlaceholder;
use Tschueller\DevImages\Image\TextLayout;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlaceholderTest extends TestCase
{
    private Config $config;
    private TextLayout $layout;

    protected function setUp(): void
    {
        $this->config = Config::load(TestEnv::root(), TestEnv::root() . '/tests/.tmp/none.php');
        $this->layout = new TextLayout($this->config->path('font'));
    }

    private function spec(string $segment, array $query = []): PlaceholderSpec
    {
        return PlaceholderSpec::fromRequest($segment, new Request('GET', '/', $query, '/'), $this->config);
    }

    public function testDefaults(): void
    {
        $s = $this->spec('600x400');
        $this->assertSame('svg', $s->format);
        $this->assertSame('d1d5db', $s->bg->hex());
        $this->assertSame('000000', $s->fg->hex()); // auto contrast on a light grey
        $this->assertSame('600 × 400', $s->text);
    }

    public function testAutoContrastIsDefaultAndManualOverrides(): void
    {
        $this->assertSame('ffffff', $this->spec('100x100', ['bg' => '000'])->fg->hex());
        $this->assertSame('ffffff', $this->spec('100x100', ['bg' => '000', 'fg' => 'auto'])->fg->hex());
        $this->assertSame('ff0000', $this->spec('100x100', ['bg' => '000', 'fg' => 'f00'])->fg->hex());
    }

    public function testEquivalentRequestsShareCacheKey(): void
    {
        $a = $this->spec('100x100.jpeg', ['bg' => 'FFF', 'fg' => 'auto']);
        $b = $this->spec('100x100.jpg', ['bg' => '#ffffff', 'fg' => '000000']);
        $this->assertSame($a->cacheKey(), $b->cacheKey());
        $this->assertNotSame($a->cacheKey(), $this->spec('100x100.png', ['bg' => 'fff'])->cacheKey());
    }

    public function testTextValidation(): void
    {
        $this->assertSame("a\nb", $this->spec('100x100', ['text' => 'a\\nb'])->text);
        $this->assertSame("a\nb", $this->spec('100x100', ['text' => "a\nb"])->text);
        $this->assertSame('Grüße Ω Привет', $this->spec('100x100', ['text' => 'Grüße Ω Привет'])->text);
        $this->assertSame('', $this->spec('100x100', ['text' => ''])->text);
    }

    #[DataProvider('badTexts')]
    public function testRejectsBadText(string $text): void
    {
        $this->expectException(ApiException::class);
        $this->spec('100x100', ['text' => $text]);
    }

    public static function badTexts(): array
    {
        return [
            'control char' => ["a\x07b"], 'null byte' => ["a\0b"], 'invalid utf8' => ["\xff\xfe"],
            'too long' => [str_repeat('x', 201)], 'too many lines' => [str_repeat("x\n", 10) . 'x'],
            'escape' => ["\x1b[31m"], 'line separator' => ["a\u{2028}b"],
        ];
    }

    public function testRejectsUnsupportedFormatAndArrayParams(): void
    {
        try {
            $this->spec('100x100.gif');
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame('unsupported_format', $e->errorCode);
        }
        $this->expectException(ApiException::class);
        $this->spec('100x100', ['bg' => ['a']]);
    }

    public function testLayoutFitsTextIntoImage(): void
    {
        foreach ([[600, 400, '600 × 400'], [200, 200, 'A long text that must wrap onto several lines'], [800, 100, "Two\nlines"], [100, 100, str_repeat('W', 60)]] as [$w, $h, $text]) {
            $l = $this->layout->layout($text, $w, $h);
            $this->assertNotNull($l, $text);
            foreach ($l['widths'] as $i => $width) {
                $this->assertLessThanOrEqual($w, $width + 1, 'line width');
                $this->assertGreaterThanOrEqual(0, $l['lefts'][$i] + 1);
            }
            $this->assertLessThanOrEqual($h, $l['baselines'][count($l['baselines']) - 1] + 1, 'last baseline inside image');
            $this->assertGreaterThan(0, $l['baselines'][0]);
        }
    }

    public function testLayoutScalesWithImageSize(): void
    {
        $small = $this->layout->layout('Hello', 100, 100);
        $large = $this->layout->layout('Hello', 1000, 1000);
        $this->assertGreaterThan($small['size'], $large['size']);
    }

    public function testLayoutTruncatesWithEllipsisAndHandlesEmpty(): void
    {
        $l = $this->layout->layout(str_repeat('word ', 40), 80, 40);
        $this->assertNotNull($l);
        $this->assertStringEndsWith('…', end($l['lines']));
        $this->assertNull($this->layout->layout('', 100, 100));
        $this->assertNull($this->layout->layout('x', 10, 10)); // too small to draw anything
    }

    public function testLayoutIsFastEvenForWorstCaseText(): void
    {
        // review finding M3: layout used to need 140-300 ms; SVG generation consists mostly of it
        $cases = [str_repeat('Grüße aus dem Bilddienst. ', 7), str_repeat('W', 200), implode(' ', array_fill(0, 40, 'Lorem')), str_repeat("Zeile mit Text\n", 9)];
        foreach ($cases as $text) {
            $t = microtime(true);
            $l = $this->layout->layout($text, 2000, 2000);
            $ms = (microtime(true) - $t) * 1000;
            $this->assertNotNull($l);
            $this->assertLessThan(150, $ms, 'layout time for ' . substr($text, 0, 20));
            foreach ($l['widths'] as $w) {
                $this->assertLessThanOrEqual(2000, $w);
            }
        }
    }

    public function testVeryLongUnbrokenWordIsBrokenAndFits(): void
    {
        $l = $this->layout->layout(str_repeat('W', 200), 600, 400);
        $this->assertNotNull($l);
        foreach ($l['widths'] as $w) {
            $this->assertLessThanOrEqual(600 - 2 * 32 + 1, $w, 'line fits into the padded box');
        }
        $this->assertGreaterThan(1, count($l['lines']));
    }

    public function testNoVisibleTextOnTinyImagesIsADocumentedBehaviour(): void
    {
        // review finding M9: below about 20 px edge length there is no room for text (documented on the /docs/ page)
        $this->assertNull($this->layout->layout('A', 10, 10));
        $this->assertNull($this->layout->layout('A', 10, 40));
        $this->assertNotNull($this->layout->layout('A', 20, 20));
        $this->assertNotNull($this->layout->layout('A', 100, 100));
    }

    public function testSvgIsWellFormedAndEscapesInjection(): void
    {
        $payload = '</text><script>alert(1)</script><svg onload="x()"> & "q" \'s\'';
        $svg = (new SvgPlaceholder($this->layout))->render($this->spec('400x200.svg', ['text' => $payload]));

        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($svg), 'SVG must be well-formed XML');
        $allowed = ['svg', 'rect', 'g', 'text'];
        foreach ($dom->getElementsByTagName('*') as $el) {
            $this->assertContains($el->localName, $allowed, 'unexpected element ' . $el->localName);
            foreach ($el->attributes as $attr) {
                $this->assertStringNotContainsString('on', strtolower(substr($attr->name, 0, 2)) === 'on' ? $attr->name : '', 'event attribute');
            }
        }
        $this->assertStringNotContainsString('<script', $svg);
        $this->assertSame('400', $dom->documentElement->getAttribute('width'));
    }

    public function testSvgCarriesColors(): void
    {
        $svg = (new SvgPlaceholder($this->layout))->render($this->spec('100x100.svg', ['bg' => '112233', 'fg' => 'ffeedd']));
        $this->assertStringContainsString('fill="#112233"', $svg);
        $this->assertStringContainsString('fill="#ffeedd"', $svg);
    }
}
