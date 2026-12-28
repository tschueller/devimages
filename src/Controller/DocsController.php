<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Controller;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Http\Response;
use Tschueller\DevImages\Library\PhotoLibrary;

/** GET /llms.txt – compact plain-text API reference for coding agents, generated from the live config/library. */
final class DocsController
{
    /**
     * @param Config       $config  Limits and defaults to describe.
     * @param PhotoLibrary $library Categories and example photos.
     */
    public function __construct(private Config $config, private PhotoLibrary $library)
    {
    }

    /**
     * Builds /llms.txt from the live configuration and library.
     *
     * @param Request      $req  The request (used for the absolute base URL).
     * @param list<string> $args Route matches (none).
     */
    public function llms(Request $req, array $args): Response
    {
        $c = $this->config;
        $base = (string) $c->get('site.base_url');
        if ($base === '') {
            $host = preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $req->host) === 1 ? $req->host : 'localhost';
            $base = ($req->https ? 'https://' : 'http://') . $host;
        }
        $min = $c->get('limits.min_size');
        $max = $c->get('limits.max_size');
        $maxPx = $c->get('limits.max_pixels');
        $cats = [];
        foreach ($this->library->categories() as $slug => $cat) {
            $cats[] = "- $slug ({$cat['count']} images)" . ($cat['description'] !== '' ? ': ' . $cat['description'] : '');
        }
        $ids = [];
        foreach ($this->library->all() as $p) {
            $ids[] = "- {$p->id} [" . implode(',', $p->categories) . "] (license: {$p->license}) {$p->alt}";
        }
        $bg = $c->get('defaults.placeholder_bg');
        $phDefault = (string) $c->get('defaults.placeholder_format');
        $photoDefault = (string) $c->get('defaults.photo_format');
        $phFormats = implode(', ', array_map(static fn (string $f): string => $f === $phDefault ? "$f (default)" : $f, ['png', 'jpg', 'webp', 'svg']));
        $photoFormats = implode(', ', array_map(static fn (string $f): string => $f === $photoDefault ? "$f (default)" : $f, ['jpg', 'webp', 'png']));
        $txt = <<<TXT
        # DevImages

        > Image service for developers. Every image is a plain GET URL: no API key, no SDK. Use the URLs directly in <img src>, CSS, tests and screenshots.

        Base URL: $base

        ## Placeholder images (generated)

        GET $base/placeholder/{width}x{height}[.{format}]?bg=&fg=&text=

        - width, height: integers, multiples of 10, $min-$max, at most $maxPx pixels in total. "/placeholder/300" is 300x300.
        - format (file extension): $phFormats. SVG text uses the fonts of the viewing device; use .png for identical pixels.
        - bg: background colour, 3 or 6 hex digits without '#', default $bg
        - fg: text colour, hex or "auto" (default). auto picks black or white for readable contrast (>= 4.5:1).
        - text: label, default "{width} × {height}". Use %0A or \\n for line breaks. Max {$c->get('limits.max_text_length')} chars, {$c->get('limits.max_text_lines')} lines. The whole request URL may be at most {$c->get('limits.max_url_length')} bytes.

        Examples:
        - $base/placeholder/600x400.png
        - $base/placeholder/800x200.svg?bg=1e293b&text=Hero%20banner
        - $base/placeholder/300x300.webp?bg=ef4444&fg=ffffff&text=Error

        ## Photos (real sample images; every image has its own license, see the list below)

        GET $base/photo/{width}x{height}[.{format}]?category=&seed=&id=

        - format: $photoFormats
        - category: one slug or a comma-separated list, see list below
        - id: one specific image; permanent, use it for reproducible tests and screenshots
        - seed: any string; the same seed (and category) always returns the same image (while the library is unchanged); different seeds can return the same one
        - without id and seed the image is random: the server answers with HTTP 302 to a URL with ?id=... (follow redirects)
        - images are cropped to the requested aspect ratio (centred, never distorted) and never upscaled. If the original is too small, the result is smaller than requested but keeps the aspect ratio (header X-DevImg-Size).
        - id cannot be combined with seed or category.

        Examples:
        - $base/photo/800x600.jpg?category=nature
        - $base/photo/400x400.webp?seed=card-1&category=animals,nature
        - $base/photo/1200x630.jpg?id={first-id-from-list-below}

        ## Avatars (square profile pictures)

        GET $base/avatar/{size}[.{format}]?initials=&shape=&weight=&fontsize=&seed=&bg=&fg=

        - size: one integer from 16 to 512 pixels within $min-$max, size squared at most $maxPx.
        - format: svg, png or webp; svg without an extension. All three show the same lettering and support transparent corners.
        - initials: one or two characters: Latin, Greek or Cyrillic letters, displayed in uppercase, and digits 0-9 (e.g. TS, A7, 42). Percent-encode UTF-8. Missing or empty draws a person icon. Rare letters that Noto Sans lacks (e.g. fullwidth Latin) use the viewer's font in SVG and show an empty box in PNG and WebP.
        - shape: circle (default), rounded (20% corner radius) or square
        - weight: 400 Regular, 500 Medium, 600 SemiBold (default), 700 Bold of Noto Sans.
        - fontsize: integer percentage of the side, 20-70 without the percent sign (default 44). Wide initials shrink to fit. Both font options apply to initials only.
        - seed: optional, 1-100 printable characters. Picks a repeatable background instead of the initials. Different seeds can pick the same colour.
        - bg: 3 or 6 hex digits without '#'. Overrides seed and initials. Otherwise use the seed or uppercase initials to pick one of 16 colours, or grey if neither is given.
        - fg: letter or icon colour, 3 or 6 hex digits or auto (default, black or white for higher contrast)
        - Keep private data out of URLs. Supply initials directly, never full names.
        - HTTP 400: invalid_initials, invalid_shape, invalid_weight, invalid_fontsize, invalid_seed, invalid_color, invalid_size, unsupported_format or invalid_parameter.

        Examples:
        - $base/avatar/64.svg?initials=TS
        - $base/avatar/48.png?initials=TS&shape=rounded&weight=700&fontsize=50&seed=team-7
        - $base/avatar/80.webp?shape=square&bg=1e293b&fg=fff

        ## Discovery (JSON)

        - GET $base/api/meta : limits, defaults, formats, avatar shapes and categories. Use avatar.min_size, avatar.max_size and avatar.step for avatar sizes. If min_size exceeds max_size, avatars are unavailable.
        - GET $base/api/photos[?category=slug] : all photos with id, title, alt, categories, license, source

        ## Errors

        Invalid requests return JSON {"error": {"status", "code", "message", "hint"}}. HTTP 400 invalid input (photo or placeholder size not a multiple of 10, out of range, bad colour/text, unsupported format), HTTP 404 unknown image id, HTTP 414 URL too long (shorten text or seed), HTTP 429 too many new images from your address, HTTP 503 busy (limit of all visitors used up or no free generation slot) or temporarily unable to generate. 429 and 503 carry Retry-After.

        ## Caching

        Images are cacheable (ETag, Cache-Control; a matching If-None-Match gets HTTP 304). Random photo URLs redirect and are never cached; the redirect target is.

        All avatar formats use the server cache when enabled. SVG placeholders bypass it. Cache hits and HTTP 304 cost no generation budget.

        ## Categories

        {$this->lines($cats)}

        ## Image ids

        {$this->lines($ids)}

        TXT;
        // Remove the heredoc indentation so the output is plain Markdown.
        $txt = preg_replace('/^ {8}/m', '', $txt) ?? $txt;
        return Response::text($txt, 'text/plain; charset=utf-8')->with('Cache-Control', 'no-cache');
    }

    /** @param list<string> $lines */
    private function lines(array $lines): string
    {
        return $lines === [] ? '(none)' : implode("\n", $lines);
    }
}
