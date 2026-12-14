<?php
declare(strict_types=1);

// Minimal PSR-4 autoloader so the app runs without Composer/vendor on the server.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Tschueller\\DevImages\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
