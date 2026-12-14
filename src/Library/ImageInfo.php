<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Library;

/** Reads dimensions (EXIF-orientation aware) and format of an image file without decoding it. */
final class ImageInfo
{
    /**
     * Reads width, height (swapped for rotated EXIF orientations), type and orientation.
     *
     * @param string $path Image file.
     * @return array{width: int, height: int, type: string, orientation: int}|null Null for unsupported or unreadable files.
     */
    public static function read(string $path): ?array
    {
        $size = @getimagesize($path);
        if ($size === false) {
            return null;
        }
        $type = match ($size[2]) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };
        if ($type === null || $size[0] < 1 || $size[1] < 1) {
            return null;
        }
        $orientation = self::orientation($path, $type);
        $swap = $orientation >= 5 && $orientation <= 8;
        return [
            'width' => $swap ? $size[1] : $size[0],
            'height' => $swap ? $size[0] : $size[1],
            'type' => $type,
            'orientation' => $orientation,
        ];
    }

    /**
     * EXIF orientation 1-8 (1 = normal). Requires ext-exif, otherwise 1.
     *
     * @param string $path Image file.
     * @param string $type Image type (jpg, png, webp); only JPEG carries EXIF here.
     */
    public static function orientation(string $path, string $type): int
    {
        if ($type !== 'jpg' || !function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($path, 'IFD0');
        $o = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        return $o >= 1 && $o <= 8 ? $o : 1;
    }
}
