<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Cache;

use Tschueller\DevImages\Support\Logger;
use Tschueller\DevImages\Support\Storage;

/** Keeps the cache bounded: removes expired files, then the oldest files while a size or file limit is exceeded. */
final class Pruner
{
    /** Minimum pause between two runs caused by an exceeded limit, in case a run cannot free enough. */
    private const MIN_GAP_SECONDS = 10;

    /**
     * @param Storage     $storage         Runtime directories (state/).
     * @param FileCache   $cache           The cache to keep within its limits.
     * @param int         $intervalSeconds Time between two regular runs (removal of expired entries).
     * @param int         $targetPercent   An exceeded limit is pruned down to this share of the limit.
     * @param Logger|null $logger          Receives failures of automatic runs.
     */
    public function __construct(
        private Storage $storage,
        private FileCache $cache,
        private int $intervalSeconds,
        private int $targetPercent = 80,
        private ?Logger $logger = null,
    ) {
    }

    /**
     * Called after an image was generated: prunes if a limit is exceeded or the regular interval has passed. Never
     * throws, because the request that triggers it has its image already.
     */
    public function maybeRun(): void
    {
        try {
            $last = @filemtime($this->storage->dir('state') . '/last-prune');
            $age = $last === false ? PHP_INT_MAX : time() - $last;
            if ($age >= $this->intervalSeconds || ($age >= self::MIN_GAP_SECONDS && $this->cache->needsPrune())) {
                $this->run();
            }
        } catch (\Throwable $e) {
            $this->logger?->log('warning', 'Cache pruning failed: ' . $e->getMessage());
        }
    }

    /**
     * Prunes now: removes expired entries, then the least recently used ones until size and number of files are at
     * the target share of an exceeded limit. Used by `bin/devimg cache:prune` and `cache:clear`.
     *
     * @param bool $clearAll Remove every cache entry instead of only expired/excess ones.
     * @return array{files: int, bytes: int, removed: int, freed: int}|null Null if another prune is running.
     */
    public function run(bool $clearAll = false): ?array
    {
        $lock = @fopen($this->storage->dir('state') . '/prune.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            return null;
        }
        try {
            @touch($this->storage->dir('state') . '/last-prune'); // first, so that parallel requests do not queue up
            return $this->prune($clearAll);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{files: int, bytes: int, removed: int, freed: int} */
    private function prune(bool $clearAll): array
    {
        $now = time();
        $ttl = $this->cache->ttlSeconds();
        $files = [];
        $emptied = [];
        $removed = 0;
        $freed = 0;
        $total = 0;
        $delete = static function (string $path, int $size) use (&$removed, &$freed, &$emptied): bool {
            if (!@unlink($path)) {
                return false;
            }
            $removed++;
            $freed += $size;
            $emptied[dirname($path)] = true;
            return true;
        };

        $base = $this->cache->dir();
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $path = $f->getPathname();
            // A temporary file may be renamed by its writer at any moment, so failures here are expected.
            $size = @filesize($path);
            $mtime = @filemtime($path);
            if ($size === false || $mtime === false) {
                continue;
            }
            if (str_starts_with($f->getFilename(), '.tmp-')) {
                if ($clearAll || $now - $mtime > 600) {
                    $delete($path, $size);
                }
                continue;
            }
            if (($clearAll || $now - $mtime > $ttl) && $delete($path, $size)) {
                continue;
            }
            $files[] = [$mtime, $size, $path];
            $total += $size;
        }

        $count = count($files);
        if ($total > $this->cache->maxBytes() || $count > $this->cache->maxFiles()) {
            usort($files, static fn ($a, $b) => $a[0] <=> $b[0]);
            $targetBytes = (int) ($this->cache->maxBytes() * $this->targetPercent / 100);
            $targetFiles = (int) ($this->cache->maxFiles() * $this->targetPercent / 100);
            foreach ($files as [, $size, $path]) {
                if ($total <= $targetBytes && $count <= $targetFiles) {
                    break;
                }
                if ($delete($path, $size)) {
                    $total -= $size;
                    $count--;
                }
            }
        }

        // Empty directories would count against inode quotas. rmdir() refuses directories that are not empty.
        foreach (array_keys($emptied) as $dir) {
            while (strlen($dir) > strlen($base) && @rmdir($dir)) {
                $dir = dirname($dir);
            }
        }
        $this->cache->setUsage($total, $count);
        return ['files' => $count, 'bytes' => $total, 'removed' => $removed, 'freed' => $freed];
    }
}
