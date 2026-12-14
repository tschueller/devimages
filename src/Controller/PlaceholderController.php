<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Controller;

use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Http\Response;
use Tschueller\DevImages\Image\PlaceholderSpec;
use Tschueller\DevImages\Image\RasterPlaceholder;
use Tschueller\DevImages\Image\Formats;
use Tschueller\DevImages\Image\SvgPlaceholder;
use Tschueller\DevImages\Image\TextLayout;
use Tschueller\DevImages\Config\Config;

/** GET /placeholder/{W}x{H}[.fmt] */
final class PlaceholderController
{
    /**
     * @param Config            $config    Limits and defaults.
     * @param ImageResponder    $responder Caching and HTTP headers.
     * @param RasterPlaceholder $raster    PNG/JPEG/WebP renderer.
     * @param SvgPlaceholder    $svg       SVG renderer.
     * @param TextLayout        $layout    Font fingerprint for the cache key.
     */
    public function __construct(
        private Config $config,
        private ImageResponder $responder,
        private RasterPlaceholder $raster,
        private SvgPlaceholder $svg,
        private TextLayout $layout,
    ) {
    }

    /**
     * GET /placeholder/{size}: validates the parameters and delivers the placeholder image.
     *
     * @param Request      $req  The request.
     * @param list<string> $args Route matches; [0] is the size segment, e.g. "800x600.png".
     * @throws \Tschueller\DevImages\Http\ApiException 400 for invalid parameters.
     */
    public function __invoke(Request $req, array $args): Response
    {
        $spec = PlaceholderSpec::fromRequest(rawurldecode($args[0]), $req, $this->config);

        $key = $spec->cacheKey(Formats::settingsFingerprint($this->config, $spec->format) . '|' . $this->layout->fingerprint());

        if ($spec->format === 'svg') {
            // SVG is plain text and cheap: no disk cache (avoids unbounded growth from arbitrary texts).
            return $this->responder->respond($req, $key, 'svg', fn () => $this->svg->render($spec), [], false);
        }
        return $this->responder->respond($req, $key, $spec->format, fn () => $this->raster->render($spec));
    }
}
