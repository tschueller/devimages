<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

/**
 * Renders placeholders as SVG text. All user input is XML-escaped; only <rect> and <text> are emitted,
 * so no script, entity or external reference can be injected.
 */
final class SvgPlaceholder
{
    /** @param TextLayout $layout Shared text layout (same line breaks and font size as the raster output). */
    public function __construct(private TextLayout $layout)
    {
    }

    /**
     * Builds the SVG document.
     *
     * @param PlaceholderSpec $spec Validated placeholder parameters.
     * @return string SVG markup.
     */
    public function render(PlaceholderSpec $spec): string
    {
        $w = $spec->width;
        $h = $spec->height;
        $layout = $this->layout->layout($spec->text, $w, $h);

        $svg = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $svg .= '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '" role="img"';
        $svg .= ' aria-label="' . self::esc($spec->text) . '">';
        $svg .= '<rect width="' . $w . '" height="' . $h . '" fill="#' . $spec->bg->hex() . '"/>';
        if ($layout !== null) {
            $svg .= '<g fill="#' . $spec->fg->hex() . '" font-family="\'Noto Sans\', \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif"'
                . ' font-weight="700" font-size="' . self::num($layout['size']) . '" text-anchor="middle">';
            foreach ($layout['lines'] as $i => $line) {
                if ($line === '') {
                    continue;
                }
                $svg .= '<text x="' . self::num($w / 2) . '" y="' . self::num($layout['baselines'][$i]) . '">' . self::esc($line) . '</text>';
            }
            $svg .= '</g>';
        }
        return $svg . '</svg>' . "\n";
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
