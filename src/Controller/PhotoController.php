<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Controller;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Http\Response;
use Tschueller\DevImages\Image\Formats;
use Tschueller\DevImages\Image\PhotoRenderer;
use Tschueller\DevImages\Image\SizeSpec;
use Tschueller\DevImages\Library\PhotoLibrary;
use Tschueller\DevImages\Library\Selector;

/** GET /photo/{W}x{H}[.fmt]?id=|seed=|category= */
final class PhotoController
{
    /**
     * @param Config         $config    Size limits and default format.
     * @param PhotoLibrary   $library   Available photos.
     * @param Selector       $selector  Chooses a photo by seed or at random.
     * @param PhotoRenderer  $renderer  Crops, scales and encodes.
     * @param ImageResponder $responder Caching and HTTP headers.
     */
    public function __construct(
        private Config $config,
        private PhotoLibrary $library,
        private Selector $selector,
        private PhotoRenderer $renderer,
        private ImageResponder $responder,
    ) {
    }

    /**
     * GET /photo/{size}: with ?id= a specific photo, with ?seed= a photo chosen by the seed (same seed, same photo),
     * without both a 302 redirect to a random photo's ?id= URL.
     *
     * @param Request      $req  The request.
     * @param list<string> $args Route matches; [0] is the size segment, e.g. "800x600.jpg".
     * @throws \Tschueller\DevImages\Http\ApiException 400 for invalid parameters, 404 for unknown photos.
     */
    public function __invoke(Request $req, array $args): Response
    {
        $size = SizeSpec::parse(rawurldecode($args[0]), $this->config);
        $format = Formats::normalize($size->ext, (string) $this->config->get('defaults.photo_format'), ['jpg', 'webp', 'png']);

        $id = $req->param('id');
        $seed = $req->param('seed');
        $categories = $this->parseCategories($req->param('category'));

        if ($id !== null && ($seed !== null || $categories !== [])) {
            throw new ApiException(400, 'conflicting_parameters', "'id' cannot be combined with 'seed' or 'category'.", 'Use id alone to select one specific image.');
        }

        if ($id !== null) {
            if (preg_match(PhotoLibrary::ID_PATTERN, $id) !== 1 || ($photo = $this->library->get($id)) === null) {
                throw new ApiException(404, 'unknown_image', 'Unknown image id.', 'List the available ids with GET /api/photos.');
            }
        } else {
            if ($seed !== null && ($seed === '' || mb_strlen($seed) > 100 || !mb_check_encoding($seed, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $seed) === 1)) {
                throw new ApiException(400, 'invalid_seed', 'The seed must be 1-100 printable characters.');
            }
            $candidates = $this->selector->candidates($categories);
            if ($seed === null) {
                // Random: redirect to the canonical, reproducible URL. The redirect itself is never cached.
                $chosen = $this->selector->random($candidates);
                $loc = '/photo/' . $size->width . 'x' . $size->height . '.' . $format . '?id=' . $chosen->id;
                return Response::redirect($loc, 302)->withAll([
                    'Cache-Control' => 'no-store',
                    'X-DevImg-Id' => $chosen->id,
                ] + $this->corsHeaders());
            }
            $photo = $this->selector->bySeed($candidates, $seed, $categories);
        }

        $g = PhotoRenderer::geometry($photo->width, $photo->height, $size->width, $size->height);
        $key = hash('sha256', implode('|', [
            'photo', PhotoRenderer::RENDER_VERSION, $photo->id, $photo->mtime, $photo->size,
            $size->width, $size->height, $format, Formats::settingsFingerprint($this->config, $format),
        ]));
        $extra = [
            'X-DevImg-Id' => $photo->id,
            'X-DevImg-Size' => $g['outW'] . 'x' . $g['outH'],
        ];
        if ($g['outW'] !== $size->width || $g['outH'] !== $size->height) {
            $extra['X-DevImg-Requested'] = $size->width . 'x' . $size->height;
        }
        return $this->responder->respond(
            $req,
            $key,
            $format,
            fn () => $this->renderer->render($photo, $size->width, $size->height, $format),
            $extra,
        );
    }

    /** @return list<string> */
    private function parseCategories(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $list = array_values(array_unique(array_map('trim', explode(',', strtolower($raw)))));
        if (count($list) > 10) {
            throw new ApiException(400, 'unknown_category', 'Too many categories (max 10).');
        }
        foreach ($list as $c) {
            if (preg_match(PhotoLibrary::SLUG_PATTERN, $c) !== 1) {
                throw new ApiException(400, 'unknown_category', 'Invalid category name.', 'Categories are lower-case slugs such as "nature". See /api/meta.');
            }
        }
        return $list;
    }

    /** @return array<string, string> */
    private function corsHeaders(): array
    {
        return $this->config->get('http.allow_cross_origin')
            ? ['Access-Control-Allow-Origin' => '*', 'Cross-Origin-Resource-Policy' => 'cross-origin']
            : [];
    }
}
