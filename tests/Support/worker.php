<?php
declare(strict_types=1);

// Child process for the concurrency tests: requests one image through the real pipeline.
// Usage: php worker.php <storageDir> <startAtMicrotime> <counterFile> [<key name> [<slots> [<extension>]]]
require dirname(__DIR__, 2) . '/src/autoload.php';

use Tschueller\DevImages\Cache\FileCache;
use Tschueller\DevImages\Cache\GenerationPipeline;
use Tschueller\DevImages\Cache\Pruner;
use Tschueller\DevImages\Guard\ConcurrencyLimiter;
use Tschueller\DevImages\Guard\RateLimiter;
use Tschueller\DevImages\Support\Storage;

[, $dir, $start, $counter] = $argv;
$name = $argv[4] ?? 'shared-key';
$slots = (int) ($argv[5] ?? 4);
$storage = new Storage($dir);
$cache = new FileCache($storage, 100000000, 1000, 86400);
$budget = ['burst' => 1000, 'perMinute' => 1000];
$pipeline = new GenerationPipeline(
    $storage, $cache, new Pruner($storage, $cache, 3600), new RateLimiter($storage, $budget, $budget, 4),
    new ConcurrencyLimiter($storage, $slots), true, 10000,
);

// Spin until the common start time so all workers hit the cache at (almost) the same moment.
while (microtime(true) < (float) $start) {
    usleep(500);
}
$r = $pipeline->fetch(hash('sha256', $name), $argv[6] ?? 'png', static function () use ($counter): string {
    file_put_contents($counter, 'x', FILE_APPEND | LOCK_EX); // one byte per generation
    usleep(300000); // simulate slow image processing so the other workers really have to wait
    return str_repeat('IMAGE', 1000);
}, '127.0.0.1');

echo json_encode(['hit' => $r['hit'], 'len' => $r['size']]);
