<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Http;

/** Immutable HTTP request: the parts of the PHP superglobals the application uses. */
final class Request
{
    /**
     * @param string                $method     Upper-case HTTP method.
     * @param string                $path       URL path without query string, e.g. "/placeholder/800x600.png".
     * @param array<string, mixed>  $query      Parsed query string.
     * @param string                $uri        Raw request URI including the query string.
     * @param array<string, string> $headers    Request headers with lower-case names.
     * @param string                $remoteAddr Address of the connecting peer (REMOTE_ADDR).
     * @param string                $host       Host header.
     * @param bool                  $https      Whether the request came in over HTTPS.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly string $uri,
        public readonly array $headers = [],
        public readonly string $remoteAddr = '',
        public readonly string $host = '',
        public readonly bool $https = false,
    ) {
    }

    /** Builds the request from $_SERVER and $_GET. */
    public static function fromGlobals(): self
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_') && is_string($v)) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            }
        }
        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path === '' ? '/' : $path,
            $_GET,
            $uri,
            $headers,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            (string) ($_SERVER['HTTP_HOST'] ?? ''),
            !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        );
    }

    /**
     * Returns a request header, or null if absent.
     *
     * @param string $name Header name, case-insensitive.
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Returns a scalar query parameter, null if absent; arrays are rejected as invalid.
     *
     * @param string $name Parameter name.
     * @throws ApiException 400 if the parameter was given as an array (e.g. text[]=x).
     */
    public function param(string $name): ?string
    {
        if (!array_key_exists($name, $this->query)) {
            return null;
        }
        $v = $this->query[$name];
        if (!is_string($v)) {
            throw new ApiException(400, 'invalid_parameter', "Parameter '$name' must be a single value.");
        }
        return $v;
    }
}
