<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Cache;

use Tschueller\DevImages\Support\StorageException;

/** Advisory file locks (flock) with a bounded wait. */
final class FileLock
{
    /**
     * Acquires an exclusive lock, polling until $waitMs has elapsed.
     *
     * @param string $file   Lock file; created if missing.
     * @param int    $waitMs Maximum wait in milliseconds.
     * @return resource|null The lock handle, or null on timeout.
     * @throws StorageException If the lock file cannot be opened.
     */
    public static function acquire(string $file, int $waitMs)
    {
        $fh = @fopen($file, 'c');
        if ($fh === false) {
            throw new StorageException('Cannot open lock file');
        }
        $deadline = microtime(true) + $waitMs / 1000;
        do {
            if (flock($fh, LOCK_EX | LOCK_NB)) {
                return $fh;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        fclose($fh);
        return null;
    }

    /**
     * Releases and closes a lock handle; null is ignored.
     *
     * @param resource|null $handle Handle returned by acquire().
     */
    public static function release($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
