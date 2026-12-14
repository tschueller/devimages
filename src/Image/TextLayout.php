<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

/**
 * Fits (multi-line) text into an image using FreeType metrics.
 * The same layout feeds the raster renderer and the SVG renderer so both look alike.
 */
final class TextLayout
{
    private const MIN_SIZE = 6;
    private const LINE_HEIGHT = 1.25;

    /** @var array<string, array{0: float, 1: float}> memoised measurements for this instance (one request) */
    private array $memo = [];

    private ?string $fingerprint = null;

    /** @param string $fontFile Path of the TrueType font used for measuring and drawing. */
    public function __construct(private string $fontFile)
    {
    }

    /**
     * Identifies the font in cache keys and ETags, so replacing the font file invalidates cached placeholders.
     * Based on the file content (a fast non-cryptographic hash, about 1 ms for the bundled font): name, size and
     * mtime alone cannot tell apart two different fonts that happen to share all three.
     */
    public function fingerprint(): string
    {
        if ($this->fingerprint === null) {
            $hash = @hash_file('xxh3', $this->fontFile);
            $this->fingerprint = basename($this->fontFile) . ':' . ($hash === false ? 'unreadable' : $hash);
        }
        return $this->fingerprint;
    }

    /**
     * GD interprets HTML entities in text; neutralise "&" so user text is drawn literally.
     *
     * @param string $s Text to draw.
     */
    public static function gdText(string $s): string
    {
        return str_replace('&', '&#38;', $s);
    }

    /** Path of the font file. */
    public function fontFile(): string
    {
        return $this->fontFile;
    }

    /**
     * Finds the largest font size at which the text fits into the image (minus a margin). Breaks at explicit line
     * breaks, then between words, then inside long words; truncates with an ellipsis if even the smallest size
     * does not fit. Text measurements are memoised per instance.
     *
     * @param string $text   Text; explicit line breaks as "\n".
     * @param int    $width  Image width in pixels.
     * @param int    $height Image height in pixels.
     * @return array{size: float, lineHeight: float, lines: list<string>, baselines: list<float>, lefts: list<float>, widths: list<float>}|null
     *         null when nothing (not even an ellipsis) fits or the text is empty
     */
    public function layout(string $text, int $width, int $height): ?array
    {
        if ($text === '') {
            return null;
        }
        $pad = max(4, (int) round(min($width, $height) * 0.08));
        $boxW = $width - 2 * $pad;
        $boxH = $height - 2 * $pad;
        if ($boxW < 4 || $boxH < 4) {
            return null;
        }

        // Binary search for the largest integer pixel size that fits; capped relative to the image.
        $cap = max(self::MIN_SIZE, (int) floor(min($width, $height) * 0.3));
        $cap = min($cap, (int) $boxH);
        $lo = self::MIN_SIZE;
        $hi = max($lo, $cap);
        $best = null;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            $lines = $this->wrap($text, (float) $mid, $boxW);
            if (count($lines) * $mid * self::LINE_HEIGHT <= $boxH) {
                $best = [$mid, $lines];
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }

        // Prefer one line over wrapping when it costs less than ~40% of the font size (looks calmer, e.g. "600 × 400").
        if ($best !== null && count($best[1]) > 1 && !str_contains($text, "\n")) {
            $w = $this->measure($text, (float) $best[0])[0];
            // Text width is almost linear in the font size: estimate the size, then confirm with exact measurements.
            for ($size = (int) floor($best[0] * $boxW / max(1.0, $w)); $size >= (int) ceil($best[0] * 0.6) && $size >= self::MIN_SIZE; $size--) {
                if ($this->measure($text, (float) $size)[0] <= $boxW) {
                    $best = [$size, [$text]];
                    break;
                }
            }
        }

        // The search measures words separately for speed; verify the real line widths and shrink if kerning pushed a line over.
        while ($best !== null && !$this->linesFit($best[1], (float) $best[0], $boxW)) {
            $best = $best[0] > self::MIN_SIZE ? $this->shrinkToHeight($text, $best[0] - 1, $boxW, $boxH) : null;
        }

        if ($best === null) {
            // Even the minimum size does not fit: keep what fits and end with an ellipsis.
            $size = self::MIN_SIZE;
            $lines = $this->wrap($text, (float) $size, $boxW);
            $maxLines = (int) floor($boxH / ($size * self::LINE_HEIGHT));
            if ($maxLines < 1) {
                return null;
            }
            $lines = array_slice($lines, 0, $maxLines);
            $last = $maxLines - 1;
            $lines[$last] = $this->ellipsize($lines[$last], (float) $size, $boxW);
            if ($lines[$last] === '') {
                return null;
            }
        } else {
            [$size, $lines] = $best;
        }

        $lh = $size * self::LINE_HEIGHT;
        $capH = $this->capHeight((float) $size);
        $top = ($height - count($lines) * $lh) / 2;
        $baselines = $lefts = $widths = [];
        foreach ($lines as $i => $line) {
            [$w, $left] = $this->measure($line, (float) $size);
            $widths[] = $w;
            $lefts[] = ($width - $w) / 2 - $left;
            $baselines[] = $top + $i * $lh + $lh / 2 + $capH / 2;
        }
        return [
            'size' => (float) $size,
            'lineHeight' => $lh,
            'lines' => $lines,
            'baselines' => $baselines,
            'lefts' => $lefts,
            'widths' => $widths,
        ];
    }

    /**
     * Greedy word wrap. Line widths are the sum of word widths plus space widths (memoised per word), which avoids
     * re-measuring ever longer strings; layout() verifies the final lines with exact measurements.
     * @return list<string>
     */
    private function wrap(string $text, float $size, int $maxWidth): array
    {
        $space = max(0.0, $this->measure('n n', $size)[0] - 2 * $this->measure('n', $size)[0]);
        $out = [];
        foreach (explode("\n", $text) as $paragraph) {
            $words = preg_split('/ +/u', $paragraph, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words === []) {
                $out[] = '';
                continue;
            }
            $line = '';
            $lineW = 0.0;
            foreach ($words as $word) {
                $ww = $this->measure($word, $size)[0];
                $candidateW = $line === '' ? $ww : $lineW + $space + $ww;
                if ($candidateW <= $maxWidth) {
                    $line = $line === '' ? $word : $line . ' ' . $word;
                    $lineW = $candidateW;
                    continue;
                }
                if ($line !== '') {
                    $out[] = $line;
                    $line = '';
                    $lineW = 0.0;
                }
                if ($ww <= $maxWidth) {
                    $line = $word;
                    $lineW = $ww;
                    continue;
                }
                // Word is wider than the box: break it by characters.
                foreach (mb_str_split($word) as $ch) {
                    if ($line !== '' && $this->measure($line . $ch, $size)[0] > $maxWidth) {
                        $out[] = $line;
                        $line = '';
                    }
                    $line .= $ch;
                }
                $lineW = $this->measure($line, $size)[0];
            }
            $out[] = $line;
        }
        return $out;
    }

    /** @param list<string> $lines */
    private function linesFit(array $lines, float $size, int $maxWidth): bool
    {
        foreach ($lines as $line) {
            if ($this->measure($line, $size)[0] > $maxWidth) {
                return false;
            }
        }
        return true;
    }

    /** Largest size not above $size whose wrapped text fits the box height, as [size, lines]; null if none. */
    private function shrinkToHeight(string $text, int $size, int $boxW, int $boxH): ?array
    {
        for (; $size >= self::MIN_SIZE; $size--) {
            $lines = $this->wrap($text, (float) $size, $boxW);
            if (count($lines) * $size * self::LINE_HEIGHT <= $boxH) {
                return [$size, $lines];
            }
        }
        return null;
    }

    private function ellipsize(string $line, float $size, int $maxWidth): string
    {
        $chars = mb_str_split($line);
        while ($chars !== []) {
            $candidate = rtrim(implode('', $chars)) . '…';
            if ($this->measure($candidate, $size)[0] <= $maxWidth) {
                return $candidate;
            }
            array_pop($chars);
        }
        return $this->measure('…', $size)[0] <= $maxWidth ? '…' : '';
    }

    /** @return array{0: float, 1: float} width and left bearing in px */
    private function measure(string $s, float $size): array
    {
        if ($s === '') {
            return [0.0, 0.0];
        }
        $key = $size . '|' . $s;
        return $this->memo[$key] ??= $this->measureUncached($s, $size);
    }

    /** @return array{0: float, 1: float} */
    private function measureUncached(string $s, float $size): array
    {
        if (!function_exists('imagettfbbox')) {
            return [mb_strlen($s) * $size * 0.6, 0.0];
        }
        $box = imagettfbbox($size * 0.75, 0, $this->fontFile, self::gdText($s));
        if ($box === false) {
            return [mb_strlen($s) * $size * 0.6, 0.0];
        }
        $xs = [$box[0], $box[2], $box[4], $box[6]];
        return [(float) (max($xs) - min($xs)), (float) min($xs)];
    }

    private function capHeight(float $size): float
    {
        if (!function_exists('imagettfbbox')) {
            return $size * 0.7;
        }
        $box = imagettfbbox($size * 0.75, 0, $this->fontFile, 'H');
        return $box === false ? $size * 0.7 : (float) (max($box[1], $box[3]) - min($box[5], $box[7]));
    }
}
