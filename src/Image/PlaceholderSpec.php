<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Http\Request;

/** Validated, normalised placeholder request (defaults filled, "auto" text colour resolved). */
final class PlaceholderSpec
{
    /** Bump when the rendering output changes so cached files are not reused. */
    public const RENDER_VERSION = 2;

    /**
     * Use fromRequest() to build a validated spec from a URL.
     *
     * @param int    $width  Width in pixels.
     * @param int    $height Height in pixels.
     * @param string $format png, jpg, webp or svg.
     * @param Color  $bg     Background colour.
     * @param Color  $fg     Text colour ("auto" already resolved).
     * @param string $text   Text to draw; explicit line breaks as "\n".
     */
    public function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly string $format,
        public readonly Color $bg,
        public readonly Color $fg,
        public readonly string $text,
    ) {
    }

    /**
     * Parses and validates the size segment and the query parameters bg, fg and text.
     *
     * @param string  $segment Size segment from the path, e.g. "800x600.png".
     * @param Request $request The request with the query parameters.
     * @param Config  $config  Limits and defaults.
     * @throws ApiException 400 for invalid size, format, colour or text.
     */
    public static function fromRequest(string $segment, Request $request, Config $config): self
    {
        $size = SizeSpec::parse($segment, $config);
        $format = Formats::normalize($size->ext, (string) $config->get('defaults.placeholder_format'), ['png', 'jpg', 'webp', 'svg']);

        $bgParam = $request->param('bg');
        $bg = Color::parse($bgParam ?? (string) $config->get('defaults.placeholder_bg'), 'bg');

        $fgParam = $request->param('fg');
        $fg = ($fgParam === null || strtolower($fgParam) === 'auto') ? $bg->autoText() : Color::parse($fgParam, 'fg');

        $textParam = $request->param('text');
        $text = $textParam === null ? $size->width . ' × ' . $size->height : self::normalizeText($textParam, $config);

        return new self($size->width, $size->height, $format, $bg, $fg, $text);
    }

    private static function normalizeText(string $text, Config $config): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new ApiException(400, 'invalid_text', 'The text is not valid UTF-8.', 'Percent-encode the text as UTF-8.');
        }
        // Literal backslash-n is accepted as a line break to keep URLs easy to write by hand.
        $text = str_replace(['\\n', "\r\n", "\r"], "\n", $text);
        if (preg_match('/[\x00-\x09\x0B-\x1F\x7F\x{80}-\x{9F}\x{2028}\x{2029}\x{FFFE}\x{FFFF}]/u', $text) === 1) {
            throw new ApiException(400, 'invalid_text', 'The text contains control characters.', 'Only printable characters and line breaks are allowed.');
        }
        $max = (int) $config->get('limits.max_text_length');
        if (mb_strlen($text) > $max) {
            throw new ApiException(400, 'invalid_text', "The text is longer than $max characters.", 'Shorten the text.');
        }
        $maxLines = (int) $config->get('limits.max_text_lines');
        if (substr_count($text, "\n") + 1 > $maxLines) {
            throw new ApiException(400, 'invalid_text', "The text has more than $maxLines lines.", 'Use fewer line breaks.');
        }
        return $text;
    }

    /**
     * Cache key: SHA-256 over all normalised parameters, so equivalent URLs share one cache entry.
     *
     * @param string $renderSettings Operator settings that influence the output (encoder quality, font file).
     */
    public function cacheKey(string $renderSettings = ''): string
    {
        return hash('sha256', implode('|', [
            'placeholder', self::RENDER_VERSION, $this->width, $this->height, $this->format,
            $this->bg->hex(), $this->fg->hex(), $renderSettings, $this->text,
        ]));
    }
}
