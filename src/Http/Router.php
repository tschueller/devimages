<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Http;

/** Tiny regex router: first matching route wins. Only GET/HEAD are supported. */
final class Router
{
    /** @var list<array{0: string, 1: callable}> */
    private array $routes = [];

    /**
     * Registers a route for GET (and HEAD).
     *
     * @param string   $pattern Regular expression matched against the URL path.
     * @param callable $handler Called as handler(Request, list<string> captured groups): Response.
     */
    public function get(string $pattern, callable $handler): void
    {
        $this->routes[] = [$pattern, $handler];
    }

    /**
     * Calls the first route whose pattern matches the path.
     *
     * @param Request $request The request to route.
     * @throws ApiException 405 for methods other than GET/HEAD, 404 if no route matches.
     */
    public function dispatch(Request $request): Response
    {
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            throw new ApiException(405, 'method_not_allowed', 'Only GET and HEAD are supported.', '', ['Allow' => 'GET, HEAD']);
        }
        foreach ($this->routes as [$pattern, $handler]) {
            if (preg_match($pattern, $request->path, $m) === 1) {
                return $handler($request, array_slice($m, 1));
            }
        }
        throw new ApiException(404, 'not_found', 'Unknown path.', 'See /docs for the available endpoints.');
    }
}
