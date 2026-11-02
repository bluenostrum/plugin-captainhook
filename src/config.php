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
 *   doctor    nothing; exits non-zero, naming each problem on stderr, when
 *             the project does not take its hooks from this package, lacks
 *             a shared plugin or a script its pipelines run, weakens the
 *             shared tool configurations, or its root holds a directory
 *             outside the standard layout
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

// The packages every repository requires for development; the four tool
// plugins only when it has PHP code.
const PLUGINS = [
    PACKAGE,
    'bluenostrum/plugin-infection',
    'bluenostrum/plugin-phpcs',
    'bluenostrum/plugin-phpstan',
    'bluenostrum/plugin-rector',
];

// Composer's own commands the pipelines may run, which need no script.
const COMPOSER_COMMANDS = ['audit', 'validate', 'normalize'];

const INFECTION_CONFIG = 'vendor/bluenostrum/plugin-infection/infection.json';

const PHPSTAN_PACKAGE_DIR = 'vendor/bluenostrum/plugin-phpstan';

// The options bluenostrum/plugin-phpstan 1.31's extension.neon enables,
// besides the level and phpstan-strict-rules' strictRules.* switches.
const PHPSTAN_STRICTNESS = [
    'checkBenevolentUnionTypes',
    'checkMissingCallableSignature',
    'checkTooWideReturnTypesInProtectedAndPublicMethods',
    'checkUninitializedProperties',
    'reportAnyTypeWideningInVarTag',
    'reportPossiblyNonexistentConstantArrayOffset',
    'reportPossiblyNonexistentGeneralArrayOffset',
];

// The <phpunit> attributes phpunit.xml.dist must set, in the order reported.
const PHPUNIT_ATTRIBUTES = [
    'requireCoverageMetadata' => 'true',
    'beStrictAboutChangesToGlobalState' => 'true',
    'beStrictAboutOutputDuringTests' => 'true',
    'failOnDeprecation' => 'true',
    'failOnNotice' => 'true',
    'failOnPhpunitDeprecation' => 'true',
    'failOnPhpunitNotice' => 'true',
    'failOnPhpunitWarning' => 'true',
    'failOnRisky' => 'true',
    'failOnWarning' => 'true',
    'executionOrder' => 'random',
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

    $php = hasPhpCode($composer);

    return [
        ...$problems,
        ...pluginProblems($composer, $php),
        ...scriptProblems($composer),
        ...($php ? infectionProblems($composer) : []),
        ...stabilityProblems($composer),
        ...dependencyAnalyserProblems($composer),
        ...($php ? [
            ...phpcsProblems(),
            ...phpstanProblems($composer),
            ...rectorProblems(),
            ...psalmProblems(),
            ...phpunitProblems(),
        ] : []),
        ...layoutProblems(),
    ];
}

/**
 * Whether a *.php file sits under an autoload (not autoload-dev) directory:
 * the tool configurations and mutation testing apply only then.
 *
 * @param array<string, mixed> $composer
 */
function hasPhpCode(array $composer): bool
{
    $paths = [];

    foreach (['psr-4', 'psr-0'] as $standard) {
        foreach ($composer['autoload'][$standard] ?? [] as $directories) {
            array_push($paths, ...(is_array($directories) ? $directories : [$directories]));
        }
    }

    array_push($paths, ...($composer['autoload']['classmap'] ?? []));

    foreach ($paths as $path) {
        if (! is_string($path)) {
            continue;
        }

        $path = $path === '' ? '.' : $path;

        if (is_file($path)) {
            if (str_ends_with($path, '.php')) {
                return true;
            }

            continue;
        }

        if (! is_dir($path)) {
            continue;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                return true;
            }
        }
    }

    return false;
}

/**
 * The hooks package always; the tool plugins when the project has PHP code
 * for them to check. A plugin does not require itself.
 *
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function pluginProblems(array $composer, bool $php): array
{
    $plugins = $php ? PLUGINS : [PACKAGE];
    $problems = [];

    foreach ($plugins as $plugin) {
        if ($plugin !== ($composer['name'] ?? null) && ! is_string($composer['require-dev'][$plugin] ?? null)) {
            $problems[] = sprintf('require-dev must hold %1$s: composer require --dev %1$s.', $plugin);
        }
    }

    return $problems;
}

/**
 * The script a "composer <name>" command runs, or null for any other
 * command and for Composer's own commands.
 */
function composerScript(string $command): ?string
{
    if (preg_match('/^\s*composer\s+([^\s-]\S*)/', $command, $match) !== 1) {
        return null;
    }

    return in_array($match[1], COMPOSER_COMMANDS, true) ? null : $match[1];
}

/**
 * A problem for each script a check, ci or pre-push command names that
 * composer.json does not define, once, at the first list naming it.
 *
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function scriptProblems(array $composer): array
{
    $problems = [];

    foreach (pipelines($composer) as $key => $commands) {
        foreach ($commands as $command) {
            $script = composerScript($command);

            if ($script === null || isset($composer['scripts'][$script]) || isset($problems[$script])) {
                continue;
            }

            $problems[$script] = sprintf(
                'extra.bluenostrum-dev.%1$s runs "composer %2$s", but composer.json has no "%2$s" script: add it to scripts, or drop the command.',
                $key,
                $script,
            );
        }
    }

    return array_values($problems);
}

/**
 * The resolved check, ci and pre-push commands, by key.
 *
 * @param array<string, mixed> $composer
 *
 * @return array<string, list<string>>
 */
function pipelines(array $composer): array
{
    $check = commands($composer, 'check', DEFAULT_CHECK);

    return [
        'check' => $check,
        'ci' => commands($composer, 'ci', $check),
        'pre-push' => commands($composer, 'pre-push', ['"$BLUENOSTRUM_DEV" check']),
    ];
}

/**
 * The script's entries, whether composer.json holds one command or a list.
 *
 * @param array<string, mixed> $composer
 *
 * @return list<string>|null null when the script does not exist
 */
function script(array $composer, string $name): ?array
{
    $script = $composer['scripts'][$name] ?? null;

    if (is_string($script)) {
        return [$script];
    }

    if (! is_array($script)) {
        return null;
    }

    return array_values(array_filter($script, is_string(...)));
}

/**
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function infectionProblems(array $composer): array
{
    $problems = [];
    $ci = pipelines($composer)['ci'];

    if (! in_array('infection', array_map(composerScript(...), $ci), true)) {
        $problems[] = 'extra.bluenostrum-dev.ci must run "composer infection": the project has PHP code, so CI mutation-tests it.';
    }

    $script = script($composer, 'infection');

    if ($script === null) {
        return $problems;
    }

    if (($script[0] ?? null) !== 'Composer\\Config::disableProcessTimeout') {
        $problems[] = 'scripts.infection must start with "Composer\\\\Config::disableProcessTimeout", or Composer stops Infection after 300 seconds.';
    }

    if (! str_contains(implode("\n", $script), '--configuration=' . INFECTION_CONFIG)) {
        $problems[] = sprintf('scripts.infection must pass --configuration=%s, so Infection runs the shared configuration.', INFECTION_CONFIG);
    }

    return $problems;
}

/**
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function stabilityProblems(array $composer): array
{
    $stability = $composer['minimum-stability'] ?? 'stable';

    if ($stability === 'stable') {
        return [];
    }

    return [sprintf(
        'minimum-stability is "%s": remove it, or set it to "stable", so only stable releases are installed.',
        is_string($stability) ? $stability : json_encode($stability),
    )];
}

/**
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function dependencyAnalyserProblems(array $composer): array
{
    $problems = [];

    if (! is_file('composer-dependency-analyser.php')) {
        $problems[] = 'composer-dependency-analyser.php must exist: it configures what composer deps checks.';
    }

    $runs = array_filter(
        script($composer, 'deps') ?? [],
        static fn (string $entry): bool => preg_match('/(^|[\s\/])composer-dependency-analyser(\s|$)/', $entry) === 1,
    );

    if ($runs === []) {
        $problems[] = 'scripts.deps must run composer-dependency-analyser.';
    }

    return $problems;
}

/**
 * The file parsed as XML, or a problem naming why it cannot be.
 */
function xml(string $file): DOMDocument|string
{
    if (! is_file($file)) {
        return sprintf('%s must exist: the project has PHP code to check.', $file);
    }

    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadXML((string) file_get_contents($file), LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return $loaded ? $document : sprintf('%s is not valid XML.', $file);
}

/**
 * The Bluenostrum standard applies whole: no sniff of it is excluded or
 * silenced for the whole project. <exclude-pattern> scopes a sniff to
 * paths, and stays allowed.
 *
 * @return list<string>
 */
function phpcsProblems(): array
{
    $document = xml('phpcs.xml.dist');

    if (is_string($document)) {
        return [$document];
    }

    $problems = [];
    $standard = false;

    foreach ($document->getElementsByTagName('rule') as $rule) {
        $ref = $rule->getAttribute('ref');

        foreach ($rule->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            if ($child->localName === 'severity' && trim($child->textContent) === '0') {
                $problems[] = sprintf(
                    'phpcs.xml.dist must not set <severity>0</severity> on %s: scope it with <exclude-pattern> instead, or fix the code.',
                    $ref,
                );
            }

            if ($ref === 'Bluenostrum' && $child->localName === 'exclude') {
                $problems[] = sprintf(
                    'phpcs.xml.dist must not exclude %1$s from the Bluenostrum rule: scope it with <exclude-pattern> under <rule ref="%1$s">, or fix the code.',
                    $child->getAttribute('name'),
                );
            }
        }

        $standard = $standard || $ref === 'Bluenostrum';
    }

    if (! $standard) {
        array_unshift($problems, 'phpcs.xml.dist must apply the shared standard: <rule ref="Bluenostrum"/>.');
    }

    return $problems;
}

/**
 * NEON read far enough for doctor: each scalar under its dotted key, and
 * each list item under its list's key. Inline {key: value} maps are
 * spread into dotted keys.
 *
 * @return array{array<string, string>, array<string, list<string>>}
 */
function neon(string $text): array
{
    $scalars = [];
    $lists = [];
    $stack = [];

    foreach (explode("\n", $text) as $line) {
        $line = rtrim((string) preg_replace('/(^|\s)#.*$/', '', $line));

        if (trim($line) === '') {
            continue;
        }

        $indent = strlen($line) - strlen(ltrim($line));
        $line = trim($line);

        while ($stack !== [] && end($stack)[0] >= $indent) {
            array_pop($stack);
        }

        $path = implode('.', array_column($stack, 1));

        if (str_starts_with($line, '-')) {
            $lists[$path][] = trim(trim(substr($line, 1)), '\'"');

            continue;
        }

        if (preg_match('/^([^:\s]+)\s*:\s*(.*)$/', $line, $match) !== 1) {
            continue;
        }

        $key = ltrim($path . '.' . $match[1], '.');

        if ($match[2] === '') {
            $stack[] = [$indent, $match[1]];

            continue;
        }

        if (preg_match('/^\{(.*)\}$/', $match[2], $inline) === 1) {
            preg_match_all('/([^,:\s{}]+)\s*:\s*([^,{}]+)/', $inline[1], $pairs, PREG_SET_ORDER);

            foreach ($pairs as [, $name, $value]) {
                $scalars[$key . '.' . $name] = trim($value);
            }

            continue;
        }

        $scalars[$key] = trim($match[2], '\'" ');
    }

    return [$scalars, $lists];
}

/**
 * phpstan.neon takes the shared rules through an extension.neon: plugin-
 * phpstan's, the framework's (which includes plugin-phpstan's) or the
 * project's own, which must include one of those unless the project is
 * plugin-phpstan. Neither file lowers what the shared one sets.
 *
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function phpstanProblems(array $composer): array
{
    if (! is_file('phpstan.neon')) {
        return ['phpstan.neon must exist: the project has PHP code to check.'];
    }

    [$scalars, $lists] = neon((string) file_get_contents('phpstan.neon'));
    $includes = $lists['includes'] ?? [];
    $problems = weakenedPhpstan('phpstan.neon', $scalars);

    if (array_filter($includes, sharedExtension(...)) !== []) {
        return $problems;
    }

    if (array_filter($includes, localExtension(...)) === []) {
        return [
            sprintf('phpstan.neon must include %s/extension.neon, or bluenostrum/framework\'s, which includes it.', PHPSTAN_PACKAGE_DIR),
            ...$problems,
        ];
    }

    if (($composer['name'] ?? null) === 'bluenostrum/plugin-phpstan') {
        return $problems;
    }

    if (! is_file('extension.neon')) {
        return ['phpstan.neon includes extension.neon, which does not exist.', ...$problems];
    }

    [$scalars, $lists] = neon((string) file_get_contents('extension.neon'));

    if (array_filter($lists['includes'] ?? [], sharedExtension(...)) === []) {
        $problems[] = sprintf('extension.neon must include %s/extension.neon, since phpstan.neon takes the shared rules through it.', PHPSTAN_PACKAGE_DIR);
    }

    return [...$problems, ...weakenedPhpstan('extension.neon', $scalars)];
}

function sharedExtension(string $include): bool
{
    return str_ends_with($include, 'bluenostrum/plugin-phpstan/extension.neon')
        || str_ends_with($include, 'bluenostrum/framework/extension.neon');
}

function localExtension(string $include): bool
{
    return in_array($include, ['extension.neon', './extension.neon', '%currentWorkingDirectory%/extension.neon'], true);
}

/**
 * @param array<string, string> $scalars
 *
 * @return list<string>
 */
function weakenedPhpstan(string $file, array $scalars): array
{
    $problems = [];

    if (isset($scalars['parameters.level'])) {
        $problems[] = sprintf('%s must not set parameters.level: the shared extension.neon sets it to max.', $file);
    }

    foreach ($scalars as $key => $value) {
        $option = substr($key, strlen('parameters.'));
        $strict = in_array($option, PHPSTAN_STRICTNESS, true) || str_starts_with($option, 'strictRules.');

        if (str_starts_with($key, 'parameters.') && $strict && in_array(strtolower($value), ['false', 'no', 'off'], true)) {
            $problems[] = sprintf('%s must not set parameters.%s to false: the shared extension.neon enables it.', $file, $option);
        }
    }

    return $problems;
}

/**
 * @return list<string>
 */
function rectorProblems(): array
{
    if (! is_file('rector.php')) {
        return ['rector.php must exist: the project has PHP code to check.'];
    }

    $rector = (string) file_get_contents('rector.php');
    $problems = [];

    if (preg_match('/\bPreset::for\(\s*__DIR__\s*\)/', $rector) !== 1) {
        $problems[] = 'rector.php must return Preset::for(__DIR__), from bluenostrum/plugin-rector.';
    }

    foreach (['withPaths' => 'the preset sets the paths', 'withPhpSets' => 'the preset sets the PHP version'] as $method => $why) {
        if (preg_match(sprintf('/->\s*%s\s*\(/', $method), $rector) === 1) {
            $problems[] = sprintf('rector.php must not call %s(): %s.', $method, $why);
        }
    }

    return $problems;
}

/**
 * @return list<string>
 */
function psalmProblems(): array
{
    $document = xml('psalm.xml');

    if (is_string($document)) {
        return [$document];
    }

    $psalm = $document->documentElement;
    $problems = [];

    if ($psalm?->getAttribute('errorLevel') !== '1') {
        $problems[] = 'psalm.xml must set errorLevel="1".';
    }

    if ($psalm?->hasAttribute('errorBaseline') === true) {
        $problems[] = 'psalm.xml must not set errorBaseline: fix the baselined issues, or suppress each one where it occurs.';
    }

    $directories = [];

    foreach ($document->getElementsByTagName('projectFiles') as $projectFiles) {
        foreach ($projectFiles->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'directory') {
                $directories[] = trim(preg_replace('#^\./#', '', $child->getAttribute('name')) ?? '', '/');
            }
        }
    }

    foreach (['src', 'tests'] as $directory) {
        if (! in_array($directory, $directories, true)) {
            $problems[] = sprintf('psalm.xml must list <directory name="%s"/> under <projectFiles>.', $directory);
        }
    }

    return $problems;
}

/**
 * @return list<string>
 */
function phpunitProblems(): array
{
    $document = xml('phpunit.xml.dist');

    if (is_string($document)) {
        return [$document];
    }

    $phpunit = $document->documentElement;
    $problems = [];

    foreach (PHPUNIT_ATTRIBUTES as $attribute => $value) {
        if ($phpunit?->getAttribute($attribute) !== $value) {
            $problems[] = sprintf('phpunit.xml.dist must set %s="%s".', $attribute, $value);
        }
    }

    return $problems;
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
        return ['the project must be a git work tree with files in it, so doctor can check its layout.'];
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

$composer = composer();

$entries = match ($argv[1] ?? '') {
    'check' => commands($composer, 'check', DEFAULT_CHECK),
    'ci' => commands($composer, 'ci', commands($composer, 'check', DEFAULT_CHECK)),
    'pre-push' => commands($composer, 'pre-push', ['"$BLUENOSTRUM_DEV" check']),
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
