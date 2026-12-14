<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Image\TextLayout;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for the explicit line break bug: a PHP string literal that contained a real line break instead of
 * the "\n" escape made multi-line text depend on the line endings of the checkout (LF worked, CRLF merged the lines).
 * The rendered result is checked in Integration\LineBreakRenderingTest.
 */
final class LineBreakTest extends TestCase
{
    private const FONT = 'resources/fonts/NotoSans-Bold.ttf';

    public function testExplicitLineBreakCreatesSeparateLines(): void
    {
        $layout = new TextLayout(TestEnv::root() . '/' . self::FONT);
        $l = $layout->layout("Alpha\nBeta", 600, 400);
        $this->assertSame(['Alpha', 'Beta'], $l['lines']);
        $this->assertGreaterThanOrEqual($l['size'], $l['baselines'][1] - $l['baselines'][0], 'second line sits below the first');
    }

    public function testEmptyLinesAreKept(): void
    {
        $layout = new TextLayout(TestEnv::root() . '/' . self::FONT);
        $this->assertSame(['A', '', 'B'], $layout->layout("A\n\nB", 600, 400)['lines']);
    }

    /** The cause of the bug: no PHP string literal in the code base may contain a raw line break. */
    public function testNoPhpStringLiteralContainsARawLineBreak(): void
    {
        $offenders = [];
        foreach (['src', 'public', 'tests/Unit', 'tests/Integration', 'tests/Support', 'tests/apache', 'bin', 'dev'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(TestEnv::root() . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file->isFile() || !in_array($file->getExtension(), ['php', ''], true) || ($file->getExtension() === '' && $file->getFilename() !== 'devimg')) {
                    continue;
                }
                foreach (token_get_all((string) file_get_contents($file->getPathname())) as $t) {
                    // Heredoc/nowdoc bodies are T_ENCAPSED_AND_WHITESPACE / T_STRING-like and legitimately multi-line.
                    if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/[\r\n]/', $t[1]) === 1) {
                        $offenders[] = substr($file->getPathname(), strlen(TestEnv::root()) + 1) . ':' . $t[2];
                    }
                }
            }
        }
        $this->assertSame([], $offenders, 'use "\n" escapes, not raw line breaks, inside string literals');
    }
}
