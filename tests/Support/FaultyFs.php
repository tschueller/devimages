<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Support;

/**
 * Stream wrapper "faulty://<real path>" that behaves like the real file system except where a test injects a fault.
 * Each fault is a regular expression on the path. It reproduces missing permissions and a full disk on every
 * platform, without changing any permissions.
 */
final class FaultyFs
{
    public const PREFIX = 'faulty://';

    /** Opening for writing fails (missing permission). */
    public static ?string $denyWrite = null;
    /** Writing stores nothing although the file opens (disk full). */
    public static ?string $diskFull = null;
    /** Reading returns an empty file. */
    public static ?string $emptyRead = null;

    public $context;
    private $handle;
    private $directory;
    private string $path = '';

    /** Registers the wrapper without any fault and returns the wrapped form of a real path. */
    public static function wrap(string $path): string
    {
        self::reset();
        if (!in_array('faulty', stream_get_wrappers(), true)) {
            stream_wrapper_register('faulty', self::class);
        }
        return self::PREFIX . str_replace('\\', '/', $path);
    }

    /** Removes all faults. */
    public static function reset(): void
    {
        self::$denyWrite = self::$diskFull = self::$emptyRead = null;
    }

    private static function real(string $path): string
    {
        return substr($path, strlen(self::PREFIX));
    }

    private static function hits(?string $pattern, string $path): bool
    {
        return $pattern !== null && preg_match($pattern, $path) === 1;
    }

    public function stream_open(string $path, string $mode): bool
    {
        $this->path = $path;
        if (strpbrk($mode, 'waxc+') !== false && self::hits(self::$denyWrite, $path)) {
            return false;
        }
        $this->handle = @fopen(self::real($path), $mode);
        return $this->handle !== false;
    }

    public function stream_read(int $count): string
    {
        return self::hits(self::$emptyRead, $this->path) ? '' : (string) fread($this->handle, $count);
    }

    public function stream_write(string $data): int
    {
        return self::hits(self::$diskFull, $this->path) ? 0 : (int) fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return self::hits(self::$emptyRead, $this->path) || feof($this->handle);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_lock(int $operation): bool
    {
        return $operation === 0 || flock($this->handle, $operation);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return (int) ftell($this->handle);
    }

    public function stream_truncate(int $size): bool
    {
        return ftruncate($this->handle, $size);
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    public function url_stat(string $path): array|false
    {
        return @stat(self::real($path));
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return !self::hits(self::$denyWrite, $path) && @mkdir(self::real($path), $mode, (bool) ($options & STREAM_MKDIR_RECURSIVE));
    }

    public function rmdir(string $path): bool
    {
        return @rmdir(self::real($path));
    }

    public function unlink(string $path): bool
    {
        return !self::hits(self::$denyWrite, $path) && @unlink(self::real($path));
    }

    public function rename(string $from, string $to): bool
    {
        return !self::hits(self::$denyWrite, $to) && @rename(self::real($from), self::real($to));
    }

    public function stream_metadata(string $path): bool
    {
        return !self::hits(self::$denyWrite, $path) && @touch(self::real($path));
    }

    public function dir_opendir(string $path): bool
    {
        $this->directory = @opendir(self::real($path));
        return $this->directory !== false;
    }

    public function dir_readdir(): string|false
    {
        return readdir($this->directory);
    }

    public function dir_closedir(): bool
    {
        closedir($this->directory);
        return true;
    }
}
