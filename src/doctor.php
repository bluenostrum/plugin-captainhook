<?php

declare(strict_types=1);

/*
 * doctor's checks, for src/config.php: problems() names each way the
 * project in the working directory leaves the shared standard, one line
 * each with its fix. It reads files as text, JSON, XML, NEON and PHP
 * tokens, and never starts a tool. The package itself is exempt.
 *
 * Every repository takes its hooks from the package, requires it, runs the
 * shared commands in check, ci and pre-push with a script for each, allows
 * only stable releases, analyses its dependencies and keeps the standard
 * layout. A repository with PHP code also requires the four tool plugins,
 * runs every tool and mutation testing on the shared configurations, and
 * weakens none of them. Skipping or ignoring stays allowed for paths
 * inside src/ and tests/; for all of src/, and for all of a project, never.
 */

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

// What check and ci must each run: Composer's own commands exactly, and the
// scripts, with or without arguments; the tool scripts only with PHP code.
const REQUIRED_COMMANDS = ['composer audit', 'composer validate --strict', 'composer normalize --dry-run'];
const REQUIRED_SCRIPTS = ['lint', 'deps'];
const TOOL_SCRIPTS = ['phpcs', 'rector', 'phpstan', 'psalm', 'phpunit'];

const INFECTION_CONFIG = 'vendor/bluenostrum/plugin-infection/infection.json';

// Per tool script: the configuration file it may name, and the options
// that would narrow or weaken what it checks.
const TOOLS = [
    'phpcs' => [
        'config' => null,
        'forbidden' => ['--standard', '--sniffs', '--exclude', '--ignore', '--severity', '--error-severity', '--warning-severity', '--runtime-set', '-n'],
    ],
    'phpstan' => [
        'config' => 'phpstan.neon',
        'forbidden' => ['--level', '-l', '--generate-baseline', '-b'],
    ],
    'psalm' => [
        'config' => 'psalm.xml',
        'forbidden' => ['--error-level', '--set-baseline', '--use-baseline', '--update-baseline'],
    ],
    'rector' => [
        'config' => 'rector.php',
        'forbidden' => ['--only'],
    ],
    'phpunit' => [
        'config' => 'phpunit.xml.dist',
        'forbidden' => ['--no-configuration', '--group', '--exclude-group', '--filter', '--exclude-filter', '--covers', '--uses', '--test-suffix', '--exclude-testsuite'],
    ],
    'infection' => [
        'config' => INFECTION_CONFIG,
        'forbidden' => ['--min-msi', '--min-covered-msi', '--mutators', '--filter', '--ignore-msi-with-no-mutations', '--git-diff-filter', '--git-diff-lines', '--git-diff-base'],
    ],
];

const CONFIG_OPTIONS = ['--configuration', '--config', '-c'];

// What PHPStan reads its shared rules from; plugin-phpstan reads its own.
const SHARED_PHPSTAN = 'vendor/bluenostrum/plugin-phpstan/extension.neon';

// PHPStan parameters on by default or through phpstan-strict-rules
// (strictRules.*), which no configuration may switch off.
const PHPSTAN_NEVER_FALSE = ['treatPhpDocTypesAsCertain', 'reportUnmatchedIgnoredErrors'];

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

// The files PHPUnit and PHP_CodeSniffer read before the .dist ones doctor checks.
const OVERRIDING_CONFIGS = [
    'phpunit.xml' => 'PHPUnit reads it before phpunit.xml.dist',
    '.phpcs.xml' => 'PHP_CodeSniffer reads it before phpcs.xml.dist',
    'phpcs.xml' => 'PHP_CodeSniffer reads it before phpcs.xml.dist',
    '.phpcs.xml.dist' => 'PHP_CodeSniffer reads it before phpcs.xml.dist',
];

// The <arg> names and <config> names in phpcs.xml.dist that change what the
// standard reports or whether a finding fails the run.
const PHPCS_ARGS = ['standard', 'sniffs', 'exclude', 'severity', 'error-severity', 'warning-severity'];
const PHPCS_CONFIGS = ['ignore_errors_on_exit', 'ignore_warnings_on_exit'];

// The root directories of the standard layout; a project's other files go
// under resources/. Directories git ignores (vendor/, var/) and dot
// directories (.github/) are not checked.
const ROOT_DIRECTORIES = ['bin', 'config', 'docs', 'public', 'resources', 'src', 'tests'];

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

    $php = hasPhpCode($composer);
    $pipelines = pipelines($composer);

    return [
        ...hookProblems($composer),
        ...pluginProblems($composer, $php),
        ...pipelineProblems($composer, $pipelines, $php),
        ...scriptProblems($composer, $pipelines),
        ...($php ? infectionProblems($composer, $pipelines) : []),
        ...($php ? toolScriptProblems($composer, $pipelines) : []),
        ...stabilityProblems($composer),
        ...dependencyAnalyserProblems($composer),
        ...($php ? [
            ...overridingConfigProblems(),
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
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function hookProblems(array $composer): array
{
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

/**
 * Whether a *.php file sits under src/ or an autoload (not autoload-dev)
 * path: the tool plugins, configurations and mutation testing apply only
 * then. src/ counts on its own, so dropping the autoload entry does not
 * switch the checks off.
 *
 * @param array<string, mixed> $composer
 */
function hasPhpCode(array $composer): bool
{
    foreach (['src', ...autoloadPaths($composer, 'autoload')] as $path) {
        if (! is_string($path)) {
            continue;
        }

        $path = $path === '' ? '.' : $path;

        if (is_file($path) && str_ends_with($path, '.php')) {
            return true;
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
 * for them to check. Each in require-dev, on a released version. A plugin
 * does not require itself.
 *
 * @param array<string, mixed> $composer
 *
 * @return list<string>
 */
function pluginProblems(array $composer, bool $php): array
{
    $problems = [];

    foreach ($php ? PLUGINS : [PACKAGE] as $plugin) {
        if ($plugin === ($composer['name'] ?? null)) {
            continue;
        }

        $constraint = $composer['require-dev'][$plugin] ?? null;

        if (isset($composer['require'][$plugin])) {
            $problems[] = sprintf('%s must be in require-dev, not require: it is a development tool.', $plugin);
        } elseif (! is_string($constraint)) {
            $problems[] = sprintf('require-dev must hold %1$s: composer require --dev %1$s.', $plugin);
        } elseif ($constraint === '*' || preg_match('/(^|[\s|,@-])dev\b/', $constraint) === 1) {
            $problems[] = sprintf('require-dev must hold a released version of %s, not "%s".', $plugin, $constraint);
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
 * check and ci each run Composer's own checks, lint and deps, and with PHP
 * code every tool; pre-push runs check, directly or from a script of the
 * project's own. ci is checked only when the project sets it apart from
 * check.
 *
 * @param array<string, mixed> $composer
 * @param array{check: list<string>, ci: list<string>, pre-push: list<string>} $pipelines
 *
 * @return list<string>
 */
function pipelineProblems(array $composer, array $pipelines, bool $php): array
{
    $problems = [];
    $keys = isset($composer['extra']['bluenostrum-dev']['ci']) ? ['check', 'ci'] : ['check'];
    $scripts = $php ? [...REQUIRED_SCRIPTS, ...TOOL_SCRIPTS] : REQUIRED_SCRIPTS;

    foreach ($keys as $key) {
        $commands = array_map(static fn (string $command): string => (string) preg_replace('/\s+/', ' ', trim($command)), $pipelines[$key]);
        $run = array_map(composerScript(...), $commands);

        foreach (REQUIRED_COMMANDS as $command) {
            if (! in_array($command, $commands, true)) {
                $problems[] = sprintf('extra.bluenostrum-dev.%s must run "%s".', $key, $command);
            }
        }

        foreach ($scripts as $script) {
            if (! in_array($script, $run, true)) {
                $problems[] = sprintf('extra.bluenostrum-dev.%s must run "composer %s".', $key, $script);
            }
        }
    }

    if (array_filter($pipelines['pre-push'], runsCheck(...)) === []) {
        $problems[] = 'extra.bluenostrum-dev.pre-push must run "$BLUENOSTRUM_DEV" check, directly or from a script of the project\'s own.';
    }

    return $problems;
}

/**
 * Whether the command runs the check pipeline, or is a script of the
 * project's own that does.
 */
function runsCheck(string $command): bool
{
    $pattern = '/(BLUENOSTRUM_DEV|bluenostrum-dev)\S*\s+check(\s|$)/m';

    if (preg_match($pattern, $command) === 1) {
        return true;
    }

    $program = trim(strtok(trim($command), " \t") ?: '', '"\'');

    return $program !== '' && ! str_starts_with($program, '/') && ! str_contains($program, '..')
        && is_file($program) && preg_match($pattern, (string) file_get_contents($program)) === 1;
}

/**
 * A problem for each script a check, ci or pre-push command names that
 * composer.json does not define, once, at the first list naming it.
 *
 * @param array<string, mixed> $composer
 * @param array<string, list<string>> $pipelines
 *
 * @return list<string>
 */
function scriptProblems(array $composer, array $pipelines): array
{
    $problems = [];

    foreach ($pipelines as $key => $commands) {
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
 * @param array{check: list<string>, ci: list<string>, pre-push: list<string>} $pipelines
 *
 * @return list<string>
 */
function infectionProblems(array $composer, array $pipelines): array
{
    $problems = [];

    if (! in_array('infection', array_map(composerScript(...), $pipelines['ci']), true)) {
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
 * Each tool script runs its tool on the shared configuration, with no
 * option that narrows or weakens it, and neither do the arguments the
 * pipelines pass it. rector must only report, with --dry-run.
 *
 * @param array<string, mixed> $composer
 * @param array<string, list<string>> $pipelines
 *
 * @return list<string>
 */
function toolScriptProblems(array $composer, array $pipelines): array
{
    $problems = [];

    foreach (TOOLS as $tool => ['config' => $config, 'forbidden' => $forbidden]) {
        $script = script($composer, $tool);

        if ($script === null) {
            continue;
        }

        $arguments = toolArguments($script, $tool);

        if ($arguments === null) {
            $problems[] = sprintf('scripts.%1$s must run %1$s.', $tool);

            continue;
        }

        $sources = array_fill(0, count($arguments), sprintf('scripts.%s', $tool));

        foreach ($pipelines as $key => $commands) {
            foreach ($commands as $command) {
                if (composerScript($command) !== $tool) {
                    continue;
                }

                $passed = array_values(array_filter(
                    array_slice(words($command), 2),
                    static fn (string $word): bool => $word !== '--',
                ));
                array_push($arguments, ...$passed);
                array_push($sources, ...array_fill(0, count($passed), sprintf('extra.bluenostrum-dev.%s', $key)));
            }
        }

        foreach ($arguments as $index => $argument) {
            foreach ($forbidden as $option) {
                if (isOption($argument, $option)) {
                    $problems[] = sprintf('%s must not pass %s to %s: it narrows what the tool checks.', $sources[$index], $option, $tool);
                }
            }

            foreach (CONFIG_OPTIONS as $option) {
                if (! isOption($argument, $option)) {
                    continue;
                }

                $value = str_contains($argument, '=') ? substr($argument, strpos($argument, '=') + 1) : ($arguments[$index + 1] ?? '');
                $value = (string) preg_replace('#^\./#', '', trim($value, '"\''));

                if ($config !== null && $value !== $config) {
                    $problems[] = sprintf('%s must not point %s at %s: it reads %s.', $sources[$index], $tool, $value, $config);
                }
            }
        }

        if ($tool === 'rector' && ! in_array('--dry-run', $arguments, true)) {
            $problems[] = 'scripts.rector must pass --dry-run, so check reports what Rector would change.';
        }
    }

    return $problems;
}

/**
 * The words after the tool in the first script entry that runs it, or null
 * when none does.
 *
 * @param list<string> $script
 *
 * @return list<string>|null
 */
function toolArguments(array $script, string $tool): ?array
{
    foreach ($script as $entry) {
        $words = words($entry);

        foreach ($words as $index => $word) {
            if (basename($word) === $tool) {
                return array_slice($words, $index + 1);
            }
        }
    }

    return null;
}

/**
 * @return list<string>
 */
function words(string $command): array
{
    return array_values(array_map(
        static fn (string $word): string => trim($word, '"\''),
        preg_split('/\s+/', trim($command), flags: PREG_SPLIT_NO_EMPTY) ?: [],
    ));
}

/**
 * Whether the argument passes the option: --name, --name=value, or a short
 * -x alone, with its value attached, or among other short options.
 */
function isOption(string $argument, string $option): bool
{
    if (str_starts_with($option, '--')) {
        return $argument === $option || str_starts_with($argument, $option . '=');
    }

    return ! str_starts_with($argument, '--')
        && preg_match(sprintf('/^-[A-Za-z]*%s/', preg_quote(substr($option, 1), '/')), $argument) === 1;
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
 * @return list<string>
 */
function overridingConfigProblems(): array
{
    $problems = [];

    foreach (OVERRIDING_CONFIGS as $file => $why) {
        if (file_exists($file)) {
            $problems[] = sprintf('%s must not exist: %s, which doctor checks; delete it.', $file, $why);
        }
    }

    return $problems;
}

/**
 * The root a path or pattern covers whole: "" for every file, or one of
 * $roots; null when it covers less.
 *
 * @param list<string> $roots
 */
function coveredRoot(string $pattern, array $roots): ?string
{
    $path = trim($pattern, " \t\"'");

    do {
        $before = $path;
        $path = (string) preg_replace('#^(\./|/|%currentWorkingDirectory%/|\*\*?/)#', '', $path);
        $path = (string) preg_replace('#(/\*\*?|/\*\.php|/)$#', '', $path);
    } while ($path !== $before);

    if (in_array($path, ['', '.', '*', '**', '*.php'], true)) {
        return '';
    }

    return in_array($path, $roots, true) ? $path : null;
}

function scope(string $root): string
{
    return $root === '' ? 'every file' : sprintf('all of %s/', $root);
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
 * @return list<DOMElement>
 */
function childElements(DOMNode $node, ?string $name = null): array
{
    $children = [];

    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement && ($name === null || $child->localName === $name)) {
            $children[] = $child;
        }
    }

    return $children;
}

/**
 * The Bluenostrum standard applies whole, and every finding fails the run.
 * A sniff may be scoped away from paths, tests/ included, but not from
 * all of src/; the project may exclude paths, but not all of src/ or
 * tests/.
 *
 * @return list<string>
 */
function phpcsProblems(): array
{
    $document = xml('phpcs.xml.dist');

    if (is_string($document) || $document->documentElement === null) {
        return [is_string($document) ? $document : 'phpcs.xml.dist is not valid XML.'];
    }

    $ruleset = $document->documentElement;
    $problems = [];
    $standard = false;

    foreach (childElements($ruleset, 'rule') as $rule) {
        $ref = $rule->getAttribute('ref');
        $standard = $standard || $ref === 'Bluenostrum';

        foreach (childElements($rule) as $child) {
            $text = trim($child->textContent);

            if ($child->localName === 'severity' && $text === '0') {
                $problems[] = sprintf('phpcs.xml.dist must not set <severity>0</severity> on %s: scope it with <exclude-pattern> instead, or fix the code.', $ref);
            }

            if ($ref === 'Bluenostrum' && $child->localName === 'exclude') {
                $problems[] = sprintf(
                    'phpcs.xml.dist must not exclude %1$s from the Bluenostrum rule: scope it with <exclude-pattern> under <rule ref="%1$s">, or fix the code.',
                    $child->getAttribute('name'),
                );
            }

            $root = $child->localName === 'exclude-pattern' ? coveredRoot($text, ['src']) : null;

            if ($root !== null) {
                $problems[] = sprintf('phpcs.xml.dist must not switch %s off for %s: exclude only the files that need it.', $ref, scope($root));
            }
        }
    }

    if (! $standard) {
        array_unshift($problems, 'phpcs.xml.dist must apply the shared standard: <rule ref="Bluenostrum"/>.');
    }

    foreach (childElements($ruleset) as $element) {
        $name = $element->getAttribute('name');
        $value = $element->getAttribute('value');
        $patterns = match (true) {
            $element->localName === 'exclude-pattern' => [trim($element->textContent)],
            $element->localName === 'arg' && $name === 'ignore' => explode(',', $value),
            default => [],
        };

        foreach ($patterns as $pattern) {
            $root = coveredRoot($pattern, ['src', 'tests']);

            if ($root !== null) {
                $problems[] = sprintf('phpcs.xml.dist must not exclude %s: exclude only the files that need it.', scope($root));
            }
        }

        if ($element->localName === 'arg' && in_array($name, PHPCS_ARGS, true)) {
            $problems[] = sprintf('phpcs.xml.dist must not set <arg name="%s">: it changes what the shared standard reports.', $name);
        }

        if ($element->localName === 'arg' && $name === '' && preg_match('/^[A-Za-z]*n/', $value) === 1) {
            $problems[] = 'phpcs.xml.dist must not pass -n: warnings fail the run too.';
        }

        if ($element->localName === 'config' && in_array($name, PHPCS_CONFIGS, true) && ! in_array(strtolower($value), ['0', 'false', ''], true)) {
            $problems[] = sprintf('phpcs.xml.dist must not set %s: every finding fails the run.', $name);
        }
    }

    return $problems;
}

/**
 * Comments stripped and the lines with their indentation, for neonBlock().
 *
 * @return list<array{int, string}>
 */
function neonLines(string $text): array
{
    $lines = [];

    foreach (explode("\n", str_replace("\t", '    ', $text)) as $line) {
        $quote = null;

        for ($at = 0, $length = strlen($line); $at < $length; $at++) {
            $char = $line[$at];

            if ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '#' && ($at === 0 || $line[$at - 1] === ' ')) {
                $line = substr($line, 0, $at);

                break;
            }
        }

        if (trim($line) !== '') {
            $lines[] = [strlen($line) - strlen(ltrim($line)), trim($line)];
        }
    }

    return $lines;
}

/**
 * NEON, read far enough for doctor: block and inline maps and lists,
 * quoted keys and values; every scalar stays a string.
 *
 * @return array<array-key, mixed>
 */
function neon(string $text): array
{
    $lines = neonLines($text);
    $parsed = [];

    for ($at = 0; $at < count($lines);) {
        $start = $at;
        $block = neonBlock($lines, $at, $lines[$at][0]);

        if (is_array($block) && ! array_is_list($block)) {
            $parsed = array_replace($parsed, $block);
        }

        $at = max($at, $start + 1);
    }

    return $parsed;
}

function neonItem(string $content): bool
{
    return $content === '-' || str_starts_with($content, '- ');
}

/**
 * @param list<array{int, string}> $lines
 *
 * @return array<array-key, mixed>
 */
function neonBlock(array &$lines, int &$at, int $indent): array
{
    $block = [];

    if (neonItem($lines[$at][1])) {
        while ($at < count($lines) && $lines[$at][0] === $indent && neonItem($lines[$at][1])) {
            $rest = ltrim(substr($lines[$at][1], 1));

            if ($rest !== '' && neonPair($rest) !== null) {
                // "- key: value" opens a map at the key's column.
                $lines[$at] = [$indent + strlen($lines[$at][1]) - strlen($rest), $rest];
                $block[] = neonBlock($lines, $at, $lines[$at][0]);

                continue;
            }

            $at++;
            $block[] = $rest !== '' ? neonValue($rest) : neonNested($lines, $at, $indent);
        }

        return $block;
    }

    while ($at < count($lines) && $lines[$at][0] === $indent && ! neonItem($lines[$at][1])) {
        $pair = neonPair($lines[$at][1]);
        $at++;

        if ($pair !== null) {
            $block[$pair[0]] = $pair[1] !== '' ? neonValue($pair[1]) : neonNested($lines, $at, $indent);
        }
    }

    return $block;
}

/**
 * The block under a key or dash with no value: deeper lines, or a list at
 * the key's own indentation.
 *
 * @param list<array{int, string}> $lines
 *
 * @return array<array-key, mixed>|null
 */
function neonNested(array &$lines, int &$at, int $indent): ?array
{
    if ($at >= count($lines)) {
        return null;
    }

    [$next, $content] = $lines[$at];

    return $next > $indent || ($next === $indent && neonItem($content)) ? neonBlock($lines, $at, $next) : null;
}

/**
 * The key and the rest of a "key: value" line, or null for a scalar.
 *
 * @return array{string, string}|null
 */
function neonPair(string $content): ?array
{
    if (preg_match('/^("[^"]*"|\'[^\']*\'|[^\s:\'"\[\]{},#][^:]*?)\s*:(?:\s+(.*)|$)/', $content, $match) !== 1) {
        return null;
    }

    return [neonUnquote($match[1]), trim($match[2] ?? '')];
}

function neonUnquote(string $value): string
{
    $value = trim($value);

    if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
        return substr($value, 1, -1);
    }

    return $value;
}

/**
 * @return array<array-key, mixed>|string
 */
function neonValue(string $value): array|string
{
    $value = trim($value);

    if (preg_match('/^\[(.*)\]$/s', $value, $match) === 1) {
        return array_map(neonValue(...), neonSplit($match[1]));
    }

    if (preg_match('/^\{(.*)\}$/s', $value, $match) !== 1) {
        return neonUnquote($value);
    }

    $map = [];

    foreach (neonSplit($match[1]) as $entry) {
        $pair = neonPair($entry);

        if ($pair !== null) {
            $map[$pair[0]] = neonValue($pair[1]);
        }
    }

    return $map;
}

/**
 * The entries of an inline list or map, split at the commas outside
 * brackets and quotes.
 *
 * @return list<string>
 */
function neonSplit(string $inner): array
{
    $entries = [];
    $current = '';
    $depth = 0;
    $quote = null;

    foreach (str_split($inner) as $char) {
        if ($quote !== null) {
            $quote = $char === $quote ? null : $quote;
        } elseif ($char === '"' || $char === "'") {
            $quote = $char;
        } elseif ($char === '[' || $char === '{') {
            $depth++;
        } elseif ($char === ']' || $char === '}') {
            $depth--;
        } elseif ($char === ',' && $depth === 0) {
            $entries[] = $current;
            $current = '';

            continue;
        }

        $current .= $char;
    }

    $entries[] = $current;

    return array_values(array_filter(array_map(trim(...), $entries), static fn (string $entry): bool => $entry !== ''));
}

/**
 * The scalar parameters by dotted key; a key's "!" stays on it.
 *
 * @param array<array-key, mixed> $map
 *
 * @return array<string, string>
 */
function neonScalars(array $map, string $prefix = ''): array
{
    $scalars = [];

    foreach ($map as $key => $value) {
        $name = $prefix . $key;

        if (is_string($value)) {
            $scalars[$name] = $value;
        } elseif (is_array($value) && $value !== [] && ! array_is_list($value)) {
            $scalars = [...$scalars, ...neonScalars($value, $name . '.')];
        }
    }

    return $scalars;
}

function neonBool(string $value): string
{
    return match (strtolower($value)) {
        'true', 'yes', 'on' => 'true',
        'false', 'no', 'off' => 'false',
        default => $value,
    };
}

/**
 * Where an include resolves to, relative to the project root.
 */
function neonInclude(string $include, string $from): string
{
    $path = str_replace(['%rootDir%', '%currentWorkingDirectory%'], ['vendor/phpstan/phpstan', '.'], $include);

    if ($path === $include && ! str_starts_with($path, '/')) {
        $path = dirname($from) . '/' . $path;
    }

    $parts = [];

    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }

        if ($part === '..' && $parts !== [] && end($parts) !== '..') {
            array_pop($parts);

            continue;
        }

        $parts[] = $part;
    }

    return (str_starts_with($path, '/') ? '/' : '') . implode('/', $parts);
}

/**
 * phpstan.neon reaches plugin-phpstan's extension.neon through its
 * includes, directly or through another bluenostrum package's or the
 * project's own; plugin-phpstan reaches its own extension.neon. Every file
 * on the way, phpstan.neon first, keeps each parameter the shared file
 * sets, switches nothing off, includes no baseline, and ignores or excludes
 * only paths it names.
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

    $shared = ($composer['name'] ?? null) === 'bluenostrum/plugin-phpstan' ? 'extension.neon' : SHARED_PHPSTAN;
    $locked = is_file($shared) ? neonScalars(neon((string) file_get_contents($shared))['parameters'] ?? []) : [];
    unset($locked['tmpDir']);

    $problems = [];
    $reached = false;
    $queue = ['phpstan.neon'];
    $seen = ['phpstan.neon' => true];

    while ($queue !== []) {
        $file = array_shift($queue);
        $config = neon((string) file_get_contents($file));
        $parameters = is_array($config['parameters'] ?? null) ? $config['parameters'] : [];
        array_push($problems, ...weakenedPhpstan($file, $parameters, $locked));

        foreach (is_array($config['includes'] ?? null) ? $config['includes'] : [] as $include) {
            if (! is_string($include)) {
                continue;
            }

            $path = neonInclude($include, $file);

            if (str_contains(basename($path), 'baseline')) {
                $problems[] = sprintf('%s must not include %s: fix the baselined errors, or scope an ignoreErrors entry to each file.', $file, $include);

                continue;
            }

            if ($path === $shared) {
                $reached = true;
            }

            if ($path === $shared || isset($seen[$path]) || (str_starts_with($path, 'vendor/') && ! str_starts_with($path, 'vendor/bluenostrum/'))) {
                if ($path === $shared && ! is_file($path)) {
                    $problems[] = sprintf('%s includes %s, which does not exist: run composer install.', $file, $include);
                }

                continue;
            }

            if (! is_file($path)) {
                $problems[] = sprintf('%s includes %s, which does not exist%s.', $file, $include, str_starts_with($path, 'vendor/') ? ': run composer install' : '');

                continue;
            }

            $seen[$path] = true;
            $queue[] = $path;
        }
    }

    if (! $reached) {
        array_unshift($problems, sprintf('phpstan.neon must include %s, directly or through bluenostrum/framework\'s or the project\'s own extension.neon.', $shared));
    }

    return $problems;
}

/**
 * @param array<array-key, mixed> $parameters
 * @param array<string, string> $locked the scalar parameters the shared extension.neon sets
 *
 * @return list<string>
 */
function weakenedPhpstan(string $file, array $parameters, array $locked): array
{
    $problems = [];

    foreach (array_keys($parameters) as $key) {
        if (str_ends_with((string) $key, '!')) {
            $problems[] = sprintf('%1$s must not set parameters.%2$s: the ! replaces what the shared extension.neon sets; add to %3$s instead.', $file, $key, rtrim((string) $key, '!'));
        }
    }

    foreach (neonScalars($parameters) as $key => $value) {
        $value = neonBool($value);
        $name = str_replace('!', '', $key);

        if (isset($locked[$name]) && $value !== neonBool($locked[$name])) {
            $problems[] = sprintf('%s must not set parameters.%s to %s: the shared extension.neon sets it to %s.', $file, $name, $value, $locked[$name]);
        } elseif ($value === 'false' && (in_array($name, PHPSTAN_NEVER_FALSE, true) || str_starts_with($name, 'strictRules.'))) {
            $problems[] = sprintf('%s must not set parameters.%s to false: it switches off a check the shared rules run.', $file, $name);
        }
    }

    foreach (is_array($parameters['ignoreErrors'] ?? null) ? $parameters['ignoreErrors'] : [] as $entry) {
        $label = is_string($entry) ? $entry : (string) ($entry['identifier'] ?? $entry['message'] ?? $entry['messages'][0] ?? '?');
        $paths = is_array($entry) ? [...(isset($entry['path']) ? [$entry['path']] : []), ...(is_array($entry['paths'] ?? null) ? $entry['paths'] : [])] : [];

        if ($paths === []) {
            $problems[] = sprintf('%s must scope the ignoreErrors entry for %s with path: or paths:, so it ignores only where it must.', $file, $label);
        }

        foreach ($paths as $path) {
            $root = is_string($path) ? coveredRoot($path, ['src']) : null;

            if ($root !== null) {
                $problems[] = sprintf('%s must not ignore %s in %s: scope the ignoreErrors entry to the files that need it.', $file, $label, scope($root));
            }
        }
    }

    $excluded = $parameters['excludePaths'] ?? [];
    $excluded = is_array($excluded) && ! array_is_list($excluded) ? array_merge(...array_values(array_filter($excluded, is_array(...)))) : $excluded;

    foreach (is_array($excluded) ? $excluded : [] as $path) {
        $root = is_string($path) ? coveredRoot($path, ['src', 'tests']) : null;

        if ($root !== null) {
            $problems[] = sprintf('%s must not exclude %s from analysis: exclude only the files that need it.', $file, scope($root));
        }
    }

    return $problems;
}

/**
 * The tokens of PHP code that matter, as [id or character, text]:
 * whitespace and comments dropped.
 *
 * @return list<array{int|string, string}>
 */
function phpTokens(string $code): array
{
    $tokens = [];

    foreach (token_get_all($code) as $token) {
        $token = is_array($token) ? [$token[0], $token[1]] : [$token, $token];

        if (! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true)) {
            $tokens[] = $token;
        }
    }

    return $tokens;
}

/**
 * The tokens split at the separator outside brackets.
 *
 * @param list<array{int|string, string}> $tokens
 *
 * @return list<list<array{int|string, string}>>
 */
function phpSplit(array $tokens, string $separator): array
{
    $parts = [[]];
    $depth = 0;

    foreach ($tokens as $token) {
        $depth += match ($token[1]) {
            '(', '[', '{' => 1,
            ')', ']', '}' => -1,
            default => 0,
        };

        if ($depth === 0 && $token[1] === $separator) {
            $parts[] = [];

            continue;
        }

        $parts[array_key_last($parts)][] = $token;
    }

    return array_values(array_filter($parts, static fn (array $part): bool => $part !== []));
}

/**
 * @param list<array{int|string, string}> $tokens
 */
function phpText(array $tokens): string
{
    return implode('', array_column($tokens, 1));
}

/**
 * The path a skip names, its string literals joined and __DIR__ dropped.
 *
 * @param list<array{int|string, string}> $tokens
 */
function phpPath(array $tokens): string
{
    $path = '';

    foreach ($tokens as [$id, $text]) {
        if ($id === T_CONSTANT_ENCAPSED_STRING) {
            $path .= substr($text, 1, -1);
        }
    }

    return $path;
}

/**
 * rector.php holds use statements and returns Preset::for(__DIR__),
 * followed by nothing but withSkip() and withSkipPath(). A rule is skipped
 * only for paths, not all of src/; a path skipped is not all of src/ or
 * tests/.
 *
 * @return list<string>
 */
function rectorProblems(): array
{
    if (! is_file('rector.php')) {
        return ['rector.php must exist: the project has PHP code to check.'];
    }

    $imported = false;
    $return = null;
    $problems = [];

    foreach (phpSplit(phpTokens((string) file_get_contents('rector.php')), ';') as $statement) {
        $first = $statement[0][0];

        if ($first === T_USE) {
            $imported = $imported || strcasecmp(ltrim(phpText(array_slice($statement, 1)), '\\'), 'Bluenostrum\\Rector\\Preset') === 0;
        } elseif ($first === T_RETURN && $return === null) {
            $return = array_slice($statement, 1);
        } elseif ($first !== T_DECLARE && $first !== T_NAMESPACE) {
            $problems[] = 'rector.php must hold only use statements and the return of Preset::for(__DIR__); configure the rest through withSkip().';

            break;
        }
    }

    $class = ltrim($return[0][1] ?? '', '\\');
    $preset = strcasecmp($class, 'Bluenostrum\\Rector\\Preset') === 0 || ($imported && strcasecmp($class, 'Preset') === 0);
    $call = strtolower(phpText(array_slice($return ?? [], 1, 5)));

    if ($return === null || ! $preset || $call !== '::for(__dir__)') {
        return [...$problems, 'rector.php must return Preset::for(__DIR__), with Bluenostrum\\Rector\\Preset imported.'];
    }

    $chain = array_slice($return, 6);

    while ($chain !== []) {
        if (! in_array($chain[0][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) || ($chain[1][0] ?? null) !== T_STRING || ($chain[2][1] ?? null) !== '(') {
            $problems[] = 'rector.php must return Preset::for(__DIR__) followed only by withSkip() and withSkipPath() calls.';

            break;
        }

        $method = $chain[1][1];
        $depth = 0;
        $arguments = [];

        foreach (array_slice($chain, 2) as $index => $token) {
            $depth += match ($token[1]) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };

            if ($depth === 0) {
                $chain = array_slice($chain, $index + 3);

                break;
            }

            if ($index > 0) {
                $arguments[] = $token;
            }
        }

        if ($depth !== 0) {
            break;
        }

        array_push($problems, ...match (strtolower($method)) {
            'withskip' => rectorSkipProblems($arguments),
            'withskippath' => rectorPathProblems($arguments),
            default => [sprintf('rector.php must not call %s() on the preset: only withSkip() and withSkipPath() may follow Preset::for(__DIR__).', $method)],
        });
    }

    return $problems;
}

/**
 * @param list<array{int|string, string}> $arguments the tokens of withSkip()'s array
 *
 * @return list<string>
 */
function rectorSkipProblems(array $arguments): array
{
    $problems = [];
    $first = $arguments[0][1] ?? '';
    $last = $arguments[array_key_last($arguments) ?? 0][1] ?? '';
    $entries = $first === '[' && $last === ']' ? phpSplit(array_slice($arguments, 1, -1), ',') : [];

    foreach ($entries as $entry) {
        $arrow = array_search(T_DOUBLE_ARROW, array_column($entry, 0), true);

        if ($arrow !== false) {
            $rule = phpText(array_slice($entry, 0, (int) $arrow));
            $paths = array_slice($entry, (int) $arrow + 1);
            $paths = ($paths[0][1] ?? '') === '[' ? phpSplit(array_slice($paths, 1, -1), ',') : [$paths];

            foreach ($paths as $path) {
                $root = coveredRoot(phpPath($path), ['src']);

                if ($root !== null) {
                    $problems[] = sprintf('rector.php must not skip %s for %s: skip it only for the files that need it.', $rule, scope($root));
                }
            }

            continue;
        }

        $path = phpPath($entry);
        $isClass = strtolower(phpText(array_slice($entry, -2))) === '::class' || ($path !== '' && ! str_contains($path, '/') && ! in_array(T_DIR, array_column($entry, 0), true));

        if ($isClass) {
            $problems[] = sprintf('rector.php must not skip %1$s everywhere: name the paths it skips, %1$s => [__DIR__ . \'/path\'].', phpText($entry));

            continue;
        }

        $root = coveredRoot($path, ['src', 'tests']);

        if ($root !== null) {
            $problems[] = sprintf('rector.php must not skip %s: skip only the files that need it.', scope($root));
        }
    }

    return $problems;
}

/**
 * @param list<array{int|string, string}> $arguments
 *
 * @return list<string>
 */
function rectorPathProblems(array $arguments): array
{
    $root = coveredRoot(phpPath($arguments), ['src', 'tests']);

    return $root === null ? [] : [sprintf('rector.php must not skip %s: skip only the files that need it.', scope($root))];
}

/**
 * errorLevel 1, src/ and tests/ analysed and none of them ignored whole,
 * no baseline, and no issue suppressed everywhere or for all of src/.
 *
 * @return list<string>
 */
function psalmProblems(): array
{
    $document = xml('psalm.xml');

    if (is_string($document) || $document->documentElement === null) {
        return [is_string($document) ? $document : 'psalm.xml is not valid XML.'];
    }

    $psalm = $document->documentElement;
    $problems = [];

    if ($psalm->getAttribute('errorLevel') !== '1') {
        $problems[] = 'psalm.xml must set errorLevel="1".';
    }

    if ($psalm->hasAttribute('errorBaseline')) {
        $problems[] = 'psalm.xml must not set errorBaseline: fix the baselined issues, or suppress each one where it occurs.';
    }

    $directories = [];

    foreach (childElements($psalm, 'projectFiles') as $projectFiles) {
        foreach (childElements($projectFiles, 'directory') as $directory) {
            $directories[] = trim((string) preg_replace('#^\./#', '', $directory->getAttribute('name')), '/');
        }

        foreach (childElements($projectFiles, 'ignoreFiles') as $ignoreFiles) {
            foreach (childElements($ignoreFiles) as $ignored) {
                $root = coveredRoot($ignored->getAttribute('name'), ['src', 'tests']);

                if ($root !== null) {
                    $problems[] = sprintf('psalm.xml must not ignore %s under <ignoreFiles>: ignore only the files that need it.', scope($root));
                }
            }
        }
    }

    foreach (['src', 'tests'] as $directory) {
        if (! in_array($directory, $directories, true)) {
            $problems[] = sprintf('psalm.xml must list <directory name="%s"/> under <projectFiles>.', $directory);
        }
    }

    foreach (childElements($psalm, 'issueHandlers') as $issueHandlers) {
        foreach (childElements($issueHandlers) as $handler) {
            array_push($problems, ...psalmHandlerProblems($handler));
        }
    }

    return $problems;
}

/**
 * @return list<string>
 */
function psalmHandlerProblems(DOMElement $handler): array
{
    $silent = static fn (string $level): bool => in_array(strtolower($level), ['suppress', 'info'], true);
    $issue = $handler->localName;

    if ($silent($handler->getAttribute('errorLevel'))) {
        return [sprintf('psalm.xml must not suppress %s everywhere: scope an <errorLevel type="suppress"> to the files or directories that need it.', $issue)];
    }

    $problems = [];

    foreach (childElements($handler, 'errorLevel') as $level) {
        if (! $silent($level->getAttribute('type'))) {
            continue;
        }

        $scopes = childElements($level);

        if ($scopes === []) {
            $problems[] = sprintf('psalm.xml must not suppress %s everywhere: scope an <errorLevel type="suppress"> to the files or directories that need it.', $issue);
        }

        foreach ($scopes as $scope) {
            $root = in_array($scope->localName, ['directory', 'file'], true) ? coveredRoot($scope->getAttribute('name'), ['src']) : null;

            if ($root !== null) {
                $problems[] = sprintf('psalm.xml must not suppress %s for %s: scope it to the files that need it.', $issue, scope($root));
            }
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
