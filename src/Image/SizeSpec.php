<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\ApiException;

/** Parsed and validated "{W}x{H}.{ext}" path segment. */
final class SizeSpec
{
    /**
     * @param int         $width  Width in pixels.
     * @param int         $height Height in pixels.
     * @param string|null $ext    Extension from the URL, null if none was given.
     */
    public function __construct(public readonly int $width, public readonly int $height, public readonly ?string $ext)
    {
    }

    /**
     * Accepts "800x600", "800x600.png" or "600" (square). Sizes must be multiples of 10 within the limits.
     *
     * @param string $segment Path segment.
     * @param Config $config  Size and pixel limits.
     * @throws ApiException 400 for invalid sizes (never rounded silently).
     */
    public static function parse(string $segment, Config $config): self
    {
        if (preg_match('/^(\d{1,5})(?:x(\d{1,5}))?(?:\.([A-Za-z][A-Za-z0-9]{0,7}))?$/', $segment, $m) !== 1) {
            throw new ApiException(400, 'invalid_size', "Invalid size '$segment'.", 'Use {width}x{height}, e.g. 800x600.png (multiples of 10).');
        }
        $w = (int) $m[1];
        $h = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : $w;
        $min = (int) $config->get('limits.min_size');
        $max = (int) $config->get('limits.max_size');
        $maxPixels = (int) $config->get('limits.max_pixels');

        foreach (['width' => $w, 'height' => $h] as $name => $v) {
            if ($v % 10 !== 0) {
                $near = max($min, (int) (round($v / 10) * 10));
                throw new ApiException(400, 'invalid_size', "The $name $v is not a multiple of 10.", "Use a multiple of 10, e.g. $near.");
            }
            if ($v < $min || $v > $max) {
                throw new ApiException(400, 'invalid_size', "The $name $v is outside the allowed range $min-$max.", "Use a $name between $min and $max.");
            }
        }
        if ($w * $h > $maxPixels) {
            throw new ApiException(400, 'invalid_size', "The image would have " . $w * $h . " pixels; the maximum is $maxPixels.", 'Choose smaller dimensions.');
        }
        return new self($w, $h, $m[3] ?? null);
    }
}
