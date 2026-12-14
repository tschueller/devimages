<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Enforces the documentation standard from docs/development.md, so it does not erode over time:
 *  - every class in src/ has a docblock,
 *  - every public method (and every constructor with parameters) has a docblock with an @param per parameter,
 *  - every top-level JavaScript function in public/assets has a JSDoc block, with @param if it takes parameters.
 */
final class CodeDocumentationTest extends TestCase
{
    public function testEveryPhpClassAndPublicMethodIsDocumented(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $gaps = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'autoload.php') {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (str_starts_with($rel, 'Pages/')) {
                continue; // page templates, not classes
            }
            $class =new \ReflectionClass('Tschueller\\DevImages\\' . str_replace(['/', '.php'], ['\\', ''], $rel));
            if ($class->getDocComment() === false) {
                $gaps[] = "$rel: class docblock";
            }
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }
                if ($m->isConstructor() && $m->getNumberOfParameters() === 0) {
                    continue;
                }
                $doc = $m->getDocComment();
                if ($doc === false) {
                    $gaps[] = "$rel: {$m->getName()}() has no docblock";
                    continue;
                }
                foreach ($m->getParameters() as $p) {
                    if (preg_match('/@param\b[^\n]*\$' . $p->getName() . '\b/', $doc) !== 1) {
                        $gaps[] = "$rel: {$m->getName()}() lacks @param \${$p->getName()}";
                    }
                }
            }
        }
        $this->assertSame([], $gaps, "Undocumented code (see docs/development.md, section on code documentation):\n" . implode("\n", $gaps));
    }

    public function testEveryJavaScriptFunctionIsDocumented(): void
    {
        $gaps = [];
        $checked = 0;
        foreach (glob(dirname(__DIR__, 2) . '/public/assets/*.js') as $file) {
            $lines = preg_split('/\r?\n/', (string) file_get_contents($file));
            foreach ($lines as $i => $line) {
                // Top-level declarations only: "function x(", "async function x(", "export ... function x(", "export const x = (".
                if (preg_match('/^(?:export\s+)?(?:async\s+)?function\s+(\w+|\$)\s*\((.*?)\)\s*\{|^export\s+const\s+(\w+)\s*=\s*(?:async\s*)?\((.*?)\)\s*=>/', $line, $m) !== 1) {
                    continue;
                }
                $checked++;
                $name = $m[1] !== '' ? $m[1] : $m[3];
                $params = trim($m[1] !== '' ? $m[2] : $m[4]);
                // Collect the comment block directly above the declaration.
                $doc = '';
                if ($i > 0 && str_ends_with(trim($lines[$i - 1]), '*/')) {
                    for ($j = $i - 1; $j >= 0; $j--) {
                        $doc = $lines[$j] . "\n" . $doc;
                        if (str_starts_with(trim($lines[$j]), '/**')) {
                            break;
                        }
                    }
                }
                $where = basename($file) . ':' . ($i + 1) . " $name()";
                if (!str_starts_with(trim($doc), '/**')) {
                    $gaps[] = "$where has no JSDoc block";
                } elseif ($params !== '' && !str_contains($doc, '@param')) {
                    $gaps[] = "$where takes parameters but documents none";
                }
            }
        }
        $this->assertGreaterThan(30, $checked, 'The declaration pattern no longer finds the functions.');
        $this->assertSame([], $gaps, "Undocumented JavaScript functions:\n" . implode("\n", $gaps));
    }
}
