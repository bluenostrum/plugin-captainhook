<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Bluenostrum\CaptainHook\Doctor;
use Bluenostrum\CaptainHook\InvalidSettings;
use Bluenostrum\CaptainHook\Pipelines;
use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project;
use Bluenostrum\CaptainHook\Settings;
use Composer\Composer;
use Composer\Util\Platform;
use RuntimeException;

use function getcwd;
use function is_string;

/**
 * What every command works on: the project in the working directory, its settings, the installed
 * plugins and the pipelines they make, and where the tools and Composer itself are.
 *
 * @internal
 */
final readonly class Context
{
    public function __construct(
        public Project $project,
        public Plugins $plugins,
        public Settings $settings,
        public Pipelines $pipelines,
        private string $binDir,
        public string $composer,
    ) {
    }

    public function doctor(): Doctor
    {
        return new Doctor($this->project, $this->plugins, $this->pipelines);
    }

    /**
     * @throws InvalidSettings  When the settings are malformed.
     * @throws RuntimeException When there is no project here.
     */
    public static function of(Composer $composer): self
    {
        $root = getcwd();

        if ($root === false) {
            throw new RuntimeException('The working directory is gone; run it from the project root.');
        }

        $project = Project::at($root);

        $plugins = Plugins::installed($composer->getRepositoryManager()->getLocalRepository());

        $settings = Settings::of($project);

        $binary = Platform::getEnv('COMPOSER_BINARY');

        $binary = is_string($binary) && $binary !== '' ? $binary : 'composer';

        // Composer resolves bin-dir, vendor/bin unless configured, to a path.
        $binDir = $composer->getConfig()->get('bin-dir');

        if (! is_string($binDir)) {
            throw new RuntimeException('Composer names no bin directory.');
        }

        return new self(
            $project,
            $plugins,
            $settings,
            new Pipelines($project, $plugins, $settings, $binary),
            $binDir,
            $binary,
        );
    }

    /** The executable Composer installed for a tool, under its bin directory. */
    public function tool(string $name): string
    {
        return $this->binDir . '/' . $name;
    }
}
