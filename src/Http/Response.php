<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Http;

/**
 * HTTP response with either a string body or an open file stream. Created through the static factories, sent once
 * with send().
 */
final class Response
{
    /** @param array<string, string> $headers */
    private function __construct(
        public int $status,
        public array $headers = [],
        public ?string $body = null,
        /** @var resource|null open file handle; streamed on send() and closed afterwards */
        public $stream = null,
    ) {
    }

    /**
     * Response that streams an open file (cache hits) instead of loading it into memory.
     *
     * @param resource $handle      Readable stream holding exactly $length bytes; closed after sending.
     * @param int      $length      Content length in bytes.
     * @param string   $contentType MIME type.
     * @param int      $status      HTTP status code.
     */
    public static function stream($handle, int $length, string $contentType, int $status = 200): self
    {
        return new self($status, ['Content-Type' => $contentType, 'Content-Length' => (string) $length], null, $handle);
    }

    /**
     * Response with a string body.
     *
     * @param string $body        Response body.
     * @param string $contentType MIME type.
     * @param int    $status      HTTP status code.
     */
    public static function bytes(string $body, string $contentType, int $status = 200): self
    {
        return new self($status, ['Content-Type' => $contentType, 'Content-Length' => (string) strlen($body)], $body);
    }

    /**
     * Pretty-printed JSON response (UTF-8, unescaped slashes).
     *
     * @param array<mixed> $data   Data to encode.
     * @param int          $status HTTP status code.
     */
    public static function json(array $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        return self::bytes($body, 'application/json; charset=utf-8', $status);
    }

    /**
     * Plain-text response with status 200.
     *
     * @param string $body        Response body.
     * @param string $contentType MIME type, plain text by default.
     */
    public static function text(string $body, string $contentType = 'text/plain; charset=utf-8'): self
    {
        return self::bytes($body, $contentType);
    }

    /**
     * Redirect without body.
     *
     * @param string $location Target URL.
     * @param int    $status   Redirect status code.
     */
    public static function redirect(string $location, int $status = 302): self
    {
        return new self($status, ['Location' => $location, 'Content-Length' => '0']);
    }

    /** 304 Not Modified, for a matching If-None-Match; the caller adds the validators. */
    public static function notModified(): self
    {
        return new self(304);
    }

    /**
     * JSON error response {"error": {status, code, message, hint}}, never cached.
     *
     * @param ApiException $e The error to report; its extra headers are copied.
     */
    public static function error(ApiException $e): self
    {
        $r = self::json(['error' => [
            'status'  => $e->status,
            'code'    => $e->errorCode,
            'message' => $e->getMessage(),
            'hint'    => $e->hint,
        ]], $e->status);
        $r->headers['Cache-Control'] = 'no-store';
        foreach ($e->headers as $k => $v) {
            $r->headers[$k] = $v;
        }
        return $r;
    }

    /**
     * Sets a header (replacing an existing one) and returns the response for chaining.
     *
     * @param string $name  Header name.
     * @param string $value Header value.
     */
    public function with(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /**
     * Sets several headers (replacing existing ones) and returns the response for chaining.
     *
     * @param array<string, string> $headers Header names and values.
     */
    public function withAll(array $headers): self
    {
        foreach ($headers as $k => $v) {
            $this->headers[$k] = $v;
        }
        return $this;
    }

    /**
     * Sends status, headers and body to the client; the stream is sent in 64 KB chunks and closed afterwards.
     *
     * @param bool $headOnly True for HEAD requests: headers only, the body is not read.
     */
    public function send(bool $headOnly = false): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) {
            header($k . ': ' . $v);
        }
        if ($headOnly || $this->status === 304) {
            $this->close();
            return;
        }
        if ($this->body !== null) {
            echo $this->body;
        }
        if ($this->stream !== null) {
            while (!feof($this->stream)) {
                $chunk = fread($this->stream, 65536);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
            }
            $this->close();
        }
    }

    /** Releases the stream of a response that is not sent (HEAD, 304) or has been sent. */
    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }
}
