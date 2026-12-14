<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Cli\Packager;
use Tschueller\DevImages\Controller\ApiController;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/**
 * Application version, change log and Git tag must agree (release procedure: docs/development.md, "Release").
 * The ZIP name is derived from the version, see Packager.
 */
final class ReleaseTest extends TestCase
{
    private const VERSION_PATTERN = '/public const VERSION = \'([^\']+)\';/';

    public function testVersionIsAReleaseOrReleaseCandidateNumber(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-rc\.\d+)?$/', ApiController::VERSION);
    }

    public function testNewestReleaseInTheChangeLogIsTheApplicationVersion(): void
    {
        preg_match_all('/^## \[([^\]]+)\](.*)$/m', (string) file_get_contents(TestEnv::root() . '/CHANGELOG.md'), $headings, PREG_SET_ORDER);
        $this->assertSame('Unreleased', $headings[0][1] ?? null);
        $this->assertSame(ApiController::VERSION, $headings[1][1] ?? null, 'set ApiController::VERSION and the change log heading together');
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}/', $headings[1][2], 'the release has a date');
    }

    /** Checks the tagged commit itself, so later edits in the working copy do not matter. */
    public function testReleaseTagOnThisCommitMatchesItsContent(): void
    {
        [$code, $output] = self::git('tag', '--points-at', 'HEAD');
        if ($code !== 0) {
            $this->markTestSkipped('not a git checkout, or git is not available');
        }
        $tags = array_values(preg_grep('/^v\d+\.\d+\.\d+/', array_map('trim', explode("\n", $output))) ?: []);
        if ($tags === []) {
            $this->assertSame([], $tags, 'this commit carries no release tag');
            return;
        }
        preg_match(self::VERSION_PATTERN, self::git('show', 'HEAD:src/Controller/ApiController.php')[1], $version);
        $this->assertSame(['v' . ($version[1] ?? '?')], $tags, 'the tag must be "v" plus the committed version');
        $this->assertFalse(Packager::hasUnreleasedChanges(self::git('show', 'HEAD:CHANGELOG.md')[1]), 'a tagged commit has no unreleased entries');
    }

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
}
