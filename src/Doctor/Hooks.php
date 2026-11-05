<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Doctor;

use Bluenostrum\CaptainHook\Doctor;
use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project;
use Bluenostrum\Composer\Values;

use function file_exists;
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
        return (Values::map($project->extra()['captainhook'] ?? null)['config'] ?? null) === self::CONFIG;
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
