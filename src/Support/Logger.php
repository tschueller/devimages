<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Support;

/**
 * Append-only log file for internal errors, with simple size-based rotation (one backup). Never throws.
 *
 * The file is created on the first entry only, so a missing log file means nothing went wrong. If the file
 * cannot be written (e.g. storage/ is read-only), the entry goes to PHP's error_log() instead of being lost.
 */
final class Logger
{
    private const MAX_BYTES = 1048576;

    /** @param string $file Path of the log file; its directory is created on demand. */
    public function __construct(private string $file)
    {
    }

    /**
     * Appends one line: ISO time, level and message (line breaks in the message are flattened).
     *
     * @param string $level   Severity label, e.g. "error".
     * @param string $message Message text; must not contain secrets.
     */
    public function log(string $level, string $message): void
    {
        $line = gmdate('c') . ' [' . $level . '] ' . str_replace(["\r", "\n"], ' ', $message);
        try {
            $dir = dirname($this->file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            if (is_file($this->file) && filesize($this->file) > self::MAX_BYTES) {
                @rename($this->file, $this->file . '.1');
            }
            if (@file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX) !== false) {
                return;
            }
        } catch (\Throwable) {
            // Logging must never break a request; fall through to the PHP error log.
        }
        @error_log('DevImages: ' . $line);
    }
}
