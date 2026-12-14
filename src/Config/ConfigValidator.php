<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Config;

/**
 * Merges operator values over defaults and validates each of them.
 * Invalid values never break the service: the default is used and a warning is recorded.
 */
final class ConfigValidator
{
    /** Hard ceilings protect the host even if an operator sets absurd values. */
    private const RULES = [
        'limits.min_size'          => ['step10', 10, 2000],
        'limits.max_size'          => ['step10', 10, 4000],
        'limits.max_pixels'        => ['int', 100, 16000000],
        'limits.max_text_length'   => ['int', 1, 1000],
        'limits.max_text_lines'    => ['int', 1, 50],
        'limits.max_url_length'    => ['int', 256, 8000],
        'limits.max_source_pixels' => ['int', 10000, 40000000],
        'limits.time_limit'        => ['int', 1, 120],
        'defaults.placeholder_bg'     => ['hex'],
        'defaults.placeholder_format' => ['enum', ['png', 'jpg', 'webp', 'svg']],
        'defaults.photo_format'       => ['enum', ['jpg', 'webp', 'png']],
        'defaults.jpeg_quality'       => ['int', 30, 100],
        'defaults.webp_quality'       => ['int', 30, 100],
        'defaults.png_compression'    => ['int', 0, 9],
        'cache.enabled'                => ['bool'],
        'cache.max_size_mb'            => ['int', 1, 100000],
        'cache.max_files'              => ['int', 1, 1000000],
        'cache.prune_target_percent'   => ['int', 10, 95],
        'cache.ttl_days'               => ['int', 1, 3650],
        'cache.prune_interval_minutes' => ['int', 1, 10080],
        'cache.http_max_age'           => ['int', 0, 31536000],
        'protection.enabled'                    => ['bool'],
        'protection.client_limit_enabled'       => ['bool'],
        'protection.client_burst'               => ['int', 1, 1000000],
        'protection.rate_limit_per_minute'      => ['int', 1, 100000],
        'protection.global_limit_enabled'       => ['bool'],
        'protection.global_burst'               => ['int', 1, 10000000],
        'protection.global_limit_per_minute'    => ['int', 1, 1000000],
        'protection.svg_limit_enabled'          => ['bool'],
        'protection.svg_limit_factor'           => ['int', 1, 100],
        'protection.concurrency_enabled'        => ['bool'],
        'protection.max_concurrent_generations' => ['int', 1, 32],
        'protection.lock_wait_ms'               => ['int', 100, 120000],
        'protection.trusted_proxies'            => ['iplist'],
        'http.allow_cross_origin' => ['bool'],
        'site.repository_url'     => ['link'],
        'site.base_url'           => ['url'],
        'site.imprint_url'        => ['link'],
        'site.privacy_url'        => ['link'],
        'site.disclaimer_notice'  => ['text'],
        'site.disclaimer_url'     => ['link'],
        'diagnostics.token'       => ['token'],
        'log.use_php_error_log'   => ['bool'],
        'paths.library' => ['path'],
        'paths.storage' => ['path'],
        'paths.font'    => ['path'],
    ];

    /**
     * Merges the operator override into the defaults and validates every value. Unknown keys and invalid values
     * are dropped with a warning (values outside the allowed range are not capped; the default applies).
     *
     * @param array<string, mixed> $defaults Values from config.defaults.php.
     * @param array<string, mixed> $override Values from the operator file (may be partial).
     * @return array{0: array, 1: list<string>} Merged values and warnings.
     */
    public static function merge(array $defaults, array $override): array
    {
        $warnings = [];
        $values = $defaults;

        foreach ($override as $section => $items) {
            if (!is_array($items) || !isset($defaults[$section])) {
                $warnings[] = "Unknown config section '$section' ignored.";
                continue;
            }
            foreach ($items as $name => $value) {
                $key = "$section.$name";
                if (!isset(self::RULES[$key])) {
                    $warnings[] = "Unknown config key '$key' ignored.";
                    continue;
                }
                $checked = self::check(self::RULES[$key], $value);
                if ($checked === null) {
                    $warnings[] = "Invalid value for '$key'; default is used.";
                    continue;
                }
                $values[$section][$name] = $checked[0];
            }
        }

        // Cross-check between related values.
        $l = $values['limits'];
        if ($l['min_size'] > $l['max_size']) {
            $warnings[] = 'limits.min_size is larger than limits.max_size; defaults are used for both.';
            $values['limits']['min_size'] = $defaults['limits']['min_size'];
            $values['limits']['max_size'] = $defaults['limits']['max_size'];
        }
        // Even the smallest allowed image must fit into the pixel budget, otherwise every image request would fail.
        $l = $values['limits'];
        if ($l['min_size'] * $l['min_size'] > $l['max_pixels']) {
            $warnings[] = 'limits.max_pixels is smaller than limits.min_size squared (no size would be valid); default is used for max_pixels.';
            $values['limits']['max_pixels'] = $defaults['limits']['max_pixels'];
        }
        return [$values, $warnings];
    }

    /** @return array{0: mixed}|null the wrapped (normalised) value, or null when invalid */
    private static function check(array $rule, mixed $v): ?array
    {
        switch ($rule[0]) {
            case 'int':
                return (is_int($v) && $v >= $rule[1] && $v <= $rule[2]) ? [$v] : null;
            case 'step10':
                return (is_int($v) && $v >= $rule[1] && $v <= $rule[2] && $v % 10 === 0) ? [$v] : null;
            case 'bool':
                return is_bool($v) ? [$v] : null;
            case 'enum':
                return (is_string($v) && in_array($v, $rule[1], true)) ? [$v] : null;
            case 'hex':
                return (is_string($v) && preg_match('/^[0-9a-fA-F]{6}$/', $v) === 1) ? [strtolower($v)] : null;
            case 'url':
                if (!is_string($v)) {
                    return null;
                }
                $ok = $v === '' || preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[A-Za-z0-9._~\-/]*)?$#', $v) === 1;
                return $ok ? [rtrim($v, '/')] : null;
            case 'link': // used as href: only http(s) or a path on this host, never e.g. javascript:
                $ok = is_string($v) && strlen($v) <= 500
                    && ($v === '' || preg_match('#^(https?://|/(?!/))[^\s"<>\\\\]*$#', $v) === 1);
                return $ok ? [$v] : null;
            case 'text': // one line of plain text for the pages, without control characters
                if (!is_string($v)) {
                    return null;
                }
                $v = trim($v);
                return preg_match('/^\P{Cc}{0,300}$/Du', $v) === 1 ? [$v] : null;
            case 'token':
                return (is_string($v) && ($v === '' || strlen($v) >= 16) && strlen($v) <= 200) ? [$v] : null;
            case 'path':
                return (is_string($v) && $v !== '' && !str_contains($v, "\0")) ? [$v] : null;
            case 'iplist':
                if (!is_array($v)) {
                    return null;
                }
                foreach ($v as $ip) {
                    if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                        return null;
                    }
                }
                return [array_values($v)];
        }
        return null;
    }
}
