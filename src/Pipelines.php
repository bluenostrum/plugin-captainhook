<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use function array_any;
use function array_keys;
use function array_map;
use function array_search;
use function explode;
use function file_exists;
use function file_get_contents;
use function is_dir;
use function is_file;
use function preg_match;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function substr;
use function trim;
use function usort;

/**
 * What each pipeline runs. verify: Composer's own checks, the package's lint, psalm and phpunit,
 * the commands the installed plugins declare for verify, then the project's additions. ci:
 * verify's commands, the project's ci additions, then the commands the plugins declare for ci alone,
 * mutation testing last. pre-push: the project's commands, or verify. The project adds to the
 * pipelines and never replaces them.
 *
 * @internal Not part of the package's API; the commands are.
 */
final readonly class Pipelines
{
    /** The commands every project runs first, Composer's own. */
    private const array COMPOSER = [['audit'], ['validate', '--strict'], ['normalize', '--dry-run']];

    /** The order the tools run in ci, fastest first; a command not named here follows, by name. */
    private const array ORDER = ['lint', 'deps', 'phpcs', 'rector', 'phpstan', 'psalm', 'phpunit'];

    /** The pattern of a command that runs verify. */
    private const string VERIFY = '/composer\s+verify(\s|$)/m';

    /**
     * Watched whenever they exist, besides the autoload directories: the files that change what a
     * tool reports.
     */
    private const array WATCHED = [
        'bin/',
        'composer.json',
        'composer.lock',
        'extension.neon',
        'phpunit.xml.dist',
        'psalm.xml',
    ];

    public function __construct(
        private Project $project,
        private Plugins $plugins,
        private Settings $settings,
        private string $composer,
    ) {
    }

    /**
     * The labels of the commands verify runs before the project's additions, for doctor to refuse
     * an addition naming one of them.
     *
     * @return list<string>
     */
    public function automatic(): array
    {
        return array_map(static fn (Command $command): string => $command->label, $this->shared());
    }

    /** @return list<Command> */
    public function ci(): array
    {
        return [
            ...$this->verify(),
            ...array_map(Command::shell(...), $this->settings->ci),
            ...$this->sorted(array_keys($this->plugins->ciCommands())),
        ];
    }

    /**
     * The names of the tool commands the package itself provides to verify: lint always, psalm and
     * phpunit when the project has PHP code.
     *
     * @return list<string>
     */
    public function own(): array
    {
        return $this->project->hasPhpCode() ? ['lint', 'psalm', 'phpunit'] : ['lint'];
    }

    /** @return list<Command>|null the project's pre-push commands, or null to run verify */
    public function prePush(): array|null
    {
        $prePush = $this->settings->prePush;

        return $prePush === null ? null : array_map(Command::shell(...), $prePush);
    }

    /** Whether the project's pre-push commands run verify, directly or through a script of the project's own. */
    public function prePushRunsVerify(): bool
    {
        $prePush = $this->settings->prePush;

        if ($prePush === null) {
            return true;
        }

        return array_any($prePush, $this->runsCheck(...));
    }

    /** Whether the command runs verify, or is a script of the project's own that does. */
    private function runsCheck(string $command): bool
    {
        if (preg_match(self::VERIFY, $command) === 1) {
            return true;
        }

        $program = trim(explode(' ', trim($command), 2)[0], '"\'');

        if ($program === '' || str_starts_with($program, '/') || str_contains($program, '..')) {
            return false;
        }

        $script = $this->project->root . '/' . $program;

        return is_file($script) && preg_match(self::VERIFY, (string) file_get_contents($script)) === 1;
    }

    /**
     * The commands every project runs: Composer's own, the package's and the installed plugins'.
     *
     * @return list<Command>
     */
    private function shared(): array
    {
        $composer = [];

        foreach (self::COMPOSER as $arguments) {
            $composer[] = Command::composer($this->composer, ...$arguments);
        }

        return [...$composer, ...$this->sorted([...$this->own(), ...array_keys($this->plugins->verifyCommands())])];
    }

    /**
     * @param list<string> $names
     *
     * @return list<Command>
     */
    private function sorted(array $names): array
    {
        $rank = static function (string $name): array {
            $known = array_search($name, self::ORDER, true);

            return [$known === false ? 1 : 0, $known === false ? $name : $known];
        };

        usort($names, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));

        return array_map(fn (string $name): Command => Command::composer($this->composer, $name), $names);
    }

    /** @return list<Command> */
    public function verify(): array
    {
        return [...$this->shared(), ...array_map(Command::shell(...), $this->settings->verify)];
    }

    /**
     * The paths the stamps fingerprint: every autoload and autoload-dev directory, the standard
     * files, then the project's, each once and only when it exists.
     *
     * @return list<string>
     */
    public function watch(): array
    {
        $paths = [
            ...$this->project->autoloadPaths('autoload'),
            ...$this->project->autoloadPaths('autoload-dev'),
            ...self::WATCHED,
            ...$this->settings->watch,
        ];

        $watched = [];

        foreach ($paths as $path) {
            if (str_starts_with($path, './')) {
                $path = substr($path, 2);
            }

            if ($path === '' || ! file_exists($this->project->root . '/' . $path)) {
                continue;
            }

            $entry = is_dir($this->project->root . '/' . $path) ? rtrim($path, '/') . '/' : $path;

            if (array_any($watched, static fn (string $seen): bool => $seen === $entry)) {
                continue;
            }

            $watched[] = $entry;
        }

        return $watched;
    }
}
