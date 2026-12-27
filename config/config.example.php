<?php
/**
 * DevImages operator configuration. Optional: without config/config.php the defaults apply.
 *
 * Copy this file to config/config.php and remove the "//" in front of the settings you want to change. Write numbers
 * and true/false without quotes. Updates never overwrite config.php.
 *
 * The values shown are the defaults, except where marked "example". All settings: docs/configuration.md
 */
return [

    'site' => [
        // Own pages for the links below: copy resources/page.example.html to public/own/, then use '/own/….html'.
        // 'repository_url'    => '', // example: switches off the footer link "GitHub"
        // 'imprint_url' => 'https://example.com/impressum',   // example: footer link "Legal notice"
        // 'privacy_url' => 'https://example.com/datenschutz', // example: footer link "Privacy policy"
        // 'disclaimer_notice' => 'Private DevImages instance for personal development and testing.', // example
        // 'disclaimer_url'    => 'https://example.com/disclaimer', // example: "Disclaimer" and "Learn more"
        // 'base_url'    => 'https://images.example.com',      // example: address shown in /llms.txt
    ],

    'cache' => [ // raster images and SVG avatars on disk; lower both limits on small hosting quotas
        // 'max_size_mb' => 2048,
        // 'max_files'   => 10000,

        // 'enabled'                => true,   // false: every request generates its image
        // 'ttl_days'               => 30,     // since the last use
        // 'prune_target_percent'   => 80,
        // 'prune_interval_minutes' => 360,
        // 'http_max_age'           => 604800, // seconds browsers may keep an image
    ],

    'protection' => [ // newly generated images only: per visitor "burst" at once, then the rate per minute
        // 'client_burst'          => 300,
        // 'rate_limit_per_minute' => 60,
        // 'trusted_proxies' => ['203.0.113.10'], // example: only behind your own proxy; single addresses

        // 'enabled'                    => true,  // false switches off everything here (trusted networks only)
        // 'client_limit_enabled'       => true,
        // 'global_limit_enabled'       => true,  // budget of all visitors together
        // 'global_burst'               => 1200,
        // 'global_limit_per_minute'    => 300,
        // 'svg_limit_enabled'          => true,
        // 'svg_limit_factor'           => 4,     // SVG budgets = raster budgets times this
        // 'concurrency_enabled'        => true,
        // 'max_concurrent_generations' => 4,
        // 'lock_wait_ms'               => 30000, // longest wait for a free generation, then 503
    ],

    'diagnostics' => [
        // 'token' => 'replace-with-a-long-random-string', // example: enables /_diag?token=...; remove afterwards
    ],

    'defaults' => [ // used when a URL does not say otherwise
        // 'placeholder_format' => 'svg',    // png, jpg, webp or svg
        // 'photo_format'       => 'jpg',    // jpg, webp or png
        // 'placeholder_bg'     => 'd1d5db', // 6 hex digits without '#'
        // 'jpeg_quality'       => 85,
        // 'webp_quality'       => 80,
        // 'png_compression'    => 6,        // 0-9
    ],

    'limits' => [ // per request; larger values cost more CPU and memory
        // 'min_size'          => 10,      // px, multiple of 10
        // 'max_size'          => 2000,    // px, multiple of 10
        // 'max_pixels'        => 4000000, // width * height
        // 'max_text_length'   => 200,
        // 'max_text_lines'    => 10,
        // 'max_url_length'    => 2000,    // bytes
        // 'max_source_pixels' => 8000000, // largest library photo; about 10 bytes of memory per pixel
        // 'time_limit'        => 20,      // seconds, plus the waiting time for a free generation
    ],

    'http' => [
        // 'allow_cross_origin' => true, // CORS headers: scripts on other sites may read images and /api
    ],

    'log' => [
        // 'use_php_error_log' => true, // example: errors go to PHP's error log, not to storage/logs/devimg.log
    ],

    'paths' => [ // relative to the project folder or absolute; keep your own folders outside the web root
        // 'library' => 'library',
        // 'storage' => 'storage',
        // 'font'    => 'resources/fonts/NotoSans-Bold.ttf',
    ],
];
