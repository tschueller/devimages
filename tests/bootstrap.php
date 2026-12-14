<?php
declare(strict_types=1);

// PHPUnit bootstrap: loads the application autoloader and the test helpers.

require dirname(__DIR__) . '/src/autoload.php';
require __DIR__ . '/Support/TestEnv.php';
require __DIR__ . '/Support/ServerHarness.php';
require __DIR__ . '/Support/AppProbe.php';
require __DIR__ . '/Support/PhotoFixtures.php';
require __DIR__ . '/Support/FaultyFs.php';
