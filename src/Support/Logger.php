<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Support;

/**
 * Append-only log file for internal errors, with simple size-based rotation (one backup). Never throws.
 *
 * The file is created on the first entry only, so a missing log file means nothing went wrong. If the file
 * cannot be written (e.g. storage/ is read-only), the entry goes to PHP's error_log() instead of being lost.
 * Without a file every entry goes to error_log(); destination and rotation are then up to the PHP settings.
 */
final class Logger
{
    private const MAX_BYTES = 1048576;

    /** @param string|null $file Path of the log file, its directory is created on demand; null uses error_log(). */
    public function __construct(private ?string $file)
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
        if ($this->file !== null && $this->append($this->file, $line)) {
            return;
        }
        @error_log('DevImages: ' . $line);
    }

    /** Appends the line to the log file, rotating it first if it is full; false if it cannot be written. */
    private function append(string $file, string $line): bool
    {
        try {
            $dir = dirname($file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            if (is_file($file) && filesize($file) > self::MAX_BYTES) {
                @rename($file, $file . '.1');
            }
            return @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
        } catch (\Throwable) {
            return false; // logging must never break a request
        }
    }
}
