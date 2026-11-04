#!/usr/bin/env php
<?php

declare(strict_types=1);

use Bluenostrum\CaptainHook\Composer\Commands;
use Composer\Console\Application;
use Composer\Util\Platform;
use Composer\XdebugHandler\XdebugHandler;

// Runs the package's commands in this repository and in its tests, where Composer cannot load the
// package as a plugin (a root package never is one): Composer's own application with the commands
// added, restarted without Xdebug as Composer restarts itself. COMPOSER_BINARY names this script,
// so a pipeline calls the commands back through it, as Composer names itself for a project that
// installed the package. A project never runs it: Composer loads the plugin there.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$xdebug = new XdebugHandler('Composer');

$xdebug->check();

unset($xdebug);

if (Platform::getEnv('COMPOSER_BINARY') === false) {
    Platform::putEnv('COMPOSER_BINARY', (string) realpath(__FILE__));
}

$application = new Application();

$application->addCommands(new Commands()->getCommands());

$application->run();
