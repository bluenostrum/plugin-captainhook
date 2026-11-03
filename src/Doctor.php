<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Bluenostrum\CaptainHook\Doctor\Commands;
use Bluenostrum\CaptainHook\Doctor\Files;
use Bluenostrum\CaptainHook\Doctor\Hooks;
use Bluenostrum\CaptainHook\Doctor\Layout;
use Bluenostrum\CaptainHook\Doctor\Requirements;
use Symfony\Component\Process\Process;

use function explode;
use function trim;

/**
 * Names each way the project leaves the shared standard, one line each with its fix: the hooks,
 * the plugins and tools it requires, the commands and settings, the files at its root and its
 * layout. It reads files and asks git which files it tracks, and never starts a tool.
 *
 * @internal Not part of the package's API; the commands are.
 */
final readonly class Doctor
{
    public const string PACKAGE = 'bluenostrum/plugin-captainhook';

    public function __construct(
        private Project $project,
        private Plugins $plugins,
        private Pipelines $pipelines,
    ) {
    }

    /**
     * The files git tracks or would add, less those it ignores; null outside a git work tree.
     *
     * @return list<string>|null
     */
    private function files(): array|null
    {
        $process = new Process(
            ['git', 'ls-files', '--cached', '--others', '--exclude-standard'],
            $this->project->root,
            timeout: null,
        );

        $process->run();

        $output = trim($process->getOutput());

        if ($process->getExitCode() !== 0 || $output === '') {
            return null;
        }

        return explode("\n", $output);
    }

    /** @return list<string> */
    public function problems(): array
    {
        $files = $this->files();

        return [
            ...Hooks::problems($this->project, $this->plugins),
            ...Requirements::problems($this->project),
            ...Commands::problems($this->project, $this->plugins, $this->pipelines),
            ...Files::problems($this->project, $this->plugins, $files ?? []),
            ...Layout::problems($files),
        ];
    }
}
