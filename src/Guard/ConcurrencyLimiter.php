<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Guard;

use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Support\StorageException;

/** Limits the number of simultaneous image generations using a fixed set of flock slot files. */
final class ConcurrencyLimiter
{
    /**
     * @param Storage $storage Runtime directories (locks/).
     * @param int     $slots   Maximum number of generations running at the same time.
     */
    public function __construct(private Storage $storage, private int $slots)
    {
    }

    /**
     * Takes a free slot, polling until $waitMs has elapsed.
     *
     * @param int $waitMs Maximum wait in milliseconds.
     * @return resource|null Slot handle (pass to release()), or null if no slot became free in time.
     * @throws StorageException If no slot file can be opened.
     */
    public function acquire(int $waitMs)
    {
        $dir = $this->storage->dir('locks');
        $deadline = microtime(true) + $waitMs / 1000;
        do {
            $opened = 0;
            for ($i = 0; $i < $this->slots; $i++) {
                $fh = @fopen($dir . '/slot-' . $i . '.lock', 'c');
                if ($fh === false) {
                    continue;
                }
                $opened++;
                if (flock($fh, LOCK_EX | LOCK_NB)) {
                    return $fh;
                }
                fclose($fh);
            }
            if ($opened === 0) {
                throw new StorageException('Cannot open any generation slot file');
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        return null;
    }

    /**
     * Frees a slot; null is ignored.
     *
     * @param resource|null $handle Handle returned by acquire().
     */
    public function release($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
