<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Controller;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Http\Response;
use Tschueller\DevImages\Image\AvatarSpec;
use Tschueller\DevImages\Library\PhotoLibrary;

/** JSON endpoints: GET /api/meta, GET /api/photos */
final class ApiController
{
    public const VERSION = '1.2.0';

    /**
     * @param Config       $config  Limits and defaults to publish.
     * @param PhotoLibrary $library Photos and categories to list.
     */
    public function __construct(private Config $config, private PhotoLibrary $library)
    {
    }

    /**
     * Limits, defaults, formats and categories: single source of truth for UI, docs and agents.
     *
     * @param Request      $req  The request (unused; part of the route handler signature).
     * @param list<string> $args Route matches (none).
     */
    public function meta(Request $req, array $args): Response
    {
        $c = $this->config;
        $categories = [];
        foreach ($this->library->categories() as $slug => $cat) {
            $categories[] = ['slug' => $slug] + $cat;
        }
        return $this->json([
            'name' => 'DevImages',
            'version' => self::VERSION,
            'limits' => [
                'min_size' => $c->get('limits.min_size'),
                'max_size' => $c->get('limits.max_size'),
                'step' => 10,
                'max_pixels' => $c->get('limits.max_pixels'),
                'max_text_length' => $c->get('limits.max_text_length'),
                'max_text_lines' => $c->get('limits.max_text_lines'),
                'max_url_length' => $c->get('limits.max_url_length'),
            ],
            'placeholder' => [
                'path' => '/placeholder/{width}x{height}[.{format}]',
                'formats' => ['png', 'jpg', 'webp', 'svg'],
                'default_format' => $c->get('defaults.placeholder_format'),
                'default_bg' => $c->get('defaults.placeholder_bg'),
                'default_fg' => 'auto',
            ],
            'avatar' => AvatarSpec::limits($c) + [
                'path' => '/avatar/{size}[.{format}]',
                'step' => 1,
                'formats' => AvatarSpec::FORMATS,
                'default_format' => AvatarSpec::FORMATS[0],
                'shapes' => AvatarSpec::SHAPES,
                'default_shape' => AvatarSpec::SHAPES[0],
                'default_bg' => 'auto',
                'default_fg' => 'auto',
                'weights' => AvatarSpec::WEIGHTS,
                'default_weight' => AvatarSpec::DEFAULT_WEIGHT,
                'default_fontsize' => AvatarSpec::DEFAULT_FONT_SIZE,
                'min_fontsize' => AvatarSpec::MIN_FONT_SIZE,
                'max_fontsize' => AvatarSpec::MAX_FONT_SIZE,
                'max_initials' => 2,
                'max_seed_length' => 100,
            ],
            'photo' => [
                'path' => '/photo/{width}x{height}[.{format}]',
                'formats' => ['jpg', 'webp', 'png'],
                'default_format' => $c->get('defaults.photo_format'),
                'count' => count($this->library->all()),
            ],
            'categories' => $categories,
            'cache' => ['http_max_age' => $c->get('cache.http_max_age')],
            'links' => ['imprint' => $c->get('site.imprint_url'), 'privacy' => $c->get('site.privacy_url')],
        ]);
    }

    /**
     * Lists the photos with license information, optionally filtered by ?category=.
     *
     * @param Request      $req  The request.
     * @param list<string> $args Route matches (none).
     * @throws \Tschueller\DevImages\Http\ApiException 400 for an unknown or invalid category.
     */
    public function photos(Request $req, array $args): Response
    {
        $filter = $req->param('category');
        if ($filter !== null && !isset($this->library->categories()[$filter])) {
            throw new ApiException(400, 'unknown_category', "Unknown category '$filter'.", 'See /api/meta for categories.');
        }
        $list = [];
        foreach ($this->library->all() as $p) {
            if ($filter === null || in_array($filter, $p->categories, true)) {
                $list[] = $p->toPublic();
            }
        }
        return $this->json(['count' => count($list), 'photos' => $list]);
    }

    private function json(array $data): Response
    {
        $r = Response::json($data)->with('Cache-Control', 'no-cache')->with('X-Content-Type-Options', 'nosniff');
        if ($this->config->get('http.allow_cross_origin')) {
            $r->with('Access-Control-Allow-Origin', '*');
        }
        return $r;
    }
}
