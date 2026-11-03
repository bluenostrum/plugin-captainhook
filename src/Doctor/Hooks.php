<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Doctor;

use Bluenostrum\CaptainHook\Doctor;
use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project;

use function file_exists;
use function is_array;
use function sprintf;

/**
 * Every repository takes its hooks from the package and lets Composer load the plugins behind the
 * pipelines. The package itself hooks its own scripts.
 *
 * @internal
 */
final readonly class Hooks
{
    public const string CONFIG = 'vendor/bluenostrum/plugin-captainhook/captainhook.json';

    /** Whether extra.captainhook.config names the package's hook configuration. */
    private static function hooksFromThePackage(Project $project): bool
    {
        return (self::map($project->extra()['captainhook'] ?? null)['config'] ?? null) === self::CONFIG;
    }

    /** @return array<mixed> the value when it is an array, else none */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return list<string> */
    public static function problems(Project $project, Plugins $plugins): array
    {
        $problems = [];

        $own = $project->name() === Doctor::PACKAGE;

        if (! $own && ! self::hooksFromThePackage($project)) {
            $problems[] = sprintf(
                'extra.captainhook.config must be "%s", so the hooks come from %s.',
                self::CONFIG,
                Doctor::PACKAGE,
            );
        }

        if (! $own && file_exists($project->root . '/captainhook.json')) {
            $problems[] = sprintf('captainhook.json must not exist: the hooks come from %s.', self::CONFIG);
        }

        if (! $project->allowsPlugin('captainhook/plugin-composer')) {
            $problems[] = 'config.allow-plugins must allow captainhook/plugin-composer, or Composer never installs'
                . ' the hooks.';
        }

        if (! $project->allowsPlugin('ergebnis/composer-normalize')) {
            $problems[] = "config.allow-plugins must allow ergebnis/composer-normalize, the package's plugin behind"
                . ' "composer normalize", which verify and ci run.';
        }

        foreach ($plugins->composerPlugins() as $plugin) {
            if ($project->allowsPlugin($plugin)) {
                continue;
            }

            $problems[] = sprintf('config.allow-plugins must allow %s, or Composer never loads its commands.', $plugin);
        }

        return $problems;
    }
}
