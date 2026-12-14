<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Cli\Packager;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/**
 * A regular update, by release ZIP or by git pull, must never overwrite or delete what belongs to the operator.
 */
final class UpdateSafetyTest extends TestCase
{
    /** Everything an operator creates or edits, plus runtime data. */
    private const OPERATOR_FILES = [
        'config/config.php',
        'library/own/harbour.jpg',
        'library/own/harbour.json',
        'library/own/categories.json',
        'public/own/privacy.html',
        'public/.user.ini',
        'storage/cache/aa/entry.png',
        'storage/state/ratelimit-salt',
    ];

    /** @return array{0: int, 1: string} exit code and output of a git command in the project */
    private static function git(string ...$arguments): array
    {
        $process = @proc_open(['git', '-C', TestEnv::root(), ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return [127, ''];
        }
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        return [proc_close($process), $output];
    }

    /** git pull only leaves a file alone for sure if the repository neither tracks nor could track it. */
    public function testGitNeitherTracksNorWouldAddOperatorFiles(): void
    {
        if (self::git('rev-parse', '--is-inside-work-tree')[0] !== 0) {
            $this->markTestSkipped('not a git checkout, or git is not available');
        }
        foreach (self::OPERATOR_FILES as $file) {
            $this->assertSame(0, self::git('check-ignore', '--quiet', '--no-index', $file)[0], "$file must be ignored by git");
            $this->assertSame('', self::git('ls-files', '--', $file)[1], "$file must not be tracked");
        }
        $this->assertSame('', self::git('ls-files', '--', 'library/own', 'public/own')[1]);
    }

    public function testUnpackingAReleaseOverAnInstallationKeepsOperatorFiles(): void
    {
        $dir = TestEnv::tempDir('update');
        ob_start();
        $code = Packager::run(TestEnv::root(), $dir . '/release.zip');
        ob_end_clean();
        $this->assertSame(0, $code);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($dir . '/release.zip'));
        $zip->extractTo($dir . '/site');

        foreach (self::OPERATOR_FILES as $file) {
            @mkdir(dirname("$dir/site/$file"), 0775, true);
            file_put_contents("$dir/site/$file", "operator data: $file");
        }
        $this->assertTrue($zip->extractTo($dir . '/site'), 'update: the same release unpacked over the installation');
        $zip->close();

        foreach (self::OPERATOR_FILES as $file) {
            $this->assertStringEqualsFile("$dir/site/$file", "operator data: $file");
        }
        TestEnv::removeDir($dir);
    }
}
