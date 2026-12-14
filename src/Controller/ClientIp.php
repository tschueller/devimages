<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Controller;

use Tschueller\DevImages\Http\Request;

/** Determines the client address; X-Forwarded-For is honoured only from configured trusted proxies. */
final class ClientIp
{
    /**
     * Returns the client address: REMOTE_ADDR, or the last untrusted address from X-Forwarded-For when the request
     * comes from a trusted proxy.
     *
     * @param Request      $req            The request.
     * @param list<string> $trustedProxies Proxy addresses whose X-Forwarded-For header is trusted.
     */
    public static function resolve(Request $req, array $trustedProxies): string
    {
        $ip = $req->remoteAddr;
        if ($ip === '' || !in_array($ip, $trustedProxies, true)) {
            return $ip === '' ? '0.0.0.0' : $ip;
        }
        $xff = $req->header('X-Forwarded-For');
        if ($xff === null) {
            return $ip;
        }
        // Walk from the right: the first address that is not a trusted proxy is the client.
        $parts = array_reverse(array_map('trim', explode(',', $xff)));
        foreach ($parts as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false && !in_array($candidate, $trustedProxies, true)) {
                return $candidate;
            }
        }
        return $ip;
    }
}
