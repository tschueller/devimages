<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

use Tschueller\DevImages\Config\Config;

/** Renders placeholders as PNG/JPEG/WebP using GD + FreeType. */
final class RasterPlaceholder
{
    /**
     * @param Config     $config Encoder settings.
     * @param TextLayout $layout Shared text layout (same line breaks and font size as the SVG output).
     */
    public function __construct(private Config $config, private TextLayout $layout)
    {
    }

    /**
     * Draws background and text and encodes the image.
     *
     * The GdImage is released when this method returns (PHP 8.0+); imagedestroy() is deprecated as of PHP 8.5
     * and therefore not called.
     *
     * @param PlaceholderSpec $spec Validated placeholder parameters (format must not be svg).
     * @return string Encoded image bytes.
     * @throws \RuntimeException If GD cannot allocate the image.
     */
    public function render(PlaceholderSpec $spec): string
    {
        $img = imagecreatetruecolor($spec->width, $spec->height);
        if ($img === false) {
            throw new \RuntimeException('Cannot allocate image');
        }
        imagealphablending($img, true);
        imagefilledrectangle($img, 0, 0, $spec->width - 1, $spec->height - 1, self::color($img, $spec->bg));

        $layout = $this->layout->layout($spec->text, $spec->width, $spec->height);
        if ($layout !== null) {
            $fg = self::color($img, $spec->fg);
            $font = $this->layout->fontFile();
            foreach ($layout['lines'] as $i => $line) {
                if ($line === '') {
                    continue;
                }
                imagettftext(
                    $img,
                    $layout['size'] * 0.75,
                    0,
                    (int) round($layout['lefts'][$i]),
                    (int) round($layout['baselines'][$i]),
                    $fg,
                    $font,
                    TextLayout::gdText($line),
                );
            }
        }
        return Formats::encode($img, $spec->format, $this->config);
    }

    private static function color(\GdImage $img, Color $c): int
    {
        return (int) imagecolorallocate($img, $c->r, $c->g, $c->b);
    }
}
