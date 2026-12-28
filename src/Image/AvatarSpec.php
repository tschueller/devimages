<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Image;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Http\Request;

/** Normalised avatar parameters shared by both renderers and the server cache. */
final readonly class AvatarSpec
{
    private const RENDER_VERSION = 4;
    public const WEIGHTS = [400 => 'Regular', 500 => 'Medium', 600 => 'SemiBold', 700 => 'Bold'];
    public const DEFAULT_WEIGHT = 600;
    public const DEFAULT_FONT_SIZE = 44;
    public const MIN_FONT_SIZE = 20;
    public const MAX_FONT_SIZE = 70;
    public const FORMATS = ['svg', 'png', 'webp'];
    public const SHAPES = ['circle', 'rounded', 'square'];
    // Keep the order stable: existing URLs depend on the mapping.
    private const PALETTE = [
        '1e40af', '4338ca', '6d28d9', 'a21caf', 'be185d', 'be123c', 'c2410c', 'b45309',
        'facc15', 'a3e635', '15803d', '047857', '0f766e', '0891b2', '0369a1', '475569',
    ];

    /**
     * @param int    $size     Square side in pixels.
     * @param string $format   Canonical output format.
     * @param string $shape    Background shape.
     * @param string $initials Uppercase letters and digits, or empty for the person symbol.
     * @param int    $weight   Noto Sans font weight.
     * @param int    $fontSize Requested type size as a percentage of the side.
     * @param Color  $bg       Resolved background.
     * @param Color  $fg       Resolved foreground.
     */
    private function __construct(
        public int $size,
        public string $format,
        public string $shape,
        public string $initials,
        public int $weight,
        public int $fontSize,
        public Color $bg,
        public Color $fg,
    ) {
    }

    /**
     * Intersect the avatar range with operator limits. An empty intersection disables avatars.
     * @param Config $config Operator limits.
     * @return array{min_size:int,max_size:int} Inclusive pixel bounds.
     */
    public static function limits(Config $config): array
    {
        return [
            'min_size' => max(16, (int) $config->get('limits.min_size')),
            'max_size' => min(512, (int) $config->get('limits.max_size'), (int) sqrt($config->get('limits.max_pixels'))),
        ];
    }

    /**
     * Validates the square size and resolves defaults, palette and contrast.
     * @param string  $segment Decoded side and optional extension.
     * @param Request $request Query parameters.
     * @param Config  $config  Operator limits.
     * @throws ApiException HTTP 400 for invalid parameters.
     */
    public static function fromRequest(string $segment, Request $request, Config $config): self
    {
        ['min_size' => $min, 'max_size' => $max] = self::limits($config);
        if ($min > $max) {
            throw new ApiException(400, 'invalid_size', 'No avatar size fits the configured limits.');
        }
        if (!preg_match('/^([0-9]{1,5})(?:\.([a-z][a-z0-9]{0,7}))?$/iD', $segment, $m)
            || (int) $m[1] < $min || (int) $m[1] > $max) {
            throw new ApiException(400, 'invalid_size', "Use one integer from $min to $max for the avatar size.");
        }
        $format = Formats::normalize($m[2] ?? null, self::FORMATS[0], self::FORMATS);
        $shape = $request->param('shape') ?? self::SHAPES[0];
        if (!in_array($shape, self::SHAPES, true)) {
            throw new ApiException(400, 'invalid_shape', 'Use circle, rounded or square.');
        }
        $letters = $request->param('initials') ?? '';
        if (!preg_match('/^(?:[0-9]|(?=\p{L})[\p{Latin}\p{Greek}\p{Cyrillic}]){0,2}$/uD', $letters)) {
            throw new ApiException(400, 'invalid_initials', 'Use one or two Latin, Greek or Cyrillic letters or digits 0-9, or leave initials empty.');
        }
        // Simple uppercase avoids expanding a single letter into several characters.
        $letters = mb_convert_case(str_replace('ß', 'ẞ', $letters), MB_CASE_UPPER_SIMPLE, 'UTF-8');
        $weight = $request->param('weight') ?? (string) self::DEFAULT_WEIGHT;
        if (!isset(self::WEIGHTS[$weight])) {
            throw new ApiException(400, 'invalid_weight', 'Use 400, 500, 600 or 700.');
        }
        $fontSize = $request->param('fontsize') ?? (string) self::DEFAULT_FONT_SIZE;
        if (!preg_match('/^[0-9]{2}$/D', $fontSize) || (int) $fontSize < self::MIN_FONT_SIZE || (int) $fontSize > self::MAX_FONT_SIZE) {
            throw new ApiException(400, 'invalid_fontsize', 'Use a whole percentage from 20 to 70 without the percent sign.');
        }
        $seed = $request->param('seed');
        if ($seed !== null && ($seed === '' || !mb_check_encoding($seed, 'UTF-8') || mb_strlen($seed) > 100 || preg_match('/\p{Cc}/u', $seed))) {
            throw new ApiException(400, 'invalid_seed', 'The seed must be 1-100 printable characters.');
        }
        $key = $seed ?? $letters;
        $default = $key === '' ? '64748b' : self::PALETTE[hexdec(hash('sha256', $key)[0])];
        $bg = Color::parse($request->param('bg') ?? $default, 'bg');
        $fg = $request->param('fg') ?? 'auto';
        // Font options never change the guest icon or its cache entry.
        return new self(
            (int) $m[1], $format, $shape, $letters,
            $letters === '' ? self::DEFAULT_WEIGHT : (int) $weight,
            $letters === '' ? self::DEFAULT_FONT_SIZE : (int) $fontSize,
            $bg, strtolower($fg) === 'auto' ? $bg->autoText() : Color::parse($fg, 'fg'),
        );
    }

    /**
     * Only the resolved colours affect the output, so equivalent seeds share one cache entry.
     * @param string $settings Font and encoder fingerprint.
     */
    public function cacheKey(string $settings): string
    {
        return hash('sha256', implode('|', [
            'avatar', self::RENDER_VERSION, $this->size, $this->format, $this->shape,
            $this->initials, $this->weight, $this->fontSize, $this->bg->hex(), $this->fg->hex(), $settings,
        ]));
    }
}
