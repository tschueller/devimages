<?php
declare(strict_types=1);

namespace Tschueller\DevImages;

use Tschueller\DevImages\Cache\FileCache;
use Tschueller\DevImages\Cache\GenerationPipeline;
use Tschueller\DevImages\Cache\Pruner;
use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Controller\ApiController;
use Tschueller\DevImages\Controller\AvatarController;
use Tschueller\DevImages\Controller\DiagController;
use Tschueller\DevImages\Controller\DocsController;
use Tschueller\DevImages\Controller\ImageResponder;
use Tschueller\DevImages\Controller\PageController;
use Tschueller\DevImages\Controller\PhotoController;
use Tschueller\DevImages\Controller\PlaceholderController;
use Tschueller\DevImages\Guard\ConcurrencyLimiter;
use Tschueller\DevImages\Guard\RateLimiter;
use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Http\Response;
use Tschueller\DevImages\Http\Router;
use Tschueller\DevImages\Image\PhotoRenderer;
use Tschueller\DevImages\Image\RasterPlaceholder;
use Tschueller\DevImages\Image\SvgPlaceholder;
use Tschueller\DevImages\Image\TextLayout;
use Tschueller\DevImages\Library\PhotoLibrary;
use Tschueller\DevImages\Library\Selector;
use Tschueller\DevImages\Support\Environment;
use Tschueller\DevImages\Support\Logger;
use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Support\StorageException;

/** Composition root: wires services together and handles one request. */
final class App
{
    public readonly Storage $storage;
    public readonly PhotoLibrary $library;
    public readonly FileCache $cache;
    public readonly Pruner $pruner;
    private Router $router;
    private Logger $logger;
    private GenerationPipeline $pipeline;
    private Environment $environment;

    /** @param Config $config Validated configuration (defaults merged with the operator file). */
    public function __construct(public readonly Config $config)
    {
        $c = $config;
        $this->storage = new Storage($c->path('storage'));
        $this->logger = new Logger($c->get('log.use_php_error_log') ? null : $this->storage->root() . '/logs/devimg.log');
        $this->library = new PhotoLibrary($c->path('library'), $this->storage, (int) $c->get('limits.max_source_pixels'));
        // Cache and pruner always exist for the CLI (cache:stats, cache:clear); requests use them only if enabled.
        $this->cache = new FileCache($this->storage, (int) $c->get('cache.max_size_mb') * 1048576, (int) $c->get('cache.max_files'), (int) $c->get('cache.ttl_days') * 86400, $this->logger);
        $this->pruner = new Pruner($this->storage, $this->cache, (int) $c->get('cache.prune_interval_minutes') * 60, (int) $c->get('cache.prune_target_percent'), $this->logger);
        $cached = (bool) $c->get('cache.enabled');
        $protected = (bool) $c->get('protection.enabled');
        $this->pipeline = new GenerationPipeline(
            $this->storage,
            $cached ? $this->cache : null,
            $cached ? $this->pruner : null,
            RateLimiter::fromConfig($c, $this->storage),
            $protected && $c->get('protection.concurrency_enabled') ? new ConcurrencyLimiter($this->storage, (int) $c->get('protection.max_concurrent_generations')) : null,
            $protected,
            (int) $c->get('protection.lock_wait_ms'),
        );
        $this->environment = new Environment($c, $this->storage, $this->library);
        $this->router = $this->buildRouter();
    }

    /**
     * Loads the configuration and builds the application.
     *
     * @param string      $root       Project root directory.
     * @param string|null $configFile Operator config file; null uses DEVIMG_CONFIG or config/config.php.
     */
    public static function create(string $root, ?string $configFile = null): self
    {
        return new self(Config::load($root, $configFile));
    }

    /** Environment checks shared by `bin/devimg doctor` and `/_diag`. */
    public function environment(): Environment
    {
        return $this->environment;
    }

    private function buildRouter(): Router
    {
        $layout = new TextLayout($this->config->path('font'));
        $responder = new ImageResponder($this->config, $this->pipeline);
        $selector = new Selector($this->library);
        $placeholder = new PlaceholderController($this->config, $responder, new RasterPlaceholder($this->config, $layout), new SvgPlaceholder($layout), $layout);
        $avatar = new AvatarController($this->config, $responder);
        $photo = new PhotoController($this->config, $this->library, $selector, new PhotoRenderer($this->config, $this->library), $responder);
        $api = new ApiController($this->config, $this->library);
        $docs = new DocsController($this->config, $this->library);
        $diag = new DiagController($this->config, $this->environment ?? new Environment($this->config, $this->storage, $this->library));

        $pages = new PageController($this->config);

        $r = new Router();
        $r->get('#^/$#', $pages);
        $r->get('#^/(docs|credits)(/)?$#', $pages);
        $r->get('#^/placeholder/([^/]+)$#', $placeholder);
        $r->get('#^/avatar/([^/]+)$#', $avatar);
        $r->get('#^/photo/([^/]+)$#', $photo);
        $r->get('#^/api/meta$#', $api->meta(...));
        $r->get('#^/api/photos$#', $api->photos(...));
        $r->get('#^/llms\.txt$#', $docs->llms(...));
        $r->get('#^/_diag$#', $diag);
        return $r;
    }

    /** Handles the current PHP request and sends the response. */
    public function run(): void
    {
        // Waiting for a generation slot counts towards PHP's limit on some platforms (Windows), so it is added.
        $wait = $this->config->get('protection.enabled') ? (int) ceil($this->config->get('protection.lock_wait_ms') / 1000) : 0;
        @set_time_limit((int) $this->config->get('limits.time_limit') + $wait);
        set_error_handler(self::handleError(...));

        $request = Request::fromGlobals();
        $this->handle($request)->send($request->method === 'HEAD');
    }

    /**
     * PHP error handler used while serving a request.
     *
     * Warnings and notices become exceptions, so a failing GD or file call ends in a controlled 500 instead of a
     * broken image. Deprecations are left to PHP's own error log: they announce future changes (e.g. PHP 8.5
     * deprecating functions this code may still meet in extensions) and must not turn working requests into
     * errors. Errors silenced with @ or excluded by error_reporting are ignored as usual.
     *
     * @param int    $no   Error level (E_* constant).
     * @param string $msg  Error message.
     * @param string $file File where the error occurred.
     * @param int    $line Line where the error occurred.
     * @return bool False to let PHP handle the error itself (log it according to its settings).
     * @throws \ErrorException For all reported errors except deprecations.
     */
    public static function handleError(int $no, string $msg, string $file, int $line): bool
    {
        if (!(error_reporting() & $no) || $no === E_DEPRECATED || $no === E_USER_DEPRECATED) {
            return false;
        }
        throw new \ErrorException($msg, 0, $no, $file, $line);
    }

    /**
     * Turns a request into a response. Never throws: invalid input becomes a JSON error, unexpected failures
     * become a generic 500 with a reference ID that is also written to the log file.
     *
     * @param Request $request The incoming request.
     */
    public function handle(Request $request): Response
    {
        try {
            if (strlen($request->uri) > (int) $this->config->get('limits.max_url_length')) {
                throw new ApiException(414, 'uri_too_long', 'The request URL is too long.', 'Shorten the URL, for example by shortening text or seed.');
            }
            $response = $this->router->dispatch($request);
        } catch (ApiException $e) {
            $response = Response::error($e);
        } catch (StorageException $e) {
            // Fail closed: without its files the protection cannot work, so nothing is generated.
            $this->logger->log('error', 'Storage unavailable: ' . $e->getMessage() . ' uri=' . substr($request->uri, 0, 200));
            $response = Response::error(new ApiException(503, 'service_unavailable', 'The service cannot generate new images at the moment.', 'Try again later or contact the operator.', ['Retry-After' => '60']));
        } catch (\Throwable $e) {
            $id = bin2hex(random_bytes(4));
            $this->logger->log('error', "[$id] " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ' uri=' . substr($request->uri, 0, 200));
            $response = Response::error(new ApiException(500, 'internal_error', "Internal error (reference $id).", 'Try again later or contact the operator.'));
        }
        $response->with('X-Content-Type-Options', 'nosniff');
        if ($response->status >= 400 && $this->config->get('http.allow_cross_origin')) {
            $response->with('Access-Control-Allow-Origin', '*');
        }
        return $response;
    }
}
