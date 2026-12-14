<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\ApiException;

/** Registry of output formats (canonical name => MIME type) and GD encoding. */
final class Formats
{
    public const MIME = [
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'webp' => 'image/webp',
        'svg'  => 'image/svg+xml',
    ];

    /**
     * Normalises an extension ("jpeg" => "jpg") and checks it against the allowed list.
     *
     * @param string|null  $ext     Extension from the URL; null uses $default.
     * @param string       $default Default format.
     * @param list<string> $allowed Formats allowed for this endpoint.
     * @throws ApiException 400 for unsupported formats.
     */
    public static function normalize(?string $ext, string $default, array $allowed): string
    {
        if ($ext === null || $ext === '') {
            return $default;
        }
        $ext = strtolower($ext);
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }
        if (!in_array($ext, $allowed, true)) {
            throw new ApiException(400, 'unsupported_format', "Unsupported format '$ext'.", 'Supported formats here: ' . implode(', ', $allowed) . '.');
        }
        return $ext;
    }

    /**
     * Operator settings that change the encoded bytes. They belong into cache keys (and therefore ETags):
     * otherwise a changed quality setting would keep serving old files and let clients revalidate with 304.
     *
     * @param Config $config Encoder settings.
     * @param string $format Output format.
     */
    public static function settingsFingerprint(Config $config, string $format): string
    {
        return match ($format) {
            'jpg' => 'jpg-q' . (int) $config->get('defaults.jpeg_quality'),
            'webp' => 'webp-q' . (int) $config->get('defaults.webp_quality'),
            'png' => 'png-c' . (int) $config->get('defaults.png_compression'),
            default => $format,
        };
    }

    /**
     * Encodes a GD image into the given raster format.
     *
     * @param \GdImage $img    The image.
     * @param string   $format png, jpg or webp.
     * @param Config   $config Encoder settings (quality, compression).
     * @return string Encoded bytes.
     * @throws \RuntimeException If GD fails to encode.
     */
    public static function encode(\GdImage $img, string $format, Config $config): string
    {
        ob_start();
        try {
            $ok = match ($format) {
                'png'  => imagepng($img, null, (int) $config->get('defaults.png_compression')),
                'jpg'  => self::jpeg($img, (int) $config->get('defaults.jpeg_quality')),
                'webp' => imagewebp($img, null, (int) $config->get('defaults.webp_quality')),
                default => throw new \InvalidArgumentException("Not a raster format: $format"),
            };
        } finally {
            $data = (string) ob_get_clean();
        }
        if (!$ok || $data === '') {
            throw new \RuntimeException("GD failed to encode $format");
        }
        return $data;
    }

    private static function jpeg(\GdImage $img, int $quality): bool
    {
        imageinterlace($img, true); // progressive JPEG
        return imagejpeg($img, null, $quality);
    }
}
