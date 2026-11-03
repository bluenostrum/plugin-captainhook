<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Composer\Repository\RepositoryInterface;

use function array_any;
use function array_filter;
use function array_map;
use function array_values;

/**
 * The bluenostrum plugins Composer has installed, each with what it declares.
 *
 * @internal Not part of the package's API; the commands are.
 */
final readonly class Plugins
{
    /** @param list<Plugin> $plugins */
    private function __construct(
        private array $plugins,
    ) {
    }

    /** @return list<Plugin> */
    public function all(): array
    {
        return $this->plugins;
    }

    /** @return array<string, string> each command only ci runs, by the plugin providing it */
    public function ciCommands(): array
    {
        $commands = [];

        foreach ($this->plugins as $plugin) {
            foreach ($plugin->ci as $command) {
                $commands[$command] = $plugin->name;
            }
        }

        return $commands;
    }

    /** @return list<string> the names of the plugins Composer loads, which config.allow-plugins must allow */
    public function composerPlugins(): array
    {
        return array_values(array_map(
            static fn (Plugin $plugin): string => $plugin->name,
            array_filter($this->plugins, static fn (Plugin $plugin): bool => $plugin->composerPlugin),
        ));
    }

    /** Whether the plugin is installed and declares a command or a generated file to the pipelines. */
    public function declares(string $name): bool
    {
        return array_any(
            $this->plugins,
            static fn (Plugin $plugin): bool => $plugin->name === $name && $plugin->declares(),
        );
    }

    /** @return array<string, string> each root file a plugin generates, by the plugin */
    public function generated(): array
    {
        $files = [];

        foreach ($this->plugins as $plugin) {
            foreach ($plugin->generates as $file) {
                $files[$file] = $plugin->name;
            }
        }

        return $files;
    }

    public static function installed(RepositoryInterface $repository): self
    {
        $plugins = [];

        foreach ($repository->getPackages() as $package) {
            $plugin = Plugin::of($package);

            if (! $plugin instanceof Plugin) {
                continue;
            }

            $plugins[] = $plugin;
        }

        return new self($plugins);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (Plugin $plugin): string => $plugin->name, $this->plugins);
    }

    public static function none(): self
    {
        return new self([]);
    }

    /** @return list<string> the keys under extra.bluenostrum the plugins read */
    public function settingsKeys(): array
    {
        $keys = [];

        foreach ($this->plugins as $plugin) {
            if ($plugin->settings === null) {
                continue;
            }

            $keys[] = $plugin->settings;
        }

        return $keys;
    }

    /** @return array<string, string> each command verify and ci run, by the plugin providing it */
    public function verifyCommands(): array
    {
        $commands = [];

        foreach ($this->plugins as $plugin) {
            foreach ($plugin->verify as $command) {
                $commands[$command] = $plugin->name;
            }
        }

        return $commands;
    }
}
