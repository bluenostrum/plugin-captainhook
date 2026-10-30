<?php

declare(strict_types=1);

/*
 * Reads the pipeline configuration from extra.bluenostrum-pipeline in the
 * project's composer.json, in the working directory, for
 * bin/bluenostrum-pipeline. Prints one entry per line.
 *
 *   check     the commands check runs in parallel
 *   ci        the commands ci runs one after another; check's by default
 *   pre-push  the commands the push hook runs one after another under its
 *             stamp; "$BLUENOSTRUM_PIPELINE" check by default, the variable
 *             naming bin/bluenostrum-pipeline for any command to call back
 *   watch     the existing paths whose content the stamps fingerprint
 *   doctor    nothing; exits non-zero, naming each problem on stderr, when
 *             the project does not take its hooks from this package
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

function fail(string $message): never
{
    fwrite(STDERR, sprintf('bluenostrum-pipeline: %s%s', $message, PHP_EOL));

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
 * @param array<string, mixed> $composer
 * @param list<string> $default
 *
 * @return list<string>
 */
function commands(array $composer, string $key, array $default): array
{
    $configured = $composer['extra']['bluenostrum-pipeline'][$key] ?? $default;

    if (! is_array($configured) || ! array_is_list($configured) || $configured === []) {
        fail(sprintf('extra.bluenostrum-pipeline.%s must be a non-empty list of commands.', $key));
    }

    foreach ($configured as $command) {
        if (! is_string($command) || trim($command) === '' || str_contains($command, "\n")) {
            fail(sprintf('extra.bluenostrum-pipeline.%s holds an entry that is not a one-line command.', $key));
        }
    }

    return $configured;
}

/**
 * The autoload and autoload-dev directories of every PSR-4, PSR-0 and
 * classmap entry, then DEFAULT_WATCH and extra.bluenostrum-pipeline.watch,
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
        foreach (['psr-4', 'psr-0'] as $standard) {
            // A namespace maps to one directory or to a list of them.
            foreach ($composer[$section][$standard] ?? [] as $directories) {
                array_push($paths, ...(is_array($directories) ? $directories : [$directories]));
            }
        }

        array_push($paths, ...($composer[$section]['classmap'] ?? []));
    }

    $extra = $composer['extra']['bluenostrum-pipeline']['watch'] ?? [];

    if (! is_array($extra) || ! array_is_list($extra)) {
        fail('extra.bluenostrum-pipeline.watch must be a list of paths.');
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
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function problems(array $composer): array
{
    if (($composer['name'] ?? null) === PACKAGE) {
        return [];
    }

    $problems = [];

    if (($composer['extra']['captainhook']['config'] ?? null) !== HOOKS_CONFIG) {
        $problems[] = sprintf('extra.captainhook.config must be "%s", so the hooks come from %s.', HOOKS_CONFIG, PACKAGE);
    }

    if (file_exists('captainhook.json')) {
        $problems[] = sprintf('captainhook.json must not exist: the hooks come from %s.', HOOKS_CONFIG);
    }

    if (($composer['config']['allow-plugins']['captainhook/plugin-composer'] ?? false) !== true) {
        $problems[] = 'config.allow-plugins must allow captainhook/plugin-composer, or Composer never installs the hooks.';
    }

    return $problems;
}

$composer = composer();

$entries = match ($argv[1] ?? '') {
    'check' => commands($composer, 'check', DEFAULT_CHECK),
    'ci' => commands($composer, 'ci', commands($composer, 'check', DEFAULT_CHECK)),
    'pre-push' => commands($composer, 'pre-push', ['"$BLUENOSTRUM_PIPELINE" check']),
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
