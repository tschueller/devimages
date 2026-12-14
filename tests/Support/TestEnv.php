<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Support;

/** Creates isolated temp environments (config, library with synthetic photos, storage) for tests. */
final class TestEnv
{
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** Creates a fresh temp directory below tests/.tmp and returns its path. */
    public static function tempDir(string $prefix = 'env'): string
    {
        $dir = self::root() . '/tests/.tmp/' . $prefix . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * Writes a config file plus library/storage dirs. $override is merged as operator config.
     * @return array{dir: string, config: string, library: string, storage: string}
     */
    public static function create(array $override = [], bool $withPhotos = true): array
    {
        $dir = self::tempDir();
        $library = $dir . '/library';
        $storage = $dir . '/storage';
        mkdir($library . '/images', 0775, true);
        mkdir($storage, 0775, true);
        $override['paths'] = ($override['paths'] ?? []) + ['library' => $library, 'storage' => $storage];
        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($override, true) . ';');
        if ($withPhotos) {
            self::addPhoto($library, 'forest-a', 1200, 800, ['nature', 'green'], 'jpg');
            self::addPhoto($library, 'lake-b', 800, 1200, ['nature', 'water'], 'jpg');
            self::addPhoto($library, 'small-c', 300, 200, ['tiny'], 'png');
        }
        return ['dir' => $dir, 'config' => $config, 'library' => $library, 'storage' => $storage];
    }

    /** Adds a synthetic gradient photo and its metadata sidecar to a library directory. */
    public static function addPhoto(string $library, string $id, int $w, int $h, array $categories, string $ext, array $meta = []): void
    {
        $img = imagecreatetruecolor($w, $h);
        $seed = crc32($id);
        for ($y = 0; $y < $h; $y += 4) {
            $c = imagecolorallocate($img, (int) (($seed >> 16 & 255) * $y / $h), $seed >> 8 & 255, 255 - (int) (255 * $y / $h));
            imagefilledrectangle($img, 0, $y, $w, $y + 3, $c);
        }
        $file = "$library/images/$id.$ext";
        match ($ext) {
            'png' => imagepng($img, $file),
            'webp' => imagewebp($img, $file),
            default => imagejpeg($img, $file, 85),
        };
        $meta += [
            'title' => ucfirst($id),
            'categories' => $categories,
            'author' => 'Test Author',
            'license' => 'CC0-1.0',
            'license_url' => 'https://creativecommons.org/publicdomain/zero/1.0/',
            'source_url' => 'https://example.org/' . $id,
            'alt' => 'Synthetic test image ' . $id,
            'retrieved' => '2026-11-30',
        ];
        file_put_contents("$library/images/$id.json", json_encode($meta, JSON_PRETTY_PRINT));
    }
}
