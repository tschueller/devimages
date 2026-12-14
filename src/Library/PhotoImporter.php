<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Library;

use Tschueller\DevImages\Image\Orientation;
use Tschueller\DevImages\Support\Storage;

/**
 * Adds a photo to the operator's own folder (library/own/): turns it upright, scales it down, re-encodes it as JPEG without any metadata and
 * writes the sidecar file. Used by `bin/devimg library:add`.
 *
 * Nothing existing is ever overwritten, and a failed import leaves no files behind: the image is first written to a
 * hidden temporary file (ignored by the library index), then the sidecar reserves the id, then the image is renamed.
 */
final class PhotoImporter
{
    /** Default length of the longer side; enough for every output size the service allows by default. */
    public const DEFAULT_MAX_EDGE = 2400;
    /** Higher than the delivery quality, because the stored photo is encoded a second time when it is served. */
    private const JPEG_QUALITY = 90;
    private const MAX_INPUT_PIXELS = 100_000_000;
    private const MAX_TEXT_BYTES = 512;
    private const TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    /**
     * @param string  $libraryDir      Library directory (contains images/ and own/).
     * @param Storage $storage         Runtime directories, needed to check the finished entry.
     * @param int     $maxSourcePixels The stored photo never has more pixels (limits.max_source_pixels).
     */
    public function __construct(
        private string $libraryDir,
        private Storage $storage,
        private int $maxSourcePixels,
    ) {
    }

    /**
     * Derives an id from a file name, e.g. "Hafen am Morgen.JPG" -> "hafen-am-morgen". May return an empty string.
     *
     * @param string $file File name or path.
     */
    public static function suggestId(string $file): string
    {
        // pathinfo() depends on the locale for non-ASCII names, so the name is cut out by hand.
        $name = (string) preg_replace('#^.*[/\\\\]|\.[^./\\\\]*$#', '', $file);
        $name = strtr(mb_strtolower($name, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'à' => 'a']);
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', $name), '-');
        return rtrim(substr($name, 0, 64), '-');
    }

    /**
     * Checks one metadata value.
     *
     * @param string $field id, title, alt, author, license, category (one slug), license-url or source.
     * @param string $value The value to check.
     * @return string|null Error message, or null if the value is acceptable.
     */
    public static function fieldError(string $field, string $value): ?string
    {
        if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return 'The value must be plain UTF-8 text without control characters.';
        }
        // The source is optional: the operator's own photos have no source page.
        if ($field === 'source' && $value === '') {
            return null;
        }
        if (trim($value) === '') {
            return 'The value must not be empty.';
        }
        if (strlen($value) > self::MAX_TEXT_BYTES) {
            return 'The value is longer than ' . self::MAX_TEXT_BYTES . ' bytes.';
        }
        return match ($field) {
            'id' => match (true) {
                $value === PhotoLibrary::CATEGORIES_NAME => "'$value' is reserved for the category texts.",
                preg_match(PhotoLibrary::ID_PATTERN, $value) !== 1 => "Use a-z, 0-9 and '-', at most 64 characters.",
                default => null,
            },
            'category' => preg_match(PhotoLibrary::SLUG_PATTERN, $value) === 1 ? null : "Invalid category '$value': use a-z, 0-9 and '-', at most 32 characters.",
            'license-url', 'source' => preg_match('#^https?://\S+$#i', $value) === 1 ? null : 'The value must be an http(s) URL.',
            default => null,
        };
    }

    /**
     * Whether any image or metadata file already uses the id (in any letter case).
     *
     * @param string $id Photo id.
     */
    public function idExists(string $id): bool
    {
        foreach (PhotoLibrary::FOLDERS as $folder) {
            foreach (@scandir($this->libraryDir . '/' . $folder) ?: [] as $name) {
                if (preg_match('/^(.+)\.(jpe?g|png|webp|json)$/i', $name, $m) === 1 && strtolower($m[1]) === $id) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Reads the input image and computes the stored size, without writing anything.
     *
     * @param string $file    Input image.
     * @param int    $maxEdge Maximum length of the longer side of the stored photo.
     * @return array{type: string, width: int, height: int, orientation: int, outWidth: int, outHeight: int, warnings: list<string>}
     *         width/height and the output size refer to the upright image.
     * @throws \RuntimeException If the file cannot be imported; the message explains why.
     */
    public function inspect(string $file, int $maxEdge = self::DEFAULT_MAX_EDGE): array
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new \RuntimeException("File not found or not readable: $file");
        }
        $size = @getimagesize($file);
        $info = ImageInfo::read($file);
        if ($size === false || $info === null || !isset(self::TYPES[$size[2]])) {
            throw new \RuntimeException('Not a readable JPEG, PNG or WebP image. Export HEIC and other formats as JPEG first.');
        }
        if ($info['type'] === 'jpg' && ($size['channels'] ?? 3) === 4) {
            throw new \RuntimeException('CMYK JPEG files are not supported. Export the photo as an sRGB JPEG.');
        }
        $head = (string) file_get_contents($file, false, null, 0, 32);
        if ($info['type'] === 'webp' && substr($head, 12, 4) === 'VP8X' && (ord($head[20]) & 0x02) !== 0) {
            throw new \RuntimeException('Animated WebP files are not supported.');
        }
        $w = $info['width'];
        $h = $info['height'];
        if ($w * $h > self::MAX_INPUT_PIXELS) {
            throw new \RuntimeException("The image has {$w}x{$h} pixels; at most " . self::MAX_INPUT_PIXELS . ' pixels are accepted.');
        }

        $warnings = [];
        if ($info['type'] === 'jpg' && !function_exists('exif_read_data')) {
            $warnings[] = 'The PHP extension exif is missing: the orientation cannot be read. Check that the photo is upright.';
        }
        $profile = ColorProfile::name($file, $info['type']);
        if ($profile !== null && !ColorProfile::isSrgb($profile)) {
            $warnings[] = "The embedded colour profile \"$profile\" is not converted: colours may look muted. For exact colours export the photo as sRGB and import it again.";
        }

        // Never upscale; respect both the longer side and the pixel limit of the library.
        $scale = min(1.0, $maxEdge / max($w, $h), sqrt($this->maxSourcePixels / ($w * $h)));
        return [
            'type' => $info['type'],
            'width' => $w,
            'height' => $h,
            'orientation' => $info['orientation'],
            'outWidth' => max(1, (int) floor($w * $scale + 1e-6)),
            'outHeight' => max(1, (int) floor($h * $scale + 1e-6)),
            'warnings' => $warnings,
        ];
    }

    /**
     * Converts the image and adds it with its metadata to the library.
     *
     * @param string       $file       Input image.
     * @param string       $id         New photo id; must not exist yet.
     * @param array{title: string, categories: list<string>, author: string, license: string, license_url: string, source_url: string, alt: string, retrieved: string} $meta
     *                                 Sidecar content; source_url may be empty, license_url only for "All rights reserved".
     * @param int          $maxEdge    Maximum length of the longer side of the stored photo.
     * @return array{image: string, sidecar: string} Paths of the two new files.
     * @throws \RuntimeException If anything fails; no file is left behind in that case.
     */
    public function import(string $file, string $id, array $meta, int $maxEdge = self::DEFAULT_MAX_EDGE): array
    {
        $this->assertValid($id, $meta);
        $info = $this->inspect($file, $maxEdge);
        $dir = $this->libraryDir . '/' . PhotoLibrary::OWN_FOLDER;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create the directory $dir");
        }
        if ($this->idExists($id)) {
            throw new \RuntimeException("The id '$id' already exists in the library. Nothing was changed.");
        }

        $image = $this->convert($file, $info);
        $target = "$dir/$id.jpg";
        $sidecar = "$dir/$id.json";
        $tmp = "$dir/.import-" . bin2hex(random_bytes(6)) . '.tmp';
        $created = [];
        try {
            if (!@imagejpeg($image, $tmp, self::JPEG_QUALITY)) {
                throw new \RuntimeException("Cannot write to $dir");
            }
            // Mode "x" fails if the file exists, so a concurrent import cannot overwrite this id.
            $handle = @fopen($sidecar, 'x');
            if ($handle === false) {
                throw new \RuntimeException("Cannot create $sidecar (it may already exist).");
            }
            $created[] = $sidecar;
            $json = json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            $written = fwrite($handle, $json);
            fclose($handle);
            if ($written !== strlen($json)) {
                throw new \RuntimeException("Cannot write $sidecar");
            }
            if (file_exists($target) || !@rename($tmp, $target)) {
                throw new \RuntimeException("Cannot create $target");
            }
            $created[] = $target;

            // Final check with the same code that serves the photos: what it rejects must not stay in the library.
            $library = new PhotoLibrary($this->libraryDir, $this->storage, $this->maxSourcePixels);
            if ($library->get($id) === null) {
                $reasons = array_filter($library->problems(), static fn (string $p): bool => str_starts_with($p, PhotoLibrary::OWN_FOLDER . "/$id."));
                throw new \RuntimeException('The library does not accept the new entry: ' . implode(' ', $reasons));
            }
        } catch (\Throwable $e) {
            foreach ($created as $path) {
                @unlink($path);
            }
            throw $e;
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        return ['image' => $target, 'sidecar' => $sidecar];
    }

    /**
     * Rejects invalid ids and metadata before any file is touched.
     *
     * @param string               $id   Photo id.
     * @param array<string, mixed> $meta Sidecar content.
     * @throws \RuntimeException Naming the first invalid field.
     */
    private function assertValid(string $id, array $meta): void
    {
        $values = [
            ['id', $id],
            ['title', $meta['title'] ?? ''],
            ['alt', $meta['alt'] ?? ''],
            ['author', $meta['author'] ?? ''],
            ['license', $meta['license'] ?? ''],
            ['source', $meta['source_url'] ?? ''],
        ];
        // Same rule as the library: only "All rights reserved" may come without a license link.
        if (($meta['license_url'] ?? '') !== '' || !PhotoLibrary::isReserved((string) ($meta['license'] ?? ''))) {
            $values[] = ['license-url', $meta['license_url'] ?? ''];
        }
        foreach ($meta['categories'] ?? [] ?: [''] as $category) {
            $values[] = ['category', $category];
        }
        foreach ($values as [$field, $value]) {
            $error = self::fieldError($field, (string) $value);
            if ($error !== null) {
                throw new \RuntimeException("Invalid $field: $error");
            }
        }
    }

    /**
     * Decodes the input, scales it onto a white background and turns it upright. Re-encoding the result drops all
     * metadata (EXIF, GPS position, camera data, colour profile).
     *
     * @param string                                                                                $file Input image.
     * @param array{type: string, orientation: int, width: int, height: int, outWidth: int, outHeight: int} $info Result of inspect().
     */
    private function convert(string $file, array $info): \GdImage
    {
        $this->reserveMemory($info['width'] * $info['height'], $info['outWidth'] * $info['outHeight']);
        $source = match ($info['type']) {
            'jpg' => @imagecreatefromjpeg($file),
            'png' => @imagecreatefrompng($file),
            'webp' => @imagecreatefromwebp($file),
        };
        if ($source === false) {
            throw new \RuntimeException('The image cannot be decoded (damaged file?).');
        }
        if (!imageistruecolor($source)) {
            imagepalettetotruecolor($source); // keeps palette transparency as an alpha channel
        }

        // Scale first, rotate the small result afterwards: this needs far less memory than rotating the original.
        $swap = $info['orientation'] >= 5;
        $width = $swap ? $info['outHeight'] : $info['outWidth'];
        $height = $swap ? $info['outWidth'] : $info['outHeight'];
        $target = imagecreatetruecolor($width, $height);
        if ($target === false) {
            throw new \RuntimeException('Cannot allocate the image.');
        }
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255)); // JPEG has no transparency
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        $source = null;
        return Orientation::apply($target, $info['orientation']);
    }

    /**
     * Raises memory_limit for this run if decoding needs more; phone photos easily exceed the usual 128 MB.
     *
     * @param int $sourcePixels Pixels of the input image.
     * @param int $targetPixels Pixels of the stored image.
     * @throws \RuntimeException If the limit cannot be raised.
     */
    private function reserveMemory(int $sourcePixels, int $targetPixels): void
    {
        // GD needs about 5 bytes per pixel; the target exists twice while it is rotated.
        $needed = memory_get_usage() + ($sourcePixels + 2 * $targetPixels) * 5 + 32 * 1048576;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit < 0 || $needed <= $limit) {
            return;
        }
        $megabytes = (int) ceil($needed / 1048576);
        if (ini_set('memory_limit', $megabytes . 'M') === false) {
            throw new \RuntimeException("This image needs about {$megabytes} MB of memory; raise memory_limit or scale the photo down first.");
        }
    }
}
