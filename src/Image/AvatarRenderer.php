<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

use Tschueller\DevImages\Config\Config;

/** Draws initials or a simple head and shoulders on a transparent square canvas. */
final class AvatarRenderer
{
    /** Corner radius as a fraction of the side. */
    private const RADII = ['circle' => 0.5, 'rounded' => 0.2, 'square' => 0];

    /**
     * @param Config     $config Encoder settings.
     * @param TextLayout $layout Selected Noto Sans face for measurement, SVG outlines and raster output.
     */
    public function __construct(private Config $config, private TextLayout $layout)
    {
    }

    /**
     * Renders the entire avatar in one line, including at icon sizes.
     * @param AvatarSpec $spec Validated avatar request.
     * @return string SVG markup or encoded raster bytes.
     */
    public function render(AvatarSpec $spec): string
    {
        return $spec->format === 'svg' ? $this->svg($spec) : $this->raster($spec);
    }

    /**
     * Read the shape of the initials from the bundled font.
     * @param AvatarSpec $spec Non-empty initials.
     * @return array{path: string, box: array{int, int, int, int}, unitsPerEm: int}|null Null if the font lacks a letter.
     */
    private function outline(AvatarSpec $spec): ?array
    {
        return (new GlyphOutlines($this->layout->fontFile()))->outline($spec->initials);
    }

    /**
     * Place the initials by their exact shape. GD's text box is no substitute: depending on the build, it includes
     * the space after the last letter, which would move the initials to the left.
     * @param AvatarSpec $spec    Requested font size.
     * @param array      $outline Result of outline().
     * @return array{size: float, left: float, baseline: float} Fractions of the side.
     */
    private function outlinePosition(AvatarSpec $spec, array $outline): array
    {
        $unit = 100 / $outline['unitsPerEm'];
        return $this->position($spec, ...array_map(fn (int $edge): float => $edge * $unit, $outline['box']));
    }

    /**
     * Measure initials that the font does not cover with GD, at a fixed size to avoid rounding errors for very small avatars.
     * @param AvatarSpec $spec Non-empty initials and requested font size.
     * @return array{size: float, left: float, baseline: float} Fractions of the side.
     */
    private function measuredPosition(AvatarSpec $spec): array
    {
        $box = imagettfbbox(75, 0, $this->layout->fontFile(), $spec->initials);
        if ($box === false) {
            throw new \RuntimeException('Cannot measure avatar initials');
        }
        return $this->position($spec, $box[0], $box[7], $box[2], $box[1]);
    }

    /**
     * Fit the ink box inside a circle and centre it. The box is given in hundredths of the type size,
     * relative to the start of the baseline and with y pointing down.
     * @param AvatarSpec $spec   Requested font size.
     * @param float      $left   Left edge of the ink.
     * @param float      $top    Top edge of the ink.
     * @param float      $right  Right edge of the ink.
     * @param float      $bottom Bottom edge of the ink.
     * @return array{size: float, left: float, baseline: float} Fractions of the side.
     */
    private function position(AvatarSpec $spec, float $left, float $top, float $right, float $bottom): array
    {
        $target = $spec->fontSize / 100;
        // At 44% keep the comparison's 65% width cap. Larger requests may use
        // a little more room, with the ink box still inside the circle.
        $width = min(0.74, 0.65 + max(0, $target - 0.44));
        $height = min(0.54, max(0.44, $target));
        $scale = min($width / max(1, $right - $left), $height / max(1, $bottom - $top), $target / 100);
        return [
            'size' => 100 * $scale,
            'left' => 0.5 - ($left + $right) * $scale / 2,
            'baseline' => 0.5 - ($bottom + $top) * $scale / 2,
        ];
    }

    /**
     * A fixed view box keeps geometry independent of the requested pixel size.
     * @param AvatarSpec $spec Validated avatar request.
     */
    private function svg(AvatarSpec $spec): string
    {
        $n = $spec->size;
        $radius = 100 * self::RADII[$spec->shape];
        $text = htmlspecialchars($spec->initials, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $label = $text === '' ? 'Person' : $text;
        $svg = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $svg .= '<svg xmlns="http://www.w3.org/2000/svg" width="' . $n . '" height="' . $n . '" viewBox="0 0 100 100" role="img" aria-label="' . $label . '">';
        $svg .= '<rect width="100" height="100" rx="' . $radius . '" fill="#' . $spec->bg->hex() . '"/>';
        $svg .= '<g fill="#' . $spec->fg->hex() . '">';
        if ($text === '') {
            $svg .= '<circle cx="50" cy="35" r="14"/><rect x="24" y="55" width="52" height="22" rx="11"/>';
        } else {
            $svg .= $this->svgOutline($spec) ?? $this->svgText($spec, $text);
        }
        return $svg . '</g></svg>' . "\n";
    }

    /**
     * Draw the initials as a path from the bundled font, so the viewer needs no font. Works without FreeType.
     * @param AvatarSpec $spec Non-empty initials and typography.
     * @return string|null Path element, or null if the font lacks a letter.
     */
    private function svgOutline(AvatarSpec $spec): ?string
    {
        $outline = $this->outline($spec);
        if ($outline === null) {
            return null;
        }
        $p = $this->outlinePosition($spec, $outline);
        return '<path transform="translate(' . round(100 * $p['left'], 3) . ' ' . round(100 * $p['baseline'], 3) . ')'
            . ' scale(' . round(100 * $p['size'] / $outline['unitsPerEm'], 6) . ')" d="' . $outline['path'] . '"/>';
    }

    /**
     * Fall back to the viewer's fonts for the few accepted letters that Noto Sans lacks.
     * @param AvatarSpec $spec Non-empty initials and typography.
     * @param string     $text Initials escaped for XML.
     */
    private function svgText(AvatarSpec $spec, string $text): string
    {
        if (function_exists('imagettfbbox')) {
            $p = $this->measuredPosition($spec);
        } else {
            // Without FreeType allow for two wide letters.
            $size = min($spec->fontSize / 100, mb_strlen($spec->initials) === 1 ? 0.60 : 0.36);
            $p = ['size' => $size, 'baseline' => 0.5 + 0.35 * $size];
        }
        return '<text x="50" y="' . round(100 * $p['baseline'], 3) . '" text-anchor="middle" font-weight="' . $spec->weight . '"'
            . ' font-family="Noto Sans, Segoe UI, Roboto, Helvetica, Arial, sans-serif" font-size="' . round(100 * $p['size'], 3) . '">' . $text . '</text>';
    }

    /**
     * Draw a transparent PNG or WebP, supersampling only small icons to bound memory use.
     * @param AvatarSpec $spec Validated avatar request.
     */
    private function raster(AvatarSpec $spec): string
    {
        $n = max(192, $spec->size);
        $img = $this->canvas($n);
        $bg = hexdec($spec->bg->hex());
        $fg = hexdec($spec->fg->hex());
        $this->roundedRect($img, 0, 0, $n, $n, $n * self::RADII[$spec->shape], $bg);
        imagealphablending($img, true);
        if ($spec->initials === '') {
            $head = (int) round($n * 0.28);
            $this->roundedRect($img, (int) round(($n - $head) / 2), (int) round($n * 0.21), $head, $head, $head / 2, $fg);
            $height = (int) round($n * 0.22);
            $this->roundedRect($img, (int) round($n * 0.24), (int) round($n * 0.55), (int) round($n * 0.52), $height, $height / 2, $fg);
        } else {
            $outline = $this->outline($spec);
            $p = $outline === null ? $this->measuredPosition($spec) : $this->outlinePosition($spec, $outline);
            if (imagettftext($img, $p['size'] * $n * 0.75, 0, (int) round($n * $p['left']), (int) round($n * $p['baseline']),
                $fg, $this->layout->fontFile(), $spec->initials) === false) {
                throw new \RuntimeException('Cannot draw avatar initials');
            }
        }
        if ($n !== $spec->size) {
            $small = $this->canvas($spec->size);
            imagecopyresampled($small, $img, 0, 0, 0, 0, $spec->size, $spec->size, $n, $n);
            $img = $small;
        }
        return Formats::encode($img, $spec->format, $this->config);
    }

    /**
     * Allocate a transparent true-colour canvas with alpha writes enabled.
     * @param int $size Canvas side in pixels.
     */
    private function canvas(int $size): \GdImage
    {
        $img = imagecreatetruecolor($size, $size);
        if ($img === false) {
            throw new \RuntimeException('Cannot allocate avatar');
        }
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, 0x7f000000);
        return $img;
    }

    /**
     * Fill the opaque part of each row in GD and blend the two curved edges by distance.
     * @param \GdImage $img    Destination canvas, modified in place.
     * @param int      $x      Left edge in pixels.
     * @param int      $y      Top edge in pixels.
     * @param int      $w      Width in pixels.
     * @param int      $h      Height in pixels.
     * @param float    $radius Corner radius in pixels, at most half the shorter side.
     * @param int      $rgb    Packed 24-bit colour.
     */
    private function roundedRect(\GdImage $img, int $x, int $y, int $w, int $h, float $radius, int $rgb): void
    {
        $inner = max(0, $radius - 0.5);
        $right = $x + $w - 1;
        for ($row = 0; $row < $h; $row++) {
            $dy = max(0, $radius - min($row, $h - 1 - $row) - 0.5);
            // Pixel centres within half a pixel of the arc belong to the antialiased edge.
            $inset = (int) ceil($inner - sqrt(max(0, $inner * $inner - $dy * $dy)));
            imageline($img, $x + $inset, $y + $row, $right - $inset, $y + $row, $rgb);
            for ($i = $inset - 1; $i >= 0; $i--) {
                $distance = hypot($radius - $i - 0.5, $dy) - $radius;
                if ($distance >= 0.5) {
                    break;
                }
                $pixel = $rgb | ((int) round(127 * ($distance + 0.5)) << 24);
                imagesetpixel($img, $x + $i, $y + $row, $pixel);
                imagesetpixel($img, $right - $i, $y + $row, $pixel);
            }
        }
    }
}
