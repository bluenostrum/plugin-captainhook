<?php

declare(strict_types=1);

/*
 * Reads the pipeline configuration from extra.bluenostrum-dev in the
 * project's composer.json, in the working directory, for
 * bin/bluenostrum-dev. Prints one entry per line.
 *
 *   check     the commands check runs in parallel
 *   ci        the commands ci runs one after another; check's by default
 *   pre-push  the commands the push hook runs one after another under its
 *             stamp; "$BLUENOSTRUM_DEV" check by default, the variable
 *             naming bin/bluenostrum-dev for any command to call back
 *   watch     the existing paths whose content the stamps fingerprint
 *   verify    nothing; exits non-zero, naming each problem on stderr, when
 *             the project does not take its hooks from this package, or
 *             its root holds a directory outside the standard layout
 *   verifiers the bin/verify script of every installed bluenostrum package
 *             that ships one, which bin/bluenostrum-dev verify runs too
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

// The root directories of the standard layout; a project's other files go
// under resources/. Directories git ignores (vendor/, var/) and dot
// directories (.github/) are not checked.
const ROOT_DIRECTORIES = ['bin', 'config', 'docs', 'public', 'resources', 'src', 'tests'];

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
 * @param array<string, mixed> $composer
 * @param list<string> $default
 *
 * @return list<string>
 */
function commands(array $composer, string $key, array $default): array
{
    $configured = $composer['extra']['bluenostrum-dev'][$key] ?? $default;

    if (! is_array($configured) || ! array_is_list($configured) || $configured === []) {
        fail(sprintf('extra.bluenostrum-dev.%s must be a non-empty list of commands.', $key));
    }

    foreach ($configured as $command) {
        if (! is_string($command) || trim($command) === '' || str_contains($command, "\n")) {
            fail(sprintf('extra.bluenostrum-dev.%s holds an entry that is not a one-line command.', $key));
        }
    }

    return $configured;
}

/**
 * The autoload and autoload-dev directories of every PSR-4, PSR-0 and
 * classmap entry, then DEFAULT_WATCH and extra.bluenostrum-dev.watch,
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

    $extra = $composer['extra']['bluenostrum-dev']['watch'] ?? [];

    if (! is_array($extra) || ! array_is_list($extra)) {
        fail('extra.bluenostrum-dev.watch must be a list of paths.');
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

    return [...$problems, ...layoutProblems()];
}

/**
 * A problem for each root directory holding a tracked or untracked file
 * that git does not ignore, when the standard layout does not allow it.
 *
 * @return list<string>
 */
function layoutProblems(): array
{
    $files = shell_exec('git ls-files --cached --others --exclude-standard 2> /dev/null');

    if (! is_string($files) || $files === '') {
        return ['the project must be a git work tree with files in it, so verify can check its layout.'];
    }

    $directories = [];

    foreach (explode("\n", trim($files)) as $file) {
        $slash = strpos($file, '/');

        if ($slash === false) {
            continue;
        }

        $directory = substr($file, 0, $slash);

        if (! str_starts_with($directory, '.') && ! in_array($directory, ROOT_DIRECTORIES, true)) {
            $directories[$directory] = true;
        }
    }

    $names = array_map(strval(...), array_keys($directories));
    sort($names);

    return array_map(
        static fn (string $directory): string => sprintf(
            '%s/ is not a standard root directory: the root holds only %s/; move it under resources/.',
            $directory,
            implode('/, ', ROOT_DIRECTORIES),
        ),
        $names,
    );
}

/**
 * The bin/verify script of every package under the vendor directory's
 * bluenostrum/ namespace that ships one, in name order. Each checks how the
 * project uses its package; scripts of other vendors are never run.
 *
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function verifiers(array $composer): array
{
    $vendor = $composer['config']['vendor-dir'] ?? 'vendor';

    if (! is_string($vendor) || $vendor === '') {
        fail('config.vendor-dir must be a non-empty path.');
    }

    $scripts = glob(rtrim($vendor, '/') . '/bluenostrum/*/bin/verify') ?: [];
    $scripts = array_values(array_filter($scripts, is_file(...)));
    sort($scripts);

    return $scripts;
}

$composer = composer();

$entries = match ($argv[1] ?? '') {
    'check' => commands($composer, 'check', DEFAULT_CHECK),
    'ci' => commands($composer, 'ci', commands($composer, 'check', DEFAULT_CHECK)),
    'pre-push' => commands($composer, 'pre-push', ['"$BLUENOSTRUM_DEV" check']),
    'watch' => watched($composer),
    'verify' => problems($composer),
    'verifiers' => verifiers($composer),
    default => fail('usage: config.php check|ci|pre-push|watch|verify|verifiers'),
};

if (($argv[1] ?? '') === 'verify') {
    foreach ($entries as $problem) {
        fwrite(STDERR, $problem . PHP_EOL);
    }

    exit($entries === [] ? 0 : 1);
}

foreach ($entries as $entry) {
    echo $entry, PHP_EOL;
}
