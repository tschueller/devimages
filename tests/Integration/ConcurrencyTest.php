<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/** Parallel requests: the same image is generated once; different images wait for a slot instead of failing. */
final class ConcurrencyTest extends TestCase
{
    public function testDifferentImagesQueueForTheOnlySlot(): void
    {
        [$results, $generations] = $this->runWorkers(6, static fn (int $i): array => ["image-$i", '1']);
        $this->assertSame(6, $generations);
        $this->assertSame([5000, 5000, 5000, 5000, 5000, 5000], array_column($results, 'len'), 'nobody was turned away');
    }

    /** Cached SVG requests must share the same lock as other cacheable formats. */
    public function testParallelSvgRequestsGenerateOnce(): void
    {
        [$results, $generations] = $this->runWorkers(6, static fn (int $i): array => ['avatar', '4', 'svg']);
        $this->assertSame(1, $generations);
        $this->assertCount(5, array_filter($results, fn ($r) => $r['hit'] && $r['len'] === 5000));
    }

    public function testParallelIdenticalRequestsGenerateOnce(): void
    {
        [$results, $generations] = $this->runWorkers(8, static fn (int $i): array => []);
        $this->assertSame(1, $generations, 'the image must be generated exactly once');
        foreach ($results as $r) {
            $this->assertSame(5000, $r['len'], 'every worker received the complete image');
        }
        $this->assertCount(1, array_filter($results, fn ($r) => !$r['hit']), 'exactly one MISS, all others HIT');
    }

    /**
     * Starts workers that request at the same moment.
     *
     * @param callable(int): list<string> $arguments Extra worker arguments by worker number.
     * @return array{0: list<array{hit: bool, len: int}>, 1: int} Results and number of generations.
     */
    private function runWorkers(int $workers, callable $arguments): array
    {
        $dir = TestEnv::tempDir('conc');
        $counter = $dir . '/counter';
        file_put_contents($counter, '');
        $start = microtime(true) + 1.5;
        $procs = [];
        for ($i = 0; $i < $workers; $i++) {
            $procs[$i] = proc_open(
                [PHP_BINARY, __DIR__ . '/../Support/worker.php', $dir . '/storage', (string) $start, $counter, ...$arguments($i)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$i],
            );
        }
        $results = [];
        foreach ($procs as $i => $proc) {
            $out = stream_get_contents($pipes[$i][1]);
            $err = stream_get_contents($pipes[$i][2]);
            proc_close($proc);
            $this->assertSame('', trim($err), "worker $i stderr");
            $results[] = json_decode($out, true);
        }
        $generations = strlen((string) file_get_contents($counter));
        TestEnv::removeDir($dir);
        $this->assertCount($workers, array_filter($results));
        return [$results, $generations];
    }
}
