<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\App;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Where internal errors are written: the log file of DevImages (default) or PHP's error log. */
final class LogTargetTest extends TestCase
{
    /** Operator settings and whether errors then belong in storage/logs/devimg.log. */
    public static function targets(): array
    {
        return [
            'own log file by default' => [[], true],
            'PHP error log' => [['log' => ['use_php_error_log' => true]], false],
        ];
    }

    /** An internal error reaches exactly one of the two logs. */
    #[DataProvider('targets')]
    public function testInternalErrorsAreWrittenToTheConfiguredLog(array $override, bool $ownFile): void
    {
        $dir = TestEnv::tempDir('logtarget');
        mkdir($dir . '/storage');
        file_put_contents($dir . '/storage/ratelimit', 'not a directory'); // provokes a logged storage error
        $override['paths'] = ['storage' => $dir . '/storage'];
        file_put_contents($dir . '/config.php', '<?php return ' . var_export($override, true) . ';');

        $uri = '/placeholder/100x100.png';
        $previous = (string) ini_set('error_log', $dir . '/php.log');
        try {
            $response = App::create(TestEnv::root(), $dir . '/config.php')
                ->handle(new Request('GET', $uri, [], $uri, [], '127.0.0.1', 'localhost'));
        } finally {
            ini_set('error_log', $previous);
        }
        $own = (string) @file_get_contents($dir . '/storage/logs/devimg.log');
        $php = (string) @file_get_contents($dir . '/php.log');
        TestEnv::removeDir($dir);

        $this->assertSame(503, $response->status);
        $this->assertSame($ownFile, str_contains($own, 'Storage unavailable'), 'devimg.log');
        $this->assertSame(!$ownFile, str_contains($php, 'DevImages: ') && str_contains($php, 'Storage unavailable'), 'PHP error log');
    }
}
