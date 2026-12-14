<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Support;

/** Runtime storage directories (cache, locks, ratelimit, state, logs), created on demand. */
final class Storage
{
    /** @param string $root Storage root directory (storage/ by default). */
    public function __construct(private string $root)
    {
    }

    /**
     * Returns a runtime subdirectory, creating it if needed.
     *
     * @param string $name Subdirectory name, e.g. "cache".
     * @throws StorageException If the directory cannot be created.
     */
    public function dir(string $name): string
    {
        $dir = $this->root . '/' . $name;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new StorageException("Storage directory is not writable: $name");
        }
        return $dir;
    }

    /** Storage root directory. */
    public function root(): string
    {
        return $this->root;
    }
}
