<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

/** Turns a decoded image upright according to its EXIF orientation (used for delivery and for importing photos). */
final class Orientation
{
    /**
     * Applies EXIF orientation 1-8; unknown values and 1 leave the image unchanged.
     *
     * @param \GdImage $img         Decoded image; may be modified in place.
     * @param int      $orientation EXIF orientation value.
     * @return \GdImage The upright image (a new one for rotations).
     */
    public static function apply(\GdImage $img, int $orientation): \GdImage
    {
        $out = match ($orientation) {
            2 => self::flip($img, IMG_FLIP_HORIZONTAL),
            3 => imagerotate($img, 180, 0),
            4 => self::flip($img, IMG_FLIP_VERTICAL),
            5 => self::flip(imagerotate($img, -90, 0) ?: $img, IMG_FLIP_HORIZONTAL),
            6 => imagerotate($img, -90, 0),
            7 => self::flip(imagerotate($img, 90, 0) ?: $img, IMG_FLIP_HORIZONTAL),
            8 => imagerotate($img, 90, 0),
            default => $img,
        };
        return $out === false ? $img : $out;
    }

    /** Mirrors the image in place and returns it, so it can be used inside the match above. */
    private static function flip(\GdImage $img, int $mode): \GdImage
    {
        imageflip($img, $mode);
        return $img;
    }
}
