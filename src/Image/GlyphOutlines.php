<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

/**
 * Reads letter shapes from a bundled TrueType font, so SVG can show them without any font on the viewer's device.
 * Covers what the Noto Sans files use: a cmap of format 4 and composite glyphs that only move their parts.
 * Anything else throws instead of producing wrong shapes. Hinting and kerning are ignored.
 */
final class GlyphOutlines
{
    // Flags of a point in a simple glyph.
    private const ON_CURVE = 0x01;
    private const X_SHORT = 0x02;
    private const Y_SHORT = 0x04;
    private const REPEAT = 0x08;
    private const X_SAME_OR_POSITIVE = 0x10;
    private const Y_SAME_OR_POSITIVE = 0x20;

    // Flags of a part in a composite glyph.
    private const ARGS_ARE_WORDS = 0x0001;
    private const ARGS_ARE_OFFSETS = 0x0002;
    private const MORE_PARTS = 0x0020;
    private const ANY_SCALE = 0x0008 | 0x0040 | 0x0080;

    private string $data;

    /** @var array<string, int> File offset of each table. */
    private array $tables = [];

    private int $cmap;

    /**
     * @param string $fontFile Path of the TrueType font.
     * @throws \RuntimeException If the file cannot be read or has no supported character map.
     */
    public function __construct(string $fontFile)
    {
        $data = is_readable($fontFile) ? file_get_contents($fontFile) : false;
        if ($data === false) {
            throw new \RuntimeException('Cannot read font ' . basename($fontFile));
        }
        $this->data = $data;
        for ($i = 0, $count = $this->uint16(4); $i < $count; $i++) {
            $record = 12 + 16 * $i;
            $this->tables[substr($data, $record, 4)] = $this->uint32($record + 8);
        }
        $this->cmap = $this->findCharacterMap();
    }

    /**
     * Sets the text on one baseline and returns it as a single path. The letters are spaced by their advance widths
     * like in the raster output: GD does not apply the kerning of these fonts.
     *
     * @param string $text Text without line breaks.
     * @return array{path: string, box: array{int, int, int, int}, unitsPerEm: int}|null SVG path data in font units
     *         with the origin on the baseline and y pointing down; the box is left, top, right, bottom of its points.
     *         Null if the font lacks a letter.
     */
    public function outline(string $text): ?array
    {
        $path = '';
        $xs = $ys = [];
        $origin = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $glyph = $this->glyphIndex(mb_ord($char, 'UTF-8'));
            if ($glyph === 0) {
                return null;
            }
            [$advance, $bearing] = $this->metrics($glyph);
            $contours = $this->contours($glyph);
            if ($contours !== []) {
                // The left side bearing places the shape, whatever its own coordinates start with.
                $shift = $origin + $bearing - min(array_map(fn (array $c) => min(array_column($c, 0)), $contours));
                foreach ($contours as $contour) {
                    $contour = array_map(fn (array $p) => [$p[0] + $shift, -$p[1], $p[2]], $contour);
                    array_push($xs, ...array_column($contour, 0));
                    array_push($ys, ...array_column($contour, 1));
                    $path .= self::contourPath($contour);
                }
            }
            $origin += $advance;
        }
        if ($xs === []) {
            return null;
        }
        return ['path' => $path, 'box' => [min($xs), min($ys), max($xs), max($ys)], 'unitsPerEm' => $this->uint16($this->table('head') + 18)];
    }

    /**
     * Turns one closed contour into quadratic curves. TrueType leaves out a curve's end point when it lies halfway
     * between two control points; that is the only source of half units in the path.
     *
     * @param list<array{int, int, bool}> $points X, y and whether the point is on the curve.
     */
    private static function contourPath(array $points): string
    {
        $middle = fn (array $a, array $b): array => [($a[0] + $b[0]) / 2, ($a[1] + $b[1]) / 2, true];
        // Rotate the contour so that it starts on the curve.
        $first = array_search(true, array_column($points, 2), true);
        if ($first === false) {
            array_unshift($points, $middle($points[array_key_last($points)], $points[0]));
        } else {
            $points = [...array_slice($points, $first), ...array_slice($points, 0, $first)];
        }
        $points[] = $points[0];

        $at = $points[0];
        $path = 'M' . self::pair($at[0], $at[1]);
        $control = null;
        foreach (array_slice($points, 1) as $point) {
            if ($control === null) {
                if ($point[2]) {
                    $path .= 'l' . self::pair($point[0] - $at[0], $point[1] - $at[1]);
                    $at = $point;
                } else {
                    $control = $point;
                }
                continue;
            }
            $end = $point[2] ? $point : $middle($control, $point);
            $path .= 'q' . self::pair($control[0] - $at[0], $control[1] - $at[1]) . ' ' . self::pair($end[0] - $at[0], $end[1] - $at[1]);
            $at = $end;
            $control = $point[2] ? null : $point;
        }
        return $path . 'z';
    }

    /** Formats two coordinates; whole and half units are exact as floats, so no rounding is needed. */
    private static function pair(int|float $x, int|float $y): string
    {
        return $x . ' ' . $y;
    }

    /**
     * Reads the points of a glyph, including the parts of a composite glyph such as a letter with an accent.
     *
     * @return list<list<array{int, int, bool}>> One list of points per contour, y pointing up.
     */
    private function contours(int $glyph): array
    {
        $loca = $this->table('loca');
        $long = $this->uint16($this->table('head') + 50) === 1;
        $start = $long ? $this->uint32($loca + 4 * $glyph) : 2 * $this->uint16($loca + 2 * $glyph);
        $end = $long ? $this->uint32($loca + 4 * $glyph + 4) : 2 * $this->uint16($loca + 2 * $glyph + 2);
        if ($start === $end) {
            return []; // a glyph without a shape, such as a space
        }
        $offset = $this->table('glyf') + $start;
        $count = $this->int16($offset);
        return $count < 0 ? $this->compositeContours($offset + 10) : $this->simpleContours($offset + 10, $count);
    }

    /** @return list<list<array{int, int, bool}>> */
    private function compositeContours(int $offset): array
    {
        $contours = [];
        do {
            $flags = $this->uint16($offset);
            if (!($flags & self::ARGS_ARE_OFFSETS) || ($flags & self::ANY_SCALE)) {
                throw new \RuntimeException('Unsupported composite glyph');
            }
            $part = $this->contours($this->uint16($offset + 2));
            if ($flags & self::ARGS_ARE_WORDS) {
                [$dx, $dy] = [$this->int16($offset + 4), $this->int16($offset + 6)];
                $offset += 8;
            } else {
                [$dx, $dy] = [$this->int8($offset + 4), $this->int8($offset + 5)];
                $offset += 6;
            }
            foreach ($part as $contour) {
                $contours[] = array_map(fn (array $p) => [$p[0] + $dx, $p[1] + $dy, $p[2]], $contour);
            }
        } while ($flags & self::MORE_PARTS);
        return $contours;
    }

    /** @return list<list<array{int, int, bool}>> */
    private function simpleContours(int $offset, int $count): array
    {
        $ends = [];
        for ($i = 0; $i < $count; $i++) {
            $ends[] = $this->uint16($offset + 2 * $i);
        }
        $offset += 2 * $count;
        $offset += 2 + $this->uint16($offset); // skip the hinting instructions
        $total = $count === 0 ? 0 : $ends[$count - 1] + 1;
        $flags = [];
        while (count($flags) < $total) {
            $flag = ord($this->data[$offset++]);
            $repeat = $flag & self::REPEAT ? ord($this->data[$offset++]) : 0;
            array_push($flags, ...array_fill(0, $repeat + 1, $flag));
        }
        $xs = $this->coordinates($offset, $flags, self::X_SHORT, self::X_SAME_OR_POSITIVE);
        $ys = $this->coordinates($offset, $flags, self::Y_SHORT, self::Y_SAME_OR_POSITIVE);
        $contours = [];
        $start = 0;
        foreach ($ends as $end) {
            $points = [];
            for ($i = $start; $i <= $end; $i++) {
                $points[] = [$xs[$i], $ys[$i], ($flags[$i] & self::ON_CURVE) !== 0];
            }
            $contours[] = $points;
            $start = $end + 1;
        }
        return $contours;
    }

    /**
     * Decodes one axis, stored as differences between consecutive points.
     *
     * @param int       $offset Start of the values; moved behind them.
     * @param list<int> $flags  Flags of all points.
     * @param int       $short  Flag for a value of one byte, whose sign is in $same.
     * @param int       $same   Flag for an unchanged value if it is not short.
     * @return list<int>
     */
    private function coordinates(int &$offset, array $flags, int $short, int $same): array
    {
        $value = 0;
        $values = [];
        foreach ($flags as $flag) {
            if ($flag & $short) {
                $delta = ord($this->data[$offset++]);
                $value += $flag & $same ? $delta : -$delta;
            } elseif (!($flag & $same)) {
                $value += $this->int16($offset);
                $offset += 2;
            }
            $values[] = $value;
        }
        return $values;
    }

    /** @return array{int, int} Advance width and left side bearing. */
    private function metrics(int $glyph): array
    {
        $hmtx = $this->table('hmtx');
        $full = $this->uint16($this->table('hhea') + 34);
        if ($glyph < $full) {
            return [$this->uint16($hmtx + 4 * $glyph), $this->int16($hmtx + 4 * $glyph + 2)];
        }
        // The remaining glyphs share the last advance width.
        return [$this->uint16($hmtx + 4 * $full - 4), $this->int16($hmtx + 4 * $full + 2 * ($glyph - $full))];
    }

    /** Looks up the glyph of a character; 0 if the font has none. Format 4 ends at U+FFFF. */
    private function glyphIndex(int $codePoint): int
    {
        if ($codePoint > 0xFFFF) {
            return 0;
        }
        $size = $this->uint16($this->cmap + 6); // two bytes per segment
        $ends = $this->cmap + 14;
        $starts = $ends + $size + 2;
        for ($i = 0; $i < $size; $i += 2) {
            if ($codePoint > $this->uint16($ends + $i)) {
                continue;
            }
            $start = $this->uint16($starts + $i);
            if ($codePoint < $start) {
                return 0;
            }
            $delta = $this->uint16($starts + $size + $i);
            $rangeAt = $starts + 2 * $size + $i;
            $range = $this->uint16($rangeAt);
            if ($range === 0) {
                return ($codePoint + $delta) & 0xFFFF;
            }
            // The range is relative to its own position in the file.
            $glyph = $this->uint16($rangeAt + $range + 2 * ($codePoint - $start));
            return $glyph === 0 ? 0 : ($glyph + $delta) & 0xFFFF;
        }
        return 0;
    }

    /** Finds the Unicode character map of format 4 and returns its file offset. */
    private function findCharacterMap(): int
    {
        $cmap = $this->table('cmap');
        for ($i = 0, $count = $this->uint16($cmap + 2); $i < $count; $i++) {
            $record = $cmap + 4 + 8 * $i;
            $offset = $cmap + $this->uint32($record + 4);
            // Platform 3, encoding 1 is Unicode for Windows; every current text font has it.
            if ($this->uint16($record) === 3 && $this->uint16($record + 2) === 1 && $this->uint16($offset) === 4) {
                return $offset;
            }
        }
        throw new \RuntimeException('Unsupported font character map');
    }

    /** File offset of a required table. */
    private function table(string $tag): int
    {
        return $this->tables[$tag] ?? throw new \RuntimeException("Font table $tag is missing");
    }

    /** Reads a signed byte. */
    private function int8(int $offset): int
    {
        $value = ord($this->data[$offset]);
        return $value > 0x7F ? $value - 0x100 : $value;
    }

    /** Reads a signed 16-bit number. */
    private function int16(int $offset): int
    {
        $value = $this->uint16($offset);
        return $value > 0x7FFF ? $value - 0x10000 : $value;
    }

    /** Reads an unsigned 16-bit number. */
    private function uint16(int $offset): int
    {
        return unpack('n', $this->data, $offset)[1];
    }

    /** Reads an unsigned 32-bit number. */
    private function uint32(int $offset): int
    {
        return unpack('N', $this->data, $offset)[1];
    }
}
