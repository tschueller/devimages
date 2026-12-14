<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Tests\Support\PhotoFixtures;
use Tschueller\DevImages\Tests\Support\ServerHarness;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/** The real command `php bin/devimg library:add`, followed by requests for the new photo from the running service. */
final class LibraryAddCommandTest extends TestCase
{
    /** Runs the command without a terminal, fetches image and list, and checks that the public credits file ignores it. */
    public function testAddedPhotoIsServedImmediatelyAndKeptOutOfThePublicCredits(): void
    {
        $server = new ServerHarness();
        $server->start();
        try {
            $input = $server->env['dir'] . '/Grüße vom See.jpg';
            PhotoFixtures::jpeg($input, 800, 600, PhotoFixtures::exif(3));
            $cmd = [PHP_BINARY, TestEnv::root() . '/bin/devimg', 'library:add', $input,
                '--title=Grüße vom See', '--alt=Ein See', '--category=water', '--author=Jörg', '--license=CC0-1.0'];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['DEVIMG_CONFIG' => $server->env['config']]));
            fclose($pipes[0]); // no terminal: the command must not wait for answers
            [$out, $err] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
            $this->assertSame(0, proc_close($proc), $out . $err);
            $this->assertStringContainsString('gruesse-vom-see.jpg', $out);

            $photo = $server->request('/photo/400x300.jpg?id=gruesse-vom-see');
            $this->assertSame(200, $photo['status']);
            $this->assertSame([400, 300], array_slice((array) getimagesizefromstring($photo['body']), 0, 2));

            $list = json_decode($server->request('/api/photos?category=water')['body'], true)['photos'];
            $added = array_column($list, null, 'id')['gruesse-vom-see'];
            $this->assertSame(['Grüße vom See', 'Jörg', ''], [$added['title'], $added['author'], $added['source_url']], 'umlauts survive the command line');

            $library = $server->env['library'];
            $this->assertFileExists("$library/own/gruesse-vom-see.jpg");
            $this->assertFileDoesNotExist("$library/CREDITS.md");

            // library:credits documents the shipped photos only.
            $proc = proc_open([PHP_BINARY, TestEnv::root() . '/bin/devimg', 'library:credits'], [1 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['DEVIMG_CONFIG' => $server->env['config']]));
            stream_get_contents($pipes[1]);
            $this->assertSame(0, proc_close($proc));
            $credits = (string) file_get_contents("$library/CREDITS.md");
            $this->assertStringContainsString('| `forest-a` |', $credits);
            $this->assertStringNotContainsString('gruesse-vom-see', $credits);

            // library:check says how many of the valid images are the operator's own.
            $proc = proc_open([PHP_BINARY, TestEnv::root() . '/bin/devimg', 'library:check'], [1 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['DEVIMG_CONFIG' => $server->env['config']]));
            $check = (string) stream_get_contents($pipes[1]);
            proc_close($proc);
            $this->assertSame(1, preg_match('/^(\d+) valid images \((\d+) sample photos, 1 of your own\), /', $check, $counts), $check);
            $this->assertSame((int) $counts[1], (int) $counts[2] + 1);
        } finally {
            $server->stop();
        }
    }
}
