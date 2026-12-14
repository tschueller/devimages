<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Controller;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\ApiException;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Http\Response;
use Tschueller\DevImages\Support\Environment;

/** GET /_diag?token=... – hosting capability report; disabled unless diagnostics.token is configured. */
final class DiagController
{
    /**
     * @param Config      $config Holds diagnostics.token.
     * @param Environment $env    The checks to run.
     */
    public function __construct(private Config $config, private Environment $env)
    {
    }

    /**
     * Runs the environment checks and returns them as JSON. Answers 404 (like an unknown route) when no token is
     * configured or the given token does not match, so the endpoint cannot be discovered.
     *
     * @param Request      $req  The request; the token is read from ?token=.
     * @param list<string> $args Route matches (none).
     */
    public function __invoke(Request $req, array $args): Response
    {
        $token = (string) $this->config->get('diagnostics.token');
        $given = $req->query['token'] ?? ''; // not param(): an array must not answer differently (400)
        // Exactly the answer of an unknown path (see Router), so the endpoint cannot be probed.
        if ($token === '' || !is_string($given) || !hash_equals($token, $given)) {
            throw new ApiException(404, 'not_found', 'Unknown path.', 'See /docs for the available endpoints.');
        }
        return Response::json(['checks' => $this->env->checks()])->with('Cache-Control', 'no-store');
    }
}
