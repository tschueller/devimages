<?php
declare(strict_types=1);

// Front controller: every request that is not a static file ends up here.
// Before anything else is loaded: a warning from the operator's config file must not print server paths.
ini_set('display_errors', '0');
require dirname(__DIR__) . '/src/autoload.php';

Tschueller\DevImages\App::create(dirname(__DIR__))->run();
