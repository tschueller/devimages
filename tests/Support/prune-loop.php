<?php
declare(strict_types=1);

// Child process for the prune-race test: clears the whole cache over and over until the stop file appears.
// Usage: php prune-loop.php <storageDir> <stopFile>
require dirname(__DIR__, 2) . '/src/autoload.php';

use Tschueller\DevImages\Cache\FileCache;
use Tschueller\DevImages\Cache\Pruner;
use Tschueller\DevImages\Support\Storage;

[, $dir, $stop] = $argv;
$storage = new Storage($dir);
$cache = new FileCache($storage, 100000000, 1000, 86400);
$pruner = new Pruner($storage, $cache, 3600);
$runs = 0;
while (!is_file($stop)) {
    $pruner->run(true); // removes every cached file, exactly like the automatic prune does for expired entries
    $runs++;
}
echo $runs;
