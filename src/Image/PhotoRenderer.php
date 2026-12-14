<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Library\ImageInfo;
use Tschueller\DevImages\Library\Photo;
use Tschueller\DevImages\Library\PhotoLibrary;

/**
 * Renders library photos: load -> orient -> centred cover crop -> downscale -> encode.
 * Never upscales and never distorts: the crop keeps the requested aspect ratio.
 */
final class PhotoRenderer
{
    /** Bump when the rendering output changes so cached files are not reused. */
    public const RENDER_VERSION = 1;

    /**
     * @param Config       $config  Encoder settings and limits.
     * @param PhotoLibrary $library Resolves photos to their files.
     */
    public function __construct(private Config $config, private PhotoLibrary $library)
    {
    }

    /**
     * Computes crop rectangle and output size.
     * If the source is too small for the requested size, the output is the largest size with the
     * requested aspect ratio that needs no upscaling.
     *
     * @param int $srcW Source width (after orientation).
     * @param int $srcH Source height (after orientation).
     * @param int $reqW Requested width.
     * @param int $reqH Requested height.
     * @return array{outW: int, outH: int, cropX: int, cropY: int, cropW: int, cropH: int}
     */
    public static function geometry(int $srcW, int $srcH, int $reqW, int $reqH): array
    {
        $ar = $reqW / $reqH;
        if ($srcW / $srcH > $ar) {
            $cropH = $srcH;
            $cropW = max(1, min($srcW, (int) round($srcH * $ar)));
        } else {
            $cropW = $srcW;
            $cropH = max(1, min($srcH, (int) round($srcW / $ar)));
        }
        if ($cropW >= $reqW && $cropH >= $reqH) {
            $outW = $reqW;
            $outH = $reqH;
        } else {
            $outW = $cropW;
            $outH = $cropH;
        }
        return [
            'outW' => $outW,
            'outH' => $outH,
            'cropX' => intdiv($srcW - $cropW, 2),
            'cropY' => intdiv($srcH - $cropH, 2),
            'cropW' => $cropW,
            'cropH' => $cropH,
        ];
    }

    /**
     * Renders a library photo at the requested size (or the largest smaller size with the same aspect ratio).
     *
     * @param Photo  $photo  Photo from the library.
     * @param int    $reqW   Requested width in pixels.
     * @param int    $reqH   Requested height in pixels.
     * @param string $format Output format: jpg, webp or png.
     * @return string Encoded image bytes.
     * @throws \RuntimeException If the file cannot be read or decoded, or would not fit into memory_limit.
     */
    public function render(Photo $photo, int $reqW, int $reqH, string $format): string
    {
        $path = $this->library->path($photo);
        $info = ImageInfo::read($path);
        if ($info === null) {
            throw new \RuntimeException('Library image is unreadable: ' . $photo->id);
        }
        $this->assertMemory($photo->width, $photo->height);

        $src = match ($info['type']) {
            'jpg' => @imagecreatefromjpeg($path),
            'png' => @imagecreatefrompng($path),
            'webp' => @imagecreatefromwebp($path),
        };
        if ($src === false) {
            throw new \RuntimeException('Cannot decode library image: ' . $photo->id);
        }
        $src = Orientation::apply($src, $info['orientation']);
        $g = self::geometry(imagesx($src), imagesy($src), $reqW, $reqH);

        $dst = imagecreatetruecolor($g['outW'], $g['outH']);
        if ($dst === false) {
            throw new \RuntimeException('Cannot allocate image');
        }
        // White base so images with transparency stay well-defined (JPEG has no alpha).
        imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, $g['cropX'], $g['cropY'], $g['outW'], $g['outH'], $g['cropW'], $g['cropH']);
        // Drop the decoded source before encoding to keep peak memory low. Since PHP 8.0 a GdImage is freed with
        // its last reference; imagedestroy() does nothing and is deprecated as of PHP 8.5, so it is not used.
        $src = null;
        return Formats::encode($dst, $format, $this->config);
    }

    /** Refuses to decode images that would exceed PHP's memory_limit (GD needs ~4-5 bytes per pixel). */
    private function assertMemory(int $w, int $h): void
    {
        $limit = ini_get('memory_limit');
        if ($limit === false || $limit === '-1') {
            return;
        }
        $bytes = (int) $limit;
        $unit = strtolower(substr($limit, -1));
        $bytes *= match ($unit) {
            'g' => 1073741824,
            'm' => 1048576,
            'k' => 1024,
            default => 1,
        };
        $need = $w * $h * 5 * 2; // decoded source + rotated/target copies, with headroom
        if ($need + memory_get_usage() > $bytes) {
            throw new \RuntimeException("Image {$w}x{$h} does not fit into memory_limit=$limit");
        }
    }
}
