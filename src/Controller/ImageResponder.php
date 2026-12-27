<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Controller;

use Tschueller\DevImages\Cache\GenerationPipeline;
use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Http\Response;
use Tschueller\DevImages\Image\Formats;

/** Turns a cache key + generator into an HTTP response with correct validators and cache headers. */
final class ImageResponder
{
    /**
     * @param Config             $config   HTTP cache settings.
     * @param GenerationPipeline $pipeline Cache-or-generate with resource protection.
     */
    public function __construct(private Config $config, private GenerationPipeline $pipeline)
    {
    }

    /**
     * Standard headers for every deterministic image (also used for 304).
     *
     * @param string $key Cache key; also used as ETag.
     * @return array<string, string>
     */
    public function commonHeaders(string $key): array
    {
        $h = [
            'ETag' => '"' . substr($key, 0, 32) . '"',
            'Cache-Control' => 'public, max-age=' . (int) $this->config->get('cache.http_max_age'),
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($this->config->get('http.allow_cross_origin')) {
            $h['Access-Control-Allow-Origin'] = '*';
            $h['Cross-Origin-Resource-Policy'] = 'cross-origin';
        }
        return $h;
    }

    /**
     * Answers an image request: 304 if the ETag matches, otherwise the cached file or a freshly generated image.
     *
     * @param Request               $req          The request (If-None-Match, client address).
     * @param string                $key          Cache key of the image.
     * @param string                $format       Output format (png, jpg, webp, svg).
     * @param callable(): string    $generate     Produces the encoded image; called on a cache miss only.
     * @param array<string, string> $extraHeaders Additional response headers.
     * @param bool                  $diskCache    False for SVG placeholders: generated on every request, never stored.
     * @throws \Tschueller\DevImages\Http\ApiException 429/503 from the resource protection.
     * @throws \Tschueller\DevImages\Support\StorageException If the protection cannot use its files.
     */
    public function respond(Request $req, string $key, string $format, callable $generate, array $extraHeaders = [], bool $diskCache = true): Response
    {
        $headers = $this->commonHeaders($key) + $extraHeaders;

        // Conditional request: answer without touching the cache or the generator.
        if ($this->matchesEtag($req->header('If-None-Match'), $headers['ETag'])) {
            return Response::notModified()->withAll($headers);
        }

        $mime = Formats::MIME[$format];
        if (!$diskCache) {
            $res = Response::bytes($this->pipeline->generateUncached($generate, ClientIp::resolve($req, (array) $this->config->get('protection.trusted_proxies'))), $mime)->withAll($headers);
            $res->with('X-DevImg-Cache', 'NONE');
        } else {
            $r = $this->pipeline->fetch($key, $format, $generate, ClientIp::resolve($req, (array) $this->config->get('protection.trusted_proxies')));
            $res = $r['handle'] !== null ? Response::stream($r['handle'], $r['size'], $mime) : Response::bytes((string) $r['bytes'], $mime);
            $state = !$this->config->get('cache.enabled') ? 'NONE' : ($r['hit'] ? 'HIT' : 'MISS');
            $res->withAll($headers)->with('X-DevImg-Cache', $state);
        }
        if ($format === 'svg') {
            // Safe even when opened directly as a document: no scripts, no external loads.
            $res->with('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }
        return $res->with('Content-Disposition', 'inline');
    }

    private function matchesEtag(?string $header, string $etag): bool
    {
        if ($header === null || $header === '') {
            return false;
        }
        if (trim($header) === '*') {
            return true;
        }
        foreach (explode(',', $header) as $candidate) {
            $c = trim($candidate);
            if (str_starts_with($c, 'W/')) {
                $c = substr($c, 2);
            }
            if ($c === $etag) {
                return true;
            }
        }
        return false;
    }
}
