<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$config = new Configuration();

// src/config.php runs inside every consumer, but Composer does not autoload
// it: scan it as production code.
$config->addPathToScan(__DIR__ . '/src', isDev: false);

// The runtime packages are used from captainhook.json and the Composer plugin
// hooks, never from PHP code, so the analyser cannot see the use.
$config->ignoreErrorsOnPackages(
    [
        'captainhook/captainhook-phar',
        'captainhook/plugin-composer',
        'ramsey/conventional-commits',
    ],
    [ErrorType::UNUSED_DEPENDENCY],
);

return $config;
