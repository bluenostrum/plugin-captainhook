<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Doctor;

use Bluenostrum\CaptainHook\Doctor;
use Bluenostrum\CaptainHook\Pipelines;
use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project;
use Bluenostrum\CaptainHook\Settings;

use function array_keys;
use function array_unique;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_replace;
use function sort;
use function sprintf;
use function trim;

/**
 * No script shadows a command a plugin provides, which Composer would skip; every key under
 * extra.bluenostrum is one an installed plugin reads; an addition to verify or ci names no
 * command the pipeline runs already; and pre-push runs verify.
 *
 * @internal
 */
final readonly class Commands
{
    /** The commands the package provides, which no script may shadow. */
    public const array OWN = [
        'verify',
        'ci',
        'pre-commit',
        'pre-push',
        'doctor',
        'lint',
        'psalm',
        'phpunit',
        'fix',
        'coverage',
    ];

    /** The keys under extra.bluenostrum every project may set, whatever is installed. */
    private const array KEYS = [Settings::KEY, Settings::PHPUNIT_KEY, 'plugin'];

    /** @return list<string> */
    private static function additionProblems(Project $project, Pipelines $pipelines): array
    {
        $problems = [];

        $automatic = $pipelines->automatic();

        $captainhook = self::map($project->settings(Settings::KEY));

        foreach (['verify', 'ci'] as $key) {
            foreach (self::strings($captainhook[$key] ?? null) as $addition) {
                $command = trim((string) preg_replace('/\s+/', ' ', $addition));

                if (! in_array($command, $automatic, true)) {
                    continue;
                }

                $problems[] = sprintf(
                    'extra.bluenostrum.captainhook.%s holds "%s", which %s runs already: remove it.',
                    $key,
                    $command,
                    $key,
                );
            }
        }

        if (! $pipelines->prePushRunsVerify()) {
            $problems[] = 'extra.bluenostrum.captainhook.pre-push must run "composer verify", directly or from a'
                . " script of the project's own.";
        }

        return $problems;
    }

    /** @return list<string> */
    private static function keyProblems(Project $project, Plugins $plugins): array
    {
        $known = [...self::KEYS, ...$plugins->settingsKeys()];

        $ownKey = self::string(self::map($project->settings('plugin'))['settings'] ?? null);

        if ($ownKey !== null) {
            $known[] = $ownKey;
        }

        $known = array_unique($known);

        sort($known);

        $problems = [];

        foreach (array_keys($project->bluenostrum()) as $key) {
            if (in_array($key, $known, true)) {
                continue;
            }

            $problems[] = sprintf(
                'extra.bluenostrum.%s is no setting: no installed plugin reads it; the keys are %s.',
                $key,
                implode(', ', $known),
            );
        }

        return $problems;
    }

    /** @return array<mixed> the value when it is an array, else none */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return list<string> */
    public static function problems(Project $project, Plugins $plugins, Pipelines $pipelines): array
    {
        return [
            ...self::scriptProblems($project, $plugins),
            ...self::keyProblems($project, $plugins),
            ...self::additionProblems($project, $pipelines),
        ];
    }

    /** @return list<string> */
    private static function scriptProblems(Project $project, Plugins $plugins): array
    {
        $provided = [];

        if ($project->name() !== Doctor::PACKAGE) {
            foreach (self::OWN as $command) {
                $provided[$command] = Doctor::PACKAGE;
            }
        }

        $provided = [...$provided, ...$plugins->verifyCommands(), ...$plugins->ciCommands()];

        $problems = [];

        foreach (array_keys($project->scripts()) as $script) {
            $plugin = $provided[$script] ?? null;

            if ($plugin === null) {
                continue;
            }

            $problems[] = sprintf(
                'scripts.%1$s shadows the "%1$s" command %2$s provides, which Composer skips: delete the script.',
                $script,
                $plugin,
            );
        }

        return $problems;
    }

    private static function string(mixed $value): string|null
    {
        return is_string($value) ? $value : null;
    }

    /** @return list<string> the strings among a list; anything else is none */
    private static function strings(mixed $value): array
    {
        $strings = [];

        foreach (self::map($value) as $item) {
            if (! is_string($item)) {
                continue;
            }

            $strings[] = $item;
        }

        return $strings;
    }
}
