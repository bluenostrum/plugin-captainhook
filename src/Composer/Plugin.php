<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Plugin\Capability\CommandProvider;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginInterface;
use Override;

/**
 * The Composer plugin: provides the pipeline commands to every repository that installs the
 * package. The hooks come from captainhook/plugin-composer, pointed at the package's
 * captainhook.json.
 */
final class Plugin implements PluginInterface, Capable
{
    #[Override]
    public function activate(Composer $composer, IOInterface $io): void
    {
    }

    #[Override]
    public function deactivate(Composer $composer, IOInterface $io): void
    {
    }

    /** @return array<class-string, class-string> */
    #[Override]
    public function getCapabilities(): array
    {
        return [CommandProvider::class => Commands::class];
    }

    #[Override]
    public function uninstall(Composer $composer, IOInterface $io): void
    {
    }
}
