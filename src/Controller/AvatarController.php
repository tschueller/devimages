<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Controller;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Http\Response;
use Tschueller\DevImages\Image\AvatarRenderer;
use Tschueller\DevImages\Image\AvatarSpec;
use Tschueller\DevImages\Image\Formats;
use Tschueller\DevImages\Image\TextLayout;

/** GET /avatar/{size}[.format] with optional initials, shape, typography, seed and colours. */
final class AvatarController
{
    /**
     * @param Config         $config    Operator limits and encoder settings.
     * @param ImageResponder $responder Shared cache, resource protection and HTTP headers.
     */
    public function __construct(
        private Config $config,
        private ImageResponder $responder,
    ) {
    }

    /**
     * Validates and serves a cacheable avatar in any supported format.
     * @param Request      $req  Incoming request.
     * @param list<string> $args Route matches, starting with the side and optional extension.
     * @throws \Tschueller\DevImages\Http\ApiException HTTP 400 for invalid parameters.
     */
    public function __invoke(Request $req, array $args): Response
    {
        $spec = AvatarSpec::fromRequest(rawurldecode($args[0]), $req, $this->config);
        $face = AvatarSpec::WEIGHTS[$spec->weight];
        $layout = new TextLayout($this->config->root() . "/resources/fonts/NotoSans-$face.ttf");
        $renderer = new AvatarRenderer($this->config, $layout);
        // SVG contains outlines from the font file. Letters it lacks use estimated metrics if FreeType is missing.
        $metrics = $layout->fingerprint() . (function_exists('imagettfbbox') ? '' : '|estimated');
        $key = $spec->cacheKey(Formats::settingsFingerprint($this->config, $spec->format) . '|' . $metrics);
        return $this->responder->respond($req, $key, $spec->format, fn () => $renderer->render($spec));
    }
}
