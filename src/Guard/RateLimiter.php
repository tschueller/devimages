<?php
/** Token buckets that limit how many new images can be generated. */
declare(strict_types=1);

namespace Tschueller\DevImages\Guard;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Support\StorageException;

/**
 * File-based token buckets: one per client and one for all clients, separately for raster and SVG images. A bucket
 * holds at most "burst" tokens (the number of images possible at once) and refills continuously at "perMinute".
 * Only image generations take tokens.
 */
final class RateLimiter
{
    private const MIN_IDLE_SECONDS = 60;

    private ?string $salt = null;

    /**
     * @param Storage                                $storage   Runtime directories (ratelimit/, state/).
     * @param array{burst: int, perMinute: int}|null $client    Raster budget per client; null = no client limit.
     * @param array{burst: int, perMinute: int}|null $global    Raster budget of all clients; null = no global limit.
     * @param int|null                               $svgFactor SVG budgets are the raster budgets times this factor;
     *                                                          null = SVG is not limited.
     */
    public function __construct(
        private Storage $storage,
        private ?array $client,
        private ?array $global,
        private ?int $svgFactor,
    ) {
    }

    /**
     * Builds the limiter described by the "protection" section, or null if no limit is active at all.
     *
     * @param Config  $config  Operator settings.
     * @param Storage $storage Runtime directories.
     */
    public static function fromConfig(Config $config, Storage $storage): ?self
    {
        if (!$config->get('protection.enabled')) {
            return null;
        }
        $client = $config->get('protection.client_limit_enabled')
            ? ['burst' => (int) $config->get('protection.client_burst'), 'perMinute' => (int) $config->get('protection.rate_limit_per_minute')]
            : null;
        $global = $config->get('protection.global_limit_enabled')
            ? ['burst' => (int) $config->get('protection.global_burst'), 'perMinute' => (int) $config->get('protection.global_limit_per_minute')]
            : null;
        if ($client === null && $global === null) {
            return null;
        }
        $factor = $config->get('protection.svg_limit_enabled') ? (int) $config->get('protection.svg_limit_factor') : null;
        return new self($storage, $client, $global, $factor);
    }

    /**
     * Whether generations of this kind are limited.
     *
     * @param bool $svg True for SVG, false for raster images.
     */
    public function limits(bool $svg): bool
    {
        return !$svg || $this->svgFactor !== null;
    }

    /**
     * Checks every budget that applies to one generation. With $consume, one token is taken from each of them, from
     * all or from none; without it nothing is written.
     *
     * @param string $clientIp Client address.
     * @param bool   $svg      True for the SVG budgets.
     * @param bool   $consume  True when the generation is about to start.
     * @return array{global: bool, wait: int}|null Null if allowed, otherwise which budget is used up and the number of
     *                                             seconds until it has a token again.
     * @throws StorageException If a bucket cannot be read or written.
     */
    public function take(string $clientIp, bool $svg, bool $consume): ?array
    {
        if (!$this->limits($svg)) {
            return null;
        }
        $factor = $svg ? (int) $this->svgFactor : 1;
        $prefix = $svg ? 's-' : '';
        $buckets = [];
        // Always client before global: a fixed order of the file locks rules out deadlocks.
        if ($this->client !== null) {
            $buckets[] = [$prefix . self::clientBucket($clientIp, $this->salt()), $this->client, false];
        }
        if ($this->global !== null) {
            $buckets[] = [$prefix . 'global', $this->global, true];
        }

        $dir = $this->storage->dir('ratelimit');
        $handles = [];
        $updates = [];
        try {
            $now = microtime(true);
            foreach ($buckets as [$name, $budget, $isGlobal]) {
                if (!$consume && !is_file("$dir/$name")) {
                    continue; // a bucket that does not exist is full
                }
                $fh = @fopen("$dir/$name", $consume ? 'c+' : 'r');
                if ($fh === false) {
                    throw new StorageException('Cannot open a rate limit bucket');
                }
                $handles[] = $fh;
                flock($fh, LOCK_EX); // where flock is unsupported the counting is only approximate
                $burst = $budget['burst'] * $factor;
                $rate = $budget['perMinute'] * $factor;
                $tokens = (float) $burst;
                if (preg_match('/^([\d.]+)\|([\d.]+)$/', (string) stream_get_contents($fh), $m) === 1) {
                    // The stored time is rounded and may lie slightly after $now (also after a clock correction);
                    // a negative elapsed time would take away a part of a token and reject the last one.
                    $elapsed = max(0.0, $now - (float) $m[2]);
                    $tokens = min((float) $burst, (float) $m[1] + $elapsed * $rate / 60);
                }
                if ($tokens < 1) {
                    return ['global' => $isGlobal, 'wait' => (int) max(1, ceil((1 - $tokens) * 60 / $rate))];
                }
                $updates[] = [$fh, sprintf('%.3f|%.3f', $tokens - 1, $now)];
            }
            if ($consume) {
                foreach ($updates as [$fh, $state]) {
                    ftruncate($fh, 0);
                    rewind($fh);
                    if (@fwrite($fh, $state) !== strlen($state)) {
                        throw new StorageException('Cannot write a rate limit bucket');
                    }
                }
            }
            return null;
        } finally {
            foreach ($handles as $fh) {
                flock($fh, LOCK_UN);
                fclose($fh);
            }
        }
    }

    /** Seconds after which an unused client bucket is full again, so deleting it changes nothing. */
    public function idleSeconds(): int
    {
        if ($this->client === null) {
            return self::MIN_IDLE_SECONDS;
        }
        // The SVG budgets scale burst and rate alike, so they refill in the same time.
        return max(self::MIN_IDLE_SECONDS, (int) ceil($this->client['burst'] * 60 / $this->client['perMinute']));
    }

    /** Deletes idle client buckets if the last cleanup is at least idleSeconds() ago. */
    public function cleanUpIfDue(): void
    {
        $stamp = $this->storage->dir('state') . '/last-ratelimit-prune';
        $last = @filemtime($stamp);
        if ($last !== false && time() - $last < $this->idleSeconds()) {
            return;
        }
        @touch($stamp);
        self::removeClientBuckets($this->storage, $this->idleSeconds());
    }

    /**
     * Deletes client buckets that have not been used for a while. The two global buckets are not client data and stay.
     *
     * @param Storage $storage     Runtime directories.
     * @param int     $idleSeconds Minimum age; 0 removes all client buckets.
     */
    public static function removeClientBuckets(Storage $storage, int $idleSeconds): void
    {
        $dir = $storage->dir('ratelimit');
        foreach (@scandir($dir) ?: [] as $name) {
            if (str_starts_with($name, 'c-') || str_starts_with($name, 's-c-')) {
                $mtime = @filemtime("$dir/$name");
                if ($mtime !== false && time() - $mtime >= $idleSeconds) {
                    @unlink("$dir/$name");
                }
            }
        }
    }

    /**
     * Bucket name for a client address: a keyed hash, so that no address can be recovered from a file name without
     * the salt of this installation. IPv6 addresses are grouped by /64, except IPv4 addresses written in IPv6
     * notation ("::ffff:a.b.c.d"), which count like the IPv4 address itself.
     *
     * @param string $ip   Client address (IPv4 or IPv6).
     * @param string $salt Secret of this installation.
     */
    public static function clientBucket(string $ip, string $salt): string
    {
        if (str_contains($ip, ':')) {
            $packed = @inet_pton($ip);
            if ($packed !== false && strlen($packed) === 16) {
                $mapped = str_starts_with($packed, str_repeat("\x00", 10) . "\xff\xff");
                $ip = $mapped ? (string) inet_ntop(substr($packed, 12)) : bin2hex(substr($packed, 0, 8));
            }
        }
        return 'c-' . substr(hash_hmac('sha256', $ip, $salt), 0, 24);
    }

    /** Random secret of this installation, created on first use in state/ratelimit-salt. */
    private function salt(): string
    {
        if ($this->salt !== null) {
            return $this->salt;
        }
        $fh = @fopen($this->storage->dir('state') . '/ratelimit-salt', 'c+');
        if ($fh === false) {
            throw new StorageException('Cannot open the rate limit salt');
        }
        try {
            // Locked, so that parallel first requests of a new installation agree on one salt.
            flock($fh, LOCK_EX);
            $salt = (string) stream_get_contents($fh);
            if ($salt === '') {
                $salt = bin2hex(random_bytes(16));
                if (@fwrite($fh, $salt) !== strlen($salt)) {
                    throw new StorageException('Cannot write the rate limit salt');
                }
            }
            return $this->salt = $salt;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
