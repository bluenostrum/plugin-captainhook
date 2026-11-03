<?php

declare(strict_types=1);

/*
 * Reads the pipeline configuration from extra.bluenostrum.captainhook in the
 * project's composer.json, in the working directory, for
 * bin/bluenostrum-dev. Prints one entry per line.
 *
 *   check     the commands check runs in parallel
 *   ci        the commands ci runs one after another; check's by default
 *   pre-push  the commands the push hook runs one after another under its
 *             stamp; "$BLUENOSTRUM_DEV" check by default, the variable
 *             naming bin/bluenostrum-dev for any command to call back
 *   watch     the existing paths whose content the stamps fingerprint
 *   doctor    nothing; exits non-zero, naming each problem on stderr, when
 *             the project leaves the shared standard (src/doctor.php)
 */

const PACKAGE = 'bluenostrum/plugin-captainhook';
const HOOKS_CONFIG = 'vendor/bluenostrum/plugin-captainhook/captainhook.json';

const DEFAULT_CHECK = [
    'composer audit',
    'composer validate --strict',
    'composer normalize --dry-run',
    'composer lint',
    'composer deps',
    'composer phpcs',
    'composer rector',
    'composer phpstan',
    'composer psalm',
    'composer phpunit',
];

const DEFAULT_PRE_PUSH = ['"$BLUENOSTRUM_DEV" check'];

// Watched whenever they exist, besides the autoload directories: the files
// that change what a tool reports.
const DEFAULT_WATCH = [
    'bin/',
    'composer.json',
    'composer.lock',
    'composer-dependency-analyser.php',
    'extension.neon',
    'infection.json.dist',
    'phpcs.xml.dist',
    'phpstan.neon',
    'phpstan.neon.dist',
    'phpunit.xml.dist',
    'psalm.xml',
    'psalm.xml.dist',
    'rector.php',
];

require __DIR__ . '/doctor.php';

function fail(string $message): never
{
    fwrite(STDERR, sprintf('bluenostrum-dev: %s%s', $message, PHP_EOL));

    exit(2);
}

/**
 * @return array<string, mixed>
 */
function composer(): array
{
    if (! is_file('composer.json')) {
        fail('no composer.json here; run it from the project root.');
    }

    $composer = json_decode((string) file_get_contents('composer.json'), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($composer)) {
        fail('composer.json is not a JSON object.');
    }

    return $composer;
}

/**
 * What extra.bluenostrum.captainhook holds. The settings lived under
 * extra.bluenostrum-dev before; a project that still keeps them there is
 * stopped, rather than run on the defaults.
 *
 * @param array<string, mixed> $composer
 *
 * @return array<array-key, mixed>
 */
function settings(array $composer): array
{
    if (isset($composer['extra']['bluenostrum-dev'])) {
        fail('extra.bluenostrum-dev moved to extra.bluenostrum.captainhook: move the settings there.');
    }

    $settings = $composer['extra']['bluenostrum']['captainhook'] ?? [];

    if (! is_array($settings)) {
        fail('extra.bluenostrum.captainhook must be an object of settings.');
    }

    return $settings;
}

/**
 * @param array<string, mixed> $composer
 * @param list<string> $default
 *
 * @return list<string>
 */
function commands(array $composer, string $key, array $default): array
{
    $configured = settings($composer)[$key] ?? $default;

    if (! is_array($configured) || ! array_is_list($configured) || $configured === []) {
        fail(sprintf('extra.bluenostrum.captainhook.%s must be a non-empty list of commands.', $key));
    }

    foreach ($configured as $command) {
        if (! is_string($command) || trim($command) === '' || str_contains($command, "\n")) {
            fail(sprintf('extra.bluenostrum.captainhook.%s holds an entry that is not a one-line command.', $key));
        }
    }

    return $configured;
}

/**
 * The resolved check, ci and pre-push commands, by key.
 *
 * @param array<string, mixed> $composer
 *
 * @return array{check: list<string>, ci: list<string>, pre-push: list<string>}
 */
function pipelines(array $composer): array
{
    $check = commands($composer, 'check', DEFAULT_CHECK);

    return [
        'check' => $check,
        'ci' => commands($composer, 'ci', $check),
        'pre-push' => commands($composer, 'pre-push', DEFAULT_PRE_PUSH),
    ];
}

/**
 * The autoload and autoload-dev directories of every PSR-4, PSR-0 and
 * classmap entry, then DEFAULT_WATCH and extra.bluenostrum.captainhook.watch,
 * each once and only when it exists.
 *
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function watched(array $composer): array
{
    $paths = [];

    foreach (['autoload', 'autoload-dev'] as $section) {
        array_push($paths, ...autoloadPaths($composer, $section));
    }

    $extra = settings($composer)['watch'] ?? [];

    if (! is_array($extra) || ! array_is_list($extra)) {
        fail('extra.bluenostrum.captainhook.watch must be a list of paths.');
    }

    array_push($paths, ...DEFAULT_WATCH, ...$extra);

    $watched = [];

    foreach ($paths as $path) {
        if (! is_string($path) || $path === '') {
            continue;
        }

        // "./src" and "src/" name the same directory.
        if (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        if ($path === '' || ! file_exists($path)) {
            continue;
        }

        $watched[is_dir($path) ? rtrim($path, '/') . '/' : $path] = true;
    }

    return array_keys($watched);
}

/**
 * The directories and files of every PSR-4, PSR-0 and classmap entry of
 * one autoload section.
 *
 * @param array<string, mixed> $composer
 *
 * @return list<mixed>
 */
function autoloadPaths(array $composer, string $section): array
{
    $paths = [];

    foreach (['psr-4', 'psr-0'] as $standard) {
        // A namespace maps to one directory or to a list of them.
        foreach ($composer[$section][$standard] ?? [] as $directories) {
            array_push($paths, ...(is_array($directories) ? array_values($directories) : [$directories]));
        }
    }

    array_push($paths, ...array_values($composer[$section]['classmap'] ?? []));

    return $paths;
}

$composer = composer();

$entries = match ($argv[1] ?? '') {
    'check' => commands($composer, 'check', DEFAULT_CHECK),
    'ci' => commands($composer, 'ci', commands($composer, 'check', DEFAULT_CHECK)),
    'pre-push' => commands($composer, 'pre-push', DEFAULT_PRE_PUSH),
    'watch' => watched($composer),
    'doctor' => problems($composer),
    default => fail('usage: config.php check|ci|pre-push|watch|doctor'),
};

if (($argv[1] ?? '') === 'doctor') {
    foreach ($entries as $problem) {
        fwrite(STDERR, $problem . PHP_EOL);
    }

    exit($entries === [] ? 0 : 1);
}

foreach ($entries as $entry) {
    echo $entry, PHP_EOL;
}
