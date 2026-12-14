<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tschueller\DevImages\App;

/**
 * Guards compatibility with newer PHP versions. PHP 8.5 deprecates imagedestroy() and curl_close(); the error
 * handler used to turn every reported deprecation into a 500 response.
 */
final class PhpCompatibilityTest extends TestCase
{
    public function testDeprecationsDoNotAbortTheRequest(): void
    {
        $previous = error_reporting(E_ALL);
        try {
            $this->assertFalse(App::handleError(E_DEPRECATED, 'Function x() is deprecated', __FILE__, __LINE__));
            $this->assertFalse(App::handleError(E_USER_DEPRECATED, 'Deprecated', __FILE__, __LINE__));
        } finally {
            error_reporting($previous);
        }
    }

    public function testWarningsStillBecomeExceptions(): void
    {
        $previous = error_reporting(E_ALL);
        try {
            $this->expectException(\ErrorException::class);
            App::handleError(E_WARNING, 'imagecreatefromjpeg(): failed', __FILE__, __LINE__);
        } finally {
            error_reporting($previous);
        }
    }

    public function testNoCallsToFunctionsDeprecatedInPhp85(): void
    {
        $root = dirname(__DIR__, 2);
        $hits = [];
        foreach (['src', 'tests', 'bin', 'public', 'dev'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->getExtension() !== 'php' && $file->getFilename() !== 'devimg') {
                    continue;
                }
                $tokens = \PhpToken::tokenize((string) file_get_contents($file->getPathname()));
                foreach ($tokens as $k => $t) {
                    if ($t->is(T_STRING) && in_array(strtolower($t->text), ['imagedestroy', 'curl_close', 'curl_share_close'], true)
                        && ($tokens[$k + 1] ?? null)?->text === '(') {
                        $hits[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $t->line . ' ' . $t->text . '()';
                    }
                }
            }
        }
        $this->assertSame([], $hits, 'Deprecated as of PHP 8.5 (and without effect since PHP 8.0): remove the call.');
    }
}
