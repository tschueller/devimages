<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Cache;

use Tschueller\DevImages\Support\Logger;
use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Support\StorageException;

/**
 * Content-addressed disk cache: cache/ab/<key>.<ext>.
 * Files are written atomically (temp file + rename), so readers never see partial data.
 * The file mtime doubles as "last access" (refreshed at most once a day) for TTL/LRU pruning.
 * The cache is optional for the service: if it cannot be read or written, images are generated and served anyway.
 */
final class FileCache
{
    private const TOUCH_INTERVAL = 86400;
    /** Nothing is stored above this multiple of a limit, so a failing prune cannot fill the disk. */
    private const HARD_LIMIT_RATIO = 1.2;

    /**
     * @param Storage     $storage    Runtime directories (cache/, state/).
     * @param int         $maxBytes   Size limit of all entries.
     * @param int         $maxFiles   Limit of the number of entries.
     * @param int         $ttlSeconds Entries not accessed for this long count as expired.
     * @param Logger|null $logger     Receives failed writes.
     */
    public function __construct(
        private Storage $storage,
        private int $maxBytes,
        private int $maxFiles,
        private int $ttlSeconds,
        private ?Logger $logger = null,
    ) {
    }

    /** Cache root directory (storage/cache). */
    public function dir(): string
    {
        return $this->storage->dir('cache');
    }

    /**
     * File path for a cache entry. One level of sub directories keeps directories small and a prune run fast: two
     * levels would create almost one directory per file.
     *
     * @param string $key Cache key (hex hash).
     * @param string $ext File extension of the image format.
     */
    public function path(string $key, string $ext): string
    {
        return $this->dir() . '/' . substr($key, 0, 2) . '/' . $key . '.' . $ext;
    }

    /**
     * Returns the cached file path, or null on miss/expiry. Refreshes the access time at most once a day.
     *
     * @param string $key Cache key.
     * @param string $ext File extension.
     */
    public function find(string $key, string $ext): ?string
    {
        try {
            $path = $this->path($key, $ext);
        } catch (StorageException) {
            return null;
        }
        $mtime = @filemtime($path);
        if ($mtime === false) {
            return null;
        }
        $age = time() - $mtime;
        if ($age > $this->ttlSeconds) {
            return null; // expired; will be regenerated and overwritten
        }
        if ($age > self::TOUCH_INTERVAL) {
            @touch($path);
        }
        return $path;
    }

    /**
     * Opens the cached file and returns the handle with its size, or null on miss/expiry. The open handle is what
     * protects the response from a concurrent prune: on POSIX the data stays readable after unlink(), on Windows the
     * delete fails while the file is open. Nothing is loaded into PHP memory, so large photos and HEAD requests
     * cost no memory. The caller must close the handle.
     *
     * @param string $key Cache key.
     * @param string $ext File extension.
     * @return array{handle: resource, size: int}|null
     */
    public function open(string $key, string $ext): ?array
    {
        $path = $this->find($key, $ext);
        if ($path === null) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $size = (int) (fstat($handle)['size'] ?? 0);
        if ($size <= 0) {
            fclose($handle);
            return null;
        }
        return ['handle' => $handle, 'size' => $size];
    }

    /**
     * Stores data. Returns the path, or null if nothing was stored (the caller serves the image anyway).
     *
     * @param string $key  Cache key.
     * @param string $ext  File extension.
     * @param string $data Encoded image bytes.
     */
    public function store(string $key, string $ext, string $data): ?string
    {
        try {
            $path = $this->path($key, $ext);
        } catch (StorageException $e) {
            return $this->failed($e->getMessage());
        }
        $old = @filesize($path);
        $bytes = strlen($data) - (int) $old;
        $files = $old === false ? 1 : 0;
        [$usedBytes, $usedFiles] = $this->usage() ?? [0, 0];
        if ($usedBytes + $bytes > $this->maxBytes * self::HARD_LIMIT_RATIO
            || $usedFiles + $files > ceil($this->maxFiles * self::HARD_LIMIT_RATIO)) {
            return null;
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return $this->failed('cannot create a cache directory');
        }
        $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $data) !== strlen($data)) {
            @unlink($tmp);
            return $this->failed('cannot write a cache file (permissions or disk full)');
        }
        // rename() is atomic on POSIX; on Windows it replaces an existing target as well.
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            if (!is_file($path)) {
                return $this->failed('cannot rename a cache file');
            }
        }
        $this->addUsage($bytes, $files);
        return $path;
    }

    /**
     * Size and number of entries, maintained by store() and corrected by every prune run.
     *
     * @return array{0: int, 1: int}|null Bytes and files; null if not counted yet (the next prune run counts).
     */
    public function usage(): ?array
    {
        $fh = @fopen($this->usageFile(), 'r');
        if ($fh === false) {
            return null;
        }
        flock($fh, LOCK_SH);
        $raw = (string) stream_get_contents($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        return preg_match('/^(\d+) (\d+)$/', $raw, $m) === 1 ? [(int) $m[1], (int) $m[2]] : null;
    }

    /**
     * Overwrites the counters (used by prune after counting the real entries).
     *
     * @param int $bytes Measured cache size in bytes.
     * @param int $files Measured number of entries.
     */
    public function setUsage(int $bytes, int $files): void
    {
        @file_put_contents($this->usageFile(), "$bytes $files", LOCK_EX);
    }

    /** Whether a limit is exceeded, or the entries have not been counted yet: a prune run is needed. */
    public function needsPrune(): bool
    {
        $usage = $this->usage();
        return $usage === null || $usage[0] > $this->maxBytes || $usage[1] > $this->maxFiles;
    }

    /** Path of the counter file; never fails, an unusable storage only makes reading and writing it fail. */
    private function usageFile(): string
    {
        try {
            return $this->storage->dir('state') . '/cache-usage';
        } catch (StorageException) {
            return $this->storage->root() . '/state/cache-usage'; // reading and writing it just fail
        }
    }

    /** Adds a stored entry to the counters under a lock; does nothing while there are no counters. */
    private function addUsage(int $bytes, int $files): void
    {
        $fh = @fopen($this->usageFile(), 'r+'); // missing: stays "not counted" until the next prune run
        if ($fh === false) {
            return;
        }
        if (flock($fh, LOCK_EX)) {
            if (preg_match('/^(\d+) (\d+)$/', (string) stream_get_contents($fh), $m) === 1) {
                ftruncate($fh, 0);
                rewind($fh);
                @fwrite($fh, max(0, (int) $m[1] + $bytes) . ' ' . max(0, (int) $m[2] + $files));
            }
            flock($fh, LOCK_UN);
        }
        fclose($fh);
    }

    /** Logs why an image was not cached and returns store()'s "nothing stored" result. */
    private function failed(string $reason): null
    {
        $this->logger?->log('warning', "Image not cached: $reason");
        return null;
    }

    /** Configured size limit in bytes. */
    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    /** Configured limit of the number of entries. */
    public function maxFiles(): int
    {
        return $this->maxFiles;
    }

    /** Configured lifetime of unused entries in seconds. */
    public function ttlSeconds(): int
    {
        return $this->ttlSeconds;
    }
}
