<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use function array_is_list;
use function array_keys;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;
use function str_contains;
use function trim;

/**
 * The project's settings under extra.bluenostrum.captainhook (the commands verify and ci run
 * besides the shared ones, the commands pre-push runs, the paths the stamps watch) and
 * extra.bluenostrum.phpunit (the test suite the unit tests are), refused with every problem at
 * once when one is malformed.
 *
 * @internal Not part of the package's API; the commands are.
 */
final class Settings
{
    public const string KEY = 'captainhook';

    public const string PHPUNIT_KEY = 'phpunit';

    private const string AT = 'extra.bluenostrum.' . self::KEY;

    private const string PHPUNIT_AT = 'extra.bluenostrum.' . self::PHPUNIT_KEY;

    private const array KEYS = ['verify', 'ci', 'pre-push', 'watch'];

    /** @var list<string> */
    private array $problems = [];

    /**
     * @param list<string>      $verify  commands verify and ci run besides the shared ones
     * @param list<string>      $ci      commands ci runs besides verify's
     * @param list<string>|null $prePush commands pre-push runs; null runs verify
     * @param list<string>      $watch   paths the stamps fingerprint besides the defaults
     */
    public function __construct(
        public readonly array $verify,
        public readonly array $ci,
        public readonly array|null $prePush,
        public readonly array $watch,
        public readonly string|null $testsuite,
    ) {
    }

    /**
     * The commands a key adds to a pipeline; none when the key is left out.
     *
     * @return list<string>
     */
    private function additions(string $key, mixed $value): array
    {
        return $value === null ? [] : $this->commands($key, $value, false);
    }

    /**
     * The one-line commands a key lists; none, with a problem, when it holds anything else.
     *
     * @return list<string>
     */
    private function commands(string $key, mixed $value, bool $required): array
    {
        if (! is_array($value) || ! array_is_list($value) || ($required && $value === [])) {
            $this->problems[] = sprintf(
                '%s.%s must be a %slist of commands.',
                self::AT,
                $key,
                $required ? 'non-empty ' : '',
            );

            return [];
        }

        $commands = [];

        foreach ($value as $command) {
            if (! $this->isCommand($command)) {
                $this->problems[] = sprintf('%s.%s holds an entry that is not a one-line command.', self::AT, $key);

                return [];
            }

            $commands[] = trim($command);
        }

        return $commands;
    }

    /** @phpstan-assert-if-true string $value */
    private function isCommand(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && ! str_contains($value, "\n");
    }

    /**
     * The settings under the key as a map, after checking they are an object when set.
     *
     * @return array<mixed>
     */
    private function object(Project $project, string $key, string $at, string $holds): array
    {
        $settings = $project->settings($key);

        if ($settings === null) {
            return [];
        }

        if (! is_array($settings) || array_is_list($settings)) {
            $this->problems[] = sprintf('%s must be an object %s.', $at, $holds);

            return [];
        }

        return $settings;
    }

    /** @throws InvalidSettings */
    public static function of(Project $project): self
    {
        $settings = new self([], [], null, [], null);

        $parsed = $settings->parse($project);

        if ($settings->problems !== []) {
            throw InvalidSettings::of($project->file(), $settings->problems);
        }

        return $parsed;
    }

    private function parse(Project $project): self
    {
        if (($project->extra()['bluenostrum-dev'] ?? null) !== null) {
            $this->problems[] = sprintf('extra.bluenostrum-dev moved to %s: move the settings there.', self::AT);
        }

        $captainhook = $this->object($project, self::KEY, self::AT, 'of settings');

        foreach (array_keys($captainhook) as $key) {
            if (in_array($key, self::KEYS, true)) {
                continue;
            }

            $this->problems[] = sprintf(
                '%s.%s is no setting: the settings are verify, ci, pre-push and watch.',
                self::AT,
                $key,
            );
        }

        return new self(
            $this->additions('verify', $captainhook['verify'] ?? null),
            $this->additions('ci', $captainhook['ci'] ?? null),
            $this->prePush($captainhook['pre-push'] ?? null),
            $this->paths($captainhook['watch'] ?? null),
            $this->testsuite($project),
        );
    }

    /** @return list<string> */
    private function paths(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (! is_array($value) || ! array_is_list($value)) {
            $this->problems[] = sprintf('%s.watch must be a list of paths.', self::AT);

            return [];
        }

        $paths = [];

        foreach ($value as $path) {
            if (! is_string($path) || $path === '') {
                $this->problems[] = sprintf('%s.watch must hold paths only.', self::AT);

                return [];
            }

            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * The commands pre-push runs; null, running verify, when the key is left out.
     *
     * @return list<string>|null
     */
    private function prePush(mixed $value): array|null
    {
        return $value === null ? null : $this->commands('pre-push', $value, true);
    }

    private function testsuite(Project $project): string|null
    {
        $phpunit = $this->object($project, self::PHPUNIT_KEY, self::PHPUNIT_AT, 'holding "testsuite"');

        foreach (array_keys($phpunit) as $key) {
            if ($key === 'testsuite') {
                continue;
            }

            $this->problems[] = sprintf('%s.%s is no setting: the only one is "testsuite".', self::PHPUNIT_AT, $key);
        }

        if (($phpunit['testsuite'] ?? null) === null) {
            return null;
        }

        if (! $this->isCommand($phpunit['testsuite'])) {
            $this->problems[] = sprintf(
                '%s.testsuite must name the test suite phpunit and infection run.',
                self::PHPUNIT_AT,
            );

            return null;
        }

        return trim($phpunit['testsuite']);
    }
}
