<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

use Tschueller\DevImages\Http\ApiException;

/** Opaque sRGB colour with WCAG contrast helpers. */
final class Color
{
    /**
     * @param int $r Red, 0-255.
     * @param int $g Green, 0-255.
     * @param int $b Blue, 0-255.
     */
    public function __construct(public readonly int $r, public readonly int $g, public readonly int $b)
    {
    }

    /**
     * Parses "abc", "aabbcc" with optional leading "#".
     *
     * @param string $value Hex colour.
     * @param string $param Parameter name for the error message (bg, fg).
     * @throws ApiException 400 for anything else.
     */
    public static function parse(string $value, string $param): self
    {
        $v = ltrim($value, '#');
        if (preg_match('/^[0-9a-fA-F]{3}$/', $v) === 1) {
            $v = $v[0] . $v[0] . $v[1] . $v[1] . $v[2] . $v[2];
        }
        if (preg_match('/^[0-9a-fA-F]{6}$/', $v) !== 1) {
            throw new ApiException(400, 'invalid_color', "Invalid colour for '$param'.", "Use 3 or 6 hex digits without '#', e.g. {$param}=3b82f6.");
        }
        return new self((int) hexdec(substr($v, 0, 2)), (int) hexdec(substr($v, 2, 2)), (int) hexdec(substr($v, 4, 2)));
    }

    /** Lower-case six-digit hex without "#", e.g. "1a2b3c". */
    public function hex(): string
    {
        return sprintf('%02x%02x%02x', $this->r, $this->g, $this->b);
    }

    /** WCAG 2.x relative luminance. */
    public function luminance(): float
    {
        $lin = static function (int $c): float {
            $s = $c / 255;
            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };
        return 0.2126 * $lin($this->r) + 0.7152 * $lin($this->g) + 0.0722 * $lin($this->b);
    }

    /**
     * WCAG 2.x contrast ratio between 1 and 21.
     *
     * @param self $other The other colour.
     */
    public function contrastWith(self $other): float
    {
        $a = $this->luminance();
        $b = $other->luminance();
        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /** Auto-contrast: black or white, whichever has the higher contrast (always >= 4.5:1). */
    public function autoText(): self
    {
        $black = new self(0, 0, 0);
        $white = new self(255, 255, 255);
        return $this->contrastWith($black) >= $this->contrastWith($white) ? $black : $white;
    }
}
