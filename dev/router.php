<?php
declare(strict_types=1);

/**
 * Router script for PHP's built-in web server (local development and tests only):
 *   php -S 127.0.0.1:8080 -t public dev/router.php
 * It mirrors public/.htaccess: existing static files are served directly, everything else goes to index.php.
 */
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$public = realpath(dirname(__DIR__) . '/public');

// Never serve dot-files as static content.
if (preg_match('#(^|/)\.#', $path) === 1) {
    http_response_code(404);
    return true;
}
$file = realpath($public . $path);
if ($file !== false && ($file === $public || str_starts_with($file, $public . DIRECTORY_SEPARATOR))) {
    if (is_file($file) && !str_ends_with($file, '.php')) {
        return false; // let the built-in server send the static file
    }
}
require $public . '/index.php';
