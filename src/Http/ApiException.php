<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Http;

/** An error that is safe to show to the client (status, stable code, message, hint). */
final class ApiException extends \RuntimeException
{
    /**
     * @param int                   $status    HTTP status code.
     * @param string                $errorCode Stable machine-readable code, e.g. "invalid_size".
     * @param string                $message   Human-readable message.
     * @param string                $hint      How to fix the request; may be empty.
     * @param array<string, string> $headers   Additional response headers, e.g. Retry-After.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly string $hint = '',
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}
